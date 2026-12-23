#!/bin/sh
# Puts the Whisper model (~190 MB) in the folder given. A copy next to this script is used
# first: the CI keeps one in its cache, so a failure of Hugging Face does not stop it.
# Changing the model: a new revision and its checksum here, nothing else.
set -eu

FILE=ggml-small-q5_1.bin
REVISION=5359861c739e955e79d9a303bcbc70fb988958b1
SHA256=ae85e4a935d7a567bd102fe55afc16bb595bdb618e11b2fc7591bc08120411bb

here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "$1"
cd "$1"

check() {
    echo "$SHA256  $1" | sha256sum -c -
}

if [ -f "$here/$FILE" ] && check "$here/$FILE"; then
    [ "$here" = "$(pwd)" ] || cp "$here/$FILE" "$FILE"
    exit 0
fi

curl -fL --connect-timeout 20 --retry 8 --retry-delay 15 --retry-all-errors --retry-max-time 600 -o "$FILE.part" \
    "https://huggingface.co/ggerganov/whisper.cpp/resolve/$REVISION/$FILE"
check "$FILE.part"
mv "$FILE.part" "$FILE"
