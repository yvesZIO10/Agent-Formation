import { __ } from '../base/translate';

/**
 * Qui décide des actions de l'agent.
 *
 * Trois modes, comme Codex, du plus prudent au plus permissif, pour que le
 * bouton du composeur les fasse défiler dans un sens qui se devine. Le mode
 * plan n'est pas dans cette liste : ce n'est pas une question d'autorisation
 * mais une façon de travailler, et il se bascule à part.
 *
 * Les identifiants sont ceux du serveur (AgentWork\Domain\AuthorizationMode) ;
 * le catalogue est lu à l'appel, jamais au chargement du module, parce que les
 * traductions arrivent après lui.
 */
export function agentModes() {
  return [
    { id: 'manual', label: __('Ask for my approval'), help: __('It asks you before each change.') },
    { id: 'auto', label: __('Decide for me'), help: __('An automatic review decides for you on sensitive actions, and hands control back to you if it refuses three times.') },
    { id: 'bypass', label: __('Full access'), help: __('It acts without asking and never interrupts you, not even for a question.') },
  ];
}

/** Le mode plan, gardé à part : c'est une façon de travailler. */
export const PLAN_MODE = 'plan';

export function agentModeLabel(id) {
  if (id === PLAN_MODE) {
    // « Plan » est traduit « Forfait » pour la facturation : ici, c'est une façon de travailler.
    return __('Schedule');
  }

  return agentModes().find(mode => mode.id === id)?.label
    // Un mode retiré de la liste garde une demande lisible.
    || (id === 'accept_edits' ? __('Accept changes') : __('Ask for my approval'));
}

/** Le suivant dans la liste, pour un bouton qui les fait défiler. */
export function nextAgentMode(id) {
  const modes = agentModes();
  const index = modes.findIndex(mode => mode.id === id);

  return modes[(index + 1) % modes.length].id;
}
