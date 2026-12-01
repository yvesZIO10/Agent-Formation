//! Rendu vidéo 2D côté serveur via HyperFrames (Apache 2.0), Anime.js (MIT), Lucide (ISC) et Open Peeps (CC0).
//! Sert à deux choses :
//! 1. L'écran d'intro et de fin animés des tutoriels filmés (aux couleurs et logo de l'entreprise).
//! 2. Les leçons 2D complètes écrites en HTML/CSS/JS par l'agent, rendues hors ligne puis montées avec leur voix off.
use std::fs;
use std::path::{Path, PathBuf};
use std::process::Command;
use std::time::{Duration, Instant};

use serde_json::Value;

use crate::hls::ffmpeg;

const TAILLE_HTML_MAX: usize = 256 * 1024;
const TIMEOUT_RENDU_S: u64 = 1200;
const TIMEOUT_APERCU_S: u64 = 90;

/// Couleurs de l'entreprise pour les cartons animés.
#[derive(Clone, Debug, PartialEq)]
pub struct Marque {
    pub accent: String,
    pub fond: String,
    pub texte: String,
}

impl Default for Marque {
    fn default() -> Self {
        Self {
            accent: "#1D4B3E".into(),
            fond: "#F7F6F2".into(),
            texte: "#1D1D1F".into(),
        }
    }
}

impl Marque {
    pub fn lire(v: &Value) -> Self {
        let def = Self::default();
        let hex = |cle: &str, sinon: String| {
            v[cle]
                .as_str()
                .filter(|s| couleur_hex(s))
                .map(str::to_string)
                .unwrap_or(sinon)
        };
        Self {
            accent: hex("accent", def.accent),
            fond: hex("background", def.fond),
            texte: hex("text", def.texte),
        }
    }
}

fn couleur_hex(s: &str) -> bool {
    let b = s.as_bytes();
    b.len() == 7 && b[0] == b'#' && b[1..].iter().all(|c| c.is_ascii_hexdigit())
}

fn echapper_html(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for c in s.chars() {
        match c {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#39;"),
            _ => out.push(c),
        }
    }
    out
}

/// Retourne le binaire HyperFrames s'il est installé sur cette machine (dans l'image Docker).
pub fn disponible() -> Option<String> {
    let bin = std::env::var("HYPERFRAMES_BIN")
        .unwrap_or_else(|_| "/opt/hyperframes/node_modules/.bin/hyperframes".into());
    Path::new(&bin).exists().then_some(bin)
}

/// Vérifie qu'une composition HTML produite par l'agent reste sûre et autonome (aucune ressource réseau externe).
pub fn verifier_html(html: &str) -> Result<(), String> {
    if html.is_empty() || html.len() > TAILLE_HTML_MAX {
        return Err("la composition HTML doit faire entre 1 octet et 256 Ko".into());
    }
    let a_hf = html.contains("data-composition-id") && html.contains("data-duration");
    let a_seek = html.contains("window.seek");
    if !a_hf && !a_seek {
        return Err("la composition HTML doit déclarer data-composition-id et data-duration, ou exposer window.seek(t)".into());
    }
    let min = html.to_ascii_lowercase();
    for motif in [
        "src=\"http://",
        "src='http://",
        "src=\"https://",
        "src='https://",
        "src=\"//",
        "src='//",
        "href=\"http://",
        "href='http://",
        "href=\"https://",
        "href='https://",
        "url(http://",
        "url(https://",
        "url(\"http://",
        "url(\"https://",
        "url('http://",
        "url('https://",
    ] {
        if min.contains(motif) {
            return Err(format!(
                "les ressources externes sont interdites dans une scène 2D ({motif}) ; utilise vendor/anime.min.js, vendor/lucide.min.js ou vendor/open-peeps.js"
            ));
        }
    }
    Ok(())
}

/// Écran d'introduction animé (HyperFrames + Anime.js) : logo de l'entreprise, barre d'accent et titre du tuto.
pub fn intro_html(
    titre: &str,
    duree_ms: u64,
    largeur: u32,
    hauteur: u32,
    logo: bool,
    marque: &Marque,
) -> String {
    let duree_s = format!("{:.3}", (duree_ms.max(1000)) as f64 / 1000.0);
    let titre_ok = echapper_html(titre.trim());
    let bloc_logo = if logo {
        r#"<div class="logo-wrap"><img class="logo" src="logo.png" alt="" /></div>"#
    } else {
        ""
    };
    format!(
        r#"<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8" />
<style>
  * {{ box-sizing: border-box; margin: 0; padding: 0; }}
  html, body {{ width: {largeur}px; height: {hauteur}px; overflow: hidden; font-family: 'Inter', 'DejaVu Sans', sans-serif; background: {fond}; color: {texte}; }}
  #root {{
    position: relative; width: 100%; height: 100%;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    padding: 8% 10%; text-align: center;
    background: radial-gradient(circle at 18% 18%, {accent}18 0%, transparent 48%),
                radial-gradient(circle at 84% 82%, {accent}14 0%, transparent 52%),
                {fond};
  }}
  .accent-bar {{
    width: 96px; height: 8px; border-radius: 999px; background: {accent};
    margin-bottom: 36px; transform-origin: center; transform: scaleX(0); opacity: 0;
  }}
  .logo-wrap {{
    margin-bottom: 36px; opacity: 0; transform: translateY(18px);
  }}
  .logo {{ max-height: {logo_h}px; max-width: 360px; object-fit: contain; }}
  .title {{
    font-size: {taille_titre}px; font-weight: 700; line-height: 1.18; letter-spacing: -0.02em;
    max-width: 82%; opacity: 0; transform: translateY(28px);
  }}
  .progress {{
    position: absolute; left: 0; bottom: 0; height: 8px; width: 100%;
    background: {accent}; transform-origin: left center; transform: scaleX(0);
  }}
</style>
<script src="vendor/anime.min.js"></script>
</head>
<body>
<div id="root" data-composition-id="main" data-start="0" data-duration="{duree_s}" data-width="{largeur}" data-height="{hauteur}">
  {bloc_logo}
  <div class="accent-bar"></div>
  <h1 class="title">{titre_ok}</h1>
  <div class="progress"></div>
</div>
<script>
  window.__timelines = window.__timelines || {{}};
  (function () {{
    var durMs = {duree_ms};
    var bar = document.querySelector('.accent-bar');
    var logo = document.querySelector('.logo-wrap');
    var title = document.querySelector('.title');
    var prog = document.querySelector('.progress');
    function seek(sec) {{
      var t = Math.max(0, sec * 1000);
      var pBar = Math.min(1, t / 450);
      var eBar = 1 - Math.pow(1 - pBar, 3);
      bar.style.opacity = eBar;
      bar.style.transform = 'scaleX(' + eBar + ')';
      if (logo) {{
        var pLogo = Math.min(1, Math.max(0, (t - 80) / 500));
        var eLogo = 1 - Math.pow(1 - pLogo, 3);
        logo.style.opacity = eLogo;
        logo.style.transform = 'translateY(' + (18 * (1 - eLogo)) + 'px)';
      }}
      var pTitle = Math.min(1, Math.max(0, (t - 220) / 600));
      var eTitle = 1 - Math.pow(1 - pTitle, 3);
      title.style.opacity = eTitle;
      title.style.transform = 'translateY(' + (28 * (1 - eTitle)) + 'px)';
      prog.style.transform = 'scaleX(' + Math.min(1, t / Math.max(1, durMs)) + ')';
    }}
    seek(0);
    window.__timelines['main'] = {{ seek: seek, time: seek }};
  }})();
</script>
</body>
</html>"#,
        fond = marque.fond,
        texte = marque.texte,
        accent = marque.accent,
        logo_h = (hauteur / 7).max(64),
        taille_titre = (hauteur / 15).max(36),
    )
}

