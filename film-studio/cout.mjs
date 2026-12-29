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

/** Ce que ces jetons coûtent aux prix de la plateforme, en dollars par million. L'atelier garde sa mémoire une heure : l'écrire coûte deux fois l'entrée. */
const auxJetons = (u, p) =>
  ((u.inputTokens || 0) * p.input + (u.outputTokens || 0) * p.output + (u.cacheReadInputTokens || 0) * p.cache_read
    + (u.cacheCreationInputTokens || 0) * p.input * 2) / 1e6;

/**
 * Le vrai total de la session : un modèle que le SDK ne connaît pas est recompté à ses jetons, aux prix de la plateforme.
 * `prix` est celui du modèle réglé au back-office ; les autres, et un film sans prix, gardent le compte du SDK corrigé.
 */
export function coutReel(total, modeles, prix = null, regle = '') {
  if (!Number.isFinite(total)) return total;
  return Object.entries(modeles || {}).reduce((somme, [modele, u]) => {
    if (u?.costBasis !== 'unknown') return somme;
    if (prix && modele === regle && u.outputTokens) return somme - u.costUSD + auxJetons(u, prix);
    return FOIS_TROP[modele] ? somme - u.costUSD * (1 - 1 / FOIS_TROP[modele]) : somme;
  }, total);
}
