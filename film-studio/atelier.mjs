// Le facteur de l'atelier : il prend le prochain film commandé à la plateforme, lance le réalisateur (produire.mjs),
// puis envoie le film au stockage et le dit à la plateforme. Un film à la fois par atelier ; plusieurs ateliers peuvent
// tourner sur le même /data (docker-compose.yml), dont certains gardés pour les scénarios (FILM_SCENARIOS_ONLY=1).
//
// Le facteur tourne en root, le réalisateur sous le compte `studio`, avec un environnement réduit : l'agent, qui a
// tous les droits dans son dossier, ne voit ni le jeton de la plateforme, ni les projets et les styles des autres
// entreprises (fermés à `studio` hors de leur propre film).
// ponytail: le conteneur garde le réseau de la plateforme ; un réseau à part avec un relais de sortie quand on passe en production.
import fs from 'node:fs';
import { pipeline } from 'node:stream/promises';
import { deposer } from './livraison.mjs';
import http from 'node:http';
import path from 'node:path';
import crypto from 'node:crypto';
import { execFile, spawn, spawnSync, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';

const PLATEFORME = process.env.PLATFORM_URL;
const JETON = process.env.FILM_STUDIO_TOKEN;
const DONNEES = process.env.FILM_DATA_DIR || '/data';
const MES_STYLES = '/home/studio/lemo-my-styles';
const TAILLE_MAX = 2 * 1024 ** 3;
const PORT_IMAGES = 8090;
const UUID = /^[0-9a-f-]{36}$/i;
const SCENARIOS_SEULS = process.env.FILM_SCENARIOS_ONLY === '1';
// Un atelier en vie touche la marque de son film toutes les 20 secondes : au-delà de ce délai, il est mort.
const SILENCE_MS = 90_000;
const EN_COURS = /^en-cours.*\.json$/;
const SOUS_STUDIO = ['--reuid=studio', '--regid=studio', '--init-groups'];
// La clé du réalisateur vient de la plateforme avec chaque film (Paramètres → Claude, la clé principale). Une clé
// posée dans .env.film est une clé à part pour l'atelier : elle passe devant.
const CLE_PROPRE = (process.env.ANTHROPIC_API_KEY || '').trim();
if (!PLATEFORME || !JETON) {
  console.error('✗ PLATFORM_URL et FILM_STUDIO_TOKEN sont attendus');
  process.exit(2);
}

const attendre = (s) => new Promise((r) => setTimeout(r, s * 1000));
const appel = (chemin, corps = {}) => fetch(`${PLATEFORME}/api/film-studio${chemin}`, {
  method: 'POST',
  headers: { Authorization: `Bearer ${JETON}`, 'Content-Type': 'application/json' },
  body: JSON.stringify(corps),
});

/** Marque ce film comme tenu par cet atelier, tant que la fonction rendue n'est pas appelée. */
export function tenir(tache, donnees = DONNEES) {
  const marque = path.join(donnees, `en-cours-${tache.id}.json`);
  fs.writeFileSync(marque, JSON.stringify(tache));
  const vie = setInterval(() => { try { fs.utimesSync(marque, new Date(), new Date()); } catch {} }, 20_000);
  return () => { clearInterval(vie); fs.rmSync(marque, { force: true }); };
}

/** Les films que d'autres ateliers tiennent, ou tenaient. */
const marques = (donnees) => fs.readdirSync(donnees).filter((nom) => EN_COURS.test(nom)).map((nom) => path.join(donnees, nom));

/**
 * Les films dont l'atelier s'est arrêté (redémarrage, panne), chacun pris par un seul des ateliers encore là : le
 * renommage ne réussit qu'une fois. Rendre deux fois un film le ferait fabriquer, et payer, deux fois.
 */
export function orphelins(donnees = DONNEES, maintenant = Date.now()) {
  return marques(donnees).flatMap((marque) => {
    try {
      if (maintenant - fs.statSync(marque).mtimeMs < SILENCE_MS) return [];
      const prise = path.join(donnees, `en-cours-${crypto.randomUUID()}.json`);
      fs.renameSync(marque, prise);
      fs.utimesSync(prise, new Date(maintenant), new Date(maintenant));
      return [prise];
    } catch { return []; }
  });
}

/** Rend ces films à la plateforme sans compter d'essai : ils sont repris aussitôt, dans leur session. */
async function rendreLesOrphelins() {
  for (const marque of orphelins()) {
    try {
      const { id, stage, attempt } = JSON.parse(fs.readFileSync(marque, 'utf8'));
      const interruption = stage === 'rgb'
        ? { stage, attempt, interrupted: true }
        : { reason: 'atelier redémarré', interrupted: true };
      const rendu = UUID.test(id) ? await appel(`/jobs/${id}/fail`, interruption) : null;
      if (!rendu || rendu.ok || rendu.status === 404) {
        fs.rmSync(marque, { force: true });
        if (rendu?.ok) console.log(`film ${id} interrompu : rendu à la plateforme pour être repris`);
      }
    } catch (e) {
      // Plateforme injoignable : la marque reste, et sera reprise après le même délai.
      console.error(`film interrompu non rendu : ${e.message}`);
    }
  }
}

/**
 * Le groupe système d'une entreprise : lui seul ouvre ses dossiers. Les agents de tous les ateliers ont le même
 * utilisateur (`studio`) et partagent /data : sans ce groupe, l'un lirait le film qu'un autre fabrique à côté.
 */
export const groupeDe = (entreprise) => 100_000 + crypto.createHash('sha256').update(entreprise).digest().readUInt32BE(0) % 2_000_000_000;

/** Ouvre ces dossiers à ce groupe seulement. Leur contenu est à `studio`, jamais les dossiers eux-mêmes. */
function reserver(groupe, dossiers) {
  for (const dossier of dossiers) {
    execFileSync('chown', [`root:${groupe}`, dossier]);
    execFileSync('chmod', ['770', dossier]);
  }
  execFileSync('find', [...dossiers, '-mindepth', '1', '!', '-user', 'studio', '-exec', 'chown', '-h', 'studio:studio', '{}', '+']);
}

/** Un fichier que l'agent nomme : seulement dans le dossier de son film, jamais ailleurs (pas même par un lien). */
export function dansLeDossier(dossier, chemin) {
  if (typeof chemin !== 'string' || chemin === '') return null;
  let vrai;
  try { vrai = fs.realpathSync(path.resolve(dossier, chemin)); } catch { return null; }
  return vrai.startsWith(fs.realpathSync(dossier) + path.sep) && fs.statSync(vrai).isFile() ? vrai : null;
}

/**
 * Le texte du scénario, dès qu'il est écrit : le TREATMENT.md que le réalisateur a écrit pendant cet essai (`depuis`),
 * dans le dossier du film ou celui de son projet. Celui d'un essai d'avant ne compte pas : le créateur l'a déjà lu.
 */
export function texteDuScenario(dossier, depuis) {
  let projets = [];
  try { projets = fs.readdirSync(dossier, { withFileTypes: true }).filter((d) => d.isDirectory()).map((d) => d.name); } catch {}
  const ecrits = ['', ...projets].map((nom) => dansLeDossier(dossier, path.join(nom, 'TREATMENT.md'))).filter(Boolean)
    .map((fichier) => ({ fichier, ...fs.statSync(fichier) })).filter((f) => f.mtimeMs >= depuis && f.size > 0 && f.size <= 200_000)
    .sort((a, b) => b.mtimeMs - a.mtimeMs);
  return ecrits.length ? fs.readFileSync(ecrits[0].fichier, 'utf8').slice(0, 39_000) : '';
}

/**
 * Le relais des images : le réalisateur n'a pas le jeton de la plateforme, donc son script (gen_image.py) demande ici,
 * sur la machine même, et le facteur demande à la plateforme pour le film en cours, et pour lui seul.
 */
function relaisImages(film) {
  return http.createServer((demande, reponse) => {
    const morceaux = [];
    demande.on('data', (m) => morceaux.push(m)).on('end', async () => {
      const repondre = (statut, corps) => reponse.writeHead(statut, { 'Content-Type': 'application/json' }).end(JSON.stringify(corps));
      if (demande.url === '/check') return repondre(200, {});
      if (demande.url !== '/image' || demande.method !== 'POST') return repondre(404, {});
      try {
        const recu = await fetch(`${PLATEFORME}/api/film-studio/jobs/${film}/image`, {
          method: 'POST',
          headers: { Authorization: `Bearer ${JETON}`, 'Content-Type': 'application/json' },
          body: Buffer.concat(morceaux),
        });
        repondre(recu.status, await recu.json().catch(() => ({})));
      } catch (e) {
        repondre(502, { message: e.message });
      }
    });
  }).listen(PORT_IMAGES, '127.0.0.1');
}

async function fabriquer(tache) {
  if (!UUID.test(tache.job) || !UUID.test(tache.workspace)) throw new Error('tâche mal formée');
  const cle = CLE_PROPRE || (typeof tache.api_key === 'string' ? tache.api_key.trim() : '');
  if (!cle) throw new Error("l'atelier n'a pas de clé pour travailler");
  if (tache.probe_url) {
    const test = await deposer(tache.probe_url, 'application/octet-stream', Buffer.alloc(0));
    if (!test.ok) throw new Error('Dépôt indisponible avant fabrication (' + test.status + ').');
  }
  const scenario = tache.stage === 'plan';
  const dossier = path.join(DONNEES, 'jobs', tache.job);
  const styles = path.join(DONNEES, 'styles', tache.workspace);
  fs.mkdirSync(dossier, { recursive: true });
  fs.mkdirSync(styles, { recursive: true });
  for (const reste of ['livraison.json', 'plan.json', 'avancement.json']) fs.rmSync(path.join(dossier, reste), { force: true });
  fs.writeFileSync(path.join(dossier, 'brief.md'), String(tache.brief || ''));
  if (tache.logo_url) {
    const logo = await fetch(tache.logo_url).catch(() => null);
    if (logo?.ok) fs.writeFileSync(path.join(dossier, 'logo.png'), Buffer.from(await logo.arrayBuffer()));
  }
  // Un film hybride : ce que le créateur a réuni pour ce film (captures de son produit, photos, plans), à montrer tel quel.
  const medias = path.join(dossier, 'medias');
  fs.rmSync(medias, { recursive: true, force: true });
  const recus = [];
  const sons = [];
  const references = [];
  for (const media of Array.isArray(tache.media) ? tache.media : []) {
    if (typeof media?.name !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9_.-]{0,80}$/.test(media.name)) continue;
    const reponse = await fetch(media.url).catch(() => null);
    if (!reponse?.ok || Number(reponse.headers.get('content-length') || 0) > 400 * 1024 ** 2) {
      console.error(`média ${media.name} non reçu (${reponse?.status ?? 'injoignable'})`);
      continue;
    }
    fs.mkdirSync(medias, { recursive: true });
    fs.writeFileSync(path.join(medias, media.name), Buffer.from(await reponse.arrayBuffer()));
    if (media.reference === true) {
      // Une vidéo à imiter : sa fiche (ce que le modèle de lecture vidéo a vu et entendu) part à côté d'elle.
      const fiche = typeof media.sheet_url === 'string' ? await fetch(media.sheet_url).catch(() => null) : null;
      if (fiche?.ok) fs.writeFileSync(path.join(medias, `${media.name}.reference.md`), await fiche.text());
      references.push(`- \`${media.name}\`${fiche?.ok ? ` : sa fiche est \`${media.name}.reference.md\`` : ''}`);
      continue;
    }
    (media.kind === 'audio' ? sons : recus).push(`- \`${media.name}\` : ${{ video: 'vidéo', audio: 'son' }[media.kind] ?? 'image'}`);
  }
  const lisezMoi = [
    recus.length && `Médias fournis par le créateur pour ce film : de vraies captures de son produit, des photos ou des plans.\nMontre-les tels qu'ils sont (cadrés, zoomés, annotés, animés), sans les redessiner.\n\n${recus.join('\n')}\n`,
    sons.length && `Sons fournis par le créateur : sauf si le brief leur donne un autre rôle, c'est la musique du film, à mixer sous la voix au lieu d'en composer une.\n\n${sons.join('\n')}\n`,
    references.length && `Vidéos de référence : le film s'en inspire, il ne les montre jamais.\nLis chaque fiche en entier, regarde la vidéo (images extraites avec ffmpeg), puis reprends-en le style, le rythme, le cadrage, les transitions et l'habillage sonore comme le brief le demande. N'en copie ni le texte, ni la marque, ni le logo.\n\n${references.join('\n')}\n`,
  ].filter(Boolean);
  if (lisezMoi.length) {
    fs.writeFileSync(path.join(medias, 'LISEZ-MOI.md'), lisezMoi.join('\n'));
  }
  // Un style que l'entreprise a supprimé : ses fichiers partent ici, avec sa ligne dans la liste que la bibliothèque lit.
  for (const supprime of Array.isArray(tache.deleted_styles) ? tache.deleted_styles : []) {
    if (typeof supprime !== 'string' || !/^[a-z0-9][a-z0-9-]{1,40}$/.test(supprime) || !fs.existsSync(path.join(styles, supprime))) continue;
    fs.rmSync(path.join(styles, supprime), { recursive: true, force: true });
    const liste = path.join(styles, 'README.md');
    if (fs.existsSync(liste)) {
      fs.writeFileSync(liste, fs.readFileSync(liste, 'utf8').split('\n').filter((ligne) => !new RegExp(`(^|[^a-z0-9-])${supprime}([^a-z0-9-]|$)`).test(ligne)).join('\n'));
    }
    console.log(`style ${supprime} supprimé pour cette entreprise`);
  }
  // Les styles déjà là avant ce film : celui qui apparaît pendant un travail de création de style est le style créé.
  const dossiersDeStyle = () => fs.readdirSync(styles, { withFileTypes: true }).filter((d) => d.isDirectory()).map((d) => d.name);
  const stylesAvant = dossiersDeStyle();
  // Les styles gardés par cette entreprise, là où la bibliothèque les cherche.
  fs.rmSync(MES_STYLES, { force: true });
  fs.symlinkSync(styles, MES_STYLES);
  // Un essai de cette même étape qui n'a pas abouti (atelier redémarré, panne, échec) a laissé sa marque et sa session :
  // l'essai suivant la continue, il ne refait pas ce qui est déjà payé.
  const marque = path.join(dossier, '.essai');
  const cetEssai = `${tache.id}:${tache.stage}:${tache.mode}`;
  let coupee = '';
  let dernier = '';
  try { coupee = fs.readFileSync(path.join(dossier, '.session'), 'utf8').trim(); } catch {}
  try { dernier = fs.readFileSync(marque, 'utf8').trim(); } catch {}
  const continuer = dernier === cetEssai && UUID.test(coupee);
  fs.writeFileSync(marque, cetEssai);
  const groupe = groupeDe(tache.workspace);
  const sousEntreprise = ['--reuid=studio', '--regid=studio', `--groups=studio,${groupe}`];
  reserver(groupe, [dossier, styles]);
  const images = relaisImages(tache.id);
  const lacher = tenir({ id: tache.id });
  const lire = (nom) => { try { return JSON.parse(fs.readFileSync(path.join(dossier, nom), 'utf8')); } catch { return null; } };
  let annule = false;
  let battement = null;
  const debut = Date.now();

  try {
    const code = await new Promise((fini) => {
      // Dans son propre groupe : une annulation l'arrête avec tout ce qu'il a lancé.
      const enfant = spawn('setpriv', [...sousEntreprise, 'node', '/opt/film-studio/produire.mjs'], {
        cwd: dossier,
        stdio: 'inherit',
        detached: true,
        env: {
          PATH: process.env.PATH, HOME: '/home/studio', LANG: 'C.UTF-8',
          ANTHROPIC_API_KEY: cle,
          LEMO_OPUSCAR_HOME: process.env.LEMO_OPUSCAR_HOME,
          FILM_JOB_DIR: dossier, CLAUDE_CONFIG_DIR: path.join(dossier, '.claude'),
          FILM_STAGE: scenario ? 'plan' : 'make', FILM_MODE: String(tache.mode || 'first'),
          FILM_NEW_STYLE: typeof tache.new_style === 'string' ? tache.new_style.slice(0, 60) : '',
          FILM_RESUME: continuer ? coupee : (tache.resume || ''),
          FILM_CONTINUE: continuer ? '1' : '',
          FILM_MODEL: process.env.FILM_MODEL || '', FILM_EFFORT: process.env.FILM_EFFORT || '',
          FILM_BUDGET_USD: process.env.FILM_BUDGET_USD || '15',
          FILM_MAX_WORKERS: process.env.FILM_MAX_WORKERS || '2',
          FILM_IMAGE_RELAY: `http://127.0.0.1:${PORT_IMAGES}`,
          // La mémoire de l'API vit 1 h au lieu de 5 min : la voix et les rendus durent plus, et chaque attente la faisait repayer en entier.
          ENABLE_PROMPT_CACHING_1H: '1',
          DISABLE_AUTOUPDATER: '1', CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC: '1',
          BASH_DEFAULT_TIMEOUT_MS: '1800000', BASH_MAX_TIMEOUT_MS: '3600000', CLAUDE_CODE_PRINT_BG_WAIT_CEILING_MS: '0',
        },
      }).on('exit', fini).on('error', () => fini(1));
      // Toutes les 20 secondes : où en est le réalisateur (avancement.json), dit à la plateforme pour le créateur.
      // C'est aussi le signe de vie de l'essai ; et un 404 veut dire que le créateur a annulé son film : on arrête.
      let dit = '';
      let texteDit = '';
      battement = setInterval(async () => {
        const ou = lire('avancement.json');
        const corps = ou && typeof ou.etape === 'string' ? { step: ou.etape, detail: String(ou.detail || '').slice(0, 160) } : {};
        // Une étape après « plan » : le texte est fini, il reste ses images. Le créateur le lit sans les attendre.
        const texte = scenario && corps.step && corps.step !== 'plan' ? texteDuScenario(dossier, debut) : '';
        if (texte && texte !== texteDit) corps.treatment = texte;
        const reponse = await appel(`/jobs/${tache.id}/progress`, corps).catch(() => null);
        if (reponse?.ok && corps.treatment) texteDit = texte;
        delete corps.treatment;
        if (reponse?.status === 404 && !annule) {
          annule = true;
          // Sous `studio` : root n'a pas le droit d'arrêter ses processus ici (cap_drop), et le film continuait, payé.
          spawnSync('setpriv', [...SOUS_STUDIO, 'sh', '-c', `kill -TERM -${enfant.pid}`], { stdio: 'ignore' });
        } else if (corps.step && JSON.stringify(corps) !== dit) {
          dit = JSON.stringify(corps);
          console.log(`  · ${corps.step} : ${corps.detail}`);
        }
      }, 20_000);
    });
    clearInterval(battement);
    if (annule) {
      console.log(`film ${tache.id} annulé par son créateur : arrêté`);
      return;
    }

    if (scenario) {
      const plan = lire('plan.json');
      const traitement = dansLeDossier(dossier, plan?.traitement);
      if (code !== 0 || !traitement) throw new Error("l'atelier n'a pas écrit de scénario");
      const envoyees = [];
      const noms = Object.keys(tache.plan_upload_urls || {});
      for (const image of (Array.isArray(plan.images) ? plan.images : []).map((i) => dansLeDossier(dossier, i)).filter(Boolean).slice(0, noms.length)) {
        // Toujours un PNG de 1920 de large au plus, quoi que le réalisateur ait rendu.
        const png = path.join('/tmp', `plan-${envoyees.length}.png`);
        try {
          execFileSync('setpriv', [...sousEntreprise, 'ffmpeg', '-loglevel', 'error', '-y', '-i', image, '-vf', "scale='min(1920,iw)':-2", '-frames:v', '1', png]);
          const nom = noms[envoyees.length];
          const envoi = await deposer(tache.plan_upload_urls[nom], 'image/png', fs.readFileSync(png));
          if (envoi.ok) envoyees.push(nom);
        } catch (e) {
          console.error(`image du scénario non envoyée : ${e.message.split('\n')[0]}`);
        }
      }
      const ecrit = { treatment: fs.readFileSync(traitement, 'utf8').slice(0, 39_000), images: envoyees, bilan: lire('bilan.json') || {} };
      // Comme pour un film : une plateforme qui redémarre à cet instant ne doit pas faire perdre le scénario.
      let recu = null;
      for (let essai = 1; essai <= 10 && !recu?.ok; essai++) {
        recu = await appel(`/jobs/${tache.id}/plan`, ecrit).catch(() => null);
        if (recu && recu.status >= 400 && recu.status < 500) break;
        if (!recu?.ok) await attendre(30);
      }
      if (!recu?.ok) throw new Error(`la plateforme a refusé le scénario (${recu?.status ?? 'injoignable'})`);
      fs.rmSync(marque, { force: true });
      console.log(`✓ scénario du film ${tache.id} écrit (${envoyees.length} image${envoyees.length > 1 ? 's' : ''})`);
      return;
    }

    const livraison = lire('livraison.json');
    const film = dansLeDossier(dossier, livraison?.film);
    if (code !== 0 || !film) throw new Error(String(livraison?.echec || "l'atelier n'a pas livré de film").slice(0, 280));
    const octets = fs.statSync(film).size;
    if (octets > TAILLE_MAX) throw new Error('le film dépasse 2 Go');
    const duree = Number(execFileSync('setpriv', [...sousEntreprise, 'ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', film], { encoding: 'utf8' }));
    const contenu = fs.readFileSync(film);
    const envoi = await deposer(tache.upload_url, 'video/mp4', contenu);
    if (!envoi.ok) throw new Error(`le stockage a refusé le film (${envoi.status})`);
    // Le même fichier, à télécharger tel quel (bouton Exporter, paquet SCORM). Sans lui le film se lit quand même.
    if (tache.download_upload_url) {
      const copie = await deposer(tache.download_upload_url, 'video/mp4', contenu).catch(() => null);
      if (!copie?.ok) console.error(`le fichier à télécharger n'a pas été envoyé (${copie?.status ?? 'injoignable'})`);
    }
    const srt = dansLeDossier(dossier, livraison.sous_titres);
    // Le style gardé par ce travail : le dossier apparu chez l'entreprise, que le réalisateur l'ait signalé ou non.
    const apparus = dossiersDeStyle().filter((nom) => !stylesAvant.includes(nom));
    const annonce = typeof livraison.style?.slug === 'string' ? livraison.style.slug : '';
    const styleCree = !tache.new_style ? null : apparus.includes(annonce) ? annonce : apparus.length === 1 ? apparus[0] : null;
    if (tache.new_style && !styleCree) console.error(`style « ${tache.new_style} » : aucun dossier de style n'est apparu (${apparus.length} nouveaux)`);
    const livre = {
      size: octets,
      sha256: crypto.createHash('sha256').update(contenu).digest('hex'),
      duration_ms: Math.round(duree * 1000),
      subtitles: srt && fs.statSync(srt).size <= 200_000 ? fs.readFileSync(srt, 'utf8') : '',
      bilan: lire('bilan.json') || {},
      // Le style que ce film a servi à créer, gardé du côté de l'atelier : la plateforme le propose à son créateur.
      style: styleCree ? { slug: styleCree } : null,
    };
    // Des heures de travail tiennent à cet appel : une plateforme qui redémarre à cet instant ne doit pas les perdre.
    let recu = null;
    for (let essai = 1; essai <= 10 && !recu?.ok; essai++) {
      recu = await appel(`/jobs/${tache.id}/complete`, livre).catch(() => null);
      if (recu && recu.status >= 400 && recu.status < 500) break;
      if (!recu?.ok) await attendre(30);
    }
    if (!recu?.ok) throw new Error(`la plateforme a refusé le film (${recu?.status ?? 'injoignable'})`);
    fs.rmSync(marque, { force: true });
    console.log(`✓ film ${tache.id} livré (${Math.round(octets / 1e6)} Mo, ${Math.round(duree)} s)`);
  } finally {
    clearInterval(battement);
    images.close();
    lacher();
    // Rien du réalisateur ne survit à son film : ni rendu en arrière-plan, ni navigateur oublié.
    spawnSync('setpriv', [...SOUS_STUDIO, 'sh', '-c', 'kill -KILL -1'], { stdio: 'ignore' });
    spawn('find', ['/tmp', '-mindepth', '1', '-user', 'studio', '-delete'], { stdio: 'ignore' });
  }
}

