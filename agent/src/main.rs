//! Agent de bureau Agent-Formation : explore une consigne, répète le scénario, l'enregistre.
// Sans fenêtre de console : le paquet du Store le lance tel quel, à l'ouverture de session et aux liens
// agent-formation:// (main rattache la console du terminal qui le lance, pour les commandes à la main).
#![windows_subsystem = "windows"]
mod claude;
mod copilote;
mod ecran;
mod envoi;
mod explorer;
mod gestes;
mod habillage;
mod journal;
mod jpeg;
mod mcp;
mod navigateur;
mod pii;
mod plateforme;
mod poste;
mod rejeu;
mod retouche;

use std::fs;
use std::path::{Path, PathBuf};
use std::process::ExitCode;
use std::sync::atomic::{AtomicBool, Ordering};

use serde_json::{Value, json};

use claude::{Claude, MODELE, SONNET};
use explorer::{Demande, Rapport};
use gestes::{Arret, Echec, Poste, horloge};
use plateforme::{EvenementFlux, Liaison, backoff_reconnexion_secs};
use poste::{Reel, Surveillance};
use rejeu::{Bilan, Essai, Etape, Guide, Tache, lire_guide, marquer_rejouable, prendre};

/// L'application de capture, nommée par l'installateur du fork d'OpenScreen (`productName`).
/// Le nom actuel, puis celui des installations d'avant DemoBox.
const CAPTURES: [&str; 2] = ["DemoBox Capture.exe", "Agent-Formation Capture.exe"];

const USAGE: &str = "agent-formation explorer <dossier> --consigne <texte> [--logiciel <nom>] [--proposer] <logiciel à ouvrir>
    Sonnet exécute la consigne et écrit <dossier>/guide.json, puis le guide est répété, puis filmé avec --openscreen.
    --proposer s'arrête au guide, pour qu'une personne le valide.
agent-formation montrer <dossier> --consigne <texte> [--logiciel <nom>] <logiciel à ouvrir>
    Mode de secours : vous faites la tâche, le poste capture, l'agent écrit le guide. Il reste à le répéter.
agent-formation connecter <nom> <logiciel à ouvrir>
    Ouvre le navigateur de l'agent pour que vous vous connectiez au site, une fois. Fermez la fenêtre quand c'est fait.
agent-formation rejouer <guide.json> <logiciel à ouvrir>
    Sans --openscreen, c'est une répétition : réussie, elle rend le guide rejouable. Avec, c'est l'enregistrement.
agent-formation servir
    L'agent installé, lancé à l'ouverture de session : il trouve seul son dossier et l'application de capture.
agent-formation lien <agent-formation://…>
    Les liens de la plateforme : appairer ce poste, ranger l'identifiant d'un site. Chacun demande votre accord.
agent-formation identifiant <site>
    Ouvre la fenêtre de Windows où vous tapez l'identifiant de l'agent pour ce site. Il reste dans le coffre de Windows.
agent-formation appairer <adresse de la plateforme> <code>
    Le code vient de la page Postes. Le jeton du poste va dans le coffre de Windows.
agent-formation copilote --serveur <url> --cle <dbx_cop_...> [--profil apprenant]
    Profil MSIX Poste Apprenant (Copilote seul) : Alt+Espace, lecture processus/titre sans capture par défaut.
agent-formation servir <dossier de travail> --openscreen <exe> [--openscreen-arg <a>]...
    Prend les demandes de la plateforme : explore et propose le guide, puis filme celui qu'une personne a validé.
    Le logiciel vient de la demande, Claude passe par la plateforme : aucune clé sur le poste.

<logiciel à ouvrir> : --ouvrir <exe> [--arg <a>]... --titre <motif|motif>
    [--document <modèle>] [--attente <s>] [--processus <nom.exe>] [--sortie <dossier>]
Autres : [--openscreen <exe> [--openscreen-arg <a>]...] [--fois <n>] [--prises <n>]
    [--remise <exe> [--remise-arg <a>]...]  lancée après chaque prise, pour ce qu'une copie neuve du document ne remet pas

Ce programme bouge la souris et tape au clavier. Ctrl+Alt+Q arrête tout, définitivement.
Une prise qui échoue se relance depuis le départ, --prises fois au plus (3 par défaut). Seule une prise réussie donne une vidéo.
Comme au lot 0, seul le premier essai d'une série est filmé.";

/// Entre deux questions à la plateforme quand rien n'attend.
const ATTENTE_DEMANDES: f64 = 5.0;
/// Une demande reportée sur ce poste attend ce temps avant qu'il la reprenne (décidé le 10/11).
const REPORT: std::time::Duration = std::time::Duration::from_secs(600);
/// Les tours d'écoute entre deux reprises des vidéos en attente.
const TOURS_ENVOI: u64 = 12;
/// Tous les combien la plateforme reçoit les gestes faits pendant une exécution.
const ENVOI_JOURNAL_MS: u64 = 3000;

#[derive(Debug, PartialEq)]
struct Options {
    commande: String,
    guide: PathBuf,
    consigne: String,
    logiciel: String,
    proposer: bool,
    ouvrir: Vec<String>,
    titre: String,
    document: Option<PathBuf>,
    nom_document: Option<String>,
    attente: f64,
    processus: Option<String>,
    fois: usize,
    prises: usize,
    sortie: PathBuf,
    openscreen: Vec<String>,
    remise: Vec<String>,
    /// Celles de l'entreprise pour une demande de la plateforme, sinon celles du brief.
    interdits: Vec<String>,
    /// Le fichier d'exemple de la demande, que l'agent choisit quand une page demande un fichier (décision du 11/11).
    fichier: Option<PathBuf>,
    /// Lot 14, PR 14.4 : Floutage/caviardage local PII activé par l'espace de travail Enterprise.
    auto_pii_blur: bool,
}

