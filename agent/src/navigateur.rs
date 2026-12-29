//! Le navigateur de l'agent, piloté de l'intérieur (Chrome DevTools Protocol), derrière les autres fenêtres :
//! la personne garde son poste pendant un tuto web (décidé le 10/11). Aucune entrée réelle ne part : ni la
//! souris, ni le clavier, ni le focus. Le curseur de la vidéo est redessiné par OpenScreen (`setPointerTrack`).
use std::cell::Cell;
use std::fs;
use std::io::{self, Read, Write};
use std::net::TcpStream;
use std::path::{Path, PathBuf};
use std::process::{Child, Command};
use std::time::{Duration, Instant};

use base64::Engine;
use serde_json::{Value, json};
use windows_sys::Win32::Foundation::*;
use windows_sys::Win32::UI::WindowsAndMessaging::*;

use crate::ecran::Image;
use crate::gestes::{Arret, Bouton, Echec, Fenetre, R, banc};
use crate::rejeu::Tache;

/// Jamais en veille quand la fenêtre est cachée : la page continue de se dessiner pour la vidéo et pour le regard.
const DRAPEAUX: [&str; 9] = [
    // Une extension que Windows ajoute à tout profil ouvre son onglet d'accueil devant la page : le clic attend (28/12).
    "--disable-extensions",
    "--remote-debugging-port=0",
    "--disable-backgrounding-occluded-windows",
    "--disable-renderer-backgrounding",
    "--disable-background-timer-throttling",
    "--disable-features=CalculateNativeWinOcclusion",
    "--hide-crash-restore-bubble",
    "--no-first-run",
    "--no-default-browser-check",
];
const DELAI_CDP: Duration = Duration::from_secs(30);

/// Posé dans chaque page avant ses propres scripts (chantier 4 du lot 5) : un nouvel onglet s'ouvre dans le même,
/// que le film, le regard et l'agent suivent ; l'impression ne part jamais, ni vers une imprimante ni en PDF.
const SCRIPT_PAGE: &str = r#"(() => {
  const ici = (u) => { if (u) { location.href = new URL(String(u), location.href).href; } return window; };
  window.open = (u) => ici(u);
  const meme = (e) => { const c = e.target && e.target.closest && e.target.closest('a[target], form[target]'); if (c && c.target !== '_self') { c.target = '_self'; } };
  document.addEventListener('click', meme, true);
  document.addEventListener('submit', meme, true);
  window.print = () => {};
})();"#;
const DOUBLE_CLIC: f64 = 0.5;

/// Chrome ou Edge, dans le profil de l'agent : lui seul se pilote en arrière-plan.
pub fn profil(ouvrir: &[String]) -> Option<PathBuf> {
    let exe = Path::new(ouvrir.first()?).file_stem()?.to_string_lossy().to_lowercase();
    if !matches!(exe.as_str(), "chrome" | "msedge") {
        return None;
    }
    ouvrir.iter().find_map(|a| a.strip_prefix("--user-data-dir=")).map(PathBuf::from)
}

// --- Un client WebSocket minimal, en clair vers 127.0.0.1 seulement : le port de débogage de notre navigateur.
struct Ws(TcpStream);

impl Ws {
    fn connecter(url: &str) -> io::Result<Self> {
        let reste = url.strip_prefix("ws://127.0.0.1:").ok_or_else(|| io::Error::other(format!("adresse refusée : {url}")))?;
        let (port, chemin) = reste.split_once('/').ok_or_else(|| io::Error::other("adresse sans chemin"))?;
        let mut flux = TcpStream::connect(("127.0.0.1", port.parse::<u16>().map_err(io::Error::other)?))?;
        flux.set_read_timeout(Some(DELAI_CDP))?;
        write!(
            flux,
            "GET /{chemin} HTTP/1.1\r\nHost: 127.0.0.1:{port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\
             Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n"
        )?;
        let mut entete = Vec::new();
        let mut octet = [0u8];
        while !entete.ends_with(b"\r\n\r\n") {
            flux.read_exact(&mut octet)?;
            entete.push(octet[0]);
            if entete.len() > 8192 {
                return Err(io::Error::other("réponse trop longue"));
            }
        }
        if !entete.starts_with(b"HTTP/1.1 101") {
            return Err(io::Error::other(String::from_utf8_lossy(&entete).lines().next().unwrap_or("").to_string()));
        }
        Ok(Self(flux))
    }

    fn envoyer(&mut self, texte: &str) -> io::Result<()> {
        self.trame(0x1, texte.as_bytes())
    }

    /// Le client masque toujours ses trames (RFC 6455, 5.3).
    fn trame(&mut self, code: u8, donnees: &[u8]) -> io::Result<()> {
        let mut t = vec![0x80 | code];
        match donnees.len() {
            n if n < 126 => t.push(0x80 | n as u8),
            n if n <= 0xFFFF => {
                t.push(0x80 | 126);
                t.extend((n as u16).to_be_bytes());
            }
            n => {
                t.push(0x80 | 127);
                t.extend((n as u64).to_be_bytes());
            }
        }
        let masque = fastrand::u32(..).to_be_bytes();
        t.extend(masque);
        t.extend(donnees.iter().enumerate().map(|(i, o)| o ^ masque[i % 4]));
        self.0.write_all(&t)
    }

