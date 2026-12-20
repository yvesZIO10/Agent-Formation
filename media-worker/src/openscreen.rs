//! Étape de compositing natif OpenScreen côté serveur (`openscreen-render`), appelée par
//! `media-worker` avant la mise en HLS et la voix off pour toute capture dotée d'une piste
//! curseur OpenScreen (`.cursor.json`).
use std::fs::{self, File};
use std::io::Read;
use std::path::{Path, PathBuf};
use std::process::Command;

use serde_json::Value;
use sha2::{Digest, Sha256};

const DEFAULT_BIN: &str = "/usr/local/bin/openscreen-render";
const DEFAULT_ASSETS_DIR: &str = "/opt/openscreen/assets";

#[derive(Debug, Clone)]
pub struct RenduOpenScreen {
    pub taille: u64,
    pub sha256: String,
    pub resume: Value,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SondeEntree {
    pub largeur: u32,
    pub hauteur: u32,
    pub format: String,
    pub codec: String,
    pub duree_valide: bool,
    pub a_audio: bool,
}

fn binaire() -> String {
    std::env::var("OPENSCREEN_RENDER_BIN")
        .ok()
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| DEFAULT_BIN.into())
}

fn dossier_assets() -> String {
    std::env::var("OPENSCREEN_ASSETS_DIR")
        .ok()
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| DEFAULT_ASSETS_DIR.into())
}

pub fn dimensions_sortie(src_w: u32, src_h: u32) -> (u32, u32) {
    if src_w == 0 || src_h == 0 {
        return (1280, 720);
    }
    let scale = (1920.0 / src_w as f64).min(1080.0 / src_h as f64).min(1.0);
    let w = (((src_w as f64 * scale).round() as u32).clamp(640, 1920)) & !1;
    let h = (((src_h as f64 * scale).round() as u32).clamp(360, 1080)) & !1;
    (w.max(640), h.max(360))
}

/// Retourne `true` si la vidéo brute doit être remuxée/transcodée en MP4 H.264 CFR avant
/// `openscreen-render` (ex. capture WebM/VP9 issue de Chrome `MediaRecorder` ou durée N/A).
pub fn doit_normaliser(sonde: &SondeEntree) -> bool {
    let est_mp4 = sonde.format.split(',').any(|f| {
        let f = f.trim();
        f == "mp4" || f == "mov" || f == "m4a"
    });
    !(est_mp4 && sonde.codec == "h264" && sonde.duree_valide)
}

fn sonder_entree(chemin: &Path) -> SondeEntree {
    let out = Command::new("ffprobe")
        .args([
            "-v",
            "error",
            "-show_entries",
            "stream=codec_type,codec_name,width,height:format=format_name,duration",
            "-of",
            "json",
        ])
        .arg(chemin)
        .output();

    let Ok(out) = out else {
        return SondeEntree {
            largeur: 1280,
            hauteur: 720,
            format: String::new(),
            codec: String::new(),
            duree_valide: false,
            a_audio: false,
        };
    };

    let Ok(v) = serde_json::from_slice::<Value>(&out.stdout) else {
        return SondeEntree {
            largeur: 1280,
            hauteur: 720,
            format: String::new(),
            codec: String::new(),
            duree_valide: false,
            a_audio: false,
        };
    };

    let mut largeur = 0u32;
    let mut hauteur = 0u32;
    let mut codec = String::new();
    let mut a_audio = false;

    for stream in v["streams"].as_array().into_iter().flatten() {
        match stream["codec_type"].as_str() {
            Some("video") if largeur == 0 => {
                largeur = stream["width"].as_u64().unwrap_or(0) as u32;
                hauteur = stream["height"].as_u64().unwrap_or(0) as u32;
                codec = stream["codec_name"]
                    .as_str()
                    .unwrap_or_default()
                    .trim()
                    .to_lowercase();
            }
            Some("audio") => {
                a_audio = true;
            }
            _ => {}
        }
    }

    let format = v["format"]["format_name"]
        .as_str()
        .unwrap_or_default()
        .trim()
        .to_lowercase();
    let duree_valide = v["format"]["duration"]
        .as_str()
        .and_then(|d| d.parse::<f64>().ok())
        .is_some_and(|d| d.is_finite() && d > 0.05);

    SondeEntree {
        largeur,
        hauteur,
        format,
        codec,
        duree_valide,
        a_audio,
    }
}

