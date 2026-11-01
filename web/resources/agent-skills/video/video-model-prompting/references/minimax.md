# MiniMax H3 (and video-01 family)

Source: MiniMax API documentation (https://platform.minimax.io/docs/api-reference/video-generation-t2v), written for Hailuo 02/2.3; H3 specifics not verified.

- Camera commands in square brackets inside the prompt, up to 3 together: `[Truck left]`, `[Pan right]`, `[Push in]`, `[Pull out]`, `[Pedestal up]`, `[Tilt down]`, `[Zoom in]`, `[Shake]`, `[Tracking shot]`, `[Static shot]`, e.g. `[Push in,Pedestal up]`.
- Turn the prompt optimiser off when you need precise control (if the model lists such a parameter).
- H3 Max at low resolution is a cheap draft engine: use it to test a shot's action and framing before the final render on a stronger model.
- The video-01-director variant follows the bracketed camera commands most closely.
