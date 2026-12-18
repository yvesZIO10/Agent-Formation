//! Translates DemoBox declarative `VisualEffects` (`callout`, `arrow`, `spotlight`,
//! `ripple`, `blur`, `keystroke`, `motion_insert`, `zoom`) into 100% native OpenScreen
//! `Scene` primitives (`annotations`, `shaderEffects`, `zoomRegions`), strictly bounded
//! inside filmed chapter windows so annotations can never bleed onto intro/outro cartons.

use std::collections::HashMap;

use serde_json::{json, Value};

use crate::auto_zoom::PlannedZoom;

const MIN_EFFECT_DURATION_MS: f64 = 250.0;
const SUBTITLE_SAFE_MAX_Y: f32 = 0.77;

const SPOTLIGHT_WGSL: &str = r#"
fn sd_round_box(p: vec2<f32>, b: vec2<f32>, r: f32) -> f32 {
    let q = abs(p) - b + vec2<f32>(r);
    return length(max(q, vec2<f32>(0.0))) + min(max(q.x, q.y), 0.0) - r;
}

fn effect(uv: vec2<f32>) -> vec4<f32> {
    let base = frame(uv);
    let fade_in = smoothstep(0.0, 0.25, ctx.region.z);
    let fade_out = smoothstep(0.0, 0.25, max(0.0, ctx.region.y - ctx.region.z));
    let alpha = fade_in * fade_out;
    if (alpha <= 0.001) {
        return base;
    }

    let aspect = max(0.25, ctx.aspect);
    let p = vec2<f32>((uv.x - params.center.x) * aspect, uv.y - params.center.y);
    let half_sz = vec2<f32>(params.half_size.x * aspect, params.half_size.y);
    let radius = min(params.radius, min(half_sz.x, half_sz.y) * 0.9);
    let d = sd_round_box(p, half_sz, radius);

    let outside = smoothstep(0.0, 0.012, d);
    let dim_factor = 1.0 - (params.dim * outside * alpha);
    var rgb = base.rgb * dim_factor;

    let ring_w = 0.0038;
    let ring = (1.0 - smoothstep(0.0, ring_w, abs(d))) * alpha;
    rgb = mix(rgb, params.accent.rgb, ring * 0.92);

    return vec4<f32>(rgb, base.a);
}
"#;

const RIPPLE_WGSL: &str = r#"
fn effect(uv: vec2<f32>) -> vec4<f32> {
    let base = frame(uv);
    let prog = clamp(ctx.region.x, 0.0, 1.0);
    let aspect = max(0.25, ctx.aspect);
    let d = length(vec2<f32>((uv.x - params.center.x) * aspect, uv.y - params.center.y));

    let eased = 1.0 - pow(1.0 - prog, 3.0);
    let r1 = 0.008 + eased * 0.055;
    let fade1 = (1.0 - prog) * smoothstep(0.0, 0.08, prog);
    let ring1 = (1.0 - smoothstep(0.0, 0.0045, abs(d - r1))) * fade1;

    let p2 = clamp((prog - 0.18) / 0.82, 0.0, 1.0);
    let r2 = 0.006 + (1.0 - pow(1.0 - p2, 3.0)) * 0.042;
    let fade2 = select(0.0, (1.0 - p2) * smoothstep(0.0, 0.1, p2), params.rings > 1.5);
    let ring2 = (1.0 - smoothstep(0.0, 0.0038, abs(d - r2))) * fade2;

    let mix_amt = clamp(ring1 * 0.88 + ring2 * 0.62, 0.0, 0.92);
    let rgb = mix(base.rgb, params.accent.rgb, mix_amt);
    return vec4<f32>(rgb, base.a);
}
"#;

#[derive(Debug, Clone, Copy)]
struct ChapterBounds {
    body_start_ms: f64,
    body_end_ms: f64,
    click_ms: Option<f64>,
}

