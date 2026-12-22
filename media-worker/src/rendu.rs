//! Le rendu du guide mis en scène (retours d'essai du 10/11) : la plateforme écrit les pages en HTML et CSS, Chromium
//! sans écran les imprime en PDF ou les photographie en PNG, et ffmpeg pose le passage filmé de chaque étape dans sa
//! mise en scène pour une courte animation. Chromium n'ouvre que les adresses que la plateforme a signées.
use std::path::Path;
use std::process::Command;
use std::time::Duration;

use crate::hls::ffmpeg;

/// Le temps qu'une page a pour charger ses images avant d'être imprimée.
const BUDGET_MS: u32 = 15_000;
/// Une animation : le passage de l'étape, jamais plus long.
const ANIMATION_MAX_MS: u64 = 6_000;

/// Une page à rendre : son adresse signée et ce qu'on en fait.
#[derive(Debug, PartialEq)]
pub enum Sortie {
    Pdf,
    Png { largeur: u32, hauteur: u32 },
}

/// Le cadre où le passage filmé se pose dans la mise en scène, en pixels de l'image de fond.
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct Cadre {
    pub x: u32,
    pub y: u32,
    pub largeur: u32,
    pub hauteur: u32,
}

/// Les arguments de Chromium. Rien d'autre que l'adresse donnée : pas d'extension, pas de première exécution, et
/// seuls la plateforme et le stockage répondent.
pub fn arguments_chromium(url: &str, sortie: &Sortie, fichier: &Path, hotes: &[&str]) -> Vec<String> {
    let mut a: Vec<String> = [
        "--headless=new",
        "--no-sandbox",
        "--disable-gpu",
        "--disable-extensions",
        "--no-first-run",
        "--hide-scrollbars",
        "--disable-background-networking",
        "--run-all-compositor-stages-before-draw",
    ]
    .map(String::from)
    .to_vec();
    // Tout autre hôte ne résout nulle part : une page ne peut rien appeler d'autre. « alias=hôte » renvoie un nom
    // vers un hôte : la plateforme s'appelle `app`, une extension que Chrome force toujours en HTTPS.
    let regles: Vec<String> = hotes
        .iter()
        .map(|h| match h.split_once('=') {
            Some((alias, vers)) => format!("MAP {alias} {vers}"),
            None => format!("EXCLUDE {h}"),
        })
        .collect();
    a.push(format!("--host-resolver-rules={}, MAP * ~NOTFOUND", regles.join(", ")));
    a.push(format!("--virtual-time-budget={BUDGET_MS}"));
    match sortie {
        Sortie::Pdf => {
            a.push("--no-pdf-header-footer".into());
            a.push(format!("--print-to-pdf={}", fichier.display()));
        }
        Sortie::Png { largeur, hauteur } => {
            a.push(format!("--window-size={largeur},{hauteur}"));
            a.push("--default-background-color=00000000".into());
            a.push(format!("--screenshot={}", fichier.display()));
        }
    }
    a.push(url.into());
    a
}

/// Imprime ou photographie une page. Un fichier vide ou absent est un échec : rien n'est publié.
pub fn page(chromium: &str, url: &str, sortie: &Sortie, fichier: &Path, hotes: &[&str]) -> Result<(), String> {
    let mut enfant = Command::new(chromium)
        .args(arguments_chromium(url, sortie, fichier, hotes))
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null())
        .spawn()
        .map_err(|e| format!("chromium absent : {e}"))?;
    let fin = std::time::Instant::now() + Duration::from_secs(90);
    loop {
        if let Some(statut) = enfant.try_wait().map_err(|e| e.to_string())? {
            let plein = std::fs::metadata(fichier).is_ok_and(|m| m.len() > 0);
            return match (statut.success(), plein) {
                (true, true) => Ok(()),
                _ => Err(format!("chromium n'a pas rendu {}", fichier.file_name().unwrap_or_default().to_string_lossy())),
            };
        }
        if std::time::Instant::now() > fin {
            let _ = enfant.kill();
            return Err("chromium ne répond pas".into());
        }
        std::thread::sleep(Duration::from_millis(100));
    }
}

/// Le filtre ffmpeg de l'animation : le passage filmé, à l'échelle du cadre, arrondi par le masque, posé sur le fond.
pub fn filtre_animation(cadre: Cadre) -> String {
    format!(
        "[1:v]setpts=PTS-STARTPTS,scale={w}:{h}:force_original_aspect_ratio=increase,crop={w}:{h},format=yuva420p[film];\
         [2:v]scale={w}:{h},format=gray[masque];\
         [film][masque]alphamerge[arrondi];\
         [0:v][arrondi]overlay={x}:{y}:shortest=1,scale=1280:-2,format=yuv420p[sortie]",
        w = cadre.largeur,
        h = cadre.hauteur,
        x = cadre.x,
        y = cadre.y,
    )
}

