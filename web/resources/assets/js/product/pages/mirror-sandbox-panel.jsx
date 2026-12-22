import { useCallback, useEffect, useRef, useState } from 'react';
import { IconArrowLeft as ArrowLeft, IconCircleCheck as CheckCircle2, IconClock as Clock, IconCornerDownLeft as CornerDownLeft, IconBackspace as Delete, IconWorld as Globe, IconPlayerPlay as Play, IconShieldCheck as ShieldCheck, IconSquare as Square } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Alert, Badge, Card, Progress } from '../ui/misc';
import { Tooltip } from '../ui/tooltip';

function formatClock(totalSeconds) {
    const clamped = Math.max(0, Math.floor(totalSeconds || 0));
    const min = Math.floor(clamped / 60);
    const sec = clamped % 60;
    return `${String(min).padStart(2, '0')}:${String(sec).padStart(2, '0')}`;
}

/**
 * Lot 13, PR 13.3: DemoBox Mirror Niveau 2 live ephemeral browser sandbox.
 * Streams the learner's isolated 1280×720 Chromium session with a visible 10-minute
 * countdown, guarded interactions, and hybrid DOM + vision step verification.
 */
export function MirrorSandboxPanel({ base, courseId, lessonId, maxSeconds = 600, onCompleted, onExit }) {
    const [session, setSession] = useState(null);
    const [starting, setStarting] = useState(false);
    const [acting, setActing] = useState(false);
    const [verifying, setVerifying] = useState(false);
    const [closing, setClosing] = useState(false);
    const [remaining, setRemaining] = useState(maxSeconds);
    const [frameTick, setFrameTick] = useState(0);
    const [typedText, setTypedText] = useState('');
    const [feedback, setFeedback] = useState(null);
    const [doneSummary, setDoneSummary] = useState(null);
    const stageRef = useRef(null);
    const sessionRef = useRef(null);

    const sessionsUrl = `${base}/catalogue/${courseId}/lessons/${lessonId}/mirror-n2/sessions`;

    useEffect(() => {
        sessionRef.current = session;
    }, [session]);

    // Best-effort cleanup if the learner navigates away while a sandbox is active.
    useEffect(() => () => {
        const active = sessionRef.current;
        if (active && active.status === 'active') {
            api('DELETE', `${sessionsUrl}/${active.id}`).catch(() => {});
        }
    }, [sessionsUrl]);

    // 1-second countdown timer (hard 10-minute ceiling).
    useEffect(() => {
        if (!session || session.status !== 'active') return undefined;
        const timer = setInterval(() => {
            setRemaining((prev) => {
                if (prev <= 1) {
                    clearInterval(timer);
                    api('DELETE', `${sessionsUrl}/${session.id}`).catch(() => {});
                    setSession((cur) => (cur ? { ...cur, status: 'expired' } : cur));
                    setFeedback({ ok: false, text: __('10-minute time limit reached: the ephemeral sandbox was closed automatically.') });
                    return 0;
                }
                return prev - 1;
            });
        }, 1000);
        return () => clearInterval(timer);
    }, [session?.id, session?.status]);

    // Smooth JPEG viewport refresh every 1.4s while active.
    useEffect(() => {
        if (!session || session.status !== 'active') return undefined;
        const poller = setInterval(() => setFrameTick((t) => t + 1), 1400);
        return () => clearInterval(poller);
    }, [session?.id, session?.status]);

    const handleStart = async () => {
        setStarting(true);
        setFeedback(null);
        setDoneSummary(null);
        try {
            const res = await api('POST', sessionsUrl, {});
            setSession(res.data);
            setRemaining(res.data?.remaining_seconds ?? maxSeconds);
            setFrameTick(1);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setStarting(false);
        }
    };

    const handleClose = useCallback(async () => {
        if (!session) return;
        setClosing(true);
        try {
            const res = await api('DELETE', `${sessionsUrl}/${session.id}`);
            setSession(null);
            setFeedback(null);
            if (res.data?.billed_minutes) {
                toast.success(__('Sandbox closed (:min min).', { min: res.data.billed_minutes }));
            }
        } catch (err) {
            toast.error(humanError(err));
            setSession(null);
        } finally {
            setClosing(false);
        }
    }, [session, sessionsUrl]);

    const sendAction = async (payload) => {
        if (!session || session.status !== 'active' || acting) return;
        setActing(true);
        try {
            const res = await api('POST', `${sessionsUrl}/${session.id}/action`, payload);
            if (typeof res.data?.remaining_seconds === 'number') {
                setRemaining(res.data.remaining_seconds);
            }
            setFrameTick((t) => t + 1);
        } catch (err) {
            if (err.status === 410) {
                setSession((cur) => (cur ? { ...cur, status: 'expired' } : cur));
            }
            toast.error(humanError(err));
        } finally {
            setActing(false);
        }
    };

    const handleCanvasClick = (e) => {
        if (!session || session.status !== 'active' || acting) return;
        const rect = stageRef.current?.getBoundingClientRect();
        if (!rect || rect.width <= 0 || rect.height <= 0) return;
        const x = Math.round(((e.clientX - rect.left) / rect.width) * 1280);
        const y = Math.round(((e.clientY - rect.top) / rect.height) * 720);
        sendAction({ action: 'click', x, y });
    };

    const handleTypeSubmit = (e) => {
        e.preventDefault();
        const text = typedText.trim();
        if (!text) return;
        setTypedText('');
        sendAction({ action: 'type', text, submit: false });
    };

    const handleVerifyStep = async () => {
        if (!session || session.status !== 'active' || verifying) return;
        setVerifying(true);
        setFeedback(null);
        try {
            const res = await api('POST', `${sessionsUrl}/${session.id}/verify`, { confirm_visual: true });
            const out = res.data || {};
            if (typeof out.remaining_seconds === 'number') {
                setRemaining(out.remaining_seconds);
            }
            setFeedback({ ok: Boolean(out.verified), text: out.message || '' });
            if (out.completed) {
                setDoneSummary(out.session || { status: 'completed' });
                setSession((cur) => (cur ? { ...cur, status: 'completed', steps_verified: out.steps_verified ?? cur.steps_total } : cur));
                toast.success(__('Live sandbox completed!'));
                if (onCompleted) {
                    onCompleted(res.course || null);
                }
            } else if (out.verified) {
                setSession((cur) => (cur ? {
                    ...cur,
                    current_step_index: out.current_step_index ?? cur.current_step_index,
                    steps_verified: out.steps_verified ?? cur.steps_verified,
                } : cur));
                setFrameTick((t) => t + 1);
            }
        } catch (err) {
            if (err.status === 410) {
                setSession((cur) => (cur ? { ...cur, status: 'expired' } : cur));
            }
            toast.error(humanError(err));
        } finally {
            setVerifying(false);
        }
    };

    if (!session) {
        return (
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="mirror-n2-launch-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <Globe className="size-5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h3 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Live Sandbox (Level 2)')}</h3>
                    </div>
                    <Badge variant="outline">
                        <Clock className="mr-1 size-3" aria-hidden />
                        {__('Max :min min', { min: Math.round(maxSeconds / 60) })}
                    </Badge>
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Practice directly inside an isolated, ephemeral cloud browser session. Each step is verified automatically against the live screen, and the session closes automatically after 10 minutes.')}
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <Button type="button" onClick={handleStart} busy={starting} data-testid="mirror-n2-start-btn">
                        <Play className="size-4" aria-hidden />
                        {__('Start live sandbox')}
                    </Button>
                    {onExit && (
                        <Button type="button" variant="outline" onClick={onExit}>
                            {__('Back to interactive screenshots')}
                        </Button>
                    )}
                </div>
            </Card>
        );
    }

    const steps = Array.isArray(session.steps) ? session.steps : [];
    const currentStep = steps[session.current_step_index] || null;
    const total = session.steps_total || steps.length || 1;
    const progressPct = session.status === 'completed'
        ? 100
        : Math.min(100, Math.round(((session.steps_verified || 0) / total) * 100));
    const lowTime = remaining <= 120 && session.status === 'active';

    return (
        <div className="grid min-w-0 max-w-full gap-3" data-testid="mirror-n2-active">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    <Badge variant={lowTime ? 'warning' : 'outline'} data-testid="mirror-n2-timer">
                        <Clock className="mr-1 size-3" aria-hidden />
                        {`${formatClock(remaining)} / ${formatClock(session.max_duration_seconds || maxSeconds)}`}
                    </Badge>
                    <Badge variant="outline">
                        {__('Step :current / :total', { current: Math.min((session.current_step_index || 0) + 1, total), total })}
                    </Badge>
                </div>

                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    {session.status === 'active' && (
                        <Button
                            type="button"
                            size="sm"
                            onClick={handleVerifyStep}
                            busy={verifying}
                            data-testid="mirror-n2-verify-btn"
                        >
                            <ShieldCheck className="size-4" aria-hidden />
                            {__('Verify this step')}
                        </Button>
                    )}
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={handleClose}
                        busy={closing}
                        data-testid="mirror-n2-stop-btn"
                    >
                        <Square className="size-3.5" aria-hidden />
                        {__('Stop sandbox')}
                    </Button>
                </div>
            </div>

            <Progress
                value={progressPct}
                tone={session.status === 'expired' ? 'warning' : 'positive'}
                aria-label={__('Sandbox progress')}
            />

            {doneSummary ? (
                <Alert variant="success" data-testid="mirror-n2-completed">
                    <CheckCircle2 className="size-4 text-[var(--ds-green)]" aria-hidden />
                    <div className="grid gap-1">
                        <p className="font-medium text-[var(--ds-text-primary)]">{__('Live sandbox validated!')}</p>
                        <p className="text-xs text-[var(--ds-text-secondary)]">
                            {__('Your progress is recorded and the ephemeral browser session has been closed.')}
                        </p>
                    </div>
                </Alert>
            ) : (
                <>
                    {currentStep && (
                        <Card className="grid min-w-0 gap-1 p-3.5">
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]" data-testid="mirror-n2-instruction">
                                {currentStep.instruction}
                            </p>
                            {feedback && (
                                <p className={cn('text-xs font-medium', feedback.ok ? 'text-[var(--ds-green)]' : 'text-[var(--ds-yellow)]')} role="status">
                                    {feedback.text}
                                </p>
                            )}
                        </Card>
                    )}

                    <div
                        ref={stageRef}
                        onClick={handleCanvasClick}
                        className={cn(
                            'relative w-full max-w-full overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]',
                            session.status === 'active' ? 'cursor-crosshair' : 'opacity-70',
                        )}
                        data-testid="mirror-n2-stage"
                    >
                        <img
                            src={`${session.frame_url}?t=${frameTick}`}
                            alt={__('Live sandbox screen')}
                            className="block aspect-video h-auto w-full select-none object-contain"
                            draggable={false}
                        />
                    </div>

                    {session.status === 'active' && (
                        <form
                            onSubmit={handleTypeSubmit}
                            className="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-center"
                            data-testid="mirror-n2-controls"
                        >
                            <Input
                                type="text"
                                value={typedText}
                                onChange={(e) => setTypedText(e.target.value)}
                                placeholder={__('Type text into the live app…')}
                                className="w-full sm:min-w-0 sm:flex-1"
                            />
                            <div className="flex flex-wrap items-center gap-1.5">
                                <Button type="submit" size="default" variant="outline" disabled={acting || !typedText.trim()}>
                                    {__('Send text')}
                                </Button>
                                <Tooltip label={__('Press Enter')}>
                                    <Button type="button" size="icon" variant="ghost" onClick={() => sendAction({ action: 'press_key', key: 'Enter' })} aria-label={__('Press Enter')}>
                                        <CornerDownLeft className="size-4" aria-hidden />
                                    </Button>
                                </Tooltip>
                                <Tooltip label={__('Backspace')}>
                                    <Button type="button" size="icon" variant="ghost" onClick={() => sendAction({ action: 'press_key', key: 'Backspace' })} aria-label={__('Backspace')}>
                                        <Delete className="size-4" aria-hidden />
                                    </Button>
                                </Tooltip>
                                <Tooltip label={__('Back')}>
                                    <Button type="button" size="icon" variant="ghost" onClick={() => sendAction({ action: 'back' })} aria-label={__('Back')}>
                                        <ArrowLeft className="size-4" aria-hidden />
                                    </Button>
                                </Tooltip>
                            </div>
                        </form>
                    )}
                </>
            )}
        </div>
    );
}
