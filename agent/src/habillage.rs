//! L'habillage de l'agent quand il prend le poste, sans aucune fenêtre native de Windows (retours du 10/11) :
//! - la permission, une carte aux couleurs de DemoBox ;
//! - un halo autour de ce qu'il pilote, comme Claude dans Chrome : tout l'écran au bureau, la fenêtre de son
//!   navigateur au web ;
//! - une pastille sous le curseur qui dit le geste (« Clic », « Saisie »), et un bandeau qui permet d'arrêter.
//!
//! Tout est dessiné ici, pixel par pixel, dans des fenêtres transparentes que les clics traversent (sauf les boutons),
//! et que Windows retire de toute capture : ni le regard, ni le film ne les voient.
use std::cell::RefCell;
use std::mem::zeroed;
use std::ptr::{null, null_mut};
use std::sync::Mutex;
use std::sync::mpsc;
use std::thread::{self, JoinHandle};
use std::time::Instant;

use windows_sys::Win32::Foundation::*;
use windows_sys::Win32::Graphics::Dwm::{DWMWA_EXTENDED_FRAME_BOUNDS, DwmGetWindowAttribute};
use windows_sys::Win32::Graphics::Gdi::*;
use windows_sys::Win32::System::LibraryLoader::GetModuleHandleW;
use windows_sys::Win32::System::SystemInformation::GetTickCount;
use windows_sys::Win32::System::Threading::GetCurrentThreadId;
use windows_sys::Win32::UI::HiDpi::GetDpiForSystem;
use windows_sys::Win32::UI::Input::KeyboardAndMouse::{GetLastInputInfo, LASTINPUTINFO, TME_LEAVE, TRACKMOUSEEVENT, TrackMouseEvent};
use windows_sys::Win32::UI::WindowsAndMessaging::*;

use crate::gestes::Arret;
use crate::poste::large;

// Les jetons de l'application (web/resources/assets/css/design-system/tokens.css), thème clair.
const MARQUE: u32 = 0xFA5D19; // --ds-brand, le seul accent
const MARQUE_CLAIRE: u32 = 0xFB783C; // la lueur du halo
const SURFACE: u32 = 0xFFFFFF;
const LABEL_1: u32 = 0x0B0B0B; // --ds-text-primary, aussi le fond du bouton principal
const LABEL_2: u32 = 0x515151; // --ds-text-secondary
const REMPLI: u32 = 0xF0F0F0;
const REMPLI_SURVOL: u32 = 0xE6E6E6;
const PRINCIPAL_SURVOL: u32 = 0x2B2B2B;
const RAYON_CARTE: f32 = 12.0; // --ds-radius-card
const RAYON_BOUTON: f32 = 8.0; // --ds-radius-base
const ROUGE: u32 = 0xC0392B;

/// Sans activité depuis ce temps, le poste est libre : le compte à rebours part (décidé le 10/11).
pub const INACTIF_MS: u32 = 60_000;
pub const COMPTE_S: u32 = 60;
/// Le bandeau du bureau tient dans la bande de la barre des tâches, que le regard ne capture pas (poste.rs).
const BANDE_BAS: i32 = 50;
const DUREE_GESTE: f64 = 1.4;
/// La souris a quitté la fenêtre (winuser.h) : absent des fonctions de Windows déjà liées.
const WM_MOUSELEAVE: u32 = 0x02A3;

// --- Ce que l'agent dit à l'habillage, d'où qu'il soit : le geste en cours, et au web la position de son curseur.
static GESTE: Mutex<Option<(&'static str, Instant)>> = Mutex::new(None);
static POINTE: Mutex<Option<(i32, i32)>> = Mutex::new(None);

pub fn geste(nom: &'static str) {
    *GESTE.lock().unwrap_or_else(|p| p.into_inner()) = Some((nom, Instant::now()));
}

/// Au web, le curseur de l'agent n'est pas la souris : sa position à l'écran, en pixels.
pub fn pointe(p: (i32, i32)) {
    *POINTE.lock().unwrap_or_else(|p| p.into_inner()) = Some(p);
}

/// Le nom d'un appui de souris, selon le bouton et le nombre de clics.
pub fn nom_clic(droit: bool, nombre: u32) -> &'static str {
    match (droit, nombre) {
        (true, _) => "Clic droit",
        (false, 2) => "Double clic",
        (false, n) if n >= 3 => "Triple clic",
        _ => "Clic",
    }
}

// --- Une toile : des pixels BGRA prémultipliés, où GDI peut aussi écrire du texte.
struct Toile {
    dc: HDC,
    bitmap: HBITMAP,
    ancien: HGDIOBJ,
    bits: *mut u32,
    w: i32,
    h: i32,
}

fn colorref(rgb: u32) -> u32 {
    ((rgb & 0xFF) << 16) | (rgb & 0xFF00) | ((rgb >> 16) & 0xFF)
}

/// La distance signée d'un point à un rectangle arrondi : négative dedans.
pub fn distance(px: f32, py: f32, (x, y, w, h): (f32, f32, f32, f32), r: f32) -> f32 {
    let (cx, cy) = (x + w / 2.0, y + h / 2.0);
    let (qx, qy) = ((px - cx).abs() - w / 2.0 + r, (py - cy).abs() - h / 2.0 + r);
    qx.max(0.0).hypot(qy.max(0.0)) + qx.max(qy).min(0.0) - r
}

impl Toile {
    fn nouvelle(w: i32, h: i32) -> Option<Self> {
        unsafe {
            let ecran = GetDC(null_mut());
            let dc = CreateCompatibleDC(ecran);
            ReleaseDC(null_mut(), ecran);
            let mut info: BITMAPINFO = zeroed();
            info.bmiHeader.biSize = size_of::<BITMAPINFOHEADER>() as u32;
            info.bmiHeader.biWidth = w;
            info.bmiHeader.biHeight = -h;
            info.bmiHeader.biPlanes = 1;
            info.bmiHeader.biBitCount = 32;
            info.bmiHeader.biCompression = BI_RGB;
            let mut bits = null_mut();
            let bitmap = CreateDIBSection(dc, &info, DIB_RGB_COLORS, &mut bits, null_mut(), 0);
            if bitmap.is_null() || bits.is_null() {
                DeleteDC(dc);
                return None;
            }
            let ancien = SelectObject(dc, bitmap);
            SetBkMode(dc, TRANSPARENT as i32);
            Some(Self { dc, bitmap, ancien, bits: bits.cast(), w, h })
        }
    }

