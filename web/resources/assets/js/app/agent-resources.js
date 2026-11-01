import { __ } from '../base/translate';
import { friendlyError } from './missions.js';

export function agentResources(api) {
    return {
        memoryView: 'list', memoryLoading: false, memoryError: '', memoryDeleteKind: 'store', memoryTargets: [], memoryTargetsLoading: false, memoryRequest: 0,
        memories: [], memoryProvider: null, memory: null, memoryContents: [], memoryVersions: [], memoryEntry: null, memoryText: '', memoryPath: '/preferences.md',
        memoryName: '', memoryScope: 'user', memoryTarget: '', memoryDays: 90,
        claudeAgentId: '', transferText: '', transferPrompt: false, transferArtifacts: [],
        dreamMemory: '', dreamAgentId: '', dreamPrompt: '', dreamMissionIds: [], dreamCap: '',
        memoryHeading() { return ({ list: __('Agent memories'), create: __('New memory'), detail: this.memory?.name || __('Memory'), edit: this.memoryEntry ? (this.memory?.can_edit ? __('Edit text') : __('View text')) : __('New text'), history: __('Text history'), delete: __('Confirm erasure') })[this.memoryView]; },
        memoryScopeLabel(scope) { return ({ user: __('Personal'), assistant: __('Assistant'), work_folder: __('Folder') })[scope] || __('Memory'); },
        memoryVersionLabel(operation) { return ({ create: __('Created'), update: __('Edited'), edit: __('Edited'), restore: __('Restored'), delete: __('Deleted text') })[operation] || __('Saved version'); },
        memoryBack() { this.memoryError = ''; this.memoryView = ({ create: 'list', detail: 'list', edit: 'detail', history: 'edit', delete: this.memoryDeleteKind === 'store' ? 'detail' : 'edit' })[this.memoryView] || 'list'; },
        newMemoryEntry() { this.memoryEntry = null; this.memoryText = ''; this.memoryPath = __('/new.md'); this.memoryView = 'edit'; },
        /** Les Agents Claude de /admin/agents ouverts à cet espace ; Dreams demande un modèle qui l'autorise. */
        claudeAgents() { return (this.agents || []).filter(agent => agent.provider === 'anthropic_managed_agents'); },
        dreamAgents() { return this.claudeAgents().filter(agent => agent.dreams); },
        dreamMissions() { return (this.repeatable || []).filter(m => m.provider === 'anthropic_managed_agents' && ['succeeded', 'failed', 'cancelled'].includes(m.status)); },
        async loadMemoryTargets() {
            const scope = this.memoryScope; this.memoryTarget = ''; this.memoryTargets = []; this.memoryError = ''; this.memoryTargetsLoading = false;
            if (scope === 'user') return;
            this.memoryTargetsLoading = true;
            try {
                const response = await api.get(scope === 'assistant' ? '/assistants' : '/work-folders', { limit: 100 });
                if (scope === this.memoryScope) this.memoryTargets = response.data.data || [];
            } catch (e) { if (scope === this.memoryScope) this.memoryError = friendlyError(e); }
            finally { if (scope === this.memoryScope) this.memoryTargetsLoading = false; }
        },
        async openMemories() {
            const request = ++this.memoryRequest;
            this.memoryView = 'list'; this.memory = null; this.memoryError = ''; this.memoryLoading = true;
            window.modal?.open('agent-memories-modal');
            try { const result = (await api.get('/missions/memories')).data; if (request === this.memoryRequest) { this.memories = result.data; this.memoryProvider = result.provider; } }
            catch (e) { if (request === this.memoryRequest) this.memoryError = friendlyError(e); }
            finally { if (request === this.memoryRequest) this.memoryLoading = false; }
        },
        async selectMemory(memory) {
            const request = ++this.memoryRequest;
            this.memory = memory; this.memoryEntry = null; this.memoryVersions = []; this.memoryContents = [];
            this.memoryView = 'detail'; this.memoryError = ''; this.memoryLoading = true;
            try { const result = (await api.get('/missions/memories/' + memory.id + '/contents')).data.data; if (request === this.memoryRequest) this.memoryContents = result; }
            catch (e) { if (request === this.memoryRequest) this.memoryError = friendlyError(e); }
            finally { if (request === this.memoryRequest) this.memoryLoading = false; }
        },
        async createMemory() {
            if (await this.submit('/missions/memories', { name: this.memoryName, scope: this.memoryScope, target_id: this.memoryTarget || null, retention_days: Number(this.memoryDays) })) {
                this.memoryName = ''; await this.openMemories();
            }
        },
        editMemory(entry) { this.memoryEntry = entry; this.memoryText = entry.content || ''; this.memoryPath = entry.path; this.memoryVersions = []; this.memoryView = 'edit'; this.memoryError = ''; },
        async saveMemory() {
            if (!this.memory) return;
            const input = this.memoryEntry ? { action: 'edit', memory_id: this.memoryEntry.id, content_sha256: this.memoryEntry.content_sha256, content: this.memoryText }
                : { action: 'create', path: this.memoryPath, content: this.memoryText };
            if (await this.submit('/missions/memories/' + this.memory.id, input)) { this.memoryText = ''; await this.selectMemory(this.memory); }
        },
        async memoryHistory() {
            if (!this.memoryEntry) return;
            this.memoryView = 'history'; this.memoryLoading = true; this.memoryError = '';
            try { this.memoryVersions = (await api.get('/missions/memories/' + this.memory.id + '/versions?memory_id=' + encodeURIComponent(this.memoryEntry.id))).data.data; }
            catch (e) { this.memoryError = friendlyError(e); }
            finally { this.memoryLoading = false; }
        },
        async restoreMemory(version) {
            if (await this.submit('/missions/memories/' + this.memory.id, { action: 'restore', memory_id: this.memoryEntry.id, version_id: version.id, content_sha256: this.memoryEntry.content_sha256 })) await this.selectMemory(this.memory);
        },
        async deleteMemoryEntry() {
            if (await this.submit('/missions/memories/' + this.memory.id, { action: 'delete', memory_id: this.memoryEntry.id })) await this.selectMemory(this.memory);
        },
        async acceptMemory() {
            if (await this.submit('/missions/memories/' + this.memory.id, { action: 'accept' })) { this.memory = null; await this.openMemories(); }
        },
        async eraseMemory() {
            if (await this.submit('/missions/memories/' + this.memory.id, { action: 'delete_store' })) { this.memory = null; await this.openMemories(); }
        },
        async exportMemory() {
            try {
                const data = (await api.get('/missions/memories/' + this.memory.id + '/export')).data;
                const url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }));
                const a = document.createElement('a'); a.href = url; a.download = 'memoire.json'; a.click(); URL.revokeObjectURL(url);
            } catch (e) { window.toast?.error(friendlyError(e)); }
        },
        async openClaudeTransfer() {
            try { this.claudeAgentId = ''; this.transferText = ''; this.transferPrompt = false; this.transferArtifacts = []; window.modal?.open('mission-claude-transfer-modal'); }
            catch (e) { window.toast?.error(friendlyError(e)); }
        },
        async continueWithClaude() {
            const result = await this.submit('/missions/' + this.selected.id + '/continue-claude', { agent_id: this.claudeAgentId, prompt: this.transferText, include_prompt: this.transferPrompt, artifact_ids: this.transferArtifacts });
            if (result) { window.modal?.close(); await this.open(result.id); }
        },
        async openDream() {
            try { this.dreamMemory = this.memory.id; this.dreamAgentId = ''; this.dreamMissionIds = []; this.dreamPrompt = ''; this.dreamCap = ''; window.modal?.open('mission-dream-modal'); }
            catch (e) { window.toast?.error(friendlyError(e)); }
        },
        async startDream() {
            const result = await this.submit('/missions', { agent_id: this.dreamAgentId, prompt: this.dreamPrompt, credit_cap: Number(this.dreamCap), accept_credit_cap: true, dream: { memory_id: this.dreamMemory, mission_ids: this.dreamMissionIds } });
            if (result) { window.modal?.close(); await this.open(result.id); }
        },
    };
}
