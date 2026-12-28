// Le lanceur : il allume un atelier (atelier.mjs) par film qui attend, dans un conteneur neuf qui s'arrête une fois ce
// film rendu. Sans film, rien ne tourne que lui. FILM_STUDIOS_MAX dit combien la machine peut en porter à la fois.
//
// Lui seul tient la prise de Docker (docker-compose.yml) : ni les ateliers, ni l'agent qui fabrique le film ne la
// reçoivent. Un atelier est la copie exacte de son conteneur (image, réseau, limites, droits), sans cette prise.
// Un atelier survit au redémarrage du lanceur : mettre à jour la plateforme ne coupe plus un film.
// ponytail: une seule machine ; ailleurs, `allumer` et `lesAteliers` appellent l'hébergeur au lieu de Docker, et /data devient un disque partagé.
import http from 'node:http';
import os from 'node:os';
import { appel, attendre, CLE_PROPRE, rendreLesOrphelins } from './atelier.mjs';

const PRISE = '/var/run/docker.sock';
const MARQUE = 'demobox.film';
const MAX = Math.max(1, Number.parseInt(process.env.FILM_STUDIOS_MAX || '1', 10) || 1);
// Le temps qu'un atelier allumé prenne son film : d'ici là, ce film est encore compté comme en attente.
const DEMARRAGE_S = 20;
// Les ateliers finis gardés pour lire leur journal (docker logs), les plus récents.
const GARDES = 20;

/** Combien d'ateliers allumer : un par film qui attend, moins ceux qui viennent de s'allumer pour lui, sans dépasser la machine. */
export const aAllumer = (films, ateliers, max, maintenant = Date.now() / 1000) => {
  const allumes = ateliers.filter((a) => a.State === 'running' || a.State === 'created');
  const enRoute = allumes.filter((a) => maintenant - a.Created < DEMARRAGE_S).length;
  return Math.max(0, Math.min(films - enRoute, max - allumes.length));
};

/** Le conteneur d'un atelier, copié de celui du lanceur : tout, sauf la prise de Docker et ce qui le rend permanent. */
export function copie(moi) {
  const { Binds, Mounts, ...hote } = moi.HostConfig;
  return {
    Image: moi.Image,
    Env: moi.Config.Env,
    Cmd: ['node', '/opt/film-studio/atelier.mjs'],
    // Le nom de l'installation : deux sur une même machine ne comptent pas leurs ateliers ensemble.
    Labels: { [MARQUE]: moi.Config.Labels?.['com.docker.compose.project'] || '1' },
    HostConfig: {
      ...hote,
      Binds: (Binds || []).filter((b) => !b.includes('docker.sock')),
      Mounts: (Mounts || []).filter((m) => !`${m.Source}${m.Target}`.includes('docker.sock')),
      RestartPolicy: { Name: 'no' },
    },
  };
}

const docker = (methode, chemin, corps) => new Promise((ok, ko) => {
  const demande = http.request({ socketPath: PRISE, method: methode, path: chemin, headers: { 'Content-Type': 'application/json' }, timeout: 60_000 }, (reponse) => {
    const morceaux = [];
    reponse.on('data', (m) => morceaux.push(m)).on('error', ko).on('end', () => {
      const texte = Buffer.concat(morceaux).toString();
      if (reponse.statusCode >= 400) return ko(new Error(`Docker répond ${reponse.statusCode} : ${texte.slice(0, 200)}`));
      try { ok(texte ? JSON.parse(texte) : null); } catch (e) { ko(e); }
    });
  });
  demande.on('timeout', () => demande.destroy(new Error('Docker ne répond pas'))).on('error', ko);
  demande.end(corps ? JSON.stringify(corps) : undefined);
});

const lesAteliers = (modele) => docker('GET', `/containers/json?all=1&filters=${encodeURIComponent(JSON.stringify({ label: [`${MARQUE}=${modele.Labels[MARQUE]}`] }))}`);

async function allumer(modele) {
  const { Id } = await docker('POST', `/containers/create?name=demobox_film_${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`, modele);
  await docker('POST', `/containers/${Id}/start`);
  console.log(`atelier ${Id.slice(0, 12)} allumé`);
}

if (process.argv[1] === new URL(import.meta.url).pathname) {
  const modele = copie(await docker('GET', `/containers/${os.hostname()}/json`));
  console.log(`lanceur de films : un atelier par film, ${MAX} à la fois au plus`);
  let dit = '';
  for (;;) {
    try {
      // Les films d'un atelier arrêté net (panne, mémoire) sont rendus d'abord : ils comptent parmi ceux qui attendent.
      await rendreLesOrphelins();
      const reponse = await appel('/jobs/waiting', { own_key: CLE_PROPRE !== '' });
      if (!reponse.ok) throw new Error(`la plateforme répond ${reponse.status}`);
      const { films } = await reponse.json();
      const ateliers = await lesAteliers(modele);
      for (let n = aAllumer(films, ateliers, MAX); n > 0; n--) await allumer(modele);
      const finis = ateliers.filter((a) => a.State === 'exited' || a.State === 'dead').sort((a, b) => b.Created - a.Created);
      for (const fini of finis.slice(GARDES)) await docker('DELETE', `/containers/${fini.Id}?v=1`);
      dit = '';
    } catch (e) {
      // Une fois par panne, pas toutes les 5 secondes.
      if (e.message !== dit) console.error(`lanceur : ${dit = e.message}`);
    }
    await attendre(5);
  }
}
