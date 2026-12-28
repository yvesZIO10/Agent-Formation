import { useEffect, useMemo, useState } from 'react';
import { api, canManage, canSeeTeams } from './lib';
import { useSession } from './shell';
import { buildBrandKitSnapshot } from '../editor/visuals/visual-brand-kit.js';

const BRAND_KIT_UPDATED_EVENT = 'demobox:brand-kit-updated';
const kitCache = new Map();
const inflight = new Map();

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

const openBrandKit = () => window.open('/app/brand-kit', '_blank', 'noopener');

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

    useEffect(() => {
        if (!allowed) {
            setKit(null);
            return undefined;
        }
        let alive = true;
        if (kitCache.has(workspaceId)) {
            setKit(kitCache.get(workspaceId));
        } else {
            fetchWorkspaceBrandKit(workspaceId).then((data) => {
                if (!alive) return;
                setKit(data);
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

    return { brandTheme, configure: canConfigure ? openBrandKit : null };
}
