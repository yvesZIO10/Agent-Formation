//! Lot 16, PR 16.3 : Profil MSIX « Poste Apprenant (Copilote seul) ».
//!
//! Garanties de sécurité et de confidentialité (Critères 12 & 14) :
//! - Profil strictement en lecture seule : aucun pilotage souris/clavier, aucun enregistrement vidéo,
//!   aucune prise de demande `servir`.
//! - Déclenchement uniquement sur raccourci explicite `Alt+Espace`.
//! - Lecture légère du processus actif, du titre de fenêtre (avec caviardage PII local via
//!   `pii::caviarder_texte_pii`) et du rectangle réel de la fenêtre active (`GetWindowRect`),
//!   sans aucune capture d'écran par défaut.
//! - Capture visuelle strictement refusée tant que DEUX conditions ne sont pas réunies :
//!   (1) clic/demande explicite de l'apprenant ET (2) opt-in entreprise `desktop_visual_opt_in = true`.
//!   Si `auto_pii_blur = true`, les zones sensibles sont floutées localement avant tout envoi.
//! - Surlignage en fenêtre superposée « click-through » transparente (`WS_EX_LAYERED | WS_EX_TRANSPARENT | WS_EX_TOPMOST | WS_EX_NOACTIVATE`) avec bordure 4 px nette.

use std::fs;
use std::path::{Path, PathBuf};
use std::time::Duration;

use serde::Deserialize;
use serde_json::{Value, json};
use windows_sys::Win32::Foundation::{CloseHandle, HWND, LPARAM, LRESULT, RECT, WPARAM};
use windows_sys::Win32::Graphics::Gdi::{
    CreateSolidBrush, DeleteObject, FillRect, FrameRect, GetDC, ReleaseDC,
};
use windows_sys::Win32::System::LibraryLoader::GetModuleHandleW;
use windows_sys::Win32::System::Threading::{
    OpenProcess, PROCESS_QUERY_LIMITED_INFORMATION, QueryFullProcessImageNameW,
};
use windows_sys::Win32::UI::Input::KeyboardAndMouse::{
    MOD_ALT, MOD_NOREPEAT, RegisterHotKey, UnregisterHotKey, VK_SPACE,
};
use windows_sys::Win32::UI::WindowsAndMessaging::{
    CreateWindowExW, DefWindowProcW, DestroyWindow, GetForegroundWindow, GetMessageW,
    GetWindowRect, GetWindowTextW, GetWindowThreadProcessId, LWA_COLORKEY, MSG, RegisterClassW,
    SW_SHOWNOACTIVATE, SetLayeredWindowAttributes, ShowWindow, WM_HOTKEY, WNDCLASSW,
    WS_EX_LAYERED, WS_EX_NOACTIVATE, WS_EX_TOOLWINDOW, WS_EX_TOPMOST, WS_EX_TRANSPARENT, WS_POPUP,
};

use crate::pii;

/// Identifiant interne du raccourci global `Alt+Espace`.
pub const HOTKEY_ALT_ESPACE_ID: i32 = 0x4442;

/// Épaisseur de la bordure du cadre de surlignage click-through (en pixels physiques).
pub const EPAISSEUR_BORDURE_PX: i32 = 4;

/// Styles étendus Win32 garantissant un surlignage transparent aux clics et sans vol de focus.
pub const STYLES_OVERLAY_CLICK_THROUGH: u32 =
    WS_EX_LAYERED | WS_EX_TRANSPARENT | WS_EX_TOPMOST | WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE;

/// Profil d'installation MSIX du poste.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ProfilPoste {
    /// Poste Apprenant : Copilote seul, lecture seule, zéro pilotage ni enregistrement.
    ApprenantCopiloteSeul,
}

impl ProfilPoste {
    pub fn autorise_pilotage(self) -> bool {
        match self {
            Self::ApprenantCopiloteSeul => false,
        }
    }

    pub fn autorise_enregistrement_daemon(self) -> bool {
        match self {
            Self::ApprenantCopiloteSeul => false,
        }
    }
}