// Export indépendant, sans agent ni clé de modèle. Aucune mutation du projet ou du MP4.
async function exporterCouleurs(tache) {
  const dir = fs.mkdtempSync('/tmp/film-rvb-');
  const source = path.join(dir, 'source.mp4');
  const copie = path.join(dir, 'film.webm');
  const lacher = tenir({ id: tache.id, stage: 'rgb', attempt: tache.attempt });
  try {
    const entree = await fetch(tache.source_url, { redirect: 'error', signal: AbortSignal.timeout(600_000) });
    const taille = Number(entree.headers.get('content-length'));
    if (!entree.ok || !Number.isSafeInteger(taille) || taille < 1 || taille > TAILLE_MAX) throw new Error('Film source absent ou trop grand.');
    await pipeline(entree.body, fs.createWriteStream(source, { flags: 'wx' }));
    if (fs.statSync(source).size !== taille) throw new Error('Film source incomplet.');
    execFileSync('chown', ['-R', 'studio:studio', dir]);
    // Sans bloquer : la marque de ce film doit rester touchée pendant l'encodage.
    const { stdout } = await promisify(execFile)('setpriv', [...SOUS_STUDIO, 'node', '/opt/film-studio/couleurs.mjs', source, copie, ...tache.palette], {
      encoding: 'utf8', timeout: 2400_000, cwd: dir, env: { PATH: process.env.PATH },
    });
    const info = JSON.parse(stdout);
    if (!fs.lstatSync(copie).isFile() || info.bytes < 1 || info.bytes > TAILLE_MAX) throw new Error('Export RVB non valide.');
    const envoi = await deposer(tache.upload_url, 'video/webm', await fs.openAsBlob(copie));
    if (!envoi.ok) throw new Error('Dépôt de la copie RVB impossible.');
    for (let n = 0; n < 3; n++) {
      const recu = await appel(`/jobs/${tache.id}/complete`, { ...info, stage: 'rgb', attempt: tache.attempt }).catch(() => null);
      if (recu?.ok || recu?.status === 404) return;
      await attendre(3);
    }
    throw new Error('Export RVB non confirmé.');
  } finally {
    lacher();
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

if (process.argv[1] === new URL(import.meta.url).pathname) {
  console.log(`atelier de films : à l'écoute de ${PLATEFORME}${SCENARIOS_SEULS ? ', scénarios seulement' : ''}`);
  // Des films étaient tenus : attendre de savoir lesquels ne le sont plus, pour les reprendre avant d'en prendre un autre.
  if (marques(DONNEES).length) await attendre(SILENCE_MS / 1000);
  for (;;) {
    let tache = null;
    await rendreLesOrphelins();
    try {
      const reponse = await appel('/jobs/next', { own_key: CLE_PROPRE !== '', rgb: !SCENARIOS_SEULS, scenarios_only: SCENARIOS_SEULS });
      if (reponse.status === 200) tache = await reponse.json();
      else if (reponse.status !== 204) console.error(`la plateforme répond ${reponse.status}`);
    } catch (e) {
      console.error(`plateforme injoignable : ${e.message}`);
    }
    if (!tache) { await attendre(15); continue; }
    console.log(`→ film ${tache.id} (essai ${tache.attempt}, ${{ plan: 'scénario', make: 'fabrication' }[tache.stage] || tache.stage}${tache.mode && tache.mode !== 'first' ? ` · ${tache.mode}` : ''})`);
    try {
      if (tache.stage === 'rgb') await exporterCouleurs(tache);
      else await fabriquer(tache);
    } catch (e) {
      if (tache.stage === 'rgb') {
        console.error(`Échec de la copie RVB du film ${tache.id} (${e.code || e.name})`);
        await appel(`/jobs/${tache.id}/fail`, { stage: 'rgb', attempt: tache.attempt }).catch(() => {});
        continue;
      }
      console.error(`✗ film ${tache.id} : ${e.message}`);
      await appel(`/jobs/${tache.id}/fail`, { reason: e.message }).catch(() => {});
    }
  }
}
