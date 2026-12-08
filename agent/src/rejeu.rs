//! Le rejeu guidé du lot 0 (`guider`, `deroule`, `coupes`, `regions`, `monter` de `spike/etape-0/lot0.py`).
use std::cell::{Cell, RefCell};
use std::fs::{self, File};
use std::io::Write;
use std::path::{Path, PathBuf};
use std::process::Command;
use std::time::Instant;

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::claude::{Claude, INJOIGNABLE, MODELE, Usage, Vue};
use crate::ecran::{Image, ecart, ecran_stable};
use crate::gestes::{Arret, Echec, Fenetre, Poste, R, banc, executer, glisser, horloge, ramener};
use crate::journal::{self, Evenement};
use crate::jpeg::jpeg;
use crate::mcp::{Mcp, Prise};
use crate::retouche::{Plage, Projet};

const PAUSE_LECTURE: f64 = 0.5; // le spectateur doit voir chaque action
#[cfg(not(test))]
const DELAI_DEPART: f64 = 15.0;
#[cfg(not(test))]
const ATTENTE_EFFET: f64 = 10.0; // une page web peut charger plusieurs secondes après un clic
#[cfg(not(test))]
const PAUSE_PRISE: f64 = 2.0; // le temps que le logiciel finisse de se fermer
#[cfg(test)]
const DELAI_DEPART: f64 = 0.0;
#[cfg(test)]
const ATTENTE_EFFET: f64 = 0.0;
#[cfg(test)]
const PAUSE_PRISE: f64 = 0.0;
const AVANT_GESTE: f64 = 0.3;
const FIN_CLIC: f64 = 0.25; // la pause après le geste et le relâchement du bouton
const TEMPS_LECTURE: f64 = 0.9; // ce qu'il reste à l'écran après un geste, pour que le spectateur voie son effet
const DUREE_ATTENTE: f64 = 0.4; // durée d'une attente une fois accélérée
const VITESSE_MAX: f64 = 16.0; // limite d'OpenScreen

#[derive(Clone, Copy, Debug, Deserialize, PartialEq)]
#[serde(rename_all = "snake_case")]
pub enum Action {
    LeftClick,
    DoubleClick,
    TripleClick,
    RightClick,
    Type,
    Key,
    /// Glisser, de la cible jusqu'à ce que décrit `valeur` : dessiner, déplacer, régler un curseur (essai Paint du 10/11).
    LeftClickDrag,
}

impl Action {
    pub fn nom(self) -> &'static str {
        match self {
            Action::LeftClick => "left_click",
            Action::DoubleClick => "double_click",
            Action::TripleClick => "triple_click",
            Action::RightClick => "right_click",
            Action::Type => "type",
            Action::Key => "key",
            Action::LeftClickDrag => "left_click_drag",
        }
    }
}

#[derive(Clone, Debug, Deserialize)]
pub struct Etape {
    pub action: Action,
    pub cible: String,
    pub valeur: String,
    pub avant: String,
    pub attendu: String,
    /// Pour une fenêtre qui peut ne pas revenir : sautée si son `avant` n'est pas vrai.
    #[serde(default)]
    pub facultative: bool,
    /// Un geste que rien ne défait : jamais fait avant la validation du scénario, donc ni exploré ni répété, seulement filmé.
    #[serde(default)]
    pub irreversible: bool,
}

#[derive(Deserialize)]
pub struct Guide {
    pub etapes: Vec<Etape>,
    /// Faux tant qu'une répétition n'a pas réussi (C14). Les guides du lot 0 n'ont pas ce champ : ils ont déjà tourné.
    #[serde(default = "vrai")]
    pub rejouable: bool,
}

fn vrai() -> bool {
    true
}

pub fn lire_guide(chemin: &Path) -> Result<Guide, String> {
    let texte = fs::read_to_string(chemin).map_err(|e| format!("{}: {e}", chemin.display()))?;
    let guide: Guide = serde_json::from_str(&texte).map_err(|e| format!("{}: {e}", chemin.display()))?;
    if guide.etapes.is_empty() {
        return Err(format!("{}: aucune étape", chemin.display()));
    }
    Ok(guide)
}

/// Une répétition a réussi : le guide peut être filmé. Le reste du fichier ne bouge pas.
pub fn marquer_rejouable(chemin: &Path) -> Result<(), String> {
    let texte = fs::read_to_string(chemin).map_err(|e| format!("{}: {e}", chemin.display()))?;
    let mut guide: Value = serde_json::from_str(&texte).map_err(|e| format!("{}: {e}", chemin.display()))?;
    guide["rejouable"] = json!(true);
    let texte = serde_json::to_string_pretty(&guide).map_err(|e| e.to_string())?;
    fs::write(chemin, texte).map_err(|e| format!("{}: {e}", chemin.display()))
}

/// Ce qui, au lot 0, venait de la table `TACHES`.
pub struct Tache {
    pub nom: String,
    pub ouvrir: Vec<String>,
    pub titre: String,
    pub document: Option<PathBuf>,
    /// Le nom que montre la vidéo, comme « Document » : la copie le prend tel quel dans le dossier de l'essai.
    /// Sans lui, elle porte le nom du dossier, pour le banc d'essai.
    pub nom_document: Option<String>,
    pub attente: f64,
    pub processus: Option<String>,
    /// Commande de remise en état, lancée après chaque prise, pour ce que fermer le document n'efface pas.
    pub remise: Vec<String>,
    /// Là où vont les prises. Office y oublie ce qu'il voudrait rouvrir.
    pub sortie: PathBuf,
    /// Le fichier d'exemple de la demande : celui que l'agent choisit quand une page demande un fichier.
    pub fichier: Option<PathBuf>,
    /// Lot 14, PR 14.4 : Floutage/caviardage local PII avant encodage JPEG/PNG.
    pub auto_pii_blur: bool,
}

#[derive(Debug, PartialEq, Serialize)]
pub struct ArretEtape {
    pub etape: usize,
    pub avant: bool,
    pub raison: String,
}

/// Exécute le scénario depuis le début. S'arrête si l'étape faite n'a pas abouti ou si la suivante ne peut pas partir.
pub fn deroule(
    etapes: &[Etape],
    voir: impl FnMut(Option<&Etape>, Option<&Etape>) -> R<Vue>,
    agir: impl FnMut(&Etape, &Vue) -> R<()>,
) -> R<Option<ArretEtape>> {
    deroule_depuis(etapes, 0, voir, agir)
}

/// Lot 11, PR 11.4 (C18) : Exécute le scénario en reprenant exactement à `resume_from_step`
/// (les étapes `< resume_from_step` déjà validées avant une pause ne sont jamais rejouées).
pub fn deroule_depuis(
    etapes: &[Etape],
    resume_from_step: usize,
    mut voir: impl FnMut(Option<&Etape>, Option<&Etape>) -> R<Vue>,
    mut agir: impl FnMut(&Etape, &Vue) -> R<()>,
) -> R<Option<ArretEtape>> {
    if resume_from_step >= etapes.len() {
        return Ok(None);
    }
    let mut vue = voir(None, Some(&etapes[resume_from_step]))?;
    for (i, etape) in etapes.iter().enumerate().skip(resume_from_step) {
        // L'état attendu n'est pas là : la fenêtre imprévue n'a pas surgi, on passe à la suite.
        if !vue.pret && etape.facultative {
            vue = voir(None, etapes.get(i + 1))?;
            continue;
        }
        if !vue.pret {
            return Ok(Some(ArretEtape { etape: i + 1, avant: true, raison: vue.raison }));
        }
        agir(etape, &vue)?;
        let suivante = etapes.get(i + 1);
        let mut apres = voir(Some(etape), suivante)?;
        // Le regard estime parfois mal une mesure : on le confirme sur l'écran du moment avant de conclure.
        if !apres.conforme {
            apres = voir(Some(etape), suivante)?;
        }
        // Une action sans effet peut se refaire, après avoir relu l'écran : la position d'avant est périmée.
        // Du texte non : il pourrait s'écrire deux fois.
        if !apres.conforme && etape.action != Action::Type {
            let revue = voir(None, Some(etape))?;
            if revue.pret {
                agir(etape, &revue)?;
                apres = voir(Some(etape), suivante)?;
            }
        }
        if !apres.conforme {
            return Ok(Some(ArretEtape { etape: i + 1, avant: false, raison: apres.raison }));
        }
        vue = apres;
    }
    Ok(None)
}

/// Ce qu'il faut retirer de la vidéo pour ne garder que les gestes et le temps de lire leur effet.
pub fn coupes(plages: &[(f64, f64)], decalage: f64, duree: f64) -> Vec<(f64, f64)> {
    let mut gardees: Vec<(f64, f64)> =
        plages.iter().map(|&(debut, fin)| ((debut + decalage - AVANT_GESTE).max(0.0), fin + decalage + TEMPS_LECTURE)).collect();
    if let Some(derniere) = gardees.last_mut() {
        derniere.1 += TEMPS_LECTURE;
    }
    let (mut retirees, mut curseur) = (Vec::new(), 0.0_f64);
    for (debut, fin) in gardees {
        if debut > curseur {
            retirees.push((curseur, debut));
        }
        curseur = curseur.max(fin);
    }
    if curseur < duree {
        retirees.push((curseur, duree));
    }
    retirees
}

type Regions = (Vec<(i64, i64)>, Vec<(i64, i64, f64)>);

/// Coupe le début et la fin, accélère le milieu. Une coupe au milieu donnerait des morceaux collés.
pub fn regions(attentes: &[(f64, f64)], duree: f64) -> Regions {
    let (mut trims, mut vitesses) = (Vec::new(), Vec::new());
    for &(a, b) in attentes {
        let plage = ((a * 1000.0).round_ties_even() as i64, (b * 1000.0).round_ties_even() as i64);
        if a <= 0.0 || b >= duree {
            trims.push(plage);
        } else {
            let vitesse = ((b - a) / DUREE_ATTENTE).clamp(1.0, VITESSE_MAX);
            vitesses.push((plage.0, plage.1, (vitesse * 100.0).round_ties_even() / 100.0));
        }
    }
    (trims, vitesses)
}

