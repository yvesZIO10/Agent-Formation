//! Étape de compositing natif OpenScreen côté serveur (`openscreen-render`), appelée par
//! `media-worker` avant la mise en HLS et la voix off pour toute capture dotée d'une piste
//! curseur OpenScreen (`.cursor.json`).
use std::fs::{self, File};
use std::io::Read;
use std::path::Path;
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
pub fn rendre(
    entree: &Path,
    curseur: &Path,
    sortie: &Path,
    largeur: u32,
    hauteur: u32,
    fps: u32,
) -> Result<RenduOpenScreen, String> {
    let w = largeur.clamp(640, 1920) & !1;
    let h = hauteur.clamp(360, 1080) & !1;
    let cadence = fps.clamp(15, 60);
    let bin = binaire();
    let assets = dossier_assets();

    let mut cmd = Command::new(&bin);
    cmd.args([
        "--input",
        &entree.to_string_lossy(),
        "--output",
        &sortie.to_string_lossy(),
        "--cursor",
        &curseur.to_string_lossy(),
        "--assets-dir",
        &assets,
        "--width",
        &w.to_string(),
        "--height",
        &h.to_string(),
        "--fps",
        &cadence.to_string(),
        "--json",
    ]);

    let out = cmd
        .output()
        .map_err(|e| format!("impossible de lancer {bin} : {e}"))?;
    let stdout = String::from_utf8_lossy(&out.stdout);
    let stderr = String::from_utf8_lossy(&out.stderr);
    if !out.status.success() {
        let extrait: String = stderr.lines().rev().take(6).collect::<Vec<_>>().into_iter().rev().collect::<Vec<_>>().join(" | ");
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
        "openscreen-render : {} frames, {} zooms, {:.1} fps ({:.2}s, backend={})",
        resume["frames"].as_u64().unwrap_or(0),
        resume["auto_zooms"].as_u64().unwrap_or(0),
        resume["render_fps"].as_f64().unwrap_or(0.0),
        resume["wall_s"].as_f64().unwrap_or(0.0),
        resume["backend"].as_str().unwrap_or("?"),
    );

    Ok(RenduOpenScreen { taille, sha256, resume })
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
}
