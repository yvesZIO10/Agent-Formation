import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconBook as BookOpen, IconCheck as Check, IconMovie as Clapperboard, IconHourglass as Hourglass, IconPencil as Pencil, IconDeviceFloppy as Save, IconFileDescription as ScrollText, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { markdownToHtml } from '../../base/markdown';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';

// The block editor of the documents of the canvas: a scenario is modified as they are.
const DocumentEditor = lazy(() => import('./Canvas.jsx').then((m) => ({ default: m.DocumentEditor })));

/** What the film studio says it is doing (FilmJobs::STEPS), in the creator's words. */
const STEP_LABELS = {
    plan: 'Scénario',
    voix: 'Voix',
    dessin: 'Dessin',
    controle: 'Contrôle des images',
    rendu: 'Rendu',
    son: 'Musique et mixage',
    verification: 'Vérification',
    livraison: 'Livraison',
};

function since(startedAt, now) {
    const minutes = Math.max(0, Math.floor((now - startedAt * 1000) / 60000));
    if (minutes < 1) {
        return "à l'instant";
    }
    return minutes < 60 ? `depuis ${minutes} min` : `depuis ${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`;
}

/**
 * A film of the film studio, not finished yet: its place in the queue, what the studio is doing, its scenario to
 * read, and the two decisions of its creator. Validating starts hours of work and real money: a button, with what it
 * commits written above it. Cancelling loses what was made: two clicks.
 */
