//! La plateforme (lot 2, étape 5) : appairage, demandes, exécutions et relais Claude. Contrat : `docs/notes/api-agent.md`.
use std::fs;
use std::io::{BufRead, BufReader};
use std::path::{Path, PathBuf};
use std::process::Command;
use std::time::Duration;

use serde_json::{Value, json};
use ureq::Agent;

use crate::claude::{self, Claude};

pub const COFFRE: &str = "Agent-Formation/poste";
/// Le plus grand paquet que la plateforme accepte.
const PAQUET_JOURNAL: usize = 100;
/// Le nom du fichier que la vidéo montre dans la barre de titre du logiciel.
pub const NOM_DOCUMENT: &str = "Document";
const DELAI: Duration = Duration::from_secs(30);

/// Lot 11, PR 11.4 : Événement reçu sur le canal temps réel SSE (`/api/agent/stream`).
#[derive(Debug, PartialEq)]
pub enum EvenementFlux {
    Demande(Value),
    Reprise {
        run_id: String,
        action: String,
        response: Option<String>,
        resume_from_step: Option<u32>,
    },
    Revoque,
    FinFlux,
}

/// Backoff exponentiel borné à 30 s entre deux tentatives de reconnexion SSE.
pub fn backoff_reconnexion_secs(echecs: u32) -> u64 {
    if echecs == 0 {
        return 0;
    }
    let shift = echecs.saturating_sub(1).min(5);
    (1u64 << shift).min(30)
}

/// Décode une trame SSE (`event:` + `data:`) en événement typé.
pub fn parser_trame_sse(event: &str, data: &str) -> Option<EvenementFlux> {
    let payload: Value = serde_json::from_str(data).ok()?;
    match event {
        "request" => Some(EvenementFlux::Demande(payload)),
        "resume" => Some(EvenementFlux::Reprise {
            run_id: payload["run_id"].as_str().unwrap_or_default().to_string(),
            action: payload["action"].as_str().unwrap_or("cancel").to_string(),
            response: payload["response"].as_str().map(String::from),
            resume_from_step: payload["resume_from_step"].as_u64().map(|n| n as u32),
        }),
        "revoked" => Some(EvenementFlux::Revoque),
        _ => None,
    }
}

pub struct Liaison {
    pub adresse: String,
    jeton: String,
    http: Agent,
}

impl Liaison {
    pub fn nouvelle(adresse: &str, jeton: String) -> Self {
        Self { adresse: adresse.trim_end_matches('/').into(), jeton, http: claude::http(DELAI) }
    }

    /// Échange le code de la page Postes contre le jeton du poste. Rend le jeton et la réponse de la plateforme.
    pub fn appairer(adresse: &str, code: &str) -> Result<(String, Value), String> {
        let l = Self::nouvelle(adresse, String::new());
        let (statut, corps) = l.appel("POST", "/pair", Some(json!({"code": code})))?;
        match statut {
            201 => {
                let jeton = corps["token"].as_str().ok_or("réponse d'appairage sans jeton")?.to_string();
                Ok((jeton, corps["workstation"].clone()))
            }
            404 => Err("code inconnu, expiré ou déjà utilisé : générez-en un nouveau sur la page Postes".into()),
            429 => Err("trop d'essais : réessayez dans un quart d'heure".into()),
            _ => Err(erreur(statut, &corps)),
        }
    }

    /// Le poste, son entreprise et l'abonnement. À chaque démarrage.
    pub fn poste(&self) -> Result<Value, String> {
        match self.appel("GET", "/workstation", None)? {
            (200, corps) => Ok(corps),
            (statut, corps) => Err(erreur(statut, &corps)),
        }
    }

    pub fn suivante(&self) -> Result<Option<Value>, String> {
        match self.appel("GET", "/requests/next", None)? {
            (204, _) => Ok(None),
            (200, corps) => Ok(Some(corps)),
            (statut, corps) => Err(erreur(statut, &corps)),
        }
    }

