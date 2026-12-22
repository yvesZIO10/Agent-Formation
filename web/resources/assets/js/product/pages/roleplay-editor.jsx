import { useState } from 'react';
import { IconLock as Lock, IconMicrophone as Mic, IconPlus as Plus, IconShieldCheck as ShieldCheck, IconSparkles as Sparkles, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { humanError } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, NumberInput, Textarea } from '../ui/input';
import { Alert, Badge } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';

let critSeq = 0;
const nextKey = () => `rp_${++critSeq}`;

const whole = (raw, fallback) => {
    const n = Number.parseInt(String(raw ?? ''), 10);
    return Number.isFinite(n) ? n : fallback;
};

const defaultRubric = () => [
    {
        key: nextKey(),
        id: 'crit_1',
        label: __('Greeting and need qualification'),
        description: __('Welcome the interlocutor, listen actively, and confirm the key facts before responding.'),
        weight: 30,
        mandatory: true,
    },
    {
        key: nextKey(),
        id: 'crit_2',
        label: __('Compliance with company procedure'),
        description: __('Apply the official rules, delays, and escalation steps without inventing unverified promises.'),
        weight: 40,
        mandatory: true,
    },
    {
        key: nextKey(),
        id: 'crit_3',
        label: __('Clarity and professional closing'),
        description: __('Summarize the next step clearly and verify that the interlocutor understood.'),
        weight: 30,
        mandatory: false,
    },
];

/** Normalizes API or empty data into controlled editor state. */
export function roleplayValue(raw, entitlements = null) {
    const s = raw?.scenario ?? raw ?? null;
    const rubric = Array.isArray(s?.rubric) && s.rubric.length > 0
        ? s.rubric.map((c, idx) => ({
            key: nextKey(),
            id: c.id || `crit_${idx + 1}`,
            label: c.label ?? '',
            description: c.description ?? '',
            weight: whole(c.weight, 25),
            mandatory: Boolean(c.mandatory),
        }))
        : defaultRubric();

    return {
        source_sop_id: s?.source_sop_id ?? null,
        persona_name: s?.persona_name ?? '',
        persona_role: s?.persona_role ?? '',
        persona_tone: s?.persona_tone ?? 'realistic',
        scenario_context: s?.scenario_context ?? '',
        learner_objective: s?.learner_objective ?? '',
        mode: s?.mode ?? 'formative',
        pass_percent: whole(s?.pass_percent, 80),
        max_minutes: whole(s?.max_minutes, 5),
        max_attempts: whole(s?.max_attempts, 3),
        custom_compliance: Boolean(s?.custom_compliance),
        rubric,
        entitled_roleplay: raw?.entitled_roleplay ?? entitlements?.entitled_roleplay ?? true,
        entitled_custom_compliance: raw?.entitled_custom_compliance ?? entitlements?.entitled_custom_compliance ?? false,
    };
}

/** Shapes editor state into the API payload expected by `Roleplays::write`. */
export function roleplayInput(value) {
    return {
        source_sop_id: value.source_sop_id || null,
        persona_name: value.persona_name,
        persona_role: value.persona_role,
        persona_tone: value.persona_tone,
        scenario_context: value.scenario_context,
        learner_objective: value.learner_objective,
        mode: value.mode,
        pass_percent: Math.max(1, Math.min(100, whole(value.pass_percent, 80))),
        max_minutes: Math.max(1, Math.min(5, whole(value.max_minutes, 5))),
        max_attempts: Math.max(1, Math.min(3, whole(value.max_attempts, 3))),
        custom_compliance: Boolean(value.custom_compliance),
        rubric: (value.rubric || []).map((c, idx) => ({
            id: c.id || `crit_${idx + 1}`,
            label: c.label,
            description: c.description,
            weight: Math.max(1, Math.min(100, whole(c.weight, 20))),
            mandatory: Boolean(c.mandatory),
        })),
    };
}

/**
 * Lot 17, PR 17.1: Creator rubric & scenario editor for `LessonEntity::ROLEPLAY` lessons.
 * 100% DemoBox UI primitives, no-onboarding micro-copy, real-time barème/total weight feedback.
 */
