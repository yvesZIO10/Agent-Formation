import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { IconAward as Award, IconBuilding as Building2, IconCreditCard as CreditCard, IconSchool as GraduationCap, IconDevices as MonitorSmartphone, IconPalette as Palette, IconPlug as Plug, IconRadio as Radio, IconRobot as Robot, IconSearch as Search, IconShieldCheck as ShieldCheck, IconUsers as Users, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, Field, Forbidden, FormError, LoadError, Loading, PageHeader, SideSubMenuLayout } from '../common';
import { IdentityProvisioningSection } from './sso-scim-settings';
import { api, canManage, canSeeTeams, cn, humanError, instantOf, upload, useResource, useSubmit } from '../lib';
import { logout, useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { ColorPicker } from '../ui/color-picker';
import { Input, Label, NumberInput, SearchField, Textarea } from '../ui/input';
import { Badge, Card, badgeLink } from '../ui/misc';
import { timezoneOptions, webinarDurationOptions } from '../ui/schedule-options';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { Tooltip } from '../ui/tooltip';
import { Reminders } from './reminders';

/** Why the support of the platform opened a company: chosen in this list, never typed (lot 6, palier 7, PR 6). */
export const supportReasons = () => ({ customer: __('A request of the customer'), incident: __('An incident'), check: __('A check') });

/** When the support of the platform opened the company, and why; signed « the platform », never by a name. */
function SupportVisits({ company }) {
    const { data, error, reload } = useResource(() => api('GET', `/api/workspaces/${company.id}/support-visits`), `support-visits-${company.id}`);
    const reasons = supportReasons();
    const visits = Array.isArray(data?.data) ? data.data : null;
    return (
        <Card className="p-5 sm:p-6">
            <h2 className="text-lg font-semibold">{__('Openings by the platform')}</h2>
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('When the support of the platform opened your space to help you, and why. It reads only: nothing is changed.')}</p>
            {error && <div className="mt-4"><LoadError error={error} retry={reload} /></div>}
            {visits && (visits.length === 0
                ? <p className="mt-4 text-sm text-[var(--ds-text-secondary)]">{__('The platform has never opened your space.')}</p>
                : (
                    <ul className="mt-4 divide-y divide-[var(--ds-border)]" data-testid="support-visits">
                        {visits.map((visit, i) => (
                            <li key={`${visit.at}${i}`} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 py-2.5 text-sm">
                                <span>{reasons[visit.reason] ?? visit.reason} <span className="text-[var(--ds-text-muted)]">· {__('The platform')}</span></span>
                                <span className="tabular-nums text-[var(--ds-text-secondary)]">{instantOf(visit.at)}</span>
                            </li>
                        ))}
                    </ul>
                ))}
        </Card>
    );
}

/** Who asked the questions left unanswered: shown to the creators, or not (lot 7, PR 3). Hidden by default. */
function AssistantNames({ company, reload }) {
    const [busy, setBusy] = useState(false);
    const change = async (show) => {
        setBusy(true);
        try {
            await api('PUT', `/api/workspaces/${company.id}/assistant/settings`, { show_names: show });
            await reload();
            toast.success(show ? __('The creators now see who asked.') : __('The questions are anonymous again.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Card className="p-5 sm:p-6">
            <h2 className="text-lg font-semibold">{__('Assistant of the learners')}</h2>
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('The questions it could not answer reach the creators, in Inspiration, as ideas of tutorials.')}</p>
            <label className="mt-4 flex items-start justify-between gap-4 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-3">
                <span className="grid gap-0.5">
                    <span className="text-sm font-medium">{__('Show who asked')}</span>
                    <span className="text-xs text-[var(--ds-text-secondary)]">{__('Off: the creators see the questions, never the names.')}</span>
                </span>
                <Switch checked={Boolean(company?.assistant_show_names)} disabled={busy} onCheckedChange={change} aria-label={__('Show who asked')} />
            </label>
        </Card>
    );
}

/** What the company allows its agents (AgentLimits): the credits one work may take, and the emergency stop. */
function AgentRules({ company }) {
    const { reloadWork } = useConversations();
    const path = `/api/workspaces/${company.id}/agent-settings`;
    const { data, error, reload } = useResource(() => api('GET', path), `agent-settings-${company.id}`);
    const rules = data?.data;
    const [budget, setBudget] = useState('');
    useEffect(() => setBudget(rules?.budget ? String(rules.budget) : ''), [rules?.budget]);
    const change = async (body, done) => {
        await api('PUT', path, body);
        await Promise.all([reload(), reloadWork()]);
        toast.success(done);
    };
    const submission = useSubmit(() => change({ budget: budget === '' ? null : Number(budget) }, 'Limite enregistrée.'));
    const start = useSubmit(() => change({ stopped: false }, 'L’agent peut de nouveau travailler.'));

    if (!rules) {
        return error ? <LoadError error={error} retry={reload} /> : <Loading />;
    }
    const number = (n) => n.toLocaleString('fr-FR');
    return (
        <>
            <Card className="p-5 sm:p-6" data-testid="agent-budget">
                <h2 className="text-lg font-semibold">Limite par travail</h2>
                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Les crédits que l’agent peut dépenser pour une demande sans rien vous redemander. Arrivé là, il termine l’étape en cours, remet ce qui est fait, dit où il s’est arrêté et propose de continuer.</p>
                <form className="mt-4 grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                    <FormError submission={submission} />
                    <div className="grid gap-1.5">
                        <Label htmlFor="agent-budget">Crédits par travail</Label>
                        <NumberInput id="agent-budget" value={budget} onChange={(e) => setBudget(e.target.value)} min={rules.least_budget} max={rules.most_budget} step={50} placeholder={number(rules.default_budget)} />
                        <p className="text-xs text-[var(--ds-text-secondary)]">{`Vide : la limite de la plateforme, ${number(rules.default_budget)} crédits.`}</p>
                    </div>
                    <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Save')}</Button>
                </form>
            </Card>

            <Card className="p-5 sm:p-6" data-testid="agent-stop">
                <h2 className="text-lg font-semibold">Arrêt d’urgence</h2>
                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Arrête l’agent pour toute l’entreprise en quelques secondes : discussions, tâches programmées, voix et agents sur les PC. Les vidéos déjà en fabrication vont à leur fin, et l’assistant des apprenants continue de répondre.</p>
                {rules.stopped_by === 'platform' && <p className="mt-3 text-sm font-medium" role="status">L’équipe de la plateforme a arrêté l’agent pour toutes les entreprises.</p>}
                <div className="mt-4 grid justify-items-start gap-3">
                    <FormError submission={start} />
                    {rules.stopped_at ? (
                        <>
                            <p className="text-sm" role="status">{`Arrêté depuis le ${instantOf(rules.stopped_at)}. Une fois l’agent relancé, chacun reprend ses travaux arrêtés avec « Reprendre ».`}</p>
                            <Button busy={start.busy} onClick={() => start.submit()} data-testid="agent-start">Relancer l’agent</Button>
                        </>
                    ) : (
                        <ConfirmDialog
                            trigger={<Button variant="outline" className="text-[var(--ds-danger)]" data-testid="agent-stop-open">Arrêter l’agent</Button>}
                            title="Arrêter l’agent pour toute l’entreprise ?"
                            description="Tout travail en cours s’arrête et plus rien ne peut lui être demandé, jusqu’à ce qu’un responsable le relance. Ce qui est fait est gardé."
                            confirm="Arrêter l’agent"
                            onConfirm={() => change({ stopped: true }, 'L’agent est arrêté.')}
                        />
                    )}
                </div>
            </Card>
        </>
    );
}

function Transfer({ company, reload }) {
    const [target, setTarget] = useState('');
    const others = (Array.isArray(company?.users) ? company.users : []).filter((user) => user.id !== company?.owner?.id);

    return (
        <Card className="p-5 sm:p-6">
            <h2 className="text-lg font-semibold">{__('Transfer ownership')}</h2>
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('The new owner manages the subscription. You stay in the company as an administrator.')}</p>
            {others.length === 0
                ? <p className="mt-4 text-sm text-[var(--ds-text-secondary)]">{__('Invite someone first: ownership goes to a member of the company.')}</p>
                : (
                    <div className="mt-4 grid gap-3 sm:max-w-md">
                        <div className="grid gap-1.5">
                            <Label htmlFor="new-owner">{__('New owner')}</Label>
                            <Select
                                id="new-owner"
                                value={target}
                                onValueChange={setTarget}
                                placeholder={__('Choose a member')}
                                options={others.map((user) => ({ value: user.id, label: user.name }))}
                            />
                        </div>
                        <ConfirmDialog
                            trigger={<Button variant="outline" className="justify-self-start" disabled={!target}>{__('Transfer')}</Button>}
                            title={__('Transfer the company?')}
                            description={__('You will no longer be able to manage the subscription.')}
                            confirm={__('Transfer')}
                            onConfirm={async () => {
                                await api('PATCH', `/api/workspaces/${company.id}`, { owner_id: target });
                                await reload();
                                toast.success(__('Ownership transferred.'));
                            }}
                        />
                    </div>
                )}
        </Card>
    );
}

/** The logo of the company (lot 5, D): on its written guides and the title screen of its tutorials. */
function Logo({ company, reload }) {
    const [busy, setBusy] = useState(false);
    const input = useRef(null);
    const run = async (work, done) => {
        setBusy(true);
        try {
            await work();
            await reload();
            toast.success(done);
        } catch (e) {
            toast.error(e?.data?.message || __('The logo could not be saved.'));
        } finally {
            setBusy(false);
        }
    };
    const send = (file) => run(async () => {
        const form = new FormData();
        form.append('logo', file);
        await upload(`/api/workspaces/${company.id}/logo`, form);
    }, __('Logo saved.'));

    return (
        <Card className="p-5 sm:p-6" data-testid="company-logo">
            <h2 className="text-lg font-semibold">{__('Logo')}</h2>
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('On the written guides, the title screen of your tutorials and at the top of the menu of your members. PNG or JPEG, 1 MB at most.')}</p>
            <div className="mt-4 flex flex-wrap items-center gap-3">
                {company.logo_url && (
                    <img src={company.logo_url} alt={__('Logo of :company', { company: company.name })} className="h-12 w-auto max-w-48 rounded border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)] object-contain p-1" />
                )}
                <input
                    ref={input}
                    type="file"
                    accept="image/png,image/jpeg"
                    className="hidden"
                    onChange={(e) => {
                        const file = e.target.files?.[0];
                        e.target.value = '';
                        if (file) {
                            send(file);
                        }
                    }}
                />
                <Button variant="outline" busy={busy} onClick={() => input.current?.click()}>
                    {company.logo_url ? __('Change the logo') : __('Add a logo')}
                </Button>
                {company.logo_url && (
                    <Button variant="ghost" disabled={busy} onClick={() => run(() => api('DELETE', `/api/workspaces/${company.id}/logo`), __('Logo removed.'))}>
                        {__('Remove')}
                    </Button>
                )}
            </div>
        </Card>
    );
}