    fn px(&mut self) -> &mut [u32] {
        unsafe { std::slice::from_raw_parts_mut(self.bits, (self.w * self.h) as usize) }
    }

    fn effacer(&mut self) {
        self.px().fill(0);
    }

    /// Une couleur posée par-dessus, à l'opacité `a`.
    fn poser(&mut self, i: usize, rgb: u32, a: f32) {
        let a = a.clamp(0.0, 1.0);
        let d = self.px()[i];
        let (sa, inv) = ((a * 255.0) as u32, 1.0 - a);
        let canal = |s: u32, d: u32| ((s as f32 * a) + d as f32 * inv) as u32;
        let r = canal((rgb >> 16) & 0xFF, (d >> 16) & 0xFF);
        let g = canal((rgb >> 8) & 0xFF, (d >> 8) & 0xFF);
        let b = canal(rgb & 0xFF, d & 0xFF);
        let da = (sa as f32 + ((d >> 24) & 0xFF) as f32 * inv) as u32;
        self.px()[i] = (da.min(255) << 24) | (r.min(255) << 16) | (g.min(255) << 8) | b.min(255);
    }

    fn rond(&mut self, zone: (f32, f32, f32, f32), r: f32, rgb: u32, opacite: f32) {
        let (x0, y0) = ((zone.0.floor() as i32).max(0), (zone.1.floor() as i32).max(0));
        let (x1, y1) = (((zone.0 + zone.2).ceil() as i32).min(self.w), ((zone.1 + zone.3).ceil() as i32).min(self.h));
        for y in y0..y1 {
            for x in x0..x1 {
                let couvre = (0.5 - distance(x as f32 + 0.5, y as f32 + 0.5, zone, r)).clamp(0.0, 1.0);
                if couvre > 0.0 {
                    self.poser((y * self.w + x) as usize, rgb, couvre * opacite);
                }
            }
        }
    }

    /// Une ombre douce sous une forme : elle s'éteint sur `flou` pixels.
    fn ombre(&mut self, zone: (f32, f32, f32, f32), r: f32, flou: f32, dy: f32, opacite: f32) {
        let z = (zone.0, zone.1 + dy, zone.2, zone.3);
        let (x0, y0) = (((z.0 - flou) as i32).max(0), ((z.1 - flou) as i32).max(0));
        let (x1, y1) = (((z.0 + z.2 + flou) as i32).min(self.w), ((z.1 + z.3 + flou) as i32).min(self.h));
        for y in y0..y1 {
            for x in x0..x1 {
                let d = distance(x as f32 + 0.5, y as f32 + 0.5, z, r).max(0.0);
                if d < flou {
                    let t = 1.0 - d / flou;
                    self.poser((y * self.w + x) as usize, 0, opacite * t * t);
                }
            }
        }
    }

    /// Le logo, carré de `cote` pixels : chaque point est la moyenne de ce qu'il couvre dans l'image.
    fn logo(&mut self, x0: i32, y0: i32, cote: i32) {
        let (n, octets) = logo();
        for y in 0..cote as usize {
            for x in 0..cote as usize {
                let bande = |v: usize| (v * n / cote as usize)..((v + 1) * n / cote as usize).max(v * n / cote as usize + 1);
                let (mut somme, mut points) = ([0f32; 4], 0f32);
                for (sx, sy) in bande(y).flat_map(|sy| bande(x).map(move |sx| (sx, sy))) {
                    let p = &octets[(sy * n + sx) * 4..][..4];
                    let a = p[3] as f32 / 255.0;
                    for k in 0..3 {
                        somme[k] += p[k] as f32 * a;
                    }
                    somme[3] += a;
                    points += 1.0;
                }
                if somme[3] > 0.0 {
                    let c = |k: usize| (somme[k] / somme[3]) as u32;
                    self.poser(((y0 + y as i32) * self.w + x0 + x as i32) as usize, (c(0) << 16) | (c(1) << 8) | c(2), somme[3] / points);
                }
            }
        }
    }

    /// Du texte, sur un fond déjà opaque : GDI efface l'alpha de ce qu'il touche, on le remet.
    fn texte(&mut self, texte: &str, police: HFONT, rgb: u32, zone: RECT, format: u32) {
        let (x0, y0) = (zone.left.max(0), zone.top.max(0));
        let (x1, y1) = (zone.right.min(self.w), zone.bottom.min(self.h));
        let w = self.w;
        let gardes: Vec<u32> = (y0..y1).flat_map(|y| (x0..x1).map(move |x| (y * w + x) as usize)).map(|i| self.px()[i] >> 24).collect();
        let mut z = zone;
        unsafe {
            SelectObject(self.dc, police);
            SetTextColor(self.dc, colorref(rgb));
            let t: Vec<u16> = texte.encode_utf16().collect();
            DrawTextW(self.dc, t.as_ptr(), t.len() as i32, &mut z, format | DT_NOPREFIX);
            GdiFlush();
        }
        let mut k = 0;
        for y in y0..y1 {
            for x in x0..x1 {
                let i = (y * w + x) as usize;
                let a = gardes[k];
                k += 1;
                if a == 255 {
                    let p = self.px()[i];
                    self.px()[i] = (p & 0x00FF_FFFF) | 0xFF00_0000;
                }
            }
        }
    }

    fn mesurer(&self, texte: &str, police: HFONT, largeur: i32, format: u32) -> (i32, i32) {
        let mut z = RECT { left: 0, top: 0, right: largeur, bottom: 0 };
        unsafe {
            SelectObject(self.dc, police);
            let t: Vec<u16> = texte.encode_utf16().collect();
            DrawTextW(self.dc, t.as_ptr(), t.len() as i32, &mut z, format | DT_CALCRECT | DT_NOPREFIX);
        }
        (z.right - z.left, z.bottom - z.top)
    }

    fn montrer(&self, hwnd: HWND, (x, y): (i32, i32), alpha: u8) {
        let source = POINT { x: 0, y: 0 };
        let position = POINT { x, y };
        let taille = SIZE { cx: self.w, cy: self.h };
        let melange = BLENDFUNCTION { BlendOp: AC_SRC_OVER as u8, BlendFlags: 0, SourceConstantAlpha: alpha, AlphaFormat: AC_SRC_ALPHA as u8 };
        unsafe { UpdateLayeredWindow(hwnd, null_mut(), &position, &taille, self.dc, &source, 0, &melange, ULW_ALPHA) };
    }
}

