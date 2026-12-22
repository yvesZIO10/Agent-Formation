import { Outlet, useLocation, useNavigate } from 'react-router-dom';
import { IconLock as Lock } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { canFollow, canManage, canSeeTeams } from '../lib';
import { useSession } from '../shell';
import { ArtifactSubToolbar } from '../ui/artifact-card';

/**
 * What runs the company, in one page (the founder, 03/12): the people, the follow-up, the workstations, the
 * settings, the sales, the subscription and one's account, each a tab of « Configuration ». Each tab is still its
 * own address, so every link to it keeps working. In the learner's view, My account stands alone.
 */
export function configurationTabs(role, leads) {
    return [
        canManage(role) && { key: '/app/members', label: __('Members & teams'), match: ['/app/members', '/app/invitations', '/app/teams', '/app/roles'] },
        !canManage(role) && canSeeTeams(role) && { key: '/app/teams', label: __('Teams'), match: ['/app/teams'] },
        canFollow(role, leads) && { key: '/app/tracking', label: __('Tracking & operations'), match: ['/app/tracking', '/app/assignments', '/app/questions', '/app/moderation', '/app/certificates/company', '/app/value', '/app/copilot', '/app/roleplay-reviews'] },
        canSeeTeams(role) && { key: '/app/workstations', label: __('Workstations'), match: ['/app/workstations'], anyOf: ['workstations', 'cloud_capture'] },
        canManage(role) && { key: '/app/company', label: __('Settings'), match: ['/app/company'] },
        canSeeTeams(role) && { key: '/app/integrations', label: 'Intégrations', match: ['/app/integrations'], feature: 'composio_integrations' },
        canManage(role) && { key: '/app/sales', label: __('Market sales'), match: ['/app/sales'], feature: 'marketplace_sales' },
        role === 'owner' && { key: '/app/billing', label: __('Subscription'), match: ['/app/billing'] },
        { key: '/app/account', label: __('My account'), match: ['/app/account'] },
    ].filter(Boolean);
}

export function ConfigurationLayout() {
    const { role, leads, view, hasFeature, workspace } = useSession();
    const { pathname } = useLocation();
    const navigate = useNavigate();
    const tabs = configurationTabs(role, leads);
    if (view !== 'company' || tabs.length < 2) {
        return <Outlet />;
    }
    const current = tabs.find((t) => t.match.some((m) => pathname === m || pathname.startsWith(`${m}/`)))?.key;
    const isLocked = (t) => {
        if (!hasFeature || workspace?.is_personal) return false;
        if (Array.isArray(t.anyOf)) return !t.anyOf.some((k) => hasFeature(k));
        if (t.feature) return !hasFeature(t.feature);
        return false;
    };
    return (
        <>
            <div className="mb-6 grid min-w-0 grid-cols-1 gap-3">
                <p className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]" style={{ fontFamily: 'var(--font-editorial)' }}>Configuration</p>
                <ArtifactSubToolbar
                    tabs={tabs.map((t) => {
                        const locked = isLocked(t);
                        return {
                            ...t,
                            label: locked ? (
                                <span className="inline-flex items-center gap-1.5 text-[var(--ds-text-muted)]">
                                    {t.label}
                                    <Lock className="size-3 shrink-0" aria-label={__('Included in a higher plan')} />
                                </span>
                            ) : t.label,
                            testId: `configuration-${t.key.split('/').pop()}`,
                        };
                    })}
                    value={current}
                    onChange={navigate}
                    ariaLabel="Configuration"
                />
            </div>
            <Outlet />
        </>
    );
}
