import { useState } from 'react';
import { IconCheck as Check, IconCircleCheck as CheckCircle2, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconFlame as Flame, IconSchool as GraduationCap, IconHandStop as Hand, IconChecklist as ListChecks, IconMinus as Minus, IconPlus as Plus, IconDeviceFloppy as Save, IconShieldCheck as ShieldCheck, IconAdjustmentsHorizontal as SlidersHorizontal, IconTarget as Target, IconTrash as Trash2 } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, Textarea } from '../ui/input';
import { Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';

function slugKeyFromLabel(label, fallbackIdx) {
    const clean = String(label || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 32);
    return clean || `question_${fallbackIdx}`;
}

const STARTER_PACKS = () => [
    {
        id: 'saas',
        label: __('B2B SaaS'),
        questions: [
            { id: 'team_size', key: 'team_size', label: __('What is the size of your team?'), required: true },
            { id: 'use_case', key: 'use_case', label: __('What main problem are you looking to solve?'), required: true },
            { id: 'budget', key: 'budget', label: __('Do you already have a budget or a current tool to replace?'), required: false },
            { id: 'timeline', key: 'timeline', label: __('What is your target timeline to get started?'), required: true },
        ],
    },
    {
        id: 'agency',
        label: __('Agency & Services'),
        questions: [
            { id: 'project_goal', key: 'project_goal', label: __('What goal would you like to achieve with this project?'), required: true },
            { id: 'budget', key: 'budget', label: __('What budget range do you have in mind?'), required: true },
            { id: 'timeline', key: 'timeline', label: __('When would you ideally like to launch?'), required: true },
            { id: 'decision_maker', key: 'decision_maker', label: __('Who else is involved in the buying decision?'), required: false },
        ],
    },
    {
        id: 'light',
        label: __('Essential (2 questions)'),
        questions: [
            { id: 'use_case', key: 'use_case', label: __('What main problem are you looking to solve?'), required: true },
            { id: 'timeline', key: 'timeline', label: __('What is your target timeline to get started?'), required: true },
        ],
    },
];

const QUICK_SUGGESTIONS = () => [
    { key: 'team_size', label: __('What is the size of your team?') },
    { key: 'industry', label: __('What is your industry or business model?') },
    { key: 'current_tool', label: __('What tool or process do you currently use?') },
    { key: 'budget', label: __('Do you already have a budget or a current tool to replace?') },
    { key: 'timeline', label: __('What is your target timeline to get started?') },
    { key: 'decision_maker', label: __('Who else is involved in the buying decision?') },
    { key: 'monthly_volume', label: __('What is your expected monthly volume or number of seats?') },
];

const THRESHOLD_PRESETS = () => [
    {
        value: 60,
        label: __('Broad (≥ 60)'),
        desc: __('More hot leads — ideal when starting out'),
    },
    {
        value: 70,
        label: __('Balanced (≥ 70)'),
        desc: __('Recommended for most sales teams'),
        recommended: true,
    },
    {
        value: 80,
        label: __('Selective (≥ 80)'),
        desc: __('Only high-intent prospects ready to buy'),
    },
];

const ONBOARDING_STARTER_PACKS = () => [
    {
        id: 'employee',
        label: __('Internal employee tool'),
        questions: [
            { id: 'role_goal', key: 'role_goal', label: __('What is your role and main goal with this tool?'), required: true },
            { id: 'priority_workflow', key: 'priority_workflow', label: __('Which workflow would you like to master first today?'), required: true },
            { id: 'confidence_check', key: 'confidence_check', label: __('Do you feel comfortable with these steps or want to review any point?'), required: false },
        ],
    },
    {
        id: 'saas_onboarding',
        label: __('SaaS customer activation'),
        questions: [
            { id: 'role_goal', key: 'role_goal', label: __('What do you want to achieve first in the product?'), required: true },
            { id: 'existing_data', key: 'existing_data', label: __('Do you have existing data or a team to import?'), required: false },
            { id: 'confidence_check', key: 'confidence_check', label: __('Are you ready to continue on your own or do you have a question?'), required: true },
        ],
    },
    {
        id: 'quick_check',
        label: __('Quick check (2 points)'),
        questions: [
            { id: 'role_goal', key: 'role_goal', label: __('What is your main objective for this session?'), required: true },
            { id: 'confidence_check', key: 'confidence_check', label: __('Did you complete the key action without any blocker?'), required: true },
        ],
    },
];

const ONBOARDING_SUGGESTIONS = () => [
    { key: 'role_goal', label: __('What is your role and main goal with this tool?') },
    { key: 'priority_workflow', label: __('Which workflow would you like to master first today?') },
    { key: 'blockers', label: __('Did any screen or step feel unclear?') },
    { key: 'confidence_check', label: __('Do you feel comfortable with these steps or want to review any point?') },
];

const ONBOARDING_THRESHOLD_PRESETS = () => [
    {
        value: 60,
        label: __('Flexible (≥ 60)'),
        desc: __('Validates once core steps are explored'),
    },
    {
        value: 70,
        label: __('Balanced (≥ 70)'),
        desc: __('Recommended for most onboarding tracks'),
        recommended: true,
    },
    {
        value: 80,
        label: __('Thorough (≥ 80)'),
        desc: __('Requires full comprehension and autonomy'),
    },
];

const THRESHOLD_MIN = 30;
const THRESHOLD_MAX = 95;
const THRESHOLD_STEP = 5;
const SCALE_TICKS = [0, 25, 50, 75, 100];

/**
 * Modern interactive segmented 0–100 threshold control:
 * - Precision -/+ stepper pill
 * - Floating live callout badge + tactile grip handle aligned on the Warm/Hot seam
 * - Segmented 3-zone spectrum bar (Cold / Warm / Hot) + ruler ticks
 * - Live 3-column zone breakdown cards
 */
function HotLeadThresholdGauge({ value, onChange, isOnboarding = false }) {
    const threshold = Math.max(THRESHOLD_MIN, Math.min(THRESHOLD_MAX, Number(value) || 70));
    const coldPct = Math.min(50, threshold);
    const warmPct = Math.max(0, threshold - coldPct);
    const hotPct = Math.max(0, 100 - threshold);

    const clamp = (n) => Math.max(THRESHOLD_MIN, Math.min(THRESHOLD_MAX, Math.round(n / THRESHOLD_STEP) * THRESHOLD_STEP));

    return (
        <div
            className="grid gap-4 rounded-[var(--ds-radius-card)] bg-surface p-4 shadow-[var(--ds-shadow-card-flat)] sm:p-5"
            data-testid="hot-lead-threshold-gauge"
        >
            {/* Header + precision stepper */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <Label htmlFor="da-threshold" className="text-sm font-medium text-label-1">
                        {isOnboarding ? __('Fine-tune activation threshold') : __('Fine-tune hot lead threshold')}
                    </Label>
                    <p className="mt-0.5 text-xs text-label-3">
                        {isOnboarding
                            ? __('Learners scoring :score/100 or above are marked as activated and autonomous.', { score: threshold })
                            : __('Prospects scoring :score/100 or above are flagged as priority hot leads.', { score: threshold })}
                    </p>
                </div>

                <div className="inline-flex shrink-0 items-center rounded-xl border border-hairline bg-fill-1/60 p-1">
                    <button
                        type="button"
                        onClick={() => onChange(clamp(threshold - THRESHOLD_STEP))}
                        disabled={threshold <= THRESHOLD_MIN}
                        aria-label={__('Decrease threshold by 5 points')}
                        data-testid="threshold-dec-btn"
                        className="grid size-7 place-items-center rounded-lg text-label-2 transition-all hover:bg-surface-2 hover:text-label-1 hover:shadow-[var(--ds-shadow-tile)] disabled:pointer-events-none disabled:opacity-35"
                    >
                        <Minus className="size-3.5" />
                    </button>
                    <span
                        className="min-w-[4.75rem] px-2 text-center text-sm font-semibold tabular-nums text-label-1"
                        data-testid="threshold-value-readout"
                    >
                        <span className="text-primary">{threshold}</span>
                        <span className="text-xs font-normal text-label-3"> / 100</span>
                    </span>
                    <button
                        type="button"
                        onClick={() => onChange(clamp(threshold + THRESHOLD_STEP))}
                        disabled={threshold >= THRESHOLD_MAX}
                        aria-label={__('Increase threshold by 5 points')}
                        data-testid="threshold-inc-btn"
                        className="grid size-7 place-items-center rounded-lg text-label-2 transition-all hover:bg-surface-2 hover:text-label-1 hover:shadow-[var(--ds-shadow-tile)] disabled:pointer-events-none disabled:opacity-35"
                    >
                        <Plus className="size-3.5" />
                    </button>
                </div>
            </div>

            {/* Interactive segmented spectrum track + floating callout + tactile grip handle */}
            <div className="pt-8">
                <div className="group relative flex h-7 items-center">
                    {/* Floating callout anchored directly above the handle */}
                    <div
                        aria-hidden
                        style={{ left: `${threshold}%` }}
                        className="pointer-events-none absolute -top-8 z-10 flex -translate-x-1/2 flex-col items-center transition-[left] duration-150 ease-out"
                    >
                        <span className="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-primary px-2.5 py-0.5 text-[11px] font-semibold tabular-nums text-primary-foreground shadow-[var(--ds-shadow-panel-sm)]">
                            <Flame className="size-3" />≥ {threshold}
                        </span>
                        <span className="-mt-1 size-2 rotate-45 bg-primary" />
                    </div>

                    {/* Segmented 3-zone spectrum bar with clean breathing gaps */}
                    <div className="flex h-3.5 w-full items-stretch gap-1" aria-hidden>
                        {coldPct > 0 && (
                            <div
                                style={{ width: `${coldPct}%` }}
                                className="rounded-l-full rounded-r-sm bg-fill-3 transition-[width] duration-150 ease-out"
                            />
                        )}
                        {warmPct > 0 && (
                            <div
                                style={{ width: `${warmPct}%` }}
                                className="rounded-sm bg-[var(--ds-yellow)] transition-[width] duration-150 ease-out"
                            />
                        )}
                        {hotPct > 0 && (
                            <div
                                style={{ width: `${hotPct}%` }}
                                className={cn(
                                    'rounded-r-full bg-gradient-to-r from-[var(--ds-brand)] to-[var(--ds-brand-emphasized)] transition-[width] duration-150 ease-out',
                                    coldPct === 0 && warmPct === 0 ? 'rounded-l-full' : 'rounded-l-sm',
                                )}
                            />
                        )}
                    </div>

                    {/* Accessible full-range overlay (keyboard, touch, pointer drag & click) */}
                    <input
                        id="da-threshold"
                        type="range"
                        min={0}
                        max={100}
                        step={THRESHOLD_STEP}
                        value={threshold}
                        onChange={(e) => onChange(clamp(Number(e.target.value)))}
                        className="peer absolute inset-0 z-20 h-full w-full cursor-ew-resize opacity-0"
                    />

                    {/* Elevated tactile circular grip handle pinned on the Warm/Hot seam */}
                    <span
                        aria-hidden
                        style={{ left: `${threshold}%` }}
                        className="pointer-events-none absolute top-1/2 z-10 grid size-6 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full border-2 border-primary bg-surface-2 shadow-[var(--ds-shadow-panel-sm)] transition-[left,transform] duration-150 ease-out group-hover:scale-110 peer-active:scale-95 peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2"
                    >
                        <span className="flex items-center gap-0.5">
                            <span className="h-2.5 w-0.5 rounded-full bg-primary/75" />
                            <span className="h-2.5 w-0.5 rounded-full bg-primary/75" />
                        </span>
                    </span>
                </div>

                {/* Proportional 0–100 ruler ticks */}
                <div className="relative mt-1.5 h-5 select-none" aria-hidden>
                    {SCALE_TICKS.map((tick) => (
                        <span
                            key={tick}
                            style={{ left: `${tick}%` }}
                            className={cn(
                                'absolute top-0 flex flex-col items-center text-[11px] tabular-nums text-label-3',
                                tick === 0 && 'items-start',
                                tick > 0 && tick < 100 && '-translate-x-1/2',
                                tick === 100 && '-translate-x-full items-end',
                            )}
                        >
                            <span className="mb-0.5 h-1.5 w-px bg-stroke" />
                            {tick}
                        </span>
                    ))}
                </div>
            </div>

            {/* 3-column live zone breakdown */}
            <div className={cn('grid gap-2', warmPct > 0 ? 'sm:grid-cols-3' : 'sm:grid-cols-2')}>
                <div className="rounded-xl border border-hairline bg-fill-1/40 px-3 py-2.5">
                    <div className="flex items-center justify-between gap-2">
                        <span className="inline-flex items-center gap-1.5 text-xs font-medium text-label-2">
                            <span className="size-2 rounded-full bg-label-4" aria-hidden />
                            {isOnboarding ? __('Needs follow-up') : __('Cold')}
                        </span>
                        <span className="text-xs font-semibold tabular-nums text-label-2">
                            0–{Math.max(0, coldPct - 1)}
                        </span>
                    </div>
                    <p className="mt-1 text-[11px] text-label-3">
                        {isOnboarding ? __('Incomplete steps or blockers detected') : __('Low fit — no urgent follow-up')}
                    </p>
                </div>

                {warmPct > 0 && (
                    <div className="rounded-xl border border-[color-mix(in_srgb,var(--ds-yellow)_25%,transparent)] bg-[var(--ds-yellow-bg)] px-3 py-2.5">
                        <div className="flex items-center justify-between gap-2">
                            <span className="inline-flex items-center gap-1.5 text-xs font-medium text-label-1">
                                <span className="size-2 rounded-full bg-[var(--ds-yellow)]" aria-hidden />
                                {isOnboarding ? __('In progress') : __('Warm lead')}
                            </span>
                            <span className="text-xs font-semibold tabular-nums text-[var(--ds-yellow)]">
                                {coldPct}–{threshold - 1}
                            </span>
                        </div>
                        <p className="mt-1 text-[11px] text-label-3">
                            {isOnboarding ? __('Good progress — minor point to reinforce') : __('Interested — nurture by email')}
                        </p>
                    </div>
                )}

                <div className="rounded-xl border border-primary/30 bg-primary/8 px-3 py-2.5">
                    <div className="flex items-center justify-between gap-2">
                        <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-label-1">
                            <span className="size-2 rounded-full bg-primary" aria-hidden />
                            {isOnboarding ? __('Activated') : __('Hot')}
                        </span>
                        <span className="text-xs font-semibold tabular-nums text-primary">
                            ≥ {threshold}
                        </span>
                    </div>
                    <p className="mt-1 text-[11px] text-primary/80">
                        {isOnboarding ? __('Autonomous — ready to use the product') : __('Priority — alert team & follow up')}
                    </p>
                </div>
            </div>
        </div>
    );
}

/**
 * Step 3: Methodical, beginner-friendly Qualification & Lead Scoring panel.
 * 1) Pick a ready starter pack or simple plain-language questions (CRM keys auto-generated and tucked in Advanced).
 * 2) Choose when a prospect counts as a Hot Lead via 3 simple presets + visual 0-100 bar + optional ICP guidance.
 */
export function DemoQualificationPanel({ webinar, meta, savedMeta, setMeta, saving, onSave }) {
    const [showCrmKeys, setShowCrmKeys] = useState(false);
    const [showScoringDetails, setShowScoringDetails] = useState(false);

    const agentMode = webinar?.agent_mode || meta?.agent_mode || 'sales';
    const isOnboarding = agentMode === 'onboarding';
    const isWebinar = agentMode === 'webinar';
    const agentName = webinar?.agent_name || (isOnboarding ? 'Alex' : isWebinar ? 'Clara' : 'Aria');
    const questions = meta.qualification_questions || [];
    const threshold = Number(meta.hot_score_threshold ?? 70);
    const scoringCriteria = meta.live_demo_config?.scoring_criteria || '';
    const autoCompleteLesson = meta.live_demo_config?.auto_complete_lesson !== false;
    const qaDurationMin = Number(meta.webinar_config?.qa_duration_min ?? 5);
    const defaultGuardrails = {
        hand_raise_enabled: true,
        approval_mode: 'auto',
        max_turn_sec: 45,
        cooldown_sec: 90,
        max_turns_per_attendee: 3,
        silence_cutoff_sec: 12,
        ai_moderation_enabled: true,
        broadcast_speaker_audio: true,
    };
    const floorGuardrails = { ...defaultGuardrails, ...(meta.webinar_config?.floor_guardrails || {}) };
    const savedFloorGuardrails = { ...defaultGuardrails, ...(savedMeta?.webinar_config?.floor_guardrails || {}) };
    const updateGuardrails = (patch) => setMeta((m) => ({
        ...m,
        webinar_config: {
            ...(m.webinar_config || { deck_pages: [], qa_duration_min: 5, recurrence: { type: 'none', days: [2, 4], time: '17:00', skip_holidays: false } }),
            floor_guardrails: {
                ...defaultGuardrails,
                ...(m.webinar_config?.floor_guardrails || {}),
                ...patch,
            },
        },
    }));

    const dirty = Boolean(savedMeta && (
        JSON.stringify(meta.qualification_questions || []) !== JSON.stringify(savedMeta.qualification_questions || [])
        || Number(meta.hot_score_threshold ?? 70) !== Number(savedMeta.hot_score_threshold ?? 70)
        || (meta.live_demo_config?.scoring_criteria || '') !== (savedMeta.live_demo_config?.scoring_criteria || '')
        || Boolean(meta.live_demo_config?.auto_complete_lesson !== false) !== Boolean(savedMeta.live_demo_config?.auto_complete_lesson !== false)
        || Number(meta.webinar_config?.qa_duration_min ?? 5) !== Number(savedMeta.webinar_config?.qa_duration_min ?? 5)
        || JSON.stringify(floorGuardrails) !== JSON.stringify(savedFloorGuardrails)
    ));

    if (isWebinar) {
        return (
            <div className="grid gap-5" data-testid="webinar-qa-settings">
                {/* Priority Raise-Hand Mic & Anti-Abuse Guardrails Card */}
                <Card className="grid gap-4 p-5 sm:p-6" data-testid="webinar-floor-guardrails-card">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="flex items-start gap-3">
                            <span className="mt-0.5 grid size-8 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary">
                                <Hand className="size-4" />
                            </span>
                            <div className="min-w-0">
                                <h2 className="text-base font-semibold text-label-1">{__('Raise hand & live microphone guardrails')}</h2>
                                <p className="mt-0.5 text-xs text-muted-foreground">
                                    {'Un seul présentateur parle en direct à tous les participants. Lever la main donne la priorité au micro, avec des garde-fous automatiques.'}
                                </p>
                            </div>
                        </div>
                        <div className="flex items-center gap-2">
                            <Label htmlFor="wb-hand-raise-enabled" className="text-xs font-medium text-label-2">
                                {floorGuardrails.hand_raise_enabled ? __('Enabled') : __('Disabled')}
                            </Label>
                            <Switch
                                id="wb-hand-raise-enabled"
                                checked={floorGuardrails.hand_raise_enabled}
                                onCheckedChange={(v) => updateGuardrails({ hand_raise_enabled: Boolean(v) })}
                                data-testid="wb-hand-raise-toggle"
                            />
                        </div>
                    </div>

                    {floorGuardrails.hand_raise_enabled && (
                        <div className="grid gap-4 border-t border-hairline pt-4">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-approval-mode">{__('Microphone floor attribution')}</Label>
                                    <Select
                                        id="wb-approval-mode"
                                        value={floorGuardrails.approval_mode}
                                        onValueChange={(v) => updateGuardrails({ approval_mode: v })}
                                        options={[
                                            { value: 'auto', label: __('Automatic queue with guardrails (recommended)') },
                                            { value: 'host_approval', label: __('Manual approval by host') },
                                            { value: 'qa_only', label: __('During Q&A phase only') },
                                        ]}
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-max-turn-sec">{__('Max speaking time per turn (seconds)')}</Label>
                                    <Input
                                        id="wb-max-turn-sec"
                                        type="number"
                                        min={15}
                                        max={120}
                                        value={floorGuardrails.max_turn_sec}
                                        onChange={(e) => updateGuardrails({ max_turn_sec: Math.max(15, Math.min(120, Number(e.target.value) || 45)) })}
                                    />
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-cooldown-sec">{__('Cooldown between turns (s)')}</Label>
                                    <Input
                                        id="wb-cooldown-sec"
                                        type="number"
                                        min={0}
                                        max={600}
                                        value={floorGuardrails.cooldown_sec}
                                        onChange={(e) => updateGuardrails({ cooldown_sec: Math.max(0, Math.min(600, Number(e.target.value) || 0)) })}
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-max-turns">{__('Max turns per attendee')}</Label>
                                    <Input
                                        id="wb-max-turns"
                                        type="number"
                                        min={1}
                                        max={10}
                                        value={floorGuardrails.max_turns_per_attendee}
                                        onChange={(e) => updateGuardrails({ max_turns_per_attendee: Math.max(1, Math.min(10, Number(e.target.value) || 3)) })}
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-silence-sec">{__('Silence auto-cutoff (s)')}</Label>
                                    <Input
                                        id="wb-silence-sec"
                                        type="number"
                                        min={5}
                                        max={30}
                                        value={floorGuardrails.silence_cutoff_sec}
                                        onChange={(e) => updateGuardrails({ silence_cutoff_sec: Math.max(5, Math.min(30, Number(e.target.value) || 12)) })}
                                    />
                                </div>
                            </div>

                            <div className="grid gap-2.5 sm:grid-cols-2">
                                <div className="flex items-center justify-between gap-3 rounded-xl border border-hairline bg-fill-1/40 px-3.5 py-2.5">
                                    <div className="min-w-0">
                                        <p className="flex items-center gap-1.5 text-xs font-semibold text-label-1">
                                            <ShieldCheck className="size-3.5 text-primary" />
                                            {__('AI anti-abuse & anti-jailbreak cutoff')}
                                        </p>
                                        <p className="mt-0.5 text-[11px] text-label-3">
                                            {__('Immediately cuts and mutes disruptive speech, spam, or prompt-injection attempts.')}
                                        </p>
                                    </div>
                                    <Switch
                                        checked={floorGuardrails.ai_moderation_enabled}
                                        onCheckedChange={(v) => updateGuardrails({ ai_moderation_enabled: Boolean(v) })}
                                        aria-label={__('AI anti-abuse & anti-jailbreak cutoff')}
                                    />
                                </div>
                                <div className="flex items-center justify-between gap-3 rounded-xl border border-hairline bg-fill-1/40 px-3.5 py-2.5">
                                    <div className="min-w-0">
                                        <p className="text-xs font-semibold text-label-1">{__('Room hears active speaker live')}</p>
                                        <p className="mt-0.5 text-[11px] text-label-3">
                                            {__('Broadcasts the raised-hand speaker’s voice to all other attendees as well as :agent.', { agent: agentName })}
                                        </p>
                                    </div>
                                    <Switch
                                        checked={floorGuardrails.broadcast_speaker_audio}
                                        onCheckedChange={(v) => updateGuardrails({ broadcast_speaker_audio: Boolean(v) })}
                                        aria-label={__('Room hears active speaker live')}
                                    />
                                </div>
                            </div>
                        </div>
                    )}
                </Card>

                <Card className="grid gap-4 p-5 sm:p-6">
                    <div className="flex items-start gap-3">
                        <span className="mt-0.5 grid size-8 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary">
                            <ListChecks className="size-4" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <h2 className="text-base font-semibold text-label-1">{__('Live Q&A & moderation')}</h2>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                {__('Attendees submit written questions and upvote (+1) the ones they want :agent to answer out loud by name.', { agent: agentName })}
                            </p>
                        </div>
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="wb-step3-qa-min">{__('Dedicated Q&A duration (minutes)')}</Label>
                            <Input
                                id="wb-step3-qa-min"
                                type="number"
                                min={0}
                                max={30}
                                value={qaDurationMin}
                                onChange={(e) => setMeta((m) => ({
                                    ...m,
                                    webinar_config: {
                                        ...(m.webinar_config || { deck_pages: [], recurrence: { type: 'none', days: [2, 4], time: '17:00', skip_holidays: false } }),
                                        qa_duration_min: Math.max(0, Math.min(30, Number(e.target.value) || 0)),
                                    },
                                }))}
                            />
                            <p className="text-xs text-label-3">{__('Opened automatically after the last slide (0 disables Q&A block).')}</p>
                        </div>
                        <div className="grid content-start gap-1.5 rounded-xl border border-hairline bg-fill-1/40 p-3.5 text-xs text-label-2">
                            <p className="font-semibold text-label-1">{__('Active AI protections')}</p>
                            <p className="flex items-center gap-1.5"><Check className="size-3.5 text-primary" />{__('Automatic anti-spam & off-topic filtering')}</p>
                            <p className="flex items-center gap-1.5"><Check className="size-3.5 text-primary" />{__('Similar questions merged automatically (+1 vote)')}</p>
                            <p className="flex items-center gap-1.5"><Check className="size-3.5 text-primary" />{__('Spoken answers grounded in your Knowledge Base')}</p>
                        </div>
                    </div>

                    <div className="grid gap-1.5 border-t border-hairline pt-4">
                        <Label htmlFor="wb-qa-guidelines">{__('Q&A boundaries & follow-up instructions')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                        <Textarea
                            id="wb-qa-guidelines"
                            rows={3}
                            value={scoringCriteria}
                            onChange={(e) => setMeta((m) => ({
                                ...m,
                                live_demo_config: { ...(m.live_demo_config || {}), scoring_criteria: e.target.value },
                            }))}
                            placeholder={__('e.g. Never quote custom enterprise discounts live; invite attendees to click the CTA link for a tailored quote.')}
                        />
                    </div>
                </Card>

                <div
                    className={cn(
                        'flex flex-wrap items-center justify-between gap-3 px-4 py-3 transition-shadow',
                        dirty
                            ? 'sticky bottom-3 z-20 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] shadow-[var(--ds-shadow-composer)]'
                            : 'rounded-lg border border-hairline bg-fill-1/40',
                    )}
                >
                    <div className="flex items-center gap-2 text-xs text-label-2">
                        {dirty ? (
                            <>
                                <span className="size-2 shrink-0 rounded-full bg-warning" aria-hidden />
                                <span className="font-medium text-label-1">{__('Unsaved changes')}</span>
                            </>
                        ) : (
                            <>
                                <Check className="size-3.5 shrink-0 text-success" aria-hidden />
                                <span>{__('All changes saved')}</span>
                            </>
                        )}
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        variant={dirty ? 'default' : 'outline'}
                        busy={saving}
                        disabled={!dirty}
                        onClick={() => onSave?.()}
                    >
                        <Save className="size-3.5" />{__('Save Q&A settings')}
                    </Button>
                </div>
            </div>
        );
    }

    const existingKeys = new Set(questions.map((q) => (q.key || '').toLowerCase()));
    const suggestionSource = isOnboarding ? ONBOARDING_SUGGESTIONS() : QUICK_SUGGESTIONS();
    const availableSuggestions = suggestionSource.filter((s) => !existingKeys.has(s.key));
    const starterPacks = isOnboarding ? ONBOARDING_STARTER_PACKS() : STARTER_PACKS();
    const thresholdPresets = isOnboarding ? ONBOARDING_THRESHOLD_PRESETS() : THRESHOLD_PRESETS();

    const applyPack = (pack) => {
        setMeta((m) => ({
            ...m,
            qualification_questions: pack.questions.map((q) => ({ ...q })),
        }));
    };

    const addEmptyQuestion = () => {
        const nextIdx = questions.length + 1;
        setMeta((m) => ({
            ...m,
            qualification_questions: [
                ...(m.qualification_questions || []),
                { id: `q_${Date.now()}_${nextIdx}`, key: `question_${nextIdx}`, label: '', required: true, autoKey: true },
            ],
        }));
    };

    const addSuggestion = (s) => {
        setMeta((m) => ({
            ...m,
            qualification_questions: [
                ...(m.qualification_questions || []),
                { id: s.key, key: s.key, label: s.label, required: false },
            ],
        }));
    };

    const updateQuestion = (idx, patch) => {
        setMeta((m) => ({
            ...m,
            qualification_questions: (m.qualification_questions || []).map((q, i) => {
                if (i !== idx) return q;
                const next = { ...q, ...patch };
                if (patch.label !== undefined && (q.autoKey || /^question_\d+$/.test(q.key || ''))) {
                    next.key = slugKeyFromLabel(patch.label, idx + 1);
                    next.autoKey = true;
                }
                if (patch.key !== undefined) {
                    next.autoKey = false;
                }
                return next;
            }),
        }));
    };

    const removeQuestion = (idx) => {
        setMeta((m) => ({
            ...m,
            qualification_questions: (m.qualification_questions || []).filter((_, i) => i !== idx),
        }));
    };

    const setThreshold = (val) => {
        setMeta((m) => ({ ...m, hot_score_threshold: Number(val) }));
    };

    const setScoringCriteria = (val) => {
        setMeta((m) => ({
            ...m,
            live_demo_config: {
                ...(m.live_demo_config || {}),
                scoring_criteria: val,
            },
        }));
    };

    return (
        <div className="grid gap-5" data-testid="demo-step-qualification">
            {/* STEP 1 OF 2: QUESTIONS TO ASK NATURALLY */}
            <Card className="grid gap-5 p-5 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2">
                            <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/12 text-xs font-semibold text-primary">1</span>
                            <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                                <ListChecks className="size-4 text-primary" />
                                {isOnboarding
                                    ? __('What should :agent check during onboarding?', { agent: agentName })
                                    : __('What should :agent ask during the demo?', { agent: agentName })}
                            </h2>
                        </div>
                        <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                            {isOnboarding
                                ? __('Define the checkpoints :agent uses to adapt the walkthrough and confirm the user is comfortable.', { agent: agentName })
                                : __('Pick the key details to gather naturally in conversation. Start from a ready template or edit in plain words.')}
                        </p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={addEmptyQuestion} data-testid="add-qual-question-btn">
                        <Plus className="size-3.5" />{isOnboarding ? __('Add checkpoint') : __('Add question')}
                    </Button>
                </div>

                {/* One-click starter packs — aligned with Step 4 CRM chips */}
                <div className="flex flex-wrap items-center gap-1.5" data-testid="qual-starter-packs">
                    <span className="text-xs text-label-3">{__('Starter templates:')}</span>
                    {starterPacks.map((pack) => (
                        <button
                            key={pack.id}
                            type="button"
                            onClick={() => applyPack(pack)}
                            data-testid={`qual-pack-${pack.id}`}
                            className="rounded-full border border-hairline bg-surface px-2.5 py-1 text-xs text-label-2 transition-colors hover:border-primary/30 hover:bg-primary/5 hover:text-label-1"
                        >
                            + {pack.label}
                        </button>
                    ))}
                </div>

                {/* Clean numbered list of questions */}
                {questions.length === 0 ? (
                    <div className="rounded-xl border border-dashed border-stroke p-6 text-center">
                        <p className="text-sm font-medium text-label-1">{__('No qualification question yet')}</p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {__('Choose a starter template above or add your first question so :agent knows what to ask prospects.', { agent: agentName })}
                        </p>
                    </div>
                ) : (
                    <div className="grid gap-2" data-testid="qual-questions-list">
                        {questions.map((q, idx) => (
                            <div
                                key={q.id || idx}
                                className="grid gap-2 rounded-xl border border-hairline bg-surface p-3 transition-colors hover:border-stroke"
                            >
                                <div className="flex flex-wrap items-center gap-2 sm:flex-nowrap">
                                    <span className="grid size-6 shrink-0 place-items-center rounded-md bg-fill-1 text-xs font-semibold tabular-nums text-label-2">
                                        {idx + 1}
                                    </span>
                                    <Input
                                        value={q.label || ''}
                                        onChange={(e) => updateQuestion(idx, { label: e.target.value })}
                                        placeholder={__('e.g. What is the size of your team?')}
                                        className="min-w-0 flex-1"
                                    />
                                    <div className="flex shrink-0 items-center gap-1.5">
                                        <button
                                            type="button"
                                            onClick={() => updateQuestion(idx, { required: !q.required })}
                                            className={cn(
                                                'inline-flex h-9 items-center rounded-md border px-2.5 text-xs font-medium transition-colors',
                                                q.required
                                                    ? 'border-primary/30 bg-primary/8 text-primary hover:bg-primary/14'
                                                    : 'border-hairline bg-fill-1/50 text-label-2 hover:bg-fill-1 hover:text-label-1',
                                            )}
                                        >
                                            {q.required ? __('Essential') : __('Bonus')}
                                        </button>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="text-destructive"
                                            onClick={() => removeQuestion(idx)}
                                            aria-label={__('Delete')}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </div>
                                </div>

                                {showCrmKeys && (
                                    <div className="flex items-center gap-2 pl-8">
                                        <span className="shrink-0 text-[11px] text-label-3">{__('CRM key')} :</span>
                                        <Input
                                            value={q.key || ''}
                                            onChange={(e) => updateQuestion(idx, { key: e.target.value })}
                                            className="h-7 max-w-[220px] font-mono text-xs"
                                            placeholder="team_size"
                                        />
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>
                )}

                {/* Deduplicated quick-add suggestions */}
                {availableSuggestions.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="text-xs text-label-3">{__('Ideas to add:')}</span>
                        {availableSuggestions.slice(0, 4).map((preset) => (
                            <button
                                key={preset.key}
                                type="button"
                                onClick={() => addSuggestion(preset)}
                                className="rounded-full border border-hairline bg-surface px-2.5 py-1 text-xs text-label-2 transition-colors hover:border-primary/30 hover:bg-primary/5 hover:text-label-1"
                            >
                                + {preset.label}
                            </button>
                        ))}
                    </div>
                )}

                {/* Optional CRM keys toggle — only in Sales/Webinar mode */}
                {!isOnboarding && (
                    <div className="border-t border-hairline pt-3">
                        <button
                            type="button"
                            onClick={() => setShowCrmKeys((v) => !v)}
                            aria-expanded={showCrmKeys}
                            data-testid="toggle-crm-keys-btn"
                            className="inline-flex items-center gap-1.5 text-xs font-medium text-label-3 transition-colors hover:text-label-1"
                        >
                            <SlidersHorizontal className="size-3.5" />
                            {showCrmKeys ? __('Hide CRM field keys') : __('Advanced CRM options (field keys)')}
                        </button>
                    </div>
                )}
            </Card>

            {/* STEP 2 OF 2: VALIDATION / HOT LEAD THRESHOLD */}
            <Card className="grid gap-5 p-5 sm:p-6">
                <div>
                    <div className="flex items-center gap-2">
                        <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/12 text-xs font-semibold text-primary">2</span>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                            {isOnboarding ? <GraduationCap className="size-4 text-primary" /> : <Target className="size-4 text-primary" />}
                            {isOnboarding
                                ? __('How should :agent validate mastery?', { agent: agentName })
                                : __('How should :agent spot hot leads?', { agent: agentName })}
                        </h2>
                    </div>
                    <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                        {isOnboarding
                            ? __('After each session, the AI scores comprehension and completed steps out of 100 to flag autonomous learners and blockers.')
                            : __('After each call, the AI scores the prospect out of 100 so you immediately know who to call back first.')}
                    </p>
                </div>

                {isOnboarding && (
                    <div className="flex items-start justify-between gap-4 rounded-xl border border-hairline bg-fill-1/40 p-3.5">
                        <div className="grid gap-0.5">
                            <p className="text-sm font-medium text-label-1">{__('Automatically complete E-learning lesson')}</p>
                            <p className="text-xs text-muted-foreground">
                                {__('When an employee finishes this session from a course or path, the lesson is marked complete automatically (unlocking the next lesson and certificate).')}
                            </p>
                        </div>
                        <Switch
                            checked={autoCompleteLesson}
                            onCheckedChange={(checked) => setMeta((m) => ({
                                ...m,
                                live_demo_config: { ...(m.live_demo_config || {}), auto_complete_lesson: checked },
                            }))}
                            aria-label={__('Automatically complete E-learning lesson')}
                        />
                    </div>
                )}

                {/* 3 simple one-click threshold presets */}
                <div className="grid gap-2.5 sm:grid-cols-3" role="radiogroup" aria-label={isOnboarding ? __('Activation threshold') : __('Hot lead threshold')} data-testid="qual-threshold-presets">
                    {thresholdPresets.map((p) => {
                        const active = threshold === p.value;
                        return (
                            <button
                                key={p.value}
                                type="button"
                                role="radio"
                                aria-checked={active}
                                onClick={() => setThreshold(p.value)}
                                data-testid={`qual-threshold-${p.value}`}
                                className={cn(
                                    'flex items-start gap-2.5 rounded-xl border p-3.5 text-left transition-all',
                                    active
                                        ? 'border-primary bg-primary/8 ring-1 ring-primary/25'
                                        : 'border-hairline bg-surface hover:border-stroke hover:bg-fill-1/40',
                                )}
                            >
                                <span className={cn('mt-0.5 grid size-7 shrink-0 place-items-center rounded-lg', active ? 'bg-primary text-primary-foreground' : 'bg-fill-1 text-label-2')}>
                                    {isOnboarding ? <CheckCircle2 className="size-3.5" /> : <Flame className="size-3.5" />}
                                </span>
                                <div className="min-w-0">
                                    <p className="text-xs font-semibold text-label-1">{p.label}</p>
                                    <p className="mt-0.5 text-[11px] leading-snug text-label-3">{p.desc}</p>
                                </div>
                            </button>
                        );
                    })}
                </div>

                {/* Modern interactive segmented 0-100 gauge */}
                <HotLeadThresholdGauge value={threshold} onChange={setThreshold} isOnboarding={isOnboarding} />

                {/* Optional plain-language validation / ICP criteria */}
                <div className="grid gap-1.5">
                    <Label htmlFor="da-icp">
                        {isOnboarding ? __('Validation criteria') : __('Who is your ideal customer?')} <span className="font-normal text-label-3">({__('optional')})</span>
                    </Label>
                    <Textarea
                        id="da-icp"
                        rows={2}
                        value={scoringCriteria}
                        onChange={(e) => setScoringCriteria(e.target.value)}
                        placeholder={isOnboarding
                            ? __('e.g. User should create their first item and understand how to invite colleagues before finishing.')
                            : __('e.g. Company with 10+ employees looking to automate workflows within 3 months. Students or personal projects are not priority.')}
                        maxLength={600}
                    />
                    <p className="text-xs text-label-3">
                        {isOnboarding
                            ? __('Write in plain words what successful onboarding looks like — the AI uses this to adjust the /100 score.')
                            : __('Write in plain words what makes a great prospect for you — the AI uses this to adjust the /100 score.')}
                    </p>
                </div>

                {/* Collapsible scoring formula explanation */}
                <div className="border-t border-hairline pt-3">
                    <button
                        type="button"
                        onClick={() => setShowScoringDetails((v) => !v)}
                        aria-expanded={showScoringDetails}
                        className="flex items-center gap-1.5 text-xs font-medium text-label-2 hover:text-label-1"
                    >
                        {showScoringDetails ? <ChevronDown className="size-3.5 text-label-3" /> : <ChevronRight className="size-3.5 text-label-3" />}
                        {__('How is the /100 score calculated?')}
                    </button>
                    {showScoringDetails && (
                        <div className="mt-3 grid gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
                            {(isOnboarding ? [
                                [__('Comprehension'), __('25 pts'), __('Clarity of answers to onboarding checkpoints')],
                                [__('Steps completed'), __('25 pts'), __('Share of guided steps completed during the walkthrough')],
                                [__('Autonomy'), __('25 pts'), __('Ease navigating the tool and handling user steps')],
                                [__('Engagement'), __('25 pts'), __('Questions asked and active participation')],
                            ] : [
                                [__('Product fit'), __('25 pts'), __('Match between prospect use case and your product')],
                                [__('Budget'), __('25 pts'), __('Available budget or current paid tool to replace')],
                                [__('Urgency'), __('25 pts'), __('Project timeline and priority level')],
                                [__('Buying intent'), __('25 pts'), __('Questions asked, engagement and requested next steps')],
                            ]).map(([title, pts, desc]) => (
                                <div key={title} className="rounded-lg border border-hairline bg-surface p-3">
                                    <div className="flex items-center justify-between gap-2">
                                        <p className="text-xs font-semibold text-label-1">{title}</p>
                                        <span className="text-[11px] font-medium text-primary">{pts}</span>
                                    </div>
                                    <p className="mt-1 text-xs text-label-3">{desc}</p>
                                </div>
                            ))}
                        </div>
                    )}
                </div>

                {/* Unified save bar */}
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-hairline pt-4">
                    <div className="flex items-center gap-2 text-xs text-label-2">
                        {dirty ? (
                            <>
                                <span className="size-2 shrink-0 rounded-full bg-warning" aria-hidden />
                                <span className="font-medium text-label-1">{__('Unsaved changes')}</span>
                            </>
                        ) : (
                            <>
                                <Check className="size-3.5 shrink-0 text-success" aria-hidden />
                                <span>{__('All changes saved')}</span>
                            </>
                        )}
                    </div>
                    <Button
                        type="button"
                        variant={dirty ? 'default' : 'outline'}
                        busy={saving}
                        onClick={onSave}
                        data-testid="save-qualification-btn"
                    >
                        <Save className="size-4" aria-hidden />
                        {isOnboarding ? __('Save validation settings') : __('Save qualification & scoring')}
                    </Button>
                </div>
            </Card>
        </div>
    );
}
