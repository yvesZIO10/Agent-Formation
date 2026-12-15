//! ffmpeg, une vidéo à la fois : les rendus HLS chiffrés, l'image d'aperçu, une miniature par chapitre.
use std::fs;
use std::path::Path;
use std::process::Command;

/// Les hauteurs du brief ; une source plus petite n'est jamais agrandie.
const HAUTEURS: [u32; 3] = [1080, 720, 360];
const SEGMENT_S: u32 = 4;

pub struct Rendu {
    pub playlist: String,
    pub hauteur: u32,
    pub largeur: u32,
    pub debit: u64,
}

pub struct Fait {
    pub rendus: Vec<Rendu>,
    pub apercu: Option<String>,
    pub miniatures: Vec<(u64, String)>,
    /// L'image de chaque étape pour le guide écrit (lot 5, D) : la vidéo à l'instant du clic, zoom compris.
    pub guide: Vec<(u64, String)>,
    pub duree_ms: u64,
    pub fichiers: Vec<String>,
    pub cle: [u8; 16],
}

/// Les hauteurs à produire pour une source : celles du brief qui ne dépassent pas la source, ou la source seule.
pub fn hauteurs(source: u32) -> Vec<u32> {
    let retenues: Vec<u32> = HAUTEURS.into_iter().filter(|&h| h <= source).collect();
    if retenues.is_empty() {
        vec![source - source % 2]
    } else {
        retenues
    }
}

/// Le débit d'un rendu, d'après la taille de ses segments : ce que le lecteur lit pour choisir la qualité.
pub fn debit(octets: u64, duree_ms: u64) -> u64 {
    (octets * 8 * 1000).checked_div(duree_ms).unwrap_or(0)
}

