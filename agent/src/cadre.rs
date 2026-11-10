//! Quand l'agent prend la vraie souris (Word, Excel, PowerPoint), comme le computer use de Claude (décidé le 10/11) :
//! - avant, il demande la permission, avec un compte à rebours : sans réponse, il commence, pour qu'un poste dédié
//!   marche seul ; « Reporter » rend la demande à la file ;
//! - pendant, un liseré entoure l'écran et un bandeau dit de ne toucher à rien, avec un bouton qui arrête tout.
//!   Windows les retire de toute capture : ni le regard, ni le film ne les voient.
use std::cell::Cell;
use std::mem::zeroed;
use std::ptr::{null, null_mut};
use std::sync::mpsc;
use std::thread::{self, JoinHandle};

use windows_sys::Win32::Foundation::*;
use windows_sys::Win32::Graphics::Gdi::*;
use windows_sys::Win32::System::LibraryLoader::GetModuleHandleW;
use windows_sys::Win32::System::Threading::GetCurrentThreadId;
use windows_sys::Win32::UI::HiDpi::GetDpiForSystem;
use windows_sys::Win32::UI::WindowsAndMessaging::*;

use crate::gestes::Arret;
use crate::poste::large;

pub const SECONDES_PERMISSION: u32 = 15;
const ID_COMMENCER: usize = 1;
const ID_REPORTER: usize = 2;
const ID_ARRETER: usize = 3;
/// La couleur du computer use de Claude.
const ORANGE: u32 = 0x0057_77D9; // COLORREF : 0x00BBGGRR, soit #D97757
const TRANSPARENT: u32 = 0x00FF_00FF;
const EPAISSEUR: i32 = 6;
/// Le bandeau tient dans la bande de la barre des tâches, que les captures du regard laissent de côté (poste.rs).
const HAUT_BANDEAU: i32 = 46;
/// Le texte centré en hauteur (winuser.h), absent des fonctions de Windows déjà liées.
const SS_CENTERIMAGE: u32 = 0x200;

/// Ce que dit la question, seconde après seconde.
pub fn texte_permission(tache: &str, logiciel: &str, restant: u32) -> String {
    format!(
        "L'agent va prendre la souris et le clavier de ce poste, pour un tuto {logiciel} :\n« {tache} »\n\n\
         Ne touchez à rien pendant qu'il travaille. Il commence dans {restant} s.\n\
         « Reporter » rend la demande : il redemandera dans 10 minutes."
    )
}

struct Question {
    tache: String,
    logiciel: String,
    restant: Cell<u32>,
    commencer: Cell<bool>,
    texte: Cell<HWND>,
}

unsafe extern "system" fn rappel_question(hwnd: HWND, msg: u32, w: WPARAM, l: LPARAM) -> LRESULT {
    let q = unsafe { GetWindowLongPtrW(hwnd, GWLP_USERDATA) } as *const Question;
    if q.is_null() {
        return unsafe { DefWindowProcW(hwnd, msg, w, l) };
    }
    let q = unsafe { &*q };
    match msg {
        WM_TIMER => {
            let n = q.restant.get().saturating_sub(1);
            q.restant.set(n);
            if n == 0 {
                q.commencer.set(true);
                unsafe { DestroyWindow(hwnd) };
            } else {
                let t = large(&texte_permission(&q.tache, &q.logiciel, n));
                unsafe { SetWindowTextW(q.texte.get(), t.as_ptr()) };
            }
            0
        }
        WM_COMMAND if matches!(w & 0xFFFF, ID_COMMENCER | ID_REPORTER) => {
            q.commencer.set(w & 0xFFFF == ID_COMMENCER);
            unsafe { DestroyWindow(hwnd) };
            0
        }
        WM_CLOSE => {
            q.commencer.set(false); // Fermer, c'est ne pas vouloir maintenant.
            unsafe { DestroyWindow(hwnd) };
            0
        }
        WM_DESTROY => {
            unsafe { PostQuitMessage(0) };
            0
        }
        _ => unsafe { DefWindowProcW(hwnd, msg, w, l) },
    }
}

