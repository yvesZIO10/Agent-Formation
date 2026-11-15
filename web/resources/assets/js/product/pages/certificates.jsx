import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Award, Copy, ExternalLink, FileDown, RotateCcw, ShieldCheck, ShieldX } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Forbidden, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, cn, dateOf, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, badgeLink, Card } from '../ui/misc';

/** « Terminée » for a course, « Terminé » for a path. */
const finishedOn = (c) => (c.kind === 'path' ? __('Path finished on :date', { date: day(c.completed_on) }) : __('Finished on :date', { date: day(c.completed_on) }));

const day = (d) => new Date(`${d}T12:00:00`).toLocaleDateString(document.documentElement.lang, { dateStyle: 'long' });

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
        return <span className="text-xs text-label-3">{__('The PDF is being prepared…')}</span>;
    }
    if (certificate.pdf === 'failed') {
        return <span className="text-xs text-destructive">{__('The PDF could not be made.')}</span>;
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
    usePrinting(rows, reload);

    return (
        <>
            <PageHeader title={__('My certificates')} description={__('One for each course you finish and each path you complete. Anyone can check one with its code.')} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && rows.length === 0 && (
                <EmptyState icon={Award} title={__('No certificate yet')}>
                    {__('Finish a course or a path: its certificate comes here.')}
                </EmptyState>
            )}
            {rows.length > 0 && (
                <ul className="grid gap-4 xl:grid-cols-2" data-testid="my-certificates">
                    {rows.map((c) => (
                        <li key={c.id}>
                            <Card className={cn('grid h-full gap-4 p-5', c.revoked && 'opacity-80')}>
                                <div className="flex items-start gap-3">
                                    <span className="grid size-10 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"><Award className="size-5" /></span>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-xs text-label-3">{c.kind === 'path' ? __('Path') : __('Course')}</p>
                                        <h2 className="break-words font-semibold">{c.title}</h2>
                                        <p className="mt-0.5 text-sm text-label-2">{finishedOn(c)}</p>
                                    </div>
                                    <State certificate={c} />
                                </div>
                                {c.revoked
                                    ? <p className="text-sm text-label-2">{__('This certificate was revoked by your company. Ask it why.')}</p>
                                    : (
                                        <div className="flex flex-wrap items-center gap-2 border-t border-hairline pt-4">
                                            <span className="mr-auto font-mono text-sm tracking-wide text-label-1">{c.code}</span>
                                            <PdfLink certificate={c} base={base} />
                                            <button type="button" className={badgeLink} onClick={() => copy(c.verify_url)}>
                                                <Copy className="size-3.5" />{__('Copy the check link')}
                                            </button>
                                        </div>
                                    )}
                            </Card>
                        </li>
                    ))}
                </ul>
            )}
        </>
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
        <div ref={box} className="relative aspect-[297/210] w-full overflow-hidden rounded-lg border border-stroke bg-white shadow-[0_1px_2px_rgba(0,0,0,0.06)]" data-testid="certificate-preview">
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
            <p className="mt-1 text-sm text-muted-foreground">{__('The logo and the colours come from the style of the company. A certificate keeps the template of the day it is delivered.')}</p>
            <div className="mt-5 grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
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
                        <Button variant="ghost" onClick={() => setForm(defaults)}>{__('Provided text')}</Button>
                    </div>
                </div>
                <div className="grid content-start gap-3">
                    <div className="inline-flex h-9 items-center justify-self-start rounded-full bg-fill-1 p-0.5 text-sm" role="group" aria-label={__('Preview')}>
                        {[['course', __('For a course')], ['path', __('For a path')]].map(([key, text]) => (
                            <button
                                key={key}
                                type="button"
                                aria-pressed={kind === key}
                                onClick={() => setKind(key)}
                                className={kind === key ? 'h-8 rounded-full bg-surface px-3.5 font-medium text-label-1 shadow-[0_1px_2px_rgba(0,0,0,0.08)]' : 'h-8 rounded-full px-3.5 text-label-2 hover:text-label-1'}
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
                    <p className="text-xs text-label-3">{__('The public page will say it is revoked. You can restore it later.')}</p>
                </div>
                <div className="mt-5 flex justify-end gap-2">
                    <Button variant="ghost" onClick={onClose}>{__('Cancel')}</Button>
                    <Button variant="destructive" busy={busy} disabled={reason.trim() === ''} onClick={revoke}>{__('Revoke')}</Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** The certificates of the company (lot 6, palier 4, PR 5): the template, every certificate, revoke and restore. */
export function CompanyCertificates() {
    const { role, workspace } = useSession();
    const allowed = canManage(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/certificates`) : null), workspace.id);
    const [revoking, setRevoking] = useState(null);
    const rows = data?.data?.certificates ?? [];
    usePrinting(rows, reload);

    if (!allowed) {
        return <><PageHeader title={__('Certificates')} /><Forbidden /></>;
    }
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
            <PageHeader title={__('Certificates')} description={__('Delivered by themselves when a course or a path is finished. Your template, and every certificate delivered.')} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <div className="grid gap-6">
                    <Template base={base} saved={data.data.template} defaults={data.data.defaults} onSaved={reload} />
                    <section className="grid gap-3">
                        <h2 className="text-lg font-semibold">{__('Delivered certificates')} <span className="font-normal text-label-3">({rows.length})</span></h2>
                        {rows.length === 0
                            ? <EmptyState icon={Award} title={__('No certificate yet')}>{__('The first one comes when someone finishes a course.')}</EmptyState>
                            : (
                                <ul className="grid divide-y divide-hairline rounded-lg border border-stroke bg-surface" data-testid="company-certificates">
                                    {rows.map((c) => (
                                        <li key={c.id} className="grid gap-2 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                                            <div className="min-w-0">
                                                <p className="break-words text-sm">
                                                    <span className="font-medium">{c.name}</span>
                                                    <span className="text-label-3"> · {c.kind === 'path' ? __('Path') : __('Course')} · </span>
                                                    <span className="text-label-2">{c.title}</span>
                                                </p>
                                                <p className="mt-0.5 text-xs text-label-3">
                                                    {finishedOn(c)} · <span className="font-mono">{c.code}</span>
                                                </p>
                                                {c.revoked && (
                                                    <p className="mt-1 break-words text-xs text-destructive">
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
                                                    : <button type="button" className={cn(badgeLink, 'text-destructive')} onClick={() => setRevoking(c)}><ShieldX className="size-3.5" />{__('Revoke')}</button>}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                    </section>
                </div>
            )}
            {revoking && <RevokeDialog certificate={revoking} base={base} onClose={() => setRevoking(null)} onDone={reload} />}
        </>
    );
}