impl Drop for Toile {
    fn drop(&mut self) {
        unsafe {
            SelectObject(self.dc, self.ancien);
            DeleteObject(self.bitmap);
            DeleteDC(self.dc);
        }
    }
}

// Inter et Newsreader (OFL, licences dans marque/), tirées des mêmes fichiers que le site : le poste ne les a pas.
const TEXTE: &str = "DemoBox Texte";
const GRAS: &str = "DemoBox Gras";
const TITRE: &str = "DemoBox Titre";

fn police(taille: i32, famille: &str) -> HFONT {
    static CHARGEES: std::sync::Once = std::sync::Once::new();
    CHARGEES.call_once(|| {
        let fichiers: [&[u8]; 3] = [include_bytes!("../marque/texte.ttf"), include_bytes!("../marque/gras.ttf"), include_bytes!("../marque/titre.ttf")];
        for f in fichiers {
            let mut n = 0;
            // Pour ce programme seul. En cas d'échec, Windows prend sa propre police.
            unsafe { AddFontMemResourceEx(f.as_ptr().cast(), f.len() as u32, null(), &mut n) };
        }
    });
    unsafe { CreateFontW(-taille, 0, 0, 0, 400, 0, 0, 0, 1, 0, 0, CLEARTYPE_QUALITY as u32, 0, large(famille).as_ptr()) }
}

/// Le logo de DemoBox : sa largeur et ses pixels RGBA.
fn logo() -> &'static (usize, Vec<u8>) {
    static LOGO: std::sync::OnceLock<(usize, Vec<u8>)> = std::sync::OnceLock::new();
    LOGO.get_or_init(|| {
        let mut lecteur = png::Decoder::new(std::io::Cursor::new(include_bytes!("../marque/logo.png"))).read_info().expect("logo lisible");
        let mut octets = vec![0; lecteur.output_buffer_size().expect("taille du logo")];
        let info = lecteur.next_frame(&mut octets).expect("logo entier");
        (info.width as usize, octets)
    })
}

fn echelle() -> f32 {
    unsafe { GetDpiForSystem() as f32 / 96.0 }
}

fn fenetre(classe: &[u16], etendu: u32, proprietaire: HWND) -> HWND {
    unsafe {
        let hwnd = CreateWindowExW(etendu, classe.as_ptr(), null(), WS_POPUP, 0, 0, 1, 1, null_mut(), null_mut(), GetModuleHandleW(null()), null());
        if !hwnd.is_null() {
            SetWindowDisplayAffinity(hwnd, WDA_EXCLUDEFROMCAPTURE);
            if !proprietaire.is_null() {
                // Au web, l'habillage suit la fenêtre du navigateur : au-dessus d'elle, jamais au-dessus des autres.
                SetWindowLongPtrW(hwnd, GWLP_HWNDPARENT, proprietaire as isize);
            }
        }
        hwnd
    }
}

fn classe(nom: &str, rappel: WNDPROC) -> Vec<u16> {
    let nom = large(nom);
    unsafe {
        let mut modele: WNDCLASSW = zeroed();
        modele.lpfnWndProc = rappel;
        modele.hInstance = GetModuleHandleW(null());
        modele.hCursor = LoadCursorW(null_mut(), IDC_ARROW);
        modele.lpszClassName = nom.as_ptr();
        RegisterClassW(&modele); // Déjà faite : sans effet.
    }
    nom
}

fn dedans(z: (f32, f32, f32, f32), x: i32, y: i32) -> bool {
    let (x, y) = (x as f32, y as f32);
    x >= z.0 && x <= z.0 + z.2 && y >= z.1 && y <= z.1 + z.3
}

// ===================================================================== La permission

/// Où en est la question, à l'instant `maintenant` (millisecondes de `GetTickCount`).
#[derive(Debug, PartialEq)]
pub enum Attente {
    /// Quelqu'un utilise le poste : l'agent attend un clic.
    Accord,
    /// Le poste est libre : il commence dans tant de secondes.
    Compte(u32),
    Commencer,
}

/// Le compte à rebours part quand le poste est resté libre `inactif` ms, et pas avant l'apparition de la question.
/// Toute activité le remet à zéro.
pub fn attente(maintenant: u32, derniere_activite: u32, montre: u32, inactif: u32, compte_ms: u32) -> Attente {
    let depuis_activite = maintenant.wrapping_sub(derniere_activite);
    if depuis_activite < inactif {
        return Attente::Accord;
    }
    let libre_depuis = derniere_activite.wrapping_add(inactif);
    // Le départ : le plus tard entre l'apparition et le moment où le poste est devenu libre.
    let depart = if libre_depuis.wrapping_sub(montre) as i32 > 0 { libre_depuis } else { montre };
    let ecoule = maintenant.wrapping_sub(depart);
    match compte_ms.checked_sub(ecoule) {
        Some(reste) if reste > 0 => Attente::Compte(reste.div_ceil(1000)),
        _ => Attente::Commencer,
    }
}

/// L'ombre autour d'une carte : sa fenêtre est plus grande qu'elle de chaque côté.
const OMBRE: f32 = 28.0;

pub fn bord_ombre() -> i32 {
    (OMBRE * echelle()) as i32
}

/// Une carte de marque, à la place des boîtes de Windows : un titre, quelques paragraphes, un ou deux boutons.
/// Avec `compte`, c'est la permission : elle dit si l'agent attend un clic ou commence bientôt.
struct Question {
    titre: String,
    lignes: Vec<String>,
    erreur: bool,
    secondaire: Option<&'static str>,
    principal: &'static str,
    /// En bas à droite, pour laisser voir le logiciel, au lieu du centre.
    coin: bool,
    /// Quand la carte est apparue, après combien d'inactivité et en combien de temps l'agent commence seul.
    compte: Option<(u32, u32, u32)>,
    survol: Option<usize>,
    choix: Option<bool>,
    hwnd: HWND,
    /// Les boutons dessinés : le principal toujours en dernier.
    boutons: Vec<(f32, f32, f32, f32)>,
    position: (i32, i32),
}