fn premier_clic_video(video: &str) -> Option<f64> {
    let texte = fs::read_to_string(format!("{video}.cursor.json")).ok()?;
    let curseur: Value = serde_json::from_str(&texte).ok()?;
    let clic = curseur["samples"].as_array()?.iter().find(|s| s["interactionType"] == "click")?;
    Some(clic["timeMs"].as_f64()? / 1000.0)
}

/// Un chapitre de la vidéo exportée : une étape du scénario, de son geste au geste suivant.
#[derive(Serialize, Deserialize, Clone, Debug, Default, PartialEq)]
pub struct Chapitre {
    pub step: usize,
    pub start_ms: u64,
    pub end_ms: u64,
    /// L'instant du clic de l'étape sur la vidéo montée : l'image du guide. Absent pour une saisie ou une touche.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub click_ms: Option<u64>,
    #[serde(default, flatten)]
    pub cliche: Cliche,
}

/// Zone cliquable bornée dans le viewport pour DemoBox Mirror N1 (Lot 13, PR 13.1),
/// avec coordonnées normalisées [0..1] indépendantes du scaling HiDPI Windows.
#[derive(Serialize, Deserialize, Clone, Debug, PartialEq)]
pub struct HotspotRect {
    pub x: u32,
    pub y: u32,
    pub w: u32,
    pub h: u32,
    pub cx: u32,
    pub cy: u32,
    pub norm_x: f64,
    pub norm_y: f64,
    pub norm_w: f64,
    pub norm_h: f64,
    pub norm_cx: f64,
    pub norm_cy: f64,
}

/// Ce que le guide garde d'une étape filmée : ses écrans nets avant et après le geste, le point visé et leur écart.
#[derive(Serialize, Deserialize, Clone, Debug, Default, PartialEq)]
pub struct Cliche {
    /// Le point visé, en fractions de la capture `avant` (0 à 1). Absent pour une saisie ou une touche.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub point: Option<[f64; 2]>,
    /// L'écart entre les deux captures, celui de `ecran::ecart`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ecart: Option<f64>,
    /// Les noms des JPEG, dans le dossier du film : `avant_3.jpg`, `apres_3.jpg`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub avant: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub apres: Option<String>,
    /// Dimensions de la capture `avant` (largeur, hauteur) pour le recalage Mirror N1 (Lot 13, PR 13.1).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub viewport: Option<[u32; 2]>,
    /// Zone cliquable bornée dans le viewport (Lot 13, PR 13.1).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub hotspot_rect: Option<HotspotRect>,
    /// Saisie attendue pour les étapes `type`/`key`, strictement omise pour les champs sensibles (mots de passe, OTP, secrets).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub expected_input: Option<String>,
    /// Type d'action (`left_click`, `type`, `key`, etc.).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub action: Option<String>,
}

const HOTSPOT_DEFAULT_W: u32 = 88;
const HOTSPOT_DEFAULT_H: u32 = 44;

/// Calcule un `HotspotRect` centré sur `(cx, cy)` et strictement borné dans `[0..width] × [0..height]`.
pub fn calculer_hotspot(cx: i64, cy: i64, width: usize, height: usize) -> HotspotRect {
    let vw = (width.max(1)) as u32;
    let vh = (height.max(1)) as u32;
    let w = HOTSPOT_DEFAULT_W.min(vw).max(1);
    let h = HOTSPOT_DEFAULT_H.min(vh).max(1);
    let clamped_cx = cx.clamp(0, (vw - 1) as i64) as u32;
    let clamped_cy = cy.clamp(0, (vh - 1) as i64) as u32;
    let x = clamped_cx.saturating_sub(w / 2).min(vw.saturating_sub(w));
    let y = clamped_cy.saturating_sub(h / 2).min(vh.saturating_sub(h));
    let r = |v: f64| (v * 10_000.0).round() / 10_000.0;

    HotspotRect {
        x,
        y,
        w,
        h,
        cx: clamped_cx,
        cy: clamped_cy,
        norm_x: r((x as f64 / vw as f64).clamp(0.0, 1.0)),
        norm_y: r((y as f64 / vh as f64).clamp(0.0, 1.0)),
        norm_w: r((w as f64 / vw as f64).clamp(0.0, 1.0)),
        norm_h: r((h as f64 / vh as f64).clamp(0.0, 1.0)),
        norm_cx: r((clamped_cx as f64 / vw as f64).clamp(0.0, 1.0)),
        norm_cy: r((clamped_cy as f64 / vh as f64).clamp(0.0, 1.0)),
    }
}

/// Détecte si une étape porte sur un champ sensible (mot de passe, OTP, jeton, secret) à ne jamais stocker en clair.
pub fn est_champ_sensible(cible: &str, attendu: &str) -> bool {
    let hay = format!("{cible} {attendu}").to_lowercase();
    [
        "password",
        "passwd",
        "mot de passe",
        "secret",
        "token",
        "jeton",
        "api_key",
        "api-key",
        "clé api",
        "cle api",
        "otp",
        "2fa",
        "code pin",
        "pin code",
    ]
    .iter()
    .any(|kw| hay.contains(kw))
}

/// Retourne la saisie attendue pour Mirror N1, ou `None` si l'étape n'est pas une saisie ou porte sur un champ sensible.
pub fn saisie_attendue_sure(etape: &Etape) -> Option<String> {
    if !matches!(etape.action, Action::Type | Action::Key) {
        return None;
    }
    if est_champ_sensible(&etape.cible, &etape.attendu) {
        return None;
    }
    let val = etape.valeur.trim();
    if val.is_empty() || crate::pii::contient_pii(val) {
        return None;
    }
    Some(val.chars().take(500).collect())
}

/// Lot 14, PR 14.4 : Floute localement (pixelisation 12×12) une boîte `240×64` centrée sur la cible
/// `(cx, cy)` directement sur `image.rgb` **avant** tout encodage JPEG/PNG lorsqu'une étape est
/// sensible ou contient une PII. Retourne la zone floutée `(x, y, w, h)` pour l'appliquer aussi
/// à la capture `apres_{step}.jpg` / `fin.png`.
pub fn flouter_etape_sensible(image: &mut Image, etape: &Etape, cx: i64, cy: i64) -> Option<(u32, u32, u32, u32)> {
    let sensible = est_champ_sensible(&etape.cible, &etape.attendu)
        || crate::pii::contient_pii(&etape.valeur)
        || crate::pii::contient_pii(&etape.cible);
    if !sensible || image.w == 0 || image.h == 0 {
        return None;
    }
    let w = (image.w as u32).min(240);
    let h = (image.h as u32).min(64);
    let half_w = (w / 2) as i64;
    let half_h = (h / 2) as i64;
    let max_x = (image.w as u32).saturating_sub(w) as i64;
    let max_y = (image.h as u32).saturating_sub(h) as i64;
    let x = cx.saturating_sub(half_w).clamp(0, max_x) as u32;
    let y = cy.saturating_sub(half_h).clamp(0, max_y) as u32;
    let zone = (x, y, w, h);
    crate::pii::flouter_zones_rgb(&mut image.rgb, image.w as u32, image.h as u32, &[zone]);
    Some(zone)
}

impl Cliche {
    pub fn fichiers(&self) -> impl Iterator<Item = &String> {
        self.avant.iter().chain(&self.apres)
    }
}

const QUALITE_JPEG: u8 = 90;

fn fraction(v: i64, taille: usize) -> f64 {
    (v as f64 / taille.max(1) as f64).clamp(0.0, 1.0)
}

/// Un instant de la prise (en secondes) sur la vidéo exportée (en millisecondes) : les coupes l'avancent,
/// les accélérations le resserrent.
pub fn sur_export(t: f64, trims: &[(i64, i64)], vitesses: &[(i64, i64, f64)]) -> f64 {
    let t = t * 1000.0;
    let mut retire = 0.0;
    for &(a, b) in trims {
        let (a, b) = (a as f64, b as f64);
        retire += (t.min(b) - a).max(0.0);
    }
    for &(a, b, v) in vitesses {
        let (a, b) = (a as f64, b as f64);
        retire += (t.min(b) - a).max(0.0) * (1.0 - 1.0 / v);
    }
    (t - retire).max(0.0)
}

/// Les chapitres de la vidéo exportée, depuis le début de chaque geste sur notre horloge. Le premier part de zéro,
/// chacun finit où le suivant commence, le dernier à la fin de la vidéo.
pub fn chapitres(
    debuts: &[(usize, f64, Option<f64>)],
    decalage: f64,
    trims: &[(i64, i64)],
    vitesses: &[(i64, i64, f64)],
    duree: f64,
) -> Vec<Chapitre> {
    let fin = sur_export(duree, trims, vitesses).round() as u64;
    let departs: Vec<u64> = debuts
        .iter()
        .enumerate()
        .map(|(i, &(_, t, _))| if i == 0 { 0 } else { (sur_export((t + decalage - AVANT_GESTE).max(0.0), trims, vitesses).round() as u64).min(fin) })
        .collect();
    debuts
        .iter()
        .enumerate()
        .map(|(i, &(step, _, clic))| Chapitre {
            step,
            start_ms: departs[i],
            end_ms: departs.get(i + 1).copied().unwrap_or(fin).max(departs[i]),
            click_ms: clic.map(|c| (sur_export((c + decalage).max(0.0), trims, vitesses).round() as u64).min(fin)),
            cliche: Cliche::default(),
        })
        .collect()
}

/// Les étapes sur la règle d'OpenScreen, en secondes de la prise brute, comme les chapitres : pour les retouches.
pub fn sur_regle(debuts: &[(usize, f64, Option<f64>)], decalage: f64, duree: f64) -> Vec<Plage> {
    let departs: Vec<f64> = debuts
        .iter()
        .enumerate()
        .map(|(i, &(_, t, _))| if i == 0 { 0.0 } else { (t + decalage - AVANT_GESTE).clamp(0.0, duree) })
        .collect();
    debuts
        .iter()
        .enumerate()
        .map(|(i, &(step, _, clic))| Plage {
            step,
            start_s: departs[i],
            end_s: departs.get(i + 1).copied().unwrap_or(duree).max(departs[i]),
            click_s: clic.map(|c| (c + decalage).clamp(0.0, duree)),
        })
        .collect()
}