    fn recevoir(&mut self) -> io::Result<String> {
        let mut message = Vec::new();
        loop {
            let mut tete = [0u8; 2];
            self.0.read_exact(&mut tete)?;
            let (fin, code) = (tete[0] & 0x80 != 0, tete[0] & 0x0F);
            let n = match tete[1] & 0x7F {
                126 => {
                    let mut l = [0u8; 2];
                    self.0.read_exact(&mut l)?;
                    u16::from_be_bytes(l) as usize
                }
                127 => {
                    let mut l = [0u8; 8];
                    self.0.read_exact(&mut l)?;
                    u64::from_be_bytes(l) as usize
                }
                n => n as usize,
            };
            if n > 256 * 1024 * 1024 {
                return Err(io::Error::other("message trop long"));
            }
            let mut donnees = vec![0u8; n];
            self.0.read_exact(&mut donnees)?;
            match code {
                0x8 => return Err(io::Error::other("le navigateur a fermé la connexion")),
                0x9 => self.trame(0xA, &donnees)?,
                0xA => {}
                _ => {
                    message.extend(donnees);
                    if fin {
                        return String::from_utf8(message).map_err(io::Error::other);
                    }
                }
            }
        }
    }
}

struct Cdp {
    ws: Ws,
    n: u64,
    /// Ce que le navigateur a fait de lui-même : une boîte de dialogue acceptée, pour le journal.
    notes: Vec<String>,
    /// Le fichier d'exemple de la demande : le seul qu'une page reçoit quand elle demande un fichier.
    fichier: Option<String>,
}

impl Cdp {
    /// Une commande et sa réponse. Une boîte de dialogue ouverte entre-temps bloquerait la page, et la réponse avec
    /// elle : elle est acceptée sur-le-champ, et notée. Les autres événements sont ignorés.
    fn appeler(&mut self, methode: &str, params: Value) -> Result<Value, String> {
        self.n += 1;
        let id = self.n;
        let erreur = |e: io::Error| format!("{methode} : {e}");
        self.ws.envoyer(&json!({"id": id, "method": methode, "params": params}).to_string()).map_err(erreur)?;
        loop {
            let lu: Value = serde_json::from_str(&self.ws.recevoir().map_err(erreur)?).map_err(|e| format!("{methode} : {e}"))?;
            if lu["method"] == "Page.javascriptDialogOpening" {
                self.accepter(&lu["params"]).map_err(erreur)?;
                continue;
            }
            if lu["method"] == "Page.fileChooserOpened" {
                self.choisir(&lu["params"]).map_err(erreur)?;
                continue;
            }
            if lu["id"].as_u64() == Some(id) {
                return match lu.get("error") {
                    Some(e) => Err(format!("{methode} : {}", e["message"].as_str().unwrap_or("refusé"))),
                    None => Ok(lu["result"].clone()),
                };
            }
        }
    }

    /// Une page demande un fichier (décision du 11/11) : elle reçoit le fichier d'exemple joint à la demande, et aucun
    /// autre. Sans fichier joint, rien n'est choisi, et le journal le dit : jamais un fichier du poste au hasard.
    fn choisir(&mut self, demande: &Value) -> io::Result<()> {
        let Some(fichier) = self.fichier.clone() else {
            self.notes.push("choix d'un fichier refusé : aucun fichier d'exemple joint à la demande".into());
            return Ok(());
        };
        self.n += 1;
        let params = json!({"files": [fichier], "backendNodeId": demande["backendNodeId"]});
        self.ws.envoyer(&json!({"id": self.n, "method": "DOM.setFileInputFiles", "params": params}).to_string())?;
        let nom = Path::new(&fichier).file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_default();
        self.notes.push(format!("fichier d'exemple choisi : {nom}"));
        Ok(())
    }

    /// Alerte, confirmation, saisie ou « quitter la page ? » : le geste qui l'a ouverte a déjà passé la garde, avant
    /// d'être fait. Accepter est donc ce que le geste voulait ; une saisie garde sa valeur proposée.
    fn accepter(&mut self, dialogue: &Value) -> io::Result<()> {
        self.n += 1;
        let texte = dialogue["defaultPrompt"].as_str().unwrap_or("");
        let reponse = json!({"id": self.n, "method": "Page.handleJavaScriptDialog", "params": {"accept": true, "promptText": texte}});
        self.ws.envoyer(&reponse.to_string())?;
        let message: String = dialogue["message"].as_str().unwrap_or("").chars().take(200).collect();
        self.notes.push(format!("{} acceptée : {message}", dialogue["type"].as_str().unwrap_or("boîte")));
        Ok(())
    }
}

