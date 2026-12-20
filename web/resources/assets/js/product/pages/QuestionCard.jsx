import { useMemo, useRef, useState } from 'react';
import { IconArrowLeft as ArrowLeft, IconArrowRight as ArrowRight, IconCheck as Check, IconCircleCheck as CircleCheck, IconPencil as Pencil, IconSend as Send, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles } from '@tabler/icons-react';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { Tooltip } from '../ui/tooltip';

const HEX_COLOR = /^#[0-9a-f]{3,8}$/i;

function parseSwatch(swatch) {
    if (typeof swatch !== 'string' || !swatch.trim()) {
        return [];
    }
    return swatch
        .split(',')
        .map((s) => s.trim())
        .filter((s) => HEX_COLOR.test(s))
        .slice(0, 4);
}

function normalizeQuestions(raw) {
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw
        .slice(0, 4)
        .map((q, idx) => {
            if (!q || typeof q !== 'object' || typeof q.question !== 'string' || !q.question.trim()) {
                return null;
            }
            const opts = Array.isArray(q.options)
                ? q.options
                    .slice(0, 5)
                    .map((opt) => {
                        if (typeof opt === 'string' && opt.trim()) {
                            return { label: opt.trim() };
                        }
                        if (!opt || typeof opt !== 'object' || typeof opt.label !== 'string' || !opt.label.trim()) {
                            return null;
                        }
                        return {
                            label: opt.label.trim(),
                            description: typeof opt.description === 'string' && opt.description.trim() ? opt.description.trim() : null,
                            recommended: opt.recommended === true,
                            swatch: parseSwatch(opt.swatch),
                            style_id: typeof opt.style_id === 'string' && opt.style_id.trim() ? opt.style_id.trim() : null,
                        };
                    })
                    .filter(Boolean)
                : [];
            if (opts.length === 0) {
                return null;
            }
            return {
                id: typeof q.id === 'string' && q.id.trim() ? q.id.trim() : `q${idx + 1}`,
                question: q.question.trim(),
                multiSelect: q.multi_select === true,
                allowCustom: q.allow_custom !== false,
                options: opts,
            };
        })
        .filter(Boolean);
}

function hasAnswer(entry) {
    if (!entry) {
        return false;
    }
    return (Array.isArray(entry.selected) && entry.selected.length > 0)
        || (typeof entry.custom === 'string' && entry.custom.trim() !== '');
}

/**
 * Modern Claude-style interactive elicitation card:
 * clickable option tiles with optional color swatches, single/multi-select,
 * inline "Autre..." free-text input, clean multi-question stepper, and
 * "Carte blanche" skip button.
 */
