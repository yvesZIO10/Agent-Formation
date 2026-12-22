import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { IconAward as Award, IconCopy as Copy, IconExternalLink as ExternalLink, IconFileDownload as FileDown, IconSchool as GraduationCap, IconHash as Hash, IconDots as MoreHorizontal, IconRotate as RotateCcw, IconRoute as Route, IconSearch as Search, IconShieldCheck as ShieldCheck, IconShieldX as ShieldX, IconUser as User } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Forbidden, LoadError, Loading, PageHeader, NextStep } from '../common';
import { api, canManage, cn, dateOf, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { ArtifactCard } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, badgeLink, Card } from '../ui/misc';
import { compactText, foldText, queryTokens, scoreMatch } from '../ui/search-helpers';
import { SearchWithSuggestions } from '../ui/search-input';
import { Select } from '../ui/select';

/** « Terminée » for a course, « Terminé » for a path. */
const finishedOn = (c) => (c.kind === 'path' ? __('Path finished on :date', { date: day(c.completed_on) }) : __('Finished on :date', { date: day(c.completed_on) }));

const day = (d) => new Date(`${d}T12:00:00`).toLocaleDateString(document.documentElement.lang, { dateStyle: 'long' });

const certCountLabel = (count) => (count === 1 ? __('1 certificate') : __(':count certificates', { count }));

/** Multi-word, accent-insensitive, hyphen-tolerant match across every visible certificate field. */
function matchesCertificate(c, query, kindFilter = 'all', statusFilter = 'all') {
    if (kindFilter !== 'all' && c.kind !== kindFilter) {
        return false;
    }
    if (statusFilter === 'valid' && c.revoked) {
        return false;
    }
    if (statusFilter === 'revoked' && !c.revoked) {
        return false;
    }
    const tokens = queryTokens(query);
    if (tokens.length === 0) {
        return true;
    }
    const kindText = c.kind === 'path' ? __('Path') : __('Course');
    const stateText = c.revoked ? __('Revoked certificate') : __('Valid certificate');
    const haystack = foldText(`${c.name ?? ''} ${c.title} ${c.code} ${kindText} ${day(c.completed_on)} ${c.completed_on} ${stateText}`);
    const compactCode = compactText(c.code);

    return tokens.every((token) => {
        if (haystack.includes(token)) {
            return true;
        }
        const compactToken = compactText(token);
        return compactToken.length >= 2 && compactCode.includes(compactToken);
    });
}

/**
 * Builds grouped autocomplete suggestions from the delivered certificates list:
 * learners (company view), courses/paths, and verification codes.
 */
