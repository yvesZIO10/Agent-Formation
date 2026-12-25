import { useEffect, useMemo, useRef, useState } from 'react';
import { IconArrowRight as ArrowRight, IconCheck as Check, IconPencil as Pencil, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles } from '@tabler/icons-react';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { ChatNoteCard, DuetProposalCard, DuetSystemNotice } from '../ui/chat-primitives';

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

const LATER = (call) => `question-later:${call.tool_use_id}`;
const isLater = (call) => {
    try {
        return localStorage.getItem(LATER(call)) === '1';
    } catch {
        return false;
    }
};

/**
 * Modern Claude-style interactive elicitation card:
 * clickable option tiles with optional color swatches, single/multi-select,
 * inline "Autre..." free-text input, clean multi-question stepper, and two ways out that say what
 * they do: « Répondre plus tard » folds the card and the agent waits, « À vous de choisir » lets it go on.
 */
export function QuestionCard({ call, onSubmit, onSkip }) {
    const questions = useMemo(() => normalizeQuestions(call.input?.questions), [call.input?.questions]);
    const title = (typeof call.input?.title === 'string' && call.input.title.trim()) || 'Quelques précisions';
    const [step, setStep] = useState(0);
    const [answers, setAnswers] = useState({});
    const [customOpen, setCustomOpen] = useState({});
    const [busy, setBusy] = useState(null);
    const [problem, setProblem] = useState(null);
    // Put aside by the creator, on this device: nothing is sent, the agent stays stopped.
    const [later, setLaterState] = useState(() => isLater(call));
    const customInputRef = useRef(null);
    const optionsRef = useRef(null);
    const moved = useRef(false);

    // The next question takes the focus of the one just answered: the keyboard goes on from there.
    useEffect(() => {
        if (moved.current) {
            moved.current = false;
            optionsRef.current?.querySelector('button')?.focus({ preventScroll: true });
        }
    }, [step]);

    const setLater = (value) => {
        setLaterState(value);
        try {
            if (value) {
                localStorage.setItem(LATER(call), '1');
            } else {
                localStorage.removeItem(LATER(call));
            }
        } catch { /* Storage unavailable: the card stays folded until the page is left. */ }
    };

    const pending = call.status === 'pending';

    if (!pending) {
        const result = call.result || {};
        const answered = Array.isArray(result.answers) ? result.answers : [];
        const skipped = result.status === 'skipped';
        const cancelled = call.status === 'cancelled';

        return (
            <DuetSystemNotice testId="question-card-done">
                <span>
                    {cancelled
                        ? `${title} · Fermée par votre message`
                        : skipped
                            ? `${title} · Vous avez laissé l’agent choisir`
                            : answered.length > 0
                                ? `Vous avez choisi · ${answered.map((item) => [...(item.selected || []), item.custom].filter(Boolean).join(', ')).join(' · ')}`
                                : `${title} · Terminé`}
                </span>
            </DuetSystemNotice>
        );
    }

    if (questions.length === 0) {
        return null;
    }

    if (later) {
        return (
            <ChatNoteCard testId="question-card-later" icon={SlidersHorizontal} className="mt-3 max-w-[576px] items-center first:mt-0">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="min-w-0">
                        <span className="block font-medium">{title}</span>
                        <span className="block text-[13px] leading-5 text-[var(--ds-text-secondary)]">L’agent attend votre réponse.</span>
                    </span>
                    <Button type="button" variant="secondary" size="sm" onClick={() => setLater(false)} data-testid="question-resume">Répondre</Button>
                </div>
            </ChatNoteCard>
        );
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

    const goTo = (i) => {
        moved.current = i !== activeIdx;
        setStep(i);
    };

    const toggleOption = (label) => {
        if (q.multiSelect) {
            setAnswers((prev) => {
                const cur = prev[q.id] || { selected: [], custom: '' };
                const selected = cur.selected.includes(label) ? cur.selected.filter((x) => x !== label) : [...cur.selected, label];
                return { ...prev, [q.id]: { ...cur, selected } };
            });
            return;
        }
        // One choice: the click is the answer. The next question opens, or the only one is sent.
        const next = { ...answers, [q.id]: { selected: [label], custom: '' } };
        setCustomOpen((c) => ({ ...c, [q.id]: false }));
        setAnswers(next);
        if (!isMultiStep) {
            submit(next);
        } else if (!isLastStep) {
            goTo(activeIdx + 1);
        }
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

    const send = async (kind, action) => {
        setBusy(kind);
        setProblem(null);
        try {
            setProblem(await action() || null);
        } finally {
            setBusy(null);
        }
    };

    const submit = (given = answers, kind = 'submit') => {
        const payload = {};
        for (const item of questions) {
            const entry = given[item.id];
            if (hasAnswer(entry)) {
                payload[item.id] = {
                    selected: entry.selected || [],
                    ...(entry.custom?.trim() ? { custom: entry.custom.trim() } : {}),
                };
            }
        }
        return send(kind, () => onSubmit({ answers: payload }));
    };

    // What is already answered counts; the agent chooses the rest.
    const skip = () => (answeredCount > 0 ? submit(answers, 'skip') : send('skip', onSkip));

    // Enter in the free text, and the button on the right: the next question, else the first one left, else the answers go.
    const advance = () => {
        if (!isLastStep) {
            goTo(activeIdx + 1);
            return;
        }
        const missing = questions.findIndex((item) => !hasAnswer(answers[item.id]));
        if (missing >= 0) {
            goTo(missing);
        } else {
            submit();
        }
    };

    const customActive = Boolean(customOpen[q.id]) || Boolean(current.custom?.trim());

    const stepper = isMultiStep ? (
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
                        onClick={() => goTo(i)}
                        data-testid={`question-tab-${i}`}
                        className={cn(
                            'inline-flex hit h-6 min-w-6 items-center justify-center gap-1 rounded-full px-2 text-xs font-medium transition-colors tabular-nums',
                            active
                                ? 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)]'
                                : done
                                    ? 'bg-[var(--ds-green-bg)] text-[var(--ds-green)]'
                                    : 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                        )}
                    >
                        {done && !active ? <Check stroke={1.5} className="size-3" /> : i + 1}
                    </button>
                );
            })}
        </div>
    ) : null;

    return (
        <DuetProposalCard
            icon={SlidersHorizontal}
            title={title}
            subtitle={q.multiSelect ? `${q.question} · Plusieurs réponses possibles` : q.question}
            headerRight={stepper}
            testId="question-card"
            footerLeft={(
                <>
                    <Button type="button" variant="ghost" size="sm" disabled={busy !== null} onClick={() => setLater(true)} data-testid="question-later">
                        Répondre plus tard
                    </Button>
                    <Button type="button" variant="secondary" size="sm" busy={busy === 'skip'} disabled={busy !== null} onClick={skip} data-testid="question-skip">
                        À vous de choisir
                    </Button>
                </>
            )}
            footerRight={isLastStep
                ? (isMultiStep || q.multiSelect || customActive) && (
                    <Button type="button" variant="primary" size="sm" busy={busy === 'submit'} disabled={busy !== null || !hasAnswer(answers[q.id])} onClick={advance} data-testid="question-submit">
                        Valider
                    </Button>
                )
                : (q.multiSelect || hasAnswer(answers[q.id])) && (
                    <Button type="button" variant="primary" size="sm" disabled={busy !== null || !hasAnswer(answers[q.id])} onClick={advance} data-testid="question-next">
                        Suivant<ArrowRight stroke={1.5} className="size-3.5" />
                    </Button>
                )}
        >
            {problem && <p className="text-[13px] text-[var(--ds-danger)]" role="alert">{problem}</p>}
            {q.multiSelect && !showSwatches && !q.options.some((opt) => Boolean(opt.description)) ? (
                <div
                    className="grid gap-2.5"
                    role="group"
                    aria-label={q.question}
                    data-testid="question-prompt"
                ref={optionsRef}
                >
                    <div className="flex flex-wrap gap-2">
                        {q.options.map((opt, idx) => {
                            const selected = current.selected.includes(opt.label);
                            return (
                                <button
                                    key={opt.label}
                                    type="button"
                                    role="checkbox"
                                    aria-checked={selected}
                                    disabled={busy !== null}
                                    onClick={() => toggleOption(opt.label)}
                                    data-testid={`question-option-${idx}`}
                                    className={cn(
                                        'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-[13.5px] leading-snug transition-colors duration-[var(--ds-dur-hover)] disabled:opacity-50',
                                        selected
                                            ? 'border-[var(--ds-text-primary)] bg-[var(--ds-surface-2)] font-medium text-[var(--ds-text-primary)]'
                                            : 'border-[var(--ds-border)] bg-[var(--ds-surface-2)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    {selected && <Check stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-primary)]" aria-hidden="true" />}
                                    <span>{opt.label}</span>
                                    {opt.recommended && (
                                        <span className="ml-0.5 inline-flex items-center gap-0.5 rounded-full bg-[var(--ds-tint-orange-bg)] px-1.5 py-0.5 text-[12px] font-medium text-[var(--ds-tint-orange-fg)]">
                                            <Sparkles stroke={1.5} className="size-2.5" />
                                        </span>
                                    )}
                                </button>
                            );
                        })}
                    </div>
                    {q.allowCustom && (
                        <div
                            className={cn(
                                'flex items-center gap-2.5 rounded-[var(--ds-radius-card)] border px-3 py-2 transition-colors duration-[var(--ds-dur-hover)]',
                                customActive
                                    ? 'border-[var(--ds-border-strong)] bg-[var(--ds-surface-2)]'
                                    : 'border-[var(--ds-border)] bg-[var(--ds-surface-0)] hover:border-[var(--ds-border-strong)]',
                            )}
                        >
                            <button
                                type="button"
                                onClick={openCustom}
                                disabled={busy !== null}
                                className="flex shrink-0 items-center gap-1.5 text-xs font-medium text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Pencil stroke={1.5} className="size-3.5 text-[var(--ds-text-muted)]" />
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
                                            if (hasAnswer(answers[q.id])) advance();
                                        }
                                    }}
                                    placeholder="Précisez votre préférence…"
                                    data-testid="question-custom-input"
                                    className="min-w-0 flex-1 bg-transparent text-sm text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none"
                                />
                            ) : (
                                <button
                                    type="button"
                                    onClick={openCustom}
                                    disabled={busy !== null}
                                    className="min-w-0 flex-1 text-left text-xs text-[var(--ds-text-muted)]"
                                >
                                    Écrire une autre réponse
                                </button>
                            )}
                        </div>
                    )}
                </div>
            ) : (
            <div
                className="grid gap-1.5"
                role={q.multiSelect ? 'group' : 'radiogroup'}
                aria-label={q.question}
                data-testid="question-prompt"
                ref={optionsRef}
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
                                'group flex w-full items-center gap-3 rounded-[var(--ds-radius-card)] px-3.5 py-2.5 text-left transition-colors duration-[var(--ds-dur-hover)] disabled:opacity-50',
                                selected
                                    ? 'bg-[var(--ds-surface-bubble-assistant)] shadow-[var(--ds-shadow-card-flat)]'
                                    : 'bg-transparent hover:bg-[var(--ds-fill-ghost-hover)]',
                            )}
                        >
                            {showSwatches && opt.swatch?.length > 0 && (
                                <span
                                    className="grid size-9 shrink-0 grid-cols-2 overflow-hidden rounded-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)]"
                                    aria-hidden="true"
                                >
                                    {opt.swatch.slice(0, 4).map((hex, cIdx) => (
                                        <span key={`${hex}-${cIdx}`} style={{ backgroundColor: hex }} />
                                    ))}
                                </span>
                            )}

                            <span className="grid min-w-0 flex-1 gap-0.5">
                                <span className="flex flex-wrap items-center gap-2">
                                    <span className="text-[14px] font-medium leading-snug text-[var(--ds-text-primary)]">{opt.label}</span>
                                    {opt.recommended && (
                                        <span className="inline-flex items-center gap-1 rounded-full bg-[var(--ds-tint-orange-bg)] px-2 py-0.5 text-[12px] font-medium text-[var(--ds-tint-orange-fg)]">
                                            <Sparkles stroke={1.5} className="size-2.5" />Recommandé
                                        </span>
                                    )}
                                </span>
                                {opt.description && (
                                    <span className="text-xs leading-relaxed text-[var(--ds-text-secondary)]">{opt.description}</span>
                                )}
                            </span>

                            {q.multiSelect ? (
                                <span
                                    className={cn(
                                        'grid size-[18px] shrink-0 place-items-center rounded-[5px] border transition-colors',
                                        selected
                                            ? 'border-[var(--ds-fill-primary)] bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)]'
                                            : 'border-[var(--ds-border-strong)] bg-[var(--ds-surface-2)] group-hover:border-[var(--ds-text-secondary)]',
                                    )}
                                    aria-hidden="true"
                                >
                                    {selected && <Check stroke={1.5} className="size-3" />}
                                </span>
                            ) : (
                                <span
                                    className={cn(
                                        'size-[18px] shrink-0 rounded-full bg-[var(--ds-surface-2)] transition-all',
                                        selected
                                            ? 'border-[5px] border-[var(--ds-brand)]'
                                            : 'border border-[var(--ds-border-strong)] group-hover:border-[var(--ds-text-secondary)]',
                                    )}
                                    aria-hidden="true"
                                />
                            )}
                        </button>
                    );
                })}

                {q.allowCustom && (
                    <div
                        className={cn(
                            'flex items-center gap-3 rounded-[var(--ds-radius-card)] border px-3 py-2 transition-colors duration-[var(--ds-dur-hover)]',
                            customActive
                                ? 'border-[var(--ds-border-strong)] bg-[var(--ds-surface-2)]'
                                : 'border-[var(--ds-border)] bg-[var(--ds-surface-0)] hover:border-[var(--ds-border-strong)]',
                        )}
                    >
                        <button
                            type="button"
                            onClick={openCustom}
                            disabled={busy !== null}
                            className="flex shrink-0 items-center gap-2 text-xs font-medium text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                        >
                            <Pencil stroke={1.5} className="size-3.5 text-[var(--ds-text-muted)]" />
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
                                        if (hasAnswer(answers[q.id])) advance();
                                    }
                                }}
                                placeholder="Précisez votre préférence…"
                                data-testid="question-custom-input"
                                className="min-w-0 flex-1 bg-transparent text-sm text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none"
                            />
                        ) : (
                            <button
                                type="button"
                                onClick={openCustom}
                                disabled={busy !== null}
                                className="min-w-0 flex-1 text-left text-xs text-[var(--ds-text-muted)]"
                            >
                                Écrire une autre réponse
                            </button>
                        )}
                    </div>
                )}
            </div>
            )}
        </DuetProposalCard>
    );
}
