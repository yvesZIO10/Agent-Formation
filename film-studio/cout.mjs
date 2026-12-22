// Le SDK (0.3.334) donne pour une session reprise le total depuis son ouverture, pas le prix de cette reprise :
// vérifié au jeton près le 22/12. Sans cette soustraction, le scénario est facturé une seconde fois avec le film.
/** Ce que ce passage a coûté : le total de la session, moins ce que les passages d'avant ont déjà fait payer. */
export function coutDuPassage(total, session, avant) {
  if (!Number.isFinite(total)) return null;
  const paye = avant?.session === session ? Number(avant.cout_total_usd ?? avant.cout_usd_estime) || 0 : 0;
  return total >= paye ? total - paye : total;
}