fn normaliser_entree(entree: &Path, sortie_norm: &Path, cadence: u32, a_audio: bool) -> Result<(), String> {
    let mut args: Vec<String> = vec![
        "-hide_banner".into(),
        "-loglevel".into(),
        "error".into(),
        "-y".into(),
        "-i".into(),
        entree.display().to_string(),
        "-map".into(),
        "0:v:0".into(),
        "-vf".into(),
        "scale=trunc(iw/2)*2:trunc(ih/2)*2".into(),
        "-r".into(),
        cadence.to_string(),
        "-vsync".into(),
        "cfr".into(),
        "-c:v".into(),
        "libx264".into(),
        "-preset".into(),
        "veryfast".into(),
        "-crf".into(),
        "18".into(),
        "-pix_fmt".into(),
        "yuv420p".into(),
    ];
    if a_audio {
        args.extend([
            "-map".into(),
            "0:a:0".into(),
            "-c:a".into(),
            "aac".into(),
            "-b:a".into(),
            "128k".into(),
        ]);
    }
    args.extend([
        "-movflags".into(),
        "+faststart".into(),
        sortie_norm.display().to_string(),
    ]);
    crate::hls::ffmpeg(&args)
}

fn arguments_rendu(
    entree: &Path,
    curseur: &Path,
    sortie: &Path,
    assets: &str,
    w: u32,
    h: u32,
    cadence: u32,
    a_audio: bool,
) -> Vec<String> {
    let mut args = vec![
        "--input".into(),
        entree.to_string_lossy().into_owned(),
        "--output".into(),
        sortie.to_string_lossy().into_owned(),
        "--cursor".into(),
        curseur.to_string_lossy().into_owned(),
        "--assets-dir".into(),
        assets.to_string(),
        "--width".into(),
        w.to_string(),
        "--height".into(),
        h.to_string(),
        "--fps".into(),
        cadence.to_string(),
        "--json".into(),
    ];
    if a_audio {
        args.push("--has-audio".into());
    }
    args
}

fn dossier_polices(assets: &str) -> Option<PathBuf> {
    if let Ok(env_dir) = std::env::var("OPENSCREEN_FONTS_DIR") {
        let trimmed = env_dir.trim();
        if !trimmed.is_empty() && Path::new(trimmed).is_dir() {
            return Some(PathBuf::from(trimmed));
        }
    }
    let bundled = Path::new(assets).join("fonts");
    bundled.is_dir().then_some(bundled)
}

fn arguments_effets(
    entree: &Path,
    effets: &Path,
    sortie: &Path,
    assets: &str,
    w: u32,
    h: u32,
    cadence: u32,
    a_audio: bool,
) -> Vec<String> {
    let mut args = vec![
        "--input".into(),
        entree.to_string_lossy().into_owned(),
        "--output".into(),
        sortie.to_string_lossy().into_owned(),
        "--effects".into(),
        effets.to_string_lossy().into_owned(),
        "--assets-dir".into(),
        assets.to_string(),
        "--width".into(),
        w.to_string(),
        "--height".into(),
        h.to_string(),
        "--fps".into(),
        cadence.to_string(),
        "--padding".into(),
        "0".into(),
        "--roundness".into(),
        "0".into(),
        "--shadow".into(),
        "0".into(),
        "--no-auto-zoom".into(),
        "--no-cursor".into(),
        "--json".into(),
    ];
    if a_audio {
        args.push("--has-audio".into());
    }
    args
}

fn extraire_json_sortie(stdout: &str) -> Result<Value, String> {
    for ligne in stdout.lines().rev() {
        let propre = ligne.trim();
        if propre.starts_with('{') && propre.ends_with('}') {
            if let Ok(v) = serde_json::from_str::<Value>(propre) {
                return Ok(v);
            }
        }
    }
    Err(format!("résumé JSON OpenScreen absent : {}", stdout.trim()))
}

