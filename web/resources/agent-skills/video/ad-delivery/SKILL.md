---
name: ad-delivery
description: Deliver a finished video ad like an agency - technical specs per platform, safe zones for 9:16, captions, cut-down versions, legal and AI-content mentions, file naming and the delivery note. Use at the end of a video job, before depositing the film.
---

# Ad delivery

## 1. Technical specs

| Placement | Size | Frame rate | Notes |
|---|---|---|---|
| TikTok, Reels, Shorts, Stories | 1080×1920 (9:16) | 25 or 30 | keep text inside the safe zone |
| YouTube, web, TV screens | 1920×1080 (16:9) | 25 | 3840×2160 only if the shots were generated or upscaled in 4K |
| Feed | 1080×1080 (1:1) or 1080×1350 (4:5) | 25 or 30 | re-frame, do not letterbox |

4K is an upscale of the finished film, once, at the very end, never shot by shot: after the final cut is approved and watched, `generate_video` with model `fal-ai/topaz/upscale/video`, `prompt` "upscale", `media: {"video": ["<final film take>"]}` and `params: {"topaz_model": "Proteus", "upscale_factor": 2, "H264_output": true}` (factor = 3840 ÷ the film's longest side). Keep Proteus: Topaz's generative models (Starlight) redraw details and would alter titles, logos and legal lines. Do it for the agence tier or when the brief asks for 4K; price it first with `estimate_production`; deliver the 1080p film and the 4K one.

Master: H.264 High, `-crf 16 -preset slow -pix_fmt yuv420p -colorspace bt709 -color_primaries bt709 -color_trc bt709 -movflags +faststart`, AAC 192 kb/s 48 kHz. Duration exact to the frame (a 30 s spot is 30.00 s, not 30.4 s).

```bash
ffmpeg -v error -i film.mp4 -c:v libx264 -crf 16 -preset slow -pix_fmt yuv420p \
  -colorspace bt709 -color_primaries bt709 -color_trc bt709 -c:a aac -b:a 192k -ar 48000 \
  -movflags +faststart -t 30 /mnt/session/outputs/Marque_Titre_30s_9x16.mp4
```

## 2. Safe zones (9:16)

On TikTok and Reels the interface covers the top ~10 %, the bottom ~20 % and a strip on the right. Keep supers, logo and product label within the central area (about x 60–900, y 200–1500 on 1080×1920). Faces and the product should not sit under the caption area.

## 3. Captions and supers

- Social films are watched muted first: burn in short captions for any voice-over, synced to the words, 2 lines at most, high contrast.
- Brand kit respected: logo file, typeface, hex colors, tagline and legal lines exactly as in the kit.
- Correct French typography: accents, non-breaking space before « : ; ! ? », French quotes « ».

## 4. Versions

When the brief asks for it (or the budget allows and it is cheap): derive, from the same edit, a 15 s from a 30 s and a 6 s bumper (hook + product + end card), and a 16:9 or 1:1 re-frame. Never re-generate what can be re-cut.

How, with `render_timeline` (free): each version is its own edit with its own `name` (`nkoa-30s`, `nkoa-15s`, `nkoa-6s`, `nkoa-30s-9x16`), written from the locked timeline:
- a shorter cut keeps the hook, the product's best shot and the end card, drops the middle shots and trims the rest (`in`, `out`), with the music's `fade_out` moved to the new end and the voice-over shortened or replaced;
- a re-frame changes `format` (1080×1920, 1080×1080, 1920×1080) and sets `focus: "auto"` on each clip: the server finds where the subject sits and slides the crop to it. Set `{x, y}` yourself (−1 left/top, 1 right/bottom) when the subject is not the most detailed thing in the frame (a face on a busy background), and check titles and subtitles stay inside the safe zone.
- when the film turns from vertical to horizontal (or back), cropping loses most of each shot: set `fit: "blur"` on a clip to keep it whole over a blurred copy of itself, always for app screens, cards and anything with text, and `fit: "contain"` for plain bars. The editor's « Autre format » does this by default when the orientation changes.

## 4b. Finish

The picture must look like one film:
- `match` on the timeline pulls every shot's colour toward one reference: `{"reference": "<validated style frame or hero shot take>", "amount": 0.7}`, or `{"amount": 0.7}` for the film's average. Use it whenever takes come from different models or sessions, then set the look and, if needed, one shot's own `grade`.
- A light `grain` (0.1–0.2) and `vignette` (0.2–0.4) in the film's `effects` hide the synthetic smoothness of generated shots; skip them for a clean tech or app film.
- Look at the contact sheet of the finished cut: shots must be indistinguishable in colour.

## 5. Mentions

- Legal lines given in the brief, exactly as written, on the end card (drawn with `render_card`), readable for at least 2 s.
- Say in the delivery note that images, video and sound were AI-generated; add an on-screen "Contenu généré par IA" mention when the brief, the platform or the client's rules require it.
- Never show a real person's likeness, a real third-party brand or a copyrighted character unless the person provided it with the right to use it.

## 6. Deposit and delivery note

- Name files `Marque_Titre_Durée_Format.mp4` (e.g. `NKOA_Eau-de-parfum_15s_16x9.mp4`).
- Deposit the film and the scenario document (beat sheet, shot list, bible, prompts used) with `deposit_deliverable`.
- The delivery note to the person, in French: what was made, the route chosen, duration and formats, measured loudness, what was simplified or assumed, the credits spent, and what a next iteration would improve.
