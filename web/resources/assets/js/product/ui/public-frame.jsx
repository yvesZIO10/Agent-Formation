import { useState } from 'react';
import { Link, NavLink } from 'react-router-dom';
import { Award, BookOpen, House, LayoutGrid, LogOut, Menu, ShoppingBag, ShoppingCart } from 'lucide-react';
import { __ } from '../../base/translate';
import { api, boot, cn } from '../lib';
import { Logo, ThemeToggle } from '../shell';
import { Button } from './button';
import { Dialog, SheetContent } from './dialog';
import { IconButton } from './icon-button';

const signOutPublic = async (redirect = '/formations') => {
    await api('POST', '/logout').catch(() => {});
    window.location.href = redirect;
};

const navPill = (active) => cn(
    'inline-flex h-9 items-center gap-1.5 rounded-md px-3 text-sm transition-colors duration-150',
    active ? 'bg-fill-2 font-medium text-label-1' : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
);

const mobileRow = (active) => cn(
    'flex h-10 items-center gap-2.5 rounded-lg px-3 text-sm transition-colors duration-150 [&_svg]:size-4 [&_svg]:shrink-0',
    active ? 'bg-fill-2 font-medium text-label-1' : 'text-label-1 hover:bg-fill-1',
);

/**
 * Shared public frame for the Landing Page (`/`) and the Open E-learning (`/formations*`):
 * sticky translucent header (mobile drawer so the brand name is never truncated),
 * consistent navigation, optional basket badge, and unified footer.
 */