    /// Lot 11, PR 11.4 : Écoute le flux temps réel SSE (`/api/agent/stream`) jusqu'au premier
    /// événement (`request`, `resume`, `revoked`) ou jusqu'à la fin de la fenêtre `wait_secs`.
    pub fn ecouter_flux(&self, wait_secs: u64, run_id: Option<&str>) -> Result<EvenementFlux, String> {
        let mut url = format!("{}/api/agent/stream?wait={wait_secs}", self.adresse);
        if let Some(id) = run_id {
            url.push_str("&run_id=");
            url.push_str(id);
        }
        let client = claude::http(Duration::from_secs(wait_secs.saturating_add(15)));
        let reponse = client
            .get(&url)
            .header("authorization", &format!("Bearer {}", self.jeton))
            .header("accept", "text/event-stream")
            .header("x-agent-version", env!("CARGO_PKG_VERSION"))
            .call()
            .map_err(|e| format!("flux temps réel injoignable : {e}"))?;
        let statut = reponse.status().as_u16();
        if statut == 401 || statut == 403 {
            return Err("jeton refusé : appairez à nouveau ce poste sur la page Postes".into());
        }
        if statut != 200 {
            return Err(format!("flux temps réel refusé (HTTP {statut})"));
        }

        let reader = BufReader::new(reponse.into_body().into_reader());
        let mut event = String::new();
        let mut data = String::new();
        for ligne in reader.lines() {
            let ligne = ligne.map_err(|e| format!("flux temps réel interrompu (injoignable) : {e}"))?;
            if ligne.is_empty() {
                if !event.is_empty() && !data.is_empty() {
                    if let Some(ev) = parser_trame_sse(&event, &data) {
                        return Ok(ev);
                    }
                }
                event.clear();
                data.clear();
                continue;
            }
            if ligne.starts_with(':') {
                continue;
            }
            if let Some(rest) = ligne.strip_prefix("event:") {
                event = rest.trim().to_string();
            } else if let Some(rest) = ligne.strip_prefix("data:") {
                if !data.is_empty() {
                    data.push('\n');
                }
                data.push_str(rest.trim());
            }
        }
        if !event.is_empty() && !data.is_empty() {
            if let Some(ev) = parser_trame_sse(&event, &data) {
                return Ok(ev);
            }
        }
        Ok(EvenementFlux::FinFlux)
    }

    /// Lot 11, PR 11.4 (C18) : Met l'exécution en pause (`needs_code` ou `needs_decision`) à l'étape donnée.
    #[allow(dead_code)]
    pub fn mettre_en_pause(
        &self,
        execution: &str,
        kind: &str,
        prompt: &str,
        step_index: u32,
        step_label: Option<&str>,
        options: Option<&[String]>,
    ) -> Result<Value, String> {
        let corps = json!({
            "kind": kind,
            "prompt": prompt,
            "step_index": step_index,
            "step_label": step_label,
            "options": options,
        });
        match self.appel("POST", &format!("/runs/{execution}/pause"), Some(corps))? {
            (200, reponse) => Ok(reponse),
            (statut, reponse) => Err(erreur(statut, &reponse)),
        }
    }

    /// Lot 11, PR 11.4 (C18) : Repli polling pour connaître l'issue d'une pause si le flux SSE est coupé.
    #[allow(dead_code)]
    pub fn etat_pause(&self, execution: &str) -> Result<Value, String> {
        match self.appel("GET", &format!("/runs/{execution}/pause"), None)? {
            (200, reponse) => Ok(reponse),
            (statut, reponse) => Err(erreur(statut, &reponse)),
        }
    }

    /// L'exécution de cette demande, ou rien si un autre poste l'a prise entre-temps.
    pub fn demarrer(&self, demande: &str) -> Result<Option<Value>, String> {
        match self.appel("POST", "/runs", Some(json!({"request_id": demande})))? {
            (201, corps) => Ok(Some(corps)),
            (409, _) => Ok(None),
            (statut, corps) => Err(erreur(statut, &corps)),
        }
    }

    pub fn proposer(&self, execution: &str, scenario: &Value) -> Result<(), String> {
        match self.appel("PUT", &format!("/runs/{execution}/scenario"), Some(json!({"scenario": scenario})))? {
            (200, _) => Ok(()),
            (statut, corps) => Err(erreur(statut, &corps)),
        }
    }

    /// `succeeded`, `failed` ou `stopped`, y compris après un arrêt d'urgence.
    pub fn finir(&self, execution: &str, statut: &str, raison: Option<&str>) -> Result<(), String> {
        // 500 caractères au plus côté plateforme, octets compris.
        let raison = raison.map(|r| {
            r.chars()
                .scan(0, |n, c| {
                    *n += c.len_utf8();
                    (*n <= 500).then_some(c)
                })
                .collect::<String>()
        });
        match self.appel("PATCH", &format!("/runs/{execution}"), Some(json!({"status": statut, "reason": raison})))? {
            (200, _) => Ok(()),
            (statut, corps) => Err(erreur(statut, &corps)),
        }
    }

    /// Le journal de l'exécution, par paquets : chaque événement devient une ligne du journal signé.
    pub fn journal(&self, execution: &str, evenements: &[Value]) -> Result<(), String> {
        for paquet in evenements.chunks(PAQUET_JOURNAL) {
            match self.appel("POST", &format!("/runs/{execution}/events"), Some(json!({"events": paquet})))? {
                (200, _) => {}
                (statut, corps) => return Err(erreur(statut, &corps)),
            }
        }
        Ok(())
    }

    /// Ce que l'agent a fait depuis le dernier envoi, pendant l'exécution : la plateforme suit l'avancement en direct.
    /// Un envoi raté remet les événements dans le tampon, le prochain les reprend.
    pub fn envoyer_journal(&self, execution: &str) -> Result<(), String> {
        let evenements = crate::journal::vider();
        if evenements.is_empty() {
            return Ok(());
        }
        self.journal(execution, &evenements).inspect_err(|_| crate::journal::remettre(evenements))
    }

