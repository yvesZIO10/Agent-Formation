"""Voice envelope, 24 values per second, per line (voices/env.json): the agent's orb beats with what it says.
python tools_env.py   (from the project folder, with the library's Python)"""
import json, numpy as np, soundfile as sf, os
D = os.path.dirname(os.path.abspath(__file__))
lines = json.load(open(os.path.join(D, 'lines.json'), encoding='utf-8'))
out = {}
for l in lines:
    x, sr = sf.read(os.path.join(D, 'voices', l['id'] + '.wav'))
    if x.ndim > 1: x = x.mean(1)
    hop = sr // 24
    rms = np.array([np.sqrt(np.mean(x[i:i + hop] ** 2)) for i in range(0, len(x), hop)])
    out[l['id']] = [round(float(v), 3) for v in np.clip(rms / (rms.max() or 1), 0, 1)]
json.dump(out, open(os.path.join(D, 'voices', 'env.json'), 'w'), separators=(',', ':'))
print({k: len(v) for k, v in out.items()})
