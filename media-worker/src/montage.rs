//! Le montage avec la voix off (lot 5, C) : la vidéo filmée, coupée par chapitre ; chaque voix posée au début de
//! son chapitre ; l'image tenue tant que la voix parle plus longtemps que le chapitre. L'introduction se dit sur un
//! écran de titre (le titre du tuto, le logo de l'entreprise : lot 5, D), ou sur la première image sans titre ; la
//! conclusion sur la dernière. Le montage devient une vidéo de plus, puis du HLS comme au lot 4.
use std::path::{Path, PathBuf};

/// La voix commence un instant après le début de son chapitre, et laisse un temps après elle.
const AVANT_VOIX_MS: u64 = 300;
const APRES_VOIX_MS: u64 = 400;

#[derive(Clone, Copy, Debug, PartialEq)]
pub enum Partie {
    Introduction,
    Etape(u64),
    Conclusion,
}

/// Un chapitre de la vidéo filmée : son étape, ses bornes et son clic, en ms ; et la pause demandée après lui
/// (une correction, lot 5, E), 0 sans pause.
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct Chapitre {
    pub etape: u64,
    pub debut: u64,
    pub fin: u64,
    pub clic: Option<u64>,
    pub pause: u64,
}

/// La police de l'image du préparateur (Debian, paquet fonts-dejavu-core, venu avec ffmpeg) : rien à télécharger.
const POLICE: &str = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf";
const LIGNE: usize = 34;
const LIGNES: usize = 3;

/// L'écran de titre : une ligne de texte par fichier (drawtext lit le fichier, rien n'est échappé), et le logo.
pub struct Carton {
    pub lignes: Vec<PathBuf>,
    pub logo: Option<PathBuf>,
}

/// Le titre en lignes courtes, coupées entre les mots : trois au plus, la dernière finie par « … » si le titre est
/// plus long.
pub fn couper(titre: &str) -> Vec<String> {
    let mut lignes: Vec<String> = Vec::new();
    for mot in titre.split_whitespace() {
        match lignes.last_mut() {
            Some(l) if l.chars().count() + 1 + mot.chars().count() <= LIGNE => {
                l.push(' ');
                l.push_str(mot);
            }
            _ => lignes.push(mot.chars().take(LIGNE).collect()),
        }
    }
    if lignes.len() > LIGNES {
        lignes.truncate(LIGNES);
        let derniere = &mut lignes[LIGNES - 1];
        *derniere = derniere.chars().take(LIGNE - 2).collect::<String>() + " …";
    }
    lignes
}

/// Un morceau de la vidéo filmée, avec l'image tenue avant et après lui.
#[derive(Debug, PartialEq)]
pub struct Morceau {
    pub debut: u64,
    pub fin: u64,
    pub avant: u64,
    pub apres: u64,
}

#[derive(Debug, PartialEq)]
pub struct Plan {
    pub morceaux: Vec<Morceau>,
    /// Pour chaque voix (dans l'ordre reçu), où elle commence sur la vidéo montée.
    pub voix: Vec<u64>,
    pub chapitres: Vec<Chapitre>,
    pub duree: u64,
}

/// Le plan du montage, sans rien lancer. `voix` : la partie et la durée de chaque piste, en ms.
pub fn planifier(chapitres: &[Chapitre], voix: &[(Partie, u64)]) -> Plan {
    let duree_de = |p: Partie| voix.iter().find(|(q, _)| *q == p).map(|&(_, d)| d);
    let parle = |d: u64| AVANT_VOIX_MS + d + APRES_VOIX_MS;
    let mut debuts = vec![0; voix.len()];
    let place = |debuts: &mut Vec<u64>, p: Partie, a: u64| {
        if let Some(i) = voix.iter().position(|(q, _)| *q == p) {
            debuts[i] = a + AVANT_VOIX_MS;
        }
    };

    let (mut morceaux, mut sortie) = (Vec::new(), Vec::new());
    let mut t = 0;
    for (i, c) in chapitres.iter().enumerate() {
        let mut avant = 0;
        if i == 0
            && let Some(d) = duree_de(Partie::Introduction)
        {
            place(&mut debuts, Partie::Introduction, 0);
            avant = parle(d);
        }
        let depart = t;
        t += avant;
        let longueur = c.fin.saturating_sub(c.debut);
        place(&mut debuts, Partie::Etape(c.etape), t);
        // L'image tenue : ce que la voix dépasse du chapitre, puis la pause demandée.
        let mut apres = duree_de(Partie::Etape(c.etape))
            .map_or(0, |d| parle(d).saturating_sub(longueur))
            + c.pause;
        let clic = c.clic.map(|k| t + k.saturating_sub(c.debut).min(longueur));
        t += longueur + apres;
        if i + 1 == chapitres.len()
            && let Some(d) = duree_de(Partie::Conclusion)
        {
            place(&mut debuts, Partie::Conclusion, t);
            apres += parle(d);
            t += parle(d);
        }
        morceaux.push(Morceau {
            debut: c.debut,
            fin: c.fin,
            avant,
            apres,
        });
        sortie.push(Chapitre {
            etape: c.etape,
            debut: depart,
            fin: t,
            clic,
            pause: c.pause,
        });
    }
    Plan {
        morceaux,
        voix: debuts,
        chapitres: sortie,
        duree: t,
    }
}

