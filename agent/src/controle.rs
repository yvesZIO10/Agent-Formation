//! Le contrôle du résultat, séparé de l'agent : il lit le fichier produit, jamais l'écran (`controle_*` de `lot0.py`).
//! Un docx et un xlsx sont des zip de XML : un lecteur de zip et des recherches de texte suffisent.
use std::collections::HashMap;
use std::fs;
use std::path::Path;
use std::process::{Command, Stdio};
use std::sync::mpsc;
use std::thread;
use std::time::Duration;

use serde::{Deserialize, Serialize};

const TAILLE_MAX: usize = 256 * 1024 * 1024; // une partie de zip décompressée
const DELAI_ACCESS: Duration = Duration::from_secs(120);

// Écrit à la main pour ne rien interpoler : le chemin et la requête passent par l'environnement.
const SCRIPT_ACCESS: &str = "[Console]::OutputEncoding = [Text.Encoding]::UTF8;
$a = New-Object -ComObject Access.Application;
$a.OpenCurrentDatabase($env:AGENT_BASE);
$r = $a.CurrentDb().OpenRecordset($env:AGENT_SQL);
while (-not $r.EOF) { (@($r.Fields) | ForEach-Object { [string]$_.Value }) -join '|'; $r.MoveNext() };
$a.CloseCurrentDatabase(); $a.Quit()";

/// Une vérification. À plat, pour rester simple à écrire pour le modèle et à relire pour une personne :
/// `xml` cherche dans une partie du zip, `texte` dans le texte d'un docx, `cellule` dans une cellule du premier
/// onglet d'un xlsx, `requete` dans le résultat d'une requête sur un accdb.
#[derive(Clone, Debug, Default, Deserialize, PartialEq, Serialize)]
#[serde(default)]
pub struct Regle {
    pub genre: String,
    pub partie: String,
    pub cellule: String,
    pub sql: String,
    pub contient: String,
    pub absent: bool,
    pub gras: bool,
}

fn u16_a(octets: &[u8], i: usize) -> Option<usize> {
    Some(u16::from_le_bytes(octets.get(i..i + 2)?.try_into().ok()?) as usize)
}

fn u32_a(octets: &[u8], i: usize) -> Option<usize> {
    Some(u32::from_le_bytes(octets.get(i..i + 4)?.try_into().ok()?) as usize)
}

/// Lit le répertoire central d'un zip. Rend le contenu de chaque partie.
fn lire_zip(octets: &[u8]) -> Option<HashMap<String, Vec<u8>>> {
    let fin = octets.windows(4).rposition(|m| m == b"PK\x05\x06")?;
    let (nombre, mut position) = (u16_a(octets, fin + 10)?, u32_a(octets, fin + 16)?);
    let mut parties = HashMap::new();
    for _ in 0..nombre {
        if octets.get(position..position + 4)? != b"PK\x01\x02" {
            return None;
        }
        let (methode, comprime) = (u16_a(octets, position + 10)?, u32_a(octets, position + 20)?);
        let (long_nom, long_extra, long_note) =
            (u16_a(octets, position + 28)?, u16_a(octets, position + 30)?, u16_a(octets, position + 32)?);
        let locale = u32_a(octets, position + 42)?;
        let nom = String::from_utf8_lossy(octets.get(position + 46..position + 46 + long_nom)?).into_owned();
        let debut = locale + 30 + u16_a(octets, locale + 26)? + u16_a(octets, locale + 28)?;
        let brut = octets.get(debut..debut + comprime)?;
        let contenu = match methode {
            0 => brut.to_vec(),
            8 => miniz_oxide::inflate::decompress_to_vec_with_limit(brut, TAILLE_MAX).ok()?,
            _ => return None,
        };
        parties.insert(nom, contenu);
        position += 46 + long_nom + long_extra + long_note;
    }
    Some(parties)
}

fn decoder(texte: &str) -> String {
    let t = texte.replace("&lt;", "<").replace("&gt;", ">").replace("&quot;", "\"").replace("&apos;", "'");
    t.replace("&amp;", "&")
}

fn lettres(texte: &str, ouvrant: &str, fermant: &str) -> String {
    let (mut sortie, mut reste) = (String::new(), texte);
    while let Some(i) = reste.find(ouvrant) {
        reste = &reste[i + ouvrant.len()..];
        // `<w:t` ne doit pas prendre `<w:tab/>` ni `<w:tbl>`.
        if !reste.starts_with([' ', '>']) {
            continue;
        }
        let (Some(debut), Some(fin)) = (reste.find('>'), reste.find(fermant)) else { break };
        if debut < fin {
            sortie.push_str(&decoder(&reste[debut + 1..fin]));
        }
        reste = &reste[fin..];
    }
    sortie
}

