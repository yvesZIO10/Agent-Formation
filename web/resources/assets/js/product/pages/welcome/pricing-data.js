import { useEffect, useState } from 'react';
import { api } from '../../lib';

let loaded = null;

/**
 * The prices of the public site, from the active plans of the administration (/api/public/pricing): { plans:
 * { monthly?: { creator, learner, minute }, yearly?: … } }, in minor units. Read once for the page; null meanwhile.
 */
export function usePricing() {
    const [pricing, setPricing] = useState(null);
    useEffect(() => {
        loaded ??= api('GET', '/api/public/pricing').catch(() => ({ plans: {} }));
        let live = true;
        loaded.then((data) => live && setPricing(data));
        return () => { live = false; };
    }, []);
    return pricing;
}