fn lire_options(args: &[String]) -> Result<Options, String> {
    let [commande, chemin, reste @ ..] = args else { return Err("arguments manquants".into()) };
    if !["rejouer", "explorer", "montrer", "connecter", "servir"].contains(&commande.as_str()) {
        return Err(format!("commande inconnue : {commande}"));
    }
    let rejeu = commande == "rejouer";
    let mut o = Options {
        commande: commande.clone(),
        guide: if rejeu { chemin.into() } else { Path::new(chemin).join("guide.json") },
        consigne: String::new(),
        logiciel: String::new(),
        proposer: false,
        ouvrir: vec![],
        titre: String::new(),
        document: None,
        nom_document: None,
        attente: 2.5,
        processus: None,
        fois: 1,
        prises: 3,
        sortie: "resultats".into(),
        openscreen: vec![],
        remise: vec![],
        interdits: claude::INTERDITS.map(String::from).to_vec(),
        fichier: None,
        auto_pii_blur: false,
    };
    let (mut arguments, mut arguments_openscreen, mut arguments_remise) = (vec![], vec![], vec![]);
    let mut suite = reste.iter();
    while let Some(nom) = suite.next() {
        if nom == "--proposer" {
            o.proposer = true;
            continue;
        }
        let valeur = suite.next().ok_or_else(|| format!("valeur manquante pour {nom}"))?;
        match nom.as_str() {
            "--ouvrir" => o.ouvrir = vec![valeur.clone()],
            "--arg" => arguments.push(valeur.clone()),
            "--titre" => o.titre = valeur.clone(),
            "--document" => o.document = Some(valeur.into()),
            "--attente" => o.attente = valeur.parse().map_err(|_| "--attente : nombre attendu")?,
            "--processus" => o.processus = Some(valeur.clone()),
            "--fois" => o.fois = valeur.parse().map_err(|_| "--fois : entier attendu")?,
            "--prises" => o.prises = valeur.parse().map_err(|_| "--prises : entier attendu")?,
            "--sortie" => o.sortie = valeur.into(),
            "--openscreen" => o.openscreen = vec![valeur.clone()],
            "--openscreen-arg" => arguments_openscreen.push(valeur.clone()),
            "--remise" => o.remise = vec![valeur.clone()],
            "--remise-arg" => arguments_remise.push(valeur.clone()),
            "--consigne" => o.consigne = valeur.clone(),
            "--logiciel" => o.logiciel = valeur.clone(),
            _ => return Err(format!("option inconnue : {nom}")),
        }
    }
    let servir = commande == "servir";
    if servir && o.openscreen.is_empty() {
        return Err("--openscreen est obligatoire : chaque enregistrement est filmé".into());
    }
    if !servir && (o.ouvrir.is_empty() || o.titre.is_empty()) {
        return Err("--ouvrir et --titre sont obligatoires".into());
    }
    if !rejeu && !servir && commande != "connecter" && o.consigne.is_empty() {
        return Err("--consigne est obligatoire".into());
    }
    if o.logiciel.is_empty() {
        o.logiciel = nom_tache(&o.guide);
    }
    o.ouvrir.extend(arguments);
    o.openscreen.extend(arguments_openscreen);
    o.remise.extend(arguments_remise);
    Ok(o)
}

fn nom_tache(guide: &Path) -> String {
    let dossier = guide.parent().and_then(Path::file_name);
    dossier.map_or("tache".into(), |n| n.to_string_lossy().into_owned())
}

/// Chrome et Edge s'ouvrent dans un profil à l'agent, créé à la première ouverture : ni les favoris, ni les onglets,
/// ni les extensions de l'utilisateur ne passent dans les vidéos ou chez Claude. Une connexion par site suffit.
fn profil_agent(mut ouvrir: Vec<String>, racine: &Path) -> Vec<String> {
    let exe = Path::new(&ouvrir[0]).file_stem().unwrap_or_default().to_string_lossy().to_lowercase();
    let deja = ouvrir.iter().any(|a| a.starts_with("--user-data-dir"));
    if matches!(exe.as_str(), "chrome" | "msedge") && !deja {
        let profil = format!("--user-data-dir={}", racine.join(&exe).display());
        let drapeaux = ["--no-first-run", "--no-default-browser-check", "--hide-crash-restore-bubble"];
        ouvrir.splice(1..1, std::iter::once(profil).chain(drapeaux.map(String::from)));
    }
    ouvrir
}

/// Le navigateur de l'agent ne propose ni saisie apprise, ni mot de passe, ni compte Google, et il se ferme avec sa
/// dernière fenêtre. Chrome réécrit ces fichiers en quittant : on règle avant chaque ouverture. Un profil choisi par
/// l'utilisateur, hors de `racine`, n'est jamais touché.
fn regler_navigateur(ouvrir: &[String], racine: &Path) -> Result<(), String> {
    let Some(dossier) = ouvrir.iter().find_map(|a| a.strip_prefix("--user-data-dir=")).map(Path::new) else {
        return Ok(());
    };
    if !dossier.starts_with(racine) {
        return Ok(());
    }
    regler(&dossier.join("Local State"), &[("background_mode/enabled", json!(false))])?;
    let preferences = [
        ("autofill/profile_enabled", json!(false)),
        ("autofill/credit_card_enabled", json!(false)),
        ("credentials_enable_service", json!(false)),
        ("profile/password_manager_enabled", json!(false)),
        ("signin/allowed", json!(false)),
        // Après un arrêt brutal, la bulle « Restaurer les pages ? » masquerait l'écran attendu.
        ("profile/exit_type", json!("Normal")),
        ("profile/exited_cleanly", json!(true)),
    ];
    regler(&dossier.join("Default").join("Preferences"), &preferences)
}

/// Écrit des clés dans un fichier de réglages JSON. Illisible, il reste tel quel : mieux vaut un réglage manqué
/// que des réglages perdus.
fn regler(fichier: &Path, reglages: &[(&str, Value)]) -> Result<(), String> {
    let mut contenu = match fs::read_to_string(fichier) {
        Ok(texte) => match serde_json::from_str(&texte) {
            Ok(v @ Value::Object(_)) => v,
            _ => return Ok(()),
        },
        Err(_) => json!({}),
    };
    for (chemin, valeur) in reglages {
        let mut noeud = &mut contenu;
        for cle in chemin.split('/') {
            if !noeud.is_object() {
                *noeud = json!({});
            }
            noeud = noeud.as_object_mut().unwrap().entry(cle).or_insert(json!({}));
        }
        *noeud = valeur.clone();
    }
    fs::create_dir_all(fichier.parent().unwrap_or(Path::new("."))).map_err(|e| e.to_string())?;
    fs::write(fichier, contenu.to_string()).map_err(|e| format!("{}: {e}", fichier.display()))
}

fn racine_navigateur(o: &Options) -> PathBuf {
    std::env::var_os("LOCALAPPDATA")
        .map_or_else(|| o.sortie.join("navigateur"), |d| PathBuf::from(d).join("Agent-Formation").join("navigateur"))
}

fn tache(o: &Options) -> Tache {
    Tache {
        nom: nom_tache(&o.guide),
        ouvrir: profil_agent(o.ouvrir.clone(), &racine_navigateur(o)),
        titre: o.titre.clone(),
        document: o.document.clone(),
        nom_document: o.nom_document.clone(),
        attente: o.attente,
        processus: o.processus.clone(),
        remise: o.remise.clone(),
        sortie: o.sortie.clone(),
        fichier: o.fichier.clone(),
        auto_pii_blur: o.auto_pii_blur,
    }
}

fn tache_prete(o: &Options) -> Result<Tache, String> {
    let t = tache(o);
    regler_navigateur(&t.ouvrir, &racine_navigateur(o))?;
    Ok(t)
}

/// Une série sur un guide, filmée si `openscreen` n'est pas vide. Une répétition réussie rend le guide rejouable.
/// Une répétition s'arrête avant le geste irréversible : il attend la validation, et le fichier ne l'a pas encore subi.
fn a_jouer(guide: &Guide, film: bool) -> &[Etape] {
    match guide.etapes.iter().position(|e| e.irreversible).filter(|_| !film) {
        Some(n) => &guide.etapes[..n],
        None => &guide.etapes,
    }
}

