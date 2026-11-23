import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, humanError, instantOf, upload, useResource, useSubmit } from '../lib';
import { logout, useSession } from '../shell';
import { Button } from '../ui/button';
import { ColorPicker } from '../ui/color-picker';
import { Label, Textarea } from '../ui/input';
import { Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { Reminders } from './reminders';

/** Why the support of the platform opened a company: chosen in this list, never typed (lot 6, palier 7, PR 6). */
export const supportReasons = () => ({ customer: __('A request of the customer'), incident: __('An incident'), check: __('A check') });

/** When the support of the platform opened the company, and why; signed « the platform », never by a name. */
function SupportVisits({ company }) {
    const { data, error, reload } = useResource(() => api('GET', `/api/workspaces/${company.id}/support-visits`), `support-visits-${company.id}`);
    const reasons = supportReasons();
    const visits = data?.data;
    return (
        <Card className="p-5 sm:p-6">
            <h2 className="text-lg font-semibold">{__('Openings by the platform')}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{__('When the support of the platform opened your space to help you, and why. It reads only: nothing is changed.')}</p>
            {error && <div className="mt-4"><LoadError error={error} retry={reload} /></div>}
            {visits && (visits.length === 0
                ? <p className="mt-4 text-sm text-label-2">{__('The platform has never opened your space.')}</p>
                : (
                    <ul className="mt-4 divide-y divide-border" data-testid="support-visits">
                        {visits.map((visit, i) => (
                            <li key={`${visit.at}${i}`} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 py-2.5 text-sm">
                                <span>{reasons[visit.reason] ?? visit.reason} <span className="text-label-3">· {__('The platform')}</span></span>
                                <span className="tabular-nums text-label-2">{instantOf(visit.at)}</span>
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
            <p className="mt-1 text-sm text-muted-foreground">{__('The questions it could not answer reach the creators, in Inspiration, as ideas of tutorials.')}</p>
            <label className="mt-4 flex items-start justify-between gap-4 rounded-lg bg-fill-1 p-3">
                <span className="grid gap-0.5">
                    <span className="text-sm font-medium">{__('Show who asked')}</span>
                    <span className="text-xs text-muted-foreground">{__('Off: the creators see the questions, never the names.')}</span>
                </span>
                <Switch checked={company.assistant_show_names} disabled={busy} onCheckedChange={change} aria-label={__('Show who asked')} />
            </label>
        </Card>
    );
}

function Transfer({ company, reload }) {
    const [target, setTarget] = useState('');
    const others = company.users.filter((user) => user.id !== company.owner.id);

    return (
        <Card className="p-5 sm:p-6">
            <h2 className="text-lg font-semibold">{__('Transfer ownership')}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{__('The new owner manages the subscription. You stay in the company as an administrator.')}</p>
            {others.length === 0
                ? <p className="mt-4 text-sm text-muted-foreground">{__('Invite someone first: ownership goes to a member of the company.')}</p>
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
            <p className="mt-1 text-sm text-muted-foreground">{__('On the written guides, the title screen of your tutorials and at the top of the menu of your members. PNG or JPEG, 1 MB at most.')}</p>
            <div className="mt-4 flex flex-wrap items-center gap-3">
                {company.logo_url && (
                    <img src={company.logo_url} alt={__('Logo of :company', { company: company.name })} className="h-12 w-auto max-w-48 rounded border border-hairline bg-white object-contain p-1" />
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
            <p className="mt-1 text-sm text-muted-foreground">{__('What your members see: your logo at the top of the menu, your colour on the buttons and the menu, and your welcome on their home.')}</p>
            <form className="mt-4 grid gap-4 sm:max-w-xl" onSubmit={submission.submit}>
                <FormError submission={submission} fields={['accent', 'welcome']} />
                <div className="grid justify-items-start gap-1.5">
                    <Label htmlFor="appearance-accent">{__('Colour')}</Label>
                    <ColorPicker id="appearance-accent" value={accent} onChange={setAccent} clearable placeholder={__('The colour of the platform')} aria-label={__('Colour')} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="appearance-welcome">{__('Welcome')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                    <Textarea id="appearance-welcome" rows={3} maxLength={500} value={welcome} onChange={(e) => setWelcome(e.target.value)} placeholder={__('Welcome to the training space of :company.', { company: company.name })} />
                </div>
                <div className="grid gap-3 border-t border-hairline pt-4" data-testid="appearance-captions">
                    <div>
                        <p className="text-sm font-medium">{__('Subtitles of the videos')}</p>
                        <p className="text-sm text-muted-foreground">{__('How new videos start. Each video can then be retouched from the agent.')}</p>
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
        <div className="inline-flex h-9 items-center rounded-full bg-fill-1 p-0.5 text-sm" role="group" aria-label={label}>
            {options.map(([key, text]) => (
                <button
                    key={key}
                    type="button"
                    aria-pressed={value === key}
                    onClick={() => onChange(key)}
                    className={value === key ? 'h-8 rounded-full bg-surface px-3.5 font-medium text-label-1 shadow-[0_1px_2px_rgba(0,0,0,0.08)]' : 'h-8 rounded-full px-3.5 text-label-2 hover:text-label-1'}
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
        ['auto', __('Logo colours'), logo ? swatch(logo[0], logo[1]) : swatch('#1d4b3e', '#3e9a78')],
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
            <p className="mt-1 text-sm text-muted-foreground">{__('Behind every capture of your written guides, slides and animations.')}</p>
            <div className="mt-5 grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
                <div className="grid content-start gap-5">
                    <div className="grid gap-2">
                        <Label>{__('Background')}</Label>
                        <div className="flex flex-wrap gap-2">
                            {backgrounds.map(([key, text, style]) => (
                                <button
                                    key={key}
                                    type="button"
                                    title={text}
                                    aria-label={text}
                                    aria-pressed={theme.background === key}
                                    onClick={() => set({ background: key })}
                                    className={`size-11 rounded-xl border-2 transition-transform duration-150 hover:scale-105 ${theme.background === key ? 'border-primary' : 'border-transparent'}`}
                                    style={style}
                                />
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
                            <Segmented label={__('Accent')} value={theme.accent ? 'own' : 'logo'} onChange={(v) => set({ accent: v === 'own' ? (theme.accent || '#1d4b3e') : null })} options={[['logo', __('From the logo')], ['own', __('Chosen')]]} />
                            {theme.accent && <ColorPicker value={theme.accent} onChange={(accent) => set({ accent })} aria-label={__('Accent colour')} />}
                        </div>
                    </div>
                    <Button busy={busy} onClick={save} className="justify-self-start">{__('Save the style')}</Button>
                </div>
                <div className="relative aspect-[16/10] w-full overflow-hidden rounded-xl border border-hairline bg-fill-1" data-testid="guide-style-preview">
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

export function Company() {
    const { role, workspace, reload: reloadSession } = useSession();
    const { data: company, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}`),
        workspace.id,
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
            <PageHeader title={__('Company')} description={__('The name your members see in their invitations.')} />
            {loading && !company && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {company && (
                <div className="grid gap-4">
                    <Card className="p-5 sm:p-6">
                        <form className="grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                            <FormError submission={submission} fields={['name']} />
                            <Field label={__('Company name')} name="name" key={company.name} defaultValue={company.name} required maxLength={50} error={submission.error} />
                            <p className="text-sm text-muted-foreground">{__('Owner: :name', { name: company.owner.name })}</p>
                            <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Save')}</Button>
                        </form>
                    </Card>
                    <Logo company={company} reload={reload} />
                    <Appearance company={company} reload={reload} />
                    <GuideStyle company={company} />
                    <Reminders company={company} />
                    <SupportVisits company={company} />
                    <AssistantNames company={company} reload={reload} />
                    {role === 'owner' && <Transfer company={company} reload={async () => { await reloadSession(); await reload(); }} />}
                    <Card className="p-5 sm:p-6">
                        <h2 className="text-lg font-semibold text-destructive">{role === 'owner' ? __('Delete the company') : __('Leave the company')}</h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {role === 'owner'
                                ? __('Every member loses access. This cannot be undone.')
                                : __('You will lose access to this company until you are invited again.')}
                        </p>
                        <div className="mt-4">
                            {role === 'owner'
                                ? (
                                    <ConfirmDialog
                                        trigger={<Button variant="outline" className="text-destructive">{__('Delete the company')}</Button>}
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
                                        trigger={<Button variant="outline" className="text-destructive">{__('Leave the company')}</Button>}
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
        </>
    );
}
