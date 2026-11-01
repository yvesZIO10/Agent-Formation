---
name: ad-editing
description: Edit generated shots into an ad with agency pacing - trims, cut on action and on the beat, rhythm by genre, supers, end card - by writing a timeline that the server renders (render_timeline). Use once the shots are generated, to build the first cut shown to the person and then the final cut.
---

# Ad editing

You edit by writing a **timeline** and calling `render_timeline`: the server renders it and returns the film as a take (`take_id`), ready for `review_cut` and `deposit_deliverable`. The timeline is the edit itself: to fix a shot, change its line and render again with the same `name`; every version is kept, and the person can retouch it later. Do not rebuild the film with hand-written ffmpeg commands.

## 1. Before cutting: look at what you have

Each take arrived with its contact sheet (take-review skill): you already know its defects and its usable part. Note for every take the `in` and `out` seconds worth keeping. A take with a visible defect is replaced or cut around, never delivered hoping nobody notices.

## 2. Rhythm

- Target the genre pace from the shot-grammar skill (action 1.2–2 s, product 2–3 s, emotion 3–4 s). Vary it: speed up toward the turn, give the payoff and the packshot room to breathe.
- **Trim the heads and tails** of AI clips: start at `in` ≥ 0.2–0.4 s (warm-up morphing) and stop before the end drifts.
- **Cut on action**: end a shot during a movement and start the next one inside the continuation.
- **Cut on the beat** when there is music. Ask the music model for a fixed tempo (sound-design skill) and cut on its grid: at 120 BPM a beat lasts 0.5 s and a bar 2 s, so important cuts fall on multiples of 0.5 s from the first downbeat.
- **Straight cuts by default.** A `dissolve` only for passing time or a dream, `fadeblack` before the end card. No wipes or slides in a premium spot.
- **Speed**: `speed` 0.8 slows a shot a little; never below 0.5 from a 24/25 fps clip.

## 3. The timeline

```json
{
  "name": "nkoa-15s",
  "timeline": {
    "format": {"width": 1920, "height": 1080, "fps": 25, "fit": "cover"},
    "clips": [
      {"take": "<shot 1>", "in": 0.3, "out": 2.1},
      {"take": "<shot 2>", "in": 0.2, "out": 2.0},
      {"take": "<shot 3>", "in": 0.4, "out": 3.4, "speed": 0.8},
      {"take": "<packshot>", "in": 0.2, "out": 4.0, "transition": {"type": "fadeblack", "duration": 0.5}}
    ],
    "audio": [
      {"take": "<music>", "start": 0, "volume": 0.9, "fade_in": 0.3, "fade_out": 1.2},
      {"take": "<voice>", "start": 9.5, "volume": 1.0}
    ],
    "titles": [
      {"text": "NKOA — Eau de parfum", "start": 11.5, "end": 15, "font": "<brand font take>", "size": 72, "color": "#F4EDE2", "position": "lower-third", "fade": 0.4}
    ],
    "overlays": [
      {"take": "<logo take>", "start": 11.5, "end": 15, "position": "bottom-right", "width": 0.12}
    ],
    "loudness": -14
  }
}
```

