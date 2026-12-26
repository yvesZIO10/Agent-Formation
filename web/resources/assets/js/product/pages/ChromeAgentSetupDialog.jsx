import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconCheck as Check, IconCircleCheck as CheckCircle2, IconCopy as Copy, IconDownload as Download, IconExternalLink as ExternalLink, IconWorld as Globe, IconKey as KeyRound, IconStack2 as Layers, IconLoader2 as Loader2, IconMessage as MessageSquare, IconDeviceDesktop as Monitor, IconPlus as Plus, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, boot, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input } from '../ui/input';
import { Alert } from '../ui/misc';

const extensionUrl = boot.agent?.chrome_extension || '/downloads/demobox-chrome-extension.zip';
const isExternalStore = /^https?:\/\//i.test(extensionUrl);
const EXTENSION_LINK = { href: extensionUrl, ...(isExternalStore ? { target: '_blank', rel: 'noopener noreferrer' } : { download: 'demobox-chrome-extension.zip' }) };

/** The extension installed there only opens and reads pages: the server refuses it the rest (ChromeAgentBridge::GESTURES_SINCE). */
export function ChromeExtensionUpdate({ className }) {
    return (
        <Alert role="status" className={cn('grid gap-2', className)} data-testid="chrome-extension-update">
            <p className="font-medium">Une nouvelle version de l’extension est à installer</p>
            <p className="text-[var(--ds-text-secondary)]">
                Pour l’instant, l’agent peut ouvrir et lire des pages dans votre Chrome. Avec la nouvelle version, il peut aussi cliquer et écrire, et vous
                demande votre accord avant d’envoyer, de payer ou de supprimer.
                {!isExternalStore && ' Remplacez l’ancien dossier par le nouveau, cliquez sur la flèche « Actualiser » de l’extension dans chrome://extensions, puis réactivez l’agent dans son panneau.'}
            </p>
            <Button type="button" size="sm" variant="outline" className="w-fit" asChild>
                <a {...EXTENSION_LINK}>
                    <Download stroke={1.5} className="size-3.5" aria-hidden />
                    {isExternalStore ? 'Mettre à jour l’extension' : __('Download extension (.zip)')}
                </a>
            </Button>
        </Alert>
    );
}

/**
 * Claude-style zero-detour guided setup modal for "Agent dans votre Chrome".
 * Lets the creator generate & copy their connection key in 1 click right here,
 * auto-detects live Chrome connection via polling, and bridges directly into Creator Chat.
 */
