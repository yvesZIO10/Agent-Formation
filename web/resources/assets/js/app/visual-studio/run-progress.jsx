import React from 'react';
import { countRunProgress } from './run-progress.js';

export default function FlowRunProgress({ progress, strings: S }) {
    const counts = countRunProgress(progress.statuses);
    const total = Object.keys(progress.statuses).length;
    return (
        <section className="avs-run-progress" aria-label={S.flowProgress}>
            <div className="avs-run-progress-summary" role="status" aria-live="polite" aria-atomic="true">
                <strong>{S.flowWave} {progress.wave} / {progress.waves}</strong>
                <span className="badge">{counts.completed} {S.flowCompleted}</span>
                <span className="badge">{counts.running} {S.flowRunning}</span>
                <span className="badge">{counts.failed} {S.flowFailed}</span>
                <span>{counts.queued} {S.flowQueued}</span>
            </div>
            <progress aria-label={S.flowProgress} max={total || 1} value={counts.completed + counts.failed} />
        </section>
    );
}