    /// Les aperçus des étapes répétées, vers le dépôt temporaire chiffré. Un aperçu refusé ou perdu manque au
    /// canevas, sans plus : il ne fait jamais échouer l'exécution.
    pub fn envoyer_apercus(&self, execution: &str) {
        for (etape, png) in crate::journal::apercus() {
            let url = format!("{}/api/agent/runs/{execution}/previews/{etape}", self.adresse);
            let envoi = self
                .http
                .put(&url)
                .header("authorization", &format!("Bearer {}", self.jeton))
                .content_type("image/png")
                .send(&png[..]);
            match envoi {
                Ok(r) if r.status().is_success() => {}
                Ok(r) => eprintln!("aperçu {etape} refusé : {}", r.status()),
                Err(e) => eprintln!("aperçu {etape} non envoyé : {e}"),
            }
        }
    }

    /// La vidéo d'un enregistrement : l'annoncer (POST), savoir où en est l'envoi (GET), ou l'assembler (complete).
    /// Rend le statut et la réponse : c'est l'envoi qui décide d'attendre ou d'abandonner.
    pub fn video(&self, execution: &str, quoi: &str, corps: Option<Value>) -> Result<(u16, Value), String> {
        match quoi {
            "annoncer" => self.appel("POST", &format!("/runs/{execution}/video"), corps),
            "assembler" => self.appel("POST", &format!("/runs/{execution}/video/complete"), None),
            _ => self.appel("GET", &format!("/runs/{execution}/video"), None),
        }
    }

    /// Les appels à Claude de cette exécution, par la plateforme.
    pub fn claude(&self, execution: &str) -> Claude {
        Claude::relais(format!("{}/api/agent/runs/{execution}/claude/messages", self.adresse), &self.jeton)
    }

    /// Le fichier d'exemple joint à la demande (décision du 11/11), rangé dans le dossier de l'exécution.
    pub fn fichier(&self, demande: &str, nom: &str, dossier: &std::path::Path) -> Result<std::path::PathBuf, String> {
        // Le nom vient du créateur : seul son dernier morceau sert, jamais un chemin.
        let nom = std::path::Path::new(nom).file_name().map(|n| n.to_string_lossy().into_owned()).filter(|n| !n.is_empty()).unwrap_or("exemple".into());
        let url = format!("{}/api/agent/requests/{demande}/file", self.adresse);
        let mut reponse = self
            .http
            .get(&url)
            .header("authorization", &format!("Bearer {}", self.jeton))
            .call()
            .map_err(|e| format!("fichier d'exemple : {e}"))?;
        let octets = reponse.body_mut().with_config().limit(50 * 1024 * 1024).read_to_vec().map_err(|e| format!("fichier d'exemple : {e}"))?;
        std::fs::create_dir_all(dossier).map_err(|e| e.to_string())?;
        let chemin = dossier.join(nom);
        std::fs::write(&chemin, octets).map_err(|e| e.to_string())?;
        Ok(chemin)
    }

    fn appel(&self, methode: &str, chemin: &str, corps: Option<Value>) -> Result<(u16, Value), String> {
        let url = format!("{}/api/agent{chemin}", self.adresse);
        let jeton = format!("Bearer {}", self.jeton);
        let reponse = match (methode, corps) {
            ("GET", _) => self.http.get(&url).header("authorization", &jeton).call(),
            (m, corps) => {
                let corps = corps.unwrap_or(json!({})).to_string();
                let requete = match m {
                    "POST" => self.http.post(&url),
                    "PUT" => self.http.put(&url),
                    _ => self.http.patch(&url),
                };
                requete.header("authorization", &jeton).content_type("application/json").send(&corps)
            }
        };
        let mut reponse = reponse.map_err(|e| format!("plateforme injoignable ({}) : {e}", self.adresse))?;
        let statut = reponse.status().as_u16();
        let texte = reponse.body_mut().read_to_string().unwrap_or_default();
        Ok((statut, serde_json::from_str(&texte).unwrap_or(Value::Null)))
    }
}

fn erreur(statut: u16, corps: &Value) -> String {
    match (statut, corps["code"].as_str()) {
        (401, _) => "jeton du poste refusé : appairez ce poste de nouveau".into(),
        (422, Some("subscription_required")) => "l'entreprise n'a plus d'abonnement actif".into(),
        (_, code) => {
            format!("plateforme {statut} {} {}", code.unwrap_or_default(), corps["message"].as_str().unwrap_or_default())
        }
    }
}

/// Ce qu'il faut pour ouvrir le logiciel d'une demande, sans aucun réglage de la personne.
#[derive(Debug, PartialEq)]
pub struct Logiciel {
    pub nom: String,
    pub ouvrir: Vec<String>,
    pub titre: String,
    /// Le modèle vierge à copier : Office l'ouvre comme un document de la tâche.
    pub extension: Option<&'static str>,
    pub attente: f64,
    pub processus: Option<String>,
}

