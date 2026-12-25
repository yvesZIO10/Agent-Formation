import { useEffect, useState } from 'react';
import { api, boot } from '../lib';

/**
 * The basket of the market place (lot 6, palier 6, PR 4). Signed in, it is kept by the platform; a visitor's stays
 * in their browser, its sheets by id, and joins their account once signed in. One state for every page, so that
 * the count of the header follows what a page adds.
 */
const KEY = 'market-basket';
const empty = { courses: [], total: 0 };
let state = null;
const listeners = new Set();

const kept = () => {
    try {
        const ids = JSON.parse(localStorage.getItem(KEY) || '[]');
        return Array.isArray(ids) ? ids.filter((id) => typeof id === 'string') : [];
    } catch {
        return [];
    }
};
const keep = (ids) => {
    try {
        if (ids.length) {
            localStorage.setItem(KEY, JSON.stringify(ids));
        } else {
            localStorage.removeItem(KEY);
        }
    } catch {
        // Kept for this page only.
    }
};
const publish = (next) => {
    state = next;
    listeners.forEach((listener) => listener(next));
    return next;
};

/** A visitor's basket, as the shop window still sells it: what is no longer on sale leaves it. */
async function visitorBasket(ids) {
    const courses = ids.length ? (await api('GET', `/api/market/cards?ids=${ids.join(',')}`)).data : [];
    keep(courses.map((c) => c.id));
    return { courses, total: courses.reduce((sum, c) => sum + c.price, 0) };
}

export async function load() {
    if (!boot.signed_in) {
        return publish(await visitorBasket(kept()));
    }
    // Signed in: what was kept in the browser joins the account.
    const local = kept();
    const { data } = local.length ? await api('PUT', '/api/market/basket', { listings: local }) : await api('GET', '/api/market/basket');
    keep([]);
    return publish(data);
}

export async function addToBasket(id) {
    if (!boot.signed_in) {
        return publish(await visitorBasket([...new Set([...kept(), id])]));
    }
    return publish((await api('PUT', '/api/market/basket', { listings: [id] })).data);
}

export async function removeFromBasket(id) {
    if (!boot.signed_in) {
        return publish(await visitorBasket(kept().filter((one) => one !== id)));
    }
    return publish((await api('DELETE', `/api/market/basket/${id}`)).data);
}

/** The basket, read once for the page and shared with the others. */
export function useBasket() {
    const [current, setCurrent] = useState(state);
    useEffect(() => {
        listeners.add(setCurrent);
        if (state === null) {
            load().catch(() => publish(empty));
        }
        return () => listeners.delete(setCurrent);
    }, []);
    return current;
}
