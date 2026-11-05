//! Le rejeu guidé du lot 0 (`guider`, `deroule`, `coupes`, `regions`, `monter` de `spike/etape-0/lot0.py`).
use std::cell::RefCell;
use std::fs::{self, File};
use std::io::Write;
use std::path::{Path, PathBuf};
use std::time::Instant;

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::claude::{Claude, MODELE, Usage, Vue};
use crate::ecran::ecran_stable;
use crate::gestes::{Arret, Echec, Fenetre, Poste, R, banc, executer, horloge};
use crate::mcp::{Mcp, Prise};

const PAUSE_LECTURE: f64 = 0.5; // le spectateur doit voir chaque action
#[cfg(not(test))]
const DELAI_DEPART: f64 = 15.0;
#[cfg(not(test))]
const ATTENTE_EFFET: f64 = 10.0; // une page web peut charger plusieurs secondes après un clic
#[cfg(test)]
const DELAI_DEPART: f64 = 0.0;
#[cfg(test)]
const ATTENTE_EFFET: f64 = 0.0;
const AVANT_GESTE: f64 = 0.3;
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
}

#[derive(Deserialize)]
struct Guide {
    etapes: Vec<Etape>,
}

pub fn lire_guide(chemin: &Path) -> Result<Vec<Etape>, String> {
    let texte = fs::read_to_string(chemin).map_err(|e| format!("{}: {e}", chemin.display()))?;
    let guide: Guide = serde_json::from_str(&texte).map_err(|e| format!("{}: {e}", chemin.display()))?;
    if guide.etapes.is_empty() {
        return Err(format!("{}: aucune étape", chemin.display()));
    }
    Ok(guide.etapes)
}

/// Ce qui, au lot 0, venait de la table `TACHES`.
pub struct Tache {
    pub nom: String,
    pub ouvrir: Vec<String>,
    pub titre: String,
    pub document: Option<PathBuf>,
    pub attente: f64,
    pub processus: Option<String>,
}

#[derive(Debug, PartialEq, Serialize)]
pub struct ArretEtape {
    pub etape: usize,
    pub avant: bool,
    pub raison: String,
}

