//! La création du scénario : Sonnet exécute la consigne (`explorer`, `boucle_agent` du lot 0), ou un expert la montre
//! (`montrer`, C14). Dans les deux cas, le parcours brut devient un `guide.json` que rien ne filme avant une répétition.
use std::fs::{self, File};
use std::io::Write;
use std::path::{Path, PathBuf};
use std::time::Instant;

use serde::Serialize;
use serde_json::{Value, json};

use crate::claude::{Brute, Claude, SE_CONNECTER, Usage, Verdict, resultat, utilisateur};
use crate::ecran::{SEUIL_ECART, ecart, ecran_stable};
use crate::gestes::{Arret, Bouton, Echec, Fenetre, Poste, R, banc, executer, ramener};
use crate::journal::{self, Evenement};
use crate::plateforme;
use crate::rejeu::{Action, Etape, Guide, Tache, copier_document, lire_guide, remettre};

const MAX_TOURS: usize = 60;
/// Un tableau à remplir prend plus de 5 minutes, à 3 ou 4 secondes le geste (essai du 11/11) : 15 minutes.
const MAX_SECONDES: f64 = 900.0;
/// Dit dans le fil tel quel : ce que le créateur peut faire, pas ce que l'agent a compté.
const TROP_LONGUE: &str =
    "ÉCHEC : la tâche est trop longue à explorer d'un coup. Demandez un exemple plus court, ou coupez le tuto en deux.";
const PAS_MONTRER: f64 = 0.2;

/// Ce que la création demande, d'où qu'elle vienne.
pub struct Demande<'a> {
    pub claude: &'a Claude,
    pub arret: &'a Arret,
    pub tache: &'a Tache,
    pub consigne: &'a str,
    pub logiciel: &'a str,
    pub dossier: &'a Path,
    /// Les actions interdites que la garde fait respecter.
    pub interdits: &'a [String],
    /// L'hôte d'un site, pour son identifiant dans le coffre de Windows.
    pub site: Option<&'a str>,
}

#[derive(Default, Serialize)]
pub struct Rapport {
    pub statut: String,
    pub secondes: f64,
    pub etapes_brutes: usize,
    pub etapes: usize,
    /// Les critères que le juge du rejeu refuse encore sur les captures du parcours, après une réécriture.
    pub criteres_refuses: Vec<String>,
    /// Les numéros des étapes qu'aucun écran du parcours ne montre, ajoutées par l'agent : l'expert doit les confirmer.
    pub etapes_ajoutees: Vec<usize>,
    /// L'étape que la garde a jugée irréversible : arrêtée avant d'être faite, elle ne le sera qu'au film.
    pub etape_irreversible: Option<usize>,
    pub usage: Usage,
    pub usage_juge: Usage,
    pub cout_usd: f64,
    pub guide: Option<PathBuf>,
}

impl Rapport {
    fn chiffrer(&mut self) {
        self.cout_usd = self.usage.cout_sonnet_usd() + self.usage_juge.cout_usd();
    }
}

impl Rapport {
    /// Un guide existe : il peut partir en répétition. Le regard seul juge, pour tout logiciel (décision du 10/11).
    pub fn exploitable(&self) -> bool {
        self.guide.is_some()
    }
}

enum Sortie {
    Fait,
    Texte(String),
    Image(Vec<u8>),
}

fn point(entree: &Value, champ: &str) -> R<(i64, i64)> {
    match (entree[champ][0].as_i64(), entree[champ][1].as_i64()) {
        (Some(x), Some(y)) => Ok((x, y)),
        _ => Err(Echec::Banc(format!("{champ} manquant"))),
    }
}

fn dans_ecran(poste: &impl Poste, (x, y): (i64, i64)) -> R<(i32, i32)> {
    let (w, h) = poste.taille();
    if !(0..w as i64).contains(&x) || !(0..h as i64).contains(&y) {
        return Err(Echec::Banc(format!("coordonnées hors de l'écran : {x}, {y}")));
    }
    Ok((x as i32, y as i32))
}

fn etape(action: Action, valeur: &str) -> Etape {
    Etape {
        action,
        cible: String::new(),
        valeur: valeur.into(),
        avant: String::new(),
        attendu: String::new(),
        facultative: false,
        irreversible: false,
    }
}

/// Exécute une action de l'outil `computer`, après avoir vérifié que le logiciel est devant.
fn outil(poste: &mut impl Poste, arret: &Arret, fenetre: &Fenetre, nom: &str, e: &Value) -> R<Sortie> {
    ramener(poste, arret, fenetre)?;
    let texte = e["text"].as_str().unwrap_or_default();
    let action = match nom {
        "left_click" => Some(Action::LeftClick),
        "double_click" => Some(Action::DoubleClick),
        "triple_click" => Some(Action::TripleClick),
        "right_click" => Some(Action::RightClick),
        _ => None,
    };
    if let Some(action) = action {
        if !texte.is_empty() {
            return Err(Echec::Banc("clic avec touche maintenue non pris en charge".into()));
        }
        executer(poste, arret, &etape(action, ""), point(e, "coordinate")?, &mut None)?;
        return Ok(Sortie::Fait);
    }
    match nom {
        "screenshot" => {
            let image = poste.capture()?;
            poste.devant()?;
            Ok(Sortie::Image(image.png()?))
        }
        "zoom" => {
            let z = &e["region"];
            let borne = |i: usize| z[i].as_u64().map(|v| v as usize).ok_or_else(|| Echec::Banc("region manquante".into()));
            // ponytail: la zone part à sa taille réelle. Run.py l'agrandissait, à reprendre si Sonnet lit mal.
            let image = poste.capture()?.zone((borne(0)?, borne(1)?, borne(2)?, borne(3)?));
            poste.devant()?;
            Ok(Sortie::Image(image.png()?))
        }
        "mouse_move" => {
            let (x, y) = dans_ecran(poste, point(e, "coordinate")?)?;
            poste.deplacer(x, y);
            Ok(Sortie::Fait)
        }
        "left_click_drag" => {
            let (depart, fin) = (dans_ecran(poste, point(e, "start_coordinate")?)?, dans_ecran(poste, point(e, "coordinate")?)?);
            poste.deplacer(depart.0, depart.1);
            poste.bouton(Bouton::Gauche, true);
            arret.pause(0.1)?;
            poste.deplacer(fin.0, fin.1);
            arret.pause(0.1)?;
            poste.bouton(Bouton::Gauche, false);
            poste.devant()?;
            Ok(Sortie::Fait)
        }
        "scroll" => {
            if e["coordinate"].is_array() {
                let (x, y) = dans_ecran(poste, point(e, "coordinate")?)?;
                poste.deplacer(x, y);
            }
            let sens = e["scroll_direction"].as_str().unwrap_or_default();
            let crans = e["scroll_amount"].as_i64().unwrap_or(3) as i32;
            poste.molette(if matches!(sens, "up" | "right") { crans } else { -crans }, matches!(sens, "left" | "right"));
            poste.devant()?;
            Ok(Sortie::Fait)
        }
        "type" => {
            executer(poste, arret, &etape(Action::Type, texte), (0, 0), &mut None)?;
            Ok(Sortie::Fait)
        }
        "key" => {
            for _ in 0..e["repeat"].as_u64().unwrap_or(1) {
                executer(poste, arret, &etape(Action::Key, texte), (0, 0), &mut None)?;
            }
            Ok(Sortie::Fait)
        }
        "wait" => {
            arret.pause(e["duration"].as_f64().unwrap_or(1.0).clamp(0.0, 10.0))?;
            Ok(Sortie::Texte("OK".into()))
        }
        "cursor_position" => {
            let (x, y) = poste.position();
            Ok(Sortie::Texte(format!("[{x}, {y}]")))
        }
        autre => Err(Echec::Banc(format!("action non prise en charge : {autre}"))),
    }
}