function buildCertificateSuggestions(rows, query, { includeLearners = true } = {}) {
    const trimmed = query.trim();

    const learners = new Map();
    const items = new Map();

    for (const c of rows) {
        if (includeLearners && c.name) {
            const existing = learners.get(c.name);
            if (existing) {
                existing.count += 1;
            } else {
                learners.set(c.name, { name: c.name, count: 1, latestAt: c.issued_at || 0 });
            }
        }
        const itemKey = `${c.kind}:${c.title}`;
        const existingItem = items.get(itemKey);
        if (existingItem) {
            existingItem.count += 1;
        } else {
            items.set(itemKey, { kind: c.kind, title: c.title, count: 1, latestAt: c.issued_at || 0 });
        }
    }

    const suggestions = [];

    if (!trimmed) {
        if (includeLearners) {
            [...learners.values()]
                .sort((a, b) => b.count - a.count || b.latestAt - a.latestAt || a.name.localeCompare(b.name))
                .slice(0, 4)
                .forEach((l) => {
                    suggestions.push({
                        id: `learner:${l.name}`,
                        group: __('Learners'),
                        label: l.name,
                        meta: certCountLabel(l.count),
                        icon: User,
                        value: l.name,
                        kind: 'learner',
                    });
                });
        }

        [...items.values()]
            .sort((a, b) => b.count - a.count || b.latestAt - a.latestAt || a.title.localeCompare(b.title))
            .slice(0, 4)
            .forEach((item) => {
                suggestions.push({
                    id: `item:${item.kind}:${item.title}`,
                    group: __('Courses & paths'),
                    label: item.title,
                    sublabel: item.kind === 'path' ? __('Path') : __('Course'),
                    meta: item.count > 1 ? certCountLabel(item.count) : undefined,
                    icon: item.kind === 'path' ? Route : GraduationCap,
                    value: item.title,
                    itemKind: item.kind,
                });
            });

        rows.slice(0, 3).forEach((c) => {
            suggestions.push({
                id: `code:${c.id}`,
                group: __('Recent codes'),
                label: c.code,
                sublabel: includeLearners ? `${c.name} · ${c.title}` : c.title,
                badge: c.revoked ? __('Revoked certificate') : __('Valid certificate'),
                badgeVariant: c.revoked ? 'destructive' : 'success',
                icon: Hash,
                mono: true,
                value: c.code,
                certificate: c,
            });
        });

        return suggestions;
    }

    if (includeLearners) {
        [...learners.values()]
            .map((l) => ({ ...l, score: scoreMatch(l.name, trimmed) }))
            .filter((l) => l.score > 0)
            .sort((a, b) => b.score - a.score || b.count - a.count || a.name.localeCompare(b.name))
            .slice(0, 5)
            .forEach((l) => {
                suggestions.push({
                    id: `learner:${l.name}`,
                    group: __('Learners'),
                    label: l.name,
                    meta: certCountLabel(l.count),
                    icon: User,
                    value: l.name,
                    kind: 'learner',
                });
            });
    }

    [...items.values()]
        .map((item) => ({
            ...item,
            score: Math.max(
                scoreMatch(item.title, trimmed),
                scoreMatch(`${item.kind === 'path' ? __('Path') : __('Course')} ${item.title}`, trimmed) - 5,
            ),
        }))
        .filter((item) => item.score > 0)
        .sort((a, b) => b.score - a.score || b.count - a.count || a.title.localeCompare(b.title))
        .slice(0, 5)
        .forEach((item) => {
            suggestions.push({
                id: `item:${item.kind}:${item.title}`,
                group: __('Courses & paths'),
                label: item.title,
                sublabel: item.kind === 'path' ? __('Path') : __('Course'),
                meta: item.count > 1 ? certCountLabel(item.count) : undefined,
                icon: item.kind === 'path' ? Route : GraduationCap,
                value: item.title,
                itemKind: item.kind,
            });
        });

    const codeMatches = rows
        .map((c) => {
            const codeScore = scoreMatch(c.code, trimmed, { compact: true });
            const combinedScore = matchesCertificate(c, trimmed) ? 35 : 0;
            return { c, codeScore, score: Math.max(codeScore, combinedScore) };
        })
        .filter((m) => m.codeScore > 0 || (m.score > 0 && suggestions.length < 5))
        .sort((a, b) => b.score - a.score || (b.c.issued_at || 0) - (a.c.issued_at || 0))
        .slice(0, 5);

    codeMatches.forEach(({ c }) => {
        suggestions.push({
            id: `code:${c.id}`,
            group: __('Certificate codes'),
            label: c.code,
            sublabel: includeLearners ? `${c.name} · ${c.title}` : c.title,
            badge: c.revoked ? __('Revoked certificate') : __('Valid certificate'),
            badgeVariant: c.revoked ? 'destructive' : 'success',
            icon: Hash,
            mono: true,
            value: c.code,
            certificate: c,
        });
    });

    return suggestions;
}

/** While a PDF is being printed, the list is asked again every 10 seconds. */
function usePrinting(rows, reload) {
    const printing = rows.some((c) => c.pdf === 'pending');
    useEffect(() => {
        if (!printing) {
            return undefined;
        }
        const timer = setInterval(() => reload(), 10_000);
        return () => clearInterval(timer);
    }, [printing, reload]);
}

function State({ certificate }) {
    return certificate.revoked
        ? <Badge variant="destructive"><ShieldX className="size-3.5" />{__('Revoked certificate')}</Badge>
        : <Badge variant="success"><ShieldCheck className="size-3.5" />{__('Valid certificate')}</Badge>;
}

/** The PDF when it is printed; until then, a line that says so. */
function PdfLink({ certificate, base }) {
    if (certificate.pdf === 'pending') {
        return <span className="text-xs text-[var(--ds-text-muted)]">{__('The PDF is being prepared…')}</span>;
    }
    if (certificate.pdf === 'failed') {
        return <span className="text-xs text-[var(--ds-danger)]">{__('The PDF could not be made.')}</span>;
    }
    return (
        <a className={badgeLink} href={`${base}/certificates/${certificate.id}/pdf`} target="_blank" rel="noreferrer">
            <FileDown className="size-3.5" />{__('Open the PDF')}
        </a>
    );
}