- Times are seconds. A clip's `transition` joins it to the previous clip and overlaps them by its `duration`: count it when you aim for an exact length.
- `fit: cover` fills the frame (crop), `contain` keeps the whole picture with bars. 9:16 is `1080 × 1920`.
- `loudness`: −14 LUFS for social networks and YouTube, −16 for streaming, −23 for TV (EBU R128), −24 for US TV. The server mixes in two passes and limits under −1 dBTP; the render answers with the measure of the delivered file (`loudness.integrated`, `loudness.true_peak`): quote it in the delivery note.
- The mix: each audio track has a `role` (`voice`, `music`, `sfx`; a voice-over take is a voice by default). The music dips under the voices by itself (`ducking`, 0.7 by default, about −7 dB; raise it when the voice fights the music, lower it for a music-led film). Keep the music bed a little under the voice anyway (`volume` 0.6–0.8), bring it in with a short `fade_in` and end it with a `fade_out` on the last shot.
- A shot's own sound (`volume` on the clip, 0 by default): turn it up (0.4–1) for takes with useful sound (a pour, a door, ambience, dialogue). A ramped shot stays silent. Sound effects are `sfx` tracks placed on the action with `start`.
- `lut`: the take of a `.cube` file for a global look, when the brand kit has one.
- `grade`: the film's look (`none`, `warm`, `cool`, `film`, `bw`, `vivid`, `soft`) and its adjustments (`exposure`, `contrast`, `saturation`, `temperature`, from −1 to 1); a clip's own `grade` corrects one shot that does not match its neighbours (a colder or darker take). Keep it subtle: ±0.1 to ±0.3 is usually enough; match the shots first, then give the film its look.
- `motion` on a clip: a slow push-in or pan, `{"from": {"zoom": 1}, "to": {"zoom": 1.2, "x": 0.5}}` (zoom 1 to 3; `x` −1 left to 1 right, `y` −1 top to 1 bottom). It brings life to a still or a static generated shot and hides a weak edge; 1.1 to 1.3 over a shot is plenty, never on every shot.
- `speed_end` on a clip: a speed ramp from `speed` to `speed_end` (e.g. 1 → 0.4 to land on the product, 0.5 → 2 into a cut on the beat). Ramps change the shot's length: the server counts it for you.
- `effects` on a clip or on the whole film: `blur`, `sharpen`, `grain`, `vignette`, `glow`, `chromatic`, `stutter`, each with an `amount` from 0 to 1. Serve the brief, not the toolbox: a touch of grain (0.1–0.2) and vignette for a premium look, glow for cosmetics and light, chromatic or stutter only for an energetic social cut.
- `key` on a clip shot on a green or blue screen: `{"color": "#00B140", "background": "<take>"}` replaces the screen by an image or a video take; raise `similarity` if green remains, `spill` if edges stay green. A take with no screen (a person or a product filmed anywhere, a generated shot) is detoured first: `generate_video` with model `bria/video/background-removal/v3` and `media: {"video": ["<take>"]}` returns the same shot, same length, its subject on plain green; put that take in the clip with `key: {"color": "#00FF00", "background": "<take>"}`. Priced per second of video: detour only the shots that need a new background, and check the edges on the contact sheet.

## 4. Supers and end card

- Brand name, tagline and legal lines are `titles`, typed text, never left to a video model: one message at a time, 3 to 7 words, 1.5 s minimum on screen, inside the safe zone (ad-delivery).
- **Brand kit**: `font` is the take of the kit's font file; `color` its hex exactly; the logo is an `overlay`; tagline and legal lines copied character for character. Without a font file, leave `font` out (a neutral typeface is used) and say so in the delivery note.
- End card (2–3 s): the packshot or a plain background shot, the logo overlay, the tagline title. For an end card that needs a built image (brand colour, layout, price, legal lines), draw it with `render_card` (free) and use its take as a clip (`{"take": "<card>", "out": 3}`): its text is exact to the letter.
- **App screens, price tags, charts, anything to be read**: `render_card`, never an image or video model, which misspells text. An app screen is a real screen, not a grey card with one line (t15): a status bar (small box at the top, time at the left), a header in the brand colour with the app's name, the content (a map as an image take or a soft coloured box, a card with rounded corners holding 2–3 lines: driver, car, arrival time), one clear button at the bottom in the brand colour, generous margins (x from 0.06 to 0.94), two text sizes at most, the brand font. Background colour or a blurred take, rounded boxes, images (logo, product, screenshot the person gave) and wrapped text, placed in fractions of the frame. To animate one, a slow `motion` on its clip, or give it as the start image of a video shot and check the text is still right.

## 5. The person may retouch your edit

The person can open your edit in Avatawork's editor and change it (shots, lengths, titles, look, sound) while you wait, for instance during the first-cut validation. Before any new change to an edit, call `read_timeline`:
- if `author` is `person`, `person_changes` says what they changed: keep every one of these choices, start from the returned timeline, and render with `base_revision` set to its `revision` (without it the render is refused);
- never rebuild the edit from your own earlier timeline.

## 6. First cut, then final cut

1. Render the **first cut** (`render_timeline`, name e.g. `nkoa-15s`) with temporary sound, then watch it with `review_cut` and fix the defects it lists.
2. Ask the person with `ask_user`: "Le montage vous convient-il ?" with options such as "Oui, finaliser", "Plus rythmé", "Changer un plan", "Autre". This is the second validation. If you cannot ask, review it yourself against the beat sheet and the brief, fix what is off, and say so.
3. Apply the notes by editing the lines concerned and rendering again with the same name (regenerate a shot at the right length rather than stretching it), finish the sound (sound-design skill) and deliver (ad-delivery skill).

## 7. Self-check before delivering

- Duration exact to the frame (the result gives it), format and resolution right.
- No black frame, frozen frame, morphing head or tail, or garbled text.
- Hook in the first 2 s, brand reveal and end card present.
- The last `review_cut` pass is clean, or what remains is in the delivery note.