/// Rend vrai pour commencer : un clic sur « Commencer », ou personne au bout du compte à rebours.
pub fn permission(tache: &str, logiciel: &str, secondes: u32) -> bool {
    let q = Question {
        tache: tache.chars().take(200).collect(),
        logiciel: logiciel.into(),
        restant: Cell::new(secondes.max(1)),
        commencer: Cell::new(false),
        texte: Cell::new(null_mut()),
    };
    unsafe {
        let instance = GetModuleHandleW(null());
        let classe = large("AgentFormationPermission");
        let mut modele: WNDCLASSW = zeroed();
        modele.lpfnWndProc = Some(rappel_question);
        modele.hInstance = instance;
        modele.hCursor = LoadCursorW(null_mut(), IDC_ARROW);
        modele.hbrBackground = GetSysColorBrush(COLOR_BTNFACE);
        modele.lpszClassName = classe.as_ptr();
        RegisterClassW(&modele);
        let s = |v: i32| v * GetDpiForSystem() as i32 / 96;
        let (largeur, hauteur, marge, bouton_l, bouton_h) = (s(520), s(250), s(16), s(130), s(34));
        let police = CreateFontW(-s(15), 0, 0, 0, 400, 0, 0, 0, 1, 0, 0, 5, 0, large("Segoe UI").as_ptr());
        let style = WS_POPUP | WS_CAPTION | WS_SYSMENU;
        let mut cadre = RECT { left: 0, top: 0, right: largeur, bottom: hauteur };
        AdjustWindowRectEx(&mut cadre, style, 0, WS_EX_TOPMOST);
        let (w, h) = (cadre.right - cadre.left, cadre.bottom - cadre.top);
        let (ecran_l, ecran_h) = (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN));
        let titre = large("Agent-Formation · l'agent va prendre ce poste");
        let hwnd = CreateWindowExW(
            WS_EX_TOPMOST,
            classe.as_ptr(),
            titre.as_ptr(),
            style,
            (ecran_l - w) / 2,
            (ecran_h - h) / 2,
            w,
            h,
            null_mut(),
            null_mut(),
            instance,
            null(),
        );
        if hwnd.is_null() {
            return true; // Sans fenêtre, personne ne peut répondre : comme au bout du compte à rebours.
        }
        SetWindowLongPtrW(hwnd, GWLP_USERDATA, &q as *const Question as isize);
        let enfant = |sorte: &str, texte: &str, x, y, w, h, id: usize, defaut: bool| {
            let style = WS_CHILD | WS_VISIBLE | if defaut { BS_DEFPUSHBUTTON as u32 } else { 0 };
            let e = CreateWindowExW(0, large(sorte).as_ptr(), large(texte).as_ptr(), style, x, y, w, h, hwnd, id as HMENU, instance, null());
            SendMessageW(e, WM_SETFONT, police as usize, 1);
            e
        };
        let texte = texte_permission(&q.tache, &q.logiciel, q.restant.get());
        q.texte.set(enfant("STATIC", &texte, marge, marge, largeur - 2 * marge, hauteur - 3 * marge - bouton_h, 0, false));
        let y = hauteur - marge - bouton_h;
        enfant("BUTTON", "Reporter", largeur - marge - bouton_l, y, bouton_l, bouton_h, ID_REPORTER, false);
        enfant("BUTTON", "Commencer", largeur - 2 * (marge + bouton_l) + marge / 2, y, bouton_l, bouton_h, ID_COMMENCER, true);
        SetTimer(hwnd, 1, 1000, None);
        ShowWindow(hwnd, SW_SHOW);
        SetForegroundWindow(hwnd);
        let mut msg: MSG = zeroed();
        while GetMessageW(&mut msg, null_mut(), 0, 0) > 0 {
            if IsDialogMessageW(hwnd, &msg) == 0 {
                TranslateMessage(&msg);
                DispatchMessageW(&msg);
            }
        }
        DeleteObject(police);
    }
    q.commencer.get()
}

