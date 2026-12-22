import { Link, useParams } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { markdownToProductHtml } from '../../base/markdown';
import { EmptyState } from '../common';
import { boot } from '../lib';
import { Logo, ThemeToggle } from '../shell';
import { Button } from '../ui/button';
import { Card, badgeLink } from '../ui/misc';

const titles = () => ({
    privacy: __('Privacy policy'),
    tos: __('Terms of service'),
    terms: __('Terms of service'),
    refund: __('Refund policy'),
    legal: __('Legal notice'),
    dpa: __('Data processing agreement'),
});

/** Legal policy pages (privacy, terms, refund, legal notice, DPA), rendered in the product shell without legacy Alpine/Twig. */
export function Policy() {
    const { policy } = useParams();
    const page = boot.policy_page;
    const slug = page?.slug || policy;
    const title = titles()[slug];
    const content = page?.content || '';

    return (
        <div className="min-h-dvh bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
            <header className="border-b border-[var(--ds-border-divider)]">
                <div className="mx-auto flex max-w-4xl items-center justify-between gap-3 px-4 py-3">
                    <Link to="/" className="min-w-0"><Logo className="min-w-0" /></Link>
                    <div className="flex shrink-0 items-center gap-2">
                        <ThemeToggle />
                        <Button asChild variant="outline" size="sm"><Link to="/">{__('Back to home')}</Link></Button>
                    </div>
                </div>
            </header>
            <main className="mx-auto max-w-3xl px-4 py-8 sm:px-6 sm:py-12">
                <Link to="/" className={`${badgeLink} mb-4`}>
                    <ArrowLeft className="size-4" aria-hidden />
                    {__('Back to home')}
                </Link>
                {!title || !content.trim() ? (
                    <EmptyState
                        title={__('Page not found')}
                        action={<Button asChild><Link to="/">{__('Back to home')}</Link></Button>}
                    >
                        {__('The page you are looking for does not exist.')}
                    </EmptyState>
                ) : (
                    <Card className="p-5 sm:p-8">
                        <h1 className="mb-6 text-2xl font-semibold tracking-tight sm:text-3xl">{title}</h1>
                        <div
                            className="prose-thread min-w-0 break-words text-sm leading-relaxed sm:text-base"
                            // Markdown is sanitized by markdownToProductHtml.
                            // eslint-disable-next-line react/no-danger
                            dangerouslySetInnerHTML={{ __html: markdownToProductHtml(content) }}
                        />
                    </Card>
                )}
            </main>
        </div>
    );
}
