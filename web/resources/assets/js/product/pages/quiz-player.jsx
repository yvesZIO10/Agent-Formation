import { useEffect, useMemo, useRef, useState } from 'react';
import { IconArrowLeft as ArrowLeft, IconArrowRight as ArrowRight, IconCheck as Check, IconCircleCheck as CheckCircle2, IconClock as Clock, IconChecklist as ListChecks, IconRotate as RotateCcw, IconCircleX as XCircle } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Checkbox, Radio } from '../ui/switch';

/**
 * The quiz of a course for a learner: its API, by lesson. The answers of a
 * handed-in attempt also refresh the course (`onCourse`): passed, the lesson is finished.
 */
export const learnerQuiz = (coursePath, onCourse) => (lessonId) => {
    const path = `${coursePath}/lessons/${lessonId}/quiz`;
    const told = ({ data, course }) => {
        if (course) {
            onCourse(course);
        }
        return data;
    };
    return {
        load: () => api('GET', path).then(({ data }) => data),
        start: () => api('POST', `${path}/attempts`).then(told),
        handIn: (attempt, answers) => api('POST', `${path}/attempts/${attempt}`, { answers }).then(told),
    };
};

/** The quiz in the preview of its creator: marked by the platform, nothing kept, no attempt counted. */
export const previewQuiz = (builderPath) => (lessonId) => {
    const path = `${builderPath}/lessons/${lessonId}/quiz`;
    let quiz = null;
    const state = (patch) => ({
        pass_percent: quiz.pass_percent,
        time_limit_s: quiz.time_limit_s,
        attempts_max: quiz.attempts_max,
        questions_count: quiz.questions.length,
        attempts_used: 0,
        attempts_left: null,
        passed: false,
        best_percent: null,
        last: null,
        open: null,
        ...patch,
    });
    return {
        load: () => api('GET', path).then(({ data }) => { quiz = data; return state(); }),
        start: async () => state({
            open: {
                id: 'preview',
                remaining_s: quiz.time_limit_s,
                questions: quiz.questions.map(({ id, type, prompt, choices }) => ({ id, type, prompt, choices })),
            },
        }),
        handIn: (_, answers) => api('POST', `${path}/check`, { answers }).then(({ data }) => state({ last: data })),
    };
};

/** What is left of the clock, from what the platform said when the attempt opened. */
function useCountdown(seconds, onEnd) {
    const end = useRef(null);
    const [left, setLeft] = useState(seconds);
    const ended = useRef(onEnd);
    ended.current = onEnd;
    useEffect(() => {
        if (seconds === null || seconds === undefined) {
            return undefined;
        }
        end.current = Date.now() + seconds * 1000;
        const tick = () => {
            const now = Math.max(0, Math.ceil((end.current - Date.now()) / 1000));
            setLeft(now);
            if (now === 0) {
                clearInterval(timer);
                ended.current();
            }
        };
        const timer = setInterval(tick, 500);
        tick();
        return () => clearInterval(timer);
    }, [seconds]);
    return seconds === null || seconds === undefined ? null : left;
}

const clock = (s) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;

function Answer({ question, value, onChange }) {
    if (question.type === 'blank') {
        return (
            <Input value={value ?? ''} onChange={(e) => onChange(e.target.value)} placeholder={__('Your answer')} aria-label={__('Your answer')} maxLength={300} autoFocus />
        );
    }
    const options = question.type === 'true_false'
        ? [[true, __('True (quiz)')], [false, __('False (quiz)')]]
        : question.choices.map((choice, i) => [i, choice]);
    const multiple = question.type === 'multiple';
    const ticked = (option) => (multiple ? (value ?? []).includes(option) : value === option);
    const tick = (option) => onChange(multiple
        ? (ticked(option) ? value.filter((v) => v !== option) : [...(value ?? []), option].sort())
        : option);
    return (
        <fieldset className="grid gap-2">
            <legend className="mb-2 text-xs text-[var(--ds-text-secondary)]">{multiple ? __('Tick every right answer.') : __('Tick the right answer.')}</legend>
            {options.map(([option, label]) => (
                <label
                    key={String(option)}
                    className={cn(
                        'flex cursor-pointer items-center gap-3 rounded-lg border px-4 py-3 text-sm transition-colors duration-150',
                        ticked(option) ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/5' : 'border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]',
                    )}
                >
                    {multiple
                        ? <Checkbox name={question.id} checked={ticked(option)} onChange={() => tick(option)} />
                        : <Radio name={question.id} checked={ticked(option)} onChange={() => tick(option)} />}
                    <span className="min-w-0 break-words">{label}</span>
                </label>
            ))}
        </fieldset>
    );
}