/// Le texte d'un docx, un paragraphe par ligne. Un mot peut être coupé en plusieurs `<w:t>`.
fn texte_docx(xml: &str) -> String {
    xml.split("</w:p>").map(|p| lettres(p, "<w:t", "</w:t>")).collect::<Vec<_>>().join("\n")
}

fn attribut<'a>(balise: &'a str, nom: &str) -> Option<&'a str> {
    let debut = balise.find(&format!(" {nom}=\""))? + nom.len() + 3;
    Some(&balise[debut..debut + balise[debut..].find('"')?])
}

/// `<c r="B6" ...>...</c>`. Excel et openpyxl écrivent `r` en premier.
fn cellule<'a>(feuille: &'a str, nom: &str) -> Option<&'a str> {
    let debut = feuille.find(&format!("<c r=\"{nom}\""))?;
    let reste = &feuille[debut..];
    let vide = reste.find("/>").filter(|&i| !reste[..i].contains('>'));
    Some(&reste[..vide.map_or(reste.find("</c>")?, |i| i + 2)])
}

/// La formule de la cellule, sinon sa valeur.
fn contenu_cellule(xml: &str, chaines: &str) -> String {
    let formule = lettres(xml, "<f", "</f>");
    if !formule.is_empty() {
        return format!("={formule}");
    }
    let valeur = lettres(xml, "<v", "</v>");
    if attribut(xml, "t") == Some("s") {
        let numero: usize = valeur.parse().unwrap_or(usize::MAX);
        return chaines.split("</si>").nth(numero).map(|si| lettres(si, "<t", "</t>")).unwrap_or_default();
    }
    if valeur.is_empty() { lettres(xml, "<t", "</t>") } else { valeur }
}

/// `style` indexe `cellXfs`, dont `fontId` indexe `fonts`.
fn cellule_grasse(xml: &str, styles: &str) -> bool {
    let trouver = || {
        let style: usize = attribut(xml, "s")?.parse().ok()?;
        let formats = &styles[styles.find("<cellXfs")?..];
        let format = formats[..formats.find("</cellXfs>")?].split("<xf ").nth(style + 1)?;
        let police: usize = attribut(&format!(" {format}"), "fontId")?.parse().ok()?;
        let polices = &styles[styles.find("<fonts")?..];
        let police = polices[..polices.find("</fonts>")?].split("<font>").nth(police + 1)?;
        Some(police.contains("<b/>") || police.contains("<b "))
    };
    trouver().unwrap_or(false)
}

fn sans_espaces(texte: &str) -> String {
    texte.split_whitespace().collect::<String>().to_uppercase()
}

/// Excel affiche `=SOMME(` mais enregistre `SUM(`. Les plus longs d'abord : `NB.SI(` avant `SI(`.
// ponytail: les fonctions courantes seulement. Une autre fonction française échoue au contrôle, sans faux succès.
const FONCTIONS: [(&str, &str); 8] = [
    ("SOMME.SI(", "SUMIF("),
    ("NB.SI(", "COUNTIF("),
    ("MOYENNE(", "AVERAGE("),
    ("ARRONDI(", "ROUND("),
    ("SOMME(", "SUM("),
    ("NB(", "COUNT("),
    ("SI(", "IF("),
    (";", ","),
];

fn en_anglais(formule: &str) -> String {
    let mut sortie = sans_espaces(formule);
    if sortie.starts_with('=') {
        for (fr, en) in FONCTIONS {
            sortie = sortie.replace(fr, en);
        }
    }
    sortie
}

/// Word en français corrige la frappe : espace insécable avant « : », apostrophe courbe.
fn typographie(texte: &str) -> String {
    texte.replace(['\u{a0}', '\u{202f}'], " ").replace('\u{2019}', "'")
}

fn partie(parties: &HashMap<String, Vec<u8>>, nom: &str) -> String {
    parties.get(nom).map(|p| String::from_utf8_lossy(p).into_owned()).unwrap_or_default()
}

