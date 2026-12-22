import { useState } from 'react';
import { IconMessageReply as MessageSquareReply, IconStar as Star } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, LoadError, Loading, useListTools } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Label, Textarea } from '../ui/input';
import { Card } from '../ui/misc';
import { HiddenNote, ReportButton } from './moderation';

const number = (n) => new Intl.NumberFormat(document.documentElement.lang, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(n);
const when = (s) => new Date(s * 1000).toLocaleDateString(document.documentElement.lang, { dateStyle: 'long' });

/** Five stars, as many filled as the value, rounded to the nearest. */
export function Stars({ value, className }) {
    const full = Math.round(value);
    return (
        <span className={cn('inline-flex items-center gap-0.5', className)} role="img" aria-label={__(':n out of 5', { n: number(value) })}>
            {[1, 2, 3, 4, 5].map((i) => (
                <Star key={i} className={cn('size-[1em]', i <= full ? 'fill-[var(--ds-yellow)] text-[var(--ds-yellow)]' : 'text-[var(--ds-text-muted)]')} aria-hidden />
            ))}
        </span>
    );
}

/** « ★ 4,5 (12) », on a card of the catalogue. */
export function RatingLine({ rating }) {
    if (!rating) {
        return null;
    }
    return (
        <span className="inline-flex items-center gap-1 text-xs text-[var(--ds-text-secondary)]" data-testid="rating">
            <Star className="size-3.5 fill-[var(--ds-yellow)] text-[var(--ds-yellow)]" aria-hidden />
            <span className="font-medium text-[var(--ds-text-primary)]">{number(rating.average)}</span>
            <span>({rating.count})</span>
        </span>
    );
}

/** The stars to give: five buttons, the keyboard and the pointer alike. */
function StarPicker({ value, onChange }) {
    const [hover, setHover] = useState(0);
    const shown = hover || value;
    const labels = [__('Poor'), __('Fair'), __('Good'), __('Very good'), __('Excellent')];
    return (
        <div className="flex items-center gap-3">
            <div role="radiogroup" aria-label={__('Your rating')} className="flex" onMouseLeave={() => setHover(0)}>
                {[1, 2, 3, 4, 5].map((i) => (
                    <button
                        key={i}
                        type="button"
                        role="radio"
                        aria-checked={value === i}
                        aria-label={__(':n out of 5', { n: i })}
                        onMouseEnter={() => setHover(i)}
                        onClick={() => onChange(i)}
                        className="rounded p-0.5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                    >
                        <Star className={cn('size-7 transition-colors duration-100', i <= shown ? 'fill-[var(--ds-yellow)] text-[var(--ds-yellow)]' : 'text-[var(--ds-text-muted)]')} aria-hidden />
                    </button>
                ))}
            </div>
            {shown > 0 && <span className="text-sm text-[var(--ds-text-secondary)]">{labels[shown - 1]}</span>}
        </div>
    );
}

/** The average, and how many of each star. */
function Summary({ data }) {
    return (
        <div className="grid items-center gap-5 sm:grid-cols-[auto_minmax(0,1fr)]">
            <div className="grid justify-items-start gap-1">
                <span className="text-4xl font-semibold tabular-nums">{number(data.average)}</span>
                <Stars value={data.average} className="text-base" />
                <span className="text-xs text-[var(--ds-text-muted)]">{data.count === 1 ? __('1 review') : __(':n reviews', { n: data.count })}</span>
            </div>
            <ul className="grid gap-1.5">
                {data.stars.map(({ star, count }) => (
                    <li key={star} className="grid grid-cols-[2.5rem_minmax(0,1fr)_2rem] items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                        <span className="inline-flex items-center gap-1">{star}<Star className="size-3 fill-[var(--ds-yellow)] text-[var(--ds-yellow)]" aria-hidden /></span>
                        <span className="h-2 overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                            <span className="block h-full rounded-full bg-[var(--ds-yellow)]" style={{ width: `${data.count ? (count / data.count) * 100 : 0}%` }} />
                        </span>
                        <span className="text-right tabular-nums">{count}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** One review, its stars, who and when, its text, and the answer under it. */
function Review({ review, children = null }) {
    return (
        <li className="grid gap-2 py-4 first:pt-0 last:pb-0" data-testid="review">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <Stars value={review.rating} className="text-sm" />
                <span className="text-sm font-medium">{review.author}</span>
                {review.mine && <span className="text-xs text-[var(--ds-brand)]">{__('Your review')}</span>}
                <span className="text-xs text-[var(--ds-text-muted)]">{when(review.updated_at)}</span>
            </div>
            {review.hidden && <HiddenNote />}
            {review.body && <p className="whitespace-pre-line break-words text-sm text-[var(--ds-text-secondary)]">{review.body}</p>}
            {review.reply && (
                <div className="ml-3 grid gap-1 border-l-2 border-[var(--ds-brand)]/40 pl-3">
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('Answer of :name · :date', { name: review.reply.by, date: when(review.reply.at) })}</p>
                    <p className="whitespace-pre-line break-words text-sm text-[var(--ds-text-secondary)]">{review.reply.body}</p>
                </div>
            )}
            {children}
        </li>
    );
}

/** Give, rewrite or remove one's review. */
function MyReview({ mine, path, onSaved }) {
    const [editing, setEditing] = useState(!mine);
    const [rating, setRating] = useState(mine?.rating ?? 0);
    const [body, setBody] = useState(mine?.body ?? '');
    const [busy, setBusy] = useState(false);
    const save = async () => {
        setBusy(true);
        try {
            onSaved((await api('PUT', path, { rating, body })).data);
            toast.success(mine ? __('Review saved.') : __('Thank you for your review.'));
            setEditing(false);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    if (!editing) {
        return (
            <div className="flex flex-wrap gap-2">
                <Button variant="outline" size="sm" onClick={() => setEditing(true)}>{__('Edit my review')}</Button>
                <ConfirmDialog
                    trigger={<Button variant="ghost" size="sm">{__('Remove my review')}</Button>}
                    title={__('Remove your review?')}
                    description={__('Its stars no longer count in the average.')}
                    confirm={__('Remove')}
                    onConfirm={async () => onSaved((await api('DELETE', path)).data)}
                />
            </div>
        );
    }
    return (
        <Card className="grid gap-4 p-4" data-testid="review-form">
            <div className="grid gap-2">
                <Label>{mine ? __('Your rating') : __('How was this course?')}</Label>
                <StarPicker value={rating} onChange={setRating} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="review-body">{__('Your review')} <span className="font-normal text-[var(--ds-text-muted)]">{`(${__('optional')})`}</span></Label>
                <Textarea id="review-body" value={body} rows={3} maxLength={2000} placeholder={__('What helped you, what was missing.')} onChange={(e) => setBody(e.target.value)} />
                <p className="text-xs text-[var(--ds-text-muted)]">{__('Signed with your first name and initial, for your colleagues.')}</p>
            </div>
            <div className="flex flex-wrap justify-end gap-2">
                {mine && <Button variant="ghost" onClick={() => setEditing(false)}>{__('Cancel')}</Button>}
                <Button busy={busy} disabled={rating === 0} onClick={save}>{mine ? __('Save') : __('Publish my review')}</Button>
            </div>
        </Card>
    );
}

/**
 * The reviews on the page of a course (lot 6, palier 5, PR 2): the average and its stars, one's own review
 * once a lesson is finished, then the others.
 */
export function CourseReviews({ path, readOnly = false }) {
    const reviews = `${path}/reviews`;
    const { data, reload } = useResource(() => api('GET', reviews), reviews);
    const [fresh, setFresh] = useState(null);
    const state = fresh ?? data?.data;
    if (!state) {
        return null;
    }
    const others = state.reviews.filter((r) => !r.mine);
    // On the shop window, with no review yet, nothing to show.
    if (readOnly && state.count === 0) {
        return null;
    }
    return (
        <section id="avis" className="grid scroll-mt-6 gap-4" data-testid="course-reviews">
            <h2 className="font-sans text-base font-semibold">{__('Reviews')}</h2>
            {state.count > 0 && <Summary data={state} />}
            {state.mine && <ul><Review review={state.mine} /></ul>}
            {state.can_review
                ? <MyReview key={state.mine?.id ?? 'new'} mine={state.mine} path={reviews} onSaved={(d) => { setFresh(d); reload(); }} />
                : !state.mine && !readOnly && <p className="text-sm text-[var(--ds-text-muted)]">{__('Finish a lesson to give your review.')}</p>}
            {others.length > 0 && (
                <ul className="grid divide-y divide-[var(--ds-border-divider)]">
                    {others.map((r) => <Review key={r.id} review={r}>{!readOnly && <span className="justify-self-start"><ReportButton path={path} kind="review" id={r.id} /></span>}</Review>)}
                </ul>
            )}
        </section>
    );
}

/** The answer of who builds the course, under one review. */
function ReplyForm({ review, path, onSaved }) {
    const [open, setOpen] = useState(false);
    const [text, setText] = useState(review.reply?.body ?? '');
    const [busy, setBusy] = useState(false);
    const send = async (value) => {
        setBusy(true);
        try {
            onSaved((await api('PUT', `${path}/${review.id}/reply`, { reply: value })).data);
            toast.success(value.trim() === '' ? __('Answer removed.') : __('Answer published: its author is told.'));
            setOpen(false);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    if (!open) {
        return (
            <Button variant="ghost" size="sm" className="justify-self-start" onClick={() => setOpen(true)}>
                <MessageSquareReply />{review.reply ? __('Edit the answer') : __('Answer')}
            </Button>
        );
    }
    return (
        <div className="grid gap-2">
            <Textarea value={text} rows={3} maxLength={2000} autoFocus placeholder={__('Thank, explain, say what will change.')} onChange={(e) => setText(e.target.value)} />
            <div className="flex flex-wrap justify-end gap-2">
                {review.reply && <Button variant="ghost" size="sm" disabled={busy} onClick={() => send('')}>{__('Remove the answer')}</Button>}
                <Button variant="ghost" size="sm" onClick={() => setOpen(false)}>{__('Cancel')}</Button>
                <Button size="sm" busy={busy} disabled={text.trim() === ''} onClick={() => send(text)}>{__('Publish the answer')}</Button>
            </div>
        </div>
    );
}

/** The reviews of a course in its builder: the average, every review, an answer under each. */
export function CourseReviewsEditor({ coursePath }) {
    const path = `${coursePath}/reviews`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), path);
    const [fresh, setFresh] = useState(null);
    const state = fresh ?? data?.data;
    const list = useListTools({ text: (r) => `${r.author ?? ''} ${r.body ?? ''}`, title: (r) => r.author, placeholder: 'Rechercher un avis : auteur ou texte', testId: 'reviews-tools' });
    return (
        <div className="grid max-w-3xl gap-5" data-testid="reviews-editor">
            <p className="text-sm text-[var(--ds-text-secondary)]">{__('The learners give their review once a lesson is finished. You answer once under each; its author is told.')}</p>
            {loading && !data && <Loading rows={2} />}
            {error && <LoadError error={error} retry={reload} />}
            {state && state.count === 0 && <p className="text-sm text-[var(--ds-text-muted)]">{__('No review yet.')}</p>}
            {state && state.count > 0 && (
                <>
                    <Summary data={state} />
                    {list.tools(state.reviews.length)}
                    {list.apply(state.reviews).length === 0 && <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
                    <ul className="grid divide-y divide-[var(--ds-border-divider)]">
                        {list.apply(state.reviews).map((r) => (
                            <Review key={r.id} review={{ ...r, mine: false }}>
                                <ReplyForm key={r.reply?.at ?? 0} review={r} path={path} onSaved={setFresh} />
                            </Review>
                        ))}
                    </ul>
                </>
            )}
        </div>
    );
}