fn empreinte_fichier(chemin: &Path) -> Result<(u64, String), String> {
    let mut f = File::open(chemin).map_err(|e| format!("lecture {} : {e}", chemin.display()))?;
    let mut sha = Sha256::new();
    let mut buf = [0u8; 64 * 1024];
    let mut total = 0u64;
    loop {
        let n = f.read(&mut buf).map_err(|e| e.to_string())?;
        if n == 0 {
            break;
        }
        sha.update(&buf[..n]);
        total += n as u64;
    }
    let hex: String = sha.finalize().iter().map(|b| format!("{b:02x}")).collect();
    Ok((total, hex))
}

/// Passe une capture brute (`entree` + `curseur`) dans le compositeur natif `openscreen-render`
/// pour produire le master `sortie` (zooms automatiques sur clics, curseur ressort + rebond,
/// cadre arrondi, ombre portée et fond OpenScreen).
/// Normalise automatiquement les flux Chrome WebM/VFR ou sans durée conteneur et préserve l'audio.
pub fn rendre(
    entree: &Path,
    curseur: &Path,
    sortie: &Path,
    largeur: u32,
    hauteur: u32,
    fps: u32,
) -> Result<RenduOpenScreen, String> {
    let sonde = sonder_entree(entree);
    let (w, h) = if largeur > 0 && hauteur > 0 {
        dimensions_sortie(largeur, hauteur)
    } else {
        dimensions_sortie(sonde.largeur, sonde.hauteur)
    };
    let cadence = fps.clamp(15, 60);
    let bin = binaire();
    let assets = dossier_assets();

    let mut norm_temp: Option<PathBuf> = None;
    let entree_effective: PathBuf = if doit_normaliser(&sonde) {
        let norm_path = entree
            .parent()
            .unwrap_or_else(|| Path::new("."))
            .join("raw_openscreen_norm.mp4");
        normaliser_entree(entree, &norm_path, cadence, sonde.a_audio)?;
        norm_temp = Some(norm_path.clone());
        norm_path
    } else {
        entree.to_path_buf()
    };

    let args = arguments_rendu(
        &entree_effective,
        curseur,
        sortie,
        &assets,
        w,
        h,
        cadence,
        sonde.a_audio,
    );

    let mut cmd = Command::new(&bin);
    cmd.args(&args);
    if let Some(fonts) = dossier_polices(&assets) {
        cmd.env("OPENSCREEN_FONTS_DIR", fonts);
    }
    let out = cmd
        .output()
        .map_err(|e| format!("impossible de lancer {bin} : {e}"));

    if let Some(tmp) = norm_temp {
        let _ = fs::remove_file(tmp);
    }

    let out = out?;
    let stdout = String::from_utf8_lossy(&out.stdout);
    let stderr = String::from_utf8_lossy(&out.stderr);
    if !out.status.success() {
        let extrait: String = stderr
            .lines()
            .rev()
            .take(6)
            .collect::<Vec<_>>()
            .into_iter()
            .rev()
            .collect::<Vec<_>>()
            .join(" | ");
        return Err(format!(
            "openscreen-render a échoué (code {:?}) : {}",
            out.status.code(),
            if extrait.is_empty() { stdout.trim() } else { extrait.as_str() }
        ));
    }

    let meta = fs::metadata(sortie)
        .map_err(|e| format!("sortie OpenScreen absente ({}) : {e}", sortie.display()))?;
    if meta.len() == 0 {
        return Err("sortie OpenScreen vide".into());
    }
    let resume = extraire_json_sortie(&stdout)?;
    let (taille, sha256) = empreinte_fichier(sortie)?;
    println!(
        "openscreen-render : {} frames, {} zooms, {:.1} fps ({:.2}s, backend={}, audio={})",
        resume["frames"].as_u64().unwrap_or(0),
        resume["auto_zooms"].as_u64().unwrap_or(0),
        resume["render_fps"].as_f64().unwrap_or(0.0),
        resume["wall_s"].as_f64().unwrap_or(0.0),
        resume["backend"].as_str().unwrap_or("?"),
        sonde.a_audio,
    );

    Ok(RenduOpenScreen { taille, sha256, resume })
}

