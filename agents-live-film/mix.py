"""mix.py — foley + voice for « Agents Live » → out/mix.wav (TREATMENT.md §7).
Every sound is placed on an event of the picture (events.json, from film.js); the product's sounds are one family
(glass taps and felt ticks in A minor pentatonic, centred), the room is a quiet bed. No music (the landing's choice).
Two real silences: the switch-off before the agent appears, and the freeze on the raised hand.
LIB=<lemo-opuscar> "$LIB/.venv/Scripts/python" mix.py
"""
import json, os, sys
import numpy as np, soundfile as sf
from scipy.signal import resample_poly

D = os.path.dirname(os.path.abspath(__file__))
LIB = os.environ.get('LIB', os.path.expanduser('~/lemo-opuscar'))
sys.path.insert(0, os.path.join(LIB, 'core', 'audio'))
import sfx as S  # noqa: E402  (Lemo-Opuscar)
from sfx import SR, t_, env_exp, bp, lp, hp, noise, norm, brown, compress  # noqa: E402

EVJ = json.load(open(os.path.join(D, 'events.json'), encoding='utf-8'))
DUR, EV = EVJ['dur'], EVJ['ev']
N = int(DUR * SR) + SR
fol = np.zeros((N, 2)); amb = np.zeros((N, 2)); vox = np.zeros((N, 2))
SILENT = [(10.3, 10.95), (26.45, 27.15)]  # film time (film.js KEYS)
MODE = [0, 3, 5, 7, 10, 12, 15, 17, 19, 22, 24]   # A minor pentatonic, semitones from A4
hz = lambda n: 440 * 2 ** (n / 12)


def put(buf, x, t, gain=1.0, pan=0.0):
    i = int(t * SR)
    if i >= N or len(x) == 0: return
    x = x[:N - i] * gain
    buf[i:i + len(x), 0] += x * np.sqrt((1 - pan) / 2) * 1.414
    buf[i:i + len(x), 1] += x * np.sqrt((1 + pan) / 2) * 1.414


def glass(n, d=0.5, v=1.0):
    tt = t_(d); f = hz(n)
    return norm(sum(a * np.sin(2 * np.pi * f * m * tt) * env_exp(d, tau) for m, a, tau in [(1, 1, .18), (2.76, .3, .06), (5.4, .1, .03)]) + hp(noise(d), 4000) * env_exp(d, .002) * .25) * v


def key(i):
    d = .05; tt = t_(d); p = 1 + (i % 4) * .07
    return norm(hp(noise(d), 2500 * p) * env_exp(d, .0025) + np.sin(2 * np.pi * 160 * p * tt) * env_exp(d, .008) * .35) * .5


def felt(f=300, v=1.0):
    d = .09; tt = t_(d)
    return norm(np.sin(2 * np.pi * f * tt) * env_exp(d, .018) + lp(noise(d), 1400) * env_exp(d, .006) * .6) * v


def crtoff():
    d = .45; tt = t_(d)
    sweep = np.sin(2 * np.pi * np.cumsum(1800 * np.exp(-tt / .08) + 60) / SR) * env_exp(d, .12)
    return norm(sweep + hp(noise(d), 3000) * env_exp(d, .03) * .4) * .8


def shimmer():
    d = 1.2; tt = t_(d); n = noise(d); out = np.zeros_like(n)
    for i in range(0, len(n), 480):
        hi = min(len(n), i + 480); f = 2500 + 7000 * i / len(n)
        out[i:hi] = bp(n[max(0, i - 2000):hi], f * .8, min(f * 1.25, SR / 2 - 100))[-(hi - i):]
    return norm(out * np.sin(np.pi * tt / d) ** 2) * .5


def ignite():
    d = 2.0; tt = t_(d)
    sub = np.sin(2 * np.pi * 55 * tt) * np.minimum(1, tt / .05) * env_exp(d, .7)
    chord = sum(glass(MODE[k] + 12, 1.8, .5) for k in (0, 2, 4))
    x = np.zeros(int(d * SR)); x[:len(sub)] += sub * .8; x[:len(chord)] += chord * .6
    return norm(x) * .9


def cloth():
    d = .35; tt = t_(d)
    return norm(bp(noise(d), 800, 4000) * np.sin(np.pi * tt / d) ** 1.5) * .45


def chime():
    d = 2.6; x = np.zeros(int(d * SR))
    for k, n in enumerate([MODE[0], MODE[2], MODE[4], MODE[5]]):
        gl = glass(n + 12, 2.0, 1); s = int(k * .1 * SR); x[s:s + len(gl)] += gl[:len(x) - s]
    return norm(x) * .85


