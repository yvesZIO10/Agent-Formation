#!/bin/sh
# Stands for ffmpeg and whisper-cli in the tests (ConversationTest).
# As ffmpeg: copies the input (-i) to the last argument.
# As whisper-cli: writes a known transcript to the -of path, plus .txt.
in=""; out=""; of=""
while [ $# -gt 0 ]; do
    case "$1" in
        -i) in="$2"; shift ;;
        -of) of="$2"; shift ;;
    esac
    out="$1"
    shift
done
if [ -n "$of" ]; then
    printf 'Bonjour, ceci est la transcription de test.\n' > "$of.txt"
else
    cp "$in" "$out"
fi
