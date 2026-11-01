---
name: take-review
description: Look at every generated take before using it, reject defects, compare takes of the same shot, draft cheaply before rendering the final, fix a take before regenerating it, and have the finished cut reviewed before delivery. Use after every image or video generation and before delivering a film.
---

# Take review

An agency keeps one shot out of many takes, and nobody delivers a shot they have not seen. Never use or deliver a take you have not looked at.

## 1. Free checks first

After `mount_takes`, before looking at anything, run the checks that cost nothing:

```bash
ffprobe -v error -show_entries format=duration:stream=width,height,r_frame_rate -of compact take.mp4
ffmpeg -v error -i take.mp4 -vf "blackdetect=d=0.2:pix_th=0.1" -an -f null - 2>&1 | grep black_start
ffmpeg -v error -i take.mp4 -vf "freezedetect=n=0.003:d=0.5" -an -f null - 2>&1 | grep freeze_start
```

Wrong size or duration, black or frozen stretches: reject without looking further.

## 2. Look once, small

Each generation result arrives with its own small contact sheet ("planche contact N ci-jointe"): review the take on that sheet, once. Make a sheet yourself only for a file that came without one (a mounted clip, your own edit):

```bash
ffmpeg -v error -i take.mp4 -vf "fps=2,scale=320:-1,tile=4x2" -frames:v 1 sheet.png
```

Never open a frame at full size and never crop to inspect: each image you read costs a lot. For an image take (keyframe), look at a 512 px copy.

## 3. The grid, for every take

Answer each line; one "no" on a line marked ★ rejects the take:

| Check | |
|---|---|
| ★ Faces and hands: right number of fingers, no melting, no extra limbs | |
| ★ Brand text, label, logo, screen: exact, or not readable at all | |
| ★ Product and characters match the bible (shape, materials, colors, outfit) | |
| ★ No unwanted text, watermark, subtitle or frame border | |
| The camera did what the shot list asked (size, angle, one move) | |
| The action happens and ends inside the usable part of the clip | |
| It cuts with the previous shot (screen direction, light, eyelines) | |
| Physics and motion look natural (no morphing, no sliding feet) | |

**Leave a trace**: after each review, write one line in your reply, e.g. "Plan 4, prise 2 : gardée (raccord OK, étiquette nette)" or "Plan 6, prise 1 : refusée, le bouchon devient doré". These lines are the work's control record; the person reads them.

## 4. Draft, then final

For each shot, when the budget allows:
1. **Drafts**: 2 to 4 takes (more for the hero shot) on a cheap, fast setting: low resolution (360p–480p) of a strong model, or a fast/lite tier. Same prompt, or small variations of the one thing you are unsure of.
2. **Choose**: compare the drafts two by two against the grid and the shot list, in both orders (A vs B, then B vs A) to cancel your own position bias. Keep the winner.
3. **Final**: render the chosen take once at the delivery resolution, from the same keyframe and prompt.

Never pay for a final render of a take whose draft you have not approved. Announce the number of drafts in the cost estimate at the idea validation.

## 5. Fix before regenerating

A take that is right except for one defect is fixed, not thrown away:
- an edit model (video-to-video edit, "keep everything else the same") for a wrong color, an object, a label;
- trim in the edit if the defect is at the head or tail;
- cut around it with an insert or a reaction shot.
Regenerate only when the action or the framing is wrong, and write the correction into the new prompt ("the cap is light natural wood, not gold").

## 6. Review the finished cut

Before the first-cut validation and again before delivery, have the whole film watched with `review_cut` when the Agent has it: it returns timestamped notes on picture and sound (continuity, defects, text, rhythm, sync, loudness). Fix what is marked as a defect, then review again. Stop after two review rounds: deliver, and list in the delivery note what remains.

## 7. Budget

Review costs little next to generation, but keep it under about 15 % of the film's cost: small contact sheets, one look per take, two review rounds at most.
