import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconExternalLink as ExternalLink, IconWorld as Globe, IconKey as KeyRound, IconStack2 as Layers, IconDeviceDesktop as Monitor, IconPlus as Plus, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Badge, Card } from '../ui/misc';

/**
 * Claude-in-Chrome style grouped-tab pilotage card inside `/app/workstations`.
 * Lets creators monitor their live Chrome extension ("DemoBox" orange tab group),
 * open/focus/close grouped tabs in 1 click, or fall back to direct tab capture.
 */
export function ChromeAgentSection({ workspace, onOpenChromeCapture }) {
    const path = `/api/workspaces/${workspace.id}/chrome-agent`;
    const { data, reload } = useResource(() => api('GET', path), `chrome-agent-${workspace.id}`);
    const [openUrl, setOpenUrl] = useState('');
    const [busy, setBusy] = useState(null);

    const status = data?.data || null;
    const enabled = status?.enabled !== false;
    const connected = Boolean(status?.connected);
    const tabs = Array.isArray(status?.tabs) ? status.tabs : [];

    useEffect(() => {
        if (!enabled) return undefined;
        const timer = setInterval(() => reload(), 5000);
        return () => clearInterval(timer);
    }, [enabled, reload]);

    if (!enabled) {
        return null;
    }

    const sendCommand = async (action, payload = {}, busyKey = action) => {
        setBusy(busyKey);
        try {
            const res = await api('POST', `${path}/commands`, { action, payload, wait: true });
            const out = res?.data;
            if (out && out.ok === false) {
                toast.error(out.error || __('Unable to run Chrome command.'));
            } else if (action === 'open_tab') {
                setOpenUrl('');
                toast.success(__('Tab opened in your DemoBox Chrome group.'));
            } else if (action === 'close_group') {
                toast.success(__('DemoBox tab group closed.'));
            }
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(null);
        }
    };

    const handleOpenTab = async (event) => {
        event.preventDefault();
        const trimmed = openUrl.trim();
        if (!trimmed) return;
        const normalized = /^https?:\/\//i.test(trimmed) ? trimmed : `https://${trimmed}`;
        await sendCommand('open_tab', { url: normalized, active: true }, 'open_tab');
    };

    return (
        <section className="mb-8 grid min-w-0 gap-3" data-testid="chrome-agent-section">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <span className="inline-flex items-center gap-1 rounded-md bg-[var(--ds-brand)]/12 px-2 py-0.5 text-[12px] font-semibold text-[var(--ds-brand)]">
                            <Layers className="size-3" aria-hidden />
                            DemoBox
                        </span>
                        <h2 className="min-w-0 truncate text-lg font-semibold">{__('Agent in your Chrome')}</h2>
                        {connected ? (
                            <span
                                className="inline-flex items-center gap-1.5 rounded-full border border-[color-mix(in_srgb,var(--ds-green)_30%,transparent)] bg-[var(--ds-green-bg)] px-2.5 py-0.5 text-xs font-medium text-[var(--ds-green)]"
                                data-testid="chrome-agent-status-online"
                            >
                                <span className="size-1.5 rounded-full bg-[var(--ds-green)]" aria-hidden />
                                {tabs.length > 0
                                    ? __('Connected · :count tab(s)', { count: tabs.length })
                                    : __('Connected')}
                            </span>
                        ) : (
                            <Badge variant="outline" data-testid="chrome-agent-status-standby">
                                {__('Standby')}
                            </Badge>
                        )}
                    </div>
                    <p className="mt-0.5 text-sm text-[var(--ds-text-secondary)]">
                        {__('Zero Cloudflare or SSO blocks: the agent opens and pilots grouped orange tabs directly in your Chrome, without touching your other tabs.')}
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <Button type="button" variant="outline" size="sm" asChild>
                        <Link to="/app/account?tab=security">
                            <KeyRound className="size-3.5" aria-hidden />
                            {__('Extension key')}
                        </Link>
                    </Button>
                    {onOpenChromeCapture && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={onOpenChromeCapture}
                            data-testid="chrome-agent-record-tab"
                        >
                            <Monitor className="size-3.5" aria-hidden />
                            {__('Record a Chrome tab')}
                        </Button>
                    )}
                </div>
            </div>

            <Card className="min-w-0 p-4">
                {connected ? (
                    <div className="grid min-w-0 gap-4">
                        <form className="flex min-w-0 flex-wrap items-center gap-2" onSubmit={handleOpenTab}>
                            <div className="relative min-w-[14rem] flex-1">
                                <Globe className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-[var(--ds-text-muted)]" aria-hidden />
                                <Input
                                    type="text"
                                    value={openUrl}
                                    onChange={(e) => setOpenUrl(e.target.value)}
                                    placeholder={__('Open a URL in the orange DemoBox group (e.g. https://claude.ai)…')}
                                    className="pl-9"
                                    data-testid="chrome-agent-open-url"
                                />
                            </div>
                            <Button
                                type="submit"
                                size="sm"
                                busy={busy === 'open_tab'}
                                disabled={!openUrl.trim() || busy !== null}
                                data-testid="chrome-agent-open-submit"
                            >
                                <Plus className="size-4" aria-hidden />
                                {__('Open in Chrome')}
                            </Button>
                            {tabs.length > 0 && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    busy={busy === 'close_group'}
                                    disabled={busy !== null}
                                    onClick={() => sendCommand('close_group', {}, 'close_group')}
                                    data-testid="chrome-agent-close-group"
                                >
                                    <X className="size-4" aria-hidden />
                                    {__('Close group')}
                                </Button>
                            )}
                        </form>

                        {tabs.length > 0 ? (
                            <div className="grid gap-2">
                                <p className="text-xs font-medium text-[var(--ds-text-secondary)]">
                                    {__('Grouped tabs in your Chrome')}
                                </p>
                                <div className="flex flex-wrap gap-2" data-testid="chrome-agent-tabs">
                                    {tabs.map((tab) => (
                                        <button
                                            key={tab.tab_id}
                                            type="button"
                                            disabled={busy !== null}
                                            onClick={() => sendCommand('switch_tab', { tab_id: tab.tab_id }, `tab-${tab.tab_id}`)}
                                            className={cn(
                                                'inline-flex max-w-full items-center gap-2 rounded-lg border px-3 py-1.5 text-left text-xs transition-colors',
                                                tab.active
                                                    ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/8 text-[var(--ds-text-primary)]'
                                                    : 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                            )}
                                        >
                                            <span
                                                className={cn(
                                                    'size-1.5 shrink-0 rounded-full',
                                                    tab.active ? 'bg-[var(--ds-brand)]' : 'bg-[var(--ds-text-muted)]/50',
                                                )}
                                                aria-hidden
                                            />
                                            <span className="max-w-[16rem] truncate font-medium">{tab.title || tab.host}</span>
                                            {tab.host && (
                                                <span className="hidden truncate text-[var(--ds-text-muted)] sm:inline">{tab.host}</span>
                                            )}
                                            <ExternalLink className="size-3 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                        </button>
                                    ))}
                                </div>
                            </div>
                        ) : (
                            <p className="text-xs text-[var(--ds-text-muted)]">
                                {__('Ready. Ask the assistant in Creator Chat to open your tools in Chrome, or test an address above.')}
                            </p>
                        )}
                    </div>
                ) : (
                    <div className="grid gap-3 sm:grid-cols-3">
                        <div className="grid gap-1 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3">
                            <span className="text-[12px] font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">1</span>
                            <p className="text-xs font-medium text-[var(--ds-text-primary)]">{__('Open the DemoBox extension')}</p>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Pin DemoBox Copilote in Chrome and sign in with your personal extension key.')}
                            </p>
                        </div>
                        <div className="grid gap-1 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3">
                            <span className="text-[12px] font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">2</span>
                            <p className="text-xs font-medium text-[var(--ds-text-primary)]">{__('Enable Agent in Chrome')}</p>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Click "Enable Chrome Agent" in the side panel so the agent can create its orange DemoBox tab group.')}
                            </p>
                        </div>
                        <div className="grid gap-1 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3">
                            <span className="text-[12px] font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">3</span>
                            <p className="text-xs font-medium text-[var(--ds-text-primary)]">{__('Pilot from Creator Chat')}</p>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Ask the assistant to open 1, 2 or 4 grouped tabs directly in your signed-in Chrome.')}
                            </p>
                        </div>
                    </div>
                )}
            </Card>
        </section>
    );
}
