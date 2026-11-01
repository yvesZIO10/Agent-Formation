import api from './agent-api.js';
import { __ } from '../base/translate.js';

/**
 * The workspace owner's positions and who sees which Agent (trou n°3).
 * One store, read by the « Positions » and « Agents » blocks and by the
 * position menu of each member. Every change saves the whole setting.
 */
export function agentAccess() {
    return {
        loaded: false,
        failed: false,
        positions: [],
        members: {},
        agents: {},
        agentList: [],
        memberList: [],
        teamList: [],
        draft: null,
        open: null,
        saving: Promise.resolve(),
        turn: 0,

        async load() {
            try {
                this.apply((await api.get('/missions/agent-access')).data);
                this.failed = false;
            } catch (_) {
                this.failed = true;
            }
            this.loaded = true;
        },

        apply(data) {
            this.positions = data.positions || [];
            this.members = Array.isArray(data.members) ? {} : (data.members || {});
            this.agents = Array.isArray(data.agents) ? {} : (data.agents || {});
            this.agentList = data.agent_list || [];
            this.memberList = data.member_list || [];
            this.teamList = data.team_list || [];
        },

        save() {
            // A later change is already on screen: an earlier answer must not undo it.
            const turn = ++this.turn;
            this.saving = this.saving.then(() => api.post('/missions/agent-access', {
                positions: this.positions, members: this.members, agents: this.agents,
            })).then(
                (response) => { if (turn === this.turn) this.apply(response.data); },
                () => {
                    window.toast?.error(__('The change couldn’t be saved. Reload the page and try again.'));
                    return this.load();
                },
            );
            return this.saving;
        },

        edit(position = null) {
            this.draft = position ? { ...position } : { id: crypto.randomUUID(), name: '', description: '', isNew: true };
        },

        submitDraft() {
            const name = this.draft.name.trim();
            if (!name) return;
            const position = { id: this.draft.id, name, description: this.draft.description.trim() };
            const index = this.positions.findIndex((item) => item.id === position.id);
            if (index === -1) this.positions.push(position);
            else this.positions.splice(index, 1, position);
            this.draft = null;
            this.save();
        },

        remove(position) {
            this.positions = this.positions.filter((item) => item.id !== position.id);
            for (const [userId, positionId] of Object.entries(this.members)) {
                if (positionId === position.id) delete this.members[userId];
            }
            for (const audience of Object.values(this.agents)) {
                audience.positions = (audience.positions || []).filter((id) => id !== position.id);
            }
            this.save();
        },

        positionOf(userId) {
            return this.members[userId] || '';
        },

        setPosition(userId, positionId) {
            if (positionId) this.members[userId] = positionId;
            else delete this.members[userId];
            this.save();
        },

        member(userId) {
            return this.memberList.find((m) => m.id === userId) || {};
        },

        /** Trou n°5 : the owner changes a member's role; it saves at once. */
        async setRole(userId, role) {
            try {
                this.apply((await api.post('/missions/agent-access/role', { user_id: userId, role })).data);
            } catch (_) {
                window.toast?.error(__('The change couldn’t be saved. Reload the page and try again.'));
                await this.load();
            }
        },

        has(agentId, kind, id) {
            return (this.agents[agentId]?.[kind] || []).includes(id);
        },

        toggle(agentId, kind, id) {
            const audience = this.agents[agentId] || { positions: [], users: [] };
            audience[kind] = this.has(agentId, kind, id)
                ? audience[kind].filter((item) => item !== id)
                : [...(audience[kind] || []), id];
            this.agents[agentId] = {
                all: audience.all === true,
                positions: audience.positions || [],
                users: audience.users || [],
                teams: audience.teams || [],
            };
            this.save();
        },

        /** Open to every member, present and future. */
        isAll(agentId) {
            return this.agents[agentId]?.all === true;
        },

        toggleAll(agentId) {
            const audience = this.agents[agentId] || { positions: [], users: [] };
            this.agents[agentId] = { ...audience, all: !this.isAll(agentId) };
            this.save();
        },

        /** « Media buyer, Bob Martin » or null when the Agent is hidden from every member. */
        audienceOf(agentId) {
            const audience = this.agents[agentId] || {};
            if (audience.all === true) return __('All members');
            const names = [
                ...this.teamList.filter((t) => (audience.teams || []).includes(t.id)).map((t) => t.name),
                ...this.positions.filter((p) => (audience.positions || []).includes(p.id)).map((p) => p.name),
                ...this.memberList.filter((m) => (audience.users || []).includes(m.id)).map((m) => m.name || m.email),
            ];
            return names.length ? names.join(', ') : null;
        },

        countIn(positionId) {
            return Object.values(this.members).filter((id) => id === positionId).length;
        },
    };
}

/**
 * « Accès des administrateurs » (trou n°6): what platform administrators opened
 * in this workspace without their own access, read from the sealed journal.
 */
export function adminAccessLog() {
    return {
        loaded: false,
        failed: false,
        entries: [],
        folders: [],
        folder: '',

        async load() {
            const query = this.folder ? `?folder=${encodeURIComponent(this.folder)}` : '';
            try {
                const response = await fetch(`/api/missions/admin-access${query}`, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                });
                if (!response.ok) throw new Error('unavailable');
                this.entries = (await response.json()).data || [];
                if (!this.folder) {
                    const seen = new Map();
                    this.entries.forEach((e) => { if (e.folder_id && e.folder) seen.set(e.folder_id, e.folder); });
                    this.folders = [...seen].map(([id, name]) => ({ id, name }));
                }
                this.failed = false;
            } catch (_) {
                this.failed = true;
            }
            this.loaded = true;
        },

        csvHref() {
            return '/api/missions/admin-access?format=csv' + (this.folder ? `&folder=${encodeURIComponent(this.folder)}` : '');
        },

        kind(entry) {
            return { work_folder: __('Folder'), library_item: __('Document') }[entry.kind] || entry.kind;
        },

        when(entry) {
            const date = new Date(entry.at);
            return Number.isNaN(date.getTime()) ? entry.at : date.toLocaleString(document.documentElement.lang || undefined);
        },
    };
}