/// Exécute le scénario. S'arrête si l'étape faite n'a pas abouti ou si la suivante ne peut pas partir.
pub fn deroule(
    etapes: &[Etape],
    mut voir: impl FnMut(Option<&Etape>, Option<&Etape>) -> R<Vue>,
    mut agir: impl FnMut(&Etape, &Vue) -> R<()>,
) -> R<Option<ArretEtape>> {
    let mut vue = voir(None, Some(&etapes[0]))?;
    for (i, etape) in etapes.iter().enumerate() {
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

/// Raccourcit les attentes du regard. Le premier clic cale notre horloge sur celle de la vidéo ;
/// sans clic, `startedAt` d'OpenScreen sert de repère.
fn monter(mcp: &Mcp, prise: &Prise, plages: &[(f64, f64)], premier_clic: Option<f64>) -> Result<f64, String> {
    let decalage = match (premier_clic_video(&prise.video_path), premier_clic) {
        (Some(video), Some(nous)) => video - nous,
        _ => -prise.recording_started_at / 1000.0,
    };
    let attentes = coupes(plages, decalage, prise.duration_sec);
    let (trims, vitesses) = regions(&attentes, prise.duration_sec);
    if !trims.is_empty() {
        mcp.couper(&prise.project_id, &trims)?;
    }
    for vitesse in vitesses {
        mcp.accelerer(&prise.project_id, vitesse)?;
    }
    Ok(attentes.iter().map(|(a, b)| b - a).sum())
}

#[derive(Serialize)]
pub struct Export {
    pub reussi: bool,
    pub secondes: f64,
    pub fichier: PathBuf,
    pub octets: u64,
    pub attentes_raccourcies_s: f64,
    pub erreur: Option<String>,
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
    pub controle_fichier: Option<bool>, // reste nul : le contrôle hors du regard arrive à l'étape 4
    pub modele: &'static str,
    pub usage: Usage,
    pub cout_usd: f64,
    pub export: Option<Export>,
}

fn copier_document(tache: &Tache, dossier: &Path) -> R<Option<PathBuf>> {
    let Some(modele) = &tache.document else { return Ok(None) };
    // Un nom par essai : Office refuse deux fichiers de même nom et réutilise ses fichiers de récupération.
    let (souche, extension) = (modele.file_stem().unwrap_or_default(), modele.extension().unwrap_or_default());
    let nom = format!("{}-{}.{}", souche.display(), dossier.file_name().unwrap_or_default().display(), extension.display());
    let copie = std::path::absolute(dossier.join(nom)).map_err(banc)?;
    fs::copy(modele, &copie).map_err(|e| Echec::Banc(format!("{}: {e}", modele.display())))?;
    Ok(Some(copie))
}

/// Un rejeu à faire. `openscreen` absent : pas de prise.
pub struct Essai<'a> {
    pub claude: &'a Claude,
    pub arret: &'a Arret,
    pub tache: &'a Tache,
    pub etapes: &'a [Etape],
    pub dossier: &'a Path,
    pub openscreen: Option<&'a [String]>,
    pub numero: usize,
}

#[derive(Default)]
struct Mesures {
    usage: Usage,
    regard: f64,
    secondes: f64,
    plages: Vec<(f64, f64)>,
    premier_clic: Option<f64>,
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
        mcp.demarrer_prise(&titre).map_err(banc)?;
    }
    let debut = Instant::now();
    let mut journal = File::create(e.dossier.join("journal.jsonl")).map_err(banc)?;
    let mut regards = 0;
    let Mesures { usage, regard, secondes, plages, premier_clic } = mesures;

    let voir = |fait: Option<&Etape>, suivante: Option<&Etape>| -> R<Vue> {
        let delai = if fait.is_none() { DELAI_DEPART } else { ATTENTE_EFFET };
        let fin = horloge() + delai;
        loop {
            // Le logiciel peut mettre du temps à réagir : on le laisse faire avant de conclure.
            let mut capture = || poste.borrow_mut().capture();
            let png = ecran_stable(&mut capture, arret)?.png()?;
            regards += 1;
            fs::write(e.dossier.join(format!("regard-{regards:03}.png")), &png).map_err(banc)?; // Reste sur le poste.
            let debut_regard = Instant::now();
            let vue = claude.regarder(&png, fait, suivante, usage).map_err(banc)?;
            *regard += debut_regard.elapsed().as_secs_f64();
            let mut ligne = json!({"fait": fait.map(|e| &e.attendu), "suivante": suivante.map(|e| &e.cible)});
            ligne.as_object_mut().unwrap().extend(json!(vue).as_object().unwrap().clone());
            writeln!(journal, "{ligne}").map_err(banc)?;
            if (vue.conforme && vue.pret) || horloge() > fin {
                return Ok(vue);
            }
            arret.pause(1.0)?;
        }
    };
    let agir = |etape: &Etape, vue: &Vue| -> R<()> {
        let debut_geste = horloge();
        executer(*poste.borrow_mut(), arret, etape, (vue.x, vue.y), premier_clic)?;
        plages.push((debut_geste, horloge()));
        arret.pause(PAUSE_LECTURE)
    };
    let arret_etape = deroule(e.etapes, voir, agir);
    *secondes = debut.elapsed().as_secs_f64();
    let arret_etape = arret_etape?;
    let fin = poste.borrow_mut().capture()?.png()?;
    fs::write(e.dossier.join("fin.png"), fin).map_err(banc)?;
    Ok(arret_etape)
}

