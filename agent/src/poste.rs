//! Tout l'accès à Windows : entrées réelles, capture, fenêtres, raccourci global, groupe de processus.
//! `Reel` injecte de vraies entrées : seul `main` en construit un, jamais les tests.
use std::cell::Cell;
use std::collections::HashSet;
use std::mem::{size_of, zeroed};
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};
use std::ptr::{null, null_mut};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, mpsc};
use std::thread::{self, JoinHandle};

use windows_sys::Win32::Foundation::*;
use windows_sys::Win32::Graphics::Gdi::*;
use windows_sys::Win32::Security::Credentials::*;
use windows_sys::Win32::System::JobObjects::*;
use windows_sys::Win32::System::LibraryLoader::GetModuleHandleW;
use windows_sys::Win32::System::Power::*;
use windows_sys::Win32::System::Registry::*;
use windows_sys::Win32::System::Threading::*;
use windows_sys::Win32::UI::HiDpi::*;
use windows_sys::Win32::UI::Input::KeyboardAndMouse::*;
use windows_sys::Win32::UI::WindowsAndMessaging::*;
use windows_sys::core::BOOL;

use crate::ecran::Image;
use crate::gestes::{Arret, Bouton, Echec, Fenetre, Poste, R, banc, horloge, ramener};
use crate::navigateur::{self, Navigateur};
use crate::rejeu::Tache;

const HAUT_BARRE_TACHES: i32 = 50;
const VK_F24_CODE: u16 = 0x87;
const VK_ECHAP: u16 = 0x1B;
const VK_N: u16 = 0x4E;

pub struct Reel {
    arret: Arret,
    w: i32,
    h: i32,
    /// Le logiciel piloté. Une fois connu, aucune entrée ne part s'il n'est plus devant.
    cible: Option<u32>,
    /// Une entrée a été retenue depuis le dernier `devant` : le geste en cours n'a pas abouti.
    perdu: Cell<bool>,
    document: Option<PathBuf>,
    panneau: Option<Panneau>,
    /// La fenêtre pilotée était déjà ouverte avant l'agent : c'est celle de la personne, il ne la ferme jamais.
    deja_ouverte: bool,
    /// Un tuto web se joue dans le navigateur de l'agent, en arrière-plan : la personne garde son poste.
    /// Faux quand c'est elle qui montre la tâche (C14).
    pub arriere_plan: bool,
    navigateur: Option<Navigateur>,
}

impl Reel {
    pub fn nouveau(arret: Arret) -> Self {
        dpi_reel();
        let (w, h) = unsafe { (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN)) };
        Self { arret, w, h, cible: None, perdu: Cell::new(false), document: None, panneau: None, deja_ouverte: false, arriere_plan: true, navigateur: None }
    }

    /// Dernière barrière : aucune entrée ne part si une autre fenêtre est devant. Seul Ctrl+Alt+Q arrête tout.
    fn peut_agir(&self) -> bool {
        let ok = autorise(self.cible, pid_devant());
        if !ok {
            self.perdu.set(true);
        }
        ok
    }

    fn attendre_fermeture(&self, hwnd: HWND, secondes: f64) -> R<()> {
        let fin = horloge() + secondes;
        while unsafe { IsWindow(hwnd) } != 0 && horloge() < fin {
            self.arret.pause(0.1)?;
        }
        Ok(())
    }
}

fn autorise(cible: Option<u32>, devant: u32) -> bool {
    cible.is_none_or(|pid| pid == devant)
}

/// La question d'enregistrement n'a pas la classe d'une fenêtre de document.
fn classe(hwnd: HWND) -> String {
    let mut nom = [0u16; 128];
    let n = unsafe { GetClassNameW(hwnd, nom.as_mut_ptr(), 128) } as usize;
    String::from_utf16_lossy(&nom[..n])
}

fn pid_devant() -> u32 {
    let mut pid = 0;
    unsafe { GetWindowThreadProcessId(GetForegroundWindow(), &mut pid) };
    pid
}

fn dpi_reel() {
    unsafe { SetProcessDpiAwareness(PROCESS_PER_MONITOR_DPI_AWARE) };
}

pub fn fenetres() -> Vec<(isize, String, u32)> {
    unsafe extern "system" fn rappel(hwnd: HWND, liste: LPARAM) -> BOOL {
        let liste = unsafe { &mut *(liste as *mut Vec<(isize, String, u32)>) };
        if unsafe { IsWindowVisible(hwnd) } != 0 {
            let mut titre = [0u16; 300];
            let n = unsafe { GetWindowTextW(hwnd, titre.as_mut_ptr(), 300) } as usize;
            let mut pid = 0;
            unsafe { GetWindowThreadProcessId(hwnd, &mut pid) };
            liste.push((hwnd as isize, String::from_utf16_lossy(&titre[..n]), pid));
        }
        1
    }
    let mut liste = Vec::new();
    unsafe { EnumWindows(Some(rappel), &mut liste as *mut _ as LPARAM) };
    liste
}

fn capture_ecran(w: i32, h: i32) -> R<Image> {
    let mut bgra = vec![0u8; w as usize * h as usize * 4];
    let ok = unsafe {
        let ecran = GetDC(null_mut());
        let memoire = CreateCompatibleDC(ecran);
        let bitmap = CreateCompatibleBitmap(ecran, w, h);
        let ancien = SelectObject(memoire, bitmap);
        let mut info: BITMAPINFO = zeroed();
        info.bmiHeader.biSize = size_of::<BITMAPINFOHEADER>() as u32;
        info.bmiHeader.biWidth = w;
        info.bmiHeader.biHeight = -h; // haut en premier
        info.bmiHeader.biPlanes = 1;
        info.bmiHeader.biBitCount = 32;
        info.bmiHeader.biCompression = BI_RGB;
        let copie = BitBlt(memoire, 0, 0, w, h, ecran, 0, 0, SRCCOPY) != 0;
        let lu = GetDIBits(memoire, bitmap, 0, h as u32, bgra.as_mut_ptr().cast(), &mut info, DIB_RGB_COLORS) == h;
        SelectObject(memoire, ancien);
        DeleteObject(bitmap);
        DeleteDC(memoire);
        ReleaseDC(null_mut(), ecran);
        copie && lu
    };
    if !ok {
        return Err(Echec::Banc("capture d'écran impossible".into()));
    }
    let rgb = bgra.as_chunks::<4>().0.iter().flat_map(|p| [p[2], p[1], p[0]]).collect();
    Ok(Image { w: w as usize, h: h as usize, rgb })
}