/// Un lien `agent-formation://action?cle=valeur` ouvert depuis une page. Il peut venir de n'importe quel site : il ne
/// fait que proposer, la personne confirme toujours.
pub fn lire_lien(lien: &str) -> Result<(String, std::collections::HashMap<String, String>), String> {
    let reste = lien.strip_prefix("agent-formation://").ok_or("lien inconnu")?;
    let (action, requete) = reste.split_once('?').unwrap_or((reste, ""));
    let parametres =
        requete.split('&').filter_map(|p| p.split_once('=')).map(|(cle, valeur)| (cle.to_string(), decoder(valeur))).collect();
    Ok((action.trim_matches('/').to_string(), parametres))
}

/// Le décodage `%XX` et `+` d'une adresse, sans dépendance.
fn decoder(texte: &str) -> String {
    let b = texte.as_bytes();
    let (mut octets, mut i) = (Vec::new(), 0);
    while i < b.len() {
        let hex = (b[i] == b'%').then(|| texte.get(i + 1..i + 3)).flatten().and_then(|h| u8::from_str_radix(h, 16).ok());
        match (hex, b[i]) {
            (Some(o), _) => (octets.push(o), i += 3),
            (None, b'+') => (octets.push(b' '), i += 1),
            (None, o) => (octets.push(o), i += 1),
        };
    }
    String::from_utf8_lossy(&octets).into_owned()
}

/// Le coffre d'un site : un par hôte, comme le navigateur garde ses mots de passe.
pub fn cible_site(site: &str) -> String {
    format!("Agent-Formation/site/{}", site.to_lowercase())
}

/// L'hôte d'une adresse http ou https, ou rien.
pub fn site(url: &str) -> Option<String> {
    let reste = url.strip_prefix("https://").or_else(|| url.strip_prefix("http://"))?;
    let hote = reste.split(['/', '?', '#']).next()?.rsplit('@').next()?;
    (!hote.is_empty()).then(|| hote.to_lowercase())
}

/// Les actions interdites que la plateforme envoie avec la demande. Sans elles, celles du brief : jamais aucune.
pub fn interdits(demande: &Value) -> Vec<String> {
    let liste: Vec<String> = demande["forbidden_actions"]
        .as_array()
        .map(|l| l.iter().filter_map(|a| a.as_str()).map(str::trim).filter(|a| !a.is_empty()).map(String::from).collect())
        .unwrap_or_default();
    if liste.is_empty() { crate::claude::INTERDITS.map(String::from).to_vec() } else { liste }
}

/// Une application installée sur le poste : son nom, et de quoi la lancer par l'Explorateur (`shell:AppsFolder\…`,
/// un raccourci, ou un programme).
#[derive(Clone, Debug, PartialEq)]
pub struct Appli {
    pub nom: String,
    pub lancer: String,
}

/// En minuscules, sans accents ni ponctuation : « Sage 100 Comptabilité » et « sage 100 comptabilite » se valent.
fn mots(texte: &str) -> Vec<String> {
    let sans_accent: String = texte
        .to_lowercase()
        .chars()
        .map(|c| match c {
            'à' | 'â' | 'ä' | 'á' => 'a',
            'é' | 'è' | 'ê' | 'ë' => 'e',
            'î' | 'ï' | 'í' => 'i',
            'ô' | 'ö' | 'ó' => 'o',
            'ù' | 'û' | 'ü' | 'ú' => 'u',
            'ç' => 'c',
            c if c.is_alphanumeric() => c,
            _ => ' ',
        })
        .collect();
    sans_accent.split_whitespace().map(String::from).collect()
}

/// Le logiciel que le créateur a nommé, parmi ceux du poste. Le nom exact d'abord ; sinon celui qui contient tous
/// les mots demandés ; sinon le plus précis de ceux dont le nom tient dans la demande (« Sage 100 Comptabilité v9 »).
/// Plusieurs à égalité : on ne devine pas, on demande de préciser.
pub fn choisir<'a>(demande: &str, applis: &'a [Appli]) -> Result<&'a Appli, String> {
    let q = mots(demande);
    if q.is_empty() {
        return Err("le nom du logiciel est vide".into());
    }
    if let Some(a) = applis.iter().find(|a| mots(&a.nom) == q) {
        return Ok(a);
    }
    let contient = |gros: &[String], petit: &[String]| petit.iter().all(|m| gros.iter().any(|g| g == m || g.starts_with(m.as_str())));
    let mut retenus: Vec<&Appli> = applis.iter().filter(|a| contient(&mots(&a.nom), &q)).collect();
    if retenus.is_empty() {
        retenus = applis.iter().filter(|a| !mots(&a.nom).is_empty() && contient(&q, &mots(&a.nom))).collect();
        let plus_long = retenus.iter().map(|a| mots(&a.nom).len()).max().unwrap_or(0);
        retenus.retain(|a| mots(&a.nom).len() == plus_long);
    }
    retenus.dedup_by(|a, b| mots(&a.nom) == mots(&b.nom));
    match retenus.as_slice() {
        [une] => Ok(une),
        [] => Err(format!(
            "« {demande} » n'est pas installé sur ce poste : il n'est ni dans le menu Démarrer, ni sur le Bureau. \
             Donnez son emplacement sur le poste (C:\\…\\logiciel.exe), ou installez-le sur votre PC."
        )),
        plusieurs => {
            let noms: Vec<&str> = plusieurs.iter().take(5).map(|a| a.nom.as_str()).collect();
            Err(format!("Plusieurs logiciels du poste répondent à « {demande} » : {}. Précisez lequel.", noms.join(", ")))
        }
    }
}

