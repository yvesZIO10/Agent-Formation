import { useState } from 'react';
import { IconAlertTriangle as AlertTriangle, IconKey as KeyRound, IconPlayerPause as PauseCircle, IconPlayerPlay as Play } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog } from '../common';
import { api } from '../lib';
import { Button } from './button';
import { Input, Label } from './input';
import { Alert, Badge, Card } from './misc';

/**
 * Lot 11, PR 11.4 (C18): Interactive pause/resume card for `needs_code` and `needs_decision`
 * runs. Shared between `/app/workstations` and `/app/chat` so a creator can unblock or cancel
 * an agent in one gesture without leaving their workflow.
 */
export function PausedRequestCard({ item, workspace, onDone }) {
    const isCode = item.status === 'needs_code';
    const pause = item.pause || {};
    const options = Array.isArray(pause.options) ? pause.options : [];
    const [response, setResponse] = useState(options[0] || '');
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState(null);

    const resume = async (event) => {
        event.preventDefault();
        const trimmed = response.trim();
        if (!trimmed) {
            setError(isCode ? __('Enter the verification code to resume.') : __('Choose or type a decision to resume.'));
            return;
        }
        setBusy('resume');
        setError(null);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/training-requests/${item.id}/resume`, {
                action: 'resume',
                response: trimmed,
            });
            toast.success(__('Run resumed from the last validated step.'));
            await onDone?.();
        } catch (err) {
            setError(err?.message || __('Unable to resume this run.'));
        } finally {
            setBusy(null);
        }
    };

    const cancel = async () => {
        setBusy('cancel');
        setError(null);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/training-requests/${item.id}/resume`, {
                action: 'cancel',
            });
            toast.success(__('Paused run cancelled.'));
            await onDone?.();
        } catch (err) {
            setError(err?.message || __('Unable to cancel this run.'));
        } finally {
            setBusy(null);
        }
    };

    const stepText = pause.step_index !== null && pause.step_index !== undefined
        ? (pause.step_label
            ? __('Stopped at step :n: :label', { n: pause.step_index, label: pause.step_label })
            : __('Stopped at step :n', { n: pause.step_index }))
        : null;

    return (
        <Card className="min-w-0 border-[var(--ds-yellow)]/40 p-4" data-testid={`paused-request-${item.id}`}>
            <div className="grid min-w-0 gap-3">
                <div className="grid min-w-0 gap-1.5">
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <Badge variant="warning" className="gap-1">
                            {isCode ? <KeyRound className="size-3" aria-hidden /> : <PauseCircle className="size-3" aria-hidden />}
                            {isCode ? __('Verification code required') : __('Decision required')}
                        </Badge>
                        {stepText && <Badge variant="outline">{stepText}</Badge>}
                    </div>
                    <p className="line-clamp-2 text-sm font-semibold text-[var(--ds-text-primary)]">{item.title || item.prompt}</p>
                </div>

                {pause.prompt && (
                    <Alert variant="warning" className="min-w-0">
                        <AlertTriangle className="size-4 shrink-0" aria-hidden />
                        <div className="min-w-0 break-words text-sm">{pause.prompt}</div>
                    </Alert>
                )}

                {!isCode && options.length > 0 && (
                    <div className="flex flex-wrap gap-1.5" role="group" aria-label={__('Suggested choices')}>
                        {options.map((opt) => (
                            <Button
                                key={opt}
                                type="button"
                                size="sm"
                                variant={response === opt ? 'default' : 'outline'}
                                onClick={() => setResponse(opt)}
                            >
                                {opt}
                            </Button>
                        ))}
                    </div>
                )}

                <form className="grid min-w-0 gap-3 sm:flex sm:flex-wrap sm:items-end" onSubmit={resume}>
                    <div className="grid min-w-0 flex-1 gap-1.5">
                        <Label htmlFor={`pause-input-${item.id}`}>
                            {isCode ? __('Verification code') : __('Your decision')}
                        </Label>
                        <Input
                            id={`pause-input-${item.id}`}
                            type="text"
                            inputMode={isCode ? 'numeric' : 'text'}
                            autoComplete={isCode ? 'one-time-code' : 'off'}
                            value={response}
                            onChange={(e) => setResponse(e.target.value)}
                            placeholder={isCode ? '123456' : __('Type your instruction to resume…')}
                        />
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="submit" busy={busy === 'resume'} disabled={busy !== null}>
                            <Play className="size-3.5" aria-hidden />
                            {isCode ? __('Send code and resume') : __('Confirm decision and resume')}
                        </Button>
                        <ConfirmDialog
                            trigger={(
                                <Button type="button" variant="outline" className="text-[var(--ds-danger)]" disabled={busy !== null}>
                                    {__('Cancel run')}
                                </Button>
                            )}
                            title={__('Cancel this paused run?')}
                            description={__('The workstation will stop waiting and mark this execution as cancelled.')}
                            confirm={__('Cancel run')}
                            onConfirm={cancel}
                        />
                    </div>
                </form>

                {error && <p className="text-xs text-[var(--ds-danger)]">{error}</p>}
            </div>
        </Card>
    );
}
