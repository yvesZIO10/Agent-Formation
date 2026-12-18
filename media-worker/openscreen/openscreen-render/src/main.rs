//! Headless CLI renderer backed directly by `openscreen-compositor`.
//!
//! Takes a raw screen recording MP4 (plus an optional `.cursor.json` sidecar) and renders
//! an OpenScreen-styled MP4 using the exact same Rust/GPU/CPU compositor pipeline shipped
//! in the OpenScreen desktop app (auto-zooms, spring cursor + click bounce, rounded corners,
//! drop shadow, and wallpaper background).

mod auto_zoom;
mod effects;
mod scene_builder;

use std::env;
use std::fs;
use std::path::{Path, PathBuf};
use std::process::ExitCode;

use anyhow::{bail, Context, Result};
use openscreen_compositor::compositor::{live_params_from_scene, Compositor};
use openscreen_compositor::config;
use openscreen_compositor::d3d::{Backend, Gpu};
use openscreen_compositor::pipeline::{self, ClipSource, ExportCodec, ExportParams};
use openscreen_compositor::scene::Scene;
use serde_json::json;

use crate::auto_zoom::{plan_auto_zooms, CursorSidecar};
use crate::effects::build_native_effects;
use crate::scene_builder::{build_default_scene_json, SceneOptions};

struct CliArgs {
    input: PathBuf,
    output: PathBuf,
    cursor: Option<PathBuf>,
    effects: Option<PathBuf>,
    scene: Option<PathBuf>,
    assets_dir: Option<PathBuf>,
    wallpaper: Option<String>,
    width: u32,
    height: u32,
    fps: u32,
    bitrate: Option<i64>,
    padding: f32,
    roundness: f32,
    shadow: f32,
    cursor_size: f32,
    cursor_smoothing: f32,
    cursor_click_bounce: f32,
    no_auto_zoom: bool,
    no_cursor: bool,
    has_audio: bool,
    json_output: bool,
}

fn usage() -> &'static str {
    "Usage: openscreen-render --input <raw.mp4> --output <out.mp4> [options]\n\
     Options:\n\
       --cursor <path.cursor.json>   Cursor telemetry sidecar (default: <input>.cursor.json)\n\
       --effects <effects.json>      DemoBox visual effects JSON rendered natively in OpenScreen\n\
       --scene <scene.json>          Use a prebuilt OpenScreen Scene JSON directly\n\
       --assets-dir <dir>            Directory containing wallpaper11.jpg and cursors/default/*.png\n\
       --wallpaper <path|#hex>       Override background image path or hex color\n\
       --width <px>                  Output width (default: 1280)\n\
       --height <px>                 Output height (default: 720)\n\
       --fps <n>                     Output framerate (default: 30)\n\
       --bitrate <bps>               Target video bitrate in bits/sec\n\
       --padding <0..100>            Frame padding (default: 50)\n\
       --roundness <0..64>           Corner roundness at 1080p ref (default: 40)\n\
       --shadow <0..1>               Drop shadow intensity (default: 0.6)\n\
       --cursor-size <1.5..6>        Cursor scale (default: 3.6)\n\
       --no-auto-zoom                Disable automatic click zoom planning\n\
       --no-cursor                   Hide rendered cursor\n\
       --has-audio                   Preserve input audio track\n\
       --json                        Print machine-readable JSON summary to stdout\n"
}