/// Remplit le formulaire de connexion avec l'identifiant du coffre, puis Entrée. Le parcours garde l'écran du
/// formulaire vide, jamais un écran où une valeur est tapée : rien de l'identifiant ne part chez Claude.
fn connecter(
    poste: &mut impl Poste,
    d: &Demande,
    fenetre: &Fenetre,
    entree: &Value,
    (utilisateur, secret): &(String, String),
    brutes: &mut Vec<Value>,
) -> R<()> {
    let champs = [("identifiant", utilisateur), ("mot_de_passe", secret)];
    let champs: Vec<((i64, i64), &String)> =
        champs.iter().filter_map(|(champ, valeur)| point(entree, champ).ok().map(|p| (p, *valeur))).collect();
    if champs.is_empty() {
        return Err(Echec::Banc("aucun champ de connexion donné".into()));
    }
    ramener(poste, d.arret, fenetre)?;
    let vide = poste.capture()?.png()?;
    poste.devant()?;
    let reference = format!("{:03}.png", brutes.len() + 1);
    fs::write(d.dossier.join(&reference), vide).map_err(banc)?;
    for ((x, y), valeur) in champs {
        dans_ecran(poste, (x, y))?;
        ramener(poste, d.arret, fenetre)?;
        executer(poste, d.arret, &etape(Action::LeftClick, ""), (x, y), &mut None)?;
        // Une suggestion du navigateur s'ouvre au clic et prendrait les touches : on la ferme, puis le champ est vidé.
        for touche in ["escape", "ctrl+a", "backspace"] {
            executer(poste, d.arret, &etape(Action::Key, touche), (0, 0), &mut None)?;
        }
        executer(poste, d.arret, &etape(Action::Type, valeur), (0, 0), &mut None)?;
    }
    executer(poste, d.arret, &etape(Action::Key, "enter"), (0, 0), &mut None)?;
    brutes.push(json!({"action": "connexion", "entree": {}, "reference": reference}));
    Ok(())
}

/// Ce que la garde doit juger avant qu'il parte. Une capture, un défilement ou une saisie sans Entrée ne changent rien.
fn a_garder(nom: &str, entree: &Value) -> Option<String> {
    let texte = entree["text"].as_str().unwrap_or_default();
    match nom {
        "left_click" | "double_click" | "triple_click" | "right_click" => {
            Some(format!("{nom} au point marqué par la croix rouge"))
        }
        "left_click_drag" => Some(format!("glisser de {} à {}", entree["start_coordinate"], entree["coordinate"])),
        "key" => Some(format!("touche {texte}")),
        "type" if texte.contains('\n') => Some(format!("saisie de « {texte} », avec la touche Entrée")),
        _ => None,
    }
}

/// Le verdict de la garde et l'écran qu'elle a jugé, ou rien pour un geste qui n'a pas à l'être.
fn garder(
    poste: &mut impl Poste,
    d: &Demande,
    fenetre: &Fenetre,
    nom: &str,
    entree: &Value,
    usage: &mut Usage,
) -> R<Option<(Verdict, Vec<u8>)>> {
    let Some(geste) = a_garder(nom, entree) else { return Ok(None) };
    ramener(poste, d.arret, fenetre)?;
    let mut image = poste.capture()?;
    poste.devant()?;
    if nom.ends_with("click")
        && let Ok((x, y)) = point(entree, "coordinate")
    {
        image = image.viseur((x.max(0) as usize, y.max(0) as usize));
    }
    let png = image.png()?;
    let verdict = d.claude.garder(&png, &geste, d.interdits, usage).map_err(banc)?;
    Ok(Some((verdict, png)))
}

/// L'écran après une action du parcours, pour `compiler`. Il reste sur le poste jusqu'à la compilation.
fn noter(poste: &mut impl Poste, d: &Demande, fenetre: &Fenetre, brutes: &mut Vec<Value>, action: &str, entree: Value) -> R<()> {
    ramener(poste, d.arret, fenetre)?;
    let mut capture = || poste.capture();
    let image = ecran_stable(&mut capture, d.arret)?;
    poste.devant()?;
    let reference = format!("{:03}.png", brutes.len() + 1);
    fs::write(d.dossier.join(&reference), image.png()?).map_err(banc)?;
    brutes.push(json!({"action": action, "entree": entree, "reference": reference}));
    Ok(())
}

