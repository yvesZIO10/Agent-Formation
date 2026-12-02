<?php
/** The look shared by every page of the guide (docs/DESIGN.md: the system font, the green as only accent by default). */
?>
<style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body { font-family: var(--font-sans, "Inter Variable", Inter, "Segoe UI Variable Text", "Segoe UI", system-ui, sans-serif); font-optical-sizing: auto; font-feature-settings: "cv02", "cv03", "cv04", "cv11"; color: var(--ink-1, #111113); -webkit-print-color-adjust: exact; print-color-adjust: exact; }

    /* A staged step: always 1600×1000, scaled by `zoom` where it is smaller. */
    .scene { position: relative; width: 1600px; height: 1000px; overflow: hidden; display: flex; align-items: center; justify-content: center; }
    .frame { position: relative; border-radius: var(--radius); box-shadow: var(--shadow); overflow: hidden; background: #0e0e0e; line-height: 0; }
    .frame img { display: block; width: 100%; height: auto; }
    .frame .blank { width: 100%; height: 100%; min-height: 200px; background: #0e0e0e; }
    .frame.clip { position: absolute; }
    .frame.clip .blank { min-height: 0; }

    .single { position: relative; width: 1280px; }
    .single .frame { width: 100%; }
    .pin, .ring, .here { position: absolute; pointer-events: none; }
    .pin { transform: translate(-6px, -4px); filter: drop-shadow(0 4px 8px rgba(0,0,0,.35)); }

    .scene-zoom { justify-content: space-between; padding: 0 90px; }
    .overview { position: relative; width: 860px; }
    .overview .frame { width: 100%; }
    .ring { width: 54px; height: 54px; margin: -27px 0 0 -27px; border-radius: 50%; border: 4px solid var(--accent); box-shadow: 0 0 0 6px rgba(255,255,255,.75); }
    .loupe { position: relative; width: 520px; height: 520px; border-radius: 50%; overflow: hidden; background: #0e0e0e; border: 6px solid #fff; box-shadow: var(--shadow), 0 0 0 10px var(--accent); }
    /* The point at the centre of the lens, unless it is near an edge of the screen: the lens then stops at that edge
       (never anything outside the capture) and the cursor moves off the centre, with the image. */
    .loupe .lens { position: absolute; left: 0; top: 0; width: 2150px;
        transform: translate(clamp(calc(508px - 100%), calc(254px - var(--x) * 100%), 0px), clamp(calc(508px - 100%), calc(254px - var(--y) * 100%), 0px)); }
    .loupe .lens img { display: block; width: 100%; max-width: none; height: auto; }
    .loupe .here { transform: translate(-6px, -4px); filter: drop-shadow(0 4px 8px rgba(0,0,0,.35)); }

    .pair { display: flex; align-items: center; gap: 36px; }
    .pair figure, .row figure { margin: 0; }
    .pair figure { width: 660px; }
    .pair .frame, .row .frame { width: 100%; }
    .pair figcaption, .row figcaption { margin: 0 0 16px; font: 600 26px/1 Inter, "Segoe UI", sans-serif; color: #fff; text-shadow: 0 2px 8px rgba(0,0,0,.35); }
    .arrow { font: 600 64px/1 Inter, "Segoe UI", sans-serif; color: #fff; opacity: .9; }
    .row { display: flex; gap: 40px; padding: 0 80px; width: 100%; justify-content: center; }
    .row.n2 figure { width: 680px; }
    .row.n3 figure { width: 450px; }
    .badge { display: inline-grid; place-items: center; width: 44px; height: 44px; border-radius: 50%; background: #fff; color: var(--accent); font-weight: 700; text-shadow: none; }
</style>
