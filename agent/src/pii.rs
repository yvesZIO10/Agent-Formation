//! Lot 14, PR 14.4 : Détection et floutage/caviardage local des données personnelles (PII)
//! côté poste Windows **avant tout encodage JPEG ou upload vers le stockage**.
//!
//! - Validation Luhn stricte (ISO/IEC 7812) pour éviter les faux positifs sur les numéros de commande/facture.
//! - Détection locale des adresses e-mail, IBAN, cartes bancaires Luhn, téléphones formatés et jetons/secrets.
//! - Floutage par blocs sur tampon RGBA (`flouter_zones_rgba`) avant encodage JPEG.

pub const MASQUE_PII: &str = "[PII MASQUÉE]";

/// Vérifie la somme de contrôle de Luhn (13 à 19 chiffres, rejette les suites identiques).
pub fn est_luhn_valide(brut: &str) -> bool {
    let chiffres: Vec<u8> = brut
        .bytes()
        .filter(|b| b.is_ascii_digit())
        .map(|b| b - b'0')
        .collect();
    if chiffres.len() < 13 || chiffres.len() > 19 {
        return false;
    }
    if chiffres.iter().all(|&d| d == chiffres[0]) {
        return false;
    }
    let mut somme: u32 = 0;
    let mut doubler = false;
    for &d in chiffres.iter().rev() {
        let mut n = d as u32;
        if doubler {
            n *= 2;
            if n > 9 {
                n -= 9;
            }
        }
        somme += n;
        doubler = !doubler;
    }
    somme % 10 == 0
}

fn est_email_token(tok: &str) -> bool {
    let t = tok.trim_matches(|c: char| matches!(c, ',' | ';' | '.' | ':' | '(' | ')' | '<' | '>' | '"' | '\''));
    let Some((local, dom)) = t.split_once('@') else {
        return false;
    };
    if local.is_empty() || dom.is_empty() || dom.contains('@') {
        return false;
    }
    let Some((host, tld)) = dom.rsplit_once('.') else {
        return false;
    };
    !host.is_empty()
        && tld.len() >= 2
        && tld.bytes().all(|b| b.is_ascii_alphabetic())
        && local
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_' | b'%' | b'+' | b'-'))
        && host
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'-'))
}

fn est_secret_token(tok: &str) -> bool {
    let t = tok.trim_matches(|c: char| matches!(c, ',' | ';' | '"' | '\''));
    (t.starts_with("sk-") && t.len() >= 19)
        || (t.starts_with("ghp_") && t.len() >= 24)
        || (t.starts_with("dbx_scim_") && t.len() >= 25)
        || (t.starts_with("eyJ") && t.matches('.').count() == 2 && t.len() >= 36)
}

fn est_iban_compact(s: &str) -> bool {
    let compact: String = s.chars().filter(|c| c.is_ascii_alphanumeric()).collect();
    if compact.len() < 15 || compact.len() > 34 {
        return false;
    }
    let bytes = compact.as_bytes();
    bytes[0].is_ascii_uppercase()
        && bytes[1].is_ascii_uppercase()
        && bytes[2].is_ascii_digit()
        && bytes[3].is_ascii_digit()
}

/// Détecte si un texte contient au moins une PII (e-mail, IBAN, carte Luhn, téléphone formaté ou jeton/secret).
pub fn contient_pii(texte: &str) -> bool {
    if texte.is_empty() {
        return false;
    }
    caviarder_texte_pii(texte) != texte
}

/// Caviarde localement toute PII détectée dans une chaîne avant écriture dans `guide.json` ou les journaux.
pub fn caviarder_texte_pii(texte: &str) -> String {
    if texte.is_empty() {
        return String::new();
    }

    // 1. Masquage par jetons (e-mail, secrets, IBAN sans espaces)
    let mut mots: Vec<String> = Vec::new();
    for mot in texte.split_whitespace() {
        if est_email_token(mot) || est_secret_token(mot) || est_iban_compact(mot) {
            mots.push(MASQUE_PII.to_string());
        } else {
            mots.push(mot.to_string());
        }
    }
    let mut resultat = mots.join(" ");

    // 2. IBAN avec espaces (ex. "FR76 3000 6000 0112 3456 7890 189")
    resultat = masquer_sequences_iban(&resultat);

    // 3. Cartes bancaires (validation Luhn stricte) & téléphones internationaux/formatés
    resultat = masquer_cartes_et_telephones(&resultat);

    resultat
}

