//! Le montage avec la voix off (lot 5, C) : la vidéo filmée, coupée par chapitre ; chaque voix posée au début de
//! son chapitre ; l'image tenue tant que la voix parle plus longtemps que le chapitre. L'introduction se dit sur la
//! première image, la conclusion sur la dernière. Le montage devient une vidéo de plus, puis du HLS comme au lot 4.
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

/// Un chapitre de la vidéo filmée : son étape, ses bornes et son clic, en ms.
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct Chapitre {
    pub etape: u64,
    pub debut: u64,
    pub fin: u64,
    pub clic: Option<u64>,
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
        let mut apres = duree_de(Partie::Etape(c.etape)).map_or(0, |d| parle(d).saturating_sub(longueur));
        let clic = c.clic.map(|k| t + k.saturating_sub(c.debut).min(longueur));
        t += longueur + apres;
        if i + 1 == chapitres.len()
            && let Some(d) = duree_de(Partie::Conclusion)
        {
            place(&mut debuts, Partie::Conclusion, t);
            apres += parle(d);
            t += parle(d);
        }
        morceaux.push(Morceau { debut: c.debut, fin: c.fin, avant, apres });
        sortie.push(Chapitre { etape: c.etape, debut: depart, fin: t, clic });
    }
    Plan { morceaux, voix: debuts, chapitres: sortie, duree: t }
}