/// `trouver` donne le chemin d'un exécutable installé, comme `poste::programme` ; `applications`, la liste de ce qui
/// est installé, comme `poste::applications`.
pub fn logiciel(
    demande: &Value,
    trouver: impl Fn(&str) -> Option<PathBuf>,
    applications: impl Fn() -> Vec<Appli>,
) -> Result<Logiciel, String> {
    let office = |nom: &str, exe: &str, extension, attente, processus: bool| -> Result<Logiciel, String> {
        let chemin = trouver(exe).ok_or_else(|| format!("{nom} n'est pas installé sur ce poste"))?;
        let mut ouvrir = vec![chemin.display().to_string()];
        if exe == "WINWORD.EXE" {
            ouvrir.push("/q".into());
        }
        Ok(Logiciel {
            nom: nom.into(),
            ouvrir,
            titre: NOM_DOCUMENT.to_lowercase(),
            extension: Some(extension),
            attente,
            processus: processus.then(|| exe.to_string()),
        })
    };
    match demande["software"].as_str().unwrap_or_default() {
        "word" => office("Word", "WINWORD.EXE", "docx", 2.5, false),
        "excel" => office("Excel", "EXCEL.EXE", "xlsx", 2.5, false),
        "powerpoint" => office("PowerPoint", "POWERPNT.EXE", "pptx", 2.5, false),
        "access" => office("Access", "MSACCESS.EXE", "accdb", 4.0, true),
        "web" => {
            let url = demande["url"].as_str().unwrap_or_default();
            // L'adresse part en argument du navigateur : rien d'autre qu'une page web, jamais une option.
            if !(url.starts_with("https://") || url.starts_with("http://")) || url.chars().any(char::is_whitespace) {
                return Err(format!("adresse refusée : {url}"));
            }
            let navigateur =
                ["chrome.exe", "msedge.exe"].into_iter().find_map(&trouver).ok_or("ni Chrome ni Edge sur ce poste")?;
            Ok(Logiciel {
                nom: "navigateur".into(),
                ouvrir: vec![navigateur.display().to_string(), "--new-window".into(), url.into()],
                titre: "google chrome|microsoft edge".into(),
                extension: None,
                attente: 6.0,
                processus: None,
            })
        }
        // Tout autre logiciel, nommé par le créateur ou donné par son emplacement (décidé le 10/11).
        "application" => {
            let nom = demande["application"].as_str().unwrap_or_default().trim();
            let chemin = PathBuf::from(nom);
            let (affiche, lancer) = if chemin.is_absolute() {
                let lisible = matches!(chemin.extension().and_then(|e| e.to_str()), Some("exe" | "lnk"));
                if !lisible || !chemin.is_file() {
                    return Err(format!("« {nom} » n'existe pas sur ce poste, ou n'est ni un programme ni un raccourci."));
                }
                (chemin.file_stem().unwrap_or_default().to_string_lossy().into_owned(), nom.to_string())
            } else {
                let applis = applications();
                let a = choisir(nom, &applis)?;
                (a.nom.clone(), a.lancer.clone())
            };
            // Par l'Explorateur, comme un double clic : il sait lancer une application du menu, un raccourci, un programme.
            Ok(Logiciel {
                nom: affiche.clone(),
                ouvrir: vec!["explorer.exe".into(), lancer],
                titre: affiche.to_lowercase(),
                extension: None,
                attente: 5.0,
                processus: None,
            })
        }
        autre => Err(format!("logiciel inconnu : {autre}")),
    }
}