/// Raccourcit les attentes du regard. Le premier clic cale notre horloge sur celle de la vidéo ;
/// sans clic, `startedAt` d'OpenScreen sert de repère. Rend le temps retiré et les chapitres de la vidéo montée.
fn monter(mcp: &Mcp, prise: &Prise, mesures: &Mesures) -> Result<(f64, Vec<Chapitre>, u64, Vec<Plage>, Value), String> {
    let (plages, premier_clic) = (&mesures.plages, mesures.premier_clic);
    let decalage = match (premier_clic_video(&prise.video_path), premier_clic) {
        (Some(video), Some(nous)) => video - nous,
        _ => -prise.recording_started_at / 1000.0,
    };
    let attentes = coupes(plages, decalage, prise.duration_sec);
    let (trims, vitesses) = regions(&attentes, prise.duration_sec);
    if !trims.is_empty() {
        mcp.couper(&prise.project_id, &trims)?;
    }
    for &vitesse in &vitesses {
        mcp.accelerer(&prise.project_id, vitesse)?;
    }
    let mut chapitres = chapitres(&mesures.debuts, decalage, &trims, &vitesses, prise.duration_sec);
    for chapitre in &mut chapitres {
        if let Some((_, cliche)) = mesures.cliches.iter().find(|(step, _)| *step == chapitre.step) {
            chapitre.cliche = cliche.clone();
        }
    }
    let duree_ms = sur_export(prise.duration_sec, &trims, &vitesses).round() as u64;
    let regle = sur_regle(&mesures.debuts, decalage, prise.duration_sec);
    let events: Vec<Value> = mesures
        .telemetrie
        .iter()
        .map(|ev| {
            let t_ms = (sur_export((ev.t_s + decalage).max(0.0), &trims, &vitesses).round() as u64).min(duree_ms);
            let mut obj = json!({"step": ev.step, "kind": ev.kind, "t_ms": t_ms});
            if let (Some(x), Some(y)) = (ev.x, ev.y) {
                obj["x"] = json!((x * 10000.0).round() / 10000.0);
                obj["y"] = json!((y * 10000.0).round() / 10000.0);
            }
            if let (Some(x2), Some(y2)) = (ev.x2, ev.y2) {
                obj["x2"] = json!((x2 * 10000.0).round() / 10000.0);
                obj["y2"] = json!((y2 * 10000.0).round() / 10000.0);
            }
            if let Some(k) = &ev.key {
                obj["key"] = json!(k);
            }
            obj
        })
        .collect();
    let telemetry = json!({"version": 1, "duration_ms": duree_ms, "events": events});
    Ok((attentes.iter().map(|(a, b)| b - a).sum(), chapitres, duree_ms, regle, telemetry))
}

#[derive(Serialize)]
pub struct Export {
    pub reussi: bool,
    pub secondes: f64,
    pub fichier: PathBuf,
    pub octets: u64,
    pub attentes_raccourcies_s: f64,
    pub erreur: Option<String>,
    /// Pour la plateforme : la durée de la vidéo montée et ses chapitres, une étape chacun.
    pub duree_ms: u64,
    pub chapitres: Vec<Chapitre>,
    /// Les zooms posés par OpenScreen sur les clics.
    pub zooms: u32,
    /// Le projet OpenScreen de la prise, gardé pour les retouches.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub openscreen: Option<Projet>,
}

/// Une exécution, mesurée. `usage` et `cout_usd` préparent C12.
#[derive(Serialize)]
pub struct Bilan {
    pub tache: String,
    pub essai: usize,
    pub reussi: bool,
    pub arret_urgence: bool,
    pub secondes: f64,
    pub secondes_regard: f64,
    pub etapes: usize,
    pub arret: Option<ArretEtape>,
    pub panne: Option<String>,
    pub prise: usize,
    pub relancable: bool,
    pub vols_focus: usize,
    pub modele: &'static str,
    pub usage: Usage,
    pub cout_usd: f64,
    pub export: Option<Export>,
}

pub fn copier_document(tache: &Tache, dossier: &Path) -> R<Option<PathBuf>> {
    let Some(modele) = &tache.document else { return Ok(None) };
    // Un nom par essai : Office refuse deux fichiers de même nom et réutilise ses fichiers de récupération.
    let (souche, extension) = (modele.file_stem().unwrap_or_default(), modele.extension().unwrap_or_default());
    let nom = match &tache.nom_document {
        Some(nom) => format!("{nom}.{}", extension.display()),
        None => format!("{}-{}.{}", souche.display(), dossier.file_name().unwrap_or_default().display(), extension.display()),
    };
    let copie = std::path::absolute(dossier.join(nom)).map_err(banc)?;
    fs::copy(modele, &copie).map_err(|e| Echec::Banc(format!("{}: {e}", modele.display())))?;
    Ok(Some(copie))
}

/// Lance la remise en état de la tâche. Une copie neuve du document couvre le reste.
pub fn remettre(tache: &Tache) -> R<()> {
    let Some((commande, arguments)) = tache.remise.split_first() else { return Ok(()) };
    let fin = Command::new(commande).args(arguments).env_remove("ANTHROPIC_API_KEY").status();
    match fin {
        Ok(fin) if fin.success() => Ok(()),
        Ok(fin) => Err(Echec::Banc(format!("remise en état : {fin}"))),
        Err(e) => Err(Echec::Banc(format!("remise en état : {e}"))),
    }
}

/// Un rejeu à faire. `openscreen` absent : pas de prise.
#[derive(Clone, Copy)]
pub struct Essai<'a> {
    pub claude: &'a Claude,
    pub arret: &'a Arret,
    pub tache: &'a Tache,
    pub etapes: &'a [Etape],
    pub dossier: &'a Path,
    pub openscreen: Option<&'a [String]>,
    pub numero: usize,
    pub prise: usize,
    pub prises: usize,
}

/// Un événement d'interaction sanitisé pour la post-production autonome (Chantier 2).
/// Ne stocke JAMAIS les saisies clavier (`Action::Type`) afin d'éviter toute fuite de secret/mot de passe.
#[derive(Clone, Debug)]
struct TelemetrieBrute {
    step: usize,
    kind: &'static str,
    t_s: f64,
    x: Option<f64>,
    y: Option<f64>,
    x2: Option<f64>,
    y2: Option<f64>,
    key: Option<String>,
}

#[derive(Default)]
struct Mesures {
    usage: Usage,
    regard: f64,
    secondes: f64,
    plages: Vec<(f64, f64)>,
    /// Le numéro de l'étape et le début de son geste, sur notre horloge : les chapitres de la vidéo.
    debuts: Vec<(usize, f64, Option<f64>)>,
    premier_clic: Option<f64>,
    vols: usize,
    /// Pour le guide, au film seulement : les captures et le point de chaque étape jouée.
    cliches: Vec<(usize, Cliche)>,
    /// Télémétrie sanitisée des gestes (clics, glissers, raccourcis clavier uniquement — jamais de texte saisi).
    telemetrie: Vec<TelemetrieBrute>,
}

