//! Tout l'accès à Windows : entrées réelles, capture, fenêtres, raccourci global, groupe de processus.
//! `Reel` injecte de vraies entrées : seul `main` en construit un, jamais les tests.
use std::collections::HashSet;
use std::mem::{size_of, zeroed};
use std::path::Path;
use std::process::{Command, Stdio};
use std::ptr::{null, null_mut};
use std::sync::mpsc;
use std::thread::{self, JoinHandle};

use windows_sys::Win32::Foundation::*;
use windows_sys::Win32::Graphics::Gdi::*;
use windows_sys::Win32::System::JobObjects::*;
use windows_sys::Win32::System::Threading::*;
use windows_sys::Win32::UI::HiDpi::*;
use windows_sys::Win32::UI::Input::KeyboardAndMouse::*;
use windows_sys::Win32::UI::WindowsAndMessaging::*;
use windows_sys::core::BOOL;

use crate::ecran::Image;
use crate::gestes::{Arret, Bouton, Echec, Fenetre, Poste, R, banc};
use crate::rejeu::Tache;

const HAUT_BARRE_TACHES: i32 = 50;
const VK_F24_CODE: u16 = 0x87;
const VK_N: u16 = 0x4E;

pub struct Reel {
    arret: Arret,
    w: i32,
    h: i32,
    /// Le logiciel piloté. Une fois connu, aucune entrée ne part s'il n'est plus devant.
    cible: Option<u32>,
}

impl Reel {
    pub fn nouveau(arret: Arret) -> Self {
        dpi_reel();
        let (w, h) = unsafe { (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN)) };
        Self { arret, w, h, cible: None }
    }

    /// Quelqu'un a repris la main ou une autre fenêtre s'est mise devant : on arrête tout plutôt que d'agir ailleurs.
    fn peut_agir(&self) -> bool {
        let ok = autorise(self.cible, pid_devant());
        if !ok {
            let titre = fenetres().into_iter().find(|f| f.2 == pid_devant()).map(|f| f.1).unwrap_or_default();
            eprintln!("arrêt : fenêtre devant, pid {} « {titre} »", pid_devant());
            self.arret.declencher();
        }
        ok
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

fn fenetres() -> Vec<(isize, String, u32)> {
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
        (self.w, self.h)
    }

    fn position(&self) -> (i32, i32) {
        let mut p = POINT { x: 0, y: 0 };
        unsafe { GetCursorPos(&mut p) };
        (p.x, p.y)
    }

    fn deplacer(&mut self, x: i32, y: i32) {
        unsafe { SetCursorPos(x, y) };
    }

    fn bouton(&mut self, bouton: Bouton, bas: bool) {
        if bas && !self.peut_agir() {
            return;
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
        if bas && !self.peut_agir() {
            return;
        }
        unsafe { keybd_event(vk as u8, 0, if bas { 0 } else { KEYEVENTF_KEYUP }, 0) };
    }

    fn unicode(&mut self, unite: u16, haut: bool) {
        if !haut && !self.peut_agir() {
            return;
        }
        let drapeaux = KEYEVENTF_UNICODE | if haut { KEYEVENTF_KEYUP } else { 0 };
        let saisie = INPUT {
            r#type: INPUT_KEYBOARD,
            Anonymous: INPUT_0 { ki: KEYBDINPUT { wVk: 0, wScan: unite, dwFlags: drapeaux, time: 0, dwExtraInfo: 0 } },
        };
        unsafe { SendInput(1, &saisie, size_of::<INPUT>() as i32) };
    }

    fn vk_de(&self, car: char) -> u16 {
        (unsafe { VkKeyScanW(car as u16) } & 0xFF) as u16
    }

    fn capture(&mut self) -> R<Image> {
        self.arret.garde()?;
        capture_ecran(self.w, self.h - HAUT_BARRE_TACHES)
    }

    /// Ouvre le logiciel, fenêtre maximisée et au premier plan.
    fn ouvrir(&mut self, tache: &Tache, document: Option<&Path>) -> R<Fenetre> {
        self.cible = None;
        let avant: HashSet<isize> = fenetres().into_iter().map(|f| f.0).collect();
        let mut commande = Command::new(&tache.ouvrir[0]);
        commande.args(&tache.ouvrir[1..]).env_remove("ANTHROPIC_API_KEY");
        if let Some(document) = document {
            commande.arg(document);
        }
        commande.spawn().map_err(banc)?;
        let motifs: Vec<String> = tache.titre.to_lowercase().split('|').map(str::to_string).collect();
        for _ in 0..90 {
            let nouvelle = fenetres().into_iter().find(|(hwnd, titre, _)| {
                let titre = titre.to_lowercase();
                !avant.contains(hwnd) && motifs.iter().any(|m| titre.contains(m))
            });
            if let Some((hwnd, _, pid)) = nouvelle {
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
        Err(Echec::Banc(format!("fenêtre introuvable pour {}", tache.nom)))
    }

    fn titre(&self, fenetre: &Fenetre) -> String {
        fenetres().into_iter().find(|f| f.0 == fenetre.hwnd).map(|f| f.1).unwrap_or_default()
    }

    fn fermer(&mut self, fenetre: &Fenetre, tache: &Tache) -> R<()> {
        self.cible = None;
        let hwnd = fenetre.hwnd as HWND;
        let document = tache.document.is_some();
        let ouverte = || unsafe { IsWindow(hwnd) } != 0;
        unsafe { PostMessageW(hwnd, WM_CLOSE, 0, 0) };
        self.arret.pause(2.5)?;
        // La touche ne part que vers ce logiciel, jamais vers la fenêtre de quelqu'un d'autre.
        if document && ouverte() && pid_devant() == fenetre.pid {
            // Rejeu arrêté : « Ne pas enregistrer ».
            self.touche(VK_N, true);
            self.touche(VK_N, false);
            self.arret.pause(1.5)?;
        }
        if document && ouverte() {
            // ponytail: le document résiste, on coupe son processus s'il n'a pas d'autre fenêtre. Sinon il reste ouvert.
            let meme_sorte = classe(hwnd);
            let documents = fenetres().iter().filter(|f| f.2 == fenetre.pid && classe(f.0 as HWND) == meme_sorte).count();
            if documents == 1 {
                let _ = taskkill(&["/F", "/PID", &fenetre.pid.to_string()]);
            }
        }
        if let Some(processus) = &tache.processus {
            let _ = taskkill(&["/F", "/IM", processus]); // Une fenêtre modale empêche la fermeture normale.
        }
        Ok(())
    }
}

fn taskkill(args: &[&str]) -> std::io::Result<std::process::ExitStatus> {
    Command::new("taskkill").args(args).stdout(Stdio::null()).stderr(Stdio::null()).status()
}

/// Ctrl+Alt+Q arrête tout. Le fil dort dans la file de messages : la réaction ne dépend pas de la boucle de rejeu.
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

#[cfg(test)]
mod tests {
    use super::*;
    use crate::gestes::Echec;
    use std::time::{Duration, Instant};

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

    #[test]
    fn capture_lit_l_ecran_sans_y_toucher() {
        dpi_reel();
        let (w, h) = unsafe { (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN)) };
        let image = capture_ecran(w, h - HAUT_BARRE_TACHES).unwrap();
        assert_eq!(image.rgb.len(), image.w * image.h * 3);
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