/// La page, vue de l'intérieur : sa taille en pixels de l'écran, et ce qui la sépare du bord de la fenêtre.
#[derive(Clone, Copy, Debug, PartialEq)]
struct Cadre {
    dpr: f64,
    bord: f64,
    haut: f64,
    large: f64,
    hauteur: f64,
    interieur: (f64, f64),
}

impl Cadre {
    fn lire(v: &Value) -> Option<Self> {
        let n = |i: usize| v.get(i)?.as_f64();
        let (dpr, ow, oh, iw, ih) = (n(0)?.max(0.5), n(1)?, n(2)?, n(3)?, n(4)?);
        let bord = ((ow - iw) / 2.0).max(0.0);
        Some(Self { dpr, bord, haut: (oh - ih - bord).max(0.0), large: ow.max(1.0), hauteur: oh.max(1.0), interieur: (iw, ih) })
    }

    /// Un point de la page, en pixels de l'écran, en fractions de la fenêtre filmée (la formule de `setPointerTrack`).
    fn fraction(&self, (x, y): (i32, i32)) -> (f64, f64) {
        let (cx, cy) = (x as f64 / self.dpr, y as f64 / self.dpr);
        (((self.bord + cx) / self.large).clamp(0.0, 1.0), ((self.haut + cy) / self.hauteur).clamp(0.0, 1.0))
    }
}

/// Le nom et le code d'une touche, pour une page qui lit `key` plutôt que le code Windows.
fn nom_touche(vk: u16) -> (&'static str, &'static str) {
    match vk {
        0x0D => ("Enter", "Enter"),
        0x09 => ("Tab", "Tab"),
        0x1B => ("Escape", "Escape"),
        0x08 => ("Backspace", "Backspace"),
        0x2E => ("Delete", "Delete"),
        0x24 => ("Home", "Home"),
        0x23 => ("End", "End"),
        0x21 => ("PageUp", "PageUp"),
        0x22 => ("PageDown", "PageDown"),
        0x25 => ("ArrowLeft", "ArrowLeft"),
        0x26 => ("ArrowUp", "ArrowUp"),
        0x27 => ("ArrowRight", "ArrowRight"),
        0x28 => ("ArrowDown", "ArrowDown"),
        0x20 => (" ", "Space"),
        0x11 => ("Control", "ControlLeft"),
        0x10 => ("Shift", "ShiftLeft"),
        0x12 => ("Alt", "AltLeft"),
        _ => ("", ""),
    }
}

/// Un raccourci d'édition ne passe pas par la page : Chrome veut la commande elle-même.
fn commande(vk: u16) -> Option<&'static str> {
    Some(match vk {
        0x41 => "selectAll",
        0x43 => "copy",
        0x56 => "paste",
        0x58 => "cut",
        0x5A => "undo",
        0x59 => "redo",
        _ => return None,
    })
}

pub struct Navigateur {
    arret: Arret,
    processus: Child,
    cdp: Cdp,
    hwnd: isize,
    cadre: Cadre,
    position: (i32, i32),
    /// Ctrl, Maj, Alt enfoncés, au format de CDP (Alt 1, Ctrl 2, Maj 8).
    modificateurs: u32,
    /// Le dernier appui : un deuxième au même endroit, vite, est un double clic.
    appui: Option<(f64, (i32, i32), u32)>,
    surrogat: Option<u16>,
    /// Une commande a échoué depuis le dernier `devant` : le geste en cours n'a pas abouti.
    perdu: Cell<Option<String>>,
    /// Le chemin du curseur pour la vidéo : instant (ms epoch), fractions de la fenêtre, clic.
    pointeur: Vec<Value>,
    /// Le halo autour de la fenêtre, la pastille du geste et « Arrêter », comme Claude dans Chrome.
    _habillage: Option<crate::habillage::Habillage>,
}