fn masquer_sequences_iban(input: &str) -> String {
    let bytes = input.as_bytes();
    let mut out = String::with_capacity(input.len());
    let mut i = 0;
    while i < bytes.len() {
        if i + 4 <= bytes.len()
            && (i == 0 || !bytes[i - 1].is_ascii_alphanumeric())
            && bytes[i].is_ascii_uppercase()
            && bytes[i + 1].is_ascii_uppercase()
            && bytes[i + 2].is_ascii_digit()
            && bytes[i + 3].is_ascii_digit()
        {
            let mut j = i + 4;
            let mut alnum = 4usize;
            while j < bytes.len() && alnum <= 34 {
                let b = bytes[j];
                if b.is_ascii_uppercase() || b.is_ascii_digit() {
                    alnum += 1;
                    j += 1;
                } else if (b == b' ' || b == b'-')
                    && j + 1 < bytes.len()
                    && (bytes[j + 1].is_ascii_uppercase() || bytes[j + 1].is_ascii_digit())
                {
                    j += 1;
                } else {
                    break;
                }
            }
            if (15..=34).contains(&alnum) && (j == bytes.len() || !bytes[j].is_ascii_alphanumeric()) {
                out.push_str(MASQUE_PII);
                i = j;
                continue;
            }
        }
        let ch = input[i..].chars().next().unwrap();
        out.push(ch);
        i += ch.len_utf8();
    }
    out
}

fn masquer_cartes_et_telephones(input: &str) -> String {
    let bytes = input.as_bytes();
    let mut out = String::with_capacity(input.len());
    let mut i = 0;
    while i < bytes.len() {
        let starts_intl = bytes[i] == b'+' && i + 1 < bytes.len() && bytes[i + 1].is_ascii_digit();
        let starts_digit = bytes[i].is_ascii_digit() && (i == 0 || (!bytes[i - 1].is_ascii_digit() && bytes[i - 1] != b'+'));
        if starts_intl || starts_digit {
            let mut j = if starts_intl { i + 1 } else { i };
            let mut digits = 0usize;
            let mut has_sep = starts_intl;
            while j < bytes.len() {
                let b = bytes[j];
                if b.is_ascii_digit() {
                    digits += 1;
                    j += 1;
                } else if matches!(b, b' ' | b'-' | b'.' | b'(' | b')')
                    && j + 1 < bytes.len()
                    && (bytes[j + 1].is_ascii_digit() || bytes[j + 1] == b'(' || bytes[j + 1] == b' ')
                {
                    has_sep = true;
                    j += 1;
                } else {
                    break;
                }
            }
            let slice = &input[i..j];
            if !starts_intl && est_luhn_valide(slice) {
                out.push_str(MASQUE_PII);
                i = j;
                continue;
            }
            let min_phone = if starts_intl { 8 } else { 10 };
            if has_sep && (min_phone..=15).contains(&digits) {
                out.push_str(MASQUE_PII);
                i = j;
                continue;
            }
        }
        let ch = input[i..].chars().next().unwrap();
        out.push(ch);
        i += ch.len_utf8();
    }
    out
}