fn serie(
    o: &Options,
    claude: &Claude,
    arret: &Arret,
    poste: &mut Reel,
    tache: &Tache,
    openscreen: &[String],
) -> Result<bool, String> {
    let guide = lire_guide(&o.guide)?;
    if !openscreen.is_empty() && !guide.rejouable {
        return Err(format!("{} : aucune répétition n'a réussi, lancez d'abord rejouer sans --openscreen", o.guide.display()));
    }
    if o.document.is_none() && o.remise.is_empty() {
        eprintln!("Remise en état : aucune. Sans --document ni --remise, ce que la tâche a changé reste en place.");
    }
    let dossier_serie = o.sortie.join(format!("rejeu-{}", horloge() as u64));
    fs::create_dir_all(&dossier_serie).map_err(|e| e.to_string())?;
    let mut bilans: Vec<Bilan> = Vec::new();
    let (mut reussis, mut faits) = (0, 0);
    let etapes = a_jouer(&guide, !openscreen.is_empty());
    for essai in 1..=o.fois {
        let dossier = dossier_serie.join(format!("{}-{essai:02}", tache.nom));
        let e = Essai {
            claude,
            arret,
            tache,
            etapes,
            dossier: &dossier,
            openscreen: (essai == 1 && !openscreen.is_empty()).then_some(openscreen),
            numero: essai,
            prise: 1,
            prises: o.prises,
        };
        let prises = prendre(poste, &e);
        for bilan in &prises {
            println!("{}", serde_json::to_string(bilan).map_err(|e| e.to_string())?);
        }
        let urgence = prises.iter().any(|b| b.arret_urgence);
        faits += 1;
        reussis += prises.iter().any(|b| b.reussi) as usize;
        bilans.extend(prises);
        let texte = serde_json::to_string_pretty(&bilans).map_err(|e| e.to_string())?;
        fs::write(dossier_serie.join("bilan.json"), texte).map_err(|e| e.to_string())?;
        if urgence {
            println!("ARRÊT demandé par Ctrl+Alt+Q");
            break;
        }
    }
    let cout: f64 = bilans.iter().map(|b| b.cout_usd).sum();
    println!("{reussis}/{faits} réussis en {} prises, {cout:.4} $ ; détails dans {}", bilans.len(), dossier_serie.display());
    if openscreen.is_empty() && reussis == faits && arret.garde().is_ok() {
        marquer_rejouable(&o.guide)?;
    }
    // Un film raté dit pourquoi : la personne qui a demandé ne voit pas le dossier du poste.
    match bilans.last() {
        // Une répétition demandée par la plateforme dit aussi où elle a calé : le créateur corrige cette étape.
        Some(b) if (!openscreen.is_empty() || o.commande == "repetition") && reussis < faits && !b.arret_urgence => {
            Err(cause_film(b))
        }
        _ => Ok(reussis == faits),
    }
}

fn cause_film(b: &Bilan) -> String {
    let cause = match (&b.panne, &b.arret, &b.export) {
        (Some(panne), ..) => panne.clone(),
        (_, Some(a), _) => format!("le guide s'est arrêté à l'étape {} : {}", a.etape, a.raison),
        (.., Some(x)) => match &x.erreur {
            Some(erreur) => format!("l'export de la vidéo a échoué : {erreur}"),
            None => "la vidéo exportée est vide".into(),
        },
        _ => "cause inconnue".into(),
    };
    format!("Le film n'a pas pu être tourné après {} prise(s) : {cause}", b.prise)
}

fn rejouer(o: &Options) -> Result<bool, String> {
    let claude = Claude::depuis_env()?;
    claude.verifier(MODELE)?; // Clé invalide : on s'arrête avant d'ouvrir le logiciel.
    let arret = Arret::default();
    let _surveillance = Surveillance::demarrer(arret.clone())?;
    let mut poste = Reel::nouveau(arret.clone());
    serie(o, &claude, &arret, &mut poste, &tache_prete(o)?, &o.openscreen)
}

fn afficher(rapport: &Rapport, dossier: &Path) -> Result<(), String> {
    let texte = serde_json::to_string_pretty(rapport).map_err(|e| e.to_string())?;
    fs::write(dossier.join("rapport.json"), &texte).map_err(|e| e.to_string())?;
    println!("{}", serde_json::to_string(rapport).map_err(|e| e.to_string())?);
    Ok(())
}

/// Explorer ou montrer, puis, sauf demande de validation, répéter et filmer.
fn creer(o: &Options) -> Result<bool, String> {
    let claude = Claude::depuis_env()?;
    claude.verifier(SONNET)?;
    claude.verifier(MODELE)?;
    let arret = Arret::default();
    let _surveillance = Surveillance::demarrer(arret.clone())?;
    let mut poste = Reel::nouveau(arret.clone());
    creer_avec(o, &claude, &arret, &mut poste)
}

fn creer_avec(o: &Options, claude: &Claude, arret: &Arret, poste: &mut Reel) -> Result<bool, String> {
    let tache = tache_prete(o)?;
    let dossier = o.guide.parent().ok_or("dossier invalide")?;
    let site = o.ouvrir.iter().find_map(|a| plateforme::site(a));
    let (consigne, logiciel, interdits, site) = (&o.consigne, &o.logiciel, &o.interdits, site.as_deref());
    let d = Demande { claude, arret, tache: &tache, consigne, logiciel, dossier, interdits, site };
    let montre = o.commande == "montrer";
    // L'expert montre lui-même la tâche : le navigateur s'ouvre devant lui, avec la vraie souris.
    poste.arriere_plan = !montre;
    let rapport = if montre { explorer::montrer(poste, &d) } else { explorer::explorer(poste, &d) };
    poste.arriere_plan = true;
    let rapport = match rapport {
        Ok(rapport) => rapport,
        Err(Echec::Arret) => {
            println!("ARRÊT demandé par Ctrl+Alt+Q");
            return Ok(false);
        }
        Err(Echec::Banc(e) | Echec::Relance(e)) => return Err(e),
    };
    afficher(&rapport, dossier)?;
    if !rapport.etapes_ajoutees.is_empty() {
        let n: Vec<String> = rapport.etapes_ajoutees.iter().map(|i| i.to_string()).collect();
        println!("À confirmer par l'expert : étape(s) {} ajoutée(s) par l'agent, absente(s) de la démonstration.", n.join(", "));
    }
    if let Some(n) = rapport.etape_irreversible {
        println!("Étape {n} irréversible : arrêtée avant d'être faite, elle ne le sera qu'au film, après validation.");
    }
    if !rapport.exploitable() {
        if !montre {
            println!("Pas de guide utilisable. Mode de secours : agent-formation montrer {}", dossier.display());
        }
        return Ok(false);
    }
    if montre || o.proposer {
        println!("Guide à valider : {}, non rejouable tant qu'une répétition n'a pas réussi.", o.guide.display());
        return Ok(true);
    }
    // La remise en état est faite : le logiciel est fermé, et chaque prise reprend une copie neuve du document.
    if !serie(o, claude, arret, poste, &tache, &[])? || o.openscreen.is_empty() {
        return Ok(lire_guide(&o.guide)?.rejouable);
    }
    serie(o, claude, arret, poste, &tache, &o.openscreen)
}

/// La personne tape l'identifiant d'un site dans la fenêtre de Windows. L'agent s'en sert quand le site le redemande.
fn identifiant(site: &str) -> Result<bool, String> {
    let hote =
        plateforme::site(site).or_else(|| plateforme::site(&format!("https://{site}"))).ok_or("adresse de site invalide")?;
    let range = poste::coffre_demander(&plateforme::cible_site(&hote), &hote)?;
    println!("{}", if range { format!("Identifiant de {hote} rangé dans le coffre de Windows.") } else { "Annulé.".into() });
    Ok(range)
}