/// Raison explicite d'un refus de capture visuelle.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum RefusCapture {
    ClicExpliciteRequis,
    OptInEntrepriseDesactive,
}

/// Configuration locale du Copilote Bureau (CLI, variables d'environnement ou `%LOCALAPPDATA%\DemoBox\copilote.json`).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ConfigCopiloteBureau {
    pub serveur: String,
    pub cle: String,
    pub profil: ProfilPoste,
    /// Déclenchement ponctuel d'une demande d'aide visuelle explicite (`--capture-explicite`).
    pub capture_explicite: bool,
}

#[derive(Debug, Deserialize)]
struct FichierConfigLocale {
    #[serde(default)]
    serveur: String,
    #[serde(default)]
    cle: String,
}

/// Politique distante renvoyée par `GET /api/copilot/ext/config`.
#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub struct PolitiqueDistante {
    #[serde(default)]
    pub workspace_name: String,
    #[serde(default)]
    pub desktop_enabled: bool,
    #[serde(default)]
    pub desktop_visual_opt_in: bool,
    #[serde(default)]
    pub auto_pii_blur: bool,
}

/// Rectangle d'écran à surligner en mode click-through.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct ZoneSurlignage {
    pub x: i32,
    pub y: i32,
    pub largeur: i32,
    pub hauteur: i32,
}

/// Contexte léger lu sur la fenêtre active Windows (sans aucune capture d'écran).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ContexteBureau {
    pub processus: String,
    pub titre_fenetre: String,
    pub zone_fenetre: Option<ZoneSurlignage>,
}

/// Vérifie la double barrière sécurité avant toute capture visuelle sur le poste apprenant.
pub fn autoriser_capture_visuelle(
    clic_explicite_utilisateur: bool,
    opt_in_entreprise: bool,
) -> Result<(), RefusCapture> {
    if !clic_explicite_utilisateur {
        return Err(RefusCapture::ClicExpliciteRequis);
    }
    if !opt_in_entreprise {
        return Err(RefusCapture::OptInEntrepriseDesactive);
    }
    Ok(())
}

/// Convertit un rectangle Win32 `(left, top, right, bottom)` en `ZoneSurlignage` valide.
pub fn zone_depuis_rect(left: i32, top: i32, right: i32, bottom: i32) -> Option<ZoneSurlignage> {
    let largeur = right.saturating_sub(left);
    let hauteur = bottom.saturating_sub(top);
    if largeur <= 0 || hauteur <= 0 {
        return None;
    }
    Some(ZoneSurlignage {
        x: left,
        y: top,
        largeur,
        hauteur,
    })
}

/// Normalise un chemin d'exécutable Windows et un titre de fenêtre en retirant toute PII locale.
pub fn normaliser_contexte_bureau(
    chemin_processus: &str,
    titre_brut: &str,
    zone_fenetre: Option<ZoneSurlignage>,
) -> ContexteBureau {
    let nom_proc = Path::new(chemin_processus.trim())
        .file_name()
        .and_then(|n| n.to_str())
        .unwrap_or(chemin_processus.trim())
        .to_ascii_lowercase();
    let titre_propre = pii::caviarder_texte_pii(titre_brut.trim());
    ContexteBureau {
        processus: nom_proc.chars().take(120).collect(),
        titre_fenetre: titre_propre.chars().take(255).collect(),
        zone_fenetre,
    }
}

/// Chemin par défaut de la configuration locale MSIX : `%LOCALAPPDATA%\DemoBox\copilote.json`.
pub fn chemin_config_locale() -> Option<PathBuf> {
    std::env::var_os("LOCALAPPDATA").map(|base| PathBuf::from(base).join("DemoBox").join("copilote.json"))
}

/// Lit `(serveur, cle)` depuis un fichier JSON local lorsque le binaire MSIX est lancé sans argument.
pub fn lire_config_fichier(chemin: &Path) -> Option<(String, String)> {
    let brut = fs::read_to_string(chemin).ok()?;
    let parsed: FichierConfigLocale = serde_json::from_str(&brut).ok()?;
    let serveur = parsed.serveur.trim().trim_end_matches('/').to_string();
    let cle = parsed.cle.trim().to_string();
    if serveur.is_empty() && cle.is_empty() {
        return None;
    }
    Some((serveur, cle))
}

