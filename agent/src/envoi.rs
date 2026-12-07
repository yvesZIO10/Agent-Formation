//! L'envoi de la vidéo d'un enregistrement (lot 4) : par parties, sur des liens signés du stockage, sans le jeton du
//! poste. Ce qui reste à envoyer est noté dans `envois.json` : une coupure du réseau ou un poste redémarré reprend où
//! l'envoi en était, la plateforme dit quelles parties le stockage a déjà. Contrat : `docs/notes/api-agent.md`.
use std::fs::{self, File};
use std::io::{Read, Seek, SeekFrom};
use std::path::{Path, PathBuf};
use std::time::Duration;

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use windows_sys::Win32::Security::Cryptography::{
    BCRYPT_HASH_HANDLE, BCRYPT_SHA256_ALG_HANDLE, BCryptCreateHash, BCryptDestroyHash, BCryptFinishHash, BCryptHashData,
};

use crate::plateforme::Liaison;
use crate::rejeu::Chapitre;

const FICHIER: &str = "envois.json";
/// Une partie de 16 Mo passe en moins de 5 minutes sur une ligne de 0,5 Mbit/s.
const DELAI_PARTIE: Duration = Duration::from_secs(300);
const ESSAIS_PARTIE: u32 = 4;

/// Une vidéo à envoyer : elle reste dans la liste jusqu'à ce que la plateforme l'ait assemblée.
#[derive(Serialize, Deserialize, Clone, Debug, PartialEq)]
pub struct Envoi {
    pub execution: String,
    pub fichier: PathBuf,
    pub duree_ms: u64,
    pub chapitres: Vec<Chapitre>,
}

/// Ce qui est arrivé à un envoi : fini, à reprendre plus tard, ou refusé pour de bon.
#[derive(Debug, PartialEq)]
pub enum Issue {
    Envoyee,
    PlusTard(String),
    Refusee(String),
}

pub fn ajouter(racine: &Path, envoi: Envoi) -> Result<(), String> {
    let mut liste = lire(racine);
    liste.retain(|e| e.execution != envoi.execution);
    liste.push(envoi);
    ecrire(racine, &liste)
}

/// Les envois en attente, l'un après l'autre. Rend le nombre de vidéos arrivées.
pub fn reprendre(liaison: &Liaison, racine: &Path) -> usize {
    let mut arrivees = 0;
    for envoi in lire(racine) {
        match envoyer(liaison, &envoi, &|url, octets| mettre(url, octets)) {
            Issue::Envoyee => arrivees += 1,
            Issue::PlusTard(e) => {
                eprintln!("vidéo de {} en attente : {e}", envoi.execution);
                continue;
            }
            Issue::Refusee(e) => eprintln!("vidéo de {} refusée : {e}", envoi.execution),
        }
        let reste: Vec<Envoi> = lire(racine).into_iter().filter(|e| e.execution != envoi.execution).collect();
        if let Err(e) = ecrire(racine, &reste) {
            eprintln!("{e}");
        }
    }
    arrivees
}

/// Envoie une partie sur un lien signé.
pub type Mettre<'a> = &'a dyn Fn(&str, &[u8]) -> Result<(), String>;

