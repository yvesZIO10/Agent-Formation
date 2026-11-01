// Ignore late results from a cancelled or replaced run.
export function updateRunProgress(current, sessionId, patch) {
    if (!current || current.sessionId !== sessionId) return current;
    return { ...current, ...patch, statuses: patch.nodeId
        ? { ...current.statuses, [patch.nodeId]: patch.status }
        : current.statuses };
}

export function countRunProgress(statuses) {
    const counts = { completed: 0, running: 0, failed: 0, queued: 0 };
    Object.values(statuses).forEach((status) => {
        if (status in counts) counts[status]++;
    });
    return counts;
}