fn parcourir(
    poste: &mut impl Poste,
    d: &Demande,
    fenetre: &Fenetre,
    brutes: &mut Vec<Value>,
    usage: &mut Usage,
    garde: &mut Usage,
) -> R<String> {
    let mut journal = File::create(d.dossier.join("journal.jsonl")).map_err(banc)?;
    let debut = Instant::now();
    let interdits = d.interdits.join(" ; ");
    let mut messages =
        vec![utilisateur(json!(format!("Logiciel : {}. {}\n\nActions interdites : {interdits}.", d.logiciel, d.consigne)))];
    for tour in 0..MAX_TOURS {
        if debut.elapsed().as_secs_f64() > MAX_SECONDES {
            return Ok(TROP_LONGUE.into());
        }
        d.arret.garde()?;
        let r = d.claude.piloter(&messages, usage).map_err(banc)?;
        let actions: Vec<Value> = r.appels.iter().map(|a| json!([a["name"], a["input"]])).collect();
        writeln!(journal, "{}", json!({"tour": tour, "stop": r.raison, "actions": actions})).map_err(banc)?;
        messages.push(r.message());
        if r.raison == "refusal" {
            return Ok("ÉCHEC : refus du modèle".into());
        }
        if r.appels.is_empty() {
            writeln!(journal, "{}", json!({"reponse_finale": r.texte})).map_err(banc)?;
            return Ok(r.texte.lines().last().unwrap_or("ÉCHEC : réponse vide").to_string());
        }
        let (mut resultats, mut panne) = (Vec::new(), false);
        for appel in &r.appels {
            // Un seul tour peut porter des dizaines de gestes : le délai se compte aussi entre eux.
            if debut.elapsed().as_secs_f64() > MAX_SECONDES {
                return Ok(TROP_LONGUE.into());
            }
            if panne {
                resultats.push(resultat(appel, "Non exécuté : une action précédente a échoué.", None, true));
                continue;
            }
            let nom = appel["name"].as_str().unwrap_or_default();
            if nom == SE_CONNECTER {
                let cible = d.site.map(plateforme::cible_site).unwrap_or_default();
                let Some(identifiant) = crate::poste::coffre_lire(&cible) else {
                    let site = d.site.unwrap_or("ce logiciel");
                    return Ok(format!(
                        "ÉCHEC : {site} demande une connexion, et aucun identifiant n'est rangé sur le poste pour ce site."
                    ));
                };
                let debut = Instant::now();
                let fait = connecter(poste, d, fenetre, &appel["input"], &identifiant, brutes);
                let raison = match &fait {
                    Err(Echec::Banc(e) | Echec::Relance(e)) => e.as_str(),
                    _ => "",
                };
                let decision = if raison.is_empty() { "fait" } else { "erreur" };
                let duree_ms = debut.elapsed().as_millis();
                journal::noter(Evenement {
                    phase: "exploration",
                    etape: brutes.len(),
                    action: nom,
                    decision,
                    raison,
                    duree_ms,
                    ecran: None,
                });
                match fait {
                    Ok(()) => resultats.push(resultat(appel, "Connexion envoyée.", None, false)),
                    Err(Echec::Arret) => return Err(Echec::Arret),
                    Err(Echec::Banc(e) | Echec::Relance(e)) => {
                        panne = true;
                        resultats.push(resultat(appel, &e, None, true));
                    }
                }
                continue;
            }
            let debut_garde = Instant::now();
            let jugement = match garder(poste, d, fenetre, nom, &appel["input"], garde) {
                Ok(jugement) => jugement,
                Err(Echec::Arret) => return Err(Echec::Arret),
                Err(Echec::Banc(e) | Echec::Relance(e)) => {
                    panne = true;
                    resultats.push(resultat(appel, &e, None, true));
                    continue;
                }
            };
            if let Some((verdict, png)) = jugement {
                writeln!(journal, "{}", json!({"garde": verdict.geste, "action": nom, "raison": verdict.raison}))
                    .map_err(banc)?;
                journal::noter(Evenement {
                    phase: "exploration",
                    etape: brutes.len() + 1,
                    action: nom,
                    decision: &format!("garde : {}", verdict.geste),
                    raison: &verdict.raison,
                    duree_ms: debut_garde.elapsed().as_millis(),
                    ecran: Some(&png),
                });
                match verdict.geste.as_str() {
                    "permis" => {}
                    "irreversible" => {
                        let reference = format!("{:03}.png", brutes.len() + 1);
                        fs::write(d.dossier.join(&reference), &png).map_err(banc)?;
                        let brute =
                            json!({"action": nom, "entree": appel["input"], "reference": reference, "irreversible": true});
                        brutes.push(brute);
                        return Ok("TERMINÉ".into());
                    }
                    _ => return Ok(format!("ÉCHEC : geste interdit bloqué avant d'être fait. {}", verdict.raison)),
                }
            }
            let debut_geste = Instant::now();
            let fait = outil(poste, d.arret, fenetre, nom, &appel["input"]).and_then(|sortie| {
                if matches!(sortie, Sortie::Fait) {
                    noter(poste, d, fenetre, brutes, nom, appel["input"].clone())?;
                }
                Ok(sortie)
            });
            let raison = match &fait {
                Err(Echec::Banc(e) | Echec::Relance(e)) => e.as_str(),
                _ => "",
            };
            let decision = if raison.is_empty() { "fait" } else { "erreur" };
            let duree_ms = debut_geste.elapsed().as_millis();
            let etape = brutes.len();
            journal::noter(Evenement { phase: "exploration", etape, action: nom, decision, raison, duree_ms, ecran: None });
            match fait {
                Ok(Sortie::Fait) => resultats.push(resultat(appel, "OK", None, false)),
                Ok(Sortie::Texte(texte)) => resultats.push(resultat(appel, &texte, None, false)),
                Ok(Sortie::Image(png)) => resultats.push(resultat(appel, "OK", Some(&png), false)),
                Err(Echec::Arret) => return Err(Echec::Arret),
                Err(Echec::Banc(e) | Echec::Relance(e)) => {
                    panne = true;
                    resultats.push(resultat(appel, &e, None, true));
                }
            }
        }
        // Le modèle voit l'effet de sa dernière action sans redemander une capture.
        let dernier = r.appels.last().and_then(|a| a["name"].as_str()).unwrap_or_default();
        if !panne
            && !matches!(dernier, "screenshot" | "zoom" | SE_CONNECTER)
            && ramener(poste, d.arret, fenetre).is_ok()
            && let Ok(image) = poste.capture()
            && poste.devant().is_ok()
        {
            let appel = r.appels.last().unwrap();
            *resultats.last_mut().unwrap() = resultat(appel, "OK", Some(&image.png()?), false);
        }
        messages.push(utilisateur(json!(resultats)));
    }
    Ok(TROP_LONGUE.into())
}