impl Navigateur {
    /// Lance le navigateur de l'agent, le pose derrière les autres fenêtres et rend le focus à la personne.
    pub fn ouvrir(arret: Arret, tache: &Tache, profil: &Path) -> R<(Self, Fenetre)> {
        let devant = unsafe { GetForegroundWindow() } as isize;
        let actif = profil.join("DevToolsActivePort");
        let _ = fs::remove_file(&actif);
        let processus = Command::new(&tache.ouvrir[0])
            .args(DRAPEAUX)
            .args(&tache.ouvrir[1..])
            .env_remove("ANTHROPIC_API_KEY")
            .spawn()
            .map_err(banc)?;
        let pid = processus.id();
        let fin = Instant::now() + Duration::from_secs(45);
        let (port, hwnd) = loop {
            arret.pause(0.3)?;
            let port = fs::read_to_string(&actif).ok().and_then(|t| t.lines().next()?.trim().parse::<u16>().ok());
            let fenetre = crate::poste::fenetres().into_iter().find(|f| f.2 == pid && !f.1.is_empty()).map(|f| f.0);
            if let (Some(port), Some(hwnd)) = (port, fenetre) {
                break (port, hwnd);
            }
            if Instant::now() > fin {
                // Le profil était déjà ouvert : Chrome a passé la main à cette fenêtre, sans port de débogage.
                return Err(Echec::Banc(
                    "le navigateur de l'agent ne s'ouvre pas en arrière-plan : fermez sa fenêtre, puis relancez".into(),
                ));
            }
        };
        derriere(hwnd, devant);
        let pages: Value = ureq::get(&format!("http://127.0.0.1:{port}/json/list"))
            .call()
            .and_then(|mut r| r.body_mut().read_to_string())
            .map_err(|e| Echec::Relance(format!("DevTools : {e}")))
            .and_then(|t| serde_json::from_str(&t).map_err(|e| Echec::Relance(format!("DevTools : {e}"))))?;
        let page = pages
            .as_array()
            .and_then(|l| l.iter().find(|t| t["type"] == "page" && !t["url"].as_str().unwrap_or("").starts_with("devtools:")))
            .and_then(|t| t["webSocketDebuggerUrl"].as_str())
            .ok_or_else(|| Echec::Relance("aucune page dans le navigateur de l'agent".into()))?;
        let ws = Ws::connecter(page).map_err(|e| Echec::Relance(format!("DevTools : {e}")))?;
        let mut n = Self {
            arret: arret.clone(),
            processus,
            cdp: Cdp { ws, n: 0, notes: Vec::new(), fichier: tache.fichier.as_ref().map(|f| f.to_string_lossy().into_owned()) },
            hwnd,
            cadre: Cadre { dpr: 1.0, bord: 0.0, haut: 0.0, large: 1.0, hauteur: 1.0, interieur: (1.0, 1.0) },
            position: (0, 0),
            modificateurs: 0,
            appui: None,
            surrogat: None,
            perdu: Cell::new(None),
            pointeur: Vec::new(),
            // Sans habillage, le navigateur marche quand même : il est caché, et ne gêne personne.
            _habillage: crate::habillage::Habillage::montrer(arret.clone(), crate::habillage::Portee::Fenetre(hwnd)).ok(),
        };
        n.preparer(profil)?;
        arret.pause(tache.attente)?; // Un écran d'accueil ne doit pas servir de référence.
        n.mesurer()?;
        Ok((n, Fenetre { hwnd, pid }))
    }

    /// Les boîtes de dialogue signalées, le script de chaque page, et les téléchargements dans le dossier de l'agent.
    fn preparer(&mut self, profil: &Path) -> R<()> {
        let cdp = &mut self.cdp;
        cdp.appeler("Page.enable", json!({})).map_err(Echec::Relance)?;
        // Jamais la boîte de Windows : elle s'ouvrirait devant la personne. La page reçoit le fichier d'exemple.
        cdp.appeler("Page.setInterceptFileChooserDialog", json!({"enabled": true})).map_err(Echec::Relance)?;
        cdp.appeler("Page.addScriptToEvaluateOnNewDocument", json!({"source": SCRIPT_PAGE})).map_err(Echec::Relance)?;
        cdp.appeler("Runtime.evaluate", json!({"expression": SCRIPT_PAGE})).map_err(Echec::Relance)?;
        let dossier = profil.join("Téléchargements");
        let _ = fs::create_dir_all(&dossier);
        // ponytail: l'API de la page, encore servie par Chrome ; Browser.setDownloadBehavior demande la session du navigateur.
        let _ = cdp.appeler("Page.setDownloadBehavior", json!({"behavior": "allow", "downloadPath": dossier.to_string_lossy()}));
        Ok(())
    }

    /// Les boîtes de dialogue acceptées depuis la dernière lecture.
    pub fn notes(&mut self) -> Vec<String> {
        std::mem::take(&mut self.cdp.notes)
    }

    fn mesurer(&mut self) -> R<()> {
        let v = self
            .cdp
            .appeler("Runtime.evaluate", json!({"expression": "[devicePixelRatio, outerWidth, outerHeight, innerWidth, innerHeight]", "returnByValue": true}))
            .map_err(Echec::Relance)?;
        self.cadre = Cadre::lire(&v["result"]["value"]).ok_or_else(|| Echec::Relance("taille de la page illisible".into()))?;
        Ok(())
    }

    /// Une entrée qui ne rend rien : son échec est retenu, et le prochain `devant` le dit.
    fn envoyer(&mut self, methode: &str, params: Value) {
        if let Err(e) = self.cdp.appeler(methode, params) {
            self.perdu.set(Some(e));
        }
    }

    /// Un point de la page, à l'écran : pour la pastille du geste, qui suit ce curseur que la souris ne suit pas.
    fn a_l_ecran(&self, p: (i32, i32)) -> Option<(i32, i32)> {
        let mut r: RECT = unsafe { std::mem::zeroed() };
        (unsafe { GetWindowRect(self.hwnd as HWND, &mut r) } != 0).then(|| {
            let (cx, cy) = self.css(p);
            let d = self.cadre.dpr;
            (r.left + ((self.cadre.bord + cx) * d) as i32, r.top + ((self.cadre.haut + cy) * d) as i32)
        })
    }

    fn css(&self, (x, y): (i32, i32)) -> (f64, f64) {
        (x as f64 / self.cadre.dpr, y as f64 / self.cadre.dpr)
    }

