//! Le préparateur de vidéos d'Agent-Formation (lot 4, brief § chaîne média). Il prend une vidéo envoyée par un poste,
//! en fait du HLS chiffré en AES-128 (1080p, 720p, 360p, jamais plus grand que la source), l'image d'aperçu et une
//! miniature par chapitre, puis rend la clé à la plateforme, qui la garde chiffrée. Il ne parle qu'à la plateforme, par
//! son jeton ; le stockage, il ne le voit que par des liens signés.
mod hls;

use std::fs::{self, File};
use std::io::{self, Read, Write};
use std::path::{Path, PathBuf};
use std::process::ExitCode;
use std::thread::sleep;
use std::time::Duration;

use base64::Engine;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use ureq::Agent;

const ATTENTE: Duration = Duration::from_secs(5);
/// Les noms par appel de liens : bien moins que ce que la plateforme accepte.
const PAQUET_LIENS: usize = 500;

struct Plateforme {
    adresse: String,
    jeton: String,
    http: Agent,
}

impl Plateforme {
    fn appel(&self, chemin: &str, corps: Value) -> Result<(u16, Value), String> {
        let url = format!("{}/api/media-worker{chemin}", self.adresse);
        let mut reponse = self
            .http
            .post(&url)
            .header("authorization", &format!("Bearer {}", self.jeton))
            .content_type("application/json")
            .send(corps.to_string())
            .map_err(|e| format!("plateforme injoignable : {e}"))?;
        let statut = reponse.status().as_u16();
        let texte = reponse.body_mut().read_to_string().unwrap_or_default();
        Ok((statut, serde_json::from_str(&texte).unwrap_or(Value::Null)))
    }
}

fn main() -> ExitCode {
    let variable = |nom: &str| std::env::var(nom).unwrap_or_default().trim().to_string();
    let (adresse, jeton) = (variable("PLATFORM_URL"), variable("MEDIA_WORKER_TOKEN"));
    if adresse.is_empty() || jeton.len() < 32 {
        eprintln!("PLATFORM_URL et MEDIA_WORKER_TOKEN (.env.media) sont nécessaires.");
        return ExitCode::from(2);
    }
    let http: Agent = Agent::config_builder()
        .http_status_as_error(false)
        .timeout_global(Some(Duration::from_secs(3600)))
        .build()
        .into();
    let plateforme = Plateforme {
        adresse: adresse.trim_end_matches('/').into(),
        jeton,
        http,
    };
    let travail = PathBuf::from(std::env::var("MEDIA_WORK_DIR").unwrap_or_else(|_| "/work".into()));
    println!(
        "Préparateur de vidéos à l'écoute de {}.",
        plateforme.adresse
    );
    loop {
        match plateforme.appel("/jobs/next", json!({})) {
            Ok((200, tache)) => traiter(&plateforme, &travail, &tache),
            Ok((204, _)) => sleep(ATTENTE),
            Ok((statut, _)) => {
                eprintln!("la plateforme a répondu {statut} : jeton refusé ?");
                sleep(ATTENTE * 6);
            }
            Err(e) => {
                eprintln!("{e}");
                sleep(ATTENTE);
            }
        }
    }
}

/// Une vidéo, du téléchargement au résultat. Le dossier de travail est effacé ensuite, clé comprise.
fn traiter(plateforme: &Plateforme, travail: &Path, tache: &Value) {
    let id = tache["id"].as_str().unwrap_or_default().to_string();
    let dossier = travail.join(&id);
    println!("vidéo {id}, essai {}", tache["attempt"]);
    let resultat = preparer(plateforme, &dossier, tache);
    let _ = fs::remove_dir_all(&dossier);
    match resultat {
        Ok(()) => println!("vidéo {id} prête"),
        Err(raison) => {
            eprintln!("vidéo {id} : {raison}");
            if let Err(e) = plateforme.appel(&format!("/jobs/{id}/fail"), json!({"reason": raison}))
            {
                eprintln!("{e}");
            }
        }
    }
}