impl Poste for Reel {
    fn taille(&self) -> (i32, i32) {
        if let Some(n) = &self.navigateur {
            return n.taille();
        }
        (self.w, self.h)
    }

    fn position(&self) -> (i32, i32) {
        if let Some(n) = &self.navigateur {
            return n.position();
        }
        let mut p = POINT { x: 0, y: 0 };
        unsafe { GetCursorPos(&mut p) };
        (p.x, p.y)
    }

    fn deplacer(&mut self, x: i32, y: i32) {
        if let Some(n) = &mut self.navigateur {
            return n.deplacer(x, y);
        }
        unsafe { SetCursorPos(x, y) };
    }

    fn bouton(&mut self, bouton: Bouton, bas: bool) {
        if let Some(n) = &mut self.navigateur {
            return n.bouton(bouton, bas);
        }
        if bas && !self.peut_agir() {
            return;
        }
        if bas {
            crate::habillage::geste(crate::habillage::nom_clic(bouton == Bouton::Droit, 1));
        }
        let drapeau = match (bouton, bas) {
            (Bouton::Gauche, true) => MOUSEEVENTF_LEFTDOWN,
            (Bouton::Gauche, false) => MOUSEEVENTF_LEFTUP,
            (Bouton::Droit, true) => MOUSEEVENTF_RIGHTDOWN,
            (Bouton::Droit, false) => MOUSEEVENTF_RIGHTUP,
        };
        unsafe { mouse_event(drapeau, 0, 0, 0, 0) };
    }

    fn touche(&mut self, vk: u16, bas: bool) {
        if let Some(n) = &mut self.navigateur {
            return n.touche(vk, bas);
        }
        if bas && !self.peut_agir() {
            return;
        }
        if bas && !matches!(vk, 0x10..=0x12) {
            crate::habillage::geste("Touche");
        }
        unsafe { keybd_event(vk as u8, 0, if bas { 0 } else { KEYEVENTF_KEYUP }, 0) };
    }

    fn unicode(&mut self, unite: u16, haut: bool) {
        if let Some(n) = &mut self.navigateur {
            return n.unicode(unite, haut);
        }
        if !haut && !self.peut_agir() {
            return;
        }
        if !haut {
            crate::habillage::geste("Saisie");
        }
        let drapeaux = KEYEVENTF_UNICODE | if haut { KEYEVENTF_KEYUP } else { 0 };
        let saisie = INPUT {
            r#type: INPUT_KEYBOARD,
            Anonymous: INPUT_0 { ki: KEYBDINPUT { wVk: 0, wScan: unite, dwFlags: drapeaux, time: 0, dwExtraInfo: 0 } },
        };
        unsafe { SendInput(1, &saisie, size_of::<INPUT>() as i32) };
    }

    fn molette(&mut self, crans: i32, horizontale: bool) {
        if let Some(n) = &mut self.navigateur {
            return n.molette(crans, horizontale);
        }
        if !self.peut_agir() {
            return;
        }
        crate::habillage::geste("Défilement");
        let drapeau = if horizontale { MOUSEEVENTF_HWHEEL } else { MOUSEEVENTF_WHEEL };
        unsafe { mouse_event(drapeau, 0, 0, crans * 120, 0) };
    }

    fn vk_de(&self, car: char) -> u16 {
        if let Some(n) = &self.navigateur {
            return n.vk_de(car);
        }
        (unsafe { VkKeyScanW(car as u16) } & 0xFF) as u16
    }

    fn devant(&mut self) -> R<()> {
        if let Some(n) = &mut self.navigateur {
            return n.devant();
        }
        let retenue = self.perdu.replace(false);
        let pid = pid_devant();
        if !retenue && autorise(self.cible, pid) {
            return Ok(());
        }
        let titre = fenetres().into_iter().find(|f| f.2 == pid).map(|f| f.1).unwrap_or_default();
        Err(Echec::Relance(format!("fenêtre devant : pid {pid} « {titre} »")))
    }

    /// Sans touche : F24 partirait vers la fenêtre de devant. S'attacher à elle autorise le changement.
    fn activer(&mut self, fenetre: &Fenetre) {
        if self.navigateur.is_some() {
            return; // Jamais devant : il travaille caché.
        }
        unsafe {
            let fil = GetWindowThreadProcessId(GetForegroundWindow(), null_mut());
            let moi = GetCurrentThreadId();
            AttachThreadInput(moi, fil, 1);
            BringWindowToTop(fenetre.hwnd as HWND);
            SetForegroundWindow(fenetre.hwnd as HWND);
            AttachThreadInput(moi, fil, 0);
        }
    }

    /// Chrome cache sa dernière fenêtre au lieu de la détruire, et son processus reste : une fenêtre cachée est fermée.
    fn ouverte(&self, fenetre: &Fenetre) -> bool {
        let hwnd = fenetre.hwnd as HWND;
        unsafe { IsWindow(hwnd) != 0 && IsWindowVisible(hwnd) != 0 }
    }

    /// Sans crochet global : rien du clavier n'est lu, donc aucun mot de passe. Un clic sur le panneau n'est pas un geste.
    fn dernier_clic(&mut self) -> Option<(i32, i32)> {
        let clique = unsafe { GetAsyncKeyState(VK_LBUTTON as i32) } as u16 & 1 != 0;
        let p = self.position();
        (clique && !self.panneau.as_ref().is_some_and(|panneau| panneau.contient(p))).then_some(p)
    }

