import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { Check, CircleX, LoaderCircle, Mail, Search, Shield, Trash2, User, UserPlus, Users, UsersRound } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Forbidden, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, canSeeTeams, cn, dateOf, humanError, roleLabels, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Label, Textarea } from '../ui/input';
import { Alert, Badge, Card, badgeLink } from '../ui/misc';
import { foldText, queryTokens, scoreMatch } from '../ui/search-helpers';
import { SearchWithSuggestions } from '../ui/search-input';
import { Select } from '../ui/select';
import { Tooltip } from '../ui/tooltip';
import { CreateTeam, TeamsPanel } from './teams';

/** Roles the actor can give: strictly below their own, as the server enforces. */
const assignable = (role) => (role === 'owner' ? ['admin', 'creator', 'learner'] : ['creator', 'learner'])
    .map((value) => ({ value, label: roleLabels()[value] }));

function Member({ member, memberTeams, company, me, role, reload, onOpenTeam }) {
    const owner = member.id === company.owner.id;
    const mine = member.id === me.id;
    const editable = !owner && !mine && (role === 'owner' || member.role !== 'admin');

    const change = async (next) => {
        try {
            await api('PATCH', `/api/workspaces/${company.id}/users/${member.id}`, { role: next });
            await reload();
            toast.success(__('Role changed.'));
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    return (
        <li className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
            <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{member.name}{mine && <span className="text-muted-foreground"> ({__('you')})</span>}</p>
                <p className="truncate text-sm text-muted-foreground">{member.email}</p>
                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                    {/* As Claude Team: the role says the seat it takes. */}
                    <span className="text-xs text-muted-foreground">{owner || member.role !== 'learner' ? __('Creator seat') : __('Learner seat')}</span>
                    {memberTeams.length > 0 && (
                        <>
                            <span className="text-xs text-label-4" aria-hidden>·</span>
                            {memberTeams.map((team) => (
                                <Tooltip key={team.id} label={__('Open team')} side="top">
                                    <button
                                        type="button"
                                        onClick={() => onOpenTeam(team.id)}
                                        className="inline-flex items-center gap-1 rounded-full border border-stroke bg-fill-1/60 px-2 py-0.5 text-[11px] font-medium text-label-2 transition-colors hover:border-primary/40 hover:bg-primary/10 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                    >
                                        <UsersRound className="size-3 shrink-0" aria-hidden />
                                        <span className="max-w-32 truncate">{team.name}</span>
                                    </button>
                                </Tooltip>
                            ))}
                        </>
                    )}
                </div>
            </div>
            <div className="flex items-center gap-2">
                {editable
                    ? (
                        <Select
                            aria-label={__('Role of :name', { name: member.name })}
                            className="h-9 sm:w-44"
                            value={member.role}
                            onValueChange={change}
                            options={assignable(role)}
                        />
                    )
                    : <Badge variant="outline">{roleLabels()[owner ? 'owner' : member.role]}</Badge>}
                {editable && (
                    <ConfirmDialog
                        trigger={<Button variant="ghost" size="icon" aria-label={__('Remove :name', { name: member.name })}><Trash2 /></Button>}
                        title={__('Remove :name?', { name: member.name })}
                        description={__('This person loses access to the company at once.')}
                        confirm={__('Remove')}
                        onConfirm={async () => {
                            await api('DELETE', `/api/workspaces/${company.id}/users/${member.id}`);
                            await reload();
                        }}
                    />
                )}
            </div>
        </li>
    );
}

const addressesIn = (text) => [...new Set(text.split(/[\s,;]+/).map((word) => word.trim().toLowerCase()).filter(Boolean))];

function Result({ line }) {
    return (
        <li className="flex items-start gap-2 px-3 py-2 text-sm">
            {line.state === 'pending' && <LoaderCircle className="mt-0.5 size-4 shrink-0 animate-spin text-muted-foreground" aria-hidden />}
            {line.state === 'sent' && <Check className="mt-0.5 size-4 shrink-0 text-success" aria-hidden />}
            {line.state === 'refused' && <CircleX className="mt-0.5 size-4 shrink-0 text-destructive" aria-hidden />}
            <div className="min-w-0">
                <p className="break-all font-medium">{line.email}</p>
                <p className={line.state === 'refused' ? 'text-destructive' : 'text-muted-foreground'}>
                    {line.state === 'pending' ? __('Sending…') : line.state === 'sent' ? __('Invitation sent') : line.reason}
                </p>
            </div>
        </li>
    );
}

function BatchInvite({ company, role, reload, focusTrigger }) {
    const [text, setText] = useState('');
    const [invitedAs, setInvitedAs] = useState('learner');
    const [lines, setLines] = useState([]);
    const [busy, setBusy] = useState(false);
    const areaRef = useRef(null);
    const addresses = addressesIn(text);

    useEffect(() => {
        if (focusTrigger > 0) {
            areaRef.current?.focus();
        }
    }, [focusTrigger]);

    const update = (index, change) => setLines((all) => all.map((line, i) => (i === index ? { ...line, ...change } : line)));

    const send = async (event) => {
        event.preventDefault();
        setBusy(true);
        setLines(addresses.map((email) => ({ email, state: 'pending' })));

        // One at a time: the plan's limit is checked against each answer.
        for (const [index, email] of addresses.entries()) {
            if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) {
                update(index, { state: 'refused', reason: __('This is not a valid e-mail address.') });
                continue;
            }
            try {
                await api('POST', `/api/workspaces/${company.id}/invitations`, { email, role: invitedAs });
                update(index, { state: 'sent' });
            } catch (error) {
                update(index, {
                    state: 'refused',
                    reason: error.param === 'email' && !error.code ? __('This is not a valid e-mail address.') : humanError(error),
                });
            }
        }

        setBusy(false);
        setText('');
        await reload();
    };

    const sent = lines.filter((line) => line.state === 'sent').length;
    const refused = lines.filter((line) => line.state === 'refused').length;

    return (
        <Card className="p-5 sm:p-6">
            <form className="grid gap-4" onSubmit={send}>
                <div className="grid gap-1.5">
                    <Label htmlFor="addresses">{__('E-mail addresses')}</Label>
                    <Textarea
                        ref={areaRef}
                        id="addresses"
                        value={text}
                        onChange={(event) => setText(event.target.value)}
                        placeholder={__('Paste one or more addresses, separated by a line break, a comma or a space.')}
                        disabled={busy}
                    />
                </div>
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div className="grid gap-1.5 sm:w-56">
                        <Label htmlFor="invite-role">{__('Role')}</Label>
                        <Select id="invite-role" value={invitedAs} onValueChange={setInvitedAs} disabled={busy} options={assignable(role)} />
                    </div>
                    <Button type="submit" busy={busy} disabled={addresses.length === 0}>
                        {addresses.length > 1 ? __('Send :count invitations', { count: addresses.length }) : __('Send the invitation')}
                    </Button>
                </div>
            </form>
            {lines.length > 0 && (
                <div className="mt-5" aria-live="polite">
                    <p className="mb-2 text-sm font-medium" data-testid="invite-summary">
                        {[
                            // In French, 0 and 1 take the singular.
                            sent <= 1 ? __(':n invitation sent', { n: sent }) : __(':n invitations sent', { n: sent }),
                            refused > 0 && (refused === 1 ? __('1 address refused') : __(':n addresses refused', { n: refused })),
                        ].filter(Boolean).join(' · ')}
                    </p>
                    <ul className="divide-y divide-border rounded-md border border-border">
                        {lines.map((line) => <Result key={line.email} line={line} />)}
                    </ul>
                </div>
            )}
        </Card>
    );
}

function buildMemberSuggestions(members, teams, teamsByMember, query) {
    const labels = roleLabels();
    const trimmed = query.trim();
    const suggestions = [];

    if (!trimmed) {
        members.slice(0, 5).forEach((m) => {
            suggestions.push({
                id: `member:${m.id}`,
                group: __('Members'),
                label: m.name,
                sublabel: m.email,
                badge: labels[m.role],
                badgeVariant: 'outline',
                icon: User,
                value: m.name,
                memberRole: m.role,
            });
        });

        teams.slice(0, 4).forEach((t) => {
            suggestions.push({
                id: `team:${t.id}`,
                group: __('Teams'),
                label: t.name,
                meta: t.members.length === 1 ? __('1 member') : __(':count members', { count: t.members.length }),
                icon: UsersRound,
                value: t.name,
            });
        });

        return suggestions;
    }

    members
        .map((m) => ({
            m,
            score: Math.max(
                scoreMatch(m.name, trimmed),
                scoreMatch(m.email || '', trimmed) - 5,
            ),
        }))
        .filter((x) => x.score > 0)
        .sort((a, b) => b.score - a.score || a.m.name.localeCompare(b.m.name))
        .slice(0, 5)
        .forEach(({ m }) => {
            suggestions.push({
                id: `member:${m.id}`,
                group: __('Members'),
                label: m.name,
                sublabel: m.email,
                badge: labels[m.role],
                badgeVariant: 'outline',
                icon: User,
                value: m.name,
                memberRole: m.role,
            });
        });

    teams
        .map((t) => ({ t, score: scoreMatch(t.name, trimmed) }))
        .filter((x) => x.score > 0)
        .sort((a, b) => b.score - a.score || a.t.name.localeCompare(b.t.name))
        .slice(0, 4)
        .forEach(({ t }) => {
            suggestions.push({
                id: `team:${t.id}`,
                group: __('Teams'),
                label: t.name,
                meta: t.members.length === 1 ? __('1 member') : __(':count members', { count: t.members.length }),
                icon: UsersRound,
                value: t.name,
            });
        });

    const roleCounts = new Map();
    for (const m of members) {
        roleCounts.set(m.role, (roleCounts.get(m.role) || 0) + 1);
    }
    Object.entries(labels)
        .filter(([key]) => roleCounts.has(key))
        .map(([key, label]) => ({ key, label, count: roleCounts.get(key), score: scoreMatch(label, trimmed) }))
        .filter((r) => r.score > 0)
        .sort((a, b) => b.score - a.score)
        .forEach((r) => {
            suggestions.push({
                id: `role:${r.key}`,
                group: __('Roles'),
                label: r.label,
                meta: r.count === 1 ? __('1 member') : __(':count members', { count: r.count }),
                icon: Shield,
                value: r.label,
                roleFilter: r.key,
            });
        });

    return suggestions;
}

function MembersPanel({ company, members, teams, user, role, reload, onGoInvite, onOpenTeam }) {
    const [query, setQuery] = useState('');
    const [roleFilter, setRoleFilter] = useState('all');

    const teamsByMember = useMemo(() => {
        const map = new Map();
        for (const team of teams) {
            for (const member of team.members) {
                const list = map.get(member.id) || [];
                list.push(team);
                map.set(member.id, list);
            }
        }
        return map;
    }, [teams]);

    const suggestions = useMemo(
        () => buildMemberSuggestions(members, teams, teamsByMember, query),
        [members, teams, teamsByMember, query],
    );

    const labels = roleLabels();
    const filtered = useMemo(() => {
        const tokens = queryTokens(query);
        return members.filter((m) => {
            if (roleFilter !== 'all' && m.role !== roleFilter) {
                return false;
            }
            if (tokens.length === 0) {
                return true;
            }
            const mTeams = (teamsByMember.get(m.id) || []).map((t) => t.name).join(' ');
            const haystack = foldText(`${m.name} ${m.email ?? ''} ${labels[m.role] ?? ''} ${mTeams}`);
            return tokens.every((t) => haystack.includes(t));
        });
    }, [members, query, roleFilter, teamsByMember, labels]);

    const isFiltered = query.trim() !== '' || roleFilter !== 'all';
    const reset = () => {
        setQuery('');
        setRoleFilter('all');
    };

    const handleSelectSuggestion = (item) => {
        if (item.roleFilter) {
            setRoleFilter(item.roleFilter);
            setQuery('');
            return;
        }
        setQuery(item.value ?? item.label);
        if (item.memberRole && roleFilter !== 'all' && roleFilter !== item.memberRole) {
            setRoleFilter('all');
        }
    };

    return (
        <div className="grid gap-4">
            {members.length === 1 && company.invitations.length === 0 && (
                <EmptyState icon={Users} title={__('You are alone for now')} action={<Button type="button" variant="outline" onClick={onGoInvite}>{__('Invite your colleagues')}</Button>}>
                    {__('Invite the people to train: each one gets a link by e-mail.')}
                </EmptyState>
            )}

            {members.length > 1 && (
                <div className="flex flex-wrap items-center gap-2">
                    <SearchWithSuggestions
                        className="min-w-60 flex-1"
                        value={query}
                        onChange={setQuery}
                        onSelect={handleSelectSuggestion}
                        suggestions={suggestions}
                        placeholder={__('Search by name, e-mail, role or team…')}
                        ariaLabel={__('Search members')}
                        emptyText={__('No suggestion matches your search.')}
                        testId="members-search"
                    />
                    <Select
                        className="w-full sm:w-44"
                        aria-label={__('Role')}
                        value={roleFilter}
                        onValueChange={setRoleFilter}
                        options={[
                            { value: 'all', label: __('All roles') },
                            ...Object.entries(labels).map(([value, label]) => ({ value, label })),
                        ]}
                    />
                    {isFiltered && (
                        <Button type="button" variant="ghost" size="sm" onClick={reset}>
                            {__('Reset filters')}
                        </Button>
                    )}
                </div>
            )}

            {filtered.length === 0 ? (
                <Card className="flex flex-col items-center gap-3 px-6 py-10 text-center">
                    <span className="grid size-10 place-items-center rounded-full bg-fill-1 text-label-3">
                        <Search className="size-4" aria-hidden />
                    </span>
                    <p className="text-sm text-label-2">{__('No member matches your search.')}</p>
                    <Button type="button" variant="outline" size="sm" onClick={reset}>
                        {__('Reset filters')}
                    </Button>
                </Card>
            ) : (
                <Card>
                    <ul className="divide-y divide-border" data-testid="members-list">
                        {filtered.map((member) => (
                            <Member
                                key={member.id}
                                member={member}
                                memberTeams={teamsByMember.get(member.id) || []}
                                company={company}
                                me={user}
                                role={role}
                                reload={reload}
                                onOpenTeam={onOpenTeam}
                            />
                        ))}
                    </ul>
                </Card>
            )}
        </div>
    );
}

function InvitationsPanel({ company, role, reload, focusTrigger }) {
    const entitled = company?.subscription?.is_entitled;

    return (
        <div className="grid gap-6">
            {!entitled && (
                <Alert variant="warning">
                    <Mail />
                    <span>
                        {__('Invitations open once the subscription is paid.')}{' '}
                        {role === 'owner' && <Link className={badgeLink} to="/app/billing/plans">{__('Choose a plan')}</Link>}
                    </span>
                </Alert>
            )}
            {entitled && <BatchInvite company={company} role={role} reload={reload} focusTrigger={focusTrigger} />}
            <section>
                <h2 className="mb-3 text-lg font-semibold">
                    {__('Pending')}
                    {company.invitations.length > 0 && (
                        <span className="ml-1.5 font-normal text-label-3">({company.invitations.length})</span>
                    )}
                </h2>
                {company.invitations.length === 0
                    ? <p className="text-sm text-muted-foreground">{__('No invitation is pending.')}</p>
                    : (
                        <Card>
                            <ul className="divide-y divide-border" data-testid="pending-invitations">
                                {company.invitations.map((invitation) => (
                                    <li key={invitation.id} className="flex items-center gap-3 p-4">
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">{invitation.email}</p>
                                            <p className="text-sm text-muted-foreground">
                                                {roleLabels()[invitation.role]} · {invitation.is_expired
                                                    ? __('expired')
                                                    : __('valid until :date', { date: dateOf(invitation.expires_at) })}
                                            </p>
                                        </div>
                                        {entitled && invitation.is_expired && (
                                            <Button variant="outline" size="sm" onClick={async () => {
                                                try {
                                                    await api('POST', `/api/workspaces/${company.id}/invitations`, { email: invitation.email, role: invitation.role });
                                                    await reload();
                                                } catch (failure) {
                                                    toast.error(humanError(failure));
                                                }
                                            }}>{__('Send again')}</Button>
                                        )}
                                        <ConfirmDialog
                                            trigger={<Button variant="ghost" size="icon" aria-label={__('Cancel the invitation of :email', { email: invitation.email })}><Trash2 /></Button>}
                                            title={__('Cancel this invitation?')}
                                            description={__('The link sent to :email will stop working.', { email: invitation.email })}
                                            confirm={__('Cancel the invitation')}
                                            onConfirm={async () => {
                                                await api('DELETE', `/api/workspaces/${company.id}/invitations/${invitation.id}`);
                                                await reload();
                                            }}
                                        />
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    )}
            </section>
        </div>
    );
}

/**
 * Unified organization hub combining Members, Invitations, and Teams on one
 * ergonomic tabbed screen while preserving all three direct URLs
 * (/app/members, /app/invitations, /app/teams) and strict role access rules.
 */
export function PeopleHub({ activeTab = 'members' }) {
    const { user, role, workspace } = useSession();
    const navigate = useNavigate();
    const manager = canManage(role);
    const canViewTeams = canSeeTeams(role);

    const [inviteFocus, setInviteFocus] = useState(0);
    const [pendingTeamId, setPendingTeamId] = useState(null);

    const allowedHere = activeTab === 'teams' ? canViewTeams : manager;

    const { data, error, loading, reload } = useResource(async () => {
        if (!canViewTeams) {
            return null;
        }
        const [company, teamsResponse] = await Promise.all([
            api('GET', `/api/workspaces/${workspace.id}`),
            api('GET', `/api/workspaces/${workspace.id}/teams`),
        ]);
        return { company, teams: teamsResponse.data };
    }, `${workspace.id}:${canViewTeams ? '1' : '0'}`);

    const clearPendingTeam = useCallback(() => setPendingTeamId(null), []);

    if (!allowedHere) {
        const forbiddenTitle = activeTab === 'invitations'
            ? __('Invitations')
            : activeTab === 'teams'
                ? __('Teams')
                : __('Members');
        return <><PageHeader title={forbiddenTitle} /><Forbidden /></>;
    }

    const company = data?.company ?? null;
    const teams = data?.teams ?? [];
    const members = company
        ? [
            { ...company.owner, email: company.owner.id === user.id ? user.email : company.owner.email, role: 'owner' },
            ...company.users.filter((member) => member.id !== company.owner.id),
        ]
        : [];
    const invitations = company?.invitations ?? [];

    // Non-manager creator: read-only Teams view only (no forbidden tabs shown).
    if (!manager) {
        return (
            <>
                <PageHeader title={__('Teams')} description={__('Group people the way your company works.')} />
                {loading && !data && <Loading />}
                {error && <LoadError error={error} retry={reload} />}
                {data && (
                    <TeamsPanel
                        teams={teams}
                        people={members}
                        editable={false}
                        workspace={workspace}
                        reload={reload}
                    />
                )}
            </>
        );
    }

    const tabs = [
        { key: 'members', to: '/app/members', icon: Users, label: __('Members'), count: members.length },
        { key: 'invitations', to: '/app/invitations', icon: Mail, label: __('Invitations'), count: invitations.length, accent: invitations.length > 0 },
        { key: 'teams', to: '/app/teams', icon: UsersRound, label: __('Teams'), count: teams.length },
    ];

    const goTab = (tabKey, { focusInvite = false, openTeamId = null } = {}) => {
        const target = tabs.find((t) => t.key === tabKey);
        if (!target) {
            return;
        }
        if (focusInvite) {
            setInviteFocus((n) => n + 1);
        }
        if (openTeamId) {
            setPendingTeamId(openTeamId);
        }
        if (activeTab !== tabKey) {
            navigate(target.to);
        }
    };

    const onTabKeyDown = (e, idx) => {
        if (e.key === 'ArrowRight') {
            e.preventDefault();
            goTab(tabs[(idx + 1) % tabs.length].key);
        } else if (e.key === 'ArrowLeft') {
            e.preventDefault();
            goTab(tabs[(idx - 1 + tabs.length) % tabs.length].key);
        }
    };

    return (
        <>
            <PageHeader
                title={__('Members & teams')}
                description={__('Manage your company members, pending invitations and teams.')}
            >
                {activeTab === 'members' && (
                    <Button type="button" onClick={() => goTab('invitations', { focusInvite: true })}>
                        <UserPlus className="size-4" aria-hidden />
                        {__('Invite')}
                    </Button>
                )}
                {activeTab === 'teams' && <CreateTeam workspace={workspace} reload={reload} />}
            </PageHeader>

            <div className="mb-5 flex flex-wrap gap-1.5 border-b border-hairline pb-3" role="tablist" aria-label={__('Organization sections')}>
                {tabs.map((item, idx) => {
                    const Icon = item.icon;
                    const active = activeTab === item.key;
                    return (
                        <button
                            key={item.key}
                            id={`people-tab-${item.key}`}
                            type="button"
                            role="tab"
                            aria-selected={active}
                            aria-controls={`people-panel-${item.key}`}
                            tabIndex={active ? 0 : -1}
                            onClick={() => goTab(item.key)}
                            onKeyDown={(e) => onTabKeyDown(e, idx)}
                            className={cn(
                                'inline-flex h-9 items-center gap-2 rounded-full px-3.5 text-sm font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                active ? 'bg-primary text-primary-foreground' : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                            )}
                        >
                            <Icon className="size-4 shrink-0" aria-hidden />
                            <span>{item.label}</span>
                            {data && (
                                <span
                                    className={cn(
                                        'inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-[11px] font-semibold tabular-nums',
                                        active
                                            ? 'bg-white/20 text-primary-foreground'
                                            : item.accent
                                                ? 'bg-primary/12 text-primary'
                                                : 'bg-fill-2 text-label-2',
                                    )}
                                >
                                    {item.count}
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {data && (
                <div role="tabpanel" id={`people-panel-${activeTab}`} aria-labelledby={`people-tab-${activeTab}`}>
                    {activeTab === 'members' && (
                        <MembersPanel
                            company={company}
                            members={members}
                            teams={teams}
                            user={user}
                            role={role}
                            reload={reload}
                            onGoInvite={() => goTab('invitations', { focusInvite: true })}
                            onOpenTeam={(teamId) => goTab('teams', { openTeamId: teamId })}
                        />
                    )}
                    {activeTab === 'invitations' && (
                        <InvitationsPanel
                            company={company}
                            role={role}
                            reload={reload}
                            focusTrigger={inviteFocus}
                        />
                    )}
                    {activeTab === 'teams' && (
                        <TeamsPanel
                            teams={teams}
                            people={members}
                            editable
                            workspace={workspace}
                            reload={reload}
                            initialTeamId={pendingTeamId}
                            onInitialTeamConsumed={clearPendingTeam}
                        />
                    )}
                </div>
            )}
        </>
    );
}

export function Members() {
    return <PeopleHub activeTab="members" />;
}

export function Invitations() {
    return <PeopleHub activeTab="invitations" />;
}

export function Teams() {
    return <PeopleHub activeTab="teams" />;
}
