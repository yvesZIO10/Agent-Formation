import { useCallback, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft, IconArrowRight as ArrowRight, IconAward as Award, IconBook as BookOpen, IconBuilding as Building2, IconCheck as Check, IconChevronRight as ChevronRight, IconClock as Clock, IconCreditCard as CreditCard, IconEye as Eye, IconSchool as GraduationCap, IconStack2 as Layers, IconPlayerPlay as Play, IconRotate as RotateCcw, IconSearch as Search, IconShieldCheck as ShieldCheck, IconBuildingStore as Store, IconX as X } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { EmptyState, LoadError, Loading } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { CourseCardPill, CourseCardShell } from '../ui/course-card';
import { PublicFrame } from '../ui/public-frame';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Badge, Card, badgeLink } from '../ui/misc';
import { Select } from '../ui/select';
import { price } from '../admin/lib';
import { lessonsLabel } from './catalogue';
import { contents } from './courses';
import { duration } from './library';
import { CourseReader, Sections } from './course-preview';
import { CourseReviews, RatingLine } from './reviews';
import { addToBasket, useBasket } from './basket-state';
import { ReportButton } from './moderation';

const ALL = 'all';

const levels = () => ({
    all: __('All levels'),
    beginner: __('Beginner'),
    intermediate: __('Intermediate'),
    advanced: __('Advanced'),
});

const lengths = () => [
    { value: 'short', label: __('Less than 30 min'), fits: (ms) => ms < 30 * 60_000 },
    { value: 'medium', label: __('30 min to 2 h'), fits: (ms) => ms >= 30 * 60_000 && ms <= 120 * 60_000 },
    { value: 'long', label: __('More than 2 h'), fits: (ms) => ms > 120 * 60_000 },
];

const sorts = () => [
    { value: 'recent', label: __('Most recent') },
    { value: 'price_asc', label: __('Price: low to high') },
    { value: 'price_desc', label: __('Price: high to low') },
    { value: 'rating', label: __('Top rated') },
];

/** The frame of the open e-learning shop window, wired with live basket count. */
export function Frame({ children }) {
    const basket = useBasket();
    const count = basket?.courses.length ?? 0;
    return (
        <PublicFrame basketCount={count} showBasket signOutRedirect="/formations">
            {children}
        </PublicFrame>
    );
}

/** A course on sale, as an enriched card of the open e-learning storefront. */
export function MarketCourseCard({ course }) {
    const levelLabel = levels()[course.level];
    const hasPreview = (course.preview_count ?? 0) > 0;

    return (
        <CourseCardShell
            to={`/formations/${course.id}`}
            title={course.title}
            subtitle={course.subtitle || null}
            posterUrl={course.poster_url}
            rating={course.rating}
            topLeft={hasPreview ? <CourseCardPill tone="primary" icon={Eye}>{__('Free preview')}</CourseCardPill> : null}
            topRight={levelLabel ? <CourseCardPill tone="neutral">{levelLabel}</CourseCardPill> : null}
            notice={(
                <span className="inline-flex min-w-0 max-w-full items-center gap-1.5 text-xs text-[var(--ds-text-secondary)]">
                    {course.company_logo_url ? (
                        <img
                            src={course.company_logo_url}
                            alt=""
                            className="size-4 shrink-0 rounded-sm border border-[var(--ds-border-divider)] bg-white object-contain p-0.5"
                        />
                    ) : (
                        <Building2 className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                    )}
                    <span className="truncate font-medium">{course.company}</span>
                </span>
            )}
            stats={[
                course.duration_ms > 0 && { key: 'duration', icon: Clock, label: duration(course.duration_ms) },
                { key: 'lessons', icon: BookOpen, label: lessonsLabel(course.lessons_count) },
                course.category && { key: 'category', icon: Layers, label: course.category, tooltip: course.category },
            ]}
            ctaMeta={price(course.price)}
            ctaLabel={__('Discover')}
            data-testid="market-course"
        />
    );
}