    fn consigne(&mut self, texte: &str) -> R<()> {
        self.panneau = None;
        self.panneau = Some(Panneau::montrer(texte)?);
        Ok(())
    }

    fn termine(&self) -> bool {
        self.panneau.as_ref().is_some_and(|panneau| panneau.fini.load(Ordering::SeqCst))
    }

    fn capture(&mut self) -> R<Image> {
        if let Some(n) = &mut self.navigateur {
            return n.capture();
        }
        self.arret.garde()?;
        capture_ecran(self.w, self.h - HAUT_BARRE_TACHES)
    }

    /// Ouvre le logiciel, fenêtre maximisée et au premier plan.
    fn ouvrir(&mut self, tache: &Tache, document: Option<&Path>) -> R<Fenetre> {
        self.cible = None;
        if let Some(profil) = navigateur::profil(&tache.ouvrir).filter(|_| self.arriere_plan && document.is_none()) {
            let (n, fenetre) = Navigateur::ouvrir(self.arret.clone(), tache, &profil)?;
            self.navigateur = Some(n);
            return Ok(fenetre);
        }
        oublier_recuperation(&tache.sortie); // Avant le lancement : Office ne rouvrira pas une prise coupée.
        self.document = document.map(Path::to_path_buf);
        let avant: HashSet<isize> = fenetres().into_iter().map(|f| f.0).collect();
        let mut commande = Command::new(&tache.ouvrir[0]);
        commande.args(&tache.ouvrir[1..]).env_remove("ANTHROPIC_API_KEY");
        if let Some(document) = document {
            commande.arg(document);
        }
        commande.spawn().map_err(banc)?;
        let motifs: Vec<String> = tache.titre.to_lowercase().split('|').map(str::to_string).collect();
        let souche = document.and_then(Path::file_stem).map(|s| s.to_string_lossy().to_lowercase());
        let application = tache.ouvrir[0].eq_ignore_ascii_case("explorer.exe");
        let moi = std::process::id();
        for tour in 0..90 {
            let nouvelle = fenetres().into_iter().find(|(hwnd, titre, pid)| {
                let titre = titre_lisible(titre);
                if application {
                    // Le premier titre venu, hors de l'agent ; au bout de 15 s, une fenêtre déjà ouverte à son nom.
                    let neuve = !avant.contains(hwnd) && !titre.trim().is_empty() && *pid != moi;
                    return neuve || (tour >= 30 && motifs.iter().any(|m| !m.is_empty() && titre.contains(m)));
                }
                // Un document récupéré d'une autre prise peut s'ouvrir aussi : le nôtre passe d'abord.
                let le_notre = tour >= 20 || souche.as_ref().is_none_or(|s| titre.contains(s));
                !avant.contains(hwnd) && le_notre && motifs.iter().any(|m| titre.contains(m))
            });
            if let Some((hwnd, _, pid)) = nouvelle {
                self.deja_ouverte = avant.contains(&hwnd);
                unsafe { ShowWindow(hwnd as HWND, SW_MAXIMIZE) };
                // Windows exige une saisie récente. F24 ne fait rien, alors qu'Alt ouvre les raccourcis du ruban.
                self.touche(VK_F24_CODE, true);
                self.touche(VK_F24_CODE, false);
                unsafe { SetForegroundWindow(hwnd as HWND) };
                self.cible = Some(pid);
                self.arret.pause(0.3)?;
                self.arret.pause(tache.attente)?; // Un écran d'accueil ne doit pas servir de référence.
                return Ok(Fenetre { hwnd, pid });
            }
            self.arret.pause(0.5)?;
        }
        Err(Echec::Banc(format!("la fenêtre du logiciel n'est pas apparue en 45 secondes ({})", tache.titre)))
    }

    fn pointeur(&mut self) -> Vec<serde_json::Value> {
        self.navigateur.as_mut().map(Navigateur::pointeur).unwrap_or_default()
    }

    fn titre(&self, fenetre: &Fenetre) -> String {
        fenetres().into_iter().find(|f| f.0 == fenetre.hwnd).map(|f| f.1).unwrap_or_default()
    }

    /// Ferme proprement : une fermeture forcée laisse à Office de quoi rouvrir le document aux prises suivantes.
    fn fermer(&mut self, fenetre: &Fenetre, tache: &Tache) -> R<()> {
        if let Some(n) = self.navigateur.take() {
            return n.fermer();
        }
        self.panneau = None;
        self.cible = Some(fenetre.pid);
        let hwnd = fenetre.hwnd as HWND;
        let document = tache.document.is_some();
        // Une prise arrêtée peut laisser un menu ou une boîte ouverts, et Word ignore alors la demande de fermeture.
        if document && pid_devant() == fenetre.pid {
            for _ in 0..2 {
                self.touche(VK_ECHAP, true);
                self.touche(VK_ECHAP, false);
            }
            self.arret.pause(0.2)?;
        }
        if std::mem::take(&mut self.deja_ouverte) {
            // Ouverte par la personne avant la prise : elle la garde, avec ce qu'elle contient.
            self.cible = None;
            self.perdu.set(false);
            return Ok(());
        }
        unsafe { PostMessageW(hwnd, WM_CLOSE, 0, 0) };
        self.attendre_fermeture(hwnd, 2.5)?;
        for _ in 0..2 {
            if !document || !self.ouverte(fenetre) {
                break;
            }
            // La touche ne part que vers ce logiciel, jamais vers la fenêtre de quelqu'un d'autre.
            match ramener(self, &self.arret.clone(), fenetre) {
                Err(Echec::Arret) => return Err(Echec::Arret),
                Err(_) => break,
                Ok(_) => {}
            }
            // Rejeu arrêté : « Ne pas enregistrer ».
            self.touche(VK_N, true);
            self.touche(VK_N, false);
            self.attendre_fermeture(hwnd, 1.5)?;
        }
        if document && self.ouverte(fenetre) {
            // ponytail: dernier recours, le document résiste. On coupe son processus s'il n'a pas d'autre fenêtre,
            // sinon il reste ouvert.
            let meme_sorte = classe(hwnd);
            let documents = fenetres().iter().filter(|f| f.2 == fenetre.pid && classe(f.0 as HWND) == meme_sorte).count();
            if documents == 1 {
                let _ = taskkill(&["/F", "/PID", &fenetre.pid.to_string()]);
                if let Some(copie) = &self.document {
                    oublier_recuperation(copie);
                }
            }
        }
        if let Some(processus) = tache.processus.as_ref().filter(|_| !document || self.ouverte(fenetre)) {
            let _ = taskkill(&["/F", "/IM", processus]); // Une fenêtre modale empêche la fermeture normale.
        }
        self.cible = None;
        self.perdu.set(false);
        Ok(())
    }
}