#[derive(Debug, Clone, Copy)]
struct RectNorm {
    x: f32,
    y: f32,
    w: f32,
    h: f32,
}

impl Default for RectNorm {
    fn default() -> Self {
        Self { x: 0.0, y: 0.0, w: 1.0, h: 1.0 }
    }
}

impl RectNorm {
    fn map_point(self, x: f32, y: f32) -> (f32, f32) {
        (
            (self.x + x.clamp(0.0, 1.0) * self.w).clamp(0.01, 0.99),
            (self.y + y.clamp(0.0, 1.0) * self.h).clamp(0.01, 0.99),
        )
    }

    fn map_box(self, bx: f32, by: f32, bw: f32, bh: f32) -> (f32, f32, f32, f32) {
        let (x, y) = self.map_point(bx, by);
        let w = (bw.clamp(0.02, 1.0) * self.w).min(1.0 - x).max(0.02);
        let h = (bh.clamp(0.02, 1.0) * self.h).min(1.0 - y).max(0.02);
        (x, y, w, h)
    }
}

#[derive(Debug, Default)]
pub struct BuiltEffects {
    pub annotations: Vec<Value>,
    pub shader_effects: Vec<Value>,
    pub zooms: Vec<PlannedZoom>,
}

fn parse_hex_rgb(hex: &str) -> [f32; 4] {
    let h = hex.trim().trim_start_matches('#');
    if h.len() == 6 && h.is_ascii() {
        if let (Ok(r), Ok(g), Ok(b)) = (
            u8::from_str_radix(&h[0..2], 16),
            u8::from_str_radix(&h[2..4], 16),
            u8::from_str_radix(&h[4..6], 16),
        ) {
            return [r as f32 / 255.0, g as f32 / 255.0, b as f32 / 255.0, 1.0];
        }
    }
    [250.0 / 255.0, 93.0 / 255.0, 25.0 / 255.0, 1.0]
}

fn clean_hex(raw: Option<&str>, fallback: &str) -> String {
    if let Some(s) = raw {
        let t = s.trim();
        if t.len() == 7 && t.starts_with('#') && t[1..].bytes().all(|b| b.is_ascii_hexdigit()) {
            return t.to_string();
        }
    }
    fallback.to_string()
}

fn arrow_direction(dx: f32, dy: f32) -> &'static str {
    // Angle in degrees where 0 = right, +90 = down (screen space)
    let deg = dy.atan2(dx).to_degrees();
    match deg {
        d if (-22.5..22.5).contains(&d) => "right",
        d if (22.5..67.5).contains(&d) => "down-right",
        d if (67.5..112.5).contains(&d) => "down",
        d if (112.5..157.5).contains(&d) => "down-left",
        d if (-67.5..-22.5).contains(&d) => "up-right",
        d if (-112.5..-67.5).contains(&d) => "up",
        d if (-157.5..-112.5).contains(&d) => "up-left",
        _ => "left",
    }
}

fn parse_inset(spec: &Value) -> RectNorm {
    let Some(obj) = spec.get("content_inset").and_then(Value::as_object) else {
        return RectNorm::default();
    };
    let x = obj.get("x").and_then(Value::as_f64).unwrap_or(0.0) as f32;
    let y = obj.get("y").and_then(Value::as_f64).unwrap_or(0.0) as f32;
    let w = obj.get("w").and_then(Value::as_f64).unwrap_or(1.0) as f32;
    let h = obj.get("h").and_then(Value::as_f64).unwrap_or(1.0) as f32;
    if w > 0.1 && h > 0.1 && x >= 0.0 && y >= 0.0 && x + w <= 1.01 && y + h <= 1.01 {
        RectNorm { x, y, w, h }
    } else {
        RectNorm::default()
    }
}