unsafe extern "system" fn rappel_lisere(hwnd: HWND, msg: u32, w: WPARAM, l: LPARAM) -> LRESULT {
    if msg == WM_PAINT {
        unsafe {
            let mut ps: PAINTSTRUCT = zeroed();
            let dc = BeginPaint(hwnd, &mut ps);
            let mut zone: RECT = zeroed();
            GetClientRect(hwnd, &mut zone);
            let (fond, couleur) = (CreateSolidBrush(TRANSPARENT), CreateSolidBrush(ORANGE));
            FillRect(dc, &zone, couleur);
            let dedans = RECT { left: EPAISSEUR, top: EPAISSEUR, right: zone.right - EPAISSEUR, bottom: zone.bottom - EPAISSEUR };
            FillRect(dc, &dedans, fond);
            DeleteObject(fond);
            DeleteObject(couleur);
            EndPaint(hwnd, &ps);
        }
        return 0;
    }
    unsafe { DefWindowProcW(hwnd, msg, w, l) }
}

unsafe extern "system" fn rappel_bandeau(hwnd: HWND, msg: u32, w: WPARAM, l: LPARAM) -> LRESULT {
    if msg == WM_COMMAND && w & 0xFFFF == ID_ARRETER {
        let arret = unsafe { GetWindowLongPtrW(hwnd, GWLP_USERDATA) } as *const Arret;
        if !arret.is_null() {
            unsafe { &*arret }.declencher(); // Comme Ctrl+Alt+Q : immédiat et définitif.
        }
        return 0;
    }
    unsafe { DefWindowProcW(hwnd, msg, w, l) }
}

/// Le liseré et le bandeau, le temps que l'agent tient le poste. Retirés à la fin, même après une panne.
pub struct Cadre {
    fil: u32,
    attente: Option<JoinHandle<()>>,
}