/** The colour and the welcome of the space of the members (lot 6, palier 7, PR 5), and the subtitles of its videos (23/11). */
function Appearance({ company, reload }) {
    const { reload: reloadSession } = useSession();
    const [accent, setAccent] = useState(company.appearance?.accent ?? '');
    const [welcome, setWelcome] = useState(company.appearance?.welcome ?? '');
    const [captions, setCaptions] = useState(company.appearance?.captions ?? { size: 'medium', color: '#ffffff', plate: 'dark', position: 'bottom', burned: false, shown: true });
    const caption = (key) => (value) => setCaptions((c) => ({ ...c, [key]: value }));
    const submission = useSubmit(async () => {
        await api('PUT', `/api/workspaces/${company.id}/appearance`, { accent, welcome, captions });
        await Promise.all([reload(), reloadSession()]);
        toast.success(__('Appearance saved: your members see it at once.'));
    });
    return (
        <Card className="p-5 sm:p-6" data-testid="company-appearance">
            <h2 className="text-lg font-semibold">{__('Appearance of the space')}</h2>
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('What your members see: your logo at the top of the menu, your colour on the buttons and the menu, and your welcome on their home.')}</p>
            <form className="mt-4 grid gap-4 sm:max-w-xl" onSubmit={submission.submit}>
                <FormError submission={submission} fields={['accent', 'welcome']} />
                <div className="grid justify-items-start gap-1.5">
                    <Label htmlFor="appearance-accent">{__('Colour')}</Label>
                    <ColorPicker id="appearance-accent" value={accent} onChange={setAccent} clearable placeholder={__('The colour of the platform')} aria-label={__('Colour')} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="appearance-welcome">{__('Welcome')} <span className="font-normal text-[var(--ds-text-muted)]">({__('optional')})</span></Label>
                    <Textarea id="appearance-welcome" rows={3} maxLength={500} value={welcome} onChange={(e) => setWelcome(e.target.value)} placeholder={__('Welcome to the training space of :company.', { company: company.name })} />
                </div>
                <div className="grid gap-3 border-t border-[var(--ds-border-divider)] pt-4" data-testid="appearance-captions">
                    <div>
                        <p className="text-sm font-medium">{__('Subtitles of the videos')}</p>
                        <p className="text-sm text-[var(--ds-text-secondary)]">{__('How new videos start. Each video can then be retouched from the agent.')}</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                        <Segmented label={__('Size')} value={captions.size} onChange={caption('size')} options={[['small', __('Small')], ['medium', __('Medium')], ['large', __('Large')]]} />
                        <Segmented label={__('Position')} value={captions.position} onChange={caption('position')} options={[['bottom', __('At the bottom')], ['top', __('Top')]]} />
                        <Segmented label={__('Background')} value={captions.plate} onChange={caption('plate')} options={[['none', __('No background')], ['dark', __('Dark')], ['light', __('Light')]]} />
                    </div>
                    <div className="grid justify-items-start gap-1.5">
                        <Label htmlFor="appearance-captions-color">{__('Text colour')}</Label>
                        <ColorPicker id="appearance-captions-color" value={captions.color} onChange={(v) => caption('color')(v || '#ffffff')} aria-label={__('Text colour')} />
                    </div>
                    <label className="flex items-center gap-3 text-sm">
                        <Switch checked={captions.burned} onCheckedChange={caption('burned')} />
                        {__('Burned into the image (the learner can no longer hide them)')}
                    </label>
                    <label className="flex items-center gap-3 text-sm">
                        <Switch checked={captions.shown} disabled={captions.burned} onCheckedChange={caption('shown')} />
                        {__('Shown when the video opens')}
                    </label>
                </div>
                <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Save')}</Button>
            </form>
        </Card>
    );
}