fn make_text_annotation(
    id: String,
    start_sec: f64,
    end_sec: f64,
    x: f32,
    y: f32,
    w: f32,
    h: f32,
    z_index: i32,
    content: String,
    font_size_rel: f32,
    font_family: &str,
    bg_rgba: &str,
    text_color: &str,
    animation: &str,
) -> Value {
    let clamped_w = w.clamp(0.10, 0.72);
    let clamped_h = h.clamp(0.045, 0.22);
    let clamped_x = x.clamp(0.03, (0.97 - clamped_w).max(0.03));
    let clamped_y = y.clamp(0.04, (SUBTITLE_SAFE_MAX_Y - clamped_h).max(0.04));

    json!({
        "id": id,
        "clipIndex": 0,
        "startSec": start_sec,
        "endSec": end_sec,
        "kind": "text",
        "space": "frame",
        "x": clamped_x,
        "y": clamped_y,
        "w": clamped_w,
        "h": clamped_h,
        "zIndex": z_index,
        "text": {
            "content": content,
            "color": text_color,
            "backgroundColor": bg_rgba,
            "fontSizeRel": font_size_rel,
            "fontFamily": font_family,
            "fontWeight": "bold",
            "fontStyle": "normal",
            "textDecoration": "none",
            "textAlign": "center",
            "verticalAlign": "center",
            "animation": animation,
        }
    })
}

fn estimate_box_for_text(text: &str, font_size_rel: f32) -> (f32, f32) {
    let lines: Vec<&str> = text.lines().collect();
    let max_chars = lines.iter().map(|l| l.chars().count()).max().unwrap_or(8);
    let line_count = lines.len().max(1);
    let char_w = font_size_rel * 0.36;
    let w = (max_chars as f32 * char_w + 0.055).clamp(0.14, 0.56);
    let h = (line_count as f32 * (font_size_rel * 1.48) + 0.028).clamp(0.058, 0.18);
    (w, h)
}

