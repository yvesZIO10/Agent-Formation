import { useEffect, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { IconKey as Key, IconArrowLeft as ArrowLeft, IconAward as Award, IconWaveSine as AudioLines, IconBuilding as Building2, IconChevronRight as ChevronRight, IconCode as Code, IconCopy as Copy, IconCreditCard as CreditCard, IconDatabase as Database, IconEye as Eye, IconEyeOff as EyeOff, IconFileText as FileText, IconMovie as Film, IconFingerprint as Fingerprint, IconPhoto as Image, IconLanguage as Languages, IconLoader2 as Loader2, IconMail as Mail, IconDevices as MonitorSmartphone, IconPalette as Palette, IconPlayerPlay as Play, IconPlug as Plug, IconRadio as Radio, IconReceipt as Receipt, IconRefresh as RefreshCw, IconRoute as Route, IconServer as Server, IconSettings as Settings, IconShieldCheck as ShieldCheck, IconDeviceMobile as Smartphone, IconSparkles as Sparkles, IconUsers as Users } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, FormError, LoadError, Loading, PageHeader } from '../common';
import { getCsrfToken } from '../../helpers';
import { api, cn, dateTimeOf, upload, useResource, useSubmit } from '../lib';
import { IconButton } from '../ui/icon-button';
import { Button } from '../ui/button';
import { ColorPicker } from '../ui/color-picker';
import { Input, Label, NumberInput, Textarea } from '../ui/input';
import { Alert, Badge, Card, badgeLink } from '../ui/misc';
import { timezoneOptions, webinarDurationOptions } from '../ui/schedule-options';
import { Select } from '../ui/select';
import { Checkbox, Switch } from '../ui/switch';
import { adminApi } from './lib';
import { usePlans } from './lists';

/* ------------------------------------------------------------ Fields */

const SENTINELS = ['__SECRET_CONFIGURED__', 'hidden-in-demo', 'hidden in demo'];
const NONE = '__none';

const read = (object, key) => key.split('.').reduce((value, part) => (value == null ? undefined : value[part]), object);
const bracket = (key) => key.split('.').map((part, i) => (i === 0 ? part : `[${part}]`)).join('');
const truthy = (value) => value === true || value === 1 || ['1', 'true', 'on', 'yes'].includes(String(value));
const list = (hint) => (Array.isArray(hint) ? hint : [hint]).filter(Boolean);

/** The first value of a field, from the stored options or its default, which may come from the server. */
function initial(field, options, catalog) {
    const stored = read(options, field.key);
    field = typeof field.default === 'function' ? { ...field, default: field.default(catalog) } : field;
    if (field.type === 'switch') {
        return stored === undefined || stored === null || stored === '' ? Boolean(field.default) : truthy(stored);
    }
    if (field.type === 'secret') {
        return { text: '', remove: false, configured: SENTINELS.includes(stored), stored };
    }
    if (field.type === 'modes') {
        return Array.isArray(stored) && stored.length ? stored : ['light', 'dark'];
    }
    if (field.type === 'file') {
        return null;
    }
    if (field.type === 'select') {
        const value = stored === undefined || stored === null || stored === '' ? field.default : stored;
        return value === undefined || value === null || value === '' ? NONE : String(value);
    }
    return stored === undefined || stored === null ? (field.default ?? '') : String(stored);
}

function Hints({ hint }) {
    const lines = list(hint);
    if (!lines.length) {
        return null;
    }
    return (
        <ul className="grid gap-0.5 text-xs text-[var(--ds-text-secondary)]">
            {lines.map((line) => <li key={line}>{line}</li>)}
        </ul>
    );
}

