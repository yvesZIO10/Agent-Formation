//! Deterministic cursor-telemetry auto-zoom planner.
//!
//! Faithful port of OpenScreen's `src/lib/ai-edition/timeline/zoom-suggestions.ts`,
//! `src/lib/zoomMath/constants.ts`, and `src/lib/ai-edition/timeline/zoom-scale.ts` so
//! headless Linux/server exports plan the exact same camera shots as the desktop editor.

use serde::Deserialize;

/// Zoom depths the planner may pick, shallowest first: 1.25x, 1.5x, 1.8x.
const SHOT_DEPTHS: &[(u8, f32)] = &[(1, 1.25), (2, 1.5), (3, 1.8)];

/// Mirror of `ZOOM_TRANSITION_BASE_MS` / `ZOOM_TRANSITION_PER_LN_MS` (`constants.ts`).
const ZOOM_TRANSITION_BASE_MS: f64 = 600.0;
const ZOOM_TRANSITION_PER_LN_MS: f64 = 550.0;

/// Desktop defaults (`zoom-suggestions.ts`).
pub const OPENING_WIDE_MS: f64 = 2500.0;
pub const CLOSING_WIDE_MS: f64 = 1000.0;
pub const SHOT_MERGE_GAP_MS: f64 = 3000.0;
pub const SHOT_LEAD_MS: f64 = 500.0;
pub const SHOT_TAIL_MS: f64 = 1500.0;
pub const MIN_SHOT_HOLD_MS: f64 = 1800.0;
pub const MIN_WIDE_BETWEEN_MS: f64 = 1500.0;
pub const SHOT_FIT_MARGIN: f64 = 0.12;
const UNRELEASED_PRESS_GRACE_MS: f64 = 150.0;

#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct CursorSidecar {
    #[serde(default)]
    pub samples: Vec<CursorSample>,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct CursorSample {
    pub time_ms: f64,
    pub cx: f64,
    pub cy: f64,
    #[serde(default)]
    pub visible: Option<bool>,
    #[serde(default)]
    pub interaction_type: Option<String>,
}

#[derive(Debug, Clone, PartialEq)]
pub struct PlannedZoom {
    pub id: String,
    pub start_sec: f64,
    pub end_sec: f64,
    pub scale: f32,
    pub focus_x: f32,
    pub focus_y: f32,
}

#[derive(Debug, Clone, Copy)]
struct RecordedClick {
    time_ms: f64,
    cx: f64,
    cy: f64,
}

#[derive(Debug, Clone, Copy)]
struct BoundingBox {
    min_x: f64,
    max_x: f64,
    min_y: f64,
    max_y: f64,
}

impl BoundingBox {
    fn point(cx: f64, cy: f64) -> Self {
        Self { min_x: cx, max_x: cx, min_y: cy, max_y: cy }
    }

    fn union(self, other: Self) -> Self {
        Self {
            min_x: self.min_x.min(other.min_x),
            max_x: self.max_x.max(other.max_x),
            min_y: self.min_y.min(other.min_y),
            max_y: self.max_y.max(other.max_y),
        }
    }

    fn center(self) -> (f64, f64) {
        ((self.min_x + self.max_x) * 0.5, (self.min_y + self.max_y) * 0.5)
    }
}

#[derive(Debug, Clone)]
struct Shot {
    start_ms: f64,
    end_ms: f64,
    scale: f32,
    bbox: BoundingBox,
    clicks: usize,
}

pub fn zoom_transition_ms(scale: f32) -> f64 {
    ZOOM_TRANSITION_BASE_MS + ZOOM_TRANSITION_PER_LN_MS * (scale.max(1.0) as f64).ln()
}

fn is_click_interaction(kind: Option<&str>) -> bool {
    matches!(kind, Some("click" | "double-click" | "right-click" | "middle-click"))
}

fn fit_scale(bbox: BoundingBox) -> Option<f32> {
    let size = (bbox.max_x - bbox.min_x).max(bbox.max_y - bbox.min_y) + 2.0 * SHOT_FIT_MARGIN;
    let mut best: Option<f32> = None;
    for &(_, scale) in SHOT_DEPTHS {
        if (scale as f64) * size <= 1.0 {
            best = Some(scale);
        }
    }
    best
}