/// Une vidéo, jusqu'au bout si le réseau le permet. La plateforme relit elle-même les parties reçues.
pub fn envoyer(liaison: &Liaison, envoi: &Envoi, mettre: Mettre) -> Issue {
    let taille = match fs::metadata(&envoi.fichier) {
        Ok(m) => m.len(),
        Err(e) => return Issue::Refusee(format!("{} introuvable : {e}", envoi.fichier.display())),
    };
    let empreinte = match empreinte(&envoi.fichier) {
        Ok(e) => e,
        Err(e) => return Issue::PlusTard(e),
    };
    // Les captures du guide (et la télémétrie sanitisée éventuelle) sont dans le dossier de la vidéo.
    let mut captures: Vec<String> = envoi.chapitres.iter().flat_map(|c| c.cliche.fichiers().cloned()).collect();
    if envoi.fichier.with_file_name("telemetry.json").is_file() {
        captures.push("telemetry.json".into());
    }
    let annonce = json!({"size": taille, "sha256": empreinte, "duration_ms": envoi.duree_ms, "chapters": envoi.chapitres,
        "captures": captures});
    let mut etat = match liaison.video(&envoi.execution, "annoncer", Some(annonce)) {
        Ok((200 | 201, corps)) => corps,
        Ok((statut, corps)) => return issue_refus(statut, &corps),
        Err(e) => return Issue::PlusTard(e),
    };
    // Trois tours au plus : une partie perdue en route est redemandée au tour suivant.
    for _ in 0..3 {
        let taille_partie = etat["part_size"].as_u64().unwrap_or(0);
        let parties = etat["parts"].as_array().cloned().unwrap_or_default();
        if taille_partie == 0 {
            return Issue::PlusTard("réponse inattendue de la plateforme".into());
        }
        for partie in &parties {
            let (n, url) = (partie["n"].as_u64().unwrap_or(0), partie["url"].as_str().unwrap_or_default());
            let octets = match lire_partie(&envoi.fichier, n, taille_partie) {
                Ok(o) => o,
                Err(e) => return Issue::PlusTard(e),
            };
            if let Err(e) = essayer(|| mettre(url, &octets)) {
                return Issue::PlusTard(format!("partie {n} : {e}"));
            }
            crate::journal::noter(crate::journal::Evenement {
                phase: "recording",
                etape: 0,
                action: "envoi",
                decision: "partie envoyée",
                raison: "",
                duree_ms: 0,
                ecran: None,
            });
        }
        // Chacune entière sur son lien. Une capture perdue sur le poste manque au guide, sans bloquer la vidéo.
        for capture in etat["captures"].as_array().into_iter().flatten() {
            let (nom, url) = (capture["name"].as_str().unwrap_or_default(), capture["url"].as_str().unwrap_or_default());
            if !captures.iter().any(|c| *c == nom) {
                continue; // jamais un autre fichier que ceux annoncés
            }
            let Ok(octets) = fs::read(envoi.fichier.with_file_name(nom)) else { continue };
            if let Err(e) = essayer(|| mettre(url, &octets)) {
                return Issue::PlusTard(format!("capture {nom} : {e}"));
            }
        }
        match liaison.video(&envoi.execution, "assembler", None) {
            Ok((200, _)) => return Issue::Envoyee,
            Ok((409, corps)) if corps["code"] == "parts_missing" => {}
            Ok((statut, corps)) => return issue_refus(statut, &corps),
            Err(e) => return Issue::PlusTard(e),
        }
        etat = match liaison.video(&envoi.execution, "etat", None) {
            Ok((200, corps)) => corps,
            Ok((statut, corps)) => return issue_refus(statut, &corps),
            Err(e) => return Issue::PlusTard(e),
        };
    }
    Issue::PlusTard("des parties manquent encore".into())
}

/// Un refus de la plateforme : le quota et un fichier différent ne passeront pas en réessayant, le reste peut-être.
fn issue_refus(statut: u16, corps: &Value) -> Issue {
    let code = corps["code"].as_str().unwrap_or_default();
    let message = format!("{statut} {code} {}", corps["message"].as_str().unwrap_or_default()).trim().to_string();
    match statut {
        404 | 409 | 422 if code != "parts_missing" => Issue::Refusee(message),
        _ => Issue::PlusTard(message),
    }
}

fn essayer(mut faire: impl FnMut() -> Result<(), String>) -> Result<(), String> {
    let mut attente = 2;
    for essai in 1..=ESSAIS_PARTIE {
        match faire() {
            Ok(()) => return Ok(()),
            Err(e) if essai == ESSAIS_PARTIE => return Err(e),
            Err(_) => {
                std::thread::sleep(Duration::from_secs(attente));
                attente *= 2;
            }
        }
    }
    Ok(())
}

fn mettre(url: &str, octets: &[u8]) -> Result<(), String> {
    let http = crate::claude::http(DELAI_PARTIE);
    match http.put(url).content_type("application/octet-stream").send(octets) {
        Ok(r) if r.status().is_success() => Ok(()),
        Ok(r) => Err(format!("le stockage a répondu {}", r.status())),
        Err(e) => Err(format!("stockage injoignable : {e}")),
    }
}

fn lire_partie(fichier: &Path, n: u64, taille: u64) -> Result<Vec<u8>, String> {
    let mut f = File::open(fichier).map_err(|e| e.to_string())?;
    f.seek(SeekFrom::Start((n.max(1) - 1) * taille)).map_err(|e| e.to_string())?;
    let mut octets = Vec::new();
    f.take(taille).read_to_end(&mut octets).map_err(|e| e.to_string())?;
    Ok(octets)
}