export function QuestionCard({ call, onSubmit, onSkip }) {
    const questions = useMemo(() => normalizeQuestions(call.input?.questions), [call.input?.questions]);
    const title = (typeof call.input?.title === 'string' && call.input.title.trim()) || 'Quelques précisions';
    const [step, setStep] = useState(0);
    const [answers, setAnswers] = useState({});
    const [customOpen, setCustomOpen] = useState({});
    const [busy, setBusy] = useState(null);
    const customInputRef = useRef(null);

    const pending = call.status === 'pending';

    if (!pending) {
        const result = call.result || {};
        const answered = Array.isArray(result.answers) ? result.answers : [];
        const skipped = result.status === 'skipped';
        const cancelled = call.status === 'cancelled';

        return (
            <div
                className="mt-2.5 grid gap-1.5 rounded-xl border border-hairline bg-fill-1/60 px-3.5 py-2.5 text-sm first:mt-0"
                data-testid="question-card-done"
            >
                <div className="flex items-center gap-2">
                    <CircleCheck className={cn('size-4 shrink-0', cancelled ? 'text-label-3' : 'text-success')} />
                    <span className="font-medium text-label-1">{title}</span>
                    <span className="ml-auto shrink-0 text-xs text-label-3">
                        {cancelled
                            ? 'Répondu dans le fil'
                            : skipped
                                ? 'Carte blanche'
                                : answered.length > 0
                                    ? `${answered.length} choix enregistré${answered.length > 1 ? 's' : ''}`
                                    : 'Terminé'}
                    </span>
                </div>
                {answered.length > 0 && (
                    <div className="flex flex-wrap gap-1.5 pt-0.5">
                        {answered.map((item) => {
                            const vals = [...(item.selected || []), item.custom].filter(Boolean).join(', ');
                            return (
                                <Tooltip key={item.id || item.question} label={item.question} side="top">
                                    <span className="inline-flex max-w-full items-center gap-1 rounded-full bg-surface px-2.5 py-0.5 text-xs text-label-2 ring-1 ring-hairline">
                                        <span className="truncate font-medium text-label-1">{vals}</span>
                                    </span>
                                </Tooltip>
                            );
                        })}
                    </div>
                )}
            </div>
        );
    }

    if (questions.length === 0) {
        return null;
    }

    const activeIdx = Math.min(step, questions.length - 1);
    const q = questions[activeIdx];
    const distinctSwatches = new Set(
        q.options.map((opt) => (opt.swatch || []).map((c) => c.toLowerCase()).join(',')).filter(Boolean),
    );
    const showSwatches = distinctSwatches.size > 1
        || (distinctSwatches.size === 1 && q.options.some((opt) => Boolean(opt.style_id)));
    const current = answers[q.id] || { selected: [], custom: '' };
    const answeredCount = questions.filter((item) => hasAnswer(answers[item.id])).length;
    const isMultiStep = questions.length > 1;
    const isLastStep = activeIdx === questions.length - 1;

    const toggleOption = (label) => {
        setAnswers((prev) => {
            const cur = prev[q.id] || { selected: [], custom: '' };
            if (q.multiSelect) {
                const exists = cur.selected.includes(label);
                const nextSelected = exists
                    ? cur.selected.filter((x) => x !== label)
                    : [...cur.selected, label];
                return { ...prev, [q.id]: { ...cur, selected: nextSelected } };
            }
            setCustomOpen((c) => ({ ...c, [q.id]: false }));
            return { ...prev, [q.id]: { selected: [label], custom: '' } };
        });
    };

    const setCustomText = (value) => {
        setAnswers((prev) => {
            const cur = prev[q.id] || { selected: [], custom: '' };
            return {
                ...prev,
                [q.id]: q.multiSelect
                    ? { ...cur, custom: value }
                    : { selected: value.trim() ? [] : cur.selected, custom: value },
            };
        });
    };

    const openCustom = () => {
        setCustomOpen((c) => ({ ...c, [q.id]: true }));
        if (!q.multiSelect) {
            setAnswers((prev) => ({ ...prev, [q.id]: { selected: [], custom: prev[q.id]?.custom || '' } }));
        }
        setTimeout(() => customInputRef.current?.focus(), 20);
    };

    const submit = async () => {
        setBusy('submit');
        try {
            const payload = {};
            for (const item of questions) {
                const entry = answers[item.id];
                if (hasAnswer(entry)) {
                    payload[item.id] = {
                        selected: entry.selected || [],
                        ...(entry.custom?.trim() ? { custom: entry.custom.trim() } : {}),
                    };
                }
            }
            await onSubmit({ answers: payload });
        } finally {
            setBusy(null);
        }
    };

    const skip = async () => {
        setBusy('skip');
        try {
            await onSkip();
        } finally {
            setBusy(null);
        }
    };

    const customActive = Boolean(customOpen[q.id]) || Boolean(current.custom?.trim());

    return (
        <div
            className="motion-message mt-3 overflow-hidden rounded-2xl border border-stroke bg-surface shadow-[0_2px_12px_rgba(0,0,0,0.04)] first:mt-0"
            data-testid="question-card"
        >
            {/* Header with title + clickable multi-question step pills */}
            <div className="flex flex-wrap items-center gap-2 border-b border-hairline bg-fill-1/40 px-4 py-3">
                <span className="grid size-6 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary">
                    <SlidersHorizontal className="size-3.5" />
                </span>
                <p className="min-w-0 flex-1 truncate text-sm font-semibold text-label-1">{title}</p>
                {isMultiStep && (
                    <div className="flex items-center gap-1" role="tablist" aria-label="Questions">
                        {questions.map((item, i) => {
                            const done = hasAnswer(answers[item.id]);
                            const active = i === activeIdx;
                            return (
                                <button
                                    key={item.id}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    onClick={() => setStep(i)}
                                    data-testid={`question-tab-${i}`}
                                    className={cn(
                                        'inline-flex h-6 min-w-6 items-center justify-center gap-1 rounded-full px-2 text-xs font-medium transition-colors tabular-nums',
                                        active
                                            ? 'bg-primary text-primary-foreground'
                                            : done
                                                ? 'bg-success/15 text-success hover:bg-success/20'
                                                : 'bg-fill-2 text-label-3 hover:text-label-1',
                                    )}
                                >
                                    {done && !active ? <Check className="size-3" /> : i + 1}
                                </button>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Active question & tactile option tiles */}
            <div className="grid gap-3 p-4">
                <div className="flex items-baseline justify-between gap-2">
                    <p className="text-[15px] leading-6 font-medium text-label-1" data-testid="question-prompt">
                        {q.question}
                    </p>
                    {q.multiSelect && (
                        <span className="shrink-0 text-[11px] font-medium text-label-3">Choix multiples</span>
                    )}
                </div>

                <div
                    className="grid gap-2"
                    role={q.multiSelect ? 'group' : 'radiogroup'}
                    aria-label={q.question}
                >
                    {q.options.map((opt, idx) => {
                        const selected = current.selected.includes(opt.label);
                        return (
                            <button
                                key={opt.label}
                                type="button"
                                role={q.multiSelect ? 'checkbox' : 'radio'}
                                aria-checked={selected}
                                disabled={busy !== null}
                                onClick={() => toggleOption(opt.label)}
                                data-testid={`question-option-${idx}`}
                                className={cn(
                                    'group flex w-full items-start gap-3 rounded-xl border px-3.5 py-2.5 text-left transition-all duration-150 disabled:opacity-50',
                                    selected
                                        ? 'border-primary bg-primary/[0.06] ring-1 ring-primary/20'
                                        : 'border-stroke bg-surface hover:border-separator hover:bg-fill-1/60',
                                )}
                            >
                                <span
                                    className={cn(
                                        'mt-0.5 grid size-4 shrink-0 place-items-center border transition-colors',
                                        q.multiSelect ? 'rounded-[4px]' : 'rounded-full',
                                        selected
                                            ? 'border-primary bg-primary text-primary-foreground'
                                            : 'border-label-4 bg-surface group-hover:border-label-2',
                                    )}
                                    aria-hidden
                                >
                                    {selected && <Check className="size-2.5 stroke-[3]" />}
                                </span>

                                <span className="grid min-w-0 flex-1 gap-0.5">
                                    <span className="flex flex-wrap items-center gap-2">
                                        <span className="text-sm font-medium text-label-1">{opt.label}</span>
                                        {opt.recommended && (
                                            <span className="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium text-primary">
                                                <Sparkles className="size-2.5" />Recommandé
                                            </span>
                                        )}
                                        {showSwatches && opt.swatch?.length > 0 && (
                                            <span className="ml-auto inline-flex items-center -space-x-1" aria-hidden>
                                                {opt.swatch.map((hex, cIdx) => (
                                                    <span
                                                        key={`${hex}-${cIdx}`}
                                                        className="size-3.5 rounded-full ring-2 ring-surface"
                                                        style={{ backgroundColor: hex }}
                                                    />
                                                ))}
                                            </span>
                                        )}
                                    </span>
                                    {opt.description && (
                                        <span className="text-xs leading-relaxed text-label-3">{opt.description}</span>
                                    )}
                                </span>
                            </button>
                        );
                    })}

                    {q.allowCustom && (
                        <div
                            className={cn(
                                'flex items-center gap-3 rounded-xl border px-3.5 py-2 transition-all duration-150',
                                customActive
                                    ? 'border-primary bg-primary/[0.06] ring-1 ring-primary/20'
                                    : 'border-dashed border-stroke bg-surface hover:border-separator hover:bg-fill-1/40',
                            )}
                        >
                            <button
                                type="button"
                                onClick={openCustom}
                                disabled={busy !== null}
                                className="flex shrink-0 items-center gap-2 text-xs font-medium text-label-2 hover:text-label-1"
                            >
                                <Pencil className="size-3.5 text-label-3" />
                                {!customActive && <span>Autre…</span>}
                            </button>
                            {customActive ? (
                                <input
                                    ref={customInputRef}
                                    type="text"
                                    value={current.custom || ''}
                                    disabled={busy !== null}
                                    onChange={(e) => setCustomText(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            if (!isLastStep) {
                                                setStep((s) => Math.min(questions.length - 1, s + 1));
                                            } else if (answeredCount > 0) {
                                                submit();
                                            }
                                        }
                                    }}
                                    placeholder="Précisez votre préférence…"
                                    data-testid="question-custom-input"
                                    className="min-w-0 flex-1 bg-transparent text-sm text-label-1 placeholder:text-label-4 focus:outline-none"
                                />
                            ) : (
                                <button
                                    type="button"
                                    onClick={openCustom}
                                    disabled={busy !== null}
                                    className="min-w-0 flex-1 text-left text-xs text-label-4"
                                >
                                    Écrire une autre réponse
                                </button>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* Footer actions: Carte blanche + navigation / Valider */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-hairline bg-fill-1/30 px-4 py-2.5">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    busy={busy === 'skip'}
                    disabled={busy !== null}
                    onClick={skip}
                    data-testid="question-skip"
                    className="text-label-2 hover:text-label-1"
                >
                    Passer (carte blanche)
                </Button>

                <div className="flex items-center gap-1.5">
                    {isMultiStep && activeIdx > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy !== null}
                            onClick={() => setStep((s) => Math.max(0, s - 1))}
                        >
                            <ArrowLeft className="size-3.5" />Précédent
                        </Button>
                    )}
                    {isMultiStep && !isLastStep && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy !== null}
                            onClick={() => setStep((s) => Math.min(questions.length - 1, s + 1))}
                            data-testid="question-next"
                        >
                            Suivant<ArrowRight className="size-3.5" />
                        </Button>
                    )}
                    {(isLastStep || answeredCount > 0) && (
                        <Button
                            type="button"
                            size="sm"
                            busy={busy === 'submit'}
                            disabled={busy !== null || answeredCount === 0}
                            onClick={submit}
                            data-testid="question-submit"
                        >
                            <Send className="size-3.5" />
                            {isMultiStep
                                ? `Valider (${answeredCount}/${questions.length})`
                                : 'Valider'}
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}
