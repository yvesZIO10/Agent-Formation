---
name: sound-design
description: Design and mix the sound of a video ad - music written to the cut, sound effects on every impact, voice-over timing, ducking and loudness targets per platform - with the music, voice and sound-effect models and ffmpeg in the sandbox. Use when planning the audio of a film and when finishing the mix before delivery.
---

# Sound design

Half of the perceived quality of an ad is sound. Plan it with the beat sheet, finish it after the picture is locked.

## 1. Plan

- **Music** follows the acts: an intro under the hook, a lift at the turn, the peak on the payoff, a clean ending (button or ring-out) on the end card.
- **Write it to the locked cut**, once the first cut is approved: read the edit (`read_timeline`), take the times of its turns (end of the hook, the turn, the payoff, the end card) and call `generate_music` with an ElevenLabs music model and `sections`, whose `seconds` add up to the film's length:
  `{"model": "<ElevenLabs music from the list>", "prompt": "warm afro-pop, 108 BPM, marimba and soft kick", "sections": [{"name": "Intro", "seconds": 8, "styles": ["sparse pulse"]}, {"name": "Montée", "seconds": 14, "styles": ["build, add percussion"]}, {"name": "Climax", "seconds": 5, "styles": ["full groove"]}, {"name": "Signature", "seconds": 3, "styles": ["resolved ending, ring-out"]}]}`.
  No `lyrics` gives an instrumental. Prefer the newest ElevenLabs music model the list offers (v2.5 over the first one). Put the track at `start: 0` with a short `fade_in`; the ending is already written, so no long `fade_out`.
- **Sound effects**: one on every impact, door, swoosh, UI tap, product gesture. `generate_music` with `fal-ai/elevenlabs/sound-effects/v2`, the sound described in `prompt` ("car door closing, city night ambience") and `params: {"duration_seconds": <the shot's length>}` (0.5–22 s); place it as an `sfx` track at the shot's `start`. Use the shot's own audio instead when the video model produced a good one.
- **Voice-over**: in French, about 2.3 words per second spoken at an ad pace; 15 s ≈ 30 words, 30 s ≈ 60 words, 60 s ≈ 120 words, leaving the hook and the end card room. Write it for the ear: short sentences, the brand name said clearly once, the tagline last, pauses as punctuation.
- **A performed read**: with a voice marked `acting: true` in the voice list (ElevenLabs), call `generate_voice` with `acting: true` and direct the read with tags in the text, e.g. `[warmly] NKOA. [pause] Une eau de parfum née du bois et de la soie. [whispers] Portez la lumière du soir.` Useful tags: `[warmly]`, `[excited]`, `[curious]`, `[whispers]`, `[sighs]`, `[laughs]`, `[pause]`. One or two per sentence at most, where the meaning turns; a luxury film wants restraint, a promo wants energy. Same price as a plain read; other voices ignore the tags (they are taken out).
- **Sound-off readability**: every spoken message that matters also exists as a super.

## 2. Mix: the server does it

`render_timeline` mixes the film; describe the mix in the timeline instead of running ffmpeg:

- each audio track has a `role`: `voice`, `music` or `sfx` (a voice-over take is a `voice` by default, other sounds `music`);
- the music dips under the voices by itself (`ducking`, 0.7 by default ≈ −7 dB while someone speaks, back up in the gaps); raise it to 0.9–1 when the voice fights the music, lower it for a music-led film. Keep the bed a little under anyway (`volume` 0.6–0.8), with a short `fade_in` and a `fade_out` on the last shot;
- a shot's own sound (`volume` on the clip, off by default) brings the real pour, click or ambience: 0.4–1 on takes whose sound helps;
- sound effects are `sfx` tracks placed on the action with `start`; they are not ducked;
- `loudness`: −14 LUFS social and YouTube, −16 streaming, −23 European TV (EBU R128), −24 US TV. The server measures, corrects in two passes and limits under −1 dBTP, then measures the delivered file: the render answers `loudness.integrated` and `loudness.true_peak`.

Only when `render_timeline` is not available, mix in the sandbox with ffmpeg the same way: `sidechaincompress` keyed by the voice on the music, `amix` with `normalize=0`, `loudnorm` in two passes (`print_format=json`, then the measured values with `linear=true`), `alimiter` under −1 dBTP.

## 3. Checks

- No silence at the start (the hook needs sound from frame 1) and no abrupt cut at the end: fade the last 0.3–0.5 s if the music does not end on the card.
- No clipping, no pumping from the ducking, no effect louder than the voice.
- State the measure of the delivered file (`loudness` in the render's answer) in your delivery note: within ±1 LU of the target, true peak at −1 dBTP or below.