/// Le SHA-256 d'un fichier lu par morceaux : une vidéo de plusieurs Go ne tient pas en mémoire.
pub fn empreinte(fichier: &Path) -> Result<String, String> {
    let mut f = File::open(fichier).map_err(|e| e.to_string())?;
    let mut hachage: BCRYPT_HASH_HANDLE = std::ptr::null_mut();
    // SAFETY: le pseudo-handle SHA-256 n'a pas à être ouvert ; le handle créé est détruit plus bas.
    let statut = unsafe { BCryptCreateHash(BCRYPT_SHA256_ALG_HANDLE, &mut hachage, std::ptr::null_mut(), 0, std::ptr::null(), 0, 0) };
    if statut != 0 {
        return Err(format!("BCryptCreateHash : {statut}"));
    }
    let mut tampon = vec![0u8; 1 << 20];
    let resultat = (|| {
        loop {
            let lus = f.read(&mut tampon).map_err(|e| e.to_string())?;
            if lus == 0 {
                break;
            }
            // SAFETY: tampon valide de `lus` octets.
            let statut = unsafe { BCryptHashData(hachage, tampon.as_ptr(), lus as u32, 0) };
            if statut != 0 {
                return Err(format!("BCryptHashData : {statut}"));
            }
        }
        let mut sortie = [0u8; 32];
        // SAFETY: sortie de 32 octets, la taille d'un SHA-256.
        let statut = unsafe { BCryptFinishHash(hachage, sortie.as_mut_ptr(), 32, 0) };
        if statut != 0 {
            return Err(format!("BCryptFinishHash : {statut}"));
        }
        Ok(sortie.iter().map(|o| format!("{o:02x}")).collect())
    })();
    // SAFETY: handle créé ci-dessus, détruit une fois.
    unsafe { BCryptDestroyHash(hachage) };
    resultat
}

fn lire(racine: &Path) -> Vec<Envoi> {
    fs::read_to_string(racine.join(FICHIER)).ok().and_then(|t| serde_json::from_str(&t).ok()).unwrap_or_default()
}

