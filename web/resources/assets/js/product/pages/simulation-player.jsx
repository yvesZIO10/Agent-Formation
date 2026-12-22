import { useEffect, useRef, useState } from 'react';
import { IconAward as Award, IconCircleCheck as CheckCircle2, IconCompass as Compass, IconEye as Eye, IconWorld as Globe, IconKeyboard as Keyboard, IconClick as MousePointerClick, IconRotate as RotateCcw, IconSparkles as Sparkles, IconCircleX as XCircle } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Badge, Card, Progress } from '../ui/misc';
import { MirrorSandboxPanel } from './mirror-sandbox-panel';

const HIT_PAD = 0.015;

/**
 * Lot 13, PR 13.2: DemoBox Mirror Niveau 1 interactive simulation player.
 * Supports Guided Mode (pulsing hotspot + visible guidance) and Evaluation Mode
 * (unassisted clicks/typing, discreet on-demand hint, server-side scoring & certification).
 */
export function SimulationPlayer({ lesson, courseId, base, onCourseUpdated, preview = false }) {
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [mode, setMode] = useState('guided');
    const [stepIdx, setStepIdx] = useState(0);
    const [typed, setTyped] = useState('');
    const [hintVisible, setHintVisible] = useState(false);
    const [feedback, setFeedback] = useState(null);
    const [ripple, setRipple] = useState(null);
    const [results, setResults] = useState([]);
    const [stepMistakes, setStepMistakes] = useState(0);
    const [stepHintUsed, setStepHintUsed] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [outcome, setOutcome] = useState(null);
    const stageRef = useRef(null);
    const advanceTimerRef = useRef(null);
    const rippleTimerRef = useRef(null);
    const advancingRef = useRef(false);

    const clearPendingTimers = () => {
        if (advanceTimerRef.current) {
            clearTimeout(advanceTimerRef.current);
            advanceTimerRef.current = null;
        }
        if (rippleTimerRef.current) {
            clearTimeout(rippleTimerRef.current);
            rippleTimerRef.current = null;
        }
        advancingRef.current = false;
    };

    useEffect(() => () => clearPendingTimers(), []);

    const endpoint = `${base}/catalogue/${courseId}/lessons/${lesson.id}/simulation`;

    const load = () => {
        setLoading(true);
        setError(null);
        api('GET', endpoint)
            .then((res) => {
                setData(res.data || null);
            })
            .catch((e) => setError(e))
            .finally(() => setLoading(false));
    };

    useEffect(() => {
        clearPendingTimers();
        setStepIdx(0);
        setTyped('');
        setHintVisible(false);
        setFeedback(null);
        setRipple(null);
        setResults([]);
        setStepMistakes(0);
        setStepHintUsed(false);
        setOutcome(null);
        load();
    }, [endpoint]); // eslint-disable-line react-hooks/exhaustive-deps

    const resetRun = (nextMode = mode) => {
        clearPendingTimers();
        setMode(nextMode);
        setStepIdx(0);
        setTyped('');
        setHintVisible(false);
        setFeedback(null);
        setRipple(null);
        setResults([]);
        setStepMistakes(0);
        setStepHintUsed(false);
        setOutcome(null);
    };

    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={load} />;
    }
    if (!data || !Array.isArray(data.steps) || data.steps.length === 0) {
        return (
            <Card className="grid gap-2 p-6 text-sm text-[var(--ds-text-secondary)]" data-testid="simulation-empty">
                <p className="font-medium text-[var(--ds-text-primary)]">{__('Interactive simulation')}</p>
                <p>{__('No interactive step is available for this simulation yet.')}</p>
            </Card>
        );
    }

    const steps = data.steps;
    const total = steps.length;
    const step = steps[stepIdx] || steps[0];
    const norm = step.norm_rect;
    const isTypingStep = typeof step.expected_input === 'string' && step.expected_input.trim() !== '';
    const isClickStep = !isTypingStep && norm !== null;
    const isAutoContinueStep = !isTypingStep && !isClickStep;
    const showHotspot = isClickStep && (mode === 'guided' || hintVisible);

    const finalize = async (allResults) => {
        if (preview) {
            const totalMistakes = allResults.reduce((s, r) => s + (r.mistakes || 0), 0);
            const totalHints = allResults.reduce((s, r) => s + (r.hint_used ? 1 : 0), 0);
            const score = Math.max(35, Math.round(100 - totalMistakes * 10 - totalHints * 5));
            setOutcome({
                mode,
                steps_total: total,
                steps_correct: total,
                mistakes: totalMistakes,
                hints_used: totalHints,
                score_percent: score,
                pass_percent: data.pass_percent ?? 80,
                passed: mode === 'evaluation' && score >= (data.pass_percent ?? 80),
            });
            return;
        }

        setSubmitting(true);
        try {
            const res = await api('POST', `${endpoint}/attempts`, {
                mode,
                steps: allResults,
            });
            setOutcome(res.data);
            if (res.data?.summary) {
                setData((prev) => (prev ? { ...prev, summary: res.data.summary } : prev));
            }
            if (res.course && onCourseUpdated) {
                onCourseUpdated(res.course);
            }
            if (res.data?.passed) {
                toast.success(__('Simulation passed!'));
            }
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setSubmitting(false);
        }
    };

    const advanceStep = (entry) => {
        const nextResults = [...results, entry];
        setResults(nextResults);
        setTyped('');
        setHintVisible(false);
        setStepMistakes(0);
        setStepHintUsed(false);

        if (stepIdx + 1 >= total) {
            finalize(nextResults);
        } else {
            setStepIdx((i) => i + 1);
            setFeedback(null);
        }
    };

    const handleStageClick = (e) => {
        if (!isClickStep || outcome || submitting || advancingRef.current) return;
        const rect = stageRef.current?.getBoundingClientRect();
        if (!rect || rect.width <= 0 || rect.height <= 0) return;

        const nx = (e.clientX - rect.left) / rect.width;
        const ny = (e.clientY - rect.top) / rect.height;

        const hit = nx >= (norm.x - HIT_PAD)
            && nx <= (norm.x + norm.w + HIT_PAD)
            && ny >= (norm.y - HIT_PAD)
            && ny <= (norm.y + norm.h + HIT_PAD);

        setRipple({ xPct: nx * 100, yPct: ny * 100, ok: hit, key: Date.now() });
        if (rippleTimerRef.current) clearTimeout(rippleTimerRef.current);
        rippleTimerRef.current = setTimeout(() => {
            rippleTimerRef.current = null;
            setRipple(null);
        }, 650);

        if (hit) {
            advancingRef.current = true;
            setFeedback({ ok: true, text: __('Great! Moving to the next step…') });
            const entry = {
                step_index: step.step_index,
                completed: true,
                click_nx: Number(nx.toFixed(4)),
                click_ny: Number(ny.toFixed(4)),
                mistakes: stepMistakes,
                hint_used: stepHintUsed,
            };
            advanceTimerRef.current = setTimeout(() => {
                advanceTimerRef.current = null;
                advancingRef.current = false;
                advanceStep(entry);
            }, 280);
        } else {
            setStepMistakes((m) => m + 1);
            setFeedback({
                ok: false,
                text: mode === 'guided'
                    ? __('Click inside the highlighted zone.')
                    : __('Not quite there. Try again or show a hint.'),
            });
        }
    };

    const handleTypingSubmit = (e) => {
        e.preventDefault();
        if (!isTypingStep || outcome || submitting || advancingRef.current) return;
        const expected = step.expected_input.trim().toLowerCase();
        const actual = typed.trim().toLowerCase();
        if (actual === expected) {
            advancingRef.current = true;
            setFeedback({ ok: true, text: __('Exact input! Moving to the next step…') });
            const entry = {
                step_index: step.step_index,
                completed: true,
                typed_value: typed.trim(),
                mistakes: stepMistakes,
                hint_used: stepHintUsed,
            };
            advanceTimerRef.current = setTimeout(() => {
                advanceTimerRef.current = null;
                advancingRef.current = false;
                advanceStep(entry);
            }, 240);
        } else {
            setStepMistakes((m) => m + 1);
            setFeedback({
                ok: false,
                text: mode === 'guided'
                    ? __('Expected input: :value', { value: step.expected_input })
                    : __('The value does not match yet. Check spelling or show a hint.'),
            });
        }
    };

    const handleRevealHint = () => {
        setHintVisible(true);
        setStepHintUsed(true);
    };

    const progressPct = outcome ? 100 : Math.round((stepIdx / total) * 100);

    return (
        <div className="grid min-w-0 gap-4" data-testid="simulation-player">
            {/* Top control bar: Guided vs Evaluation toggle + status badges */}
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 flex-wrap items-center gap-1.5" role="group" aria-label={__('Simulation mode')}>
                    <Button
                        type="button"
                        size="sm"
                        variant={mode === 'guided' ? 'default' : 'outline'}
                        onClick={() => resetRun('guided')}
                        data-testid="simulation-mode-guided"
                    >
                        <Compass className="size-4" aria-hidden />
                        {__('Guided mode')}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant={mode === 'evaluation' ? 'default' : 'outline'}
                        onClick={() => resetRun('evaluation')}
                        data-testid="simulation-mode-evaluation"
                    >
                        <Award className="size-4" aria-hidden />
                        {__('Evaluation mode')}
                    </Button>
                    {!preview && data.mirror_n2_available && (
                        <Button
                            type="button"
                            size="sm"
                            variant={mode === 'sandbox' ? 'default' : 'outline'}
                            onClick={() => resetRun('sandbox')}
                            data-testid="simulation-mode-sandbox"
                        >
                            <Globe className="size-4" aria-hidden />
                            {__('Live Sandbox')}
                        </Button>
                    )}
                </div>

                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    {mode !== 'sandbox' && (
                        <Badge variant="outline" data-testid="simulation-step-counter">
                            {__('Step :current / :total', { current: Math.min(stepIdx + 1, total), total })}
                        </Badge>
                    )}
                    {data.summary?.passed && (
                        <Badge variant="success" data-testid="simulation-passed-badge">
                            <CheckCircle2 className="mr-1 size-3" aria-hidden />
                            {__('Passed · :score%', { score: data.summary.best_score ?? 100 })}
                        </Badge>
                    )}
                    {mode !== 'sandbox' && (
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            onClick={() => resetRun(mode)}
                            aria-label={__('Restart simulation')}
                        >
                            <RotateCcw className="size-4" aria-hidden />
                            <span className="hidden sm:inline">{__('Restart')}</span>
                        </Button>
                    )}
                </div>
            </div>

            {mode === 'sandbox' && !preview && data.mirror_n2_available ? (
                <MirrorSandboxPanel
                    base={base}
                    courseId={courseId}
                    lessonId={lesson.id}
                    maxSeconds={data.mirror_n2_max_seconds ?? 600}
                    onCompleted={(updatedCourse) => {
                        if (updatedCourse && onCourseUpdated) {
                            onCourseUpdated(updatedCourse);
                        }
                        load();
                    }}
                    onExit={() => resetRun('guided')}
                />
            ) : (
                <>
            <Progress
                value={progressPct}
                tone={outcome && outcome.mode === 'evaluation' && !outcome.passed ? 'warning' : 'positive'}
                aria-label={__('Simulation progress')}
            />

            {outcome ? (
                <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="simulation-outcome">
                    <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2.5">
                            {outcome.passed || outcome.mode === 'guided'
                                ? <CheckCircle2 className="size-6 shrink-0 text-[var(--ds-green)]" aria-hidden />
                                : <XCircle className="size-6 shrink-0 text-[var(--ds-yellow)]" aria-hidden />}
                            <h3 className="text-base font-semibold text-[var(--ds-text-primary)]">
                                {outcome.mode === 'guided'
                                    ? __('Guided walkthrough completed')
                                    : (outcome.passed ? __('Evaluation passed!') : __('Threshold not reached yet'))}
                            </h3>
                        </div>
                        <Badge variant={outcome.passed ? 'success' : (outcome.mode === 'guided' ? 'outline' : 'warning')}>
                            {outcome.mode === 'guided'
                                ? __('Practice')
                                : __(':score% (pass: :pass%)', { score: outcome.score_percent, pass: outcome.pass_percent })}
                        </Badge>
                    </div>

                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        {outcome.mode === 'guided'
                            ? __('You completed all steps in Guided mode. Switch to Evaluation mode to validate this lesson and earn your progress.')
                            : (outcome.passed
                                ? __('Well done! This interactive simulation is validated and recorded in your training progress.')
                                : __('Review the steps in Guided mode or try the Evaluation again to reach :pass%.', { pass: outcome.pass_percent }))}
                    </p>

                    <div className="flex flex-wrap items-center gap-3 text-xs text-[var(--ds-text-muted)]">
                        <span>{__('Steps completed: :done / :total', { done: outcome.steps_correct, total: outcome.steps_total })}</span>
                        <span>·</span>
                        <span>{__('Mistakes: :count', { count: outcome.mistakes })}</span>
                        {outcome.hints_used > 0 && (
                            <>
                                <span>·</span>
                                <span>{__('Hints used: :count', { count: outcome.hints_used })}</span>
                            </>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {outcome.mode === 'guided' && (
                            <Button type="button" onClick={() => resetRun('evaluation')} data-testid="simulation-start-evaluation">
                                <Award className="size-4" aria-hidden />
                                {__('Switch to Evaluation mode')}
                            </Button>
                        )}
                        {outcome.mode === 'evaluation' && !outcome.passed && (
                            <>
                                <Button type="button" onClick={() => resetRun('evaluation')}>
                                    <RotateCcw className="size-4" aria-hidden />
                                    {__('Retry evaluation')}
                                </Button>
                                <Button type="button" variant="outline" onClick={() => resetRun('guided')}>
                                    <Compass className="size-4" aria-hidden />
                                    {__('Review in Guided mode')}
                                </Button>
                            </>
                        )}
                        {outcome.mode === 'evaluation' && outcome.passed && (
                            <Button type="button" variant="outline" onClick={() => resetRun('evaluation')}>
                                <RotateCcw className="size-4" aria-hidden />
                                {__('Practice again')}
                            </Button>
                        )}
                    </div>
                </Card>
            ) : (
                <>
                    {/* Instruction banner */}
                    <Card className="flex min-w-0 flex-col gap-2.5 p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex min-w-0 flex-1 items-start gap-2.5">
                            {isTypingStep
                                ? <Keyboard className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                : <MousePointerClick className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />}
                            <div className="grid min-w-0 gap-0.5">
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]" data-testid="simulation-instruction">
                                    {step.instruction}
                                </p>
                                {(mode === 'guided' || hintVisible) && step.hint && (
                                    <p className="text-xs text-[var(--ds-text-muted)]">{step.hint}</p>
                                )}
                                {feedback && (
                                    <p className={cn('text-xs font-medium', feedback.ok ? 'text-[var(--ds-green)]' : 'text-[var(--ds-danger)]')} role="status">
                                        {feedback.text}
                                    </p>
                                )}
                            </div>
                        </div>

                        {mode === 'evaluation' && !hintVisible && !isAutoContinueStep && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={handleRevealHint}
                                className="shrink-0 self-start sm:self-auto"
                                data-testid="simulation-show-hint"
                            >
                                <Eye className="size-3.5" aria-hidden />
                                {__('Show hint')}
                            </Button>
                        )}
                    </Card>

                    {/* Exact-fit visual stage (no object-contain letterboxing mismatch!) */}
                    {step.image_url ? (
                        <div className="flex justify-center">
                            <div
                                ref={stageRef}
                                onClick={handleStageClick}
                                className={cn(
                                    'relative inline-block w-full max-w-full overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]',
                                    isClickStep && 'cursor-crosshair',
                                )}
                                data-testid="simulation-stage"
                            >
                                <img
                                    src={step.image_url}
                                    alt={step.instruction}
                                    className="block h-auto w-full select-none"
                                    draggable={false}
                                />

                                {showHotspot && (
                                    <span
                                        className="pointer-events-none absolute flex items-center justify-center rounded-md border-[2.5px] border-[var(--ds-blue-dot)] bg-[var(--ds-tint-blue-bg)] shadow-[var(--ds-shadow-panel-sm)]"
                                        style={{
                                            left: `${norm.x * 100}%`,
                                            top: `${norm.y * 100}%`,
                                            width: `${norm.w * 100}%`,
                                            height: `${norm.h * 100}%`,
                                        }}
                                        data-testid="simulation-hotspot"
                                        aria-hidden
                                    >
                                        <span className="size-2.5 rounded-full bg-[var(--ds-blue-dot)] ring-2 ring-[var(--ds-surface-2)] animate-ping" />
                                    </span>
                                )}

                                {ripple && (
                                    <span
                                        key={ripple.key}
                                        className={cn(
                                            'pointer-events-none absolute size-7 -translate-x-1/2 -translate-y-1/2 rounded-full border-2',
                                            ripple.ok ? 'border-[var(--ds-green)] bg-[var(--ds-green)]/25' : 'border-[var(--ds-danger)] bg-[var(--ds-danger)]/25',
                                        )}
                                        style={{ left: `${ripple.xPct}%`, top: `${ripple.yPct}%` }}
                                        aria-hidden
                                    />
                                )}
                            </div>
                        </div>
                    ) : (
                        <Card className="grid min-w-0 gap-3 p-5 text-center" data-testid="simulation-stage-fallback">
                            <Sparkles className="mx-auto size-6 text-[var(--ds-brand)]" aria-hidden />
                            <p className="text-sm text-[var(--ds-text-secondary)]">{step.instruction}</p>
                            {isClickStep && (
                                <div className="flex justify-center">
                                    <Button
                                        type="button"
                                        onClick={() => advanceStep({
                                            step_index: step.step_index,
                                            completed: true,
                                            mistakes: stepMistakes,
                                            hint_used: stepHintUsed,
                                        })}
                                    >
                                        {__('Perform this step')}
                                    </Button>
                                </div>
                            )}
                        </Card>
                    )}

                    {/* Typing input bar for `type`/`key` steps */}
                    {isTypingStep && (
                        <form className="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-center" onSubmit={handleTypingSubmit} data-testid="simulation-typing-form">
                            <Input
                                type="text"
                                value={typed}
                                onChange={(e) => setTyped(e.target.value)}
                                placeholder={mode === 'guided' || hintVisible
                                    ? __('Type: :value', { value: step.expected_input })
                                    : __('Type the expected value…')}
                                className="min-w-0 flex-1"
                                autoComplete="off"
                            />
                            <Button type="submit" busy={submitting} disabled={!typed.trim()}>
                                {__('Validate')}
                            </Button>
                        </form>
                    )}

                    {/* Explicit Continue button for redacted / non-interactive steps (never blocks learner!) */}
                    {isAutoContinueStep && (
                        <div className="flex justify-end">
                            <Button
                                type="button"
                                busy={submitting}
                                onClick={() => advanceStep({
                                    step_index: step.step_index,
                                    completed: true,
                                    mistakes: 0,
                                    hint_used: false,
                                })}
                                data-testid="simulation-continue"
                            >
                                {__('Continue')}
                            </Button>
                        </div>
                    )}
                </>
            )}
                </>
            )}
        </div>
    );
}