/// Le montage par ffmpeg : `source` (la vidéo filmée) et les pistes WAV, dans l'ordre de `plan.voix`.
/// Les réglages du montage hors du plan : le rythme de la voix (1 : tel quel), les sous-titres à incruster (ASS),
/// et les scènes animées HyperFrames d'intro / fin quand elles ont été rendues.
#[derive(Default)]
pub struct Rendu<'a> {
    pub tempo: Option<f64>,
    pub sous_titres: Option<&'a Path>,
    pub intro_video: Option<&'a Path>,
    pub outro_video: Option<(&'a Path, u64)>,
}

/// L'écran de titre sur une image : un fond clair, le titre au centre, la place du logo au-dessus.
pub fn ecran_titre(c: &Carton) -> String {
    let haut = if c.logo.is_some() { 0.52 } else { 0.40 };
    let mut ecran = "drawbox=x=0:y=0:w=iw:h=ih:color=0xF7F6F2:t=fill".to_string();
    for (i, ligne) in c.lignes.iter().enumerate() {
        ecran.push_str(&format!(
            ",drawtext=fontfile={POLICE}:textfile={}:fontsize=h/16:fontcolor=0x1D1D1F:x=(w-text_w)/2:y=h*{haut}+{i}*h/11",
            ligne.display()
        ));
    }
    ecran
}

/// Le logo posé sur l'écran de titre `[c]`, entrée `logo` : rend `[sortie]`.
pub fn poser_logo(logo: usize, c: &str, sortie: &str) -> String {
    format!(
        "[{logo}:v][{c}]scale2ref=w=oh*mdar:h=ih/6[l_{c}][f_{c}];[f_{c}][l_{c}]overlay=x=(W-w)/2:y=H*0.24[{sortie}]"
    )
}