/// `prefixe` : devant chaque nom de fichier, pour qu'un montage n'écrase jamais la version qu'on lit encore.
/// `chapitres` : l'étape, son début et l'instant de son image du guide, en ms.
pub fn preparer(
    source: &Path,
    sortie: &Path,
    chapitres: &[(u64, u64, u64)],
    prefixe: &str,
) -> Result<Fait, String> {
    let (largeur, hauteur, duree_ms) = sonder(source)?;
    let cle: [u8; 16] = crate::aleatoire().map_err(|e| e.to_string())?;
    let iv: [u8; 16] = crate::aleatoire().map_err(|e| e.to_string())?;
    // La clé reste hors du dossier envoyé ; l'URI écrite dans les listes est remplacée par la plateforme.
    let travail = sortie.parent().ok_or("dossier invalide")?;
    let fichier_cle = travail.join("segments.key");
    fs::write(&fichier_cle, cle).map_err(|e| e.to_string())?;
    let info = travail.join("segments.keyinfo");
    let hex: String = iv.iter().map(|o| format!("{o:02x}")).collect();
    fs::write(&info, format!("key\n{}\n{hex}\n", fichier_cle.display()))
        .map_err(|e| e.to_string())?;
    let audio = a_du_son(source);

    let mut rendus = Vec::new();
    for h in hauteurs(hauteur) {
        let playlist = format!("{prefixe}{h}p.m3u8");
        let mut args: Vec<String> = vec![
            "-hide_banner".into(),
            "-loglevel".into(),
            "error".into(),
            "-y".into(),
            "-i".into(),
        ];
        args.push(source.display().to_string());
        args.extend(["-map".into(), "0:v:0".into()]);
        if audio {
            args.extend([
                "-map".into(),
                "0:a:0".into(),
                "-c:a".into(),
                "aac".into(),
                "-b:a".into(),
                "128k".into(),
            ]);
        }
        args.extend(
            [
                "-vf",
                &format!("scale=-2:{h}"),
                "-c:v",
                "libx264",
                "-preset",
                "veryfast",
                "-crf",
                "23",
                "-profile:v",
                "main",
                "-pix_fmt",
                "yuv420p",
                "-force_key_frames",
                &format!("expr:gte(t,n_forced*{SEGMENT_S})"),
                "-f",
                "hls",
                "-hls_time",
                &SEGMENT_S.to_string(),
                "-hls_playlist_type",
                "vod",
                "-hls_key_info_file",
                &info.display().to_string(),
                "-hls_segment_filename",
                &sortie
                    .join(format!("{prefixe}{h}p_%04d.ts"))
                    .display()
                    .to_string(),
                &sortie.join(&playlist).display().to_string(),
            ]
            .map(String::from),
        );
        ffmpeg(&args)?;
        let octets: u64 = fs::read_dir(sortie)
            .map_err(|e| e.to_string())?
            .filter_map(Result::ok)
            .filter(|f| {
                f.file_name()
                    .to_string_lossy()
                    .starts_with(&format!("{prefixe}{h}p_"))
            })
            .filter_map(|f| f.metadata().ok().map(|m| m.len()))
            .sum();
        let largeur_rendu =
            ((u64::from(largeur) * u64::from(h) / u64::from(hauteur.max(1))) as u32) & !1;
        rendus.push(Rendu {
            playlist,
            hauteur: h,
            largeur: largeur_rendu,
            debit: debit(octets, duree_ms),
        });
    }

    let image = |a_ms: u64, nom: &str, echelle: &str| -> Option<String> {
        let a = format!("{:.3}", a_ms as f64 / 1000.0);
        let args = [
            "-hide_banner",
            "-loglevel",
            "error",
            "-y",
            "-ss",
            &a,
            "-i",
            &source.display().to_string(),
            "-frames:v",
            "1",
            "-vf",
            echelle,
            "-q:v",
            "4",
            &sortie.join(nom).display().to_string(),
        ]
        .map(String::from);
        ffmpeg(&args)
            .ok()
            .filter(|_| sortie.join(nom).exists())
            .map(|_| nom.to_string())
    };
    let hauteur_max = |h: u32| format!("scale=-2:{}", h.min(hauteur));
    let apercu = image(
        (duree_ms / 2).min(1000),
        &format!("{prefixe}poster.jpg"),
        &hauteur_max(720),
    );
    let dernier = duree_ms.saturating_sub(100);
    let miniatures: Vec<(u64, String)> = chapitres
        .iter()
        .filter_map(|&(etape, debut, _)| {
            image(
                (debut + 500).min(dernier),
                &format!("{prefixe}thumb_{etape}.jpg"),
                &hauteur_max(180),
            )
            .map(|n| (etape, n))
        })
        .collect();
    // 1280 px de large au plus : assez pour lire l'écran dans le PDF.
    let guide: Vec<(u64, String)> = chapitres
        .iter()
        .filter_map(|&(etape, _, a)| {
            image(
                a.min(dernier),
                &format!("{prefixe}guide_{etape}.jpg"),
                "scale='min(1280,iw)':-2",
            )
            .map(|n| (etape, n))
        })
        .collect();

    let mut fichiers: Vec<String> = fs::read_dir(sortie)
        .map_err(|e| e.to_string())?
        .filter_map(Result::ok)
        .map(|f| f.file_name().to_string_lossy().into_owned())
        .collect();
    fichiers.sort();
    Ok(Fait {
        rendus,
        apercu,
        miniatures,
        guide,
        duree_ms,
        fichiers,
        cle,
    })
}

pub fn sonder(source: &Path) -> Result<(u32, u32, u64), String> {
    let sortie = Command::new("ffprobe")
        .args([
            "-v",
            "error",
            "-select_streams",
            "v:0",
            "-show_entries",
            "stream=width,height:format=duration",
            "-of",
            "json",
        ])
        .arg(source)
        .output()
        .map_err(|e| format!("ffprobe absent : {e}"))?;
    let v: serde_json::Value =
        serde_json::from_slice(&sortie.stdout).map_err(|_| "ffprobe : vidéo illisible")?;
    let flux = &v["streams"][0];
    let (largeur, hauteur) = (
        flux["width"].as_u64().unwrap_or(0) as u32,
        flux["height"].as_u64().unwrap_or(0) as u32,
    );
    let duree = v["format"]["duration"]
        .as_str()
        .and_then(|d| d.parse::<f64>().ok())
        .unwrap_or(0.0);
    if largeur == 0 || hauteur == 0 || duree <= 0.0 {
        return Err("la source n'a pas d'image lisible".into());
    }
    Ok((largeur, hauteur, (duree * 1000.0).round() as u64))
}

pub fn a_du_son(source: &Path) -> bool {
    Command::new("ffprobe")
        .args([
            "-v",
            "error",
            "-select_streams",
            "a",
            "-show_entries",
            "stream=index",
            "-of",
            "csv=p=0",
        ])
        .arg(source)
        .output()
        .is_ok_and(|s| !s.stdout.is_empty())
}