/// Floute localement (pixelisation par blocs 12×12) une liste de zones `(x, y, w, h)`
/// directement sur un tampon RGB (3 octets/pixel, format `ecran::Image::rgb`) **avant** encodage JPEG/PNG.
pub fn flouter_zones_rgb(rgb: &mut [u8], largeur: u32, hauteur: u32, zones: &[(u32, u32, u32, u32)]) {
    if rgb.len() < (largeur as usize) * (hauteur as usize) * 3 {
        return;
    }
    const BLOC: u32 = 12;
    for &(zx, zy, zw, zh) in zones {
        let x0 = zx.min(largeur);
        let y0 = zy.min(hauteur);
        let x1 = zx.saturating_add(zw).min(largeur);
        let y1 = zy.saturating_add(zh).min(hauteur);
        if x1 <= x0 || y1 <= y0 {
            continue;
        }
        let mut by = y0;
        while by < y1 {
            let by_end = (by + BLOC).min(y1);
            let mut bx = x0;
            while bx < x1 {
                let bx_end = (bx + BLOC).min(x1);
                let mut r_sum: u64 = 0;
                let mut g_sum: u64 = 0;
                let mut b_sum: u64 = 0;
                let mut count: u64 = 0;
                for y in by..by_end {
                    for x in bx..bx_end {
                        let idx = ((y * largeur + x) * 3) as usize;
                        r_sum += rgb[idx] as u64;
                        g_sum += rgb[idx + 1] as u64;
                        b_sum += rgb[idx + 2] as u64;
                        count += 1;
                    }
                }
                if count > 0 {
                    let r = (r_sum / count) as u8;
                    let g = (g_sum / count) as u8;
                    let b = (b_sum / count) as u8;
                    for y in by..by_end {
                        for x in bx..bx_end {
                            let idx = ((y * largeur + x) * 3) as usize;
                            rgb[idx] = r;
                            rgb[idx + 1] = g;
                            rgb[idx + 2] = b;
                        }
                    }
                }
                bx += BLOC;
            }
            by += BLOC;
        }
    }
}

/// Caviarde sur place les champs textuels (`cible`, `avant`, `attendu`, `valeur`) d'un `guide.json`
/// avant qu'il ne quitte le poste Windows.
pub fn caviarder_guide_json(guide: &mut serde_json::Value) {
    let Some(etapes) = guide.get_mut("etapes").and_then(|v| v.as_array_mut()) else {
        return;
    };
    for etape in etapes {
        let Some(obj) = etape.as_object_mut() else {
            continue;
        };
        for cle in ["cible", "avant", "attendu"] {
            if let Some(s) = obj.get(cle).and_then(|v| v.as_str()).map(String::from) {
                let nettoye = caviarder_texte_pii(&s);
                if nettoye != s {
                    obj.insert(cle.to_string(), serde_json::Value::String(nettoye));
                }
            }
        }
        if let Some(val) = obj.get("valeur").and_then(|v| v.as_str()).map(String::from)
            && contient_pii(&val)
        {
            obj.insert("valeur".to_string(), serde_json::Value::String(String::new()));
        }
    }
}