/// Applique les effets visuels déclaratifs DemoBox (`callout`, `arrow`, `blur`, `spotlight`,
/// `ripple`, `keystroke`, `motion_insert`, `zoom`) nativement via `openscreen-render` sur la
/// vidéo montée `video` (en remplaçant le fichier en place).
/// Les effets sont bornés hors cartons d'intro et de fin.
pub fn appliquer_effets(dossier: &Path, video: &Path, spec: &Value) -> Result<Value, String> {
    let spec_path = dossier.join("openscreen_effects.json");
    fs::write(&spec_path, spec.to_string()).map_err(|e| e.to_string())?;

    let sonde = sonder_entree(video);
    let (w, h) = dimensions_sortie(sonde.largeur, sonde.hauteur);
    let bin = binaire();
    let assets = dossier_assets();
    let sortie = dossier.join("montage_openscreen_fx.mp4");
    let args = arguments_effets(&video, &spec_path, &sortie, &assets, w, h, 30, sonde.a_audio);

    let mut cmd = Command::new(&bin);
    cmd.args(&args);
    if let Some(fonts) = dossier_polices(&assets) {
        cmd.env("OPENSCREEN_FONTS_DIR", fonts);
    }
    let out = cmd
        .output()
        .map_err(|e| format!("impossible de lancer {bin} (effets) : {e}"))?;
    let stdout = String::from_utf8_lossy(&out.stdout);
    let stderr = String::from_utf8_lossy(&out.stderr);
    if !out.status.success() {
        let extrait: String = stderr
            .lines()
            .rev()
            .take(6)
            .collect::<Vec<_>>()
            .into_iter()
            .rev()
            .collect::<Vec<_>>()
            .join(" | ");
        return Err(format!(
            "openscreen-render (effets) a échoué (code {:?}) : {}",
            out.status.code(),
            if extrait.is_empty() { stdout.trim() } else { extrait.as_str() }
        ));
    }

    let meta = fs::metadata(&sortie)
        .map_err(|e| format!("sortie OpenScreen (effets) absente : {e}"))?;
    if meta.len() < 1000 {
        return Err("sortie OpenScreen (effets) vide".into());
    }
    let resume = extraire_json_sortie(&stdout)?;
    println!(
        "openscreen-render (effets) : {} frames, {} annotations, {} shaders, {} zooms, {:.1} fps ({:.2}s, backend={})",
        resume["frames"].as_u64().unwrap_or(0),
        resume["annotations"].as_u64().unwrap_or(0),
        resume["shader_effects"].as_u64().unwrap_or(0),
        resume["auto_zooms"].as_u64().unwrap_or(0),
        resume["render_fps"].as_f64().unwrap_or(0.0),
        resume["wall_s"].as_f64().unwrap_or(0.0),
        resume["backend"].as_str().unwrap_or("?"),
    );

    fs::rename(&sortie, video).map_err(|e| e.to_string())?;
    Ok(resume)
}

