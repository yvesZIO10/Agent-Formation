---
name: shot-grammar
description: Turn a beat sheet into a professional shot list - shot sizes, angles, camera moves, continuity, coverage and a production bible so characters, products and places stay identical from shot to shot. Use after the idea is chosen and before generating any image or video.
---

# Shot grammar

## 1. The production bible (before the first shot)

List every recurring element and fix it once, in words and in a reference image:
- **Characters**: a fixed label (e.g. `MARIAM`, `DRIVER`), age, face, hair, skin tone, build, outfit with colors. Reuse the exact same description in every prompt; never "she", "the woman", "him".
- **Product**: shape, material, colors, label text exactly as it must read, scale in hand.
- **Places**: time of day, light direction, palette, 2 or 3 recognisable details.
- **Look**: one line for the whole film (e.g. "warm golden-hour, 35 mm, soft contrast, light grain").

When the task carries a brand kit ("Kit de marque"), it outranks everything you would invent: its product photos are the product reference, its colors are the palette, its tagline and legal lines are typed word for word. When the kit has a trained model ("Modèle entraîné"), every keyframe that shows that product or character is generated with it (see video-model-prompting). Photos of real people given by the person are the character reference; never replace them with an invented face.

Generate the reference images first (a character sheet: front, three-quarter, close-up; the product on neutral ground; each key place) and reuse them as `frames` or reference images for every shot where they appear. A shot that shows a recurring element without its reference is a continuity risk.

## 2. Shot list format

One row per shot, in order, durations summing to the film (plus handles):

| # | Beat | Size | Angle | Move | Action (one) | Characters/objects | Duration | Model | Reference |
|---|---|---|---|---|---|---|---|---|---|

- **Size**: extreme wide, wide, full, medium, medium close-up, close-up, extreme close-up, insert (detail of an object or a screen).
- **Angle**: eye level, low angle (power), high angle (vulnerability), overhead/top shot, Dutch tilt (unease, sparingly), POV, over-the-shoulder.
- **Move** (one per shot): static, slow push-in, pull-out, pan, tilt, tracking/dolly alongside, orbit, crane up/down, handheld, whip pan (as a transition), FPV/drone.
- **Action**: one clear action per shot. Two actions means two shots.

## 3. Coverage and variety

- For each scene: establish (wide) → relate (medium) → feel (close-up) → detail (insert). Then cut inside it by emotion, not by habit.
- Never cut between two shots of the same size and angle on the same subject (jump cut) unless it is a deliberate effect.
- Alternate: wide/close, static/moving, still subject/moving subject. Three similar shots in a row read as a slideshow.
- Inserts are cheap and powerful: hands, screens, product details, a reaction. Use them to compress time and to hide continuity problems.
- The hero shot of the film (product reveal, emotional peak) gets the most care: best model, more takes, a precise camera move.

## 4. Continuity rules

- **180° rule**: keep the camera on one side of the line between two characters, or between a character and the direction of travel. A car going left-to-right keeps going left-to-right.
- **Eyelines** match: if A looks right in her close-up, B looks left in his.
- **Match on action**: cut during a movement (a door opening, a hand reaching); the next shot continues it.
- **Light and time of day** stay consistent inside a scene; state them in every prompt of that scene.
- **Screen direction of the product**: the label faces camera in hero shots.
- For image-to-video, the last frame of a shot can seed the next one (`keep_output`) when the action continues.

## 5. Durations

Generate each shot a little longer than its place in the edit (0.5 to 1 s of handle): the edit trims the first and last frames, where video models are weakest. Genre pace (average seconds per shot on screen):
- action, comedy, social: 1.2 to 2 s,
- product and premium: 2 to 3 s, packshot held 1.5 to 2.5 s,
- emotion, storytelling: 3 to 4 s, with a few longer holds on faces.

Vary length inside a sequence, it is what makes rhythm. Examples of rhythm ladders (seconds per shot):
- product reveal: 3 · 2 · 1.5 · 1 · 0.5 (macro detail) · 2 (hero shot);
- slow build: 4 · 4 · 3 · 2 · 1 · pause · 2;
- tension: 2 · 1 · 1 · 0.5 · 0.5 · 0.3 · pause · 1.

A proven order for a product ad: lifestyle setup → product reveal → macro texture → human reaction → product in use → hero packshot.

## 6. Product and packshot

- The packshot is the last real image before the end card: product centred or on thirds, clean background from the bible, label sharp and readable, soft reflection or shadow.
- Label text is rarely rendered correctly by a video model, and it breaks as soon as the product turns. **In any shot where the label is readable, the product does not rotate and the camera does not orbit or pan across it**: keep the camera still or use a very slow push-in, and animate the light, a reflection, fabric or liquid around it instead. Generate that frame as an image first and check the text letter by letter.
- Show the product turning only in shots where the label is out of frame or unreadable (macro of the glass, the cap, the back).
- Every prompt that shows the product repeats its material list word for word from the bible (e.g. "light natural wood cap, amber glass, cream label"): one shot without it is enough for the cap to turn gold.

---
Rhythm ladders and the product-ad order are adapted from *visual-skills* by Serge Shima (https://github.com/smixs/visual-skills, https://sergeshima.com, CC BY 4.0, https://creativecommons.org/licenses/by/4.0/), with changes.