/** The home of the open e-learning storefront: hero, search, categories, filters, sorting, and course cards. */
export function MarketHome() {
    const [params, setParams] = useSearchParams();
    const q = params.get('q') ?? '';
    const category = params.get('category') ?? '';
    const level = params.get('level') || ALL;
    const lengthKey = params.get('length') || ALL;
    const sort = params.get('sort') || 'recent';
    const previewOnly = params.get('preview') === '1';

    const [typed, setTyped] = useState(q);
    useEffect(() => setTyped(q), [q]);

    const apiQuery = new URLSearchParams({ ...(q && { q }), ...(category && { category }) }).toString();
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/market${apiQuery ? `?${apiQuery}` : ''}`),
        apiQuery,
    );

    const setParam = useCallback((key, value, empty = '') => {
        setParams((prev) => {
            const next = new URLSearchParams(prev);
            if (!value || value === empty) {
                next.delete(key);
            } else {
                next.set(key, value);
            }
            return next;
        }, { replace: true });
    }, [setParams]);

    const resetAll = useCallback(() => {
        setTyped('');
        setParams(new URLSearchParams(), { replace: true });
    }, [setParams]);

    const categories = data?.data.categories ?? [];
    const chosen = categories.find((c) => c.id === category);
    const parent = chosen?.parent_id ?? chosen?.id ?? null;

    const rawCourses = data?.data.courses ?? [];
    const lengthDef = lengths().find((l) => l.value === lengthKey);

    const courses = useMemo(() => {
        const filtered = rawCourses.filter((c) => (
            (level === ALL || c.level === level)
            && (!lengthDef || lengthDef.fits(c.duration_ms || 0))
            && (!previewOnly || (c.preview_count ?? 0) > 0)
        ));

        return [...filtered].sort((a, b) => {
            if (sort === 'price_asc') return a.price - b.price;
            if (sort === 'price_desc') return b.price - a.price;
            if (sort === 'rating') {
                const ra = a.rating?.average ?? -1;
                const rb = b.rating?.average ?? -1;
                if (rb !== ra) return rb - ra;
                return (b.rating?.count ?? 0) - (a.rating?.count ?? 0);
            }
            return (b.decided_at ?? 0) - (a.decided_at ?? 0);
        });
    }, [rawCourses, level, lengthDef, previewOnly, sort]);

    const isFiltered = Boolean(q || category || level !== ALL || lengthKey !== ALL || previewOnly);

    const chip = (id, label) => (
        <button
            key={id || 'all'}
            type="button"
            aria-pressed={category === id}
            onClick={() => setParam('category', id)}
            className={cn(
                'hit h-8 shrink-0 rounded-full border px-3.5 text-sm transition-colors duration-150',
                category === id
                    ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 font-medium text-[var(--ds-brand)]'
                    : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
            )}
        >
            {label}
        </button>
    );

    const submitSearch = (e) => {
        e.preventDefault();
        setParam('q', typed.trim());
    };

    return (
        <Frame>
            {/* Editorial storefront hero */}
            <section
                className="mb-8 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-6 sm:p-8"
                data-testid="market-hero"
            >
                <div className="grid gap-5">
                    <div className="grid gap-2">
                        <span className="inline-flex w-fit items-center gap-1.5 rounded-full bg-[var(--ds-brand)]/10 px-3 py-1 text-xs font-medium text-[var(--ds-brand)]">
                            <BookOpen className="size-3.5" aria-hidden />
                            {__('Open e-learning')}
                        </span>
                        <h1 className="max-w-3xl text-balance font-editorial text-3xl font-medium tracking-[-0.02em] sm:text-4xl">
                            {__('Learn on real business software.')}
                        </h1>
                        <p className="max-w-2xl font-sans text-sm leading-6 text-[var(--ds-text-secondary)] sm:text-base">
                            {__('Courses built by companies on their own tools. Try free preview lessons before buying, and earn a verifiable certificate.')}
                        </p>
                    </div>

                    <form role="search" className="flex max-w-2xl flex-col gap-2 sm:flex-row" onSubmit={submitSearch}>
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-[var(--ds-text-muted)]" aria-hidden />
                            <Input
                                enterKeyHint="search"
                                value={typed}
                                maxLength={100}
                                onChange={(e) => setTyped(e.target.value)}
                                placeholder={__('Search…')}
                                aria-label={__('Search')}
                                className="h-11 rounded-xl pl-10 pr-9"
                            />
                            {typed && (
                                <button
                                    type="button"
                                    aria-label={__('Clear search')}
                                    onClick={() => { setTyped(''); setParam('q', ''); }}
                                    className="absolute right-2.5 top-1/2 grid hit size-6 -translate-y-1/2 place-items-center rounded-md text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <X className="size-3.5" />
                                </button>
                            )}
                        </div>
                        <Button type="submit" size="lg">
                            {__('Search')}
                        </Button>
                    </form>

                    <ul className="flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-[var(--ds-border-divider)] pt-4 text-xs text-[var(--ds-text-secondary)]">
                        <li className="inline-flex items-center gap-1.5">
                            <Eye className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                            {__('Free preview lessons without an account')}
                        </li>
                        <li className="inline-flex items-center gap-1.5">
                            <ShieldCheck className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                            {__('Lifetime self-paced access')}
                        </li>
                        <li className="inline-flex items-center gap-1.5">
                            <Award className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                            {__('Verifiable PDF certificate')}
                        </li>
                    </ul>
                </div>
            </section>

            {/* Category ribbon + filter & sort toolbar */}
            <section className="mb-6 grid gap-3" aria-label={__('Filter courses')}>
                {categories.length > 0 && (
                    <div className="grid gap-2">
                        <div className="no-scrollbar flex gap-2 overflow-x-auto pb-1" aria-label={__('Categories')}>
                            {chip('', __('Every category'))}
                            {categories.filter((c) => !c.parent_id).map((c) => chip(c.id, c.name))}
                        </div>
                        {parent && categories.some((c) => c.parent_id === parent) && (
                            <div className="no-scrollbar flex gap-2 overflow-x-auto pb-1">
                                {categories.filter((c) => c.parent_id === parent).map((c) => chip(c.id, c.name))}
                            </div>
                        )}
                    </div>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            className="w-40"
                            aria-label={__('Level')}
                            value={level}
                            onValueChange={(v) => setParam('level', v, ALL)}
                            options={Object.entries(levels()).map(([value, label]) => ({ value, label }))}
                        />
                        <Select
                            className="w-44"
                            aria-label={__('Duration')}
                            value={lengthKey}
                            onValueChange={(v) => setParam('length', v, ALL)}
                            options={[{ value: ALL, label: __('Any duration') }, ...lengths()]}
                        />
                        <button
                            type="button"
                            aria-pressed={previewOnly}
                            onClick={() => setParam('preview', previewOnly ? '' : '1')}
                            data-testid="market-filter-preview"
                            className={cn(
                                'inline-flex hit h-9 items-center gap-1.5 rounded-md border px-3 text-sm transition-colors duration-150',
                                previewOnly
                                    ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 font-medium text-[var(--ds-brand)]'
                                    : 'border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <Eye className="size-3.5" aria-hidden />
                            {__('Free preview')}
                        </button>
                        {isFiltered && (
                            <Button type="button" variant="ghost" size="sm" onClick={resetAll} data-testid="market-reset-filters">
                                <RotateCcw className="size-3.5" />{__('Reset filters')}
                            </Button>
                        )}
                    </div>

                    <div className="flex items-center gap-3">
                        {data && (
                            <span className="text-xs font-medium tabular-nums text-[var(--ds-text-muted)]" data-testid="market-count">
                                {courses.length === 1 ? __('1 course') : __(':count courses', { count: courses.length })}
                            </span>
                        )}
                        <Select
                            className="w-44"
                            aria-label={__('Sort by')}
                            value={sort}
                            onValueChange={(v) => setParam('sort', v, 'recent')}
                            options={sorts()}
                        />
                    </div>
                </div>
            </section>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && courses.length === 0 && (
                <EmptyState
                    icon={Store}
                    title={isFiltered ? __('No course found') : __('No course on sale yet')}
                    action={isFiltered ? (
                        <Button type="button" variant="outline" onClick={resetAll}>
                            <RotateCcw className="size-4" />{__('Reset filters')}
                        </Button>
                    ) : null}
                >
                    {isFiltered
                        ? __('Try other words, or reset your filters.')
                        : __('The courses put on sale by the companies come here.')}
                </EmptyState>
            )}
            {courses.length > 0 && (
                <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3" data-testid="market-grid">
                    {courses.map((course) => <MarketCourseCard key={course.id} course={course} />)}
                </div>
            )}
        </Frame>
    );
}

/** Smart purchase / open actions shared across sticky card, lesson banner, and mobile bar. */
function MarketActions({ course, inBasket, adding, buying, onAdd, onBuy, compact = false }) {
    if (course.own_company) {
        return (
            <div className={cn('grid gap-2', compact && 'flex flex-wrap items-center gap-2')}>
                {!compact && (
                    <p className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-xs text-[var(--ds-text-secondary)]" data-testid="market-own-company">
                        {__('This course belongs to your company. Follow it directly in your workspace.')}
                    </p>
                )}
                <Button asChild size={compact ? 'sm' : 'lg'} className={cn(!compact && 'w-full')} data-testid="market-open-workspace">
                    <a href={`/app/learn/${course.course_id}`}>
                        {__('Open in my space')}<ArrowRight className="size-4" aria-hidden />
                    </a>
                </Button>
            </div>
        );
    }

    if (course.bought) {
        return (
            <Button asChild size={compact ? 'sm' : 'lg'} className={cn(!compact && 'w-full')} data-testid="market-open-bought">
                <Link to={`/formations/mes-achats/${course.workspace_id}/${course.course_id}`}>
                    {__('Open the course')}<ArrowRight className="size-4" aria-hidden />
                </Link>
            </Button>
        );
    }

    return (
        <div className={cn(compact ? 'flex flex-wrap items-center gap-2' : 'grid gap-2.5')}>
            <Button
                size={compact ? 'sm' : 'lg'}
                className={cn(!compact && 'w-full')}
                busy={buying}
                onClick={onBuy}
                data-testid="market-buy"
            >
                {__('Buy now')}
            </Button>
            {inBasket ? (
                <Button asChild variant="outline" size={compact ? 'sm' : 'lg'} className={cn(!compact && 'w-full')}>
                    <Link to="/formations/panier"><Check />{__('In the basket')}</Link>
                </Button>
            ) : (
                <Button
                    variant="outline"
                    size={compact ? 'sm' : 'lg'}
                    className={cn(!compact && 'w-full')}
                    busy={adding}
                    onClick={onAdd}
                    data-testid="market-add"
                >
                    {__('Add to the basket')}
                </Button>
            )}
        </div>
    );
}

/** The sales & preview page of a course on the open e-learning storefront. */
export function MarketCourse() {
    const { id } = useParams();
    const { data, error, loading, reload } = useResource(() => api('GET', `/api/market/courses/${id}`), id);
    const course = data?.data;
    const lessons = course?.sections.flatMap((s) => s.lessons) ?? [];
    const freeLessons = lessons.filter((l) => !l.locked);
    const firstFree = freeLessons[0] ?? null;

    const [openLessonId, setOpenLessonId] = useState(null);
    const [buying, setBuying] = useState(false);
    const [adding, setAdding] = useState(false);
    const navigate = useNavigate();
    const basket = useBasket();
    const inBasket = basket?.courses.some((c) => c.id === course?.id);

    useEffect(() => {
        setOpenLessonId(null);
    }, [id]);

    const add = async () => {
        setAdding(true);
        try {
            const next = await addToBasket(course.id);
            if (next?.courses?.some((c) => c.id === course.id)) {
                toast.success(__('Added to the basket.'));
            } else {
                toast.error(__('This course cannot be added to your basket.'));
            }
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setAdding(false);
        }
    };

    const buy = async () => {
        setBuying(true);
        try {
            const next = await addToBasket(course.id);
            if (next?.courses?.some((c) => c.id === course.id)) {
                navigate('/formations/panier');
            } else {
                toast.error(__('This course cannot be added to your basket.'));
                setBuying(false);
            }
        } catch (e) {
            toast.error(humanError(e));
            setBuying(false);
        }
    };

    if (loading && !data) {
        return <Frame><Loading /></Frame>;
    }
    if (error?.status === 404) {
        return (
            <Frame>
                <EmptyState
                    icon={Store}
                    title={__('This course is not on sale')}
                    action={<Button asChild variant="outline"><Link to="/formations"><ArrowLeft />{__('All the courses')}</Link></Button>}
                >
                    {__('It may have been withdrawn from the sale.')}
                </EmptyState>
            </Frame>
        );
    }
    if (error) {
        return <Frame><LoadError error={error} retry={reload} /></Frame>;
    }
    if (!course) {
        return <Frame />;
    }

    // Free preview lesson player view
    if (openLessonId) {
        const previewBanner = (
            <Card className="mb-5 flex flex-wrap items-center justify-between gap-3 px-4 py-3" data-testid="market-seller">
                <div className="flex min-w-0 items-center gap-3">
                    {course.company.logo_url ? (
                        <img src={course.company.logo_url} alt="" className="h-7 w-auto max-w-20 rounded-sm border border-[var(--ds-border-divider)] bg-white object-contain p-0.5" />
                    ) : (
                        <Building2 className="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                    )}
                    <div className="grid min-w-0">
                        <span className="text-xs font-medium text-[var(--ds-brand)]">{__('Free preview')}</span>
                        <span className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{course.company.name}</span>
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <span className="text-lg font-semibold tabular-nums" data-testid="market-price">{price(course.price)}</span>
                    <MarketActions course={course} inBasket={inBasket} adding={adding} buying={buying} onAdd={add} onBuy={buy} compact />
                </div>
            </Card>
        );

        return (
            <Frame>
                <CourseReader
                    key={`${course.id}:preview`}
                    course={course}
                    base={`/api/market/courses/${course.id}`}
                    banner={previewBanner}
                    crumb={{ to: '/formations', label: __('All the courses') }}
                    initial={openLessonId}
                    onSelectLesson={setOpenLessonId}
                />
            </Frame>
        );
    }

    // 2-column course sales overview
    const categoryTrail = [course.category?.parent_name, course.category?.name].filter(Boolean);
    const totalSections = course.sections?.length ?? 0;

    return (
        <Frame>
            <div className="pb-24 lg:pb-6">
                {/* Clean breadcrumb at very top */}
                <nav aria-label={__('You are here')} className="mb-6 flex flex-wrap items-center gap-1.5 text-sm text-[var(--ds-text-secondary)]">
                    <Link to="/formations" className={badgeLink}>
                        <ArrowLeft className="size-3" />{__('All the courses')}
                    </Link>
                    {categoryTrail.map((label) => (
                        <span key={label} className="inline-flex items-center gap-1.5">
                            <ChevronRight className="size-3.5 text-[var(--ds-text-muted)]" aria-hidden />
                            <span className="text-xs font-medium text-[var(--ds-text-secondary)]">{label}</span>
                        </span>
                    ))}
                </nav>

                <div className="grid items-start gap-8 lg:grid-cols-[minmax(0,1fr)_22rem]">
                    {/* Left main narrative column */}
                    <article className="grid min-w-0 gap-8" data-testid="market-course-overview">
                        <header className="grid gap-4">
                            {course.category && (
                                <p className="text-sm font-medium text-[var(--ds-brand)]">{categoryTrail.join(' · ')}</p>
                            )}
                            <h1 className="break-words text-3xl font-semibold tracking-tight sm:text-4xl">
                                {course.title}
                            </h1>
                            {course.subtitle && (
                                <p className="break-words text-base leading-7 text-[var(--ds-text-secondary)] sm:text-lg">
                                    {course.subtitle}
                                </p>
                            )}

                            {/* Metadata badges */}
                            <div className="flex flex-wrap items-center gap-2.5 text-sm text-[var(--ds-text-secondary)]">
                                <Badge>{levels()[course.level] ?? course.level}</Badge>
                                <span>{contents(course)}</span>
                                {freeLessons.length > 0 && (
                                    <Badge variant="outline" className="border-[var(--ds-brand)]/30 text-[var(--ds-brand)]">
                                        <Eye className="size-3" aria-hidden />
                                        {freeLessons.length === 1
                                            ? __('1 free preview lesson')
                                            : __(':count free preview lessons', { count: freeLessons.length })}
                                    </Badge>
                                )}
                                {course.rating && (
                                    <a href="#avis" className="hover:text-[var(--ds-text-primary)]">
                                        <RatingLine rating={course.rating} />
                                    </a>
                                )}
                            </div>

                            {/* Publisher strip */}
                            <div className="flex items-center gap-3 pt-1" data-testid="market-seller">
                                {course.company.logo_url ? (
                                    <img
                                        src={course.company.logo_url}
                                        alt=""
                                        className="h-9 w-auto max-w-24 rounded-lg border border-[var(--ds-border-divider)] bg-white object-contain p-1"
                                    />
                                ) : (
                                    <span className="grid size-9 shrink-0 place-items-center rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-muted)]">
                                        <Building2 className="size-4" aria-hidden />
                                    </span>
                                )}
                                <div className="grid min-w-0">
                                    <span className="text-xs text-[var(--ds-text-muted)]">{__('Created and sold by')}</span>
                                    <span className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{course.company.name}</span>
                                </div>
                            </div>
                        </header>

                        {course.objectives?.length > 0 && (
                            <section className="rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-6">
                                <h2 className="mb-4 font-editorial text-xl font-medium tracking-[-0.015em] text-[var(--ds-text-primary)]">{__('What you will learn')}</h2>
                                <ul className="grid gap-3 sm:grid-cols-2">
                                    {course.objectives.map((line) => (
                                        <li key={line} className="flex items-start gap-2.5 text-sm leading-6 text-[var(--ds-text-primary)]">
                                            <Check className="mt-1 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                            <span>{line}</span>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}

                        {(course.pitch || course.description) && (
                            <section className="grid gap-3">
                                <h2 className="font-editorial text-xl font-medium tracking-[-0.015em] text-[var(--ds-text-primary)]">{__('About this course')}</h2>
                                {course.pitch ? (
                                    <div
                                        className="prose-thread max-w-none text-sm"
                                        // Sanitised Markdown from markdownToHtml.
                                        // eslint-disable-next-line react/no-danger
                                        dangerouslySetInnerHTML={{ __html: markdownToHtml(course.pitch) }}
                                    />
                                ) : (
                                    <p className="whitespace-pre-line text-sm leading-6 text-[var(--ds-text-secondary)]">{course.description}</p>
                                )}
                            </section>
                        )}

                        {course.requirements?.length > 0 && (
                            <section className="grid gap-2">
                                <h2 className="font-editorial text-xl font-medium tracking-[-0.015em] text-[var(--ds-text-primary)]">{__('Prerequisites')}</h2>
                                <ul className="list-disc space-y-1.5 pl-5 text-sm text-[var(--ds-text-secondary)]">
                                    {course.requirements.map((line) => <li key={line}>{line}</li>)}
                                </ul>
                            </section>
                        )}

                        <section id="programme" className="grid scroll-mt-20 gap-3">
                            <div className="flex flex-wrap items-baseline justify-between gap-2">
                                <div>
                                    <h2 className="font-editorial text-xl font-medium tracking-[-0.015em] text-[var(--ds-text-primary)]">{__('Programme')}</h2>
                                    <p className="text-xs text-[var(--ds-text-muted)]">
                                        {totalSections === 1 ? __('1 section') : __(':count sections', { count: totalSections })}
                                        {' · '}
                                        {contents(course)}
                                    </p>
                                </div>
                                {firstFree && (
                                    <Button type="button" variant="outline" size="sm" onClick={() => setOpenLessonId(firstFree.id)}>
                                        <Play className="size-3.5" />{__('Watch the free preview')}
                                    </Button>
                                )}
                            </div>
                            <div className="overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                                <Sections course={course} lessons={lessons} current={null} onOpen={setOpenLessonId} progress={{}} />
                            </div>
                        </section>

                        <CourseReviews path={`/api/market/courses/${course.id}`} readOnly />

                        <div className="flex justify-start border-t border-[var(--ds-border-divider)] pt-4" data-testid="market-report">
                            <ReportButton
                                url={`/api/market/courses/${course.id}/report`}
                                choices={['offensive', 'misleading', 'rights', 'other']}
                                label={__('Report this course')}
                                title={__('Report this course')}
                                description={__('The team of the platform reads your report and decides. The company is not told who reported it.')}
                                thanks={__('Thank you: the team of the platform will look at it.')}
                                doneLabel={__('Course reported')}
                            />
                        </div>
                    </article>

                    {/* Right sticky purchase card */}
                    <aside className="lg:sticky lg:top-20" aria-label={__('Course purchase')}>
                        <Card className="overflow-hidden rounded-2xl shadow-[var(--ds-shadow-card-flat)]" data-testid="market-buy-card">
                            <div className="relative aspect-video overflow-hidden border-b border-[var(--ds-border-divider)] bg-[var(--ds-fill-nav-active)]">
                                {course.poster_url ? (
                                    <img src={course.poster_url} alt="" className="size-full object-cover" />
                                ) : (
                                    <GraduationCap className="absolute inset-0 m-auto size-10 text-[var(--ds-text-muted)]" aria-hidden />
                                )}
                                {firstFree && (
                                    <button
                                        type="button"
                                        onClick={() => setOpenLessonId(firstFree.id)}
                                        data-testid="market-cover-preview"
                                        className="group absolute inset-0 flex items-end justify-start bg-gradient-to-t from-black/45 via-transparent to-transparent p-3 transition-opacity duration-200 hover:from-black/55"
                                    >
                                        <span className="inline-flex items-center gap-2 rounded-full bg-[var(--ds-surface-1)]/95 px-3.5 py-1.5 text-xs font-medium text-[var(--ds-text-primary)] ring-1 ring-black/10 backdrop-blur-md transition-transform duration-200 group-hover:scale-[1.03]">
                                            <Play className="size-3.5 fill-[var(--ds-brand)] text-[var(--ds-brand)]" aria-hidden />
                                            {__('Watch the free preview')}
                                        </span>
                                    </button>
                                )}
                            </div>

                            <div className="grid gap-5 p-5">
                                <div className="grid gap-0.5">
                                    <span className="text-3xl font-semibold tracking-normal tabular-nums text-[var(--ds-text-primary)]" data-testid="market-price">
                                        {price(course.price)}
                                    </span>
                                    <span className="text-xs text-[var(--ds-text-muted)]">
                                        {__('One-time payment · Lifetime access')}
                                    </span>
                                </div>

                                <MarketActions
                                    course={course}
                                    inBasket={inBasket}
                                    adding={adding}
                                    buying={buying}
                                    onAdd={add}
                                    onBuy={buy}
                                />

                                <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4">
                                    <p className="text-xs font-semibold text-[var(--ds-text-primary)]">{__('This course includes')}</p>
                                    <ul className="grid gap-2 text-xs text-[var(--ds-text-secondary)]">
                                        <li className="flex items-center gap-2">
                                            <BookOpen className="size-3.5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                            <span>{contents(course)}</span>
                                        </li>
                                        {freeLessons.length > 0 && (
                                            <li className="flex items-center gap-2">
                                                <Eye className="size-3.5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                                <span>
                                                    {freeLessons.length === 1
                                                        ? __('1 free preview lesson')
                                                        : __(':count free preview lessons', { count: freeLessons.length })}
                                                </span>
                                            </li>
                                        )}
                                        <li className="flex items-center gap-2">
                                            <Award className="size-3.5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                            <span>{__('Verifiable PDF certificate on completion')}</span>
                                        </li>
                                        <li className="flex items-center gap-2">
                                            <ShieldCheck className="size-3.5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                            <span>{__('Unlimited access at your own pace')}</span>
                                        </li>
                                        <li className="flex items-center gap-2">
                                            <CreditCard className="size-3.5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                            <span>{__('Secure payment by card or mobile money')}</span>
                                        </li>
                                    </ul>
                                </div>
                            </div>
                        </Card>
                    </aside>
                </div>
            </div>

            {/* Mobile sticky bottom purchase bar */}
            <div className="fixed inset-x-0 bottom-0 z-20 flex items-center justify-between gap-3 border-t border-[var(--ds-border)] bg-[var(--ds-surface-1)]/95 px-4 py-3 shadow-[var(--ds-shadow-popover)] backdrop-blur-md lg:hidden">
                <div className="grid min-w-0">
                    <span className="text-lg font-semibold tabular-nums text-[var(--ds-text-primary)]">{price(course.price)}</span>
                    {freeLessons.length > 0 && !course.bought && !course.own_company && (
                        <button type="button" onClick={() => setOpenLessonId(firstFree.id)} className="justify-self-start text-xs font-medium text-[var(--ds-brand)] hover:underline">
                            {__('Watch the free preview')}
                        </button>
                    )}
                </div>
                <MarketActions course={course} inBasket={inBasket} adding={adding} buying={buying} onAdd={add} onBuy={buy} compact />
            </div>
        </Frame>
    );
}
