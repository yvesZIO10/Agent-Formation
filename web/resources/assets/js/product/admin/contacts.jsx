import { useEffect, useMemo, useState } from 'react';
import {
    Archive,
    Building2,
    Check,
    Clock,
    Inbox,
    Laptop,
    Mail,
    MessageCircle,
    Phone,
    Save,
    Search,
    Send,
    Trash2,
    Users,
} from 'lucide-react';
import { toast } from 'sonner';
import { ConfirmDialog, EmptyState, FormError, LoadError, Loading, PageHeader } from '../common';
import { cn, dateTimeOf, humanError, useResource, useSubmit } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { adminApi } from './lib';

const STATUS_TABS = [
    { key: 'all', label: 'Tous' },
    { key: 'new', label: 'Nouveaux' },
    { key: 'in_progress', label: 'En cours' },
    { key: 'replied', label: 'Répondus' },
    { key: 'archived', label: 'Archivés' },
];

const STATUS_META = {
    new: { label: 'Nouveau', variant: 'warning' },
    in_progress: { label: 'En cours', variant: 'outline' },
    replied: { label: 'Répondu', variant: 'success' },
    archived: { label: 'Archivé', variant: 'outline' },
};

const TOPIC_LABELS = {
    demo: 'Démo',
    quote: 'Devis',
    pilot: 'Pilote',
    other: 'Autre',
};

const formatDate = (iso) => {
    if (!iso) return '—';
    const ts = Date.parse(iso.includes('T') ? iso : `${iso.replace(' ', 'T')}Z`);
    return Number.isNaN(ts) ? iso : dateTimeOf(ts / 1000);
};

