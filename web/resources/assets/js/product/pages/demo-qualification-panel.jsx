import { useState } from 'react';
import {
    Check, ChevronDown, ChevronRight, Flame, ListChecks, Plus, Save, SlidersHorizontal, Sparkles, Target, Trash2,
} from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';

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

/**
 * Step 3: Methodical, beginner-friendly Qualification & Lead Scoring panel.
 * 1) Pick a ready starter pack or simple plain-language questions (CRM keys auto-generated and tucked in Advanced).
 * 2) Choose when a prospect counts as a Hot Lead via 3 simple presets + visual 0-100 bar + optional ICP guidance.
 */
export function DemoQualificationPanel({ webinar, meta, savedMeta, setMeta, saving, onSave }) {
    const [showCrmKeys, setShowCrmKeys] = useState(false);
    const [showScoringDetails, setShowScoringDetails] = useState(false);

    const agentName = webinar?.agent_name || 'Aria';
    const questions = meta.qualification_questions || [];
    const threshold = Number(meta.hot_score_threshold ?? 70);
    const scoringCriteria = meta.live_demo_config?.scoring_criteria || '';

    const dirty = Boolean(savedMeta && (
        JSON.stringify(meta.qualification_questions || []) !== JSON.stringify(savedMeta.qualification_questions || [])
        || Number(meta.hot_score_threshold ?? 70) !== Number(savedMeta.hot_score_threshold ?? 70)
        || (meta.live_demo_config?.scoring_criteria || '') !== (savedMeta.live_demo_config?.scoring_criteria || '')
    ));

    const existingKeys = new Set(questions.map((q) => (q.key || '').toLowerCase()));
    const availableSuggestions = QUICK_SUGGESTIONS().filter((s) => !existingKeys.has(s.key));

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

    // Visual bar widths for Cold (<50) / Warm (50..threshold-1) / Hot (threshold..100)
    const coldPct = Math.min(50, threshold);
    const warmPct = Math.max(0, threshold - coldPct);
    const hotPct = Math.max(0, 100 - threshold);

    return (
        <div className="grid gap-5" data-testid="demo-step-qualification">
            {/* STEP 1 OF 2: QUESTIONS TO ASK NATURALLY */}
            <Card className="grid gap-5 p-5 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2">
                            <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/12 text-xs font-semibold text-primary">1</span>
                            <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                                <ListChecks className="size-4 text-primary" />{__('What should :agent ask during the demo?', { agent: agentName })}
                            </h2>
                        </div>
                        <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                            {__('Pick the key details to gather naturally in conversation. Start from a ready template or edit in plain words.')}
                        </p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={addEmptyQuestion} data-testid="add-qual-question-btn">
                        <Plus className="size-3.5" />{__('Add question')}
                    </Button>
                </div>

                {/* One-click starter packs */}
                <div className="flex flex-wrap items-center gap-2 rounded-xl border border-hairline bg-fill-1/40 p-2.5" data-testid="qual-starter-packs">
                    <span className="px-1.5 text-xs font-medium text-label-2">{__('Starter templates:')}</span>
                    {STARTER_PACKS().map((pack) => (
                        <Button
                            key={pack.id}
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => applyPack(pack)}
                            data-testid={`qual-pack-${pack.id}`}
                        >
                            <Sparkles className="size-3 text-primary" />{pack.label}
                        </Button>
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

                {/* Optional CRM keys toggle — hidden by default for beginners */}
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
            </Card>

            {/* STEP 2 OF 2: WHEN IS A LEAD HOT? */}
            <Card className="grid gap-5 p-5 sm:p-6">
                <div>
                    <div className="flex items-center gap-2">
                        <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/12 text-xs font-semibold text-primary">2</span>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                            <Target className="size-4 text-primary" />{__('How should :agent spot hot leads?', { agent: agentName })}
                        </h2>
                    </div>
                    <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                        {__('After each call, the AI scores the prospect out of 100 so you immediately know who to call back first.')}
                    </p>
                </div>

                {/* 3 simple one-click threshold presets */}
                <div className="grid gap-2.5 sm:grid-cols-3" role="radiogroup" aria-label={__('Hot lead threshold')} data-testid="qual-threshold-presets">
                    {THRESHOLD_PRESETS().map((p) => {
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
                                    <Flame className="size-3.5" />
                                </span>
                                <div className="min-w-0">
                                    <p className="text-xs font-semibold text-label-1">{p.label}</p>
                                    <p className="mt-0.5 text-[11px] leading-snug text-label-3">{p.desc}</p>
                                </div>
                            </button>
                        );
                    })}
                </div>

                {/* Visual 0-100 gauge + fine slider */}
                <div className="grid gap-3 rounded-xl border border-hairline bg-fill-1/35 p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <Label htmlFor="da-threshold" className="text-xs font-medium text-label-2">{__('Fine-tune hot lead threshold')}</Label>
                        <span className="text-base font-semibold tabular-nums text-primary">{threshold} / 100</span>
                    </div>

                    {/* Single unified 0-100 interactive gauge with thumb pinned to the Hot threshold seam */}
                    <div className="relative flex h-6 items-center">
                        <div className="flex h-2.5 w-full overflow-hidden rounded-full bg-fill-2" aria-hidden>
                            {coldPct > 0 && <div style={{ width: `${coldPct}%` }} className="bg-label-4/40 transition-all duration-150" />}
                            {warmPct > 0 && <div style={{ width: `${warmPct}%` }} className="bg-amber-400/85 transition-all duration-150" />}
                            {hotPct > 0 && <div style={{ width: `${hotPct}%` }} className="bg-primary transition-all duration-150" />}
                        </div>
                        <input
                            id="da-threshold"
                            type="range"
                            min={0}
                            max={100}
                            step={5}
                            value={threshold}
                            onChange={(e) => setThreshold(Math.max(30, Math.min(95, Number(e.target.value))))}
                            className="peer absolute inset-0 z-10 h-full w-full cursor-pointer opacity-0"
                        />
                        <span
                            aria-hidden
                            style={{ left: `${threshold}%` }}
                            className="pointer-events-none absolute top-1/2 size-5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-primary bg-surface shadow-sm transition-all duration-150 peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2"
                        />
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge variant="default">{__('Cold')}: 0–{Math.max(0, coldPct - 1)}</Badge>
                            {warmPct > 0 && <Badge variant="warning">{__('Warm lead')}: {coldPct}–{threshold - 1}</Badge>}
                            <Badge variant="success">{__('Hot')}: ≥ {threshold}</Badge>
                        </div>
                        <span className="text-[11px] tabular-nums text-label-3">0 — 100</span>
                    </div>
                </div>

                {/* Optional plain-language ideal lead description */}
                <div className="grid gap-1.5">
                    <Label htmlFor="da-icp">
                        {__('Who is your ideal customer?')} <span className="font-normal text-label-3">({__('optional')})</span>
                    </Label>
                    <Textarea
                        id="da-icp"
                        rows={2}
                        value={scoringCriteria}
                        onChange={(e) => setScoringCriteria(e.target.value)}
                        placeholder={__('e.g. Company with 10+ employees looking to automate workflows within 3 months. Students or personal projects are not priority.')}
                        maxLength={600}
                    />
                    <p className="text-xs text-label-3">
                        {__('Write in plain words what makes a great prospect for you — the AI uses this to adjust the /100 score.')}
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
                            {[
                                [__('Product fit'), __('25 pts'), __('Match between prospect use case and your product')],
                                [__('Budget'), __('25 pts'), __('Available budget or current paid tool to replace')],
                                [__('Urgency'), __('25 pts'), __('Project timeline and priority level')],
                                [__('Buying intent'), __('25 pts'), __('Questions asked, engagement and requested next steps')],
                            ].map(([title, pts, desc]) => (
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
                        <Save className="size-4" aria-hidden />{__('Save qualification & scoring')}
                    </Button>
                </div>
            </Card>
        </div>
    );
}