/** What was answered, and the right answer, said in words. */
const said = (q, value) => {
    if (value === null || value === undefined || (Array.isArray(value) && value.length === 0) || value === '') {
        return __('No answer');
    }
    if (q.type === 'true_false') {
        return value ? __('True (quiz)') : __('False (quiz)');
    }
    if (q.type === 'blank') {
        return Array.isArray(value) ? value.join(' · ') : value;
    }
    return [value].flat().map((i) => q.choices[i] ?? '?').join(' · ');
};

function Correction({ result }) {
    return (
        <ol className="grid gap-3" data-testid="quiz-correction">
            {result.correction.map((q, i) => (
                <li key={q.id} className="grid gap-1.5 rounded-lg border border-[var(--ds-border)] px-4 py-3 text-sm">
                    <p className="flex items-start gap-2 font-medium text-[var(--ds-text-primary)]">
                        {q.right
                            ? <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-[var(--ds-green)]" aria-label={__('Right')} />
                            : <XCircle className="mt-0.5 size-4 shrink-0 text-[var(--ds-danger)]" aria-label={__('Wrong')} />}
                        <span className="min-w-0 break-words">{i + 1}. {q.prompt}</span>
                    </p>
                    <p className="pl-6 text-[var(--ds-text-secondary)]">{__('Your answer: :answer', { answer: said(q, q.given) })}</p>
                    {!q.right && <p className="pl-6 text-[var(--ds-text-primary)]">{__('Right answer: :answer', { answer: said(q, q.type === 'single' || q.type === 'true_false' ? q.answers[0] : q.answers) })}</p>}
                    {q.explanation && <p className="pl-6 text-[var(--ds-text-muted)]">{q.explanation}</p>}
                </li>
            ))}
        </ol>
    );
}