impl Cadre {
    pub fn montrer(arret: Arret) -> Result<Self, String> {
        let (envoi, reception) = mpsc::channel();
        let attente = thread::spawn(move || unsafe {
            let arret = Box::new(arret);
            let instance = GetModuleHandleW(null());
            let classe = |nom: &str, rappel: WNDPROC, fond| {
                let nom = large(nom);
                let mut modele: WNDCLASSW = zeroed();
                modele.lpfnWndProc = rappel;
                modele.hInstance = instance;
                modele.hCursor = LoadCursorW(null_mut(), IDC_ARROW);
                modele.hbrBackground = fond;
                modele.lpszClassName = nom.as_ptr();
                RegisterClassW(&modele);
                nom
            };
            let classe_lisere = classe("AgentFormationLisere", Some(rappel_lisere), null_mut());
            let classe_bandeau = classe("AgentFormationBandeau", Some(rappel_bandeau), CreateSolidBrush(ORANGE));
            let (l, h) = (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN));
            let commun = WS_EX_TOPMOST | WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE;
            // Les clics le traversent : il ne gêne ni l'agent, ni personne.
            let lisere = CreateWindowExW(
                commun | WS_EX_LAYERED | WS_EX_TRANSPARENT,
                classe_lisere.as_ptr(),
                null(),
                WS_POPUP,
                0,
                0,
                l,
                h,
                null_mut(),
                null_mut(),
                instance,
                null(),
            );
            let largeur = (l * 2 / 3).min(1100);
            let bandeau = CreateWindowExW(
                commun,
                classe_bandeau.as_ptr(),
                null(),
                WS_POPUP,
                (l - largeur) / 2,
                h - HAUT_BANDEAU - 2,
                largeur,
                HAUT_BANDEAU,
                null_mut(),
                null_mut(),
                instance,
                null(),
            );
            let caches = !lisere.is_null()
                && !bandeau.is_null()
                && SetWindowDisplayAffinity(lisere, WDA_EXCLUDEFROMCAPTURE) != 0
                && SetWindowDisplayAffinity(bandeau, WDA_EXCLUDEFROMCAPTURE) != 0;
            if !caches {
                // Visible dans la vidéo, il ne doit pas exister : on le dit, et l'agent ne prend pas le poste.
                let _ = envoi.send(Err(format!("cadre de l'agent impossible (erreur {})", GetLastError())));
                return;
            }
            SetLayeredWindowAttributes(lisere, TRANSPARENT, 0, LWA_COLORKEY);
            SetWindowLongPtrW(bandeau, GWLP_USERDATA, &*arret as *const Arret as isize);
            let police = CreateFontW(-(HAUT_BANDEAU * 2 / 5), 0, 0, 0, 600, 0, 0, 0, 1, 0, 0, 5, 0, large("Segoe UI").as_ptr());
            let bouton_l = HAUT_BANDEAU * 4;
            let message = large("L'agent utilise ce poste : ne touchez ni à la souris ni au clavier.");
            let texte = CreateWindowExW(
                0,
                large("STATIC").as_ptr(),
                message.as_ptr(),
                WS_CHILD | WS_VISIBLE | SS_CENTERIMAGE,
                12,
                0,
                largeur - bouton_l - 24,
                HAUT_BANDEAU,
                bandeau,
                null_mut(),
                instance,
                null(),
            );
            let bouton = CreateWindowExW(
                0,
                large("BUTTON").as_ptr(),
                large("Arrêter (Ctrl+Alt+Q)").as_ptr(),
                WS_CHILD | WS_VISIBLE,
                largeur - bouton_l - 6,
                6,
                bouton_l,
                HAUT_BANDEAU - 12,
                bandeau,
                ID_ARRETER as HMENU,
                instance,
                null(),
            );
            for e in [texte, bouton] {
                SendMessageW(e, WM_SETFONT, police as usize, 1);
            }
            ShowWindow(lisere, SW_SHOWNOACTIVATE);
            ShowWindow(bandeau, SW_SHOWNOACTIVATE);
            let _ = envoi.send(Ok(GetCurrentThreadId()));
            let mut msg: MSG = zeroed();
            while GetMessageW(&mut msg, null_mut(), 0, 0) > 0 {
                TranslateMessage(&msg);
                DispatchMessageW(&msg);
            }
            DestroyWindow(bandeau);
            DestroyWindow(lisere);
            DeleteObject(police);
        });
        match reception.recv() {
            Ok(Ok(fil)) => Ok(Self { fil, attente: Some(attente) }),
            Ok(Err(e)) => Err(e),
            Err(_) => Err("cadre de l'agent impossible".into()),
        }
    }
}

impl Drop for Cadre {
    fn drop(&mut self) {
        unsafe { PostThreadMessageW(self.fil, WM_QUIT, 0, 0) };
        if let Some(attente) = self.attente.take() {
            let _ = attente.join();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn la_question_dit_la_tache_le_temps_et_le_report() {
        let t = texte_permission("Mettre le titre en gras", "Word", 15);
        assert!(t.contains("« Mettre le titre en gras »") && t.contains("tuto Word"));
        assert!(t.contains("dans 15 s") && t.contains("10 minutes"));
    }

    /// Une vraie fenêtre, mais aucune entrée : la question se ferme seule et rend « commencer ».
    #[test]
    fn sans_reponse_le_compte_a_rebours_commence() {
        assert!(permission("essai", "Word", 1));
    }

    /// Le cadre s'ouvre, hors des captures, et se retire à la fin.
    #[test]
    fn cadre_hors_capture_et_retire() {
        let cadre = Cadre::montrer(Arret::default()).expect("cadre");
        drop(cadre);
    }
}