fn parse_args() -> Result<CliArgs> {
    let mut args = env::args().skip(1);
    let mut input: Option<PathBuf> = None;
    let mut output: Option<PathBuf> = None;
    let mut cursor: Option<PathBuf> = None;
    let mut effects: Option<PathBuf> = None;
    let mut scene: Option<PathBuf> = None;
    let mut assets_dir: Option<PathBuf> = None;
    let mut wallpaper: Option<String> = None;
    let mut width: u32 = 1280;
    let mut height: u32 = 720;
    let mut fps: u32 = 30;
    let mut bitrate: Option<i64> = None;
    let mut padding: f32 = 50.0;
    let mut roundness: f32 = 40.0;
    let mut shadow: f32 = 0.6;
    let mut cursor_size: f32 = 3.6;
    let mut cursor_smoothing: f32 = 0.3;
    let mut cursor_click_bounce: f32 = 1.0;
    let mut no_auto_zoom = false;
    let mut no_cursor = false;
    let mut has_audio = false;
    let mut json_output = false;

    let next_val = |flag: &str, iter: &mut std::iter::Skip<env::Args>| -> Result<String> {
        iter.next().with_context(|| format!("missing value for {flag}"))
    };

    while let Some(arg) = args.next() {
        match arg.as_str() {
            "-h" | "--help" => {
                print!("{}", usage());
                std::process::exit(0);
            }
            "--input" | "-i" => input = Some(PathBuf::from(next_val(&arg, &mut args)?)),
            "--output" | "-o" => output = Some(PathBuf::from(next_val(&arg, &mut args)?)),
            "--cursor" => cursor = Some(PathBuf::from(next_val(&arg, &mut args)?)),
            "--effects" => effects = Some(PathBuf::from(next_val(&arg, &mut args)?)),
            "--scene" => scene = Some(PathBuf::from(next_val(&arg, &mut args)?)),
            "--assets-dir" => assets_dir = Some(PathBuf::from(next_val(&arg, &mut args)?)),
            "--wallpaper" => wallpaper = Some(next_val(&arg, &mut args)?),
            "--width" => width = next_val(&arg, &mut args)?.parse().context("invalid --width")?,
            "--height" => height = next_val(&arg, &mut args)?.parse().context("invalid --height")?,
            "--fps" => fps = next_val(&arg, &mut args)?.parse().context("invalid --fps")?,
            "--bitrate" => bitrate = Some(next_val(&arg, &mut args)?.parse().context("invalid --bitrate")?),
            "--padding" => padding = next_val(&arg, &mut args)?.parse().context("invalid --padding")?,
            "--roundness" => roundness = next_val(&arg, &mut args)?.parse().context("invalid --roundness")?,
            "--shadow" => shadow = next_val(&arg, &mut args)?.parse().context("invalid --shadow")?,
            "--cursor-size" => cursor_size = next_val(&arg, &mut args)?.parse().context("invalid --cursor-size")?,
            "--cursor-smoothing" => {
                cursor_smoothing = next_val(&arg, &mut args)?.parse().context("invalid --cursor-smoothing")?
            }
            "--cursor-click-bounce" => {
                cursor_click_bounce = next_val(&arg, &mut args)?.parse().context("invalid --cursor-click-bounce")?
            }
            "--no-auto-zoom" => no_auto_zoom = true,
            "--no-cursor" => no_cursor = true,
            "--has-audio" => has_audio = true,
            "--json" => json_output = true,
            other => bail!("unknown argument: {other}\n{}", usage()),
        }
    }

    let input = input.context("--input is required")?;
    let output = output.context("--output is required")?;
    if width < 64 || height < 64 || width % 2 != 0 || height % 2 != 0 {
        bail!("--width and --height must be even integers >= 64 (got {width}x{height})");
    }
    if fps == 0 || fps > 120 {
        bail!("--fps must be between 1 and 120 (got {fps})");
    }

    Ok(CliArgs {
        input,
        output,
        cursor,
        effects,
        scene,
        assets_dir,
        wallpaper,
        width,
        height,
        fps,
        bitrate,
        padding,
        roundness,
        shadow,
        cursor_size,
        cursor_smoothing,
        cursor_click_bounce,
        no_auto_zoom,
        no_cursor,
        has_audio,
        json_output,
    })
}

fn backend_label(backend: Backend) -> &'static str {
    match backend {
        Backend::Hardware => "hardware",
        Backend::Cpu => "cpu",
    }
}

