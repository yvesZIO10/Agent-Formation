import { useState } from 'react';
import { IconArrowDown as ArrowDown, IconArrowUp as ArrowUp, IconLoader2 as Loader2, IconPlus as Plus, IconSparkles as Sparkles, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { humanError } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, NumberInput, Textarea } from '../ui/input';
import { Select } from '../ui/select';
import { Checkbox, Radio, Switch } from '../ui/switch';

/** Each question has a key of its own in the page, for React; the platform ignores it. */
let keys = 0;
const keyed = (question) => ({ key: `q${++keys}`, ...question });

export const quizValue = (quiz) => ({
    pass_percent: quiz?.pass_percent ?? 80,
    time_limit_s: quiz?.time_limit_s ?? null,
    attempts_max: quiz?.attempts_max ?? null,
    questions: (quiz?.questions ?? []).map(keyed),
});

const blankQuestion = (type) => ({
    single: { type, prompt: '', choices: ['', ''], answers: [0], explanation: '' },
    multiple: { type, prompt: '', choices: ['', ''], answers: [0], explanation: '' },
    true_false: { type, prompt: '', choices: [], answers: [true], explanation: '' },
    blank: { type, prompt: '', choices: [], answers: [''], explanation: '' },
}[type]);

const questionTypes = () => [
    { value: 'single', label: __('Single choice') },
    { value: 'multiple', label: __('Multiple choice') },
    { value: 'true_false', label: __('True or false') },
    { value: 'blank', label: __('Fill in the blank') },
];

/** A whole number from a field, or null when it is empty. */
const whole = (text) => (text === '' ? null : Math.max(0, Math.round(Number(text))));

function Choices({ question, onChange }) {
    const multiple = question.type === 'multiple';
    const tick = (i) => onChange({
        answers: multiple
            ? (question.answers.includes(i) ? question.answers.filter((a) => a !== i) : [...question.answers, i].sort())
            : [i],
    });
    const drop = (i) => onChange({
        choices: question.choices.filter((_, j) => j !== i),
        // The ranks after it move up one.
        answers: question.answers.filter((a) => a !== i).map((a) => (a > i ? a - 1 : a)),
    });

    return (
        <fieldset className="grid gap-2">
            <legend className="mb-1 text-xs text-[var(--ds-text-secondary)]">{multiple ? __('Tick every right answer.') : __('Tick the right answer.')}</legend>
            {question.choices.map((choice, i) => (
                // eslint-disable-next-line react/no-array-index-key -- a choice is its rank
                <div key={i} className="flex items-center gap-2">
                    {multiple
                        ? <Checkbox checked={question.answers.includes(i)} onChange={() => tick(i)} aria-label={__('Right answer')} />
                        : <Radio checked={question.answers.includes(i)} onChange={() => tick(i)} aria-label={__('Right answer')} />}
                    <Input
                        value={choice}
                        onChange={(e) => onChange({ choices: question.choices.map((c, j) => (j === i ? e.target.value : c)) })}
                        placeholder={__('Choice :n', { n: i + 1 })}
                        maxLength={300}
                        className="flex-1"
                    />
                    {question.choices.length > 2 && (
                        <Button type="button" variant="ghost" size="icon-sm" aria-label={__('Remove the choice')} onClick={() => drop(i)}><X /></Button>
                    )}
                </div>
            ))}
            {question.choices.length < 8 && (
                <Button type="button" variant="ghost" size="sm" className="justify-self-start" onClick={() => onChange({ choices: [...question.choices, ''] })}>
                    <Plus />{__('Add a choice')}
                </Button>
            )}
        </fieldset>
    );
}

function Question({ question, rank, count, onChange, onMove, onRemove }) {
    const change = (patch) => onChange({ ...question, ...patch });
    const retype = (type) => {
        const fresh = blankQuestion(type);
        // The choices stay from one kind of choice to the other.
        const keep = ['single', 'multiple'].includes(type) && ['single', 'multiple'].includes(question.type);
        change({ ...fresh, prompt: question.prompt, explanation: question.explanation, ...(keep ? { choices: question.choices, answers: question.answers.slice(0, type === 'single' ? 1 : undefined) } : {}) });
    };

    return (
        <li className="grid gap-3 rounded-lg border border-[var(--ds-border-strong)] p-3" data-testid="quiz-question">
            <div className="flex items-center gap-2">
                <span className="text-sm font-semibold tabular-nums">{rank + 1}.</span>
                <Select value={question.type} onValueChange={retype} options={questionTypes()} aria-label={__('Kind of question')} className="max-w-48" />
                <span className="flex-1" />
                <Button type="button" variant="ghost" size="icon-sm" aria-label={__('Move up')} disabled={rank === 0} onClick={() => onMove(-1)}><ArrowUp /></Button>
                <Button type="button" variant="ghost" size="icon-sm" aria-label={__('Move down')} disabled={rank === count - 1} onClick={() => onMove(1)}><ArrowDown /></Button>
                <Button type="button" variant="ghost" size="icon-sm" aria-label={__('Remove the question')} onClick={onRemove}><Trash2 /></Button>
            </div>
            <Textarea
                value={question.prompt}
                onChange={(e) => change({ prompt: e.target.value })}
                placeholder={question.type === 'blank' ? __('Example: To save, press ___.') : __('The question')}
                maxLength={1000}
                rows={2}
                aria-label={__('The question')}
            />
            {['single', 'multiple'].includes(question.type) && <Choices question={question} onChange={change} />}
            {question.type === 'true_false' && (
                <div className="flex gap-4 text-sm" role="radiogroup" aria-label={__('Right answer')}>
                    {[[true, __('True (quiz)')], [false, __('False (quiz)')]].map(([value, label]) => (
                        <label key={label} className="flex items-center gap-2">
                            <Radio checked={question.answers[0] === value} onChange={() => change({ answers: [value] })} />
                            {label}
                        </label>
                    ))}
                </div>
            )}
            {question.type === 'blank' && (
                <div className="grid gap-1.5">
                    <p className="text-xs text-[var(--ds-text-secondary)]">{__('Put ___ where the missing word goes. Write the accepted answers, one per line: case and accents do not count.')}</p>
                    <Textarea
                        value={question.answers.join('\n')}
                        onChange={(e) => change({ answers: e.target.value.split('\n') })}
                        rows={2}
                        aria-label={__('Accepted answers')}
                    />
                </div>
            )}
            <Textarea
                value={question.explanation}
                onChange={(e) => change({ explanation: e.target.value })}
                placeholder={__('Explanation shown in the correction (optional)')}
                maxLength={2000}
                rows={2}
                aria-label={__('Explanation')}
            />
        </li>
    );
}