/// Floute localement (pixelisation par blocs 12×12) une liste de zones `(x, y, w, h)`
/// directement sur un tampon RGBA **avant** encodage JPEG ou upload S3.
pub fn flouter_zones_rgba(rgba: &mut [u8], largeur: u32, hauteur: u32, zones: &[(u32, u32, u32, u32)]) {
    if rgba.len() < (largeur as usize) * (hauteur as usize) * 4 {
        return;
    }
    const BLOC: u32 = 12;
    for &(zx, zy, zw, zh) in zones {
        let x0 = zx.min(largeur);
        let y0 = zy.min(hauteur);
        let x1 = zx.saturating_add(zw).min(largeur);
        let y1 = zy.saturating_add(zh).min(hauteur);
        if x1 <= x0 || y1 <= y0 {
            continue;
        }
        let mut by = y0;
        while by < y1 {
            let by_end = (by + BLOC).min(y1);
            let mut bx = x0;
            while bx < x1 {
                let bx_end = (bx + BLOC).min(x1);
                let mut r_sum: u64 = 0;
                let mut g_sum: u64 = 0;
                let mut b_sum: u64 = 0;
                let mut count: u64 = 0;
                for y in by..by_end {
                    for x in bx..bx_end {
                        let idx = ((y * largeur + x) * 4) as usize;
                        r_sum += rgba[idx] as u64;
                        g_sum += rgba[idx + 1] as u64;
                        b_sum += rgba[idx + 2] as u64;
                        count += 1;
                    }
                }
                if count > 0 {
                    let r = (r_sum / count) as u8;
                    let g = (g_sum / count) as u8;
                    let b = (b_sum / count) as u8;
                    for y in by..by_end {
                        for x in bx..bx_end {
                            let idx = ((y * largeur + x) * 4) as usize;
                            rgba[idx] = r;
                            rgba[idx + 1] = g;
                            rgba[idx + 2] = b;
                        }
                    }
                }
                bx += BLOC;
            }
            by += BLOC;
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn luhn_valide_carte_et_rejette_faux_positifs() {
        assert!(est_luhn_valide("4532 0151 1283 0366"));
        assert!(!est_luhn_valide("4532-0151-1283-0367"));
        assert!(!est_luhn_valide("0000000000000000"));
        assert!(!est_luhn_valide("1234567890"));
    }

    #[test]
    fn caviarde_email_iban_carte_tel_secret_sans_faux_positif() {
        assert_eq!(caviarder_texte_pii("Contact awa@corp.ci"), format!("Contact {MASQUE_PII}"));
        assert_eq!(
            caviarder_texte_pii("IBAN FR76 3000 6000 0112 3456 7890 189"),
            format!("IBAN {MASQUE_PII}")
        );
        assert_eq!(
            caviarder_texte_pii("Carte 4532 0151 1283 0366"),
            format!("Carte {MASQUE_PII}")
        );
        assert_eq!(
            caviarder_texte_pii("Tel +225 07 08 09 10 11"),
            format!("Tel {MASQUE_PII}")
        );
        assert_eq!(
            caviarder_texte_pii("Jeton dbx_scim_0123456789abcdef0123456789abcdef"),
            format!("Jeton {MASQUE_PII}")
        );
        assert!(!contient_pii("Facture FAC-2026-0042 validée"));
    }

    #[test]
    fn flouter_zones_rgba_homogeneise_le_bloc_sans_toucher_lexterieur() {
        let mut buf = vec![0u8; 24 * 24 * 4];
        // Pixel (0,0) rouge, pixel (1,0) bleu -> dans la zone floutée (0,0,12,12) ils deviennent identiques.
        buf[0] = 240;
        buf[4 + 2] = 240;
        // Pixel (20,20) vert -> hors zone, doit rester intact.
        let ext = ((20 * 24 + 20) * 4) as usize;
        buf[ext + 1] = 200;

        flouter_zones_rgba(&mut buf, 24, 24, &[(0, 0, 12, 12)]);
        assert_eq!(buf[0], buf[4]);
        assert_eq!(buf[2], buf[6]);
        assert_eq!(buf[ext + 1], 200);
    }

    #[test]
    fn flouter_zones_rgb_et_caviarder_guide_json_localement() {
        let mut rgb = vec![0u8; 24 * 24 * 3];
        rgb[0] = 240; // (0,0) rouge
        rgb[3 + 2] = 240; // (1,0) bleu
        let ext = ((20 * 24 + 20) * 3) as usize;
        rgb[ext + 1] = 200; // (20,20) vert hors zone

        flouter_zones_rgb(&mut rgb, 24, 24, &[(0, 0, 12, 12)]);
        assert_eq!(rgb[0], rgb[3]);
        assert_eq!(rgb[2], rgb[5]);
        assert_eq!(rgb[ext + 1], 200);

        let mut guide = serde_json::json!({
            "etapes": [
                {
                    "action": "type",
                    "cible": "Champ e-mail pour awa@corp.ci",
                    "valeur": "awa@corp.ci",
                    "avant": "Formulaire FR76 3000 6000 0112 3456 7890 189",
                    "attendu": "Carte 4532 0151 1283 0366 enregistrée"
                }
            ]
        });
        caviarder_guide_json(&mut guide);
        assert_eq!(guide["etapes"][0]["cible"], format!("Champ e-mail pour {MASQUE_PII}"));
        assert_eq!(guide["etapes"][0]["valeur"], "");
        assert_eq!(guide["etapes"][0]["avant"], format!("Formulaire {MASQUE_PII}"));
        assert_eq!(guide["etapes"][0]["attendu"], format!("Carte {MASQUE_PII} enregistrée"));
    }
}