/** Super-admin Contact inbox (`/admin/contacts`): review, annotate, status-track and reply via Resend/SMTP. */
export function ContactsInbox() {
    const [statusFilter, setStatusFilter] = useState('all');
    const [topicFilter, setTopicFilter] = useState('all');
    const [query, setQuery] = useState('');
    const [selectedId, setSelectedId] = useState(null);
    const [notesDraft, setNotesDraft] = useState('');
    const [replySubject, setReplySubject] = useState('');
    const [replyBody, setReplyBody] = useState('');

    const qs = useMemo(() => {
        const p = new URLSearchParams();
        if (statusFilter !== 'all') p.set('status', statusFilter);
        if (topicFilter !== 'all') p.set('topic', topicFilter);
        if (query.trim()) p.set('q', query.trim());
        const s = p.toString();
        return s ? `?${s}` : '';
    }, [statusFilter, topicFilter, query]);

    const { data, error, loading, reload } = useResource(() => adminApi('GET', `/contacts${qs}`), qs);
    const items = data?.items ?? [];
    const counts = data?.counts ?? { all: 0, new: 0, in_progress: 0, replied: 0, archived: 0 };

    useEffect(() => {
        if (items.length > 0 && !items.some((i) => i.id === selectedId)) {
            setSelectedId(items[0].id);
        } else if (items.length === 0) {
            setSelectedId(null);
        }
    }, [items, selectedId]);

    const selected = items.find((i) => i.id === selectedId) || null;

    useEffect(() => {
        if (!selected) return;
        setNotesDraft(selected.admin_notes || '');
        const topicLabel = TOPIC_LABELS[selected.topic] || 'Contact';
        setReplySubject(`Re : Votre demande DemoBox (${topicLabel})`);
        setReplyBody(`Bonjour ${selected.name},\n\nMerci pour votre message concernant DemoBox.\n\n`);
    }, [selected?.id]);

    const updateStatus = async (contact, nextStatus) => {
        try {
            await adminApi('PATCH', `/contacts/${contact.id}`, { status: nextStatus });
            toast.success(`Statut mis à jour : ${STATUS_META[nextStatus]?.label || nextStatus}.`);
            window.dispatchEvent(new Event('demobox:contacts-updated'));
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const notesSubmission = useSubmit(async () => {
        if (!selected) return;
        await adminApi('PATCH', `/contacts/${selected.id}`, { admin_notes: notesDraft });
        toast.success('Notes internes enregistrées.');
        await reload();
    });

    const replySubmission = useSubmit(async () => {
        if (!selected) return;
        await adminApi('POST', `/contacts/${selected.id}/reply`, {
            subject: replySubject.trim(),
            body: replyBody.trim(),
        });
        toast.success(`Réponse envoyée à ${selected.email}.`);
        window.dispatchEvent(new Event('demobox:contacts-updated'));
        await reload();
    });

    const removeContact = async (contact) => {
        await adminApi('DELETE', `/contacts/${contact.id}`);
        toast.success('Message supprimé.');
        window.dispatchEvent(new Event('demobox:contacts-updated'));
        await reload();
    };

    const whatsappDigits = selected?.phone ? selected.phone.replace(/[^\d]/g, '') : '';

    return (
        <>
            <PageHeader
                title="Contacts du site"
                description="Recevez, qualifiez et répondez directement par e-mail aux demandes envoyées depuis la page Contact."
            />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Filtrer par statut">
                    {STATUS_TABS.map(({ key, label }) => {
                        const active = statusFilter === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                onClick={() => setStatusFilter(key)}
                                className={cn(
                                    'inline-flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm font-medium transition-colors',
                                    active
                                        ? 'border-primary bg-primary/10 text-label-1'
                                        : 'border-hairline bg-surface text-label-2 hover:text-label-1',
                                )}
                            >
                                {label}
                                <span
                                    className={cn(
                                        'rounded-full px-1.5 py-0.5 text-xs tabular-nums',
                                        key === 'new' && (counts.new || 0) > 0
                                            ? 'bg-primary text-white'
                                            : 'bg-fill-2 text-label-2',
                                    )}
                                >
                                    {counts[key] ?? 0}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative w-56">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-label-3" aria-hidden />
                        <Input
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Nom, entreprise, e-mail…"
                            className="pl-8"
                            aria-label="Rechercher un contact"
                        />
                    </div>
                    <Select
                        aria-label="Filtrer par sujet"
                        value={topicFilter}
                        onValueChange={setTopicFilter}
                        className="w-44"
                        options={[
                            { value: 'all', label: 'Tous les sujets' },
                            { value: 'demo', label: 'Démo' },
                            { value: 'quote', label: 'Devis' },
                            { value: 'pilot', label: 'Programme pilote' },
                            { value: 'other', label: 'Autre' },
                        ]}
                    />
                </div>
            </div>

            {loading && !data && <Loading rows={5} />}
            {error && !data && <LoadError error={error} retry={reload} />}
            {data && items.length === 0 && (
                <EmptyState icon={Inbox} title="Aucun message pour le moment">
                    Les demandes envoyées depuis votre page <strong>/contact</strong> apparaîtront ici automatiquement.
                </EmptyState>
            )}

            {data && items.length > 0 && (
                <div className="grid gap-4 lg:grid-cols-[360px_minmax(0,1fr)]">
                    {/* Left: Inbox list */}
                    <Card className="h-fit max-h-[75vh] overflow-y-auto">
                        <ul className="divide-y divide-border">
                            {items.map((item) => {
                                const isSelected = item.id === selected?.id;
                                const st = STATUS_META[item.status] || STATUS_META.new;
                                return (
                                    <li key={item.id}>
                                        <button
                                            type="button"
                                            onClick={() => setSelectedId(item.id)}
                                            className={cn(
                                                'grid w-full gap-1.5 px-4 py-3.5 text-left transition-colors hover:bg-fill-1',
                                                isSelected && 'bg-primary/8',
                                            )}
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="flex min-w-0 items-center gap-2">
                                                    {item.status === 'new' && <span className="size-2 shrink-0 rounded-full bg-primary" aria-hidden />}
                                                    <span className="truncate text-sm font-semibold text-label-1">{item.name}</span>
                                                </span>
                                                <Badge variant={st.variant}>{st.label}</Badge>
                                            </div>
                                            <div className="flex items-center justify-between gap-2 text-xs text-label-2">
                                                <span className="truncate">{item.company || item.email}</span>
                                                <Badge variant="outline">{TOPIC_LABELS[item.topic] || item.topic}</Badge>
                                            </div>
                                            {item.message && (
                                                <p className="line-clamp-2 text-xs text-label-3">{item.message}</p>
                                            )}
                                            <span className="text-[11px] text-label-3">{formatDate(item.created_at)}</span>
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    </Card>

                    {/* Right: Contact detail + direct email reply + internal notes */}
                    {selected && (
                        <div className="grid h-fit gap-4">
                            <Card className="grid gap-5 p-5 sm:p-6">
                                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-hairline pb-4">
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <h2 className="text-lg font-semibold text-label-1">{selected.name}</h2>
                                            <Badge variant="outline">{TOPIC_LABELS[selected.topic] || selected.topic}</Badge>
                                            <Badge variant={(STATUS_META[selected.status] || STATUS_META.new).variant}>
                                                {(STATUS_META[selected.status] || STATUS_META.new).label}
                                            </Badge>
                                        </div>
                                        <p className="mt-1 flex items-center gap-1.5 text-xs text-label-3">
                                            <Clock className="size-3.5" aria-hidden />
                                            Reçu le {formatDate(selected.created_at)}
                                            {selected.email_delivered ? ' · Notification e-mail envoyée' : ' · Sauvegardé en base'}
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Select
                                            aria-label="Changer le statut"
                                            value={selected.status}
                                            onValueChange={(val) => updateStatus(selected, val)}
                                            className="w-36"
                                            options={[
                                                { value: 'new', label: 'Nouveau' },
                                                { value: 'in_progress', label: 'En cours' },
                                                { value: 'replied', label: 'Répondu' },
                                                { value: 'archived', label: 'Archivé' },
                                            ]}
                                        />
                                        {selected.status !== 'archived' && (
                                            <IconButton size="sm" label="Archiver" onClick={() => updateStatus(selected, 'archived')}>
                                                <Archive />
                                            </IconButton>
                                        )}
                                        <ConfirmDialog
                                            trigger={<IconButton size="sm" label="Supprimer"><Trash2 /></IconButton>}
                                            title="Supprimer ce message de contact ?"
                                            description={`Le message de ${selected.name} (${selected.email}) sera supprimé définitivement.`}
                                            confirm="Supprimer"
                                            destructive
                                            onConfirm={() => removeContact(selected)}
                                        />
                                    </div>
                                </div>

                                {/* Prospect metadata grid */}
                                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                    <div className="flex items-center gap-2.5">
                                        <Mail className="size-4 shrink-0 text-label-3" aria-hidden />
                                        <a href={`mailto:${selected.email}`} className="truncate font-medium text-primary hover:underline">
                                            {selected.email}
                                        </a>
                                    </div>
                                    {selected.company && (
                                        <div className="flex items-center gap-2.5">
                                            <Building2 className="size-4 shrink-0 text-label-3" aria-hidden />
                                            <span className="truncate text-label-1">{selected.company}</span>
                                        </div>
                                    )}
                                    {selected.phone && (
                                        <div className="flex items-center gap-2.5">
                                            <Phone className="size-4 shrink-0 text-label-3" aria-hidden />
                                            <a href={`tel:${selected.phone}`} className="text-label-1 hover:underline">{selected.phone}</a>
                                            {whatsappDigits && (
                                                <a
                                                    href={`https://wa.me/${whatsappDigits}`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 rounded bg-fill-2 px-1.5 py-0.5 text-xs text-label-2 hover:text-label-1"
                                                >
                                                    <MessageCircle className="size-3" aria-hidden />WhatsApp
                                                </a>
                                            )}
                                        </div>
                                    )}
                                    {selected.team_size && (
                                        <div className="flex items-center gap-2.5">
                                            <Users className="size-4 shrink-0 text-label-3" aria-hidden />
                                            <span className="text-label-1">Équipe : {selected.team_size}</span>
                                        </div>
                                    )}
                                    {selected.software && (
                                        <div className="flex items-center gap-2.5 sm:col-span-2">
                                            <Laptop className="size-4 shrink-0 text-label-3" aria-hidden />
                                            <span className="text-label-1">Logiciel(s) : {selected.software}</span>
                                        </div>
                                    )}
                                </dl>

                                {/* Message body */}
                                <div className="rounded-lg border border-hairline bg-fill-1/60 p-4">
                                    <p className="mb-1.5 text-xs font-medium uppercase tracking-wide text-label-3">Message</p>
                                    <p className="whitespace-pre-wrap text-sm leading-relaxed text-label-1">
                                        {selected.message || '(Aucun message complémentaire)'}
                                    </p>
                                </div>

                                {/* Previous reply if any */}
                                {selected.last_reply_body && (
                                    <div className="rounded-lg border border-success/30 bg-success/5 p-4">
                                        <p className="mb-1 flex items-center gap-1.5 text-xs font-medium text-success">
                                            <Check className="size-3.5" aria-hidden />
                                            Dernière réponse envoyée le {formatDate(selected.replied_at)} — {selected.last_reply_subject}
                                        </p>
                                        <p className="whitespace-pre-wrap text-xs leading-relaxed text-label-2">{selected.last_reply_body}</p>
                                    </div>
                                )}
                            </Card>

                            {/* Direct Email Reply */}
                            <Card className="p-5 sm:p-6">
                                <form className="grid gap-3" onSubmit={replySubmission.submit}>
                                    <h3 className="flex items-center gap-2 text-sm font-semibold">
                                        <Send className="size-4 text-primary" aria-hidden />
                                        Répondre par e-mail à {selected.email}
                                    </h3>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="contact-reply-subject">Objet</Label>
                                        <Input
                                            id="contact-reply-subject"
                                            required
                                            value={replySubject}
                                            onChange={(e) => setReplySubject(e.target.value)}
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="contact-reply-body">Votre réponse</Label>
                                        <Textarea
                                            id="contact-reply-body"
                                            required
                                            rows={5}
                                            value={replyBody}
                                            onChange={(e) => setReplyBody(e.target.value)}
                                        />
                                    </div>
                                    <FormError submission={replySubmission} />
                                    <div className="flex justify-end">
                                        <Button type="submit" size="sm" busy={replySubmission.busy}>
                                            <Send aria-hidden />Envoyer la réponse
                                        </Button>
                                    </div>
                                </form>
                            </Card>

                            {/* Internal Notes */}
                            <Card className="p-5 sm:p-6">
                                <form className="grid gap-3" onSubmit={notesSubmission.submit}>
                                    <Label htmlFor="contact-notes">Notes internes (visibles uniquement par les super-admins)</Label>
                                    <Textarea
                                        id="contact-notes"
                                        rows={3}
                                        value={notesDraft}
                                        onChange={(e) => setNotesDraft(e.target.value)}
                                        placeholder="Ex. Démo planifiée jeudi 14h, besoin de 2 créateurs + 30 apprenants sur Odoo…"
                                    />
                                    <FormError submission={notesSubmission} />
                                    <div className="flex justify-end">
                                        <Button type="submit" variant="outline" size="sm" busy={notesSubmission.busy}>
                                            <Save aria-hidden />Enregistrer les notes
                                        </Button>
                                    </div>
                                </form>
                            </Card>
                        </div>
                    )}
                </div>
            )}
        </>
    );
}
