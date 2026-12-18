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

/// Comment l'audio terrain de la vidéo d'origine est mixé avec la voix off (Étape 3 Vision Vidéo).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Default)]
pub enum ModeAudio {
    /// Remplace l'audio d'origine par la voix off (défaut tutoriels desktop sans piste terrain).
    #[default]
    ReplaceWithVoiceover,
    /// Conserve l'audio d'origine synchronisé par chapitre, atténué sous la voix off et remonté
    /// sur les repères sonores critiques (clic mécanique, moteur, bip, hésitation).
    DuckOriginalUnderVoiceover,
    /// Conserve uniquement l'audio d'origine synchronisé par chapitre (aucune voix off de synthèse).
    KeepOriginalOnly,
}

#[derive(Clone, Debug)]
pub struct MixAudio {
    pub mode: ModeAudio,
    pub duck_gain: f64,
    pub idle_gain: f64,
    pub highlight_gain: f64,
    /// Fenêtres (debut_ms, fin_ms) sur la vidéo SOURCE à mettre en avant (clic mécanique, bip, moteur).
    pub highlights: Vec<(u64, u64)>,
    /// Numéros d'étapes où le son terrain doit rester particulièrement audible.
    pub keep_original_steps: Vec<u64>,
    /// Fenêtres (debut_ms, fin_ms) de parole de la voix off sur la timeline MONTÉE.
    pub voice_windows: Vec<(u64, u64)>,
}

impl Default for MixAudio {
    fn default() -> Self {
        Self {
            mode: ModeAudio::ReplaceWithVoiceover,
            duck_gain: 0.18,
            idle_gain: 0.65,
            highlight_gain: 0.95,
            highlights: Vec::new(),
            keep_original_steps: Vec::new(),
            voice_windows: Vec::new(),
        }
    }
}

/// Projette les repères sonores de la vidéo source (et les étapes `keep_original_audio`) sur la timeline MONTÉE,
/// en fusionnant les fenêtres qui se chevauchent ou se suivent à moins de 150 ms.
pub fn fenetres_montees(
    plan: &Plan,
    highlights: &[(u64, u64)],
    keep_steps: &[u64],
) -> Vec<(u64, u64)> {
    let mut brut: Vec<(u64, u64)> = Vec::new();
    for (k, m) in plan.morceaux.iter().enumerate() {
        let Some(ch) = plan.chapitres.get(k) else {
            continue;
        };
        if m.fin <= m.debut {
            continue;
        }
        let base = ch.debut + m.avant;
        let len = m.fin - m.debut;
        if keep_steps.contains(&ch.etape) {
            brut.push((base, base + len));
        }
        for &(hs, he) in highlights {
            let h_debut = hs.saturating_sub(150);
            let h_fin = he.max(hs.saturating_add(300)).saturating_add(250);
            let inter_debut = h_debut.max(m.debut);
            let inter_fin = h_fin.min(m.fin);
            if inter_fin > inter_debut {
                brut.push((base + (inter_debut - m.debut), base + (inter_fin - m.debut)));
            }
        }
    }
    brut.sort_unstable();
    let mut fusion: Vec<(u64, u64)> = Vec::new();
    for (d, f) in brut {
        if let Some(dernier) = fusion.last_mut()
            && d <= dernier.1.saturating_add(150)
        {
            dernier.1 = dernier.1.max(f);
        } else {
            fusion.push((d, f));
        }
    }
    fusion.truncate(24);
    fusion
}