fn verifier_zip(parties: &HashMap<String, Vec<u8>>, regle: &Regle) -> Result<bool, String> {
    match regle.genre.as_str() {
        "xml" => {
            // `word/header*.xml` : le logiciel numérote lui-même ses en-têtes, une des parties doit convenir.
            let (debut, fin) = regle.partie.split_once('*').unwrap_or((&regle.partie, ""));
            let choisies: Vec<String> = parties
                .keys()
                .filter(|nom| match regle.partie.contains('*') {
                    true => nom.len() >= debut.len() + fin.len() && nom.starts_with(debut) && nom.ends_with(fin),
                    false => **nom == regle.partie,
                })
                .map(|nom| partie(parties, nom))
                .collect();
            if choisies.is_empty() {
                return Err(format!("partie absente : {}", regle.partie));
            }
            Ok(choisies.iter().any(|p| p.contains(&regle.contient)) != regle.absent)
        }
        "texte" => {
            let texte = typographie(&texte_docx(&partie(parties, "word/document.xml")));
            Ok(texte.contains(&typographie(&regle.contient)) != regle.absent)
        }
        "cellule" => {
            let feuille = partie(parties, "xl/worksheets/sheet1.xml");
            let Some(xml) = cellule(&feuille, &regle.cellule) else { return Ok(regle.absent) };
            let contenu = contenu_cellule(xml, &partie(parties, "xl/sharedStrings.xml"));
            let attendu = sans_espaces(&contenu).contains(&en_anglais(&regle.contient));
            Ok(attendu && (!regle.gras || cellule_grasse(xml, &partie(parties, "xl/styles.xml"))))
        }
        autre => Err(format!("règle {autre} sur ce fichier")),
    }
}

/// Comme `lignes_access` du lot 0 : seul Access sait lire ses bases sur ce poste.
fn requete_access(base: &Path, sql: &str) -> Result<String, String> {
    let mut commande = Command::new("powershell");
    commande.args(["-NoProfile", "-NonInteractive", "-Command", SCRIPT_ACCESS]);
    commande.env("AGENT_BASE", base).env("AGENT_SQL", sql).env_remove("ANTHROPIC_API_KEY");
    let enfant = commande.stdin(Stdio::null()).stdout(Stdio::piped()).stderr(Stdio::piped()).spawn();
    let enfant = enfant.map_err(|e| format!("contrôle Access : {e}"))?;
    let (envoi, reception) = mpsc::channel();
    thread::spawn(move || envoi.send(enfant.wait_with_output()));
    // ponytail: une base bloquée laisse ce PowerShell tourner, le temps qu'Access réponde. Le tuer si ça gêne.
    let sortie = reception.recv_timeout(DELAI_ACCESS).map_err(|_| "contrôle Access : pas de réponse")?;
    let sortie = sortie.map_err(|e| format!("contrôle Access : {e}"))?;
    if !sortie.status.success() {
        return Err(format!("contrôle Access : {}", String::from_utf8_lossy(&sortie.stderr)));
    }
    Ok(String::from_utf8_lossy(&sortie.stdout).into_owned())
}

