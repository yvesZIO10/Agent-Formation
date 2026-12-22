import { useState } from 'react';
import { IconCheck as Check, IconChevronDown as ChevronDown, IconChevronUp as ChevronUp, IconCopy as Copy, IconKey as KeyRound, IconLock as Lock, IconPlug as Plug, IconPlus as Plus, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Switch } from '../ui/switch';

/**
 * Lot 15, PR 15.1: DemoBox external MCP Server settings card (`/mcp` Streamable HTTP,
 * workspace-scoped SHA-256 hashed tokens with `read` / `draft` scopes).
 */
export function McpServerCard({ base }) {
    const mcpRes = useResource(
        () => api('GET', `${base}/mcp-tokens`),
        `ws-mcp-${base}`,
    );

    const [label, setLabel] = useState('');
    const [allowDraft, setAllowDraft] = useState(false);
    const [creating, setCreating] = useState(false);
    const [freshToken, setFreshToken] = useState(null);
    const [copiedEndpoint, setCopiedEndpoint] = useState(false);
    const [copiedSecret, setCopiedSecret] = useState(false);
    const [copiedConfig, setCopiedConfig] = useState(false);
    const [showConfigPreview, setShowConfigPreview] = useState(false);

    if (mcpRes.loading && !mcpRes.data) {
        return <Loading />;
    }
    if (mcpRes.error && !mcpRes.data) {
        return <LoadError error={mcpRes.error} retry={mcpRes.reload} />;
    }

    const data = mcpRes.data?.data ?? {};
    const endpointUrl = data.endpoint_url || `${window.location.origin}/mcp`;
    const tokens = Array.isArray(data.tokens) ? data.tokens : [];
    const oauthApps = tokens.filter((t) => t.grant_type === 'oauth');
    const manualTokens = tokens.filter((t) => t.grant_type !== 'oauth');
    const clientConfigJson = JSON.stringify({
        mcpServers: {
            demobox: {
                url: endpointUrl,
                headers: {
                    Authorization: `Bearer ${freshToken?.token || '<VOTRE_JETON_MCP>'}`,
                },
            },
        },
    }, null, 2);

    const exposedTools = [
        __('Knowledge base'),
        __('Courses'),
        __('Tutorials'),
        __('Value report'),
        ...(data.can_draft ? [__('Draft requests')] : []),
    ];

    const copyText = async (text, onDone) => {
        try {
            await navigator.clipboard.writeText(text);
            onDone(true);
            toast.success(__('Copied to clipboard.'));
            setTimeout(() => onDone(false), 1800);
        } catch {
            toast.error(__('Unable to copy automatically.'));
        }
    };

    const generateToken = async (e) => {
        e.preventDefault();
        const clean = label.trim();
        if (!clean) {
            toast.error(__('Enter a label for the MCP token.'));
            return;
        }
        setCreating(true);
        try {
            const scopes = allowDraft && data.can_draft ? ['read', 'draft'] : ['read'];
            const res = await api('POST', `${base}/mcp-tokens`, {
                label: clean,
                scopes,
            });
            setFreshToken(res?.data ? { id: res.data.id, token: res.data.token } : null);
            setLabel('');
            setAllowDraft(false);
            await mcpRes.reload();
            toast.success(__('MCP token created.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreating(false);
        }
    };

    const revokeToken = async (tid) => {
        try {
            await api('DELETE', `${base}/mcp-tokens/${tid}`);
            if (freshToken?.id === tid) {
                setFreshToken(null);
            }
            await mcpRes.reload();
            toast.success(__('MCP token revoked.'));
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    return (
        <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="mcp-server-card">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 items-center gap-2">
                    <Plug className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('DemoBox MCP Server')}</h2>
                </div>
                {data.entitled && (
                    <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                        <Badge variant="default" className="max-w-full truncate font-mono text-xs" data-testid="mcp-endpoint-url">
                            {endpointUrl}
                        </Badge>
                        <Button
                            type="button"
                            size="xs"
                            variant="outline"
                            onClick={() => copyText(endpointUrl, setCopiedEndpoint)}
                            data-testid="copy-mcp-endpoint-btn"
                        >
                            {copiedEndpoint ? <Check className="size-3.5" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                            {copiedEndpoint ? __('Copied') : __('Copy')}
                        </Button>
                        <Button
                            type="button"
                            size="xs"
                            variant="outline"
                            onClick={() => copyText(clientConfigJson, setCopiedConfig)}
                            data-testid="copy-mcp-config-btn"
                        >
                            {copiedConfig ? <Check className="size-3.5" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                            {copiedConfig ? __('Config copied') : __('Copy config')}
                        </Button>
                    </div>
                )}
            </div>

            <p className="text-sm text-[var(--ds-text-secondary)]">
                {__('Connect external AI assistants via Streamable HTTP MCP to search verified company knowledge, courses and tutorials. External clients can never start recordings or publish courses without human approval.')}
            </p>

            {!data.entitled ? (
                <Alert variant="warning" className="min-w-0" data-testid="mcp-upgrade-notice">
                    <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                    <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                        {__('The DemoBox MCP Server is included in the Pro and Enterprise plans.')}
                    </p>
                </Alert>
            ) : (
                <>
                    <div className="flex min-w-0 flex-wrap items-center gap-1.5 text-xs text-[var(--ds-text-muted)]" data-testid="mcp-exposed-tools">
                        <span className="font-medium text-[var(--ds-text-secondary)]">{__('Exposed tools:')}</span>
                        {exposedTools.map((toolLabel) => (
                            <Badge key={toolLabel} variant="outline">{toolLabel}</Badge>
                        ))}
                    </div>

                    <div className="grid min-w-0 gap-2">
                        <div>
                            <Button
                                type="button"
                                size="xs"
                                variant="ghost"
                                onClick={() => setShowConfigPreview((prev) => !prev)}
                                data-testid="toggle-mcp-config-preview-btn"
                            >
                                {showConfigPreview
                                    ? <ChevronUp className="size-3.5" aria-hidden />
                                    : <ChevronDown className="size-3.5" aria-hidden />}
                                {showConfigPreview ? __('Hide JSON configuration') : __('View JSON configuration')}
                            </Button>
                        </div>
                        {showConfigPreview && (
                            <pre
                                className="max-w-full overflow-x-auto rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)] p-3 font-mono text-xs text-[var(--ds-text-primary)]"
                                data-testid="mcp-config-preview"
                            >
                                {clientConfigJson}
                            </pre>
                        )}
                    </div>

                    {freshToken?.token && (
                        <Alert variant="warning" className="min-w-0" data-testid="mcp-fresh-token">
                            <KeyRound className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                            <div className="grid min-w-0 flex-1 gap-2">
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                                    {__('Copy your MCP bearer token now — it will never be displayed again.')}
                                </p>
                                <div className="flex min-w-0 flex-wrap items-center gap-2">
                                    <code className="min-w-0 flex-1 break-all rounded bg-[var(--ds-fill-ghost-hover)] px-2.5 py-1.5 font-mono text-xs text-[var(--ds-text-primary)]">
                                        {freshToken.token}
                                    </code>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        onClick={() => copyText(freshToken.token, setCopiedSecret)}
                                        data-testid="copy-mcp-secret-btn"
                                    >
                                        {copiedSecret ? <Check className="size-3.5" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                                        {copiedSecret ? __('Copied') : __('Copy')}
                                    </Button>
                                </div>
                            </div>
                        </Alert>
                    )}

                    <form onSubmit={generateToken} className="grid min-w-0 gap-3">
                        <div className="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-end">
                            <div className="grid min-w-0 flex-1 gap-1.5">
                                <Label htmlFor="mcp-token-label">{__('New MCP token label')}</Label>
                                <Input
                                    id="mcp-token-label"
                                    value={label}
                                    onChange={(e) => setLabel(e.target.value)}
                                    placeholder={__('e.g. Internal Assistant Read-Only')}
                                    maxLength={120}
                                    data-testid="mcp-token-label-input"
                                />
                            </div>
                            <Button
                                type="submit"
                                busy={creating}
                                className="w-full sm:w-auto"
                                data-testid="create-mcp-token-btn"
                            >
                                <Plus className="size-4" aria-hidden />
                                {__('Generate MCP token')}
                            </Button>
                        </div>

                        {data.can_draft && (
                            <label className="flex items-start gap-3 rounded-lg border border-[var(--ds-border)] p-3 text-sm">
                                <Switch
                                    checked={allowDraft}
                                    onCheckedChange={setAllowDraft}
                                    className="mt-0.5"
                                    data-testid="mcp-draft-scope-switch"
                                />
                                <span>
                                    <span className="font-medium text-[var(--ds-text-primary)]">{__('Allow tutorial request drafts')}</span>
                                    <span className="block text-xs text-[var(--ds-text-muted)]">
                                        {__('Lets this token submit draft tutorial requests awaiting human review (never records or publishes automatically).')}
                                    </span>
                                </span>
                            </label>
                        )}
                    </form>

                    {/* Connected OAuth 2.1 applications (Lot 15, PR 15.2) */}
                    <div className="grid min-w-0 gap-2 pt-1" data-testid="mcp-oauth-apps-section">
                        <div className="flex min-w-0 items-center justify-between gap-2">
                            <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Connected applications (OAuth 2.1)')}</h3>
                            <Badge variant="outline">{oauthApps.filter((a) => a.active).length}</Badge>
                        </div>
                        {oauthApps.length === 0 ? (
                            <div
                                className="rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3 text-sm text-[var(--ds-text-secondary)]"
                                data-testid="mcp-oauth-empty-state"
                            >
                                {__('No OAuth 2.1 applications connected yet. Compatible assistants automatically discover this server via OAuth 2.1 + PKCE.')}
                            </div>
                        ) : (
                            <ul className="grid min-w-0 gap-2" data-testid="mcp-oauth-apps-list">
                                {oauthApps.map((t) => {
                                    const hasDraft = Array.isArray(t.scopes) && t.scopes.includes('draft');
                                    return (
                                        <li
                                            key={t.id}
                                            className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--ds-border)] px-3.5 py-2.5 text-sm"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                                    <p className="truncate font-medium text-[var(--ds-text-primary)]">{t.client_name || t.label}</p>
                                                    <Badge variant="outline">OAuth 2.1</Badge>
                                                    <Badge variant={hasDraft ? 'warning' : 'default'}>
                                                        {hasDraft ? __('Read & drafts') : __('Read-only')}
                                                    </Badge>
                                                </div>
                                                <p className="font-mono text-xs text-[var(--ds-text-muted)]">
                                                    {__('Authorized :date', { date: dateTimeOf(t.created_at) })}
                                                    {t.last_used_at ? ` · ${__('Last used :date', { date: dateTimeOf(t.last_used_at) })}` : ''}
                                                </p>
                                            </div>
                                            {!t.active ? (
                                                !t.revoked_at ? (
                                                    <Badge variant="outline">{__('Expired')}</Badge>
                                                ) : (
                                                    <Badge variant="destructive">{__('Revoked')}</Badge>
                                                )
                                            ) : (
                                                <Button
                                                    type="button"
                                                    size="xs"
                                                    variant="outline"
                                                    onClick={() => revokeToken(t.id)}
                                                    data-testid={`revoke-mcp-oauth-${t.id}`}
                                                >
                                                    <Trash2 className="size-3.5" aria-hidden />
                                                    {__('Revoke')}
                                                </Button>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </div>

                    {/* Manual bearer tokens */}
                    <div className="grid min-w-0 gap-2 pt-1">
                        <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Manual MCP tokens')}</h3>
                        {manualTokens.length === 0 ? (
                            <div
                                className="rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3 text-sm text-[var(--ds-text-secondary)]"
                                data-testid="mcp-empty-state"
                            >
                                {__('No MCP tokens yet. Generate a read-only token above, then click Copy config to connect your external assistant safely.')}
                            </div>
                        ) : (
                            <ul className="grid min-w-0 gap-2" data-testid="mcp-token-list">
                                {manualTokens.map((t) => {
                                    const hasDraft = Array.isArray(t.scopes) && t.scopes.includes('draft');
                                    return (
                                        <li
                                            key={t.id}
                                            className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--ds-border)] px-3.5 py-2.5 text-sm"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                                    <p className="truncate font-medium text-[var(--ds-text-primary)]">{t.label}</p>
                                                    <Badge variant={hasDraft ? 'warning' : 'default'}>
                                                        {hasDraft ? __('Read & drafts') : __('Read-only')}
                                                    </Badge>
                                                </div>
                                                <p className="font-mono text-xs text-[var(--ds-text-muted)]">
                                                    {`${t.prefix} · ${__('Created :date', { date: dateTimeOf(t.created_at) })}`}
                                                    {t.last_used_at ? ` · ${__('Last used :date', { date: dateTimeOf(t.last_used_at) })}` : ''}
                                                </p>
                                            </div>
                                            {!t.active ? (
                                                !t.revoked_at ? (
                                                    <Badge variant="outline">{__('Expired')}</Badge>
                                                ) : (
                                                    <Badge variant="destructive">{__('Revoked')}</Badge>
                                                )
                                            ) : (
                                                <Button
                                                    type="button"
                                                    size="xs"
                                                    variant="outline"
                                                    onClick={() => revokeToken(t.id)}
                                                    data-testid={`revoke-mcp-${t.id}`}
                                                >
                                                    <Trash2 className="size-3.5" aria-hidden />
                                                    {__('Revoke')}
                                                </Button>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </div>
                </>
            )}
        </Card>
    );
}