/// Construit l'expression FFmpeg `volume='...':eval=frame` pour le ducking/boost dynamique de l'audio terrain.
pub fn expression_volume(mix: &MixAudio, boost_windows: &[(u64, u64)]) -> String {
    if mix.mode == ModeAudio::KeepOriginalOnly {
        return "1.00".into();
    }
    let duck = mix.duck_gain.clamp(0.05, 0.85);
    let idle = mix.idle_gain.clamp(0.15, 1.0);
    let hi = mix.highlight_gain.clamp(0.30, 1.25);

    let to_cond = |wins: &[(u64, u64)]| -> Option<String> {
        let terms: Vec<String> = wins
            .iter()
            .filter(|(d, f)| f > d)
            .take(24)
            .map(|(d, f)| format!("between(t,{:.3},{:.3})", *d as f64 / 1000.0, *f as f64 / 1000.0))
            .collect();
        if terms.is_empty() {
            None
        } else {
            Some(terms.join("+"))
        }
    };

    let boost_cond = to_cond(boost_windows);
    let voice_cond = to_cond(&mix.voice_windows);

    match (boost_cond, voice_cond) {
        (Some(b), Some(v)) => format!("if(gt({b},0),{hi:.2},if(gt({v},0),{duck:.2},{idle:.2}))"),
        (Some(b), None) => format!("if(gt({b},0),{hi:.2},{idle:.2})"),
        (None, Some(v)) => format!("if(gt({v},0),{duck:.2},{idle:.2})"),
        (None, None) => format!("{idle:.2}"),
    }
}