/// L'animation d'une étape : de `debut` à `fin` dans la vidéo filmée, 6 s au plus, en MP4 lisible partout.
pub fn animation(source: &Path, (debut, fin): (u64, u64), fond: &Path, masque: &Path, cadre: Cadre, sortie: &Path) -> Result<(), String> {
    let duree = fin.saturating_sub(debut).clamp(500, ANIMATION_MAX_MS);
    let s = |ms: u64| format!("{:.3}", ms as f64 / 1000.0);
    let args = [
        "-hide_banner".into(),
        "-loglevel".into(),
        "error".into(),
        "-y".into(),
        "-loop".into(),
        "1".into(),
        "-i".into(),
        fond.display().to_string(),
        "-ss".into(),
        s(debut),
        "-t".into(),
        s(duree),
        "-i".into(),
        source.display().to_string(),
        "-loop".into(),
        "1".into(),
        "-i".into(),
        masque.display().to_string(),
        "-filter_complex".into(),
        filtre_animation(cadre),
        "-map".into(),
        "[sortie]".into(),
        "-an".into(),
        "-t".into(),
        s(duree),
        "-c:v".into(),
        "libx264".into(),
        "-preset".into(),
        "veryfast".into(),
        "-crf".into(),
        "23".into(),
        "-movflags".into(),
        "+faststart".into(),
        sortie.display().to_string(),
    ];
    ffmpeg(&args)?;
    if std::fs::metadata(sortie).is_ok_and(|m| m.len() > 0) { Ok(()) } else { Err("animation vide".into()) }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::path::PathBuf;

    #[test]
    fn chromium_n_ouvre_que_la_page_et_ne_parle_qu_a_la_plateforme() {
        let a = arguments_chromium("http://app:8080/render/x", &Sortie::Pdf, Path::new("/w/guide.pdf"), &["app", "storage"]);
        assert!(a.contains(&"--print-to-pdf=/w/guide.pdf".to_string()) && a.contains(&"--no-pdf-header-footer".to_string()));
        assert!(a.contains(&"--host-resolver-rules=EXCLUDE app, EXCLUDE storage, MAP * ~NOTFOUND".to_string()));
        let alias = arguments_chromium("u", &Sortie::Pdf, Path::new("x"), &["plateforme.interne=app", "storage"]);
        assert!(alias.contains(&"--host-resolver-rules=MAP plateforme.interne app, EXCLUDE storage, MAP * ~NOTFOUND".to_string()));
        assert_eq!(a.last().unwrap(), "http://app:8080/render/x", "l'adresse en dernier, jamais une option");
        let p = arguments_chromium("u", &Sortie::Png { largeur: 1600, hauteur: 1000 }, Path::new("/w/e.png"), &["app"]);
        assert!(p.contains(&"--window-size=1600,1000".to_string()) && p.contains(&"--screenshot=/w/e.png".to_string()));
        assert!(!p.iter().any(|x| x.starts_with("--print-to-pdf")));
    }

    #[test]
    fn un_chromium_absent_est_un_echec_net() {
        let e = page("chromium-absent-de-ce-poste", "u", &Sortie::Pdf, Path::new("x.pdf"), &[]).unwrap_err();
        assert!(e.contains("chromium absent"), "{e}");
    }

    #[test]
    fn le_film_se_pose_dans_son_cadre() {
        let f = filtre_animation(Cadre { x: 100, y: 80, largeur: 1200, hauteur: 750 });
        assert!(f.contains("scale=1200:750") && f.contains("overlay=100:80") && f.contains("alphamerge"));
    }

    /// Un vrai ffmpeg, comme pour le HLS : un fond, un masque et une vidéo de couleur donnent une animation.
    #[test]
    fn une_animation_reelle() {
        let d = std::env::temp_dir().join(format!("rendu-{}", std::process::id()));
        std::fs::create_dir_all(&d).unwrap();
        let image = |args: &str, sortie: &PathBuf| {
            let mut a: Vec<String> = ["-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i"].map(String::from).to_vec();
            a.push(args.into());
            a.extend(["-frames:v", "1"].map(String::from));
            a.push(sortie.display().to_string());
            ffmpeg(&a)
        };
        let (fond, masque, source, sortie) = (d.join("fond.png"), d.join("masque.png"), d.join("source.mp4"), d.join("a.mp4"));
        if image("color=c=0x1d4b3e:s=1600x1000", &fond).is_err() {
            return; // Pas de ffmpeg sur ce poste : l'image Docker le teste.
        }
        image("color=c=white:s=1200x750", &masque).unwrap();
        let mut a: Vec<String> = ["-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", "testsrc=s=1920x1080:d=3", "-pix_fmt", "yuv420p"].map(String::from).to_vec();
        a.push(source.display().to_string());
        ffmpeg(&a).unwrap();
        animation(&source, (500, 2500), &fond, &masque, Cadre { x: 200, y: 125, largeur: 1200, hauteur: 750 }, &sortie).unwrap();
        assert!(std::fs::metadata(&sortie).unwrap().len() > 1000);
        let _ = std::fs::remove_dir_all(&d);
    }
}