fn appairer(adresse: &str, code: &str) -> Result<bool, String> {
    let nom = relier(adresse, code)?;
    println!("Poste « {nom} » appairé. Le jeton est rangé dans le coffre de Windows.");
    Ok(true)
}

/// Échange le code contre le jeton du poste, rangé dans le coffre. Rend le nom du poste.
fn relier(adresse: &str, code: &str) -> Result<String, String> {
    let (jeton, poste) = Liaison::appairer(adresse, code)?;
    poste::coffre_ecrire(plateforme::COFFRE, adresse.trim_end_matches('/'), &jeton)?;
    Ok(poste["name"].as_str().unwrap_or_default().to_string())
}

/// Un lien `agent-formation://` ouvert depuis la plateforme. Rien ne se fait sans l'accord de la personne, qui voit
/// l'adresse : un autre site pourrait ouvrir le même lien pour relier ce poste chez lui.
fn lien(url: &str) -> Result<bool, String> {
    let (action, p) = plateforme::lire_lien(url)?;
    let valeur = |cle: &str| p.get(cle).map(String::as_str).unwrap_or_default();
    match action.as_str() {
        "appairer" => {
            let adresse = valeur("adresse").trim_end_matches('/');
            if plateforme::site(adresse).is_none() || adresse.contains(['?', '#', '@']) || valeur("code").is_empty() {
                habillage::informer("Lien invalide", "Ce lien d'appairage est invalide.", true);
                return Ok(false);
            }
            let question = format!(
                "Relier ce poste à la plateforme {adresse} ?\n\nN'acceptez que si vous venez de cliquer « Appairer ce poste » \
                 sur cette plateforme. L'agent y prendra ensuite les demandes de tuto de votre entreprise."
            );
            if !habillage::demander("Relier ce poste ?", &question, "Relier", "Annuler") {
                return Ok(false);
            }
            match relier(adresse, valeur("code")) {
                Ok(nom) => {
                    // L'agent attend ses demandes tout de suite : rien d'autre ne le lance avant la prochaine
                    // ouverture de session (une seule instance tourne, même si l'installateur l'a déjà lancé).
                    if let Ok(exe) = std::env::current_exe() {
                        let _ = std::process::Command::new(exe).arg("servir").spawn();
                    }
                    habillage::informer("Poste relié", &format!("Poste « {nom} » relié à {adresse}. L'agent attend vos demandes."), false)
                }
                // Un second clic sur le lien rejoue un code déjà consommé : le poste, lui, est relié.
                Err(_) if poste::coffre_lire(plateforme::COFFRE).is_some_and(|(a, _)| a == adresse) => {
                    habillage::informer("Poste déjà relié", &format!("Ce poste est déjà relié à {adresse}. L'agent attend vos demandes."), false)
                }
                Err(e) => habillage::informer("L'appairage a échoué", &e, true),
            }
            Ok(true)
        }
        "identifiant" => {
            let Some(hote) = plateforme::site(&format!("https://{}", valeur("site"))) else {
                habillage::informer("Lien invalide", "Ce lien d'identifiant est invalide.", true);
                return Ok(false);
            };
            let range = poste::coffre_demander(&plateforme::cible_site(&hote), &hote)?;
            if range {
                habillage::informer("Identifiant rangé", &format!("Identifiant de {hote} rangé dans le coffre de Windows de ce poste."), false);
            }
            Ok(range)
        }
        autre => Err(format!("lien inconnu : {autre}")),
    }
}

/// Sans console, l'agent installé dit ce qu'il fait dans ce fichier. Une ligne qui ne s'écrit pas est perdue, sans plus.
fn noter_log(fichier: &Path, texte: &str) {
    use std::io::Write;
    let secondes = std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map_or(0, |d| d.as_secs());
    if let Ok(mut f) = fs::OpenOptions::new().create(true).append(true).open(fichier) {
        let _ = writeln!(f, "{secondes} {texte}");
    }
}

/// L'agent installé, lancé à l'ouverture de session. Il trouve seul son dossier et l'application de capture, attend
/// d'être appairé, et reprend après une erreur. Seul Ctrl+Alt+Q l'arrête, jusqu'à la prochaine session.
fn servir_installe() -> Result<bool, String> {
    if !poste::seule_instance("Local\\Agent-Formation-servir") {
        return Ok(true);
    }
    let exe = std::env::current_exe().map_err(|e| e.to_string())?;
    // L'installateur range l'agent dans <installation>\resources\agent\ : la capture est à la racine.
    let dossier = exe.ancestors().nth(3).ok_or("dossier d'installation introuvable")?;
    let capture = CAPTURES.map(|nom| dossier.join(nom)).into_iter().find(|c| c.exists()).unwrap_or_else(|| dossier.join(CAPTURES[0]));
    // ponytail: Documents sous le profil. Un dossier Documents déplacé (OneDrive) demanderait SHGetKnownFolderPath.
    let dossier =
        PathBuf::from(std::env::var_os("USERPROFILE").ok_or("USERPROFILE absent")?).join("Documents").join("Agent-Formation");
    let args = ["servir".into(), dossier.display().to_string(), "--openscreen".into(), capture.display().to_string()];
    let o = lire_options(&args)?;
    fs::create_dir_all(&dossier).map_err(|e| e.to_string())?;
    let log = dossier.join("agent.log");
    noter_log(&log, "démarré");
    loop {
        if poste::coffre_lire(plateforme::COFFRE).is_none() {
            std::thread::sleep(std::time::Duration::from_secs(5));
            continue;
        }
        match servir(&o) {
            Ok(false) => {
                noter_log(&log, "arrêté par Ctrl+Alt+Q");
                habillage::informer("Agent arrêté", "L'agent est arrêté (Ctrl+Alt+Q). Il reprendra à la prochaine ouverture de session.", false);
                return Ok(false);
            }
            Ok(true) => return Ok(true),
            Err(e) => {
                noter_log(&log, &format!("{e} ; nouvel essai dans une minute"));
                std::thread::sleep(std::time::Duration::from_secs(60));
            }
        }
    }
}