thread_local! {
    static QUESTION: RefCell<Option<Question>> = const { RefCell::new(None) };
    static SCENE: RefCell<Option<Scene>> = const { RefCell::new(None) };
}

fn derniere_activite() -> u32 {
    let mut info = LASTINPUTINFO { cbSize: size_of::<LASTINPUTINFO>() as u32, dwTime: 0 };
    unsafe { GetLastInputInfo(&mut info) };
    info.dwTime
}

/// Dessine la carte et rend la zone de ses deux boutons : Reporter, Commencer.
fn dessiner_question(q: &mut Question) {
    let s = echelle();
    let v = |x: f32| x * s;
    let (largeur, marge, ombre) = (v(440.0), v(28.0), v(OMBRE));
    let (titre, corps, petit, bouton) = (police(v(18.0) as i32, GRAS), police(v(14.0) as i32, TEXTE), police(v(13.0) as i32, GRAS), police(v(14.0) as i32, GRAS));
    let marque = police(v(18.0) as i32, TITRE);
    let Some(mesure) = Toile::nouvelle(1, 1) else { return };
    let interieur = (largeur - 2.0 * marge) as i32;
    let fmt = DT_WORDBREAK;
    let hauteurs: Vec<i32> = q.lignes.iter().map(|l| mesure.mesurer(l, corps, interieur, fmt).1 + v(6.0) as i32).collect();
    let etat = q.compte.map(|(montre, inactif, compte_ms)| attente(unsafe { GetTickCount() }, derniere_activite(), montre, inactif, compte_ms));
    let statut = etat.as_ref().map(|e| match e {
        Attente::Accord => "L'agent attend votre accord.".to_string(),
        Attente::Compte(n) => format!("Ce poste est libre : l'agent commence dans {n} s."),
        Attente::Commencer => "L'agent commence.".to_string(),
    });
    if etat == Some(Attente::Commencer) && q.choix.is_none() {
        q.choix = Some(true);
    }
    let h_bouton = v(36.0);
    let h_statut = if statut.is_some() { v(28.0) } else { 0.0 };
    let hauteur = marge + v(22.0) + v(12.0) + v(28.0) + v(10.0) + hauteurs.iter().sum::<i32>() as f32 + h_statut + v(18.0) + h_bouton + marge;
    let (w, h) = ((largeur + 2.0 * ombre) as i32, (hauteur + 2.0 * ombre) as i32);
    let Some(mut t) = Toile::nouvelle(w, h) else { return };
    t.effacer();
    let carte = (ombre, ombre, largeur, hauteur);
    t.ombre(carte, v(RAYON_CARTE), v(24.0), v(6.0), 0.16);
    // Le filet (--ds-border), puis la surface.
    t.rond((carte.0 - s, carte.1 - s, carte.2 + 2.0 * s, carte.3 + 2.0 * s), v(RAYON_CARTE) + s, LABEL_1, 0.10);
    t.rond(carte, v(RAYON_CARTE), SURFACE, 1.0);
    let (x, mut y) = ((ombre + marge) as i32, (ombre + marge) as i32);
    // La marque : le logo et le nom, comme en haut de l'application.
    t.logo(x, y + v(1.5) as i32, v(22.0) as i32);
    let ligne = |y: i32, hauteur: f32| RECT { left: x, top: y, right: x + interieur, bottom: y + hauteur as i32 };
    t.texte("DemoBox", marque, LABEL_1, RECT { left: x + v(30.0) as i32, ..ligne(y, v(22.0)) }, DT_SINGLELINE | DT_VCENTER);
    y += v(22.0 + 12.0) as i32;
    t.texte(&q.titre, titre, if q.erreur { ROUGE } else { LABEL_1 }, ligne(y, v(28.0)), DT_SINGLELINE | DT_VCENTER | DT_END_ELLIPSIS);
    y += v(28.0 + 10.0) as i32;
    for (l, hl) in q.lignes.iter().zip(&hauteurs) {
        t.texte(l, corps, LABEL_2, ligne(y, *hl as f32), fmt);
        y += hl;
    }
    if let Some(statut) = &statut {
        y += v(8.0) as i32;
        let couleur = if etat == Some(Attente::Accord) { LABEL_2 } else { LABEL_1 };
        t.texte(statut, petit, couleur, ligne(y, v(20.0)), DT_SINGLELINE | DT_VCENTER);
    }
    // Les boutons, à droite : le secondaire (neutre), puis le principal (noir), comme dans l'application.
    let by = ombre + hauteur - marge - h_bouton;
    let texte_l = |s: &str| mesure.mesurer(s, bouton, 1000, DT_SINGLELINE).0 as f32 + v(40.0);
    let lp = texte_l(q.principal);
    let principal = (ombre + largeur - marge - lp, by, lp, h_bouton);
    let zone = |z: (f32, f32, f32, f32)| RECT { left: z.0 as i32, top: z.1 as i32, right: (z.0 + z.2) as i32, bottom: (z.1 + z.3) as i32 };
    q.boutons.clear();
    if let Some(secondaire) = q.secondaire {
        let ls = texte_l(secondaire);
        let b = (principal.0 - v(10.0) - ls, by, ls, h_bouton);
        t.rond(b, v(RAYON_BOUTON), if q.survol == Some(0) { REMPLI_SURVOL } else { REMPLI }, 1.0);
        t.texte(secondaire, bouton, LABEL_1, zone(b), DT_SINGLELINE | DT_VCENTER | DT_CENTER);
        q.boutons.push(b);
    }
    let survole = q.survol == Some(q.boutons.len());
    t.rond(principal, v(RAYON_BOUTON), if survole { PRINCIPAL_SURVOL } else { LABEL_1 }, 1.0);
    t.texte(q.principal, bouton, SURFACE, zone(principal), DT_SINGLELINE | DT_VCENTER | DT_CENTER);
    q.boutons.push(principal);
    let (ecran_l, ecran_h) = unsafe { (GetSystemMetrics(SM_CXSCREEN), GetSystemMetrics(SM_CYSCREEN)) };
    q.position = if q.coin {
        let mut travail: RECT = unsafe { zeroed() };
        unsafe { SystemParametersInfoW(SPI_GETWORKAREA, 0, (&mut travail as *mut RECT).cast(), 0) };
        (travail.right - w, travail.bottom - h)
    } else {
        ((ecran_l - w) / 2, (ecran_h - h) / 2)
    };
    t.montrer(q.hwnd, q.position, 255);
    unsafe {
        for p in [titre, corps, petit, bouton, marque] {
            DeleteObject(p);
        }
    }
}

