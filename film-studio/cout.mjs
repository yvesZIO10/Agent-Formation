// Le SDK (0.3.334) donne pour une session reprise le total depuis son ouverture, pas le prix de cette reprise :
// vérifié au jeton près le 22/12. Sans cette soustraction, le scénario est facturé une seconde fois avec le film.
/** Ce que ce passage a coûté : le total de la session, moins ce que les passages d'avant ont déjà fait payer. */
export function coutDuPassage(total, session, avant) {
  if (!Number.isFinite(total)) return null;
  const paye = avant?.session === session ? Number(avant.cout_total_usd ?? avant.cout_usd_estime) || 0 : 0;
  return total >= paye ? total - paye : total;
}

// Le SDK 0.3.334 ne connaît pas ces modèles (`costBasis: "unknown"`) et les compte au tarif d'Opus : tant de fois leur vrai prix,
// en entrée, en sortie et en cache. Vérifié le 27/12 sur les jetons d'un scénario : 2,38 $ dits, 1,19 $ réels.
// À retirer quand le SDK les connaît : le coût se corrige alors seul (`costBasis: "list"`), le plafond non.
const FOIS_TROP = { 'claude-sonnet-5-6': 2 };

/** Le plafond à donner au SDK pour qu'il coupe au vrai prix voulu. */
export const plafondPourSdk = (plafond, modele) => plafond * (FOIS_TROP[modele] ?? 1);

/** Le vrai total de la session : celui du SDK, moins ce qu'il compte en trop pour les modèles qu'il ne connaît pas. */
export function coutReel(total, modeles) {
  if (!Number.isFinite(total)) return total;
  return Object.entries(modeles || {}).reduce((somme, [modele, u]) =>
    u?.costBasis === 'unknown' && FOIS_TROP[modele] ? somme - u.costUSD * (1 - 1 / FOIS_TROP[modele]) : somme, total);
}

/** Le modèle de la qualité choisie par le créateur : « Standard » a le sien ; « Avancé », et un film d'avant ce choix, gardent celui de l'atelier. */
export const modeleDe = (qualite, env = process.env) => (qualite === 'standard' ? env.FILM_MODEL_STANDARD || 'claude-sonnet-5-6' : env.FILM_MODEL || '');
