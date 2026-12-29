// Un brief entre (brief.md), un film sort (<nom>/ et livraison.json), dans le dossier de la tâche.
// En deux temps (FILM_STAGE) : `plan` écrit le scénario et s'arrête (plan.json), pour que le créateur le relise ;
// `make` fabrique le film. FILM_MODE dit ce que la session reprise doit faire : revise, produce ou retouch.
// Le journal complet de la session va dans session.jsonl ; le bilan (coût, jetons, durée) dans bilan.json.
// L'agent est le moteur de Claude Code, pris comme bibliothèque : même prompt système, mêmes outils, même skill.
import fs from 'node:fs';
import path from 'node:path';
import { query } from '@anthropic-ai/claude-agent-sdk';
import { plafondRendu } from './concurrence.mjs';
import { coutDuPassage, coutReel, plafondPourSdk } from './cout.mjs';

const JOB = process.env.FILM_JOB_DIR || '/job';
const LIB = process.env.LEMO_OPUSCAR_HOME || '/opt/lemo-opuscar';
const SKILL = 'lemo-opuscar:lemo-opuscar';
const finir = (code, message) => { console.error(message); process.exit(code); };

const fichierBrief = path.join(JOB, 'brief.md');
const brief = fs.existsSync(fichierBrief) ? fs.readFileSync(fichierBrief, 'utf8').trim() : '';
if (!process.env.ANTHROPIC_API_KEY) finir(2, "✗ ANTHROPIC_API_KEY n'est pas posée");
const plafond = Number(process.env.FILM_BUDGET_USD || 0);
const prix = process.env.FILM_PRICES ? JSON.parse(process.env.FILM_PRICES) : null;
// FILM_ESSAI=1 : s'arrête dès que la session est ouverte, pour vérifier que la skill est chargée sans rien dépenser.
const essai = process.env.FILM_ESSAI === '1';
// FILM_RESUME : la session d'un film déjà livré dans ce dossier. Le brief dit alors seulement ce qui change.
const reprise = process.env.FILM_RESUME || '';
// FILM_CONTINUE=1 : la session reprise n'avait pas fini (atelier redémarré, essai coupé) : elle continue, sans rien redemander.
const suite = process.env.FILM_CONTINUE === '1';
const etape = process.env.FILM_STAGE === 'plan' ? 'plan' : 'make';
const mode = process.env.FILM_MODE || 'first';
// Seule la fabrication d'un scénario validé n'a rien à lire : tout est déjà dans la session.
if (!brief && !(reprise && (suite || mode === 'produce'))) finir(2, '✗ brief.md manque ou est vide');
const REGLE_ETAPE = etape === 'plan'
  ? "- **Cette session s'arrête au scénario.** Écris `TREATMENT.md` en français, pour un créateur qui n'est pas technicien : le titre, la durée, le style, "
    + "puis le déroulé plan par plan (ce qu'on voit, et ce que dit la voix, mot pour mot), et à la fin les choix que tu as faits à sa place. "
    + "Rends ensuite une à trois images fixes qui montrent le style et les personnages (PNG). "
    + 'Écris alors `/job/plan.json` : `{"traitement": "<chemin absolu de TREATMENT.md>", "images": ["<chemin absolu>", …]}` et arrête-toi là : '
    + "n'enregistre pas la voix, ne compose pas la musique, ne rends pas le film. Le créateur relira, puis validera ou demandera des changements."
  : "- Le scénario est validé par le créateur, ou n'est pas demandé : suis-le et va jusqu'au film fini, sans t'arrêter pour attendre un accord.";