/// Edge écrit « Microsoft », un espace invisible, puis « Edge » : on compare sans ces caractères, en minuscules.
fn titre_lisible(titre: &str) -> String {
    let visible: String = titre.chars().filter(|c| !matches!(c, '\u{200b}'..='\u{200d}' | '\u{feff}')).collect();
    visible.replace('\u{a0}', " ").to_lowercase()
}

pub fn large(texte: &str) -> Vec<u16> {
    texte.encode_utf16().chain([0]).collect()
}

/// Une question Oui / Non de Windows, au premier plan : l'agent installé n'a pas de console.
pub fn demander(texte: &str) -> bool {
    let (texte, titre) = (large(texte), large("Agent-Formation"));
    let style = MB_YESNO | MB_ICONQUESTION | MB_DEFBUTTON2 | MB_TOPMOST | MB_SETFOREGROUND;
    unsafe { MessageBoxW(null_mut(), texte.as_ptr(), titre.as_ptr(), style) == IDYES }
}

/// Un message de Windows, pour ce que la personne doit savoir.
pub fn informer(texte: &str, erreur: bool) {
    let (texte, titre) = (large(texte), large("Agent-Formation"));
    let icone = if erreur { MB_ICONERROR } else { MB_ICONINFORMATION };
    unsafe { MessageBoxW(null_mut(), texte.as_ptr(), titre.as_ptr(), MB_OK | icone | MB_TOPMOST | MB_SETFOREGROUND) };
}

/// Vrai pour la première instance du nom. Le verrou vit jusqu'à la fin du processus.
pub fn seule_instance(nom: &str) -> bool {
    let nom = large(nom);
    // SAFETY: nom terminé par zéro ; la poignée est gardée exprès, Windows la libère à la sortie.
    let poignee = unsafe { CreateMutexW(null(), 0, nom.as_ptr()) };
    !poignee.is_null() && unsafe { GetLastError() } != ERROR_ALREADY_EXISTS
}

/// Office écrit ses chemins en UTF-16 dans une valeur binaire.
fn cite(valeur: &[u8], racine: &str) -> bool {
    let unites: Vec<u16> = valeur.as_chunks::<2>().0.iter().map(|p| u16::from_le_bytes(*p)).collect();
    String::from_utf16_lossy(&unites).to_lowercase().contains(&racine.to_lowercase())
}

/// Chaque sous-clé de `cle` est un document à rouvrir, décrit par sa valeur de même nom. Retire ceux sous `racine`.
fn oublier_sous(cle: &str, racine: &str) {
    unsafe {
        let mut h: HKEY = null_mut();
        if RegOpenKeyExW(HKEY_CURRENT_USER, large(cle).as_ptr(), 0, KEY_READ, &mut h) != ERROR_SUCCESS {
            return;
        }
        let mut noms = Vec::new();
        loop {
            let (mut nom, mut n) = ([0u16; 64], 64u32);
            let lu = RegEnumKeyExW(h, noms.len() as u32, nom.as_mut_ptr(), &mut n, null(), null_mut(), null_mut(), null_mut());
            if lu != ERROR_SUCCESS {
                break;
            }
            noms.push(String::from_utf16_lossy(&nom[..n as usize]));
        }
        for nom in noms {
            let nom = large(&nom);
            let mut taille = 0u32;
            RegGetValueW(h, nom.as_ptr(), nom.as_ptr(), RRF_RT_REG_BINARY, null_mut(), null_mut(), &mut taille);
            let mut valeur = vec![0u8; taille as usize];
            let (tampon, pointe) = (valeur.as_mut_ptr().cast(), &mut taille);
            let lu = RegGetValueW(h, nom.as_ptr(), nom.as_ptr(), RRF_RT_REG_BINARY, null_mut(), tampon, pointe);
            if lu == ERROR_SUCCESS && cite(&valeur, racine) {
                RegDeleteKeyW(h, nom.as_ptr());
            }
        }
        RegCloseKey(h);
    }
}

/// Un processus coupé laisse dans le registre la liste de ses documents, et Word les rouvre au lancement suivant.
/// Seuls nos dossiers de résultats sont touchés : les vrais documents de l'utilisateur restent récupérables.
// ponytail: Office 16.0 seulement, le seul installé. Lire la version si un poste en a une autre.
fn oublier_recuperation(racine: &Path) {
    let racine = std::path::absolute(racine).unwrap_or_else(|_| racine.to_path_buf());
    for logiciel in ["Word", "Excel"] {
        let cle = format!(r"Software\Microsoft\Office\16.0\{logiciel}\Resiliency\DocumentRecovery");
        oublier_sous(&cle, &racine.to_string_lossy());
    }
}
fn taskkill(args: &[&str]) -> std::io::Result<std::process::ExitStatus> {
    Command::new("taskkill").args(args).stdout(Stdio::null()).stderr(Stdio::null()).status()
}