pub fn ffmpeg(args: &[String]) -> Result<(), String> {
    let sortie = Command::new("ffmpeg")
        .args(args)
        .output()
        .map_err(|e| format!("ffmpeg absent : {e}"))?;
    if sortie.status.success() {
        Ok(())
    } else {
        let erreur = String::from_utf8_lossy(&sortie.stderr);
        Err(format!(
            "ffmpeg : {}",
            erreur
                .lines()
                .last()
                .unwrap_or("échec")
                .chars()
                .take(200)
                .collect::<String>()
        ))
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::path::PathBuf;

    #[test]
    fn jamais_plus_grand_que_la_source() {
        assert_eq!(hauteurs(1080), [1080, 720, 360]);
        assert_eq!(hauteurs(1440), [1080, 720, 360]);
        assert_eq!(hauteurs(800), [720, 360]);
        assert_eq!(
            hauteurs(241),
            [240],
            "une source minuscule reste telle quelle, en hauteur paire"
        );
    }

    #[test]
    fn debit_d_apres_les_segments() {
        assert_eq!(debit(1_000_000, 8000), 1_000_000);
        assert_eq!(debit(5, 0), 0);
    }

    /// Un vrai ffmpeg sur 10 s de mire : trois rendus, des segments chiffrés illisibles sans la clé, l'aperçu.
    #[test]
    fn mire_de_dix_secondes() {
        if Command::new("ffmpeg").arg("-version").output().is_err() {
            eprintln!("ffmpeg absent : test sauté (il tourne dans l'image du préparateur)");
            return;
        }
        let dossier =
            std::env::temp_dir().join(format!("media-worker-test-{}", std::process::id()));
        let _ = fs::remove_dir_all(&dossier);
        let sortie = dossier.join("hls");
        fs::create_dir_all(&sortie).unwrap();
        let source = dossier.join("source.mp4");
        let args = [
            "-hide_banner",
            "-loglevel",
            "error",
            "-f",
            "lavfi",
            "-i",
            "testsrc=size=1920x1080:rate=25:duration=10",
            "-f",
            "lavfi",
            "-i",
            "sine=frequency=440:duration=10",
            "-c:v",
            "libx264",
            "-preset",
            "ultrafast",
            "-c:a",
            "aac",
            "-shortest",
            &source.display().to_string(),
        ]
        .map(String::from);
        ffmpeg(&args).unwrap();

        let fait = preparer(&source, &sortie, &[(1, 0, 1500), (2, 5000, 9800)], "").unwrap();
        assert_eq!(
            fait.rendus.iter().map(|r| r.hauteur).collect::<Vec<_>>(),
            [1080, 720, 360]
        );
        assert_eq!(fait.rendus[1].largeur, 1280);
        assert!(
            (9_500..=10_500).contains(&fait.duree_ms),
            "{}",
            fait.duree_ms
        );
        assert_eq!(fait.apercu.as_deref(), Some("poster.jpg"));
        assert_eq!(
            fait.miniatures.iter().map(|(e, _)| *e).collect::<Vec<_>>(),
            [1, 2]
        );
        assert_eq!(
            fait.guide,
            [
                (1, "guide_1.jpg".to_string()),
                (2, "guide_2.jpg".to_string())
            ]
        );
        assert_eq!(
            sonder(&sortie.join("guide_1.jpg")).unwrap().0,
            1280,
            "1280 px de large au plus"
        );
        assert!(
            !fait.fichiers.iter().any(|f| f.contains("key")),
            "la clé ne part jamais avec les fichiers : {:?}",
            fait.fichiers
        );

        let liste = fs::read_to_string(sortie.join("720p.m3u8")).unwrap();
        assert!(
            liste.contains("#EXT-X-KEY:METHOD=AES-128,URI=\"key\""),
            "{liste}"
        );
        assert!(liste.contains("#EXT-X-ENDLIST"));
        let segment: PathBuf = sortie.join("720p_0000.ts");
        let octets = fs::read(&segment).unwrap();
        // Un seul octet chiffré vaut 0x47 une fois sur 256 : on regarde quatre paquets.
        assert!(
            !octets.iter().step_by(188).take(4).all(|o| *o == 0x47),
            "un segment chiffré ne porte pas l'octet de synchro MPEG-TS tous les 188 octets"
        );
        let lecture = Command::new("ffprobe")
            .args(["-v", "error", "-show_streams"])
            .arg(&segment)
            .output()
            .unwrap();
        assert!(
            lecture.stdout.is_empty() || !lecture.status.success(),
            "illisible sans la clé"
        );
        let _ = fs::remove_dir_all(&dossier);
    }
}