/// Prend les demandes de l'entreprise l'une après l'autre, jusqu'à Ctrl+Alt+Q.
fn servir(o: &Options) -> Result<bool, String> {
    let (adresse, jeton) = poste::coffre_lire(plateforme::COFFRE)
        .ok_or("ce poste n'est pas appairé : agent-formation appairer <adresse de la plateforme> <code>")?;
    let liaison = Liaison::nouvelle(&adresse, jeton);
    let p = liaison.poste()?;
    if p["is_entitled"] != true {
        return Err("l'entreprise n'a pas d'abonnement actif".into());
    }
    let nom = |v: &Value| v["name"].as_str().unwrap_or_default().to_string();
    println!(
        "Poste « {} » de « {} », à l'écoute de {adresse}. Ctrl+Alt+Q arrête tout.",
        nom(&p["workstation"]),
        nom(&p["workspace"])
    );
    let arret = Arret::default();
    let _surveillance = Surveillance::demarrer(arret.clone())?;
    let mut poste = Reel::nouveau(arret.clone());
    let mut tours = 0u64;
    let mut echecs_sse = 0u32;
    let mut prochain_essai_sse = std::time::Instant::now();
    // Les demandes reportées sur ce poste, et quand : il ne les reprend qu'au bout de 10 minutes.
    let mut reportees = std::collections::HashMap::new();
    loop {
        // Une vidéo coupée en route repart au démarrage, puis toutes les minutes environ.
        if tours.is_multiple_of(TOURS_ENVOI)
            && let Some(racine) = o.guide.parent()
        {
            envoyer_videos(&liaison, racine);
        }
        tours += 1;

        // Lot 11, PR 11.4 : Canal temps réel SSE en priorité ; si le flux coupe, repli automatique
        // sur le polling 5 s avec backoff exponentiel avant reconnexion SSE.
        if std::time::Instant::now() >= prochain_essai_sse {
            match liaison.ecouter_flux(25, None) {
                Ok(EvenementFlux::Demande(demande)) => {
                    echecs_sse = 0;
                    traiter(o, &liaison, &demande, &arret, &mut poste, &mut reportees)?;
                    if arret.garde().is_err() {
                        println!("ARRÊT demandé par Ctrl+Alt+Q");
                        return Ok(false);
                    }
                    continue;
                }
                Ok(EvenementFlux::FinFlux) | Ok(EvenementFlux::Reprise { .. }) => {
                    echecs_sse = 0;
                    if arret.garde().is_err() {
                        println!("ARRÊT demandé par Ctrl+Alt+Q");
                        return Ok(false);
                    }
                    continue;
                }
                Ok(EvenementFlux::Revoque) => {
                    poste::coffre_effacer(plateforme::COFFRE);
                    return Err("ce poste a été révoqué : appairez-le à nouveau sur la page Postes".into());
                }
                Err(e) if e.contains("appairez") => {
                    poste::coffre_effacer(plateforme::COFFRE);
                    return Err(e);
                }
                Err(e) => {
                    echecs_sse = echecs_sse.saturating_add(1);
                    let attente = backoff_reconnexion_secs(echecs_sse);
                    prochain_essai_sse = std::time::Instant::now() + std::time::Duration::from_secs(attente);
                    eprintln!("{e} — repli polling 5 s (reconnexion SSE dans {attente} s)");
                }
            }
        }

        // Repli polling 5 s pendant le backoff SSE.
        match liaison.suivante() {
            Ok(Some(demande)) => traiter(o, &liaison, &demande, &arret, &mut poste, &mut reportees)?,
            Ok(None) => {}
            // Le réseau peut revenir ; un jeton refusé, non.
            Err(e) if e.contains("injoignable") => eprintln!("{e}"),
            Err(e) => {
                // Un poste révoqué oublie son jeton : il ne reprendra qu'avec un nouvel appairage.
                if e.contains("appairez") {
                    poste::coffre_effacer(plateforme::COFFRE);
                }
                return Err(e);
            }
        }
        if arret.pause(ATTENTE_DEMANDES).is_err() {
            println!("ARRÊT demandé par Ctrl+Alt+Q");
            return Ok(false);
        }
    }
}

/// Lot 11, PR 11.4 (C18) : Attend la réponse humaine (code ou décision) sur une exécution en pause,
/// via le flux SSE temps réel avec repli automatique sur `GET /runs/{id}/pause` toutes les 5 s.
fn attendre_reprise(
    liaison: &Liaison,
    execution: &str,
    arret: &Arret,
) -> Result<Option<(String, Option<u32>)>, String> {
    let mut echecs_sse = 0u32;
    let mut prochain_essai_sse = std::time::Instant::now();
    loop {
        if arret.garde().is_err() {
            return Ok(None);
        }
        if std::time::Instant::now() >= prochain_essai_sse {
            match liaison.ecouter_flux(25, Some(execution)) {
                Ok(EvenementFlux::Reprise { action, response, resume_from_step, .. }) => {
                    if action == "resume" {
                        return Ok(Some((response.unwrap_or_default(), resume_from_step)));
                    }
                    return Ok(None);
                }
                Ok(EvenementFlux::FinFlux) => {
                    echecs_sse = 0;
                    continue;
                }
                Ok(EvenementFlux::Revoque) => return Ok(None),
                Ok(EvenementFlux::Demande(_)) => {}
                Err(e) => {
                    echecs_sse = echecs_sse.saturating_add(1);
                    let attente = backoff_reconnexion_secs(echecs_sse);
                    prochain_essai_sse = std::time::Instant::now() + std::time::Duration::from_secs(attente);
                    eprintln!("reprise SSE ({e}) — repli polling 5 s");
                }
            }
        }
        if let Ok(etat) = liaison.etat_pause(execution) {
            match etat["state"].as_str() {
                Some("resumed") => {
                    let rep = etat["response"].as_str().unwrap_or_default().to_string();
                    let etape = etat["resume_from_step"].as_u64().map(|n| n as u32);
                    return Ok(Some((rep, etape)));
                }
                Some("cancelled") | Some("stopped") | Some("failed") => return Ok(None),
                _ => {}
            }
        }
        if arret.pause(ATTENTE_DEMANDES).is_err() {
            return Ok(None);
        }
    }
}

/// Les vidéos qui attendent d'être envoyées, après un film ou une coupure : leur journal part avec elles.
fn envoyer_videos(liaison: &Liaison, racine: &Path) {
    let arrivees = envoi::reprendre(liaison, racine);
    if arrivees > 0 {
        println!("{arrivees} vidéo(s) envoyée(s) à la plateforme.");
    }
}