/// Ctrl+Alt+Q arrête tout. Le fil dort dans la file de messages : la réaction ne dépend pas de la boucle de rejeu.
/// Tant qu'il vit, Windows ne met ni le poste ni l'écran en veille d'inactivité. Fermer le capot l'y met quand même.
pub struct Surveillance {
    fil: u32,
    attente: Option<JoinHandle<()>>,
}

impl Surveillance {
    pub fn demarrer(arret: Arret) -> Result<Self, String> {
        let (envoi, reception) = mpsc::channel();
        let attente = thread::spawn(move || unsafe {
            let mut msg: MSG = zeroed();
            PeekMessageW(&mut msg, null_mut(), 0, 0, PM_NOREMOVE); // crée la file du fil
            SetThreadExecutionState(ES_CONTINUOUS | ES_SYSTEM_REQUIRED | ES_DISPLAY_REQUIRED);
            if RegisterHotKey(null_mut(), 1, MOD_ALT | MOD_CONTROL, 'Q' as u32) == 0 {
                let _ = envoi.send(None);
                return;
            }
            let _ = envoi.send(Some(GetCurrentThreadId()));
            while GetMessageW(&mut msg, null_mut(), 0, 0) > 0 {
                if msg.message == WM_HOTKEY {
                    arret.declencher();
                }
            }
            UnregisterHotKey(null_mut(), 1);
        });
        match reception.recv() {
            Ok(Some(fil)) => Ok(Self { fil, attente: Some(attente) }),
            _ => Err("Ctrl+Alt+Q indisponible : un autre programme l'a pris. Aucun geste sans arrêt d'urgence.".into()),
        }
    }
}

impl Drop for Surveillance {
    fn drop(&mut self) {
        unsafe { PostThreadMessageW(self.fil, WM_QUIT, 0, 0) };
        if let Some(attente) = self.attente.take() {
            let _ = attente.join();
        }
    }
}

/// C14 : la consigne et « J'ai terminé », en bas à droite et devant tout. Le panneau ne prend jamais le focus,
/// le logiciel reste donc devant, et Windows le retire de toute capture : ni le guide ni le film ne le voient.
struct Panneau {
    fil: u32,
    hwnd: isize,
    attente: Option<JoinHandle<()>>,
    fini: Arc<AtomicBool>,
}

const ID_TERMINE: usize = 1;

unsafe extern "system" fn rappel_panneau(hwnd: HWND, msg: u32, w: WPARAM, l: LPARAM) -> LRESULT {
    if msg == WM_COMMAND && w & 0xFFFF == ID_TERMINE {
        unsafe {
            (*(GetWindowLongPtrW(hwnd, GWLP_USERDATA) as *const AtomicBool)).store(true, Ordering::SeqCst);
            SetWindowTextW(l as HWND, large("Fermeture…").as_ptr());
            EnableWindow(l as HWND, 0);
        }
        return 0;
    }
    unsafe { DefWindowProcW(hwnd, msg, w, l) }
}

impl Panneau {
    fn montrer(consigne: &str) -> R<Self> {
        let fini = Arc::new(AtomicBool::new(false));
        let (envoi, reception) = mpsc::channel();
        let (texte, drapeau) = (large(consigne), fini.clone());
        let attente = thread::spawn(move || unsafe {
            let instance = GetModuleHandleW(null());
            let classe = large("AgentFormationPanneau");
            let mut modele: WNDCLASSW = zeroed();
            modele.lpfnWndProc = Some(rappel_panneau);
            modele.hInstance = instance;
            modele.hCursor = LoadCursorW(null_mut(), IDC_ARROW);
            modele.hbrBackground = GetSysColorBrush(COLOR_BTNFACE);
            modele.lpszClassName = classe.as_ptr();
            RegisterClassW(&modele); // Déjà faite au panneau précédent : sans effet.
            let s = |v: i32| v * GetDpiForSystem() as i32 / 96;
            let (largeur, marge, bouton_l, bouton_h) = (s(380), s(14), s(150), s(34));
            let police = CreateFontW(-s(16), 0, 0, 0, 400, 0, 0, 0, 1, 0, 0, 5, 0, large("Segoe UI").as_ptr());
            // La hauteur du texte, retours à la ligne compris.
            let dc = GetDC(null_mut());
            let ancien = SelectObject(dc, police);
            let mut zone = RECT { left: 0, top: 0, right: largeur - 2 * marge, bottom: 0 };
            DrawTextW(dc, texte.as_ptr(), -1, &mut zone, DT_CALCRECT | DT_WORDBREAK);
            SelectObject(dc, ancien);
            ReleaseDC(null_mut(), dc);
            let (style, etendu) = (WS_POPUP | WS_CAPTION, WS_EX_TOPMOST | WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE);
            let mut cadre = RECT { left: 0, top: 0, right: largeur, bottom: 3 * marge + zone.bottom + bouton_h };
            AdjustWindowRectEx(&mut cadre, style, 0, etendu);
            let mut travail: RECT = zeroed();
            SystemParametersInfoW(SPI_GETWORKAREA, 0, &mut travail as *mut _ as *mut _, 0);
            let (w, h) = (cadre.right - cadre.left, cadre.bottom - cadre.top);
            let titre = large("Agent-Formation · Ctrl+Alt+Q annule");
            let hwnd = CreateWindowExW(
                etendu,
                classe.as_ptr(),
                titre.as_ptr(),
                style,
                travail.right - w - marge,
                travail.bottom - h - marge,
                w,
                h,
                null_mut(),
                null_mut(),
                instance,
                null(),
            );
            if hwnd.is_null() || SetWindowDisplayAffinity(hwnd, WDA_EXCLUDEFROMCAPTURE) == 0 {
                let _ = envoi.send(Err(format!("panneau de consigne impossible (erreur {})", GetLastError())));
                return;
            }
            SetWindowLongPtrW(hwnd, GWLP_USERDATA, Arc::as_ptr(&drapeau) as isize);
            let enfant = |sorte: &str, texte: *const u16, x, y, w, h, id: usize| {
                let e = CreateWindowExW(
                    0,
                    large(sorte).as_ptr(),
                    texte,
                    WS_CHILD | WS_VISIBLE,
                    x,
                    y,
                    w,
                    h,
                    hwnd,
                    id as HMENU,
                    instance,
                    null(),
                );
                SendMessageW(e, WM_SETFONT, police as usize, 1);
            };
            enfant("STATIC", texte.as_ptr(), marge, marge, zone.right, zone.bottom, 0);
            let (x, y) = (largeur - marge - bouton_l, 2 * marge + zone.bottom);
            enfant("BUTTON", large("J'ai terminé").as_ptr(), x, y, bouton_l, bouton_h, ID_TERMINE);
            ShowWindow(hwnd, SW_SHOWNOACTIVATE);
            let _ = envoi.send(Ok((GetCurrentThreadId(), hwnd as isize)));
            let mut msg: MSG = zeroed();
            while GetMessageW(&mut msg, null_mut(), 0, 0) > 0 {
                TranslateMessage(&msg);
                DispatchMessageW(&msg);
            }
            DestroyWindow(hwnd);
            DeleteObject(police);
        });
        match reception.recv() {
            Ok(Ok((fil, hwnd))) => Ok(Self { fil, hwnd, attente: Some(attente), fini }),
            Ok(Err(e)) => Err(Echec::Banc(e)),
            Err(_) => Err(Echec::Banc("panneau de consigne impossible".into())),
        }
    }

