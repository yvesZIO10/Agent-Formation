import { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconCalendarTime as CalendarClock, IconChartBar as ChartNoAxesColumn, IconCompass as Compass, IconDownload as Download, IconFlag as Flag, IconMessageQuestion as MessageCircleQuestion, IconMicrophone as Mic, IconShieldCheck as ShieldCheck, IconTrendingUp as TrendingUp } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { Forbidden, PageHeader, SideSubMenuLayout } from '../common';
import { api, canFollow, canManage, canSeeTeams, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Tooltip } from '../ui/tooltip';
import { AssignmentsPanel, CreateAssignment } from './assignments';
import { CompanyCertificatesPanel } from './certificates';
import { ModerationPanel } from './moderation';
import { QuestionsPanel } from './questions';
import { TrackingPanel } from './tracking';
import { ValueDashboardPanel } from './value-dashboard';
import { CopilotInsightsPanel } from './copilot-insights';
import { RoleplayReviewsPanel } from './roleplay-reviews';

/**
 * Unified learner-follow & operations hub combining Tracking, Assignments,
 * Questions, Moderation, and Company Certificates on one ergonomic tabbed
 * screen while preserving every direct URL and strict role permissions.
 */
export function FollowHub({ activeTab = 'tracking' }) {
    const { role, leads, workspace } = useSession();
    const navigate = useNavigate();

    const allowFollow = canFollow(role, leads);
    const allowStaff = canSeeTeams(role);
    const allowManage = canManage(role);
    const whole = allowStaff;
    const base = `/api/workspaces/${workspace.id}`;

    const allowedHere = activeTab === 'certificates'
        ? allowManage
        : activeTab === 'questions' || activeTab === 'moderation' || activeTab === 'value' || activeTab === 'copilot' || activeTab === 'roleplays'
            ? allowStaff
            : allowFollow;

    const trackingRes = useResource(
        () => (allowFollow ? api('GET', `${base}/tracking`) : null),
        `${workspace.id}:tracking:${allowFollow ? '1' : '0'}`,
    );
    const assignmentsRes = useResource(
        () => (allowFollow ? api('GET', `${base}/assignments`) : null),
        `${workspace.id}:assignments:${allowFollow ? '1' : '0'}`,
    );
    const questionsRes = useResource(
        () => (allowStaff ? api('GET', `${base}/questions`) : null),
        `${workspace.id}:questions:${allowStaff ? '1' : '0'}`,
    );
    const moderationRes = useResource(
        () => (allowStaff ? api('GET', `${base}/moderation`) : null),
        `${workspace.id}:moderation:${allowStaff ? '1' : '0'}`,
    );
    const certificatesRes = useResource(
        () => (allowManage ? api('GET', `${base}/certificates`) : null),
        `${workspace.id}:certificates:${allowManage ? '1' : '0'}`,
    );

    const [liveModeration, setLiveModeration] = useState(null);
    useEffect(() => {
        setLiveModeration(null);
    }, [workspace.id, moderationRes.data]);

    const reloadAssignmentsAndTracking = useCallback(() => {
        assignmentsRes.reload();
        trackingRes.reload();
    }, [assignmentsRes.reload, trackingRes.reload]);

    const trackingReport = trackingRes.data?.data ?? null;
    const trackingRows = trackingReport?.rows ?? [];
    const lateCount = useMemo(() => trackingRows.filter((r) => r.overdue).length, [trackingRows]);
    const followedCount = useMemo(() => new Set(trackingRows.map((r) => r.user)).size, [trackingRows]);
    const assignmentsCount = assignmentsRes.data?.data?.length ?? 0;
    const questionsCount = questionsRes.data?.data?.length ?? 0;
    const moderationQueue = liveModeration ?? moderationRes.data?.data ?? null;
    const reportedCount = moderationQueue?.reported?.length ?? 0;
    const certificatesCount = certificatesRes.data?.data?.certificates?.length ?? 0;

    const tabs = useMemo(() => [
        allowFollow && {
            key: 'tracking',
            to: '/app/tracking',
            icon: ChartNoAxesColumn,
            label: __('Tracking'),
            loaded: Boolean(trackingRes.data),
            count: lateCount > 0 ? lateCount : followedCount,
            tone: lateCount > 0 ? 'destructive' : 'neutral',
            badgeTooltip: lateCount > 0 ? __(':n late', { n: lateCount }) : null,
        },
        allowFollow && {
            key: 'assignments',
            to: '/app/assignments',
            icon: CalendarClock,
            label: __('Assignments'),
            loaded: Boolean(assignmentsRes.data),
            count: assignmentsCount,
            tone: 'neutral',
            badgeTooltip: null,
        },
        allowStaff && {
            key: 'questions',
            to: '/app/questions',
            icon: MessageCircleQuestion,
            label: __('Questions'),
            loaded: Boolean(questionsRes.data),
            count: questionsCount,
            tone: questionsCount > 0 ? 'accent' : 'neutral',
            badgeTooltip: questionsCount > 0 ? __('Questions to answer') : null,
        },
        allowStaff && {
            key: 'moderation',
            to: '/app/moderation',
            icon: Flag,
            label: __('To moderate'),
            loaded: Boolean(moderationQueue),
            count: reportedCount,
            tone: reportedCount > 0 ? 'destructive' : 'neutral',
            badgeTooltip: reportedCount > 0 ? __('Reported messages') : null,
        },
        allowManage && {
            key: 'certificates',
            to: '/app/certificates/company',
            icon: ShieldCheck,
            label: __('Certificates'),
            loaded: Boolean(certificatesRes.data),
            count: certificatesCount,
            tone: 'neutral',
            badgeTooltip: null,
        },
        allowStaff && {
            key: 'value',
            to: '/app/value',
            icon: TrendingUp,
            label: __('Value & Audit'),
            loaded: false,
            count: null,
            tone: 'neutral',
            badgeTooltip: null,
        },
        allowStaff && {
            key: 'copilot',
            to: '/app/copilot',
            icon: Compass,
            label: __('Copilot'),
            loaded: false,
            count: null,
            tone: 'neutral',
            badgeTooltip: null,
        },
        allowStaff && {
            key: 'roleplays',
            to: '/app/roleplay-reviews',
            icon: Mic,
            label: __('Oral roleplays'),
            loaded: false,
            count: null,
            tone: 'neutral',
            badgeTooltip: null,
        },
    ].filter(Boolean), [
        allowFollow, allowStaff, allowManage,
        trackingRes.data, lateCount, followedCount,
        assignmentsRes.data, assignmentsCount,
        questionsRes.data, questionsCount,
        moderationQueue, reportedCount,
        certificatesRes.data, certificatesCount,
    ]);

    if (!allowedHere) {
        const forbiddenTitle = activeTab === 'assignments'
            ? __('Assignments')
            : activeTab === 'questions'
                ? __('Questions')
                : activeTab === 'moderation'
                    ? __('To moderate')
                    : activeTab === 'certificates'
                        ? __('Certificates')
                        : activeTab === 'value'
                            ? __('Value & Audit')
                            : activeTab === 'copilot'
                                ? __('Copilot')
                                : activeTab === 'roleplays'
                                    ? __('Oral roleplays')
                                    : __('Tracking');
        return <><PageHeader title={forbiddenTitle} /><Forbidden /></>;
    }

    const description = activeTab === 'assignments'
        ? (whole
            ? __('Who follows what, and by when. A team’s assignment follows its members.')
            : __('What your teams follow, and by when. A team’s assignment follows its members.'))
        : activeTab === 'questions'
            ? __('The questions of the learners with no answer kept yet, the oldest first.')
            : activeTab === 'moderation'
                ? __('The reviews, questions and answers reported by the learners, and those hidden. Nothing is deleted: every gesture is kept.')
                : activeTab === 'certificates'
                    ? __('Delivered by themselves when a course or a path is finished. Your template, and every certificate delivered.')
                    : (trackingReport?.scope === 'teams'
                        ? __('Your teams: who has begun, who has finished, who is late, and how the quizzes went.')
                        : __('Who has begun, who has finished, who is late, and how the quizzes went.'));

    const goTab = (tabKey) => {
        const target = tabs.find((t) => t.key === tabKey);
        if (!target) {
            return;
        }
        if (activeTab !== tabKey) {
            navigate(target.to);
        }
    };

    return (
        <>
            <PageHeader title={__('Tracking & operations')}>
                {activeTab === 'tracking' && (
                    <>
                        <Tooltip label={__('Export as CSV')} side="bottom">
                            <Button variant="ghost" size="icon" asChild aria-label={__('Export as CSV')}>
                                <a href={`${base}/tracking/export`} download><Download /></a>
                            </Button>
                        </Tooltip>
                        <CreateAssignment base={base} whole={whole} reload={reloadAssignmentsAndTracking} />
                    </>
                )}
                {activeTab === 'assignments' && (
                    <CreateAssignment base={base} whole={whole} reload={reloadAssignmentsAndTracking} />
                )}
            </PageHeader>

            <SideSubMenuLayout
                value={activeTab}
                onChange={goTab}
                ariaLabel={__('Follow sections')}
                sections={[
                    {
                        label: __('Follow'),
                        items: tabs.map((item) => ({
                            key: item.key,
                            id: `follow-tab-${item.key}`,
                            controls: `follow-panel-${item.key}`,
                            icon: item.icon,
                            label: item.label,
                            count: item.loaded ? item.count : null,
                            tone: item.tone,
                            badgeTooltip: item.badgeTooltip,
                        })),
                    },
                ]}
            >
                <div role="tabpanel" id={`follow-panel-${activeTab}`} aria-labelledby={`follow-tab-${activeTab}`}>
                    {activeTab === 'tracking' && (
                        <TrackingPanel
                            data={trackingRes.data}
                            error={trackingRes.error}
                            loading={trackingRes.loading}
                            reload={trackingRes.reload}
                            base={base}
                        />
                    )}
                    {activeTab === 'assignments' && (
                        <AssignmentsPanel
                            data={assignmentsRes.data}
                            error={assignmentsRes.error}
                            loading={assignmentsRes.loading}
                            reload={reloadAssignmentsAndTracking}
                            base={base}
                            action={<CreateAssignment base={base} whole={whole} reload={reloadAssignmentsAndTracking} />}
                        />
                    )}
                    {activeTab === 'questions' && (
                        <QuestionsPanel
                            data={questionsRes.data}
                            error={questionsRes.error}
                            loading={questionsRes.loading}
                            reload={questionsRes.reload}
                            base={base}
                        />
                    )}
                    {activeTab === 'moderation' && (
                        <ModerationPanel
                            data={moderationRes.data}
                            error={moderationRes.error}
                            loading={moderationRes.loading}
                            reload={moderationRes.reload}
                            path={`${base}/moderation`}
                            onQueueChange={setLiveModeration}
                        />
                    )}
                    {activeTab === 'certificates' && (
                        <CompanyCertificatesPanel
                            data={certificatesRes.data}
                            error={certificatesRes.error}
                            loading={certificatesRes.loading}
                            reload={certificatesRes.reload}
                            base={base}
                        />
                    )}
                    {activeTab === 'value' && (
                        <ValueDashboardPanel base={base} />
                    )}
                    {activeTab === 'copilot' && (
                        <CopilotInsightsPanel base={base} />
                    )}
                    {activeTab === 'roleplays' && (
                        <RoleplayReviewsPanel base={base} />
                    )}
                </div>
            </SideSubMenuLayout>
        </>
    );
}