fn tourner(
    poste: &mut impl Poste,
    e: &Essai,
    fenetre: &Fenetre,
    mcp: Option<&Mcp>,
    mesures: &mut Mesures,
) -> R<Option<ArretEtape>> {
    let (arret, claude) = (e.arret, e.claude);
    let poste = RefCell::new(poste);
    if let Some(mcp) = mcp {
        let mut capture = || poste.borrow_mut().capture();
        ecran_stable(&mut capture, arret)?; // Le titre d'une page web change jusqu'à la fin du chargement.
        let titre: String = poste.borrow().titre(fenetre).chars().take(20).collect();
        mcp.demarrer_prise(&titre).map_err(Echec::Relance)?;
    }
    let debut = Instant::now();
    let mut journal = File::create(e.dossier.join("journal.jsonl")).map_err(banc)?;
    let mut regards = 0;
    let Mesures { usage, regard, secondes, plages, debuts, premier_clic, vols, cliches, telemetrie } = mesures;
    let vus = Cell::new(0);
    // Le dernier regard, l'écran juste avant le geste suivant ; et celui d'avant le dernier geste, pour l'écart.
    let (vu, avant) = (RefCell::new(None::<Image>), RefCell::new(None::<Image>));
    let derniere_zone_pii = RefCell::new(None::<(u32, u32, u32, u32)>);
    let cliches = RefCell::new(cliches);
    let telemetrie = RefCell::new(telemetrie);
    let phase = if e.openscreen.is_some() { "recording" } else { "repetition" };
    let numero = Cell::new(0);

    let voir = |fait: Option<&Etape>, suivante: Option<&Etape>| -> R<Vue> {
        let delai = if fait.is_none() { DELAI_DEPART } else { ATTENTE_EFFET };
        let fin = horloge() + delai;
        loop {
            // Le logiciel peut mettre du temps à réagir : on le laisse faire avant de conclure.
            vus.set(vus.get() + ramener(*poste.borrow_mut(), arret, fenetre)? as usize);
            let mut capture = || poste.borrow_mut().capture();
            let mut image = ecran_stable(&mut capture, arret)?;
            // Rien ne part chez Anthropic si une fenêtre s'est glissée devant pendant la capture.
            if let Err(vol) = poste.borrow_mut().devant() {
                if horloge() > fin {
                    return Err(vol);
                }
                continue;
            }
            let png = image.png()?;
            regards += 1;
            fs::write(e.dossier.join(format!("regard-{regards:03}.png")), &png).map_err(banc)?; // Reste sur le poste.
            // Seule la répétition montre ses écrans au créateur, en aperçu réduit ; le film, lui, devient la vidéo.
            if fait.is_some() && e.openscreen.is_none() {
                journal::apercu(numero.get(), image.reduire(journal::LARGEUR_APERCU).png()?);
            }
            let debut_regard = Instant::now();
            // Une coupure réseau est passagère : la prise repart, comme pour un écran refusé.
            let vue = claude.regarder(&png, fait, suivante, usage).map_err(|e| match e.starts_with(INJOIGNABLE) {
                true => Echec::Relance(e),
                false => banc(e),
            })?;
            *regard += debut_regard.elapsed().as_secs_f64();
            let decision = format!(
                "regard : {}, {}",
                if vue.conforme { "résultat vu" } else { "résultat pas vu" },
                if vue.pret { "suite prête" } else { "suite pas prête" }
            );
            let duree_ms = debut_regard.elapsed().as_millis();
            let ecran = Some(png.as_slice());
            journal::noter(Evenement {
                phase,
                etape: numero.get(),
                action: "regard",
                decision: &decision,
                raison: &vue.raison,
                duree_ms,
                ecran,
            });
            let mut ligne = json!({"fait": fait.map(|e| &e.attendu), "suivante": suivante.map(|e| &e.cible)});
            ligne.as_object_mut().unwrap().extend(json!(vue).as_object().unwrap().clone());
            writeln!(journal, "{ligne}").map_err(banc)?;
            // Une étape facultative peut ne jamais être prête : on ne l'attend pas.
            let pret = vue.pret || suivante.is_some_and(|s| s.facultative);
            if (vue.conforme && pret) || horloge() > fin {
                if mcp.is_some() {
                    // Le regard qui suit un geste : l'écran après son effet.
                    if let (Some(_), Some((step, cliche)), Some(a)) = (fait, cliches.borrow_mut().last_mut(), &*avant.borrow()) {
                        if e.tache.auto_pii_blur
                            && let Some(zone) = *derniere_zone_pii.borrow()
                        {
                            crate::pii::flouter_zones_rgb(&mut image.rgb, image.w as u32, image.h as u32, &[zone]);
                        }
                        let nom = format!("apres_{step}.jpg");
                        fs::write(e.dossier.join(&nom), jpeg(&image, QUALITE_JPEG)).map_err(banc)?;
                        (cliche.ecart, cliche.apres) = (Some(ecart(a, &image).0), Some(nom));
                    }
                    *vu.borrow_mut() = Some(image);
                }
                return Ok(vue);
            }
            arret.pause(1.0)?;
        }
    };
    let agir = |etape: &Etape, vue: &Vue| -> R<()> {
        vus.set(vus.get() + ramener(*poste.borrow_mut(), arret, fenetre)? as usize);
        let debut_geste = horloge();
        let fait = match etape.action {
            Action::LeftClickDrag => glisser(*poste.borrow_mut(), arret, (vue.x, vue.y), (vue.x2, vue.y2), premier_clic),
            _ => executer(*poste.borrow_mut(), arret, etape, (vue.x, vue.y), premier_clic),
        };
        let duree_ms = ((horloge() - debut_geste) * 1000.0) as u128;
        numero.set(numero.get() + 1);
        let (decision, raison) = match &fait {
            Err(Echec::Banc(e) | Echec::Relance(e)) => ("erreur", e.as_str()),
            Err(Echec::Arret) => ("arrêt", "Ctrl+Alt+Q"),
            Ok(()) => ("fait", ""),
        };
        let action = etape.action.nom();
        journal::noter(Evenement { phase, etape: numero.get(), action, decision, raison, duree_ms, ecran: None });
        fait?;
        plages.push((debut_geste, horloge()));
        let rang = e.etapes.iter().position(|x| std::ptr::eq(x, etape)).map_or(numero.get(), |i| i + 1);
        // Le clic part à la fin du geste, avant la courte pause qui le suit.
        let clic = (!matches!(etape.action, Action::Type | Action::Key)).then(|| (horloge() - FIN_CLIC).max(debut_geste));
        debuts.push((rang, debut_geste, clic));
        arret.pause(PAUSE_LECTURE)?;
        // Au film, l'écran que le regard a vu avant ce geste. Encodé après le geste : ce temps-là est coupé au montage.
        if let Some(mut image) = vu.borrow_mut().take() {
            if e.tache.auto_pii_blur {
                let zone = flouter_etape_sensible(&mut image, etape, vue.x, vue.y);
                *derniere_zone_pii.borrow_mut() = zone;
            }
            let nom = format!("avant_{rang}.jpg");
            fs::write(e.dossier.join(&nom), jpeg(&image, QUALITE_JPEG)).map_err(banc)?;
            let point = clic.map(|_| [fraction(vue.x, image.w), fraction(vue.y, image.h)]);
            let end_point = matches!(etape.action, Action::LeftClickDrag)
                .then(|| [fraction(vue.x2, image.w), fraction(vue.y2, image.h)]);
            let key = matches!(etape.action, Action::Key)
                .then(|| etape.valeur.trim().chars().take(24).collect::<String>())
                .filter(|k| !k.is_empty());
            telemetrie.borrow_mut().push(TelemetrieBrute {
                step: rang,
                kind: etape.action.nom(),
                t_s: clic.unwrap_or(debut_geste),
                x: point.map(|p| p[0]),
                y: point.map(|p| p[1]),
                x2: end_point.map(|p| p[0]),
                y2: end_point.map(|p| p[1]),
                key,
            });
            let hotspot_rect = clic.map(|_| calculer_hotspot(vue.x, vue.y, image.w, image.h));
            let expected_input = saisie_attendue_sure(etape);
            let viewport = Some([image.w as u32, image.h as u32]);
            let mut cliches = cliches.borrow_mut();
            cliches.retain(|(step, _)| *step != rang); // un geste refait remplace le premier
            cliches.push((
                rang,
                Cliche {
                    point,
                    avant: Some(nom),
                    viewport,
                    hotspot_rect,
                    expected_input,
                    action: Some(etape.action.nom().to_string()),
                    ..Cliche::default()
                },
            ));
            *avant.borrow_mut() = Some(image);
        }
        Ok(())
    };
    let arret_etape = deroule(e.etapes, voir, agir);
    *secondes = debut.elapsed().as_secs_f64();
    *vols = vus.get();
    let arret_etape = arret_etape?;
    let mut fin_img = poste.borrow_mut().capture()?;
    if e.tache.auto_pii_blur
        && let Some(zone) = *derniere_zone_pii.borrow()
    {
        crate::pii::flouter_zones_rgb(&mut fin_img.rgb, fin_img.w as u32, fin_img.h as u32, &[zone]);
    }
    let fin = fin_img.png()?;
    fs::write(e.dossier.join("fin.png"), fin).map_err(banc)?;
    Ok(arret_etape)
}

fn exporter(mcp: &Mcp, prise: &Prise, mesures: &Mesures, sortie: &Path) -> Export {
    let debut = Instant::now();
    let (mut coupe, mut chapitres, mut duree_ms, mut openscreen) = (0.0, Vec::new(), 0, None);
    let resultat = monter(mcp, prise, mesures).and_then(|(c, ch, d, steps, telemetry)| {
        (coupe, chapitres, duree_ms) = (c, ch, d);
        let (project_id, video_path) = (prise.project_id.clone(), prise.video_path.clone());
        openscreen = Some(Projet { project_id, video_path, steps, annotations: vec![] });
        let _ = fs::write(sortie.with_file_name("telemetry.json"), telemetry.to_string());
        mcp.exporter(&prise.project_id, sortie)
    });
    let octets = fs::metadata(sortie).map(|m| m.len()).unwrap_or(0);
    Export {
        reussi: resultat.is_ok() && octets > 0,
        secondes: debut.elapsed().as_secs_f64(),
        fichier: sortie.to_path_buf(),
        octets,
        attentes_raccourcies_s: coupe,
        erreur: resultat.err(),
        duree_ms,
        chapitres,
        zooms: prise.auto_zooms,
        openscreen,
    }
}

/// Un rejeu complet. Rend toujours un bilan, pour que le coût reste mesuré même après un arrêt.
pub fn guider(poste: &mut impl Poste, e: &Essai) -> Bilan {
    let mut mesures = Mesures::default();
    let mut bilan = Bilan {
        tache: e.tache.nom.clone(),
        essai: e.numero,
        reussi: false,
        arret_urgence: false,
        secondes: 0.0,
        secondes_regard: 0.0,
        etapes: e.etapes.len(),
        arret: None,
        panne: None,
        modele: MODELE,
        usage: Usage::default(),
        cout_usd: 0.0,
        export: None,
        prise: e.prise,
        relancable: false,
        vols_focus: 0,
    };
    let fin = essayer(poste, e, &mut mesures, &mut bilan);
    e.arret.retirer();
    match fin {
        Ok(()) => {}
        Err(Echec::Arret) => bilan.arret_urgence = true,
        Err(Echec::Banc(panne)) => bilan.panne = Some(panne),
        Err(Echec::Relance(panne)) => {
            bilan.panne = Some(panne);
            bilan.relancable = true;
        }
    }
    // Le regard ne suffit pas : le fichier et la vidéo comptent aussi.
    let video = bilan.export.as_ref().is_none_or(|x| x.reussi);
    bilan.reussi =
        !bilan.arret_urgence && bilan.panne.is_none() && bilan.arret.is_none() && video;
    bilan.relancable |= !bilan.reussi && !bilan.arret_urgence && bilan.panne.is_none();
    bilan.vols_focus = mesures.vols;
    bilan.secondes = mesures.secondes;
    bilan.secondes_regard = mesures.regard;
    bilan.cout_usd = mesures.usage.cout_usd();
    bilan.usage = mesures.usage;
    bilan
}

