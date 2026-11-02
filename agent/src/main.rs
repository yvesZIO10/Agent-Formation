//! Agent de bureau Agent-Formation. Étape 2 du lot 2 : rejeu guidé d'un scénario `guide.json`.
mod claude;
mod ecran;
mod gestes;
mod mcp;
mod poste;
mod rejeu;

use std::fs;
use std::path::{Path, PathBuf};
use std::process::ExitCode;

use claude::Claude;
use gestes::{Arret, horloge};
use poste::{Reel, Surveillance};
use rejeu::{Bilan, Essai, Tache, guider, lire_guide};

const USAGE: &str = "agent-formation rejouer <guide.json> --ouvrir <exe> [--arg <a>]... --titre <motif|motif>
    [--openscreen <exe> [--openscreen-arg <a>]...]  sans lui, rien n'est filmé
    [--document <modèle>] [--attente <s>] [--processus <nom.exe>] [--fois <n>] [--sortie <dossier>]

Ce programme bouge la souris et tape au clavier. Ctrl+Alt+Q arrête tout.
Comme au lot 0, seul le premier essai d'une série est filmé.";

#[derive(Debug, PartialEq)]
struct Options {
    guide: PathBuf,
    ouvrir: Vec<String>,
    titre: String,
    document: Option<PathBuf>,
    attente: f64,
    processus: Option<String>,
    fois: usize,
    sortie: PathBuf,
    openscreen: Vec<String>,
}

fn lire_options(args: &[String]) -> Result<Options, String> {
    let [commande, guide, reste @ ..] = args else { return Err("arguments manquants".into()) };
    if commande != "rejouer" {
        return Err(format!("commande inconnue : {commande}"));
    }
    let mut o = Options {
        guide: guide.into(),
        ouvrir: vec![],
        titre: String::new(),
        document: None,
        attente: 2.5,
        processus: None,
        fois: 1,
        sortie: "resultats".into(),
        openscreen: vec![],
    };
    let (mut arguments, mut arguments_openscreen) = (vec![], vec![]);
    for paire in reste.chunks(2) {
        let [nom, valeur] = paire else { return Err(format!("valeur manquante pour {}", paire[0])) };
        match nom.as_str() {
            "--ouvrir" => o.ouvrir = vec![valeur.clone()],
            "--arg" => arguments.push(valeur.clone()),
            "--titre" => o.titre = valeur.clone(),
            "--document" => o.document = Some(valeur.into()),
            "--attente" => o.attente = valeur.parse().map_err(|_| "--attente : nombre attendu")?,
            "--processus" => o.processus = Some(valeur.clone()),
            "--fois" => o.fois = valeur.parse().map_err(|_| "--fois : entier attendu")?,
            "--sortie" => o.sortie = valeur.into(),
            "--openscreen" => o.openscreen = vec![valeur.clone()],
            "--openscreen-arg" => arguments_openscreen.push(valeur.clone()),
            _ => return Err(format!("option inconnue : {nom}")),
        }
    }
    if o.ouvrir.is_empty() || o.titre.is_empty() {
        return Err("--ouvrir et --titre sont obligatoires".into());
    }
    o.ouvrir.extend(arguments);
    o.openscreen.extend(arguments_openscreen);
    Ok(o)
}

fn nom_tache(guide: &Path) -> String {
    let dossier = guide.parent().and_then(Path::file_name);
    dossier.map_or("tache".into(), |n| n.to_string_lossy().into_owned())
}

fn rejouer(o: Options) -> Result<bool, String> {
    let etapes = lire_guide(&o.guide)?;
    let nom = nom_tache(&o.guide);
    let claude = Claude::depuis_env()?;
    claude.verifier()?; // Clé invalide : on s'arrête avant d'ouvrir le logiciel.
    let arret = Arret::default();
    let _surveillance = Surveillance::demarrer(arret.clone())?;
    let serie = o.sortie.join(format!("rejeu-{}", horloge() as u64));
    fs::create_dir_all(&serie).map_err(|e| e.to_string())?;
    let tache = Tache {
        nom: nom.clone(),
        ouvrir: o.ouvrir,
        titre: o.titre,
        document: o.document,
        attente: o.attente,
        processus: o.processus,
    };
    let mut poste = Reel::nouveau(arret.clone());
    let mut bilans: Vec<Bilan> = Vec::new();
    for essai in 1..=o.fois {
        let dossier = serie.join(format!("{nom}-{essai:02}"));
        fs::create_dir_all(&dossier).map_err(|e| e.to_string())?;
        let openscreen = (essai == 1 && !o.openscreen.is_empty()).then_some(o.openscreen.as_slice());
        let e = Essai {
            claude: &claude,
            arret: &arret,
            tache: &tache,
            etapes: &etapes,
            dossier: &dossier,
            openscreen,
            numero: essai,
        };
        let bilan = guider(&mut poste, &e);
        println!("{}", serde_json::to_string(&bilan).map_err(|e| e.to_string())?);
        let urgence = bilan.arret_urgence;
        bilans.push(bilan);
        let texte = serde_json::to_string_pretty(&bilans).map_err(|e| e.to_string())?;
        fs::write(serie.join("bilan.json"), texte).map_err(|e| e.to_string())?;
        if urgence {
            println!("ARRÊT demandé par Ctrl+Alt+Q");
            break;
        }
    }
    let reussis = bilans.iter().filter(|b| b.reussi).count();
    let cout: f64 = bilans.iter().map(|b| b.cout_usd).sum();
    println!("{reussis}/{} réussis, {cout:.4} $ ; détails dans {}", bilans.len(), serie.display());
    Ok(reussis == bilans.len())
}

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let resultat = lire_options(&args).map_err(|e| format!("{e}\n\n{USAGE}")).and_then(rejouer);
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
    fn options_incompletes_refusees() {
        assert!(lire_options(&args("rejouer g.json --ouvrir w.exe --titre t")).unwrap().openscreen.is_empty(), "sans film");
        assert!(lire_options(&args("rejouer g.json --ouvrir w.exe")).is_err());
        assert!(lire_options(&args("rejouer g.json --ouvrir")).is_err());
        assert!(lire_options(&args("rejouer g.json --bizarre x")).is_err());
        assert!(lire_options(&args("jouer g.json")).is_err());
        assert!(lire_options(&[]).is_err());
    }
}
