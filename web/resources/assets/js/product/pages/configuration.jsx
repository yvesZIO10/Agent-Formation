import { Outlet, useLocation, useNavigate } from 'react-router-dom';
import { __ } from '../../base/translate';
import { canFollow, canManage, canSeeTeams } from '../lib';
import { useSession, useView } from '../shell';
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
        canFollow(role, leads) && { key: '/app/tracking', label: __('Tracking & operations'), match: ['/app/tracking', '/app/assignments', '/app/questions', '/app/moderation', '/app/certificates/company'] },
        canSeeTeams(role) && { key: '/app/workstations', label: __('Workstations'), match: ['/app/workstations'] },
        canManage(role) && { key: '/app/company', label: __('Settings'), match: ['/app/company'] },
        canSeeTeams(role) && { key: '/app/integrations', label: 'Intégrations', match: ['/app/integrations'] },
        canManage(role) && { key: '/app/sales', label: __('Market sales'), match: ['/app/sales'] },
        role === 'owner' && { key: '/app/billing', label: __('Subscription'), match: ['/app/billing'] },
        { key: '/app/account', label: __('My account'), match: ['/app/account'] },
    ].filter(Boolean);
}

export function ConfigurationLayout() {
    const { user, role, leads } = useSession();
    const [view] = useView(user, role, leads);
    const { pathname } = useLocation();
    const navigate = useNavigate();
    const tabs = configurationTabs(role, leads);
    if (view !== 'company' || tabs.length < 2) {
        return <Outlet />;
    }
    const current = tabs.find((t) => t.match.some((m) => pathname === m || pathname.startsWith(`${m}/`)))?.key;
    return (
        <>
            <div className="mb-6 grid gap-3">
                <p className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-label-1" style={{ fontFamily: 'var(--font-editorial)' }}>Configuration</p>
                <ArtifactSubToolbar tabs={tabs.map((t) => ({ ...t, testId: `configuration-${t.key.split('/').pop()}` }))} value={current} onChange={navigate} ariaLabel="Configuration" />
            </div>
            <Outlet />
        </>
    );
}