    fn noter(&mut self, clic: bool) {
        let (x, y) = self.cadre.fraction(self.position);
        let mut point = json!({"at": (crate::gestes::horloge() * 1000.0).round(), "x": x, "y": y});
        if clic {
            point["click"] = json!(true);
        }
        self.pointeur.push(point);
    }

    pub fn pointeur(&mut self) -> Vec<Value> {
        std::mem::take(&mut self.pointeur)
    }

    pub fn taille(&self) -> (i32, i32) {
        let (w, h) = self.cadre.interieur;
        ((w * self.cadre.dpr).round() as i32, (h * self.cadre.dpr).round() as i32)
    }

    pub fn position(&self) -> (i32, i32) {
        self.position
    }

    pub fn deplacer(&mut self, x: i32, y: i32) {
        self.position = (x, y);
        if let Some(p) = self.a_l_ecran((x, y)) {
            crate::habillage::pointe(p);
        }
        let (cx, cy) = self.css((x, y));
        self.envoyer(
            "Input.dispatchMouseEvent",
            json!({"type": "mouseMoved", "x": cx, "y": cy, "modifiers": self.modificateurs}),
        );
    }

    pub fn bouton(&mut self, bouton: Bouton, bas: bool) {
        let (cx, cy) = self.css(self.position);
        let maintenant = crate::gestes::horloge();
        let nombre = match (bas, self.appui) {
            (true, Some((t, p, n))) if p == self.position && maintenant - t < DOUBLE_CLIC => n + 1,
            (true, _) => 1,
            (false, appui) => appui.map_or(1, |a| a.2),
        };
        if bas {
            self.appui = Some((maintenant, self.position, nombre));
            self.noter(true);
            crate::habillage::geste(crate::habillage::nom_clic(bouton == Bouton::Droit, nombre));
        }
        let genre = if bas { "mousePressed" } else { "mouseReleased" };
        let nom = if bouton == Bouton::Droit { "right" } else { "left" };
        let params =
            json!({"type": genre, "x": cx, "y": cy, "button": nom, "clickCount": nombre, "modifiers": self.modificateurs});
        self.envoyer("Input.dispatchMouseEvent", params);
    }

    pub fn touche(&mut self, vk: u16, bas: bool) {
        let bit = match vk {
            0x12 => 1,
            0x11 => 2,
            0x10 => 8,
            _ => 0,
        };
        if bas {
            self.modificateurs |= bit;
        } else {
            self.modificateurs &= !bit;
        }
        let (key, code) = match nom_touche(vk) {
            ("", _) if (0x30..=0x5A).contains(&vk) => {
                let c = char::from(vk as u8).to_ascii_lowercase();
                self.lettre(vk, c, bas);
                return;
            }
            k => k,
        };
        if bas && bit == 0 {
            crate::habillage::geste("Touche");
        }
        let mut params = json!({"type": if bas { "rawKeyDown" } else { "keyUp" }, "windowsVirtualKeyCode": vk, "key": key, "code": code, "modifiers": self.modificateurs});
        self.envoyer("Input.dispatchKeyEvent", params.clone());
        // Entrée valide un formulaire par son caractère, comme au clavier.
        if bas && vk == 0x0D {
            params["type"] = json!("char");
            params["text"] = json!("\r");
            self.envoyer("Input.dispatchKeyEvent", params);
        }
    }

    /// Une lettre dans un raccourci (Ctrl+A) : la commande d'édition passe avec la touche.
    fn lettre(&mut self, vk: u16, c: char, bas: bool) {
        let code = if c.is_ascii_digit() { format!("Digit{c}") } else { format!("Key{}", c.to_ascii_uppercase()) };
        let mut params = json!({"type": if bas { "rawKeyDown" } else { "keyUp" }, "windowsVirtualKeyCode": vk, "key": c.to_string(), "code": code, "modifiers": self.modificateurs});
        if let (true, Some(commande)) = (bas && self.modificateurs & 2 != 0, commande(vk)) {
            params["commands"] = json!([commande]);
        }
        self.envoyer("Input.dispatchKeyEvent", params);
    }

    pub fn unicode(&mut self, unite: u16, haut: bool) {
        if haut {
            return;
        }
        let texte = match (self.surrogat.take(), unite) {
            (None, 0xD800..=0xDBFF) => {
                self.surrogat = Some(unite);
                return;
            }
            (Some(h), _) => String::from_utf16_lossy(&[h, unite]),
            (None, _) => String::from_utf16_lossy(&[unite]),
        };
        crate::habillage::geste("Saisie");
        self.envoyer("Input.insertText", json!({"text": texte}));
    }

    pub fn molette(&mut self, crans: i32, horizontale: bool) {
        let (cx, cy) = self.css(self.position);
        let (dx, dy) = if horizontale { (crans * 100, 0) } else { (0, -crans * 100) };
        self.noter(false);
        crate::habillage::geste("Défilement");
        self.envoyer("Input.dispatchMouseEvent", json!({"type": "mouseWheel", "x": cx, "y": cy, "deltaX": dx, "deltaY": dy}));
    }