/// Le montage par ffmpeg : `source` (la vidéo filmée) et les pistes WAV, dans l'ordre de `plan.voix`.
/// Les réglages du montage hors du plan : le rythme de la voix (1 : tel quel), les sous-titres à incruster (ASS),
/// les scènes animées HyperFrames d'intro / fin, et le mixage audio terrain (`mix_audio`).
#[derive(Default)]
pub struct Rendu<'a> {
    pub tempo: Option<f64>,
    pub sous_titres: Option<&'a Path>,
    pub intro_video: Option<&'a Path>,
    pub outro_video: Option<(&'a Path, u64)>,
    pub mix_audio: Option<&'a MixAudio>,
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
            // L'écran d'intro animé HyperFrames, mis à la taille et à la cadence (30 ips) de la sortie.
            filtres.push(format!("{morceau},split[f0][ref_in]"));
            filtres.push(format!(
                "[{idx_intro}:v][ref_in]scale2ref=w=iw:h=ih[in_s][ref_in_d];[ref_in_d]nullsink;[in_s]fps=30,trim=duration={a},tpad=stop_mode=clone:stop_duration={a},trim=duration={a},setpts=PTS-STARTPTS,setsar=1[t0]",
                a = s(m.avant)
            ));
            filtres.push(format!(
                "[f0]fps=30,tpad=stop_mode=clone:stop_duration={},setpts=PTS-STARTPTS,setsar=1[m0]",
                s(apres_film)
            ));
            segments.push("[t0]");
            segments.push("[m0]");
        } else if let Some(c) = carton.filter(|_| k == 0 && m.avant > 0) {
            // L'écran de titre statique (repli si HyperFrames est absent) : fond clair, titre et logo.
            filtres.push(format!("{morceau},split[f0][g0]"));
            let ecran = format!(
                "[g0]trim=end_frame=1,{},fps=30,tpad=stop_mode=clone:stop_duration={a},trim=duration={a},setpts=PTS-STARTPTS,setsar=1",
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
                "[f0]fps=30,tpad=stop_mode=clone:stop_duration={},setpts=PTS-STARTPTS,setsar=1[m0]",
                s(apres_film)
            ));
            segments.push("[t0]");
            segments.push("[m0]");
        } else {
            filtres.push(format!(
                "{morceau},fps=30,tpad=start_mode=clone:start_duration={}:stop_mode=clone:stop_duration={},setpts=PTS-STARTPTS,setsar=1[m{k}]",
                s(m.avant),
                s(apres_film)
            ));
            segments.push(if k == 0 { "[m0]" } else { "" });
        }

        if let Some(d_outro) = avec_outro {
            filtres.push(format!(
                "[{idx_outro}:v][0:v]scale2ref=w=iw:h=ih[out_s][ref_out_d];[ref_out_d]nullsink;[out_s]fps=30,trim=duration={d},tpad=stop_mode=clone:stop_duration={d},trim=duration={d},setpts=PTS-STARTPTS,setsar=1[o{k}]",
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
        "{entrees}concat=n={}:v=1:a=0,fps=30,format=yuv420p{}[v]",
        plan.morceaux.len(),
        rendu.sous_titres.map_or(String::new(), |f| format!(
            ",subtitles=filename={}",
            f.display()
        )),
    ));
    let garder_source = rendu
        .mix_audio
        .is_some_and(|m| m.mode != ModeAudio::ReplaceWithVoiceover)
        && crate::hls::a_du_son(source);
    let a_voix = !pistes.is_empty()
        && !rendu
            .mix_audio
            .is_some_and(|m| m.mode == ModeAudio::KeepOriginalOnly);

    if garder_source {
        for (k, m) in plan.morceaux.iter().enumerate() {
            let len_ms = m.fin.saturating_sub(m.debut);
            let mut segs: Vec<String> = Vec::new();
            if m.avant > 0 {
                filtres.push(format!(
                    "aevalsrc=0:channel_layout=mono:sample_rate=48000:duration={}[oab{k}]",
                    s(m.avant)
                ));
                segs.push(format!("[oab{k}]"));
            }
            if len_ms > 0 {
                filtres.push(format!(
                    "[0:a]atrim=start={}:end={},asetpts=PTS-STARTPTS,aresample=48000,aformat=channel_layouts=mono,apad,atrim=0:{}[oam{k}]",
                    s(m.debut),
                    s(m.fin),
                    s(len_ms)
                ));
                segs.push(format!("[oam{k}]"));
            }
            if m.apres > 0 {
                filtres.push(format!(
                    "aevalsrc=0:channel_layout=mono:sample_rate=48000:duration={}[oae{k}]",
                    s(m.apres)
                ));
                segs.push(format!("[oae{k}]"));
            }
            if segs.len() > 1 {
                filtres.push(format!(
                    "{}concat=n={}:v=0:a=1[oa{k}]",
                    segs.concat(),
                    segs.len()
                ));
            } else if let Some(seul) = segs.first() {
                filtres.push(format!("{seul}anull[oa{k}]"));
            } else {
                filtres.push(format!(
                    "aevalsrc=0:channel_layout=mono:sample_rate=48000:duration=0.050[oa{k}]"
                ));
            }
        }
        if plan.morceaux.len() > 1 {
            let oa_all: String = (0..plan.morceaux.len()).map(|k| format!("[oa{k}]")).collect();
            filtres.push(format!(
                "{oa_all}concat=n={}:v=0:a=1[orig_raw]",
                plan.morceaux.len()
            ));
        } else {
            filtres.push("[oa0]anull[orig_raw]".into());
        }
    }

    if a_voix {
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
    }

    let son = a_voix || garder_source;
    match (a_voix, garder_source) {
        (true, false) => {
            let voix: String = (0..pistes.len()).map(|j| format!("[a{j}]")).collect();
            filtres.push(format!(
                "{voix}amix=inputs={}:normalize=0:dropout_transition=0,apad[a]",
                pistes.len()
            ));
        }
        (false, true) => {
            filtres.push("[orig_raw]volume=1.0,apad[a]".into());
        }
        (true, true) => {
            let voix: String = (0..pistes.len()).map(|j| format!("[a{j}]")).collect();
            filtres.push(format!(
                "{voix}amix=inputs={}:normalize=0:dropout_transition=0[voix_mix]",
                pistes.len()
            ));
            let mix = rendu.mix_audio.expect("mix_audio présent si garder_source");
            let boost_windows = fenetres_montees(plan, &mix.highlights, &mix.keep_original_steps);
            let expr = expression_volume(mix, &boost_windows);
            filtres.push(format!(
                "[orig_raw]volume='{expr}':eval=frame[orig_ducked]"
            ));
            filtres.push(
                "[voix_mix][orig_ducked]amix=inputs=2:duration=longest:normalize=0:dropout_transition=0,alimiter=limit=0.95,apad[a]".into(),
            );
        }
        (false, false) => {}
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

    #[test]
    fn fenetres_sonores_projetees_sur_la_timeline_montee() {
        // Intro 2 s (avant = 2000), étape 1 [0..3000] avec clic mécanique à [1500..1700], étape 2 [3000..6000].
        let chapitres = [ch(1, 0, 3000, Some(1500)), ch(2, 3000, 6000, Some(4500))];
        let plan = planifier(&chapitres, &[(Partie::Introduction, 1300)]);
        // Intro dure 300 + 1300 + 400 = 2000 ms => étape 1 vidéo démarre à 2000 ms, étape 2 à 5000 ms.
        // Clic [1500..1700] -> fenêtre min 300 ms [1500..1800] + marge [-150, +250] => [1350..2050] -> monté [3350..4050].
        let wins = fenetres_montees(&plan, &[(1500, 1700)], &[2]);
        assert_eq!(wins, vec![(3350, 4050), (5000, 8000)]);
        let mix = MixAudio {
            mode: ModeAudio::DuckOriginalUnderVoiceover,
            voice_windows: vec![(300, 1600), (2300, 4200)],
            ..MixAudio::default()
        };
        let expr = expression_volume(&mix, &wins);
        assert!(expr.contains("between(t,3.350,4.050)"));
        assert!(expr.contains("0.95"));
        assert!(expr.contains("0.18"));
        assert!(expr.contains("0.65"));
    }

    #[test]
    fn montage_ducking_audio_terrain_conserve_le_son_source() {
        if std::process::Command::new("ffmpeg")
            .arg("-version")
            .output()
            .is_err()
        {
            return;
        }
        let dossier = std::env::temp_dir().join(format!(
            "demobox-test-duck-{}",
            std::process::id()
        ));
        let _ = std::fs::remove_dir_all(&dossier);
        std::fs::create_dir_all(&dossier).unwrap();
        let chemin = |p: &Path| p.display().to_string();
        let ff = |args: &[&str]| {
            crate::hls::ffmpeg(&args.iter().map(|s| s.to_string()).collect::<Vec<_>>()).unwrap();
        };

        // Source 4 s avec bip terrain 1000 Hz.
        let source = dossier.join("source.mp4");
        ff(&[
            "-hide_banner", "-loglevel", "error", "-y",
            "-f", "lavfi", "-i", "testsrc=duration=4:size=320x180:rate=25",
            "-f", "lavfi", "-i", "sine=frequency=1000:duration=4",
            "-c:v", "libx264", "-pix_fmt", "yuv420p", "-c:a", "aac", "-shortest",
            &chemin(&source),
        ]);
        // Voix off 1,5 s (440 Hz).
        let voix = dossier.join("voix.wav");
        ff(&[
            "-hide_banner", "-loglevel", "error", "-y",
            "-f", "lavfi", "-i", "sine=frequency=440:duration=1.5",
            &chemin(&voix),
        ]);
        let chapitres = [ch(1, 0, 2000, Some(1000)), ch(2, 2000, 4000, Some(3000))];
        let plan = planifier(&chapitres, &[(Partie::Etape(1), 1500)]);
        let mix = MixAudio {
            mode: ModeAudio::DuckOriginalUnderVoiceover,
            highlights: vec![(2800, 3200)],
            keep_original_steps: vec![2],
            voice_windows: vec![(plan.voix[0], plan.voix[0] + 1500)],
            ..MixAudio::default()
        };
        let sortie = dossier.join("montage_duck.mp4");
        monter(
            &source,
            &[voix],
            None,
            &plan,
            &sortie,
            &Rendu {
                mix_audio: Some(&mix),
                ..Rendu::default()
            },
        )
        .unwrap();
        assert!(crate::hls::a_du_son(&sortie), "la vidéo montée doit avoir une piste audio");

        // Mode keep_original_only sans aucune piste voix off : l'audio terrain seul est conservé.
        let plan_orig = planifier(&chapitres, &[]);
        let mix_orig = MixAudio {
            mode: ModeAudio::KeepOriginalOnly,
            ..MixAudio::default()
        };
        let sortie_orig = dossier.join("montage_orig.mp4");
        monter(
            &source,
            &[],
            None,
            &plan_orig,
            &sortie_orig,
            &Rendu {
                mix_audio: Some(&mix_orig),
                ..Rendu::default()
            },
        )
        .unwrap();
        assert!(crate::hls::a_du_son(&sortie_orig), "keep_original_only doit garder l'audio d'origine");

        // Régression cadences mixtes : source 25 ips + intro/outro HyperFrames 30 ips + ducking audio.
        let intro_30 = dossier.join("intro30.mp4");
        let outro_30 = dossier.join("outro30.mp4");
        ff(&[
            "-hide_banner", "-loglevel", "error", "-y",
            "-f", "lavfi", "-i", "color=c=white:duration=2:size=320x180:rate=30",
            "-c:v", "libx264", "-pix_fmt", "yuv420p", &chemin(&intro_30),
        ]);
        ff(&[
            "-hide_banner", "-loglevel", "error", "-y",
            "-f", "lavfi", "-i", "color=c=white:duration=2:size=320x180:rate=30",
            "-c:v", "libx264", "-pix_fmt", "yuv420p", &chemin(&outro_30),
        ]);
        let voix_in = dossier.join("v_in.wav");
        let voix_s1 = dossier.join("v_s1.wav");
        let voix_out = dossier.join("v_out.wav");
        ff(&["-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", "sine=frequency=440:duration=1.3", &chemin(&voix_in)]);
        ff(&["-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", "sine=frequency=520:duration=3.5", &chemin(&voix_s1)]);
        ff(&["-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", "sine=frequency=440:duration=1.3", &chemin(&voix_out)]);
        let plan_mix = planifier(
            &chapitres,
            &[(Partie::Introduction, 1300), (Partie::Etape(1), 3500), (Partie::Conclusion, 1300)],
        );
        let mix_30 = MixAudio {
            mode: ModeAudio::DuckOriginalUnderVoiceover,
            highlights: vec![(1000, 1600)],
            voice_windows: vec![
                (plan_mix.voix[0], plan_mix.voix[0] + 1300),
                (plan_mix.voix[1], plan_mix.voix[1] + 3500),
                (plan_mix.voix[2], plan_mix.voix[2] + 1300),
            ],
            ..MixAudio::default()
        };
        let sortie_mix = dossier.join("montage_mix_fps.mp4");
        monter(
            &source,
            &[voix_in, voix_s1, voix_out],
            None,
            &plan_mix,
            &sortie_mix,
            &Rendu {
                intro_video: Some(intro_30.as_path()),
                outro_video: Some((outro_30.as_path(), 2000)),
                mix_audio: Some(&mix_30),
                ..Rendu::default()
            },
        )
        .unwrap();
        assert!(crate::hls::a_du_son(&sortie_mix), "montage 25/30 ips doit aboutir avec audio");
        let (_, _, duree_mix_ms) = crate::hls::sonder(&sortie_mix).unwrap();
        assert!(
            duree_mix_ms.abs_diff(plan_mix.duree) <= 350,
            "tpad doit préserver les maintiens d'image sur FFmpeg 7 (attendu ~{} ms, obtenu {} ms)",
            plan_mix.duree,
            duree_mix_ms
        );
        let _ = std::fs::remove_dir_all(&dossier);
    }
}