fn ecrire(racine: &Path, liste: &[Envoi]) -> Result<(), String> {
    let texte = serde_json::to_string_pretty(liste).map_err(|e| e.to_string())?;
    fs::write(racine.join(FICHIER), texte).map_err(|e| format!("{FICHIER} : {e}"))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::claude::tests::faux_serveur;
    use crate::mcp::tests::dossier_temporaire;
    use crate::rejeu::Cliche;
    use std::sync::Mutex;

    fn video(dossier: &Path, contenu: &str) -> Envoi {
        let fichier = dossier.join("tuto.mp4");
        fs::write(&fichier, contenu).unwrap();
        Envoi { execution: "e1".into(), fichier, duree_ms: 5000, chapitres: vec![Chapitre { step: 1, start_ms: 0, end_ms: 5000, click_ms: Some(1200), ..Chapitre::default() }] }
    }

    #[test]
    fn empreinte_par_morceaux_egale_a_celle_d_un_bloc() {
        let dossier = dossier_temporaire("envoi-empreinte");
        let fichier = dossier.join("v.mp4");
        let contenu: Vec<u8> = (0..3_000_000u32).map(|i| (i % 251) as u8).collect();
        fs::write(&fichier, &contenu).unwrap();
        assert_eq!(empreinte(&fichier).unwrap(), crate::journal::empreinte(&contenu));
    }

    #[test]
    fn parties_envoyees_puis_assemblees() {
        let dossier = dossier_temporaire("envoi-parties");
        let envoi = video(&dossier, "AAAABBBBCC");
        let etat = json!({"status": "uploading", "part_size": 4, "received": [], "parts": [
            {"n": 1, "url": "http://stockage/1"}, {"n": 2, "url": "http://stockage/2"}, {"n": 3, "url": "http://stockage/3"}]});
        let (base, recues) = faux_serveur(vec![(201, etat.to_string()), (200, json!({"status": "processing"}).to_string())]);
        let mises = Mutex::new(Vec::new());
        let issue = envoyer(&Liaison::nouvelle(&base, "jeton".into()), &envoi, &|url, octets| {
            mises.lock().unwrap().push((url.to_string(), String::from_utf8(octets.to_vec()).unwrap()));
            Ok(())
        });
        assert_eq!(issue, Issue::Envoyee);
        let mises = mises.into_inner().unwrap();
        assert_eq!(mises.iter().map(|(_, o)| o.as_str()).collect::<Vec<_>>(), ["AAAA", "BBBB", "CC"]);
        let recues = recues.lock().unwrap();
        assert!(recues[0].starts_with("POST /api/agent/runs/e1/video HTTP/1.1"));
        let annonce: Value = serde_json::from_str(recues[0].split_once("\r\n\r\n").unwrap().1).unwrap();
        assert_eq!(annonce["size"], 10);
        assert_eq!(annonce["sha256"], crate::journal::empreinte(b"AAAABBBBCC"));
        assert_eq!(annonce["chapters"][0]["end_ms"], 5000);
        assert!(recues[1].starts_with("POST /api/agent/runs/e1/video/complete"));
    }

    #[test]
    fn les_captures_du_guide_partent_avec_la_video() {
        let dossier = dossier_temporaire("envoi-captures");
        let mut envoi = video(&dossier, "AAAA");
        envoi.chapitres[0].cliche = Cliche {
            point: Some([0.25, 0.5]),
            ecart: Some(0.2),
            avant: Some("avant_1.jpg".into()),
            apres: Some("apres_1.jpg".into()),
            ..Cliche::default()
        };
        fs::write(dossier.join("avant_1.jpg"), "AV").unwrap();
        fs::write(dossier.join("apres_1.jpg"), "AP").unwrap();
        let etat = json!({"status": "uploading", "part_size": 4, "parts": [{"n": 1, "url": "u1"}], "captures": [
            {"name": "avant_1.jpg", "url": "c1"}, {"name": "apres_1.jpg", "url": "c2"}, {"name": "../envois.json", "url": "x"}]});
        let (base, recues) = faux_serveur(vec![(201, etat.to_string()), (200, "{}".into())]);
        let mises = Mutex::new(Vec::new());
        let issue = envoyer(&Liaison::nouvelle(&base, "jeton".into()), &envoi, &|url, octets| {
            mises.lock().unwrap().push((url.to_string(), String::from_utf8(octets.to_vec()).unwrap()));
            Ok(())
        });
        assert_eq!(issue, Issue::Envoyee);
        let mises: Vec<(String, String)> = mises.into_inner().unwrap();
        let attendu = [("u1", "AAAA"), ("c1", "AV"), ("c2", "AP")].map(|(u, o)| (u.to_string(), o.to_string()));
        assert_eq!(mises, attendu, "les captures avant l'assemblage, aucun nom qui n'a pas été annoncé");
        let annonce: Value = serde_json::from_str(recues.lock().unwrap()[0].split_once("\r\n\r\n").unwrap().1).unwrap();
        assert_eq!(annonce["captures"], json!(["avant_1.jpg", "apres_1.jpg"]));
        assert_eq!(annonce["chapters"][0]["point"], json!([0.25, 0.5]));
        assert_eq!(annonce["chapters"][0]["apres"], "apres_1.jpg");
    }

    #[test]
    fn une_partie_perdue_est_redemandee_et_seule_elle_repart() {
        let dossier = dossier_temporaire("envoi-perdue");
        let envoi = video(&dossier, "AAAABBBB");
        let etat = |parts: Value| json!({"status": "uploading", "part_size": 4, "parts": parts}).to_string();
        let (base, _) = faux_serveur(vec![
            (201, etat(json!([{"n": 1, "url": "u1"}, {"n": 2, "url": "u2"}]))),
            (409, json!({"code": "parts_missing"}).to_string()),
            (200, etat(json!([{"n": 2, "url": "u2-neuf"}]))),
            (200, "{}".into()),
        ]);
        let mises = Mutex::new(Vec::new());
        let issue = envoyer(&Liaison::nouvelle(&base, "jeton".into()), &envoi, &|url, _| {
            mises.lock().unwrap().push(url.to_string());
            Ok(())
        });
        assert_eq!(issue, Issue::Envoyee);
        assert_eq!(mises.into_inner().unwrap(), ["u1", "u2", "u2-neuf"]);
    }

    #[test]
    fn coupure_garde_l_envoi_refus_le_retire() {
        let dossier = dossier_temporaire("envoi-coupure");
        let envoi = video(&dossier, "AAAA");
        // La plateforme ne répond pas : à reprendre.
        let personne = Liaison::nouvelle("http://127.0.0.1:9", "jeton".into());
        assert!(matches!(envoyer(&personne, &envoi, &|_, _| Ok(())), Issue::PlusTard(_)));

        ajouter(&dossier, envoi.clone()).unwrap();
        ajouter(&dossier, envoi.clone()).unwrap();
        assert_eq!(lire(&dossier).len(), 1, "une vidéo par exécution");
        assert_eq!(reprendre(&personne, &dossier), 0);
        assert_eq!(lire(&dossier), vec![envoi.clone()], "rien n'est perdu");

        let (base, _) = faux_serveur(vec![(409, json!({"code": "video_quota_exceeded"}).to_string())]);
        assert_eq!(reprendre(&Liaison::nouvelle(&base, "jeton".into()), &dossier), 0);
        assert!(lire(&dossier).is_empty(), "un refus de la plateforme ne se réessaie pas");
    }
}
