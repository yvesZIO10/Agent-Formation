//! Les retouches d'un tuto filmé : texte, flèche, flou, zoom et habillage posés par OpenScreen sur le projet gardé au
//! film, sans souris ni clavier, puis un nouvel export, envoyé comme une vidéo filmée. Le minutage ne change pas :
//! les chapitres de la plateforme servent tels quels.
use std::collections::HashSet;
use std::fs;
use std::path::{Path, PathBuf};

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::claude::{Boite, Claude, Usage};
use crate::envoi::{self, Envoi};
use crate::mcp::Mcp;
use crate::rejeu::{Chapitre, Cliche};

/// Dans le dossier de la demande, écrit après le film.
pub const FICHIER: &str = "openscreen.json";
const ABSENT: &str = "Le projet OpenScreen de ce tuto n'est pas sur ce poste : il a été filmé sur un autre poste ou avant cette version de l'agent.";
/// La boîte d'une flèche, en pourcentage de l'image composée.
const FLECHE: (f64, f64) = (10.0, 8.0);
/// L'écart entre une cible et le texte posé près d'elle, en pourcentage de la hauteur.
const ECART_TEXTE: f64 = 6.0;
/// Ce qu'un flou déborde de sa cible, en pourcentage de la prise.
const MARGE_FLOU: f64 = 2.0;

/// Une étape sur la règle d'OpenScreen, en secondes de la prise brute.
#[derive(Serialize, Deserialize, Clone, Debug, PartialEq)]
pub struct Plage {
    pub step: usize,
    pub start_s: f64,
    pub end_s: f64,
    pub click_s: Option<f64>,
}

/// Le projet OpenScreen d'un tuto filmé, et les annotations que les retouches y ont posées.
#[derive(Serialize, Deserialize, Clone, Debug, PartialEq)]
pub struct Projet {
    pub project_id: String,
    pub video_path: String,
    pub steps: Vec<Plage>,
    #[serde(default)]
    pub annotations: Vec<String>,
}

#[derive(Deserialize)]
struct Retouche {
    ops: Vec<Value>,
    chapters: Vec<Chapitre>,
    duration_ms: u64,
}

/// L'habillage, sous les noms de `setEditorSettings`. Seules les clés données partent.
#[derive(Deserialize, Serialize, Debug)]
struct Habit {
    #[serde(rename(deserialize = "background", serialize = "wallpaper"), skip_serializing_if = "Option::is_none")]
    background: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    padding: Option<f64>,
    #[serde(rename(deserialize = "radius", serialize = "borderRadius"), skip_serializing_if = "Option::is_none")]
    radius: Option<f64>,
    #[serde(rename(deserialize = "shadow", serialize = "shadowIntensity"), skip_serializing_if = "Option::is_none")]
    shadow: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    frame: Option<String>,
}

#[derive(Deserialize, Debug)]
#[serde(tag = "kind", rename_all = "lowercase")]
enum Op {
    Text { step: usize, text: String, place: String, target: Option<String> },
    Arrow { step: usize, target: String, color: Option<String> },
    Blur { step: Option<usize>, target: String, style: String },
    Zoom { step: usize, depth: u8 },
    Look(Habit),
    Clear,
}

const GENRES: [&str; 6] = ["clear", "look", "zoom", "text", "arrow", "blur"];

/// Le nettoyage d'abord, puis ce qui change l'image composée, où se placent ensuite textes et flèches.
fn rang(op: &Op) -> u8 {
    match op {
        Op::Clear => 0,
        Op::Look(_) | Op::Zoom { .. } => 1,
        _ => 2,
    }
}

fn lire_op(op: &Value) -> Result<Op, String> {
    let genre = op["kind"].as_str().unwrap_or_default();
    if !GENRES.contains(&genre) {
        return Err(format!("Retouche inconnue : « {genre} »."));
    }
    serde_json::from_value(op.clone()).map_err(|e| format!("Retouche « {genre} » illisible : {e}"))
}