function SecretInput({ id, value, onChange, placeholder }) {
    const [shown, setShown] = useState(false);
    return (
        <div className="grid gap-2">
            <div className="relative">
                <Input
                    id={id}
                    type={shown ? 'text' : 'password'}
                    autoComplete="new-password"
                    data-1p-ignore
                    data-lpignore="true"
                    value={value.text}
                    disabled={value.remove}
                    onChange={(e) => onChange({ ...value, text: e.target.value })}
                    placeholder={value.configured ? __('A value is saved. Leave empty to keep it.') : placeholder}
                    className="pr-10"
                />
                <button
                    type="button"
                    onClick={() => setShown(!shown)}
                    aria-label={shown ? __('Hide') : __('Show')}
                    className="hit absolute top-1/2 right-2 -translate-y-1/2 rounded p-1 text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]"
                >
                    {shown ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
                </button>
            </div>
            {value.configured && (
                <label className="flex cursor-pointer items-center gap-2 text-sm">
                    <Checkbox checked={value.remove} onChange={(e) => onChange({ ...value, remove: e.target.checked, text: '' })} />
                    {__('Remove this value')}
                </label>
            )}
        </div>
    );
}

function CopyBox({ value }) {
    return (
        <div className="flex gap-2">
            <input readOnly value={value} className="h-9 min-w-0 flex-1 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-fill-ghost-hover)] px-3 font-mono text-xs" />
            <Button type="button" variant="outline" size="icon" aria-label={__('Copy')} onClick={() => navigator.clipboard.writeText(value).then(() => toast.success(__('Copied.')))}><Copy /></Button>
        </div>
    );
}

/** An image to send, chosen by our button: the file field of the browser stays hidden. */
function ImagePicker({ id, value, onChange }) {
    const input = useRef(null);
    return (
        <span className="flex min-w-0 items-center gap-3">
            <input ref={input} id={id} type="file" accept="image/png,image/jpeg,image/webp,image/gif,image/x-icon" className="sr-only" tabIndex={-1} onChange={(e) => onChange(e.target.files[0] || null)} />
            <Button type="button" variant="outline" size="sm" onClick={() => input.current?.click()}>{__('Choose an image')}</Button>
            <span className="min-w-0 truncate text-sm text-[var(--ds-text-secondary)]">{value?.name ?? __('No image chosen')}</span>
        </span>
    );
}

function FieldInput({ field, value, onChange, ctx }) {
    const id = `f-${field.key}`;
    const placeholder = typeof field.placeholder === 'function' ? field.placeholder(ctx) : field.placeholder;
    // No browser fills these from a saved sign-in: a password would be saved as a setting.
    const common = { id, required: field.required, placeholder, autoComplete: 'off', 'data-1p-ignore': true, 'data-lpignore': 'true' };

    if (field.type === 'switch') {
        return (
            <div className="flex items-center justify-between gap-4 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-3">
                <div className="grid gap-1">
                    <p className="text-sm font-medium">{field.label}</p>
                    <Hints hint={typeof field.hint === 'function' ? field.hint(ctx.values) : field.hint} />
                </div>
                <Switch checked={value} onCheckedChange={onChange} aria-label={field.label} />
            </div>
        );
    }

    let input;
    switch (field.type) {
        case 'textarea':
            input = <Textarea {...common} rows={field.rows || 3} maxLength={field.max} value={value} onChange={(e) => onChange(e.target.value)} />;
            break;
        case 'number':
            input = <NumberInput {...common} min={field.min} max={field.max} step={field.step} value={value} onChange={(e) => onChange(e.target.value)} />;
            break;
        case 'select': {
            const options = typeof field.options === 'function' ? field.options(ctx) : field.options;
            input = <Select id={id} value={value} onValueChange={onChange} options={options} />;
            break;
        }
        case 'secret':
            input = <SecretInput id={id} value={value} onChange={onChange} placeholder={field.placeholder} />;
            break;
        case 'color':
            input = <ColorPicker id={id} value={value} onChange={onChange} placeholder={field.placeholder} clearable={!field.required} aria-label={field.label} />;
            break;
        case 'copy':
            input = <CopyBox value={field.value(ctx)} />;
            break;
        case 'file': {
            const current = read(ctx.options, field.key);
            input = (
                <div className="flex flex-wrap items-center gap-3">
                    {current && <img src={current} alt="" className="h-10 max-w-32 rounded border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)] object-contain p-1" />}
                    <ImagePicker id={id} value={value} onChange={onChange} />
                </div>
            );
            break;
        }
        case 'modes':
            return (
                <div className="grid gap-2">
                    {[['light', __('Light mode')], ['dark', __('Dark mode')]].map(([mode, label]) => (
                        <div key={mode} className="flex items-center justify-between rounded-lg bg-[var(--ds-fill-ghost-hover)] p-3">
                            <p className="text-sm font-medium">{label}</p>
                            <Switch
                                checked={value.includes(mode)}
                                aria-label={label}
                                // One mode always stays on.
                                onCheckedChange={(on) => onChange(on ? [...new Set([...value, mode])] : (value.length > 1 ? value.filter((m) => m !== mode) : value))}
                            />
                        </div>
                    ))}
                </div>
            );
        default:
            input = <Input {...common} type={field.input || 'text'} maxLength={field.max} value={value} onChange={(e) => onChange(e.target.value)} />;
    }

    return (
        <div className={cn('grid gap-1.5', field.wide && 'sm:col-span-2')}>
            <Label htmlFor={id}>{field.label}</Label>
            {input}
            <Hints hint={typeof field.hint === 'function' ? field.hint(ctx.values) : field.hint} />
        </div>
    );
}

/** Each field as the old forms posted it: brackets, '1'/'0', the sentinel for a secret kept. */
function formOf(fields, values) {
    const form = new FormData();
    for (const field of fields) {
        const value = values[field.key];
        const name = bracket(field.key);
        switch (field.type) {
            case 'copy':
                break;
            case 'switch':
                form.append(name, value ? '1' : '0');
                break;
            case 'secret':
                form.append(name, value.remove ? '' : (value.text || (value.configured ? value.stored : '')));
                break;
            case 'file':
                if (value) {
                    form.append(name, value);
                }
                break;
            case 'modes':
                value.forEach((mode) => form.append(`${name}[]`, mode));
                break;
            case 'select':
                form.append(name, value === NONE ? '' : value);
                break;
            default:
                form.append(name, value);
        }
    }
    return form;
}

/* ------------------------------------------------------- Voice-over */

// The voices of the Realtime models (gpt-realtime-2.1-mini), the default since OpenAI stops its speech models on 6 January 2027.
const OPENAI_VOICES = ['alloy', 'ash', 'ballad', 'coral', 'echo', 'sage', 'shimmer', 'verse', 'marin', 'cedar'];
const GOOGLE_VOICES = [
    'Kore', 'Puck', 'Charon', 'Zephyr', 'Fenrir', 'Leda', 'Orus', 'Aoede', 'Callirrhoe', 'Autonoe',
    'Enceladus', 'Iapetus', 'Umbriel', 'Algieba', 'Despina', 'Erinome', 'Algenib', 'Rasalgethi', 'Laomedeia', 'Achernar',
    'Alnilam', 'Schedar', 'Gacrux', 'Pulcherrima', 'Achird', 'Zubenelgenubi', 'Vindemiatrix', 'Sadachbia', 'Sadaltager', 'Sulafat',
];
const VOICE_FIELD = { openai: 'openai.voice', elevenlabs: 'elevenlabs.voice_id', google: 'google.voice' };

const OPENAI_TTS_MODELS = [
    ['gpt-realtime-2.1-mini', 'gpt-realtime-2.1-mini (Recommandé — Realtime)'],
    ['gpt-realtime-2.1', 'gpt-realtime-2.1 (Realtime HD)'],
    ['gpt-4o-mini-tts', 'gpt-4o-mini-tts (Classique)'],
    ['tts-1-hd', 'tts-1-hd (Classique HD)'],
    ['tts-1', 'tts-1 (Classique)'],
];

const OPENAI_LIVE_MODELS = [
    ['gpt-live-1.1', 'gpt-live-1.1 (Recommandé)'],
    ['gpt-realtime-2.1', 'gpt-realtime-2.1'],
    ['gpt-realtime-2.1-mini', 'gpt-realtime-2.1-mini'],
];

const OPENAI_LIVE_BRAINS = [
    ['gpt-6-luna', 'gpt-6-luna (Recommandé)'],
    ['gpt-5.4', 'gpt-5.4'],
    ['gpt-5.4-mini', 'gpt-5.4-mini'],
    ['gpt-5', 'gpt-5'],
    ['gpt-4o', 'gpt-4o'],
];

const OPENAI_IMAGE_MODELS = [
    ['gpt-image-1', 'gpt-image-1 (Par défaut)'],
    ['gpt-image-1.5', 'gpt-image-1.5'],
    ['gpt-image-1-mini', 'gpt-image-1-mini'],
    ['gpt-image-2.6-sunburst', 'gpt-image-2.6-sunburst'],
];

const GOOGLE_TTS_MODELS = [
    ['gemini-3.8-flash-tts', 'gemini-3.8-flash-tts (Recommandé)'],
    ['gemini-3.8-flash-lite-tts', 'gemini-3.8-flash-lite-tts (Économique, -33 %)'],
    ['gemini-2.5-flash-preview-tts', 'gemini-2.5-flash-preview-tts'],
    ['gemini-2.5-pro-preview-tts', 'gemini-2.5-pro-preview-tts'],
];

const GOOGLE_LIVE_MODELS = [
    ['gemini-4-live', 'gemini-4-live (Recommandé)'],
    ['gemini-3.8-flash-live', 'gemini-3.8-flash-live'],
    ['gemini-2.5-flash-native-audio-preview', 'gemini-2.5-flash-native-audio-preview'],
];

const ELEVENLABS_TTS_MODELS = [
    ['eleven_multilingual_v2', 'eleven_multilingual_v2 (Recommandé — multilingue)'],
    ['eleven_v3', 'eleven_v3 (Expressif)'],
    ['eleven_flash_v2_5', 'eleven_flash_v2_5 (Ultra-rapide, -50 %)'],
    ['eleven_turbo_v2_5', 'eleven_turbo_v2_5 (Rapide, haute qualité)'],
];

const withCurrent = (pairs, current) => {
    const items = pairs.map(([value, label]) => ({ value, label }));
    const val = typeof current === 'string' ? current.trim() : '';
    if (val && !items.some((o) => o.value === val)) {
        return [{ value: val, label: `${val} (personnalisé)` }, ...items];
    }
    return items;
};

/**
 * The same lines read by each voice of the providers that have a key: a
 * click to listen, another to keep that voice. Saved with the page.
 */
function VoiceListen({ values, set }) {
    const { data, error, loading } = useResource(() => api('GET', '/admin/api/voices'));
    const [playing, setPlaying] = useState(null);
    const audio = useRef(null);
    useEffect(() => () => audio.current?.pause(), []);

    const listen = async (provider, voice) => {
        audio.current?.pause();
        setPlaying(`${provider}:${voice}`);
        try {
            const csrf = getCsrfToken();
            const response = await fetch('/admin/api/voices/sample', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', ...(csrf ? { 'X-CSRF-Token': decodeURIComponent(csrf) } : {}) },
                body: JSON.stringify({ provider, voice }),
            });
            if (!response.ok) {
                const body = await response.json().catch(() => ({}));
                throw new Error(body.message || __('The voice could not be read.'));
            }
            const url = URL.createObjectURL(await response.blob());
            audio.current = new Audio(url);
            audio.current.onended = () => { setPlaying(null); URL.revokeObjectURL(url); };
            await audio.current.play();
        } catch (e) {
            toast.error(e.message);
            setPlaying(null);
        }
    };

    if (loading) {
        return <Loading />;
    }
    if (error || !data) {
        return <Alert variant="destructive">{__('The voices could not be read.')}</Alert>;
    }
    const ready = data.data.filter((p) => p.configured);
    if (!ready.length) {
        return <p className="text-sm text-[var(--ds-text-secondary)]">{__('Save a key (or the address of Piper) to listen to the voices.')}</p>;
    }
    return (
        <div className="grid gap-4">
            <p className="text-sm text-[var(--ds-text-secondary)]">« {data.sample} »</p>
            {ready.map((p) => {
                const field = VOICE_FIELD[p.key];
                const chosen = field ? values[field] || p.default_voice : p.default_voice;
                return (
                    <div key={p.key} className="grid gap-2">
                        <p className="text-sm font-medium">{p.name}{values['voice.provider'] === p.key && <span className="ml-2 text-xs text-[var(--ds-text-secondary)]">{__('in use')}</span>}</p>
                        <div className="flex flex-wrap gap-2">
                            {p.voices.map((v) => {
                                const id = `${p.key}:${v.id}`;
                                const kept = chosen === v.id;
                                return (
                                    <div key={v.id} className={cn('inline-flex h-9 items-center gap-1 rounded-full border pr-1 pl-3 text-sm', kept ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10' : 'border-[var(--ds-border)]')}>
                                        <span>{v.label}</span>
                                        <IconButton size="sm" label={__('Listen')} onClick={() => listen(p.key, v.id)}>
                                            {playing === id ? <Loader2 className="animate-spin" /> : <Play />}
                                        </IconButton>
                                        {field && !kept && (
                                            <Button type="button" size="xs" variant="ghost" className="px-2" onClick={() => { set(field, v.id); set('voice.provider', p.key); }}>
                                                {__('Choose')}
                                            </Button>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                );
            })}
            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Your choice is kept when you save the page.')}</p>
        </div>
    );
}

/** Live connectivity check for the platform Composio MCP API key. */
/** This month's calls to the connected apps, company by company, ours next to Composio's own count. */
function ComposioUsage() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/options/composio/usage'), 'composio-usage');
    if (loading && !data) return <Loading rows={2} />;
    if (error) return <LoadError error={error} retry={reload} />;
    const usage = data?.data ?? data;
    const rows = usage?.companies ?? [];
    if (rows.length === 0) return <p className="text-sm text-[var(--ds-text-muted)]">Aucun appel ce mois-ci.</p>;
    const money = (n) => `${n.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 4 })} $`;
    return (
        <div className="grid gap-2" data-testid="composio-usage">
            {!usage.composio_available && <p className="text-xs text-[var(--ds-text-muted)]">Le décompte de Composio est indisponible : seuls nos chiffres sont montrés.</p>}
            <div className="overflow-x-auto rounded-lg border border-[var(--ds-border-divider)]">
                <table className="w-full text-sm">
                    <thead className="text-left text-xs text-[var(--ds-text-muted)]">
                        <tr className="border-b border-[var(--ds-border-divider)]">
                            <th className="px-3 py-2 font-medium">Entreprise</th>
                            <th className="px-3 py-2 text-right font-medium">Appels</th>
                            <th className="px-3 py-2 text-right font-medium">Coût</th>
                            <th className="px-3 py-2 text-right font-medium">Selon Composio</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[var(--ds-border-divider)]">
                        {rows.map((r) => (
                            <tr key={r.workspace_id}>
                                <td className="px-3 py-2">{r.name}</td>
                                <td className="px-3 py-2 text-right tabular-nums">{r.calls}</td>
                                <td className="px-3 py-2 text-right tabular-nums">{money(r.cost_usd)}</td>
                                <td className={cn('px-3 py-2 text-right tabular-nums', r.composio_calls !== null && r.composio_calls !== r.calls && 'text-[var(--ds-yellow)]')}>
                                    {r.composio_calls === null ? '—' : r.composio_calls}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

function ComposioTest({ catalog }) {
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState(null);

    const runTest = async () => {
        setBusy(true);
        try {
            const res = await adminApi('POST', '/options/composio/test');
            const data = res?.data ?? res;
            setResult(data);
            if (data?.ok) {
                toast.success(__('Composio connection verified.'));
            } else {
                toast.error(data?.error || __('Composio connection failed.'));
            }
        } catch (err) {
            setResult({ ok: false, error: err?.message || __('Composio connection failed.') });
            toast.error(err?.message || __('Composio connection failed.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="grid gap-3">
            {catalog.composio_env_configured && (
                <Alert variant="success">
                    {__('A COMPOSIO_API_KEY environment variable is currently configured on the server. Saving a key above overrides it.')}
                </Alert>
            )}
            <div className="flex flex-wrap items-center gap-3">
                <Button type="button" variant="outline" size="sm" busy={busy} onClick={runTest}>
                    <Plug className="size-4" aria-hidden />
                    {__('Test Composio connection')}
                </Button>
                {result && (
                    <span className={cn('text-xs font-medium', result.ok ? 'text-[var(--ds-green)]' : 'text-[var(--ds-danger)]')}>
                        {result.ok
                            ? __('Connected to Composio API v3.1 (HTTP :code).', { code: result.http_status || 200 })
                            : (result.error || __('Connection failed.'))}
                    </span>
                )}
            </div>
            <p className="text-xs text-[var(--ds-text-secondary)]">
                {__('Each company connects its own CRM, calendar or messaging accounts from Company → Settings → Integrations, strictly isolated under ws_{company_id}.')}
            </p>
        </div>
    );
}

/* ------------------------------------------------------- Declarations */

const CLAUDE_MODELS = [
    { value: 'claude-haiku-5-5', label: 'Claude Haiku 5.5' },
    { value: 'claude-sonnet-5-5', label: 'Claude Sonnet 5.5' },
    { value: 'claude-opus-5-5', label: 'Claude Opus 5.5' },
];
const aiModelOptions = ({ catalog }) => (catalog?.ai_models?.length ? catalog.ai_models : CLAUDE_MODELS);
const EFFORTS = [['none', 'Aucun'], ['minimal', 'Minimal'], ['low', 'Faible'], ['medium', 'Moyen'], ['high', 'Élevé'], ['xhigh', 'Très élevé'], ['max', 'Maximum']];

/** What « Automatique » answers with today: the newest of a line, or the main model. */
const newest = (line) => (ctx) => aiModelOptions(ctx).find((m) => m.value === ctx.catalog?.newest_claude?.[line]);
const mainModel = (ctx) => aiModelOptions(ctx).find((m) => m.value === ctx.values['ai.model_primary']);

/** The model of one module, and its level among those this model takes. `only`: the module that does not take them all. */
const modelFields = (modelKey, effortKey, { auto = null, today, fallback, only, effort, hint }) => {
    const models = (ctx) => aiModelOptions(ctx).filter((m) => !only || m.modules?.includes(only));
    return [
        {
            key: modelKey,
            type: 'select',
            label: 'Modèle',
            default: auto ? 'auto' : fallback,
            options: (ctx) => {
                const now = today?.(ctx)?.label;
                return [...(auto ? [{ value: 'auto', label: now ? `${auto} (${now})` : auto }] : []), ...models(ctx)];
            },
            hint,
        },
        ...(effortKey ? [{
            key: effortKey,
            type: 'select',
            label: 'Niveau de réflexion',
            default: 'auto',
            options: (ctx) => {
                const chosen = models(ctx).find((m) => m.value === ctx.values[modelKey]) || today?.(ctx);
                const saved = ctx.values[effortKey];
                return [
                    { value: 'auto', label: effort ? `Automatique (${effort})` : 'Automatique' },
                    ...EFFORTS.filter(([key]) => chosen?.efforts?.includes(key) || key === saved).map(([key, label]) => ({ value: key, label: chosen?.efforts?.includes(key) ? label : `${label} (non pris par ce modèle, donc automatique)` })),
                ];
            },
            hint: 'Plus il est élevé, plus la réponse est réfléchie, lente et chère. Les niveaux permis à chaque modèle se règlent dans Modèles.',
        }] : []),
    ];
};

const FIXED_MODELS = [
    ['transcription', 'Transcription des fichiers audio et vidéo', 'Le seul à donner l’heure de chaque phrase, qu’il faut aux sous-titres et aux étapes.'],
    ['dictation', 'Dictée dans le chat', 'La clé OpenAI suffit.'],
    ['webinar_voice', 'Voix des webinaires enregistrés', 'La voix se choisit dans chaque webinaire.'],
    ['webinar_rescue', 'Webinaires, en secours', 'Répond seulement si le modèle des petites tâches est en panne.'],
];

/** The models written in the code: nothing to choose, but none works unseen. */
function FixedModels({ catalog }) {
    return (
        <ul className="divide-y divide-[var(--ds-border)]" data-testid="fixed-models">
            {FIXED_MODELS.map(([key, label, why]) => (
                <li key={key} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0">
                    <div className="min-w-0">
                        <p className="text-sm font-medium">{label}</p>
                        <p className="text-xs text-[var(--ds-text-secondary)]">{why}</p>
                    </div>
                    <Badge>{catalog?.fixed_models?.[key]}</Badge>
                </li>
            ))}
        </ul>
    );
}

/**
 * The model that reads the documents, saved on its own: another one reads everything again, so it is asked first,
 * and how far it is shows here.
 */
function SearchModel() {
    const { data, error, reload } = useResource(() => adminApi('GET', '/knowledge'), 'knowledge-index');
    const [picked, setPicked] = useState(null);
    const k = data?.data;
    const reading = k?.meaning && k.to_read > 0;
    useEffect(() => {
        if (!reading) return undefined;
        const timer = setInterval(reload, 15000);
        return () => clearInterval(timer);
    }, [reading, reload]);
    if (error && !k) return <LoadError error={error} retry={reload} />;
    if (!k) return <Loading />;
    const chosen = picked ?? k.model;
    const minutes = Math.max(1, Math.ceil(k.passages / 640));
    return (
        <div className="grid gap-3" data-testid="search-model">
            <div className="grid gap-1.5 sm:max-w-md">
                <Label htmlFor="search-model">Modèle</Label>
                <Select id="search-model" value={chosen} onValueChange={setPicked} options={k.models.filter((m) => m.configured || m.value === k.model)} />
                <p className="text-xs text-[var(--ds-text-secondary)]">OpenAI et Gemini seulement. Un modèle apparaît quand la clé de son fournisseur est enregistrée.</p>
            </div>
            {chosen !== k.model && (
                <Alert>
                    <div className="grid justify-items-start gap-3">
                        <p>Changer de modèle oblige à relire tous les documents et toutes les formations : {k.passages.toLocaleString('fr-FR')} passages, environ {minutes} min. Pendant ce temps, la recherche se fait par les mots seulement et peut manquer des réponses. La relecture est à la charge de la plateforme.</p>
                        <ConfirmDialog
                            trigger={<Button type="button" size="sm">Changer et tout relire</Button>}
                            title="Changer le modèle de recherche ?"
                            description={`${k.passages.toLocaleString('fr-FR')} passages seront relus par ${k.models.find((m) => m.value === chosen)?.label}. La recherche se fait par les mots seulement jusqu’à la fin.`}
                            confirm="Changer et tout relire"
                            destructive={false}
                            onConfirm={async () => {
                                await upload('/admin/api/options', formOf([{ key: 'assistant.embedding_model', type: 'text' }], { 'assistant.embedding_model': chosen }));
                                toast.success('Modèle changé. La relecture commence dans la minute.');
                                setPicked(null);
                                await reload();
                            }}
                        />
                    </div>
                </Alert>
            )}
            {reading && (
                <Alert data-testid="search-model-reading">Relecture en cours : {(k.passages - k.to_read).toLocaleString('fr-FR')} passages lus sur {k.passages.toLocaleString('fr-FR')}. La recherche se fait par les mots seulement jusqu’à la fin.</Alert>
            )}
        </div>
    );
}

function OtherModelPages() {
    return (
        <div className="flex flex-wrap gap-2">
            <Link to="/admin/settings/openrouter" className={badgeLink}>Images, vidéos et musique</Link>
            <Link to="/admin/settings/video-vision" className={badgeLink}>Analyse des vidéos</Link>
            <Link to="/admin/settings/voice" className={badgeLink}>Voix et vocal en direct</Link>
        </div>
    );
}
const sw = (key, label, hint, extra) => ({ key, type: 'switch', label, hint, ...extra });
const txt = (key, label, extra) => ({ key, type: 'text', label, ...extra });
const secret = (key, label, extra) => ({ key, type: 'secret', label, ...extra });
const opts = (pairs) => pairs.map(([value, label]) => ({ value, label }));

const callback = (provider) => ({ key: `${provider}.callback`, type: 'copy', value: () => `${window.location.origin}/auth/${provider}` });

function provider(key, name, { id = 'client_id', idLabel = __('Client ID'), secretKey = 'client_secret', urlLabel }) {
    const on = (v) => v[`${key}.is_sso_enabled`];
    return {
        title: name,
        group: 'identity-providers',
        sections: [{
            fields: [
                sw(`${key}.is_sso_enabled`, __('Sign in with :name', { name })),
                txt(`${key}.${id}`, idLabel, { required: true, show: on }),
                secret(`${key}.${secretKey}`, __('Client secret'), { show: on }),
                { ...callback(key), label: urlLabel, show: on, wide: true },
            ],
        }],
    };
}

function tag(key, name, fields) {
    return { title: name, group: 'script-tags', sections: [{ fields: [sw(`script_tags.${key}.is_enabled`, __('Status')), ...fields] }] };
}

/** Every settings page that is only fields. The key is its address under /admin/settings. */
/** A text of the default templates, filled with the text provided until the super-admin writes its own. */
const provided = (group, name, label, extra) => ({ key: `${group}.${name}`, type: 'text', label, default: (d) => d.templates[group][name], ...extra });

const PAGES = () => ({
    templates: {
        title: __('Default templates'),
        note: __('A company that has not changed its certificate or its reminders follows these texts, at once. A company that changed a text keeps its own; the certificates already delivered keep theirs.'),
        sections: [
            {
                title: __('Certificate'),
                fields: [
                    provided('certificate', 'title', __('Title'), { required: true, max: 120 }),
                    provided('certificate', 'sentence', __('Sentence'), { required: true, max: 255, hint: __('Between the name of the person and the title of the course: « Awa Diallo a suivi avec succès Prise en main de Word ».') }),
                    provided('certificate', 'signer_name', __('Who signs'), { max: 120, hint: __('Empty: no signature.') }),
                    provided('certificate', 'signer_role', __('Their role'), { max: 120 }),
                ],
            },
            {
                title: __('Reminders'),
                fields: [
                    provided('reminders', 'subject_before', __('Subject before the due date'), { required: true, max: 200, wide: true }),
                    provided('reminders', 'body_before', __('Text before the due date'), { type: 'textarea', rows: 6, required: true, max: 5000, wide: true, hint: __('Fields: {prénom}, {formation}, {échéance}.') }),
                    provided('reminders', 'subject_after', __('Subject after the due date'), { required: true, max: 200, wide: true }),
                    provided('reminders', 'body_after', __('Text after the due date'), { type: 'textarea', rows: 6, required: true, max: 5000, wide: true, hint: __('Fields: {prénom}, {formation}, {échéance}.') }),
                ],
            },
            {
                title: __('Live webinars (platform defaults)'),
                fields: [
                    {
                        key: 'webinar.default_voice',
                        type: 'select',
                        label: __('Default AI presenter voice'),
                        default: 'brise',
                        options: opts([['brise', __('Brise (French, feminine)')], ['sillage', __('Sillage (French, masculine)')], ['marin', 'Marin'], ['cedar', 'Cedar']]),
                        hint: __('Applied to new webinars unless the company sets its own default.'),
                    },
                    {
                        key: 'webinar.default_duration_min',
                        type: 'select',
                        default: '30',
                        label: __('Default duration (min)'),
                        options: ({ options }) => webinarDurationOptions({ current: options?.webinar?.default_duration_min }),
                        hint: __('Up to 60 min (live GPT-Live session ceiling).'),
                    },
                    {
                        key: 'webinar.default_timezone',
                        type: 'select',
                        default: 'Europe/Paris',
                        label: __('Default time zone'),
                        options: ({ options }) => timezoneOptions({ current: options?.webinar?.default_timezone }),
                    },
                ],
            },
        ],
    },
    general: {
        title: __('General'),
        sections: [
            {
                title: __('Website'),
                fields: [
                    txt('site.name', __('Name'), { placeholder: 'DemoBox' }),
                    txt('site.domain', __('Site domain'), { placeholder: 'subdomain.example.com:8080', hint: __('The domain, a subdomain if any and the port if it is not 80 or 443. No protocol, no path.') }),
                    sw('site.is_secure', __('SSL enabled'), __('Only with a certificate installed on the server. Sign-in with Google and payments need it.')),
                    sw('site.is_landing_page_enabled', __('Landing page'), __('Off, visitors go straight to the sign-in page.'), { default: true }),
                    sw('site.search_engines', __('Search engines'), __('On, Google and the others may index the landing page and the product pages. Leave off until the site is live.')),
                    txt('site.landing_demo_url', __('Live demo on the landing page'), { placeholder: '/w/demo-demobox', hint: __('The public page of a live demo: the main button of the public site opens it over the page. Empty, the button offers to register the company.') }),
                    txt('site.contact_email', __('Contact e-mail'), { input: 'email', placeholder: 'contact@example.com', hint: __('Receives the messages of the contact page, and is shown on it. Empty: the messages go to the administrator address configured on the server and no address is shown.') }),
                    txt('site.contact_whatsapp', __('WhatsApp number'), { placeholder: '+221 77 000 00 00', hint: __('Shown on the contact page, which opens a WhatsApp conversation. Empty: not shown.') }),
                    txt('site.booking_url', __('Appointment booking link'), { input: 'url', placeholder: 'https://calendly.com/…', hint: __('Your Calendly page or the like, on the contact page. Empty: not shown.') }),
                    txt('site.status_url', __('Service status page'), { input: 'url', placeholder: 'https://status.example.com', hint: __('Your Better Stack page or the like, linked in the footer of the public site. Empty: not shown.') }),
                    txt('site.default_app_page', __('Default page after sign-in'), { placeholder: '/app', hint: __('The super-admins always land on the administration.') }),
                ],
            },
            {
                title: __('Desktop agent & supervision'),
                fields: [
                    txt('agent.store_url', __('Microsoft Store page'), { placeholder: 'https://apps.microsoft.com/detail/…', wide: true, hint: __('Shown in Workstations, to install the agent. Its address once the Store has published it.') }),
                    txt('agent.installer_url', __('Fallback installer'), { placeholder: 'https://…', wide: true, hint: __('The installer of the agent, for a PC without the Store. Empty: not shown.') }),
                    txt('agent.target_version', __('Minimum required agent version'), { placeholder: ({ catalog }) => catalog.agent_env_target_version || '1.0.0', max: 32, hint: __('Workstations running an older version show "Update required" in supervision. Empty: uses AGENT_TARGET_VERSION if set.') }),
                    { key: 'agent.offline_alert_minutes', type: 'number', min: 5, max: 1440, default: '15', label: __('Offline alert delay (min)'), hint: __('Raises an alert when an active PC stays offline while tutorial requests are waiting.') },
                    { key: 'agent.consecutive_failures_alert', type: 'number', min: 1, max: 20, default: '3', label: __('Consecutive failures before alert'), hint: __('Raises an alert when a PC fails this many runs in a row over 24 hours.') },
                ],
            },
            {
                title: 'SEO',
                fields: [
                    txt('site.keywords', __('Keywords'), { placeholder: 'DemoBox' }),
                    { key: 'site.description', type: 'textarea', label: __('Description'), wide: true },
                ],
            },
        ],
    },
    accounts: {
        title: __('Accounts'),
        sections: [{
            fields: [
                sw('site.user_accounts_enabled', __('User accounts'), __('Off, nobody but the super-admins can sign in.'), { default: true }),
                sw('site.allow_account_deletion', __('Account deletion'), __('On, people can delete their own account. The super-admins always can.')),
                {
                    key: 'site.email_verification_policy',
                    type: 'select',
                    label: __('E-mail verification'),
                    default: 'none',
                    show: (v) => v['site.user_accounts_enabled'],
                    options: opts([['none', __('None')], ['relaxed', __('Relaxed')], ['strict', __('Strict')]]),
                    hint: (v) => ({
                        none: __('The address is never checked.'),
                        relaxed: __('People can sign in at once; a banner asks them to confirm their address.'),
                        strict: __('Until they confirm their address, people reach only their account pages.'),
                    }[v['site.email_verification_policy']]),
                },
                {
                    key: 'site.idp_email_status',
                    type: 'select',
                    label: __('E-mail from Google, GitHub…'),
                    default: 'ignore',
                    show: (v) => v['site.user_accounts_enabled'],
                    options: opts([['ignore', __('Ignore')], ['auto', __('As the provider says')], ['verified', __('Always confirmed')]]),
                },
                sw('site.user_signup_enabled', __('Sign-up form'), __('Off, nobody can register; current accounts still sign in.'), { default: true, show: (v) => v['site.user_accounts_enabled'] }),
                {
                    key: 'site.phone_requirement_policy',
                    type: 'select',
                    label: __('Phone number at sign-up'),
                    default: 'none',
                    show: (v) => v['site.user_accounts_enabled'] && v['site.user_signup_enabled'],
                    options: opts([['none', __('Not asked')], ['relaxed', __('Optional')], ['strict', __('Mandatory')]]),
                    hint: __('New registrations only.'),
                },
                {
                    key: 'site.phone_requirement_purpose',
                    type: 'textarea',
                    label: __('Why the phone number is asked'),
                    max: 255,
                    wide: true,
                    show: (v) => v['site.user_accounts_enabled'] && v['site.user_signup_enabled'] && v['site.phone_requirement_policy'] !== 'none',
                    hint: __('Shown at sign-up. Empty to say nothing.'),
                },
                sw('site.disposable_emails', __('Disposable e-mail addresses'), __('On, people can register with a throwaway address.'), { show: (v) => v['site.user_accounts_enabled'] && v['site.user_signup_enabled'] }),
                { key: 'site.workspace_cap', type: 'number', min: 1, label: __('Companies a person can own'), placeholder: __('Unlimited'), hint: __('1 is the personal space only. 2 or more lets people create a shared company. Empty for unlimited.') },
            ],
        },
        {
            title: __('Personal API keys'),
            fields: [
                sw('features.api.is_enabled', __('Allow REST API keys for users'), __('Lets signed-in users generate a personal API key from My account → Security.')),
                sw('features.admin_api.is_enabled', __('Allow REST API keys for super-admins'), __('Lets super-admins generate an administration API key from My account → Security.')),
            ],
        }],
    },
    appearance: {
        title: __('Appearance'),
        sections: [{
            fields: [
                { key: 'color_scheme.modes', type: 'modes', label: __('Modes'), wide: true },
                {
                    key: 'color_scheme.default',
                    type: 'select',
                    label: __('Mode by default'),
                    default: 'system',
                    show: (v) => v['color_scheme.modes'].length > 1,
                    options: opts([['system', __('As the device')], ['light', __('Light')], ['dark', __('Dark')]]),
                },
                { key: 'color_scheme.accent', type: 'color', label: __('Accent colour'), placeholder: '#d3f36b' },
                { key: 'color_scheme.accent_content', type: 'color', label: __('Text on the accent'), placeholder: '#3f4246', hint: __('For the administration and the application; the landing page may keep its own.') },
            ],
        }],
    },
    logo: {
        title: __('Logo'),
        sections: [
            { title: __('Favicon'), fields: [{ key: 'brand.favicon', type: 'file', label: __('Favicon') }] },
            {
                title: __('Main logo'),
                fields: [
                    { key: 'brand.logo', type: 'file', label: __('Light mode'), hint: __('Header of the site and the e-mails.') },
                    { key: 'brand.logo_dark', type: 'file', label: __('Dark mode') },
                ],
            },
            {
                title: __('Second logo'),
                fields: [
                    { key: 'brand.alternative_logo', type: 'file', label: __('Light mode'), hint: __('Footer of the site and the e-mails.') },
                    { key: 'brand.alternative_logo_dark', type: 'file', label: __('Dark mode') },
                ],
            },
        ],
        note: __('PNG, JPG, WEBP, GIF or ICO, 5 MB at most. SVG is refused.'),
    },
    billing: {
        title: __('Billing'),
        sections: [
            {
                title: __('General'),
                fields: [
                    sw('billing.address_enabled', __('Billing address'), __('On, the address is asked at payment.')),
                    {
                        key: 'billing.currency',
                        type: 'select',
                        label: __('Currency'),
                        default: 'XOF',
                        options: ({ catalog }) => catalog.currencies.map((c) => ({ value: c.code, label: `${c.name} (${c.code})` })),
                        hint: __('Every plan price is in this currency. Changing it converts no price.'),
                    },
                    {
                        key: 'currency.provider',
                        type: 'select',
                        label: __('Exchange rates'),
                        options: ({ catalog }) => [{ value: NONE, label: __('None') }, ...catalog.rate_providers.map((p) => ({ value: p.key, label: p.name }))],
                        hint: (v) => (v['currency.provider'] === NONE ? __('Everything is charged in the currency above.') : __('Its key is under Settings, Exchange rates.')),
                    },
                    txt('billing.pricing_page_url', __('Page of detailed prices'), { placeholder: '/#pricing', hint: __('/#pricing for the landing page, a full address for another site, empty to hide the button.') }),
                ],
            },
            {
                title: __('Tax'),
                fields: [
                    { key: 'billing.tax_engine', type: 'select', label: __('Tax engine'), default: 'none', options: ({ catalog }) => catalog.tax_engines.map((t) => ({ value: t.key, label: t.name })) },
                    {
                        key: 'billing.tax_base',
                        type: 'select',
                        label: __('Tax base'),
                        default: 'discounted_line',
                        options: opts([['discounted_line', __('After the coupon, when there is one')], ['list_price', __('Full list price')]]),
                    },
                ],
            },
            {
                title: __('Credits'),
                fields: [
                    sw('billing.custom_credits.enabled', __('Credits at any amount'), __('On, the owner may buy the amount of credits they want, at the one rate of « Costs and credits » (credits per dollar ÷ francs per dollar).')),
                    sw('billing.negative_balance_enabled', __('Negative balance'), __('On, an action already started may end below zero; nothing new starts until the debt is paid.')),
                    { key: 'billing.paystack_fee_pct', type: 'number', min: 0, max: 15, step: '0.01', default: '2.9', label: 'Frais Paystack (%)', hint: 'Pourcentage prélevé par Paystack sur chaque encaissement (utilisé pour la rentabilité).' },
                    { key: 'billing.paystack_fixed_fee', type: 'number', min: 0, step: '1', default: '0', label: 'Frais fixe Paystack', hint: 'Montant fixe prélevé par Paystack par transaction (en unité mineure).' },
                    { key: 'limits.cloud_capture_standard_monthly_quota', type: 'number', min: 1, max: 500, step: '1', default: '5', label: 'Quota mensuel Capture Cloud (Standard)', hint: 'Nombre de captures cloud découverte autorisées par mois sur le forfait Standard.' },
                    { key: 'limits.roleplay_max_minutes', type: 'number', min: 1, max: 15, step: '1', default: '5', label: 'Durée maximale mise en situation orale (min)', hint: 'Plafond serveur par session vocale de mise en situation (en minutes).' },
                ],
            },
            {
                title: __('Trial'),
                fields: [
                    { key: 'billing.trial_period_days', type: 'number', min: 0, max: 90, required: true, default: '0', label: __('Days of trial'), hint: __('0 for none. A company gets one trial only.') },
                    sw('billing.trial_without_payment', __('Trial without payment'), __('On, the trial starts without a means of payment; one is asked when it ends.')),
                ],
            },
            {
                title: __('Market place'),
                fields: [
                    { key: 'market.commission_percent', type: 'number', min: 0, max: 50, step: 'any', required: true, default: '20', label: __('Commission (%)'), hint: __('Kept by the platform on each sale, before the payout to the company.') },
                    { key: 'market.refund_days', type: 'number', min: 0, max: 60, required: true, default: '14', label: __('Days to ask for a refund'), hint: __('0 for no refund. A sale is paid out once this window has passed.') },
                    {
                        key: 'market.payout_every',
                        type: 'select',
                        label: __('Payouts'),
                        default: 'month',
                        options: opts([['week', __('Every week')], ['month', __('Every month')]]),
                    },
                ],
            },
            {
                title: __('Plans given automatically'),
                fields: [
                    {
                        key: 'billing.signup_plan',
                        type: 'select',
                        label: __('Plan at sign-up'),
                        options: ({ plans }) => [{ value: NONE, label: __('None') }, ...plans],
                        hint: __('New companies get it without paying. With a paid plan, turn the trial on.'),
                    },
                    {
                        key: 'billing.fallback_plan',
                        type: 'select',
                        label: __('Plan after an end'),
                        options: ({ plans }) => [{ value: NONE, label: __('None') }, ...plans],
                        hint: __('Given when a subscription ends or fails to renew.'),
                    },
                ],
            },
        ],
    },
    'payments/paystack': {
        title: 'Paystack',
        sections: [{
            fields: [
                secret('paystack.secret_key', __('Secret key'), { hint: [__('A key starting with sk_test_ uses the test mode, sk_live_ the live mode.'), __('Empty here: the key of the PAYSTACK_SECRET_KEY environment variable applies.')] }),
                { key: 'paystack.webhook', type: 'copy', label: __('Webhook URL to give to Paystack:'), value: () => `${window.location.origin}/webhooks/paystack`, wide: true },
            ],
        }],
    },
    'rate-providers/currencyapi': {
        title: 'CurrencyAPI',
        sections: [{ fields: [secret('currencyapi.api_key', __('API key'), { hint: __('In your CurrencyAPI account, under API keys.') })] }],
    },
    mail: {
        title: __('E-mail'),
        sections: [{
            fields: [
                { key: 'mail.transport', type: 'select', label: __('Sending'), default: 'null', options: opts([['null', __('Nothing is sent')], ['smtp', 'SMTP']]) },
                txt('mail.from.address', __('Sender address'), { input: 'email', placeholder: 'example@agent-formation.test' }),
                txt('mail.from.name', __('Sender name')),
            ],
        }],
    },
    smtp: {
        title: 'SMTP',
        path: '/options/smtp',
        note: __('Saving opens a connection to the server: the settings are kept only if it answers.'),
        sections: [{
            fields: [
                txt('smtp.host', __('Host'), { required: true }),
                { key: 'smtp.port', type: 'number', label: __('Port'), required: true, hint: __('Common ports: 25, 465, 587 or 2525') },
                txt('smtp.username', __('Username'), { required: true }),
                secret('smtp.password', __('Password')),
            ],
        }],
    },
    policies: {
        title: __('Policies'),
        sections: [
            ...[['tos', __('Terms of service')], ['privacy', __('Privacy policy')], ['refund', __('Refund policy')], ['legal', __('Legal notice')], ['dpa', __('Data processing agreement')]].map(([key, title]) => ({
                title,
                fields: [{ key: `policies.${key}`, type: 'textarea', rows: 12, label: __('Content'), wide: true, hint: __('Markdown is supported. A full address alone sends to an outside page.') }],
            })),
            {
                title: __('Data retention'),
                fields: [txt('policies.retention_version', __('Retention policy version'), {
                    max: 64,
                    placeholder: ({ catalog }) => catalog.retention_version || 'immediate-v1',
                    hint: __('Recorded with every erasure request. Empty, the value of the server applies, shown in grey.'),
                })],
            },
        ],
    },
    'public-details': {
        title: __('Public details'),
        sections: [
            {
                title: __('Business'),
                fields: [
                    txt('business.name', __('Business name'), { placeholder: 'Acme, Inc.' }),
                    { key: 'business.address', type: 'textarea', label: __('Business address'), wide: true },
                ],
            },
            {
                title: __('Social networks'),
                fields: [['x', 'X'], ['facebook', 'Facebook'], ['instagram', 'Instagram'], ['tiktok', 'TikTok'], ['discord', 'Discord'], ['linkedin', 'LinkedIn'], ['youtube', 'YouTube'], ['github', 'GitHub'], ['telegram', 'Telegram'], ['vk', 'VK']]
                    .map(([key, label]) => txt(`links.${key}`, label, { input: 'url', placeholder: 'https://' })),
            },
        ],
    },
    recaptcha: {
        title: 'reCAPTCHA',
        sections: [{
            fields: [
                sw('recaptcha.is_enabled', __('Protect the public forms with Google reCAPTCHA')),
                txt('recaptcha.site_key', __('Site key'), { required: true, show: (v) => v['recaptcha.is_enabled'] }),
                secret('recaptcha.secret_key', __('Secret key'), { show: (v) => v['recaptcha.is_enabled'] }),
            ],
        }],
    },
    storage: {
        title: __('Storage'),
        sections: [{
            fields: [
                { key: 'cdn.adapter', type: 'select', label: __('Where the files go'), default: 'local', options: ({ catalog }) => catalog.cdn_adapters.map((a) => ({ value: a.key, label: a.name })), hint: __('Changing it moves no file already stored.') },
                {
                    key: 'cdn.group_by',
                    type: 'select',
                    label: __('Folders'),
                    default: 'none',
                    options: opts([['none', __('None')], ['workspace', __('By company')], ['user', __('By person')], ['workspace_user', __('By company, then person')]]),
                    hint: __('New files only.'),
                },
                sw('cdn.sign_urls', __('Signed links'), __('Private files are reached through links that expire.')),
            ],
        }],
    },
    chats: {
        title: 'Modèles de l’IA',
        note: 'Tous les modèles qui travaillent sur la plateforme sont ici. Vos clients ne voient ni ces modèles ni ces niveaux. Un changement vaut dès la demande suivante, sans rien réinstaller.',
        sections: [
            { title: 'Chat de création', fields: modelFields('ai.creator_model', 'ai.creator_effort', { auto: 'Le Sonnet le plus récent', today: newest('sonnet'), hint: 'Répond au créateur, écrit les documents et lance les tutos et les films. Si un forfait ne propose pas ce modèle, un autre modèle de ce forfait répond.' }) },
            { title: 'SOP Studio', fields: modelFields('ai.sop_model', 'ai.sop_effort', { auto: 'Le modèle principal', today: mainModel, hint: 'Écrit les procédures avec le créateur.' }) },
            { title: 'Assistant des apprenants', fields: modelFields('assistant.model', 'assistant.effort', { fallback: 'claude-haiku-5-5', hint: __('Answers the questions, from the extracts of the courses.') }) },
            { title: 'Assistant des apprenants, questions difficiles', fields: modelFields('assistant.model_complex', 'assistant.effort_complex', { fallback: 'claude-sonnet-5-5', hint: 'Pour une longue question, ou quand la réponse vient de trois formations ou plus.' }) },
            { title: 'Tutos filmés : découverte du logiciel', fields: modelFields('ai.capture_model', 'ai.capture_effort', { auto: 'Le Sonnet le plus récent', today: newest('sonnet'), only: 'capture', effort: 'moyen', hint: 'Trouve son chemin dans le logiciel du client et écrit le scénario. La liste ne montre que les modèles essayés sur un écran.' }) },
            { title: 'Tutos filmés : surveillance du tournage', fields: modelFields('ai.capture_guard_model', 'ai.capture_guard_effort', { auto: 'Le Haiku le plus récent', today: newest('haiku'), only: 'capture_guard', effort: 'moyen', hint: 'Vérifie l’écran avant chaque geste : un modèle lent ralentit tout le tournage. La liste ne montre que les modèles essayés sur un écran.' }) },
            { title: 'Films, qualité Standard', fields: modelFields('ai.film_standard_model', 'ai.film_standard_effort', { auto: 'Le Sonnet le plus récent', today: newest('sonnet'), only: 'film_standard', effort: 'élevé', hint: 'Claude seulement : l’atelier de films est bâti dessus. L’estimation montrée au client suit le prix du modèle choisi.' }) },
            { title: 'Films, qualité Avancé', fields: modelFields('ai.film_advanced_model', 'ai.film_advanced_effort', { auto: 'L’Opus le plus récent', today: newest('opus'), only: 'film_advanced', effort: 'élevé', hint: 'Le client choisit Standard ou Avancé au moment de demander son film.' }) },
            { title: 'Quiz', fields: modelFields('ai.quiz_model', null, { auto: 'Le modèle des petites tâches', today: (ctx) => aiModelOptions(ctx).find((m) => m.value === ctx.values['ai.model_fast']), hint: 'Écrit les questions à partir des leçons.' }) },
            {
                title: 'Tout le reste',
                fields: [
                    { key: 'ai.model_primary', type: 'select', label: 'Modèle principal', default: 'claude-sonnet-5-5', options: aiModelOptions, hint: 'Prend la place d’un modèle éteint, et écrit les articles du site.' },
                    { key: 'ai.model_fast', type: 'select', label: 'Modèle des petites tâches', default: 'claude-haiku-5-5', options: (ctx) => aiModelOptions(ctx).filter((m) => !String(m.value).startsWith('claude-fable')), hint: 'Titres, textes de voix off, scripts et réponses des webinaires, résumé des longues conversations, retouches d’un passage.' },
                    { key: 'ai.model_advisor', type: 'select', label: __('Adviser'), default: 'auto', options: (ctx) => [{ value: 'auto', label: __('The newest Opus') }, { value: 'none', label: __('No adviser') }, ...aiModelOptions(ctx).filter((m) => /^claude-(sonnet|opus|fable)-/.test(m.value))], hint: __('Asked for a second opinion by the agent of the chat before a big job, or when it is stuck. It must be stronger than the model of the conversation; otherwise nobody is asked. Its tokens are charged at its own price.') },
                ],
            },
            { title: 'Recherche dans les documents et les formations', fields: [], render: () => <SearchModel /> },
            { title: 'Réglés sur leur propre page', fields: [], render: () => <OtherModelPages /> },
            { title: 'Fixes, rien à choisir', fields: [], render: ({ catalog }) => <FixedModels catalog={catalog} /> },
        ],
    },
    claude: {
        title: 'Claude',
        sections: [
            { fields: [secret('anthropic.api_key', __('Anthropic API key'), { hint: __('The desktop agents reach Claude through the platform: this key stays here and never reaches them. The film studio works with it too.') })] },
            {
                title: 'Travail de l’agent',
                fields: [
                    { key: 'ai.work_budget', type: 'number', min: 20, max: 100000, step: 50, label: 'Limite par travail, en crédits', placeholder: '500', hint: 'Ce que l’agent peut dépenser pour une demande sans signe de son créateur. Arrivé là, il remet ce qui est fait et propose de continuer. Vide : 500. Chaque entreprise peut choisir la sienne dans ses paramètres.' },
                ],
            },
        ],
    },
    openrouter: {
        title: 'OpenRouter',
        sections: [
            {
                fields: [
                    secret('openrouter.api_key', __('OpenRouter API key'), {
                        hint: [
                            __('The models of the catalog, other than Claude, go through OpenRouter with this key. It stays on the server.'),
                            __('Every call refuses the providers that store the data or train on it.'),
                        ],
                    }),
                ],
            },
            {
                title: __('AI media generation'),
                fields: [
                    {
                        key: 'openrouter.image_model',
                        type: 'select',
                        label: __('Image model'),
                        default: 'google/gemini-nano-banana-2.1',
                        wide: true,
                        options: opts([
                            ['google/gemini-nano-banana-2.1', 'Google Nano Banana 2.1 (recommandé)'],
                            ['black-forest-labs/flux-3-image', 'Black Forest Labs FLUX 3 Image'],
                            ['bytedance-seed/seedream-5-5', 'ByteDance Seedream 5.5'],
                            ['openai/gpt-image-2.6-sunburst', 'OpenAI GPT Image 2.6 Sunburst'],
                            ['qwen/qwen-image-2.1-pro', 'Qwen Image 2.1 Pro'],
                        ]),
                        hint: __('Used when the agent embeds AI-generated images (photos, illustrations, 3D renders) inside animated lessons.'),
                    },
                    {
                        key: 'openrouter.video_model',
                        type: 'select',
                        label: __('Video model'),
                        default: 'bytedance/seedance-2.5',
                        wide: true,
                        options: opts([
                            ['bytedance/seedance-2.5', 'ByteDance Seedance 2.5 (1080p, tous formats — recommandé)'],
                            ['bytedance/seedance-2.5-flash', 'ByteDance Seedance 2.5 Flash (rapide)'],
                            ['google/veo-3.1', 'Google Veo 3.1 (cinéma 1080p)'],
                            ['google/veo-3.1-fast', 'Google Veo 3.1 Fast (rapide 1080p)'],
                            ['black-forest-labs/flux-3-video', 'Black Forest Labs FLUX.3 Video (cinéma 1080p)'],
                            ['alibaba/wan-3.0-prime', 'Alibaba Wan 3.0 Prime (rapide 1080p)'],
                            ['x-ai/grok-imagine-video-1.5', 'Grok Imagine Video 1.5 (1080p)'],
                            ['google/gemini-omni-1.2-flash', 'Google Gemini Omni 1.2 Flash (1080p)'],
                        ]),
                        hint: __('Used when the agent embeds AI-generated video clips inside animated lessons.'),
                    },
                    {
                        key: 'openrouter.music_model',
                        type: 'select',
                        label: __('Music model (Lyria 3)'),
                        default: 'google/lyria-3-clip-preview',
                        wide: true,
                        options: opts([
                            ['google/lyria-3-clip-preview', 'Google Lyria 3 Clip (~30 s, recommandé)'],
                            ['google/lyria-3-pro-preview', 'Google Lyria 3 Pro (piste complète)'],
                        ]),
                        hint: __('Used by the Studio Cinema music engine to compose synchronized soundtracks.'),
                    },
                ],
            },
            {
                title: __('Video reading'),
                fields: [
                    {
                        key: 'openrouter.video_reading_model',
                        type: 'select',
                        label: __('Video reading model'),
                        default: 'none',
                        wide: true,
                        // Only the models of the catalog that watch a video: add one in AI models to see it here.
                        options: ({ catalog, options }) => [
                            { value: 'none', label: __('None: videos are only transcribed') },
                            ...withCurrent((catalog?.ai_video_readers || []).map((m) => [m.value, m.label]), read(options, 'openrouter.video_reading_model')),
                        ],
                        hint: __('Watches the videos joined in the chat, image and sound, and writes their reference sheet: shots, words, music, style. The chat model works from it.'),
                    },
                ],
            },
        ],
    },
    composio: {
        title: 'Composio (MCP)',
        note: __('Enables companies to connect external CRM, calendar, Slack and Notion accounts via Composio OAuth & Streamable HTTP MCP for webinar funnels and live AI presenters.'),
        sections: [
            {
                title: __('Platform API key'),
                fields: [
                    secret('composio.api_key', __('Composio API key'), {
                        wide: true,
                        hint: [
                            __('Stored encrypted on the server and never exposed to browsers or companies.'),
                            __('Leave empty to fall back to the COMPOSIO_API_KEY environment variable if set.'),
                        ],
                    }),
                ],
            },
            {
                title: __('Connection check'),
                fields: [],
                render: ({ catalog }) => <ComposioTest catalog={catalog} />,
            },
            {
                // The calls of the creators' chats to the connected apps (05/12): what they cost us, what they take from the plans.
                title: 'Coût des appels',
                fields: [
                    { key: 'composio.price_per_call_usd', type: 'number', min: 0, max: 1, step: 'any', default: '0.005', label: 'Prix d’un appel (US$)', hint: 'Ce que Composio nous facture par appel : 0,005 $ au-delà du quota de son plan Standard. Sert au coût affiché de chaque appel.' },
                ],
            },
            {
                title: 'Appels du mois',
                fields: [],
                render: () => <ComposioUsage />,
            },
        ],
    },
    'identity-providers/google': provider('google', 'Google', { urlLabel: __('Authorized redirect URI') }),
    'identity-providers/microsoft': {
        title: 'Microsoft Entra ID',
        sections: [{
            fields: [
                sw('microsoft.is_sso_enabled', 'Activer la connexion SSO Microsoft Entra ID'),
                txt('microsoft.tenant_id', 'Tenant ID (ou common / organizations)', { placeholder: 'common', show: (v) => v['microsoft.is_sso_enabled'] }),
                txt('microsoft.client_id', 'Application (client) ID', { required: true, show: (v) => v['microsoft.is_sso_enabled'] }),
                secret('microsoft.client_secret', 'Client secret', { show: (v) => v['microsoft.is_sso_enabled'] }),
                { key: 'microsoft.redirect', type: 'copy', label: 'URI de redirection OIDC à déclarer dans Entra ID :', value: () => `${window.location.origin}/auth/microsoft`, wide: true },
            ],
        }],
    },
    'identity-providers/github': provider('github', 'GitHub', { urlLabel: __('Authorization callback URL') }),
    'identity-providers/linkedin': provider('linkedin', 'LinkedIn', { urlLabel: __('Authorized redirect URL') }),
    'identity-providers/facebook': provider('facebook', 'Facebook', { id: 'app_id', idLabel: __('App ID'), secretKey: 'app_secret', urlLabel: __('Valid OAuth Redirect URI') }),
    'script-tags/google-analytics': tag('ga', 'Google Analytics', [txt('script_tags.ga.measurement_id', __('GA4 measurement ID'), { placeholder: 'G-XXXXXXXXXX', show: (v) => v['script_tags.ga.is_enabled'] })]),
    'script-tags/google-tag-manager': tag('gtm', 'Google Tag Manager', [txt('script_tags.gtm.container_id', __('GTM container ID'), { placeholder: 'GTM-XXXXXXXX', show: (v) => v['script_tags.gtm.is_enabled'] })]),
    'script-tags/intercom': tag('intercom', 'Intercom', [
        sw('script_tags.intercom.verification_is_enabled', __('Identity verification'), __('Needs the secret key.')),
        txt('script_tags.intercom.app_id', __('Workspace ID'), { required: true, show: (v) => v['script_tags.intercom.is_enabled'] }),
        secret('script_tags.intercom.secret_key', __('Secret key'), { show: (v) => v['script_tags.intercom.is_enabled'] }),
    ]),
    'script-tags/custom': {
        title: __('Custom tags'),
        group: 'script-tags',
        sections: [{
            fields: [
                { key: 'script_tags.custom.head', type: 'textarea', rows: 5, wide: true, label: __('In the head'), hint: __('Right after <head>.') },
                { key: 'script_tags.custom.body', type: 'textarea', rows: 5, wide: true, label: __('At the start of the body'), hint: __('Right after <body>.') },
                { key: 'script_tags.custom.end', type: 'textarea', rows: 5, wide: true, label: __('At the end of the body'), hint: __('Right before </body>.') },
            ],
        }],
    },
});

/* ------------------------------------------------------------- Screens */

const useSettings = () => useResource(() => adminApi('GET', '/settings'));

function Back({ to = '/admin/settings', label = __('Settings') }) {
    return (
        <Link to={to} className={cn(badgeLink, 'mb-2')}>
            <ArrowLeft className="size-4" aria-hidden />{label}
        </Link>
    );
}

function SettingsForm({ page, data, reload }) {
    const plans = usePlans()
        .filter((p) => ['monthly', 'yearly'].includes(p.billing_cycle))
        .map((p) => ({ value: p.id, label: `${p.title} · ${p.billing_cycle}` }));
    const fields = page.sections.flatMap((s) => s.fields);
    const [values, setValues] = useState(() => Object.fromEntries(fields.map((f) => [f.key, initial(f, data.options, data)])));
    const ctx = { values, options: data.options, catalog: data, plans };
    const visible = (f) => !f.show || f.show(values);

    const submission = useSubmit(async () => {
        await upload(`/admin/api${page.path || '/options'}`, formOf(fields.filter(visible), values));
        toast.success(__('Changes saved.'));
        await reload();
    });

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            {page.note && <Alert>{page.note}</Alert>}
            {page.sections.map((section, i) => (
                <Card key={section.title || i} className="p-5 sm:p-6">
                    {section.title && <h2 className="mb-4 font-semibold">{section.title}</h2>}
                    <div className="grid gap-4 sm:grid-cols-2">
                        {section.render && <div className="sm:col-span-2">{section.render({ values, catalog: data, set: (key, value) => setValues((now) => ({ ...now, [key]: value })) })}</div>}
                        {section.fields.filter(visible).map((field) => (
                            <div key={field.key} className={cn((field.type === 'switch' || field.wide) && 'sm:col-span-2')}>
                                <FieldInput field={field} value={values[field.key]} ctx={ctx} onChange={(value) => setValues((now) => ({ ...now, [field.key]: value }))} />
                            </div>
                        ))}
                    </div>
                </Card>
            ))}
            <FormError submission={submission} />
            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <Button asChild variant="outline"><Link to="/admin/settings">{__('Cancel')}</Link></Button>
                <Button type="submit" busy={submission.busy}>{__('Save changes')}</Button>
            </div>
        </form>
    );
}

const GROUPS = () => [
    {
        title: __('Platform'),
        items: [
            ['general', Settings, __('General'), __('Name, domain and SEO')],
            ['languages', Languages, __('Languages'), __('The languages people can choose')],
            ['public-details', Building2, __('Public details'), __('Legal name and contact details')],
            ['policies', FileText, __('Policies'), __('Terms, privacy, refunds, legal notice and DPA')],
            ['logo', Image, __('Logo'), __('Logo and favicon')],
            ['appearance', Palette, __('Appearance'), __('Modes and colours')],
            ['pwa', Smartphone, 'PWA', __('Installable application')],
        ],
    },
    {
        title: __('Learning'),
        items: [
            ['templates', Award, __('Default templates'), __('Certificate and reminders of the companies')],
        ],
    },
    {
        title: __('Billing'),
        items: [
            ['billing', Receipt, __('Billing'), __('Currency, tax, trial, automatic plans')],
            ['payments/paystack', CreditCard, 'Paystack', __('Payment gateway')],
            ['rate-providers/currencyapi', RefreshCw, 'CurrencyAPI', __('Exchange rates')],
        ],
    },
    {
        title: __('Accounts'),
        items: [
            ['accounts', Users, __('Accounts'), __('Sign-up and sign-in rules')],
            ['identity-providers/google', Fingerprint, 'Google', __('Sign in with Google')],
            ['identity-providers/microsoft', Fingerprint, 'Microsoft Entra ID', 'Connexion SSO Microsoft Entra ID (OIDC)'],
            ['identity-providers/github', Fingerprint, 'GitHub', __('Sign in with GitHub')],
            ['identity-providers/linkedin', Fingerprint, 'LinkedIn', __('Sign in with LinkedIn')],
            ['identity-providers/facebook', Fingerprint, 'Facebook', __('Sign in with Facebook')],
            ['recaptcha', ShieldCheck, 'reCAPTCHA', __('Protection of the public forms')],
        ],
    },
    {
        title: __('Infrastructure'),
        items: [
            ['mail', Mail, __('E-mail'), __('Sender of the e-mails')],
            ['smtp', Server, 'SMTP', __('Mail server')],
            ['storage', Database, __('Storage'), __('Where the files are stored')],
            ['chats', Sparkles, 'Modèles de l’IA', 'Quel modèle travaille dans chaque module, et à quel niveau'],
            ['claude', Key, 'Claude', __('Key used by the desktop agents & assistant')],
            ['openrouter', Route, 'OpenRouter', __('Models catalog, images, videos & Lyria 3 music')],
            ['video-vision', Film, 'Analyse des vidéos', 'GPT-6.3 Astra (OpenAI), OpenRouter ou Claude — audio natif, zoom temporel et mode persistant'],
            ['voice', AudioLines, __('Voice, GPT-Live & AI Webinars'), __('OpenAI, GPT-Live, ElevenLabs or Piper')],
            ['composio', Plug, 'Composio (MCP)', __('External tools (CRM, calendar, Slack) for webinars & funnels')],
        ],
    },
    {
        title: __('Script tags'),
        items: [
            ['script-tags/google-analytics', Code, 'Google Analytics', __('Audience measurement')],
            ['script-tags/google-tag-manager', Code, 'Google Tag Manager', __('Tag container')],
            ['script-tags/intercom', Code, 'Intercom', __('Chat with the visitors')],
            ['script-tags/custom', Code, __('Custom tags'), __('Your own code in the pages')],
        ],
    },
];

/** Whether a page is switched on, for the badge of its card. */
function enabled(slug, options, data) {
    if (slug === 'composio') {
        return SENTINELS.includes(read(options, 'composio.api_key')) || Boolean(data?.composio_env_configured);
    }
    if (slug === 'video-vision') {
        return Boolean(data?.video_vision?.configured);
    }
    const on = {
        'identity-providers/google': 'google.is_sso_enabled',
        'identity-providers/microsoft': 'microsoft.is_sso_enabled',
        'identity-providers/github': 'github.is_sso_enabled',
        'identity-providers/linkedin': 'linkedin.is_sso_enabled',
        'identity-providers/facebook': 'facebook.is_sso_enabled',
        recaptcha: 'recaptcha.is_enabled',
        'script-tags/google-analytics': 'script_tags.ga.is_enabled',
        'script-tags/google-tag-manager': 'script_tags.gtm.is_enabled',
        'script-tags/intercom': 'script_tags.intercom.is_enabled',
        claude: 'anthropic.api_key',
        openrouter: 'openrouter.api_key',
        voice: 'voice.provider',
        'payments/paystack': 'paystack.secret_key',
    }[slug];
    return on ? truthy(read(options, on)) || SENTINELS.includes(read(options, on)) : null;
}

export function SettingsIndex() {
    const { data } = useSettings();
    return (
        <>
            <PageHeader title={__('Settings')} description={__('How the platform works, for every company.')} />
            <div className="grid min-w-0 gap-6">
                {GROUPS().map((group) => (
                    <section key={group.title} className="min-w-0">
                        <h2 className="mb-2 text-sm font-medium text-[var(--ds-text-secondary)]">{group.title}</h2>
                        <Card className="min-w-0 overflow-hidden">
                            <ul className="divide-y divide-[var(--ds-border)]">
                                {group.items.map(([slug, Icon, title, text]) => {
                                    const on = data ? enabled(slug, data.options, data) : null;
                                    return (
                                        <li key={slug} className="min-w-0">
                                            <Link to={`/admin/settings/${slug}`} className="flex min-w-0 items-center gap-3 px-4 py-3 hover:bg-[var(--ds-fill-ghost-hover)]">
                                                <span className="grid size-9 shrink-0 place-items-center rounded-md bg-[var(--ds-fill-nav-active)] [&_svg]:size-4"><Icon aria-hidden /></span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate text-sm font-medium">{title}</span>
                                                    <span className="block truncate text-sm text-[var(--ds-text-secondary)]">{text}</span>
                                                </span>
                                                {on !== null && <Badge variant={on ? 'success' : 'outline'} className="shrink-0">{on ? __('On') : __('Off')}</Badge>}
                                                <ChevronRight className="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        </Card>
                    </section>
                ))}
            </div>
        </>
    );
}

function LanguagesForm({ data, reload }) {
    const [enabledCodes, setEnabled] = useState(() => data.languages.filter((l) => l.enabled).map((l) => l.code));
    const [fallback, setFallback] = useState(data.language_default);
    const submission = useSubmit(async () => {
        await adminApi('POST', '/options/locale', { enabled: enabledCodes, default: fallback });
        toast.success(__('Changes saved.'));
        await reload();
    });
    const summary = (l) => (l.code === data.language_source
        ? __('Source language')
        : l.complete ? __('Fully translated') : l.progress === null ? __('Not measured yet') : __(':percent translated', { percent: `${l.progress} %` }));

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            <Card className="p-5 sm:p-6">
                <h2 className="mb-1 font-semibold">{__('Available languages')}</h2>
                <p className="mb-4 text-sm text-[var(--ds-text-secondary)]">{__('Enabled languages appear in the language switcher and can be chosen by your users.')}</p>
                <ul className="grid gap-2">
                    {data.languages.map((l) => (
                        <li key={l.code} className="flex items-center gap-3 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-3">
                            <div className="min-w-0 flex-1">
                                <p className="flex items-center gap-2 text-sm font-medium">{l.label} <span className="font-mono text-xs text-[var(--ds-text-muted)]">{l.code}</span>{l.code === fallback && <Badge variant="outline">{__('Default')}</Badge>}</p>
                                <p className="text-xs text-[var(--ds-text-secondary)]">{summary(l)}</p>
                            </div>
                            <Switch
                                checked={enabledCodes.includes(l.code)}
                                disabled={l.code === fallback}
                                aria-label={l.label}
                                onCheckedChange={(on) => setEnabled(on ? [...enabledCodes, l.code] : enabledCodes.filter((c) => c !== l.code))}
                            />
                        </li>
                    ))}
                </ul>
                <p className="mt-3 text-xs text-[var(--ds-text-secondary)]">{__('Percentages cover the app and admin interface. To fill in what is missing, run the locale translator from the command line.')}</p>
            </Card>
            <Card className="p-5 sm:p-6">
                <h2 className="mb-1 font-semibold">{__('Default language')}</h2>
                <p className="mb-4 text-sm text-[var(--ds-text-secondary)]">{__('What a visitor sees before they pick one themselves. Only enabled languages can be the default.')}</p>
                <Select
                    aria-label={__('Default language')}
                    value={fallback}
                    onValueChange={setFallback}
                    options={data.languages.filter((l) => enabledCodes.includes(l.code)).map((l) => ({ value: l.code, label: `${l.label} / ${l.code}` }))}
                />
            </Card>
            <FormError submission={submission} />
            <div className="flex justify-end"><Button type="submit" busy={submission.busy}>{__('Save changes')}</Button></div>
        </form>
    );
}

function Pwa({ data, reload }) {
    const [on, setOn] = useState(() => truthy(read(data.options, 'pwa.is_enabled')));
    const submission = useSubmit(async () => {
        const form = new FormData();
        form.append('pwa[is_enabled]', on ? '1' : '0');
        await upload('/admin/api/options/pwa', form);
        toast.success(__('Changes saved.'));
        await reload();
    });
    const m = data.pwa || {};
    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            <Card className="grid gap-4 p-5 sm:p-6">
                <div className="flex items-center justify-between gap-4 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-3">
                    <div>
                        <p className="text-sm font-medium">{__('Installable application')}</p>
                        <p className="text-xs text-[var(--ds-text-secondary)]">{__('People can add the application to their home screen.')}</p>
                    </div>
                    <Switch checked={on} onCheckedChange={setOn} aria-label={__('Installable application')} />
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">{__('DemoBox identity, manifest fields and PWA icons are managed by the release process.')}</p>
                <dl className="grid gap-4 sm:grid-cols-2">
                    {[[__('Name'), m.name], [__('Short name'), m.short_name], [__('Display'), m.display], [__('Theme colour'), m.theme_color], [__('Background colour'), m.background_color], [__('Description'), m.description]].map(([label, value]) => (
                        <div key={label}><dt className="text-sm text-[var(--ds-text-secondary)]">{label}</dt><dd className="text-sm font-medium">{value || '—'}</dd></div>
                    ))}
                </dl>
                {m.icons?.[0]?.src && <img src={m.icons[0].src} alt="" className="size-16 rounded-lg border border-[var(--ds-border)]" />}
            </Card>
            <FormError submission={submission} />
            <div className="flex justify-end"><Button type="submit" busy={submission.busy}>{__('Save changes')}</Button></div>
        </form>
    );
}

function VoiceSettingsForm({ data, reload }) {
    const liveProviderOpts = opts([
        ['openai', 'OpenAI (GPT-Live)'],
        ['google', 'Google (Gemini Live)'],
        ['elevenlabs', 'ElevenLabs (Conversational AI)'],
    ]);
    const routingFields = [
        {
            key: 'voice.provider',
            type: 'select',
            label: 'Fournisseur pour les voix off (capsules & formations)',
            default: 'openai',
            options: opts([['openai', 'OpenAI'], ['google', 'Google (Gemini)'], ['elevenlabs', 'ElevenLabs'], ['piper', __('Piper (local, on the platform)')]]),
            wide: true,
        },
        { key: 'live.chat', type: 'select', label: 'Chat créateur', default: 'openai', options: liveProviderOpts, hint: 'Appel vocal depuis le studio créateur.' },
        { key: 'live.assistant', type: 'select', label: 'Assistant des apprenants', default: 'openai', options: liveProviderOpts, hint: 'Questions orales sur les formations.' },
        { key: 'live.webinar', type: 'select', label: 'Agents Live & Webinaires', default: 'openai', options: liveProviderOpts, hint: 'Participants et répétition. La salle partagée reste sur OpenAI.' },
        { key: 'live.sop', type: 'select', label: 'Entretien de procédure', default: 'openai', options: liveProviderOpts, hint: 'Collecte orale de procédures métier.' },
        { key: 'live.roleplay', type: 'select', label: 'Mises en situation orales', default: 'openai', options: liveProviderOpts, hint: 'Jeux de rôle et entraînements commerciaux.' },
    ];

    const providerTabs = [
        {
            id: 'openai',
            label: 'OpenAI',
            isReady: (v) => Boolean(v['openai.api_key']?.configured || v['openai.api_key']?.text),
            groups: [
                {
                    fields: [
                        secret('openai.api_key', __('OpenAI API key'), { wide: true, hint: __('Powers OpenAI voice-overs, GPT-Live voice chat, AI live webinar presenters and Qdrant semantic embeddings.') }),
                    ],
                },
                {
                    title: 'Voix off (capsules & formations)',
                    fields: [
                        { key: 'openai.tts_model', type: 'select', label: 'Modèle voix off', default: 'gpt-realtime-2.1-mini', options: ({ options }) => withCurrent(OPENAI_TTS_MODELS, read(options, 'openai.tts_model')) },
                        { key: 'openai.voice', type: 'select', label: 'Voix off par défaut', default: 'coral', options: opts(OPENAI_VOICES.map((v) => [v, v.charAt(0).toUpperCase() + v.slice(1)])) },
                    ],
                },
                {
                    title: 'GPT-Live (chat vocal & webinaires en direct)',
                    fields: [
                        { key: 'openai.live_model', type: 'select', label: 'Modèle WebRTC GPT-Live', default: 'gpt-live-1.1', options: ({ options }) => withCurrent(OPENAI_LIVE_MODELS, read(options, 'openai.live_model')) },
                        {
                            key: 'openai.live_voice',
                            type: 'select',
                            label: 'Voix GPT-Live',
                            default: 'brise',
                            options: opts([['brise', __('Brise (French, feminine)')], ['sillage', __('Sillage (French, masculine)')], ['marin', 'Marin'], ['cedar', 'Cedar']]),
                            hint: __('Used in creator voice chat and as default voice for live AI webinars.'),
                        },
                        { key: 'openai.live_brain', type: 'select', label: 'Modèle de raisonnement GPT-Live', default: 'gpt-6-luna', options: ({ options }) => withCurrent(OPENAI_LIVE_BRAINS, read(options, 'openai.live_brain')), hint: 'Cerveau délégué pour les outils et actions du studio en direct.' },
                    ],
                },
                {
                    title: 'Génération d’images directe',
                    fields: [
                        { key: 'openai.image_model', type: 'select', label: 'Modèle d’image OpenAI', default: 'gpt-image-1', options: ({ options }) => withCurrent(OPENAI_IMAGE_MODELS, read(options, 'openai.image_model')), hint: 'Utilisé pour la génération d’images directe via OpenAI.' },
                    ],
                },
            ],
        },
        {
            id: 'google',
            label: 'Google (Gemini)',
            isReady: (v) => Boolean(v['google.api_key']?.configured || v['google.api_key']?.text),
            groups: [
                {
                    fields: [
                        secret('google.api_key', 'Clé API Google (AI Studio)', { wide: true, hint: 'Créée sur aistudio.google.com, offre payante : sur l’offre gratuite, Google se sert des données pour s’améliorer.' }),
                    ],
                },
                {
                    title: 'Voix off (Gemini TTS)',
                    fields: [
                        { key: 'google.tts_model', type: 'select', label: 'Modèle voix off', default: 'gemini-3.8-flash-tts', options: ({ options }) => withCurrent(GOOGLE_TTS_MODELS, read(options, 'google.tts_model')), hint: 'La version « lite » coûte un tiers de moins.' },
                        { key: 'google.voice', type: 'select', label: 'Voix off par défaut', default: 'Kore', options: ({ options }) => withCurrent(GOOGLE_VOICES.map((v) => [v, v]), read(options, 'google.voice')), hint: 'Choisie parmi les 30 voix Google (ou à l’écoute ci-dessous).' },
                    ],
                },
                {
                    title: 'Gemini Live (vocal en direct)',
                    fields: [
                        { key: 'google.live_model', type: 'select', label: 'Modèle vocal en direct', default: 'gemini-4-live', options: ({ options }) => withCurrent(GOOGLE_LIVE_MODELS, read(options, 'google.live_model')) },
                        { key: 'google.live_voice', type: 'select', label: 'Voix du vocal en direct', default: 'Kore', options: ({ options }) => withCurrent(GOOGLE_VOICES.map((v) => [v, v]), read(options, 'google.live_voice')) },
                    ],
                },
            ],
        },
        {
            id: 'elevenlabs',
            label: 'ElevenLabs',
            isReady: (v) => Boolean(v['elevenlabs.api_key']?.configured || v['elevenlabs.api_key']?.text),
            groups: [
                {
                    fields: [
                        secret('elevenlabs.api_key', __('ElevenLabs API key'), { wide: true, hint: 'Utilisée pour les voix off TTS et le vocal en direct ElevenLabs (Conversational AI).' }),
                    ],
                },
                {
                    title: 'Voix off (TTS)',
                    fields: [
                        { key: 'elevenlabs.tts_model', type: 'select', label: 'Modèle voix off', default: 'eleven_multilingual_v2', options: ({ options }) => withCurrent(ELEVENLABS_TTS_MODELS, read(options, 'elevenlabs.tts_model')) },
                        txt('elevenlabs.voice_id', 'Voix off (ID)', { hint: __('Its identifier, chosen below once the key is saved.') }),
                    ],
                },
                {
                    title: 'ElevenLabs Live (Conversational AI / Agents)',
                    fields: [
                        txt('elevenlabs.agent_id', 'Identifiant d’agent ElevenLabs (Agent ID)', { placeholder: 'agent_…', hint: 'Créez un agent sur elevenlabs.io/app/conversational-ai et activez les overrides (System prompt & Voice) dans ses réglages de sécurité.' }),
                        txt('elevenlabs.live_voice_id', 'Voix du vocal en direct (ID, optionnel)', { placeholder: 'Vide = voix off ci-dessus', hint: 'Laissez vide pour réutiliser la voix off ci-dessus ou celle définie dans votre agent.' }),
                    ],
                },
            ],
        },
        {
            id: 'piper',
            label: 'Piper (local)',
            isReady: (v) => Boolean(v['piper.url']?.trim()),
            groups: [
                {
                    fields: [
                        txt('piper.url', __('Address of the Piper server'), { wide: true, placeholder: 'http://piper:5000', hint: __('In the private network of the platform: nothing leaves it.') }),
                    ],
                },
            ],
        },
    ];

    const allFields = [...routingFields, ...providerTabs.flatMap((t) => t.groups.flatMap((g) => g.fields))];
    const [values, setValues] = useState(() => Object.fromEntries(allFields.map((f) => [f.key, initial(f, data.options, data)])));
    const [activeTab, setActiveTab] = useState(() => {
        const current = read(data.options, 'voice.provider');
        return providerTabs.some((t) => t.id === current) ? current : 'openai';
    });
    const set = (key, value) => setValues((now) => ({ ...now, [key]: value }));
    const ctx = { values, options: data.options, catalog: data, plans: [] };

    const submission = useSubmit(async () => {
        await upload('/admin/api/options', formOf(allFields, values));
        toast.success(__('Changes saved.'));
        await reload();
    });

    const currentTab = providerTabs.find((t) => t.id === activeTab) || providerTabs[0];

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            <Alert>{__('Configures tutorial voice-overs, GPT-Live studio voice chat, AI-hosted live webinar rooms and OpenAI semantic search embeddings. Keys stay on the server.')}</Alert>

            <Card className="grid gap-5 p-5 sm:p-6">
                <div>
                    <h2 className="font-semibold">Routage par usage</h2>
                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Choisissez quel fournisseur alimente chaque surface. Les clés et modèles détaillés se règlent par fournisseur juste en dessous.</p>
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="sm:col-span-2">
                        <FieldInput field={routingFields[0]} value={values['voice.provider']} ctx={ctx} onChange={(val) => set('voice.provider', val)} />
                    </div>
                </div>
                <div className="border-t border-[var(--ds-border)] pt-4">
                    <p className="mb-3 text-xs font-medium tracking-wide text-[var(--ds-text-secondary)] uppercase">Vocal en direct (WebRTC / Live)</p>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {routingFields.slice(1).map((field) => (
                            <FieldInput key={field.key} field={field} value={values[field.key]} ctx={ctx} onChange={(val) => set(field.key, val)} />
                        ))}
                    </div>
                </div>
            </Card>

            <Card className="grid gap-5 p-5 sm:p-6">
                <div>
                    <h2 className="font-semibold">Fournisseurs, clés & modèles</h2>
                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Sélectionnez un fournisseur pour configurer sa clé API, ses modèles et ses voix par défaut.</p>
                </div>
                <div className="flex flex-wrap gap-2 border-b border-[var(--ds-border)] pb-3" role="tablist" aria-label="Fournisseurs voix et vocal en direct">
                    {providerTabs.map((tab) => {
                        const ready = tab.isReady(values);
                        const selected = tab.id === currentTab.id;
                        return (
                            <button
                                key={tab.id}
                                type="button"
                                role="tab"
                                aria-selected={selected}
                                onClick={() => setActiveTab(tab.id)}
                                className={cn(
                                    'hit inline-flex items-center gap-2 rounded-lg border px-3.5 py-2 text-sm font-medium transition-colors',
                                    selected
                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-text-primary)]'
                                        : 'border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <span className={cn('size-2 rounded-full', ready ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-text-primary)]/26')} aria-hidden />
                                {tab.label}
                            </button>
                        );
                    })}
                </div>
                <div className="grid gap-5" role="tabpanel">
                    {currentTab.groups.map((group, idx) => (
                        <div key={group.title || idx} className={cn('grid gap-4 sm:grid-cols-2', idx > 0 && 'border-t border-[var(--ds-border)] pt-4')}>
                            {group.title && <p className="text-xs font-medium tracking-wide text-[var(--ds-text-secondary)] uppercase sm:col-span-2">{group.title}</p>}
                            {group.fields.map((field) => (
                                <div key={field.key} className={cn(field.wide && 'sm:col-span-2')}>
                                    <FieldInput field={field} value={values[field.key]} ctx={ctx} onChange={(val) => set(field.key, val)} />
                                </div>
                            ))}
                        </div>
                    ))}
                </div>
            </Card>

            <Card className="p-5 sm:p-6">
                <h2 className="mb-4 font-semibold">{__('Listen and choose')}</h2>
                <VoiceListen values={values} set={set} />
            </Card>

            <FormError submission={submission} />
            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <Button asChild variant="outline"><Link to="/admin/settings">{__('Cancel')}</Link></Button>
                <Button type="submit" busy={submission.busy}>{__('Save changes')}</Button>
            </div>
        </form>
    );
}

/** One settings page, from its address. */
const OPENAI_VIDEO_VISION_MODELS = [
    ['gpt-6.3-astra', 'gpt-6.3-astra (Recommandé)'],
];

function VideoVisionSettingsForm({ data, reload }) {
    const resolved = data?.video_vision || {};
    const storedProvider = read(data.options, 'video_vision.provider');
    const storedModel = read(data.options, 'video_vision.model');
    const storedExecution = read(data.options, 'video_vision.execution');
    const storedPersistentMode = read(data.options, 'video_vision.persistent_mode');
    const storedPersistentDeadline = read(data.options, 'video_vision.persistent_deadline');

    const [provider, setProvider] = useState(() => storedProvider || resolved.provider || 'openai');
    const [model, setModel] = useState(() => storedModel || resolved.model || 'gpt-6.3-astra');
    const [customModel, setCustomModel] = useState('');
    const [execution, setExecution] = useState(() => storedExecution || resolved.execution || 'server');
    const [persistentMode, setPersistentMode] = useState(() => storedPersistentMode || resolved.persistent_mode || 'auto');
    const [persistentDeadline, setPersistentDeadline] = useState(() => storedPersistentDeadline || resolved.persistent_deadline || '24h');

    const keysReady = {
        openai: SENTINELS.includes(read(data.options, 'openai.api_key')),
        openrouter: SENTINELS.includes(read(data.options, 'openrouter.api_key')),
        anthropic: SENTINELS.includes(read(data.options, 'anthropic.api_key')),
    };

    const presetsFor = (prov) => {
        if (prov === 'openai') return OPENAI_VIDEO_VISION_MODELS;
        if (prov === 'anthropic') return (data?.ai_models || []).filter((m) => m.provider === 'anthropic').map((m) => [m.value, m.label]);
        if (prov === 'openrouter') {
            return (data?.ai_video_readers || []).map((m) => [m.value, m.label]);
        }
        return [];
    };

    const handleProviderChange = (next) => {
        setProvider(next);
        setCustomModel('');
        const list = presetsFor(next);
        setModel((list.find(([value]) => value === 'claude-sonnet-5-5') || list[0])?.[0] || '');
    };

    const activeModel = (customModel.trim() || model || '').trim();
    const presets = presetsFor(provider);
    const modelOptions = withCurrent(presets, model);

    const submission = useSubmit(async () => {
        await adminApi('POST', '/options', {
            video_vision: {
                provider,
                model: provider === 'none' ? '' : activeModel,
                execution,
                persistent_mode: persistentMode,
                persistent_deadline: persistentDeadline,
            },
        });
        toast.success(__('Changes saved.'));
        await reload();
    });

    const keyLink = provider === 'openai'
        ? '/admin/settings/voice'
        : provider === 'openrouter'
            ? '/admin/settings/openrouter'
            : '/admin/settings/claude';

    return (
        <form className="grid gap-4" onSubmit={submission.submit} data-testid="video-vision-settings">
            <Card className="grid gap-5 p-5 sm:p-6">
                <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                        <h2 className="font-semibold">Moteur de visionnage vidéo</h2>
                        <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                            Regarde et écoute les vidéos déposées dans le chat créateur (gestes techniques fins, signaux sonores, erreurs, captures clés, script voix off et quiz). Aucun modèle n’est verrouillé : changez de fournisseur ou de modèle à tout moment.
                        </p>
                    </div>
                    <Badge variant={resolved.configured ? 'success' : 'warning'} className="shrink-0 whitespace-nowrap">
                        {resolved.configured ? 'Actif' : 'À configurer'}
                    </Badge>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-1.5 sm:col-span-2">
                        <Label htmlFor="vv_provider">Fournisseur</Label>
                        <Select
                            id="vv_provider"
                            value={provider}
                            onValueChange={handleProviderChange}
                            options={[
                                { value: 'openai', label: 'OpenAI direct — Recommandé (audio natif, zoom temporel, mode persistant)' },
                                { value: 'openrouter', label: 'OpenRouter — Modèles vidéo du catalogue (Gemini Neon, Qwen VL, etc.)' },
                                { value: 'anthropic', label: 'Anthropic (Claude) — Échantillonnage multi-images + zoom HD' },
                                { value: 'none', label: 'Désactivé (transcription audio uniquement)' },
                            ]}
                        />
                        {provider !== 'none' && !keysReady[provider] && (
                            <p className="text-xs text-[var(--ds-yellow)]">
                                La clé API {provider === 'openai' ? 'OpenAI' : provider === 'openrouter' ? 'OpenRouter' : 'Anthropic'} n’est pas encore renseignée.{' '}
                                <Link to={keyLink} className="underline">La configurer</Link>
                            </p>
                        )}
                    </div>

                    {provider !== 'none' && (
                        <>
                            <div className="grid gap-1.5">
                                <Label htmlFor="vv_model">Modèle proposé</Label>
                                <Select
                                    id="vv_model"
                                    value={model || NONE}
                                    onValueChange={(v) => setModel(v === NONE ? '' : v)}
                                    options={modelOptions.length > 0 ? modelOptions : [{ value: NONE, label: 'Aucun modèle vidéo dans le catalogue' }]}
                                />
                                <p className="text-xs text-[var(--ds-text-secondary)]">
                                    {provider === 'openrouter'
                                        ? 'Ajoutez un modèle vidéo dans Modèles IA pour le voir apparaître ici.'
                                        : 'Modèle utilisé par défaut pour le visionnage dans le chat créateur.'}
                                </p>
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="vv_custom_model">Ou identifiant de modèle libre (futurs modèles)</Label>
                                <Input
                                    id="vv_custom_model"
                                    value={customModel}
                                    onChange={(e) => setCustomModel(e.target.value)}
                                    placeholder={provider === 'openai' ? 'Ex. gpt-6.3-astra' : provider === 'openrouter' ? 'Ex. openai/gpt-6.3-astra' : 'Ex. claude-sonnet-5-5'}
                                />
                                <p className="text-xs text-[var(--ds-text-secondary)]">
                                    Laissez vide pour utiliser le modèle sélectionné à gauche. Permet de brancher un nouveau modèle sans mise à jour de code.
                                </p>
                            </div>
                        </>
                    )}
                </div>
            </Card>

            {provider === 'openai' && (
                <Card className="grid gap-5 p-5 sm:p-6">
                    <div>
                        <h2 className="font-semibold">Options avancées OpenAI (Responses API · video_read)</h2>
                        <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                            Contrôle la localisation du fichier vidéo et l’activation du mode persistant pour les vidéos longues (jusqu’à 24 h sans bridage).
                        </p>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-1.5 sm:col-span-2">
                            <Label htmlFor="vv_execution">Mode d’exécution vidéo (video_read)</Label>
                            <Select
                                id="vv_execution"
                                value={execution}
                                onValueChange={setExecution}
                                options={[
                                    { value: 'server', label: 'Serveur OpenAI (Files API + suppression immédiate après analyse — recommandé)' },
                                    { value: 'client', label: 'Client DemoBox (la vidéo reste 100 % sur notre stockage MinIO, envoi à la demande)' },
                                ]}
                            />
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                En mode Serveur, la vidéo est envoyée temporairement sur l’API Files puis supprimée automatiquement dès la fin du visionnage. En mode Client, la vidéo brute ne quitte jamais vos serveurs.
                            </p>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="vv_persistent_mode">Mode persistant (analyse longue autonome)</Label>
                            <Select
                                id="vv_persistent_mode"
                                value={persistentMode}
                                onValueChange={setPersistentMode}
                                options={[
                                    { value: 'auto', label: 'Automatique (activé dès 3 min de vidéo — recommandé)' },
                                    { value: 'always', label: 'Toujours actif' },
                                    { value: 'never', label: 'Désactivé (requêtes standard)' },
                                ]}
                            />
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                Permet au modèle de travailler en arrière-plan sans timeout sur des vidéos longues (30 min, 1 h ou plus).
                            </p>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="vv_persistent_deadline">Délai maximum du mode persistant (deadline)</Label>
                            <Select
                                id="vv_persistent_deadline"
                                value={persistentDeadline}
                                onValueChange={setPersistentDeadline}
                                options={[
                                    { value: '24h', label: '24 heures (capacité maximale — recommandé)' },
                                    { value: '12h', label: '12 heures' },
                                    { value: '6h', label: '6 heures' },
                                    { value: '1h', label: '1 heure' },
                                ]}
                            />
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                Laissé à 24 h par défaut pour ne brider aucune capacité d’analyse approfondie.
                            </p>
                        </div>
                    </div>
                </Card>
            )}

            <FormError submission={submission} />
            <div className="flex justify-end">
                <Button type="submit" busy={submission.busy}>{__('Save changes')}</Button>
            </div>
        </form>
    );
}

export function SettingsScreen() {
    const slug = useParams()['*'];
    const { data, error, loading, reload } = useSettings();
    const page = PAGES()[slug];
    const custom = { languages: __('Languages'), pwa: 'PWA', voice: __('Voice, GPT-Live & AI Webinars'), 'video-vision': 'Analyse des vidéos' }[slug];
    const title = page?.title || custom;

    if (!title) {
        return (
            <>
                <Back />
                <EmptyState title={__('This page does not exist.')} />
            </>
        );
    }
    return (
        <>
            <Back />
            <PageHeader title={title} />
            {loading && !data && <Loading />}
            {error && !data && <LoadError error={error} retry={reload} />}
            {data && slug === 'languages' && <LanguagesForm data={data} reload={reload} />}
            {data && slug === 'pwa' && <Pwa data={data} reload={reload} />}
            {data && slug === 'voice' && <VoiceSettingsForm data={data} reload={reload} />}
            {data && slug === 'video-vision' && <VideoVisionSettingsForm data={data} reload={reload} />}
            {data && page && <SettingsForm key={slug} page={page} data={data} reload={reload} />}
        </>
    );
}

/* -------------------------------------------------------------- Status */

function Check({ label, ok, text, hint }) {
    return (
        <li className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 text-sm sm:flex-nowrap">
            <span className={cn('size-2 shrink-0 rounded-full', ok === null ? 'bg-[var(--ds-text-primary)]/26' : ok ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-yellow)]')} aria-hidden />
            <span className="min-w-0 flex-1">
                <span className="block font-medium">{label}</span>
                {hint && <span className="block text-xs text-[var(--ds-text-secondary)] wrap-anywhere">{hint}</span>}
            </span>
            <span className="ml-5 break-all text-left text-[var(--ds-text-secondary)] tabular-nums sm:ml-0 sm:max-w-[50%] sm:text-right">{text}</span>
        </li>
    );
}

/** The film studio: whether it answers, whether it has a key to work with, and the films that wait for it. */
function FilmsCard({ films }) {
    const ready = films.studio === 'healthy' && films.key;
    return (
        <Card data-testid="films-status">
            <div className="flex items-center justify-between gap-2 px-4 pt-4 pb-1">
                <h2 className="font-semibold">{__('Film studio')}</h2>
                <Link to="/admin/settings/claude" className={badgeLink}>{__('Configure')}</Link>
            </div>
            <ul className="divide-y divide-[var(--ds-border)]">
                <Check
                    label={__('Studio of the films')}
                    ok={films.studio === 'healthy'}
                    text={films.seen_at ? dateTimeOf(Date.parse(films.seen_at) / 1000) : __('Never')}
                    hint={{
                        missing: __('No call since the start. Start it on the server: docker compose --profile films up -d film-studio.'),
                        stale: __('Silent for more than two minutes. See docker compose logs film-studio.'),
                    }[films.studio]}
                />
                <Check
                    label={__('Key of the studio')}
                    ok={films.key}
                    text={films.key ? __('Configured') : __('Missing')}
                    hint={films.key ? null : __('Configure in Settings → Claude.')}
                />
                <Check
                    label={__('Films waiting for the studio')}
                    ok={films.waiting === 0 || ready ? null : false}
                    text={String(films.waiting)}
                    hint={films.waiting > 0 && !ready ? __('Nothing is made until the studio answers and has its key.') : null}
                />
            </ul>
        </Card>
    );
}

/**
 * The storage of the videos, whether the player may read it from this domain (its CORS rule), and the media worker,
 * silent while it prepares a video (mise en service pilote, PR 2).
 */
function VideosCard({ videos }) {
    return (
        <Card data-testid="videos-status">
            <h2 className="px-4 pt-4 pb-1 font-semibold">{__('Videos')}</h2>
            <ul className="divide-y divide-[var(--ds-border)]">
                <Check
                    label={__('Video storage')}
                    ok={videos.storage}
                    text={videos.storage ? videos.bucket : __('Unreachable')}
                    hint={videos.storage ? videos.host : __('Check the address and the bucket in .env, and the key in .env.media.')}
                />
                <Check
                    label={__('Playback in the browser')}
                    ok={videos.browser}
                    text={videos.browser === null ? '—' : videos.browser ? __('Allowed') : __('Refused')}
                    hint={videos.browser === false ? __('Add the CORS rule of the server guide to the bucket.') : null}
                />
                <Check
                    label={__('Video preparer')}
                    ok={{ healthy: true, busy: null }[videos.worker] ?? false}
                    text={videos.worker_seen_at ? dateTimeOf(Date.parse(videos.worker_seen_at) / 1000) : __('Never')}
                    hint={{
                        missing: __('No call since the start. See docker compose logs media-worker.'),
                        busy: __('Silent: it is likely preparing a video.'),
                        stale: __('Silent for more than 30 minutes. See docker compose logs media-worker.'),
                    }[videos.worker]}
                />
            </ul>
        </Card>
    );
}

/**
 * The index of the assistant of the learners (lot 7, PR 1): reachable or not, the fragments waiting, the courses
 * read; rebuilt from the database without computing anything again.
 */
function KnowledgeCard() {
    const { data, error, reload } = useResource(() => adminApi('GET', '/knowledge'), 'knowledge-index');
    const k = data?.data;
    const n = (count, one, many) => (count === 1 ? one : many.replace(':n', count));
    return (
        <Card data-testid="knowledge-index">
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 pt-4 pb-1">
                <h2 className="font-semibold">{__('Index of the assistant')}</h2>
                {k && (
                    <ConfirmDialog
                        trigger={<Button size="sm" variant="outline"><RefreshCw />{__('Rebuild the index')}</Button>}
                        title={__('Rebuild the index?')}
                        description={__('The index is emptied, then filled again from the database within a few minutes, with the vectors already computed. The assistant answers less well meanwhile.')}
                        confirm={__('Rebuild')}
                        onConfirm={async () => {
                            await adminApi('POST', '/knowledge/rebuild');
                            toast.success(__('The index is being rebuilt.'));
                            await reload();
                        }}
                    />
                )}
            </div>
            {error && !k && <div className="p-4"><LoadError error={error} retry={reload} /></div>}
            {k && (
                <ul className="divide-y divide-[var(--ds-border)]">
                    <Check label={__('Search index')} ok={k.reachable} text={k.reachable ? n(k.points, __('1 point'), __(':n points')) : __('Unreachable')} />
                    <Check
                        label={__('Fragments')}
                        ok={k.waiting === 0}
                        text={n(k.chunks, __('1 fragment'), __(':n fragments'))}
                        hint={k.waiting > 0 ? n(k.waiting, __('1 waiting for the index'), __(':n waiting for the index')) : null}
                    />
                    <Check
                        label={__('Courses read')}
                        ok={k.courses_waiting === 0}
                        text={`${k.courses - k.courses_waiting} / ${k.courses}`}
                        hint={k.courses_waiting > 0 ? __('The others are read within a few minutes.') : null}
                    />
                    <Check
                        label={__('Search by meaning')}
                        ok={k.meaning}
                        text={k.meaning ? k.models.find((m) => m.value === k.model)?.label : __('Words only')}
                        hint={k.meaning ? (k.to_read > 0 ? `${k.to_read} passages encore à lire avec ce modèle` : null) : __('Enter the OpenAI key in Settings, Voice-over: the assistant then also finds by meaning.')}
                    />
                </ul>
            )}
        </Card>
    );
}

/** The emergency stop of the agents, for every company, and whether their workers keep up. */
function AgentsCard() {
    const { data, error, reload } = useResource(() => adminApi('GET', '/agents'), 'agents');
    const start = useSubmit(async () => {
        await adminApi('POST', '/agents/start');
        toast.success('Les agents peuvent de nouveau travailler.');
        await reload();
    });
    const a = data?.data;
    return (
        <Card data-testid="agents-status">
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 pt-4 pb-1">
                <h2 className="font-semibold">Agents</h2>
                {a && (a.stopped_at
                    ? <Button size="sm" busy={start.busy} onClick={() => start.submit()} data-testid="agents-start">Relancer les agents</Button>
                    : (
                        <ConfirmDialog
                            trigger={<Button size="sm" variant="outline" className="text-[var(--ds-danger)]" data-testid="agents-stop">Tout arrêter</Button>}
                            title="Arrêter les agents de toutes les entreprises ?"
                            description="Arrêt d’urgence : en quelques secondes, plus aucun agent ne travaille (discussions, tâches programmées, voix, agents sur les PC), jusqu’à ce que vous les relanciez. Les vidéos déjà en fabrication vont à leur fin, et l’assistant des apprenants continue de répondre."
                            confirm="Tout arrêter"
                            onConfirm={async () => {
                                await adminApi('POST', '/agents/stop');
                                toast.success('Les agents sont arrêtés.');
                                await reload();
                            }}
                        />
                    ))}
            </div>
            {(error || start.error) && <div className="p-4"><LoadError error={start.error || error} retry={reload} /></div>}
            {a && (
                <ul className="divide-y divide-[var(--ds-border)]">
                    <Check label="Agents de la plateforme" ok={!a.stopped_at} text={a.stopped_at ? 'Arrêtés' : 'En service'} hint={a.stopped_at ? `Depuis le ${dateTimeOf(Date.parse(a.stopped_at) / 1000)}. Les travaux arrêtés se reprennent un par un, avec « Reprendre ».` : null} />
                    <Check label="Entreprises qui ont arrêté le leur" ok={a.companies === 0 ? true : null} text={String(a.companies)} />
                    <Check label="Travaux en retard" ok={a.late === 0} text={String(a.late)} hint={a.late > 0 ? 'Ils attendent un agent depuis plus d’une minute. Voir le nombre d’agents (AGENT_WORKERS) et le journal du serveur.' : null} />
                </ul>
            )}
        </Card>
    );
}

export function StatusScreen() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/status'));
    const clear = useSubmit(async () => {
        await adminApi('DELETE', '/cache');
        toast.success(__('Cache cleared.'));
        await reload();
    });
    const yes = (on) => (on ? __('On') : __('Off'));

    return (
        <>
            <PageHeader title={__('Status')} description={__('The state of the server. The debug and cache switches are set in the configuration of the deployment.')}>
                <Button variant="outline" busy={clear.busy} onClick={() => clear.submit()}><RefreshCw />{__('Clear the cache')}</Button>
            </PageHeader>
            {loading && !data && <Loading />}
            {error && !data && <LoadError error={error} retry={reload} />}
            {data && (
                <div className="grid gap-4 lg:grid-cols-2">
                    <Card>
                        <h2 className="px-4 pt-4 pb-1 font-semibold">{__('Application')}</h2>
                        <ul className="divide-y divide-[var(--ds-border)]">
                            <Check label={__('Environment')} ok={data.environment === 'prod'} text={data.environment} />
                            <Check label={__('Debug mode')} ok={!data.debug} text={yes(data.debug)} hint={__('Off in production.')} />
                            <Check label={__('Cache')} ok={data.cache} text={yes(data.cache)} hint={__('On in production.')} />
                            <Check label={__('Database')} ok={data.database} text={data.database ? 'Connectée' : __('Unreachable')} />
                            <Check
                                label={__('Scheduled tasks')}
                                ok={data.cron.health === 'healthy'}
                                text={data.cron.last_run_at ? dateTimeOf(Date.parse(data.cron.last_run_at) / 1000) : __('Never')}
                                hint={{ missing: __('Never run. Ensure the cron job is set up.'), stale: __('Late. Ensure the cron job is set up.') }[data.cron.health]}
                            />
                            <Check
                                label={__('Backup of the night')}
                                ok={data.environment === 'prod' ? data.backup.fresh : null}
                                text={data.backup.at ? dateTimeOf(Date.parse(data.backup.at) / 1000) : __('Never')}
                                hint={data.environment === 'prod' && !data.backup.fresh ? __('None for more than a day. See /var/log/agent-formation-backup.log on the server.') : null}
                            />
                            <Check label={__('Version')} ok={null} text={data.version} />
                        </ul>
                    </Card>
                    <Card>
                        <h2 className="px-4 pt-4 pb-1 font-semibold">{__('Server')}</h2>
                        <ul className="divide-y divide-[var(--ds-border)]">
                            <Check label="OPcache" ok={data.opcache} text={yes(data.opcache)} />
                            <Check label={__('Route cache')} ok={data.route_cache} text={yes(data.route_cache)} />
                            <Check label={__('Subscriber cache')} ok={data.subscriber_cache} text={yes(data.subscriber_cache)} />
                            <Check label={__('Built assets')} ok={data.asset_manifest} text={data.asset_version || '—'} />
                            <Check label={__('File uploads')} ok={data.file_uploads} text={`${data.upload_max_filesize} · ${data.post_max_size}`} />
                            <Check label={__('Memory limit')} ok={null} text={data.memory_limit} />
                            <Check label={__('Free disk space')} ok={null} text={data.disk_free_space ? `${data.disk_free_space} / ${data.disk_total_space}` : '—'} />
                        </ul>
                    </Card>
                    <VideosCard videos={data.videos} />
                    {data.films && <FilmsCard films={data.films} />}
                    <AgentsCard />
                    <KnowledgeCard />
                    {data.integrations && (
                        <Card data-testid="integrations-status">
                            <div className="flex items-center justify-between gap-2 px-4 pt-4 pb-1">
                                <h2 className="font-semibold">{__('AI & external integrations')}</h2>
                                <Link to="/admin/settings" className={badgeLink}>{__('Configure')}</Link>
                            </div>
                            <ul className="divide-y divide-[var(--ds-border)]">
                                <Check label="Claude (Anthropic)" ok={data.integrations.claude} text={data.integrations.claude ? __('Configured') : __('Missing')} hint={data.integrations.claude ? null : __('Configure in Settings → Claude.')} />
                                <Check label={__('OpenAI (Voice, GPT-Live, Webinars & Qdrant)')} ok={data.integrations.openai} text={data.integrations.openai ? __('Configured') : __('Missing')} hint={data.integrations.openai ? null : __('Configure in Settings → Voice, GPT-Live & AI Webinars.')} />
                                <Check label="OpenRouter (Models, Video & Lyria 3)" ok={data.integrations.openrouter} text={data.integrations.openrouter ? __('Configured') : __('Missing')} hint={data.integrations.openrouter ? null : __('Configure in Settings → OpenRouter.')} />
                                <Check label="Composio (MCP)" ok={data.integrations.composio ? true : null} text={data.integrations.composio ? __('Configured') : __('Optional')} hint={data.integrations.composio ? null : __('Configure in Settings → Composio (MCP) to enable external CRM/calendar webinar tools.')} />
                                <Check label="Paystack" ok={data.integrations.paystack} text={data.integrations.paystack ? __('Configured') : __('Missing')} />
                                <Check label={__('E-mail transport')} ok={data.integrations.mail_transport !== 'null'} text={data.integrations.mail_transport || 'null'} />
                                {data.services && (
                                    <>
                                        <Check label="Service demo-browser (Capture Cloud / Mirror / PDF)" ok={data.services.demo_browser} text={data.services.demo_browser ? 'En ligne' : 'Indisponible'} />
                                        <Check label="Service webinar-relay (Salles Webinaires WS)" ok={data.services.webinar_relay} text={data.services.webinar_relay ? 'En ligne' : 'Indisponible'} />
                                    </>
                                )}
                            </ul>
                        </Card>
                    )}
                    {data.workstations && (
                        <Card data-testid="workstations-status">
                            <div className="flex items-center justify-between gap-2 px-4 pt-4 pb-1">
                                <h2 className="font-semibold">{__('Desktop workstations fleet')}</h2>
                                <Link to="/admin/workstations" className={badgeLink}>{__('Supervision')}</Link>
                            </div>
                            <ul className="divide-y divide-[var(--ds-border)]">
                                <Check label={__('Active workstations')} ok={data.workstations.active > 0 ? true : null} text={String(data.workstations.active ?? 0)} />
                                <Check label={__('Online / Working')} ok={(data.workstations.online ?? 0) + (data.workstations.busy ?? 0) > 0 ? true : null} text={`${data.workstations.online ?? 0} · ${data.workstations.busy ?? 0}`} />
                                <Check label={__('Outdated or in error')} ok={(data.workstations.outdated ?? 0) + (data.workstations.error ?? 0) === 0} text={String((data.workstations.outdated ?? 0) + (data.workstations.error ?? 0))} />
                                <Check label={__('7-day run success rate')} ok={data.workstations.success_rate_7d === null ? null : data.workstations.success_rate_7d >= 80} text={data.workstations.success_rate_7d === null ? '—' : `${data.workstations.success_rate_7d} %`} />
                            </ul>
                        </Card>
                    )}
                </div>
            )}
        </>
    );
}