pub fn monter(
    source: &Path,
    pistes: &[PathBuf],
    carton: Option<&Carton>,
    plan: &Plan,
    sortie: &Path,
    rendu: &Rendu,
) -> Result<(), String> {
    let s = |ms: u64| format!("{:.3}", ms as f64 / 1000.0);
    let mut filtres = Vec::new();
    let idx_logo = pistes.len() + 1;
    let idx_intro = idx_logo + usize::from(carton.and_then(|c| c.logo.as_ref()).is_some());
    let idx_outro = idx_intro + usize::from(rendu.intro_video.is_some());
    let dernier = plan.morceaux.len().saturating_sub(1);
    for (k, m) in plan.morceaux.iter().enumerate() {
        let morceau = format!(
            "[0:v]trim=start={}:end={},setpts=PTS-STARTPTS",
            s(m.debut),
            s(m.fin)
        );
        let (apres_film, avec_outro) = match rendu.outro_video {
            Some((_, d)) if k == dernier && d > 0 && m.apres >= d => (m.apres - d, Some(d)),
            _ => (m.apres, None),
        };
        let mut segments = Vec::new();
        if k == 0 && m.avant > 0 && rendu.intro_video.is_some() {
            // L'écran d'intro animé HyperFrames, mis à la taille de la vidéo filmée.
            filtres.push(format!("{morceau},split[f0][ref_in]"));
            filtres.push(format!(
                "[{idx_intro}:v][ref_in]scale2ref=w=iw:h=ih[in_s][ref_in_d];[ref_in_d]nullsink;[in_s]trim=duration={a},tpad=stop_mode=clone:stop_duration={a},trim=duration={a},setpts=PTS-STARTPTS,setsar=1[t0]",
                a = s(m.avant)
            ));
            filtres.push(format!(
                "[f0]tpad=stop_mode=clone:stop_duration={},setsar=1[m0]",
                s(apres_film)
            ));
            segments.push("[t0]");
            segments.push("[m0]");
        } else if let Some(c) = carton.filter(|_| k == 0 && m.avant > 0) {
            // L'écran de titre statique (repli si HyperFrames est absent) : fond clair, titre et logo.
            filtres.push(format!("{morceau},split[f0][g0]"));
            let ecran = format!(
                "[g0]trim=end_frame=1,{},tpad=stop_mode=clone:stop_duration={a},trim=duration={a},setpts=PTS-STARTPTS",
                ecran_titre(c),
                a = s(m.avant)
            );
            match &c.logo {
                Some(_) => {
                    filtres.push(format!("{ecran}[c0]"));
                    filtres.push(poser_logo(idx_logo, "c0", "t0"));
                }
                None => filtres.push(format!("{ecran}[t0]")),
            }
            filtres.push(format!(
                "[f0]tpad=stop_mode=clone:stop_duration={}[m0]",
                s(apres_film)
            ));
            segments.push("[t0]");
            segments.push("[m0]");
        } else {
            filtres.push(format!(
                "{morceau},tpad=start_mode=clone:start_duration={}:stop_mode=clone:stop_duration={},setsar=1[m{k}]",
                s(m.avant),
                s(apres_film)
            ));
            segments.push(if k == 0 { "[m0]" } else { "" });
        }

        if let Some(d_outro) = avec_outro {
            filtres.push(format!(
                "[{idx_outro}:v][0:v]scale2ref=w=iw:h=ih[out_s][ref_out_d];[ref_out_d]nullsink;[out_s]trim=duration={d},tpad=stop_mode=clone:stop_duration={d},trim=duration={d},setpts=PTS-STARTPTS,setsar=1[o{k}]",
                d = s(d_outro)
            ));
            let liste = if segments.len() == 2 {
                format!("[t0][m0][o{k}]")
            } else {
                format!("[m{k}][o{k}]")
            };
            let n = if segments.len() == 2 { 3 } else { 2 };
            filtres.push(format!("{liste}concat=n={n}:v=1:a=0[v{k}]"));
        } else if segments.len() == 2 {
            filtres.push(format!("[t0][m0]concat=n=2:v=1:a=0[v{k}]"));
        } else {
            filtres.push(format!("[m{k}]null[v{k}]"));
        }
    }
    let entrees: String = (0..plan.morceaux.len())
        .map(|k| format!("[v{k}]"))
        .collect();
    filtres.push(format!(
        "{entrees}concat=n={}:v=1:a=0,format=yuv420p{}[v]",
        plan.morceaux.len(),
        rendu.sous_titres.map_or(String::new(), |f| format!(
            ",subtitles=filename={}",
            f.display()
        )),
    ));
    for (j, debut) in plan.voix.iter().enumerate() {
        filtres.push(format!(
            "[{}:a]aresample=48000,aformat=channel_layouts=mono{},adelay={debut}:all=1[a{j}]",
            j + 1,
            rendu
                .tempo
                .filter(|t| (t - 1.0).abs() > 0.01)
                .map_or(String::new(), |t| format!(",atempo={t:.3}")),
        ));
    }
    let son = !pistes.is_empty();
    if son {
        let voix: String = (0..pistes.len()).map(|j| format!("[a{j}]")).collect();
        filtres.push(format!(
            "{voix}amix=inputs={}:normalize=0:dropout_transition=0,apad[a]",
            pistes.len()
        ));
    }

    let mut args: Vec<String> = ["-hide_banner", "-loglevel", "error", "-y", "-i"]
        .map(String::from)
        .into();
    args.push(source.display().to_string());
    for piste in pistes {
        args.push("-i".into());
        args.push(piste.display().to_string());
    }
    if let Some(logo) = carton.and_then(|c| c.logo.as_ref()) {
        args.push("-i".into());
        args.push(logo.display().to_string());
    }
    if let Some(intro) = rendu.intro_video {
        args.push("-i".into());
        args.push(intro.display().to_string());
    }
    if let Some((outro, _)) = rendu.outro_video {
        args.push("-i".into());
        args.push(outro.display().to_string());
    }
    args.extend([
        "-filter_complex".into(),
        filtres.join(";"),
        "-map".into(),
        "[v]".into(),
    ]);
    if son {
        args.extend(["-map", "[a]", "-c:a", "aac", "-b:a", "128k"].map(String::from));
    }
    args.extend(["-c:v", "libx264", "-preset", "veryfast", "-crf", "20", "-t"].map(String::from));
    args.push(s(plan.duree));
    args.push(sortie.display().to_string());
    crate::hls::ffmpeg(&args)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ch(etape: u64, debut: u64, fin: u64, clic: Option<u64>) -> Chapitre {
        Chapitre {
            etape,
            debut,
            fin,
            clic,
            pause: 0,
        }
    }

    #[test]
    fn une_pause_ralentit_son_etape() {
        // « Ralentis l'étape 1 » : 2 s de plus sur sa dernière image, après sa voix ; l'étape 2 suit d'autant.
        let chapitres = [
            Chapitre {
                pause: 2000,
                ..ch(1, 0, 3000, Some(1500))
            },
            ch(2, 3000, 6000, None),
        ];
        let plan = planifier(&chapitres, &[(Partie::Etape(1), 4000)]);
        // 0,3 + 4 + 0,4 = 4,7 s de parole sur 3 s : 1,7 s tenues, puis la pause.
        assert_eq!(
            plan.morceaux[0],
            Morceau {
                debut: 0,
                fin: 3000,
                avant: 0,
                apres: 3700
            }
        );
        assert_eq!(plan.chapitres[1].debut, 6700);
        assert_eq!(plan.duree, 9700);
    }

    #[test]
    fn la_voix_plus_longue_que_son_chapitre_tient_l_image() {
        // Deux chapitres de 3 s et 4 s ; la voix de l'étape 1 dure 5 s, celle de l'étape 2, 1 s.
        let chapitres = [ch(1, 0, 3000, Some(1500)), ch(2, 3000, 7000, None)];
        let plan = planifier(
            &chapitres,
            &[(Partie::Etape(1), 5000), (Partie::Etape(2), 1000)],
        );
        // 0,3 + 5 + 0,4 = 5,7 s de parole sur 3 s d'images : 2,7 s d'image tenue.
        assert_eq!(
            plan.morceaux[0],
            Morceau {
                debut: 0,
                fin: 3000,
                avant: 0,
                apres: 2700
            }
        );
        assert_eq!(
            plan.morceaux[1],
            Morceau {
                debut: 3000,
                fin: 7000,
                avant: 0,
                apres: 0
            },
            "la voix courte ne change rien"
        );
        assert_eq!(plan.voix, [300, 6000]);
        assert_eq!(
            plan.chapitres,
            [ch(1, 0, 5700, Some(1500)), ch(2, 5700, 9700, None)]
        );
        assert_eq!(plan.duree, 9700);
    }

    #[test]
    fn introduction_sur_la_premiere_image_conclusion_sur_la_derniere() {
        let chapitres = [ch(1, 0, 3000, Some(1000)), ch(2, 3000, 6000, Some(4500))];
        let voix = [
            (Partie::Introduction, 2000),
            (Partie::Etape(1), 1000),
            (Partie::Conclusion, 1500),
        ];
        let plan = planifier(&chapitres, &voix);
        // L'introduction : 2,7 s sur la première image, puis le chapitre 1.
        assert_eq!(
            plan.morceaux[0],
            Morceau {
                debut: 0,
                fin: 3000,
                avant: 2700,
                apres: 0
            }
        );
        // La conclusion : 2,2 s sur la dernière image.
        assert_eq!(
            plan.morceaux[1],
            Morceau {
                debut: 3000,
                fin: 6000,
                avant: 0,
                apres: 2200
            }
        );
        assert_eq!(plan.voix, [300, 3000, 9000]);
        // Le chapitre 1 garde l'introduction ; son clic suit le décalage.
        assert_eq!(
            plan.chapitres,
            [ch(1, 0, 5700, Some(3700)), ch(2, 5700, 10_900, Some(7200))]
        );
        assert_eq!(plan.duree, 10_900);
    }

    #[test]
    fn sans_voix_le_montage_est_la_video() {
        let chapitres = [ch(1, 0, 3000, None), ch(2, 3000, 6000, None)];
        let plan = planifier(&chapitres, &[]);
        assert!(plan.morceaux.iter().all(|m| m.avant == 0 && m.apres == 0));
        assert_eq!(plan.chapitres, chapitres);
        assert_eq!(plan.duree, 6000);
    }

    /// Un vrai ffmpeg : 6 s de mire, une voix de 4 s sur le premier chapitre de 2 s. La vidéo montée dure ce que
    /// le plan dit, et elle a du son.
    #[test]
    fn mire_avec_une_voix() {
        if std::process::Command::new("ffmpeg")
            .arg("-version")
            .output()
            .is_err()
        {
            eprintln!("ffmpeg absent : test sauté (il tourne dans l'image du préparateur)");
            return;
        }
        let dossier = std::env::temp_dir().join(format!("montage-test-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dossier);
        std::fs::create_dir_all(&dossier).unwrap();
        let (source, voix, sortie) = (
            dossier.join("source.mp4"),
            dossier.join("voix.wav"),
            dossier.join("montage.mp4"),
        );
        let lavfi = |entree: &str, fichier: &Path| {
            let mut args: Vec<String> = [
                "-hide_banner",
                "-loglevel",
                "error",
                "-y",
                "-f",
                "lavfi",
                "-i",
                entree,
            ]
            .map(String::from)
            .into();
            if fichier.extension().is_some_and(|e| e == "mp4") {
                args.extend(
                    [
                        "-c:v",
                        "libx264",
                        "-preset",
                        "ultrafast",
                        "-pix_fmt",
                        "yuv420p",
                    ]
                    .map(String::from),
                );
            }
            args.push(fichier.display().to_string());
            crate::hls::ffmpeg(&args).unwrap();
        };
        lavfi("testsrc=size=640x360:rate=25:duration=6", &source);
        lavfi("sine=frequency=440:sample_rate=24000:duration=4", &voix);

        let plan = planifier(
            &[ch(1, 0, 2000, None), ch(2, 2000, 6000, None)],
            &[(Partie::Etape(1), 4000)],
        );
        assert_eq!(plan.duree, 8700, "2 s d'images, 2,7 s tenues, puis 4 s");
        monter(&source, &[voix], None, &plan, &sortie, &Rendu::default()).unwrap();

        let sonde = std::process::Command::new("ffprobe")
            .args([
                "-v",
                "error",
                "-show_entries",
                "format=duration:stream=codec_type",
                "-of",
                "json",
            ])
            .arg(&sortie)
            .output()
            .unwrap();
        let v: serde_json::Value = serde_json::from_slice(&sonde.stdout).unwrap();
        let duree: f64 = v["format"]["duration"].as_str().unwrap().parse().unwrap();
        assert!((8.5..=8.9).contains(&duree), "{duree}");
        let types: Vec<&str> = v["streams"]
            .as_array()
            .unwrap()
            .iter()
            .filter_map(|s| s["codec_type"].as_str())
            .collect();
        assert!(
            types.contains(&"video") && types.contains(&"audio"),
            "{types:?}"
        );

        // Retouches du 23/11 : la voix plus rapide (4 s dites en 3,2 s) et ses phrases incrustées par libass.
        // Le chemin d'un fichier Windows (C:\…) ne passe pas dans un filtre : l'image du préparateur le vérifie.
        if cfg!(unix) {
            let ass = dossier.join("sous_titres.ass");
            let style = crate::sous_titres::Style {
                taille: 44,
                couleur: "#FFFFFF".into(),
                plaque: "dark".into(),
                en_haut: false,
            };
            let cues = crate::sous_titres::phrases("Ouvrez le menu. Puis cliquez.", 300, 3200);
            std::fs::write(&ass, crate::sous_titres::ass(&cues, &style)).unwrap();
            let plan = planifier(
                &[ch(1, 0, 2000, None), ch(2, 2000, 6000, None)],
                &[(Partie::Etape(1), 3200)],
            );
            let rendu = Rendu {
                tempo: Some(1.25),
                sous_titres: Some(&ass),
                ..Rendu::default()
            };
            monter(
                &source,
                &[dossier.join("voix.wav")],
                None,
                &plan,
                &sortie,
                &rendu,
            )
            .unwrap();
        }
        let _ = std::fs::remove_dir_all(&dossier);
    }

    #[test]
    fn le_titre_se_coupe_entre_les_mots() {
        assert_eq!(couper("Saisir une facture"), ["Saisir une facture"]);
        assert_eq!(
            couper("Remplir la page de connexion de la plateforme Agent-Formation"),
            [
                "Remplir la page de connexion de la",
                "plateforme Agent-Formation"
            ]
        );
        let long = couper(&"mot ".repeat(60));
        assert_eq!(long.len(), 3, "trois lignes au plus");
        assert!(long[2].ends_with(" …") && long.iter().all(|l| l.chars().count() <= LIGNE));
    }

    /// Un vrai ffmpeg : l'introduction se dit sur un écran de titre avec un logo. Le début est l'écran clair, plus
    /// la mire ; la suite est la mire ; la durée reste celle du plan.
    #[test]
    fn ecran_de_titre_avec_logo() {
        if std::process::Command::new("ffmpeg")
            .arg("-version")
            .output()
            .is_err()
        {
            eprintln!("ffmpeg absent : test sauté (il tourne dans l'image du préparateur)");
            return;
        }
        let dossier = std::env::temp_dir().join(format!("titre-test-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dossier);
        std::fs::create_dir_all(&dossier).unwrap();
        let (source, voix, logo, sortie) = (
            dossier.join("source.mp4"),
            dossier.join("voix.wav"),
            dossier.join("logo.png"),
            dossier.join("montage.mp4"),
        );
        let ff = |args: &[&str]| {
            crate::hls::ffmpeg(&args.iter().map(|a| a.to_string()).collect::<Vec<_>>()).unwrap()
        };
        let chemin = |p: &Path| p.display().to_string();
        ff(&[
            "-hide_banner",
            "-loglevel",
            "error",
            "-y",
            "-f",
            "lavfi",
            "-i",
            "testsrc=size=640x360:rate=25:duration=4",
            "-c:v",
            "libx264",
            "-preset",
            "ultrafast",
            "-pix_fmt",
            "yuv420p",
            &chemin(&source),
        ]);
        ff(&[
            "-hide_banner",
            "-loglevel",
            "error",
            "-y",
            "-f",
            "lavfi",
            "-i",
            "sine=frequency=440:sample_rate=24000:duration=2",
            &chemin(&voix),
        ]);
        ff(&[
            "-hide_banner",
            "-loglevel",
            "error",
            "-y",
            "-f",
            "lavfi",
            "-i",
            "color=c=red:s=200x100:d=1",
            "-frames:v",
            "1",
            &chemin(&logo),
        ]);
        let ligne = dossier.join("titre_0.txt");
        std::fs::write(&ligne, "Saisir une facture").unwrap();

        let plan = planifier(&[ch(1, 0, 4000, None)], &[(Partie::Introduction, 2000)]);
        let carton = Carton {
            lignes: vec![ligne],
            logo: Some(logo),
        };
        monter(
            &source,
            &[voix],
            Some(&carton),
            &plan,
            &sortie,
            &Rendu::default(),
        )
        .unwrap();

        // Une image au milieu de l'écran de titre : le fond clair domine, et le rouge du logo est là.
        let image = dossier.join("titre.ppm");
        ff(&[
            "-hide_banner",
            "-loglevel",
            "error",
            "-y",
            "-ss",
            "1.0",
            "-i",
            &chemin(&sortie),
            "-frames:v",
            "1",
            &chemin(&image),
        ]);
        let ppm = std::fs::read(&image).unwrap();
        let pixels = &ppm[ppm.len() - 640 * 360 * 3..];
        let clairs = pixels
            .chunks(3)
            .filter(|p| p[0] > 230 && p[1] > 230 && p[2] > 220)
            .count();
        let rouges = pixels
            .chunks(3)
            .filter(|p| p[0] > 200 && p[1] < 60 && p[2] < 60)
            .count();
        assert!(clairs > 640 * 360 / 2, "le fond clair : {clairs}");
        assert!(rouges > 1000, "le logo : {rouges}");
        let sonde = std::process::Command::new("ffprobe")
            .args([
                "-v",
                "error",
                "-show_entries",
                "format=duration",
                "-of",
                "csv=p=0",
            ])
            .arg(&sortie)
            .output()
            .unwrap();
        let duree: f64 = String::from_utf8_lossy(&sonde.stdout)
            .trim()
            .parse()
            .unwrap();
        assert!(
            (plan.duree as f64 / 1000.0 - duree).abs() < 0.2,
            "{duree} pour {}",
            plan.duree
        );
        let _ = std::fs::remove_dir_all(&dossier);
    }
}