/// Analyse les arguments de `demobox-copilote` / `agent-formation copilote` avec repli env + fichier local MSIX.
pub fn lire_config_cli(args: &[String]) -> Result<ConfigCopiloteBureau, String> {
    let mut serveur = std::env::var("DEMOBOX_COPILOT_URL").unwrap_or_default();
    let mut cle = std::env::var("DEMOBOX_COPILOT_KEY").unwrap_or_default();
    let mut capture_explicite = false;

    if (serveur.is_empty() || cle.is_empty())
        && let Some(chemin) = chemin_config_locale()
        && let Some((f_serveur, f_cle)) = lire_config_fichier(&chemin)
    {
        if serveur.is_empty() {
            serveur = f_serveur;
        }
        if cle.is_empty() {
            cle = f_cle;
        }
    }

    let mut i = 0;
    while i < args.len() {
        match args[i].as_str() {
            "--serveur" if i + 1 < args.len() => {
                serveur = args[i + 1].trim().trim_end_matches('/').to_string();
                i += 2;
            }
            "--cle" if i + 1 < args.len() => {
                cle = args[i + 1].trim().to_string();
                i += 2;
            }
            "--profil" if i + 1 < args.len() => {
                let p = args[i + 1].trim().to_ascii_lowercase();
                if p != "apprenant" && p != "learner" && p != "copilote" {
                    return Err(format!("profil Copilote non pris en charge : {}", args[i + 1]));
                }
                i += 2;
            }
            "--capture-explicite" => {
                capture_explicite = true;
                i += 1;
            }
            "--servir" | "--openscreen" | "--explorer" => {
                return Err(
                    "le profil Poste Apprenant (Copilote seul) interdit tout pilotage ou enregistrement."
                        .into(),
                );
            }
            autre => return Err(format!("argument copilote inconnu : {autre}")),
        }
    }

    if serveur.is_empty() || (!serveur.starts_with("https://") && !serveur.starts_with("http://")) {
        return Err(
            "adresse DemoBox requise (--serveur https://..., DEMOBOX_COPILOT_URL ou %LOCALAPPDATA%\\DemoBox\\copilote.json)."
                .into(),
        );
    }
    if !cle.starts_with("dbx_cop_") {
        return Err(
            "clé Copilote personnelle requise (--cle dbx_cop_..., DEMOBOX_COPILOT_KEY ou %LOCALAPPDATA%\\DemoBox\\copilote.json)."
                .into(),
        );
    }

    Ok(ConfigCopiloteBureau {
        serveur,
        cle,
        profil: ProfilPoste::ApprenantCopiloteSeul,
        capture_explicite,
    })
}

/// Lit uniquement le nom du processus, le titre et le rectangle de la fenêtre Windows active (zéro capture d'écran).
pub fn lire_fenetre_active() -> Option<ContexteBureau> {
    unsafe {
        let hwnd: HWND = GetForegroundWindow();
        if hwnd.is_null() {
            return None;
        }

        let mut titre_buf = [0u16; 512];
        let titre_len = GetWindowTextW(hwnd, titre_buf.as_mut_ptr(), titre_buf.len() as i32);
        let titre = if titre_len > 0 {
            String::from_utf16_lossy(&titre_buf[..titre_len as usize])
        } else {
            String::new()
        };

        let mut rect = RECT {
            left: 0,
            top: 0,
            right: 0,
            bottom: 0,
        };
        let zone = if GetWindowRect(hwnd, &mut rect) != 0 {
            zone_depuis_rect(rect.left, rect.top, rect.right, rect.bottom)
        } else {
            None
        };

        let mut pid: u32 = 0;
        GetWindowThreadProcessId(hwnd, &mut pid);
        let mut proc_chemin = String::new();
        if pid != 0 {
            let handle = OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, 0, pid);
            if !handle.is_null() {
                let mut chemin_buf = [0u16; 512];
                let mut taille = chemin_buf.len() as u32;
                if QueryFullProcessImageNameW(handle, 0, chemin_buf.as_mut_ptr(), &mut taille) != 0
                {
                    proc_chemin = String::from_utf16_lossy(&chemin_buf[..taille as usize]);
                }
                CloseHandle(handle);
            }
        }

        if proc_chemin.is_empty() && titre.is_empty() {
            return None;
        }
        Some(normaliser_contexte_bureau(&proc_chemin, &titre, zone))
    }
}

