'use strict';

/**
 * Shared vocabulary for watch states. The Veille application and the Work
 * Folder panel both read from here so the same watch never shows two different
 * labels, and so no raw technical value ever reaches the interface.
 */

export const WATCH_STATUS_LABELS = Object.freeze({
  active: 'Active',
  paused: 'Paused',
  archived: 'Archived',
});

export const WATCH_OPERATIONAL_STATUS_LABELS = Object.freeze({
  healthy: 'Healthy',
  overdue: 'Overdue',
  degraded: 'Degraded',
  error: 'Failing',
  paused: 'Paused',
  archived: 'Archived',
});

/**
 * Mirrors `Watch\Application\Services\WatchOperationalState`: archived, then
 * paused, then error, then degraded, then overdue, then healthy. The server
 * value is authoritative and only recomputed when it is missing.
 */
/**
 * The label to show. A watch degraded by a partial run (it delivered, some
 * sources were lost) reads « Partielle », not a generic degradation.
 */
export const watchOperationalLabel = (watch) => {
  const status = watchOperationalStatus(watch);
  if (status === 'degraded' && watch?.last_error?.code === 'partial_run') return 'Partial';
  return WATCH_OPERATIONAL_STATUS_LABELS[status] || 'Unknown status';
};

export const watchOperationalStatus = (watch) => {
  if (watch?.operational_status) return watch.operational_status;
  if (watch?.status === 'archived' || watch?.status === 'paused') return watch.status;
  if (watch?.health === 'error' || watch?.health === 'degraded') return watch.health;
  return watch?.overdue ? 'overdue' : 'healthy';
};
