import Alpine from 'alpinejs';
import { agentResources } from './agent-resources.js';
import { operationFields, plainAction } from './agent-operations.js';
import api from './agent-api.js';
import { __, p__ } from '../base/translate';

const labels = { idle: 'Pending', terminated: 'Stopped', satisfied: 'Goal reached', max_iterations_reached: 'Iteration limit reached', interrupted: 'Interrupted', evaluating: 'Evaluation in progress', completed: 'Finished',  queued: 'Ready to launch', running: 'In progress', waiting_user: 'Waiting for your reply', waiting_approval: 'Action to approve', waiting_budget: 'Budget to top up', succeeded: 'Completed', failed: 'Did not finish', cancelled: 'Halted', reconciliation: 'Verifying', reserved: 'Budget reserved', settled: 'Billing complete', retained: 'Retained', done: 'Finished', draft: 'Draft', published: 'Available', withdrawn: 'Withdrawn', active: 'Enabled', disabled: 'Paused', revoked: 'Revoked', catchup_pending: 'Resume to confirm', blocked: 'To review', approved: 'Allowed', rejected: 'Refused', pending: 'Pending', waiting_answer: 'Question asked' };
const errors = { missions_disabled: 'New starts aren’t open yet for this workspace.', mission_time_limit: 'This work reached its maximum time and stopped. What it already made stays available; “Resume” restarts it to finish.', content_refused: 'This request isn’t allowed on the platform: it breaks the content rules. Rephrase it.', model_not_qualified: 'This assistant still needs to be approved by your admin.', mandate_requires_renewal: 'The budget authorization needs to be renewed.', bounded_mandate_required: 'Enter a cap per request, a total budget and an end date.', source_access_revoked: 'A document is no longer accessible. Choose the authorized documents before resuming.', source_unavailable: 'A selected document is no longer available.', mission_busy: 'An operation is still in progress. Try again in a few moments.', stop_before_new_attempt: 'Stop the current request before preparing a new attempt.', accepted_budget_extension_required: 'Confirm an available budget before continuing.', operation_reconciliation_before_resume: 'An action must be checked before resuming, so it isn’t done twice.', input_requires_extraction_or_batches: 'This file exceeds this request’s limits. Split it or select an excerpt.', image_input_not_qualified: 'Choose an assistant that supports images.', approval_stale: 'The content has changed. Review the new proposal before confirming.', environment_expired: 'The work environment expired after inactivity. Restart the request to get a fresh environment.', mission_confirmation_required: 'Check the proposal before starting this job.', preparation_unavailable: 'This proposal is no longer available. Prepare a new one.', preparation_changed: 'The agent’s configuration has changed. Check the new proposal before starting.', preparation_already_launched: 'This proposal has already been started.', preparation_cancelled: 'This proposal was canceled.', agent_selection_unclear: 'I couldn’t find a suitable agent. Choose one from the list.', agent_selection_changed: 'The proposal has changed. Check the agent before continuing.', invalid_credit_cap: 'Enter a credit budget greater than zero.', credit_cap_exceeds_balance: 'This budget exceeds your workspace’s available credits.' };
Object.assign(errors, {
    mission_resource_not_found: 'This job was deleted or no longer exists.',
    no_deliverable: 'This work stopped before handing over its film. What it made is kept: “Resume” picks up where it left off.',
    insufficient_credits: 'Your workspace is out of credits. Add credits to start this job.',
    agents_api_key_missing: 'This Agent’s engine isn’t connected yet. Your admin needs to enter its key.',
    authorization_mode_not_allowed: 'This Agent doesn’t allow this mode. Choose another one in the composer.',
    mission_not_found: 'This job no longer exists or you no longer have access to it.',
    automation_agent_required: 'This automation predates Agents and can no longer run. Delete it and ask for it again in a conversation.',
    agent_unattended_not_allowed: 'This Agent doesn’t work without you: your admin needs to allow it to run unattended.',
    credit_cap_above_agent_max: 'This budget exceeds the maximum your admin set for this Agent.',
    hourly_not_allowed: 'This Agent can’t run every hour.',
    routine_limit_reached: 'Your plan doesn’t allow more active routines. Pause one or change your plan.',
    routine_daily_limit: 'Your workspace has reached today’s allowed number of routine runs.',
    schedule_proposal_expired: 'This proposal has expired. Ask for the automation again in the conversation.',
    schedule_proposal_not_found: 'This proposal is no longer available.',
    invalid_schedule_start: 'Choose a time, and for “just once” a future date.',
    invalid_schedule_end: 'The end date must come after the start, within one year.',
    invalid_schedule_interval: 'Choose a frequency: every day, weekdays, every week or just once.',
    routine_name_required: 'Give the routine a name.',
    routine_trigger_required: 'Choose a schedule, or add another trigger.',
    event_folder_must_be_selected: 'Choose a folder: the event happens in the routine’s folder.',
    alert_recipients_need_folder: 'Choose a folder to tell other people: only those who can see it are told.',
    invalid_alert_recipients: 'Some of the people to tell could not be read. Remove them and add them again.',
    invalid_routine_event: 'This trigger isn’t available.',
    connector_not_allowed: 'A chosen connector is no longer allowed for this Agent. Remove it and save again.',
    routine_completed: 'This routine has done its only run. Edit it to schedule it again.',
    task_required: 'The work to redo isn’t described.',
    dream_agent_required: 'Choose an Agent that can consolidate a memory.',
    claude_agent_required: 'Choose an Agent in your workspace that can take over this job.',
    anthropic_api_key_missing: 'The Anthropic key isn’t configured on the server yet.',
    anthropic_http_401: 'The Anthropic account refuses authentication. Contact your admin.',
    anthropic_http_403: 'This feature isn’t available to the configured Anthropic account.',
    agent_not_available: 'This agent is no longer active. Choose another agent or ask for it to be reactivated.',
    agent_not_open_to_you: 'This Agent isn’t open to you. Ask the workspace owner for access.',
    agent_republication_required: 'This agent’s published configuration must be republished before it can start.',
    agent_configuration_required: 'This agent can’t be started with a different configuration.',
    anthropic_http_409: 'The memory has changed. Reload its content before trying again.',
    self_hosted_worker_offline: 'This environment’s Linux worker is offline.',
    native_deployment_bypasses_credit_reservation: 'This Anthropic schedule starts without reserving credits first. Use an Avatawork automation.',
    dreams_not_qualified: 'Memory consolidation isn’t approved yet for this Agent.',
    memory_read_only: 'This shared memory is read-only.',
    memory_not_available: 'This memory is no longer accessible.',
    memory_review_or_renewal_required: 'This memory must be reviewed or its retention period renewed.',
    attempt_cost_reconciliation_required: 'The previous attempt’s usage must be checked before resuming. Your input has been kept.',
    usage_pending: 'The provider hasn’t reported this attempt’s usage yet. Resuming is unavailable during this check.',
    usage_limit_exceeded: 'The Agent’s service account has hit a usage or billing limit. Your admin must check it before anything resumes.',

    session_creation_requires_reconciliation: 'The start couldn’t be confirmed. A check is needed before restarting.',
    collaborator_unavailable: 'A participant no longer has access to this workspace. Remove them from sharing before resuming.',
    workspace_access_revoked: 'Your access to this workspace has changed. Ask its owner to restore it.',
    sharepoint_source_access_revoked: 'A SharePoint document is no longer accessible. Check your permissions before resuming.',
    rag_source_access_revoked: 'A knowledge source is no longer accessible. Choose the authorized documents before resuming.',
    excerpt_source_changed: 'The document has changed. Preview your excerpt again before starting.',
    excerpt_range_invalid: 'Choose a start within the document and a length between 1 and 50,000 characters.',
    excerpt_format_unsupported: 'This document has no text Avatawork’s readers can use. Import a text version or an excerpt prepared in your editor.',
    excerpt_file_too_large: 'This file exceeds the 50 MB local reading limit. Export a smaller excerpt from your editor, then import it.',
    mission_upload_size_invalid: 'Import a non-empty file of 50 MB or less. For a larger document, prepare an excerpt in your editor.',
});
export function statusLabel(status) { return __(labels[status] || 'Awaiting update'); }
export function friendlyError(error) {
    const code = error?.response?.data?.code || error?.code || error?.message;
    // A workspace MCP connection that cannot serve stops the launch; the person is sent to fix it.
    if (typeof code === 'string' && /^mcp_connection_[a-z_]+:/.test(code)) {
        const reason = code.split(':')[0];
        return {
            mcp_connection_auth_required: p__('mcp', 'An MCP connection of this workspace refused its token. Open Settings › Connectors to reconnect it, then launch again.'),
            mcp_connection_failed: p__('mcp', 'An MCP connection of this workspace does not answer. Test it in Settings › Connectors, then launch again.'),
            mcp_connection_provider_unsupported: p__('mcp', "An MCP connection uses a custom header, which no Agent engine can carry. Use a token or OAuth instead."),
        }[reason] || p__('mcp', 'An MCP connection used by this work was removed, disabled or is personal. Check Settings › Connectors.');
    }
    if (typeof code === 'string' && code.startsWith('agent_resource_unavailable:')) return __('One of this agent’s resources is no longer available. Choose another agent or ask for it to be updated.');
    if (code === 'agent_model_not_available' || code === 'model_not_in_plan') return __('This agent’s model isn’t available in this workspace. Choose another agent or ask for an update.');
    if (errors[code]) return __(errors[code]);
    // Une panne du fournisseur n'est ni un manque de crédits ni une erreur de la personne.
    if (typeof code === 'string' && /^(agents|anthropic)_http_(401|403)$/.test(code)) return __('This Agent’s engine refuses the connection. Your admin needs to check its key.');
    if (typeof code === 'string' && /^(agents|anthropic)_http_(429|5\d\d)$|_unavailable$|_timeout$/.test(code)) return __('The Agent’s service isn’t responding right now. Try again in a few minutes: nothing was charged for this failure.');
    return __('The request didn’t go through. Your input has been kept: you can try again.');
}