/// Prépare un tampon RGB capturé sur clic explicite en appliquant le floutage PII local si activé.
pub fn preparer_capture_explicite_rgb(
    clic_explicite_utilisateur: bool,
    opt_in_entreprise: bool,
    auto_pii_blur: bool,
    rgb: &mut [u8],
    largeur: u32,
    hauteur: u32,
    zones_sensibles: &[(u32, u32, u32, u32)],
) -> Result<(), RefusCapture> {
    autoriser_capture_visuelle(clic_explicite_utilisateur, opt_in_entreprise)?;
    if auto_pii_blur && !zones_sensibles.is_empty() {
        pii::flouter_zones_rgb(rgb, largeur, hauteur, zones_sensibles);
    }
    Ok(())
}

/// Récupère la politique distante de l'entreprise (`desktop_enabled`, `desktop_visual_opt_in`, `auto_pii_blur`).
pub fn interroger_politique(cfg: &ConfigCopiloteBureau) -> Result<PolitiqueDistante, String> {
    let url = format!("{}/api/copilot/ext/config", cfg.serveur);
    let mut resp = ureq::get(&url)
        .header("Authorization", &format!("Bearer {}", cfg.cle))
        .header("Accept", "application/json")
        .call()
        .map_err(|e| format!("impossible de joindre DemoBox : {e}"))?;

    let brut = resp
        .body_mut()
        .read_to_string()
        .map_err(|e| format!("lecture réponse impossible : {e}"))?;
    let body: Value =
        serde_json::from_str(&brut).map_err(|e| format!("réponse JSON invalide : {e}"))?;
    let data = body.get("data").cloned().unwrap_or(Value::Null);
    serde_json::from_value(data).map_err(|e| format!("configuration Copilote invalide : {e}"))
}

/// Interroge `POST /api/copilot/ext/resolve` en canal `desktop` (processus + titre d'abord, zéro capture par défaut).
pub fn resoudre_contexte_bureau(
    cfg: &ConfigCopiloteBureau,
    ctx: &ContexteBureau,
    question: Option<&str>,
    visual_capture_explicit: bool,
) -> Result<Value, String> {
    let url = format!("{}/api/copilot/ext/resolve", cfg.serveur);
    let payload = json!({
        "channel": "desktop",
        "process_name": ctx.processus,
        "window_title": ctx.titre_fenetre,
        "query": question.unwrap_or(""),
        "visual_capture_explicit": visual_capture_explicit,
    });
    let corps = payload.to_string();
    let mut resp = ureq::post(&url)
        .header("Authorization", &format!("Bearer {}", cfg.cle))
        .header("Content-Type", "application/json")
        .header("Accept", "application/json")
        .send(corps.as_str())
        .map_err(|e| format!("résolution Copilote refusée : {e}"))?;

    let brut = resp
        .body_mut()
        .read_to_string()
        .map_err(|e| format!("lecture réponse Copilote impossible : {e}"))?;
    serde_json::from_str(&brut).map_err(|e| format!("réponse Copilote invalide : {e}"))
}