fn essayer(poste: &mut impl Poste, e: &Essai, mesures: &mut Mesures, bilan: &mut Bilan) -> R<()> {
    fs::create_dir_all(e.dossier).map_err(banc)?;
    // OpenScreen d'abord : s'il ne démarre pas, rien n'a été ouvert ni touché.
    let mcp = e.openscreen.map(Mcp::lancer).transpose().map_err(Echec::Relance)?;
    if let Some(mcp) = &mcp {
        let groupe = mcp.groupe();
        e.arret.a_l_arret(Box::new(move || groupe.tuer()));
    }
    let document = copier_document(e.tache, e.dossier)?;
    let fenetre = poste.ouvrir(e.tache, document.as_deref())?;
    let tour = tourner(poste, e, &fenetre, mcp.as_ref(), mesures);
    let pointeur = poste.pointeur();
    // Après un arrêt d'urgence, plus aucune entrée : la fenêtre reste telle quelle.
    e.arret.garde()?;
    // Après une panne, la prise éventuelle se referme sans s'exporter.
    let prise = mcp.as_ref().map(Mcp::arreter_prise);
    poste.fermer(&fenetre, e.tache)?;
    remettre(e.tache)?;
    bilan.arret = tour?;
    let mut prise = prise.transpose().map_err(Echec::Relance)?;
    if let (Some(mcp), Some(prise), false) = (&mcp, &mut prise, pointeur.is_empty()) {
        prise.auto_zooms += mcp.pointeur(&prise.project_id, &pointeur).map_err(Echec::Relance)?;
    }
    // Le regard seul juge, pour tout logiciel (décision du 10/11) : arrêt sur un écran non conforme, aucune vidéo.
    if let (Some(mcp), Some(prise), None) = (&mcp, &prise, &bilan.arret) {
        let sortie = std::path::absolute(e.dossier.join(format!("{}.mp4", e.tache.nom))).map_err(banc)?;
        bilan.export = Some(exporter(mcp, prise, mesures, &sortie));
    }
    Ok(())
}

