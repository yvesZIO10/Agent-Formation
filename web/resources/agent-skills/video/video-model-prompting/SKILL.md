---
name: video-model-prompting
description: Choose the right image and video model for each shot and write prompts the way each model's publisher recommends (Kling, Veo 3.1, Seedance, Wan, MiniMax H3, Gemini Omni Flash, keyframe image models). Use for every keyframe and every video generation, together with the shot list and the production bible.
---

# Video model prompting

## 1. Pick the model per shot, not per film

Models change every month: this skill never names the best one. The catalogue does. Call `list_media_models` and read, for each candidate: `use_for` (what our bench found it good and less good at), price, durations, resolutions, whether it takes a start/end frame or reference images, native audio, negative prompt support. Then, shot by shot:

1. **Name the shot's type** from the shot list: a face or an emotion; a body that walks, runs or dances; a vehicle or a product in motion; a camera move through a place; text, a label or a screen on the image; an insert or a cutaway.
2. **Pick the model whose `use_for` names that type**, and avoid one whose `use_for` says it is less good at it. A `use_for` comes from a bench: trust it over a description or your memory of a model.
3. **No `use_for` for that type?** The model is untested on it: take the closest tested one, or, on a hero shot, generate a draft with two candidates and keep the better take (take-review skill).
4. **Body movement is hard for every model**: keep walking and running short (2–3 s), start the move in the keyframe, and prefer cutting on the action to one long take.

And whatever the type:

- **Keyframes and references** (character sheets, product, places): an image model with strong identity and text rendering. Use the one best at text for anything with a label, a logo or a screen.
- **Hero shots** (product reveal, emotional peak, the hook): the model whose `use_for` fits, at the delivery resolution, image-to-video from an approved keyframe.
- **Drafts, coverage and inserts**: the cheapest model whose `use_for` allows it, or a lower resolution; short durations.
- **Multi-shot sequences in one generation** (models that accept numbered shots or timecodes) are cheaper per shot, but the cut points are less controllable; use them for fast montages, not for the hero shot.
- Prefer image-to-video from an approved keyframe over text-to-video for anything recurring: the keyframe carries identity, layout, light and text.
- Always generate at the delivery aspect ratio (9:16 or 16:9). Never generate 16:9 and crop to 9:16 for a hero shot.

Estimate the cost of the whole shot list before launching (price × duration × expected takes) and keep it inside the budget announced at the idea validation.

## 2. Rules shared by every model

1. **Order**: subject and action first, then setting and time, then camera (size, angle, one move, lens), then light and style last.
2. **One dominant camera move and one action per shot.**
3. **Image-to-video: describe only what moves** (the action, the camera, what changes). Do not re-describe what the image already shows; add "keep the subject and the setting exactly as in the first frame" when identity matters.
4. **Trained model first**: when the brand kit lists a trained model, generate each keyframe that shows its product or character with `fal-ai/flux-2/lora`, `params.loras = [{"path": <its URL>, "scale": 0.9}]`, and its trigger word in the prompt; then animate that keyframe. Lower the scale to 0.7 if the image looks stiff, raise it to 1.0 if the product drifts.
5. **Characters by fixed label**, declared once at the top of the prompt with the bible description, then reused word for word (`MARIAM (24, braids, yellow jacket)`), never a pronoun. Each reference image gets an explicit role ("Image 1: MARIAM's face and outfit only").
6. **Short clips, stitched**: 4 to 6 s clips follow instructions better than long takes. Ask for 0.5–1 s more than the edit needs.
7. **Text on screen is never trusted to a video model**: brand name, label, UI, captions are composed in the edit (ad-editing skill) or come from an approved keyframe. A readable label stays still: no rotation, no orbit, no pan across it (shot-grammar skill).
8. **Negatives**: where the model has a negative field, list the things themselves ("blurry face, extra fingers, watermark, subtitles"), short. Where it has none, describe what should be there instead.
9. **Audio**: if a model generates sound, write it as labelled lines (dialogue in quotes after a speech verb, `SFX:` for effects, "no background music" when music comes from elsewhere). Otherwise strip the clip's audio in the edit.
10. **Style words that help**: lens (24/35/50/85 mm, macro), light (golden hour, soft window light, practicals, backlight), stock or look (35 mm film, light grain). Words that don't: "masterpiece", "8k", "ultra realistic", stacked synonyms, weights in parentheses.
11. **Each prompt is standalone**: repeat the scene's light, time of day and palette in every shot of that scene.

## 3. Per-model notes

Read the file for the model family you use before writing its prompts:

- `references/kling.md`: Kling 4.0, O1, O3 (Omni), v3 and turbo tiers.
- `references/veo.md`: Veo 3.1, fast and lite.
- `references/seedance.md`: Seedance 2.0 and 2.5.
- `references/wan.md`: Wan 3.0.
- `references/minimax.md`: MiniMax H3 and the older video-01 family.
- `references/omni.md`: Gemini Omni Flash 1.1.
- `references/keyframes.md`: image models for keyframes, character sheets and packshots.

If a model is not listed, apply the shared rules and read its entry in `list_media_models`.

## 4. Look at every take

A generation is finished when you have looked at it: extract a contact sheet in the sandbox after `mount_takes` (ad-editing skill) and check faces, hands, product and label, continuity with the previous shot, and that the camera did what the shot list asked. Relaunch a rejected shot with the correction written in the prompt, not the same prompt again.

---
Some rules are adapted from *visual-skills* by Serge Shima (https://github.com/smixs/visual-skills, CC BY 4.0, https://creativecommons.org/licenses/by/4.0/), with changes. Publisher guides: Google Veo 3.1, fal Kling 3.0, ByteDance Seedance, Alibaba Wan, MiniMax, Google Gemini Omni.