/// Écran de conclusion animé (HyperFrames) à la fin d'un tutoriel filmé.
pub fn outro_html(
    titre: &str,
    duree_ms: u64,
    largeur: u32,
    hauteur: u32,
    logo: bool,
    marque: &Marque,
) -> String {
    let duree_s = format!("{:.3}", (duree_ms.max(1000)) as f64 / 1000.0);
    let titre_ok = echapper_html(titre.trim());
    let bloc_logo = if logo {
        r#"<img class="logo" src="logo.png" alt="" />"#
    } else {
        ""
    };
    format!(
        r#"<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8" />
<style>
  * {{ box-sizing: border-box; margin: 0; padding: 0; }}
  html, body {{ width: {largeur}px; height: {hauteur}px; overflow: hidden; font-family: 'Inter', 'DejaVu Sans', sans-serif; background: {fond}; color: {texte}; }}
  #root {{
    position: relative; width: 100%; height: 100%;
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 28px;
    padding: 8% 10%; text-align: center;
    background: linear-gradient(135deg, {fond} 0%, {accent}14 100%);
  }}
  .badge {{
    width: 84px; height: 84px; border-radius: 999px; background: {accent};
    display: flex; align-items: center; justify-content: center;
    opacity: 0; transform: scale(0.6);
  }}
  .badge svg {{ width: 42px; height: 42px; stroke: #FFFFFF; stroke-width: 3; fill: none; stroke-linecap: round; stroke-linejoin: round; }}
  .title {{ font-size: {taille_titre}px; font-weight: 700; max-width: 78%; opacity: 0; transform: translateY(20px); }}
  .logo {{ max-height: {logo_h}px; max-width: 280px; object-fit: contain; opacity: 0; }}
</style>
</head>
<body>
<div id="root" data-composition-id="main" data-start="0" data-duration="{duree_s}" data-width="{largeur}" data-height="{hauteur}">
  <div class="badge"><svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg></div>
  <div class="title">{titre_ok}</div>
  {bloc_logo}
</div>
<script>
  window.__timelines = window.__timelines || {{}};
  (function () {{
    var badge = document.querySelector('.badge');
    var title = document.querySelector('.title');
    var logo = document.querySelector('.logo');
    function seek(sec) {{
      var t = Math.max(0, sec * 1000);
      var p1 = Math.min(1, t / 450);
      var e1 = 1 - Math.pow(1 - p1, 3);
      badge.style.opacity = e1;
      badge.style.transform = 'scale(' + (0.6 + 0.4 * e1) + ')';
      var p2 = Math.min(1, Math.max(0, (t - 180) / 500));
      var e2 = 1 - Math.pow(1 - p2, 3);
      title.style.opacity = e2;
      title.style.transform = 'translateY(' + (20 * (1 - e2)) + 'px)';
      if (logo) {{
        var p3 = Math.min(1, Math.max(0, (t - 350) / 450));
        logo.style.opacity = 1 - Math.pow(1 - p3, 3);
      }}
    }}
    seek(0);
    window.__timelines['main'] = {{ seek: seek, time: seek }};
  }})();
</script>
</body>
</html>"#,
        fond = marque.fond,
        texte = marque.texte,
        accent = marque.accent,
        logo_h = (hauteur / 9).max(52),
        taille_titre = (hauteur / 18).max(32),
    )
}

fn copier_recursif(src: &Path, dst: &Path) {
    let _ = fs::create_dir_all(dst);
    if let Ok(entrees) = fs::read_dir(src) {
        for entree in entrees.flatten() {
            let chemin = entree.path();
            if let Some(nom) = chemin.file_name() {
                let cible = dst.join(nom);
                if chemin.is_dir() {
                    copier_recursif(&chemin, &cible);
                } else if chemin.is_file() {
                    let _ = fs::copy(&chemin, &cible);
                }
            }
        }
    }
}

/// Prépare le dossier HyperFrames avec `index.html`, les bibliothèques locales (`vendor/` + polices `vendor/fonts/`) et le logo éventuel.
pub fn preparer_dossier(dossier: &Path, html: &str, logo: Option<&Path>) -> Result<(), String> {
    let vendor = dossier.join("vendor");
    fs::create_dir_all(&vendor).map_err(|e| e.to_string())?;
    let source_assets = std::env::var("HYPERFRAMES_ASSETS")
        .unwrap_or_else(|_| "/opt/hyperframes/vendor".into());
    copier_recursif(Path::new(&source_assets), &vendor);
    if let Some(fichier_logo) = logo {
        fs::copy(fichier_logo, dossier.join("logo.png")).map_err(|e| e.to_string())?;
    }
    fs::write(dossier.join("index.html"), html).map_err(|e| e.to_string())
}

/// Une scène isolée dans le moteur modulaire scène-par-scène (optionnellement accompagnée d'un ou plusieurs plans vidéo).
#[derive(Clone, Debug)]
pub struct SceneModulaire {
    pub num: usize,
    pub html: String,
    pub transition: String,
    pub video_asset: Option<String>,
    pub video_assets: Vec<String>,
}

/// Vérifie qu'un chemin de vidéo IA locale reste strictement dans `assets/<nom>.mp4`.
pub fn valider_asset_video(chemin: &str) -> Option<String> {
    let clean = chemin.trim().to_ascii_lowercase();
    let nom = clean.strip_prefix("assets/")?;
    let base = nom.strip_suffix(".mp4")?;
    if base.is_empty()
        || base.len() > 56
        || base.contains("..")
        || !base
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || matches!(b, b'_' | b'-' | b'.'))
    {
        return None;
    }
    Some(format!("assets/{base}.mp4"))
}

/// Extrait tous les `data-ai-video="assets/nom.mp4"` déclarés dans le HTML de la scène (jusqu'à 4).
fn detecter_videos_html(html: &str) -> Vec<String> {
    let lower = html.to_ascii_lowercase();
    let mut out = Vec::new();
    let mut cursor = 0;
    while let Some(rel) = lower[cursor..].find("data-ai-video=") {
        let start = cursor + rel + 14;
        let rest = &lower[start..];
        let Some(quote) = rest.as_bytes().first().copied() else {
            break;
        };
        if quote != b'"' && quote != b'\'' {
            cursor = start + 1;
            continue;
        }
        let after = &rest[1..];
        let Some(end) = after.find(quote as char) else {
            break;
        };
        if let Some(valid) = valider_asset_video(&after[..end]) {
            if !out.contains(&valid) && out.len() < 4 {
                out.push(valid);
            }
        }
        cursor = start + 1 + end + 1;
    }
    out
}

