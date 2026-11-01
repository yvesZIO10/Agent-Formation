# Wan 3.0 (and older Wan)

Source: Alibaba Cloud Model Studio, text-to-video prompt guide (https://www.alibabacloud.com/help/en/model-studio/text-to-video-prompt), written for Wan 2.5/2.6; Wan 3.0 specifics not verified.

- Order: entity + scene + motion, then aesthetic control (light, shot size, angle, lens, camera move), then stylisation.
- Image-to-video: motion and camera movement only.
- Multi-shot: `Shot 1 [0-3 s] ... Shot 2 [3-6 s] ...`.
- References: characters named `character1`, `character2`, `character3` (at most 3), each tied to a reference.
- Audio: dialogue = line + emotion + tone + speed + timbre; SFX = source + action + ambience; music = "background music + style"; "no dialogue" / "no background music" to exclude.
- Avoid very fast scene changes and legible text in the frame.