/// Le montage par ffmpeg : `source` (la vidéo filmée) et les pistes WAV, dans l'ordre de `plan.voix`.
pub fn monter(source: &Path, pistes: &[PathBuf], plan: &Plan, sortie: &Path) -> Result<(), String> {
    let s = |ms: u64| format!("{:.3}", ms as f64 / 1000.0);
    let mut filtres = Vec::new();
    for (k, m) in plan.morceaux.iter().enumerate() {
        filtres.push(format!(
            "[0:v]trim=start={}:end={},setpts=PTS-STARTPTS,tpad=start_mode=clone:start_duration={}:stop_mode=clone:stop_duration={}[v{k}]",
            s(m.debut),
            s(m.fin),
            s(m.avant),
            s(m.apres)
        ));
    }
    let entrees: String = (0..plan.morceaux.len()).map(|k| format!("[v{k}]")).collect();
    filtres.push(format!("{entrees}concat=n={}:v=1:a=0,format=yuv420p[v]", plan.morceaux.len()));
    for (j, debut) in plan.voix.iter().enumerate() {
        filtres.push(format!("[{}:a]aresample=48000,aformat=channel_layouts=mono,adelay={debut}:all=1[a{j}]", j + 1));
    }
    let son = !pistes.is_empty();
    if son {
        let voix: String = (0..pistes.len()).map(|j| format!("[a{j}]")).collect();
        filtres.push(format!("{voix}amix=inputs={}:normalize=0:dropout_transition=0,apad[a]", pistes.len()));
    }

    let mut args: Vec<String> = ["-hide_banner", "-loglevel", "error", "-y", "-i"].map(String::from).into();
    args.push(source.display().to_string());
    for piste in pistes {
        args.push("-i".into());
        args.push(piste.display().to_string());
    }
    args.extend(["-filter_complex".into(), filtres.join(";"), "-map".into(), "[v]".into()]);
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
        Chapitre { etape, debut, fin, clic }
    }

    #[test]
    fn la_voix_plus_longue_que_son_chapitre_tient_l_image() {
        // Deux chapitres de 3 s et 4 s ; la voix de l'étape 1 dure 5 s, celle de l'étape 2, 1 s.
        let chapitres = [ch(1, 0, 3000, Some(1500)), ch(2, 3000, 7000, None)];
        let plan = planifier(&chapitres, &[(Partie::Etape(1), 5000), (Partie::Etape(2), 1000)]);
        // 0,3 + 5 + 0,4 = 5,7 s de parole sur 3 s d'images : 2,7 s d'image tenue.
        assert_eq!(plan.morceaux[0], Morceau { debut: 0, fin: 3000, avant: 0, apres: 2700 });
        assert_eq!(plan.morceaux[1], Morceau { debut: 3000, fin: 7000, avant: 0, apres: 0 }, "la voix courte ne change rien");
        assert_eq!(plan.voix, [300, 6000]);
        assert_eq!(plan.chapitres, [ch(1, 0, 5700, Some(1500)), ch(2, 5700, 9700, None)]);
        assert_eq!(plan.duree, 9700);
    }

    #[test]
    fn introduction_sur_la_premiere_image_conclusion_sur_la_derniere() {
        let chapitres = [ch(1, 0, 3000, Some(1000)), ch(2, 3000, 6000, Some(4500))];
        let voix = [(Partie::Introduction, 2000), (Partie::Etape(1), 1000), (Partie::Conclusion, 1500)];
        let plan = planifier(&chapitres, &voix);
        // L'introduction : 2,7 s sur la première image, puis le chapitre 1.
        assert_eq!(plan.morceaux[0], Morceau { debut: 0, fin: 3000, avant: 2700, apres: 0 });
        // La conclusion : 2,2 s sur la dernière image.
        assert_eq!(plan.morceaux[1], Morceau { debut: 3000, fin: 6000, avant: 0, apres: 2200 });
        assert_eq!(plan.voix, [300, 3000, 9000]);
        // Le chapitre 1 garde l'introduction ; son clic suit le décalage.
        assert_eq!(plan.chapitres, [ch(1, 0, 5700, Some(3700)), ch(2, 5700, 10_900, Some(7200))]);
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
        if std::process::Command::new("ffmpeg").arg("-version").output().is_err() {
            eprintln!("ffmpeg absent : test sauté (il tourne dans l'image du préparateur)");
            return;
        }
        let dossier = std::env::temp_dir().join(format!("montage-test-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dossier);
        std::fs::create_dir_all(&dossier).unwrap();
        let (source, voix, sortie) = (dossier.join("source.mp4"), dossier.join("voix.wav"), dossier.join("montage.mp4"));
        let lavfi = |entree: &str, fichier: &Path| {
            let mut args: Vec<String> = ["-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", entree].map(String::from).into();
            if fichier.extension().is_some_and(|e| e == "mp4") {
                args.extend(["-c:v", "libx264", "-preset", "ultrafast", "-pix_fmt", "yuv420p"].map(String::from));
            }
            args.push(fichier.display().to_string());
            crate::hls::ffmpeg(&args).unwrap();
        };
        lavfi("testsrc=size=640x360:rate=25:duration=6", &source);
        lavfi("sine=frequency=440:sample_rate=24000:duration=4", &voix);

        let plan = planifier(&[ch(1, 0, 2000, None), ch(2, 2000, 6000, None)], &[(Partie::Etape(1), 4000)]);
        assert_eq!(plan.duree, 8700, "2 s d'images, 2,7 s tenues, puis 4 s");
        monter(&source, &[voix], &plan, &sortie).unwrap();

        let sonde = std::process::Command::new("ffprobe")
            .args(["-v", "error", "-show_entries", "format=duration:stream=codec_type", "-of", "json"])
            .arg(&sortie)
            .output()
            .unwrap();
        let v: serde_json::Value = serde_json::from_slice(&sonde.stdout).unwrap();
        let duree: f64 = v["format"]["duration"].as_str().unwrap().parse().unwrap();
        assert!((8.5..=8.9).contains(&duree), "{duree}");
        let types: Vec<&str> = v["streams"].as_array().unwrap().iter().filter_map(|s| s["codec_type"].as_str()).collect();
        assert!(types.contains(&"video") && types.contains(&"audio"), "{types:?}");
        let _ = std::fs::remove_dir_all(&dossier);
    }
}