    fn contient(&self, (x, y): (i32, i32)) -> bool {
        let mut cadre: RECT = unsafe { zeroed() };
        unsafe { GetWindowRect(self.hwnd as HWND, &mut cadre) != 0 && PtInRect(&cadre, POINT { x, y }) != 0 }
    }
}

impl Drop for Panneau {
    fn drop(&mut self) {
        unsafe { PostThreadMessageW(self.fil, WM_QUIT, 0, 0) };
        if let Some(attente) = self.attente.take() {
            let _ = attente.join();
        }
    }
}

/// Le groupe de processus d'OpenScreen. Electron et ses assistants de capture y restent attachés :
/// `tuer` coupe tout d'un coup, sans lancer de programme, et le groupe meurt avec l'agent.
pub struct Groupe(isize);

impl Groupe {
    pub fn englober(pid: u32) -> Result<Self, String> {
        unsafe {
            let groupe = Self(CreateJobObjectW(null(), null()) as isize);
            let mut limites: JOBOBJECT_EXTENDED_LIMIT_INFORMATION = zeroed();
            limites.BasicLimitInformation.LimitFlags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
            let regle = SetInformationJobObject(
                groupe.0 as HANDLE,
                JobObjectExtendedLimitInformation,
                &limites as *const _ as *const _,
                size_of::<JOBOBJECT_EXTENDED_LIMIT_INFORMATION>() as u32,
            );
            let processus = OpenProcess(PROCESS_SET_QUOTA | PROCESS_TERMINATE, 0, pid);
            let attache = AssignProcessToJobObject(groupe.0 as HANDLE, processus);
            let erreur = GetLastError();
            if !processus.is_null() {
                CloseHandle(processus);
            }
            if regle == 0 || attache == 0 {
                return Err(format!("groupe de processus impossible (erreur {erreur})"));
            }
            Ok(groupe)
        }
    }

    pub fn tuer(&self) {
        unsafe { TerminateJobObject(self.0 as HANDLE, 1) };
    }
}

impl Drop for Groupe {
    fn drop(&mut self) {
        unsafe { CloseHandle(self.0 as HANDLE) };
    }
}

/// Le jeton du poste, dans le gestionnaire d'identifiants de Windows, avec l'adresse de la plateforme comme nom.
pub fn coffre_ecrire(cible: &str, adresse: &str, jeton: &str) -> Result<(), String> {
    let (mut nom, mut utilisateur) = (large(cible), large(adresse));
    let mut identifiant: CREDENTIALW = unsafe { zeroed() };
    identifiant.Type = CRED_TYPE_GENERIC;
    identifiant.TargetName = nom.as_mut_ptr();
    identifiant.UserName = utilisateur.as_mut_ptr();
    identifiant.CredentialBlobSize = jeton.len() as u32;
    identifiant.CredentialBlob = jeton.as_ptr().cast_mut();
    identifiant.Persist = CRED_PERSIST_LOCAL_MACHINE;
    if unsafe { CredWriteW(&identifiant, 0) } == 0 {
        return Err(format!("coffre de Windows : erreur {}", unsafe { GetLastError() }));
    }
    Ok(())
}

/// La personne tape elle-même l'identifiant d'un site dans la fenêtre de Windows : il va droit au coffre, sans passer
/// par l'agent ailleurs qu'en mémoire. Faux si elle annule.
pub fn coffre_demander(cible: &str, site: &str) -> Result<bool, String> {
    let (mut utilisateur, mut secret) = ([0u16; CREDUI_MAX_USERNAME_LENGTH as usize + 1], [0u16; 257]);
    let message = large(&format!(
        "Identifiant de l'agent pour {site}. Il reste dans le coffre de Windows : ni la plateforme ni Claude ne le voient."
    ));
    let titre = large("Agent-Formation");
    let info = CREDUI_INFOW {
        cbSize: size_of::<CREDUI_INFOW>() as u32,
        pszMessageText: message.as_ptr(),
        pszCaptionText: titre.as_ptr(),
        ..Default::default()
    };
    let drapeaux = CREDUI_FLAGS_GENERIC_CREDENTIALS
        | CREDUI_FLAGS_ALWAYS_SHOW_UI
        | CREDUI_FLAGS_DO_NOT_PERSIST
        | CREDUI_FLAGS_EXCLUDE_CERTIFICATES;
    let mut garder = 0;
    let (u, s) = (utilisateur.len() as u32, secret.len() as u32);
    let (pu, ps) = (utilisateur.as_mut_ptr(), secret.as_mut_ptr());
    // SAFETY: tampons de la taille annoncée, chaînes terminées par zéro et vivantes pendant l'appel.
    let retour =
        unsafe { CredUIPromptForCredentialsW(&info, large(site).as_ptr(), null(), 0, pu, u, ps, s, &mut garder, drapeaux) };
    match retour {
        0 => {}
        ERROR_CANCELLED => return Ok(false),
        e => return Err(format!("fenêtre d'identifiant de Windows : erreur {e}")),
    }
    let texte = |t: &[u16]| String::from_utf16_lossy(&t[..t.iter().position(|&c| c == 0).unwrap_or(t.len())]);
    // ponytail: les String ne sont pas effacées de la mémoire. Un coffre qui rend des octets effaçables, si un audit l'exige.
    let ecrit = coffre_ecrire(cible, &texte(&utilisateur), &texte(&secret));
    secret.fill(0);
    ecrit.map(|()| true)
}

