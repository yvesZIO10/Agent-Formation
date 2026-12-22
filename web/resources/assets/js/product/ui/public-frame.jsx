import { useEffect, useState } from 'react';
import { Link, NavLink } from 'react-router-dom';
import { IconAward as Award, IconBook as BookOpen, IconChevronDown as ChevronDown, IconMenu2 as Equal, IconHome as House, IconLayoutGrid as LayoutGrid, IconLogout as LogOut, IconShoppingBag as ShoppingBag, IconShoppingCart as ShoppingCart } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { api, boot, cn } from '../lib';
import { Logo, ThemeToggle } from './brand';
import { Button } from './button';
import { Dialog, SheetContent } from './dialog';
import { IconButton } from './icon-button';
import { MegaMenu } from './mega-menu';

const signOutPublic = async (redirect = '/formations') => {
    await api('POST', '/logout').catch(() => {});
    window.location.href = redirect;
};

const navLink = (active) => cn(
    'inline-flex h-9 items-center gap-1.5 text-[13.5px] font-medium transition-colors duration-[var(--ds-dur-hover)]',
    active
        ? 'text-[var(--ds-text-primary)]'
        : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
);

const firecrawlPill = 'inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] px-3.5 text-[13px] font-medium text-[var(--ds-text-primary)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-secondary-hover)] [&_svg]:size-3.5 [&_svg]:shrink-0';

const mobileRow = (active) => cn(
    'flex h-10 items-center gap-2.5 rounded-lg px-3 text-sm transition-colors duration-150 [&_svg]:size-4 [&_svg]:shrink-0',
    active ? 'bg-[var(--ds-fill-nav-active)] font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]',
);

