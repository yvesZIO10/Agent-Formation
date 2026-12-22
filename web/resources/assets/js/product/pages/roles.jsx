import { useEffect, useMemo, useState } from 'react';
import { IconAt as AtSign, IconCheck as Check, IconChevronRight as ChevronRight, IconPlus as Plus, IconShield as Shield, IconTrash as Trash2, IconUsers as Users } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, FormError } from '../common';
import { api, cn, humanError, useSubmit } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent, SheetContent } from '../ui/dialog';
import { Input, Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

export const ROLE_COLORS = {
    orange: {
        dot: 'bg-[var(--ds-brand)]',
        pill: 'border-[color-mix(in_srgb,var(--ds-tint-orange-fg)_25%,transparent)] bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]',
    },
    blue: {
        dot: 'bg-[var(--ds-blue-dot)]',
        pill: 'border-[color-mix(in_srgb,var(--ds-tint-blue-fg)_25%,transparent)] bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]',
    },
    emerald: {
        dot: 'bg-[var(--ds-green)]',
        pill: 'border-[color-mix(in_srgb,var(--ds-tint-aqua-fg)_25%,transparent)] bg-[var(--ds-tint-aqua-bg)] text-[var(--ds-tint-aqua-fg)]',
    },
    violet: {
        dot: 'bg-[var(--ds-tint-violet-fg)]',
        pill: 'border-[color-mix(in_srgb,var(--ds-tint-violet-fg)_25%,transparent)] bg-[var(--ds-tint-violet-bg)] text-[var(--ds-tint-violet-fg)]',
    },
    amber: {
        dot: 'bg-[var(--ds-yellow)]',
        pill: 'border-[color-mix(in_srgb,var(--ds-tint-yellow-fg)_25%,transparent)] bg-[var(--ds-tint-yellow-bg)] text-[var(--ds-tint-yellow-fg)]',
    },
    rose: {
        dot: 'bg-[var(--ds-danger)]',
        pill: 'border-[color-mix(in_srgb,var(--ds-danger)_25%,transparent)] bg-[var(--ds-danger-bg)] text-[var(--ds-danger)]',
    },
    slate: {
        dot: 'bg-[var(--ds-text-muted)]',
        pill: 'border-[var(--ds-border)] bg-[var(--ds-fill-secondary)] text-[var(--ds-text-secondary)]',
    },
};

export function roleColorStyle(color) {
    return ROLE_COLORS[color] || ROLE_COLORS.orange;
}

function ColorPicker({ value, onChange }) {
    return (
        <div className="flex flex-wrap items-center gap-2">
            {Object.entries(ROLE_COLORS).map(([key, style]) => (
                <button
                    key={key}
                    type="button"
                    aria-label={key}
                    aria-pressed={value === key}
                    onClick={() => onChange(key)}
                    className={cn(
                        'grid hit size-7 place-items-center rounded-full border transition-transform',
                        value === key ? 'scale-110 border-[var(--ds-text-primary)] ring-2 ring-[var(--ds-brand)]/30' : 'border-[var(--ds-border)] hover:scale-105',
                    )}
                >
                    <span className={cn('size-4 rounded-full', style.dot)} />
                </button>
            ))}
        </div>
    );
}

/**
 * Reusable `@Role` multi-select chip picker with inline on-the-fly role creation.
 * Used during SOP creation (`CreateSopDialog`) and in SOP metadata (`PropertiesDialog`).
 */
export function RoleMentionPicker({
    workspaceId,
    roles = [],
    value = '',
    onChange,
    onRoleCreated,
    canCreate = false,
    placeholder,
}) {
    const [query, setQuery] = useState('');
    const [creating, setCreating] = useState(false);

    const selectedNames = useMemo(() => (
        String(value || '')
            .split(',')
            .map((s) => s.trim().replace(/^@+/, ''))
            .filter(Boolean)
    ), [value]);

    const toggleRole = (roleName) => {
        const clean = roleName.trim().replace(/^@+/, '');
        const exists = selectedNames.some((n) => n.toLowerCase() === clean.toLowerCase());
        const next = exists
            ? selectedNames.filter((n) => n.toLowerCase() !== clean.toLowerCase())
            : [...selectedNames, clean];
        onChange(next.map((n) => `@${n}`).join(', '));
    };

    const cleanQuery = query.trim().replace(/^@+/, '');
    const filtered = useMemo(() => {
        if (!cleanQuery) return roles;
        const q = cleanQuery.toLowerCase();
        return roles.filter((r) => r.name.toLowerCase().includes(q) || r.slug.includes(q));
    }, [roles, cleanQuery]);

    const exactExists = cleanQuery !== '' && roles.some((r) => r.name.toLowerCase() === cleanQuery.toLowerCase());

    const handleCreateInline = async () => {
        if (!canCreate || !cleanQuery || creating) return;
        setCreating(true);
        try {
            const res = await api('POST', `/api/workspaces/${workspaceId}/roles`, {
                name: cleanQuery,
                color: 'orange',
                upsert: true,
            });
            const created = res.data;
            onRoleCreated?.(created);
            if (!selectedNames.some((n) => n.toLowerCase() === created.name.toLowerCase())) {
                onChange([...selectedNames, created.name].map((n) => `@${n}`).join(', '));
            }
            setQuery('');
            toast.success(__('Business role created.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreating(false);
        }
    };

    return (
        <div className="grid gap-2">
            {selectedNames.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                    {selectedNames.map((name) => {
                        const found = roles.find((r) => r.name.toLowerCase() === name.toLowerCase());
                        const st = roleColorStyle(found?.color);
                        return (
                            <button
                                key={name}
                                type="button"
                                onClick={() => toggleRole(name)}
                                className={cn(
                                    'inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-medium transition-opacity hover:opacity-80',
                                    st.pill,
                                )}
                            >
                                <span>@{name}</span>
                                <span aria-hidden className="ml-0.5 text-[12px] opacity-70">×</span>
                            </button>
                        );
                    })}
                </div>
            )}

            <div className="relative">
                <Input
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' && cleanQuery) {
                            e.preventDefault();
                            if (filtered.length === 1 && filtered[0].name.toLowerCase() === cleanQuery.toLowerCase()) {
                                toggleRole(filtered[0].name);
                                setQuery('');
                            } else if (!exactExists && canCreate) {
                                handleCreateInline();
                            } else if (filtered.length > 0) {
                                toggleRole(filtered[0].name);
                                setQuery('');
                            }
                        }
                    }}
                    placeholder={placeholder || (canCreate ? __('Type @ to pick or create a business role…') : __('Type @ to pick a business role…'))}
                    data-testid="role-mention-picker-input"
                />
            </div>

            <div className="flex flex-wrap items-center gap-1.5">
                {filtered.slice(0, 8).map((r) => {
                    const active = selectedNames.some((n) => n.toLowerCase() === r.name.toLowerCase());
                    const st = roleColorStyle(r.color);
                    return (
                        <button
                            key={r.id}
                            type="button"
                            onClick={() => toggleRole(r.name)}
                            className={cn(
                                'inline-flex hit h-7 items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium transition-colors',
                                active ? st.pill : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <span className={cn('size-2 rounded-full', st.dot)} />
                            <span>@{r.name}</span>
                            {active && <Check className="size-3" />}
                        </button>
                    );
                })}
                {canCreate && cleanQuery && !exactExists && (
                    <Button
                        type="button"
                        size="xs"
                        variant="outline"
                        disabled={creating}
                        onClick={handleCreateInline}
                        data-testid="role-picker-create-inline"
                    >
                        <Plus className="size-3.5" />
                        {__('Create role @:name', { name: cleanQuery })}
                    </Button>
                )}
            </div>
        </div>
    );
}

export function CreateRole({ workspace, reload }) {
    const [open, setOpen] = useState(false);
    const [color, setColor] = useState('orange');

    useEffect(() => {
        if (open) setColor('orange');
    }, [open]);

    const submission = useSubmit(async ({ name, description }) => {
        await api('POST', `/api/workspaces/${workspace.id}/roles`, { name, description, color });
        await reload();
        setOpen(false);
        toast.success(__('Business role created.'));
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button onClick={() => setOpen(true)} data-testid="org-create-role-btn">
                <AtSign className="size-4" aria-hidden />
                {__('New business role')}
            </Button>
            <DialogContent
                title={__('New business role')}
                description={__('Business roles can be mentioned with @ in SOP documents and granted collaborative access.')}
            >
                <form className="grid gap-4" onSubmit={submission.submit}>
                    <FormError submission={submission} fields={['name', 'description']} />
                    <Field
                        label={__('Role name')}
                        name="name"
                        required
                        maxLength={80}
                        placeholder={__('Ex. DAF, Accounting, IT Support')}
                        autoFocus
                        error={submission.error}
                    />
                    <Field
                        label={__('Description')}
                        name="description"
                        maxLength={255}
                        placeholder={__('Optional scope or responsibilities')}
                    />
                    <div className="grid gap-1.5">
                        <Label>{__('Color')}</Label>
                        <ColorPicker value={color} onChange={setColor} />
                    </div>
                    <Button type="submit" busy={submission.busy} className="justify-self-end" data-testid="org-create-role-submit">
                        {__('Create the role')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RoleDrawer({ roleItem, people, editable, workspace, reload, close }) {
    const [color, setColor] = useState(roleItem.color || 'orange');
    const [choice, setChoice] = useState('');
    const path = `/api/workspaces/${workspace.id}/roles/${roleItem.id}`;

    useEffect(() => {
        setColor(roleItem.color || 'orange');
    }, [roleItem.id, roleItem.color]);

    const saveMeta = useSubmit(async ({ name, description }) => {
        await api('PATCH', path, { name, description, color });
        await reload();
        toast.success(__('Saved'));
    });

    const addMember = async () => {
        if (!choice) return;
        try {
            const nextIds = [...roleItem.members.map((m) => m.id), choice];
            await api('PATCH', path, { member_ids: nextIds });
            setChoice('');
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const removeMember = async (memberId) => {
        try {
            const nextIds = roleItem.members.filter((m) => m.id !== memberId).map((m) => m.id);
            await api('PATCH', path, { member_ids: nextIds });
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const candidates = people.filter((p) => !roleItem.members.some((m) => m.id === p.id));

    return (
        <div className="grid gap-6 p-6 pt-10">
            {editable ? (
                <form className="grid gap-3" onSubmit={saveMeta.submit}>
                    <FormError submission={saveMeta} fields={['name', 'description']} />
                    <Field label={__('Role name')} name="name" key={roleItem.name} defaultValue={roleItem.name} required maxLength={80} error={saveMeta.error} />
                    <Field label={__('Description')} name="description" key={roleItem.description} defaultValue={roleItem.description} maxLength={255} />
                    <div className="grid gap-1.5">
                        <Label>{__('Color')}</Label>
                        <ColorPicker value={color} onChange={setColor} />
                    </div>
                    <Button type="submit" variant="outline" size="sm" busy={saveMeta.busy} className="justify-self-start">
                        {__('Save')}
                    </Button>
                </form>
            ) : (
                <h2 className="text-xl font-semibold">@{roleItem.name}</h2>
            )}

            <section>
                <h3 className="mb-2 font-sans text-sm font-semibold">{__('Members (:count)', { count: roleItem.members.length })}</h3>
                {roleItem.members.length === 0 ? (
                    <p className="text-sm text-[var(--ds-text-secondary)]">{__('No member assigned to this role yet.')}</p>
                ) : (
                    <ul className="divide-y divide-[var(--ds-border)] rounded-md border border-[var(--ds-border)]">
                        {roleItem.members.map((member) => (
                            <li key={member.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate font-medium text-[var(--ds-text-primary)]">{member.name}</p>
                                    <p className="truncate text-xs text-[var(--ds-text-muted)]">{member.email}</p>
                                </div>
                                {editable && (
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        aria-label={__('Remove :name', { name: member.name })}
                                        onClick={() => removeMember(member.id)}
                                    >
                                        <Trash2 />
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {editable && (
                <section className="grid gap-2">
                    <Label htmlFor="role-add-member">{__('Assign a member')}</Label>
                    {candidates.length === 0 ? (
                        <p className="text-sm text-[var(--ds-text-secondary)]">{__('Everyone in the company already has this role.')}</p>
                    ) : (
                        <div className="flex gap-2">
                            <Select
                                id="role-add-member"
                                className="flex-1"
                                value={choice}
                                onValueChange={setChoice}
                                placeholder={__('Choose a member')}
                                options={candidates.map((p) => ({ value: p.id, label: p.name }))}
                            />
                            <Button type="button" onClick={addMember} disabled={!choice}>
                                {__('Add')}
                            </Button>
                        </div>
                    )}
                </section>
            )}

            {editable && (
                <div className="border-t border-[var(--ds-border)] pt-4">
                    <ConfirmDialog
                        trigger={<Button variant="destructive" size="sm"><Trash2 />{__('Delete this role')}</Button>}
                        title={__('Delete @:name?', { name: roleItem.name })}
                        description={__('Members lose collaborative access granted via this role. Existing @mentions in documents stay as plain text.')}
                        confirm={__('Delete')}
                        onConfirm={async () => {
                            await api('DELETE', path);
                            await reload();
                            close();
                        }}
                    />
                </div>
            )}
        </div>
    );
}

export function RolesPanel({ roles, people, editable, workspace, reload }) {
    const [selectedId, setSelectedId] = useState(null);
    const active = roles.find((r) => r.id === selectedId) || null;

    return (
        <>
            {roles.length === 0 ? (
                <EmptyState
                    icon={AtSign}
                    title={__('No business roles yet')}
                    action={editable && <CreateRole workspace={workspace} reload={reload} />}
                >
                    {__('Create roles like @DAF, @Accounting or @IT to mention them in SOPs and control collaborative editing access.')}
                </EmptyState>
            ) : (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-testid="org-roles-grid">
                    {roles.map((r) => {
                        const st = roleColorStyle(r.color);
                        return (
                            <Card
                                key={r.id}
                                className="group cursor-pointer p-4 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                                style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
                                onClick={() => setSelectedId(r.id)}
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <span className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold', st.pill)}>
                                        <span className={cn('size-2 rounded-full', st.dot)} />
                                        @{r.name}
                                    </span>
                                    <ChevronRight className="size-4 text-[var(--ds-text-muted)] transition-transform group-hover:translate-x-0.5 group-hover:text-[var(--ds-text-primary)]" />
                                </div>
                                {r.description && (
                                    <p className="mt-2 line-clamp-2 text-xs text-[var(--ds-text-secondary)]">{r.description}</p>
                                )}
                                <div className="mt-3 flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                                    <Users className="size-3.5" aria-hidden />
                                    <span>{__('Members (:count)', { count: r.members.length })}</span>
                                </div>
                            </Card>
                        );
                    })}
                </div>
            )}

            <Dialog open={Boolean(active)} onOpenChange={(o) => !o && setSelectedId(null)}>
                {active && (
                    <SheetContent side="right" title={`@${active.name}`}>
                        <RoleDrawer
                            roleItem={active}
                            people={people}
                            editable={editable}
                            workspace={workspace}
                            reload={reload}
                            close={() => setSelectedId(null)}
                        />
                    </SheetContent>
                )}
            </Dialog>
        </>
    );
}
