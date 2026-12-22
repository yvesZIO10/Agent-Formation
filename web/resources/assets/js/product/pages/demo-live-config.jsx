import { useState } from 'react';
import { Link } from 'react-router-dom';
import { IconCircleCheck as CheckCircle2, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconWorld as Globe, IconKey as KeyRound, IconLink as Link2, IconLock as Lock, IconMessagePlus as MessageSquarePlus, IconScreenShare as MonitorPlay, IconPlus as Plus, IconRadio as Radio, IconShieldExclamation as ShieldAlert, IconSparkles as Sparkles, IconTrash as Trash2 } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Switch } from '../ui/switch';

function uid(prefix = 'item') {
    return `${prefix}_${Math.random().toString(36).slice(2, 9)}`;
}

/**
 * Live Software Demo Configuration Card.
 * Configures the real web application URL, allowed domains, real-time improvisation & guide milestones,
 * AES-256-GCM encrypted sandbox demo credentials, and safety guardrails (forbidden actions).
 */
export function LiveDemoConfigCard({ meta, setMeta, webinarId, agentMode = 'sales' }) {
    const isOnboarding = agentMode === 'onboarding';
    const cfg = meta.live_demo_config || {
        target_url: meta.product_url || '',
        allowed_domains: [],
        allow_improvisation: true,
        auto_login: false,
        login_url: '',
        demo_username: '',
        demo_password: '',
        has_demo_password: false,
        clear_demo_password: false,
        guide_steps: [],
        forbidden_actions: [],
    };
    const [domainDraft, setDomainDraft] = useState('');
    const [forbiddenDraft, setForbiddenDraft] = useState('');
    const [showCredentials, setShowCredentials] = useState(Boolean(cfg.auto_login || cfg.demo_username || cfg.has_demo_password));

    const patchCfg = (patch) => {
        setMeta((m) => {
            const nextCfg = { ...(m.live_demo_config || cfg), ...patch };
            return {
                ...m,
                product_url: patch.target_url !== undefined ? patch.target_url : m.product_url,
                live_demo_config: nextCfg,
            };
        });
    };

    const addDomain = () => {
        const clean = domainDraft.trim().toLowerCase().replace(/^https?:\/\//, '').split('/')[0].split(':')[0];
        if (!clean) return;
        const cur = cfg.allowed_domains || [];
        if (!cur.includes(clean)) {
            patchCfg({ allowed_domains: [...cur, clean] });
        }
        setDomainDraft('');
    };

    const addGuideStep = () => {
        const cur = cfg.guide_steps || [];
        patchCfg({
            guide_steps: [
                ...cur,
                { id: uid('step'), title: '', goal: '', url_hint: '', actor: 'agent' },
            ],
        });
    };

    const addForbidden = () => {
        const clean = forbiddenDraft.trim();
        if (!clean) return;
        patchCfg({ forbidden_actions: [...(cfg.forbidden_actions || []), clean] });
        setForbiddenDraft('');
    };

    return (
        <Card className="grid gap-5 p-5 sm:p-6" data-testid="live-demo-config-card">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                        <MonitorPlay className="size-4 text-[var(--ds-brand)]" />
                        {isOnboarding ? __('Guided application walkthrough') : __('Live software piloting')}
                    </h2>
                    <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                        {isOnboarding
                            ? __('The instructor opens your software live, walks the user step by step through key actions and hands back control on user steps.')
                            : __('The agent opens your web app in an isolated cloud browser, shares its screen in real time, clicks, types and improvises based on prospect questions.')}
                    </p>
                </div>
                {webinarId && (
                    <Button variant="outline" size="sm" asChild>
                        <Link to={`/app/webinars/${webinarId}/rehearsal`}>
                            <Radio className="size-3.5" />{__('Test live piloting')}
                        </Link>
                    </Button>
                )}
            </div>

            {/* Target URL & Allowed Domains */}
            <div className="grid items-start gap-4 sm:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label htmlFor="ld-target-url">{__('Application URL to pilot live')}</Label>
                    <Input
                        id="ld-target-url"
                        value={cfg.target_url || ''}
                        onChange={(e) => {
                            const val = e.target.value;
                            let nextDomains = cfg.allowed_domains || [];
                            try {
                                const h = new URL(val.startsWith('http') ? val : `https://${val}`).hostname.toLowerCase();
                                if (h && h.includes('.') && !nextDomains.includes(h)) {
                                    nextDomains = [h, ...nextDomains];
                                }
                            } catch { /* ignore partial url */ }
                            patchCfg({ target_url: val, allowed_domains: nextDomains });
                        }}
                        placeholder="https://app.monproduit.com"
                        maxLength={500}
                    />
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('The isolated browser starts on this address as soon as the prospect joins.')}</p>
                </div>

                <div className="grid content-start gap-2">
                    <Label htmlFor="ld-domains">{__('Allowed domains (security boundary)')}</Label>
                    <div className="flex items-center gap-2">
                        <Input
                            id="ld-domains"
                            value={domainDraft}
                            onChange={(e) => setDomainDraft(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    addDomain();
                                }
                            }}
                            placeholder="docs.monproduit.com"
                        />
                        <Button type="button" variant="outline" className="shrink-0" onClick={addDomain}>
                            <Plus className="size-3.5" />{__('Add')}
                        </Button>
                    </div>
                    {(cfg.allowed_domains || []).length > 0 && (
                        <div className="flex flex-wrap gap-1.5">
                            {(cfg.allowed_domains || []).map((dom) => (
                                <Badge key={dom} variant="outline" className="gap-1.5 font-mono text-[12px]">
                                    <Globe className="size-3 text-[var(--ds-text-muted)]" />
                                    {dom}
                                    <button
                                        type="button"
                                        onClick={() => patchCfg({ allowed_domains: (cfg.allowed_domains || []).filter((d) => d !== dom) })}
                                        className="text-[var(--ds-text-muted)] hover:text-[var(--ds-danger)]"
                                        aria-label={__('Delete')}
                                    >
                                        ×
                                    </button>
                                </Badge>
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {/* Improvisation Toggle & Guide Milestones */}
            <div className="grid gap-3 border-t border-[var(--ds-border-divider)] pt-4">
                <div className="flex items-start justify-between gap-4 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                    <div className="grid gap-0.5">
                        <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Allow real-time improvisation')}</p>
                        <p className="text-xs text-[var(--ds-text-secondary)]">
                            {__('When enabled, the agent can explore other menus and screens freely to answer unexpected prospect questions directly inside the product.')}
                        </p>
                    </div>
                    <Switch
                        checked={cfg.allow_improvisation !== false}
                        onCheckedChange={(allow_improvisation) => patchCfg({ allow_improvisation })}
                        aria-label={__('Allow real-time improvisation')}
                    />
                </div>

                <div className="flex items-center justify-between gap-2 pt-1">
                    <div>
                        <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                            {isOnboarding ? __('Onboarding steps (guided checklist)') : __('Demo milestones (guide path)')}
                        </p>
                        <p className="text-xs text-[var(--ds-text-secondary)]">
                            {isOnboarding
                                ? __('Define the key tasks to complete. Mark a step as "User" when the agent should highlight and wait for the learner.')
                                : __('Key screens and workflows the agent aims to showcase during the live tour.')}
                        </p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={addGuideStep} data-testid="add-guide-step-btn">
                        <Plus className="size-3.5" />{isOnboarding ? __('Add step') : __('Add milestone')}
                    </Button>
                </div>

                {(cfg.guide_steps || []).length > 0 && (
                    <div className="grid gap-2.5">
                        {(cfg.guide_steps || []).map((st, idx) => {
                            const actor = st.actor === 'user' ? 'user' : 'agent';
                            return (
                                <div key={st.id || idx} className="grid gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 sm:grid-cols-[24px_minmax(0,1fr)_180px_32px] sm:items-start">
                                    <span className="pt-2 text-xs font-semibold tabular-nums text-[var(--ds-text-muted)]">{idx + 1}.</span>
                                    <div className="grid gap-2">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Input
                                                value={st.title || ''}
                                                onChange={(e) => {
                                                    const next = [...(cfg.guide_steps || [])];
                                                    next[idx] = { ...next[idx], title: e.target.value };
                                                    patchCfg({ guide_steps: next });
                                                }}
                                                placeholder={isOnboarding ? __('e.g. Create your first project') : __('e.g. Create a project and filter by team')}
                                                className="min-w-0 flex-1"
                                            />
                                            {isOnboarding && (
                                                <div className="inline-flex shrink-0 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-0.5 text-[12px]" role="radiogroup" aria-label={__('Step owner')}>
                                                    <button
                                                        type="button"
                                                        role="radio"
                                                        aria-checked={actor === 'agent'}
                                                        onClick={() => {
                                                            const next = [...(cfg.guide_steps || [])];
                                                            next[idx] = { ...next[idx], actor: 'agent' };
                                                            patchCfg({ guide_steps: next });
                                                        }}
                                                        className={cn(
                                                            'rounded-md px-2 py-1 font-medium transition-colors',
                                                            actor === 'agent' ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                                        )}
                                                    >
                                                        {__('Agent shows')}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        role="radio"
                                                        aria-checked={actor === 'user'}
                                                        onClick={() => {
                                                            const next = [...(cfg.guide_steps || [])];
                                                            next[idx] = { ...next[idx], actor: 'user' };
                                                            patchCfg({ guide_steps: next });
                                                        }}
                                                        className={cn(
                                                            'rounded-md px-2 py-1 font-medium transition-colors',
                                                            actor === 'user' ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                                        )}
                                                    >
                                                        {__('User does it')}
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                        <Input
                                            value={st.goal || ''}
                                            onChange={(e) => {
                                                const next = [...(cfg.guide_steps || [])];
                                                next[idx] = { ...next[idx], goal: e.target.value };
                                                patchCfg({ guide_steps: next });
                                            }}
                                            placeholder={isOnboarding ? __('What to explain or verify on this screen') : __('What to highlight to the prospect on this screen')}
                                        />
                                    </div>
                                    <Input
                                        value={st.url_hint || ''}
                                        onChange={(e) => {
                                            const next = [...(cfg.guide_steps || [])];
                                            next[idx] = { ...next[idx], url_hint: e.target.value };
                                            patchCfg({ guide_steps: next });
                                        }}
                                        placeholder="/dashboard"
                                    />
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="text-[var(--ds-danger)]"
                                        onClick={() => patchCfg({ guide_steps: (cfg.guide_steps || []).filter((_, j) => j !== idx) })}
                                        aria-label={__('Delete')}
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Sandbox Credentials (Collapsible, Encrypted Server-Side) */}
            <div className="border-t border-[var(--ds-border-divider)] pt-3">
                <button
                    type="button"
                    onClick={() => setShowCredentials((v) => !v)}
                    aria-expanded={showCredentials}
                    className="flex w-full items-center justify-between gap-2 py-1 text-left text-sm font-medium text-[var(--ds-text-primary)] hover:text-[var(--ds-brand)]"
                >
                    <span className="flex items-center gap-2">
                        {showCredentials ? <ChevronDown className="size-4 text-[var(--ds-text-muted)]" /> : <ChevronRight className="size-4 text-[var(--ds-text-muted)]" />}
                        <KeyRound className="size-4 text-[var(--ds-text-muted)]" />
                        {__('Sandbox demo account (auto-login)')}
                        <span className="text-xs font-normal text-[var(--ds-text-muted)]">({__('optional')})</span>
                    </span>
                    {cfg.has_demo_password && !showCredentials && <Badge variant="success">{__('Configured')}</Badge>}
                </button>
                {showCredentials && (
                    <div className="mt-3 grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-4">
                        <div className="flex items-center justify-between gap-3">
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Encrypted server-side with AES-256-GCM. Never shown or spoken to prospects.')}
                            </p>
                            <Switch
                                checked={Boolean(cfg.auto_login)}
                                onCheckedChange={(auto_login) => patchCfg({ auto_login })}
                                aria-label={__('Enable auto-login')}
                            />
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="ld-login-url">{__('Login URL')}</Label>
                                <Input
                                    id="ld-login-url"
                                    value={cfg.login_url || ''}
                                    onChange={(e) => patchCfg({ login_url: e.target.value })}
                                    placeholder="https://app.monproduit.com/login"
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ld-user">{__('Demo email / username')}</Label>
                                <Input
                                    id="ld-user"
                                    value={cfg.demo_username || ''}
                                    onChange={(e) => patchCfg({ demo_username: e.target.value })}
                                    placeholder="demo@monproduit.com"
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ld-pass">{__('Demo password')}</Label>
                                <Input
                                    id="ld-pass"
                                    type="password"
                                    autoComplete="new-password"
                                    value={cfg.demo_password || ''}
                                    onChange={(e) => patchCfg({ demo_password: e.target.value, clear_demo_password: false })}
                                    placeholder={cfg.has_demo_password ? '•••••••• (enregistré)' : '••••••••'}
                                />
                            </div>
                        </div>
                        {cfg.has_demo_password && (
                            <div className="flex items-center justify-between text-xs text-[var(--ds-text-secondary)]">
                                <span className="inline-flex items-center gap-1.5"><Lock className="size-3.5 text-[var(--ds-brand)]" />{__('Sandbox password stored encrypted.')}</span>
                                <button
                                    type="button"
                                    onClick={() => patchCfg({ demo_password: '', has_demo_password: false, clear_demo_password: true })}
                                    className="text-[var(--ds-danger)] hover:underline"
                                >
                                    {__('Remove stored password')}
                                </button>
                            </div>
                        )}
                    </div>
                )}
            </div>

            {/* Safety Guardrails (Forbidden Actions) */}
            <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4">
                <div className="flex items-center gap-2">
                    <ShieldAlert className="size-4 text-[var(--ds-brand)]" />
                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Safety guardrails (forbidden actions)')}</p>
                </div>
                <div className="flex items-center gap-2">
                    <Input
                        value={forbiddenDraft}
                        onChange={(e) => setForbiddenDraft(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                addForbidden();
                            }
                        }}
                        placeholder={__('e.g. Never open Billing or delete records')}
                    />
                    <Button type="button" variant="outline" className="shrink-0" onClick={addForbidden}>
                        <Plus className="size-3.5" />{__('Add')}
                    </Button>
                </div>
                {(cfg.forbidden_actions || []).length > 0 && (
                    <ul className="grid gap-1.5">
                        {(cfg.forbidden_actions || []).map((rule, idx) => (
                            <li key={idx} className="flex items-center justify-between gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-2 text-xs text-[var(--ds-text-secondary)]">
                                <span>{rule}</span>
                                <button
                                    type="button"
                                    onClick={() => patchCfg({ forbidden_actions: (cfg.forbidden_actions || []).filter((_, j) => j !== idx) })}
                                    className="text-[var(--ds-text-muted)] hover:text-[var(--ds-danger)]"
                                    aria-label={__('Delete')}
                                >
                                    <Trash2 className="size-3.5" />
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Card>
    );
}

/**
 * Live Interactions, End-of-Demo CTA & Smart Links Card.
 */
export function LiveInteractionsCard({ meta, setMeta }) {
    const livePolls = meta.live_polls || [];

    const addLivePoll = () => {
        setMeta((m) => ({
            ...m,
            live_polls: [
                ...(m.live_polls || []),
                {
                    id: uid('poll'),
                    question: __('How do you handle this workflow today?'),
                    options: [__('Spreadsheets'), __('Another tool'), __('Manual process')],
                },
            ],
        }));
    };

    return (
        <Card className="grid gap-5 p-5 sm:p-6" data-testid="live-interactions-card">
            <div>
                <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                    <Sparkles className="size-4 text-[var(--ds-brand)]" />{__('Interactions, closing CTA & smart links')}
                </h2>
                <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                    {__('Polls and CTAs work like real demo components: trigger a quick poll on top of the live app and display your closing CTA at the end.')}
                </p>
            </div>

            {/* Closing CTA */}
            <div className="grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/30 p-4">
                <p className="text-xs font-semibold text-[var(--ds-text-primary)]">{__('End-of-demo call to action (CTA)')}</p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="da-cta-label">{__('Button label')}</Label>
                        <Input
                            id="da-cta-label"
                            value={meta.cta_label || ''}
                            onChange={(e) => setMeta((m) => ({ ...m, cta_label: e.target.value }))}
                            placeholder={__('Book a call with the founder')}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="da-cta-url">{__('Target URL')}</Label>
                        <Input
                            id="da-cta-url"
                            value={meta.cta_url || ''}
                            onChange={(e) => setMeta((m) => ({ ...m, cta_url: e.target.value }))}
                            placeholder="https://cal.com/mon-equipe/demo"
                        />
                    </div>
                </div>
            </div>

            {/* Quick Live Polls (overlay component during live software demos) */}
            <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4">
                <div className="flex items-center justify-between gap-2">
                    <div>
                        <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Live quick polls (overlay)')}</p>
                        <p className="text-xs text-[var(--ds-text-secondary)]">{__('Optional quick polls the agent can pop over the screen during a live demo.')}</p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={addLivePoll} data-testid="add-live-poll-btn">
                        <MessageSquarePlus className="size-3.5" />{__('Add quick poll')}
                    </Button>
                </div>
                {livePolls.length > 0 && (
                    <div className="grid gap-2.5">
                        {livePolls.map((p, idx) => (
                            <div key={p.id || idx} className="grid gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3.5">
                                <div className="flex items-center gap-2">
                                    <Input
                                        value={p.question || ''}
                                        onChange={(e) => setMeta((m) => ({
                                            ...m,
                                            live_polls: (m.live_polls || []).map((x, j) => (j === idx ? { ...x, question: e.target.value } : x)),
                                        }))}
                                        placeholder={__('Poll question')}
                                    />
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="text-[var(--ds-danger)]"
                                        onClick={() => setMeta((m) => ({
                                            ...m,
                                            live_polls: (m.live_polls || []).filter((_, j) => j !== idx),
                                        }))}
                                        aria-label={__('Delete')}
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                                <Textarea
                                    rows={2}
                                    value={(p.options || []).join('\n')}
                                    onChange={(e) => setMeta((m) => ({
                                        ...m,
                                        live_polls: (m.live_polls || []).map((x, j) => (j === idx ? { ...x, options: e.target.value.split('\n') } : x)),
                                    }))}
                                    placeholder={__('One option per line')}
                                />
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {/* Smart Links */}
            <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4">
                <div className="flex items-center justify-between gap-2">
                    <p className="flex items-center gap-1.5 text-sm font-medium text-[var(--ds-text-primary)]">
                        <Link2 className="size-4 text-[var(--ds-brand)]" />{__('Smart links shared during the call')}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => setMeta((m) => ({
                            ...m,
                            smart_links: [...(m.smart_links || []), { id: uid('link'), label: '', url: '', description: '' }],
                        }))}
                    >
                        <Plus className="size-3.5" />{__('Add smart link')}
                    </Button>
                </div>
                {(meta.smart_links || []).length > 0 && (
                    <div className="grid gap-2">
                        {(meta.smart_links || []).map((lk, idx) => (
                            <div key={lk.id || idx} className="grid gap-2 rounded-lg border border-[var(--ds-border-divider)] p-2.5 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)_36px]">
                                <Input
                                    value={lk.label || ''}
                                    onChange={(e) => setMeta((m) => ({
                                        ...m,
                                        smart_links: m.smart_links.map((x, j) => (j === idx ? { ...x, label: e.target.value } : x)),
                                    }))}
                                    placeholder={__('e.g. Start free trial')}
                                />
                                <Input
                                    value={lk.url || ''}
                                    onChange={(e) => setMeta((m) => ({
                                        ...m,
                                        smart_links: m.smart_links.map((x, j) => (j === idx ? { ...x, url: e.target.value } : x)),
                                    }))}
                                    placeholder="https://app.monproduit.com/signup"
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="text-[var(--ds-danger)]"
                                    onClick={() => setMeta((m) => ({
                                        ...m,
                                        smart_links: m.smart_links.filter((_, j) => j !== idx),
                                    }))}
                                    aria-label={__('Delete')}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </Card>
    );
}

/** Floating in-stage overlay card when the AI triggers a quick live poll during a live software demo. */
export function LivePollOverlay({ poll, tally, onVote, onDismiss }) {
    if (!poll) return null;
    const total = tally?.total ?? 0;
    return (
        <div
            className="absolute right-4 bottom-4 z-30 w-full max-w-sm rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-4 shadow-[var(--ds-shadow-popover)]"
            data-testid="live-poll-overlay"
        >
            <div className="mb-2.5 flex items-start justify-between gap-2">
                <div className="flex items-center gap-2">
                    <span className="grid size-6 shrink-0 place-items-center rounded-full bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]">
                        <MessageSquarePlus className="size-3.5" />
                    </span>
                    <p className="text-xs font-semibold text-[var(--ds-text-primary)]">{poll.question}</p>
                </div>
                {onDismiss && (
                    <button
                        type="button"
                        onClick={onDismiss}
                        className="text-xs text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]"
                        aria-label={__('Close')}
                    >
                        ×
                    </button>
                )}
            </div>
            <div className="grid gap-1.5">
                {(poll.options || []).map((opt, idx) => {
                    const count = tally?.counts?.[idx] ?? 0;
                    const pct = total > 0 ? Math.round((count / total) * 100) : 0;
                    const mine = tally?.my_vote === idx;
                    return (
                        <button
                            key={idx}
                            type="button"
                            onClick={() => onVote?.(poll.poll_key, idx)}
                            className={cn(
                                'relative overflow-hidden rounded-lg border px-3 py-2 text-left text-xs transition-colors',
                                mine ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 font-medium text-[var(--ds-text-primary)]' : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                            )}
                        >
                            {total > 0 && (
                                <span
                                    aria-hidden
                                    className="pointer-events-none absolute inset-y-0 left-0 bg-[var(--ds-brand)]/14 transition-[width] duration-300"
                                    style={{ width: `${pct}%` }}
                                />
                            )}
                            <div className="relative z-10 flex items-center justify-between gap-2">
                                <span className="flex items-center gap-1.5">
                                    {mine && <CheckCircle2 className="size-3.5 text-[var(--ds-brand)]" />}
                                    {opt}
                                </span>
                                {total > 0 && <span className="tabular-nums text-[12px] text-[var(--ds-text-secondary)]">{pct}%</span>}
                            </div>
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
