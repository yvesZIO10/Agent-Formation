import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { ArrowLeft, Building2, Check, GraduationCap, LayoutGrid, LogOut, Search, ShoppingBag, ShoppingCart, Store } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading } from '../common';
import { api, boot, cn, humanError, useResource } from '../lib';
import { Logo, ThemeToggle } from '../shell';
import { IconButton } from '../ui/icon-button';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Card } from '../ui/misc';
import { price } from '../admin/lib';
import { duration } from './library';
import { CourseReader } from './course-preview';
import { addToBasket, useBasket } from './basket';
import { ReportButton } from './moderation';

const levels = () => ({ all: __('All levels'), beginner: __('Beginner'), intermediate: __('Intermediate'), advanced: __('Advanced') });

/** Signed out from the shop window, one stays on it. */
const signOut = async () => {
    await api('POST', '/logout').catch(() => {});
    window.location.href = '/formations';
};

/** The frame of the shop window, signed in or not: the logo, the theme, the way in, the purchases. */
export function Frame({ children }) {
    const basket = useBasket();
    const count = basket?.courses.length ?? 0;
    return (
        <div className="min-h-dvh bg-background">
            <header className="border-b border-hairline">
                <div className="mx-auto flex max-w-6xl items-center justify-between gap-3 px-4 py-3">
                    <Link to="/formations" aria-label={__('All the courses')} className="flex min-w-0"><Logo className="min-w-0 whitespace-nowrap" /></Link>
                    <div className="flex shrink-0 items-center gap-1 sm:gap-2">
                        <ThemeToggle />
                        <Button asChild variant="ghost" size="sm">
                            <Link to="/formations/panier" aria-label={__('Basket')} data-testid="basket-link">
                                <ShoppingCart />
                                {count > 0 && <span className="rounded-full bg-primary px-1.5 text-xs font-semibold tabular-nums text-primary-foreground">{count}</span>}
                            </Link>
                        </Button>
                        {boot.signed_in
                            ? (
                                <>
                                    <Button asChild variant="ghost" size="sm"><Link to="/formations/mes-achats" aria-label={__('My purchases')}><ShoppingBag /><span className="hidden sm:inline">{__('My purchases')}</span></Link></Button>
                                    {/* A buyer has no company: their space is their purchases. */}
                                    {!boot.buyer_only && <Button asChild variant="outline" size="sm"><a href="/app" aria-label={__('My space')}><LayoutGrid className="sm:hidden" /><span className="hidden sm:inline">{__('My space')}</span></a></Button>}
                                    <IconButton size="sm" label={__('Sign out')} onClick={signOut}><LogOut /></IconButton>
                                </>
                            )
                            : <Button asChild size="sm"><a href={`/login?redirect=${encodeURIComponent(window.location.pathname)}`}>{__('Sign in')}</a></Button>}
                    </div>
                </div>
            </header>
            <main className="mx-auto max-w-6xl px-4 py-6 sm:py-8">{children}</main>
        </div>
    );
}

/** A course on sale, as a card of the shop window. */
function CourseCard({ course }) {
    return (
        <Link to={`/formations/${course.id}`} className="group grid content-start gap-2 rounded-xl outline-offset-4" data-testid="market-course">
            <div className="relative aspect-video overflow-hidden rounded-xl bg-fill-2">
                {course.poster_url
                    ? <img src={course.poster_url} alt="" className="size-full object-cover transition-transform duration-300 group-hover:scale-[1.02]" />
                    : <GraduationCap className="absolute inset-0 m-auto size-9 text-label-3" aria-hidden />}
            </div>
            <div className="grid gap-0.5">
                <h3 className="line-clamp-2 font-sans text-sm font-semibold leading-5 text-label-1 group-hover:text-primary">{course.title}</h3>
                <p className="truncate text-xs text-label-2">{course.company}</p>
                <p className="text-xs text-label-3">
                    {[levels()[course.level], __(':n lessons', { n: course.lessons_count }), course.duration_ms > 0 && duration(course.duration_ms)].filter(Boolean).join(' · ')}
                </p>
                <p className="pt-1 text-sm font-semibold tabular-nums">{price(course.price)}</p>
            </div>
        </Link>
    );
}