/// Relance depuis le départ, `e.prises` fois au plus, ce qui a échoué pour une raison passagère. Chaque prise part
/// d'un logiciel fermé et d'une copie neuve du document. Seule une prise réussie donne une vidéo. Ctrl+Alt+Q arrête tout.
pub fn prendre(poste: &mut impl Poste, e: &Essai) -> Vec<Bilan> {
    let mut bilans = Vec::new();
    for prise in 1..=e.prises.max(1) {
        let suffixe = if prise == 1 { String::new() } else { format!("-p{prise}") };
        let dossier = PathBuf::from(format!("{}{suffixe}", e.dossier.display()));
        let bilan = guider(poste, &Essai { dossier: &dossier, prise, ..*e });
        let suite = bilan.relancable;
        bilans.push(bilan);
        if !suite || e.arret.pause(PAUSE_PRISE).is_err() {
            break;
        }
    }
    bilans
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::claude::tests::{CLE, client, faux_serveur, reponse_vue};
    use crate::gestes::Bouton;
    use crate::gestes::faux::{Ev, FauxPoste};
    use crate::mcp::tests::{dossier_temporaire, faux_serveur as faux_mcp};
    use serde_json::json;

    fn essai_deroule(reponses: Vec<Vue>, etapes: &[Etape]) -> (Option<ArretEtape>, Vec<Action>) {
        let mut vues = reponses.into_iter();
        let mut faites = Vec::new();
        let arret = deroule(
            etapes,
            |_, _| Ok(vues.next().unwrap()),
            |etape, _| {
                faites.push(etape.action);
                Ok(())
            },
        )
        .unwrap();
        (arret, faites)
    }

    fn vue(conforme: bool, pret: bool) -> Vue {
        Vue { conforme, pret, raison: "motif".into(), ..Vue::default() }
    }

    fn etape(action: Action) -> Etape {
        Etape {
            action,
            cible: "cible".into(),
            valeur: "v".into(),
            avant: "avant".into(),
            attendu: "attendu".into(),
            facultative: false,
            irreversible: false,
        }
    }

    #[test]
    fn deroule_memes_cas_que_test_lot0() {
        let (ok, non, bloque) = (vue(true, true), vue(false, true), vue(true, false));
        let (clic, texte) = (etape(Action::LeftClick), etape(Action::Type));

        let (a, f) = essai_deroule(vec![ok.clone(), ok.clone(), ok.clone()], &[clic.clone(), texte.clone()]);
        assert_eq!((a, f), (None, vec![Action::LeftClick, Action::Type]));

        let (a, f) = essai_deroule(vec![bloque.clone()], std::slice::from_ref(&texte));
        assert!(a.unwrap().avant && f.is_empty(), "rien ne doit partir si l'écran n'est pas celui attendu");

        let (a, f) = essai_deroule(vec![ok.clone(), bloque.clone()], &[clic.clone(), texte.clone()]);
        assert_eq!(a.unwrap().etape, 2);
        assert_eq!(f, [Action::LeftClick]);

        let (a, f) = essai_deroule(vec![ok.clone(), non.clone(), ok.clone()], std::slice::from_ref(&clic));
        assert!(a.is_none(), "un regard démenti ne refait pas le clic");
        assert_eq!(f.len(), 1);

        let (a, f) =
            essai_deroule(vec![ok.clone(), non.clone(), non.clone(), ok.clone(), ok.clone()], std::slice::from_ref(&clic));
        assert!(a.is_none(), "un clic sans effet se refait une fois");
        assert_eq!(f.len(), 2);

        let (a, f) =
            essai_deroule(vec![ok.clone(), non.clone(), non.clone(), ok.clone(), non.clone()], std::slice::from_ref(&clic));
        assert_eq!(a.unwrap().etape, 1);
        assert_eq!(f.len(), 2);

        let (a, f) = essai_deroule(vec![ok.clone(), non.clone(), non.clone(), bloque], std::slice::from_ref(&clic));
        assert_eq!(a.unwrap().etape, 1);
        assert_eq!(f.len(), 1, "rien ne se refait si l'écran relu ne s'y prête plus");

        let (a, f) = essai_deroule(vec![ok, non.clone(), non], &[texte]);
        assert_eq!(a.unwrap().etape, 1);
        assert_eq!(f, [Action::Type], "du texte ne se retape jamais");
    }

    #[test]
    fn deroule_relaie_l_arret_d_urgence_sans_autre_geste() {
        let etapes = [etape(Action::LeftClick)];
        let mut faites = 0;
        let r = deroule(
            &etapes,
            |_, _| Err(Echec::Arret),
            |_, _| {
                faites += 1;
                Ok(())
            },
        );
        assert_eq!(r, Err(Echec::Arret));
        assert_eq!(faites, 0);
    }

    #[test]
    fn deroule_transmet_ce_que_voit_le_regard() {
        let etapes = [etape(Action::LeftClick), etape(Action::Key)];
        let mut vus = Vec::new();
        deroule(
            &etapes,
            |fait, suivante| {
                vus.push((fait.map(|e| e.action), suivante.map(|e| e.action)));
                Ok(vue(true, true))
            },
            |_, _| Ok(()),
        )
        .unwrap();
        assert_eq!(
            vus,
            [(None, Some(Action::LeftClick)), (Some(Action::LeftClick), Some(Action::Key)), (Some(Action::Key), None)]
        );
    }

    fn proches(a: &[(f64, f64)], b: &[(f64, f64)]) {
        assert_eq!(a.len(), b.len());
        for (x, y) in a.iter().zip(b) {
            assert!((x.0 - y.0).abs() < 1e-9 && (x.1 - y.1).abs() < 1e-9, "{a:?} {b:?}");
        }
    }

    #[test]
    fn montage_memes_cas_que_test_lot0() {
        // Deux gestes à 10 s et 20 s, avec une horloge vidéo en retard de 8 s.
        let retirees = coupes(&[(10.0, 11.0), (20.0, 21.0)], -8.0, 30.0);
        proches(&retirees, &[(0.0, 1.7), (3.9, 11.7), (14.8, 30.0)]);
        proches(&coupes(&[(1.0, 1.1), (1.2, 1.3)], 0.0, 1.5), &[(0.0, 0.7)]);

        let (trims, vitesses) = regions(&retirees, 30.0);
        assert_eq!(trims.iter().map(|t| t.0).collect::<Vec<_>>(), [0, 14800], "seuls le début et la fin sont coupés");
        assert_eq!(vitesses.len(), 1);
        assert_eq!(vitesses[0].2, 16.0, "une attente du milieu reste dans la prise");
        assert_eq!(regions(&[(5.0, 5.6)], 30.0).1[0].2, 1.5);
    }

    #[test]
    fn lit_les_six_guides_du_lot_0() {
        let racine = Path::new(env!("CARGO_MANIFEST_DIR")).join("../spike/etape-0/scenarios");
        for nom in ["word", "excel", "access", "winscp", "chatgpt", "erpnext"] {
            let guide = lire_guide(&racine.join(nom).join("guide.json")).unwrap();
            assert!(guide.rejouable, "{nom} a déjà tourné");
            let etapes = guide.etapes;
            assert!(etapes.len() >= 3, "{nom}");
            assert!(etapes.iter().all(|e| !e.attendu.is_empty()));
        }
        let word = lire_guide(&racine.join("word/guide.json")).unwrap().etapes;
        assert_eq!(word.len(), 6);
        assert_eq!((word[5].action, word[5].valeur.as_str()), (Action::Key, "ctrl+s"));
    }

    #[test]
    fn refuse_un_guide_invalide() {
        let dossier = dossier_temporaire("guide");
        let essai = |nom: &str, contenu: &str| {
            let chemin = dossier.join(nom);
            fs::write(&chemin, contenu).unwrap();
            lire_guide(&chemin)
        };
        assert!(essai("vide.json", r#"{"etapes": []}"#).is_err());
        assert!(essai("cassé.json", "{").is_err());
        let action = r#"{"etapes": [{"action": "effacer", "cible": "", "valeur": "", "avant": "", "attendu": ""}]}"#;
        assert!(essai("action.json", action).is_err());
        let manque = r#"{"etapes": [{"action": "key", "cible": "", "valeur": "", "avant": ""}]}"#;
        assert!(essai("manque.json", manque).is_err());
        assert!(lire_guide(&dossier.join("absent.json")).is_err());
    }

    fn tache() -> Tache {
        Tache {
            nom: "word".into(),
            ouvrir: vec!["word.exe".into()],
            titre: "tache".into(),
            document: None,
            nom_document: None,
            attente: 0.0,
            processus: None,
            remise: vec![],
            sortie: ".".into(),
            fichier: None,
            auto_pii_blur: false,
        }
    }

    fn scenario() -> Vec<Etape> {
        vec![etape(Action::LeftClick), etape(Action::Key)]
    }

    fn lancer(nom: &str, vues: Vec<Value>, poste: &mut FauxPoste, arret: &Arret) -> (Bilan, PathBuf, Vec<Value>) {
        lancer_avec(nom, &scenario(), vues, poste, arret)
    }

    fn lancer_avec(
        nom: &str,
        etapes: &[Etape],
        vues: Vec<Value>,
        poste: &mut FauxPoste,
        arret: &Arret,
    ) -> (Bilan, PathBuf, Vec<Value>) {
        let dossier = dossier_temporaire(nom);
        let journal = dossier.join("mcp");
        let commande = [faux_mcp(), journal.to_string_lossy().into_owned(), "ok".into()];
        let (base, _) = faux_serveur(vues.into_iter().map(reponse_vue).collect());
        let (claude, tache) = (client(&base), tache());
        let e = Essai {
            claude: &claude,
            arret,
            tache: &tache,
            etapes,
            dossier: &dossier,
            openscreen: Some(&commande),
            numero: 1,
            prise: 1,
            prises: 1,
        };
        let bilan = guider(poste, &e);
        let appels = fs::read_to_string(&journal).unwrap_or_default();
        (bilan, dossier, appels.lines().map(|l| serde_json::from_str(l).unwrap()).collect())
    }

    fn noms(appels: &[Value]) -> Vec<&str> {
        appels.iter().map(|a| a["outil"].as_str().unwrap()).collect()
    }

    const BONNE: fn() -> Value = || json!({"conforme": true, "pret": true, "x": 50, "y": 60, "raison": "ok"});

    #[test]
    fn rejeu_complet_produit_la_video_et_mesure_le_cout() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let (bilan, dossier, appels) = lancer("complet", vec![BONNE(), BONNE(), BONNE()], &mut poste, &arret);
        assert!(bilan.reussi, "{:?}", bilan.panne);
        assert_eq!(poste.souris, (50, 60));
        assert_eq!(poste.evs()[0], Ev::Bas(Bouton::Gauche));
        assert_eq!(poste.fermetures, 1);
        assert_eq!(noms(&appels)[0], "startRecording");
        assert_eq!(appels[0]["args"]["window"], "tache-word-01.docx -", "titre coupé à 20 caractères");
        assert_eq!(noms(&appels)[1], "stopRecording");
        assert_eq!(*noms(&appels).last().unwrap(), "exportVideo");
        assert!(noms(&appels).contains(&"addTrims"));
        assert!(!noms(&appels).contains(&"setPointerTrack"), "la vraie souris : OpenScreen l'a enregistrée lui-même");
        // Ni anneau ni secousse : OpenScreen garde son rendu, le curseur montre le clic.
        assert!(!noms(&appels).contains(&"addEffect") && !noms(&appels).contains(&"setEditorSettings"));
        let export = bilan.export.as_ref().unwrap();
        assert!(export.reussi && dossier.join("word.mp4").exists());
        assert_eq!(export.zooms, 2, "les zooms posés par OpenScreen à l'arrêt");
        let clics: Vec<bool> = export.chapitres.iter().map(|c| c.click_ms.is_some()).collect();
        assert_eq!(clics, [true, false], "un instant de clic pour le clic, aucun pour la saisie");
        let projet = export.openscreen.as_ref().unwrap();
        assert_eq!((projet.project_id.as_str(), projet.video_path.as_str()), ("projet", "C:/absent/prise.mp4"));
        let (a, b) = (&projet.steps[0], &projet.steps[1]);
        assert_eq!((a.step, a.start_s, b.step, b.end_s), (1, 0.0, 2, 30.0), "de zéro à la fin de la prise");
        assert_eq!(a.end_s, b.start_s, "chaque étape finit où la suivante commence");
        assert!(a.click_s.is_some() && b.click_s.is_none());
        assert_eq!(bilan.usage.appels, 3);
        assert_eq!(bilan.usage.entree, 3000);
        assert!((bilan.cout_usd - (3000.0 * 0.10 + 600.0 * 0.50) / 1e6).abs() < 1e-12);
        let lignes = fs::read_to_string(dossier.join("journal.jsonl")).unwrap();
        assert_eq!(lignes.lines().count(), 3);
        assert!(lignes.contains("\"conforme\":true") && lignes.contains("\"suivante\":\"cible\""));
        assert!(dossier.join("fin.png").exists());
        let tout = serde_json::to_string(&bilan).unwrap() + &lignes;
        assert!(!tout.contains(CLE), "la clé ne s'écrit nulle part");
    }

    /// Essai Paint du 10/11 : un glissé part du point de départ, bouton enfoncé, et s'arrête au point d'arrivée.
    #[test]
    fn un_glisse_va_du_depart_a_l_arrivee_lus_par_le_regard() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let mut glisse = etape(Action::LeftClickDrag);
        glisse.valeur = "le coin en bas à droite de la toile".into();
        let vues = vec![json!({"conforme": true, "pret": true, "x": 40, "y": 50, "x2": 300, "y2": 200, "raison": "ok"}), BONNE()];
        let (bilan, _, _) = lancer_avec("glisser", &[glisse], vues, &mut poste, &arret);
        assert!(bilan.reussi, "{:?} {:?}", bilan.panne, bilan.arret);
        assert_eq!(poste.evs(), [Ev::Bas(Bouton::Gauche), Ev::Haut(Bouton::Gauche)]);
        assert_eq!(poste.souris, (300, 200), "relâché à l'arrivée");
        assert!(poste.trace.contains(&(40, 50)), "enfoncé au départ");
    }

    #[test]
    fn le_film_garde_les_captures_et_le_point_de_chaque_etape() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let mut noir = poste.image.clone();
        noir.rgb.fill(0);
        // Le départ et le regard d'avant le clic sur l'écran blanc, puis un écran noir.
        poste.ecrans = vec![poste.image.clone(); 4];
        poste.ecrans.push(noir);
        let etapes = [etape(Action::LeftClick), etape(Action::Type), etape(Action::Key)];
        let (bilan, dossier, _) = lancer_avec("cliches", &etapes, vec![BONNE(); 4], &mut poste, &arret);
        assert!(bilan.reussi, "{:?}", bilan.panne);
        let chapitres = &bilan.export.as_ref().unwrap().chapitres;
        let cliches: Vec<&Cliche> = chapitres.iter().map(|c| &c.cliche).collect();
        assert_eq!(cliches[0].point, Some([0.25, 0.3]), "(50, 60) sur une capture de 200 × 200");
        assert!(cliches[0].ecart.unwrap() > crate::ecran::SEUIL_ECART, "le clic a changé l'écran");
        assert_eq!(cliches[1].point, None, "une saisie n'a pas de point");
        assert_eq!(cliches[2].point, None, "une touche non plus");
        assert_eq!(cliches[2].ecart, Some(0.0));
        for (i, c) in cliches.iter().enumerate() {
            let (avant, apres) = (format!("avant_{}.jpg", i + 1), format!("apres_{}.jpg", i + 1));
            assert_eq!((c.avant.as_ref(), c.apres.as_ref()), (Some(&avant), Some(&apres)), "chacune garde ses captures");
            assert_eq!(fs::read(dossier.join(&avant)).unwrap()[..2], [0xFF, 0xD8]);
            assert!(dossier.join(&apres).exists());
        }
        let ligne = serde_json::to_value(&chapitres[1]).unwrap();
        assert!(ligne.get("point").is_none() && ligne["avant"] == "avant_2.jpg", "à plat dans le chapitre : {ligne}");
    }

    /// Un tuto web joué en arrière-plan : la vraie souris n'a pas bougé, OpenScreen redessine le curseur
    /// avant le montage, qui lit le premier clic dans ce curseur.
    #[test]
    fn navigateur_en_arriere_plan_le_curseur_passe_avant_le_montage() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        poste.pointeur = vec![json!({"at": 1000.0, "x": 0.5, "y": 0.5, "click": true})];
        let (bilan, _, appels) = lancer("pointeur", vec![BONNE(), BONNE(), BONNE()], &mut poste, &arret);
        assert!(bilan.reussi, "{:?}", bilan.panne);
        let noms = noms(&appels);
        let rang = |n: &str| noms.iter().position(|x| *x == n).unwrap();
        assert!(rang("stopRecording") < rang("setPointerTrack") && rang("setPointerTrack") < rang("addTrims"));
        assert_eq!(appels[rang("setPointerTrack")]["args"]["events"][0]["click"], true);
        assert_eq!(bilan.export.as_ref().unwrap().zooms, 3, "les zooms de l'arrêt et ceux posés sur le curseur");
    }

    #[test]
    fn ecran_non_conforme_arrete_sans_video() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let non = json!({"conforme": false, "pret": false, "x": 0, "y": 0, "raison": "mauvais écran"});
        let (bilan, dossier, appels) = lancer("arret", vec![non], &mut poste, &arret);
        assert!(!bilan.reussi);
        assert_eq!(bilan.arret, Some(ArretEtape { etape: 1, avant: true, raison: "mauvais écran".into() }));
        assert!(poste.evs.is_empty() && poste.trace.is_empty(), "aucun geste");
        assert_eq!(noms(&appels), ["startRecording", "stopRecording"], "prise refermée, rien d'exporté");
        assert!(bilan.export.is_none() && !dossier.join("word.mp4").exists());
        assert_eq!(poste.fermetures, 1);
        assert_eq!(bilan.usage.appels, 1, "le coût reste mesuré");
    }

    #[test]
    fn panne_du_regard_ferme_et_ne_produit_rien() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let dossier = dossier_temporaire("panne");
        let journal = dossier.join("mcp");
        let commande = [faux_mcp(), journal.to_string_lossy().into_owned(), "ok".into()];
        let (base, _) = faux_serveur(vec![(401, "{}".into())]);
        let (claude, tache, etapes) = (client(&base), tache(), scenario());
        let e = Essai {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen: Some(&commande),
            numero: 1,
            prise: 1,
            prises: 1,
        };
        let bilan = guider(&mut poste, &e);
        assert!(!bilan.reussi && bilan.panne.unwrap().contains("401"));
        assert_eq!(poste.fermetures, 1);
        assert!(poste.evs.is_empty());
    }

    #[test]
    fn prise_qui_ne_demarre_pas_aucun_geste() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let dossier = dossier_temporaire("sans-prise");
        let commande = [faux_mcp(), dossier.join("mcp").to_string_lossy().into_owned(), "refus".into()];
        let (base, recues) = faux_serveur(vec![]);
        let (claude, tache, etapes) = (client(&base), tache(), scenario());
        let e = Essai {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen: Some(&commande),
            numero: 1,
            prise: 1,
            prises: 1,
        };
        let bilan = guider(&mut poste, &e);
        assert!(bilan.panne.unwrap().contains("No window"));
        assert!(poste.evs.is_empty() && poste.trace.is_empty());
        assert!(recues.lock().unwrap().is_empty(), "aucune capture envoyée");
    }

    #[test]
    fn arret_d_urgence_coupe_tout_sans_fermer_ni_exporter() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        poste.arret_au_pas = Some((10, arret.clone())); // en plein trajet de la souris
        let (bilan, dossier, appels) = lancer("urgence", vec![BONNE(), BONNE(), BONNE()], &mut poste, &arret);
        assert!(bilan.arret_urgence && !bilan.reussi);
        assert_eq!(poste.trace.len(), 10, "le geste s'arrête au pas même");
        assert!(poste.evs.is_empty());
        assert_eq!(noms(&appels), ["startRecording"], "ni arrêt propre ni export");
        assert_eq!(poste.fermetures, 0, "plus aucune entrée après l'arrêt");
        assert!(!dossier.join("word.mp4").exists());
        assert_eq!(bilan.usage.appels, 1);
    }

    #[test]
    fn sans_openscreen_le_rejeu_tourne_sans_prise() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let dossier = dossier_temporaire("sans-video");
        let (base, _) = faux_serveur(vec![BONNE(), BONNE(), BONNE()].into_iter().map(reponse_vue).collect());
        let (claude, tache, etapes) = (client(&base), tache(), scenario());
        let e = Essai {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen: None,
            numero: 2,
            prise: 1,
            prises: 1,
        };
        let bilan = guider(&mut poste, &e);
        assert!(bilan.reussi && bilan.export.is_none());
        assert!(!dossier.join("avant_1.jpg").exists(), "la répétition ne garde pas de captures pour le guide");
        assert_eq!(bilan.essai, 2);
    }

    #[test]
    fn etape_facultative_jouee_ou_sautee_selon_l_ecran() {
        let (ok, absente) = (vue(true, true), vue(true, false));
        let mut fenetre = etape(Action::LeftClick);
        fenetre.facultative = true;
        let suite = etape(Action::Key);

        let (a, f) = essai_deroule(vec![absente.clone(), ok.clone(), ok.clone()], &[fenetre.clone(), suite.clone()]);
        assert_eq!((a, f), (None, vec![Action::Key]), "fenêtre absente : l'étape est sautée");

        let (a, f) = essai_deroule(vec![ok.clone(), ok.clone(), ok.clone()], &[fenetre.clone(), suite.clone()]);
        assert_eq!((a, f), (None, vec![Action::LeftClick, Action::Key]), "fenêtre là : on la traite");

        let (a, f) = essai_deroule(vec![ok.clone(), absente.clone(), ok.clone()], &[suite.clone(), fenetre.clone()]);
        assert_eq!((a, f), (None, vec![Action::Key]), "sautée aussi à la fin");

        let (a, _) = essai_deroule(vec![absente.clone(), absente], &[fenetre, suite]);
        assert_eq!(a.unwrap().etape, 2, "une étape normale n'est jamais sautée");
    }

    fn prises(
        mode: &str,
        nom: &str,
        vues: Vec<Value>,
        poste: &mut FauxPoste,
        arret: &Arret,
    ) -> (Vec<Bilan>, PathBuf, Vec<Value>) {
        let dossier = dossier_temporaire(nom);
        let journal = dossier.join("mcp");
        let commande = [faux_mcp(), journal.to_string_lossy().into_owned(), mode.into()];
        let (base, _) = faux_serveur(vues.into_iter().map(reponse_vue).collect());
        let (claude, tache, etapes) = (client(&base), tache(), scenario());
        let essai = dossier.join("word-01");
        let e = Essai {
            claude: &claude,
            arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &essai,
            openscreen: Some(&commande),
            numero: 1,
            prise: 1,
            prises: 3,
        };
        let bilans = prendre(poste, &e);
        let appels = fs::read_to_string(&journal).unwrap_or_default();
        (bilans, dossier, appels.lines().map(|l| serde_json::from_str(l).unwrap()).collect())
    }

    #[test]
    fn openscreen_muet_la_prise_se_relance_et_seule_la_bonne_donne_une_video() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let vues = vec![BONNE(); 6];
        let (bilans, dossier, appels) = prises("muet", "reprise-muet", vues, &mut poste, &arret);
        assert_eq!(bilans.len(), 2);
        assert!(!bilans[0].reussi && bilans[0].relancable && bilans[0].panne.as_ref().unwrap().contains("stopRecording"));
        assert!(bilans[0].export.is_none() && !dossier.join("word-01/word.mp4").exists());
        assert!(bilans[1].reussi && bilans[1].prise == 2);
        assert!(dossier.join("word-01-p2/word.mp4").exists());
        assert_eq!(poste.fermetures, 2, "chaque prise repart d'un logiciel fermé");
        assert_eq!(noms(&appels).iter().filter(|n| **n == "startRecording").count(), 2);
        assert_eq!(noms(&appels).iter().filter(|n| **n == "exportVideo").count(), 1);
    }

    #[test]
    fn clic_sans_effet_relance_puis_abandon_au_bout_de_n_prises() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let non = json!({"conforme": false, "pret": false, "x": 0, "y": 0, "raison": "menu fermé"});
        let (bilans, dossier, _) = prises("ok", "reprise-abandon", vec![non; 3], &mut poste, &arret);
        assert_eq!(bilans.len(), 3, "N prises au plus");
        assert!(bilans.iter().all(|b| !b.reussi && b.relancable && b.export.is_none()));
        assert!(!dossier.join("word-01/word.mp4").exists());
    }

    #[test]
    fn fenetre_passagere_entre_deux_gestes_ne_coupe_pas_la_prise() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        poste.vol = 2;
        let (bilans, _, appels) = prises("ok", "reprise-vol", vec![BONNE(); 3], &mut poste, &arret);
        assert_eq!(bilans.len(), 1, "{:?}", bilans[0].panne);
        assert!(bilans[0].reussi && bilans[0].vols_focus == 1);
        assert_eq!(poste.activations, 1);
        assert_eq!(*noms(&appels).last().unwrap(), "exportVideo");
        assert_eq!(arret.garde(), Ok(()));
    }

    #[test]
    fn fenetre_qui_reste_aucune_entree_aucune_capture_envoyee_et_relance() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        poste.vol = 1000;
        poste.vol_tenace = true;
        let (bilans, dossier, _) = prises("ok", "reprise-tenace", vec![], &mut poste, &arret);
        assert_eq!(bilans.len(), 3);
        assert!(bilans.iter().all(|b| b.relancable && !b.arret_urgence && b.usage.appels == 0));
        assert!(poste.evs.is_empty() && poste.trace.is_empty(), "rien vers l'autre fenêtre");
        assert!(!dossier.join("word-01/regard-001.png").exists());
    }

    #[test]
    fn ctrl_alt_q_ne_relance_jamais() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        poste.arret_au_pas = Some((10, arret.clone()));
        let (bilans, _, _) = prises("ok", "reprise-urgence", vec![BONNE(); 3], &mut poste, &arret);
        assert_eq!(bilans.len(), 1);
        assert!(bilans[0].arret_urgence && !bilans[0].relancable);
    }

    #[test]
    fn panne_durable_ne_relance_pas() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let dossier = dossier_temporaire("reprise-cle");
        let (base, recues) = faux_serveur(vec![(401, "{}".into())]);
        let (claude, tache, etapes) = (client(&base), tache(), scenario());
        let e = Essai {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen: None,
            numero: 1,
            prise: 1,
            prises: 3,
        };
        assert_eq!(prendre(&mut poste, &e).len(), 1);
        assert_eq!(recues.lock().unwrap().len(), 1);
    }

    #[test]
    fn coupure_reseau_relance_la_prise() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let dossier = dossier_temporaire("reprise-reseau");
        let (claude, tache, etapes) = (client("http://127.0.0.1:1"), tache(), scenario());
        let e = Essai {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen: None,
            numero: 1,
            prise: 1,
            prises: 2,
        };
        let bilans = prendre(&mut poste, &e);
        assert_eq!(bilans.len(), 2, "{:?}", bilans[0].panne);
        assert!(bilans.iter().all(|b| b.relancable && b.panne.as_ref().unwrap().starts_with(INJOIGNABLE)));
    }

    #[test]
    fn remise_en_etat_lancee_apres_la_prise() {
        let (mut poste, arret) = (FauxPoste::nouveau(), Arret::default());
        let dossier = dossier_temporaire("remise");
        let trace = dossier.join("remis.txt");
        let (base, _) = faux_serveur(vec![BONNE(); 3].into_iter().map(reponse_vue).collect());
        let (claude, mut tache, etapes) = (client(&base), tache(), scenario());
        tache.remise = ["cmd", "/c", "echo.>", &trace.to_string_lossy()].map(String::from).to_vec();
        let e = Essai {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen: None,
            numero: 1,
            prise: 1,
            prises: 1,
        };
        assert!(guider(&mut poste, &e).reussi);
        assert!(trace.exists());

        let mut echec = self::tests::tache();
        echec.remise = ["cmd", "/c", "exit 3"].map(String::from).to_vec();
        assert!(matches!(remettre(&echec), Err(Echec::Banc(_))));
    }

    #[test]
    fn guide_non_rejouable_jusqu_a_la_repetition() {
        let chemin = dossier_temporaire("rejouable").join("guide.json");
        let guide = json!({"rejouable": false, "etapes": [
            {"action": "key", "source": 1, "cible": "", "valeur": "ctrl+s", "avant": "a", "attendu": "b", "facultative": true}]});
        fs::write(&chemin, guide.to_string()).unwrap();
        assert!(!lire_guide(&chemin).unwrap().rejouable);
        marquer_rejouable(&chemin).unwrap();
        let lu = lire_guide(&chemin).unwrap();
        assert!(lu.rejouable && lu.etapes[0].facultative);
        assert!(fs::read_to_string(&chemin).unwrap().contains("\"source\""), "le reste du guide ne bouge pas");
    }

    #[test]
    fn document_copie_sous_un_nom_par_essai() {
        let dossier = dossier_temporaire("doc");
        let essai = dossier.join("word-01");
        fs::create_dir(&essai).unwrap();
        let modele = dossier.join("tache.docx");
        fs::write(&modele, b"docx").unwrap();
        let mut t = tache();
        t.document = Some(modele);
        let copie = copier_document(&t, &essai).unwrap().unwrap();
        assert!(copie.ends_with("word-01/tache-word-01.docx") && copie.exists() && copie.is_absolute());
        t.nom_document = Some("Document".into());
        let copie = copier_document(&t, &essai).unwrap().unwrap();
        assert!(copie.ends_with("word-01/Document.docx") && copie.exists(), "le nom que montre la vidéo");
    }

    #[test]
    fn clic_lu_dans_le_fichier_du_curseur() {
        let dossier = dossier_temporaire("curseur");
        let video = dossier.join("v.mp4").to_string_lossy().into_owned();
        let samples =
            json!({"samples": [{"timeMs": 5, "interactionType": "move"}, {"timeMs": 2500, "interactionType": "click"}]});
        fs::write(format!("{video}.cursor.json"), samples.to_string()).unwrap();
        assert_eq!(premier_clic_video(&video), Some(2.5));
        assert_eq!(premier_clic_video("absent.mp4"), None);
    }
}