export function FilmMaking({ film, workspace, mediaId, onChanged, footer = null }) {
    const [busy, setBusy] = useState(null);
    const [sure, setSure] = useState(false);
    const [editing, setEditing] = useState(false);
    // What the creator typed, not saved yet; null until they change something.
    const [draft, setDraft] = useState(null);
    const [now, setNow] = useState(() => Date.now());
    const top = useRef(null);
    const links = useRef(new Map());
    useEffect(() => {
        const timer = setInterval(() => setNow(Date.now()), 30000);
        return () => clearInterval(timer);
    }, []);

    const decide = async (decision) => {
        setBusy(decision);
        try {
            const answer = await api('POST', `/api/workspaces/${workspace.id}/media/${mediaId}/film/${decision}`);
            onChanged?.(answer.data);
            // The decision was taken at the foot of a long scenario: what it started is said, and shown, at the top.
            toast.success(decision === 'validate' ? "Scénario validé : l'atelier fabrique le film." : 'Film annulé.');
            top.current?.scrollIntoView({ block: 'start', behavior: 'smooth' });
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(null);
            setSure(false);
        }
    };

    const saveScenario = async () => {
        setBusy('scenario');
        try {
            const answer = await api('POST', `/api/workspaces/${workspace.id}/media/${mediaId}/film/scenario`, { text: draft });
            onChanged?.(answer.data);
            setEditing(false);
            setDraft(null);
            toast.success("Scénario enregistré : l'atelier suivra votre texte.");
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(null);
        }
    };
    const read = () => {
        setEditing(false);
        setDraft(null);
    };

    const review = film.stage === 'review';
    // A style of its own the company is making: what is read first is the style, and the film is its short demo.
    const style = film.new_style || null;
    const scenario = film.stage === 'plan';
    const waiting = !review && !film.working;
    const Icon = review ? ScrollText : waiting ? Hourglass : Clapperboard;
    const title = review
        ? (style ? `Style « ${style} » prêt à être vu.` : 'Scénario prêt à relire.')
        : waiting && film.ahead > 0
            ? `En file d'attente : ${film.ahead} ${film.ahead > 1 ? 'demandes passent' : 'demande passe'} avant la vôtre.`
            : waiting
                ? "L'atelier prend votre demande dans un instant."
                : scenario
                    ? (style ? `L'atelier dessine le style « ${style} ».` : "L'atelier écrit le scénario du film.")
                    : (style ? `L'atelier fabrique le film de démonstration du style « ${style} ».` : "L'atelier fabrique le film.");
    const hint = review
        ? 'Modifiez-le ici, ou demandez un changement dans le fil.'
        : scenario
            ? 'Quelques minutes. Vous le relirez avant toute fabrication.'
            : 'De une à plusieurs heures. Vous pouvez fermer cette page : le fil vous préviendra.';
    const current = film.progress?.step;
    const steps = (film.steps || []).filter((s) => (scenario ? s === 'plan' || s === 'dessin' || s === 'controle' : s !== 'plan'));

    return (
        <div ref={top} className="grid gap-3" data-testid="canvas-film-making">
            {/* One discreet line, as the status of an artifact: the scenario below is what is read. */}
            <div className="grid gap-2 rounded-xl border border-hairline bg-surface-2/45 py-1.5 pl-2.5 pr-1.5" role="status" aria-live="polite">
                <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                    <span className="relative grid size-7 shrink-0 place-items-center rounded-full bg-surface text-primary ring-1 ring-hairline">
                        {film.working && <span className="absolute inset-0 animate-ping rounded-full bg-primary/15 motion-reduce:hidden" aria-hidden />}
                        <Icon className="relative size-3.5" />
                    </span>
                    <p className="min-w-0 flex-1 text-sm leading-snug">
                        <span className="font-medium text-label-1" data-testid="film-state">{title}</span>{' '}
                        <span className="text-xs text-label-3">{sure ? 'Ce qui a été fabriqué sera perdu.' : hint}</span>
                    </p>
                    {sure ? (
                        <>
                            <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => setSure(false)}>Garder le film</Button>
                            <Button variant="outline" size="sm" busy={busy === 'cancel'} disabled={busy !== null} onClick={() => decide('cancel')} data-testid="film-cancel-confirm">
                                <X />Confirmer l&apos;annulation
                            </Button>
                        </>
                    ) : (
                        <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => setSure(true)} data-testid="film-cancel">
                            <X />Annuler ce film
                        </Button>
                    )}
                </div>

                {film.working && (
                    <div className="grid gap-1.5 pb-1 pl-[38px] pr-1" data-testid="film-progress">
                        <ul className="flex flex-wrap gap-1">
                            {steps.map((step) => (
                                <li
                                    key={step}
                                    aria-current={step === current ? 'step' : undefined}
                                    className={cn(
                                        'rounded-md px-2 py-0.5 text-xs transition-colors duration-300',
                                        step === current ? 'bg-surface font-medium text-label-1 shadow-2xs ring-1 ring-hairline' : 'text-label-3',
                                    )}
                                >
                                    {STEP_LABELS[step] || step}
                                </li>
                            ))}
                        </ul>
                        <p className="text-xs text-label-2">
                            {film.progress?.detail || "L'atelier n'a pas encore dit où il en est."}
                            {film.started_at && <span className="text-label-3"> · En cours {since(film.started_at, now)}</span>}
                        </p>
                    </div>
                )}
            </div>

            {film.plan && (
                <section className="grid gap-3 rounded-2xl border border-hairline bg-surface p-5" data-testid="film-plan">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="mr-auto text-sm font-semibold text-label-1">
                            {style ? (review ? 'Le style à valider' : 'Le style validé') : review ? 'Le scénario à valider' : 'Le scénario validé'}
                            {film.plan.version > 1 && <span className="font-normal text-label-3"> · version {film.plan.version}</span>}
                        </h2>
                        {review && editing && <span className="text-xs text-label-3">{draft === null ? __('No change yet.') : __('Changes not saved.')}</span>}
                        {review && (
                            // The same switch as on a document of the canvas: read first, « Modify » opens the editor.
                            <div className="inline-flex h-7 items-center gap-0.5 rounded-lg bg-fill-1/80 p-0.5 text-xs font-medium" role="group" aria-label={__('Display')}>
                                {[[false, BookOpen, __('Reading'), 'film-plan-read'], [true, Pencil, __('Modify'), 'film-plan-edit']].map(([key, ModeIcon, label, testId]) => (
                                    <button
                                        key={testId}
                                        type="button"
                                        aria-pressed={editing === key}
                                        disabled={busy !== null}
                                        onClick={() => (key ? setEditing(true) : read())}
                                        data-testid={testId}
                                        className={cn(
                                            'inline-flex h-6 items-center gap-1.5 rounded-md px-2.5 transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-40 [&_svg]:size-3.5',
                                            editing === key ? 'bg-surface text-label-1 shadow-[0_1px_2px_rgba(17,17,19,0.06)] ring-1 ring-hairline/70' : 'text-label-2 enabled:hover:text-label-1',
                                        )}
                                    >
                                        <ModeIcon />{label}
                                    </button>
                                ))}
                            </div>
                        )}
                        {review && editing && (
                            <Button size="sm" busy={busy === 'scenario'} disabled={busy !== null || draft === null || draft.trim() === ''} onClick={saveScenario} data-testid="film-plan-save">
                                <Save />{__('Save')}
                            </Button>
                        )}
                    </div>
                    {film.plan.images.length > 0 && (
                        <div className={cn('grid gap-2', film.plan.images.length > 1 ? 'sm:grid-cols-2' : '')}>
                            {film.plan.images.map((url, i) => {
                                // Each refresh signs the same picture anew: keep the first link, or the picture reloads.
                                const path = url.split('?')[0];
                                const src = links.current.get(path) || links.current.set(path, url).get(path);
                                return <img key={path} src={src} alt={`Image du style ${i + 1}`} className="w-full rounded-xl border border-hairline bg-fill-1 object-contain" />;
                            })}
                        </div>
                    )}
                    {review && editing ? (
                        <div className="flex h-[62dvh] min-h-[320px] flex-col overflow-hidden rounded-xl border border-hairline" data-testid="film-plan-editor">
                            <Suspense fallback={<p className="p-4 text-sm text-label-3">{__('Loading…')}</p>}>
                                <DocumentEditor key={film.plan.version} content={film.plan.text} onChange={setDraft} />
                            </Suspense>
                        </div>
                    ) : (
                        <div
                            className="prose-thread min-w-0 break-words text-sm"
                            // The Markdown is sanitised by markdownToHtml, as in a text lesson.
                            // eslint-disable-next-line react/no-danger
                            dangerouslySetInnerHTML={{ __html: markdownToHtml(film.plan.text, false, '', { localImages: true }) }}
                        />
                    )}
                </section>
            )}
            {/* The decision is the foot of the canvas: always in view, never over the text being read. */}
            {film.plan && review && !editing && footer && createPortal(
                <div className="flex flex-wrap items-center justify-end gap-x-3 gap-y-1.5 border-t border-hairline bg-surface px-5 py-2">
                    {/* What the click commits, in a few words beside it: hours of work, and it can still be cancelled. */}
                    <p className="mr-auto text-xs text-label-3" data-testid="film-validate-warning">
                        {style ? 'Lance un court film de démonstration dans ce style.' : 'Fabrication de une à plusieurs heures, annulable.'}
                    </p>
                    <Button size="sm" busy={busy === 'validate'} disabled={busy !== null} onClick={() => decide('validate')} data-testid="film-validate">
                        <Check />{style ? 'Valider et lancer le film de démonstration' : 'Valider et lancer la fabrication'}
                    </Button>
                </div>,
                footer,
            )}
        </div>
    );
}

