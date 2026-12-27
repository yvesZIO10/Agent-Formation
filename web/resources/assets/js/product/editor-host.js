/** The services of DemoBox given to the editor (`../editor/host.js`). */
import { useMemo } from 'react';
import { configureEditor } from '../editor/host.js';
import { api, canSeeTeams, humanError } from './lib';
import { useSession } from './shell';
import { useWorkspaceBrandKit } from './use-brand-kit.js';

configureEditor({
    generateVisual: async (space, request) => (await api('POST', `/api/workspaces/${space}/visuals/generate`, request))?.data,
    useBrandKit: useWorkspaceBrandKit,
    errorMessage: humanError,
    useBoards: (space) => {
        const session = useSession();
        const allowed = Boolean(space) && canSeeTeams(session?.role);
        return useMemo(() => (allowed ? {
            load: async () => (await api('GET', `/api/workspaces/${space}/visuals/boards`))?.data?.boards,
            save: (boards) => api('PUT', `/api/workspaces/${space}/visuals/boards`, { boards }),
        } : null), [allowed, space]);
    },
});