unsafe extern "system" fn rappel_question(hwnd: HWND, msg: u32, w: WPARAM, l: LPARAM) -> LRESULT {
    let (x, y) = ((l & 0xFFFF) as i16 as i32, ((l >> 16) & 0xFFFF) as i16 as i32);
    // Dessiner fait envoyer des messages à cette même fenêtre : ceux-là vont à Windows, sans relire la question.
    let fini = QUESTION.with(|c| {
        let Ok(mut q) = c.try_borrow_mut() else { return false };
        let Some(q) = q.as_mut() else { return false };
        match msg {
            WM_TIMER => dessiner_question(q),
            WM_MOUSEMOVE => {
                let survol = q.boutons.iter().position(|b| dedans(*b, x, y));
                if survol != q.survol {
                    q.survol = survol;
                    dessiner_question(q);
                }
                let mut suivi = TRACKMOUSEEVENT { cbSize: size_of::<TRACKMOUSEEVENT>() as u32, dwFlags: TME_LEAVE, hwndTrack: hwnd, dwHoverTime: 0 };
                unsafe { TrackMouseEvent(&mut suivi) };
            }
            WM_MOUSELEAVE if q.survol.is_some() => {
                q.survol = None;
                dessiner_question(q);
            }
            WM_SETCURSOR if q.survol.is_some() => unsafe {
                SetCursor(LoadCursorW(null_mut(), IDC_HAND));
            },
            WM_LBUTTONUP => {
                if let Some(i) = q.boutons.iter().position(|b| dedans(*b, x, y)) {
                    q.choix = Some(i == q.boutons.len() - 1);
                }
            }
            _ => return false,
        }
        q.choix.is_some()
    });
    if fini {
        unsafe { DestroyWindow(hwnd) };
        return 0;
    }
    match msg {
        WM_DESTROY => {
            unsafe { PostQuitMessage(0) };
            0
        }
        WM_SETCURSOR if QUESTION.with(|c| c.try_borrow().is_ok_and(|q| q.as_ref().is_some_and(|q| q.survol.is_some()))) => 1,
        _ => unsafe { DefWindowProcW(hwnd, msg, w, l) },
    }
}

/// Rend vrai pour commencer : un clic sur « Commencer », ou un poste resté libre jusqu'au bout du compte à rebours.
/// Elle ne prend jamais le focus : ce que tape la personne ne part pas dedans.
pub fn permission(tache: &str, logiciel: &str) -> bool {
    permission_avec(tache, logiciel, INACTIF_MS, COMPTE_S * 1000)
}

pub fn permission_avec(tache: &str, logiciel: &str, inactif: u32, compte_ms: u32) -> bool {
    let tache: String = tache.chars().take(160).collect();
    let lignes = vec![
        format!("Pour un tuto {logiciel} : « {tache} »"),
        "Il prend la souris et le clavier. Ne touchez à rien pendant qu'il travaille.".to_string(),
    ];
    // Sans fenêtre, personne ne peut répondre : comme au bout du compte à rebours.
    carte("L'agent va utiliser ce poste", lignes, false, Some("Reporter"), "Commencer", Some((unsafe { GetTickCount() }, inactif, compte_ms)))
        .unwrap_or(true)
}

/// Une question de l'agent, dans une carte de marque : vrai pour « oui ». Fermée sans réponse, c'est non.
pub fn demander(titre: &str, texte: &str, oui: &'static str, non: &'static str) -> bool {
    carte(titre, paragraphes(texte), false, Some(non), oui, None).unwrap_or(false)
}

/// Ce que la personne doit savoir, dans une carte de marque.
pub fn informer(titre: &str, texte: &str, erreur: bool) {
    let _ = carte(titre, paragraphes(texte), erreur, None, "Compris", None);
}

fn paragraphes(texte: &str) -> Vec<String> {
    texte.split("\n\n").map(str::trim).filter(|p| !p.is_empty()).map(String::from).collect()
}

/// La carte, au centre de l'écran, jusqu'à un clic. Rien si Windows ne peut pas l'ouvrir.
fn carte(
    titre: &str,
    lignes: Vec<String>,
    erreur: bool,
    secondaire: Option<&'static str>,
    principal: &'static str,
    compte: Option<(u32, u32, u32)>,
) -> Option<bool> {
    ouvrir_carte(titre, lignes, erreur, secondaire, principal, compte, false, |_| ())
}

/// C14 : la consigne et « J'ai terminé », en bas à droite, sans jamais prendre le focus. `pret` reçoit la fenêtre dès
/// qu'elle se montre. Vrai si la personne a cliqué, rien si Windows refuse de la cacher des captures.
pub fn consigne(texte: &str, pret: impl FnOnce(isize)) -> Option<bool> {
    ouvrir_carte("À vous de jouer", paragraphes(texte), false, None, "J'ai terminé", None, true, pret)
}

#[allow(clippy::too_many_arguments)]
fn ouvrir_carte(
    titre: &str,
    lignes: Vec<String>,
    erreur: bool,
    secondaire: Option<&'static str>,
    principal: &'static str,
    compte: Option<(u32, u32, u32)>,
    coin: bool,
    pret: impl FnOnce(isize),
) -> Option<bool> {
    let nom = classe("AgentFormationPermission", Some(rappel_question));
    let hwnd = fenetre(&nom, WS_EX_LAYERED | WS_EX_TOPMOST | WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE, null_mut());
    if hwnd.is_null() {
        return None;
    }
    let mut affinite = 0u32;
    if coin && (unsafe { GetWindowDisplayAffinity(hwnd, &mut affinite) } == 0 || affinite != WDA_EXCLUDEFROMCAPTURE) {
        unsafe { DestroyWindow(hwnd) };
        return None; // Visible dans la vidéo, la consigne ne doit pas exister.
    }
    let mut q = Question {
        titre: titre.into(),
        lignes,
        erreur,
        secondaire,
        principal,
        coin,
        compte,
        survol: None,
        choix: None,
        hwnd,
        boutons: Vec::new(),
        position: (0, 0),
    };
    dessiner_question(&mut q);
    QUESTION.set(Some(q));
    unsafe {
        ShowWindow(hwnd, SW_SHOWNOACTIVATE);
        SetTimer(hwnd, 1, 250, None);
        pret(hwnd as isize);
        let mut msg: MSG = zeroed();
        while GetMessageW(&mut msg, null_mut(), 0, 0) > 0 {
            TranslateMessage(&msg);
            DispatchMessageW(&msg);
        }
        DestroyWindow(hwnd); // Fermée de l'extérieur (WM_QUIT) ; sinon elle l'est déjà, sans effet.
    }
    Some(QUESTION.take().and_then(|q| q.choix).unwrap_or(false))
}

