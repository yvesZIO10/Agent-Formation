# Veo 3.1 (and fast, lite)

Source: Google Cloud, "Ultimate prompting guide for Veo 3.1" (https://cloud.google.com/blog/products/ai-machine-learning/ultimate-prompting-guide-for-veo-3-1).

- Order: cinematography (shot size, angle, move, lens) + subject + action + context + style and ambiance. Cinematography is the strongest lever: put it first.
- Reference images ("ingredients"): start with "Using the provided images for [character], [setting], ...".
- First/last frame: describe the transition and the camera path between them ("slow 180-degree arc around the bottle").
- Dialogue: in quotes after a speech verb, `A woman says, "..."`; a voice modifier goes before the verb ("replies softly"). Keep speech inside about 8 s.
- Sound: `SFX: glass clinks on wood`, `Ambient noise: evening street, distant traffic`.
- Several beats in one clip: timecode blocks `[00:00-00:02] ... [00:02-00:05] ...`.
- Negatives: describe what should be there instead ("an empty table with only the bottle"), not "no clutter".
- Clips of 4, 6 or 8 s; 720p or 1080p; 16:9 or 9:16. Fast and lite tiers for drafts and coverage.