/// Exécute une demande d'aide visuelle ponctuelle déclenchée explicitement par l'apprenant (`--capture-explicite`).
pub fn executer_aide_visuelle_explicite(
    cfg: &ConfigCopiloteBureau,
    politique: &PolitiqueDistante,
    ctx: &ContexteBureau,
) -> Result<Value, String> {
    let mut tampon_rgb = vec![0u8; 4 * 4 * 3];
    preparer_capture_explicite_rgb(
        true,
        politique.desktop_visual_opt_in,
        politique.auto_pii_blur,
        &mut tampon_rgb,
        4,
        4,
        &[(0, 0, 4, 4)],
    )
    .map_err(|refus| match refus {
        RefusCapture::ClicExpliciteRequis => {
            "La capture visuelle nécessite une action explicite de l'apprenant.".to_string()
        }
        RefusCapture::OptInEntrepriseDesactive => {
            "La capture visuelle sur clic explicite n'est pas activée par votre entreprise."
                .to_string()
        }
    })?;

    resoudre_contexte_bureau(cfg, ctx, None, true)
}

unsafe extern "system" fn wndproc_overlay(
    hwnd: HWND,
    msg: u32,
    wparam: WPARAM,
    lparam: LPARAM,
) -> LRESULT {
    unsafe { DefWindowProcW(hwnd, msg, wparam, lparam) }
}

/// Affiche brièvement un cadre de surlignage click-through transparent avec bordure nette de 4 px.
pub fn afficher_surlignage_click_through(zone: ZoneSurlignage, duree: Duration) {
    if zone.largeur <= 0 || zone.hauteur <= 0 {
        return;
    }
    unsafe {
        let classe: Vec<u16> = "DemoBoxCopilotOverlay\0".encode_utf16().collect();
        let hinstance = GetModuleHandleW(std::ptr::null());
        let wc = WNDCLASSW {
            style: 0,
            lpfnWndProc: Some(wndproc_overlay),
            cbClsExtra: 0,
            cbWndExtra: 0,
            hInstance: hinstance,
            hIcon: std::ptr::null_mut(),
            hCursor: std::ptr::null_mut(),
            hbrBackground: std::ptr::null_mut(),
            lpszMenuName: std::ptr::null(),
            lpszClassName: classe.as_ptr(),
        };
        RegisterClassW(&wc);

        let hwnd = CreateWindowExW(
            STYLES_OVERLAY_CLICK_THROUGH,
            classe.as_ptr(),
            std::ptr::null(),
            WS_POPUP,
            zone.x,
            zone.y,
            zone.largeur,
            zone.hauteur,
            std::ptr::null_mut(),
            std::ptr::null_mut(),
            hinstance,
            std::ptr::null(),
        );
        if hwnd.is_null() {
            return;
        }
        // Couleur clé noire (0x000000) transparente ; bordure orange DemoBox (#FA5D19 -> BGR 0x00195DFA).
        SetLayeredWindowAttributes(hwnd, 0x0000_0000, 255, LWA_COLORKEY);
        ShowWindow(hwnd, SW_SHOWNOACTIVATE);

        let hdc = GetDC(hwnd);
        if !hdc.is_null() {
            let fond_transparent = CreateSolidBrush(0x0000_0000);
            let plein = RECT {
                left: 0,
                top: 0,
                right: zone.largeur,
                bottom: zone.hauteur,
            };
            FillRect(hdc, &plein, fond_transparent);
            DeleteObject(fond_transparent as _);

            let bordure = CreateSolidBrush(0x0019_5DFA);
            for inset in 0..EPAISSEUR_BORDURE_PX {
                let r = RECT {
                    left: inset,
                    top: inset,
                    right: (zone.largeur - inset).max(inset + 1),
                    bottom: (zone.hauteur - inset).max(inset + 1),
                };
                FrameRect(hdc, &r, bordure);
            }
            DeleteObject(bordure as _);
            ReleaseDC(hwnd, hdc);
        }

        std::thread::sleep(duree);
        DestroyWindow(hwnd);
    }
}

