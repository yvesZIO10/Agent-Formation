import { __ } from '../base/translate';

export function requestLine(request) {
    const run = request.run && request.run.status === 'running' ? request.run : null;
    const step = run?.step && run.total ? __(': step :step of :total', { step: run.step, total: run.total }) : '';
    const n = request.version ?? 1;
    const isCloud = request.execution_target === 'cloud';
    return {
        submitted: isCloud
            ? __('Cloud browser: exploring the task…')
            : __('Waiting for a workstation: the agent will explore the task.'),
        exploring: __('The agent explores the task') + (run?.step ? __(', step :step', { step: run.step }) : '') + '.',
        proposed: request.rehearsed
            ? __('Version :n of the scenario is ready to validate.', { n })
            : __('Version :n of the scenario is to correct.', { n }),
        rehearsal_queued: isCloud
            ? __('Cloud browser: rehearsing version :n…', { n })
            : __('Waiting for a workstation to rehearse version :n.', { n }),
        rehearsing: __('Rehearsal of version :n', { n }) + step + '.',
        validated: __('Version :n is validated. The recording starts on your click.', { n }),
        recording_queued: isCloud
            ? __('Cloud browser: preparing recording…')
            : __('Waiting for a workstation to record.'),
        retouch_queued: __('Waiting for the workstation that filmed it to retouch it.'),
        retouching: __('The workstation is retouching the video in OpenScreen.'),
        recording: __('Recording') + step + '.',
        needs_code: __('Paused: verification code required to continue.'),
        needs_decision: __('Paused: your decision is required to continue.'),
        completed: __('The tutorial is recorded.'),
        rejected: __('The scenario was rejected.'),
        failed: __('The request failed.'),
    }[request.status] || request.status;
}

/** A video sent to be turned into a lesson, ready, but whose documents are missing: what is there and what is not. */
export function missingDocumentsLine({ software, status, video }) {
    if (software !== 'ingested_video' || status !== 'completed' || video?.status !== 'ready' || video.progress) return null;
    if (video.render === 'failed') return 'Vidéo disponible. La génération des documents a échoué.';
    if (!video.guide_ready) return 'Vidéo disponible. Guide illustré indisponible.';
    return video.slides_ready ? null : 'Vidéo et guide disponibles. Présentation indisponible.';
}