/// Une demande : l'exploration jusqu'au guide répété et proposé, ou l'enregistrement du guide validé.
fn traiter(
    o: &Options,
    liaison: &Liaison,
    demande: &Value,
    arret: &Arret,
    poste: &mut Reel,
    reportees: &mut std::collections::HashMap<String, std::time::Instant>,
) -> Result<(), String> {
    let demande_id = demande["id"].as_str().unwrap_or_default();
    if reportees.get(demande_id).is_some_and(|t| t.elapsed() < REPORT) {
        return Ok(()); // Un autre poste libre peut la prendre entre-temps.
    }
    let Some(execution) = liaison.demarrer(demande_id)? else { return Ok(()) };
    let (id, genre) = (execution["id"].as_str().unwrap_or_default(), execution["kind"].as_str().unwrap_or_default());
    let prompt = execution["request"]["prompt"].as_str().unwrap_or_default();
    println!("{genre} : {prompt}");
    // Un tuto web se joue en arrière-plan. Pour un logiciel de bureau, l'agent prend la vraie souris : il demande.
    // Une retouche ne passe que par OpenScreen : ni souris, ni clavier, ni cadre.
    let bureau = execution["request"]["software"].as_str().filter(|l| *l != "web" && genre != "retouch");
    if let Some(logiciel) = bureau
        && !habillage::permission(prompt, &majuscule(logiciel))
    {
        liaison.finir(id, "postponed", Some("Reportée sur le poste."))?;
        reportees.insert(demande_id.to_string(), std::time::Instant::now());
        println!("{genre} : reportée sur le poste");
        return Ok(());
    }
    journal::vider();
    journal::apercus();
    // Le journal part au fil de l'eau : la plateforme montre l'avancement pendant que l'agent travaille.
    let fini = AtomicBool::new(false);
    let resultat = std::thread::scope(|s| {
        s.spawn(|| {
            while !fini.load(Ordering::Relaxed) {
                for _ in 0..(ENVOI_JOURNAL_MS / 250) {
                    if fini.load(Ordering::Relaxed) {
                        return;
                    }
                    std::thread::sleep(std::time::Duration::from_millis(250));
                }
                if let Err(e) = liaison.envoyer_journal(id) {
                    eprintln!("journal en attente : {e}");
                }
                liaison.envoyer_apercus(id);
            }
        });
        // Le cadre tient le temps de l'exécution, et se retire même après une panne.
        let mut r = match bureau.map(|_| habillage::Habillage::montrer(arret.clone(), habillage::Portee::Ecran)).transpose() {
            Ok(_cadre) => executer(o, liaison, &execution, arret, poste),
            Err(e) => Err(e),
        };
        // Lot 11, PR 11.4 (C18) : Si une exécution signale un besoin de code 2FA ou de décision
        // (`C18:<kind>:<step>:<message>`), suspend le run côté plateforme et reprend dès la réponse humaine.
        if let Err(ref msg) = r
            && let Some(rest) = msg.strip_prefix("C18:")
        {
            let mut parts = rest.splitn(3, ':');
            let kind = parts.next().unwrap_or("needs_decision");
            let step: u32 = parts.next().and_then(|s| s.parse().ok()).unwrap_or(0);
            let prompt_pause = parts.next().unwrap_or("Intervention humaine requise.");
            if liaison.mettre_en_pause(id, kind, prompt_pause, step, None, None).is_ok() {
                match attendre_reprise(liaison, id, arret) {
                    Ok(Some((_reponse, _resume_from_step))) => {
                        r = executer(o, liaison, &execution, arret, poste);
                    }
                    Ok(None) => r = Ok(false),
                    Err(e) => r = Err(e),
                }
            }
        }
        fini.store(true, Ordering::Relaxed);
        r
    });
    // Le journal local reste dans le dossier de l'exécution : un envoi raté ne perd rien.
    if let Err(e) = liaison.envoyer_journal(id) {
        eprintln!("journal non envoyé : {e}");
    }
    liaison.envoyer_apercus(id);
    let statut = match &resultat {
        _ if arret.garde().is_err() => "stopped",
        Ok(true) => "succeeded",
        _ => "failed",
    };
    if let Err(e) = &resultat {
        eprintln!("{e}");
    }
    let dossier = o.guide.parent().unwrap_or(&o.guide).join(demande["id"].as_str().unwrap_or("demande"));
    let raison = match (statut, &resultat) {
        ("succeeded", _) => None,
        ("stopped", _) => Some("Arrêté par Ctrl+Alt+Q sur le poste.".to_string()),
        (_, Err(e)) => Some(e.clone()),
        _ => Some(raison(&dossier, genre)),
    };
    liaison.finir(id, statut, raison.as_deref())?;
    println!("{genre} : {statut}{}", raison.map(|r| format!(" ({r})")).unwrap_or_default());
    if let Some(racine) = o.guide.parent() {
        envoyer_videos(liaison, racine);
    }
    Ok(())
}

fn majuscule(mot: &str) -> String {
    let mut c = mot.chars();
    c.next().map(|p| p.to_uppercase().chain(c).collect()).unwrap_or_default()
}

/// Ce que la personne qui a demandé lit sous « Échec », d'après le rapport de l'exploration.
fn raison(dossier: &Path, genre: &str) -> String {
    let rapport: Value =
        fs::read_to_string(dossier.join("rapport.json")).ok().and_then(|t| serde_json::from_str(&t).ok()).unwrap_or_default();
    let statut = rapport["statut"].as_str().unwrap_or_default();
    match statut.strip_prefix("ÉCHEC : ") {
        _ if genre == "recording" => "Le film n'a pas pu être tourné : le guide n'a pas abouti à la reprise.".into(),
        _ if genre == "rehearsal" => "La répétition du scénario corrigé n'a pas abouti.".into(),
        Some(cause) => format!("L'agent n'a pas pu faire la tâche : {cause}"),
        None if rapport["criteres_refuses"].as_array().is_some_and(|c| !c.is_empty()) => {
            "Le résultat à l'écran n'a pas été confirmé.".into()
        }
        None if statut == "TERMINÉ" => "La répétition du guide n'a pas réussi.".into(),
        None => "L'exploration n'a pas abouti.".into(),
    }
}

fn executer(o: &Options, liaison: &Liaison, execution: &Value, arret: &Arret, poste: &mut Reel) -> Result<bool, String> {
    let demande = &execution["request"];
    let racine = o.guide.parent().ok_or("dossier invalide")?;
    let dossier = racine.join(demande["id"].as_str().unwrap_or("demande"));
    let id = execution["id"].as_str().unwrap_or_default();
    // Sur le projet OpenScreen gardé au film : le logiciel n'est pas ouvert.
    if execution["kind"] == "retouch" {
        return retouche::retoucher(&o.openscreen, &liaison.claude(id), racine, &dossier, id, &demande["retouch"]);
    }
    let l = plateforme::logiciel(demande, poste::programme, poste::applications)?;
    let document = l.extension.map(|e| plateforme::vierge(&racine.join("vierges"), e)).transpose()?;
    fs::create_dir_all(&dossier).map_err(|e| e.to_string())?;
    let od = Options {
        commande: "explorer".into(),
        guide: dossier.join("guide.json"),
        consigne: demande["prompt"].as_str().unwrap_or_default().into(),
        logiciel: l.nom,
        proposer: false,
        ouvrir: l.ouvrir,
        titre: l.titre,
        nom_document: document.as_ref().map(|_| plateforme::NOM_DOCUMENT.into()),
        document,
        attente: l.attente,
        processus: l.processus,
        fois: 1,
        prises: o.prises,
        sortie: racine.join("resultats"),
        openscreen: vec![],
        remise: vec![],
        interdits: plateforme::interdits(demande),
        fichier: match demande["fichier"]["nom"].as_str() {
            Some(nom) => Some(liaison.fichier(demande["id"].as_str().unwrap_or_default(), nom, &dossier.join("fichier"))?),
            None => None,
        },
        auto_pii_blur: demande["auto_pii_blur"].as_bool().unwrap_or(false),
    };
    let claude = liaison.claude(execution["id"].as_str().unwrap_or_default());
    match execution["kind"].as_str() {
        // Une seule répétition réussie rend le guide rejouable : seul un guide qui a marché est proposé.
        Some("exploration") => {
            let rejouable = creer_avec(&od, &claude, arret, poste)?;
            if rejouable {
                let mut guide: Value = serde_json::from_str(&fs::read_to_string(&od.guide).map_err(|e| e.to_string())?)
                    .map_err(|e| e.to_string())?;
                if od.auto_pii_blur {
                    pii::caviarder_guide_json(&mut guide);
                    let _ = fs::write(&od.guide, serde_json::to_string_pretty(&guide).unwrap_or_default());
                }
                // Les aperçus de la répétition arrivent avant le scénario : la version 1 les a dès sa création.
                liaison.envoyer_apercus(execution["id"].as_str().unwrap_or_default());
                liaison.proposer(execution["id"].as_str().unwrap_or_default(), &guide)?;
            }
            Ok(rejouable)
        }
        // Le scénario corrigé dans la conversation, joué une fois, jamais filmé : il s'arrête avant le geste irréversible.
        Some("rehearsal") => {
            fs::write(&od.guide, demande["scenario"].to_string()).map_err(|e| e.to_string())?;
            let orepete = Options { commande: "repetition".into(), ..od };
            serie(&orepete, &claude, arret, poste, &tache_prete(&orepete)?, &[])
        }
        Some("recording") => {
            fs::write(&od.guide, demande["scenario"].to_string()).map_err(|e| e.to_string())?;
            let filme = serie(&od, &claude, arret, poste, &tache_prete(&od)?, &o.openscreen)?;
            // La vidéo part après la fin de l'exécution, et reprend d'elle-même si le réseau tombe.
            if filme {
                let envoi = video_filmee(&od.sortie, execution["id"].as_str().unwrap_or_default(), &dossier)?;
                envoi::ajouter(racine, envoi)?;
            }
            Ok(filme)
        }
        autre => Err(format!("exécution inconnue : {autre:?}")),
    }
}