// ===================================================================== Le halo, le bandeau, la pastille du geste

/// Ce que l'habillage entoure : tout l'écran (bureau), ou la fenêtre du navigateur de l'agent (web).
#[derive(Clone, Copy)]
pub enum Portee {
    Ecran,
    Fenetre(isize),
}

struct Scene {
    portee: Portee,
    arret: Arret,
    halo: HWND,
    bandeau: HWND,
    pastille: HWND,
    zone: RECT,
    toile_halo: Option<Toile>,
    arreter: (f32, f32, f32, f32),
    survol: bool,
    debut: Instant,
}

/// L'éclat du halo à `d` pixels du bord : un filet plein, puis une lueur qui s'éteint.
pub fn eclat(d: f32, filet: f32, lueur: f32) -> f32 {
    if d < filet {
        return 1.0;
    }
    let t = 1.0 - (d - filet) / lueur;
    if t <= 0.0 { 0.0 } else { 0.55 * t * t }
}

fn dessiner_halo(scene: &mut Scene) {
    let (w, h) = (scene.zone.right - scene.zone.left, scene.zone.bottom - scene.zone.top);
    if w <= 0 || h <= 0 {
        return;
    }
    let s = echelle();
    let (filet, lueur) = (2.0 * s, 26.0 * s);
    let fond = (filet + lueur) as i32 + 1;
    let Some(mut t) = Toile::nouvelle(w, h) else { return };
    t.effacer();
    for y in 0..h {
        let bord_y = y.min(h - 1 - y);
        // Loin des bords haut et bas, seules les bandes gauche et droite comptent.
        let colonnes: Vec<i32> = if bord_y < fond { (0..w).collect() } else { (0..fond.min(w)).chain((w - fond).max(0)..w).collect() };
        for x in colonnes {
            let d = x.min(w - 1 - x).min(bord_y) as f32;
            let a = eclat(d, filet, lueur);
            if a > 0.0 {
                let i = (y * w + x) as usize;
                t.poser(i, if d < filet { MARQUE } else { MARQUE_CLAIRE }, a);
            }
        }
    }
    scene.toile_halo = Some(t);
}

fn dessiner_bandeau(scene: &mut Scene) {
    let s = echelle();
    let web = matches!(scene.portee, Portee::Fenetre(_));
    let message = if web {
        "L'agent travaille dans cette fenêtre · vous pouvez continuer ailleurs"
    } else {
        "L'agent utilise ce poste · ne touchez ni à la souris ni au clavier"
    };
    // Au bureau, le bandeau tient dans la bande que le regard ne capture pas : sa hauteur est en pixels réels.
    let h_pill = if web { 40.0 * s } else { (BANDE_BAS - 10) as f32 };
    let (corps, gras) = (police((h_pill * 0.35) as i32, TEXTE), police((h_pill * 0.35) as i32, GRAS));
    let Some(mesure) = Toile::nouvelle(1, 1) else { return };
    let (lm, _) = mesure.mesurer(message, corps, 4000, DT_SINGLELINE);
    let (la, _) = mesure.mesurer("Arrêter", gras, 1000, DT_SINGLELINE);
    let pad = h_pill * 0.45;
    let point = h_pill * 0.22;
    let b_h = h_pill - 10.0;
    let b_l = la as f32 + b_h;
    let l_pill = pad + point + pad * 0.6 + lm as f32 + pad * 0.8 + b_l + 5.0;
    let ombre = 12.0 * s;
    let (w, h) = ((l_pill + 2.0 * ombre) as i32, (h_pill + 2.0 * ombre) as i32);
    let Some(mut t) = Toile::nouvelle(w, h) else { return };
    t.effacer();
    let pill = (ombre, ombre, l_pill, h_pill);
    t.ombre(pill, h_pill / 2.0, 10.0 * s, 3.0 * s, 0.22);
    t.rond(pill, h_pill / 2.0, LABEL_1, 1.0);
    let cy = ombre + h_pill / 2.0;
    t.rond((ombre + pad, cy - point / 2.0, point, point), point / 2.0, MARQUE, 1.0);
    let tx = (ombre + pad + point + pad * 0.6) as i32;
    t.texte(message, corps, SURFACE, RECT { left: tx, top: ombre as i32, right: tx + lm + 2, bottom: (ombre + h_pill) as i32 }, DT_SINGLELINE | DT_VCENTER);
    let bouton = (ombre + l_pill - 5.0 - b_l, cy - b_h / 2.0, b_l, b_h);
    t.rond(bouton, b_h / 2.0, if scene.survol { REMPLI_SURVOL } else { SURFACE }, 1.0);
    let zone = RECT { left: bouton.0 as i32, top: bouton.1 as i32, right: (bouton.0 + bouton.2) as i32, bottom: (bouton.1 + bouton.3) as i32 };
    t.texte("Arrêter", gras, LABEL_1, zone, DT_SINGLELINE | DT_VCENTER | DT_CENTER);
    scene.arreter = bouton;
    let z = scene.zone;
    let x = z.left + (z.right - z.left - w) / 2;
    let y = if web { z.bottom - h - (8.0 * s) as i32 } else { (unsafe { GetSystemMetrics(SM_CYSCREEN) }) - h + ombre as i32 - 5 };
    t.montrer(scene.bandeau, (x, y), 255);
    unsafe {
        DeleteObject(corps);
        DeleteObject(gras);
    }
}

