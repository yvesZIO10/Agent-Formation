import { lazy, Suspense, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconBook as BookOpen, IconCheck as Check, IconPencil as Pencil, IconDeviceFloppy as Save, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { markdownToHtml } from '../../base/markdown';
import { __ } from '../../base/translate';
import { api, cn, creditsText, humanError } from '../lib';
import { VideoProgressCard } from '../media/VideoProgressCard';
import { Button } from '../ui/button';

// The block editor of the documents of the canvas: a scenario is modified as they are.
const DocumentEditor = lazy(() => import('./Canvas.jsx').then((m) => ({ default: m.DocumentEditor })));

/**
 * A film of the film studio, not finished yet: its place in the queue, what the studio is doing, its scenario to
 * read, and the two decisions of its creator. Validating starts hours of work and real money: a button, with what it
 * commits written above it. Cancelling loses what was made: two clicks.
 */
export function FilmMaking({ film, progress, workspace, mediaId, onChanged, credits = null, estimate = null, footer = null }) {
    const [busy, setBusy] = useState(null);
    const [sure, setSure] = useState(false);
    const [editing, setEditing] = useState(false);
    // What the creator typed, not saved yet; null until they change something.
    const [draft, setDraft] = useState(null);
    const top = useRef(null);
    const links = useRef(new Map());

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
    const reading = progress.state === 'review';

    return (
        <div ref={top} className="grid gap-3" data-testid="canvas-film-making">
            {/* The same card as in the thread: same step, same figure, same words. */}
            <VideoProgressCard
                progress={progress}
                hint={sure ? 'Ce qui a été fabriqué sera perdu.' : reading ? 'Modifiez-le ici, ou demandez un changement dans le fil.' : progress.hint}
                testId="film-progress"
                className="max-w-full"
                action={sure ? (
                    <span className="flex flex-wrap justify-end gap-1.5">
                        <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => setSure(false)}>Garder le film</Button>
                        <Button variant="danger" size="sm" busy={busy === 'cancel'} disabled={busy !== null} onClick={() => decide('cancel')} data-testid="film-cancel-confirm">
                            Confirmer l&apos;annulation
                        </Button>
                    </span>
                ) : (
                    <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => setSure(true)} data-testid="film-cancel">
                        <X stroke={1.5} />Annuler ce film
                    </Button>
                )}
            />

            {/* Only what the studio finished is debited: the passage under way is said to come, never counted. */}
            {(credits != null || !review) && (
                <p className="px-1 text-[13px] text-[var(--ds-text-secondary)]" data-testid="film-credits">
                    {credits != null && <>Déjà débité pour ce film : <span className="font-medium tabular-nums text-[var(--ds-text-primary)]">{creditsText(credits)}</span>. </>}
                    {!review && (film.stage === 'plan' ? 'Le scénario sera débité quand il sera prêt.' : 'La fabrication sera débitée une fois le film terminé.')}
                </p>
            )}
            {/* The words of the scenario, while its pictures are drawn: only to read, the version before them is gone. */}
            {film.draft && (
                <section className="grid gap-3 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-5" data-testid="film-draft">
                    <h2 className="text-sm font-semibold text-[var(--ds-text-primary)]">
                        {style ? 'Le style, en mots' : 'Le scénario'}
                        <span className="font-normal text-[var(--ds-text-muted)]"> · images à venir</span>
                    </h2>
                    <div
                        className="prose-thread min-w-0 break-words text-sm"
                        // The Markdown is sanitised by markdownToHtml, as in a text lesson.
                        // eslint-disable-next-line react/no-danger
                        dangerouslySetInnerHTML={{ __html: markdownToHtml(film.draft.text, false, '', { localImages: true }) }}
                    />
                </section>
            )}
            {film.plan && !film.draft && (
                <section className="grid gap-3 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-5" data-testid="film-plan">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="mr-auto text-sm font-semibold text-[var(--ds-text-primary)]">
                            {style ? (review ? 'Le style à valider' : 'Le style validé') : review ? 'Le scénario à valider' : 'Le scénario validé'}
                            {film.plan.version > 1 && <span className="font-normal text-[var(--ds-text-muted)]"> · version {film.plan.version}</span>}
                        </h2>
                        {review && editing && <span className="text-xs text-[var(--ds-text-muted)]">{draft === null ? __('No change yet.') : __('Changes not saved.')}</span>}
                        {review && (
                            // The same switch as on a document of the canvas: read first, « Modify » opens the editor.
                            <div className="inline-flex h-7 items-center gap-0.5 rounded-lg bg-[var(--ds-fill-ghost-hover)]/80 p-0.5 text-xs font-medium" role="group" aria-label={__('Display')}>
                                {[[false, BookOpen, __('Reading'), 'film-plan-read'], [true, Pencil, __('Modify'), 'film-plan-edit']].map(([key, ModeIcon, label, testId]) => (
                                    <button
                                        key={testId}
                                        type="button"
                                        aria-pressed={editing === key}
                                        disabled={busy !== null}
                                        onClick={() => (key ? setEditing(true) : read())}
                                        data-testid={testId}
                                        className={cn(
                                            'inline-flex hit h-6 items-center gap-1.5 rounded-md px-2.5 transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-40 [&_svg]:size-3.5',
                                            editing === key ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)] ring-1 ring-[var(--ds-border-divider)]/70' : 'text-[var(--ds-text-secondary)] enabled:hover:text-[var(--ds-text-primary)]',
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
                    {film.plan.images.length > 0 && !style && (
                        <p className="text-[13px] text-[var(--ds-text-secondary)]" data-testid="film-plan-images-hint">
                            {review
                                ? 'Un aperçu du style : voici à quoi ressembleront les personnages, le décor et les couleurs. Ce ne sont que quelques exemples, pas toutes les scènes. Si un détail ne va pas, demandez le changement dans le chat avant de valider.'
                                : 'L’aperçu du style que vous avez validé : le film garde ces personnages, ce décor et ces couleurs.'}
                        </p>
                    )}
                    {film.plan.images.length > 0 && (
                        <div className={cn('grid gap-2', film.plan.images.length > 1 ? 'sm:grid-cols-2' : '')}>
                            {film.plan.images.map((url, i) => {
                                // Each refresh signs the same picture anew: keep the first link, or the picture reloads.
                                const path = url.split('?')[0];
                                const src = links.current.get(path) || links.current.set(path, url).get(path);
                                return <img key={path} src={src} alt={`Image du style ${i + 1}`} className="w-full rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] object-contain" />;
                            })}
                        </div>
                    )}
                    {review && editing ? (
                        <div className="flex h-[62dvh] min-h-[320px] flex-col overflow-hidden rounded-xl border border-[var(--ds-border-divider)]" data-testid="film-plan-editor">
                            <Suspense fallback={<p className="p-4 text-sm text-[var(--ds-text-muted)]">{__('Loading…')}</p>}>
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
                <div className="flex flex-wrap items-center justify-end gap-x-3 gap-y-1.5 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-5 py-2">
                    {/* What the click commits, in a few words beside it: hours of work, and it can still be cancelled. */}
                    <p className="mr-auto text-xs text-[var(--ds-text-muted)]" data-testid="film-validate-warning">
                        {style ? 'Lance un court film de démonstration dans ce style.' : 'De quelques minutes à plusieurs heures selon le style, annulable.'}
                        {estimate && (
                            <span className={cn('block tabular-nums', estimate.sufficient ? '' : 'font-medium text-[var(--ds-text-primary)]')} data-testid="film-estimate">
                                Fabrication{film.quality ? ` en qualité ${film.quality === 'advanced' ? 'Avancé' : 'Standard'}` : ''} : environ {creditsText(estimate.estimated_credits)}. Solde : {creditsText(estimate.available_credits)}{estimate.sufficient ? '.' : ', il pourrait ne pas suffire.'}
                            </span>
                        )}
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
        <div className="mb-4 flex flex-wrap items-center gap-3 rounded-2xl border border-[var(--ds-brand)]/25 bg-[var(--ds-surface-1)] p-4" data-testid="film-style-offer">
            <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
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