/**
 * Above the player of a finished demo film: the style it shows is kept for the company, or not. Kept, it joins the
 * gallery of film styles and the chat can make films in it.
 */
export function FilmStyleOffer({ style, workspace, mediaId, onChanged }) {
    const [busy, setBusy] = useState(null);
    const decide = async (decision) => {
        setBusy(decision);
        try {
            const answer = await api('POST', `/api/workspaces/${workspace.id}/media/${mediaId}/film/${decision}`);
            onChanged?.(answer.data);
            toast.success(decision === 'keep-style' ? `Le style « ${style.name} » est gardé : il est dans vos styles de film.` : 'Le style est retiré de vos styles de film.');
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(null);
        }
    };
    return (
        <div className="mb-4 flex flex-wrap items-center gap-3 rounded-2xl border border-primary/25 bg-surface p-4" data-testid="film-style-offer">
            <p className="min-w-0 flex-1 text-sm text-label-1">
                {style.kept
                    ? <>Ce film montre votre style <strong>« {style.name} »</strong>, gardé dans vos styles de film.</>
                    : <>Ce film montre le style <strong>« {style.name} »</strong>. Gardez-le pour faire d&apos;autres films dans ce style.</>}
            </p>
            {style.kept ? (
                <Button variant="outline" size="sm" busy={busy === 'drop-style'} disabled={busy !== null} onClick={() => decide('drop-style')} data-testid="film-style-drop">
                    <X />Ne plus le garder
                </Button>
            ) : (
                <Button size="sm" busy={busy === 'keep-style'} disabled={busy !== null} onClick={() => decide('keep-style')} data-testid="film-style-keep">
                    <Check />Garder ce style
                </Button>
            )}
        </div>
    );
}
