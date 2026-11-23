//! Client MCP vers `openscreen mcp`. Un seul processus de l'enregistrement à l'export :
//! les points de reprise d'OpenScreen vivent en mémoire et meurent avec lui.
use std::path::Path;
use std::process::Stdio;
use std::sync::Arc;
use std::time::Duration;

use base64::Engine;
use rmcp::ServiceExt;
use rmcp::model::CallToolRequestParams;
use rmcp::service::{RoleClient, RunningService};
use rmcp::transport::TokioChildProcess;
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::process::Command;
use tokio::runtime::Runtime;
use tokio::time::timeout;

use crate::poste::Groupe;

const DELAI_DEMARRAGE: Duration = Duration::from_secs(45);
// Compte aussi la veille du poste : un capot fermé pendant l'arrêt fait expirer ce délai, sans panne d'OpenScreen.
#[cfg(not(test))]
const DELAI_ARRET: Duration = Duration::from_secs(120);
#[cfg(test)]
const DELAI_ARRET: Duration = Duration::from_secs(1);
const DELAI_MONTAGE: Duration = Duration::from_secs(30);
const DELAI_EXPORT: Duration = Duration::from_secs(600);
const DELAI_IMAGES: Duration = Duration::from_secs(120); // un projet sans export se rend image par image

/// Une prise arrêtée, telle que `stopRecording` la rend.
#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Prise {
    pub project_id: String,
    pub video_path: String,
    pub duration_sec: f64,
    pub recording_started_at: f64,
    /// Les zooms qu'OpenScreen a posés sur les clics à l'arrêt de la prise.
    #[serde(default)]
    pub auto_zooms: u32,
}

pub struct Mcp {
    moteur: Runtime,
    service: Option<RunningService<RoleClient, ()>>,
    groupe: Arc<Groupe>,
}

impl Mcp {
    /// Lance `<commande> mcp`. La clé Claude ne passe pas au processus enfant.
    pub fn lancer(commande: &[String]) -> Result<Self, String> {
        let moteur =
            tokio::runtime::Builder::new_multi_thread().worker_threads(1).enable_all().build().map_err(|e| e.to_string())?;
        let (service, groupe) = moteur.block_on(async {
            let mut c = Command::new(&commande[0]);
            c.args(&commande[1..]).arg("mcp").env_remove("ANTHROPIC_API_KEY").env_remove("ELECTRON_RUN_AS_NODE");
            let (transport, _) = TokioChildProcess::builder(c)
                .stderr(Stdio::null())
                .spawn()
                .map_err(|e| format!("OpenScreen ne démarre pas : {e}"))?;
            let groupe = Groupe::englober(transport.id().ok_or("OpenScreen s'est arrêté au démarrage")?)?;
            let service = timeout(DELAI_DEMARRAGE, ().serve(transport))
                .await
                .map_err(|_| "OpenScreen ne répond pas".to_string())?
                .map_err(|e| format!("échec de l'initialisation MCP : {e}"))?;
            Ok::<_, String>((service, Arc::new(groupe)))
        })?;
        Ok(Self { moteur, service: Some(service), groupe })
    }

    pub fn groupe(&self) -> Arc<Groupe> {
        self.groupe.clone()
    }

    fn appeler(&self, outil: &'static str, arguments: Value, delai: Duration) -> Result<String, String> {
        self.appeler_tout(outil, arguments, delai).map(|(texte, _)| texte)
    }

    /// Le texte de la réponse, et ses images décodées.
    fn appeler_tout(&self, outil: &'static str, arguments: Value, delai: Duration) -> Result<(String, Vec<Vec<u8>>), String> {
        let Value::Object(arguments) = arguments else { unreachable!() };
        let service = self.service.as_ref().unwrap();
        let appel = service.call_tool(CallToolRequestParams::new(outil).with_arguments(arguments));
        let resultat = self
            .moteur
            .block_on(async { timeout(delai, appel).await })
            .map_err(|_| format!("{outil} : pas de réponse"))?
            .map_err(|e| format!("{outil} : {e}"))?;
        let texte: String = resultat.content.iter().filter_map(|c| Some(c.as_text()?.text.as_str())).collect();
        if resultat.is_error == Some(true) {
            return Err(format!("{outil} : {texte}"));
        }
        let images = resultat.content.iter().filter_map(|c| c.as_image()).map(|i| base64::engine::general_purpose::STANDARD.decode(&i.data));
        let images = images.collect::<Result<_, _>>().map_err(|e| format!("{outil} : image illisible : {e}"))?;
        Ok((texte, images))
    }