#[cfg(test)]
mod chapitres_tests {
    use super::*;

    #[test]
    fn un_instant_suit_les_coupes_et_les_accelerations() {
        // 0-2 s coupées, 10-20 s accélérées ×4, le reste tel quel.
        let (trims, vitesses) = (vec![(0, 2000)], vec![(10_000, 20_000, 4.0)]);
        assert_eq!(sur_export(1.0, &trims, &vitesses), 0.0, "dans la coupe du début");
        assert_eq!(sur_export(5.0, &trims, &vitesses), 3000.0);
        assert_eq!(sur_export(14.0, &trims, &vitesses), 9000.0, "8 s puis 4 s vues en 1 s");
        assert_eq!(sur_export(30.0, &trims, &vitesses), 20_500.0, "8 + 2,5 + 10");
    }

    #[test]
    fn un_chapitre_par_etape_bout_a_bout_jusqu_a_la_fin() {
        let (trims, vitesses) = (vec![(0, 2000), (28_000, 30_000)], vec![(10_000, 20_000, 4.0)]);
        // Les gestes commencent à 3 s, 8,3 s et 21,3 s de notre horloge, sans décalage avec la vidéo ;
        // les clics partent à 4 s et 22 s, la saisie de l'étape 2 n'en a pas.
        let ch = chapitres(&[(1, 3.0, Some(4.0)), (2, 8.3, None), (4, 21.3, Some(22.0))], 0.0, &trims, &vitesses, 30.0);
        assert_eq!(
            ch,
            vec![
                Chapitre { step: 1, start_ms: 0, end_ms: 6000, click_ms: Some(2000) , ..Chapitre::default() },
                Chapitre { step: 2, start_ms: 6000, end_ms: 11_500, click_ms: None , ..Chapitre::default() },
                Chapitre { step: 4, start_ms: 11_500, end_ms: 18_500, click_ms: Some(12_500) , ..Chapitre::default() },
            ],
            "une étape facultative sautée garde son numéro"
        );
    }

