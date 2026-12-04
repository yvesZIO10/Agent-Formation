"""Builds the voice-over of the landing hero from story/voice/script.json, with Lemo-Opuscar.

  LIB=<lemo-opuscar> "$LIB/.venv/Scripts/python" scripts/landing_voice.py [--lang fr en]
  … scripts/landing_voice.py --script episodes.json --sub ep --index episodes.voice.json   (the production episodes)

1. Each line is spoken by the voice of its language (script.json "voices"), through Lemo-Opuscar's core/tts/tts_zh.py
   (edge-tts, Microsoft's neural voices, online; cached, so an unchanged line is not fetched again).
2. faster-whisper gives the time of every word; the line must read back as written, and each key word of the script
   is tied to the story time of its action.
3. The lines are encoded to story/voice/<lang>/<id>.mp3, and story/voice/voice.json maps, per line, audio time → story time.
"""
import argparse, difflib, json, os, pathlib, re, subprocess, sys, tempfile, unicodedata

WEB = pathlib.Path(__file__).resolve().parents[1]
VOICE = WEB / 'resources/assets/js/product/pages/welcome/story/voice'
LIB = pathlib.Path(os.environ.get('LIB', pathlib.Path.home() / 'lemo-opuscar'))
PAD = 0.6  # seconds of silence around a line before Whisper hears it: short lines are misheard without it


def norm(w):
    return re.sub(r"[^\w'’-]+", '', unicodedata.normalize('NFC', w.lower())).strip("'’-")


def run(cmd, **kw):
    return subprocess.run(cmd, check=True, **kw)


def heard(word, key):
    return word.startswith(key) or difflib.SequenceMatcher(None, word, key).ratio() >= 0.6


def words_of(model, wav, lang):
    padded = wav.with_suffix('.pad.wav')
    run(['ffmpeg', '-y', '-v', 'error', '-i', str(wav), '-af', f'adelay={int(PAD * 1000)},apad=pad_dur={PAD}', str(padded)])
    segs, _ = model.transcribe(str(padded), language=lang, word_timestamps=True, beam_size=5)
    return [(norm(w.word), max(0.0, w.start - PAD), w.end - PAD) for s in segs for w in s.words]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--lang', nargs='+', default=['fr', 'en'])
    ap.add_argument('--model', default='small')
    ap.add_argument('--script', default='script.json')
    ap.add_argument('--sub', default='', help='folder under story/voice for the mp3 files')
    ap.add_argument('--index', default='voice.json')
    a = ap.parse_args()
    from faster_whisper import WhisperModel
    model = WhisperModel(a.model, device='cpu', compute_type='int8')
    script = json.loads((VOICE / a.script).read_text('utf-8'))
    index = json.loads((VOICE / a.index).read_text('utf-8')) if (VOICE / a.index).exists() else {}
    failed = False
    for lang in a.lang:
        work = pathlib.Path(tempfile.gettempdir()) / 'landing-voice-lemo' / a.sub / lang
        work.mkdir(parents=True, exist_ok=True)
        lines = script['lines']
        spec = work / 'lines.json'
        spec.write_text(json.dumps([{'id': l['id'], 'text': l[lang]['text'], 'voice': script['voices'][lang], **({'rate': l[lang]['rate']} if 'rate' in l[lang] else {})} for l in lines], ensure_ascii=False), 'utf-8')
        run([sys.executable, str(LIB / 'core/tts/tts_zh.py'), str(spec), str(work)], stdout=subprocess.DEVNULL)
        out_dir = VOICE / a.sub / lang
        out_dir.mkdir(parents=True, exist_ok=True)
        for old in out_dir.glob('*.mp3'):
            old.unlink()
        out = []
        for l in lines:
            wav = work / f"{l['id']}.wav"
            dur = float(run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', str(wav)], capture_output=True).stdout)
            words = words_of(model, wav, lang)
            said = ' '.join(w[0] for w in words)
            expect = l[lang].get('asr', l[lang]['text'])  # 'asr': how Whisper writes a line that sounds right (homophones)
            like = difflib.SequenceMatcher(None, said, ' '.join(norm(w) for w in expect.split())).ratio()
            if like < 0.85:
                failed = True
                print(f"  ! {lang} {l['id']} reads back as « {said} » ({like:.0%})")
            pts = [[0.0, l['t0']]]
            for word, occ, t in l[lang]['keys']:
                hits = [w for w in words if w[0].startswith(norm(word))]
                if len(hits) < occ:  # Whisper may spell it otherwise: a close word, only as a last resort
                    hits = [w for w in words if heard(w[0], norm(word))]
                if len(hits) < occ:
                    failed = True
                    print(f"  ! {lang} {l['id']}: « {word} » #{occ} not heard (Whisper: {said})")
                    continue
                at = float(hits[occ - 1][1])
                if at > pts[-1][0] and t >= pts[-1][1]:
                    pts.append([round(at, 3), t])
            pts.append([round(dur, 3), max(l['t1'], pts[-1][1])])
            run(['ffmpeg', '-y', '-v', 'error', '-i', str(wav), '-ac', '1', '-c:a', 'libmp3lame', '-b:a', '64k', str(out_dir / f"{l['id']}.mp3")])
            out.append({'id': l['id'], 't0': l['t0'], 't1': l['t1'], 'dur': round(dur, 3), 'map': pts, **({'keep': True} if l.get('keep') else {}), **({'episode': l['episode']} if 'episode' in l else {})})
            print(f"  {lang} {l['id']} {dur:.2f}s {like:.0%} « {said} » keys {pts[1:-1]}")
        index[lang] = out
    (VOICE / a.index).write_text(json.dumps(index, ensure_ascii=False, indent=1) + '\n', 'utf-8')
    sys.exit(1 if failed else 0)


if __name__ == '__main__':
    main()
