# OpenScreen Native Compositor (`openscreen-render`)

Vendored from `yvesZIO10/Agent-Formation-Capture` (fork of `getopenscreen/openscreen` v2.1.2, MIT License — see `LICENSE`).

Provides the headless Linux CLI binary `openscreen-render` compiled directly against `openscreen-compositor` (`wgpu` / Vulkan / Mesa `lavapipe` CPU fallback + BtbN LGPL-shared FFmpeg 8.1.2) so Cloud Capture and Chrome extension captures rendered inside `media-worker` use the exact same OpenScreen compositor, cursor sprites, wallpaper, framing, and auto-zoom planner as the Windows desktop app.
