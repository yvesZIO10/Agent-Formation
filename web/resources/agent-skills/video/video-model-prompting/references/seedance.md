# Seedance 2.0 and 2.5

Sources: fal, Seedance 2.5 prompting guide (https://fal.ai/learn/devs/seedance-2-5-prompting-guide); ByteDance official pages not verified.

- 2.5: open with the container ("15-second continuous single take" or "3 shots"), then timeline blocks "0-4 s: ...", "4-8 s: ...", each continuing from the previous state. Write the cause before the reaction.
- Say where the subject sits in the frame and what triggers each camera move; never cross the axis between shots.
- References: one job per file ("@Image1 controls only the face and outfit of MARIAM"); video references carry motion or camera path, not identity. Repeat the identity markers whenever a subject reappears.
- Chain shots: the last frame of one clip as @Image1 of the next.
- Negatives work in 2.5 as plain exclusions: "no cuts, no subtitles, no background music".
- Dialogue tied to its time block; "her mouth moves only during her own lines".
- 2.5: 4-30 s, 480p or 720p (good for drafts and fast coverage). 2.0: 4-15 s, `Cut to.` between shots, at most about 5 shots per generation; fast tiers for drafts.