    /// Un outil d'édition du projet, pour les retouches. Rend sa réponse JSON, `Null` si ce n'en est pas.
    pub fn editer(&self, outil: &'static str, arguments: Value) -> Result<Value, String> {
        let texte = self.appeler(outil, arguments, DELAI_MONTAGE)?;
        Ok(premiere_ligne(&texte).unwrap_or(Value::Null))
    }

    /// Les images de `getFrames` (`projectId` et secondes de la règle, ou `path` et secondes du fichier), en JPEG.
    pub fn images(&self, arguments: Value) -> Result<Vec<Vec<u8>>, String> {
        self.appeler_tout("getFrames", arguments, DELAI_IMAGES).map(|(_, images)| images)
    }

    /// Lance la prise de la fenêtre et rend `startedAt`, en millisecondes epoch.
    pub fn demarrer_prise(&self, fenetre: &str) -> Result<f64, String> {
        let texte = self.appeler("startRecording", json!({"window": fenetre}), DELAI_DEMARRAGE)?;
        let lu: Value = premiere_ligne(&texte)?;
        lu["startedAt"].as_f64().ok_or_else(|| format!("startRecording : réponse sans startedAt : {texte}"))
    }

    pub fn arreter_prise(&self) -> Result<Prise, String> {
        premiere_ligne(&self.appeler("stopRecording", json!({}), DELAI_ARRET)?)
    }

    pub fn couper(&self, projet: &str, plages: &[(i64, i64)]) -> Result<(), String> {
        let ranges: Vec<Value> = plages.iter().map(|&(a, b)| json!({"startSec": s(a), "endSec": s(b)})).collect();
        let texte = self.appeler("addTrims", json!({"projectId": projet, "ranges": ranges}), DELAI_MONTAGE)?;
        let lu: Value = premiere_ligne(&texte)?;
        if lu["refusedCount"].as_u64() != Some(0) {
            return Err(format!("addTrims : {texte}"));
        }
        Ok(())
    }

    pub fn accelerer(&self, projet: &str, (a, b, vitesse): (i64, i64, f64)) -> Result<(), String> {
        let args = json!({"projectId": projet, "startSec": s(a), "endSec": s(b), "speed": vitesse});
        self.appeler("addSpeed", args, DELAI_MONTAGE).map(|_| ())
    }

    /// Le curseur d'une prise pilotée de l'intérieur. Rend le nombre de zooms posés sur ses clics.
    pub fn pointeur(&self, projet: &str, evenements: &[Value]) -> Result<u32, String> {
        let texte = self.appeler("setPointerTrack", json!({"projectId": projet, "events": evenements}), DELAI_MONTAGE)?;
        let lu: Value = premiere_ligne(&texte)?;
        Ok(lu["autoZoomsAdded"].as_u64().unwrap_or(0) as u32)
    }

    pub fn exporter(&self, projet: &str, chemin: &Path) -> Result<(), String> {
        let args = json!({"projectId": projet, "path": chemin, "quality": "good"});
        self.appeler("exportVideo", args, DELAI_EXPORT).map(|_| ())
    }
}

fn s(millisecondes: i64) -> f64 {
    millisecondes as f64 / 1000.0
}

/// Certains outils ajoutent une phrase après leur JSON.
fn premiere_ligne<T: serde::de::DeserializeOwned>(texte: &str) -> Result<T, String> {
    serde_json::from_str(texte.lines().next().unwrap_or("")).map_err(|e| format!("réponse MCP illisible : {e} : {texte}"))
}

impl Drop for Mcp {
    fn drop(&mut self) {
        if let Some(service) = self.service.take() {
            let _ = self.moteur.block_on(async { timeout(Duration::from_secs(5), service.cancel()).await });
        }
        // Le moteur attend la fin de ses lectures sur le processus : un OpenScreen muet le bloquerait sans fin.
        self.groupe.tuer();
    }
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use std::fs;
    use std::path::PathBuf;
    use std::time::Instant;

    /// Le faux serveur est un exemple de ce crate, compilé par `cargo test`.
    pub fn faux_serveur() -> String {
        let moi = std::env::current_exe().unwrap();
        let racine = moi.parent().unwrap().parent().unwrap();
        racine.join("examples/faux_mcp.exe").to_string_lossy().into_owned()
    }

