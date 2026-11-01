# Gemini Omni Flash 1.1

Sources: Google AI for developers, Omni documentation (https://ai.google.dev/gemini-api/docs/omni) and launch post.

- Write "continuous unbroken shot" to avoid unwanted cuts, or timecodes `[0-3s] ... [3-6s] ...` / "after 3 seconds, the door opens" for beats.
- References: images for likeness and props; short video clips (a few seconds) for motion; first/last frame interpolation.
- Plain exclusions work: "no dialogue", "no extra sound effects".
- Editing an existing clip: a short instruction plus "keep everything else the same" (useful to fix one defect instead of regenerating).
- From 360p drafts up to 4K; extend in 10 s steps. Draft at low resolution, render the chosen take high.