/// Prépare un dossier HyperFrames modulaire scène-par-scène :
/// chaque scène est isolée dans `scenes/scene_N.html` (CSS/JS 100 % isolés, accès identique à `vendor/` et `logo.png`),
/// pilotée par un orchestrateur maître `index.html` respectant `largeur × hauteur` (16:9, 1:1, 9:16, 4:5),
/// les transitions cinéma avec flou directionnel et jusqu'à 4 plans vidéo simultanés par scène.
pub fn preparer_scenes_modulaires(
    dossier: &Path,
    scenes: &[SceneModulaire],
    timing: &Value,
    logo: Option<&Path>,
    largeur: u32,
    hauteur: u32,
) -> Result<(), String> {
    if scenes.is_empty() {
        return Err("aucune scène modulaire à assembler".into());
    }
    let w = (largeur.clamp(360, 1920)) & !1;
    let h = (hauteur.clamp(360, 1920)) & !1;
    let inset_w_lim = w.saturating_sub(70);
    let inset_h_lim = h.saturating_sub(50);
    let dir_scenes = dossier.join("scenes");
    let vendor_root = dossier.join("vendor");
    let vendor_scenes = dir_scenes.join("vendor");
    fs::create_dir_all(&vendor_root).map_err(|e| e.to_string())?;
    fs::create_dir_all(&vendor_scenes).map_err(|e| e.to_string())?;
    let source_assets = std::env::var("HYPERFRAMES_ASSETS")
        .unwrap_or_else(|_| "/opt/hyperframes/vendor".into());
    copier_recursif(Path::new(&source_assets), &vendor_root);
    copier_recursif(Path::new(&source_assets), &vendor_scenes);
    if let Some(fichier_logo) = logo {
        fs::copy(fichier_logo, dossier.join("logo.png")).map_err(|e| e.to_string())?;
        fs::copy(fichier_logo, dir_scenes.join("logo.png")).map_err(|e| e.to_string())?;
    }

    let total_ms = timing["total_ms"].as_u64().unwrap_or(10_000).max(1000);
    let total_s_f = total_ms as f64 / 1000.0;
    let total_s = format!("{:.3}", total_s_f);
    let raw_timing = timing["scenes"].as_array();

    let mut stages_html = String::new();
    let mut transitions_js = Vec::new();
    for (idx, sc) in scenes.iter().enumerate() {
        verifier_html(&sc.html)?;
        let fname = format!("scene_{}.html", sc.num);
        fs::write(dir_scenes.join(&fname), &sc.html).map_err(|e| e.to_string())?;
        let tr = match sc.transition.as_str() {
            "wipe_left" | "wipe_up" | "push_left" | "push_up" | "clock_wipe" | "circle_reveal"
            | "zoom_in" | "morph_flash" | "cut" => sc.transition.as_str(),
            _ => "push_left",
        };
        transitions_js.push(format!("\"{tr}\""));

        let (start_s, dur_s) = raw_timing
            .and_then(|arr| arr.get(idx))
            .and_then(|v| Some((v["start"].as_f64()? / 1000.0, (v["duration"].as_f64()? / 1000.0).max(0.5))))
            .unwrap_or_else(|| {
                let step = total_s_f / (scenes.len().max(1) as f64);
                (idx as f64 * step, step)
            });

        let mut scene_videos: Vec<String> = Vec::new();
        for raw_v in sc.video_asset.iter().chain(sc.video_assets.iter()) {
            if let Some(v) = valider_asset_video(raw_v) {
                if !scene_videos.contains(&v) && scene_videos.len() < 4 {
                    scene_videos.push(v);
                }
            }
        }
        for v in detecter_videos_html(&sc.html) {
            if !scene_videos.contains(&v) && scene_videos.len() < 4 {
                scene_videos.push(v);
            }
        }

        let mut video_tags = String::new();
        for (vidx, va) in scene_videos.iter().enumerate() {
            video_tags.push_str(&format!(
                r#"    <video class="scene-ai-video" id="vid-{idx}-{vidx}" data-scene-idx="{idx}" data-asset="{va}" src="{va}" poster="{va}.poster.jpg" muted playsinline preload="auto" data-start="{start_s:.3}" data-duration="{dur_s:.3}" data-track-index="{vidx}" style="position:absolute;left:0;top:0;width:{w}px;height:{h}px;object-fit:cover;z-index:1;background:url('{va}.poster.jpg') center/cover no-repeat;"></video>
"#
            ));
        }

        stages_html.push_str(&format!(
            r#"  <div class="scene-stage" id="stage-{idx}">
{video_tags}    <iframe class="scene-frame" id="sc-{idx}" src="scenes/{fname}" scrolling="no" allowtransparency="true"></iframe>
  </div>
"#
        ));
    }

    let transitions_arr = transitions_js.join(",");
    let master = format!(
        r#"<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8" />
<script>window.__AUDIO_TIMING={timing};</script>
<script src="vendor/motion-physics.js"></script>
<style>
  * {{ box-sizing: border-box; margin: 0; padding: 0; }}
  html, body {{ width: {w}px; height: {h}px; overflow: hidden; background: #0B0D12; }}
  #root {{ position: relative; width: {w}px; height: {h}px; overflow: hidden; }}
  .scene-stage {{
    position: absolute; inset: 0; width: {w}px; height: {h}px;
    overflow: hidden; opacity: 0; visibility: hidden; z-index: 1;
    transform-origin: center center;
  }}
  .scene-frame {{
    position: absolute; inset: 0; width: {w}px; height: {h}px;
    border: 0; display: block; pointer-events: none;
    background: transparent; z-index: 2;
  }}
</style>
</head>
<body>
<div id="root" data-composition-id="main" data-start="0" data-duration="{total_s}" data-width="{w}" data-height="{h}">
  <svg width="0" height="0" style="position:absolute;pointer-events:none">
    <defs>
      <filter id="hf-blur-x"><feGaussianBlur id="hf-blur-x-node" in="SourceGraphic" stdDeviation="0,0" /></filter>
      <filter id="hf-blur-y"><feGaussianBlur id="hf-blur-y-node" in="SourceGraphic" stdDeviation="0,0" /></filter>
    </defs>
  </svg>
{stages_html}</div>
<script>
window.__timelines = window.__timelines || {{}};
(function () {{
  var stages = Array.from(document.querySelectorAll('.scene-stage'));
  var frames = stages.map(function (st) {{ return st.querySelector('iframe.scene-frame'); }});
  var videosByStage = stages.map(function (st) {{ return Array.from(st.querySelectorAll('video.scene-ai-video')); }});
  var transitions = [{transitions_arr}];
  var blurX = document.getElementById('hf-blur-x-node');
  var blurY = document.getElementById('hf-blur-y-node');
  var raw = (window.__AUDIO_TIMING && Array.isArray(window.__AUDIO_TIMING.scenes)) ? window.__AUDIO_TIMING.scenes : [];
  var totalSec = {total_s};
  var plan = stages.map(function (_, i) {{
    var s = raw[i];
    if (s && typeof s.start === 'number' && typeof s.duration === 'number') {{
      return {{ start: s.start / 1000, dur: Math.max(0.5, s.duration / 1000) }};
    }}
    var step = totalSec / Math.max(1, stages.length);
    return {{ start: i * step, dur: step }};
  }});

  function clockPolygon(p) {{
    if (p <= 0) return 'polygon(50% 50%, 50% 0%, 50% 0%)';
    if (p >= 1) return 'none';
    var deg = p * 360;
    var pts = ['50% 50%', '50% -50%'];
    var corners = [
      [45, '150% -50%'],
      [135, '150% 150%'],
      [225, '-50% 150%'],
      [315, '-50% -50%']
    ];
    for (var i = 0; i < corners.length; i++) {{
      if (deg > corners[i][0]) pts.push(corners[i][1]);
    }}
    var rad = (deg - 90) * Math.PI / 180;
    var x = 50 + Math.cos(rad) * 140;
    var y = 50 + Math.sin(rad) * 140;
    pts.push(x.toFixed(2) + '% ' + y.toFixed(2) + '%');
    return 'polygon(' + pts.join(', ') + ')';
  }}

  function syncVideoSlot(idx) {{
    var list = videosByStage[idx] || [];
    var f = frames[idx];
    if (!list.length || !f || !f.contentDocument) return;
    for (var v = 0; v < list.length; v++) {{
      var vid = list[v];
      try {{
        var asset = vid.getAttribute('data-asset') || '';
        var slot = f.contentDocument.querySelector('[data-ai-video="' + asset + '"]') || (list.length === 1 ? f.contentDocument.querySelector('[data-ai-video]') : null);
        var next = vid.nextElementSibling;
        var renderImg = (next && next.classList && next.classList.contains('__render_frame__')) ? next : null;
        if (!slot) {{
          vid.style.left = '0px';
          vid.style.top = '0px';
          vid.style.width = '{w}px';
          vid.style.height = '{h}px';
          vid.style.borderRadius = '0px';
          vid.style.boxShadow = 'none';
          vid.style.zIndex = '1';
          vid.style.opacity = '1';
          continue;
        }}
        var r = slot.getBoundingClientRect();
        var cs = f.contentWindow.getComputedStyle(slot);
        var fit = slot.getAttribute('data-fit') || 'cover';
        var isInset = r.width < {inset_w_lim} || r.height < {inset_h_lim};
        var z = isInset ? (slot.getAttribute('data-layer') === 'behind' ? '1' : '3') : '1';
        var targets = renderImg ? [vid, renderImg] : [vid];
        for (var k = 0; k < targets.length; k++) {{
          var el = targets[k];
          el.style.left = r.left.toFixed(2) + 'px';
          el.style.top = r.top.toFixed(2) + 'px';
          el.style.width = Math.max(2, r.width).toFixed(2) + 'px';
          el.style.height = Math.max(2, r.height).toFixed(2) + 'px';
          el.style.borderRadius = cs.borderRadius || '0px';
          el.style.boxShadow = cs.boxShadow && cs.boxShadow !== 'none' ? cs.boxShadow : 'none';
          el.style.opacity = cs.opacity || '1';
          el.style.objectFit = fit;
          el.style.zIndex = z;
        }}
      }} catch (_e) {{}}
    }}
  }}

  function seekFrame(idx, localSec) {{
    var f = frames[idx];
    if (!f || !f.contentWindow) return;
    var w = f.contentWindow;
    w.__SCENE_DURATION = plan[idx].dur;
    var clamped = Math.max(0, Math.min(plan[idx].dur, localSec));
    try {{
      var tls = w.__timelines || {{}};
      var called = false;
      for (var k in tls) {{
        var tl = tls[k];
        if (tl && typeof tl.seek === 'function') {{ tl.seek(clamped); called = true; }}
        else if (tl && typeof tl.time === 'function') {{ tl.time(clamped); called = true; }}
      }}
      if (!called && typeof w.seek === 'function') w.seek(clamped);
    }} catch (_e) {{}}
    syncVideoSlot(idx);
  }}

  function seek(sec) {{
    var t = Math.max(0, Number(sec) || 0);
    var active = 0;
    for (var i = 0; i < plan.length; i++) {{
      if (t >= plan[i].start) active = i;
    }}
    var trDur = 0.45;
    var local = t - plan[active].start;
    var inTrans = active > 0 && local < trDur && transitions[active] !== 'cut';
    var rawP = inTrans ? Math.max(0, Math.min(1, local / trDur)) : 1;
    var p = (window.Motion && typeof window.Motion.easeInOutCubic === 'function')
      ? window.Motion.easeInOutCubic(rawP)
      : rawP * rawP * (3 - 2 * rawP);
    // Cinema whip-pan directional blur bell curve (peaks at p=0.5, exact 0 at rest so text is razor-sharp)
    var vel = inTrans ? 4 * rawP * (1 - rawP) : 0;
    var kind = transitions[active] || 'push_left';
    if (blurX) blurX.setAttribute('stdDeviation', (kind === 'push_left' ? (vel * 22).toFixed(2) : (kind === 'wipe_left' ? (vel * 8).toFixed(2) : '0')) + ',0');
    if (blurY) blurY.setAttribute('stdDeviation', '0,' + (kind === 'push_up' ? (vel * 18).toFixed(2) : (kind === 'wipe_up' ? (vel * 7).toFixed(2) : '0')));

    for (var j = 0; j < stages.length; j++) {{
      var el = stages[j];
      if (j === active) {{
        el.style.visibility = 'visible';
        el.style.opacity = '1';
        el.style.zIndex = '10';
        el.style.filter = 'none';
        if (inTrans) {{
          if (kind === 'push_left') {{
            el.style.clipPath = 'none';
            el.style.transform = 'translateX(' + ((1 - p) * {w}).toFixed(2) + 'px)';
            el.style.filter = vel > 0.04 ? 'url(#hf-blur-x)' : 'none';
          }} else if (kind === 'push_up') {{
            el.style.clipPath = 'none';
            el.style.transform = 'translateY(' + ((1 - p) * {h}).toFixed(2) + 'px)';
            el.style.filter = vel > 0.04 ? 'url(#hf-blur-y)' : 'none';
          }} else if (kind === 'clock_wipe') {{
            el.style.clipPath = clockPolygon(p);
            el.style.transform = 'scale(' + (1.03 - 0.03 * p).toFixed(4) + ')';
          }} else if (kind === 'wipe_left') {{
            el.style.clipPath = 'inset(0 0 0 ' + ((1 - p) * 100).toFixed(2) + '%)';
            el.style.transform = 'translateX(' + ((1 - p) * 48).toFixed(2) + 'px)';
            el.style.filter = vel > 0.05 ? 'url(#hf-blur-x)' : 'none';
          }} else if (kind === 'wipe_up') {{
            el.style.clipPath = 'inset(' + ((1 - p) * 100).toFixed(2) + '% 0 0 0)';
            el.style.transform = 'translateY(' + ((1 - p) * 40).toFixed(2) + 'px)';
            el.style.filter = vel > 0.05 ? 'url(#hf-blur-y)' : 'none';
          }} else if (kind === 'circle_reveal') {{
            el.style.clipPath = 'circle(' + (p * 125).toFixed(2) + '% at 50% 50%)';
            el.style.transform = 'scale(' + (1.06 - 0.06 * p).toFixed(4) + ')';
          }} else if (kind === 'zoom_in') {{
            el.style.clipPath = 'none';
            el.style.opacity = String(Math.min(1, p * 1.4));
            el.style.transform = 'scale(' + (0.90 + 0.10 * p).toFixed(4) + ')';
          }} else if (kind === 'morph_flash') {{
            el.style.clipPath = 'inset(' + ((1 - p) * 12).toFixed(2) + '% ' + ((1 - p) * 12).toFixed(2) + '% round ' + ((1 - p) * 48).toFixed(1) + 'px)';
            el.style.transform = 'scale(' + (0.95 + 0.05 * p).toFixed(4) + ')';
          }} else {{
            el.style.clipPath = 'none';
            el.style.transform = 'none';
          }}
        }} else {{
          el.style.clipPath = 'none';
          el.style.transform = 'none';
        }}
        seekFrame(j, local);
      }} else if (inTrans && j === active - 1) {{
        el.style.visibility = 'visible';
        el.style.opacity = '1';
        el.style.zIndex = '5';
        el.style.clipPath = 'none';
        if (kind === 'push_left') {{
          el.style.transform = 'translateX(' + (-p * {w}).toFixed(2) + 'px)';
          el.style.filter = vel > 0.04 ? 'url(#hf-blur-x)' : 'none';
        }} else if (kind === 'push_up') {{
          el.style.transform = 'translateY(' + (-p * {h}).toFixed(2) + 'px)';
          el.style.filter = vel > 0.04 ? 'url(#hf-blur-y)' : 'none';
        }} else {{
          el.style.transform = 'scale(' + (1 + 0.04 * p).toFixed(4) + ')';
          el.style.filter = 'none';
        }}
        seekFrame(j, plan[j].dur);
      }} else {{
        el.style.visibility = 'hidden';
        el.style.opacity = '0';
        el.style.zIndex = '1';
        el.style.clipPath = 'none';
        el.style.transform = 'none';
        el.style.filter = 'none';
      }}
    }}
  }}

  frames.forEach(function (f, idx) {{
    if (f) f.addEventListener('load', function () {{ seekFrame(idx, 0); }});
  }});
  seek(0);
  window.__timelines['main'] = {{ seek: seek, time: seek }};
  window.seek = seek;
}})();
</script>
</body>
</html>"#
    );
    fs::write(dossier.join("index.html"), master).map_err(|e| e.to_string())
}

fn executer_hyperframes(dossier: &Path, args: &[String], timeout_s: u64) -> Result<(), String> {
    let bin = disponible().ok_or("HyperFrames absent de ce poste")?;
    let journal = dossier.join("hf.log");
    let out = fs::File::create(&journal).map_err(|e| e.to_string())?;
    let err = out.try_clone().map_err(|e| e.to_string())?;
    let mut cmd = Command::new(&bin);
    cmd.current_dir(dossier).args(args);
    let mut enfant = cmd
        .stdout(std::process::Stdio::from(out))
        .stderr(std::process::Stdio::from(err))
        .spawn()
        .map_err(|e| format!("impossible de lancer hyperframes : {e}"))?;
    let limite = Instant::now() + Duration::from_secs(timeout_s);
    loop {
        if let Some(statut) = enfant.try_wait().map_err(|e| e.to_string())? {
            if statut.success() {
                return Ok(());
            }
            let texte = fs::read_to_string(&journal).unwrap_or_default();
            let trimmed = texte.trim().to_string();
            let chars: Vec<char> = trimmed.chars().collect();
            let extrait: String = if chars.len() > 400 {
                chars[chars.len() - 400..].iter().collect()
            } else {
                trimmed
            };
            return Err(format!("hyperframes a échoué ({statut}) : {extrait}"));
        }
        if Instant::now() > limite {
            let _ = enfant.kill();
            let _ = enfant.wait();
            return Err("hyperframes n'a pas fini dans les temps".into());
        }
        std::thread::sleep(Duration::from_millis(150));
    }
}

/// Rend une composition HyperFrames en MP4 (nettoie tout verrou orphelin, accélère le transport vidéo en JPG,
/// et adapte le nombre de workers Chromium pour éviter la saturation CPU/RAM sur les films hybrides).
pub fn rendre_mp4(dossier: &Path, sortie: &Path, fps: u32) -> Result<(), String> {
    if let Ok(home) = std::env::var("HOME") {
        let _ = fs::remove_file(Path::new(&home).join(".cache/hyperframes/locks/render.lock"));
    }
    let _ = fs::remove_file("/work/.cache/hyperframes/locks/render.lock");
    let a_video_ia = fs::read_to_string(dossier.join("index.html"))
        .map(|s| s.contains("<video"))
        .unwrap_or(false);
    let workers = if a_video_ia { "2" } else { "4" };
    let args = vec![
        "render".into(),
        "--no-browser-gpu".into(),
        "--no-low-memory-mode".into(),
        "--no-wait".into(),
        "--video-frame-format".into(),
        "jpg".into(),
        "--workers".into(),
        workers.into(),
        "--output".into(),
        sortie.display().to_string(),
        "--fps".into(),
        fps.clamp(15, 60).to_string(),
    ];
    executer_hyperframes(dossier, &args, TIMEOUT_RENDU_S)?;
    if fs::metadata(sortie).is_ok_and(|m| m.len() > 1000) {
        Ok(())
    } else {
        Err("vidéo HyperFrames vide".into())
    }
}

/// Rend une composition HTML pilotée par `window.seek(t)` ou `window.__timelines` via Chromium + ffmpeg
/// en résolution native (`largeur × hauteur`) avec flou de mouvement optique cinéma (`subframes = 1..8`,
/// cumul direct en mémoire sur le canvas + détecteur anti-pop inter-frames dans `qa_json`).
pub fn rendre_cinema_mp4(
    dossier: &Path,
    sortie: &Path,
    duree_s: f64,
    fps: u32,
    subframes: u32,
    largeur: u32,
    hauteur: u32,
    qa_json: Option<&Path>,
) -> Result<(), String> {
    let script = std::env::var("HYPERFRAMES_CINEMA_SCRIPT")
        .unwrap_or_else(|_| "/opt/hyperframes/render-cinema.mjs".into());
    if !Path::new(&script).exists() {
        return rendre_mp4(dossier, sortie, fps);
    }
    let w = (largeur.clamp(360, 1920)) & !1;
    let h = (hauteur.clamp(360, 1920)) & !1;
    let journal = dossier.join("cinema.log");
    let out = fs::File::create(&journal).map_err(|e| e.to_string())?;
    let err = out.try_clone().map_err(|e| e.to_string())?;
    let mut cmd = Command::new("node");
    cmd.arg(&script)
        .arg(dossier)
        .arg(sortie)
        .arg(format!("{:.3}", duree_s.max(0.5)))
        .arg(fps.clamp(15, 60).to_string())
        .arg(subframes.clamp(1, 8).to_string())
        .arg(w.to_string())
        .arg(h.to_string());
    if let Some(qa) = qa_json {
        cmd.arg(qa);
    }
    let mut enfant = cmd
        .stdout(std::process::Stdio::from(out))
        .stderr(std::process::Stdio::from(err))
        .spawn()
        .map_err(|e| format!("impossible de lancer render-cinema : {e}"))?;
    let limite = Instant::now() + Duration::from_secs(TIMEOUT_RENDU_S);
    loop {
        if let Some(statut) = enfant.try_wait().map_err(|e| e.to_string())? {
            if statut.success() {
                break;
            }
            let texte = fs::read_to_string(&journal).unwrap_or_default();
            let trimmed = texte.trim().to_string();
            let chars: Vec<char> = trimmed.chars().collect();
            let extrait: String = if chars.len() > 420 {
                let head: String = chars[..200].iter().collect();
                let tail: String = chars[chars.len() - 200..].iter().collect();
                format!("{head} … {tail}")
            } else {
                trimmed
            };
            return Err(format!("render-cinema a échoué ({statut}) : {extrait}"));
        }
        if Instant::now() > limite {
            let _ = enfant.kill();
            let _ = enfant.wait();
            return Err("render-cinema n'a pas fini dans les temps".into());
        }
        std::thread::sleep(Duration::from_millis(150));
    }
    if fs::metadata(sortie).is_ok_and(|m| m.len() > 1000) {
        Ok(())
    } else {
        Err("vidéo render-cinema vide".into())
    }
}

/// Si la composition définit `window.renderAudio()`, évalue la bande-son Web Audio API (`OfflineAudioContext`)
/// hors ligne dans Chromium et écrit un WAV 48 kHz stéréo prêt à être muxé en AAC.
pub fn rendre_audio_web(dossier: &Path, sortie_wav: &Path) -> Result<bool, String> {
    let html = fs::read_to_string(dossier.join("index.html")).unwrap_or_default();
    if !html.contains("renderAudio") {
        return Ok(false);
    }
    let script = std::env::var("HYPERFRAMES_AUDIO_SCRIPT")
        .unwrap_or_else(|_| "/opt/hyperframes/render-audio.mjs".into());
    if !Path::new(&script).exists() {
        return Ok(false);
    }
    let journal = dossier.join("audio.log");
    let out = fs::File::create(&journal).map_err(|e| e.to_string())?;
    let err = out.try_clone().map_err(|e| e.to_string())?;
    let mut enfant = Command::new("node")
        .arg(&script)
        .arg(dossier)
        .arg(sortie_wav)
        .stdout(std::process::Stdio::from(out))
        .stderr(std::process::Stdio::from(err))
        .spawn()
        .map_err(|e| format!("impossible de lancer render-audio : {e}"))?;
    let limite = Instant::now() + Duration::from_secs(TIMEOUT_APERCU_S);
    loop {
        if let Some(statut) = enfant.try_wait().map_err(|e| e.to_string())? {
            if statut.success() {
                return Ok(fs::metadata(sortie_wav).is_ok_and(|m| m.len() > 44));
            }
            let texte = fs::read_to_string(&journal).unwrap_or_default();
            return Err(format!("render-audio a échoué ({statut}) : {}", texte.trim()));
        }
        if Instant::now() > limite {
            let _ = enfant.kill();
            let _ = enfant.wait();
            return Err("render-audio n'a pas fini dans les temps".into());
        }
        std::thread::sleep(Duration::from_millis(120));
    }
}

/// Capture une ou plusieurs images d'aperçu à des instants donnés (en secondes) et les copie vers `sorties`.
pub fn instantanes(dossier: &Path, instants_s: &[f64], sorties: &[PathBuf]) -> Result<(), String> {
    if instants_s.is_empty() || instants_s.len() != sorties.len() {
        return Err("instants et fichiers de sortie incompatibles".into());
    }
    let at = instants_s
        .iter()
        .map(|s| format!("{:.2}", s.max(0.0)))
        .collect::<Vec<_>>()
        .join(",");
    let rep = dossier.join("snapshots");
    fs::create_dir_all(&rep).map_err(|e| e.to_string())?;
    let args = vec![
        "snapshot".into(),
        "--no-browser-gpu".into(),
        "--output".into(),
        rep.display().to_string(),
        "--at".into(),
        at,
    ];
    executer_hyperframes(dossier, &args, TIMEOUT_APERCU_S)?;
    let mut pngs: Vec<PathBuf> = Vec::new();
    let mut piles = vec![rep, dossier.join(".hyperframes").join("artifacts").join("snapshots")];
    while let Some(dir) = piles.pop() {
        if let Ok(entrees) = fs::read_dir(&dir) {
            for e in entrees.flatten() {
                let p = e.path();
                if p.is_dir() {
                    piles.push(p);
                } else if p.extension().and_then(|x| x.to_str()) == Some("png") {
                    pngs.push(p);
                }
            }
        }
    }
    pngs.sort();
    if pngs.len() < sorties.len() {
        return Err(format!(
            "HyperFrames n'a rendu que {} image(s) sur {}",
            pngs.len(),
            sorties.len()
        ));
    }
    for (src, dst) in pngs.iter().zip(sorties.iter()) {
        fs::copy(src, dst).map_err(|e| e.to_string())?;
    }
    Ok(())
}

/// Capture chaque scène à son instant clé ET exécute l'audit visuel/DOM/3D universel (qa-audit.mjs)
/// dans une seule session Chromium hors ligne aux dimensions exactes `largeur × hauteur`.
pub fn auditer_et_capturer(
    dossier: &Path,
    instants_s: &[f64],
    sorties: &[PathBuf],
    largeur: u32,
    hauteur: u32,
) -> Result<Value, String> {
    if instants_s.is_empty() || instants_s.len() != sorties.len() {
        return Err("instants et fichiers de sortie incompatibles".into());
    }
    let script = std::env::var("HYPERFRAMES_QA_SCRIPT")
        .unwrap_or_else(|_| "/opt/hyperframes/qa-audit.mjs".into());
    if !Path::new(&script).exists() {
        instantanes(dossier, instants_s, sorties)?;
        return Ok(Value::Null);
    }
    let w = (largeur.clamp(360, 1920)) & !1;
    let h = (hauteur.clamp(360, 1920)) & !1;
    let at = instants_s
        .iter()
        .map(|s| format!("{:.2}", s.max(0.0)))
        .collect::<Vec<_>>()
        .join(",");
    let rep_frames = dossier.join("qa_frames");
    let rapport = dossier.join("qa_report.json");
    let journal = dossier.join("qa.log");
    fs::create_dir_all(&rep_frames).map_err(|e| e.to_string())?;
    let out = fs::File::create(&journal).map_err(|e| e.to_string())?;
    let err = out.try_clone().map_err(|e| e.to_string())?;
    let mut enfant = Command::new("node")
        .arg(&script)
        .arg(dossier)
        .arg(&at)
        .arg(&rep_frames)
        .arg(&rapport)
        .arg(w.to_string())
        .arg(h.to_string())
        .stdout(std::process::Stdio::from(out))
        .stderr(std::process::Stdio::from(err))
        .spawn()
        .map_err(|e| format!("impossible de lancer qa-audit : {e}"))?;
    let limite = Instant::now() + Duration::from_secs(TIMEOUT_APERCU_S);
    loop {
        if let Some(statut) = enfant.try_wait().map_err(|e| e.to_string())? {
            if statut.success() {
                break;
            }
            let texte = fs::read_to_string(&journal).unwrap_or_default();
            return Err(format!("qa-audit a échoué ({statut}) : {}", texte.trim()));
        }
        if Instant::now() > limite {
            let _ = enfant.kill();
            let _ = enfant.wait();
            return Err("qa-audit n'a pas fini dans les temps".into());
        }
        std::thread::sleep(Duration::from_millis(120));
    }
    for (i, dst) in sorties.iter().enumerate() {
        let src = rep_frames.join(format!("frame_{}.png", i + 1));
        fs::copy(&src, dst).map_err(|e| format!("capture scène {} absente : {e}", i + 1))?;
    }
    let brut = fs::read_to_string(&rapport).map_err(|e| format!("rapport QA illisible : {e}"))?;
    serde_json::from_str(&brut).map_err(|e| format!("rapport QA JSON invalide : {e}"))
}

/// Piste musicale studio dédiée (ex. générée via Lyria 3) avec alignement automatique du drop.
pub struct PisteMusique<'a> {
    pub chemin: &'a Path,
    pub offset_s: f64,
    pub bpm: Option<f64>,
    pub drop_s: Option<f64>,
    pub target_drop_s: Option<f64>,
}

/// Injecte `window.__AUDIO_TIMING`, `window.__WORD_TIMINGS`, `window.__MUSIC_TIMING` (quand disponibles)
/// et les polices locales `Geist` dans la composition HTML, et met à jour `data-duration` à la durée totale réelle.
pub fn injecter_studio_meta(
    html: &str,
    timing: &Value,
    word_timings: &Value,
    music_timing: &Value,
) -> String {
    let mut out = injecter_timing(html, timing);
    let mut extra = String::new();
    if !word_timings.is_null() {
        extra.push_str(&format!("<script>window.__WORD_TIMINGS={word_timings};</script>"));
    }
    if !music_timing.is_null() {
        extra.push_str(&format!("<script>window.__MUSIC_TIMING={music_timing};</script>"));
    }
    if !out.contains("vendor/fonts/geist-400.woff2") {
        extra.push_str(
            "<style>\
            @font-face{font-family:'Geist';src:url('vendor/fonts/geist-400.woff2') format('woff2');font-weight:400;font-style:normal;font-display:block;}\
            @font-face{font-family:'Geist';src:url('vendor/fonts/geist-500.woff2') format('woff2');font-weight:500;font-style:normal;font-display:block;}\
            @font-face{font-family:'Geist';src:url('vendor/fonts/geist-600.woff2') format('woff2');font-weight:600;font-style:normal;font-display:block;}\
            @font-face{font-family:'Geist';src:url('vendor/fonts/geist-700.woff2') format('woff2');font-weight:700;font-style:normal;font-display:block;}\
            </style>",
        );
    }
    if !extra.is_empty() {
        if let Some(pos) = out.find("<head>") {
            out.insert_str(pos + 6, &extra);
        } else if let Some(pos) = out.find("<body") {
            out.insert_str(pos, &extra);
        } else {
            out.insert_str(0, &extra);
        }
    }
    out
}

/// Injecte `window.__AUDIO_TIMING` dans la composition HTML et met à jour `data-duration`
/// à la durée totale réelle de la voix off (pipeline Audio-First : zéro image gelée).
pub fn injecter_timing(html: &str, timing: &Value) -> String {
    let total_ms = timing["total_ms"].as_u64().unwrap_or(0);
    if total_ms == 0 {
        return html.to_string();
    }
    let total_s = format!("{:.3}", total_ms as f64 / 1000.0);
    let mut out = remplacer_attribut(html, "data-duration", &total_s);
    let script = format!("<script>window.__AUDIO_TIMING={timing};</script>");
    if let Some(pos) = out.find("<head>") {
        out.insert_str(pos + 6, &script);
    } else if let Some(pos) = out.find("<body") {
        out.insert_str(pos, &script);
    } else {
        out.insert_str(0, &script);
    }
    out
}

fn remplacer_attribut(html: &str, attr: &str, valeur: &str) -> String {
    let motif = format!("{attr}=\"");
    if let Some(debut) = html.find(&motif) {
        let val_debut = debut + motif.len();
        if let Some(fin_rel) = html[val_debut..].find('"') {
            let mut res = String::with_capacity(html.len() + 16);
            res.push_str(&html[..val_debut]);
            res.push_str(valeur);
            res.push_str(&html[val_debut + fin_rel..]);
            return res;
        }
    }
    html.to_string()
}

/// Mixage audio cinéma 3 bandes (`mix-audio.mjs`) : sidechain 3 bandes (lows 30 %, mids 85 %, air 55 %),
/// calibration `+9 dB` par phrase dans `300 Hz–4 kHz`, SFX calés au pic et `loudnorm -14 LUFS` 2 passes.
fn mixer_audio_cinema(
    pistes: &[PathBuf],
    debuts_ms: &[u64],
    sfx: &[(PathBuf, u64, f64)],
    soundtrack: Option<&Path>,
    musique: Option<&PisteMusique<'_>>,
    tapis_musical: bool,
    duree_ms: u64,
    tempo: Option<f64>,
    end_fade_s: f64,
    sortie_wav: &Path,
) -> Result<Option<Value>, String> {
    let script = std::env::var("HYPERFRAMES_MIX_SCRIPT")
        .unwrap_or_else(|_| "/opt/hyperframes/mix-audio.mjs".into());
    if !Path::new(&script).exists() {
        return Ok(None);
    }
    let dir = sortie_wav.parent().unwrap_or_else(|| Path::new("/tmp"));
    let cfg_path = dir.join("mix_cfg.json");
    let qa_path = dir.join("audio_qa.json");
    let tracks_json: Vec<Value> = pistes
        .iter()
        .zip(debuts_ms.iter())
        .enumerate()
        .map(|(idx, (p, &st))| {
            serde_json::json!({
                "step": idx + 1,
                "path": p.display().to_string(),
                "start_ms": st,
            })
        })
        .collect();
    let sfx_json: Vec<Value> = sfx
        .iter()
        .map(|(p, at, vol)| {
            serde_json::json!({
                "path": p.display().to_string(),
                "at_ms": at,
                "volume": vol,
            })
        })
        .collect();
    let cfg = serde_json::json!({
        "duration_ms": duree_ms.max(1000),
        "tempo": tempo.unwrap_or(1.0),
        "music_bed": tapis_musical,
        "end_fade_s": end_fade_s.max(0.0),
        "soundtrack_path": soundtrack.map(|p| p.display().to_string()),
        "music_path": musique.map(|m| m.chemin.display().to_string()),
        "music_offset_s": musique.map(|m| m.offset_s.max(0.0)).unwrap_or(0.0),
        "music_bpm": musique.and_then(|m| m.bpm),
        "music_drop_s": musique.and_then(|m| m.drop_s),
        "music_target_drop_s": musique.and_then(|m| m.target_drop_s),
        "tracks": tracks_json,
        "sfx": sfx_json,
    });
    fs::write(&cfg_path, cfg.to_string()).map_err(|e| e.to_string())?;
    let sortie = Command::new("node")
        .arg(&script)
        .arg(&cfg_path)
        .arg(sortie_wav)
        .arg(&qa_path)
        .output()
        .map_err(|e| format!("mix-audio impossible : {e}"))?;
    if !sortie.status.success() || !fs::metadata(sortie_wav).is_ok_and(|m| m.len() > 44) {
        let err = String::from_utf8_lossy(&sortie.stderr);
        eprintln!("mix-audio repli ffmpeg simple : {}", err.trim());
        return Ok(None);
    }
    let qa = fs::read_to_string(&qa_path)
        .ok()
        .and_then(|s| serde_json::from_str::<Value>(&s).ok())
        .unwrap_or(Value::Null);
    Ok(Some(qa))
}

/// Assemble une vidéo 2D (HyperFrames ou Cinema) avec ses pistes de voix off,
/// des bruitages SFX studio, une éventuelle bande-son Web Audio API (`soundtrack`),
/// un mixage cinéma 3 bandes `-14 LUFS` (avec rapport QA par phrase) et des sous-titres incrustés.
pub fn monter_2d(
    video: &Path,
    pistes: &[PathBuf],
    debuts_ms: &[u64],
    sfx: &[(PathBuf, u64, f64)],
    soundtrack: Option<&Path>,
    musique: Option<&PisteMusique<'_>>,
    tapis_musical: bool,
    duree_ms: u64,
    tempo: Option<f64>,
    sous_titres: Option<&Path>,
    end_fade_s: f64,
    sortie: &Path,
) -> Result<Option<Value>, String> {
    let duree_ok = duree_ms.max(1000);
    let duree_s = duree_ok as f64 / 1000.0;
    let s = |ms: u64| format!("{:.3}", ms as f64 / 1000.0);
    let a_voix = !pistes.is_empty();
    let a_sfx = !sfx.is_empty();
    let mus_eff = musique.map(|m| m.chemin).or(soundtrack);
    let a_mus = mus_eff.is_some();
    let son = a_voix || a_sfx || a_mus;

    // Fast path cinéma : mix-audio.mjs (3-band sidechain + calibration +9 dB par phrase + loudnorm -14 LUFS)
    // + mux vidéo en `-c:v copy` quand aucun sous-titre n'est incrusté (zéro perte & quasi instantané).
    if son {
        let master_wav = sortie.with_extension("master.wav");
        if let Ok(Some(audio_qa)) = mixer_audio_cinema(
            pistes,
            debuts_ms,
            sfx,
            soundtrack,
            musique,
            tapis_musical,
            duree_ok,
            tempo,
            end_fade_s,
            &master_wav,
        ) {
            let mut args: Vec<String> = vec![
                "-hide_banner".into(),
                "-loglevel".into(),
                "error".into(),
                "-y".into(),
                "-i".into(),
                video.display().to_string(),
                "-i".into(),
                master_wav.display().to_string(),
                "-map".into(),
                "0:v:0".into(),
                "-map".into(),
                "1:a:0".into(),
            ];
            if let Some(sub) = sous_titres {
                args.extend([
                    "-vf".into(),
                    format!("format=yuv420p,subtitles=filename={}", sub.display()),
                    "-c:v".into(),
                    "libx264".into(),
                    "-preset".into(),
                    "veryfast".into(),
                    "-crf".into(),
                    "17".into(),
                ]);
            } else {
                args.extend(["-c:v".into(), "copy".into()]);
            }
            args.extend([
                "-c:a".into(),
                "aac".into(),
                "-b:a".into(),
                "192k".into(),
                "-ar".into(),
                "48000".into(),
                "-ac".into(),
                "2".into(),
                "-movflags".into(),
                "+faststart".into(),
                "-t".into(),
                s(duree_ok),
                sortie.display().to_string(),
            ]);
            let res = ffmpeg(&args);
            let _ = fs::remove_file(&master_wav);
            res?;
            return Ok(Some(audio_qa));
        }
        let _ = fs::remove_file(&master_wav);
    }

    let mut filtres = Vec::new();
    filtres.push(format!(
        "[0:v]format=yuv420p{}[v]",
        sous_titres.map_or(String::new(), |f| format!(
            ",subtitles=filename={}",
            f.display()
        )),
    ));
    for (j, debut) in debuts_ms.iter().enumerate() {
        filtres.push(format!(
            "[{}:a]aresample=48000,aformat=channel_layouts=stereo{},adelay={debut}:all=1[a{j}]",
            j + 1,
            tempo
                .filter(|t| (t - 1.0).abs() > 0.01)
                .map_or(String::new(), |t| format!(",atempo={t:.3}")),
        ));
    }
    let sfx_offset = 1 + pistes.len();
    for (k, (_, debut_ms, vol)) in sfx.iter().enumerate() {
        let v = vol.clamp(0.05, 1.0);
        filtres.push(format!(
            "[{}:a]aresample=48000,aformat=channel_layouts=stereo,volume={v:.3},adelay={debut_ms}:all=1[sfx{k}]",
            sfx_offset + k
        ));
    }
    let mus_idx = sfx_offset + sfx.len();
    if a_mus {
        let mus_vol = if a_voix { 0.28 } else { 1.0 };
        filtres.push(format!(
            "[{mus_idx}:a]aresample=48000,aformat=channel_layouts=stereo,volume={mus_vol:.3},apad[mus]"
        ));
    }
    if son {
        let mut mix_inputs = Vec::new();
        if a_voix {
            let voix: String = (0..pistes.len()).map(|j| format!("[a{j}]")).collect();
            filtres.push(format!(
                "{voix}amix=inputs={}:normalize=0:dropout_transition=0,apad[voix]",
                pistes.len()
            ));
            mix_inputs.push("[voix]".to_string());
        }
        if a_sfx {
            let sfx_tags: String = (0..sfx.len()).map(|k| format!("[sfx{k}]")).collect();
            filtres.push(format!(
                "{sfx_tags}amix=inputs={}:normalize=0:dropout_transition=0,apad[sfxbus]",
                sfx.len()
            ));
            mix_inputs.push("[sfxbus]".to_string());
        }
        if a_mus {
            mix_inputs.push("[mus]".to_string());
        }
        // Tapis musical studio doux uniquement si aucune bande-son dédiée n'est fournie et que le tapis est activé.
        if !a_mus && tapis_musical {
            let fade_out_start = (duree_s - 2.2).max(0.5);
            filtres.push(format!(
                "aevalsrc=exprs='0.032*sin(2*PI*130.81*t)+0.024*sin(2*PI*196.00*t)+0.018*sin(2*PI*246.94*t)+0.015*sin(2*PI*293.66*t)+0.012*sin(2*PI*329.63*t)*(0.85+0.15*sin(2*PI*0.25*t))':s=48000:c=stereo:d={duree_s:.3},lowpass=f=680,afade=t=in:st=0:d=1.4,afade=t=out:st={fade_out_start:.3}:d=2.2,volume=0.11[lit]"
            ));
            mix_inputs.push("[lit]".to_string());
        }
        if mix_inputs.len() == 1 {
            filtres.push(format!("{}anull[a]", mix_inputs[0]));
        } else {
            let joined = mix_inputs.join("");
            filtres.push(format!(
                "{joined}amix=inputs={}:duration=longest:normalize=0:dropout_transition=0[a]",
                mix_inputs.len()
            ));
        }
    }
    let mut args: Vec<String> = ["-hide_banner", "-loglevel", "error", "-y", "-i"]
        .map(String::from)
        .into();
    args.push(video.display().to_string());
    for piste in pistes {
        args.push("-i".into());
        args.push(piste.display().to_string());
    }
    for (sfx_path, _, _) in sfx {
        args.push("-i".into());
        args.push(sfx_path.display().to_string());
    }
    if let Some(mus_path) = mus_eff {
        args.push("-i".into());
        args.push(mus_path.display().to_string());
    }
    args.extend([
        "-filter_complex".into(),
        filtres.join(";"),
        "-map".into(),
        "[v]".into(),
    ]);
    if son {
        args.extend(["-map", "[a]", "-c:a", "aac", "-b:a", "192k"].map(String::from));
    }
    args.extend(
        ["-c:v", "libx264", "-preset", "fast", "-crf", "17", "-movflags", "+faststart", "-t"]
            .map(String::from),
    );
    args.push(s(duree_ok));
    args.push(sortie.display().to_string());
    ffmpeg(&args)?;
    Ok(None)
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn marque_valide_les_couleurs_hex() {
        let m = Marque::lire(&json!({"accent": "#0055FF", "background": "javascript:alert(1)", "text": "#111111"}));
        assert_eq!(m.accent, "#0055FF");
        assert_eq!(m.fond, "#F7F6F2");
        assert_eq!(m.texte, "#111111");
    }

    #[test]
    fn verifier_html_refuse_les_urls_externes_et_accepte_le_local() {
        let ok = intro_html("Prise en main de Word", 3500, 1920, 1080, true, &Marque::default());
        assert!(verifier_html(&ok).is_ok());
        assert!(ok.contains("Prise en main de Word"));
        assert!(ok.contains("vendor/anime.min.js"));
        let mal = ok.replace("vendor/anime.min.js", "https://cdn.example.com/x.js");
        assert!(verifier_html(&mal).is_err());
        let seek_only = "<!DOCTYPE html><html><body><canvas id=\"c\"></canvas><script>window.seek = (t) => {};</script></body></html>";
        assert!(verifier_html(seek_only).is_ok());
    }

    #[test]
    fn intro_echappe_le_titre() {
        let html = intro_html("<script>x</script> & \"Word\"", 2000, 1280, 720, false, &Marque::default());
        assert!(!html.contains("<script>x</script>"));
        assert!(html.contains("&lt;script&gt;x&lt;/script&gt; &amp; &quot;Word&quot;"));
    }

    #[test]
    fn injecter_timing_met_a_jour_la_duree_et_injecte_le_script() {
        let html = r#"<html><head><meta charset="utf-8"></head><body><div data-composition-id="main" data-duration="10"></div></body></html>"#;
        let out = injecter_timing(html, &json!({"total_ms": 24500, "scenes": [{"step": 1, "start": 0, "duration": 24500}]}));
        assert!(out.contains("data-duration=\"24.500\""));
        assert!(out.contains("window.__AUDIO_TIMING="));
    }

    #[test]
    fn injecter_studio_meta_injecte_word_et_music_timings() {
        let html = r#"<html><head><meta charset="utf-8"></head><body><svg id="s"></svg><script>window.seek=()=>{};</script></body></html>"#;
        let out = injecter_studio_meta(
            html,
            &json!({"total_ms": 20000, "scenes": []}),
            &json!({"words": [{"word": "Klara", "start": 1.2, "end": 1.6}]}),
            &json!({"bpm": 124.0, "beat_s": 0.4839, "drop_s": 8.4, "target_drop_s": 5.0, "offset_s": 3.4}),
        );
        assert!(out.contains("window.__WORD_TIMINGS="));
        assert!(out.contains("window.__MUSIC_TIMING="));
        assert!(out.contains("vendor/fonts/geist-400.woff2"));
    }

    #[test]
    fn preparer_scenes_modulaires_incruste_video_ia_et_multi_slots_vertical() {
        let tmp = std::env::temp_dir().join(format!("hf_test_vid_{}", std::process::id()));
        let _ = fs::remove_dir_all(&tmp);
        let sc = vec![SceneModulaire {
            num: 1,
            html: r#"<!DOCTYPE html><html><body><div data-composition-id="main" data-duration="8"><div data-ai-video="assets/intro_bureau.mp4"></div><div data-ai-video="assets/cap_demo.mp4"></div></div></body></html>"#.into(),
            transition: "push_left".into(),
            video_asset: None,
            video_assets: vec![],
        }];
        let timing = json!({"total_ms": 8000, "scenes": [{"step": 1, "start": 0, "duration": 8000}]});
        preparer_scenes_modulaires(&tmp, &sc, &timing, None, 1080, 1920).expect("prep ok");
        let master = fs::read_to_string(tmp.join("index.html")).expect("index");
        assert!(master.contains(r#"data-width="1080" data-height="1920""#));
        assert!(master.contains(r#"src="assets/intro_bureau.mp4""#));
        assert!(master.contains(r#"src="assets/cap_demo.mp4""#));
        assert!(master.contains(r#"poster="assets/intro_bureau.mp4.poster.jpg""#));
        assert!(master.contains(r#"data-start="0.000" data-duration="8.000""#));
        let _ = fs::remove_dir_all(&tmp);
    }
}