export function PublicFrame({
    children,
    basketCount = 0,
    showBasket = true,
    fullBleed = false,
    signOutRedirect = '/formations',
}) {
    const [menuOpen, setMenuOpen] = useState(false);
    const loginHref = `/login?redirect=${encodeURIComponent(window.location.pathname + window.location.search)}`;

    return (
        <div className="flex min-h-dvh flex-col bg-background text-label-1">
            <header className="sticky top-0 z-30 border-b border-hairline bg-background/90 backdrop-blur-md">
                <div className="mx-auto flex h-14 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6">
                    <div className="flex min-w-0 items-center gap-6">
                        <Link to="/" aria-label={__('Home')} className="flex shrink-0 items-center">
                            <Logo className="whitespace-nowrap" />
                        </Link>
                        <nav className="hidden items-center gap-1 md:flex" aria-label={__('Main menu')}>
                            <NavLink to="/formations" end className={({ isActive }) => navPill(isActive)}>
                                {__('Courses')}
                            </NavLink>
                            <a href="/verifier" className={navPill(false)}>
                                {__('Verify a certificate')}
                            </a>
                        </nav>
                    </div>

                    {/* Desktop actions */}
                    <div className="hidden shrink-0 items-center gap-1.5 md:flex">
                        <ThemeToggle />
                        {(showBasket || basketCount > 0) && (
                            <Button asChild variant="ghost" size="sm">
                                <Link to="/formations/panier" aria-label={__('Basket')} data-testid="basket-link">
                                    <ShoppingCart />
                                    {basketCount > 0 && (
                                        <span className="rounded-full bg-primary px-1.5 text-xs font-semibold tabular-nums text-primary-foreground">
                                            {basketCount}
                                        </span>
                                    )}
                                </Link>
                            </Button>
                        )}
                        {boot.signed_in ? (
                            <>
                                <Button asChild variant="ghost" size="sm">
                                    <Link to="/formations/mes-achats" aria-label={__('My purchases')}>
                                        <ShoppingBag />{__('My purchases')}
                                    </Link>
                                </Button>
                                {!boot.buyer_only && (
                                    <Button asChild variant="outline" size="sm">
                                        <a href="/app">
                                            <LayoutGrid />{__('My space')}
                                        </a>
                                    </Button>
                                )}
                                <IconButton size="sm" label={__('Sign out')} onClick={() => signOutPublic(signOutRedirect)}>
                                    <LogOut />
                                </IconButton>
                            </>
                        ) : (
                            <>
                                <Button asChild variant="ghost" size="sm">
                                    <a href={loginHref}>{__('Sign in')}</a>
                                </Button>
                                {boot.signup && (
                                    <Button asChild size="sm">
                                        <a href="/signup">{__('Register your company')}</a>
                                    </Button>
                                )}
                            </>
                        )}
                    </div>

                    {/* Mobile actions: never truncate the brand logo */}
                    <div className="flex shrink-0 items-center gap-1 md:hidden">
                        {(showBasket || basketCount > 0) && (
                            <Button asChild variant="ghost" size="sm" className="px-2">
                                <Link to="/formations/panier" aria-label={__('Basket')} data-testid="basket-link-mobile">
                                    <ShoppingCart />
                                    {basketCount > 0 && (
                                        <span className="rounded-full bg-primary px-1.5 text-xs font-semibold tabular-nums text-primary-foreground">
                                            {basketCount}
                                        </span>
                                    )}
                                </Link>
                            </Button>
                        )}
                        <ThemeToggle />
                        <Dialog open={menuOpen} onOpenChange={setMenuOpen}>
                            <IconButton label={__('Open the menu')} onClick={() => setMenuOpen(true)}>
                                <Menu />
                            </IconButton>
                            <SheetContent title={__('Main menu')} className="w-72 max-w-[85vw] bg-ground">
                                <div className="flex h-full flex-col gap-4 p-4">
                                    <Link to="/" onClick={() => setMenuOpen(false)}>
                                        <Logo />
                                    </Link>
                                    <nav className="grid gap-1" aria-label={__('Main menu')}>
                                        <NavLink to="/" end onClick={() => setMenuOpen(false)} className={({ isActive }) => mobileRow(isActive)}>
                                            <House aria-hidden />{__('Home')}
                                        </NavLink>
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
                                                <span className="ml-auto rounded-full bg-primary px-2 py-0.5 text-xs font-semibold tabular-nums text-primary-foreground">
                                                    {basketCount}
                                                </span>
                                            )}
                                        </NavLink>
                                        {boot.signed_in && (
                                            <NavLink to="/formations/mes-achats" onClick={() => setMenuOpen(false)} className={({ isActive }) => mobileRow(isActive)}>
                                                <ShoppingBag aria-hidden />{__('My purchases')}
                                            </NavLink>
                                        )}
                                    </nav>
                                    <div className="mt-auto grid gap-2 border-t border-hairline pt-4">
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
                                                {boot.signup && (
                                                    <Button asChild className="w-full">
                                                        <a href="/signup">{__('Register your company')}</a>
                                                    </Button>
                                                )}
                                                <Button asChild variant="outline" className="w-full">
                                                    <a href={loginHref}>{__('Sign in')}</a>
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

            <footer className="mt-auto border-t border-hairline bg-surface/60">
                <div className="mx-auto flex max-w-6xl flex-col gap-4 px-4 py-8 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                    <div className="grid gap-1">
                        <Link to="/" className="justify-self-start">
                            <Logo className="text-base" />
                        </Link>
                        <p className="text-xs text-label-3">
                            {__('AI tutorial studio, interactive e-learning and live agents for companies.')}
                        </p>
                    </div>
                    <nav className="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm text-label-2" aria-label={__('Footer navigation')}>
                        <Link to="/" className="transition-colors hover:text-label-1">{__('Home')}</Link>
                        <Link to="/formations" className="transition-colors hover:text-label-1">{__('Courses')}</Link>
                        <a href="/verifier" className="transition-colors hover:text-label-1">{__('Verify a certificate')}</a>
                        {boot.signed_in
                            ? !boot.buyer_only && <a href="/app" className="transition-colors hover:text-label-1">{__('My space')}</a>
                            : <a href="/login" className="transition-colors hover:text-label-1">{__('Sign in')}</a>}
                        {boot.policies?.tos && <a href="/policies/terms" className="transition-colors hover:text-label-1">{__('Terms of service')}</a>}
                        {boot.policies?.privacy && <a href="/policies/privacy" className="transition-colors hover:text-label-1">{__('Privacy policy')}</a>}
                    </nav>
                </div>
            </footer>
        </div>
    );
}