/// Applique les retouches, exporte `retouche-<n>.mp4` dans le dossier de la demande et met la vidéo en file d'envoi.
/// Une retouche ratée remet le projet comme avant et n'exporte rien.
pub fn retoucher(
    openscreen: &[String],
    claude: &Claude,
    racine: &Path,
    dossier: &Path,
    execution: &str,
    demande: &Value,
) -> Result<bool, String> {
    let r: Retouche = serde_json::from_value(demande.clone()).map_err(|e| format!("Retouche illisible : {e}"))?;
    let mut ops = r.ops.iter().map(lire_op).collect::<Result<Vec<_>, _>>()?;
    ops.sort_by_key(rang);
    let chemin = dossier.join(FICHIER);
    let projet: Projet = fs::read_to_string(&chemin).ok().and_then(|t| serde_json::from_str(&t).ok()).ok_or(ABSENT)?;
    let mcp = Mcp::lancer(openscreen)?;
    // Un projet fermé dans l'éditeur ne s'édite qu'avec un point de reprise : c'est son seul retour arrière.
    let point = mcp.editer("createCheckpoint", json!({"projectId": projet.project_id}))?;
    let point = point["checkpointId"].as_str().ok_or("createCheckpoint : réponse sans checkpointId")?.to_string();
    let fichier = libre(dossier);
    let mut a = Atelier { mcp: &mcp, claude, dossier, projet, usage: Usage::default() };
    let fait = ops.iter().try_for_each(|op| a.appliquer(op)).and_then(|()| mcp.exporter(&a.projet.project_id, &fichier));
    if let Err(e) = fait {
        let retour = json!({"projectId": a.projet.project_id, "checkpointId": point});
        if let Err(r) = mcp.editer("restoreCheckpoint", retour) {
            eprintln!("projet non remis en état : {r}");
        }
        let _ = fs::remove_file(&fichier);
        return Err(e);
    }
    println!("retouche : {} appel(s) au regard, {:.4} $", a.usage.appels, a.usage.cout_usd());
    let texte = serde_json::to_string_pretty(&a.projet).map_err(|e| e.to_string())?;
    if let Err(e) = fs::write(&chemin, texte) {
        eprintln!("{} : {e}", chemin.display());
    }
    // Les captures du guide restent celles du film : aucune ne part avec la retouche.
    let chapitres = r.chapters.into_iter().map(|c| Chapitre { cliche: Cliche::default(), ..c }).collect();
    envoi::ajouter(racine, Envoi { execution: execution.into(), fichier, duree_ms: r.duration_ms, chapitres })?;
    Ok(true)
}

/// Le premier `retouche-<n>.mp4` libre du dossier.
fn libre(dossier: &Path) -> PathBuf {
    (1..).map(|n| dossier.join(format!("retouche-{n}.mp4"))).find(|f| !f.exists()).unwrap()
}

struct Atelier<'a> {
    mcp: &'a Mcp,
    claude: &'a Claude,
    dossier: &'a Path,
    projet: Projet,
    usage: Usage,
}