/** A quiz taken one question at a time, handed in to the platform, then its correction. quizOf is learnerQuiz or previewQuiz. */
export function QuizPlayer({ quizOf, lessonId }) {
    // One for the lesson: the preview keeps its questions in it.
    const quiz = useMemo(() => quizOf(lessonId), []); // eslint-disable-line react-hooks/exhaustive-deps
    const [state, setState] = useState(null);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const [at, setAt] = useState(0);
    const [answers, setAnswers] = useState({});
    const sent = useRef(false);

    const load = () => quiz.load().then(setState, setError);
    useEffect(() => {
        load();
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    const act = async (doing) => {
        setBusy(true);
        try {
            setState(await doing());
        } catch (failure) {
            toast.error(humanError(failure));
            load();
        } finally {
            setBusy(false);
        }
    };
    const begin = () => act(async () => {
        setAt(0);
        setAnswers({});
        sent.current = false;
        return quiz.start();
    });
    const open = state?.open;
    const handIn = () => {
        if (sent.current || !open) {
            return;
        }
        sent.current = true;
        act(() => quiz.handIn(open.id, answers));
    };
    const left = useCountdown(open ? open.remaining_s : null, handIn);

    if (error) {
        return <LoadError error={error} retry={() => { setError(null); load(); }} />;
    }
    if (!state) {
        return <Loading rows={2} />;
    }

    if (open) {
        const questions = open.questions;
        const question = questions[at];
        const last = at === questions.length - 1;
        return (
            <div className="grid gap-5 rounded-xl border border-[var(--ds-border)] px-5 py-5" data-testid="quiz-attempt">
                <div className="flex items-center gap-3 text-sm text-[var(--ds-text-secondary)]">
                    <span>{__('Question :n of :count', { n: at + 1, count: questions.length })}</span>
                    {left !== null && (
                        <span className={cn('ml-auto flex items-center gap-1 tabular-nums', left <= 30 && 'font-medium text-[var(--ds-danger)]')} role="timer" aria-label={__('Time left')}>
                            <Clock className="size-4" aria-hidden />{clock(left)}
                        </span>
                    )}
                </div>
                <div className="h-1 overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]" aria-hidden>
                    <div className="h-full bg-[var(--ds-brand)] transition-[width] duration-200" style={{ width: `${((at + 1) / questions.length) * 100}%` }} />
                </div>
                <p className="whitespace-pre-line break-words text-base font-medium text-[var(--ds-text-primary)]">{question.prompt}</p>
                <Answer key={question.id} question={question} value={answers[question.id]} onChange={(value) => setAnswers((now) => ({ ...now, [question.id]: value }))} />
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="outline" disabled={at === 0} onClick={() => setAt(at - 1)}><ArrowLeft />{__('Previous')}</Button>
                    {last
                        ? <Button className="ml-auto" busy={busy} onClick={handIn} data-testid="quiz-hand-in"><Check />{__('Hand in')}</Button>
                        : <Button className="ml-auto" onClick={() => setAt(at + 1)}>{__('Next')}<ArrowRight /></Button>}
                </div>
            </div>
        );
    }

    const result = state.last;
    const noneLeft = state.attempts_left === 0;
    return (
        <div className="grid gap-4" data-testid="quiz">
            <div className="grid gap-3 rounded-xl border border-[var(--ds-border)] px-5 py-5">
                {result
                    ? (
                        <div className="flex items-center gap-3" data-testid="quiz-result">
                            {result.passed ? <CheckCircle2 className="size-8 text-[var(--ds-green)]" aria-hidden /> : <XCircle className="size-8 text-[var(--ds-danger)]" aria-hidden />}
                            <div>
                                <p className="text-lg font-semibold">{result.passed ? __('Quiz passed') : __('Quiz not passed')} · {result.score_percent} %</p>
                                <p className="text-sm text-[var(--ds-text-secondary)]">
                                    {result.late ? __('Handed in after the clock: the answers were not counted.') : __('Pass mark: :percent %', { percent: state.pass_percent })}
                                </p>
                            </div>
                        </div>
                    )
                    : (
                        <div className="grid gap-1">
                            <p className="flex items-center gap-2 font-medium"><ListChecks className="size-4 text-[var(--ds-brand)]" aria-hidden />{state.questions_count === 1 ? __('1 question') : __(':count questions', { count: state.questions_count })}</p>
                            <p className="text-sm text-[var(--ds-text-secondary)]">
                                {__('Passed at :percent %', { percent: state.pass_percent })}
                                {state.time_limit_s ? ` · ${__(':minutes min', { minutes: Math.round(state.time_limit_s / 60) })}` : ''}
                                {state.attempts_max ? ' · ' + (state.attempts_max === 1 ? __('1 attempt') : __(':count attempts', { count: state.attempts_max })) : ''}
                            </p>
                        </div>
                    )}
                {state.passed && !result?.passed && <p className="text-sm text-[var(--ds-green)]">{__('You already passed this quiz.')}</p>}
                {state.attempts_left !== null && state.attempts_used > 0 && (
                    <p className="text-sm text-[var(--ds-text-secondary)]">{noneLeft ? __('No attempt left.') : state.attempts_left === 1 ? __('1 attempt left') : __(':count attempts left', { count: state.attempts_left })}</p>
                )}
                {!noneLeft && state.questions_count > 0 && (
                    <Button className="justify-self-start" busy={busy} onClick={begin} data-testid="quiz-start">
                        {result ? <><RotateCcw />{__('New attempt')}</> : __('Start the quiz')}
                    </Button>
                )}
                {state.time_limit_s && !result ? <p className="text-xs text-[var(--ds-text-muted)]">{__('The clock starts with the first question; at the end, the answers are handed in by themselves.')}</p> : null}
            </div>
            {result?.correction && <Correction result={result} />}
        </div>
    );
}