/// La vidéo du dernier film réussi, d'après le bilan de sa série : le fichier exporté, sa durée et ses chapitres.
/// Son projet OpenScreen est gardé dans le dossier de la demande pour les retouches ; sans lui, le film part quand même.
fn video_filmee(sortie: &Path, execution: &str, dossier: &Path) -> Result<envoi::Envoi, String> {
    let serie = fs::read_dir(sortie)
        .map_err(|e| e.to_string())?
        .filter_map(Result::ok)
        .filter(|d| d.file_name().to_string_lossy().starts_with("rejeu-"))
        .max_by_key(|d| d.file_name())
        .ok_or("aucune série de film")?;
    let bilans: Value =
        serde_json::from_str(&fs::read_to_string(serie.path().join("bilan.json")).map_err(|e| e.to_string())?).map_err(|e| e.to_string())?;
    let export = bilans
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|b| b.get("export").filter(|x| x["reussi"] == true))
        .next_back()
        .ok_or("aucune vidéo exportée")?;
    if let Some(projet) = export.get("openscreen")
        && let Err(e) = fs::write(dossier.join(retouche::FICHIER), projet.to_string())
    {
        eprintln!("{} non écrit : {e}", retouche::FICHIER);
    }
    Ok(envoi::Envoi {
        execution: execution.into(),
        fichier: export["fichier"].as_str().unwrap_or_default().into(),
        duree_ms: export["duree_ms"].as_u64().unwrap_or(0),
        chapitres: serde_json::from_value(export["chapitres"].clone()).unwrap_or_default(),
    })
}

/// La fenêtre de l'agent, pour que la personne s'y connecte elle-même. Aucune capture, aucune entrée, pas de Claude.
fn connecter(o: &Options) -> Result<bool, String> {
    let arret = Arret::default();
    let _surveillance = Surveillance::demarrer(arret.clone())?;
    let mut poste = Reel::nouveau(arret.clone());
    poste.arriere_plan = false; // La personne se connecte elle-même : la fenêtre s'ouvre devant elle.
    let fenetre = poste.ouvrir(&tache_prete(o)?, None).map_err(|e| format!("{e:?}"))?;
    println!("Connectez-vous dans cette fenêtre, puis fermez-la. Ctrl+Alt+Q annule.");
    while poste.ouverte(&fenetre) {
        if arret.pause(0.5).is_err() {
            println!("ARRÊT demandé par Ctrl+Alt+Q");
            return Ok(false);
        }
    }
    println!("Fenêtre fermée : la session reste dans le navigateur de l'agent.");
    Ok(true)
}