/// Ensures `<input>.cursor.json` exists next to `<input>` when `--cursor` points elsewhere,
/// returning a guard path to remove on exit if we staged a temporary copy.
fn stage_cursor_sidecar(input: &Path, explicit_cursor: Option<&Path>) -> Result<(Option<PathBuf>, Option<PathBuf>)> {
    let conventional = PathBuf::from(format!("{}.cursor.json", input.display()));
    let Some(src) = explicit_cursor else {
        return Ok((conventional.exists().then_some(conventional), None));
    };
    if !src.exists() {
        bail!("cursor sidecar not found: {}", src.display());
    }
    if src == conventional {
        return Ok((Some(conventional), None));
    }
    fs::copy(src, &conventional).with_context(|| {
        format!("staging cursor sidecar {} -> {}", src.display(), conventional.display())
    })?;
    Ok((Some(conventional.clone()), Some(conventional)))
}

fn export_cfg_for_scene(scene: &Scene) -> config::Cfg {
    let mut cfg = config::Cfg::c8();
    cfg.zoom = false;
    cfg.layout_anim = false;
    cfg.mblur_n = 1;
    cfg.bg_blur = scene.effects.blur;
    cfg.cursor = scene.cursor.show;
    cfg
}

fn run(cli: CliArgs) -> Result<()> {
    if !cli.input.exists() {
        bail!("input video not found: {}", cli.input.display());
    }
    if let Some(parent) = cli.output.parent() {
        if !parent.as_os_str().is_empty() {
            fs::create_dir_all(parent)
                .with_context(|| format!("creating output dir {}", parent.display()))?;
        }
    }

    let (cursor_path, staged_cleanup) = stage_cursor_sidecar(&cli.input, cli.cursor.as_deref())?;
    let result = run_inner(&cli, cursor_path.as_deref());
    if let Some(staged) = staged_cleanup {
        let _ = fs::remove_file(staged);
    }
    result
}