    pub fn dossier_temporaire(nom: &str) -> PathBuf {
        let dossier = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("target/essais").join(nom);
        let _ = fs::remove_dir_all(&dossier);
        fs::create_dir_all(&dossier).unwrap();
        dossier
    }

    #[test]
    fn prise_coupes_et_export_dans_un_seul_processus() {
        let dossier = dossier_temporaire("mcp");
        let journal = dossier.join("journal");
        let commande = [faux_serveur(), journal.to_string_lossy().into_owned(), "ok".into()];
        let mcp = Mcp::lancer(&commande).unwrap();
        assert_eq!(mcp.demarrer_prise("tache").unwrap(), 1000.0);
        let prise = mcp.arreter_prise().unwrap();
        assert_eq!((prise.project_id.as_str(), prise.duration_sec), ("projet", 30.0));
        mcp.couper("projet", &[(0, 1500)]).unwrap();
        mcp.accelerer("projet", (3900, 11700, 16.0)).unwrap();
        let sortie = dossier.join("v.mp4");
        mcp.exporter("projet", &sortie).unwrap();
        drop(mcp);
        assert!(sortie.exists());

        let appels = fs::read_to_string(&journal).unwrap();
        let lignes: Vec<Value> = appels.lines().map(|l| serde_json::from_str(l).unwrap()).collect();
        let pids: Vec<_> = lignes.iter().map(|l| l["pid"].as_u64()).collect();
        assert!(pids.windows(2).all(|p| p[0] == p[1]), "un seul processus : {pids:?}");
        let noms: Vec<_> = lignes.iter().map(|l| l["outil"].as_str().unwrap()).collect();
        assert_eq!(noms, ["startRecording", "stopRecording", "addTrims", "addSpeed", "exportVideo"]);
        assert_eq!(lignes[0]["args"], json!({"window": "tache"}));
        assert_eq!(lignes[2]["args"], json!({"projectId": "projet", "ranges": [{"startSec": 0.0, "endSec": 1.5}]}));
        assert_eq!(lignes[3]["args"]["speed"], 16.0);
        assert_eq!(lignes[4]["args"]["quality"], "good");
    }

    #[test]
    fn erreur_d_outil_et_coupe_refusee_remontent() {
        let dossier = dossier_temporaire("mcp-refus");
        let commande = [faux_serveur(), dossier.join("journal").to_string_lossy().into_owned(), "refus".into()];
        let mcp = Mcp::lancer(&commande).unwrap();
        assert!(mcp.demarrer_prise("x").unwrap_err().contains("No window"));
        assert!(mcp.couper("p", &[(0, 1)]).unwrap_err().contains("refusedCount"));
        assert!(mcp.exporter("p", Path::new("v.mp4")).unwrap_err().contains("export failed"));
    }

    #[test]
    fn tuer_le_groupe_coupe_la_prise_tout_de_suite() {
        let dossier = dossier_temporaire("mcp-tuer");
        let commande = [faux_serveur(), dossier.join("journal").to_string_lossy().into_owned(), "ok".into()];
        let mcp = Mcp::lancer(&commande).unwrap();
        mcp.demarrer_prise("tache").unwrap();
        let debut = Instant::now();
        mcp.groupe().tuer();
        assert!(mcp.arreter_prise().is_err(), "plus personne ne répond");
        assert!(debut.elapsed() < Duration::from_secs(2), "{:?}", debut.elapsed());
    }

    #[test]
    fn openscreen_muet_ne_bloque_ni_l_arret_ni_la_fermeture() {
        let dossier = dossier_temporaire("mcp-muet");
        let commande = [faux_serveur(), dossier.join("journal").to_string_lossy().into_owned(), "muet".into()];
        let mcp = Mcp::lancer(&commande).unwrap();
        mcp.demarrer_prise("tache").unwrap();
        assert!(mcp.arreter_prise().unwrap_err().contains("pas de réponse"));
        let debut = Instant::now();
        drop(mcp);
        assert!(debut.elapsed() < Duration::from_secs(8), "{:?}", debut.elapsed());
    }

    #[test]
    fn executable_absent() {
        assert!(Mcp::lancer(&["C:\\nexiste\\pas.exe".to_string()]).is_err());
    }
}