fn preparer(plateforme: &Plateforme, dossier: &Path, tache: &Value) -> Result<(), String> {
    let id = tache["id"].as_str().unwrap_or_default();
    fs::create_dir_all(dossier.join("hls")).map_err(|e| e.to_string())?;
    let source = dossier.join("source.mp4");
    telecharger(
        &plateforme.http,
        tache["source_url"].as_str().unwrap_or_default(),
        &source,
        tache,
    )?;

    let chapitres: Vec<(u64, u64)> = tache["chapters"]
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|c| Some((c["step"].as_u64()?, c["start_ms"].as_u64()?)))
        .collect();
    let fait = hls::preparer(&source, &dossier.join("hls"), &chapitres)?;

    // Les fichiers à écrire dans le stockage : tout ce que ffmpeg a fait, jamais la clé.
    let noms = fait.fichiers.clone();
    let mut liens = serde_json::Map::new();
    for paquet in noms.chunks(PAQUET_LIENS) {
        match plateforme.appel(&format!("/jobs/{id}/uploads"), json!({"files": paquet}))? {
            (200, corps) => liens.extend(corps["urls"].as_object().cloned().unwrap_or_default()),
            (statut, corps) => {
                return Err(format!("liens refusés ({statut}) : {}", corps["message"]));
            }
        }
    }
    for nom in &noms {
        let url = liens
            .get(nom)
            .and_then(Value::as_str)
            .ok_or(format!("pas de lien pour {nom}"))?;
        envoyer(&plateforme.http, url, &dossier.join("hls").join(nom))?;
    }

    let rendus: Vec<Value> = fait
        .rendus
        .iter()
        .map(|r| json!({"playlist": r.playlist, "height": r.hauteur, "width": r.largeur, "bandwidth": r.debit}))
        .collect();
    let corps = json!({
        "duration_ms": fait.duree_ms,
        "renditions": rendus,
        "poster": fait.apercu,
        "thumbnails": fait.miniatures.iter().map(|(etape, nom)| (etape.to_string(), json!(nom))).collect::<serde_json::Map<_, _>>(),
        "key": base64::engine::general_purpose::STANDARD.encode(fait.cle),
    });
    match plateforme.appel(&format!("/jobs/{id}/complete"), corps)? {
        (200, _) => Ok(()),
        (statut, corps) => Err(format!("résultat refusé ({statut}) : {}", corps["message"])),
    }
}

/// La source, par un lien signé, vérifiée : la taille et l'empreinte que le poste a annoncées.
fn telecharger(http: &Agent, url: &str, fichier: &Path, tache: &Value) -> Result<(), String> {
    let mut reponse = http
        .get(url)
        .call()
        .map_err(|e| format!("source injoignable : {e}"))?;
    if !reponse.status().is_success() {
        return Err(format!("source refusée : {}", reponse.status()));
    }
    let mut lecteur = reponse.body_mut().with_config().limit(u64::MAX).reader();
    let mut sortie = File::create(fichier).map_err(|e| e.to_string())?;
    let mut empreinte = Sha256::new();
    let mut tampon = vec![0u8; 1 << 20];
    let mut total = 0u64;
    loop {
        let lus = lecteur
            .read(&mut tampon)
            .map_err(|e| format!("source coupée : {e}"))?;
        if lus == 0 {
            break;
        }
        empreinte.update(&tampon[..lus]);
        sortie
            .write_all(&tampon[..lus])
            .map_err(|e| e.to_string())?;
        total += lus as u64;
    }
    let hex: String = empreinte
        .finalize()
        .iter()
        .map(|o| format!("{o:02x}"))
        .collect();
    if Some(total) != tache["size"].as_u64() || Some(hex.as_str()) != tache["sha256"].as_str() {
        return Err("la source ne correspond pas à ce que le poste a annoncé".into());
    }
    Ok(())
}

fn envoyer(http: &Agent, url: &str, fichier: &Path) -> Result<(), String> {
    let type_mime = match fichier.extension().and_then(|e| e.to_str()) {
        Some("m3u8") => "application/vnd.apple.mpegurl",
        Some("ts") => "video/mp2t",
        Some("jpg") => "image/jpeg",
        _ => "application/octet-stream",
    };
    let octets = fs::read(fichier).map_err(|e| e.to_string())?;
    for essai in 1..=3 {
        match http.put(url).content_type(type_mime).send(&octets[..]) {
            Ok(r) if r.status().is_success() => return Ok(()),
            Ok(r) if essai == 3 => {
                return Err(format!(
                    "{} refusé par le stockage : {}",
                    fichier.display(),
                    r.status()
                ));
            }
            Err(e) if essai == 3 => return Err(format!("{} non envoyé : {e}", fichier.display())),
            _ => sleep(Duration::from_secs(2 * essai)),
        }
    }
    Ok(())
}

/// Des octets vraiment aléatoires, du noyau : la clé et le vecteur des segments.
pub fn aleatoire<const N: usize>() -> io::Result<[u8; N]> {
    let mut octets = [0u8; N];
    File::open("/dev/urandom")?.read_exact(&mut octets)?;
    Ok(octets)
}
