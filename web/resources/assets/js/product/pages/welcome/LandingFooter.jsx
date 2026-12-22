import { Link } from 'react-router-dom';
import { __ } from '../../../base/translate';
import { boot } from '../../lib';
import { modulePages, modulePath } from '../modules/content';
import { solutionPages, solutionPath } from '../solutions/content';
import { Logo } from '../../ui/brand';
import { badgeLink } from '../../ui/misc';
import { policyLinks, SmartLink } from '../../ui/public-frame';

const NETWORKS = { linkedin: 'LinkedIn', youtube: 'YouTube', facebook: 'Facebook', instagram: 'Instagram', x: 'X', tiktok: 'TikTok', telegram: 'Telegram', discord: 'Discord', github: 'GitHub', vk: 'VK' };

const link = 'w-fit text-sm text-[var(--ds-text-secondary)] transition-colors duration-150 hover:text-[var(--ds-text-primary)] dark:text-[var(--ds-text-secondary)] dark:hover:text-white';

/** A link of the footer: SPA `<Link>` for internal showcase routes, plain `<a>` for anchors/external/app. */
function Item({ to, href, children }) {
    return <li><SmartLink to={to} href={href} className={link}>{children}</SmartLink></li>;
}

function PolicyItems() {
    return policyLinks().map(([key, href, label]) => <Item key={key} href={href}>{label}</Item>);
}

function Column({ title, children }) {
    return (
        <nav aria-label={title} className="grid content-start gap-3.5">
            <h3 className="text-xs font-semibold text-[var(--ds-text-primary)]">
                {title}
            </h3>
            <ul className="grid gap-2.5">{children}</ul>
        </nav>
    );
}

/**
 * The footer of the landing page: where to go from here, in three columns, over the name of the product written
 * across the page. The other public pages keep the short footer of PublicFrame.
 */
export function LandingFooter() {
    return (
        <footer className="mt-auto border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]" data-testid="landing-footer">
            <div className="mx-auto max-w-6xl overflow-hidden">
                <div className="grid gap-10 px-4 py-14 sm:px-8 lg:grid-cols-12">
                    <div className="grid content-start gap-3 lg:col-span-3">
                        <Link to="/" className="justify-self-start"><Logo className="text-xl" /></Link>
                        <p className="max-w-xs text-sm leading-6 text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]">
                            {__('Software tutorials filmed by an AI and kept up to date, for companies.')}
                        </p>
                        {/* the networks set in Settings › Public details */}
                        <div className="flex flex-wrap gap-1.5">
                            {Object.entries(NETWORKS).filter(([key]) => boot.links?.[key]).map(([key, label]) => (
                                <a key={key} href={boot.links[key]} target="_blank" rel="noopener noreferrer" className={badgeLink}>{label}</a>
                            ))}
                        </div>
                    </div>
                    <div className="grid grid-cols-2 gap-8 sm:grid-cols-3 md:grid-cols-6 lg:col-span-9">
                        <Column title={__('Product')}>
                            <Item href="/">{__('Filmed tutorials')}</Item>
                            {modulePages().map((p) => <Item key={p.slug} href={modulePath(p.slug)}>{p.name}</Item>)}
                        </Column>
                        <Column title={__('Solutions')}>
                            {solutionPages().map((s) => <Item key={s.slug} href={solutionPath(s.slug)}>{s.name}</Item>)}
                        </Column>
                        <Column title={boot.site_name}>
                            <Item href="/#pilote">{__('Pilot programme')}</Item>
                            <Item href="/#comment-ca-marche">{__('How it works')}</Item>
                            <Item href="/tarifs">{__('Pricing')}</Item>
                            <Item href="/#questions">{__('Questions')}</Item>
                            <Item href="/aide">{__('Help centre')}</Item>
                            <Item href="/guides">{__('Guides')}</Item>
                            <Item href="/nouveautes">{__('What\'s new')}</Item>
                            <Item href="/webinaires">{__('Webinars')}</Item>
                            <Item href="/contact">{__('Contact')}</Item>
                        </Column>
                        <Column title={__('Courses')}>
                            <Item to="/formations">{__('Explore open courses')}</Item>
                            <Item href="/verifier">{__('Verify a certificate')}</Item>
                        </Column>
                        <Column title={__('Your space')}>
                            {boot.signed_in
                                ? !boot.buyer_only && <Item href="/app">{__('My space')}</Item>
                                : <Item href="/login">{__('Sign in')}</Item>}
                            {!boot.signed_in && boot.signup && <Item href="/signup">{__('Register your company')}</Item>}
                        </Column>
                        <Column title={__('Trust')}>
                            <Item href="/securite">{__('Security')}</Item>
                            <PolicyItems />
                            {boot.contact?.status && <Item href={boot.contact.status}>{__('Service status')}</Item>}
                        </Column>
                    </div>
                </div>

                <div
                    aria-hidden="true"
                    className="select-none whitespace-nowrap px-4 text-center font-editorial text-[22vw] leading-[0.8] tracking-[-0.03em] text-[var(--ds-text-primary)]/[0.07] sm:px-8 lg:text-[232px] dark:text-white/[0.07]"
                >
                    {boot.site_name}
                </div>
            </div>
        </footer>
    );
}
