import { useEffect, useState } from 'react';
import { api } from '../../lib';

let loaded = null;

/**
 * The prices of the public site, from the active plans of the administration (/api/public/pricing):
 * `{ plans: { monthly?: { id, title, creator, learner }, yearly?: … }, items: [...] }`, in minor units.
 */
export function usePricing() {
    const [pricing, setPricing] = useState(null);
    useEffect(() => {
        if (!loaded) {
            loaded = api('GET', '/api/public/pricing').catch(() => {
                loaded = null;
                return { plans: {}, items: [] };
            });
        }
        let live = true;
        loaded.then((data) => live && setPricing(data));
        return () => { live = false; };
    }, []);
    return pricing;
}