fn detect_clicks(samples: &[CursorSample], total_ms: f64) -> Vec<RecordedClick> {
    let mut normalized: Vec<CursorSample> = samples
        .iter()
        .filter(|s| s.time_ms.is_finite() && s.cx.is_finite() && s.cy.is_finite())
        .map(|s| CursorSample {
            time_ms: s.time_ms.clamp(0.0, total_ms),
            cx: s.cx.clamp(0.0, 1.0),
            cy: s.cy.clamp(0.0, 1.0),
            visible: s.visible,
            interaction_type: s.interaction_type.clone(),
        })
        .collect();
    normalized.sort_by(|a, b| a.time_ms.total_cmp(&b.time_ms));

    let mut clicks = Vec::new();
    let mut pending: Option<CursorSample> = None;
    let mut hidden_at_ms: Option<f64> = None;

    let finish_press = |released: bool,
                        pending: &mut Option<CursorSample>,
                        hidden_at_ms: &mut Option<f64>,
                        clicks: &mut Vec<RecordedClick>| {
        if let Some(p) = pending.take() {
            let hidden_during = hidden_at_ms
                .is_some_and(|h| released || (h - p.time_ms) <= UNRELEASED_PRESS_GRACE_MS);
            if !hidden_during {
                clicks.push(RecordedClick { time_ms: p.time_ms, cx: p.cx, cy: p.cy });
            }
        }
        *hidden_at_ms = None;
    };

    for s in normalized {
        let kind = s.interaction_type.as_deref();
        if is_click_interaction(kind) {
            finish_press(false, &mut pending, &mut hidden_at_ms, &mut clicks);
            pending = if s.visible == Some(false) { None } else { Some(s) };
        } else if kind == Some("mouseup") {
            finish_press(true, &mut pending, &mut hidden_at_ms, &mut clicks);
        } else if pending.is_some() && s.visible == Some(false) && hidden_at_ms.is_none() {
            hidden_at_ms = Some(s.time_ms);
        }
    }
    finish_press(false, &mut pending, &mut hidden_at_ms, &mut clicks);
    clicks
}