const copy = async (text) => {
    try {
        await navigator.clipboard.writeText(text);
        toast.success(__('Link copied.'));
    } catch {
        toast.error(__('The link could not be copied.'));
    }
};

/** The certificates of the person (lot 6, palier 4, PR 5): one per course finished and per path complete. */
export function MyCertificates() {
    const { workspace } = useSession();
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => api('GET', `${base}/certificates/mine`), workspace.id);
    const rows = data?.data ?? [];
    const [query, setQuery] = useState('');
    usePrinting(rows, reload);

    const suggestions = useMemo(() => buildCertificateSuggestions(rows, query, { includeLearners: false }), [rows, query]);
    const filtered = useMemo(() => rows.filter((c) => matchesCertificate(c, query)), [rows, query]);

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10">
            <div className="grid gap-1">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                >
                    {__('My certificates')}
                </h1>
                <p className="text-xs text-[var(--ds-text-muted)]">
                    {__('One for each course you finish and each path you complete. Anyone can check one with its code.')}
                </p>
            </div>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && rows.length === 0 && (
                <EmptyState icon={Award} title={__('No certificate yet')} action={<NextStep to="/app/my-courses">Voir mes formations</NextStep>}>
                    {__('Finish a course or a path: its certificate comes here.')}
                </EmptyState>
            )}
            {rows.length > 0 && (
                <div className="grid gap-5">
                    {rows.length > 1 && (
                        <SearchWithSuggestions
                            className="max-w-lg"
                            value={query}
                            onChange={setQuery}
                            suggestions={suggestions}
                            placeholder={__('Search by course, path or code…')}
                            ariaLabel={__('Search certificates')}
                            emptyText={__('No suggestion matches your search.')}
                            testId="my-certificates-search"
                        />
                    )}
                    {filtered.length === 0 ? (
                        <Card className="flex flex-col items-center gap-3 px-6 py-10 text-center">
                            <span className="grid size-10 place-items-center rounded-full bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-muted)]">
                                <Search className="size-4" aria-hidden />
                            </span>
                            <p className="text-sm text-[var(--ds-text-secondary)]">{__('No certificate matches your search.')}</p>
                            <Button type="button" variant="outline" size="sm" onClick={() => setQuery('')}>
                                {__('Reset filters')}
                            </Button>
                        </Card>
                    ) : (
                        <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="my-certificates">
                            {filtered.map((c) => {
                                const pdfReady = !c.revoked && c.pdf !== 'pending' && c.pdf !== 'failed';
                                const pdfHref = `${base}/certificates/${c.id}/pdf`;
                                return (
                                    <li key={c.id} className="min-w-0">
                                        <ArtifactCard
                                            variant="certificate"
                                            href={pdfReady ? pdfHref : null}
                                            onClick={!pdfReady ? () => copy(c.verify_url) : null}
                                            title={c.title}
                                            muted={c.revoked}
                                            statusDot={c.revoked ? 'destructive' : 'success'}
                                            metaParts={[
                                                c.revoked ? __('Revoked certificate') : __('Valid certificate'),
                                                c.kind === 'course' && c.version_number ? `v${c.version_number}` : null,
                                                finishedOn(c),
                                            ].filter(Boolean)}
                                            bottomRightPill={!c.revoked && pdfReady ? 'PDF' : null}
                                            titleClamp={2}
                                            artwork={(
                                                <div className="relative flex size-full items-center justify-center overflow-hidden bg-[var(--ds-tint-yellow-tile)] p-4">
                                                    <div
                                                        className="relative flex size-full flex-col items-center justify-between rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] px-4 py-3 text-center"
                                                        style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
                                                    >
                                                        <span className="inline-flex items-center gap-1 text-[12px] font-semibold uppercase tracking-[0.12em] text-[var(--ds-tint-yellow-fg)]">
                                                            <Award className="size-3" aria-hidden />
                                                            {`${c.kind === 'path' ? __('Path') : __('Course')}${c.kind === 'course' && c.version_number ? ` · v${c.version_number}` : ''}`}
                                                        </span>
                                                        <p
                                                            style={{ fontFamily: 'var(--font-editorial)' }}
                                                            className="line-clamp-2 text-[13px] font-semibold leading-snug text-[var(--ds-text-primary)]"
                                                        >
                                                            {c.title}
                                                        </p>
                                                        <span className="font-mono text-[12px] tracking-wider text-[var(--ds-text-muted)]">
                                                            {c.code}
                                                        </span>
                                                    </div>
                                                </div>
                                            )}
                                            actions={!c.revoked ? (
                                                <DropdownMenu>
                                                    <DropdownMenuTrigger asChild>
                                                        <IconButton size="xs" label={__('Actions')} className="bg-[var(--ds-surface-2)] hover:bg-[var(--ds-fill-ghost-hover)]">
                                                            <MoreHorizontal />
                                                        </IconButton>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent align="end" className="w-auto min-w-[13.5rem]">
                                                        {pdfReady && (
                                                            <DropdownMenuItem asChild className="whitespace-nowrap">
                                                                <a href={pdfHref} target="_blank" rel="noreferrer">
                                                                    <FileDown /><span>{__('Open the PDF')}</span>
                                                                </a>
                                                            </DropdownMenuItem>
                                                        )}
                                                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => copy(c.verify_url)}>
                                                            <Copy /><span>{__('Copy the check link')}</span>
                                                        </DropdownMenuItem>
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                            ) : null}
                                        />
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

/** The A4 page in landscape, as the worker prints it, made smaller to fit its box. */
function Preview({ src }) {
    const box = useRef(null);
    const [scale, setScale] = useState(0.5);
    useLayoutEffect(() => {
        const el = box.current;
        if (!el) {
            return undefined;
        }
        const fit = () => setScale(el.clientWidth / 1123);
        fit();
        const observer = new ResizeObserver(fit);
        observer.observe(el);
        return () => observer.disconnect();
    }, []);
    return (
        <div
            ref={box}
            className="relative aspect-[297/210] w-full overflow-hidden rounded-lg bg-[var(--ds-surface-2)]"
            style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
            data-testid="certificate-preview"
        >
            <iframe
                title={__('Preview of the certificate')}
                src={src}
                className="pointer-events-none absolute left-0 top-0 origin-top-left border-0"
                style={{ width: 1123, height: 794, transform: `scale(${scale})` }}
                tabIndex={-1}
            />
        </div>
    );
}

/** The template of the company: the title, the sentence, who signs; the preview follows what is typed. */
function Template({ base, saved, defaults, onSaved }) {
    const [form, setForm] = useState(saved);
    const [shown, setShown] = useState(saved);
    const [kind, setKind] = useState('course');
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        const timer = setTimeout(() => setShown(form), 400);
        return () => clearTimeout(timer);
    }, [form]);
    const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }));
    const save = async () => {
        setBusy(true);
        try {
            const r = await api('PUT', `${base}/certificates/template`, form);
            setForm(r.data.template);
            onSaved();
            toast.success(__('Template saved. The certificates already delivered keep theirs.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    const src = `${base}/certificates/preview?${new URLSearchParams({ ...shown, kind })}`;

    return (
        <Card className="p-5 sm:p-6" data-testid="certificate-template">
            <h2 className="text-lg font-semibold">{__('The template')}</h2>
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('The logo and the colours come from the style of the company. A certificate keeps the template of the day it is delivered.')}</p>
            <div className="mt-5 grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,440px)]">
                <div className="grid content-start gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="cert-title">{__('Title')}</Label>
                        <Input id="cert-title" value={form.title} maxLength={120} onChange={set('title')} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="cert-sentence">{__('Sentence before the course')}</Label>
                        <Input id="cert-sentence" value={form.sentence} maxLength={255} onChange={set('sentence')} />
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="cert-signer">{__('Who signs')}</Label>
                            <Input id="cert-signer" value={form.signer_name} maxLength={120} placeholder={__('Optional')} onChange={set('signer_name')} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cert-role">{__('Their role')}</Label>
                            <Input id="cert-role" value={form.signer_role} maxLength={120} placeholder={__('Optional')} onChange={set('signer_role')} />
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button busy={busy} onClick={save}>{__('Save the template')}</Button>
                        <Button variant="ghost" onClick={() => setForm(defaults)}>
                            {document.documentElement.lang?.startsWith('en') ? 'Default text' : 'Texte par défaut'}
                        </Button>
                    </div>
                </div>
                <div className="grid w-full max-w-[440px] content-start gap-2.5 lg:justify-self-end">
                    <div className="inline-flex h-9 items-center justify-self-start rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-0.5 text-sm" role="group" aria-label={__('Preview')}>
                        {[['course', __('For a course')], ['path', __('For a path')]].map(([key, text]) => (
                            <button
                                key={key}
                                type="button"
                                aria-pressed={kind === key}
                                onClick={() => setKind(key)}
                                className={kind === key
                                    ? 'hit h-8 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-2)] px-3.5 font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]'
                                    : 'h-8 rounded-[var(--ds-radius-xs)] px-3.5 text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]'}
                            >
                                {text}
                            </button>
                        ))}
                    </div>
                    <Preview src={src} />
                </div>
            </div>
        </Card>
    );
}

/** Revoke: the reason is asked, and kept with who revoked and when. */
function RevokeDialog({ certificate, base, onClose, onDone }) {
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const revoke = async () => {
        setBusy(true);
        try {
            await api('POST', `${base}/certificates/${certificate.id}/revoke`, { reason });
            onDone();
            toast.success(__('Certificate revoked. The public page now says so.'));
            onClose();
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent title={__('Revoke this certificate?')} description={`${certificate.name} · ${certificate.title}`}>
                <div className="grid gap-2">
                    <Label htmlFor="revoke-reason">{__('Why')}</Label>
                    <Textarea id="revoke-reason" value={reason} rows={3} maxLength={500} onChange={(e) => setReason(e.target.value)} autoFocus />
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('The public page will say it is revoked. You can restore it later.')}</p>
                </div>
                <div className="mt-5 flex justify-end gap-2">
                    <Button variant="ghost" onClick={onClose}>{__('Cancel')}</Button>
                    <Button variant="destructive" busy={busy} disabled={reason.trim() === ''} onClick={revoke}>{__('Revoke')}</Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

export function CompanyCertificatesPanel({ data, error, loading, reload, base }) {
    const [revoking, setRevoking] = useState(null);
    const [query, setQuery] = useState('');
    const [kindFilter, setKindFilter] = useState('all');
    const [statusFilter, setStatusFilter] = useState('all');
    const rows = data?.data?.certificates ?? [];
    usePrinting(rows, reload);

    const suggestions = useMemo(() => buildCertificateSuggestions(rows, query, { includeLearners: true }), [rows, query]);
    const filtered = useMemo(
        () => rows.filter((c) => matchesCertificate(c, query, kindFilter, statusFilter)),
        [rows, query, kindFilter, statusFilter],
    );
    const isFiltered = query.trim() !== '' || kindFilter !== 'all' || statusFilter !== 'all';

    const resetFilters = () => {
        setQuery('');
        setKindFilter('all');
        setStatusFilter('all');
    };

    const handleSelectSuggestion = (item) => {
        setQuery(item.value ?? item.label);
        if (item.itemKind && kindFilter !== 'all' && kindFilter !== item.itemKind) {
            setKindFilter('all');
        }
        if (item.certificate) {
            if (kindFilter !== 'all' && kindFilter !== item.certificate.kind) {
                setKindFilter('all');
            }
            if ((statusFilter === 'valid' && item.certificate.revoked) || (statusFilter === 'revoked' && !item.certificate.revoked)) {
                setStatusFilter('all');
            }
        }
    };

    const restore = async (c) => {
        try {
            await api('POST', `${base}/certificates/${c.id}/restore`, {});
            reload();
            toast.success(__('Certificate restored.'));
        } catch (e) {
            toast.error(humanError(e));
        }
    };

    return (
        <>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <div className="grid gap-6">
                    <Template base={base} saved={data.data.template} defaults={data.data.defaults} onSaved={reload} />
                    <section className="grid gap-3">
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <h2 className="text-lg font-semibold">
                                {__('Delivered certificates')}{' '}
                                <span className="font-normal text-[var(--ds-text-muted)]">
                                    {isFiltered ? `(${filtered.length} / ${rows.length})` : `(${rows.length})`}
                                </span>
                            </h2>
                            {isFiltered && (
                                <button
                                    type="button"
                                    onClick={resetFilters}
                                    className="rounded-sm text-xs font-medium text-[var(--ds-brand)] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                                >
                                    {__('Reset filters')}
                                </button>
                            )}
                        </div>
                        {rows.length === 0
                            ? <EmptyState icon={Award} title={__('No certificate yet')} action={<NextStep to="/app/tracking" variant="outline">Voir le suivi</NextStep>}>{__('The first one comes when someone finishes a course.')}</EmptyState>
                            : (
                                <>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <SearchWithSuggestions
                                            className="min-w-60 flex-1"
                                            value={query}
                                            onChange={setQuery}
                                            onSelect={handleSelectSuggestion}
                                            suggestions={suggestions}
                                            placeholder={__('Search by learner, course, path or code…')}
                                            ariaLabel={__('Search certificates')}
                                            emptyText={__('No suggestion matches your search.')}
                                            testId="company-certificates-search"
                                        />
                                        <Select
                                            className="w-full sm:w-40"
                                            aria-label={__('Type')}
                                            value={kindFilter}
                                            onValueChange={setKindFilter}
                                            options={[
                                                { value: 'all', label: __('All types') },
                                                { value: 'course', label: __('Courses') },
                                                { value: 'path', label: __('Paths') },
                                            ]}
                                        />
                                        <Select
                                            className="w-full sm:w-40"
                                            aria-label={__('Status')}
                                            value={statusFilter}
                                            onValueChange={setStatusFilter}
                                            options={[
                                                { value: 'all', label: __('All statuses') },
                                                { value: 'valid', label: __('Valid certificates') },
                                                { value: 'revoked', label: __('Revoked certificates') },
                                            ]}
                                        />
                                    </div>
                                    {filtered.length === 0 ? (
                                        <Card className="flex flex-col items-center gap-3 px-6 py-10 text-center">
                                            <span className="grid size-10 place-items-center rounded-full bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-muted)]">
                                                <Search className="size-4" aria-hidden />
                                            </span>
                                            <p className="text-sm text-[var(--ds-text-secondary)]">{__('No certificate matches your search.')}</p>
                                            <Button type="button" variant="outline" size="sm" onClick={resetFilters}>
                                                {__('Reset filters')}
                                            </Button>
                                        </Card>
                                    ) : (
                                        <ul className="grid divide-y divide-[var(--ds-border-divider)] rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)]" data-testid="company-certificates">
                                            {filtered.map((c) => (
                                                <li key={c.id} className="grid gap-2 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                                                    <div className="min-w-0">
                                                        <p className="break-words text-sm">
                                                            <span className="font-medium">{c.name}</span>
                                                            <span className="text-[var(--ds-text-muted)]"> · {c.kind === 'path' ? __('Path') : __('Course')} · </span>
                                                            <span className="text-[var(--ds-text-secondary)]">{c.title}</span>
                                                        </p>
                                                        <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">
                                                            {finishedOn(c)}{c.kind === 'course' && c.version_number ? ` · v${c.version_number}` : ''} · <span className="font-mono">{c.code}</span>
                                                        </p>
                                                        {c.revoked && (
                                                            <p className="mt-1 break-words text-xs text-[var(--ds-danger)]">
                                                                {__('Revoked by :name on :date: :reason', { name: c.revoked_by, date: dateOf(c.revoked_at), reason: c.revoked_reason })}
                                                            </p>
                                                        )}
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                                                        <State certificate={c} />
                                                        <PdfLink certificate={c} base={base} />
                                                        <a className={badgeLink} href={c.verify_url} target="_blank" rel="noreferrer"><ExternalLink className="size-3.5" />{__('Public page')}</a>
                                                        {c.revoked
                                                            ? <button type="button" className={badgeLink} onClick={() => restore(c)}><RotateCcw className="size-3.5" />{__('Restore the certificate')}</button>
                                                            : <button type="button" className={cn(badgeLink, 'text-[var(--ds-danger)]')} onClick={() => setRevoking(c)}><ShieldX className="size-3.5" />{__('Revoke')}</button>}
                                                    </div>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </>
                            )}
                    </section>
                </div>
            )}
            {revoking && <RevokeDialog certificate={revoking} base={base} onClose={() => setRevoking(null)} onDone={reload} />}
        </>
    );
}

/** The certificates of the company (lot 6, palier 4, PR 5): the template, every certificate, revoke and restore. */
export function CompanyCertificates() {
    const { role, workspace } = useSession();
    const allowed = canManage(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/certificates`) : null), `${workspace.id}:${allowed ? '1' : '0'}`);

    if (!allowed) {
        return <><PageHeader title={__('Certificates')} /><Forbidden /></>;
    }

    return (
        <>
            <PageHeader title={__('Certificates')} description={__('Delivered by themselves when a course or a path is finished. Your template, and every certificate delivered.')} />
            <CompanyCertificatesPanel data={data} error={error} loading={loading} reload={reload} base={base} />
        </>
    );
}
