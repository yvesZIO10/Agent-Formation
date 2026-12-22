"""Subtitles (.srt) from the same rule as the burned-in captions (film.js cues()): each line from its start, held at
least 1.8 s and the line + 0.6 s. python tools_srt.py → out/cues.json, then Lemo's core/render/srt.py writes the .srt"""
import json, os, re
D = os.path.dirname(os.path.abspath(__file__))
src = open(os.path.join(D, 'film.js'), encoding='utf-8').read()
start = {k: float(v) for k, v in re.findall(r"(l\d\d\w?): ([\d.]+)", re.search(r'export const START = \{([^}]*)\}', src).group(1))}
env = json.load(open(os.path.join(D, 'voices', 'env.json')))
lines = json.load(open(os.path.join(D, 'lines.json'), encoding='utf-8'))
starts = sorted(start.values()); nxt = lambda t0: next((x for x in starts if x > t0), 1e9)
cues = [{'t0': start[l['id']], 't1': min(start[l['id']] + max(1.8, len(env[l['id']]) / 24 + 0.6), nxt(start[l['id']]) - 0.05), 'text': l['sub']} for l in lines if l['id'] in start and l['sub']]
os.makedirs(os.path.join(D, 'out'), exist_ok=True)
json.dump(cues, open(os.path.join(D, 'out', 'cues.json'), 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
print(len(cues), 'cues')
