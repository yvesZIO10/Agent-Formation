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
        ...library.map((s) => ({ ...s, own: false, poster: `/images/film-styles/${s.slug}.jpg` })),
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
                                            className="bg-surface/90 shadow-xs backdrop-blur-sm hover:bg-surface"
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
export function HomeFilmStyles({ workspace, onPick }) {
    const { data } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/style-references`),
        `style-refs-${workspace.id}`,
    );
    const [query, setQuery] = useState('');
    if (!data) {
        return <div className="py-8"><Loading /></div>;
    }
    return (
        <div className="grid gap-4">
            <SearchField
                className="max-w-sm"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Rechercher un style de film…"
                aria-label="Rechercher un style de film"
                data-testid="chat-home-style-search"
            />
            <FilmStyleGrid styles={data.film_styles || []} company={data.company_film_styles || []} query={query} withCreate onPick={onPick} className="gap-y-6 sm:grid-cols-1 lg:grid-cols-1 @[520px]:grid-cols-2 @[820px]:grid-cols-3" />
        </div>
    );
}

/** The tab « Styles de film » of Inspiration: the styles of the film studio, with a filter. */
export function FilmStyleGallery({ workspace, onApplyPrompt }) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/style-references?previews=1`),
        `style-previews-${workspace.id}`,
    );
    const [query, setQuery] = useState('');
    const [estimatesOpen, setEstimatesOpen] = useState(false);
    const estimatesRef = useRef(null);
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
                    <p className="text-sm text-label-2">
                        Choisissez un style et validez le scénario avant le rendu.
                    </p>
                    {estimates.length > 0 && (
                        <>
                            <button
                                ref={estimatesRef}
                                type="button"
                                onClick={() => setEstimatesOpen((open) => !open)}
                                aria-expanded={estimatesOpen}
                                data-testid="film-style-estimates-trigger"
                                className={cn(
                                    'inline-flex h-7 items-center gap-1.5 rounded-md px-2 text-xs font-medium transition-colors duration-150',
                                    estimatesOpen
                                        ? 'bg-[var(--ds-fill-ghost-selected)] text-label-1'
                                        : 'text-label-2 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-label-1',
                                )}
                            >
                                <IconCoins size={14} stroke={1.5} aria-hidden />
                                <span>Tarifs estimés</span>
                            </button>
                            <ClickOutsidePopover
                                open={estimatesOpen}
                                onClose={() => setEstimatesOpen(false)}
                                anchorRef={estimatesRef}
                                preferredSide="bottom"
                                align="start"
                                width={280}
                            >
                                <div
                                    className="p-3 text-ds-text"
                                    style={{
                                        borderRadius: 'var(--ds-radius-menu)',
                                        backgroundColor: 'var(--ds-surface-popover)',
                                        boxShadow: 'var(--ds-shadow-popover)',
                                    }}
                                >
                                    <p className="mb-2 text-xs font-medium text-label-1">Estimations pour le film seul</p>
                                    <dl className="grid gap-1.5 text-xs">
                                        {estimates.map(({ seconds, credits }) => (
                                            <div key={seconds} className="flex items-center justify-between gap-3">
                                                <dt className="text-label-2 tabular-nums">Film de {seconds} s</dt>
                                                <dd className="font-medium text-label-1 tabular-nums">
                                                    {credits == null ? 'Tarif indisponible' : `≈ ${credits.toLocaleString('fr-FR')} crédits`}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                    <p className="mt-2.5 border-t border-hairline pt-2 text-[11px] leading-relaxed text-label-3">
                                        Le rendu 3D peut demander plusieurs heures et reste annulable avant lancement.
                                    </p>
                                </div>
                            </ClickOutsidePopover>
                        </>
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