export function ChromeAgentSetupDialog({
    open,
    onOpenChange,
    workspace,
    status,
    onRefresh,
    onSwitchToRecordTab,
    onTryInChat,
}) {
    const [creating, setCreating] = useState(false);
    const [secret, setSecret] = useState(null);
    const [planBlocked, setPlanBlocked] = useState(false);
    const [copiedField, setCopiedField] = useState(null);
    const [openUrl, setOpenUrl] = useState('');
    const [busyCmd, setBusyCmd] = useState(null);

    const connected = Boolean(status?.connected);
    const tabs = Array.isArray(status?.tabs) ? status.tabs : [];
    const serverOrigin = typeof window !== 'undefined' ? window.location.origin : '';

    useEffect(() => {
        if (!open) {
            setSecret(null);
            setPlanBlocked(false);
            setCopiedField(null);
            return undefined;
        }
        const timer = setInterval(() => onRefresh?.(), 2500);
        return () => clearInterval(timer);
    }, [open, onRefresh]);

    const copyText = async (field, value) => {
        try {
            await navigator.clipboard.writeText(value);
            setCopiedField(field);
            toast.success(__('Copied to clipboard.'));
            setTimeout(() => setCopiedField(null), 2000);
        } catch {
            toast.error(__('Unable to copy automatically.'));
        }
    };

    const generateKey = async () => {
        setCreating(true);
        setPlanBlocked(false);
        try {
            const res = await api('POST', '/api/copilot/tokens', {
                label: 'Chrome Agent',
            });
            const issued = res?.data?.secret || null;
            if (!issued) {
                throw new Error(__('Unable to generate an extension key.'));
            }
            setSecret(issued);
            toast.success(__('Connection key ready.'));
        } catch (err) {
            if (err?.status === 403 || err?.code === 'feature_not_included') {
                setPlanBlocked(true);
            } else {
                toast.error(humanError(err));
            }
        } finally {
            setCreating(false);
        }
    };

    const sendCommand = async (action, payload = {}, busyKey = action) => {
        setBusyCmd(busyKey);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/chrome-agent/commands`, {
                action,
                payload,
                wait: true,
            });
            if (res?.data && res.data.ok === false) {
                toast.error(res.data.error || __('Unable to run Chrome command.'));
            } else if (action === 'open_tab') {
                setOpenUrl('');
                toast.success(__('Tab opened in your DemoBox Chrome group.'));
            } else if (action === 'close_group') {
                toast.success(__('DemoBox tab group closed.'));
            }
            await onRefresh?.();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyCmd(null);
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
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="max-w-xl"
                title={__('Connect your Chrome browser')}
                description={__('DemoBox opens and pilots its own orange tab group in your Chrome, without ever touching your other tabs.')}
            >
                {connected ? (
                    <div className="grid gap-4" data-testid="chrome-setup-connected">
                        <div className="flex items-center justify-between gap-3 rounded-lg border border-[color-mix(in_srgb,var(--ds-green)_30%,transparent)] bg-[var(--ds-green-bg)] px-3.5 py-2.5">
                            <div className="flex items-center gap-2 text-sm font-medium text-[var(--ds-green)]">
                                <CheckCircle2 className="size-4 shrink-0" aria-hidden />
                                <span>
                                    {tabs.length > 0
                                        ? __('Your Chrome is connected · :count tab(s) in DemoBox group', { count: tabs.length })
                                        : __('Your Chrome is connected and ready')}
                                </span>
                            </div>
                            <span className="inline-flex items-center gap-1 rounded-md bg-[var(--ds-brand)]/12 px-2 py-0.5 text-[12px] font-semibold text-[var(--ds-brand)]">
                                <Layers className="size-3" aria-hidden />
                                DemoBox
                            </span>
                        </div>

                        {status?.outdated && <ChromeExtensionUpdate />}

                        <form className="flex flex-wrap items-center gap-2" onSubmit={handleOpenTab}>
                            <div className="relative min-w-[12rem] flex-1">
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
                                busy={busyCmd === 'open_tab'}
                                disabled={!openUrl.trim() || busyCmd !== null}
                                data-testid="chrome-agent-open-submit"
                            >
                                <Plus className="size-4" aria-hidden />
                                {__('Open in Chrome')}
                            </Button>
                        </form>

                        {tabs.length > 0 && (
                            <div className="grid gap-2">
                                <div className="flex items-center justify-between">
                                    <p className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Grouped tabs in your Chrome')}</p>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="ghost"
                                        busy={busyCmd === 'close_group'}
                                        disabled={busyCmd !== null}
                                        onClick={() => sendCommand('close_group', {}, 'close_group')}
                                        data-testid="chrome-agent-close-group"
                                    >
                                        <X className="size-3.5" aria-hidden />
                                        {__('Close group')}
                                    </Button>
                                </div>
                                <div className="flex flex-wrap gap-2" data-testid="chrome-agent-tabs">
                                    {tabs.map((tab) => (
                                        <button
                                            key={tab.tab_id}
                                            type="button"
                                            disabled={busyCmd !== null}
                                            onClick={() => sendCommand('switch_tab', { tab_id: tab.tab_id }, `tab-${tab.tab_id}`)}
                                            className={cn(
                                                'inline-flex max-w-full items-center gap-2 rounded-lg border px-2.5 py-1.5 text-left text-xs transition-colors',
                                                tab.active
                                                    ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/8 text-[var(--ds-text-primary)]'
                                                    : 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                            )}
                                        >
                                            <span
                                                className={cn('size-1.5 shrink-0 rounded-full', tab.active ? 'bg-[var(--ds-brand)]' : 'bg-[var(--ds-text-muted)]/50')}
                                                aria-hidden
                                            />
                                            <span className="max-w-[14rem] truncate font-medium">{tab.title || tab.host}</span>
                                            <ExternalLink className="size-3 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] pt-3">
                            <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)}>
                                {__('Close')}
                            </Button>
                            {onTryInChat && (
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() => {
                                        onOpenChange(false);
                                        onTryInChat(__('Open my web tool in Chrome and prepare a step-by-step tutorial'));
                                    }}
                                >
                                    <MessageSquare className="size-4" aria-hidden />
                                    {__('Try in chat')}
                                </Button>
                            )}
                        </div>
                    </div>
                ) : (
                    <div className="grid gap-4" data-testid="chrome-setup-wizard">
                        {planBlocked ? (
                            <div className="grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 p-4">
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                                    {__('Chrome live piloting requires the Pro or Enterprise plan')}
                                </p>
                                <p className="text-xs text-[var(--ds-text-secondary)]">
                                    {__('You can still record any already-signed-in Chrome tab right now with zero extension, or upgrade to let the agent pilot grouped tabs for you.')}
                                </p>
                                <div className="flex flex-wrap gap-2 pt-1">
                                    {onSwitchToRecordTab && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            onClick={() => {
                                                onOpenChange(false);
                                                onSwitchToRecordTab();
                                            }}
                                        >
                                            <Monitor className="size-4" aria-hidden />
                                            {__('Record a Chrome tab now')}
                                        </Button>
                                    )}
                                    <Button type="button" variant="outline" size="sm" asChild>
                                        <Link to="/app/billing/plans">{__('View plans')}</Link>
                                    </Button>
                                </div>
                            </div>
                        ) : (
                            <>
                                {/* Step 1: Step-0 download & install the Chrome extension */}
                                <div className="grid gap-2.5 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3.5">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex items-center gap-2">
                                            <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-[var(--ds-surface-1)] text-[12px] font-semibold text-[var(--ds-text-primary)] ring-1 ring-[var(--ds-border)]">
                                                1
                                            </span>
                                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                                                {__('Install the DemoBox Chrome extension')}
                                            </p>
                                        </div>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            asChild
                                            data-testid="chrome-setup-download-ext"
                                        >
                                            <a {...EXTENSION_LINK}>
                                                <Download className="size-3.5" aria-hidden />
                                                {isExternalStore ? __('Install from Chrome Web Store') : __('Download extension (.zip)')}
                                            </a>
                                        </Button>
                                    </div>
                                    {!isExternalStore ? (
                                        <ol className="grid list-decimal gap-1 pl-11 text-xs text-[var(--ds-text-secondary)]">
                                            <li>{__('Unzip the downloaded folder on your computer.')}</li>
                                            <li>
                                                <span className="inline-flex flex-wrap items-center gap-1.5">
                                                    <span>{__('Open chrome://extensions and turn on Developer mode (top right).')}</span>
                                                    <button
                                                        type="button"
                                                        onClick={() => copyText('ext-url', 'chrome://extensions')}
                                                        className="inline-flex items-center gap-1 rounded border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-1.5 py-0.5 font-mono text-[12px] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                                    >
                                                        {copiedField === 'ext-url' ? <Check className="size-3 text-[var(--ds-green)]" aria-hidden /> : <Copy className="size-3" aria-hidden />}
                                                        chrome://extensions
                                                    </button>
                                                </span>
                                            </li>
                                            <li>{__('Click "Load unpacked", select the unzipped folder, then open the DemoBox side panel.')}</li>
                                        </ol>
                                    ) : (
                                        <p className="pl-7 text-xs text-[var(--ds-text-secondary)]">
                                            {__('Install DemoBox Copilote from the Chrome Web Store, then click its icon in your toolbar.')}
                                        </p>
                                    )}
                                </div>

                                {/* Step 2: 1-click key generation right inside the modal */}
                                <div className="grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3.5">
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-2">
                                            <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-[var(--ds-surface-1)] text-[12px] font-semibold text-[var(--ds-text-primary)] ring-1 ring-[var(--ds-border)]">
                                                2
                                            </span>
                                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                                                {__('Link your workspace in 1 click')}
                                            </p>
                                        </div>
                                        {!secret && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                busy={creating}
                                                onClick={generateKey}
                                                data-testid="chrome-setup-generate-key"
                                            >
                                                <KeyRound className="size-3.5" aria-hidden />
                                                {__('Generate connection key')}
                                            </Button>
                                        )}
                                    </div>

                                    {secret ? (
                                        <div className="grid gap-2.5 pl-7">
                                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                                {__('Paste these two values into the extension, then click "Enable Chrome Agent". This key is shown only once.')}
                                                {' '}Chrome demande alors l’accès aux sites : acceptez-le, l’agent en a besoin pour lire les pages de son groupe d’onglets.
                                            </p>
                                            <div className="grid gap-2">
                                                <div className="flex items-center justify-between gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-2">
                                                    <div className="min-w-0">
                                                        <p className="text-[12px] text-[var(--ds-text-muted)]">{__('DemoBox address')}</p>
                                                        <p className="truncate font-mono text-xs text-[var(--ds-text-primary)]">{serverOrigin}</p>
                                                    </div>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="xs"
                                                        onClick={() => copyText('origin', serverOrigin)}
                                                    >
                                                        {copiedField === 'origin' ? <Check className="size-3.5 text-[var(--ds-green)]" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                                                        {copiedField === 'origin' ? __('Copied') : __('Copy')}
                                                    </Button>
                                                </div>
                                                <div className="flex items-center justify-between gap-2 rounded-lg border border-[var(--ds-brand)]/30 bg-[var(--ds-surface-1)] px-3 py-2">
                                                    <div className="min-w-0">
                                                        <p className="text-[12px] text-[var(--ds-text-muted)]">{__('Personal key')}</p>
                                                        <p className="truncate font-mono text-xs font-medium text-[var(--ds-text-primary)] select-all">{secret}</p>
                                                    </div>
                                                    <Button
                                                        type="button"
                                                        size="xs"
                                                        onClick={() => copyText('secret', secret)}
                                                    >
                                                        {copiedField === 'secret' ? <Check className="size-3.5" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                                                        {copiedField === 'secret' ? __('Copied') : __('Copy')}
                                                    </Button>
                                                </div>
                                            </div>
                                            <div className="flex items-center gap-2 pt-1 text-xs text-[var(--ds-text-secondary)]">
                                                <Loader2 className="size-3.5 animate-spin text-[var(--ds-brand)]" aria-hidden />
                                                <span>{__('Waiting for your Chrome extension to connect…')}</span>
                                            </div>
                                        </div>
                                    ) : (
                                        <p className="pl-7 text-xs text-[var(--ds-text-secondary)]">
                                            {__('Generate a personal key right here without leaving this page. You can revoke it anytime from My account.')}
                                        </p>
                                    )}
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] pt-3">
                                    {onSwitchToRecordTab ? (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => {
                                                onOpenChange(false);
                                                onSwitchToRecordTab();
                                            }}
                                        >
                                            <Monitor className="size-4" aria-hidden />
                                            {__('No extension? Record a tab directly')}
                                        </Button>
                                    ) : <span />}
                                    <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)}>
                                        {__('Close')}
                                    </Button>
                                </div>
                            </>
                        )}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
