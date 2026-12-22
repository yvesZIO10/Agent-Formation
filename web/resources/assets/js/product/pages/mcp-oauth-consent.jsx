import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { IconCircleCheck as CheckCircle2, IconLock as Lock, IconPlug as Plug, IconShieldCheck as ShieldCheck, IconCircleX as XCircle } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

/**
 * Lot 15, PR 15.2: Workspace-scoped OAuth 2.1 + PKCE consent screen (`/app/oauth/mcp/authorize`)
 * for external MCP assistants. Only workspace Admins/Owners on Pro/Enterprise plans can approve.
 */
export function McpOAuthConsent() {
    const [searchParams] = useSearchParams();
    const queryString = searchParams.toString();

    const consentRes = useResource(
        () => api('GET', `/api/oauth/mcp/consent${queryString ? `?${queryString}` : ''}`),
        `mcp-oauth-consent-${queryString}`,
    );

    const [workspaceId, setWorkspaceId] = useState('');
    const [submitting, setSubmitting] = useState(false);

    const data = consentRes.data?.data ?? null;
    const workspaces = Array.isArray(data?.workspaces) ? data.workspaces : [];

    useEffect(() => {
        if (!workspaceId && workspaces.length > 0) {
            const preferred = workspaces.find((w) => w.entitled) || workspaces[0];
            setWorkspaceId(preferred.id);
        }
    }, [workspaces, workspaceId]);

    if (consentRes.loading && !data) {
        return (
            <div className="mx-auto max-w-lg px-4 py-10">
                <Loading />
            </div>
        );
    }

    if (consentRes.error && !data) {
        return (
            <div className="mx-auto max-w-lg px-4 py-10">
                <LoadError error={consentRes.error} retry={consentRes.reload} />
            </div>
        );
    }

    const scopes = Array.isArray(data?.scopes) ? data.scopes : ['read'];
    const wantsDraft = scopes.includes('draft');
    const selectedWs = workspaces.find((w) => w.id === workspaceId) || null;
    const planBlocks = !selectedWs
        || !selectedWs.entitled
        || (wantsDraft && !selectedWs.can_draft);

    let redirectHost = data?.redirect_uri || '';
    try {
        redirectHost = new URL(data.redirect_uri).origin;
    } catch {
        // Keep raw string fallback
    }

    const submitDecision = async (decision) => {
        setSubmitting(true);
        try {
            const res = await api('POST', '/api/oauth/mcp/consent', {
                decision,
                workspace_id: workspaceId,
                client_id: searchParams.get('client_id') || data?.client_id || '',
                redirect_uri: searchParams.get('redirect_uri') || data?.redirect_uri || '',
                response_type: searchParams.get('response_type') || 'code',
                code_challenge: searchParams.get('code_challenge') || '',
                code_challenge_method: searchParams.get('code_challenge_method') || 'S256',
                scope: searchParams.get('scope') || scopes.join(' '),
                state: searchParams.get('state') || data?.state || '',
            });
            const target = res?.data?.redirect_to;
            if (target) {
                window.location.assign(target);
            }
        } catch (err) {
            toast.error(humanError(err));
            setSubmitting(false);
        }
    };

    return (
        <div className="mx-auto grid w-full max-w-xl min-w-0 gap-4 px-4 py-6 sm:py-10" data-testid="mcp-oauth-consent-page">
            <Card className="grid min-w-0 gap-5 p-5 sm:p-6">
                <div className="flex min-w-0 items-start gap-3">
                    <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                        <Plug className="size-5" aria-hidden />
                    </div>
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-lg font-semibold text-[var(--ds-text-primary)]">{__('Authorize MCP access')}</h1>
                            <Badge variant="outline">OAuth 2.1 + PKCE</Badge>
                        </div>
                        <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                            {__(':client wants to connect to your DemoBox workspace via MCP.', {
                                client: data?.client_name?.trim() || (document.documentElement.lang?.startsWith('en') ? 'An external assistant' : 'Un assistant externe'),
                            })}
                        </p>
                        {redirectHost && (
                            <p className="mt-1 truncate font-mono text-xs text-[var(--ds-text-muted)]" data-testid="mcp-oauth-redirect-origin">
                                {__('Redirect destination: :origin', { origin: redirectHost })}
                            </p>
                        )}
                    </div>
                </div>

                {/* Workspace selector */}
                <div className="grid min-w-0 gap-1.5">
                    <Label htmlFor="mcp-oauth-workspace">{__('Company workspace to connect')}</Label>
                    {workspaces.length === 0 ? (
                        <Alert variant="warning" className="min-w-0" data-testid="mcp-oauth-no-workspace">
                            <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                            <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                                {__('Only a company administrator or owner can authorize an external MCP assistant.')}
                            </p>
                        </Alert>
                    ) : (
                        <Select
                            id="mcp-oauth-workspace"
                            value={workspaceId}
                            onValueChange={setWorkspaceId}
                            options={workspaces.map((w) => ({
                                value: w.id,
                                label: w.entitled ? w.name : `${w.name} (${__('Upgrade required')})`,
                            }))}
                            data-testid="mcp-oauth-workspace-select"
                        />
                    )}
                </div>

                {selectedWs && !selectedWs.entitled && (
                    <Alert variant="warning" className="min-w-0" data-testid="mcp-oauth-plan-blocked">
                        <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                            {__('The DemoBox MCP Server is included in the Pro and Enterprise plans.')}
                        </p>
                    </Alert>
                )}

                {selectedWs && selectedWs.entitled && wantsDraft && !selectedWs.can_draft && (
                    <Alert variant="warning" className="min-w-0" data-testid="mcp-oauth-draft-blocked">
                        <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                            {__('This assistant requested draft permissions, which require the Enterprise plan.')}
                        </p>
                    </Alert>
                )}

                {/* Permissions requested */}
                <div className="grid min-w-0 gap-2 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 p-4" data-testid="mcp-oauth-permissions">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Requested permissions')}</span>
                        <Badge variant={wantsDraft ? 'warning' : 'default'}>
                            {wantsDraft ? __('Read & drafts') : __('Read-only')}
                        </Badge>
                    </div>
                    <ul className="grid gap-1.5 text-sm text-[var(--ds-text-secondary)]">
                        <li className="flex items-start gap-2">
                            <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                            <span>{__('Search verified company knowledge, SOPs, courses, tutorials and value reports.')}</span>
                        </li>
                        {wantsDraft && (
                            <li className="flex items-start gap-2">
                                <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                <span>{__('Submit draft tutorial requests awaiting human validation.')}</span>
                            </li>
                        )}
                    </ul>
                </div>

                {/* Criteria 14 guardrail */}
                <Alert variant="default" className="min-w-0 border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40" data-testid="mcp-oauth-guardrail">
                    <ShieldCheck className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                    <p className="min-w-0 flex-1 text-xs text-[var(--ds-text-secondary)]">
                        {__('DemoBox safety guarantee: external assistants can never launch recordings, modify published courses, or access other companies. You can revoke this access at any time from Security & access.')}
                    </p>
                </Alert>

                <div className="flex min-w-0 flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={submitting}
                        onClick={() => submitDecision('deny')}
                        className="w-full sm:w-auto"
                        data-testid="mcp-oauth-deny-btn"
                    >
                        <XCircle className="size-4" aria-hidden />
                        {__('Deny')}
                    </Button>
                    <Button
                        type="button"
                        busy={submitting}
                        disabled={planBlocks}
                        onClick={() => submitDecision('approve')}
                        className="w-full sm:w-auto"
                        data-testid="mcp-oauth-approve-btn"
                    >
                        <ShieldCheck className="size-4" aria-hidden />
                        {__('Allow access')}
                    </Button>
                </div>
            </Card>
        </div>
    );
}
