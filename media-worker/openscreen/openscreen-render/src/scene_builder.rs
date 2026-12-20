//! Builds a canonical OpenScreen `Scene` JSON matching `DEFAULT_PROJECT_APPEARANCE`
//! (`src/lib/projectDefaults.ts`) and `DEFAULT_CURSOR_SPRITES` (`src/lib/cursor/cursorThemes.ts`).

use std::path::Path;

use serde_json::{json, Map, Value};

use crate::auto_zoom::PlannedZoom;

/// Mirror of `ROUNDNESS_REFERENCE_PX` (`src/native/paramUnits.ts`).
pub const ROUNDNESS_REFERENCE_PX: f32 = 1080.0;

/// Mirror of `DEFAULT_CURSOR_SPRITES` (`src/lib/cursor/cursorThemes.ts`).
const DEFAULT_CURSOR_SPRITES: &[(&str, &str, f32, f32)] = &[
    ("arrow", "arrow.png", 0.1205, 0.0881),
    ("text", "text.png", 0.4355, 0.5369),
    ("pointer", "pointer.png", 0.3874, 0.0032),
    ("crosshair", "crosshair.png", 0.4667, 0.4667),
    ("open-hand", "open-hand.png", 0.4375, 0.1724),
    ("closed-hand", "closed-hand.png", 0.3889, 0.4455),
    ("resize-ew", "resize-ew.png", 0.485, 0.4706),
    ("resize-ns", "resize-ns.png", 0.5, 0.5),
    ("resize-nesw", "resize-nesw.png", 0.5, 0.5),
    ("resize-nwse", "resize-nwse.png", 0.5, 0.5),
    ("move", "move.png", 0.4437, 0.4437),
    ("not-allowed", "not-allowed.png", 0.5, 0.5),
    ("wait", "wait.png", 0.5, 0.5),
    ("app-starting", "app-starting.png", 0.05, 0.0537),
    ("help", "help.png", 0.0515, 0.0572),
    ("up-arrow", "up-arrow.png", 0.5, 0.069),
];

pub struct SceneOptions<'a> {
    pub screen_path: &'a str,
    pub duration_sec: f64,
    pub has_audio: bool,
    pub width: u32,
    pub height: u32,
    pub fps: u32,
    pub assets_dir: Option<&'a Path>,
    pub wallpaper_override: Option<&'a str>,
    pub padding: f32,
    pub border_radius: f32,
    pub shadow_intensity: f32,
    pub cursor_show: bool,
    pub cursor_size: f32,
    pub cursor_smoothing: f32,
    pub cursor_click_bounce: f32,
    /// Multi-tap motion blur is expensive on software Vulkan (`lavapipe`); disabled by default on CPU.
    pub motion_blur: f32,
    pub cursor_motion_blur: f32,
    pub zooms: &'a [PlannedZoom],
    pub annotations: &'a [Value],
    pub shader_effects: &'a [Value],
}

fn resolve_background(assets_dir: Option<&Path>, wallpaper_override: Option<&str>) -> Value {
    if let Some(custom) = wallpaper_override {
        let trimmed = custom.trim();
        if trimmed.starts_with('#') {
            return json!({ "kind": "color", "color": trimmed });
        }
        if !trimmed.is_empty() && Path::new(trimmed).exists() {
            return json!({ "kind": "image", "path": trimmed });
        }
    }
    if let Some(dir) = assets_dir {
        for rel in ["wallpaper11.jpg", "wallpapers/wallpaper11.jpg"] {
            let candidate = dir.join(rel);
            if candidate.exists() {
                return json!({ "kind": "image", "path": candidate.to_string_lossy() });
            }
        }
    }
    // Studio gradient fallback if wallpaper11.jpg is not staged on disk.
    json!({
        "kind": "gradient",
        "angleDeg": 135.0,
        "stops": ["#d9dee8", "#aeb8cb", "#8b98b2"],
        "offsets": [0.0, 0.55, 1.0]
    })
}

fn resolve_cursor_sprites(assets_dir: Option<&Path>) -> Map<String, Value> {
    let mut map = Map::new();
    let Some(dir) = assets_dir else {
        return map;
    };
    for &(state, filename, hx, hy) in DEFAULT_CURSOR_SPRITES {
        let candidates = [
            dir.join("cursors").join("default").join(filename),
            dir.join("cursors").join(filename),
        ];
        if let Some(found) = candidates.into_iter().find(|p| p.exists()) {
            map.insert(
                state.to_string(),
                json!({
                    "path": found.to_string_lossy(),
                    "hotspotX": hx,
                    "hotspotY": hy,
                }),
            );
        }
    }
    map
}