const GRADIENT_LABELS = () => ({
    foret: __('Forest'), ocean: __('Ocean'), aurore: __('Dawn'), sable: __('Sand'),
    ardoise: __('Slate'), lavande: __('Lavender'), corail: __('Coral'), nuit: __('Night'),
});

/** A row of choices, the one in use marked: the corners, the shadow. */
function Segmented({ value, options, onChange, label }) {
    return (
        <div className="inline-flex h-9 items-center rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-0.5 text-sm" role="group" aria-label={label}>
            {options.map(([key, text]) => (
                <button
                    key={key}
                    type="button"
                    aria-pressed={value === key}
                    onClick={() => onChange(key)}
                    className={value === key
                        ? 'hit h-8 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-2)] px-3.5 font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]'
                        : 'h-8 rounded-[var(--ds-radius-xs)] px-3.5 text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]'}
                >
                    {text}
                </button>
            ))}
        </div>
    );
}

/**
 * The style of the company's guides (retours d'essai du 10/11): the background behind each capture, its corners,
 * its shadow, the accent of the texts. The preview is the very page the guides are printed from.
 */
function GuideStyle({ company }) {
    const path = `/api/workspaces/${company.id}/guide-theme`;
    const [data, setData] = useState(null);
    const [theme, setTheme] = useState(null);
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        api('GET', path).then((r) => {
            setData(r.data ?? r);
            setTheme((r.data ?? r).theme);
        }).catch(() => {});
    }, [path]);
    if (!theme) {
        return null;
    }
    const set = (patch) => setTheme((t) => ({ ...t, ...patch }));
    const swatch = (a, b) => ({ background: `linear-gradient(135deg, ${b}, ${a})` });
    const logo = data.logo_colors;
    const backgrounds = [
        ['auto', __('Logo colours'), logo ? swatch(logo[0], logo[1]) : swatch('#111111', '#fa5d19')],
        ['solid', __('Solid'), { background: theme.color }],
        ...Object.entries(data.gradients).map(([key, [a, b]]) => [key, GRADIENT_LABELS()[key] || key, swatch(a, b)]),
    ];
    const save = async () => {
        setBusy(true);
        try {
            const r = await api('PUT', path, { theme });
            setTheme((r.data ?? r).theme);
            toast.success(__('Style saved: your guides are being rendered again.'));
        } catch (e) {
            toast.error(e?.data?.message || __('The style could not be saved.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Card className="p-5 sm:p-6" data-testid="guide-style">
            <h2 className="text-lg font-semibold">{__('Style of the guides')}</h2>
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('Behind every capture of your written guides, slides and animations.')}</p>
            <div className="mt-5 grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
                <div className="grid content-start gap-5">
                    <div className="grid gap-2">
                        <Label>{__('Background')}</Label>
                        <div className="flex flex-wrap gap-2">
                            {backgrounds.map(([key, text, style]) => (
                                <Tooltip key={key} label={text} side="top">
                                    <button
                                        type="button"
                                        aria-label={text}
                                        aria-pressed={theme.background === key}
                                        onClick={() => set({ background: key })}
                                        className={`hit size-11 rounded-xl border-2 transition-transform duration-150 hover:scale-105 ${theme.background === key ? 'border-[var(--ds-brand)]' : 'border-transparent'}`}
                                        style={style}
                                    />
                                </Tooltip>
                            ))}
                        </div>
                        {theme.background === 'solid' && (
                            <ColorPicker value={theme.color} onChange={(color) => set({ color })} aria-label={__('Background colour')} />
                        )}
                    </div>
                    <div className="grid gap-2">
                        <Label>{__('Corners')}</Label>
                        <Segmented label={__('Corners')} value={theme.corners} onChange={(corners) => set({ corners })} options={[['sharp', __('Sharp')], ['curved', __('Rounded')], ['round', __('Round')]]} />
                    </div>
                    <div className="grid gap-2">
                        <Label>{__('Shadow')}</Label>
                        <Segmented label={__('Shadow')} value={theme.shadow} onChange={(shadow) => set({ shadow })} options={[['none', __('None')], ['soft', __('Soft')], ['strong', __('Strong')]]} />
                    </div>
                    <div className="grid gap-2">
                        <Label>{__('Accent')}</Label>
                        <div className="flex items-center gap-3">
                            <Segmented label={__('Accent')} value={theme.accent ? 'own' : 'logo'} onChange={(v) => set({ accent: v === 'own' ? (theme.accent || '#fa5d19') : null })} options={[['logo', __('From the logo')], ['own', __('Chosen')]]} />
                            {theme.accent && <ColorPicker value={theme.accent} onChange={(accent) => set({ accent })} aria-label={__('Accent colour')} />}
                        </div>
                    </div>
                    <Button busy={busy} onClick={save} className="justify-self-start">{__('Save the style')}</Button>
                </div>
                <div className="relative aspect-[16/10] w-full overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]" data-testid="guide-style-preview">
                    <iframe
                        title={__('Preview of the style')}
                        src={`${path}/preview?theme=${encodeURIComponent(JSON.stringify(theme))}`}
                        sandbox=""
                        className="pointer-events-none absolute left-0 top-0 origin-top-left border-0"
                        style={{ width: 1600, height: 1000, transform: 'scale(var(--scale))' }}
                        ref={(el) => {
                            const box = el?.parentElement;
                            if (box) {
                                el.style.setProperty('--scale', String(box.clientWidth / 1600));
                            }
                        }}
                    />
                </div>
            </div>
        </Card>
    );
}

const XAPI_VERB_LABELS = () => ({
    experienced: __('Experienced'),
    completed: __('Completed'),
    passed: __('Passed'),
    failed: __('Failed'),
    achieved: __('Certificate earned'),
});

/** External xAPI (Tin Can) 1.0.3 LRS connector settings & delivery log (Lot 9, PR 3). */
function XapiIntegration({ company }) {
    const path = `/api/workspaces/${company.id}/integrations/xapi`;
    const { data, error, reload } = useResource(() => api('GET', path), `xapi-${company.id}`);
    const payload = data?.data ?? null;

    const [enabled, setEnabled] = useState(false);
    const [endpoint, setEndpoint] = useState('');
    const [authType, setAuthType] = useState('basic');
    const [authUsername, setAuthUsername] = useState('');
    const [authSecret, setAuthSecret] = useState('');
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [retrying, setRetrying] = useState(false);

    useEffect(() => {
        if (!payload?.config) {
            return;
        }
        setEnabled(Boolean(payload.config.enabled));
        setEndpoint(payload.config.endpoint || '');
        setAuthType(payload.config.auth_type || 'basic');
        setAuthUsername(payload.config.auth_username || '');
        setAuthSecret('');
    }, [payload?.config?.updated_at, payload?.config?.endpoint, payload?.config?.enabled, payload?.config?.auth_type]);

    const save = async (e) => {
        e.preventDefault();
        setSaving(true);
        try {
            const body = {
                enabled,
                endpoint,
                auth_type: authType,
                auth_username: authUsername,
            };
            if (authSecret.trim() !== '') {
                body.auth_secret = authSecret;
            }
            await api('PUT', path, body);
            setAuthSecret('');
            await reload();
            toast.success(__('xAPI connector saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSaving(false);
        }
    };

    const testConnection = async () => {
        setTesting(true);
        try {
            const r = await api('POST', `${path}/test`);
            const res = r?.data ?? r;
            await reload();
            if (res?.ok) {
                toast.success(__('LRS connection verified.'));
            } else {
                toast.error(res?.error || __('LRS connection failed.'));
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setTesting(false);
        }
    };

    const retryFailed = async () => {
        setRetrying(true);
        try {
            const r = await api('POST', `${path}/retry`);
            const res = r?.data ?? r;
            await reload();
            toast.success(__('Failed xAPI statements retried (:sent sent).', { sent: res?.flush?.sent ?? 0 }));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setRetrying(false);
        }
    };

    const cfg = payload?.config;
    const summary = payload?.summary ?? { pending: 0, sent: 0, failed: 0 };
    const deliveries = payload?.deliveries ?? [];
    const verbs = XAPI_VERB_LABELS();

    return (
        <Card className="p-5 sm:p-6" data-testid="company-xapi">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 className="text-lg font-semibold">{__('xAPI connector (external LRS)')}</h2>
                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                        {__('Send learner progress (lessons, quizzes and certificates) as xAPI 1.0.3 statements to your external LRS.')}
                    </p>
                </div>
                {cfg && (
                    <Badge variant={cfg.enabled ? 'success' : 'default'}>
                        {cfg.enabled ? __('Active') : __('Inactive')}
                    </Badge>
                )}
            </div>

            {error && <div className="mt-4"><LoadError error={error} retry={reload} /></div>}

            {cfg && (
                <>
                    <form className="mt-4 grid gap-4 sm:max-w-xl" onSubmit={save}>
                        <label className="flex items-center gap-3 text-sm">
                            <Switch checked={enabled} onCheckedChange={setEnabled} />
                            {__('Enable xAPI statement delivery')}
                        </label>

                        <div className="grid gap-1.5">
                            <Label htmlFor="xapi-endpoint">{__('LRS HTTPS endpoint')}</Label>
                            <Input
                                id="xapi-endpoint"
                                type="url"
                                value={endpoint}
                                onChange={(e) => setEndpoint(e.target.value)}
                                placeholder="https://lrs.exemple.com/xapi"
                                maxLength={512}
                            />
                        </div>

                        <div className="grid gap-1.5">
                            <Label>{__('Authentication')}</Label>
                            <Select
                                value={authType}
                                onValueChange={setAuthType}
                                options={[
                                    { value: 'basic', label: __('Basic (username and secret key)') },
                                    { value: 'bearer', label: __('Bearer (API token)') },
                                ]}
                            />
                        </div>

                        {authType === 'basic' && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="xapi-username">{__('LRS username / key')}</Label>
                                <Input
                                    id="xapi-username"
                                    type="text"
                                    value={authUsername}
                                    onChange={(e) => setAuthUsername(e.target.value)}
                                    maxLength={255}
                                    autoComplete="off"
                                />
                            </div>
                        )}

                        <div className="grid gap-1.5">
                            <Label htmlFor="xapi-secret">{__('Secret key or token')}</Label>
                            <Input
                                id="xapi-secret"
                                type="password"
                                value={authSecret}
                                onChange={(e) => setAuthSecret(e.target.value)}
                                placeholder={cfg.has_secret ? __('Secret saved — leave blank to keep') : __('Enter your LRS secret')}
                                autoComplete="new-password"
                            />
                        </div>

                        {cfg.last_tested_at && (
                            <p className={`text-xs ${cfg.last_test_ok ? 'text-[var(--ds-green)]' : 'text-[var(--ds-danger)]'}`}>
                                {cfg.last_test_ok
                                    ? __('Last connection test succeeded on :date.', { date: instantOf(cfg.last_tested_at) })
                                    : __('Last connection test failed on :date: :error', { date: instantOf(cfg.last_tested_at), error: cfg.last_test_error || '—' })}
                            </p>
                        )}

                        <div className="flex flex-wrap items-center gap-2">
                            <Button type="submit" busy={saving}>{__('Save')}</Button>
                            <Button type="button" variant="outline" busy={testing} disabled={!cfg.endpoint} onClick={testConnection}>
                                {__('Test connection')}
                            </Button>
                            {summary.failed > 0 && (
                                <Button type="button" variant="outline" busy={retrying} onClick={retryFailed}>
                                    {__('Retry failed (:count)', { count: summary.failed })}
                                </Button>
                            )}
                        </div>
                    </form>

                    <div className="mt-5 border-t border-[var(--ds-border-divider)] pt-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="text-sm font-medium">{__('Recent xAPI deliveries')}</h3>
                            <div className="flex flex-wrap items-center gap-2 text-xs">
                                <Badge variant="success">{__('Sent: :n', { n: summary.sent })}</Badge>
                                <Badge variant="default">{__('Pending: :n', { n: summary.pending })}</Badge>
                                {summary.failed > 0 && <Badge variant="destructive">{__('Failed: :n', { n: summary.failed })}</Badge>}
                            </div>
                        </div>

                        {deliveries.length === 0 ? (
                            <p className="mt-3 text-sm text-[var(--ds-text-secondary)]">{__('No xAPI statement queued yet.')}</p>
                        ) : (
                            <ul className="mt-3 divide-y divide-[var(--ds-border)]" data-testid="xapi-deliveries">
                                {deliveries.map((d) => (
                                    <li key={d.statement_id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2.5 text-sm">
                                        <div className="min-w-0">
                                            <span className="font-medium">{verbs[d.verb] ?? d.verb}</span>
                                            <span className="text-[var(--ds-text-secondary)]"> · {d.activity_name}</span>
                                            <span className="text-[var(--ds-text-muted)]"> ({d.actor_name})</span>
                                            {d.last_error && <p className="mt-0.5 text-xs text-[var(--ds-danger)]">{d.last_error}</p>}
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Badge variant={d.status === 'sent' ? 'success' : d.status === 'failed' ? 'destructive' : 'warning'}>
                                                {d.status === 'sent' ? __('Sent') : d.status === 'failed' ? __('Failed') : __('Pending')}
                                                {d.http_status ? ` · ${d.http_status}` : ''}
                                            </Badge>
                                            <span className="tabular-nums text-xs text-[var(--ds-text-secondary)]">{instantOf(d.sent_at || d.created_at)}</span>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </>
            )}
        </Card>
    );
}

function ToolkitLogo({ name, logo }) {
    const [failed, setFailed] = useState(false);
    const initial = (name || '?').trim().charAt(0).toUpperCase() || '?';
    if (logo && !failed) {
        return (
            <img
                src={logo}
                alt=""
                loading="lazy"
                onError={() => setFailed(true)}
                className="size-8 shrink-0 rounded-md border border-[var(--ds-border-divider)] bg-surface-1 object-contain p-1"
            />
        );
    }
    return (
        <span
            aria-hidden
            className="flex size-8 shrink-0 items-center justify-center rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)] text-xs font-semibold text-[var(--ds-text-secondary)]"
        >
            {initial}
        </span>
    );
}

const QUICK_COMPOSIO_QUERIES = [
    'Salesforce',
    'Pipedrive',
    'Airtable',
    'Microsoft Teams',
    'Mailchimp',
    'Zoom',
    'Stripe',
    'Zendesk',
];

/** External tools via Composio MCP (OAuth managed per company, full dynamic catalog). */
function ComposioIntegrations({ company, isPlatformAdmin = false }) {
    const path = `/api/workspaces/${company.id}/integrations/composio`;
    const { data, error, reload } = useResource(() => api('GET', path), `composio-${company.id}`);
    const payload = data?.data ?? null;
    const [busyToolkit, setBusyToolkit] = useState(null);
    const [syncing, setSyncing] = useState(false);
    const awaitingOAuthRef = useRef(false);
    const autoSyncedRef = useRef(false);

    // Dynamic Composio catalog search & pagination state.
    const [query, setQuery] = useState('');
    const [debouncedQuery, setDebouncedQuery] = useState('');
    const [catalogView, setCatalogView] = useState('all'); // 'all' | 'featured'
    const [catalogItems, setCatalogItems] = useState([]);
    const [nextCursor, setNextCursor] = useState(null);
    const [catalogLoading, setCatalogLoading] = useState(false);
    const [catalogLoadingMore, setCatalogLoadingMore] = useState(false);
    const [catalogError, setCatalogError] = useState(null);
    const [catalogNonce, setCatalogNonce] = useState(0);

    useEffect(() => {
        const t = setTimeout(() => setDebouncedQuery(query.trim()), 280);
        return () => clearTimeout(t);
    }, [query]);

    // Fetch live Composio catalog whenever configured, query changes, or user switches to full catalog.
    useEffect(() => {
        if (!payload?.configured) {
            setCatalogItems([]);
            setNextCursor(null);
            setCatalogError(null);
            return;
        }
        if (catalogView === 'featured' && debouncedQuery === '') {
            return;
        }

        let cancelled = false;
        setCatalogLoading(true);
        setCatalogError(null);
        const qs = new URLSearchParams({ limit: '24' });
        if (debouncedQuery !== '') {
            qs.set('search', debouncedQuery);
        }

        api('GET', `${path}/catalog?${qs.toString()}`)
            .then((res) => {
                if (cancelled) return;
                const d = res?.data ?? {};
                setCatalogItems(Array.isArray(d.items) ? d.items : []);
                setNextCursor(d.next_cursor || null);
            })
            .catch((err) => {
                if (cancelled) return;
                setCatalogError(err);
            })
            .finally(() => {
                if (!cancelled) setCatalogLoading(false);
            });

        return () => {
            cancelled = true;
        };
    }, [path, payload?.configured, debouncedQuery, catalogView, catalogNonce]);

    const loadMore = async () => {
        if (!nextCursor || catalogLoadingMore) return;
        setCatalogLoadingMore(true);
        try {
            const qs = new URLSearchParams({ limit: '24', cursor: nextCursor });
            if (debouncedQuery !== '') {
                qs.set('search', debouncedQuery);
            }
            const res = await api('GET', `${path}/catalog?${qs.toString()}`);
            const d = res?.data ?? {};
            const extra = Array.isArray(d.items) ? d.items : [];
            setCatalogItems((prev) => {
                const seen = new Set(prev.map((x) => x.toolkit));
                return [...prev, ...extra.filter((x) => !seen.has(x.toolkit))];
            });
            setNextCursor(d.next_cursor || null);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCatalogLoadingMore(false);
        }
    };

    const connect = async (item) => {
        const toolkit = typeof item === 'string' ? item : item.toolkit;
        setBusyToolkit(toolkit);
        try {
            const res = await api('POST', `${path}/connect`, {
                toolkit,
                name: item?.name || undefined,
                category: item?.category || undefined,
                description: item?.description || undefined,
                logo: item?.logo || undefined,
            });
            const url = res?.data?.redirect_url;
            if (url) {
                awaitingOAuthRef.current = true;
                window.open(url, '_blank', 'noopener,noreferrer');
                toast.success(__('Complete sign-in in the new window. Status will refresh automatically when you return.'));
            }
            await reload();
            setCatalogNonce((n) => n + 1);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyToolkit(null);
        }
    };

    const sync = async (silent = false) => {
        setSyncing(true);
        try {
            await api('POST', `${path}/sync`);
            await reload();
            setCatalogNonce((n) => n + 1);
            if (!silent) {
                toast.success(__('Connected apps synchronized.'));
            }
        } catch (err) {
            if (!silent) {
                toast.error(humanError(err));
            }
        } finally {
            setSyncing(false);
        }
    };

    // Auto-sync when returning from Composio OAuth callback or refocusing the tab after Connect.
    useEffect(() => {
        if (!payload?.configured) {
            return undefined;
        }
        const params = new URLSearchParams(window.location.search);
        const returnedFromOAuth = params.has('connectedAccountId') || params.has('status') || params.has('connected_account_id');
        if (returnedFromOAuth && !autoSyncedRef.current) {
            autoSyncedRef.current = true;
            sync(true);
        }
        const onFocus = () => {
            if (awaitingOAuthRef.current) {
                awaitingOAuthRef.current = false;
                sync(true);
            }
        };
        window.addEventListener('focus', onFocus);
        return () => window.removeEventListener('focus', onFocus);
    }, [payload?.configured, path]);

    const disconnect = async (toolkit) => {
        setBusyToolkit(toolkit);
        try {
            await api('DELETE', `${path}/${encodeURIComponent(toolkit)}`);
            await reload();
            setCatalogNonce((n) => n + 1);
            toast.success(__('Account disconnected.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyToolkit(null);
        }
    };

    const normKey = (v) => String(v || '').trim().toLowerCase();
    const connections = Array.isArray(payload?.connections) ? payload.connections : [];
    const connectedMap = new Map();
    for (const c of connections) {
        const k = normKey(c.toolkit || c.slug || c.key);
        if (k) connectedMap.set(k, c);
        if (c.slug) connectedMap.set(normKey(c.slug), c);
    }
    const activeOrPending = connections.filter((c) => c.status === 'active' || c.status === 'pending' || c.status === 'expired');
    const featuredSuggestions = connections.filter((c) => c.featured);

    const showingDynamicCatalog = Boolean(payload?.configured) && (catalogView === 'all' || debouncedQuery !== '');
    const visibleCatalog = (showingDynamicCatalog
        ? catalogItems.map((item) => {
            const local = connectedMap.get(normKey(item.toolkit || item.slug || item.key));
            return local
                ? {
                    ...item,
                    status: local.status,
                    account_label: local.account_label || item.account_label,
                    connected_by: local.connected_by || item.connected_by,
                }
                : item;
        })
        : featuredSuggestions.filter((item) => {
            if (!debouncedQuery) return true;
            const hay = `${item.toolkit} ${item.name} ${item.category || ''} ${item.description || ''}`.toLowerCase();
            return hay.includes(debouncedQuery.toLowerCase());
        })
    ).filter((item) => String(item.toolkit || '').toLowerCase() !== 'composio');

    const renderToolkitCard = (item, inCatalog = false) => (
        <div key={item.toolkit} className="flex items-start justify-between gap-3 rounded-lg border border-[var(--ds-border-divider)] p-3.5">
            <div className="flex min-w-0 items-start gap-3">
                <ToolkitLogo name={item.name} logo={item.logo} />
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">{item.name}</span>
                        {item.status === 'active' && <Badge variant="success">{__('Connected')}</Badge>}
                        {item.status === 'pending' && <Badge variant="warning">{__('Pending')}</Badge>}
                        {item.status === 'expired' && <Badge variant="destructive">{__('Expired')}</Badge>}
                        {item.category && <Badge variant="outline">{item.category}</Badge>}
                    </div>
                    {item.description && (
                        <p className="mt-1 line-clamp-2 text-xs text-[var(--ds-text-secondary)]">{item.description}</p>
                    )}
                    <div className="mt-1 flex flex-wrap items-center gap-2 text-[12px] text-[var(--ds-text-muted)]">
                        <span className="font-mono">{item.toolkit}</span>
                        {item.tools_count > 0 && <span>· {__(':count actions', { count: item.tools_count })}</span>}
                        {item.account_label && <span className="truncate text-[var(--ds-text-secondary)]">· {item.account_label}</span>}
                        {item.connected_by && <span className="truncate">· Branché par {item.connected_by}</span>}
                    </div>
                </div>
            </div>
            <div className="shrink-0">
                {item.status === 'active' ? (
                    inCatalog ? (
                        <Button variant="outline" size="sm" disabled>
                            {__('Connected')}
                        </Button>
                    ) : (
                        <Button variant="ghost" size="sm" busy={busyToolkit === item.toolkit} onClick={() => disconnect(item.toolkit)}>
                            {__('Disconnect')}
                        </Button>
                    )
                ) : (
                    <Button variant="outline" size="sm" busy={busyToolkit === item.toolkit} disabled={!payload?.configured} onClick={() => connect(item)}>
                        {item.status === 'expired' ? __('Reconnect') : __('Connect')}
                    </Button>
                )}
            </div>
        </div>
    );

    return (
        <Card className="p-5 sm:p-6" data-testid="company-composio">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 className="text-lg font-semibold">{__('Connected apps & CRM')}</h2>
                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                        Branchez vos outils (documents, messagerie, CRM, agenda, tickets…) : l’agent du chat s’en sert pour bâtir et diffuser vos formations, et vos Agents Live pour suivre vos prospects.
                    </p>
                </div>
                {payload && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant={payload.configured ? 'success' : 'warning'}>
                            {payload.configured ? __('Integrations active') : __('Setup required')}
                        </Badge>
                        {!payload.configured && isPlatformAdmin && (
                            <Button variant="outline" size="sm" asChild>
                                <Link to="/admin/settings/composio">{__('Configure in Admin')}</Link>
                            </Button>
                        )}
                        <Button variant="outline" size="sm" busy={syncing} disabled={!payload.configured} onClick={() => sync(false)}>
                            {__('Refresh status')}
                        </Button>
                    </div>
                )}
            </div>

            {error && <div className="mt-4"><LoadError error={error} retry={reload} /></div>}

            {payload && (
                <>
                    {activeOrPending.length > 0 && (
                        <div className="mt-5">
                            <div className="mb-2.5 flex items-center justify-between gap-2">
                                <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">
                                    {__('Connected tools (:count)', { count: activeOrPending.length })}
                                </h3>
                            </div>
                            <div className="grid gap-3 sm:grid-cols-2" data-testid="composio-connected-list">
                                {activeOrPending.map((item) => renderToolkitCard(item, false))}
                            </div>
                        </div>
                    )}

                    <div className={cn('grid gap-3', activeOrPending.length > 0 ? 'mt-6 border-t border-[var(--ds-border-divider)] pt-5' : 'mt-5')}>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('App catalog')}</h3>
                            {payload.configured && (
                                <div className="inline-flex rounded-lg border border-[var(--ds-border-divider)] bg-surface-1 p-0.5 text-xs">
                                    <button
                                        type="button"
                                        onClick={() => setCatalogView('all')}
                                        className={cn(
                                            'rounded-md px-2.5 py-1 font-medium transition-colors',
                                            catalogView === 'all' ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        {__('All apps')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setCatalogView('featured');
                                            setQuery('');
                                            setDebouncedQuery('');
                                        }}
                                        className={cn(
                                            'rounded-md px-2.5 py-1 font-medium transition-colors',
                                            catalogView === 'featured' && debouncedQuery === '' ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        {__('Demo essentials')}
                                    </button>
                                </div>
                            )}
                        </div>

                        <div className="relative">
                            <SearchField
                                value={query}
                                onChange={(e) => {
                                    setQuery(e.target.value);
                                    if (e.target.value.trim() !== '') {
                                        setCatalogView('all');
                                    }
                                }}
                                placeholder={__('Search an app (HubSpot, Salesforce, Slack, Google Calendar, Pipedrive…)')}
                                inputClassName="pr-9"
                                data-testid="composio-catalog-search"
                            />
                            {query && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setQuery('');
                                        setDebouncedQuery('');
                                    }}
                                    aria-label={__('Clear search')}
                                    className="absolute right-2.5 top-1/2 -translate-y-1/2 rounded p-1 text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <X className="size-3.5" />
                                </button>
                            )}
                        </div>

                        {payload.configured && (
                            <div className="flex flex-wrap items-center gap-1.5">
                                <span className="text-xs text-[var(--ds-text-muted)]">{__('Examples:')}</span>
                                {QUICK_COMPOSIO_QUERIES.map((example) => (
                                    <button
                                        key={example}
                                        type="button"
                                        onClick={() => {
                                            setCatalogView('all');
                                            setQuery(example);
                                            setDebouncedQuery(example);
                                        }}
                                        className="rounded-full border border-[var(--ds-border-divider)] bg-surface-1 px-2.5 py-0.5 text-xs text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-border)] hover:bg-[var(--ds-surface-2)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        {example}
                                    </button>
                                ))}
                            </div>
                        )}

                        {catalogError && (
                            <LoadError error={catalogError} retry={() => setCatalogNonce((n) => n + 1)} />
                        )}

                        {catalogLoading ? (
                            <div className="py-6">
                                <Loading label={__('Searching apps…')} />
                            </div>
                        ) : visibleCatalog.length === 0 ? (
                            <p className="rounded-lg border border-[var(--ds-border-divider)] p-4 text-center text-sm text-[var(--ds-text-secondary)]">
                                {debouncedQuery
                                    ? __('No app matched “:query”. Try another name.', { query: debouncedQuery })
                                    : __('No apps available right now.')}
                            </p>
                        ) : (
                            <div className="grid gap-3 sm:grid-cols-2" data-testid="composio-catalog-results">
                                {visibleCatalog.map((item) => renderToolkitCard(item, true))}
                            </div>
                        )}

                        {showingDynamicCatalog && nextCursor && !catalogLoading && (
                            <div className="flex justify-center pt-1">
                                <Button variant="outline" size="sm" busy={catalogLoadingMore} onClick={loadMore}>
                                    {__('Load more tools')}
                                </Button>
                            </div>
                        )}
                    </div>

                    {payload.logs?.length > 0 && (
                        <div className="mt-6 border-t border-[var(--ds-border-divider)] pt-4">
                            <h3 className="text-sm font-medium">{__('Recent MCP tool executions')}</h3>
                            {payload.usage && (
                                <p className="mt-1 text-xs text-[var(--ds-text-muted)]" data-testid="composio-usage-month">
                                    Ce mois-ci : {payload.usage.calls} appel{payload.usage.calls > 1 ? 's' : ''}, dont {payload.usage.chat_calls} depuis le chat · {payload.usage.cost_usd.toLocaleString('fr-FR', { maximumFractionDigits: 4 })} $
                                </p>
                            )}
                            <ul className="mt-2 divide-y divide-[var(--ds-border)]">
                                {payload.logs.slice(0, 10).map((log) => (
                                    <li key={log.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-xs">
                                        <span className="min-w-0">
                                            <span className="font-mono text-[var(--ds-text-primary)]">{log.toolkit} · {log.tool_name}</span>
                                            <span className="block text-[var(--ds-text-muted)]">
                                                {log.trigger_kind === 'chat' ? `Chat · ${log.user ?? '—'}` : 'Agent Live'}
                                                {log.cost_usd > 0 && ` · ${log.cost_usd.toLocaleString('fr-FR', { maximumFractionDigits: 4 })} $`}
                                            </span>
                                        </span>
                                        <div className="flex items-center gap-2">
                                            <Badge variant={log.status === 'success' ? 'success' : log.status === 'blocked' ? 'warning' : 'destructive'}>
                                                {log.status}
                                            </Badge>
                                            <span className="tabular-nums text-[var(--ds-text-secondary)]">{instantOf(log.created_at)}</span>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </>
            )}
        </Card>
    );
}

/** Default settings pre-filled on every new live webinar created by this company. */
function WebinarDefaults({ company, reload }) {
    const cur = company.webinar_defaults ?? {};
    const [voice, setVoice] = useState(cur.voice || '__platform__');
    const [durationMin, setDurationMin] = useState(cur.duration_min ? String(cur.duration_min) : '__platform__');
    const [timezone, setTimezone] = useState(cur.timezone || '__platform__');
    const [instructions, setInstructions] = useState(cur.presenter_instructions || '');
    const [ctaLabel, setCtaLabel] = useState(cur.cta_label || '');
    const [ctaUrl, setCtaUrl] = useState(cur.cta_url || '');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        const d = company.webinar_defaults ?? {};
        setVoice(d.voice || '__platform__');
        setDurationMin(d.duration_min ? String(d.duration_min) : '__platform__');
        setTimezone(d.timezone || '__platform__');
        setInstructions(d.presenter_instructions || '');
        setCtaLabel(d.cta_label || '');
        setCtaUrl(d.cta_url || '');
    }, [company.id, JSON.stringify(company.webinar_defaults)]);

    const save = async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
            await api('PUT', `/api/workspaces/${company.id}/webinar-defaults`, {
                voice: voice === '__platform__' ? '' : voice,
                duration_min: durationMin === '__platform__' ? null : Number(durationMin),
                timezone: timezone === '__platform__' ? '' : timezone,
                presenter_instructions: instructions,
                cta_label: ctaLabel,
                cta_url: ctaUrl,
            });
            await reload();
            toast.success(__('Webinar defaults saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Card className="p-5 sm:p-6" data-testid="company-webinar-defaults">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 className="text-lg font-semibold">{__('Live webinar defaults')}</h2>
                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                        {__('Pre-filled automatically whenever a creator or the AI agent drafts a new webinar.')}
                    </p>
                </div>
                <Link to="/app/webinars" className={badgeLink}>
                    <Radio className="size-3.5" aria-hidden />{__('Open webinars')}
                </Link>
            </div>
            <form className="mt-4 grid gap-4 sm:max-w-2xl" onSubmit={save}>
                <div className="grid gap-3 sm:grid-cols-3">
                    <div className="grid gap-1.5">
                        <Label>{__('AI presenter voice')}</Label>
                        <Select
                            value={voice}
                            onValueChange={setVoice}
                            options={[
                                { value: '__platform__', label: __('Platform default') },
                                { value: 'brise', label: 'Brise' },
                                { value: 'sillage', label: 'Sillage' },
                                { value: 'marin', label: 'Marin' },
                                { value: 'cedar', label: 'Cedar' },
                            ]}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="wd-dur">{__('Duration (min)')}</Label>
                        <Select
                            id="wd-dur"
                            value={durationMin}
                            onValueChange={setDurationMin}
                            options={webinarDurationOptions({ current: cur.duration_min, includePlatformDefault: true })}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="wd-tz">{__('Time zone')}</Label>
                        <Select
                            id="wd-tz"
                            value={timezone}
                            onValueChange={setTimezone}
                            options={timezoneOptions({ current: cur.timezone, includePlatformDefault: true })}
                        />
                    </div>
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="wd-inst">{__('Brand tone & presenter guidelines')}</Label>
                    <Textarea
                        id="wd-inst"
                        rows={3}
                        maxLength={4000}
                        value={instructions}
                        onChange={(e) => setInstructions(e.target.value)}
                        placeholder={__('e.g. Address participants warmly, emphasize our compliance guarantees, invite questions at any time.')}
                    />
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="wd-cta-lbl">{__('Default CTA label')}</Label>
                        <Input id="wd-cta-lbl" maxLength={80} value={ctaLabel} onChange={(e) => setCtaLabel(e.target.value)} placeholder={__('Book a discovery call')} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="wd-cta-url">{__('Default CTA link')}</Label>
                        <Input id="wd-cta-url" maxLength={500} value={ctaUrl} onChange={(e) => setCtaUrl(e.target.value)} placeholder="https://..." />
                    </div>
                </div>
                <Button type="submit" busy={busy} className="justify-self-start">{__('Save')}</Button>
            </form>
        </Card>
    );
}

const COMPANY_SECTIONS = () => [
    {
        label: __('Organization'),
        items: [
            { key: 'general', icon: Building2, label: __('General') },
            { key: 'branding', icon: Palette, label: __('Branding & Studio') },
        ],
    },
    {
        label: __('Platform'),
        items: [
            { key: 'agent', icon: Robot, label: 'Agent' },
            { key: 'learning', icon: GraduationCap, label: __('E-Learning & Webinars') },
            { key: 'integrations', icon: Plug, label: 'Suivi externe (xAPI)' },
            { key: 'security', icon: ShieldCheck, label: __('Security & Access') },
        ],
    },
];

/**
 * The apps of the company (Notion, Drive, Slack, HubSpot…), for every creator (the founder, 05/12): each one connects
 * what they need, for the whole company, under their name. The chat and the Live agents use them.
 */
export function Integrations() {
    const { user, role, workspace } = useSession();
    if (!canSeeTeams(role)) {
        return <><PageHeader title="Intégrations" /><Forbidden /></>;
    }
    return (
        <>
            <PageHeader title="Intégrations" description="Les applications de l’entreprise, pour le chat et les Agents Live. Chaque appel compte dans le forfait de celui qui le fait depuis le chat." />
            <ComposioIntegrations company={workspace} isPlatformAdmin={user?.role === 'admin'} />
        </>
    );
}

export function Company() {
    const { user, role, workspace, reload: reloadSession } = useSession();
    const [searchParams, setSearchParams] = useSearchParams();
    const rawTab = searchParams.get('tab') || 'general';
    const validTabs = ['general', 'branding', 'agent', 'learning', 'integrations', 'security'];
    const tab = validTabs.includes(rawTab) ? rawTab : 'general';
    const setTab = (next) => setSearchParams(next === 'general' ? {} : { tab: next }, { replace: true });

    const manager = canManage(role);
    const { data: company, error, loading, reload } = useResource(
        () => (manager ? api('GET', `/api/workspaces/${workspace.id}`) : null),
        `${workspace.id}:${manager ? '1' : '0'}`,
    );
    const submission = useSubmit(async ({ name }) => {
        await api('PATCH', `/api/workspaces/${workspace.id}`, { name });
        await Promise.all([reload(), reloadSession()]);
        toast.success(__('Company saved.'));
    });

    if (!canManage(role)) {
        return <><PageHeader title={__('Company')} /><Forbidden /></>;
    }

    return (
        <>
            <PageHeader title={__('Company settings')} />
            {loading && !company && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {company && (
                <SideSubMenuLayout
                    sections={COMPANY_SECTIONS()}
                    value={tab}
                    onChange={setTab}
                    ariaLabel={__('Company settings sections')}
                >
                    {tab === 'general' && (
                        <div className="grid gap-4">
                            <Card className="p-5 sm:p-6">
                                <h2 className="text-lg font-semibold">{__('Identity')}</h2>
                                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('The name your members see in their invitations and certificates.')}</p>
                                <form className="mt-4 grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                                    <FormError submission={submission} fields={['name']} />
                                    <Field label={__('Company name')} name="name" key={company.name} defaultValue={company.name} required maxLength={50} error={submission.error} />
                                    <p className="text-sm text-[var(--ds-text-secondary)]">{__('Owner: :name', { name: company?.owner?.name ?? '—' })}</p>
                                    <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Save')}</Button>
                                </form>
                            </Card>

                            <Card className="p-5 sm:p-6">
                                <h2 className="text-lg font-semibold">{__('Related spaces')}</h2>
                                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('Jump directly to team management, paired PCs and billing.')}</p>
                                <div className="mt-4 flex flex-wrap gap-2">
                                    <Link to="/app/members" className={badgeLink}><Users className="size-3.5" aria-hidden />{__('Members & roles')}</Link>
                                    <Link to="/app/teams" className={badgeLink}><Users className="size-3.5" aria-hidden />{__('Teams')}</Link>
                                    <Link to="/app/workstations" className={badgeLink}><MonitorSmartphone className="size-3.5" aria-hidden />{__('Workstations & forbidden actions')}</Link>
                                    <Link to="/app/certificates/company" className={badgeLink}><Award className="size-3.5" aria-hidden />{__('Certificate template')}</Link>
                                    {role === 'owner' && <Link to="/app/billing" className={badgeLink}><CreditCard className="size-3.5" aria-hidden />{__('Subscription & seats')}</Link>}
                                </div>
                            </Card>

                            {role === 'owner' && <Transfer company={company} reload={async () => { await reloadSession(); await reload(); }} />}

                            <Card className="p-5 sm:p-6">
                                <h2 className="text-lg font-semibold text-[var(--ds-danger)]">{role === 'owner' ? __('Delete the company') : __('Leave the company')}</h2>
                                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                                    {role === 'owner'
                                        ? __('Every member loses access. This cannot be undone.')
                                        : __('You will lose access to this company until you are invited again.')}
                                </p>
                                <div className="mt-4">
                                    {role === 'owner'
                                        ? (
                                            <ConfirmDialog
                                                trigger={<Button variant="outline" className="text-[var(--ds-danger)]">{__('Delete the company')}</Button>}
                                                title={__('Delete :company?', { company: company.name })}
                                                description={__('Every member loses access. This cannot be undone.')}
                                                confirm={__('Delete')}
                                                requireText={company.name}
                                                onConfirm={async () => {
                                                    await api('DELETE', `/api/workspaces/${company.id}`);
                                                    window.location.href = '/app';
                                                }}
                                            />
                                        ) : (
                                            <ConfirmDialog
                                                trigger={<Button variant="outline" className="text-[var(--ds-danger)]">{__('Leave the company')}</Button>}
                                                title={__('Leave :company?', { company: company.name })}
                                                confirm={__('Leave')}
                                                onConfirm={async () => {
                                                    const me = await api('GET', '/api/account');
                                                    await api('DELETE', `/api/workspaces/${company.id}/users/${me.id}`);
                                                    await logout();
                                                }}
                                            />
                                        )}
                                </div>
                            </Card>
                        </div>
                    )}

                    {tab === 'branding' && (
                        <div className="grid gap-4">
                            <Logo company={company} reload={reload} />
                            <Appearance company={company} reload={reload} />
                            <GuideStyle company={company} />
                            <Card className="flex flex-wrap items-center justify-between gap-3 p-5 sm:p-6">
                                <div>
                                    <h2 className="text-base font-semibold">{__('Certificate template')}</h2>
                                    <p className="mt-0.5 text-sm text-[var(--ds-text-secondary)]">{__('Customize the title, completion sentence and signatory printed on your company certificates.')}</p>
                                </div>
                                <Button variant="outline" asChild>
                                    <Link to="/app/certificates/company"><Award className="size-4" aria-hidden />{__('Edit certificate template')}</Link>
                                </Button>
                            </Card>
                        </div>
                    )}

                    {tab === 'agent' && <div className="grid gap-4"><AgentRules company={company} /></div>}

                    {tab === 'learning' && (
                        <div className="grid gap-4">
                            <WebinarDefaults company={company} reload={reload} />
                            <AssistantNames company={company} reload={reload} />
                            <Reminders company={company} />
                        </div>
                    )}

                    {/* The connected apps have their own tab of Configuration, open to every creator (05/12). */}
                    {tab === 'integrations' && (
                        <div className="grid gap-4">
                            <XapiIntegration company={company} />
                        </div>
                    )}

                    {tab === 'security' && (
                        <div className="grid gap-4">
                            <IdentityProvisioningSection base={`/api/workspaces/${company.id}`} />
                            <SupportVisits company={company} />
                            <Card className="flex flex-wrap items-center justify-between gap-3 p-5 sm:p-6">
                                <div>
                                    <h2 className="text-base font-semibold">{__('Desktop agent guardrails')}</h2>
                                    <p className="mt-0.5 text-sm text-[var(--ds-text-secondary)]">{__('Review paired Windows workstations and define forbidden actions per software.')}</p>
                                </div>
                                <Button variant="outline" asChild>
                                    <Link to="/app/workstations"><MonitorSmartphone className="size-4" aria-hidden />{__('Manage workstations')}</Link>
                                </Button>
                            </Card>
                        </div>
                    )}
                </SideSubMenuLayout>
            )}
        </>
    );
}