/// Plans smooth OpenScreen auto-zoom regions for a single screen recording.
///
/// For recordings >= 10 s, uses the exact desktop OpenScreen timing constants
/// (`OPENING_WIDE_MS = 2500`, `CLOSING_WIDE_MS = 1000`, `MIN_SHOT_HOLD_MS = 1800`).
/// For shorter automated clips (< 10 s), proportionally scales the wide margins and
/// minimum hold so crisp 3-step cloud tutorials still receive smooth click zoom-ins
/// while preserving a clean wide opening and wide closing shot.
pub fn plan_auto_zooms(samples: &[CursorSample], duration_sec: f64) -> Vec<PlannedZoom> {
    let total_ms = (duration_sec * 1000.0).max(0.0);
    if total_ms <= 0.0 || samples.is_empty() {
        return Vec::new();
    }

    let clicks = detect_clicks(samples, total_ms);
    if clicks.is_empty() {
        return Vec::new();
    }

    let (wide_until_ms, wide_from_ms, min_hold_ms) = if total_ms >= 10_000.0 {
        (OPENING_WIDE_MS, total_ms - CLOSING_WIDE_MS, MIN_SHOT_HOLD_MS)
    } else {
        let opening = (total_ms * 0.14).clamp(400.0, OPENING_WIDE_MS);
        let closing = (total_ms * 0.12).clamp(400.0, CLOSING_WIDE_MS);
        let hold = (total_ms * 0.22).clamp(800.0, MIN_SHOT_HOLD_MS);
        (opening, (total_ms - closing).max(opening), hold)
    };

    // Group temporally & spatially close clicks into single shots.
    struct ClickGroup {
        times: Vec<f64>,
        bbox: BoundingBox,
    }
    let mut groups: Vec<ClickGroup> = Vec::new();
    for click in clicks {
        if let Some(group) = groups.last_mut() {
            let last_t = *group.times.last().unwrap_or(&click.time_ms);
            if click.time_ms - last_t <= SHOT_MERGE_GAP_MS {
                let merged_box = group.bbox.union(BoundingBox::point(click.cx, click.cy));
                if fit_scale(merged_box).is_some() {
                    group.times.push(click.time_ms);
                    group.bbox = merged_box;
                    continue;
                }
            }
        }
        groups.push(ClickGroup {
            times: vec![click.time_ms],
            bbox: BoundingBox::point(click.cx, click.cy),
        });
    }

    let mut shots: Vec<Shot> = Vec::new();
    for group in groups {
        let scale = fit_scale(group.bbox).unwrap_or(SHOT_DEPTHS[0].1);
        let ramp = zoom_transition_ms(scale);
        let earliest = (wide_until_ms + ramp).ceil().max(0.0);
        let latest = (wide_from_ms - ramp).floor().min(total_ms);
        let first = group.times[0];
        let last = *group.times.last().unwrap();

        let start_ms = ((first - SHOT_LEAD_MS).round())
            .min(latest - min_hold_ms)
            .max(earliest);
        let end_ms = ((last + SHOT_TAIL_MS).round())
            .max(start_ms + min_hold_ms)
            .min(latest);

        if end_ms - start_ms < min_hold_ms {
            continue;
        }
        if !group.times.iter().any(|&t| t >= start_ms && t <= end_ms) {
            continue;
        }
        shots.push(Shot {
            start_ms,
            end_ms,
            scale,
            bbox: group.bbox,
            clicks: group.times.len(),
        });
    }

    // Resolve yo-yo clashes between consecutive shots.
    loop {
        shots.sort_by(|a, b| a.start_ms.total_cmp(&b.start_ms));
        let mut clash: Option<(usize, usize)> = None;
        let mut reach_idx: Option<usize> = None;

        for idx in 0..shots.len() {
            let out_of = |i: usize| shots[i].end_ms + zoom_transition_ms(shots[i].scale);
            if let Some(prev) = reach_idx {
                let wide = shots[idx].start_ms - out_of(prev) - zoom_transition_ms(shots[idx].scale);
                if wide < MIN_WIDE_BETWEEN_MS {
                    clash = Some((prev, idx));
                    break;
                }
            }
            if reach_idx.is_none_or(|prev| out_of(idx) > out_of(prev)) {
                reach_idx = Some(idx);
            }
        }

        let Some((ai, bi)) = clash else {
            break;
        };
        let merged_box = shots[ai].bbox.union(shots[bi].bbox);
        if let Some(scale) = fit_scale(merged_box) {
            let merged = Shot {
                start_ms: shots[ai].start_ms,
                end_ms: shots[ai].end_ms.max(shots[bi].end_ms),
                scale,
                bbox: merged_box,
                clicks: shots[ai].clicks + shots[bi].clicks,
            };
            shots[ai] = merged;
            shots.remove(bi);
        } else if shots[ai].clicks >= shots[bi].clicks {
            shots.remove(bi);
        } else {
            shots.remove(ai);
        }
    }

    shots.sort_by(|a, b| a.start_ms.total_cmp(&b.start_ms));
    shots
        .into_iter()
        .enumerate()
        .map(|(idx, shot)| {
            let (cx, cy) = shot.bbox.center();
            PlannedZoom {
                id: format!("auto-zoom-{}", idx + 1),
                start_sec: shot.start_ms / 1000.0,
                end_sec: shot.end_ms / 1000.0,
                scale: shot.scale,
                focus_x: cx as f32,
                focus_y: cy as f32,
            }
        })
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn click(time_ms: f64, cx: f64, cy: f64) -> CursorSample {
        CursorSample {
            time_ms,
            cx,
            cy,
            visible: Some(true),
            interaction_type: Some("click".into()),
        }
    }

    #[test]
    fn groups_close_clicks_into_a_single_1_8x_zoom_on_standard_recording() {
        let samples = vec![
            click(4000.0, 0.50, 0.45),
            click(5200.0, 0.54, 0.48),
        ];
        let zooms = plan_auto_zooms(&samples, 15.0);
        assert_eq!(zooms.len(), 1);
        assert!((zooms[0].scale - 1.8).abs() < 1e-4);
        assert!(zooms[0].start_sec >= 3.4);
        assert!(zooms[0].end_sec <= 13.1);
        assert!((zooms[0].focus_x - 0.52).abs() < 1e-3);
        assert!((zooms[0].focus_y - 0.465).abs() < 1e-3);
    }

    #[test]
    fn short_cloud_tutorial_still_gets_smooth_click_zoom() {
        let samples = vec![
            click(2200.0, 0.62, 0.72),
            click(3600.0, 0.66, 0.72),
        ];
        let zooms = plan_auto_zooms(&samples, 7.5);
        assert_eq!(zooms.len(), 1, "7.5s cloud clip should zoom on clicks: {zooms:?}");
        assert!(zooms[0].scale >= 1.5);
        assert!(zooms[0].start_sec > 1.0);
        assert!(zooms[0].end_sec < 6.5);
    }

    #[test]
    fn ignores_click_when_cursor_is_hidden() {
        let samples = vec![CursorSample {
            time_ms: 4000.0,
            cx: 0.5,
            cy: 0.5,
            visible: Some(false),
            interaction_type: Some("click".into()),
        }];
        assert!(plan_auto_zooms(&samples, 12.0).is_empty());
    }
}