/// Un document vierge créé une fois par Office lui-même, sur le poste : il porte ses réglages et sa langue.
pub fn vierge(dossier: &Path, extension: &str) -> Result<PathBuf, String> {
    let chemin = std::path::absolute(dossier.join(format!("tache.{extension}"))).map_err(|e| e.to_string())?;
    if chemin.is_file() {
        return Ok(chemin);
    }
    fs::create_dir_all(dossier).map_err(|e| e.to_string())?;
    let script = match extension {
        "docx" => {
            "$a = New-Object -ComObject Word.Application; $d = $a.Documents.Add(); $d.SaveAs2($env:AF_VIERGE, 16); $d.Close(); $a.Quit()"
        }
        "xlsx" => {
            "$a = New-Object -ComObject Excel.Application; $a.DisplayAlerts = $false; $c = $a.Workbooks.Add(); $c.SaveAs($env:AF_VIERGE, 51); $c.Close(); $a.Quit()"
        }
        "pptx" => {
            "$a = New-Object -ComObject PowerPoint.Application; $d = $a.Presentations.Add(0); $null = $d.Slides.Add(1, 1); $d.SaveAs($env:AF_VIERGE, 24); $d.Close(); $a.Quit()"
        }
        "accdb" => {
            "$a = New-Object -ComObject Access.Application; $a.NewCurrentDatabase($env:AF_VIERGE); $a.CloseCurrentDatabase(); $a.Quit()"
        }
        autre => return Err(format!("aucun modèle vierge pour .{autre}")),
    };
    let fin = Command::new("powershell.exe")
        .args(["-NoProfile", "-NonInteractive", "-Command", script])
        .env("AF_VIERGE", &chemin)
        .env_remove("ANTHROPIC_API_KEY")
        .output()
        .map_err(|e| e.to_string())?;
    if !chemin.is_file() {
        return Err(format!("document vierge .{extension} non créé : {}", String::from_utf8_lossy(&fin.stderr).trim()));
    }
    Ok(chemin)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::claude::tests::faux_serveur;

    fn installe(exe: &str) -> Option<PathBuf> {
        (exe != "chrome.exe").then(|| PathBuf::from(format!(r"C:\Prog\{exe}")))
    }

    fn applis() -> Vec<Appli> {
        let a = |nom: &str, lancer: &str| Appli { nom: nom.into(), lancer: lancer.into() };
        vec![
            a("Calculatrice", r"shell:AppsFolder\Microsoft.WindowsCalculator!App"),
            a("Sage 100 Comptabilité", r"shell:AppsFolder\Sage.Compta"),
            a("Sage 100 Gestion commerciale", r"shell:AppsFolder\Sage.Gecom"),
            a("Paie Silae", r"C:\Users\Public\Desktop\Paie Silae.lnk"),
        ]
    }

    #[test]
    fn n_importe_quel_logiciel_trouve_par_son_nom() {
        let nom = |q: &str| choisir(q, &applis()).map(|a| a.nom.clone());
        assert_eq!(nom("calculatrice").unwrap(), "Calculatrice");
        assert_eq!(nom("Sage 100 comptabilite").unwrap(), "Sage 100 Comptabilité", "sans accent ni majuscule");
        assert_eq!(nom("Sage gestion").unwrap(), "Sage 100 Gestion commerciale");
        assert_eq!(nom("la paie Silae").unwrap(), "Paie Silae", "un raccourci du Bureau, nommé dans une phrase");
        assert!(nom("Sage").unwrap_err().contains("Précisez"), "deux Sage : on ne devine pas");
        assert!(nom("Cegid").unwrap_err().contains("pas installé"));

        let demande = |q: &str| json!({"software": "application", "application": q});
        let l = logiciel(&demande("Sage gestion"), installe, applis).unwrap();
        assert_eq!(l.ouvrir, ["explorer.exe", r"shell:AppsFolder\Sage.Gecom"]);
        assert_eq!((l.nom.as_str(), l.titre.as_str(), l.extension), ("Sage 100 Gestion commerciale", "sage 100 gestion commerciale", None));
        assert!(logiciel(&demande(r"C:\absent\logiciel.exe"), installe, applis).unwrap_err().contains("n'existe pas"));
        let moi = std::env::current_exe().unwrap();
        let l = logiciel(&demande(&moi.display().to_string()), installe, applis).unwrap();
        assert_eq!(l.ouvrir[1], moi.display().to_string(), "un emplacement donné par le créateur");
    }

    #[test]
    fn logiciel_de_la_demande_sans_reglage() {
        let word = logiciel(&json!({"software": "word"}), installe, Vec::new).unwrap();
        assert_eq!(
            (word.ouvrir.as_slice(), word.titre.as_str(), word.extension),
            (&[r"C:\Prog\WINWORD.EXE".to_string(), "/q".into()][..], "document", Some("docx"))
        );
        let access = logiciel(&json!({"software": "access"}), installe, Vec::new).unwrap();
        assert_eq!(access.processus.as_deref(), Some("MSACCESS.EXE"));
        let web = logiciel(&json!({"software": "web", "url": "https://erp.test/factures"}), installe, Vec::new).unwrap();
        assert_eq!(web.ouvrir, [r"C:\Prog\msedge.exe", "--new-window", "https://erp.test/factures"], "Edge sans Chrome");
        assert!(web.extension.is_none());
    }

    #[test]
    fn lien_de_la_page_lu_et_decode() {
        let (action, p) = lire_lien("agent-formation://appairer/?adresse=http%3A%2F%2F127.0.0.1%3A8000&code=ABCD-EFGH").unwrap();
        assert_eq!(
            (action.as_str(), p["adresse"].as_str(), p["code"].as_str()),
            ("appairer", "http://127.0.0.1:8000", "ABCD-EFGH")
        );
        assert_eq!(lire_lien("agent-formation://identifiant?site=erp.test%3A8080").unwrap().1["site"], "erp.test:8080");
        assert_eq!(decoder("a+b%20c%zz%E2%82%AC%"), "a b c%zz€%", "un % mal formé reste tel quel");
        assert!(lire_lien("https://pirate.test/?code=x").is_err());
    }

    #[test]
    fn journal_en_direct_garde_ce_qui_n_est_pas_parti() {
        use crate::journal::{self, Evenement};
        let _v = journal::VERROU.lock().unwrap_or_else(|p| p.into_inner());
        journal::vider();
        journal::noter(Evenement { phase: "essai-direct", etape: 1, action: "key", decision: "fait", raison: "", duree_ms: 1, ecran: None });
        let (base, recues) = faux_serveur(vec![(503, "{}".into()), (200, "{}".into())]);
        let liaison = Liaison::nouvelle(&base, "jeton".into());
        assert!(liaison.envoyer_journal("e1").is_err(), "la plateforme ne répond pas");
        liaison.envoyer_journal("e1").unwrap();
        let recues = recues.lock().unwrap();
        assert_eq!(recues.len(), 2);
        assert!(recues[1].contains("essai-direct"), "le second envoi reprend ce que le premier n'a pas pu livrer");
        assert!(liaison.envoyer_journal("e1").is_ok(), "rien de nouveau, aucun appel");
    }

    #[test]
    fn apercus_envoyes_et_un_refus_ne_casse_rien() {
        let _v = crate::journal::VERROU.lock().unwrap_or_else(|p| p.into_inner());
        crate::journal::apercus();
        crate::journal::apercu(2, b"ancien".to_vec());
        crate::journal::apercu(2, b"PNG-2".to_vec());
        crate::journal::apercu(3, b"PNG-3".to_vec());
        let (base, recues) = faux_serveur(vec![(201, "{}".into()), (413, "{}".into())]);
        Liaison::nouvelle(&base, "jeton".into()).envoyer_apercus("e1");
        let recues = recues.lock().unwrap();
        assert_eq!(recues.len(), 2, "un seul aperçu par étape, le dernier");
        assert!(recues[0].starts_with("PUT /api/agent/runs/e1/previews/2") && recues[0].contains("image/png"));
        assert!(recues[0].contains("PNG-2") && !recues[0].contains("ancien"));
        assert!(crate::journal::apercus().is_empty(), "un refus n'est pas renvoyé");
    }

    #[test]
    fn hote_d_une_adresse() {
        assert_eq!(site("https://Erp.Exemple.test/factures?x=1").as_deref(), Some("erp.exemple.test"));
        assert_eq!(site("http://moi:pass@erp.test:8080/").as_deref(), Some("erp.test:8080"));
        assert_eq!(site("file:///C:/x"), None);
        assert_eq!(site("--remote-debugging-port=9222"), None);
        assert_eq!(cible_site("ERP.test"), "Agent-Formation/site/erp.test");
    }

    #[test]
    fn journal_par_paquets_de_cent() {
        let (base, recues) = faux_serveur(vec![(200, "{}".into()), (200, "{}".into())]);
        let evenements: Vec<Value> = (0..150).map(|i| json!({"step": i})).collect();
        Liaison::nouvelle(&base, "jeton".into()).journal("e1", &evenements).unwrap();
        let recues = recues.lock().unwrap();
        let tailles: Vec<usize> = recues
            .iter()
            .map(|r| {
                serde_json::from_str::<Value>(r.split_once("\r\n\r\n").unwrap().1).unwrap()["events"].as_array().unwrap().len()
            })
            .collect();
        assert_eq!(tailles, [100, 50]);
        assert!(recues[0].starts_with("POST /api/agent/runs/e1/events HTTP/1.1"));
    }

    #[test]
    fn interdits_de_l_entreprise_sinon_ceux_du_brief() {
        assert_eq!(interdits(&json!({"forbidden_actions": [" payer ", "", "supprimer"]})), ["payer", "supprimer"]);
        assert_eq!(interdits(&json!({"forbidden_actions": []})).len(), 4, "jamais aucun interdit");
        assert_eq!(interdits(&json!({})).len(), 4);
    }

    #[test]
    fn adresse_ou_logiciel_refuses() {
        for url in ["--remote-debugging-port=9222", "file:///C:/Windows", "https://a.test --x", ""] {
            assert!(logiciel(&json!({"software": "web", "url": url}), installe, Vec::new).is_err(), "{url}");
        }
        assert!(logiciel(&json!({"software": "paint"}), installe, Vec::new).is_err());
        assert!(logiciel(&json!({"software": "word"}), |_| None, Vec::new).unwrap_err().contains("pas installé"));
    }

    #[test]
    fn appairage_puis_demandes_et_executions() {
        let (base, recues) = faux_serveur(vec![
            (201, json!({"token": "jeton", "workstation": {"name": "Poste compta"}}).to_string()),
            (204, String::new()),
            (409, json!({"code": "request_not_available"}).to_string()),
            (200, json!({"id": "r1"}).to_string()),
            (200, "{}".into()),
            (401, "{}".into()),
        ]);
        let (jeton, poste) = Liaison::appairer(&format!("{base}/"), "ABCD-EFGH").unwrap();
        assert_eq!((jeton.as_str(), &poste["name"]), ("jeton", &json!("Poste compta")));
        let l = Liaison::nouvelle(&base, jeton);
        assert!(l.suivante().unwrap().is_none());
        assert!(l.demarrer("d1").unwrap().is_none(), "prise par un autre poste");
        l.proposer("e1", &json!({"etapes": []})).unwrap();
        l.finir("e1", "failed", Some(&"é".repeat(300))).unwrap();
        assert!(l.poste().unwrap_err().contains("appairez"));
        let recues = recues.lock().unwrap();
        let lignes: Vec<&str> = recues.iter().map(|r| r.lines().next().unwrap()).collect();
        assert_eq!(
            lignes,
            [
                "POST /api/agent/pair HTTP/1.1",
                "GET /api/agent/requests/next HTTP/1.1",
                "POST /api/agent/runs HTTP/1.1",
                "PUT /api/agent/runs/e1/scenario HTTP/1.1",
                "PATCH /api/agent/runs/e1 HTTP/1.1",
                "GET /api/agent/workstation HTTP/1.1",
            ]
        );
        assert!(recues[1].to_lowercase().contains("authorization: bearer jeton"));
        assert!(recues[4].contains(&format!("\"reason\":\"{}\",", "é".repeat(250))), "500 octets au plus");
        assert!(recues[4].ends_with(r#""status":"failed"}"#));
    }

    /// Lance Office sans fenêtre : à la main seulement, `cargo test vierges -- --ignored`.
    #[test]
    #[ignore]
    fn vierges_par_office() {
        let dossier = std::env::temp_dir().join(format!("af-vierges-{}", std::process::id()));
        for extension in ["docx", "xlsx", "pptx", "accdb"] {
            let chemin = vierge(&dossier, extension).unwrap();
            assert!(fs::metadata(&chemin).unwrap().len() > 1000, "{extension}");
            assert_eq!(vierge(&dossier, extension).unwrap(), chemin, "créé une seule fois");
        }
        let _ = fs::remove_dir_all(&dossier);
    }

    #[test]
    fn code_refuse_dit_quoi_faire() {
        let (base, _) = faux_serveur(vec![(404, json!({"code": "pairing_code_invalid"}).to_string())]);
        assert!(Liaison::appairer(&base, "X").unwrap_err().contains("page Postes"));
    }

    #[test]
    fn backoff_reconnexion_borne_a_trente_secondes() {
        assert_eq!(backoff_reconnexion_secs(0), 0);
        assert_eq!(backoff_reconnexion_secs(1), 1);
        assert_eq!(backoff_reconnexion_secs(2), 2);
        assert_eq!(backoff_reconnexion_secs(3), 4);
        assert_eq!(backoff_reconnexion_secs(4), 8);
        assert_eq!(backoff_reconnexion_secs(5), 16);
        assert_eq!(backoff_reconnexion_secs(6), 30);
        assert_eq!(backoff_reconnexion_secs(12), 30);
    }

    #[test]
    fn sse_recoit_demande_et_reprise_c18() {
        let trame_demande = "retry: 2000\n\n: ping\n\nevent: request\ndata: {\"id\":\"req-1\",\"title\":\"Facture\"}\n\n".to_string();
        let trame_reprise = "event: resume\ndata: {\"run_id\":\"run-1\",\"action\":\"resume\",\"response\":\"482910\",\"resume_from_step\":3}\n\n".to_string();
        let (base, recues) = faux_serveur(vec![(200, trame_demande), (200, trame_reprise), (200, ": ping\n\n".into())]);
        let l = Liaison::nouvelle(&base, "jeton".into());

        assert_eq!(l.ecouter_flux(5, None).unwrap(), EvenementFlux::Demande(json!({"id": "req-1", "title": "Facture"})));
        assert_eq!(
            l.ecouter_flux(5, Some("run-1")).unwrap(),
            EvenementFlux::Reprise {
                run_id: "run-1".into(),
                action: "resume".into(),
                response: Some("482910".into()),
                resume_from_step: Some(3),
            }
        );
        assert_eq!(l.ecouter_flux(5, None).unwrap(), EvenementFlux::FinFlux);
        let recues = recues.lock().unwrap();
        assert!(recues[0].starts_with("GET /api/agent/stream?wait=5 HTTP/1.1"));
        assert!(recues[1].starts_with("GET /api/agent/stream?wait=5&run_id=run-1 HTTP/1.1"));
    }

    #[test]
    fn pause_et_sondage_c18() {
        let (base, recues) = faux_serveur(vec![
            (200, json!({"run_id": "r1", "status": "needs_code"}).to_string()),
            (200, json!({"state": "resumed", "response": "123456", "resume_from_step": 4}).to_string()),
        ]);
        let l = Liaison::nouvelle(&base, "jeton".into());
        let p = l.mettre_en_pause("r1", "needs_code", "Saisir le code SMS", 4, Some("Connexion ERP"), None).unwrap();
        assert_eq!(p["status"], "needs_code");
        let etat = l.etat_pause("r1").unwrap();
        assert_eq!(etat["state"], "resumed");
        assert_eq!(etat["resume_from_step"], 4);
        let recues = recues.lock().unwrap();
        assert!(recues[0].starts_with("POST /api/agent/runs/r1/pause HTTP/1.1"));
        assert!(recues[1].starts_with("GET /api/agent/runs/r1/pause HTTP/1.1"));
    }
}