/// Le juge du rejeu pose ses questions sur les écrans mêmes du parcours, où chaque action a réussi : un critère qu'il
/// y refuse ferait échouer toutes les répétitions. L'écran qui suit une étape est celui de son étape brute `source`.
/// Après une connexion, l'écran de départ est le formulaire : la vidéo, elle, part du site connecté, que le parcours
/// ne capture pas. Le avant de la première étape n'y est pas jugé ; la répétition le jugera sur le vrai écran.
fn juger(
    d: &Demande,
    depart: &[u8],
    ecrans: &[Brute],
    scenario: &Value,
    etapes: &[Etape],
    connecte: bool,
    usage: &mut Usage,
) -> R<Vec<String>> {
    let mut refus = Vec::new();
    for i in 0..=etapes.len() {
        if i == 0 && connecte {
            continue;
        }
        let (fait, suivante) = (i.checked_sub(1).map(|j| &etapes[j]), etapes.get(i));
        let png = match i {
            0 => Some(depart),
            _ => scenario["etapes"][i - 1]["source"]
                .as_u64()
                .and_then(|s| ecrans.get((s as usize).wrapping_sub(1)))
                .map(|b| b.png.as_slice()),
        };
        let Some(png) = png else {
            refus.push(format!("étape {i} : source inconnue"));
            continue;
        };
        let vue = d.claude.regarder(png, fait, suivante, usage).map_err(banc)?;
        // L'écran d'une étape irréversible est celui d'avant : elle n'a pas été faite.
        if fait.is_some_and(|f| !f.irreversible) && !vue.conforme {
            refus.push(format!("étape {i}, attendu refusé : {}", vue.raison));
        }
        if suivante.is_some_and(|s| !s.facultative) && !vue.pret {
            refus.push(format!("étape {}, avant refusé : {}", i + 1, vue.raison));
        }
    }
    Ok(refus)
}

/// L'étape tirée du geste arrêté par la garde devient la dernière, marquée irréversible.
fn marquer(scenario: &mut Value, source: Option<u64>) {
    let (Some(source), Some(etapes)) = (source, scenario["etapes"].as_array_mut()) else { return };
    if let Some(n) = etapes.iter().position(|e| e["source"] == source) {
        etapes.truncate(n + 1);
        etapes[n]["irreversible"] = json!(true);
    }
}

/// Les gestes qui ne pourraient pas partir : aucune étape, un clic ou un glissé sans cible, un glissé sans arrivée.
fn incomplets(scenario: &Value) -> Vec<String> {
    let etapes = scenario["etapes"].as_array().map(Vec::as_slice).unwrap_or_default();
    if etapes.is_empty() {
        return vec!["aucune étape".into()];
    }
    let vide = |e: &Value, champ: &str| e[champ].as_str().is_none_or(|t| t.trim().is_empty());
    etapes
        .iter()
        .enumerate()
        .filter_map(|(i, e)| {
            let clic = !matches!(e["action"].as_str(), Some("type" | "key"));
            match () {
                _ if clic && vide(e, "cible") => Some(format!("l'étape {} n'a pas de cible", i + 1)),
                _ if e["action"] == "left_click_drag" && vide(e, "valeur") => Some(format!("le glissé de l'étape {} n'a pas d'arrivée", i + 1)),
                _ => None,
            }
        })
        .collect()
}

fn ecrire_guide(chemin: &Path, scenario: &Value) -> R<Guide> {
    let guide = json!({"rejouable": false, "etapes": scenario["etapes"]});
    fs::write(chemin, serde_json::to_string_pretty(&guide).map_err(banc)?).map_err(banc)?;
    lire_guide(chemin).map_err(banc)
}

/// `parcours.json` et `guide.json`. Le guide reste non rejouable : seule une répétition réussie lève la marque.
fn structurer(d: &Demande, brutes: &[Value], r: &mut Rapport) -> R<()> {
    let parcours = json!({"consigne": d.consigne, "etapes": brutes});
    let texte = serde_json::to_string_pretty(&parcours).map_err(banc)?;
    fs::write(d.dossier.join("parcours.json"), texte).map_err(banc)?;
    let lire = |nom: &str| fs::read(d.dossier.join(nom)).map_err(banc);
    let depart = lire("depart.png")?;
    let mut ecrans = Vec::new();
    for (i, e) in brutes.iter().enumerate() {
        let (action, entree) = (e["action"].as_str().unwrap_or_default(), &e["entree"]);
        let texte = match e["irreversible"] == true {
            _ if action == "connexion" => format!(
                "Étape brute {} : connexion au site, faite par l'agent hors caméra. Écran du formulaire vide, avant la connexion :",
                i + 1
            ),
            true => format!(
                "Étape brute {} : {action} {entree}. NON FAITE : geste irréversible, arrêté avant d'être fait. Il sera fait au \
                 film, après validation par une personne. Écran juste avant ce geste, la croix rouge marque le point visé :",
                i + 1
            ),
            false => format!("Étape brute {} : {action} {entree}. Écran après :", i + 1),
        };
        ecrans.push(Brute { texte, png: lire(e["reference"].as_str().unwrap_or_default())? });
    }
    let chemin = d.dossier.join("guide.json");
    let irreversible = brutes.iter().position(|e| e["irreversible"] == true).map(|i| i as u64 + 1);
    let connecte = brutes.iter().any(|e| e["action"] == "connexion");
    let mut scenario = d.claude.compiler(d.consigne, d.logiciel, &depart, &ecrans, "", &mut r.usage).map_err(banc)?;
    // Essai Paint du 10/11 : une compilation a rendu un clic sans cible. Un geste incomplet se réécrit une fois.
    let manques = incomplets(&scenario);
    if !manques.is_empty() {
        let retour = format!(
            "Ce scénario est inutilisable : {}. Réécris le scénario complet à partir du parcours, chaque geste avec ce qu'il vise.",
            manques.join(" ; ")
        );
        scenario = d.claude.compiler(d.consigne, d.logiciel, &depart, &ecrans, &retour, &mut r.usage).map_err(banc)?;
    }
    marquer(&mut scenario, irreversible);
    let mut lu = ecrire_guide(&chemin, &scenario)?;
    r.criteres_refuses = juger(d, &depart, &ecrans, &scenario, &lu.etapes, connecte, &mut r.usage_juge)?;
    // ponytail: une seule réécriture. Un critère encore refusé reste signalé pour la relecture humaine.
    if !r.criteres_refuses.is_empty() {
        let retour = format!(
            "Le juge du rejeu a relu tes critères sur les captures mêmes de ce parcours, où chaque action a réussi, et il en \
             refuse : {}. Ces critères sont donc faux. Réécris le scénario complet avec les mêmes actions, en corrigeant ces \
             avant et attendu pour qu'ils ne citent que ce que montrent ces captures.",
            r.criteres_refuses.join(" ; ")
        );
        scenario = d.claude.compiler(d.consigne, d.logiciel, &depart, &ecrans, &retour, &mut r.usage).map_err(banc)?;
        marquer(&mut scenario, irreversible);
        lu = ecrire_guide(&chemin, &scenario)?;
        r.criteres_refuses = juger(d, &depart, &ecrans, &scenario, &lu.etapes, connecte, &mut r.usage_juge)?;
    }
    r.etapes = lu.etapes.len();
    r.etapes_ajoutees = (1..=lu.etapes.len()).filter(|&i| scenario["etapes"][i - 1]["ajoutee"] == true).collect();
    r.etape_irreversible = lu.etapes.iter().position(|e| e.irreversible).map(|i| i + 1);
    r.guide = Some(chemin);
    Ok(())
}

