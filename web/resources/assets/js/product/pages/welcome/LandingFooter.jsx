import { Link } from 'react-router-dom';
import { __ } from '../../../base/translate';
import { boot } from '../../lib';
import { Logo } from '../../shell';

const link = 'w-fit text-sm text-[#66645E] transition-colors duration-150 hover:text-[#111111] dark:text-[#A1A1AA] dark:hover:text-white';

/** A link of the footer: inside the single-page app when `to`, a plain address otherwise. */
function Item({ to, href, children }) {
    return <li>{to ? <Link to={to} className={link}>{children}</Link> : <a href={href} className={link}>{children}</a>}</li>;
}

function Column({ title, children }) {
    return (
        <nav aria-label={title} className="grid content-start gap-4">
            <h3 className="inline-flex items-center gap-2 font-mono text-[10px] font-medium uppercase tracking-[0.12em] text-[#111111] dark:text-white/90">
                <span className="size-1.5 bg-[#FA5D19]" aria-hidden="true" />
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
        <footer className="mt-auto border-t border-[#E5E4DF] bg-[#F8F7F4] text-[#111111] dark:border-white/[0.08] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]" data-testid="landing-footer">
            <div className="mx-auto max-w-6xl overflow-hidden border-x border-[#E5E4DF] dark:border-white/[0.08]">
                <div className="landing-dotband h-7 border-b border-[#E5E4DF] dark:border-white/[0.08]" aria-hidden="true" />

                <div className="grid gap-10 px-4 py-14 sm:px-8 lg:grid-cols-12">
                    <div className="grid content-start gap-3 lg:col-span-5">
                        <Link to="/" className="justify-self-start"><Logo className="text-xl" /></Link>
                        <p className="max-w-xs text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">
                            {__('AI tutorial studio, interactive e-learning and live agents for companies.')}
                        </p>
                    </div>
                    <div className="grid grid-cols-2 gap-8 sm:grid-cols-3 lg:col-span-7">
                        <Column title={__('Product')}>
                            <Item href="#productions">{__('The four productions')}</Item>
                            <Item href="#comment-ca-marche">{__('How it works')}</Item>
                            <Item href="#securite">{__('Security')}</Item>
                            <Item href="#tarifs">{__('Pricing')}</Item>
                            <Item href="#questions">{__('Questions')}</Item>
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
                            {boot.policies?.tos && <Item href="/policies/terms">{__('Terms of service')}</Item>}
                            {boot.policies?.privacy && <Item href="/policies/privacy">{__('Privacy policy')}</Item>}
                        </Column>
                    </div>
                </div>

                <div
                    aria-hidden="true"
                    className="select-none whitespace-nowrap px-4 text-center font-editorial text-[22vw] leading-[0.8] tracking-[-0.03em] text-[#111111]/[0.07] sm:px-8 lg:text-[232px] dark:text-white/[0.07]"
                >
                    {boot.site_name}
                </div>
            </div>
        </footer>
    );
}
