import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconSchool as GraduationCap, IconShoppingCart as ShoppingCart, IconTicket as TicketPercent, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Loading } from '../common';
import { api, boot, humanError } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Card } from '../ui/misc';
import { Input } from '../ui/input';
import { price } from '../admin/lib';
import { Frame } from './market';
import { load, removeFromBasket, useBasket } from './basket-state';

/** « Basket »: the courses kept, their total, and one payment for all of them. */
export function BasketPage() {
    const basket = useBasket();
    const [paying, setPaying] = useState(false);
    // A coupon typed here (PR 6): the platform says what it lowers; it is sent again with the payment.
    const [typed, setTyped] = useState('');
    const [coupon, setCoupon] = useState(null);
    const [checking, setChecking] = useState(false);
    const ids = basket?.courses.map((c) => c.id).join(',') ?? '';
    const priced = async (code) => (await api('GET', `/api/market/cards?ids=${ids}&coupon=${encodeURIComponent(code)}`)).data;
    const apply = async () => {
        setChecking(true);
        try {
            const courses = await priced(typed.trim());
            setCoupon({ code: typed.trim().toUpperCase(), courses });
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setChecking(false);
        }
    };
    // The basket changed: the coupon is checked again on what it holds.
    useEffect(() => {
        if (!coupon || !ids) {
            return;
        }
        priced(coupon.code).then((courses) => setCoupon((c) => c && { ...c, courses })).catch(() => setCoupon(null));
    }, [ids]); // eslint-disable-line react-hooks/exhaustive-deps
    const shown = coupon?.courses ?? basket?.courses ?? [];
    const total = shown.reduce((sum, c) => sum + c.price, 0);
    const before = shown.reduce((sum, c) => sum + (c.list_price ?? c.price), 0);
    const pay = async () => {
        if (!boot.signed_in) {
            window.location.href = `/formations/inscription?redirect=${encodeURIComponent('/formations/panier')}`;
            return;
        }
        setPaying(true);
        try {
            window.location.href = (await api('POST', '/api/market/purchases', { listings: basket.courses.map((c) => c.id), coupon: coupon?.code ?? null })).data.url;
        } catch (e) {
            toast.error(humanError(e));
            setPaying(false);
            load().catch(() => {});
        }
    };
    const remove = async (id) => {
        try {
            await removeFromBasket(id);
        } catch (e) {
            toast.error(humanError(e));
        }
    };

    return (
        <Frame>
            <div className="grid gap-1 pb-6">
                <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">{__('Basket')}</h1>
                <p className="text-sm text-[var(--ds-text-secondary)]">{__('The courses you keep, paid at once.')}</p>
            </div>
            {basket === null && <Loading />}
            {basket && basket.courses.length === 0 && (
                <EmptyState icon={ShoppingCart} title={__('Your basket is empty')} action={<Button asChild><Link to="/formations">{__('See the courses on sale')}</Link></Button>}>
                    {__('Add courses from their page, then pay them at once.')}
                </EmptyState>
            )}
            {basket && basket.courses.length > 0 && (
                <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <ul className="grid gap-3" data-testid="basket">
                        {shown.map((course) => (
                            <li key={course.id}>
                                <Card className="flex items-center gap-4 p-3">
                                    <Link to={`/formations/${course.id}`} className="relative aspect-video w-28 shrink-0 overflow-hidden rounded-lg bg-[var(--ds-fill-nav-active)]">
                                        {course.poster_url
                                            ? <img src={course.poster_url} alt="" className="size-full object-cover" />
                                            : <GraduationCap className="absolute inset-0 m-auto size-6 text-[var(--ds-text-muted)]" aria-hidden />}
                                    </Link>
                                    <div className="grid min-w-0 flex-1 gap-0.5">
                                        <Link to={`/formations/${course.id}`} className="truncate font-medium hover:text-[var(--ds-brand)]">{course.title}</Link>
                                        <span className="truncate text-xs text-[var(--ds-text-secondary)]">{course.company}</span>
                                    </div>
                                    <span className="grid justify-items-end">
                                        {course.coupon && <span className="text-xs tabular-nums text-[var(--ds-text-muted)] line-through">{price(course.list_price)}</span>}
                                        <span className="text-sm font-semibold tabular-nums">{price(course.price)}</span>
                                    </span>
                                    <IconButton size="sm" label={__('Remove from the basket')} onClick={() => remove(course.id)}><Trash2 /></IconButton>
                                </Card>
                            </li>
                        ))}
                    </ul>
                    <Card className="grid gap-4 p-4 lg:sticky lg:top-4">
                        <div className="flex items-baseline justify-between gap-3">
                            <span className="text-sm text-[var(--ds-text-secondary)]">{basket.courses.length === 1 ? __('1 course') : __(':n courses', { n: basket.courses.length })}</span>
                            <span className="grid justify-items-end">
                                {before > total && <span className="text-xs tabular-nums text-[var(--ds-text-muted)] line-through">{price(before)}</span>}
                                <span className="text-xl font-semibold tabular-nums" data-testid="basket-total">{price(total)}</span>
                            </span>
                        </div>
                        {coupon
                            ? (
                                <p className="flex items-center gap-2 text-sm" data-testid="basket-coupon">
                                    <TicketPercent className="size-4 text-[var(--ds-brand)]" aria-hidden />
                                    <span className="min-w-0 flex-1">{__('Coupon :code applied', { code: coupon.code })}</span>
                                    <IconButton size="sm" label={__('Remove the coupon')} onClick={() => { setCoupon(null); setTyped(''); }}><X /></IconButton>
                                </p>
                            )
                            : (
                                <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); apply(); }}>
                                    <Input value={typed} maxLength={32} onChange={(e) => setTyped(e.target.value)} placeholder={__('Coupon code')} aria-label={__('Coupon code')} className="h-9" />
                                    <Button type="submit" variant="outline" busy={checking} disabled={typed.trim().length < 3}>{__('Apply')}</Button>
                                </form>
                            )}
                        <Button busy={paying} onClick={pay} data-testid="basket-pay">{__('Pay')}</Button>
                        <p className="text-xs text-[var(--ds-text-muted)]">{__('One payment through Paystack, by card or mobile money.')}</p>
                    </Card>
                </div>
            )}
        </Frame>
    );
}