// FILM_NEW_STYLE : ce travail crée un style propre à l'entreprise (MY-STYLES.md de la bibliothèque), en deux temps lui aussi.
const nouveauStyle = (process.env.FILM_NEW_STYLE || '').replace(/[`"\\\n]/g, ' ').trim();
const REGLE_STYLE = !nouveauStyle ? '' : etape === 'plan'
  ? `\n- **Ce travail crée un style propre à l'entreprise, nommé « ${nouveauStyle} »**, en suivant \`MY-STYLES.md\`. Le brief vaut réponse à tout l'entretien du §2 : décide chaque section toi-même et note chaque choix dans \`CHANGES.md\`. `
    + "Rends l'image de style (`styleframe.jpg`, et `styleframe-vs-base.jpg` si tu pars d'un style de la bibliothèque) : ce sont les images de `plan.json`. "
    + "Dans `TREATMENT.md`, pour le créateur : ce qu'est le style (matière, couleurs, typographie, mouvement, son), ce qui change par rapport à sa base, et le court film de démonstration prévu (20 secondes au plus). Puis arrête-toi, comme pour un scénario."
  : `\n- **Le créateur a validé l'image du style « ${nouveauStyle} ».** Fais le court film de démonstration (c'est le film à livrer), puis garde le style sans rien demander (§6 de \`MY-STYLES.md\`, premier choix) : copie \`style/\` dans \`~/lemo-my-styles/<slug>/\` et ajoute sa ligne au \`README.md\` de ce dossier. `
    + 'Dans `/job/livraison.json`, ajoute `"style": {"slug": "<slug>"}`.';
const BUT = etape === 'plan' ? `jusqu'au scénario (${JOB}/plan.json), puis arrête-toi` : `jusqu'à la livraison (${JOB}/livraison.json)`;
const regles = fs.readFileSync(new URL('./SANS-ECRAN.md', import.meta.url), 'utf8').replace('{etape}', REGLE_ETAPE + REGLE_STYLE).replaceAll('/job', JOB)
  .replaceAll('{workers}', String(plafondRendu()));

// Ce que les passages d'avant ont fait payer : bilan.json, gardé à part parce qu'un passage coupé le vide.
const fichierCompteur = path.join(JOB, '.compteur.json');
const avant = [fichierCompteur, path.join(JOB, 'bilan.json')].map((f) => { try { return JSON.parse(fs.readFileSync(f, 'utf8')); } catch { return null; } }).find(Boolean);

const journal = fs.createWriteStream(path.join(JOB, 'session.jsonl'));
const arret = new AbortController();
let bilan = null;

try {
  for await (const m of query({
    prompt: reprise && suite
      ? `Ta session a été interrompue : l'atelier a redémarré, les commandes en cours ont été coupées et les processus d'arrière-plan n'existent plus. Regarde où en est le dossier ${JOB}, reprends où tu en étais sans refaire ce qui est déjà bon, et va ${BUT}.`
      : reprise && mode === 'revise'
      ? `Le créateur a relu le scénario et demande ces changements :\n\n${brief}\n\nMets à jour TREATMENT.md et, si le changement se voit, les images du style ; récris ${JOB}/plan.json, puis arrête-toi.`
      : reprise && mode === 'produce' && brief
      ? `Le créateur a corrigé le scénario à la main, puis l'a validé. Son texte, ci-dessous, fait foi : remplace le contenu de TREATMENT.md par ce texte, mot pour mot, puis fabrique le film tel qu'il l'écrit, jusqu'à la livraison (${JOB}/livraison.json).\n\n${brief}`
      : reprise && mode === 'produce'
      ? `Le créateur a validé le scénario. Fabrique maintenant le film tel que TREATMENT.md l'écrit, jusqu'à la livraison (${JOB}/livraison.json).`
      : reprise
      ? `Retouche du film de ce projet. Change seulement ce qui suit, refais le rendu et le mixage, puis récris ${JOB}/livraison.json.

${brief}`
      : `/${SKILL} ${brief}`,
    options: {
      cwd: JOB,
      abortController: arret,
      model: process.env.FILM_MODEL || 'sonnet',
      effort: process.env.FILM_EFFORT || 'high',
      plugins: [{ type: 'local', path: path.join(LIB, 'plugin') }],
      systemPrompt: {
        type: 'preset',
        preset: 'claude_code',
        append: regles,
      },
      settingSources: [],
      ...(reprise ? { resume: reprise } : {}),
      // Le conteneur est le bac à sable : jetable, hors du réseau de la plateforme, sans autre secret que la clé.
      permissionMode: 'bypassPermissions',
      allowDangerouslySkipPermissions: true,
      disallowedTools: ['AskUserQuestion'],
      ...(plafond > 0 ? { maxBudgetUsd: plafondPourSdk(plafond, process.env.FILM_MODEL) } : {}),
    },
  })) {
    journal.write(JSON.stringify(m) + '\n');
    if (m.type === 'system' && m.subtype === 'init') {
      const commandes = (m.slash_commands || []).map(String);
      // Sans la skill, le brief serait lu comme un simple message et l'agent improviserait : on arrête avant de dépenser.
      if (!commandes.includes(SKILL)) finir(3, `✗ la skill ${SKILL} n'est pas chargée (commandes : ${commandes.join(', ')})`);
      console.log(`session ${m.session_id} · modèle ${m.model} · skill ${SKILL} chargée${reprise ? ' · reprise' : ''}`);
      // Gardée dès l'ouverture : si l'essai est coupé, le suivant reprend cette session au lieu de repartir de zéro.
      if (!essai) fs.writeFileSync(path.join(JOB, '.session'), m.session_id);
      if (essai) { arret.abort(); break; }
    }
    if (m.type === 'assistant') {
      for (const bloc of m.message?.content || []) {
        if (bloc.type === 'text' && bloc.text.trim()) console.log(bloc.text.trim().split('\n')[0].slice(0, 200));
      }
    }
    if (m.type === 'result') {
      const total = coutReel(m.total_cost_usd, m.modelUsage, prix, process.env.FILM_MODEL);
      bilan = {
        etat: m.subtype, erreur: m.is_error, session: m.session_id, duree_ms: m.duration_ms,
        tours: m.num_turns, cout_usd_estime: coutDuPassage(total, m.session_id, avant), cout_total_usd: total, modeles: m.modelUsage,
      };
    }
  }
} catch (e) {
  if (!essai) finir(1, `✗ la session s'est arrêtée : ${String(e?.message || e).split('\n')[0]}`);
}
if (essai) process.exit(0);

fs.writeFileSync(path.join(JOB, 'bilan.json'), JSON.stringify(bilan, null, 2));
if (bilan) fs.writeFileSync(fichierCompteur, JSON.stringify({ session: bilan.session, cout_total_usd: bilan.cout_total_usd }));
console.log(bilan ? `bilan : ${bilan.etat}, ${Math.round(bilan.duree_ms / 60000)} min, environ ${bilan.cout_usd_estime?.toFixed(2)} $` : 'aucun bilan');

// Le scénario est écrit = plan.json nomme un traitement qui existe vraiment.
if (etape === 'plan') {
  let plan = null;
  try { plan = JSON.parse(fs.readFileSync(path.join(JOB, 'plan.json'), 'utf8')); } catch {}
  if (!plan?.traitement || !fs.existsSync(plan.traitement)) finir(1, '✗ pas de scénario écrit');
  console.log(`scénario : ${plan.traitement}`);
  process.exit(0);
}

// Livré = livraison.json nomme un film qui existe vraiment.
let livraison = null;
try { livraison = JSON.parse(fs.readFileSync(path.join(JOB, 'livraison.json'), 'utf8')); } catch {}
if (!livraison?.film || !fs.existsSync(livraison.film)) finir(1, `✗ pas de film livré${livraison?.echec ? ` : ${livraison.echec}` : ''}`);
console.log(`film : ${livraison.film}`);