/// Converts a DemoBox effects spec JSON into native OpenScreen annotations, shader effects, and zooms.
pub fn build_native_effects(spec: &Value, video_duration_sec: f64) -> BuiltEffects {
    let mut out = BuiltEffects::default();
    let duration_ms = (video_duration_sec.max(0.5) * 1000.0).max(
        spec.get("duration_ms").and_then(Value::as_f64).unwrap_or(0.0),
    );
    let intro_end_ms = spec
        .get("intro_end_ms")
        .and_then(Value::as_f64)
        .unwrap_or(0.0)
        .clamp(0.0, duration_ms);
    let outro_start_ms = spec
        .get("outro_start_ms")
        .and_then(Value::as_f64)
        .unwrap_or(duration_ms)
        .clamp(intro_end_ms, duration_ms);

    let brand_accent = clean_hex(spec["brand"]["accent"].as_str(), "#FA5D19");
    let inset = parse_inset(spec);

    let mut chapters_by_step: HashMap<u64, ChapterBounds> = HashMap::new();
    for ch in spec["chapters"].as_array().into_iter().flatten() {
        let Some(step) = ch["step"].as_u64() else {
            continue;
        };
        let raw_start = ch["body_start_ms"]
            .as_f64()
            .or_else(|| ch["start_ms"].as_f64())
            .unwrap_or(intro_end_ms);
        let raw_end = ch["body_end_ms"]
            .as_f64()
            .or_else(|| ch["end_ms"].as_f64())
            .unwrap_or(outro_start_ms);
        let body_start_ms = raw_start.max(intro_end_ms);
        let body_end_ms = raw_end.min(outro_start_ms).max(body_start_ms);
        let click_ms = ch["click_ms"].as_f64();
        chapters_by_step.insert(
            step,
            ChapterBounds {
                body_start_ms,
                body_end_ms,
                click_ms,
            },
        );
    }

    let mut z_cursor = 10i32;
    for (idx, fx) in spec["effects"].as_array().into_iter().flatten().enumerate() {
        let Some(kind) = fx["kind"].as_str() else {
            continue;
        };
        let ch = fx["step"].as_u64().and_then(|s| chapters_by_step.get(&s).copied());
        let win_min = ch.map(|c| c.body_start_ms).unwrap_or(intro_end_ms) + 80.0;
        let win_max = (ch.map(|c| c.body_end_ms).unwrap_or(outro_start_ms) - 120.0).max(win_min);

        let (raw_start, raw_end) = if kind == "ripple" {
            let dur = fx["duration_ms"].as_f64().unwrap_or(850.0).clamp(350.0, 2000.0);
            let start = if let Some(at) = fx["at_ms"].as_f64() {
                at
            } else if let Some(c) = ch {
                let off = fx["offset_ms"].as_f64().unwrap_or_else(|| {
                    c.click_ms
                        .map(|k| (k - c.body_start_ms).max(0.0))
                        .unwrap_or(250.0)
                });
                c.body_start_ms + off
            } else {
                intro_end_ms + 300.0
            };
            (start, start + dur)
        } else {
            let start = if let Some(s) = fx["start_ms"].as_f64() {
                s
            } else if let Some(c) = ch {
                c.body_start_ms + fx["offset_ms"].as_f64().unwrap_or(150.0)
            } else {
                intro_end_ms + 200.0
            };
            let end = if let Some(e) = fx["end_ms"].as_f64() {
                e
            } else if let Some(d) = fx["duration_ms"].as_f64() {
                start + d
            } else if let Some(c) = ch {
                (c.body_end_ms - 120.0).max(start + 800.0)
            } else {
                (start + 2600.0).min(outro_start_ms)
            };
            (start, end)
        };

        // Strictly clamp inside filmed chapter window & outside intro/outro cartons.
        let start_ms = raw_start.clamp(win_min, win_max);
        let end_ms = raw_end.clamp(start_ms, win_max);
        if end_ms - start_ms < MIN_EFFECT_DURATION_MS {
            continue;
        }
        let start_sec = start_ms / 1000.0;
        let end_sec = end_ms / 1000.0;
        let color_hex = clean_hex(fx["color"].as_str(), &brand_accent);

        match kind {
            "arrow" => {
                let (Some(from), Some(to)) = (fx["from"].as_array(), fx["to"].as_array()) else {
                    continue;
                };
                if from.len() < 2 || to.len() < 2 {
                    continue;
                }
                let (x1, y1) = inset.map_point(
                    from[0].as_f64().unwrap_or(0.4) as f32,
                    from[1].as_f64().unwrap_or(0.4) as f32,
                );
                let (x2, y2) = inset.map_point(
                    to[0].as_f64().unwrap_or(0.5) as f32,
                    to[1].as_f64().unwrap_or(0.5) as f32,
                );
                let dx = x2 - x1;
                let dy = y2 - y1;
                let dir = arrow_direction(dx, dy);
                let raw_w = dx.abs().max(0.085);
                let raw_h = dy.abs().max(0.085);
                let bx = (x1.min(x2) - (raw_w - dx.abs()) * 0.5).clamp(0.02, 0.96 - raw_w);
                let by = (y1.min(y2) - (raw_h - dy.abs()) * 0.5).clamp(0.02, (SUBTITLE_SAFE_MAX_Y - raw_h).max(0.02));

                out.annotations.push(json!({
                    "id": format!("os-arrow-{idx}"),
                    "clipIndex": 0,
                    "startSec": start_sec,
                    "endSec": end_sec,
                    "kind": "figure",
                    "space": "frame",
                    "x": bx,
                    "y": by,
                    "w": raw_w,
                    "h": raw_h,
                    "zIndex": z_cursor,
                    "figure": {
                        "direction": dir,
                        "color": color_hex,
                        "strokeWidth": 7.0,
                    }
                }));
                z_cursor += 1;

                if let Some(lbl) = fx["label"].as_str().map(str::trim).filter(|s| !s.is_empty()) {
                    let font_rel = 0.023;
                    let (tw, th) = estimate_box_for_text(lbl, font_rel);
                    let lx = x1 - tw * 0.5;
                    let ly = if y1 > 0.14 { y1 - th - 0.015 } else { y1 + 0.025 };
                    out.annotations.push(make_text_annotation(
                        format!("os-arrow-lbl-{idx}"),
                        start_sec,
                        end_sec,
                        lx,
                        ly,
                        tw,
                        th,
                        z_cursor,
                        lbl.to_string(),
                        font_rel,
                        "Inter",
                        "rgba(15, 23, 42, 0.88)",
                        "#FFFFFF",
                        "fade",
                    ));
                    z_cursor += 1;
                }
            }

            "callout" => {
                let title = fx["title"].as_str().unwrap_or("").trim();
                if title.is_empty() {
                    continue;
                }
                let badge = fx["badge"].as_str().map(str::trim).filter(|s| !s.is_empty());
                let body = fx["body"].as_str().map(str::trim).filter(|s| !s.is_empty());
                let mut content = match badge {
                    Some(b) => format!("{b} · {title}"),
                    None => title.to_string(),
                };
                if let Some(b) = body {
                    content.push('\n');
                    content.push_str(b);
                }

                let (px, py) = inset.map_point(
                    fx["x"].as_f64().unwrap_or(0.5) as f32,
                    fx["y"].as_f64().unwrap_or(0.4) as f32,
                );
                let font_rel = 0.024;
                let (tw, th) = estimate_box_for_text(&content, font_rel);
                let anchor = fx["anchor"].as_str().unwrap_or("top");
                let (tx, ty) = match anchor {
                    "bottom" => (px - tw * 0.5, py + 0.035),
                    "left" => (px - tw - 0.03, py - th * 0.5),
                    "right" => (px + 0.03, py - th * 0.5),
                    _ => (px - tw * 0.5, py - th - 0.035),
                };

                out.annotations.push(make_text_annotation(
                    format!("os-callout-{idx}"),
                    start_sec,
                    end_sec,
                    tx,
                    ty,
                    tw,
                    th,
                    z_cursor,
                    content,
                    font_rel,
                    "Inter",
                    "rgba(15, 23, 42, 0.90)",
                    "#FFFFFF",
                    "pop",
                ));
                z_cursor += 1;
            }

            "motion_insert" => {
                let headline = fx["headline"].as_str().unwrap_or("").trim();
                if headline.is_empty() {
                    continue;
                }
                let badge = fx["badge"].as_str().map(str::trim).filter(|s| !s.is_empty());
                let subtitle = fx["subtitle"].as_str().map(str::trim).filter(|s| !s.is_empty());
                let is_vigilance = badge
                    .is_some_and(|b| b.to_ascii_lowercase().contains("vigilance"));

                let mut content = match badge {
                    Some(b) => format!("{b} · {headline}"),
                    None => headline.to_string(),
                };
                if let Some(sub) = subtitle {
                    content.push('\n');
                    content.push_str(sub);
                }
                let font_rel = 0.025;
                let (tw, th) = estimate_box_for_text(&content, font_rel);
                let bg = if is_vigilance {
                    "rgba(154, 52, 18, 0.92)"
                } else {
                    "rgba(15, 23, 42, 0.92)"
                };

                out.annotations.push(make_text_annotation(
                    format!("os-insert-{idx}"),
                    start_sec,
                    end_sec,
                    0.5 - tw * 0.5,
                    0.06,
                    tw,
                    th,
                    z_cursor,
                    content,
                    font_rel,
                    "Inter",
                    bg,
                    "#FFFFFF",
                    "rise",
                ));
                z_cursor += 1;
            }

            "keystroke" => {
                let keys: Vec<&str> = fx["keys"]
                    .as_array()
                    .into_iter()
                    .flatten()
                    .filter_map(Value::as_str)
                    .map(str::trim)
                    .filter(|s| !s.is_empty())
                    .collect();
                if keys.is_empty() {
                    continue;
                }
                let content = keys.join(" + ");
                let font_rel = 0.027;
                let (tw, th) = estimate_box_for_text(&content, font_rel);
                let pos = fx["position"].as_str().unwrap_or("bottom-right");
                let (kx, ky) = match pos {
                    "top-right" => (0.95 - tw, 0.06),
                    "bottom-center" => (0.5 - tw * 0.5, SUBTITLE_SAFE_MAX_Y - th - 0.02),
                    _ => (0.95 - tw, SUBTITLE_SAFE_MAX_Y - th - 0.02),
                };

                out.annotations.push(make_text_annotation(
                    format!("os-key-{idx}"),
                    start_sec,
                    end_sec,
                    kx,
                    ky,
                    tw,
                    th,
                    z_cursor,
                    content,
                    font_rel,
                    "IBM Plex Mono",
                    "rgba(15, 23, 42, 0.92)",
                    "#F8FAFC",
                    "pop",
                ));
                z_cursor += 1;
            }

            "blur" => {
                let Some(b) = fx["box"].as_array() else {
                    continue;
                };
                if b.len() < 4 {
                    continue;
                }
                let (bx, by, bw, bh) = inset.map_box(
                    b[0].as_f64().unwrap_or(0.0) as f32,
                    b[1].as_f64().unwrap_or(0.0) as f32,
                    b[2].as_f64().unwrap_or(0.2) as f32,
                    b[3].as_f64().unwrap_or(0.1) as f32,
                );
                let style = match fx["style"].as_str() {
                    Some("mosaic") => "mosaic",
                    _ => "blur",
                };
                out.annotations.push(json!({
                    "id": format!("os-blur-{idx}"),
                    "clipIndex": 0,
                    "startSec": start_sec,
                    "endSec": end_sec,
                    "kind": "blur",
                    "space": "frame",
                    "x": bx,
                    "y": by,
                    "w": bw,
                    "h": bh,
                    "zIndex": 1,
                    "blur": {
                        "style": style,
                        "shape": "rectangle",
                        "color": "white",
                        "intensity": 20.0,
                        "blockSize": 16.0,
                    }
                }));
            }

            "spotlight" => {
                let Some(b) = fx["box"].as_array() else {
                    continue;
                };
                if b.len() < 4 {
                    continue;
                }
                let (bx, by, bw, bh) = inset.map_box(
                    b[0].as_f64().unwrap_or(0.25) as f32,
                    b[1].as_f64().unwrap_or(0.25) as f32,
                    b[2].as_f64().unwrap_or(0.24) as f32,
                    b[3].as_f64().unwrap_or(0.22) as f32,
                );
                let dim = fx["dim"].as_f64().unwrap_or(0.46).clamp(0.15, 0.72) as f32;
                let radius = (fx["radius"].as_f64().unwrap_or(14.0) as f32 / 1080.0).clamp(0.004, 0.05);
                let accent_rgba = parse_hex_rgb(&color_hex);

                out.shader_effects.push(json!({
                    "clipIndex": 0,
                    "startSec": start_sec,
                    "endSec": end_sec,
                    "target": "image",
                    "contract": 1,
                    "code": SPOTLIGHT_WGSL,
                    "params": [
                        { "name": "center", "type": "point" },
                        { "name": "half_size", "type": "point" },
                        { "name": "dim", "type": "number" },
                        { "name": "radius", "type": "number" },
                        { "name": "accent", "type": "color" }
                    ],
                    "values": {
                        "center": [bx + bw * 0.5, by + bh * 0.5],
                        "half_size": [bw * 0.5, bh * 0.5],
                        "dim": dim,
                        "radius": radius,
                        "accent": accent_rgba
                    }
                }));

                if let Some(lbl) = fx["label"].as_str().map(str::trim).filter(|s| !s.is_empty()) {
                    let font_rel = 0.023;
                    let (tw, th) = estimate_box_for_text(lbl, font_rel);
                    let lx = bx + bw * 0.5 - tw * 0.5;
                    let ly = if by > 0.14 { by - th - 0.018 } else { by + bh + 0.018 };
                    out.annotations.push(make_text_annotation(
                        format!("os-spot-lbl-{idx}"),
                        start_sec,
                        end_sec,
                        lx,
                        ly,
                        tw,
                        th,
                        z_cursor,
                        lbl.to_string(),
                        font_rel,
                        "Inter",
                        "rgba(15, 23, 42, 0.90)",
                        "#FFFFFF",
                        "rise",
                    ));
                    z_cursor += 1;
                }
            }

            "ripple" => {
                let (px, py) = inset.map_point(
                    fx["x"].as_f64().unwrap_or(0.5) as f32,
                    fx["y"].as_f64().unwrap_or(0.5) as f32,
                );
                let rings = fx["rings"].as_f64().unwrap_or(2.0).clamp(1.0, 3.0) as f32;
                let accent_rgba = parse_hex_rgb(&color_hex);

                out.shader_effects.push(json!({
                    "clipIndex": 0,
                    "startSec": start_sec,
                    "endSec": end_sec,
                    "target": "image",
                    "contract": 1,
                    "code": RIPPLE_WGSL,
                    "params": [
                        { "name": "center", "type": "point" },
                        { "name": "rings", "type": "number" },
                        { "name": "accent", "type": "color" }
                    ],
                    "values": {
                        "center": [px, py],
                        "rings": rings,
                        "accent": accent_rgba
                    }
                }));
            }

            "zoom" => {
                let (px, py) = inset.map_point(
                    fx["x"].as_f64().unwrap_or(0.5) as f32,
                    fx["y"].as_f64().unwrap_or(0.5) as f32,
                );
                let scale = fx["scale"].as_f64().unwrap_or(1.45).clamp(1.1, 2.2) as f32;
                let overlaps = out
                    .zooms
                    .iter()
                    .any(|z| start_sec < z.end_sec && end_sec > z.start_sec);
                if !overlaps {
                    out.zooms.push(PlannedZoom {
                        id: format!("os-fx-zoom-{idx}"),
                        start_sec,
                        end_sec,
                        scale,
                        focus_x: px,
                        focus_y: py,
                    });
                }
            }

            _ => {}
        }
    }

    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use openscreen_compositor::scene::Scene;
    use openscreen_compositor::shader_fx;

    #[test]
    fn spotlight_and_ripple_wgsl_shaders_pass_naga_validation() {
        let spec = json!({
            "duration_ms": 15000,
            "intro_end_ms": 3000,
            "outro_start_ms": 12000,
            "brand": { "accent": "#FA5D19" },
            "chapters": [{ "step": 1, "body_start_ms": 3000, "body_end_ms": 12000 }],
            "effects": [
                { "kind": "spotlight", "step": 1, "offset_ms": 500, "duration_ms": 2000, "box": [0.3, 0.3, 0.25, 0.2], "dim": 0.45, "label": "Zone clé" },
                { "kind": "ripple", "step": 1, "offset_ms": 1000, "duration_ms": 850, "x": 0.5, "y": 0.5, "rings": 2 }
            ]
        });
        let built = build_native_effects(&spec, 15.0);
        assert_eq!(built.shader_effects.len(), 2);

        let scene_json = crate::scene_builder::build_default_scene_json(&crate::scene_builder::SceneOptions {
            screen_path: "/tmp/m.mp4",
            duration_sec: 15.0,
            has_audio: true,
            width: 1280,
            height: 720,
            fps: 30,
            assets_dir: None,
            wallpaper_override: None,
            padding: 0.0,
            border_radius: 0.0,
            shadow_intensity: 0.0,
            cursor_show: false,
            cursor_size: 3.6,
            cursor_smoothing: 0.3,
            cursor_click_bounce: 1.0,
            motion_blur: 0.0,
            cursor_motion_blur: 0.0,
            zooms: &built.zooms,
            annotations: &built.annotations,
            shader_effects: &built.shader_effects,
        });
        let parsed = Scene::from_json(&scene_json).expect("Scene::from_json must parse effects");
        assert_eq!(parsed.shader_effects.len(), 2);
        for fx in &parsed.shader_effects {
            shader_fx::analyze(&fx.code, &fx.params).expect("WGSL shader must validate cleanly via naga");
        }
    }

    #[test]
    fn effects_are_strictly_clamped_out_of_intro_and_outro_cartons() {
        let spec = json!({
            "duration_ms": 20000,
            "intro_end_ms": 4000,
            "outro_start_ms": 16000,
            "chapters": [
                { "step": 1, "start_ms": 0, "end_ms": 10000, "body_start_ms": 4000, "body_end_ms": 10000 },
                { "step": 2, "start_ms": 10000, "end_ms": 20000, "body_start_ms": 10000, "body_end_ms": 16000 }
            ],
            "effects": [
                { "kind": "callout", "step": 1, "offset_ms": 0, "duration_ms": 2500, "x": 0.5, "y": 0.4, "title": "Étape 1" },
                { "kind": "arrow", "step": 2, "offset_ms": 4500, "duration_ms": 5000, "from": [0.3, 0.3], "to": [0.6, 0.5], "label": "Statut : Envoyé" },
                { "kind": "callout", "start_ms": 17000, "end_ms": 19500, "x": 0.5, "y": 0.5, "title": "Sur outro interdit" }
            ]
        });

        let built = build_native_effects(&spec, 20.0);
        assert!(!built.annotations.is_empty());
        for ann in &built.annotations {
            let start = ann["startSec"].as_f64().unwrap();
            let end = ann["endSec"].as_f64().unwrap();
            assert!(start >= 4.0, "annotation must never start during intro carton (got {start})");
            assert!(end <= 16.0, "annotation must never bleed into outro carton (got {end})");
        }
        // The third effect was entirely inside the outro carton and must be dropped.
        assert!(!built.annotations.iter().any(|a| a["text"]["content"] == "Sur outro interdit"));
    }

    #[test]
    fn converts_all_effect_kinds_into_valid_openscreen_scene() {
        let spec = json!({
            "duration_ms": 12000,
            "intro_end_ms": 0,
            "outro_start_ms": 12000,
            "brand": { "accent": "#EA580C" },
            "chapters": [{ "step": 1, "body_start_ms": 0, "body_end_ms": 12000 }],
            "effects": [
                { "kind": "arrow", "step": 1, "offset_ms": 300, "duration_ms": 2000, "from": [0.3, 0.3], "to": [0.6, 0.5], "label": "Cliquer ici" },
                { "kind": "callout", "step": 1, "offset_ms": 1000, "duration_ms": 2200, "x": 0.5, "y": 0.4, "badge": "Étape 1", "title": "Nouveau devis" },
                { "kind": "motion_insert", "step": 1, "offset_ms": 2000, "duration_ms": 2500, "badge": "Vigilance", "headline": "Vérifier le montant HT" },
                { "kind": "keystroke", "step": 1, "offset_ms": 3000, "duration_ms": 1500, "keys": ["Ctrl", "S"], "position": "bottom-right" },
                { "kind": "blur", "step": 1, "offset_ms": 500, "duration_ms": 3000, "box": [0.1, 0.1, 0.2, 0.1], "style": "mosaic" },
                { "kind": "zoom", "step": 1, "offset_ms": 4000, "duration_ms": 2500, "x": 0.7, "y": 0.3, "scale": 1.5 }
            ]
        });
        let built = build_native_effects(&spec, 12.0);
        assert_eq!(built.annotations.len(), 6); // arrow + arrow label + callout + motion_insert + keystroke + blur
        assert_eq!(built.zooms.len(), 1);
    }
}
