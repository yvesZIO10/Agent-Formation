// Each render worker owns both a browser and an H.264 encoder. CPU quotas alone
// do not prevent two such pairs from exhausting a 3 GiB container.
import { readFileSync } from 'node:fs';

const GIB = 1024 ** 3;

export function limiteMemoire(lire = readFileSync) {
  for (const chemin of ['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes']) {
    try {
      const valeur = lire(chemin, 'utf8').trim();
      if (valeur === 'max') return Infinity;
      const octets = Number(valeur);
      if (Number.isFinite(octets) && octets > 0) return octets;
    } catch { /* Container without that cgroup hierarchy. */ }
  }
  return Infinity;
}

export function plafondRendu(config = process.env.FILM_MAX_WORKERS, octets = limiteMemoire(), pixels = 1920 * 1080) {
  const demande = Number(config);
  const maximum = Number.isSafeInteger(demande) && demande >= 1 ? demande : 2;
  const echelle = Math.max(1, pixels / (1920 * 1080));
  // Leave half a GiB for the director and allow two GiB per 1080p pair.
  const capacite = Math.max(1, Math.floor((octets / GIB - 0.5) / (2 * echelle)));
  return Math.min(maximum, capacite);
}

/** Preserve the library's own argument checks and never increase an explicit smaller request. */
export function parametresRendu(argv, config, octets) {
  const args = [...argv];
  const taille = args.indexOf('--size');
  const dimensions = taille >= 0 ? /^(\d+)x(\d+)$/i.exec(args[taille + 1] || '') : null;
  const pixels = dimensions ? Number(dimensions[1]) * Number(dimensions[2]) : undefined;
  const plafond = plafondRendu(config, octets, pixels);
  const position = args.indexOf('--workers');
  if (position < 0) {
    // The pinned upstream renderer defaults to three workers when the argument is omitted.
    args.push('--workers', String(Math.min(plafond, 3)));
  } else if (Number(args[position + 1]) > plafond) {
    args[position + 1] = String(plafond);
  }
  return args;
}