/// Rend une image PNG d'aperçu annotée à l'instant `at_ms` directement via `openscreen-render`
/// (parité exacte avec la vidéo finale, sans Chromium externe).
pub fn rendre_apercu_effet(
    dossier: &Path,
    source: &Path,
    spec: &Value,
    at_ms: u64,
    out_png: &Path,
) -> Result<(), String> {
    let sonde = sonder_entree(source);
    let (w, h) = dimensions_sortie(sonde.largeur, sonde.hauteur);
    let bin = binaire();
    let assets = dossier_assets();

    // Extrait un mini-clip de 0,6 s autour de `at_ms`, décale les effets sur cette fenêtre et rend via OpenScreen.
    let clip_start_ms = at_ms.saturating_sub(250);
    let probe_offset_ms = at_ms.saturating_sub(clip_start_ms);
    let clip_path = dossier.join(format!("os_prev_clip_{at_ms}.mp4"));
    let clip_fx_path = dossier.join(format!("os_prev_fx_{at_ms}.mp4"));
    let spec_path = dossier.join(format!("os_prev_spec_{at_ms}.json"));

    let t_s = (clip_start_ms as f64) / 1000.0;
    crate::hls::ffmpeg(&[
        "-hide_banner".into(),
        "-loglevel".into(),
        "error".into(),
        "-y".into(),
        "-ss".into(),
        format!("{t_s:.3}"),
        "-i".into(),
        source.display().to_string(),
        "-t".into(),
        "0.600".into(),
        "-an".into(),
        "-c:v".into(),
        "libx264".into(),
        "-preset".into(),
        "ultrafast".into(),
        "-pix_fmt".into(),
        "yuv420p".into(),
        clip_path.display().to_string(),
    ])?;

    // Décale toutes les bornes temporelles par -clip_start_ms pour évaluer l'instant `at_ms` dans le mini-clip.
    let mut shifted = spec.clone();
    if let Some(obj) = shifted.as_object_mut() {
        let shift = |v: u64| v.saturating_sub(clip_start_ms);
        obj.insert("duration_ms".into(), serde_json::json!(600));
        obj.insert("intro_end_ms".into(), serde_json::json!(0));
        obj.insert("outro_start_ms".into(), serde_json::json!(600));
        let chapters_orig = obj
            .get("chapters")
            .and_then(Value::as_array)
            .cloned()
            .unwrap_or_default();
        if let Some(fxs) = obj.get_mut("effects").and_then(Value::as_array_mut) {
            for fx in fxs {
                let ch = fx["step"].as_u64().and_then(|s| {
                    chapters_orig
                        .iter()
                        .find(|c| c["step"].as_u64() == Some(s))
                });
                let ch_start = ch
                    .and_then(|c| c["body_start_ms"].as_u64().or_else(|| c["start_ms"].as_u64()))
                    .unwrap_or(0);
                let ch_end = ch
                    .and_then(|c| c["body_end_ms"].as_u64().or_else(|| c["end_ms"].as_u64()))
                    .unwrap_or(at_ms.saturating_add(3000));
                let orig_start = fx["start_ms"]
                    .as_u64()
                    .or_else(|| fx["at_ms"].as_u64())
                    .unwrap_or_else(|| ch_start.saturating_add(fx["offset_ms"].as_u64().unwrap_or(150)));
                let orig_end = fx["end_ms"]
                    .as_u64()
                    .or_else(|| fx["duration_ms"].as_u64().map(|d| orig_start.saturating_add(d)))
                    .unwrap_or(ch_end);
                if let Some(fx_obj) = fx.as_object_mut() {
                    if orig_end > clip_start_ms && orig_start < clip_start_ms.saturating_add(600) {
                        fx_obj.insert("start_ms".into(), serde_json::json!(shift(orig_start)));
                        fx_obj.insert("end_ms".into(), serde_json::json!(shift(orig_end).min(600)));
                        fx_obj.remove("step");
                        fx_obj.remove("offset_ms");
                        fx_obj.remove("at_ms");
                    } else {
                        fx_obj.insert("start_ms".into(), serde_json::json!(0));
                        fx_obj.insert("end_ms".into(), serde_json::json!(0));
                        fx_obj.remove("step");
                    }
                }
            }
        }
        obj.insert("chapters".into(), serde_json::json!([]));
    }
    fs::write(&spec_path, shifted.to_string()).map_err(|e| e.to_string())?;

    let args = arguments_effets(&clip_path, &spec_path, &clip_fx_path, &assets, w, h, 30, false);
    let mut cmd = Command::new(&bin);
    cmd.args(&args);
    if let Some(fonts) = dossier_polices(&assets) {
        cmd.env("OPENSCREEN_FONTS_DIR", fonts);
    }
    let out = cmd
        .output()
        .map_err(|e| format!("openscreen-render preview impossible : {e}"))?;
    let _ = fs::remove_file(&clip_path);
    let _ = fs::remove_file(&spec_path);
    if !out.status.success() {
        let _ = fs::remove_file(&clip_fx_path);
        return Err(format!(
            "openscreen-render preview a échoué : {}",
            String::from_utf8_lossy(&out.stderr).trim()
        ));
    }

    let extract_s = (probe_offset_ms as f64) / 1000.0;
    let extract = crate::hls::ffmpeg(&[
        "-hide_banner".into(),
        "-loglevel".into(),
        "error".into(),
        "-y".into(),
        "-ss".into(),
        format!("{extract_s:.3}"),
        "-i".into(),
        clip_fx_path.display().to_string(),
        "-frames:v".into(),
        "1".into(),
        out_png.display().to_string(),
    ]);
    let _ = fs::remove_file(&clip_fx_path);
    extract
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn extrait_le_resume_json_meme_avec_des_lignes_avant() {
        let out = "quelque log\n{\"ok\":true,\"backend\":\"cpu\",\"auto_zooms\":2,\"frames\":240}\n";
        let v = extraire_json_sortie(out).expect("json");
        assert_eq!(v["ok"], true);
        assert_eq!(v["backend"], "cpu");
        assert_eq!(v["auto_zooms"], 2);
    }

    #[test]
    fn echoue_proprement_sans_json() {
        assert!(extraire_json_sortie("aucun json ici").is_err());
    }

    #[test]
    fn normalise_webm_ou_duree_absente_mais_laisse_mp4_h264_valide() {
        let mp4_ok = SondeEntree {
            largeur: 1280,
            hauteur: 720,
            format: "mov,mp4,m4a,3gp,3g2,mj2".into(),
            codec: "h264".into(),
            duree_valide: true,
            a_audio: false,
        };
        assert!(!doit_normaliser(&mp4_ok));

        let chrome_webm = SondeEntree {
            largeur: 1920,
            hauteur: 1080,
            format: "matroska,webm".into(),
            codec: "vp9".into(),
            duree_valide: false,
            a_audio: true,
        };
        assert!(doit_normaliser(&chrome_webm));

        let mp4_sans_duree = SondeEntree {
            duree_valide: false,
            ..mp4_ok
        };
        assert!(doit_normaliser(&mp4_sans_duree));
    }

    #[test]
    fn dimensions_sortie_respectent_ratio_et_parite() {
        assert_eq!(dimensions_sortie(0, 0), (1280, 720));
        assert_eq!(dimensions_sortie(1280, 720), (1280, 720));
        assert_eq!(dimensions_sortie(2560, 1440), (1920, 1080));
        assert_eq!(dimensions_sortie(1441, 901), (1440, 900));
    }

    #[test]
    fn ajoute_has_audio_uniquement_si_flux_audio_present() {
        let sans = arguments_rendu(
            Path::new("/tmp/in.mp4"),
            Path::new("/tmp/in.cursor.json"),
            Path::new("/tmp/out.mp4"),
            "/opt/openscreen/assets",
            1280,
            720,
            30,
            false,
        );
        assert!(!sans.iter().any(|a| a == "--has-audio"));

        let avec = arguments_rendu(
            Path::new("/tmp/in.mp4"),
            Path::new("/tmp/in.cursor.json"),
            Path::new("/tmp/out.mp4"),
            "/opt/openscreen/assets",
            1280,
            720,
            30,
            true,
        );
        assert!(avec.iter().any(|a| a == "--has-audio"));
    }

    #[test]
    fn arguments_effets_desactive_padding_et_curseur_mais_passe_effects() {
        let args = arguments_effets(
            Path::new("/tmp/montage.mp4"),
            Path::new("/tmp/fx.json"),
            Path::new("/tmp/out.mp4"),
            "/opt/openscreen/assets",
            1280,
            720,
            30,
            true,
        );
        assert!(args.windows(2).any(|w| w == ["--effects", "/tmp/fx.json"]));
        assert!(args.windows(2).any(|w| w == ["--padding", "0"]));
        assert!(args.iter().any(|a| a == "--no-auto-zoom"));
        assert!(args.iter().any(|a| a == "--no-cursor"));
        assert!(args.iter().any(|a| a == "--has-audio"));
    }
}