pub fn build_default_scene_json(opts: &SceneOptions<'_>) -> String {
    let padding_norm = (opts.padding.clamp(0.0, 100.0)) / 100.0;
    let roundness_frac = if opts.padding > 0.0 {
        opts.border_radius.clamp(0.0, 64.0) / ROUNDNESS_REFERENCE_PX
    } else {
        0.0
    };
    let shadow = opts.shadow_intensity.clamp(0.0, 1.0);
    let background = resolve_background(opts.assets_dir, opts.wallpaper_override);
    let cursor_sprites = resolve_cursor_sprites(opts.assets_dir);

    let zoom_regions: Vec<Value> = opts
        .zooms
        .iter()
        .map(|z| {
            let focus_mode = if z.id.starts_with("os-fx-zoom-") {
                "manual"
            } else {
                "auto"
            };
            json!({
                "id": z.id,
                "clipIndex": 0,
                "startSec": z.start_sec,
                "endSec": z.end_sec,
                "scale": z.scale,
                "focusX": z.focus_x,
                "focusY": z.focus_y,
                "focusMode": focus_mode,
                "rotation": null,
            })
        })
        .collect();

    let scene = json!({
        "clips": [{
            "screenPath": opts.screen_path,
            "webcamPath": "",
            "sourceStartSec": 0.0,
            "sourceEndSec": opts.duration_sec,
            "webcamOffsetSec": 0.0,
            "hasAudio": opts.has_audio,
        }],
        "layout": {
            "preset": "no-webcam",
            "webcamSize": 1.0,
            "webcamShape": "rectangle",
            "webcamMirror": false,
            "webcamPosition": null,
            "webcamReactiveZoom": false,
        },
        "effects": {
            "padding": padding_norm,
            "blur": 0.0,
            "shadow": shadow,
            "roundnessFrac": roundness_frac,
            "motionBlur": opts.motion_blur.clamp(0.0, 1.0),
            "depthOfField": false,
        },
        "background": background,
        "zoomRegions": zoom_regions,
        "speedRegions": [],
        "annotations": opts.annotations,
        "shaderEffects": opts.shader_effects,
        "cursor": {
            "show": opts.cursor_show,
            "autoHide": false,
            "size": opts.cursor_size,
            "smoothing": opts.cursor_smoothing,
            "motionBlur": opts.cursor_motion_blur.clamp(0.0, 1.0),
            "clickBounce": opts.cursor_click_bounce,
            "model3d": false,
            "clickImpact": false,
            "clipToBounds": false,
            "theme": "default",
            "cursorSprites": cursor_sprites,
        },
        "cropByClip": [null],
        "output": {
            "width": opts.width,
            "height": opts.height,
            "fps": opts.fps as f64,
        },
    });

    scene.to_string()
}

#[cfg(test)]
mod tests {
    use super::*;
    use openscreen_compositor::scene::Scene;

    #[test]
    fn generated_scene_parses_cleanly_in_openscreen_compositor() {
        let zooms = vec![PlannedZoom {
            id: "auto-zoom-1".into(),
            start_sec: 1.8,
            end_sec: 4.5,
            scale: 1.8,
            focus_x: 0.5,
            focus_y: 0.6,
        }];
        let json = build_default_scene_json(&SceneOptions {
            screen_path: "/tmp/raw.mp4",
            duration_sec: 10.0,
            has_audio: false,
            width: 1280,
            height: 720,
            fps: 30,
            assets_dir: None,
            wallpaper_override: None,
            padding: 50.0,
            border_radius: 40.0,
            shadow_intensity: 0.6,
            cursor_show: true,
            cursor_size: 3.6,
            cursor_smoothing: 0.3,
            cursor_click_bounce: 1.0,
            motion_blur: 0.0,
            cursor_motion_blur: 0.0,
            zooms: &zooms,
            annotations: &[],
            shader_effects: &[],
        });
        let parsed = Scene::from_json(&json).expect("Scene::from_json must accept default scene");
        assert_eq!(parsed.clips.len(), 1);
        assert_eq!(parsed.layout.preset, "no-webcam");
        assert!((parsed.effects.padding - 0.5).abs() < 1e-5);
        assert!((parsed.effects.shadow - 0.6).abs() < 1e-5);
        assert!((parsed.effects.roundness_frac - (40.0 / 1080.0)).abs() < 1e-5);
        assert_eq!(parsed.zoom_regions.len(), 1);
        assert_eq!(parsed.zoom_regions[0].focus_mode.as_deref(), Some("auto"));
        assert_eq!(parsed.output.width, 1280);
        assert_eq!(parsed.output.height, 720);
    }
}