    pub fn vk_de(&self, car: char) -> u16 {
        if car.is_ascii_alphanumeric() { car.to_ascii_uppercase() as u16 } else { 0 }
    }

    /// Le focus ne compte pas ici : seule une commande perdue, ou un navigateur fermé, arrête le geste.
    pub fn devant(&mut self) -> R<()> {
        match self.perdu.take() {
            Some(e) => Err(Echec::Relance(format!("navigateur de l'agent : {e}"))),
            None if unsafe { IsWindow(self.hwnd as HWND) } == 0 => Err(Echec::Relance("navigateur de l'agent fermé".into())),
            None => Ok(()),
        }
    }

    pub fn capture(&mut self) -> R<Image> {
        self.arret.garde()?;
        self.mesurer()?;
        let v = self.cdp.appeler("Page.captureScreenshot", json!({"format": "png"})).map_err(Echec::Relance)?;
        let png = base64::engine::general_purpose::STANDARD.decode(v["data"].as_str().unwrap_or("")).map_err(banc)?;
        lire_png(&png)
    }

    pub fn fermer(mut self) -> R<()> {
        let _ = self.cdp.appeler("Browser.close", json!({}));
        let fin = Instant::now() + Duration::from_secs(5);
        while Instant::now() < fin {
            if let Ok(Some(_)) = self.processus.try_wait() {
                return Ok(());
            }
            self.arret.pause(0.1)?;
        }
        let _ = self.processus.kill();
        Ok(())
    }
}

/// Derrière toutes les fenêtres, à la taille de l'écran utile, sans jamais l'activer ; puis le focus revient.
fn derriere(hwnd: isize, devant: isize) {
    unsafe {
        let mut zone: RECT = std::mem::zeroed();
        SystemParametersInfoW(SPI_GETWORKAREA, 0, (&mut zone as *mut RECT).cast(), 0);
        ShowWindow(hwnd as HWND, SW_SHOWNOACTIVATE);
        let (w, h) = (zone.right - zone.left, zone.bottom - zone.top);
        SetWindowPos(hwnd as HWND, HWND_BOTTOM, zone.left, zone.top, w, h, SWP_NOACTIVATE);
        if devant != 0 && devant != hwnd && GetForegroundWindow() as isize == hwnd {
            SetForegroundWindow(devant as HWND);
        }
    }
}