fn exporter(mcp: &Mcp, prise: &Prise, mesures: &Mesures, sortie: &Path) -> Export {
    let debut = Instant::now();
    let mut coupe = 0.0;
    let resultat = monter(mcp, prise, &mesures.plages, mesures.premier_clic).and_then(|c| {
        coupe = c;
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
        controle_fichier: None,
        modele: MODELE,
        usage: Usage::default(),
        cout_usd: 0.0,
        export: None,
    };
    let fin = essayer(poste, e, &mut mesures, &mut bilan);
    e.arret.retirer();
    match fin {
        Ok(()) => {}
        Err(Echec::Arret) => bilan.arret_urgence = true,
        Err(Echec::Banc(panne)) => bilan.panne = Some(panne),
    }
    bilan.reussi = !bilan.arret_urgence && bilan.panne.is_none() && bilan.arret.is_none();
    bilan.secondes = mesures.secondes;
    bilan.secondes_regard = mesures.regard;
    bilan.cout_usd = mesures.usage.cout_usd();
    bilan.usage = mesures.usage;
    bilan
}

fn essayer(poste: &mut impl Poste, e: &Essai, mesures: &mut Mesures, bilan: &mut Bilan) -> R<()> {
    // OpenScreen d'abord : s'il ne démarre pas, rien n'a été ouvert ni touché.
    let mcp = e.openscreen.map(Mcp::lancer).transpose().map_err(banc)?;
    if let Some(mcp) = &mcp {
        let groupe = mcp.groupe();
        e.arret.a_l_arret(Box::new(move || groupe.tuer()));
    }
    let document = copier_document(e.tache, e.dossier)?;
    let fenetre = poste.ouvrir(e.tache, document.as_deref())?;
    let tour = tourner(poste, e, &fenetre, mcp.as_ref(), mesures);
    // Après un arrêt d'urgence, plus aucune entrée : la fenêtre reste telle quelle.
    e.arret.garde()?;
    // Après une panne, la prise éventuelle se referme sans s'exporter.
    let prise = mcp.as_ref().map(Mcp::arreter_prise);
    poste.fermer(&fenetre, e.tache)?;
    bilan.arret = tour?;
    let prise = prise.transpose().map_err(banc)?;
    // Arrêt sur un écran non conforme : aucune vidéo.
    if let (Some(mcp), Some(prise), None) = (&mcp, &prise, &bilan.arret) {
        let sortie = std::path::absolute(e.dossier.join(format!("{}.mp4", e.tache.nom))).map_err(banc)?;
        bilan.export = Some(exporter(mcp, prise, mesures, &sortie));
    }
    Ok(())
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
        Etape { action, cible: "cible".into(), valeur: "v".into(), avant: "avant".into(), attendu: "attendu".into() }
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
            let etapes = lire_guide(&racine.join(nom).join("guide.json")).unwrap();
            assert!(etapes.len() >= 3, "{nom}");
            assert!(etapes.iter().all(|e| !e.attendu.is_empty()));
        }
        let word = lire_guide(&racine.join("word/guide.json")).unwrap();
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
            attente: 0.0,
            processus: None,
        }
    }

    fn scenario() -> Vec<Etape> {
        vec![etape(Action::LeftClick), etape(Action::Key)]
    }

    fn lancer(nom: &str, vues: Vec<Value>, poste: &mut FauxPoste, arret: &Arret) -> (Bilan, PathBuf, Vec<Value>) {
        let dossier = dossier_temporaire(nom);
        let journal = dossier.join("mcp");
        let commande = [faux_mcp(), journal.to_string_lossy().into_owned(), "ok".into()];
        let (base, _) = faux_serveur(vues.into_iter().map(reponse_vue).collect());
        let (claude, tache, etapes) = (client(&base), tache(), scenario());
        let e = Essai {
            claude: &claude,
            arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen: Some(&commande),
            numero: 1,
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
        let export = bilan.export.as_ref().unwrap();
        assert!(export.reussi && dossier.join("word.mp4").exists());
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
        };
        let bilan = guider(&mut poste, &e);
        assert!(bilan.reussi && bilan.export.is_none());
        assert_eq!(bilan.essai, 2);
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