/// Le fichier est-il conforme à toutes les règles ? Une erreur dit que le contrôle n'a pas pu se faire.
pub fn controler(document: &Path, regles: &[Regle]) -> Result<bool, String> {
    let extension = document.extension().unwrap_or_default().to_string_lossy().to_lowercase();
    if extension == "accdb" {
        for regle in regles {
            if regle.genre != "requete" {
                return Err(format!("règle {} sur une base Access", regle.genre));
            }
            let lignes = requete_access(document, &regle.sql)?;
            if lignes.lines().any(|l| l.trim() == regle.contient) == regle.absent {
                return Ok(false);
            }
        }
        return Ok(true);
    }
    let octets = fs::read(document).map_err(|e| format!("{}: {e}", document.display()))?;
    let parties = lire_zip(&octets).ok_or_else(|| format!("{} : zip illisible", document.display()))?;
    for regle in regles {
        if !verifier_zip(&parties, regle)? {
            return Ok(false);
        }
    }
    Ok(true)
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use crate::mcp::tests::dossier_temporaire;

    /// Un zip comme ceux d'Office : une partie comprimée, une stockée.
    pub fn zip(parties: &[(&str, &str)]) -> Vec<u8> {
        let (mut corps, mut central) = (Vec::new(), Vec::new());
        for (i, (nom, contenu)) in parties.iter().enumerate() {
            let methode: u16 = if i % 2 == 0 { 8 } else { 0 };
            let donnees = match methode {
                8 => miniz_oxide::deflate::compress_to_vec(contenu.as_bytes(), 6),
                _ => contenu.as_bytes().to_vec(),
            };
            let position = corps.len() as u32;
            let tailles = [(donnees.len() as u32).to_le_bytes(), (contenu.len() as u32).to_le_bytes()].concat();
            let long = (nom.len() as u16).to_le_bytes();
            corps.extend(b"PK\x03\x04");
            corps.extend([0; 4]);
            corps.extend(methode.to_le_bytes());
            corps.extend([0; 8]);
            corps.extend(&tailles);
            corps.extend(long);
            corps.extend([0; 2]);
            corps.extend(nom.as_bytes());
            corps.extend(&donnees);
            central.extend(b"PK\x01\x02");
            central.extend([0; 6]);
            central.extend(methode.to_le_bytes());
            central.extend([0; 8]);
            central.extend(&tailles);
            central.extend(long);
            central.extend([0; 12]);
            central.extend(position.to_le_bytes());
            central.extend(nom.as_bytes());
        }
        let (taille, debut) = (central.len() as u32, corps.len() as u32);
        corps.extend(central);
        corps.extend(b"PK\x05\x06");
        corps.extend([0; 4]);
        corps.extend([(parties.len() as u16).to_le_bytes(), (parties.len() as u16).to_le_bytes()].concat());
        corps.extend(taille.to_le_bytes());
        corps.extend(debut.to_le_bytes());
        corps.extend([0; 2]);
        corps
    }

    fn ecrire(nom: &str, parties: &[(&str, &str)]) -> std::path::PathBuf {
        let chemin = dossier_temporaire(&format!("controle-{nom}")).join(nom);
        fs::write(&chemin, zip(parties)).unwrap();
        chemin
    }

    fn xml(partie: &str, contient: &str) -> Regle {
        Regle { genre: "xml".into(), partie: partie.into(), contient: contient.into(), ..Regle::default() }
    }

    fn texte(contient: &str, absent: bool) -> Regle {
        Regle { genre: "texte".into(), contient: contient.into(), absent, ..Regle::default() }
    }

    fn case(nom: &str, contient: &str, gras: bool) -> Regle {
        Regle { genre: "cellule".into(), cellule: nom.into(), contient: contient.into(), gras, ..Regle::default() }
    }

    const DOCX: &str = r#"<w:document><w:body><w:p><w:r><w:t>La so</w:t></w:r><w:r><w:t xml:space="preserve">ciété &amp; co</w:t></w:r><w:r><w:tab/></w:r></w:p>
        <w:sectPr><w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/><w:pgMar w:left="720"/></w:sectPr></w:body></w:document>"#;

    #[test]
    fn word_paysage_et_marges_comme_le_lot_0() {
        let doc = ecrire("paysage.docx", &[("[Content_Types].xml", "<Types/>"), ("word/document.xml", DOCX)]);
        let paysage = xml("word/document.xml", "w:orient=\"landscape\"");
        let marges = xml("word/document.xml", "w:left=\"720\"");
        assert_eq!(controler(&doc, &[paysage, marges]), Ok(true));
        assert_eq!(controler(&doc, &[xml("word/document.xml", "w:left=\"1440\"")]), Ok(false));
        assert!(controler(&doc, &[xml("word/footer1.xml", "x")]).is_err(), "une partie absente n'est pas un succès");
    }

    #[test]
    fn etoile_pour_une_partie_numerotee_par_le_logiciel() {
        let parties =
            [("word/document.xml", DOCX), ("word/header1.xml", "<w:hdr/>"), ("word/header2.xml", "<w:t>Confidentiel</w:t>")];
        let doc = ecrire("entete.docx", &parties);
        assert_eq!(controler(&doc, &[xml("word/header*.xml", "Confidentiel")]), Ok(true), "header2 suffit");
        assert_eq!(controler(&doc, &[xml("word/header1.xml", "Confidentiel")]), Ok(false));
        let absent = Regle { absent: true, ..xml("word/header*.xml", "Confidentiel") };
        assert_eq!(controler(&doc, &[absent]), Ok(false), "absent veut dire dans aucune");
        assert!(controler(&doc, &[xml("word/footer*.xml", "x")]).is_err(), "aucune partie n'est pas un succès");
    }

    #[test]
    fn texte_coupe_en_plusieurs_morceaux() {
        let doc = ecrire("morceaux.docx", &[("word/document.xml", DOCX)]);
        assert_eq!(controler(&doc, &[texte("La société & co", false)]), Ok(true));
        assert_eq!(controler(&doc, &[texte("société", true)]), Ok(false), "le mot devait disparaître");
        assert_eq!(controler(&doc, &[texte("entreprise", true)]), Ok(true));
        let francais =
            "<w:document><w:body><w:p><w:r><w:t>TTC\u{a0}: 600,00\u{a0}€ l\u{2019}an</w:t></w:r></w:p></w:body></w:document>";
        let doc = ecrire("francais.docx", &[("word/document.xml", francais)]);
        assert_eq!(controler(&doc, &[texte("TTC : 600,00 € l'an", false)]), Ok(true), "corrections de Word");
    }

    const FEUILLE: &str = r#"<worksheet><sheetData><row r="1"><c r="A1" s="1" t="s"><v>0</v></c><c r="B1" s="2" t="s"><v>1</v></c></row>
        <row r="2"><c r="A2"/><c r="B2"><v>1200</v></c></row>
        <row r="6"><c r="B6"><f>SUM(B2:B5)</f><v>10470</v></c></row></sheetData></worksheet>"#;
    const CHAINES: &str = "<sst><si><t>Poste</t></si><si><t>Montant</t></si></sst>";
    const STYLES: &str = r#"<styleSheet><fonts count="2"><font><sz val="11"/></font><font><b/><sz val="11"/></font></fonts>
        <cellXfs count="3"><xf numFmtId="0" fontId="0"/><xf numFmtId="0" fontId="1"/><xf numFmtId="0" fontId="0"/></cellXfs></styleSheet>"#;

    #[test]
    fn excel_formule_valeur_et_gras_comme_le_lot_0() {
        let parties = [("xl/worksheets/sheet1.xml", FEUILLE), ("xl/sharedStrings.xml", CHAINES), ("xl/styles.xml", STYLES)];
        let classeur = ecrire("b.xlsx", &parties);
        assert_eq!(controler(&classeur, &[case("B6", "=sum(B2:B5", false)]), Ok(true));
        assert_eq!(controler(&classeur, &[case("B6", "=SUM(B2:B4", false)]), Ok(false));
        assert_eq!(controler(&classeur, &[case("B6", "=SOMME(B2:B5)", false)]), Ok(true), "Excel enregistre SUM");
        assert_eq!(controler(&classeur, &[case("B6", "=SOMME(B2:B4)", false)]), Ok(false));
        assert_eq!(en_anglais("=SI(NB.SI(A1:A5;\"x\")>0;1;0)"), "=IF(COUNTIF(A1:A5,\"X\")>0,1,0)");
        assert_eq!(en_anglais("SOMME"), "SOMME", "une valeur reste telle quelle");
        assert_eq!(controler(&classeur, &[case("A1", "Poste", true)]), Ok(true));
        assert_eq!(controler(&classeur, &[case("B1", "Montant", true)]), Ok(false), "B1 n'est pas gras");
        assert_eq!(controler(&classeur, &[case("B2", "1200", false)]), Ok(true));
        assert_eq!(controler(&classeur, &[case("A2", "x", false)]), Ok(false), "cellule vide");
        assert_eq!(controler(&classeur, &[case("C9", "x", false)]), Ok(false), "cellule absente");
    }

    #[test]
    fn fichier_abime_est_une_erreur_pas_un_succes() {
        let chemin = dossier_temporaire("controle-abime").join("a.docx");
        fs::write(&chemin, b"pas un zip").unwrap();
        assert!(controler(&chemin, &[texte("x", false)]).is_err());
        let mut tronque = zip(&[("word/document.xml", DOCX)]);
        tronque.drain(10..40);
        fs::write(&chemin, tronque).unwrap();
        assert!(controler(&chemin, &[texte("x", false)]).is_err());
        assert!(controler(Path::new("absent.docx"), &[]).is_err());
    }

    #[test]
    fn regle_inadaptee_refusee_sans_lancer_access() {
        assert!(controler(Path::new("f.accdb"), &[texte("x", false)]).is_err());
        let doc = ecrire("regle.docx", &[("word/document.xml", DOCX)]);
        let requete = Regle { genre: "requete".into(), ..Regle::default() };
        assert!(controler(&doc, &[requete]).is_err());
    }
}
