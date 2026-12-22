import { Link } from 'react-router-dom';
import { IconLock as Lock, IconSparkles as Sparkles } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { useSession } from '../shell';
import { Button } from './button';
import { Badge, Card } from './misc';

/**
 * Option A B2B SaaS upgrade screen shown when a user clicks a locked module
 * that is not included in the workspace's active subscription plan.
 */
export function PlanUpgradeWall({ title, description, feature }) {
    const { realRole, workspace } = useSession();
    const isOwner = realRole === 'owner';
    const planTitle = workspace?.subscription?.plan?.title;

    return (
        <div className="mx-auto flex min-h-[55vh] max-w-xl items-center justify-center py-10" data-testid={`plan-upgrade-wall-${feature || 'module'}`}>
            <Card className="w-full p-7 sm:p-8">
                <div className="flex items-start gap-4">
                    <span className="grid size-11 shrink-0 place-items-center rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]">
                        <Lock className="size-5" aria-hidden />
                    </span>
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge variant="outline">{__('Not included in your plan')}</Badge>
                            {planTitle && <span className="text-xs text-[var(--ds-text-muted)]">{planTitle}</span>}
                        </div>
                        <h1 className="mt-2.5 text-xl font-semibold tracking-tight text-[var(--ds-text-primary)]">
                            {title || __('Upgrade your plan to unlock this module')}
                        </h1>
                        <p className="mt-2 text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                            {description || __('This module is not enabled on your company’s current subscription plan.')}
                        </p>
                        <div className="mt-5 flex flex-wrap items-center gap-2.5">
                            {isOwner ? (
                                <>
                                    <Button asChild>
                                        <Link to="/app/billing/plans">
                                            <Sparkles className="size-4" aria-hidden />
                                            {__('Upgrade plan')}
                                        </Link>
                                    </Button>
                                    <Button asChild variant="outline">
                                        <Link to="/app/billing">{__('Manage subscription')}</Link>
                                    </Button>
                                </>
                            ) : (
                                <p className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-3 py-2 text-xs text-[var(--ds-text-secondary)]">
                                    {__('Ask your company owner to enable this module by upgrading the subscription.')}
                                </p>
                            )}
                        </div>
                    </div>
                </div>
            </Card>
        </div>
    );
}

/**
 * Route/section gate backed by `useSession().hasFeature()`.
 * Keeps navigation items visible with a lock icon (Option A) and renders a clean upgrade prompt
 * without firing unauthorized API requests.
 */
export function PlanFeatureGate({ feature, anyOf, title, description, children }) {
    const { hasFeature, workspace } = useSession();

    if (!workspace || workspace.is_personal) {
        return children;
    }

    const allowed = Array.isArray(anyOf) && anyOf.length > 0
        ? anyOf.some((key) => hasFeature(key))
        : (feature ? hasFeature(feature) : true);

    if (!allowed) {
        return <PlanUpgradeWall feature={feature || anyOf?.[0]} title={title} description={description} />;
    }

    return children;
}
