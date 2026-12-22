#!/bin/sh
# Rebuild « Agents Live » from scratch, both themes: sh build.sh (runs from any directory)
set -e
LIB=${LIB:-/c/Users/YvesSIENI/lemo-opuscar}
export LIB
HERE=$(cd "$(dirname "$0")" && pwd)
PY="$LIB/.venv/Scripts/python"; [ -x "$PY" ] || PY="$LIB/.venv/bin/python"
cd "$LIB"
"$PY" core/tts/tts_zh.py "$HERE/lines.json" "$HERE/voices"                         # 1. Yves's voice (edge-tts)
"$PY" core/tts/asr_check.py "$HERE/lines.json" "$HERE/voices" --lang fr --model small # 2. every line reads back
"$PY" "$HERE/tools_env.py"                                                           # 3. voice envelope → the orb beats with it
node core/render/events.mjs "$HERE"                                                  # 4. picture events → events.json
node core/render/readcheck.mjs "$HERE"                                               # 5. every text long enough to read
"$PY" "$HERE/mix.py"                                                                 # 6. foley + voice + silences → out/mix.wav
"$PY" "$HERE/tools_srt.py" && "$PY" core/render/srt.py "$HERE/out/cues.json" "$HERE/subtitles_fr.srt"   # 7. subtitles
for th in light dark; do                                                             # 8. picture, both themes of the site
  node core/render/video.mjs "$HERE" --fps 24 --workers 3 --q "theme=$th" --out "$HERE/out/video_$th.mp4"
  sh core/render/mux.sh "$HERE/out/video_$th.mp4" "$HERE/out/mix.wav" "$HERE/agents-live-$th.mp4" 24 0
  node core/render/still.mjs "$HERE" 49.5 --q "theme=$th&nosub=1" --out "$HERE/out/still" --prefix "poster_$th"_ && cp "$HERE/out/still/poster_${th}_49.5.jpg" "$HERE/poster-$th.jpg"
done