fn main() -> ExitCode {
    // Lancé depuis un terminal, il y écrit ; lancé par Windows, il n'en a pas et n'en ouvre aucune.
    // SAFETY: sans argument pointeur ; un échec veut seulement dire qu'il n'y a pas de terminal.
    unsafe { windows_sys::Win32::System::Console::AttachConsole(windows_sys::Win32::System::Console::ATTACH_PARENT_PROCESS) };
    let args: Vec<String> = std::env::args().skip(1).collect();
    let lancer = |o: Options| match o.commande.as_str() {
        "rejouer" => rejouer(&o),
        "connecter" => connecter(&o),
        "servir" => servir(&o),
        _ => creer(&o),
    };
    let resultat = match args.as_slice() {
        [commande, adresse, code] if commande == "appairer" => appairer(adresse, code),
        [commande, reste @ ..] if commande == "copilote" => copilote::demarrer(reste),
        [commande, site] if commande == "identifiant" => identifiant(site),
        [commande, url] if commande == "lien" => lien(url),
        // Sans argument : la tâche de démarrage du paquet du Store, qui ne peut en passer aucun.
        [] => servir_installe(),
        [commande] if commande == "servir" => servir_installe(),
        // L'habillage de l'agent, à voir sans lancer de tuto.
        [commande] if commande == "apercu" => {
            let arret = Arret::default();
            let _surveillance = Surveillance::demarrer(arret.clone());
            habillage::apercu(arret);
            Ok(true)
        }
        _ => lire_options(&args).map_err(|e| format!("{e}\n\n{USAGE}")).and_then(lancer),
    };
    match resultat {
        Ok(true) => ExitCode::SUCCESS,
        Ok(false) => ExitCode::FAILURE,
        Err(e) => {
            eprintln!("{e}");
            ExitCode::from(2)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(texte: &str) -> Vec<String> {
        texte.split(' ').map(str::to_string).collect()
    }

    #[test]
    fn un_film_rate_dit_pourquoi() {
        let mut b = Bilan {
            tache: "web".into(),
            essai: 1,
            reussi: false,
            arret_urgence: false,
            secondes: 0.0,
            secondes_regard: 0.0,
            etapes: 1,
            arret: None,
            panne: Some("OpenScreen : stopRecording".into()),
            prise: 3,
            relancable: true,
            vols_focus: 0,
            modele: MODELE,
            usage: Default::default(),
            cout_usd: 0.0,
            export: None,
        };
        assert_eq!(cause_film(&b), "Le film n'a pas pu être tourné après 3 prise(s) : OpenScreen : stopRecording");
        b.panne = None;
        b.export = Some(rejeu::Export {
            reussi: false,
            secondes: 0.0,
            fichier: "web.mp4".into(),
            octets: 0,
            attentes_raccourcies_s: 0.0,
            erreur: Some("GPU absent".into()),
            duree_ms: 0,
            chapitres: vec![],
            zooms: 0,
            openscreen: None,
        });
        assert!(cause_film(&b).ends_with("l'export de la vidéo a échoué : GPU absent"));
    }

    #[test]
    fn le_film_garde_son_projet_openscreen_pour_les_retouches() {
        let dossier = mcp::tests::dossier_temporaire("film-projet");
        let projet = json!({"project_id": "p", "video_path": "C:/prise.mp4", "annotations": [],
            "steps": [{"step": 1, "start_s": 0.0, "end_s": 30.0, "click_s": 2.0}]});
        let export = json!({"reussi": true, "fichier": "v.mp4", "duree_ms": 9, "chapitres": [], "openscreen": projet});
        fs::create_dir_all(dossier.join("rejeu-1")).unwrap();
        fs::write(dossier.join("rejeu-1/bilan.json"), json!([{"export": export}]).to_string()).unwrap();
        let envoi = video_filmee(&dossier, "e", &dossier).unwrap();
        assert_eq!((envoi.execution.as_str(), envoi.duree_ms), ("e", 9));
        let garde: retouche::Projet = serde_json::from_str(&fs::read_to_string(dossier.join("openscreen.json")).unwrap()).unwrap();
        assert_eq!((garde.project_id.as_str(), garde.steps[0].click_s), ("p", Some(2.0)));
        // Écrit ou non, le film part.
        assert!(video_filmee(&dossier, "e", &dossier.join("absent")).is_ok());
    }

    #[test]
    fn repetition_avant_le_geste_irreversible_et_film_entier() {
        let etape = |irreversible| json!({"action": "key", "cible": "", "valeur": "x", "avant": "a", "attendu": "b", "irreversible": irreversible});
        // Un guide d'avant le 10/11 garde ses règles de fichier : elles sont ignorées, le regard seul juge.
        let guide: Guide = serde_json::from_value(json!({"etapes": [etape(false), etape(true)], "controle": [{"genre": "texte"}]})).unwrap();
        assert_eq!(a_jouer(&guide, false).len(), 1, "la répétition ne fait pas le geste");
        assert_eq!(a_jouer(&guide, true).len(), 2, "le film fait tout");
    }

    #[test]
    fn options_completes() {
        let o = lire_options(&args(
            "rejouer scenarios/word/guide.json --ouvrir word.exe --arg /q --titre tache --document tache.docx \
             --openscreen e.exe --openscreen-arg fork --fois 10 --attente 12",
        ))
        .unwrap();
        assert_eq!(o.ouvrir, ["word.exe", "/q"]);
        assert_eq!(o.openscreen, ["e.exe", "fork"]);
        assert_eq!((o.fois, o.attente), (10, 12.0));
        assert_eq!(nom_tache(&o.guide), "word");
    }

    #[test]
    fn navigateur_dans_le_profil_de_l_agent() {
        let racine = Path::new(r"C:\Donnees\Agent-Formation\navigateur");
        let chrome = profil_agent(args(r"C:\Chrome\chrome.exe --new-window http://site"), racine);
        let profil = format!("--user-data-dir={}", racine.join("chrome").display());
        assert_eq!(
            chrome,
            [
                r"C:\Chrome\chrome.exe",
                &profil,
                "--no-first-run",
                "--no-default-browser-check",
                "--hide-crash-restore-bubble",
                "--new-window",
                "http://site"
            ]
        );
        assert!(profil_agent(args("MSEDGE.EXE x"), racine)[1].ends_with("msedge"), "Edge aussi");
        assert_eq!(profil_agent(args("chrome.exe --user-data-dir=D:\\p"), racine).len(), 2, "un profil donné reste");
        assert_eq!(profil_agent(args("word.exe /q"), racine), ["word.exe", "/q"]);
    }

    #[test]
    fn reglages_du_navigateur_de_l_agent_seulement() {
        let racine = std::env::temp_dir().join(format!("af-navigateur-{}", std::process::id()));
        let _ = fs::remove_dir_all(&racine);
        let profil = racine.join("chrome");
        fs::create_dir_all(profil.join("Default")).unwrap();
        let preferences = profil.join("Default").join("Preferences");
        fs::write(&preferences, r#"{"autofill":{"profile_enabled":true,"autre":1},"garde":"x"}"#).unwrap();
        let ouvrir = profil_agent(vec!["chrome.exe".into()], &racine);
        regler_navigateur(&ouvrir, &racine).unwrap();
        let lu: Value = serde_json::from_str(&fs::read_to_string(&preferences).unwrap()).unwrap();
        assert_eq!(
            (&lu["autofill"]["profile_enabled"], &lu["autofill"]["autre"], &lu["garde"]),
            (&json!(false), &json!(1), &json!("x"))
        );
        assert_eq!((&lu["signin"]["allowed"], &lu["profile"]["exit_type"]), (&json!(false), &json!("Normal")));
        let etat: Value = serde_json::from_str(&fs::read_to_string(profil.join("Local State")).unwrap()).unwrap();
        assert_eq!(etat["background_mode"]["enabled"], false);

        fs::write(&preferences, "abîmé").unwrap();
        regler_navigateur(&ouvrir, &racine).unwrap();
        assert_eq!(fs::read_to_string(&preferences).unwrap(), "abîmé", "illisible : laissé tel quel");

        let ailleurs = std::env::temp_dir().join(format!("af-utilisateur-{}", std::process::id()));
        let autre = ["chrome.exe".to_string(), format!("--user-data-dir={}", ailleurs.display())];
        regler_navigateur(&autre, &racine).unwrap();
        assert!(!ailleurs.exists(), "le profil de l'utilisateur n'est pas touché");
        let _ = fs::remove_dir_all(&racine);
    }

    #[test]
    fn connexion_sans_consigne() {
        let o = lire_options(&args("connecter plateforme --ouvrir chrome.exe --arg http://site --titre Agent")).unwrap();
        assert_eq!(o.commande, "connecter");
        assert!(tache(&o).ouvrir.iter().any(|a| a.starts_with("--user-data-dir=")));
    }

    #[test]
    fn exploration_et_mode_de_secours() {
        let mut a = args("explorer scenarios/word --ouvrir w.exe --titre t --proposer --prises 5 --remise r.exe --remise-arg x");
        a.extend(["--consigne".to_string(), "Passe en paysage".to_string()]);
        let o = lire_options(&a).unwrap();
        assert_eq!(o.guide, Path::new("scenarios/word").join("guide.json"));
        assert_eq!((o.consigne.as_str(), o.logiciel.as_str(), o.proposer, o.prises), ("Passe en paysage", "word", true, 5));
        assert_eq!(o.remise, ["r.exe", "x"]);
        let o = lire_options(&args("montrer d --consigne c --logiciel Sage --ouvrir w.exe --titre t")).unwrap();
        assert_eq!((o.commande.as_str(), o.logiciel.as_str(), o.prises), ("montrer", "Sage", 3));
    }

    #[test]
    fn servir_sans_logiciel_mais_toujours_filme() {
        let o = lire_options(&args("servir C:\\travail --openscreen e.exe --openscreen-arg fork")).unwrap();
        assert_eq!((o.commande.as_str(), o.openscreen.as_slice()), ("servir", &["e.exe".to_string(), "fork".into()][..]));
        assert!(lire_options(&args("servir C:\\travail")).is_err(), "un enregistrement sans film n'a pas de sens");
    }

    #[test]
    fn options_incompletes_refusees() {
        assert!(lire_options(&args("rejouer g.json --ouvrir w.exe --titre t")).unwrap().openscreen.is_empty(), "sans film");
        assert!(lire_options(&args("rejouer g.json --ouvrir w.exe")).is_err());
        assert!(lire_options(&args("rejouer g.json --ouvrir")).is_err());
        assert!(lire_options(&args("rejouer g.json --bizarre x")).is_err());
        assert!(lire_options(&args("jouer g.json")).is_err());
        assert!(lire_options(&args("explorer d --ouvrir w.exe --titre t")).is_err(), "consigne obligatoire");
        assert!(lire_options(&[]).is_err());
    }
}