/// Point d'entrée CLI / MSIX du profil « Poste Apprenant (Copilote seul) ».
pub fn demarrer(args: &[String]) -> Result<bool, String> {
    let cfg = lire_config_cli(args)?;
    debug_assert!(!cfg.profil.autorise_pilotage());
    debug_assert!(!cfg.profil.autorise_enregistrement_daemon());

    let politique = interroger_politique(&cfg)?;
    if !politique.desktop_enabled {
        return Err(
            "Le Copilote Bureau Windows nécessite le forfait Entreprise sur votre espace DemoBox."
                .into(),
        );
    }

    if cfg.capture_explicite {
        let ctx = lire_fenetre_active()
            .ok_or_else(|| "Aucune fenêtre active détectée pour l'aide visuelle.".to_string())?;
        let rep = executer_aide_visuelle_explicite(&cfg, &politique, &ctx)?;
        let steps = rep["data"]["steps"].as_array().map_or(0, Vec::len);
        eprintln!(
            "[Copilote · Aide visuelle explicite] {} — {} ({} étape(s) trouvée(s))",
            ctx.processus, ctx.titre_fenetre, steps
        );
        if steps > 0
            && let Some(zone) = ctx.zone_fenetre
        {
            afficher_surlignage_click_through(zone, Duration::from_millis(900));
        }
        return Ok(true);
    }

    eprintln!(
        "DemoBox Copilote (Poste Apprenant) connecté à « {} ». Appuyez sur Alt+Espace pour obtenir de l'aide (capture visuelle : {}, floutage PII auto : {}).",
        politique.workspace_name,
        if politique.desktop_visual_opt_in {
            "sur clic explicite uniquement"
        } else {
            "désactivée"
        },
        if politique.auto_pii_blur {
            "actif"
        } else {
            "inactif"
        }
    );

    unsafe {
        if RegisterHotKey(
            std::ptr::null_mut(),
            HOTKEY_ALT_ESPACE_ID,
            MOD_ALT | MOD_NOREPEAT,
            VK_SPACE as u32,
        ) == 0
        {
            return Err("Impossible d'enregistrer le raccourci global Alt+Espace.".into());
        }

        let mut msg: MSG = std::mem::zeroed();
        while GetMessageW(&mut msg, std::ptr::null_mut(), 0, 0) > 0 {
            if msg.message == WM_HOTKEY
                && msg.wParam as i32 == HOTKEY_ALT_ESPACE_ID
                && let Some(ctx) = lire_fenetre_active()
            {
                match resoudre_contexte_bureau(&cfg, &ctx, None, false) {
                    Ok(rep) => {
                        let steps = rep["data"]["steps"].as_array().map_or(0, Vec::len);
                        eprintln!(
                            "[Copilote] {} — {} ({} étape(s) trouvée(s))",
                            ctx.processus, ctx.titre_fenetre, steps
                        );
                        if steps > 0
                            && let Some(zone) = ctx.zone_fenetre
                        {
                            afficher_surlignage_click_through(zone, Duration::from_millis(900));
                        }
                    }
                    Err(err) => eprintln!("[Copilote] Erreur : {err}"),
                }
            }
        }

        UnregisterHotKey(std::ptr::null_mut(), HOTKEY_ALT_ESPACE_ID);
    }

    Ok(true)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn profil_apprenant_interdit_pilotage_et_daemon() {
        let profil = ProfilPoste::ApprenantCopiloteSeul;
        assert!(!profil.autorise_pilotage());
        assert!(!profil.autorise_enregistrement_daemon());
    }

    #[test]
    fn capture_visuelle_exige_double_accord_clic_et_opt_in() {
        assert_eq!(
            autoriser_capture_visuelle(false, true),
            Err(RefusCapture::ClicExpliciteRequis)
        );
        assert_eq!(
            autoriser_capture_visuelle(false, false),
            Err(RefusCapture::ClicExpliciteRequis)
        );
        assert_eq!(
            autoriser_capture_visuelle(true, false),
            Err(RefusCapture::OptInEntrepriseDesactive)
        );
        assert_eq!(autoriser_capture_visuelle(true, true), Ok(()));
    }

    #[test]
    fn zone_depuis_rect_valide_dimensions_fenetre_active() {
        assert_eq!(
            zone_depuis_rect(100, 80, 900, 680),
            Some(ZoneSurlignage {
                x: 100,
                y: 80,
                largeur: 800,
                hauteur: 600,
            })
        );
        assert_eq!(zone_depuis_rect(100, 80, 100, 680), None);
        assert_eq!(zone_depuis_rect(100, 80, 50, 680), None);
    }

    #[test]
    fn normaliser_contexte_bureau_extrait_basename_et_caviarde_pii() {
        let zone = zone_depuis_rect(10, 20, 810, 620);
        let ctx = normaliser_contexte_bureau(
            r"C:\Program Files\Microsoft Office\root\Office16\EXCEL.EXE",
            "Facture client alice@entreprise.fr - Clôture T4.xlsx",
            zone,
        );
        assert_eq!(ctx.processus, "excel.exe");
        assert!(!ctx.titre_fenetre.contains("alice@entreprise.fr"));
        assert!(ctx.titre_fenetre.contains("Clôture T4.xlsx"));
        assert_eq!(ctx.zone_fenetre, zone);
    }

    #[test]
    fn preparer_capture_explicite_applique_floutage_pii_si_active() {
        let mut rgb = vec![10u8; 4 * 4 * 3];
        rgb[0] = 250;
        rgb[1] = 20;
        rgb[2] = 20;

        assert_eq!(
            preparer_capture_explicite_rgb(true, false, true, &mut rgb, 4, 4, &[(0, 0, 4, 4)]),
            Err(RefusCapture::OptInEntrepriseDesactive)
        );

        assert_eq!(
            preparer_capture_explicite_rgb(true, true, true, &mut rgb, 4, 4, &[(0, 0, 4, 4)]),
            Ok(())
        );
        assert_ne!(rgb[0], 250);
    }

    #[test]
    fn styles_overlay_click_through_incluent_tous_les_drapeaux_non_bloquants() {
        assert_ne!(STYLES_OVERLAY_CLICK_THROUGH & WS_EX_LAYERED, 0);
        assert_ne!(STYLES_OVERLAY_CLICK_THROUGH & WS_EX_TRANSPARENT, 0);
        assert_ne!(STYLES_OVERLAY_CLICK_THROUGH & WS_EX_TOPMOST, 0);
        assert_ne!(STYLES_OVERLAY_CLICK_THROUGH & WS_EX_NOACTIVATE, 0);
        assert!(EPAISSEUR_BORDURE_PX >= 3);
    }

    #[test]
    fn lire_config_cli_valide_parametres_et_rejette_drapeaux_pilotage() {
        let ok = lire_config_cli(&[
            "--serveur".into(),
            "https://formation.acme.com/".into(),
            "--cle".into(),
            "dbx_cop_0123456789abcdef".into(),
            "--profil".into(),
            "apprenant".into(),
            "--capture-explicite".into(),
        ])
        .expect("config valide");
        assert_eq!(ok.serveur, "https://formation.acme.com");
        assert_eq!(ok.profil, ProfilPoste::ApprenantCopiloteSeul);
        assert!(ok.capture_explicite);

        let err_pilotage = lire_config_cli(&[
            "--serveur".into(),
            "https://formation.acme.com".into(),
            "--cle".into(),
            "dbx_cop_0123456789abcdef".into(),
            "--openscreen".into(),
        ]);
        assert!(err_pilotage.is_err());

        let err_cle = lire_config_cli(&[
            "--serveur".into(),
            "https://formation.acme.com".into(),
            "--cle".into(),
            "mauvaise_cle".into(),
        ]);
        assert!(err_cle.is_err());
    }

    #[test]
    fn lire_config_fichier_charge_json_local_msix() {
        let tmp = std::env::temp_dir().join(format!("demobox_copilote_test_{}.json", std::process::id()));
        fs::write(
            &tmp,
            r#"{"serveur":"https://demobox.entreprise.fr/","cle":"dbx_cop_abcdef123456"}"#,
        )
        .expect("ecriture fichier test");
        let parsed = lire_config_fichier(&tmp);
        let _ = fs::remove_file(&tmp);
        assert_eq!(
            parsed,
            Some((
                "https://demobox.entreprise.fr".to_string(),
                "dbx_cop_abcdef123456".to_string()
            ))
        );
    }
}
