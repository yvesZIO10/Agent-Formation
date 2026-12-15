import { useEffect, useMemo, useState } from 'react';
import { api, canManage, canSeeTeams } from '../lib';
import { useSession } from '../shell';
import { buildBrandKitSnapshot } from './visual-brand-kit.js';

const BRAND_KIT_UPDATED_EVENT = 'demobox:brand-kit-updated';
const kitCache = new Map();
const inflight = new Map();
const loadedGoogleFonts = new Set();

const SYSTEM_FONTS = new Set([
    'inter', 'arial', 'helvetica', 'helvetica neue', 'georgia', 'times new roman',
    'verdana', 'tahoma', 'trebuchet ms', 'courier new', 'system-ui', 'sans-serif',
    'serif', 'monospace', 'ui-sans-serif', 'ui-serif', 'ui-monospace', 'segoe ui',
]);

/** Broadcast a Brand Kit update from `/app/brand-kit` so all mounted visual pickers refresh immediately. */
export function notifyBrandKitUpdated(workspaceId, kit) {
    if (!workspaceId) return;
    if (kit) {
        kitCache.set(workspaceId, kit);
    } else {
        kitCache.delete(workspaceId);
    }
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent(BRAND_KIT_UPDATED_EVENT, {
            detail: { workspaceId, kit },
        }));
    }
}

/** Lazily load any non-system Google Fonts specified by a visual's Brand Kit snapshot. */
export function ensureBrandFontsLoaded(brandKit) {
    if (typeof document === 'undefined' || !brandKit) return;
    const families = [brandKit.headingFont, brandKit.bodyFont, brandKit.monoFont]
        .filter((f) => typeof f === 'string' && f.trim())
        .map((f) => f.split(',')[0].replace(/^["']|["']$/g, '').trim())
        .filter((f) => f && !SYSTEM_FONTS.has(f.toLowerCase()) && !loadedGoogleFonts.has(f.toLowerCase()));

    if (families.length === 0) return;

    for (const fam of families) {
        loadedGoogleFonts.add(fam.toLowerCase());
        const encoded = encodeURIComponent(fam).replace(/%20/g, '+');
        const href = `https://fonts.googleapis.com/css2?family=${encoded}:wght@400;500;600;700&display=swap`;
        if (document.querySelector(`link[data-brand-font="${fam.toLowerCase()}"]`)) continue;
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        link.setAttribute('data-brand-font', fam.toLowerCase());
        document.head.appendChild(link);
    }
}

function fetchWorkspaceBrandKit(workspaceId) {
    if (kitCache.has(workspaceId)) {
        return Promise.resolve(kitCache.get(workspaceId));
    }
    if (inflight.has(workspaceId)) {
        return inflight.get(workspaceId);
    }
    const req = api('GET', `/api/workspaces/${workspaceId}/brand-kit`)
        .then((res) => {
            const kit = res?.data || null;
            if (kit) kitCache.set(workspaceId, kit);
            return kit;
        })
        .catch(() => null)
        .finally(() => {
            inflight.delete(workspaceId);
        });
    inflight.set(workspaceId, req);
    return req;
}

/**
 * Shared React hook fetching & caching the active workspace's Brand Kit (single request per workspace)
 * and converting it into a ready-to-apply `brandTheme` snapshot for visuals & slides.
 */
export function useWorkspaceBrandKit() {
    const session = useSession();
    const workspace = session?.workspace || null;
    const workspaceId = workspace?.id || null;
    const allowed = Boolean(workspaceId) && canSeeTeams(session?.role);
    const canConfigure = Boolean(workspaceId) && canManage(session?.role);

    const [kit, setKit] = useState(() => (allowed ? kitCache.get(workspaceId) || null : null));
    const [loading, setLoading] = useState(Boolean(allowed && !kitCache.has(workspaceId)));

    useEffect(() => {
        if (!allowed) {
            setKit(null);
            setLoading(false);
            return undefined;
        }
        let alive = true;
        if (kitCache.has(workspaceId)) {
            setKit(kitCache.get(workspaceId));
            setLoading(false);
        } else {
            setLoading(true);
            fetchWorkspaceBrandKit(workspaceId).then((data) => {
                if (!alive) return;
                setKit(data);
                setLoading(false);
            });
        }

        const onUpdated = (e) => {
            if (e?.detail?.workspaceId === workspaceId) {
                setKit(e.detail.kit || null);
            }
        };
        window.addEventListener(BRAND_KIT_UPDATED_EVENT, onUpdated);
        return () => {
            alive = false;
            window.removeEventListener(BRAND_KIT_UPDATED_EVENT, onUpdated);
        };
    }, [allowed, workspaceId]);

    const brandTheme = useMemo(
        () => buildBrandKitSnapshot(kit, workspace),
        [kit, workspace],
    );

    return {
        kit,
        brandTheme,
        loading,
        hasBrandKit: Boolean(brandTheme),
        canConfigure,
        workspaceId,
    };
}