fn dessiner_pastille(scene: &Scene, nom: &str, alpha: u8) {
    let s = echelle();
    let gras = police((12.5 * s) as i32, GRAS);
    let Some(mesure) = Toile::nouvelle(1, 1) else { return };
    let (l, _) = mesure.mesurer(nom, gras, 1000, DT_SINGLELINE);
    let (h_p, pad, ombre) = (24.0 * s, 10.0 * s, 8.0 * s);
    let l_p = l as f32 + 2.0 * pad;
    let (w, h) = ((l_p + 2.0 * ombre) as i32, (h_p + 2.0 * ombre) as i32);
    let Some(mut t) = Toile::nouvelle(w, h) else { return };
    t.effacer();
    let pill = (ombre, ombre, l_p, h_p);
    t.ombre(pill, h_p / 2.0, 6.0 * s, 2.0 * s, 0.25);
    t.rond(pill, h_p / 2.0, LABEL_1, 1.0);
    let zone = RECT { left: ombre as i32, top: ombre as i32, right: (ombre + l_p) as i32, bottom: (ombre + h_p) as i32 };
    t.texte(nom, gras, SURFACE, zone, DT_SINGLELINE | DT_VCENTER | DT_CENTER);
    let curseur = match scene.portee {
        Portee::Ecran => {
            let mut p = POINT { x: 0, y: 0 };
            unsafe { GetCursorPos(&mut p) };
            Some((p.x, p.y))
        }
        Portee::Fenetre(_) => *POINTE.lock().unwrap_or_else(|p| p.into_inner()),
    };
    if let Some((cx, cy)) = curseur {
        t.montrer(scene.pastille, (cx + (14.0 * s) as i32 - ombre as i32, cy + (20.0 * s) as i32 - ombre as i32), alpha);
    }
    unsafe { DeleteObject(gras) };
}

/// La zone de la fenêtre du navigateur telle qu'on la voit, sans ses bords invisibles.
fn bornes(hwnd: isize) -> Option<RECT> {
    let mut r: RECT = unsafe { zeroed() };
    let lu = unsafe {
        DwmGetWindowAttribute(hwnd as HWND, DWMWA_EXTENDED_FRAME_BOUNDS as u32, (&mut r as *mut RECT).cast(), size_of::<RECT>() as u32)
    };
    (lu == 0 && unsafe { IsWindow(hwnd as HWND) != 0 && IsIconic(hwnd as HWND) == 0 }).then_some(r)
}

fn tic(scene: &mut Scene) {
    let zone = match scene.portee {
        Portee::Ecran => Some(RECT { left: 0, top: 0, right: unsafe { GetSystemMetrics(SM_CXSCREEN) }, bottom: unsafe { GetSystemMetrics(SM_CYSCREEN) } }),
        Portee::Fenetre(h) => bornes(h),
    };
    let Some(zone) = zone else {
        // Navigateur réduit ou fermé : l'habillage se cache avec lui.
        for h in [scene.halo, scene.bandeau, scene.pastille] {
            unsafe { ShowWindow(h, SW_HIDE) };
        }
        scene.zone = RECT { left: 0, top: 0, right: 0, bottom: 0 };
        return;
    };
    let neuve = (zone.left, zone.top, zone.right, zone.bottom) != (scene.zone.left, scene.zone.top, scene.zone.right, scene.zone.bottom);
    if neuve {
        scene.zone = zone;
        dessiner_halo(scene);
        dessiner_bandeau(scene);
        for h in [scene.halo, scene.bandeau] {
            unsafe { ShowWindow(h, SW_SHOWNOACTIVATE) };
        }
    }
    // Le halo respire, doucement, comme celui de Claude dans Chrome.
    let phase = (scene.debut.elapsed().as_secs_f32() * std::f32::consts::TAU / 2.4).sin();
    if let Some(t) = &scene.toile_halo {
        t.montrer(scene.halo, (zone.left, zone.top), (205.0 + 50.0 * phase) as u8);
    }
    let geste = *GESTE.lock().unwrap_or_else(|p| p.into_inner());
    match geste.map(|(nom, t)| (nom, t.elapsed().as_secs_f64())) {
        Some((nom, age)) if age < DUREE_GESTE => {
            let fondu = ((DUREE_GESTE - age) / 0.3).min(1.0);
            dessiner_pastille(scene, nom, (255.0 * fondu) as u8);
            unsafe { ShowWindow(scene.pastille, SW_SHOWNOACTIVATE) };
        }
        _ => unsafe {
            ShowWindow(scene.pastille, SW_HIDE);
        },
    }
}

unsafe extern "system" fn rappel_scene(hwnd: HWND, msg: u32, w: WPARAM, l: LPARAM) -> LRESULT {
    let (x, y) = ((l & 0xFFFF) as i16 as i32, ((l >> 16) & 0xFFFF) as i16 as i32);
    let traite = SCENE.with(|c| {
        let Ok(mut s) = c.try_borrow_mut() else { return false };
        let Some(s) = s.as_mut() else { return false };
        match msg {
            WM_TIMER => tic(s),
            WM_MOUSEMOVE if hwnd == s.bandeau => {
                let survol = dedans(s.arreter, x, y);
                if survol != s.survol {
                    s.survol = survol;
                    dessiner_bandeau(s);
                }
                let mut suivi = TRACKMOUSEEVENT { cbSize: size_of::<TRACKMOUSEEVENT>() as u32, dwFlags: TME_LEAVE, hwndTrack: hwnd, dwHoverTime: 0 };
                unsafe { TrackMouseEvent(&mut suivi) };
            }
            WM_MOUSELEAVE if hwnd == s.bandeau && s.survol => {
                s.survol = false;
                dessiner_bandeau(s);
            }
            WM_LBUTTONUP if hwnd == s.bandeau && dedans(s.arreter, x, y) => s.arret.declencher(), // comme Ctrl+Alt+Q
            WM_SETCURSOR if hwnd == s.bandeau && s.survol => unsafe {
                SetCursor(LoadCursorW(null_mut(), IDC_HAND));
            },
            _ => return false,
        }
        true
    });
    if traite && msg == WM_SETCURSOR {
        return 1;
    }
    if traite {
        return 0;
    }
    unsafe { DefWindowProcW(hwnd, msg, w, l) }
}

/// L'habillage, le temps que l'agent tient le poste ou son navigateur. Retiré à la fin, même après une panne.
pub struct Habillage {
    fil: u32,
    attente: Option<JoinHandle<()>>,
}