impl Atelier<'_> {
    fn outil(&self, nom: &'static str, mut args: Value) -> Result<Value, String> {
        args["projectId"] = json!(self.projet.project_id);
        self.mcp.editer(nom, args)
    }

    fn plage(&self, step: usize) -> Result<Plage, String> {
        let p = self.projet.steps.iter().find(|p| p.step == step);
        p.cloned().ok_or_else(|| format!("L'étape {step} n'est pas dans ce tuto."))
    }

    /// La cible sur l'image composée (`cadre`) ou sur la prise brute, à l'instant du clic de l'étape, sinon au milieu.
    fn situer(&mut self, cadre: bool, p: &Plage, cible: &str, ou: &str) -> Result<Boite, String> {
        let t = p.click_s.unwrap_or((p.start_s + p.end_s) / 2.0);
        let args = match cadre {
            true => json!({"projectId": self.projet.project_id, "atSec": [t]}),
            false => json!({"path": self.projet.video_path, "atSec": [t]}),
        };
        let images = match self.mcp.images(args.clone()) {
            // Sans rendu image par image, getFrames lit le dernier export de ce processus.
            Err(e) if e.contains("call exportVideo first") => {
                self.mcp.exporter(&self.projet.project_id, &self.dossier.join("apercu-retouche.mp4"))?;
                self.mcp.images(args)
            }
            r => r,
        }?;
        let image = images.first().ok_or("getFrames : aucune image")?;
        let b = self.claude.situer(image, cible, &mut self.usage)?;
        if !b.trouve {
            return Err(format!("« {cible} » est introuvable à l'image {ou}."));
        }
        Ok(b)
    }

    fn annoter(&mut self, p: &Plage, mut args: Value) -> Result<(), String> {
        (args["startSec"], args["endSec"]) = (json!(p.start_s), json!(p.end_s));
        let r = self.outil("addAnnotation", args)?;
        let id = r["annotationId"].as_str().ok_or("addAnnotation : réponse sans annotationId")?;
        self.projet.annotations.push(id.into());
        Ok(())
    }

    fn appliquer(&mut self, op: &Op) -> Result<(), String> {
        match op {
            Op::Text { step, text, place, target } => {
                let p = self.plage(*step)?;
                let (x, y) = match (place.as_str(), target) {
                    ("top", _) => (50.0, 10.0),
                    ("bottom", _) => (50.0, 90.0),
                    ("near", Some(cible)) => {
                        let b = self.situer(true, &p, cible, &format!("de l'étape {step}"))?;
                        // Sous une cible du haut, au-dessus d'une cible du bas.
                        let y = if b.y < 50.0 { b.y + b.h / 2.0 + ECART_TEXTE } else { b.y - b.h / 2.0 - ECART_TEXTE };
                        (b.x.clamp(15.0, 85.0), y.clamp(5.0, 95.0))
                    }
                    _ => return Err(format!("Texte de l'étape {step} : place « {place} » sans cible.")),
                };
                self.annoter(&p, json!({"type": "text", "text": text, "x": x, "y": y}))
            }
            Op::Arrow { step, target, color } => {
                let p = self.plage(*step)?;
                let b = self.situer(true, &p, target, &format!("de l'étape {step}"))?;
                // ponytail: flèche horizontale, du côté où il y a de la place ; une diagonale si les bords gênent.
                let (x, sens) = match b.x > 50.0 {
                    true => (b.x - b.w / 2.0 - FLECHE.0 / 2.0, "right"),
                    false => (b.x + b.w / 2.0 + FLECHE.0 / 2.0, "left"),
                };
                let mut figure = json!({"arrowDirection": sens});
                if let Some(c) = color {
                    figure["color"] = json!(c);
                }
                let x = x.clamp(FLECHE.0 / 2.0, 100.0 - FLECHE.0 / 2.0);
                let y = b.y.clamp(FLECHE.1 / 2.0, 100.0 - FLECHE.1 / 2.0);
                let args = json!({"type": "figure", "x": x, "y": y, "width": FLECHE.0, "height": FLECHE.1, "figureData": figure});
                self.annoter(&p, args)
            }
            Op::Blur { step, target, style } => {
                let (p, ou) = match step {
                    Some(s) => (self.plage(*s)?, format!("de l'étape {s}")),
                    // ponytail: toute la prise, cible cherchée au milieu ; elle doit rester au même endroit.
                    None => {
                        let fin = self.projet.steps.last().map_or(0.0, |p| p.end_s);
                        (Plage { step: 0, start_s: 0.0, end_s: fin, click_s: None }, "de la vidéo".into())
                    }
                };
                let b = self.situer(false, &p, target, &ou)?;
                let (w, h) = ((b.w + MARGE_FLOU).min(100.0), (b.h + MARGE_FLOU).min(100.0));
                let args = json!({"type": "blur", "x": b.x, "y": b.y, "width": w, "height": h, "blurData": {"type": style}});
                self.annoter(&p, args)
            }
            Op::Zoom { step, depth } => {
                let p = self.plage(*step)?;
                let doc = self.outil("getCurrentDocument", json!({}))?;
                let zooms: Vec<String> = doc["zoomRanges"]
                    .as_array()
                    .into_iter()
                    .flatten()
                    .filter(|z| {
                        z["startSec"].as_f64().unwrap_or(0.0) < p.end_s && z["endSec"].as_f64().unwrap_or(0.0) > p.start_s
                    })
                    .filter_map(|z| z["id"].as_str().map(String::from))
                    .collect();
                match (*depth, zooms.is_empty()) {
                    (0, _) => {
                        // Des zooms qui se touchent partent ensemble : removedIds les nomme tous.
                        let mut partis = HashSet::new();
                        for id in &zooms {
                            if partis.contains(id) {
                                continue;
                            }
                            let r = self.outil("removeModifier", json!({"id": id}))?;
                            partis.extend(
                                r["removedIds"].as_array().into_iter().flatten().filter_map(|v| v.as_str()).map(String::from),
                            );
                        }
                        Ok(())
                    }
                    // Sur le clic : le zoom suit le pointeur enregistré.
                    (d, true) => {
                        let suivi = if p.click_s.is_some() { "auto" } else { "manual" };
                        let args = json!({"startSec": p.start_s, "endSec": p.end_s, "depth": d, "focusMode": suivi});
                        self.outil("addZoom", args).map(|_| ())
                    }
                    (d, false) => {
                        zooms.iter().try_for_each(|id| self.outil("setZoom", json!({"zoomId": id, "depth": d})).map(|_| ()))
                    }
                }
            }
            Op::Look(habit) => {
                let reglages = serde_json::to_value(habit).map_err(|e| e.to_string())?;
                if reglages.as_object().is_some_and(|o| o.is_empty()) {
                    return Ok(());
                }
                self.outil("setEditorSettings", reglages).map(|_| ())
            }
            Op::Clear => {
                for id in std::mem::take(&mut self.projet.annotations) {
                    match self.outil("removeModifier", json!({"id": id})) {
                        // Déjà retirée dans l'éditeur, ou partie avec sa voisine.
                        Err(e) if e.contains("No zoom / speed / annotation") => {}
                        r => r.map(|_| ())?,
                    }
                }
                Ok(())
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::claude::tests::{client, faux_serveur, reponse_vue};
    use crate::mcp::tests::{dossier_temporaire, faux_serveur as faux_mcp};

    fn projet() -> Projet {
        let plage = |step, start_s, end_s, click_s| Plage { step, start_s, end_s, click_s };
        Projet {
            project_id: "projet".into(),
            video_path: "C:/absent/prise.mp4".into(),
            steps: vec![plage(1, 0.0, 4.5, Some(2.0)), plage(2, 4.5, 30.0, None)],
            annotations: vec!["ann_ancienne".into()],
        }
    }

    /// Une retouche sur le faux OpenScreen : rend son issue, le dossier et les appels reçus.
    fn retouche(nom: &str, mode: &str, ops: Value, vues: Vec<Value>) -> (Result<bool, String>, PathBuf, Vec<Value>) {
        let dossier = dossier_temporaire(nom);
        let demande = dossier.join("demande");
        fs::create_dir_all(&demande).unwrap();
        fs::write(demande.join(FICHIER), serde_json::to_string(&projet()).unwrap()).unwrap();
        let journal = dossier.join("mcp");
        let commande = [faux_mcp(), journal.to_string_lossy().into_owned(), mode.into()];
        let (base, _) = faux_serveur(vues.into_iter().map(reponse_vue).collect());
        let r =
            json!({"ops": ops, "chapters": [{"step": 1, "start_ms": 0, "end_ms": 4000, "click_ms": 1200}], "duration_ms": 72717});
        let fin = retoucher(&commande, &client(&base), &dossier, &demande, "exec", &r);
        let appels = fs::read_to_string(&journal).unwrap_or_default();
        (fin, dossier, appels.lines().map(|l| serde_json::from_str(l).unwrap()).collect())
    }

    fn trouve(x: f64, y: f64) -> Value {
        json!({"trouve": true, "x": x, "y": y, "w": 10.0, "h": 4.0})
    }

    #[test]
    fn texte_fleche_flou_et_habillage_sur_la_regle_et_dans_le_bon_repere() {
        let ops = json!([
            {"kind": "text", "step": 2, "text": "Ici", "place": "top"},
            {"kind": "arrow", "step": 1, "target": "Enregistrer", "color": "#ff0000"},
            {"kind": "blur", "step": null, "target": "l'adresse", "style": "mosaic"},
            {"kind": "look", "background": "#101010", "radius": 12, "frame": "laptop"},
            {"kind": "clear"},
        ]);
        let (fin, dossier, appels) = retouche("retouche", "ok", ops, vec![trouve(80.0, 30.0), trouve(20.0, 60.0)]);
        assert_eq!(fin, Ok(true));
        let noms: Vec<&str> = appels.iter().map(|a| a["outil"].as_str().unwrap()).collect();
        assert_eq!(
            noms,
            [
                "createCheckpoint",
                "removeModifier",
                "setEditorSettings",
                "addAnnotation",
                "getFrames",
                "addAnnotation",
                "getFrames",
                "addAnnotation",
                "exportVideo"
            ]
        );
        assert!(appels.iter().all(|a| a["args"]["projectId"] == "projet" || a["outil"] == "getFrames"));
        assert_eq!(appels[1]["args"]["id"], "ann_ancienne", "les annotations d'avant d'abord");
        assert_eq!(
            appels[2]["args"],
            json!({"projectId": "projet", "wallpaper": "#101010", "borderRadius": 12.0, "frame": "laptop"})
        );
        let texte = &appels[3]["args"];
        assert_eq!(
            (texte["type"].as_str(), texte["startSec"].as_f64(), texte["endSec"].as_f64()),
            (Some("text"), Some(4.5), Some(30.0))
        );
        assert_eq!((texte["x"].as_f64(), texte["y"].as_f64()), (Some(50.0), Some(10.0)));
        // La flèche se cherche sur l'image composée, au clic de l'étape, et pointe la cible depuis sa gauche.
        assert_eq!(appels[4]["args"], json!({"projectId": "projet", "atSec": [2.0]}));
        let fleche = &appels[5]["args"];
        assert_eq!(
            (fleche["type"].as_str(), fleche["startSec"].as_f64(), fleche["endSec"].as_f64()),
            (Some("figure"), Some(0.0), Some(4.5))
        );
        assert_eq!(fleche["figureData"], json!({"arrowDirection": "right", "color": "#ff0000"}));
        assert_eq!((fleche["x"].as_f64(), fleche["y"].as_f64()), (Some(70.0), Some(30.0)));
        // Le flou se cherche sur la prise brute, au milieu de toute la vidéo, et garde son cadre en pourcentage de la prise.
        assert_eq!(appels[6]["args"], json!({"path": "C:/absent/prise.mp4", "atSec": [15.0]}));
        let flou = &appels[7]["args"];
        assert_eq!((flou["startSec"].as_f64(), flou["endSec"].as_f64()), (Some(0.0), Some(30.0)));
        assert_eq!(
            (flou["x"].as_f64(), flou["y"].as_f64(), flou["width"].as_f64(), flou["height"].as_f64()),
            (Some(20.0), Some(60.0), Some(12.0), Some(6.0))
        );
        assert_eq!(flou["blurData"], json!({"type": "mosaic"}));
        assert!(appels[8]["args"]["path"].as_str().unwrap().ends_with("retouche-1.mp4"));

        let garde: Projet = serde_json::from_str(&fs::read_to_string(dossier.join("demande").join(FICHIER)).unwrap()).unwrap();
        assert_eq!(garde.annotations, ["ann_1", "ann_2", "ann_3"], "les nouvelles seules, l'ancienne est retirée");
        let envois: Vec<Envoi> = serde_json::from_str(&fs::read_to_string(dossier.join("envois.json")).unwrap()).unwrap();
        assert_eq!(
            (envois[0].execution.as_str(), envois[0].duree_ms, envois[0].chapitres[0].click_ms),
            ("exec", 72717, Some(1200))
        );
        assert!(envois[0].fichier.ends_with("retouche-1.mp4") && envois[0].fichier.exists());
    }

    #[test]
    fn zoom_retire_regle_ou_ajoute_sur_l_etape() {
        // Le faux projet a un zoom de 1 à 3 s : sur l'étape 1, pas sur l'étape 2.
        let ops = json!([{"kind": "zoom", "step": 1, "depth": 0}, {"kind": "zoom", "step": 1, "depth": 5}, {"kind": "zoom", "step": 2, "depth": 2}]);
        let (fin, _, appels) = retouche("retouche-zoom", "ok", ops, vec![]);
        assert_eq!(fin, Ok(true));
        let edits: Vec<&Value> = appels.iter().filter(|a| a["outil"] != "getCurrentDocument").map(|a| &a["args"]).collect();
        assert_eq!(edits[1], &json!({"projectId": "projet", "id": "zoom_1"}));
        assert_eq!(edits[2], &json!({"projectId": "projet", "zoomId": "zoom_1", "depth": 5}));
        assert_eq!(edits[3], &json!({"projectId": "projet", "startSec": 4.5, "endSec": 30.0, "depth": 2, "focusMode": "manual"}));
    }

    #[test]
    fn une_retouche_ratee_remet_le_projet_et_n_exporte_rien() {
        let ops = json!([{"kind": "arrow", "step": 1, "target": "le bouton Payer"}]);
        let absent = json!({"trouve": false, "x": 0.0, "y": 0.0, "w": 0.0, "h": 0.0});
        let (fin, dossier, appels) = retouche("retouche-ratee", "ok", ops, vec![absent]);
        assert_eq!(fin, Err("« le bouton Payer » est introuvable à l'image de l'étape 1.".into()));
        let noms: Vec<&str> = appels.iter().map(|a| a["outil"].as_str().unwrap()).collect();
        assert_eq!(noms, ["createCheckpoint", "getFrames", "restoreCheckpoint"]);
        assert_eq!(appels[2]["args"], json!({"projectId": "projet", "checkpointId": "cp_1"}));
        assert!(!dossier.join("envois.json").exists() && !dossier.join("demande/retouche-1.mp4").exists());
        let garde: Projet = serde_json::from_str(&fs::read_to_string(dossier.join("demande").join(FICHIER)).unwrap()).unwrap();
        assert_eq!(garde, projet(), "openscreen.json intact");
    }

    #[test]
    fn retouche_inconnue_refusee_avant_openscreen() {
        let (fin, _, appels) = retouche("retouche-inconnue", "ok", json!([{"kind": "sticker", "step": 1}]), vec![]);
        assert_eq!(fin, Err("Retouche inconnue : « sticker ».".into()));
        assert!(appels.is_empty());
    }

    /// À la main, sur le vrai OpenScreen et un projet du poste (une copie) : un texte, un zoom et un habillage, sans
    /// vision. `RETOUCHE_OPENSCREEN` (l'exe), `RETOUCHE_PROJET`, `RETOUCHE_VIDEO` ; la vidéo sort dans target/essais.
    #[test]
    #[ignore]
    fn essai_reel_sur_openscreen() {
        let var = |nom: &str| std::env::var(nom).unwrap_or_else(|_| panic!("{nom} manque"));
        let dossier = dossier_temporaire("retouche-reelle");
        let demande = dossier.join("demande");
        fs::create_dir_all(&demande).unwrap();
        let plage = |step, start_s, end_s, click_s| Plage { step, start_s, end_s, click_s };
        let projet = Projet {
            project_id: var("RETOUCHE_PROJET"),
            video_path: var("RETOUCHE_VIDEO").into(),
            steps: vec![plage(1, 8.0, 20.0, Some(12.0)), plage(2, 20.0, 40.0, Some(30.0))],
            annotations: vec![],
        };
        fs::write(demande.join(FICHIER), serde_json::to_string(&projet).unwrap()).unwrap();
        let ops = json!([
            {"kind": "text", "step": 1, "text": "Cliquez dans la page", "place": "top"},
            {"kind": "zoom", "step": 2, "depth": 2},
            {"kind": "look", "padding": 6, "radius": 12, "background": "#1F4E3D"}
        ]);
        let r = json!({"ops": ops, "chapters": [{"step": 1, "start_ms": 0, "end_ms": 4000}], "duration_ms": 1000});
        let fin = retoucher(&[var("RETOUCHE_OPENSCREEN")], &client("http://127.0.0.1:9"), &dossier, &demande, "exec", &r);
        assert_eq!(fin, Ok(true), "{}", fs::read_to_string(demande.join(FICHIER)).unwrap_or_default());
        println!("{}", fs::read_to_string(demande.join(FICHIER)).unwrap());
    }

    #[test]
    fn sans_projet_sur_ce_poste() {
        let dossier = dossier_temporaire("retouche-sans-projet");
        let r = json!({"ops": [], "chapters": [], "duration_ms": 1});
        let fin = retoucher(&[faux_mcp()], &client("http://127.0.0.1:9"), &dossier, &dossier, "exec", &r);
        assert_eq!(fin, Err(ABSENT.into()));
    }
}
