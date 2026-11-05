//! Ce que l'agent a fait, geste par geste, pour le journal signé de la plateforme (critère 6). Jamais une valeur
//! tapée ni une capture : seulement l'action, la décision, sa durée et l'empreinte de l'écran, qui reste sur le poste.
use std::sync::Mutex;

use serde_json::{Value, json};
use windows_sys::Win32::Security::Cryptography::{BCRYPT_SHA256_ALG_HANDLE, BCryptHash};

// ponytail: un seul tampon pour tout le processus. Une demande à la fois le vide ; deux en parallèle, il faudrait un tampon par exécution.
static EVENEMENTS: Mutex<Vec<Value>> = Mutex::new(Vec::new());

/// La raison tient dans une valeur du journal d'audit : 256 octets au plus.
const RAISON_MAX: usize = 250;

pub struct Evenement<'a> {
    pub phase: &'a str,
    pub etape: usize,
    pub action: &'a str,
    pub decision: &'a str,
    pub raison: &'a str,
    pub duree_ms: u128,
    pub ecran: Option<&'a [u8]>,
}

pub fn noter(e: Evenement) {
    let raison: String = e
        .raison
        .chars()
        .scan(0, |n, c| {
            *n += c.len_utf8();
            (*n <= RAISON_MAX).then_some(c)
        })
        .collect();
    let mut ligne = json!({"phase": e.phase, "step": e.etape, "action": e.action, "decision": e.decision,
        "reason": raison, "duration_ms": e.duree_ms as u64});
    if let Some(png) = e.ecran {
        ligne["screenshot_sha256"] = json!(empreinte(png));
    }
    EVENEMENTS.lock().unwrap_or_else(|p| p.into_inner()).push(ligne);
}

/// Les événements notés depuis le dernier appel.
pub fn vider() -> Vec<Value> {
    std::mem::take(&mut *EVENEMENTS.lock().unwrap_or_else(|p| p.into_inner()))
}

/// SHA-256 par Windows, sans dépendance de plus.
pub fn empreinte(octets: &[u8]) -> String {
    let mut sortie = [0u8; 32];
    // SAFETY: tampons valides de la taille annoncée ; le pseudo-handle SHA-256 n'a pas à être ouvert.
    let statut = unsafe {
        BCryptHash(BCRYPT_SHA256_ALG_HANDLE, std::ptr::null(), 0, octets.as_ptr(), octets.len() as u32, sortie.as_mut_ptr(), 32)
    };
    assert_eq!(statut, 0, "BCryptHash");
    sortie.iter().map(|o| format!("{o:02x}")).collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sha256_connu_et_raison_bornee() {
        assert_eq!(empreinte(b"abc"), "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad");
        let longue = "é".repeat(400);
        noter(Evenement {
            phase: "essai-journal",
            etape: 1,
            action: "key",
            decision: "fait",
            raison: &longue,
            duree_ms: 12,
            ecran: Some(b"abc"),
        });
        // Les autres tests notent aussi : on ne garde que cette ligne.
        let lignes: Vec<Value> = vider().into_iter().filter(|l| l["phase"] == "essai-journal").collect();
        assert_eq!(lignes.len(), 1);
        assert_eq!(lignes[0]["reason"].as_str().unwrap().len(), RAISON_MAX, "125 « é », en octets");
        assert_eq!(lignes[0]["screenshot_sha256"], empreinte(b"abc"));
    }
}