export function RoleplayEditor({ value, onChange, onDraftFromSop }) {
    const [sopQuery, setSopQuery] = useState('');
    const [drafting, setDrafting] = useState(false);

    const set = (patch) => onChange({ ...value, ...patch });

    const rubric = Array.isArray(value.rubric) ? value.rubric : [];
    const totalWeight = rubric.reduce((sum, c) => sum + Math.max(0, whole(c.weight, 0)), 0);
    const mandatoryCount = rubric.filter((c) => c.mandatory).length;

    const updateCriterion = (key, patch) => {
        set({
            rubric: rubric.map((c) => (c.key === key ? { ...c, ...patch } : c)),
        });
    };

    const addCriterion = () => {
        if (rubric.length >= 12) return;
        const usedIds = new Set(rubric.map((c) => c.id));
        let seq = rubric.length + 1;
        while (usedIds.has(`crit_${seq}`)) {
            seq += 1;
        }
        set({
            rubric: [
                ...rubric,
                {
                    key: nextKey(),
                    id: `crit_${seq}`,
                    label: '',
                    description: '',
                    weight: 20,
                    mandatory: false,
                },
            ],
        });
    };

    const removeCriterion = (key) => {
        if (rubric.length <= 1) return;
        set({ rubric: rubric.filter((c) => c.key !== key) });
    };

    const runDraftFromSop = async () => {
        const clean = sopQuery.trim();
        if (!clean || !onDraftFromSop) return;
        setDrafting(true);
        try {
            const res = await onDraftFromSop(clean);
            const draft = res?.data;
            if (draft) {
                onChange({
                    ...roleplayValue(draft),
                    entitled_roleplay: value.entitled_roleplay,
                    entitled_custom_compliance: value.entitled_custom_compliance,
                });
                toast.success(__('Roleplay draft generated from procedure. Review and adjust before saving.'));
            }
        } catch (err) {
            const msg = err?.body?.message
                || (err?.status >= 400 && err?.status < 500 && err?.message ? err.message : null)
                || humanError(err);
            toast.error(msg);
        } finally {
            setDrafting(false);
        }
    };

    const toneOptions = [
        { value: 'benevolent', label: __('Benevolent (guided practice)') },
        { value: 'realistic', label: __('Realistic (everyday situation)') },
        { value: 'demanding', label: __('Demanding (objections & pressure)') },
    ];

    const modeOptions = [
        { value: 'formative', label: __('Formative (practice with coaching)') },
        { value: 'certifying', label: __('Certifying (pass threshold required)') },
    ];

    return (
        <div className="grid min-w-0 gap-5" data-testid="roleplay-editor">
            {value.entitled_roleplay === false && (
                <Alert variant="warning" className="min-w-0" data-testid="roleplay-upgrade-notice">
                    <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                    <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                        {__('AI Oral Roleplay is included in the Pro and Enterprise plans. Custom compliance rubrics are reserved for Enterprise.')}
                    </p>
                </Alert>
            )}

            {/* Quick pre-fill from a workspace SOP */}
            {onDraftFromSop && (
                <div className="grid min-w-0 gap-2 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                    <div className="flex min-w-0 items-center gap-2 text-sm font-medium text-[var(--ds-text-primary)]">
                        <Sparkles className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <span>{__('Pre-fill from a company procedure (SOP)')}</span>
                    </div>
                    <p className="text-xs text-[var(--ds-text-secondary)]">
                        {__('Enter the title or identifier of a verified procedure to automatically build a draft persona and weighted rubric.')}
                    </p>
                    <div className="flex min-w-0 flex-col gap-2 sm:flex-row">
                        <Input
                            value={sopQuery}
                            onChange={(e) => setSopQuery(e.target.value)}
                            placeholder={__('e.g. Complaint handling or Refund SOP')}
                            disabled={drafting}
                            className="min-w-0 flex-1"
                            data-testid="roleplay-sop-input"
                        />
                        <Button
                            type="button"
                            variant="outline"
                            busy={drafting}
                            disabled={!sopQuery.trim() || drafting}
                            onClick={runDraftFromSop}
                            data-testid="roleplay-sop-draft-btn"
                        >
                            {__('Generate draft')}
                        </Button>
                    </div>
                </div>
            )}

            {/* Persona & Situation */}
            <div className="grid min-w-0 gap-3">
                <div className="flex min-w-0 items-center gap-2">
                    <Mic className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                    <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Interlocutor & scenario')}</h3>
                </div>
                <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="roleplay-persona-name">{__('Persona name')}</Label>
                        <Input
                            id="roleplay-persona-name"
                            value={value.persona_name}
                            onChange={(e) => set({ persona_name: e.target.value })}
                            placeholder={__('e.g. Ms. Diallo (Unhappy client)')}
                            maxLength={120}
                            data-testid="roleplay-persona-name"
                        />
                    </div>
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="roleplay-persona-role">{__('Role / position')}</Label>
                        <Input
                            id="roleplay-persona-role"
                            value={value.persona_role}
                            onChange={(e) => set({ persona_role: e.target.value })}
                            placeholder={__('e.g. Purchasing manager requesting a credit note')}
                            maxLength={160}
                            data-testid="roleplay-persona-role"
                        />
                    </div>
                </div>

                <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                    <div className="grid min-w-0 gap-1.5">
                        <Label>{__('Interlocutor tone')}</Label>
                        <Select
                            value={value.persona_tone}
                            onValueChange={(v) => set({ persona_tone: v })}
                            options={toneOptions}
                            aria-label={__('Interlocutor tone')}
                        />
                    </div>
                    <div className="grid min-w-0 gap-1.5">
                        <Label>{__('Assessment mode')}</Label>
                        <Select
                            value={value.mode}
                            onValueChange={(v) => set({ mode: v })}
                            options={modeOptions}
                            aria-label={__('Assessment mode')}
                        />
                    </div>
                </div>

                <div className="grid min-w-0 gap-1.5">
                    <Label htmlFor="roleplay-context">{__('Situation context')}</Label>
                    <Textarea
                        id="roleplay-context"
                        rows={3}
                        value={value.scenario_context}
                        onChange={(e) => set({ scenario_context: e.target.value })}
                        placeholder={__('Describe the scene, what just happened, and the interlocutor’s main objection.')}
                        data-testid="roleplay-context"
                    />
                </div>

                <div className="grid min-w-0 gap-1.5">
                    <Label htmlFor="roleplay-objective">{__('Learner objective')}</Label>
                    <Textarea
                        id="roleplay-objective"
                        rows={2}
                        value={value.learner_objective}
                        onChange={(e) => set({ learner_objective: e.target.value })}
                        placeholder={__('What the learner must accomplish by the end of the oral exchange.')}
                        data-testid="roleplay-objective"
                    />
                </div>
            </div>

            {/* Session limits & Enterprise compliance switch */}
            <div className="grid min-w-0 gap-3 rounded-lg border border-[var(--ds-border)] p-3.5">
                <div className="grid min-w-0 grid-cols-1 items-start gap-3 sm:grid-cols-3">
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="roleplay-pass" className="truncate">{__('Pass threshold (%)')}</Label>
                        <NumberInput
                            id="roleplay-pass"
                            min={1}
                            max={100}
                            value={value.pass_percent}
                            onChange={(e) => set({ pass_percent: whole(e.target.value, 80) })}
                            data-testid="roleplay-pass"
                        />
                        <span className="text-xs text-[var(--ds-text-muted)]">{__('Minimum score to pass')}</span>
                    </div>
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="roleplay-minutes" className="truncate">{__('Max duration (min)')}</Label>
                        <NumberInput
                            id="roleplay-minutes"
                            min={1}
                            max={5}
                            value={value.max_minutes}
                            onChange={(e) => set({ max_minutes: whole(e.target.value, 5) })}
                            data-testid="roleplay-minutes"
                        />
                        <span className="text-xs text-[var(--ds-text-muted)]">{__('Up to 5 min per session')}</span>
                    </div>
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="roleplay-attempts" className="truncate">{__('Max attempts')}</Label>
                        <NumberInput
                            id="roleplay-attempts"
                            min={1}
                            max={3}
                            value={value.max_attempts}
                            onChange={(e) => set({ max_attempts: whole(e.target.value, 3) })}
                            data-testid="roleplay-attempts"
                        />
                        <span className="text-xs text-[var(--ds-text-muted)]">{__('Up to 3 attempts')}</span>
                    </div>
                </div>

                <div className="flex min-w-0 items-start justify-between gap-3 border-t border-[var(--ds-border)] pt-3">
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-1.5">
                            <ShieldCheck className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                            <span className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Custom compliance rubric')}</span>
                            <Badge variant={value.entitled_custom_compliance ? 'success' : 'outline'}>
                                {__('Enterprise plan')}
                            </Badge>
                        </div>
                        <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                            {__('Marks this scenario for regulated audits (strict mandatory criteria and trainer sign-off).')}
                        </p>
                    </div>
                    <Switch
                        checked={Boolean(value.custom_compliance)}
                        disabled={!value.entitled_custom_compliance}
                        onCheckedChange={(checked) => set({ custom_compliance: checked })}
                        aria-label={__('Custom compliance rubric')}
                        data-testid="roleplay-custom-compliance"
                    />
                </div>
            </div>

            {/* Weighted Rubric Builder */}
            <div className="grid min-w-0 gap-3" data-testid="roleplay-rubric-section">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Evaluation rubric')}</h3>
                        <Badge variant={totalWeight === 100 ? 'success' : 'warning'} data-testid="roleplay-total-weight">
                            {__('Total: :n pts', { n: totalWeight })}
                        </Badge>
                        {mandatoryCount > 0 && (
                            <Badge variant="outline">
                                {mandatoryCount === 1
                                    ? __('1 mandatory')
                                    : __(':n mandatory', { n: mandatoryCount })}
                            </Badge>
                        )}
                    </div>
                    <Button
                        type="button"
                        size="xs"
                        variant="outline"
                        disabled={rubric.length >= 12}
                        onClick={addCriterion}
                        data-testid="roleplay-add-criterion"
                    >
                        <Plus className="size-3.5" aria-hidden />
                        {__('Add criterion')}
                    </Button>
                </div>

                {totalWeight !== 100 && (
                    <p className="text-xs text-[var(--ds-text-secondary)]">
                        {__('Tip: a total of 100 points makes the score easy to read, though weights are normalized automatically.')}
                    </p>
                )}

                <div className="grid min-w-0 gap-2.5">
                    {rubric.map((crit, idx) => (
                        <div
                            key={crit.key}
                            className="grid min-w-0 gap-2.5 rounded-lg border border-[var(--ds-border)] p-3"
                            data-testid={`roleplay-criterion-${idx}`}
                        >
                            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                                <Badge variant="outline">{__('Criterion :n', { n: idx + 1 })}</Badge>
                                <div className="flex items-center gap-2">
                                    <label className="flex items-center gap-1.5 text-xs text-[var(--ds-text-secondary)]">
                                        <Switch
                                            checked={Boolean(crit.mandatory)}
                                            onCheckedChange={(checked) => updateCriterion(crit.key, { mandatory: checked })}
                                            aria-label={__('Mandatory criterion')}
                                        />
                                        <span>{__('Mandatory')}</span>
                                    </label>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="ghost"
                                        disabled={rubric.length <= 1}
                                        onClick={() => removeCriterion(crit.key)}
                                        aria-label={__('Remove criterion')}
                                    >
                                        <Trash2 className="size-3.5" aria-hidden />
                                    </Button>
                                </div>
                            </div>

                            <div className="grid min-w-0 gap-2 sm:grid-cols-[1fr_110px]">
                                <Input
                                    value={crit.label}
                                    onChange={(e) => updateCriterion(crit.key, { label: e.target.value })}
                                    placeholder={__('Criterion title (e.g. Verified client identity)')}
                                    maxLength={140}
                                />
                                <NumberInput
                                    min={1}
                                    max={100}
                                    value={crit.weight}
                                    onChange={(e) => updateCriterion(crit.key, { weight: whole(e.target.value, 20) })}
                                    aria-label={__('Weight')}
                                />
                            </div>

                            <Textarea
                                rows={2}
                                value={crit.description}
                                onChange={(e) => updateCriterion(crit.key, { description: e.target.value })}
                                placeholder={__('Expected observable behavior during the oral exchange (optional)')}
                                maxLength={500}
                            />
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}