impl Habillage {
    pub fn montrer(arret: Arret, portee: Portee) -> Result<Self, String> {
        *GESTE.lock().unwrap_or_else(|p| p.into_inner()) = None;
        *POINTE.lock().unwrap_or_else(|p| p.into_inner()) = None;
        let (envoi, reception) = mpsc::channel();
        let attente = thread::spawn(move || unsafe {
            let nom = classe("AgentFormationHabillage", Some(rappel_scene));
            let (proprietaire, devant) = match portee {
                Portee::Ecran => (null_mut(), WS_EX_TOPMOST),
                Portee::Fenetre(h) => (h as HWND, 0),
            };
            let commun = WS_EX_LAYERED | WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE | devant;
            // Le halo et la pastille laissent passer les clics ; le bandeau garde le sien, pour « Arrêter ».
            let halo = fenetre(&nom, commun | WS_EX_TRANSPARENT, proprietaire);
            let pastille = fenetre(&nom, commun | WS_EX_TRANSPARENT, proprietaire);
            let bandeau = fenetre(&nom, commun, proprietaire);
            let caches = [halo, pastille, bandeau].iter().all(|h| {
                let mut a = 0u32;
                !h.is_null() && GetWindowDisplayAffinity(*h, &mut a) != 0 && a == WDA_EXCLUDEFROMCAPTURE
            });
            if !caches {
                // Visible dans la vidéo, il ne doit pas exister : l'agent ne prend pas le poste.
                let _ = envoi.send(Err(format!("habillage de l'agent impossible hors des captures (erreur {})", GetLastError())));
                return;
            }
            let mut scene = Scene {
                portee,
                arret,
                halo,
                bandeau,
                pastille,
                zone: RECT { left: 0, top: 0, right: 0, bottom: 0 },
                toile_halo: None,
                arreter: (0.0, 0.0, 0.0, 0.0),
                survol: false,
                debut: Instant::now(),
            };
            tic(&mut scene);
            SCENE.set(Some(scene));
            SetTimer(halo, 1, 30, None);
            let _ = envoi.send(Ok(GetCurrentThreadId()));
            let mut msg: MSG = zeroed();
            while GetMessageW(&mut msg, null_mut(), 0, 0) > 0 {
                TranslateMessage(&msg);
                DispatchMessageW(&msg);
            }
            SCENE.take();
            for h in [pastille, bandeau, halo] {
                DestroyWindow(h);
            }
        });
        match reception.recv() {
            Ok(Ok(fil)) => Ok(Self { fil, attente: Some(attente) }),
            Ok(Err(e)) => Err(e),
            Err(_) => Err("habillage de l'agent impossible".into()),
        }
    }
}

impl Drop for Habillage {
    fn drop(&mut self) {
        unsafe { PostThreadMessageW(self.fil, WM_QUIT, 0, 0) };
        if let Some(attente) = self.attente.take() {
            let _ = attente.join();
        }
    }
}

/// Pour que le fondateur voie l'habillage sans lancer de tuto : la question, puis le halo et les gestes.
pub fn apercu(arret: Arret) {
    let commence = permission_avec("Écrire un titre et le mettre en gras", "Word", INACTIF_MS, COMPTE_S * 1000);
    println!("Permission : {}", if commence { "Commencer" } else { "Reporter" });
    let Ok(_habillage) = Habillage::montrer(arret.clone(), Portee::Ecran) else { return };
    for nom in ["Clic", "Saisie", "Double clic", "Touche", "Défilement", "Clic droit", "Clic", "Saisie"] {
        geste(nom);
        if arret.pause(2.5).is_err() {
            return;
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::Duration;

    #[test]
    fn quelqu_un_au_poste_l_agent_attend_son_clic() {
        // Activité il y a 10 s : il attend, sans compte à rebours.
        assert_eq!(attente(100_000, 90_000, 95_000, 60_000, 60_000), Attente::Accord);
        // Poste libre depuis longtemps à l'apparition : le compte part de l'apparition.
        assert_eq!(attente(200_000, 0, 200_000, 60_000, 60_000), Attente::Compte(60));
        assert_eq!(attente(230_000, 0, 200_000, 60_000, 60_000), Attente::Compte(30));
        assert_eq!(attente(260_000, 0, 200_000, 60_000, 60_000), Attente::Commencer);
        // Libre une minute après l'apparition : le compte part de là.
        assert_eq!(attente(130_000, 50_000, 100_000, 60_000, 60_000), Attente::Compte(40));
        // L'horloge de Windows revient à zéro tous les 49 jours.
        assert_eq!(attente(5_000, u32::MAX - 100_000, u32::MAX - 10_000, 60_000, 60_000), Attente::Compte(45));
    }

    #[test]
    fn un_message_de_l_agent_en_paragraphes() {
        assert_eq!(paragraphes("Relier ce poste ?

 N'acceptez que si…

"), ["Relier ce poste ?", "N'acceptez que si…"]);
    }

    #[test]
    fn la_pastille_dit_le_geste() {
        assert_eq!(nom_clic(false, 1), "Clic");
        assert_eq!(nom_clic(false, 2), "Double clic");
        assert_eq!(nom_clic(true, 1), "Clic droit");
    }

    #[test]
    fn un_filet_plein_puis_une_lueur_qui_s_eteint() {
        assert_eq!(eclat(0.0, 2.0, 26.0), 1.0);
        assert!(eclat(10.0, 2.0, 26.0) > eclat(20.0, 2.0, 26.0));
        assert_eq!(eclat(40.0, 2.0, 26.0), 0.0);
    }

    #[test]
    fn distance_a_un_rectangle_arrondi() {
        let z = (0.0, 0.0, 100.0, 40.0);
        assert!(distance(50.0, 20.0, z, 20.0) < 0.0, "dedans");
        assert!(distance(1.0, 1.0, z, 20.0) > 0.0, "le coin arrondi est dehors");
        assert!((distance(110.0, 20.0, z, 20.0) - 10.0).abs() < 1e-4);
    }

    /// De vraies fenêtres, mais aucune entrée : un poste libre, la question se ferme seule et rend « commencer ».
    #[test]
    fn sans_activite_le_compte_a_rebours_commence() {
        assert!(permission_avec("essai", "Word", 0, 300));
    }

    /// L'habillage s'ouvre hors des captures, dit un geste, et se retire à la fin.
    #[test]
    fn habillage_hors_capture_et_retire() {
        let h = Habillage::montrer(Arret::default(), Portee::Ecran).expect("habillage");
        geste("Clic");
        std::thread::sleep(Duration::from_millis(120));
        drop(h);
    }
}