fn lire_png(octets: &[u8]) -> R<Image> {
    let mut d = png::Decoder::new(io::Cursor::new(octets));
    d.set_transformations(png::Transformations::normalize_to_color8());
    let mut lu = d.read_info().map_err(banc)?;
    let mut tampon = vec![0; lu.output_buffer_size().ok_or_else(|| banc("image trop grande"))?];
    let info = lu.next_frame(&mut tampon).map_err(banc)?;
    let pas = info.color_type.samples();
    let rgb = tampon[..info.buffer_size()].chunks(pas).flat_map(|p| [p[0], p[1 % pas], p[2 % pas]]).collect();
    Ok(Image { w: info.width as usize, h: info.height as usize, rgb })
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::net::TcpListener;
    use std::thread;

    #[test]
    fn seul_le_navigateur_de_l_agent_passe_en_arriere_plan() {
        let a = |s: &[&str]| s.iter().map(|x| x.to_string()).collect::<Vec<_>>();
        let profil_agent = profil(&a(&[r"C:\Chrome\chrome.exe", r"--user-data-dir=C:\A\chrome", "https://site"]));
        assert_eq!(profil_agent, Some(PathBuf::from(r"C:\A\chrome")));
        assert!(profil(&a(&[r"C:\Edge\msedge.exe", r"--user-data-dir=C:\A\edge"])).is_some());
        assert_eq!(profil(&a(&[r"C:\Chrome\chrome.exe", "https://site"])), None, "sans profil à l'agent : la vraie souris");
        assert_eq!(profil(&a(&[r"C:\Office\WINWORD.EXE", r"--user-data-dir=C:\A"])), None, "Word reste au premier plan");
    }

    #[test]
    fn un_point_de_la_page_en_fractions_de_la_fenetre() {
        // 1280×860 dehors, 1264×740 dedans : 8 de bord, 112 de barre en haut ; écran à 150 %.
        let c = Cadre::lire(&json!([1.5, 1280, 860, 1264, 740])).unwrap();
        assert_eq!((c.bord, c.haut), (8.0, 112.0));
        let (x, y) = c.fraction((300, 150)); // (200, 100) dans la page
        assert!((x - 208.0 / 1280.0).abs() < 1e-9 && (y - 212.0 / 860.0).abs() < 1e-9, "{x} {y}");
        assert_eq!(c.fraction((-50, 99999)), (0.0, 1.0), "toujours dans la fenêtre");
        assert_eq!(Cadre::lire(&json!([1, 2])), None);
    }

    #[test]
    fn raccourcis_et_touches_nommees() {
        assert_eq!(nom_touche(0x0D), ("Enter", "Enter"));
        assert_eq!(commande(0x41), Some("selectAll"));
        assert_eq!(commande(0x42), None);
    }

    /// Un faux Chrome : il accepte la connexion, envoie un événement, un ping et une longue réponse, puis répond.
    #[test]
    fn websocket_masque_ses_trames_et_lit_les_longues() {
        let ecoute = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = ecoute.local_addr().unwrap().port();
        let serveur = thread::spawn(move || {
            let (mut s, _) = ecoute.accept().unwrap();
            let mut requete = Vec::new();
            let mut o = [0u8];
            while !requete.ends_with(b"\r\n\r\n") {
                s.read_exact(&mut o).unwrap();
                requete.push(o[0]);
            }
            assert!(String::from_utf8_lossy(&requete).starts_with("GET /devtools/page/A HTTP/1.1"));
            s.write_all(b"HTTP/1.1 101 Switching Protocols\r\n\r\n").unwrap();
            // La commande du client, masquée.
            let mut tete = [0u8; 2];
            s.read_exact(&mut tete).unwrap();
            assert_eq!(tete[0], 0x81);
            assert!(tete[1] & 0x80 != 0, "trame masquée");
            let n = (tete[1] & 0x7F) as usize;
            let mut masque = [0u8; 4];
            s.read_exact(&mut masque).unwrap();
            let mut corps = vec![0u8; n];
            s.read_exact(&mut corps).unwrap();
            let texte: Vec<u8> = corps.iter().enumerate().map(|(i, o)| o ^ masque[i % 4]).collect();
            let commande: Value = serde_json::from_slice(&texte).unwrap();
            assert_eq!(commande["method"], "Page.captureScreenshot");
            let envoyer = |s: &mut TcpStream, code: u8, donnees: &[u8]| {
                let mut t = vec![0x80 | code];
                if donnees.len() > 0xFFFF {
                    t.push(127);
                    t.extend((donnees.len() as u64).to_be_bytes());
                } else {
                    t.push(126);
                    t.extend((donnees.len() as u16).to_be_bytes());
                }
                t.extend(donnees);
                s.write_all(&t).unwrap();
            };
            envoyer(&mut s, 0x1, br#"{"method":"Page.loadEventFired","params":{}}"#);
            envoyer(&mut s, 0x9, b"ping");
            let long = format!(r#"{{"id":1,"result":{{"data":"{}"}}}}"#, "A".repeat(70_000));
            envoyer(&mut s, 0x1, long.as_bytes());
            // Le pong du client.
            s.read_exact(&mut tete).unwrap();
            assert_eq!(tete[0], 0x8A);
            // Tout lire avant de fermer : sous Windows, des octets non lus font couper la connexion à l'autre bout.
            let mut reste = [0u8; 8];
            s.read_exact(&mut reste).unwrap();
            let pong: Vec<u8> = reste[4..].iter().enumerate().map(|(i, o)| o ^ reste[i % 4]).collect();
            assert_eq!(pong, b"ping");
        });
        let ws = Ws::connecter(&format!("ws://127.0.0.1:{port}/devtools/page/A")).unwrap();
        let mut cdp = Cdp { ws, n: 0, notes: Vec::new(), fichier: None };
        let r = cdp.appeler("Page.captureScreenshot", json!({"format": "png"})).unwrap();
        assert_eq!(r["data"].as_str().unwrap().len(), 70_000);
        serveur.join().unwrap();
        assert!(Ws::connecter("ws://exemple.com:80/x").is_err(), "jamais ailleurs que sur ce poste");
    }

    /// Chantier 4 : une alerte ouverte par un clic bloquerait la page et la réponse au clic. Elle est acceptée aussitôt.
    #[test]
    fn une_boite_de_dialogue_est_acceptee_pendant_la_commande() {
        let ecoute = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = ecoute.local_addr().unwrap().port();
        let serveur = thread::spawn(move || {
            let (mut s, _) = ecoute.accept().unwrap();
            let mut requete = Vec::new();
            let mut o = [0u8];
            while !requete.ends_with(b"\r\n\r\n") {
                s.read_exact(&mut o).unwrap();
                requete.push(o[0]);
            }
            s.write_all(b"HTTP/1.1 101 Switching Protocols\r\n\r\n").unwrap();
            let lire = |s: &mut TcpStream| -> Value {
                let mut tete = [0u8; 2];
                s.read_exact(&mut tete).unwrap();
                let n = match tete[1] & 0x7F {
                    126 => {
                        let mut l = [0u8; 2];
                        s.read_exact(&mut l).unwrap();
                        u16::from_be_bytes(l) as usize
                    }
                    n => n as usize,
                };
                let mut masque = [0u8; 4];
                s.read_exact(&mut masque).unwrap();
                let mut corps = vec![0u8; n];
                s.read_exact(&mut corps).unwrap();
                serde_json::from_slice(&corps.iter().enumerate().map(|(i, o)| o ^ masque[i % 4]).collect::<Vec<u8>>()).unwrap()
            };
            let envoyer = |s: &mut TcpStream, texte: &str| {
                let mut t = vec![0x81, 126];
                t.extend((texte.len() as u16).to_be_bytes());
                t.extend(texte.as_bytes());
                s.write_all(&t).unwrap();
            };
            assert_eq!(lire(&mut s)["method"], "Input.dispatchMouseEvent");
            envoyer(&mut s, r#"{"method":"Page.javascriptDialogOpening","params":{"type":"confirm","message":"Envoyer le formulaire ?","defaultPrompt":""}}"#);
            let reponse = lire(&mut s);
            assert_eq!((reponse["method"].as_str(), reponse["params"]["accept"].as_bool()), (Some("Page.handleJavaScriptDialog"), Some(true)));
            envoyer(&mut s, r#"{"id":2,"result":{}}"#);
            envoyer(&mut s, r#"{"id":1,"result":{}}"#);
        });
        let ws = Ws::connecter(&format!("ws://127.0.0.1:{port}/devtools/page/A")).unwrap();
        let mut cdp = Cdp { ws, n: 0, notes: Vec::new(), fichier: None };
        cdp.appeler("Input.dispatchMouseEvent", json!({"type": "mousePressed"})).unwrap();
        serveur.join().unwrap();
        assert_eq!(cdp.notes, ["confirm acceptée : Envoyer le formulaire ?"]);
    }

    /// Décision du 11/11 : la page reçoit le fichier d'exemple de la demande, jamais un autre ; sans lui, rien.
    #[test]
    fn une_page_qui_demande_un_fichier_recoit_le_fichier_d_exemple() {
        let ecoute = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = ecoute.local_addr().unwrap().port();
        let serveur = thread::spawn(move || {
            let (mut s, _) = ecoute.accept().unwrap();
            let mut requete = Vec::new();
            let mut o = [0u8];
            while !requete.ends_with(b"\r\n\r\n") {
                s.read_exact(&mut o).unwrap();
                requete.push(o[0]);
            }
            s.write_all(b"HTTP/1.1 101 Switching Protocols\r\n\r\n").unwrap();
            let lire = |s: &mut TcpStream| -> Value {
                let mut tete = [0u8; 2];
                s.read_exact(&mut tete).unwrap();
                let n = match tete[1] & 0x7F {
                    126 => {
                        let mut l = [0u8; 2];
                        s.read_exact(&mut l).unwrap();
                        u16::from_be_bytes(l) as usize
                    }
                    n => n as usize,
                };
                let mut masque = [0u8; 4];
                s.read_exact(&mut masque).unwrap();
                let mut corps = vec![0u8; n];
                s.read_exact(&mut corps).unwrap();
                serde_json::from_slice(&corps.iter().enumerate().map(|(i, o)| o ^ masque[i % 4]).collect::<Vec<u8>>()).unwrap()
            };
            let envoyer = |s: &mut TcpStream, texte: &str| {
                let mut t = vec![0x81, 126];
                t.extend((texte.len() as u16).to_be_bytes());
                t.extend(texte.as_bytes());
                s.write_all(&t).unwrap();
            };
            lire(&mut s);
            envoyer(&mut s, r#"{"method":"Page.fileChooserOpened","params":{"frameId":"F","mode":"selectSingle","backendNodeId":17}}"#);
            let choix = lire(&mut s);
            assert_eq!(choix["method"], "DOM.setFileInputFiles");
            assert_eq!(choix["params"]["backendNodeId"], 17);
            assert_eq!(choix["params"]["files"][0], r"C:\essai\facture-exemple.pdf");
            envoyer(&mut s, r#"{"id":2,"result":{}}"#);
            envoyer(&mut s, r#"{"id":1,"result":{}}"#);
        });
        let ws = Ws::connecter(&format!("ws://127.0.0.1:{port}/devtools/page/A")).unwrap();
        let mut cdp = Cdp { ws, n: 0, notes: Vec::new(), fichier: Some(r"C:\essai\facture-exemple.pdf".into()) };
        cdp.appeler("Input.dispatchMouseEvent", json!({"type": "mouseReleased"})).unwrap();
        serveur.join().unwrap();
        assert_eq!(cdp.notes, ["fichier d'exemple choisi : facture-exemple.pdf"]);
    }

    #[test]
    fn le_script_de_page_garde_tout_dans_l_onglet_et_n_imprime_pas() {
        assert!(SCRIPT_PAGE.contains("window.open = ") && SCRIPT_PAGE.contains("c.target = '_self'"));
        assert!(SCRIPT_PAGE.contains("'submit'") && SCRIPT_PAGE.contains("window.print = () => {}"));
    }

    #[test]
    fn png_de_chrome_lu_en_rgb() {
        let image = Image { w: 2, h: 1, rgb: vec![10, 20, 30, 40, 50, 60] };
        let lu = lire_png(&image.png().unwrap()).unwrap();
        assert_eq!((lu.w, lu.h, lu.rgb), (2, 1, vec![10, 20, 30, 40, 50, 60]));
    }
}
