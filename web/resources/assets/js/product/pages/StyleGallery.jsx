import { lazy, Suspense, useRef, useState } from 'react';
import { IconCoins, IconMovie as Film, IconPlayerPlay, IconSparkles as Sparkles, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { ConfirmDialog, EmptyState, LoadError, Loading } from '../common';
import { ClickOutsidePopover } from '../components/ui';
import { api, cn, useResource } from '../lib';
import { ArtifactCard } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { SearchField } from '../ui/input';

const StylePreview = lazy(() => import('../visuals/style-motion/StylePreview'));

export const CREATE_STYLE_PROMPT = "Crée un style de film propre à mon entreprise. Je pars de [un style existant, ou d'une page blanche]. Voici le style que je veux : ";

const filmPrompt = (style, own) => (own
    ? `Fais un film dans notre style « ${style.name} » (style : ${style.slug}). Voici mon sujet : `
    : `Fais un film dans le style « ${style.name} » (style : ${style.slug}). Voici mon sujet : `);

/**
 * The styles a film can be made in: the one to create, those the company made and kept, then those of the library.
 * Each one is the card of the product (`ArtifactCard`), as in the Library and the courses: same cover, same title and
 * line under it, same actions on hover. A click writes the request, which the creator completes; `onPick` gets the
 * prompt and the style.
 */
function FilmStyleGrid({ styles, previews = null, company = [], query = '', limit = null, withCreate = false, onPick, onDelete = null, className }) {
    const [playing, setPlaying] = useState(null);
    const trigger = useRef(null);
    const close = () => {
        setPlaying(null);
        trigger.current?.focus({ preventScroll: true });
    };
    const q = query.trim().toLowerCase();
    const own = company.filter((s) => !q || `${s.name} entreprise`.toLowerCase().includes(q));
    const library = styles.filter((s) => !q || `${s.name} ${s.name_en} ${s.category}`.toLowerCase().includes(q));
    // The 3D styles take hours to make without a graphics card: after the others, never first.
    library.sort((a, b) => Number(a.category.startsWith('3D')) - Number(b.category.startsWith('3D')));
    const cards = [
        ...own.map((s) => ({ ...s, own: true, poster: s.poster_url, category: "Style de l'entreprise" })),
        ...library.map((s) => ({ ...s, own: false, poster: `/images/film-styles/${s.slug}.jpg?v=2` })),
    ];
    const shown = limit ? cards.slice(0, limit) : cards;
    if (shown.length === 0 && !(withCreate && !q)) {
        return <EmptyState icon={Film} title="Aucun style ne correspond">Essayez un autre mot-clé.</EmptyState>;
    }
    return (
        <>
            <ul className={cn('grid w-full min-w-0 grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3', className)} data-testid="film-style-grid">
                {withCreate && !q && (
                    <li>
                        <ArtifactCard
                            variant="media"
                            title="Créer mon style"
                            fallbackIcon={Sparkles}
                            fallbackSubtitle="Un style propre à votre entreprise"
                            metaParts={["À partir d'un style ou d'une page blanche"]}
                            onClick={() => onPick?.(CREATE_STYLE_PROMPT, null)}
                            testId="film-style-create"
                        />
                    </li>
                )}
                {shown.map((s) => (
                    <li key={`${s.own ? 'own' : 'lib'}-${s.slug}`}>
                        <ArtifactCard
                            variant="media"
                            title={s.name}
                            posterUrl={s.poster}
                            fallbackIcon={Film}
                            metaParts={[s.category]}
                            notice={previews && (
                                <Button variant="ghost" size="sm" data-testid={`film-preview-${s.slug}`}
                                    onClick={event => { trigger.current = event.currentTarget; setPlaying(s); }}>
                                    <IconPlayerPlay size={15} stroke={1.5} aria-hidden="true" />
                                    {Object.hasOwn(previews, s.slug) ? 'Voir un extrait de l’espace' : 'Voir l’animation'}
                                </Button>
                            )}
                            statusDot={s.own ? 'primary' : null}
                            hoverBadge="Faire un film dans ce style"
                            onClick={() => onPick?.(filmPrompt(s, s.own), s)}
                            testId={`film-style-${s.slug}`}
                            actions={s.own && onDelete ? (
                                <ConfirmDialog
                                    title={`Supprimer le style « ${s.name} » ?`}
                                    description="Il disparaît de vos styles de film et ne pourra plus servir à de nouveaux films. Les films déjà faits dans ce style restent."
                                    confirm="Supprimer le style"
                                    onConfirm={() => onDelete(s)}
                                    trigger={(
                                        <IconButton
                                            size="xs"
                                            label={`Supprimer le style ${s.name}`}
                                            data-testid={`film-style-delete-${s.slug}`}
                                            className="bg-[var(--ds-surface-1)]/90 shadow-[var(--ds-shadow-card-flat)] backdrop-blur-sm hover:bg-[var(--ds-surface-1)]"
                                        >
                                            <Trash2 />
                                        </IconButton>
                                    )}
                                />
                            ) : null}
                        />
                    </li>
                ))}
            </ul>
            {playing && (
                <Suspense fallback={<Loading />}>
                    <StylePreview style={playing} excerpt={previews[playing.slug]} onClose={close}
                        onChoose={() => {
                            close();
                            onPick?.(filmPrompt(playing, playing.own), playing);
                        }} />
                </Suspense>
            )}
        </>
    );
}

/** Every film style on the chat home, the company's own first, with a search: where a film starts. */
/** The tab « Styles de film » of Inspiration: the styles of the film studio, with a filter. */
export function FilmStyleGallery({ workspace, onApplyPrompt }) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/style-references?previews=1`),
        `style-previews-${workspace.id}`,
    );
    const [query, setQuery] = useState('');
    const [estimatesOpen, setEstimatesOpen] = useState(false);
    const estimates = data?.film_estimates || [];
    const remove = async (style) => {
        await api('DELETE', `/api/workspaces/${workspace.id}/film-styles/${style.slug}`);
        toast.success(`Le style « ${style.name} » est supprimé.`);
        reload();
    };
    if (loading && !data) {
        return <div className="py-12"><Loading /></div>;
    }
    if (error && !data) {
        return <div className="py-8"><LoadError error={error} retry={reload} /></div>;
    }
    return (
        <div className="grid gap-4" data-testid="film-style-gallery">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2">
                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        Choisissez un style et validez le scénario avant le rendu.
                    </p>
                    {estimates.length > 0 && (
                        <ClickOutsidePopover
                            open={estimatesOpen}
                            onClose={() => setEstimatesOpen(false)}
                            side="bottom"
                            align="start"
                            popover={(
                                <div
                                    className="w-[280px] p-3 text-[var(--ds-text-primary)]"
                                    style={{
                                        borderRadius: 'var(--ds-radius-menu)',
                                        backgroundColor: 'var(--ds-surface-popover)',
                                        boxShadow: 'var(--ds-shadow-popover)',
                                    }}
                                    data-testid="film-style-estimates-popover"
                                >
                                    <p className="mb-2 text-xs font-medium text-[var(--ds-text-primary)]">Scénario et fabrication compris</p>
                                    <dl className="grid gap-1.5 text-xs">
                                        {[['standard', 'Standard'], ['advanced', 'Avancé']].flatMap(([quality, label]) => estimates.map(({ seconds, [quality]: credits }) => (
                                            <div key={`${quality}-${seconds}`} className="flex items-center justify-between gap-3">
                                                <dt className="text-[var(--ds-text-secondary)] tabular-nums">{label}, {seconds} s</dt>
                                                <dd className="font-medium text-[var(--ds-text-primary)] tabular-nums">
                                                    {credits == null ? 'Tarif indisponible' : `≈ ${credits.toLocaleString('fr-FR')} crédits`}
                                                </dd>
                                            </div>
                                        )))}
                                    </dl>
                                    <p className="mt-2.5 border-t border-[var(--ds-border-divider)] pt-2 text-[12px] leading-relaxed text-[var(--ds-text-muted)]">
                                        Le rendu 3D peut demander plusieurs heures et reste annulable avant lancement.
                                    </p>
                                </div>
                            )}
                        >
                            <button
                                type="button"
                                onClick={() => setEstimatesOpen((open) => !open)}
                                aria-expanded={estimatesOpen}
                                data-testid="film-style-estimates-trigger"
                                className={cn(
                                    'inline-flex hit h-7 items-center gap-1.5 rounded-md px-2 text-xs font-medium transition-colors duration-150',
                                    estimatesOpen
                                        ? 'bg-[var(--ds-fill-ghost-selected)] text-[var(--ds-text-primary)]'
                                        : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <IconCoins size={14} stroke={1.5} aria-hidden />
                                <span>Tarifs estimés</span>
                            </button>
                        </ClickOutsidePopover>
                    )}
                </div>
                <SearchField
                    className="sm:w-64"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder="Rechercher un style de film…"
                    aria-label="Rechercher un style de film"
                    data-testid="film-style-search"
                />
            </div>
            <FilmStyleGrid
                styles={data?.film_styles || []}
                company={data?.company_film_styles || []}
                query={query}
                previews={data?.film_previews}
                withCreate
                onDelete={remove}
                onPick={(prompt) => onApplyPrompt?.(prompt, { sendImmediately: false })}
            />
        </div>
    );
}