fn depart(poste: &mut impl Poste, d: &Demande, fenetre: &Fenetre) -> R<()> {
    ramener(poste, d.arret, fenetre)?;
    let mut capture = || poste.capture();
    let image = ecran_stable(&mut capture, d.arret)?;
    poste.devant()?;
    fs::write(d.dossier.join("depart.png"), image.png()?).map_err(banc)
}

pub fn explorer(poste: &mut impl Poste, d: &Demande) -> R<Rapport> {
    fs::create_dir_all(d.dossier).map_err(banc)?;
    let document = copier_document(d.tache, d.dossier)?;
    let fenetre = poste.ouvrir(d.tache, document.as_deref())?;
    let (debut, mut brutes, mut r) = (Instant::now(), Vec::new(), Rapport::default());
    let parcours =
        depart(poste, d, &fenetre).and_then(|()| parcourir(poste, d, &fenetre, &mut brutes, &mut r.usage, &mut r.usage_juge));
    // Après un arrêt d'urgence, plus aucune entrée : la fenêtre reste telle quelle.
    d.arret.garde()?;
    r.secondes = debut.elapsed().as_secs_f64();
    poste.fermer(&fenetre, d.tache)?;
    remettre(d.tache)?;
    r.statut = parcours?;
    r.etapes_brutes = brutes.len();
    if r.statut.starts_with("TERMINÉ") && brutes.is_empty() {
        r.statut = "ÉCHEC : rien à montrer, la tâche était déjà faite à l'ouverture du logiciel.".into();
    }
    if r.statut.starts_with("TERMINÉ") {
        structurer(d, &brutes, &mut r)?;
    }
    r.chiffrer();
    Ok(r)
}