fn run_inner(cli: &CliArgs, cursor_path: Option<&Path>) -> Result<()> {
    let gpu = Gpu::create_auto(false).context("failed to initialize OpenScreen GPU/CPU backend")?;
    let input_str = cli.input.to_string_lossy().into_owned();
    let output_str = cli.output.to_string_lossy().into_owned();

    // Probe input duration through OpenScreen's own FFmpeg decoder (zero external ffprobe dependency).
    let probe_dec = pipeline::Decoder::open(&input_str, &gpu)
        .with_context(|| format!("failed to probe input video {}", cli.input.display()))?;
    let duration_sec = unsafe { probe_dec.available_duration_sec() }
        .filter(|&d| d.is_finite() && d > 0.0)
        .context("could not determine input video duration")?;
    drop(probe_dec);

    let (scene_json, auto_zooms_count, annotations_count, shader_effects_count) = if let Some(scene_path) = &cli.scene {
        let raw = fs::read_to_string(scene_path)
            .with_context(|| format!("reading scene JSON {}", scene_path.display()))?;
        let parsed = Scene::from_json(&raw).context("invalid --scene JSON")?;
        let n = parsed.zoom_regions.len();
        let a = parsed.annotations.len();
        let s = parsed.shader_effects.len();
        (raw, n, a, s)
    } else {
        let mut zooms = if cli.no_auto_zoom {
            Vec::new()
        } else if let Some(cpath) = cursor_path {
            let txt = fs::read_to_string(cpath)
                .with_context(|| format!("reading cursor sidecar {}", cpath.display()))?;
            let sidecar: CursorSidecar = serde_json::from_str(&txt)
                .with_context(|| format!("parsing cursor sidecar {}", cpath.display()))?;
            plan_auto_zooms(&sidecar.samples, duration_sec)
        } else {
            Vec::new()
        };

        let built_fx = if let Some(fx_path) = &cli.effects {
            let txt = fs::read_to_string(fx_path)
                .with_context(|| format!("reading effects JSON {}", fx_path.display()))?;
            let val: serde_json::Value = serde_json::from_str(&txt)
                .with_context(|| format!("parsing effects JSON {}", fx_path.display()))?;
            build_native_effects(&val, duration_sec)
        } else {
            effects::BuiltEffects::default()
        };

        for z in built_fx.zooms {
            let overlaps = zooms
                .iter()
                .any(|existing| z.start_sec < existing.end_sec && z.end_sec > existing.start_sec);
            if !overlaps {
                zooms.push(z);
            }
        }
        zooms.sort_by(|a, b| a.start_sec.total_cmp(&b.start_sec));

        let is_cpu = gpu.backend == Backend::Cpu;
        let json_str = build_default_scene_json(&SceneOptions {
            screen_path: &input_str,
            duration_sec,
            has_audio: cli.has_audio,
            width: cli.width,
            height: cli.height,
            fps: cli.fps,
            assets_dir: cli.assets_dir.as_deref(),
            wallpaper_override: cli.wallpaper.as_deref(),
            padding: cli.padding,
            border_radius: cli.roundness,
            shadow_intensity: cli.shadow,
            cursor_show: !cli.no_cursor && cursor_path.is_some(),
            cursor_size: cli.cursor_size,
            cursor_smoothing: cli.cursor_smoothing,
            cursor_click_bounce: cli.cursor_click_bounce,
            motion_blur: if is_cpu { 0.0 } else { 0.2 },
            cursor_motion_blur: if is_cpu { 0.0 } else { 0.35 },
            zooms: &zooms,
            annotations: &built_fx.annotations,
            shader_effects: &built_fx.shader_effects,
        });
        (json_str, zooms.len(), built_fx.annotations.len(), built_fx.shader_effects.len())
    };

    let scene = Scene::from_json(&scene_json).context("Scene::from_json failed")?;
    let cfg = export_cfg_for_scene(&scene);
    let out_w = if scene.output.width > 0 { scene.output.width } else { cli.width };
    let out_h = if scene.output.height > 0 { scene.output.height } else { cli.height };

    let clips: Vec<ClipSource> = scene
        .clips
        .iter()
        .map(|c| ClipSource {
            screen: c.screen_path.clone(),
            webcam: c.webcam_path.clone(),
            source_start_sec: c.source_start_sec,
            source_end_sec: c.source_end_sec,
            webcam_offset_sec: c.webcam_offset_sec,
            has_audio: c.has_audio,
        })
        .collect();

    let comp = Compositor::new_sized(&gpu, out_w, out_h)
        .context("failed to construct OpenScreen Compositor")?;
    comp.set_live_params(live_params_from_scene(&scene));
    comp.set_scene(Some(scene));

    let params = ExportParams {
        width: out_w,
        height: out_h,
        fps: Some(cli.fps),
        codec: ExportCodec::H264,
        bit_rate: cli.bitrate,
    };

    let mut last_logged_frame = 0u64;
    let mut progress = |frames: u64| {
        if frames >= last_logged_frame + 60 {
            last_logged_frame = frames;
            eprintln!("[openscreen-render] encoded {frames} frames");
        }
    };

    let stats = pipeline::run_composited_multi(&clips, &output_str, &gpu, &comp, &cfg, &params, &mut progress)
        .context("OpenScreen export failed")?;

    if cli.json_output {
        println!(
            "{}",
            json!({
                "ok": true,
                "backend": backend_label(gpu.backend),
                "width": out_w,
                "height": out_h,
                "fps": cli.fps,
                "frames": stats.frames,
                "wall_s": (stats.wall_s * 1000.0).round() / 1000.0,
                "render_fps": (stats.fps * 100.0).round() / 100.0,
                "video_duration_s": (stats.video_duration_s * 1000.0).round() / 1000.0,
                "auto_zooms": auto_zooms_count,
                "annotations": annotations_count,
                "shader_effects": shader_effects_count,
                "output": output_str,
            })
        );
    } else {
        eprintln!(
            "[openscreen-render] done: {} frames in {:.2}s ({:.1} fps, backend={}, auto_zooms={})",
            stats.frames,
            stats.wall_s,
            stats.fps,
            backend_label(gpu.backend),
            auto_zooms_count,
        );
    }

    Ok(())
}

fn main() -> ExitCode {
    match parse_args().and_then(run) {
        Ok(()) => ExitCode::SUCCESS,
        Err(err) => {
            eprintln!("[openscreen-render] error: {err:#}");
            ExitCode::FAILURE
        }
    }
}
