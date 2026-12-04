"""Builds the foley of the landing hero with Lemo-Opuscar's core/audio/sfx.py, as one audio sprite.

  LIB=<lemo-opuscar> "$LIB/.venv/Scripts/python" scripts/landing_sfx.py

Writes story/voice/sfx.mp3 (every sound one after the other) and story/voice/sfx.json ({name: [start, duration]}).
One family of sounds, as the Dark Tech Keynote style asks: felt ticks and glass taps in one mode (A minor pentatonic),
soft whooshes for interface moves, a light shimmer for the reveal, a quiet room with a computer fan underneath.
"""
import json, os, pathlib, subprocess, sys
import numpy as np

LIB = pathlib.Path(os.environ.get('LIB', pathlib.Path.home() / 'lemo-opuscar'))
sys.path.insert(0, str(LIB / 'core/audio'))
import sfx as S  # noqa: E402  (Lemo-Opuscar)
from sfx import SR, t_, env_exp, bp, lp, hp, noise, norm, brown  # noqa: E402

OUT = pathlib.Path(__file__).resolve().parents[1] / 'resources/assets/js/product/pages/welcome/story/voice'
MODE = [0, 3, 5, 7, 10, 12, 15, 17]  # A minor pentatonic, in semitones from A4
hz = lambda n: 440 * 2 ** (n / 12)


def glass(n, d=0.45, v=1.0):
    """A glass tap in the mode: a few inharmonic partials, fast decay."""
    tt = t_(d); f = hz(n)
    return norm(sum(a * np.sin(2 * np.pi * f * m * tt) * env_exp(d, tau) for m, a, tau in [(1, 1, .16), (2.76, .35, .06), (5.4, .12, .03)])
                + hp(noise(d), 4000) * env_exp(d, .002) * .3) * v


def key(i):
    """A low-profile key: a short high transient and a little body; each variant slightly different."""
    d = .05; tt = t_(d); p = 1 + (i % 4) * .07
    return norm(hp(noise(d), 2500 * p) * env_exp(d, .0025) + np.sin(2 * np.pi * 160 * p * tt) * env_exp(d, .008) * .35) * .55


def press():
    """The send button: felt mallet and a sine that drops."""
    d = .5; tt = t_(d)
    drop = np.sin(2 * np.pi * np.cumsum(220 * (1 - .35 * tt / d)) / SR) * env_exp(d, .12)
    felt = lp(noise(d), 900) * env_exp(d, .012)
    return norm(drop + felt * .6 + glass(MODE[4], d, .25))


def mouse():
    """A mouse click: down and up, close together."""
    a = S.step(.8); b = S.step(.5)
    s = int(.05 * SR); x = np.zeros(s + len(b)); x[:len(a)] += a; x[s:] += b
    return norm(hp(x, 1500)) * .7


def shimmer():
    """The light reveal: a rising airy band and three glints."""
    d = 1.1; tt = t_(d); n = noise(d); out = np.zeros_like(n)
    for i in range(0, len(n), 480):
        hi = min(len(n), i + 480); f = 3000 + 7000 * i / len(n)
        out[i:hi] = bp(n[max(0, i - 2000):hi], f * .8, min(f * 1.25, SR / 2 - 100))[-(hi - i):]
    x = out * np.sin(np.pi * tt / d) ** 2 * .5
    for k, at in enumerate([.25, .45, .65]):
        g = glass(MODE[5 + k % 3] + 12, .5, .25); s = int(at * SR); x[s:s + len(g)] += g[:len(x) - s]
    return norm(x) * .6


def land(k):
    """A card lands in the grid: a soft thump under a glass note."""
    th = S.thump(1, 85); g = glass(MODE[k + 1], .5, .6)
    x = np.zeros(max(len(th), len(g))); x[:len(th)] += th * .7; x[:len(g)] += g
    return norm(x) * .8


def tick(k):
    d = .14; tt = t_(d)
    return norm(np.sin(2 * np.pi * hz(MODE[k % 4] + 12) * tt) * env_exp(d, .03) + lp(noise(d), 2500) * env_exp(d, .003) * .3) * .5


def chime():
    """The certificate: an arpeggio of glass in the mode, ringing."""
    d = 2.2; x = np.zeros(int(d * SR))
    for k, n in enumerate([MODE[0], MODE[2], MODE[4], MODE[5]]):
        g = glass(n + 12, 1.6, 1); s = int(k * .09 * SR); x[s:s + len(g)] += g[:len(x) - s]
    return norm(x) * .8


def room():
    """A quiet room with a computer fan: loops seamlessly (the ends are crossfaded)."""
    d = 8.0; tt = t_(d)
    x = lp(brown(d), 400) * .5 + bp(noise(d), 300, 2200) * .08 + np.sin(2 * np.pi * 118 * tt) * .02
    f = int(.5 * SR); x[:f] = x[:f] * np.linspace(0, 1, f) + x[-f:] * np.linspace(1, 0, f)
    return norm(x[:-f]) * .5


SOUNDS = {
    **{f'key{i}': key(i) for i in range(6)},
    'press': press(), 'whoosh': S.whoosh(.4, .6), 'whooshLong': S.whoosh(.7, .6), 'shimmer': shimmer(), 'mouse': mouse(),
    **{f'tap{k}': glass(MODE[k + 2], .5, .6) for k in range(4)},
    **{f'land{k}': land(k) for k in range(3)},
    **{f'tick{k}': tick(k) for k in range(4)},
    'chime': chime(), 'room': room(),
}

if __name__ == '__main__':
    gap = np.zeros(int(.2 * SR)); parts, index, at = [], {}, 0.0
    for name, x in SOUNDS.items():
        x = np.asarray(x, dtype=np.float32)
        index[name] = [round(at, 4), round(len(x) / SR, 4)]
        parts += [x, gap]; at += (len(x) + len(gap)) / SR
    wav = OUT / 'sfx.wav'
    import soundfile as sf
    sf.write(str(wav), np.concatenate(parts) * .9, SR)
    subprocess.run(['ffmpeg', '-y', '-v', 'error', '-i', str(wav), '-ac', '1', '-c:a', 'libmp3lame', '-b:a', '96k', str(OUT / 'sfx.mp3')], check=True)
    wav.unlink()
    (OUT / 'sfx.json').write_text(json.dumps(index, indent=1) + '\n', 'utf-8')
    print(f'{len(index)} sounds, {at:.1f} s → {OUT / "sfx.mp3"}')