/// L'adresse et le jeton rangés par `coffre_ecrire`, ou rien.
pub fn coffre_lire(cible: &str) -> Option<(String, String)> {
    let mut lu: *mut CREDENTIALW = null_mut();
    if unsafe { CredReadW(large(cible).as_ptr(), CRED_TYPE_GENERIC, 0, &mut lu) } == 0 {
        return None;
    }
    let i = unsafe { &*lu };
    let jeton = unsafe { std::slice::from_raw_parts(i.CredentialBlob, i.CredentialBlobSize as usize) };
    let n = (0..).take_while(|&k| unsafe { *i.UserName.add(k) } != 0).count();
    let adresse = String::from_utf16_lossy(unsafe { std::slice::from_raw_parts(i.UserName, n) });
    let paire = (adresse, String::from_utf8_lossy(jeton).into_owned());
    unsafe { CredFree(lu.cast()) };
    Some(paire)
}

pub fn coffre_effacer(cible: &str) {
    unsafe { CredDeleteW(large(cible).as_ptr(), CRED_TYPE_GENERIC, 0) };
}

// Écrit à la main pour ne rien interpoler. Le menu Démarrer d'abord, comme Windows le montre, puis les raccourcis
// du Bureau, ceux de la personne et ceux de tous, pour un vieux logiciel qui n'est que là.
const SCRIPT_APPLICATIONS: &str = "[Console]::OutputEncoding = [Text.Encoding]::UTF8;
$l = @(Get-StartApps | ForEach-Object { [pscustomobject]@{ nom = $_.Name; lancer = 'shell:AppsFolder\\' + $_.AppID } });
foreach ($d in @([Environment]::GetFolderPath('Desktop'), [Environment]::GetFolderPath('CommonDesktopDirectory'))) {
  $l += @(Get-ChildItem -LiteralPath $d -Filter *.lnk -ErrorAction SilentlyContinue | ForEach-Object { [pscustomobject]@{ nom = $_.BaseName; lancer = $_.FullName } })
};
ConvertTo-Json -InputObject $l -Compress";

/// Les applications installées sur le poste, comme Windows les liste : rien à déclarer d'avance (décidé le 10/11).
pub fn applications() -> Vec<crate::plateforme::Appli> {
    let sortie = Command::new("powershell")
        .args(["-NoProfile", "-NonInteractive", "-Command", SCRIPT_APPLICATIONS])
        .stderr(Stdio::null())
        .output();
    let lu: serde_json::Value = sortie.ok().and_then(|s| serde_json::from_slice(&s.stdout).ok()).unwrap_or_default();
    lu.as_array()
        .map(|l| {
            l.iter()
                .filter_map(|a| Some(crate::plateforme::Appli { nom: a["nom"].as_str()?.into(), lancer: a["lancer"].as_str()?.into() }))
                .collect()
        })
        .unwrap_or_default()
}

