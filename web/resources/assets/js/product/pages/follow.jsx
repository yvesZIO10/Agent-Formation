import { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { CalendarClock, ChartNoAxesColumn, Download, Flag, MessageCircleQuestion, ShieldCheck } from 'lucide-react';
import { __ } from '../../base/translate';
import { Forbidden, PageHeader } from '../common';
import { api, canFollow, canManage, canSeeTeams, cn, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Tooltip } from '../ui/tooltip';
import { AssignmentsPanel, CreateAssignment } from './assignments';
import { CompanyCertificatesPanel } from './certificates';
import { ModerationPanel } from './moderation';
import { QuestionsPanel } from './questions';
import { TrackingPanel } from './tracking';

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
        : activeTab === 'questions' || activeTab === 'moderation'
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

    const goTab = (tabKey, focusButton = false) => {
        const target = tabs.find((t) => t.key === tabKey);
        if (!target) {
            return;
        }
        if (activeTab !== tabKey) {
            navigate(target.to);
        }
        if (focusButton) {
            requestAnimationFrame(() => document.getElementById(`follow-tab-${tabKey}`)?.focus());
        }
    };

    const onTabKeyDown = (e, idx) => {
        if (e.key === 'ArrowRight') {
            e.preventDefault();
            goTab(tabs[(idx + 1) % tabs.length].key, true);
        } else if (e.key === 'ArrowLeft') {
            e.preventDefault();
            goTab(tabs[(idx - 1 + tabs.length) % tabs.length].key, true);
        } else if (e.key === 'Home') {
            e.preventDefault();
            goTab(tabs[0].key, true);
        } else if (e.key === 'End') {
            e.preventDefault();
            goTab(tabs[tabs.length - 1].key, true);
        }
    };

    return (
        <>
            <PageHeader title={__('Tracking & operations')} description={description}>
                {activeTab === 'tracking' && (
                    <>
                        <Button variant="outline" asChild>
                            <a href={`${base}/tracking/export`} download><Download />{__('Export as CSV')}</a>
                        </Button>
                        <CreateAssignment base={base} whole={whole} reload={reloadAssignmentsAndTracking} />
                    </>
                )}
                {activeTab === 'assignments' && (
                    <CreateAssignment base={base} whole={whole} reload={reloadAssignmentsAndTracking} />
                )}
            </PageHeader>

            <div
                className="no-scrollbar mb-5 flex items-center gap-1.5 overflow-x-auto border-b border-hairline pb-3"
                role="tablist"
                aria-label={__('Follow sections')}
            >
                {tabs.map((item, idx) => {
                    const Icon = item.icon;
                    const active = activeTab === item.key;
                    const counter = item.loaded ? (
                        <span
                            className={cn(
                                'inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-[11px] font-semibold tabular-nums',
                                active
                                    ? 'bg-white/20 text-primary-foreground'
                                    : item.tone === 'destructive'
                                        ? 'bg-destructive/12 text-destructive'
                                        : item.tone === 'accent'
                                            ? 'bg-primary/12 text-primary'
                                            : 'bg-fill-2 text-label-2',
                            )}
                        >
                            {item.count}
                        </span>
                    ) : null;

                    return (
                        <button
                            key={item.key}
                            id={`follow-tab-${item.key}`}
                            type="button"
                            role="tab"
                            aria-selected={active}
                            aria-controls={`follow-panel-${item.key}`}
                            tabIndex={active ? 0 : -1}
                            onClick={(e) => {
                                goTab(item.key);
                                e.currentTarget.scrollIntoView({ inline: 'nearest', block: 'nearest' });
                            }}
                            onKeyDown={(e) => onTabKeyDown(e, idx)}
                            className={cn(
                                'inline-flex h-9 shrink-0 items-center gap-2 whitespace-nowrap rounded-full px-3.5 text-sm font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                active ? 'bg-primary text-primary-foreground' : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                            )}
                        >
                            <Icon className="size-4 shrink-0" aria-hidden />
                            <span>{item.label}</span>
                            {counter && (item.badgeTooltip
                                ? <Tooltip label={item.badgeTooltip} side="top">{counter}</Tooltip>
                                : counter)}
                        </button>
                    );
                })}
            </div>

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
            </div>
        </>
    );
}