def notif():
    a, b = glass(MODE[6], .35, .8), glass(MODE[8], .5, .8)
    x = np.zeros(len(a) + int(.09 * SR) + len(b)); x[:len(a)] += a; s = int(.09 * SR); x[s:s + len(b)] += b
    return norm(x) * .7


def mouse():
    a, b = S.step(.8), S.step(.5); s = int(.05 * SR)
    x = np.zeros(s + len(b)); x[:len(a)] += a; x[s:] += b
    return norm(hp(x, 1500)) * .6


def sound(e):
    ty, k = e['type'], e.get('k', 0)
    k = k if isinstance(k, int) else 0
    if ty == 'room': return glass(MODE[2 + k], .7, .8), .55
    if ty == 'q': return glass(MODE[1 + k % 3] + (k % 2) * 0.3, .3, .5), .22  # a little scattered: the problem
    if ty == 'step': return felt(140, .9), .35
    if ty == 'slump': return S.thump(.8, 60), .4
    if ty == 'crtoff': return crtoff(), .5
    if ty == 'shimmer': return shimmer(), .45
    if ty == 'ignite': return ignite(), .7
    if ty == 'key': return key(k), .4
    if ty in ('whoosh', 'flick'): return S.whoosh(.35 if ty == 'whoosh' else .22), .32
    if ty == 'whooshLong': return S.whoosh(.75), .38
    if ty == 'drop': return glass(MODE[min(10, 1 + k)], .35, .7), .3
    if ty == 'tick': return felt(900, .7), .35
    if ty == 'land': return S.thump(.7, 85) * .6 + np.pad(glass(MODE[4], .5), (0, 0))[:len(S.thump(.7, 85))] * 0, .45
    if ty == 'notif': return notif(), .45
    if ty == 'cloth': return cloth(), .45
    if ty == 'glass': return glass(MODE[k + 3], .6, .8), .5
    if ty == 'pass': return (glass(MODE[5], .5) if k == 0 else glass(MODE[3], .5)), .45
    if ty == 'chapter': return felt(700 + k * 80, .7), .35
    if ty == 'mouse': return mouse(), .4
    if ty == 'tap': return glass(MODE[4 + k % 3], .35, .5), .25
    if ty == 'pop': return S.pop(.6), .25
    if ty == 'light': return glass(MODE[k % 11], .6, .7), .22
    if ty == 'chime': return chime(), .6
    return None, 0


# ── foley, from the picture's events ──
for e in EV:
    if e['type'] == 'voice': continue
    x, gain = sound(e)
    if x is None: continue
    pan = 0.0 if e['type'] not in ('q',) else ((e.get('k', 0) % 5) - 2) * 0.25  # the problem sounds scatter; the product is centred
    put(fol, np.asarray(x, dtype=float), e['t'], gain, pan)

# ── the voice ──
for e in EV:
    if e['type'] != 'voice': continue
    x, sr = sf.read(os.path.join(D, 'voices', e['k'] + '.wav'))
    if x.ndim > 1: x = x.mean(1)
    if sr != SR: x = resample_poly(x, SR, sr)
    put(vox, compress(norm(x) * .8), e['t'], 1.0)

# ── the room: a quiet bed with a computer fan, silent in the two silences ──
bed = lp(brown(DUR + 1), 400) * .5 + bp(noise(DUR + 1), 300, 2200) * .06
bed = norm(bed)[:N] * 0.035
amb[:len(bed), 0] += bed; amb[:len(bed), 1] += bed

# ── duck the foley under the voice (~4 dB), then the silences ──
env = np.abs(vox[:, 0]); w = int(.08 * SR)
env = np.convolve(env, np.ones(w) / w, mode='same')
duck = 1 - 0.37 * np.clip(env / (env.max() or 1) * 4, 0, 1)
fol *= duck[:, None]
mix = fol + amb + vox
for a, b in SILENT:
    i, j = int(a * SR), int(b * SR); f = int(.02 * SR)
    ramp = np.ones(j - i); ramp[:f] = np.linspace(1, 0, f); ramp[f:] = 0
    mix[i:j] *= ramp[:, None]
mix = mix[:int(DUR * SR)]
mix *= 0.9 / (np.abs(mix).max() or 1)
os.makedirs(os.path.join(D, 'out'), exist_ok=True)
sf.write(os.path.join(D, 'out', 'mix.wav'), mix, SR)
print(f'mix: {DUR:.1f} s, {len(EV)} events')