/// Où Windows a installé un programme, d'après « App Paths » : c'est là qu'Office et les navigateurs s'inscrivent.
pub fn programme(exe: &str) -> Option<PathBuf> {
    let cle = large(&format!(r"SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\{exe}"));
    [HKEY_CURRENT_USER, HKEY_LOCAL_MACHINE].into_iter().find_map(|racine| {
        let mut tampon = [0u16; 1024];
        let mut taille = size_of::<[u16; 1024]>() as u32;
        let lu = unsafe {
            RegGetValueW(racine, cle.as_ptr(), null(), RRF_RT_REG_SZ, null_mut(), tampon.as_mut_ptr().cast(), &mut taille)
        };
        let n = (taille as usize / 2).saturating_sub(1);
        let chemin = PathBuf::from(String::from_utf16_lossy(&tampon[..n]).trim_matches('"'));
        (lu == ERROR_SUCCESS && chemin.is_file()).then_some(chemin)
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::gestes::Echec;
    use std::time::{Duration, Instant};

    #[test]
    fn titre_d_edge_reconnu_malgre_l_espace_invisible() {
        let titre = titre_lisible("Agent-Formation et 1 page de plus - Personnel\u{a0}- Microsoft\u{200b} Edge");
        assert!(titre.contains("microsoft edge"), "{titre}");
        assert!("google chrome|microsoft edge".split('|').any(|m| titre.contains(m)));
    }

    #[test]
    fn jeton_dans_le_coffre_puis_efface() {
        let cible = format!("Agent-Formation/essai-{}", std::process::id());
        coffre_ecrire(&cible, "http://127.0.0.1:8000", "abc123").unwrap();
        assert_eq!(coffre_lire(&cible), Some(("http://127.0.0.1:8000".into(), "abc123".into())));
        coffre_effacer(&cible);
        assert_eq!(coffre_lire(&cible), None);
    }

    /// Le vrai menu Démarrer de ce poste : la Calculatrice y est, et se lance par l'Explorateur.
    #[test]
    fn applications_du_poste_listees_sans_rien_declarer() {
        let applis = applications();
        assert!(applis.len() > 20, "{} applications", applis.len());
        let calc = crate::plateforme::choisir("calculatrice", &applis).unwrap();
        assert!(calc.lancer.starts_with(r"shell:AppsFolder\Microsoft.WindowsCalculator"), "{}", calc.lancer);
    }

    #[test]
    fn programme_installe_ou_rien() {
        assert!(programme("aucun-programme-de-ce-nom.exe").is_none());
        // Sur ce poste, Office est installé : Word doit être trouvé sans réglage.
        if Path::new(r"C:\Program Files\Microsoft Office\Root\Office16\WINWORD.EXE").exists() {
            assert!(programme("WINWORD.EXE").is_some_and(|p| p.ends_with("WINWORD.EXE")));
        }
    }

    /// Le message que Windows envoie pour le raccourci, posté directement : aucune touche n'est injectée.
    #[test]
    fn raccourci_arrete_sans_la_boucle_de_rejeu() {
        let arret = Arret::default();
        let (envoi, reception) = mpsc::channel();
        arret.a_l_arret(Box::new(move || envoi.send(Instant::now()).unwrap()));
        let surveillance = Surveillance::demarrer(arret.clone()).unwrap();
        assert_eq!(arret.garde(), Ok(()));
        let debut = Instant::now();
        unsafe { PostThreadMessageW(surveillance.fil, WM_HOTKEY, 1, 0) };
        let coupe = reception.recv_timeout(Duration::from_secs(1)).expect("raccourci sans effet");
        assert!(coupe - debut < Duration::from_millis(100), "{:?}", coupe - debut);
        assert_eq!(arret.garde(), Err(Echec::Arret));
        drop(surveillance);
        let encore = Surveillance::demarrer(Arret::default());
        assert!(encore.is_ok(), "le raccourci doit être rendu à la fin");
    }

    /// Le clic sur « J'ai terminé » est le message que le bouton envoie, posté directement : aucune entrée injectée.
    #[test]
    fn panneau_hors_capture_sans_focus_et_bouton_termine() {
        let devant = unsafe { GetForegroundWindow() };
        let panneau = Panneau::montrer("Mets le titre en gras, puis enregistre.").unwrap();
        let hwnd = panneau.hwnd as HWND;
        let mut affinite = 0;
        unsafe { GetWindowDisplayAffinity(hwnd, &mut affinite) };
        assert_eq!(affinite, WDA_EXCLUDEFROMCAPTURE, "absent des captures");
        assert_eq!(unsafe { GetForegroundWindow() }, devant, "le panneau ne prend pas le focus");
        let mut cadre: RECT = unsafe { zeroed() };
        unsafe { GetWindowRect(hwnd, &mut cadre) };
        assert!(panneau.contient(((cadre.left + cadre.right) / 2, (cadre.top + cadre.bottom) / 2)) && !panneau.contient((0, 0)));
        assert!(!panneau.fini.load(Ordering::SeqCst));
        unsafe { SendMessageW(hwnd, WM_COMMAND, ID_TERMINE, 0) };
        assert!(panneau.fini.load(Ordering::SeqCst));
        drop(panneau);
        assert_eq!(unsafe { IsWindow(hwnd) }, 0, "retiré à la fin");
    }

    #[test]
    fn capture_lit_l_ecran_sans_y_toucher() {
        dpi_reel();
        let (w, h) = unsafe { (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN)) };
        let image = capture_ecran(w, h - HAUT_BARRE_TACHES).unwrap();
        assert_eq!(image.rgb.len(), image.w * image.h * 3);
    }

    #[test]
    fn seules_nos_recuperations_sont_oubliees() {
        let racine = r"Software\AgentFormationEssai\DocumentRecovery";
        let ecrire = |nom: &str, chemin: &str| unsafe {
            let (cle, valeur) = (large(&format!(r"{racine}\{nom}")), large(nom));
            let octets: Vec<u8> = "xx".encode_utf16().chain(chemin.encode_utf16()).flat_map(u16::to_le_bytes).collect();
            let ok = RegSetKeyValueW(
                HKEY_CURRENT_USER,
                cle.as_ptr(),
                valeur.as_ptr(),
                REG_BINARY,
                octets.as_ptr().cast(),
                octets.len() as u32,
            );
            assert_eq!(ok, ERROR_SUCCESS);
        };
        ecrire("A", r"C:\Agent\Resultats\rejeu-1\word-01\tache-word-01.docx");
        ecrire("B", r"C:\Users\moi\Documents\rapport.docx");
        oublier_sous(racine, r"c:\agent\resultats");
        let existe = |nom: &str| unsafe {
            let mut h: HKEY = null_mut();
            let ok = RegOpenKeyExW(HKEY_CURRENT_USER, large(&format!(r"{racine}\{nom}")).as_ptr(), 0, KEY_READ, &mut h);
            if ok == ERROR_SUCCESS {
                RegCloseKey(h);
            }
            ok == ERROR_SUCCESS
        };
        let (a, b) = (existe("A"), existe("B"));
        unsafe { RegDeleteTreeW(HKEY_CURRENT_USER, large(r"Software\AgentFormationEssai").as_ptr()) };
        assert!(!a, "notre prise est oubliée");
        assert!(b, "le document de l'utilisateur reste récupérable");
    }

    #[test]
    fn enumeration_des_fenetres() {
        assert!(!fenetres().is_empty());
    }
}

#[cfg(test)]
mod garde_premier_plan {
    use super::autorise;

    #[test]
    fn aucune_entree_si_le_logiciel_n_est_plus_devant() {
        assert!(autorise(None, 7), "avant l'ouverture, rien à garder");
        assert!(autorise(Some(7), 7));
        assert!(!autorise(Some(7), 8), "quelqu'un d'autre est devant");
        assert!(!autorise(Some(7), 0), "aucune fenêtre devant");
    }
}