export function missionsView() { Alpine.data('missions', () => missionsData()); }
export function missionsData() {
    return ({
        ...agentResources(api),
        tab: 'missions', list: [], repeatable: [], models: [], agents: [], selected: null, prompt: '',
        message: '', loadError: false, busy: false, loading: true, timer: null, disposed: false, pendingRequests: {},
        members: [], shareWith: [], connections: [],
        query: '', offset: 0, hasMore: false, folders: [],
        triggers: [], mandates: [],
        resumeConfirmed: false, resumeMandateId: '', liveText: '', liveParts: {}, stream: null, streamCursor: 0,
        settingsLoading: true,
        conversationHistory: [], historyBefore: null, historyLoading: false, viewEpoch: 0,
        label: statusLabel,
        friendlyError,
        async init() {
            const params = new URLSearchParams(window.location.search);
            // Anciens liens : une préparation ou un document n'ouvre plus un
            // second composeur, elle repart dans le chat où la demande se fait.
            if (params.get('preparation_id') || params.get('source_id')) {
                const target = new URL('/app/chat', window.location.origin);
                if (params.get('preparation_id')) target.searchParams.set('preparation_id', params.get('preparation_id'));
                window.location.replace(target.toString());
                return;
            }
            // `?new` is where the aside's contextual « Nouvel automatisme » leads.
            // The requested conversation takes priority over secondary configuration screens.
            if (params.get('mission_id')) await this.open(params.get('mission_id'));
            // La liste d'abord : c'est l'écran. Les lectures du formulaire
            // partaient devant elle, en file, et la retardaient d'autant.
            await this.refresh();
            await this.loadSettings();
        },
        /**
         * Ce que le formulaire des automatismes a besoin de lire. Aucune de ces
         * lectures ne dépend d'une autre : elles partent ensemble, et celle qui
         * échoue ne prive pas les autres de leur réponse.
         */
        async loadSettings() {
            const workspace = Alpine.store?.('workspace');
            const read = path => api.get(path).then(response => response.data, error => { window.toast?.error(friendlyError(error)); return null; });
            const [catalogue, repeatable, connections, triggers, mandates, folders, members] = await Promise.all([
                read('/missions/catalogue'),
                read('/missions'),
                read('/missions/connections'),
                read('/missions/triggers'),
                read('/missions/mandates'),
                read('/missions/sources?type=work_folder'),
                workspace?.id ? read('/workspaces/' + workspace.id) : null,
            ]);
            if (catalogue) { this.models = catalogue.models; this.agents = catalogue.agents || []; }
            if (repeatable) this.repeatable = repeatable.data;
            if (connections) this.connections = connections.data;
            if (triggers) this.triggers = triggers.data;
            if (mandates) this.mandates = mandates.data;
            if (folders) this.folders = folders.data || [];
            if (members) this.members = members.users || [];
            this.settingsLoading = false;
        },
        /** L'accord sous lequel l'automatisme tourne, et son échéance. */
        mandateOf(trigger) { return this.mandates.find(mandate => mandate.id === trigger?.payload?.mandate_id) || null; },
        triggerLabel(trigger) {
            const p = trigger?.payload || {};
            if (p.type === 'event') {
                const folder = this.folders.find(f => f.id === p.folder_id)?.label;
                const event = p.event_type === 'sharepoint.document_ready' ? __('New SharePoint version') : __('Document added to the folder');
                return folder ? event + ' · ' + folder : event;
            }
            const every = { 3600: __('Hourly'), 86400: __('Every day'), 604800: __('Every week') }[p.interval_seconds];
            // La prochaine exécution dit plus qu'un nom de fuseau.
            const next = trigger.status === 'active' && trigger.next_at && trigger.next_at < 1e11
                ? __('next on :date').replace(':date', new Date(trigger.next_at * 1000).toLocaleString(undefined, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }))
                : '';
            return [every || __('At regular intervals'), next || statusLabel(trigger.status)].filter(Boolean).join(' · ');
        },
        destroy() { this.disposed = true; clearTimeout(this.timer); this.stream?.close(); },
        async refresh() {
            if (this.disposed) return;
            clearTimeout(this.timer);
            try {
                const r = (await api.get('/missions?without_chat=1&offset=' + this.offset + '&q=' + encodeURIComponent(this.query))).data;
                this.list = r.data; this.hasMore = r.next_offset !== null && r.next_offset !== undefined; this.loadError = false;
                if (this.selected) await this.open(this.selected.id, false);
            } catch { this.loadError = true; }
            finally { this.loading = false; if (!this.disposed) this.timer = setTimeout(() => this.refresh(), 5000); }
        },
        async page(delta) { this.offset = Math.max(0, this.offset + delta * 50); await this.refresh(); },
        async open(id, stream = true) {
            // Le rafraîchissement périodique repasse ici : seul un geste de
            // l'utilisateur referme le panneau qu'il est peut-être en train de remplir.
            if (stream) { ++this.viewEpoch; this.stream?.close(); }
            const epoch = this.viewEpoch;
            try {
                if (this.selected?.id !== id) { this.conversationHistory = []; this.historyBefore = null; this.resumeMandateId = ''; }
                const snapshot = (await api.get('/missions/' + id)).data;
                if (epoch !== this.viewEpoch) return;
                // Née du chat : son déroulé, ses validations et sa reprise
                // vivent dans la conversation, pas dans un second fil ici.
                // Un travail du chat ou d'une routine se lit dans sa conversation, pas ici.
                if (snapshot.conversation_id) { window.location.assign('/app/chat/' + snapshot.conversation_id); return; }
                this.selected = snapshot;
                if (['succeeded', 'failed', 'cancelled'].includes(snapshot.execution_status || snapshot.status)) { this.stream?.close(); this.stream = null; }
                await this.loadHistory(false);
                if (epoch !== this.viewEpoch || this.selected?.id !== id) return;
                const savedItems = new Set((this.selected.items || []).map(row => row.item?.id));
                for (const [key, part] of Object.entries(this.liveParts)) { if (savedItems.has(part.itemId)) delete this.liveParts[key]; }
                this.liveText = Object.values(this.liveParts).map(part => part.text).join('\n').slice(-30000);
                if (stream) { this.shareWith = [...this.selected.collaborators]; this.prompt = ''; this.liveText = ''; if (!['succeeded', 'failed', 'cancelled'].includes(this.selected.execution_status || this.selected.status)) this.follow(id); }
            } catch (e) {
                if (epoch === this.viewEpoch && [401, 403, 404].includes(e?.response?.status || e?.status)) this.revokeView();
                // Le rafraîchissement périodique réessaie seul : seul un geste de
                // l'utilisateur mérite un message.
                else if (stream) window.toast?.error(friendlyError(e));
            }
        },
        revokeView() {
            this.list = this.list.filter(mission => mission.id !== this.selected?.id);
            ++this.viewEpoch; this.stream?.close(); this.stream = null; this.selected = null;
            this.conversationHistory = []; this.historyBefore = null; this.liveParts = {}; this.liveText = '';
            this.prompt = ''; this.message = ''; this.shareWith = [];
            window.toast?.error(__('You no longer have access to this job. Its content was removed from this screen.'));
        },
        async loadHistory(older = false) {
            if (!this.selected || this.historyLoading) return;
            const epoch = this.viewEpoch;
            const id = this.selected.id; this.historyLoading = true;
            try {
                const response = (await api.get('/missions/' + id + '/history' + (older && this.historyBefore ? '?before=' + encodeURIComponent(this.historyBefore) : ''))).data;
                if (this.selected?.id !== id || epoch !== this.viewEpoch) return;
                const previousIds = new Set(this.conversationHistory.map(entry => entry.id));
                const gap = !older && previousIds.size > 0 && response.next_cursor && !(response.data || []).some(entry => previousIds.has(entry.id));
                if (response.cursor_reset || gap) {
                    this.conversationHistory = [];
                    window.toast?.show(response.cursor_reset ? __('The history was refreshed after archiving. Exchanges still kept remain available.') : __('New exchanges arrived while you were away. Show earlier exchanges to scroll back through the thread.'), 'ti ti-info-square-rounded');
                }
                const entries = new Map(this.conversationHistory.map(entry => [entry.id, entry]));
                for (const entry of response.data || []) entries.set(entry.id, entry);
                const firstLoad = this.conversationHistory.length === 0;
                this.conversationHistory = [...entries.values()].sort((a, b) => a.created_at - b.created_at || a.id.localeCompare(b.id));
                if (older || firstLoad) this.historyBefore = response.next_cursor || null;
            } catch (e) { if (epoch === this.viewEpoch && [401, 403, 404].includes(e?.response?.status || e?.status)) this.revokeView(); else if (older) window.toast?.error(__('The full history is temporarily unavailable. Tracking continues.')); }
            finally { this.historyLoading = false; }
        },
        async follow(id) {
            this.stream?.close();
            if (typeof AbortController === 'undefined') return;
            const controller = new AbortController();
            this.stream = { close: () => controller.abort() };
            this.streamCursor = 0;
            this.liveParts = {};
            try {
                while (!controller.signal.aborted && !this.disposed) {
                    // Api supplies the active workspace header, unlike native EventSource.
                    const response = await api.get('/missions/' + id + '/events', { after: String(this.streamCursor) }, { signal: controller.signal, headers: { Accept: 'text/event-stream' }, errorHandler: false });
                    if ([401, 403, 404].includes(response.status)) { if (this.selected?.id === id) this.revokeView(); return; }
                    if (!response.body || !response.headers.get('Content-Type')?.includes('text/event-stream')) return;
                    const reader = response.body.getReader(); const decoder = new TextDecoder(); let buffer = '';
                    try {
                        while (!controller.signal.aborted) {
                            const { done, value } = await reader.read(); if (done || controller.signal.aborted) break;
                            buffer += decoder.decode(value, { stream: true });
                            if (buffer.length > 2097152) throw new Error('stream_frame_too_large');
                            let match;
                            while ((match = /\r?\n\r?\n/.exec(buffer))) {
                                const frame = buffer.slice(0, match.index); buffer = buffer.slice(match.index + match[0].length);
                                const lines = frame.split(/\r?\n/); const sequence = Number(lines.find(l => l.startsWith('id:'))?.slice(3));
                                const json = lines.filter(l => l.startsWith('data:')).map(l => l.slice(5).trimStart()).join('\n');
                                if (!json || !Number.isSafeInteger(sequence) || sequence <= this.streamCursor) continue;
                                const data = JSON.parse(json); this.streamCursor = sequence;
                                if (data.type === 'mission.live') this.acceptLivePart(data.payload);
                            }
                        }
                    } finally { await reader.cancel(); }
                    // A bounded server stream reconnects with the local cursor. Polling remains authoritative.
                    await new Promise(resolve => setTimeout(resolve, 1000));
                }
            } catch (e) { if (this.selected?.id === id && [401, 403, 404].includes(e?.response?.status || e?.status)) this.revokeView(); }
        },
        acceptLivePart(part) {
            if (!part?.item_id || part.subagent_id || typeof part.delta !== 'string') return;
            const key = [part.turn_id, part.item_id, part.output_index || 0, part.content_index || 0].join(':');
            this.liveParts[key] = { itemId: part.item_id, text: ((this.liveParts[key]?.text || '') + part.delta).slice(-30000) };
            while (Object.keys(this.liveParts).length > 32) delete this.liveParts[Object.keys(this.liveParts)[0]];
            const saved = new Set((this.selected?.items || []).map(row => row.item?.id));
            this.liveText = Object.values(this.liveParts).filter(row => !saved.has(row.itemId)).map(row => row.text).join('\n').slice(-30000);
        },
        storageKey() { return 'avatawork.mission.requests.' + (Alpine.store?.('workspace')?.id || 'current'); },
        async submit(path, body) {
            this.busy = true;
            if (!globalThis.crypto?.subtle) { this.busy = false; window.toast?.error(__('Open Avatawork over HTTPS to start this request.')); return null; }
            const fingerprint = JSON.stringify([path, body]);
            const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(fingerprint)))).map(n => n.toString(16).padStart(2, '0')).join('');
            let saved = {};
            try { if (typeof localStorage !== 'undefined') saved = JSON.parse(localStorage.getItem(this.storageKey()) || '{}'); } catch { saved = {}; }
            const key = this.pendingRequests[fingerprint] ||= saved[digest]?.key || crypto.randomUUID();
            saved[digest] = { key, at: Date.now() };
            const persist = () => {
                try { if (typeof localStorage !== 'undefined') localStorage.setItem(this.storageKey(), JSON.stringify(Object.fromEntries(Object.entries(saved).filter(([,v]) => Date.now() - v.at < 604800000).slice(-100)))); } catch { /* Memory keeps retries safe for this page. */ }
            };
            persist();
            try {
                const data = (await api.post(path, body, { headers: { 'Idempotency-Key': key } })).data;
                delete this.pendingRequests[fingerprint]; delete saved[digest]; persist(); return data;
            } catch (e) { window.toast?.error(friendlyError(e)); return null; }
            finally { this.busy = false; }
        },
        // La reprise conserve la demande et les documents déjà confirmés.
        async prepareResume() {
            if (!this.selected || this.busy || !this.resumeConfirmed) return;
            const r = await this.submit('/missions/' + this.selected.id + '/resume', {
                confirm_context: true, prompt: this.selected.prompt || '',
                sources: this.selected.sources || [], connections: this.selected.connections || {},
                mandate_id: this.resumeMandateId,
            });
            if (r) { this.resumeConfirmed = false; window.modal?.close(); window.toast?.success(__('The resume is ready.')); await this.open(this.selected.id); }
            else this.resumeConfirmed = false;
        },
        openResume() { this.resumeConfirmed = false; window.modal?.open('mission-resume-modal'); },
        openShare() { this.shareWith = [...(this.selected?.collaborators || [])]; window.modal?.open('mission-share-modal'); },
        async shareFollowUp() { if (await this.action('share', { collaborators: this.shareWith })) window.modal?.close(); },
        isRunning() { return this.selected && ['queued', 'running', 'waiting_user', 'waiting_approval'].includes(this.selected.execution_status || this.selected.status); },
        // Cet écran ne crée plus de demande : elles partent du chat, avec
        // l'assistant que la personne a déjà choisi. Il ne reste ici qu'une
        // précision adressée à une demande déjà lancée.
        async submitComposer() {
            if (!this.prompt.trim() || this.busy || !this.selected) return;
            if (!this.isRunning()) { window.toast?.error(__('This request is finished. Resume it above, or write to your assistant in the chat.')); return; }
            const r = await this.submit('/missions/' + this.selected.id + '/message', { text: this.prompt });
            if (r) { this.prompt = ''; await this.open(this.selected.id, false); }
        },
        /**
         * Les dossiers de travail, chargés avec les réglages. Les demander à
         * la prise de focus du champ ne marchait pas : le sélecteur habillé
         * d'Avatawork remplaçait la liste native, qui ne recevait jamais ce
         * focus — aucun dossier n'était donc jamais proposé.
         */
        async action(action, body = {}) { if (!this.selected) return null; const r = await this.submit('/missions/' + this.selected.id + '/' + action, body); if (r) { window.toast?.success(__('Your request has been saved.')); await this.open(r.id); } return r; },
        async sendMessage() { const text = this.message; const r = await this.submit('/missions/' + this.selected.id + '/message', { text }); if (r) { this.message = ''; await this.open(r.id); } },
        async decide(operation, approve) {
            const r = await this.submit('/missions/' + this.selected.id + '/operations/' + operation.id + '/decision', { fingerprint: operation.fingerprint, approve });
            if (r) await this.open(this.selected.id);
        },
        async shareArtifact(artifact) {
            if (!artifact.reviewAccepted) return;
            if (await this.submit('/missions/' + this.selected.id + '/artifacts/' + artifact.id + '/share', { approved: true, fingerprint: artifact.share_fingerprint, visibility: 'workspace' })) {
                window.toast?.success(__('The deliverable is shared with your workspace. The request’s tracking stays separate.')); await this.open(this.selected.id);
            }
        },
        text(item) { return (item.item?.content || []).filter(p => p.type === 'output_text').map(p => p.text).join('\n'); },
        async triggerAction(trigger, action) { if (await this.submit('/missions/triggers/' + trigger.id + '/' + action, {})) await this.loadTriggers(); },
        /** Seule la liste change : inutile de relire les six autres. */
        async loadTriggers() {
            try { this.triggers = (await api.get('/missions/triggers')).data.data || []; }
            catch (e) { window.toast?.error(friendlyError(e)); }
        },
        /** Supprimer arrête l'automatisme et retire l'accord qui le faisait tourner. */
        deleteTarget: null,
        deleteTrigger(trigger) { this.deleteTarget = trigger; window.modal?.open('automation-delete-modal'); },
        async confirmDeleteTrigger() {
            const trigger = this.deleteTarget;
            if (!trigger || this.busy) return;
            if (await this.submit('/missions/triggers/' + trigger.id + '/delete', {})) {
                window.modal?.close(); this.deleteTarget = null;
                this.triggers = this.triggers.filter(row => row.id !== trigger.id);
                window.toast?.success(__('Automation deleted.'));
            }
        },
        // Le même geste se lisait en JSON brut ici et en lignes lisibles dans
        // le chat : c'est le même objet, il n'a qu'un rendu.
        operationFields(operation) { return operationFields(operation); },
        // Un outil natif se dit en une phrase ; son code se replie (agent-operations.js).
        operationTitle(operation) { return (operation.native_provider && plainAction(operation.name, operation.arguments || {})) || this.toolLabel(operation.name); },
        operationTechnical(operation) { return Boolean(operation.native_provider && plainAction(operation.name, operation.arguments || {})); },
        toolLabel(tool) { return this.models.find(m => m.id === this.selected?.model)?.tool_labels?.[tool] || tool.replaceAll('_', ' '); },
    });
}