const SPA_PUBLIC_ROUTE = /^\/(?:$|tarifs|contact|securite|login|signup|guides(?:\/[^.#?]+)?|aide(?:\/[^.#?]+)?|nouveautes|webinaires|produit\/[^#?]+|solutions\/[^#?]+|formations(?:\/.*)?)(?:\?.*)?$/;

/** Renders React Router `<Link>` for internal SPA showcase routes so switching pages never triggers a full document reload. */
export function SmartLink({ href, to, children, ...props }) {
    const target = to ?? href ?? '/';
    if (typeof target === 'string' && SPA_PUBLIC_ROUTE.test(target) && !props.target && !props['data-demo-trigger']) {
        return <Link to={target} {...props}>{children}</Link>;
    }
    return <a href={target} {...props}>{children}</a>;
}

/** The policies set in Settings › Policies, each shown once it has a content. */
export const policyLinks = () => [
    ['legal', '/policies/legal', __('Legal notice')],
    ['tos', '/policies/terms', __('Terms of service')],
    ['privacy', '/policies/privacy', __('Privacy policy')],
    ['refund', '/policies/refund', __('Refund policy')],
    ['dpa', '/policies/dpa', __('Data processing agreement')],
].filter(([key]) => boot.policies?.[key]);

/**
 * Shared public frame for the Landing Page (`/`) and the Open E-learning (`/formations*`):
 * Firecrawl-inspired architectural header with continuous hairline rails, top announcement pill,
 * centered 3-column navigation, soft-stone CTA pill, and unified footer.
 * The landing passes its own `announcement` ({ text, action, href }), `menus` (wide menus, ui/mega-menu.jsx),
 * `links` ([{ label, href }]) and `cta`
 * ({ label, href }): its banner and menu lead to the sale, not to the catalogue; the catalogue keeps the defaults.
 */
export function PublicFrame({
    children,
    basketCount = 0,
    showBasket = true,
    fullBleed = false,
    signOutRedirect = '/formations',
    footer = null,
    announcement = null,
    menus = null,
    links = null,
    cta = null,
}) {
    const [menuOpen, setMenuOpen] = useState(false);
    // A live demo of the platform (cta.demo, see landingCta): /embed/demo.js opens it over the page, once loaded.
    useEffect(() => {
        if (!cta?.demo || document.querySelector('script[data-demo-embed]')) return;
        const script = Object.assign(document.createElement('script'), { src: '/embed/demo.js', async: true });
        script.dataset.demoEmbed = '';
        script.dataset.demo = cta.demo;
        script.dataset.floating = 'false';
        document.body.appendChild(script);
    }, [cta?.demo]);
    // the landing's header carries anchors and the call to action: it keeps the compact menu up to lg, never wraps
    const loginHref = `/login?redirect=${encodeURIComponent(window.location.pathname + window.location.search)}`;

    return (
        <div className="flex min-h-dvh flex-col overflow-x-clip bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            {fullBleed && (
                <div className="bg-[var(--ds-surface-0)]">
                    <div className="mx-auto max-w-6xl border-x border-[var(--ds-border-divider)] px-3 py-2 sm:px-6">
                        {announcement ? (
                            <SmartLink
                                href={announcement.href}
                                className="block w-full rounded-[var(--ds-radius-base)] bg-[var(--ds-brand)] px-3 py-1.5 text-center text-xs font-medium leading-snug text-[var(--ds-on-brand)] transition-colors hover:bg-[var(--ds-brand-emphasized)] sm:px-4"
                            >
                                <span>{announcement.text}</span>{' '}
                                <span className="whitespace-nowrap underline underline-offset-2">{announcement.action} &rarr;</span>
                            </SmartLink>
                        ) : (
                            <Link
                                to="/formations"
                                className="block w-full rounded-[var(--ds-radius-base)] bg-[var(--ds-brand)] px-3 py-1.5 text-center text-xs font-medium leading-snug text-[var(--ds-on-brand)] transition-colors hover:bg-[var(--ds-brand-emphasized)] sm:px-4"
                            >
                                <span>{__('New: AI tutorial studio & 24/7 live voice rooms in DemoBox.')}</span>{' '}
                                <span className="whitespace-nowrap underline underline-offset-2">{__('Explore open courses')} &rarr;</span>
                            </Link>
                        )}
                    </div>
                </div>
            )}

            <header className="sticky top-0 z-30">
                <div
                    aria-hidden="true"
                    className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                    style={{ height: 'var(--ds-header-feather-h)' }}
                />
                <div className="relative mx-auto flex h-14 max-w-6xl items-center justify-between gap-4 border-x border-[var(--ds-border-divider)] px-4 sm:px-6">
                    {/* Left: Brand logo */}
                    <div className="flex shrink-0 items-center">
                        <Link to="/" aria-label={__('Home')} className="flex shrink-0 items-center">
                            <Logo className="whitespace-nowrap" />
                        </Link>
                    </div>

                    {/* Center: Clean Firecrawl-style navigation links */}
                    <nav className={cn('hidden min-w-0 flex-1 items-center justify-center gap-6', links ? 'lg:flex lg:gap-4 xl:gap-6' : 'md:flex')} aria-label={__('Main menu')}>
                        {menus?.map((m) => <MegaMenu key={m.label} menu={m} triggerClassName={navLink(false)} />)}
                        {/* a link marked `wide` waits for a wide screen: below it, the menus already lead there */}
                        {links ? links.map((l) => <SmartLink key={l.href} href={l.href} className={cn(navLink(false), l.wide && 'hidden xl:inline-flex')}>{l.label}</SmartLink>) : <>
                        <NavLink to="/formations" end className={({ isActive }) => navLink(isActive)}>
                            {__('Courses')}
                        </NavLink>
                        <a href="/verifier" className={navLink(false)}>
                            {__('Verify a certificate')}
                        </a>
                        {boot.signed_in && (
                            <NavLink to="/formations/mes-achats" className={({ isActive }) => navLink(isActive)}>
                                {__('My purchases')}
                            </NavLink>
                        )}
                        </>}
                    </nav>

                    {/* Right: Utility icons + Firecrawl soft-stone CTA pill */}
                    <div className={cn('hidden shrink-0 items-center justify-end gap-2', links ? 'lg:flex' : 'md:flex')}>
                        <ThemeToggle />
                        {(showBasket || basketCount > 0) && (
                            <Button asChild variant="ghost" size="sm">
                                <Link to="/formations/panier" aria-label={__('Basket')} data-testid="basket-link">
                                    <ShoppingCart />
                                    {basketCount > 0 && (
                                        <span className="rounded-full bg-[var(--ds-brand)] px-1.5 text-xs font-semibold tabular-nums text-[var(--ds-on-brand)]">
                                            {basketCount}
                                        </span>
                                    )}
                                </Link>
                            </Button>
                        )}
                        {boot.signed_in ? (
                            <>
                                {!boot.buyer_only && (
                                    <a href="/app" className={firecrawlPill}>
                                        <LayoutGrid aria-hidden />
                                        <span>{__('My space')}</span>
                                    </a>
                                )}
                                <IconButton size="sm" label={__('Sign out')} onClick={() => signOutPublic(signOutRedirect)}>
                                    <LogOut />
                                </IconButton>
                            </>
                        ) : (
                            <>
                                <SmartLink href={loginHref} className={cn(navLink(false), 'whitespace-nowrap')}>
                                    {__('Sign in')}
                                </SmartLink>
                                {cta ? (
                                    <SmartLink href={cta.href} data-demo-trigger={cta.demo} className="inline-flex h-8 items-center gap-1.5 whitespace-nowrap rounded-[var(--ds-radius-base)] bg-[var(--ds-brand)] px-3.5 text-[13px] font-medium text-[var(--ds-on-brand)] transition-colors hover:bg-[var(--ds-brand-emphasized)]">
                                        {cta.label}
                                    </SmartLink>
                                ) : boot.signup && (
                                    <SmartLink href="/signup" className={firecrawlPill}>
                                        {__('Sign up')}
                                    </SmartLink>
                                )}
                            </>
                        )}
                    </div>

                    {/* Mobile actions: never truncate the brand logo */}
                    <div className={cn('flex shrink-0 items-center gap-1', links ? 'lg:hidden' : 'md:hidden')}>
                        {(showBasket || basketCount > 0) && (
                            <Button asChild variant="ghost" size="sm" className="px-2">
                                <Link to="/formations/panier" aria-label={__('Basket')} data-testid="basket-link-mobile">
                                    <ShoppingCart />
                                    {basketCount > 0 && (
                                        <span className="rounded-full bg-[var(--ds-brand)] px-1.5 text-xs font-semibold tabular-nums text-[var(--ds-on-brand)]">
                                            {basketCount}
                                        </span>
                                    )}
                                </Link>
                            </Button>
                        )}
                        <ThemeToggle />
                        <Dialog open={menuOpen} onOpenChange={setMenuOpen}>
                            <IconButton label={__('Open the menu')} onClick={() => setMenuOpen(true)}>
                                <Equal />
                            </IconButton>
                            <SheetContent title={__('Main menu')} className="w-72 max-w-[85vw] bg-[var(--ds-surface-0)]">
                                <div className="flex h-full min-h-0 flex-col gap-3 p-4">
                                    <Link to="/" onClick={() => setMenuOpen(false)} className="shrink-0">
                                        <Logo />
                                    </Link>
                                    <nav className="subtle-scroll grid min-h-0 flex-1 content-start gap-1 overflow-y-auto pr-1" aria-label={__('Main menu')}>
                                        <NavLink to="/" end onClick={() => setMenuOpen(false)} className={({ isActive }) => mobileRow(isActive)}>
                                            <House aria-hidden />{__('Home')}
                                        </NavLink>
                                        {menus?.map((menu) => (
                                            <div key={menu.label} className="grid gap-1">
                                                <span className="px-3 pb-1 pt-2 font-mono text-[12px] uppercase tracking-[0.12em] text-[var(--ds-text-muted)]">{menu.label}</span>
                                                {menu.columns.flatMap((c) => c.items).map((m) => {
                                                    const Icon = m.icon;
                                                    return <SmartLink key={m.href} href={m.href} onClick={() => setMenuOpen(false)} className={mobileRow(false)}>{Icon && <Icon className="!text-[var(--ds-brand)]" aria-hidden />}{m.label}</SmartLink>;
                                                })}
                                                <span className="my-1 h-px bg-[var(--ds-border-divider)]" aria-hidden="true" />
                                            </div>
                                        ))}
                                        {links ? links.map((l) => <SmartLink key={l.href} href={l.href} onClick={() => setMenuOpen(false)} className={mobileRow(false)}>{l.label}</SmartLink>) : <>
                                        <NavLink to="/formations" end onClick={() => setMenuOpen(false)} className={({ isActive }) => mobileRow(isActive)}>
                                            <BookOpen aria-hidden />{__('Courses')}
                                        </NavLink>
                                        <a href="/verifier" className={mobileRow(false)}>
                                            <Award aria-hidden />{__('Verify a certificate')}
                                        </a>
                                        <NavLink to="/formations/panier" onClick={() => setMenuOpen(false)} className={({ isActive }) => mobileRow(isActive)}>
                                            <ShoppingCart aria-hidden />
                                            <span>{__('Basket')}</span>
                                            {basketCount > 0 && (
                                                <span className="ml-auto rounded-full bg-[var(--ds-brand)] px-2 py-0.5 text-xs font-semibold tabular-nums text-[var(--ds-on-brand)]">
                                                    {basketCount}
                                                </span>
                                            )}
                                        </NavLink>
                                        {boot.signed_in && (
                                            <NavLink to="/formations/mes-achats" onClick={() => setMenuOpen(false)} className={({ isActive }) => mobileRow(isActive)}>
                                                <ShoppingBag aria-hidden />{__('My purchases')}
                                            </NavLink>
                                        )}
                                        </>}
                                    </nav>
                                    <div className="grid shrink-0 gap-2 border-t border-[var(--ds-border-divider)] pt-3">
                                        {boot.signed_in ? (
                                            <>
                                                {!boot.buyer_only && (
                                                    <Button asChild className="w-full">
                                                        <a href="/app"><LayoutGrid />{__('My space')}</a>
                                                    </Button>
                                                )}
                                                <Button variant="outline" className="w-full" onClick={() => signOutPublic(signOutRedirect)}>
                                                    <LogOut />{__('Sign out')}
                                                </Button>
                                            </>
                                        ) : (
                                            <>
                                                {cta && (
                                                    <Button asChild className="w-full">
                                                        <SmartLink href={cta.href} data-demo-trigger={cta.demo} onClick={() => setMenuOpen(false)}>{cta.label}</SmartLink>
                                                    </Button>
                                                )}
                                                {boot.signup && cta?.href !== '/signup' && (
                                                    <Button asChild variant={cta ? 'outline' : undefined} className="w-full">
                                                        <SmartLink href="/signup" onClick={() => setMenuOpen(false)}>{__('Register your company')}</SmartLink>
                                                    </Button>
                                                )}
                                                <Button asChild variant="outline" className="w-full">
                                                    <SmartLink href={loginHref} onClick={() => setMenuOpen(false)}>{__('Sign in')}</SmartLink>
                                                </Button>
                                            </>
                                        )}
                                    </div>
                                </div>
                            </SheetContent>
                        </Dialog>
                    </div>
                </div>
            </header>

            {fullBleed ? (
                <main className="flex-1">{children}</main>
            ) : (
                <main className="mx-auto w-full max-w-6xl flex-1 px-4 py-6 sm:px-6 sm:py-8">{children}</main>
            )}

            {footer ?? (
            <footer className="mt-auto border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/60">
                <div className="mx-auto flex max-w-6xl flex-col gap-4 px-4 py-8 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                    <div className="grid gap-1">
                        <Link to="/" className="justify-self-start">
                            <Logo className="text-base" />
                        </Link>
                        <p className="text-xs text-[var(--ds-text-muted)]">
                            {__('AI tutorial studio, interactive e-learning and live agents for companies.')}
                        </p>
                    </div>
                    <nav className="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm text-[var(--ds-text-secondary)]" aria-label={__('Footer navigation')}>
                        <Link to="/" className="transition-colors hover:text-[var(--ds-text-primary)]">{__('Home')}</Link>
                        <Link to="/formations" className="transition-colors hover:text-[var(--ds-text-primary)]">{__('Courses')}</Link>
                        <a href="/verifier" className="transition-colors hover:text-[var(--ds-text-primary)]">{__('Verify a certificate')}</a>
                        <a href="/contact" className="transition-colors hover:text-[var(--ds-text-primary)]">{__('Contact')}</a>
                        {boot.signed_in
                            ? !boot.buyer_only && <a href="/app" className="transition-colors hover:text-[var(--ds-text-primary)]">{__('My space')}</a>
                            : <a href="/login" className="transition-colors hover:text-[var(--ds-text-primary)]">{__('Sign in')}</a>}
                        <a href="/securite" className="transition-colors hover:text-[var(--ds-text-primary)]">{__('Security')}</a>
                        {policyLinks().map(([key, href, label]) => <a key={key} href={href} className="transition-colors hover:text-[var(--ds-text-primary)]">{label}</a>)}
                        {boot.contact?.status && <a href={boot.contact.status} className="transition-colors hover:text-[var(--ds-text-primary)]">{__('Service status')}</a>}
                    </nav>
                </div>
            </footer>
            )}
        </div>
    );
}