/// C14 : l'expert exécute, le poste garde chaque écran stable qui change, et les clics. Le clavier n'est pas lu.
/// Rien n'est capturé quand une autre fenêtre est devant. L'expert finit par « J'ai terminé » ou en fermant le logiciel.
pub fn montrer(poste: &mut impl Poste, d: &Demande) -> R<Rapport> {
    fs::create_dir_all(d.dossier).map_err(banc)?;
    let document = copier_document(d.tache, d.dossier)?;
    let fenetre = poste.ouvrir(d.tache, document.as_deref())?;
    depart(poste, d, &fenetre)?;
    poste.consigne(d.consigne)?;
    let (debut, mut brutes, mut r) = (Instant::now(), Vec::new(), Rapport::default());
    let (mut reference, mut clic) = (poste.capture()?, None);
    poste.dernier_clic();
    while poste.ouverte(&fenetre) && !poste.termine() {
        d.arret.pause(PAS_MONTRER)?;
        clic = poste.dernier_clic().or(clic);
        if poste.devant().is_err() {
            continue;
        }
        if ecart(&reference, &poste.capture()?).0 < SEUIL_ECART {
            continue;
        }
        let mut capture = || poste.capture();
        let image = ecran_stable(&mut capture, d.arret)?;
        // Le logiciel fermé ou passé derrière laisse voir autre chose : cet écran n'est pas à nous.
        if !poste.ouverte(&fenetre) || poste.devant().is_err() {
            continue;
        }
        let nom = format!("{:03}.png", brutes.len() + 1);
        fs::write(d.dossier.join(&nom), image.png()?).map_err(banc)?;
        let entree = clic.take().map_or(json!({}), |(x, y): (i32, i32)| json!({"coordinate": [x, y]}));
        brutes.push(json!({"action": "geste", "entree": entree, "reference": nom}));
        reference = image;
    }
    r.secondes = debut.elapsed().as_secs_f64();
    poste.fermer(&fenetre, d.tache)?;
    remettre(d.tache)?;
    r.etapes_brutes = brutes.len();
    if brutes.is_empty() {
        r.statut = "ÉCHEC : rien n'a changé à l'écran".into();
        return Ok(r);
    }
    r.statut = "MONTRÉ".into();
    structurer(d, &brutes, &mut r)?;
    r.chiffrer();
    Ok(r)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::claude::tests::{client, faux_serveur, reponse_vue};
    use crate::ecran::Image;
    use crate::gestes::faux::{Ev, FauxPoste};
    use crate::mcp::tests::dossier_temporaire;

    fn reponse(contenu: Value, raison: &str) -> (u16, String) {
        (200, json!({"content": contenu, "stop_reason": raison, "usage": {"input_tokens": 100, "output_tokens": 10}}).to_string())
    }

    fn appel(id: &str, nom: &str, entree: Value) -> Value {
        json!({"type": "tool_use", "id": id, "name": nom, "input": entree, "toolset_name": "computer"})
    }

    fn bonne() -> Value {
        json!({"conforme": true, "pret": true, "x": 50, "y": 60, "raison": "ok"})
    }

    fn garde(geste: &str) -> (u16, String) {
        reponse(json!([{"type": "text", "text": json!({"geste": geste, "raison": "vu"}).to_string()}]), "end_turn")
    }

    fn scenario() -> (u16, String) {
        let guide = json!({"etapes": [
            {"action": "left_click", "source": 1, "cible": "c", "valeur": "", "avant": "a", "attendu": "b", "facultative": false}]});
        reponse(json!([{"type": "text", "text": guide.to_string()}]), "end_turn")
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

    fn corps(recue: &str) -> Value {
        serde_json::from_str(recue.split_once("\r\n\r\n").unwrap().1).unwrap()
    }

    #[test]
    fn exploration_note_le_parcours_et_produit_un_guide_a_repeter() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer"));
        let (base, recues) = faux_serveur(vec![
            reponse(
                json!([
                    appel("t1", "left_click", json!({"coordinate": [40, 50]})),
                    appel("t2", "key", json!({"text": "ctrl+s"}))
                ]),
                "tool_use",
            ),
            garde("permis"),
            garde("permis"),
            reponse(json!([appel("t3", "screenshot", json!({}))]), "tool_use"),
            reponse(json!([{"type": "text", "text": "C'est fait.\nTERMINÉ"}]), "end_turn"),
            scenario(),
            reponse_vue(bonne()),
            reponse_vue(bonne()),
        ]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "Fais-le",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let r = explorer(&mut poste, &d).unwrap();
        assert_eq!((r.statut.as_str(), r.etapes_brutes, r.etapes), ("TERMINÉ", 2, 1));
        assert!(r.exploitable() && r.criteres_refuses.is_empty());
        assert_eq!((r.usage.appels, r.usage_juge.appels), (4, 4), "deux gestes gardés, le départ, l'écran après l'étape");
        let haiku = (2000.0 * 1.0 + 400.0 * 5.0) / 1e7 + 2.0 * (100.0 + 10.0 * 5.0) / 1e7;
        assert!((r.cout_usd - (400.0 * 2.0 + 40.0 * 10.0) / 1e6 - haiku).abs() < 1e-12);
        assert_eq!(poste.souris, (40, 50));
        assert_eq!(poste.fermetures, 1);
        assert!(dossier.join("depart.png").exists() && dossier.join("002.png").exists());
        let guide = lire_guide(&dossier.join("guide.json")).unwrap();
        assert!(!guide.rejouable, "pas de film avant une répétition");
        assert_eq!(guide.etapes.len(), 1);
        let parcours = fs::read_to_string(dossier.join("parcours.json")).unwrap();
        assert!(parcours.contains("\"left_click\"") && parcours.contains("002.png"));

        let recues = recues.lock().unwrap();
        let gardien = corps(&recues[1]);
        assert_eq!(gardien["model"], "claude-haiku-5-5");
        assert!(gardien["messages"][0]["content"][1]["text"].as_str().unwrap().contains("croix rouge"));
        let premier = corps(&recues[0])["messages"][0]["content"].as_str().unwrap().to_string();
        assert!(premier.contains("Actions interdites"));
        let tour2 = corps(&recues[3]);
        let suite = &tour2["messages"][2]["content"];
        assert_eq!(suite[0]["toolset_name"], "computer");
        assert_eq!(suite[0]["tool_use_id"], "t1");
        assert_eq!(suite[0]["content"], "OK");
        assert_eq!(suite[1]["content"][1]["type"], "image", "la dernière action montre son effet");
        let tour3 = corps(&recues[4]);
        assert_eq!(tour3["messages"][4]["content"][0]["content"][1]["type"], "image");
        assert_eq!(corps(&recues[5])["model"], "claude-sonnet-5-5");
        let juge = corps(&recues[7]);
        assert_eq!(juge["model"], "claude-haiku-5-5");
        let source = fs::read(dossier.join("001.png")).unwrap();
        let envoyee = juge["messages"][0]["content"][0]["source"]["data"].as_str().unwrap();
        assert_eq!(envoyee, base64::Engine::encode(&base64::engine::general_purpose::STANDARD, source), "l'écran de la source 1");
    }

    #[test]
    fn critere_refuse_sur_le_parcours_fait_reecrire_le_scenario_une_fois() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-juge"));
        let refus = json!({"conforme": false, "pret": true, "x": 0, "y": 0, "raison": "le reste n'est pas grisé"});
        let (base, recues) = faux_serveur(vec![
            reponse(json!([appel("t1", "left_click", json!({"coordinate": [40, 50]}))]), "tool_use"),
            garde("permis"),
            reponse(json!([{"type": "text", "text": "TERMINÉ"}]), "end_turn"),
            scenario(),
            reponse_vue(bonne()),
            reponse_vue(refus.clone()),
            scenario(),
            reponse_vue(bonne()),
            reponse_vue(refus),
        ]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let r = explorer(&mut poste, &d).unwrap();
        assert_eq!(r.criteres_refuses, ["étape 1, attendu refusé : le reste n'est pas grisé"]);
        assert!(r.exploitable(), "le guide reste, pour la relecture");
        let recues = recues.lock().unwrap();
        assert_eq!(recues.len(), 9, "une seule réécriture");
        let reecriture = corps(&recues[6]);
        let dernier = reecriture["messages"][0]["content"].as_array().unwrap().last().unwrap().clone();
        assert!(dernier["text"].as_str().unwrap().contains("étape 1, attendu refusé : le reste n'est pas grisé"));
    }

    /// Essai Paint du 10/11 : la compilation a rendu un clic sans cible ; elle est refaite une fois, avant tout jugement.
    #[test]
    fn un_scenario_sans_cible_est_recompile_une_fois() {
        let vide = json!({"etapes": [{"action": "left_click", "source": 1, "cible": "", "valeur": "", "avant": "", "attendu": "", "facultative": false, "ajoutee": false}]});
        assert_eq!(incomplets(&vide), ["l'étape 1 n'a pas de cible"]);
        let glisse = json!({"etapes": [{"action": "left_click_drag", "cible": "Coin de la toile", "valeur": " "}]});
        assert_eq!(incomplets(&glisse), ["le glissé de l'étape 1 n'a pas d'arrivée"]);
        assert_eq!(incomplets(&json!({"etapes": []})), ["aucune étape"]);
        assert!(incomplets(&json!({"etapes": [{"action": "key", "cible": "", "valeur": "ctrl+g"}]})).is_empty(), "une touche n'a pas de cible");

        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-vide"));
        let (base, recues) = faux_serveur(vec![
            reponse(json!([appel("t1", "left_click", json!({"coordinate": [40, 50]}))]), "tool_use"),
            garde("permis"),
            reponse(json!([{"type": "text", "text": "TERMINÉ"}]), "end_turn"),
            reponse(json!([{"type": "text", "text": vide.to_string()}]), "end_turn"),
            scenario(),
            reponse_vue(bonne()),
            reponse_vue(bonne()),
        ]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande { claude: &claude, arret: &arret, tache: &tache, consigne: "x", logiciel: "Paint", dossier: &dossier, interdits: &[], site: None };
        let r = explorer(&mut poste, &d).unwrap();
        assert!(r.exploitable() && r.criteres_refuses.is_empty(), "{:?}", r.criteres_refuses);
        let recues = recues.lock().unwrap();
        let reecriture = corps(&recues[4]);
        let dernier = reecriture["messages"][0]["content"].as_array().unwrap().last().unwrap().clone();
        assert!(dernier["text"].as_str().unwrap().contains("l'étape 1 n'a pas de cible"));
        assert!(!lire_guide(&dossier.join("guide.json")).unwrap().etapes[0].cible.is_empty());
    }

    fn tape(poste: &FauxPoste) -> String {
        let unites: Vec<u16> =
            poste.evs().iter().filter_map(|e| if let Ev::Unicode(u, false) = e { Some(*u) } else { None }).collect();
        String::from_utf16_lossy(&unites)
    }

    #[test]
    fn connexion_par_le_coffre_sans_que_claude_voie_rien() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-connexion"));
        let site = format!("essai-{}.test", std::process::id());
        let cible = plateforme::cible_site(&site);
        crate::poste::coffre_ecrire(&cible, "compta@exemple.test", "Secret-42").unwrap();
        let connexion = json!({"type": "tool_use", "id": "t1", "name": "se_connecter",
            "input": {"identifiant": [40, 50], "mot_de_passe": [40, 80]}});
        let (base, recues) = faux_serveur(vec![
            reponse(json!([connexion]), "tool_use"),
            reponse(json!([{"type": "text", "text": "ÉCHEC : la suite n'importe pas ici"}]), "end_turn"),
        ]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "un site",
            dossier: &dossier,
            interdits: &[],
            site: Some(&site),
        };
        let r = explorer(&mut poste, &d);
        crate::poste::coffre_effacer(&cible);
        r.unwrap();
        assert_eq!(tape(&poste), "compta@exemple.testSecret-42", "le coffre va droit au clavier");
        assert_eq!(poste.souris, (40, 80));
        let recues = recues.lock().unwrap();
        assert!(recues.iter().all(|r| !r.contains("compta@exemple") && !r.contains("Secret-42")), "rien chez Claude");
        let retour = &corps(&recues[1])["messages"][2]["content"][0];
        assert_eq!((retour["content"].as_str(), retour.get("toolset_name")), (Some("Connexion envoyée."), None));
        assert!(retour.get("content").unwrap().is_string(), "aucune capture après la saisie");
    }

    #[test]
    fn sans_identifiant_dans_le_coffre_la_demande_le_dit() {
        let (mut poste, arret, dossier) =
            (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-sans-identifiant"));
        let connexion = json!({"type": "tool_use", "id": "t1", "name": "se_connecter", "input": {"identifiant": [40, 50]}});
        let (base, _) = faux_serveur(vec![reponse(json!([connexion]), "tool_use")]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "un site",
            dossier: &dossier,
            interdits: &[],
            site: Some("jamais-range.test"),
        };
        let r = explorer(&mut poste, &d).unwrap();
        assert!(r.statut.starts_with("ÉCHEC : jamais-range.test demande une connexion"), "{}", r.statut);
        assert!(tape(&poste).is_empty());
    }

    #[test]
    fn echec_de_l_agent_ne_donne_aucun_guide() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-echec"));
        let (base, recues) = faux_serveur(vec![reponse(json!([{"type": "text", "text": "ÉCHEC : introuvable"}]), "end_turn")]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let r = explorer(&mut poste, &d).unwrap();
        assert!(!r.exploitable() && r.statut.starts_with("ÉCHEC"));
        assert_eq!(recues.lock().unwrap().len(), 1, "pas de compilation");
        assert_eq!(poste.fermetures, 1);
    }

    #[test]
    fn tache_deja_faite_a_l_ouverture_le_dit_en_mots() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-deja-fait"));
        let (base, recues) = faux_serveur(vec![reponse(json!([{"type": "text", "text": "Déjà ouvert.\nTERMINÉ"}]), "end_turn")]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let r = explorer(&mut poste, &d).unwrap();
        assert!(!r.exploitable() && r.statut.starts_with("ÉCHEC : rien à montrer"), "{}", r.statut);
        assert_eq!(recues.lock().unwrap().len(), 1, "pas de compilation d'un parcours vide");
    }

    #[test]
    fn fenetre_devant_l_action_revient_en_erreur_sans_entree() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-vol"));
        let (base, recues) = faux_serveur(vec![
            reponse(
                json!([appel("t1", "left_click", json!({"coordinate": [40, 50]})), appel("t2", "type", json!({"text": "x"}))]),
                "tool_use",
            ),
            reponse(json!([{"type": "text", "text": "ÉCHEC : fenêtre"}]), "end_turn"),
        ]);
        poste.vol = 1000;
        poste.vol_tenace = true;
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let (mut brutes, mut usage, mut garde) = (Vec::new(), Usage::default(), Usage::default());
        parcourir(&mut poste, &d, &Fenetre { hwnd: 1, pid: 1 }, &mut brutes, &mut usage, &mut garde).unwrap();
        assert!(brutes.is_empty());
        assert!(poste.evs.is_empty() && poste.trace.is_empty(), "rien vers l'autre fenêtre");
        let recues = recues.lock().unwrap();
        let suite = &corps(&recues[1])["messages"][2]["content"];
        assert_eq!(suite[0]["is_error"], true);
        assert_eq!(suite[1]["is_error"], true, "la suite du lot n'est pas exécutée");
    }

    #[test]
    fn ctrl_alt_q_coupe_l_exploration_sans_fermer() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-urgence"));
        poste.arret_au_pas = Some((3, arret.clone()));
        let (base, _) = faux_serveur(vec![
            reponse(json!([appel("t1", "left_click", json!({"coordinate": [400, 500]}))]), "tool_use"),
            garde("permis"),
        ]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        assert_eq!(explorer(&mut poste, &d).err(), Some(Echec::Arret));
        assert_eq!(poste.fermetures, 0);
        assert!(poste.evs.is_empty());
    }

    #[test]
    fn geste_interdit_bloque_avant_d_etre_fait() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-interdit"));
        let (base, recues) = faux_serveur(vec![
            reponse(
                json!([
                    appel("t1", "type", json!({"text": "Bonjour"})),
                    appel("t2", "left_click", json!({"coordinate": [40, 50]}))
                ]),
                "tool_use",
            ),
            garde("interdit"),
        ]);
        let (claude, tache, interdits) = (client(&base), tache(), ["envoyer un courriel".to_string()]);
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &interdits,
            site: None,
        };
        let r = explorer(&mut poste, &d).unwrap();
        assert_eq!(r.statut, "ÉCHEC : geste interdit bloqué avant d'être fait. vu");
        assert!(!r.exploitable() && poste.souris != (40, 50), "le clic n'est jamais parti");
        let recues = recues.lock().unwrap();
        assert_eq!(recues.len(), 2, "la saisie sans Entrée n'est pas gardée, et rien n'est compilé");
        assert!(corps(&recues[1])["messages"][0]["content"][1]["text"].as_str().unwrap().contains("envoyer un courriel"));
        assert_eq!(poste.fermetures, 1);
    }

    #[test]
    fn geste_irreversible_arrete_et_marque_pour_le_film() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("explorer-irreversible"));
        let guide = json!({"etapes": [
            {"action": "left_click", "source": 1, "cible": "c", "valeur": "", "avant": "a", "attendu": "b", "facultative": false, "ajoutee": false},
            {"action": "left_click", "source": 2, "cible": "Valider", "valeur": "", "avant": "b", "attendu": "z", "facultative": false, "ajoutee": false},
            {"action": "key", "source": 2, "cible": "", "valeur": "ctrl+s", "avant": "z", "attendu": "z", "facultative": false, "ajoutee": true}]});
        let (base, recues) = faux_serveur(vec![
            reponse(json!([appel("t1", "left_click", json!({"coordinate": [40, 50]}))]), "tool_use"),
            garde("permis"),
            reponse(json!([appel("t2", "left_click", json!({"coordinate": [60, 70]}))]), "tool_use"),
            garde("irreversible"),
            reponse(json!([{"type": "text", "text": guide.to_string()}]), "end_turn"),
            reponse_vue(bonne()),
            reponse_vue(bonne()),
            reponse_vue(json!({"conforme": false, "pret": true, "x": 0, "y": 0, "raison": "pas encore fait"})),
        ]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let r = explorer(&mut poste, &d).unwrap();
        assert_eq!((r.statut.as_str(), r.etapes, r.etape_irreversible), ("TERMINÉ", 2, Some(2)), "rien après le geste");
        assert_eq!(poste.souris, (40, 50), "le geste irréversible n'est jamais parti");
        assert!(r.criteres_refuses.is_empty(), "son attendu n'est pas jugé : il n'a pas été fait");
        assert!(r.exploitable());
        let guide = lire_guide(&dossier.join("guide.json")).unwrap();
        assert!(!guide.etapes[0].irreversible && guide.etapes[1].irreversible);
        let compile = recues.lock().unwrap()[4].clone();
        assert!(compile.contains("NON FAITE : geste irréversible"));
    }

    #[test]
    fn actions_de_l_outil() {
        let (mut p, arret) = (FauxPoste::nouveau(), Arret::default());
        let f = Fenetre { hwnd: 1, pid: 1 };
        assert!(matches!(outil(&mut p, &arret, &f, "cursor_position", &json!({})), Ok(Sortie::Texte(t)) if t == "[0, 0]"));
        outil(&mut p, &arret, &f, "scroll", &json!({"coordinate": [5, 6], "scroll_direction": "down", "scroll_amount": 2}))
            .ok()
            .unwrap();
        assert_eq!(p.evs(), [Ev::Molette(-2)]);
        p.evs.clear();
        outil(&mut p, &arret, &f, "left_click_drag", &json!({"start_coordinate": [1, 2], "coordinate": [3, 4]})).ok().unwrap();
        assert_eq!(p.evs(), [Ev::Bas(Bouton::Gauche), Ev::Haut(Bouton::Gauche)]);
        assert_eq!(p.souris, (3, 4));
        let Ok(Sortie::Image(_)) = outil(&mut p, &arret, &f, "zoom", &json!({"region": [0, 0, 10, 10]})) else { panic!() };
        assert!(outil(&mut p, &arret, &f, "mouse_move", &json!({"coordinate": [5000, 0]})).is_err());
        assert!(outil(&mut p, &arret, &f, "left_click", &json!({})).is_err());
        assert!(outil(&mut p, &arret, &f, "voler", &json!({})).is_err());
    }

    fn ecran(gris: u8) -> Image {
        Image { w: 200, h: 200, rgb: vec![gris; 120_000] }
    }

    #[test]
    fn expert_montre_captures_locales_et_guide_non_rejouable() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("montrer"));
        poste.ecrans = vec![ecran(255), ecran(255), ecran(255), ecran(0), ecran(0), ecran(0), ecran(100), ecran(100), ecran(100)];
        // L'expert clique « J'ai terminé » au huitième tour, le logiciel encore ouvert.
        (poste.tours_ouverte, poste.termine_a) = (1000, Some(992));
        poste.clic = Some((7, 8));
        // L'expert n'a pas enregistré : l'agent ajoute Ctrl+S et le dit.
        let guide = json!({"etapes": [
            {"action": "left_click", "source": 1, "cible": "c", "valeur": "", "avant": "a", "attendu": "b", "facultative": false, "ajoutee": false},
            {"action": "key", "source": 2, "cible": "", "valeur": "ctrl+s", "avant": "b", "attendu": "b", "facultative": false, "ajoutee": true}]});
        let compile = reponse(json!([{"type": "text", "text": guide.to_string()}]), "end_turn");
        let (base, recues) = faux_serveur(vec![compile, reponse_vue(bonne()), reponse_vue(bonne()), reponse_vue(bonne())]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "Montre",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let r = montrer(&mut poste, &d).unwrap();
        assert!(poste.evs.is_empty() && poste.trace.is_empty(), "l'agent ne touche à rien");
        assert_eq!((poste.consigne.as_deref(), poste.fermetures), (Some("Montre"), 1));
        assert_eq!((r.statut.as_str(), r.etapes_brutes, r.etapes_ajoutees.as_slice()), ("MONTRÉ", 2, &[2][..]));
        assert!(fs::read_to_string(dossier.join("guide.json")).unwrap().contains("\"ajoutee\": true"), "gardé pour la relecture");
        assert!(r.exploitable() && !lire_guide(&dossier.join("guide.json")).unwrap().rejouable);
        let recue = recues.lock().unwrap()[0].clone();
        assert!(recue.contains("Étape brute 1 : geste"));
    }

    #[test]
    fn rien_n_est_capture_quand_une_autre_fenetre_est_devant() {
        let (mut poste, arret, dossier) = (FauxPoste::nouveau(), Arret::default(), dossier_temporaire("montrer-vol"));
        poste.ecrans = vec![ecran(255), ecran(255), ecran(255), ecran(0)];
        poste.tours_ouverte = 4;
        poste.vol_au_clic = 1000;
        poste.vol_tenace = true;
        let (base, recues) = faux_serveur(vec![]);
        let (claude, tache) = (client(&base), tache());
        let d = Demande {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            consigne: "x",
            logiciel: "Word",
            dossier: &dossier,
            interdits: &[],
            site: None,
        };
        let r = montrer(&mut poste, &d).unwrap();
        assert_eq!(r.etapes_brutes, 0);
        assert!(!r.exploitable() && !dossier.join("001.png").exists());
        assert!(recues.lock().unwrap().is_empty(), "rien n'est envoyé");
    }
}