    #[test]
    fn sur_la_regle_en_secondes_de_la_prise_brute() {
        // Notre horloge a 1,5 s d'avance sur la vidéo : la règle ignore les coupes et les accélérations.
        let r = sur_regle(&[(1, 3.0, Some(4.0)), (2, 8.3, None), (4, 21.3, Some(22.0))], -1.5, 30.0);
        let vu: Vec<_> = r.iter().map(|p| (p.step, p.start_s, p.end_s, p.click_s)).collect();
        let (deux, quatre) = (8.3 - 1.5 - AVANT_GESTE, 21.3 - 1.5 - AVANT_GESTE);
        assert_eq!(vu, [(1, 0.0, deux, Some(2.5)), (2, deux, quatre, None), (4, quatre, 30.0, Some(20.5))]);
    }

    #[test]
    fn aucun_geste_aucun_chapitre() {
        assert!(chapitres(&[], 0.0, &[], &[], 12.0).is_empty());
    }

    #[test]
    fn reprise_saute_les_etapes_deja_validees() {
        let etapes: Vec<Etape> = (0..5)
            .map(|i| Etape {
                action: Action::LeftClick,
                cible: format!("Bouton {i}"),
                valeur: String::new(),
                avant: String::new(),
                attendu: format!("État {i}"),
                facultative: false,
                irreversible: false,
            })
            .collect();

        let mut jouees = Vec::new();
        let arret = deroule_depuis(
            &etapes,
            3,
            |_faite, _suivante| Ok(Vue { pret: true, conforme: true, x: 10, y: 10, x2: 0, y2: 0, raison: String::new() }),
            |etape, _vue| {
                jouees.push(etape.cible.clone());
                Ok(())
            },
        )
        .unwrap();

        assert!(arret.is_none());
        assert_eq!(jouees, vec!["Bouton 3", "Bouton 4"], "les étapes 0..2 ne doivent jamais être rejouées");
    }

    #[test]
    fn hotspot_reste_dans_le_viewport() {
        let bord_haut = calculer_hotspot(0, 0, 1920, 1080);
        assert_eq!(bord_haut.x, 0);
        assert_eq!(bord_haut.y, 0);
        assert!(bord_haut.w > 0 && bord_haut.h > 0);
        assert!(bord_haut.x + bord_haut.w <= 1920);
        assert!(bord_haut.y + bord_haut.h <= 1080);
        assert!((0.0..=1.0).contains(&bord_haut.norm_x));
        assert!((0.0..=1.0).contains(&bord_haut.norm_cy));

        let bord_bas = calculer_hotspot(1919, 1079, 1920, 1080);
        assert!(bord_bas.x + bord_bas.w <= 1920);
        assert!(bord_bas.y + bord_bas.h <= 1080);
        assert_eq!(bord_bas.cx, 1919);
        assert_eq!(bord_bas.cy, 1079);
    }

    #[test]
    fn saisie_sensible_est_caviardee() {
        let mot_de_passe = Etape {
            action: Action::Type,
            cible: "Champ mot de passe".into(),
            valeur: "SuperSecret123!".into(),
            avant: String::new(),
            attendu: "Champ rempli".into(),
            facultative: false,
            irreversible: false,
        };
        assert_eq!(saisie_attendue_sure(&mot_de_passe), None);

        let client = Etape {
            action: Action::Type,
            cible: "Nom du client".into(),
            valeur: "Acme Corp".into(),
            avant: String::new(),
            attendu: "Nom saisi".into(),
            facultative: false,
            irreversible: false,
        };
        assert_eq!(saisie_attendue_sure(&client).as_deref(), Some("Acme Corp"));
    }

    #[test]
    fn cliche_ancien_format_reste_lisible() {
        let legacy = r#"{"point":[0.5,0.25],"ecart":0.12,"avant":"avant_1.jpg","apres":"apres_1.jpg"}"#;
        let parsed: Cliche = serde_json::from_str(legacy).unwrap();
        assert_eq!(parsed.point, Some([0.5, 0.25]));
        assert_eq!(parsed.avant.as_deref(), Some("avant_1.jpg"));
        assert!(parsed.hotspot_rect.is_none());
        assert!(parsed.expected_input.is_none());
    }

    #[test]
    fn auto_pii_blur_floute_zone_sensible_avant_jpeg() {
        let mut rgb = vec![0u8; 320 * 120 * 3];
        // Pixel (160, 60) rouge vif, pixel (161, 60) bleu vif -> dans le même bloc 12×12 autour de (160, 60).
        let p0 = (60 * 320 + 160) * 3;
        let p1 = (60 * 320 + 161) * 3;
        rgb[p0] = 250;
        rgb[p1 + 2] = 250;
        // Pixel (4, 4) vert -> hors zone floutée.
        let ext = (4 * 320 + 4) * 3;
        rgb[ext + 1] = 210;

        let mut img = Image { w: 320, h: 120, rgb };
        let etape_pii = Etape {
            action: Action::Type,
            cible: "Champ e-mail client".into(),
            valeur: "awa@corp.ci".into(),
            avant: String::new(),
            attendu: "E-mail saisi".into(),
            facultative: false,
            irreversible: false,
        };
        let zone = flouter_etape_sensible(&mut img, &etape_pii, 160, 60);
        assert!(zone.is_some());
        assert_eq!(img.rgb[p0], img.rgb[p1], "les pixels de la zone PII doivent être homogénéisés par blocs");
        assert_eq!(img.rgb[p0 + 2], img.rgb[p1 + 2]);
        assert_eq!(img.rgb[ext + 1], 210, "les pixels hors zone ne doivent pas être altérés");

        // Étape non sensible : aucun floutage appliqué.
        let mut img_ok = Image { w: 320, h: 120, rgb: vec![10u8; 320 * 120 * 3] };
        let etape_normale = Etape {
            action: Action::Type,
            cible: "Nom du dossier".into(),
            valeur: "Facture FAC-2026-0042".into(),
            avant: String::new(),
            attendu: "Nom affiché".into(),
            facultative: false,
            irreversible: false,
        };
        assert_eq!(flouter_etape_sensible(&mut img_ok, &etape_normale, 160, 60), None);
    }
}
