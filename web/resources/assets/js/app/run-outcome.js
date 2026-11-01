import { __ } from '../base/translate.js';

/**
 * What an unattended run really gave, as `MissionTriggers::result()` names it:
 * the routine history and the admin test bench read the same words.
 */
export const runOutcomeLabel = (run) => ({
  delivered: __('Delivered'),
  answered: __('Done, no file'),
  not_done: __('Not done'),
  delivered_budget: __('Delivered · cap reached'),
  budget: __('Stopped at the cap'),
  failed: __('Unsuccessful'),
  cancelled: __('Stopped'),
  running: __('In progress'),
}[run?.outcome] || __('Unknown status'));

export const runOutcomeClass = (run) => ({
  delivered: 'badge-success',
  delivered_budget: 'badge-success',
  not_done: 'badge-failure',
  failed: 'badge-failure',
  budget: 'badge-alert',
}[run?.outcome] || '');