/** The home of the market place: the courses on sale, searched, by category. */
export function MarketHome() {
    const [params, setParams] = useSearchParams();
    const q = params.get('q') ?? '';
    const category = params.get('category') ?? '';
    const [typed, setTyped] = useState(q);
    useEffect(() => setTyped(q), [q]);
    const query = new URLSearchParams({ ...(q && { q }), ...(category && { category }) }).toString();
    const { data, error, loading, reload } = useResource(() => api('GET', `/api/market${query ? `?${query}` : ''}`), query);
    const categories = data?.data.categories ?? [];
    const chosen = categories.find((c) => c.id === category);
    const parent = chosen?.parent_id ?? chosen?.id ?? null;
    const pick = (id) => setParams((p) => {
        const next = new URLSearchParams(p);
        if (id) {
            next.set('category', id);
        } else {
            next.delete('category');
        }
        return next;
    });
    const chip = (id, label) => (
        <button
            key={id || 'all'}
            type="button"
            aria-pressed={category === id}
            onClick={() => pick(id)}
            className={cn('h-8 shrink-0 rounded-full border px-3 text-sm transition-colors duration-150', category === id ? 'border-primary bg-primary/10 font-medium text-primary' : 'border-stroke text-label-2 hover:bg-fill-1 hover:text-label-1')}
        >
            {label}
        </button>
    );
    const courses = data?.data.courses ?? [];

    return (
        <Frame>
            <section className="grid gap-4 pb-6">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">{__('Courses on sale')}</h1>
                    <p className="text-sm text-label-2">{__('Made by companies on their own software. Some lessons are open to all: try before you buy.')}</p>
                </div>
                <form
                    role="search"
                    className="relative max-w-xl"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setParams((p) => {
                            const next = new URLSearchParams(p);
                            if (typed.trim()) {
                                next.set('q', typed.trim());
                            } else {
                                next.delete('q');
                            }
                            return next;
                        });
                    }}
                >
                    <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-label-3" aria-hidden />
                    <Input enterKeyHint="search" value={typed} maxLength={100} onChange={(e) => setTyped(e.target.value)} placeholder={__('Search a course, a software…')} aria-label={__('Search')} className="h-10 pl-9" />
                </form>
                {categories.length > 0 && (
                    <div className="grid gap-2">
                        <div className="flex gap-2 overflow-x-auto pb-1" aria-label={__('Categories')}>
                            {chip('', __('Every category'))}
                            {categories.filter((c) => !c.parent_id).map((c) => chip(c.id, c.name))}
                        </div>
                        {parent && categories.some((c) => c.parent_id === parent) && (
                            <div className="flex gap-2 overflow-x-auto pb-1">
                                {categories.filter((c) => c.parent_id === parent).map((c) => chip(c.id, c.name))}
                            </div>
                        )}
                    </div>
                )}
            </section>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && courses.length === 0 && (
                <EmptyState icon={Store} title={q || category ? __('No course found') : __('No course on sale yet')}>
                    {q || category ? __('Try other words, or another category.') : __('The courses put on sale by the companies come here.')}
                </EmptyState>
            )}
            {courses.length > 0 && (
                <div className="grid grid-cols-1 gap-x-5 gap-y-8 sm:grid-cols-2 lg:grid-cols-4">
                    {courses.map((course) => <CourseCard key={course.id} course={course} />)}
                </div>
            )}
        </Frame>
    );
}

/** The page of a course on sale: who sells it, its price, its programme, and its lessons open to all. */
export function MarketCourse() {
    const { id } = useParams();
    const { data, error, loading, reload } = useResource(() => api('GET', `/api/market/courses/${id}`), id);
    const course = data?.data;
    const lessons = course?.sections.flatMap((s) => s.lessons) ?? [];
    const first = lessons.find((l) => !l.locked);
    const [buying, setBuying] = useState(false);
    const navigate = useNavigate();
    const [adding, setAdding] = useState(false);
    const basket = useBasket();
    const inBasket = basket?.courses.some((c) => c.id === course?.id);
    const add = async () => {
        setAdding(true);
        try {
            await addToBasket(course.id);
            toast.success(__('Added to the basket.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setAdding(false);
        }
    };
    // Signed in: the purchase, then the page of Paystack. Otherwise an account first, back here after.
    // Bought through the basket, where a coupon is typed and the total seen (decided on 16/11).
    const buy = async () => {
        setBuying(true);
        try {
            await addToBasket(course.id);
            navigate('/formations/panier');
        } catch (e) {
            toast.error(humanError(e));
            setBuying(false);
        }
    };

    let body;
    if (loading && !data) {
        body = <Loading />;
    } else if (error?.status === 404) {
        body = (
            <EmptyState icon={Store} title={__('This course is not on sale')} action={<Button asChild variant="outline"><Link to="/formations"><ArrowLeft />{__('All the courses')}</Link></Button>}>
                {__('It may have been withdrawn from the sale.')}
            </EmptyState>
        );
    } else if (error) {
        body = <LoadError error={error} retry={reload} />;
    } else if (course) {
        const seller = (
            <Card className="mb-6 flex flex-wrap items-center gap-x-6 gap-y-3 px-4 py-3" data-testid="market-seller">
                <span className="flex min-w-[12rem] flex-1 items-center gap-3">
                    {course.company.logo_url
                        ? <img src={course.company.logo_url} alt="" className="h-8 w-auto max-w-24 object-contain" />
                        : <Building2 className="size-5 shrink-0 text-label-3" aria-hidden />}
                    <span className="grid min-w-0">
                        <span className="text-xs text-label-3">{__('Sold by')}</span>
                        <span className="truncate text-sm font-medium">{course.company.name}</span>
                    </span>
                </span>
                <span className="flex w-full flex-wrap items-center gap-3 sm:w-auto sm:gap-4">
                    <span className="mr-auto text-xl font-semibold tabular-nums sm:mr-0" data-testid="market-price">{price(course.price)}</span>
                    {course.bought
                        ? <Button asChild variant="outline"><Link to={`/formations/mes-achats/${course.workspace_id}/${course.course_id}`}>{__('Open the course')}</Link></Button>
                        : (
                            <>
                                {inBasket
                                    ? <Button asChild variant="outline"><Link to="/formations/panier"><Check />{__('In the basket')}</Link></Button>
                                    : <Button variant="outline" busy={adding} onClick={add} data-testid="market-add">{__('Add to the basket')}</Button>}
                                <Button busy={buying} onClick={buy} data-testid="market-buy">{__('Buy now')}</Button>
                            </>
                        )}
                </span>
            </Card>
        );
        body = (
            <>
                <CourseReader
                    key={course.id}
                    course={course}
                    base={`/api/market/courses/${course.id}`}
                    banner={seller}
                    crumb={{ to: '/formations', label: __('All the courses') }}
                    startLabel={first ? __('Watch the free preview') : __('See the programme')}
                    onStart={(open) => (first ? open(first.id) : document.getElementById('programme')?.scrollIntoView({ behavior: 'smooth' }))}
                />
                {/* Open to every visitor, signed in or not (palier 7, PR 2): the super-admin alone reads it. */}
                <div className="mt-8 flex justify-center" data-testid="market-report">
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
            </>
        );
    }

    return <Frame>{body}</Frame>;
}

