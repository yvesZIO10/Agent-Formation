#!/bin/sh
# Rebuild the review stills, the preview video and the poster.  Usage: sh build.sh
set -e
LIB=${LIB:-/c/Users/YvesSIENI/lemo-opuscar}
HERE=$(cd "$(dirname "$0")" && pwd)
cd "$LIB"
node core/render/still.mjs "$HERE" 0 1.2 1.9 3.5 4.4 5.8 7.8 9.9
node core/render/still.mjs "$HERE" 0 3.5 5.8 9.9 --q 'theme=light' --prefix light_
node core/render/video.mjs "$HERE" --fps 30 --workers 3 --out "$HERE/apercu-defilement.mp4"
node core/render/still.mjs "$HERE" 9.9 --out "$HERE" --prefix poster_ && mv "$HERE/poster_9.9.jpg" "$HERE/poster.jpg"