/** The editor of a quiz: its rules and its questions. `value` is what `quizValue` gives; the dialog saves it. */
export function QuizEditor({ value, onChange, onWrite }) {
    const set = (patch) => onChange({ ...value, ...patch });
    const questions = value.questions;
    const put = (list) => set({ questions: list });
    const [writing, setWriting] = useState(false);
    // The AI proposes; its questions come after the ones written, to change before saving.
    const write = async () => {
        setWriting(true);
        try {
            const { data } = await onWrite();
            const written = data.questions.map(keyed);
            onChange({ ...value, questions: [...questions, ...written].slice(0, 50) });
            toast.success(__(':count questions written: read them, change them, then save.', { count: written.length }));
        } catch (error) {
            toast.error(humanError(error));
        } finally {
            setWriting(false);
        }
    };

    return (
        <div className="grid gap-4" data-testid="quiz-editor">
            <div className="grid gap-3 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-3 sm:grid-cols-3">
                <div className="grid gap-1.5">
                    <Label htmlFor="quiz-pass">{__('Pass mark (%)')}</Label>
                    <NumberInput id="quiz-pass" min={1} max={100} value={value.pass_percent} onChange={(e) => set({ pass_percent: whole(e.target.value) ?? 0 })} />
                </div>
                <div className="grid content-start gap-1.5">
                    <label className="flex items-center gap-2 text-sm font-medium">
                        <Switch checked={value.time_limit_s !== null} onCheckedChange={(on) => set({ time_limit_s: on ? 600 : null })} />
                        {__('Clock')}
                    </label>
                    {value.time_limit_s !== null && (
                        <div className="flex items-center gap-2 text-sm">
                            <NumberInput min={1} max={240} value={Math.round(value.time_limit_s / 60)} onChange={(e) => set({ time_limit_s: (whole(e.target.value) ?? 0) * 60 })} aria-label={__('Minutes')} className="w-32" />
                            {__('minutes')}
                        </div>
                    )}
                </div>
                <div className="grid content-start gap-1.5">
                    <label className="flex items-center gap-2 text-sm font-medium">
                        <Switch checked={value.attempts_max !== null} onCheckedChange={(on) => set({ attempts_max: on ? 3 : null })} />
                        {__('Limited attempts')}
                    </label>
                    {value.attempts_max !== null && (
                        <div className="flex items-center gap-2 text-sm">
                            <NumberInput min={1} max={20} value={value.attempts_max} onChange={(e) => set({ attempts_max: whole(e.target.value) ?? 0 })} aria-label={__('Attempts')} className="w-32" />
                            {__('attempts')}
                        </div>
                    )}
                </div>
            </div>
            {questions.length === 0 && <p className="text-sm text-[var(--ds-text-secondary)]">{__('No question yet. A quiz is published with one question at least.')}</p>}
            <ol className="grid gap-3">
                {questions.map((question, rank) => (
                    <Question
                        key={question.key}
                        question={question}
                        rank={rank}
                        count={questions.length}
                        onChange={(changed) => put(questions.map((q) => (q.key === question.key ? changed : q)))}
                        onMove={(by) => {
                            const list = [...questions];
                            [list[rank], list[rank + by]] = [list[rank + by], list[rank]];
                            put(list);
                        }}
                        onRemove={() => put(questions.filter((q) => q.key !== question.key))}
                    />
                ))}
            </ol>
            {questions.length < 50 && (
                <div className="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" onClick={() => put([...questions, keyed(blankQuestion('single'))])}>
                        <Plus />{__('Add a question')}
                    </Button>
                    {onWrite && (
                        <Button type="button" variant="outline" onClick={write} disabled={writing}>
                            {writing ? <Loader2 className="animate-spin" /> : <Sparkles />}
                            {writing ? __('Writing the questions…') : __('Write the quiz with the AI')}
                        </Button>
                    )}
                </div>
            )}
            {onWrite && <p className="text-xs text-[var(--ds-text-muted)]">{__('The AI writes from the tutorials and texts placed before the quiz in its section.')}</p>}
        </div>
    );
}

/** What the platform keeps: without the keys of the page, and the blank answers without empty lines. */
export const quizInput = (value) => ({
    pass_percent: value.pass_percent,
    time_limit_s: value.time_limit_s,
    attempts_max: value.attempts_max,
    questions: value.questions.map(({ key, ...q }) => (q.type === 'blank' ? { ...q, answers: q.answers.map((a) => a.trim()).filter(Boolean) } : q)),
});
