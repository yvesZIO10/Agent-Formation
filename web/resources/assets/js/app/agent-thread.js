import Alpine from 'alpinejs';
import api from './agent-api.js';
import { statusLabel, friendlyError } from './missions.js';
import { operationFields, plainAction, editableFields, editsFrom } from './agent-operations.js';
import { __ } from '../base/translate';
import { agentModeLabel } from './agent-modes.js';
import { agentMessageParts, agentMessageFiles, agentArtifactLinks, agentStepSegments } from './agent-message.js';

const LIVE = ['queued', 'running', 'waiting_user', 'waiting_approval', 'waiting_budget'];
const WAITING = ['waiting_user', 'waiting_approval', 'waiting_budget'];

/**
 * Headless execution adapter for one native chat message.
 *
 * Nothing is executed here: the mission runs on the server, and this adapter only
 * reads its state, so closing the browser or reloading the page changes
 * nothing. It reuses the mission endpoints the supervision screens use — same
 * history cursor, same live events, same approvals and same billing commands.
 */
export function agentThread() {
  Alpine.data('agentThread', () => ({
    conversationId: null,
    messageId: null,
    boundMessage: null,
    embedded: false,
    baseParts: [],
    baseFiles: [],
    state: null,
    missionId: null,
    runningBefore: null,
    documents: [],
    unavailable: null,

    mission: null,
    history: [],
    historyBefore: null,
    liveParts: {},
    liveText: '',
    liveDetail: '',
    detailsOpen: false,

    busy: false,
    /** La consigne d'une reprise : la même, ou une autre. */
    resumePrompt: null,
    /** Le montant qu'on ajoute à un budget signé et atteint. */
    extraBudget: null,
    error: '',
    errorCode: '',
    notice: '',
    /** Le travail n'existe plus (effacé) : ce n'est ni une panne ni un accès perdu. */
    gone: false,
    pendingKeys: {},
    lastReceiptCheck: 0,
    confirmResume: false,

    timer: null,
    clock: null,
    elapsed: 0,
    stream: null,
    streamCursor: 0,
    disposed: false,
    epoch: 0,

    /**
     * Quitter la page doit rendre la connexion de suivi au serveur : elle est
     * volontairement longue, et la garder ouverte après un départ occupe une
     * connexion pour rien. `destroy()` ne suffit pas, il ne se déclenche qu'au
     * retrait de l'élément.
     */
    init() {
      this._release = () => {
        clearInterval(this.clock);
        clearTimeout(this.timer);
        this.stream?.close();
        this.stream = null;
      };
      window.addEventListener('pagehide', this._release);
    },

    /** Re-runs whenever the message changes state, including after a reload. */
    attach(message, conversationId) {
      const agent = message?.agent;

      if (!agent) {
        return;
      }

      this.conversationId = conversationId || this.conversationId;
      const changed = this.boundMessage !== message;
      // Mobilisé par le chat, l'Agent travaille sous sa réponse : on garde
      // celle-ci telle quelle et on ajoute le travail à la suite.
      this.embedded = agent.embedded === true;
      if (changed && this.embedded) {
        this.baseParts = [...(message.parts || [])];
        this.baseFiles = [...(message.files || [])];
      }
      this.boundMessage = message;
      this.messageId = message.id;
      this.state = agent.state;
      this.runningBefore = agent.running_before || null;
      this.documents = Array.isArray(agent.documents) ? agent.documents : [];
      this.unavailable = agent.message || null;

      const store = Alpine.store('agentThreads');
      if (store) {
        store.threads ||= {};
        store.threads[this.messageId] = this;
      }

      if (agent.state === 'continued' || agent.state === 'unavailable') {
        return;
      }

      if (changed && agent.mission_id === this.missionId) {
        queueMicrotask(() => this.projectMessage());
      }

      if (agent.mission_id && agent.mission_id !== this.missionId) {
        this.missionId = agent.mission_id;
        this.pendingKeys = this.readPendingKeys();
        this.mission = null;
        this.history = [];
        this.historyBefore = null;
        if (!this.embedded && !message.content && !message.parts?.length) {
          message.isProcessing = true;
          message.status_label = __('Loading response…');
        }
        this.refresh();
      }
    },

    /** Refresh the native message and notify the conversation's file index. */
    publish() {
      this.projectMessage();
      window.dispatchEvent(new CustomEvent('agent-thread-refreshed', {
        detail: { conversationId: this.conversationId, missionId: this.missionId, running: this.isRunning(), artifacts: (this.mission?.artifacts || []).length, chargedCredits: this.mission?.charged_credits },
      }));
    },

    destroy() {
      this.disposed = true;
      clearInterval(this.clock);
      clearTimeout(this.timer);
      this.stream?.close();
      window.removeEventListener('pagehide', this._release);
      const store = Alpine.store('agentThreads');
      if (store?.threads?.[this.messageId] === this) delete store.threads[this.messageId];
    },

    /** Headless transport: the chat owns all visible rendering. */
    projectMessage() {
      if (!this.boundMessage || this.disposed) return;
      const parts = agentMessageParts(this.history, this.liveText, this.liveDetail, this.mission?.subagents);
      for (const part of parts) {
        // Ce que l'Agent dit, et non le chat : le fil le range sous sa ligne de parole.
        part.agent = true;
        if (part.type === 'text') part.text = agentArtifactLinks(part.text, this.mission?.artifacts);
      }
      if (this.embedded) {
        // La réponse du chat reste la sienne ; le composeur reste libre pendant
        // que l'Agent travaille : sa progression se lit dans sa carte.
        this.boundMessage.parts = [...this.baseParts, ...parts];
        this.boundMessage.files = [...this.baseFiles, ...agentMessageFiles(this.mission?.artifacts)];
        return;
      }
      this.boundMessage.parts = parts;
      this.boundMessage.content = parts.filter(part => part.type === 'text').map(part => part.text).join('\n\n');
      this.boundMessage.files = agentMessageFiles(this.mission?.artifacts);
      // Saved answer text is already rendered above; it is not an extra deliverable.
      this.boundMessage.items = [];
      this.boundMessage.isProcessing = this.isRunning();
      this.boundMessage.status_label = this.error || this.stoppedReason() || (this.isRunning() ? this.summary() : '');
    },

    label(status) {
      return statusLabel(status);
    },

    /** Le mode figé à la création : il ne change plus pour cette demande. */
    modeLabel() {
      return agentModeLabel(this.mission?.authorization_mode);
    },

    /**
     * Un plan rendu, et rien d'écrit. La suite est une nouvelle demande : le
     * mode est figé sur celle-ci, et la relancer ici la ferait repartir en
     * mode plan pour toujours.
     */
    planReady() {
      return this.mission?.authorization_mode === 'plan'
        && ['succeeded', 'failed', 'cancelled'].includes(this.executionStatus());
    },

    executePlan() {
      this.$dispatch('agent-plan-accepted', { prompt: this.mission?.prompt || '' });
    },

    executionStatus() {
      return this.mission?.execution_status || this.mission?.status || null;
    },

    isRunning() {
      // Pas encore démarrée et en vérification : le serveur retente seul (22/09, la
      // session OpenAI s'est créée 10 s après). Le suivi continue au lieu d'afficher « Reprendre ».
      // execution_status vaut alors « reconciliation » (repli sur le statut côté serveur).
      return LIVE.includes(this.executionStatus())
        || (this.mission?.status === 'reconciliation' && [undefined, null, 'reconciliation'].includes(this.mission?.execution_status));
    },

    activityStage() {
      if (!this.mission) return 'loading';
      if (this.mission.status === 'reconciliation' && !this.mission.provider_session_ready) return 'verifying';
      if (this.mission.session_creation_started && !this.mission.provider_session_ready) {
        return this.mission.provider_connection_uncertain ? 'verifying' : 'connecting';
      }
      if (this.executionStatus() === 'queued') return 'queued';
      if (this.executionStatus() !== 'running') return this.executionStatus();
      if (!this.mission.provider_session_ready) return 'preparing';
      return (this.mission.items || []).length > 0
        || this.history.some(entry => ['assistant', 'commentary', 'action'].includes(entry.role) && entry.text)
        || this.liveText || this.liveDetail ? 'working' : 'starting';
    },

    /** What the person sees as one line above the details, said with the Agent's name. */
    summary(name = __('The Agent')) {
      if (this.state === 'continued') {
        return __('Clarification sent');
      }

      if (this.state === 'unavailable') {
        return this.unavailable || __('Agent mode unavailable');
      }

      if (this.revoked()) {
        return this.erased() ? __('Work deleted') : __('Access to confirm');
      }

      if (!this.mission) {
        return __('Loading tracking…');
      }

      if (this.mission.status === 'reconciliation'
        && this.mission.error === 'session_creation_requires_reconciliation') {
        return friendlyError({ code: this.mission.error });
      }

      const stage = this.activityStage();
      const said = text => text.replace(':name', name);
      if (stage === 'queued') return said(__(':name is waiting for its turn'));
      if (stage === 'connecting') return said(__(':name is connecting to its provider…'));
      if (stage === 'verifying') return said(__(':name is checking that it started…'));
      if (stage === 'preparing') return said(__(':name is preparing its workspace…'));
      if (stage === 'starting') return said(__(':name is ready and about to start…'));
      if (stage === 'working') {
        const action = this.currentAction();
        if (action) return action;
        const last = [...this.history].reverse().find(entry =>
          ['assistant', 'commentary', 'action'].includes(entry.role) && Number(entry.created_at) > 0);
        const age = last ? Math.max(0, Math.floor(this.elapsed + Number(this.mission.created_at || 0) - Number(last.created_at))) : 0;
        const duration = age >= 60
          ? __(':count min').replace(':count', Math.floor(age / 60))
          : __(':count s').replace(':count', age);
        return age >= 20
          ? said(__(':name is still working · last activity :duration ago')).replace(':duration', duration)
          : said(__(':name is working…'));
      }

      // Pendant le travail, dire ce qui se passe maintenant vaut mieux que
      // répéter « en cours ».
      return this.label(this.executionStatus());
    },

    /**
     * Le déroulé du travail, dans l'ordre.
     *
     * Une session renvoie bien plus que des réponses : les commandes lancées,
     * les recherches, les appels d'outils. Tout était enregistré et rien
     * n'était montré, si bien qu'entre l'envoi et le résultat il n'y avait
     * rien à regarder.
     */
    timeline() {
      return this.entries().filter(entry => !entry.subagent_id);
    },

    /** Ce qu'un assistant délégué a fait, à ouvrir séparément. */
    subagentEntries(subagent) {
      return this.entries().filter(entry => entry.subagent_id === subagent.id);
    },

    entries() {
      return this.history.filter(entry => ['assistant', 'commentary', 'action', 'reasoning'].includes(entry.role)
        && (entry.text || entry.detail));
    },

    /** Ce que l'agent est en train de faire, pour la ligne d'état. */
    currentAction() {
      const action = [...this.history].reverse().find(entry => entry.role === 'action' && !entry.subagent_id);
      if (!action || ['done', 'failed', 'rejected'].includes(action.status) || action.id === this.refusedAction) return null;
      // La même phrase que dans le déroulé, pas « Claude · web_search » (recette 26/09).
      return (action.tool && (plainAction(action.tool.name, action.tool.arguments || {}) || action.tool.label)) || action.text;
    },

    actionIcon(entry) {
      return {
        command_execution: 'ti-terminal-2',
        web_search_call: 'ti-world-search',
        mcp_call: 'ti-plug-connected',
      }[entry.type] || 'ti-tool';
    },

    actionLabel(entry) {
      return entry.type === 'web_search_call' ? __('Web search: :query').replace(':query', entry.text) : entry.text;
    },

    /**
     * Ce qu'il reste de fenêtre de contexte, en pourcentage.
     *
     * Null tant que la capacité publiée ne déclare pas sa fenêtre : on ne
     * devine pas la taille d'un modèle.
     */
    contextLeft() {
      const left = this.mission?.context_left;
      return typeof left === 'number' ? left : null;
    },

    /**
     * Ce qu'il reste des crédits de l'espace, en pourcentage, et seulement
     * quand la réserve baisse.
     *
     * Prévenir avant le mur, sans jamais afficher un montant : personne ici ne
     * sait ce que vaut un crédit, et un pourcentage se lit sans le savoir.
     */
    creditsLeft() {
      const left = Alpine.store('workspace')?.credit_left_percent;
      return typeof left === 'number' && left <= 20 ? left : null;
    },

    /** Depuis combien de temps l'agent travaille, en minutes et secondes. */
    elapsedLabel() {
      const total = Math.max(0, Math.floor(this.elapsed));
      return String(Math.floor(total / 60)).padStart(2, '0') + ':' + String(total % 60).padStart(2, '0');
    },

    tick() {
      const started = Number(this.mission?.created_at || 0);
      this.elapsed = started ? Math.max(0, Math.floor(Date.now() / 1000) - started) : 0;

      if (!this.isRunning()) {
        clearInterval(this.clock);
        this.clock = null;
        return;
      }

      this.clock ||= setInterval(() => this.tick(), 1000);
    },

    /**
     * Ce lecteur peut-il agir sur ce travail, ou seulement le suivre ?
     *
     * Le serveur réserve l'arrêt, la reprise, le plafond, les autorisations et
     * le partage au propriétaire. Tant que le suivi ne l'a pas dit, on ne
     * suppose rien : un bouton qu'on ne peut pas utiliser vaut moins que pas
     * de bouton du tout.
     */
    canSteer() {
      return this.mission?.can_steer === true;
    },

    /**
     * Le travail s'est arrêté parce qu'un accès a changé.
     *
     * Le serveur sait repartir sur le contexte restant ; encore faut-il que le
     * fil le dise, sans quoi la personne ne voit que des commandes qui échouent.
     */
    revoked() {
      return this.mission?.context_revoked === true;
    },

    /** Une mission effacée pour confidentialité ne se reprend pas. */
    erased() {
      const status = this.mission?.cleanup_status;

      return status !== undefined && status !== null && status !== 'retained';
    },

    /** Pourquoi une demande s'est arrêtée, quand le serveur le dit. */
    stoppedReason() {
      if (!this.isRunning() && this.mission?.budget_ended) {
        // Le livrable est là : l'arrêt est venu après, il ne l'annule pas (24/09).
        return (this.mission.artifacts || []).some((artifact) => artifact.path)
          ? __('Deliverable saved, then stopped at the routine’s cap. If this keeps happening, raise its budget in Routines, Behavior tab.')
          : __('Stopped at the routine’s cap. Raise its budget in Routines, Behavior tab.');
      }
      return !this.isRunning() && this.executionStatus() !== 'succeeded' && this.mission?.error && !this.revoked()
        ? friendlyError({ code: this.mission.error })
        : null;
    },

    revokedReason() {
      return this.mission?.error
        ? friendlyError({ code: this.mission.error })
        : __('An access this work needs has changed.');
    },

    /** Le solde de l'espace est épuisé : la demande attend des crédits, rien d'autre. */
    exhausted() {
      return this.executionStatus() === 'waiting_budget';
    },

    /** Un budget signé ne grandit qu'avec l'accord de la personne, montant à l'appui. */
    signedBudget() {
      return this.mission?.auto_budget === false;
    },

    async extendBudget() {
      const amount = Number(this.extraBudget);
      if (!Number.isFinite(amount) || amount <= 0) return;
      if (await this.command('budget', { additional_credits: amount, accept_credit_cap: true })) {
        this.extraBudget = null;
      }
    },

    /**
     * Une tranche de plus pour un travail sans plafond signé. « Continuer » relançait la consigne :
     * une nouvelle tentative, sans mémoire, qui refaisait le film depuis le début (30/09).
     */
    async continueBudget() {
      const committed = Number(this.mission?.committed_credits) || 0;
      const cap = Number(this.mission?.credit_cap) || 0;
      const amount = Math.ceil(Math.max(0, committed - cap) + Math.max(750, committed * 0.25));
      return this.command('budget', { additional_credits: amount, accept_credit_cap: true });
    },

    /** En attente de budget : le solde de l'espace est vide, ou seule la tranche prévue est atteinte. */
    outOfCredits() {
      // Sans solde connu (illimité, ou hors mode session), rien ne dit qu'il est vide.
      const balance = Alpine.store('workspace')?.credit_balance;
      return this.exhausted() && balance != null && balance <= 0;
    },

    resumable() {
      if (this.mission?.resume_blocked_reason || ['session_creation_requires_reconciliation', 'usage_pending', 'attempt_cost_reconciliation_required'].includes(this.mission?.error)) return false;
      if (!this.mission || this.isRunning() || this.erased()) {
        return false;
      }

      // Une exécution de routine : la suivante arrive seule, ou « Lancer maintenant » dans Routines.
      if (this.mission.routine_id || !this.canSteer()) {
        return false;
      }

      return this.revoked()
        || ['succeeded', 'failed', 'cancelled', 'reconciliation'].includes(this.executionStatus());
    },

    /**
     * Le nom de l'assistant délégué qui a produit cette réponse.
     *
     * Le suivi porte déjà l'identifiant du sous-agent sur chaque réponse ; sans
     * le rendre, toutes se ressemblaient et leur contribution ne se lisait que
     * dans le repli technique.
     */
    subagentName(entry) {
      if (!entry?.subagent_id) {
        return null;
      }

      const subagent = (this.mission?.subagents || [])
        .find(candidate => candidate.id === entry.subagent_id);

      return subagent?.name || __('Delegated assistant');
    },

    pendingApprovals() {
      // Dans l'ordre où l'Agent les a demandées : « Plan 4 » s'affichait au-dessus de « Plan 1 » (26/09).
      return (this.mission?.operations || []).filter(o => o.status === 'waiting_approval')
        .sort((a, b) => String(a.id).localeCompare(String(b.id)));
    },

    /**
     * Les questions de l'assistant. Ce n'est pas une autorisation : il ne
     * demande pas s'il a le droit, il demande laquelle on veut.
     */
    pendingQuestions() {
      return (this.mission?.operations || []).filter(o => o.status === 'waiting_answer');
    },

    /** Les réponses proposées, bornées et rendues en texte brut. */
    questionOptions(operation) {
      return (operation.arguments?.options || [])
        .filter(option => typeof option === 'string' && option.trim())
        .slice(0, 6)
        .map((option, index) => ({ id: `${operation.id}-${index}`, value: option.slice(0, 80) }));
    },

    questionText(operation) {
      return String(operation.arguments?.question || '').slice(0, 300);
    },

    acceptsSeveral(operation) {
      return operation.arguments?.multiple === true;
    },

    /**
     * Every question of one call: the first, then its more_questions (26/09),
     * each keyed "<operation>" or "<operation>#<n>" for the card.
     */
    askedIn(operation) {
      const asked = [operation.arguments || {}, ...(operation.arguments?.more_questions || [])];
      return asked.map((question, index) => {
        const shaped = { id: operation.id, arguments: question };
        return { key: index === 0 ? operation.id : `${operation.id}#${index}`, question: this.questionText(shaped),
          options: this.questionOptions(shaped).map(option => option.value), multiple: this.acceptsSeveral(shaped) };
      });
    },

    /** Les cases cochées d'une question à choix multiple, par opération. */
    picked: {},

    toggleAnswer(operation, value) {
      const current = this.picked[operation.id] || [];
      this.picked[operation.id] = current.includes(value)
        ? current.filter(entry => entry !== value)
        : [...current, value];
    },

    isPicked(operation, value) {
      return (this.picked[operation.id] || []).includes(value);
    },

    async answer(operation, values, text = '', more = []) {
      const selected = values ?? (this.picked[operation.id] || []);

      if (!selected.length && !text.trim()) {
        return;
      }

      if (await this.command(`operations/${operation.id}/answer`, {
        fingerprint: operation.fingerprint,
        selected,
        text: text.trim(),
        ...(more.length ? { more } : {}),
      })) {
        delete this.picked[operation.id];
        this.notice = __('Answer sent.');
      }
    },

    /** The questions already answered, with the answer given, for the folded summary. */
    answeredQuestions() {
      return (this.mission?.operations || [])
        .filter(operation => operation.status === 'done' && operation.arguments?.question && operation.result?.output)
        .map(operation => {
          let reply = {};
          try { reply = JSON.parse(operation.result.output) || {}; } catch { reply = {}; }
          return [{ id: operation.id, question: this.questionText(operation),
            answer: [...(reply.selected || []), reply.text].filter(Boolean).join(', ') },
          ...(reply.more || []).map((row, index) => ({ id: `${operation.id}#${index + 1}`, question: String(row.question || '').slice(0, 300),
            answer: [...(row.selected || []), row.text].filter(Boolean).join(', ') }))];
        })
        .flat()
        .filter(row => row.answer);
    },

    /** Le nom métier de l'action, celui de la version que la mission exécute. */
    operationName(operation) {
      return (operation.native_provider && plainAction(operation.name, operation.arguments || {}))
        || operation.label || (operation.name || '').replaceAll('_', ' ');
    },

    /** Le code d'un outil natif se replie : la phrase suffit pour décider, le détail reste à portée. */
    operationTechnical(operation) {
      return Boolean(operation.native_provider && plainAction(operation.name, operation.arguments || {}));
    },

    operationFields(operation) {
      return operationFields(operation);
    },

    /** Modifier puis accepter (27/09) : les champs qu'on peut changer, sur ce qu'Avatawork exécute lui-même. */
    editableFields(operation) {
      return operation?.native_provider ? [] : editableFields(operation?.raw_arguments || {});
    },

    editsFrom(fields) { return editsFrom(fields); },

    /** Le coût de la version modifiée, avant de l'autoriser. */
    async estimateEdits(operation, edits) {
      try {
        const result = await api.post('/missions/' + this.missionId + '/operations/' + operation.id + '/estimate', { arguments: edits },
          { headers: { 'Idempotency-Key': crypto.randomUUID() }, errorHandler: false });
        return result.data?.estimated_credits ?? null;
      } catch { return null; }
    },


    /** La consigne de correction jointe à un refus, par opération. */
    refusals: {},

    /** Les actions pour lesquelles on ne veut plus être interrompu ici. */
    blanket: {},

    /** L'action que la personne vient de refuser, en attendant que le serveur le dise. */
    refusedAction: null,

    async decide(operation, approve, edits = null) {
      const reason = approve ? '' : (this.refusals[operation.id] || '');
      const always = approve && this.blanket[operation.id] === true;

      if (await this.command(`operations/${operation.id}/decision`, {
        fingerprint: operation.fingerprint,
        approve,
        reason,
        always,
        ...(approve && edits ? { arguments: edits } : {}),
      })) {
        delete this.refusals[operation.id];
        delete this.blanket[operation.id];
        // Refusée, elle n'est plus « en cours » : la ligne en direct la montrait jusqu'au prochain relevé (27/09).
        if (!approve) this.refusedAction = [...this.history].reverse().find(entry => entry.role === 'action' && !entry.subagent_id)?.id ?? null;
        this.notice = approve
          ? (always ? __('Action allowed. You won’t be asked again for this request.') : __('Action allowed.'))
          : __('Action declined.');
      }
    },

    async stop() {
      if (await this.command('cancel', {})) {
        this.notice = __('Stop requested.');
      }
    },

    /**
     * Repart sur la même demande et les mêmes documents. Après une révocation
     * d'accès, la personne confirme d'abord le contexte qui lui reste.
     */
    /**
     * Ce que la personne ajoute à la reprise. La demande, elle, ne se renvoie plus : le serveur dit à
     * l'Agent de reprendre là où il en était, dans la même session quand elle existe encore (t25).
     */
    resumeInstruction() {
      return this.resumePrompt || '';
    },

    async resume() {
      if (this.revoked() && !this.confirmResume) {
        return;
      }

      const prompt = (this.mission?.prompt || '').trim();
      const remark = this.resumeInstruction().trim();

      // Une précision ouverte puis laissée vide ne relance rien.
      if (!prompt || (this.resumePrompt !== null && !remark)) {
        return;
      }

      if (await this.command('resume', {
        confirm_context: true,
        prompt,
        ...(remark ? { remark } : {}),
        sources: this.mission?.sources || [],
        connections: this.mission?.connections || {},
      })) {
        this.confirmResume = false;
        this.resumePrompt = null;
        this.notice = __('Resume prepared.');
      }
    },

    async shareArtifact(artifact) {
      if (!artifact.reviewAccepted) {
        return;
      }

      if (await this.command(`artifacts/${artifact.id}/share`, {
        approved: true,
        fingerprint: artifact.share_fingerprint,
        visibility: 'workspace',
      })) {
        this.notice = __('Deliverable shared with your workspace.');
      }
    },

    async refresh() {
      if (this.disposed || !this.missionId) {
        return;
      }

      clearTimeout(this.timer);
      const epoch = ++this.epoch;
      const id = this.missionId;

      // The history does not wait for the snapshot: after a reload, the steps
      // come back in one round trip instead of two (recette 26/09).
      const history = this.loadHistory();

      try {
        const snapshot = (await api.get('/missions/' + id)).data;

        if (epoch !== this.epoch || this.missionId !== id) {
          return;
        }

        // « Action autorisée. » restait affiché sous « a atteint son budget » : une notice
        // dit ce qui vient de se passer, elle s'efface quand le travail change d'état (26/09).
        if (this.mission && this.mission.status !== snapshot.status) this.notice = '';
        // Un suivi raté une fois (réseau, session) n'est pas un travail raté : « La demande n'a pas
        // abouti » restait sous un travail qui tournait très bien (recette 27/09).
        if (this.refreshFailed) { this.error = ''; this.refreshFailed = false; }
        this.mission = snapshot;
        this.tick();
        await history;
        if (Object.keys(this.pendingKeys).length && Date.now() - this.lastReceiptCheck > 15000) {
          this.lastReceiptCheck = Date.now();
          await this.reconcilePendingGestures();
        }
        this.publish();

        if (this.isRunning()) {
          this.follow(id);
        } else {
          this.stream?.close();
          this.stream = null;
          this.liveText = '';
          this.liveDetail = '';
          this.projectMessage();
        }
      } catch (e) {
        if ([401, 403, 404].includes(e?.response?.status || e?.status)) {
          const gone = (e?.response?.status || e?.status) === 404;
          this.stream?.close();
          this.stream = null;
          this.mission = null;
          this.history = [];
          this.liveParts = {};
          this.liveText = '';
          this.liveDetail = '';
          this.gone = gone;
          // Effacé n'est pas interdit : on le dit sans alarme, les livrables déjà
          // déposés restant dans la Bibliothèque.
          this.error = gone ? '' : __('You no longer have access to this work.');
          this.notice = gone ? __('This work was deleted. Deliverables it already saved stay in the Library.') : '';
          this.projectMessage();
          return;
        }

        this.error = friendlyError(e);
        this.refreshFailed = true;
      } finally {
        if (!this.disposed && (this.isRunning() || Date.now() < (this.watchUntil || 0))) {
          this.timer = setTimeout(() => this.refresh(), this.isRunning() ? 5000 : 2000);
        }
      }
    },

    async loadHistory(older = false) {
      const id = this.missionId;

      if (!id) {
        return;
      }

      try {
        const query = older && this.historyBefore
          ? '?before=' + encodeURIComponent(this.historyBefore)
          : '';
        const response = (await api.get('/missions/' + id + '/history' + query)).data;

        if (this.missionId !== id) {
          return;
        }

        const entries = new Map(this.history.map(entry => [entry.id, entry]));

        if (response.cursor_reset) {
          entries.clear();
          this.notice = __('History was refreshed after archiving.');
        }

        for (const entry of response.data || []) {
          entries.set(entry.id, entry);
        }

        const firstLoad = this.history.length === 0;
        this.history = [...entries.values()]
          .sort((a, b) => a.created_at - b.created_at || a.id.localeCompare(b.id));
        this.reconcileLiveParts();

        if (older || firstLoad) {
          this.historyBefore = response.next_cursor || null;
        }
      } catch {
        // Polling stays authoritative; a missing page is not a failure to show.
      }
    },

    /** Same bounded server stream the supervision screen follows. */
    async follow(id) {
      if (this.stream || typeof AbortController === 'undefined') {
        return;
      }

      const controller = new AbortController();
      this.stream = { close: () => controller.abort() };
      this.streamCursor = 0;
      this.liveParts = {};

      try {
        while (!controller.signal.aborted && !this.disposed) {
          const response = await api.get('/missions/' + id + '/events', { after: String(this.streamCursor) }, {
            signal: controller.signal,
            headers: { Accept: 'text/event-stream' },
            errorHandler: false,
          });

          if (!response.body || !response.headers.get('Content-Type')?.includes('text/event-stream')) {
            return;
          }

          const reader = response.body.getReader();
          const decoder = new TextDecoder();
          let buffer = '';

          try {
            while (!controller.signal.aborted) {
              const { done, value } = await reader.read();

              if (done || controller.signal.aborted) {
                break;
              }

              buffer += decoder.decode(value, { stream: true });

              if (buffer.length > 2097152) {
                throw new Error('stream_frame_too_large');
              }

              let match;
              while ((match = /\r?\n\r?\n/.exec(buffer))) {
                const frame = buffer.slice(0, match.index);
                buffer = buffer.slice(match.index + match[0].length);
                const lines = frame.split(/\r?\n/);
                const sequence = Number(lines.find(l => l.startsWith('id:'))?.slice(3));
                const json = lines.filter(l => l.startsWith('data:')).map(l => l.slice(5).trimStart()).join('\n');

                if (!json || !Number.isSafeInteger(sequence) || sequence <= this.streamCursor) {
                  continue;
                }

                const data = JSON.parse(json);
                this.streamCursor = sequence;

                if (data.type === 'mission.live') {
                  this.acceptLivePart(data.payload);
                }
              }
            }
          } finally {
            await reader.cancel();
          }

          await new Promise(resolve => setTimeout(resolve, 1000));
        }
      } catch {
        // The five-second poll keeps the panel truthful without the stream.
      } finally {
        this.stream = null;
      }
    },

    acceptLivePart(part) {
      if (!part?.item_id || part.subagent_id || typeof part.delta !== 'string') {
        return;
      }

      // Une réponse qui s'écrit et une commande qui tourne ne se lisent pas au
      // même endroit : le fournisseur les distingue par le nom de l'événement.
      const answer = String(part.type || '').includes('output_text.delta');
      const key = [part.turn_id, part.item_id, part.output_index || 0, part.content_index || 0].join(':');
      this.liveParts[key] = {
        itemId: part.item_id,
        answer,
        text: ((this.liveParts[key]?.text || '') + part.delta).slice(-30000),
      };

      while (Object.keys(this.liveParts).length > 32) {
        delete this.liveParts[Object.keys(this.liveParts)[0]];
      }

      this.reconcileLiveParts();
    },

    /** Reconcile on polling too: the last delta can precede the saved item. */
    reconcileLiveParts() {
      const saved = new Set((this.mission?.items || []).map(row => row.item?.id));
      const live = Object.values(this.liveParts).filter(row => !saved.has(row.itemId));
      this.liveText = live.filter(row => row.answer).map(row => row.text).join('\n').slice(-30000);
      // Le travail en cours n'a pas d'historique à garder : seules les
      // dernières lignes servent, comme une console qu'on regarde tourner.
      this.liveDetail = live.filter(row => !row.answer).map(row => row.text).join('\n').slice(-2000);
      this.projectMessage();
    },

    async command(path, body, options = {}) {
      if (!this.missionId) {
        return null;
      }

      const result = await this.post('/missions/' + this.missionId + '/' + path, body, options);

      if (result) {
        // Le serveur traite la commande juste après : un travail en pause n'était plus suivi,
        // et « a atteint son budget » restait affiché après l'ajout (recette 26/09).
        this.watchUntil = Date.now() + 60000;
        await this.refresh();
      }

      return result;
    },

    /**
     * Une clé par geste, pas par contenu.
     *
     * Deux gestes volontaires identiques — augmenter deux fois le plafond du
     * même montant — doivent compter deux fois. Un clic répété parce que le
     * réseau n'a pas répondu ne doit compter qu'une fois. La clé est donc
     * tirée au clic et conservée tant que ce geste n'a pas reçu de réponse.
     */
    async gestureSlot(path, body) {
      const input = path + ' ' + JSON.stringify(body);
      const slot = globalThis.crypto?.subtle
        ? 'sha256:' + [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(input)))]
          .map(byte => byte.toString(16).padStart(2, '0')).join('')
        : input;

      if (!this.pendingKeys[slot]) {
        this.pendingKeys[slot] = crypto.randomUUID();
        this.savePendingKeys();
      }

      return slot;
    },

    readPendingKeys() {
      try {
        const saved = JSON.parse(globalThis.sessionStorage?.getItem('agent-gestures:' + this.missionId) || '{}');
        return Object.fromEntries(Object.entries(saved).filter(([slot, key]) =>
          slot.startsWith('sha256:') && /^[0-9a-f-]{36}$/i.test(key)).slice(0, 20));
      } catch { return {}; }
    },

    savePendingKeys() {
      try {
        const storage = globalThis.sessionStorage;
        if (!storage || !this.missionId) return;
        const saved = Object.fromEntries(Object.entries(this.pendingKeys).filter(([slot]) => slot.startsWith('sha256:')).slice(-20));
        if (Object.keys(saved).length) storage.setItem('agent-gestures:' + this.missionId, JSON.stringify(saved));
        else storage.removeItem('agent-gestures:' + this.missionId);
      } catch { /* The key still survives in this page when storage is disabled. */ }
    },

    async reconcilePendingGestures() {
      const id = this.missionId;
      if (!id) return;
      for (const [slot, key] of Object.entries(this.pendingKeys)) {
        try {
          const receipt = (await api.get('/missions/' + id + '/commands', { key }, { errorHandler: false })).data;
          if (this.missionId !== id) return;
          if (receipt?.found) {
            delete this.pendingKeys[slot];
            this.savePendingKeys();
          }
        } catch { /* Preserve the key for the next refresh or retry. */ }
      }
    },

    async post(path, body = {}, options = {}) {
      this.busy = true;
      this.error = '';
      this.errorCode = '';
      this.notice = '';

      let slot = null;

      try {
        if (!globalThis.crypto?.randomUUID) {
          this.error = __('Open Avatawork over a secure connection to start this request.');
          return null;
        }

        slot = await this.gestureSlot(path, body);
        if (options.idempotencyKey) {
          this.pendingKeys[slot] = options.idempotencyKey;
          this.savePendingKeys();
        }

        const data = (await api.post(path, body, {
          headers: { 'Idempotency-Key': this.pendingKeys[slot] },
        })).data;

        delete this.pendingKeys[slot];
        this.savePendingKeys();

        return data;
      } catch (e) {
        // A lost HTTP reply is ambiguous. Ask the durable mission ledger
        // before telling the person that the gesture failed or retrying it.
        if (!e?.response && slot !== null && this.missionId && path.startsWith('/missions/' + this.missionId + '/')) {
          try {
            const receipt = (await api.get('/missions/' + this.missionId + '/commands',
              { key: this.pendingKeys[slot] }, { errorHandler: false })).data;
            if (receipt?.found) {
              delete this.pendingKeys[slot];
              this.savePendingKeys();
              this.notice = __('The Agent received your request; tracking updated.');
              return receipt;
            }
          } catch { /* The same key remains available for an intentional retry. */ }
        }
        // Le serveur a répondu : on sait ce qui s'est passé, ce geste est clos.
        // Sans réponse, la demande a pu atteindre le serveur malgré tout, donc
        // le nouvel essai doit repartir sur la même clé.
        if (slot !== null && e?.response) {
          delete this.pendingKeys[slot];
          this.savePendingKeys();
        }

        this.error = friendlyError(e);
        this.errorCode = e?.response?.data?.code || '';
        return null;
      } finally {
        this.busy = false;
      }
    },
  }));

  /**
   * La carte d'un appel à l'Agent, dans la réponse du chat qui l'a décidé.
   *
   * « Demander mon accord » : elle présente le travail proposé et attend
   * Lancer ou Annuler. Une fois lancé, elle rattache le suivi au message et
   * montre où en est l'Agent ; le travail lui-même s'affiche à la suite.
   */
  Alpine.data('agentCall', (part, message, conversationId) => ({
    part, message, conversationId,
    result: null,
    missionId: null,
    pending: false,
    expired: false,
    dismissed: false,
    busy: false,
    error: '',
    launchKey: null,
    /** Le plafond que la personne signe en lançant, et ce que son espace peut engager. */
    budget: null,
    available: null,
    /** Le montant se règle à la demande : par défaut, l'estimation affichée. */
    editBudget: false,
    /** Son visage et son rôle, lus dans le catalogue que le chat a déjà chargé (posé par le gabarit). */
    profile: () => null,

    init() {
      try { this.result = JSON.parse(part.result || 'null'); } catch { this.result = null; }
      this.resolve();
      // Le chat remplace le message par sa version enregistrée à la fin de la
      // réponse, sans le suivi : tant que la carte vit, elle le fait reposer.
      this.watchdog = setInterval(() => {
        const thread = this.thread();
        if (this.missionId && (!thread || thread.disposed)) { this.bind(this.missionId); }
      }, 2000);
    },

    destroy() { clearInterval(this.watchdog); },

    get task() { return String(part.params?.task || ''); },
    get agentName() { return this.result?.agent || __('Agent'); },
    storageKey() { return 'agent-call-dismissed:' + (this.result?.preparation_id || ''); },

    async resolve() {
      const result = this.result;
      if (!result) return;
      if (result.status === 'started' && result.mission_id) { this.bind(result.mission_id); return; }
      if (result.status !== 'awaiting_confirmation' || !result.preparation_id) return;
      try { if (localStorage.getItem(this.storageKey())) { this.dismissed = true; return; } } catch { /* préférence locale seulement */ }
      try {
        const proposal = (await api.get('/missions/preparations/' + result.preparation_id)).data;
        if (proposal.mission_id) { this.bind(proposal.mission_id); return; }
        if (proposal.status === 'cancelled') { this.dismissed = true; return; }
        this.budget = proposal.credit_cap;
        this.available = proposal.available_credits;
        this.pending = true;
      } catch {
        // Une proposition expire au bout d'une heure : le travail lancé la
        // garde en mémoire, on le retrouve dans ceux de la conversation.
        try {
          const missions = (await api.get('/missions', { conversation: this.conversationId })).data.data || [];
          const launched = missions.find(mission => mission.preparation_id === result.preparation_id);
          if (launched) { this.bind(launched.id); return; }
        } catch { /* la carte dit simplement que la proposition a expiré */ }
        this.expired = true;
      }
    },

    bind(missionId) {
      this.pending = false;
      this.missionId = missionId;
      // La carte reçoit une copie du message : c'est le chat qui pose le suivi
      // sur le sien, celui que le fil affiche.
      window.dispatchEvent(new CustomEvent('agent-call-bound', { detail: { messageId: this.message?.id, missionId } }));
    },

    thread() {
      return Alpine.store('agentThreads')?.threads?.[this.message?.id] || null;
    },

    state() {
      if (this.missionId) {
        const thread = this.thread();
        if (thread?.gone) return __('Work deleted');
        if (!thread?.mission) return __('Loading tracking…');
        // Un état, pas la commande en cours : le détail se lit dans le fil.
        return thread.label(thread.executionStatus());
      }
      if (this.result?.status === 'unavailable') return __('Unavailable');
      if (this.dismissed) return __('Aborted');
      if (this.expired) return __('Proposal expired');
      return this.pending ? __('Awaiting your approval') : '';
    },

    running() { return Boolean(this.missionId && this.thread()?.isRunning()); },

    /**
     * Le bloc de travail (25/09) : un seul endroit pour l'Agent, qui change
     * d'état au lieu d'empiler carte, étapes, demandes et notices.
     */
    phase() {
      if (this.pending) return 'pending';
      if (this.missionId) {
        const thread = this.thread();
        if (thread?.gone) return 'gone';
        if (!thread?.mission) return 'loading';
        const status = thread.executionStatus();
        if (WAITING.includes(status)) {
          // Tout est décidé : il ne vous attend plus, il travaille, même si le serveur ne l'a pas
          // encore dit (une génération lancée affichait « attend votre autorisation » 3 min, 27/09).
          const open = status === 'waiting_user' ? thread.pendingQuestions().length
            : status === 'waiting_approval' ? thread.pendingApprovals().length : 1;
          return open > 0 ? status : 'running';
        }
        if (thread.isRunning()) return 'running';
        return ['succeeded', 'cancelled'].includes(status) ? status : 'failed';
      }
      if (this.result?.status === 'unavailable') return 'unavailable';
      if (this.dismissed) return 'dismissed';
      if (this.expired) return 'expired';
      return 'loading';
    },

    waiting() { return WAITING.includes(this.phase()); },

    /** Déplié, comme chez Atoms, jusqu'à ce que la personne le replie. */
    open: true,
    toggle() { this.open = !this.open; },

    segments(steps) { return agentStepSegments(steps, this.creations()); },

    /**
     * Ce qu'il fait maintenant, dit en bas du fil, là où l'on regarde (27/09) : une longue attente
     * sans signe de vie laissait croire à une panne. Dans l'ordre : il génère, il agit, il s'est
     * heurté à une erreur et reprend, il réfléchit, sinon depuis quand il n'a rien montré.
     */
    liveActivity() {
      const thread = this.thread();
      if (!thread) return '';
      const stage = thread.activityStage();
      if (stage !== 'working' && !WAITING.includes(stage)) return this.activity();
      const said = text => text.replace(':name', this.agentName);
      const pending = this.creations().filter(creation => creation.status === 'pending');
      if (pending.length === 1) return said(__(':name is generating “:title”…')).replace(':title', this.creationCaption(pending[0]));
      if (pending.length > 1) return said(__(':name is generating :count creations…')).replace(':count', pending.length);
      const action = thread.currentAction();
      if (action) return action + '…';
      const last = [...(thread.history || [])].reverse().find(entry => entry.role === 'action');
      if (last?.status === 'failed') return said(__(':name hit a snag and is trying another way…'));
      if (thread.liveDetail) return said(__(':name is thinking…'));
      return thread.summary(this.agentName);
    },

    /** Ce qu'il a créé en chemin, sans ce qu'il a déjà livré (26/09). */
    creations() {
      const mission = this.thread()?.mission;
      const delivered = new Set((mission?.artifacts || []).map(artifact => artifact.library_item_id).filter(Boolean));
      return (mission?.creations || []).filter(creation => !delivered.has(creation.library_item_id));
    },

    /** Sa légende : son titre quand il est court (« Plan 1 moto »), sinon ce qu'elle est. */
    creationCaption(creation) {
      // Seul un préfixe d'un mot (la marque : « Kpakpato - ») s'efface ; « Attiéké poisson braisé - photo pub » reste entier.
      const title = String(creation.title || '').replace(/^[^\s\-–:]{1,20}\s[-–:]\s/, '').trim();
      return title && title.length <= 40 ? title : this.creationLabel(creation);
    },

    creationLabel(creation) {
      return { image: __('Image'), video: __('Video shot'), voice: __('Voice-over'), music: __('Music'), montage: __('Video edit') }[creation.type]
        || { video: __('Video shot'), audio: __('Sound') }[creation.kind] || __('Image');
    },

    /** « Travail en cours », puis « 5 étapes traitées » : une étape est une phrase de l'Agent. */
    processLabel(steps) {
      if (this.waiting()) return __('Paused');
      if (this.running()) return __('Working');
      // Arrêté avant sa première phrase, il affichait « 0 étapes traitées » au-dessus de ses actions (27/09).
      const count = steps.filter(step => !['tool', 'instruction'].includes(step.type)).length || steps.filter(step => step.type === 'tool').length;
      return (count === 1 ? __(':count step done') : __(':count steps done')).replace(':count', count);
    },

    /** The same concrete stage appears in the card and in the message status. */
    activity(steps) {
      const thread = this.thread();
      if (thread?.activityStage() === 'queued') return this.queuedLabel();
      return thread?.summary(this.agentName) || __(':name is getting ready…').replace(':name', this.agentName);
    },

    /** Qui occupe la place : un travail de la personne se nomme, celui d'un autre non. */
    queuedLabel() {
      const holder = this.thread()?.mission?.waiting_for;
      const label = !holder ? __(':name is waiting for its turn')
        : holder.mine ? __(':name is waiting for its turn, after “:job”')
        : __(':name is waiting for its turn, after another person’s work');
      return label.replace(':name', this.agentName).replace(':job', holder?.prompt || '');
    },

    /** Le fil du travail qui occupe la place, pour aller le débloquer. */
    queuedHref() {
      const holder = this.thread()?.executionStatus() === 'queued' ? this.thread()?.mission?.waiting_for : null;
      return holder?.conversation_id ? '/app/chat/' + holder.conversation_id : null;
    },

    /** L'heure de la ligne de parole : quand l'Agent a pris la main. */
    clock() {
      const started = Number(this.thread()?.mission?.created_at || 0);
      return started ? new Date(started * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
    },

    icon() {
      return {
        pending: 'ti-player-play', loading: 'ti-sparkles', running: 'ti-sparkles',
        waiting_user: 'ti-message-question', waiting_approval: 'ti-shield-question', waiting_budget: 'ti-coins',
        succeeded: 'ti-check', failed: 'ti-alert-circle', cancelled: 'ti-player-stop', dismissed: 'ti-player-stop',
        expired: 'ti-clock-off', unavailable: 'ti-circle-off', gone: 'ti-circle-off',
      }[this.phase()];
    },

    /** Ce qu'il fait maintenant pendant le travail ; sinon, où il en est. */
    headline() {
      const phase = this.phase();
      if (phase === 'running') return this.thread().currentAction() || __('is working…');
      // Arrêté par la durée maximale, pas par la personne (recette 26/09).
      if (phase === 'cancelled' && this.thread()?.mission?.error === 'mission_time_limit') return __('reached its maximum working time');
      return {
        pending: __('ready to start'), loading: __('Getting the Agent’s tracking ready…'),
        waiting_user: __('is waiting for your answers'), waiting_approval: __('needs your approval'), waiting_budget: __('has reached its budget'),
        succeeded: __('is done'), failed: __('did not finish'), cancelled: __('was stopped'), dismissed: __('cancelled'),
        expired: __('proposal expired'), unavailable: __('unavailable'), gone: __('work erased'),
      }[phase];
    },

    /**
     * À droite de la ligne : l'estimation, puis ce qu'il a créé et engagé pendant qu'il travaille
     * (idée de Fal Agent, 29/09 : le coût se suit en direct), enfin ce que le travail a coûté.
     */
    meta() {
      const phase = this.phase();
      const credits = count => __(':count credits').replace(':count', Math.ceil(count).toLocaleString());
      if (phase === 'pending') return this.result?.estimated_credits ? '≈ ' + credits(this.result.estimated_credits) : '';
      const thread = this.thread();
      const mission = thread?.mission;
      if (!mission) return '';
      const made = (mission.creations || []).filter(creation => creation.status !== 'failed').length;
      const creations = made ? (made === 1 ? __(':count creation') : __(':count creations')).replace(':count', made) : '';
      if (thread.isRunning() || this.waiting()) {
        return [creations, mission.committed_credits > 0 ? credits(mission.committed_credits) : ''].filter(Boolean).join(' · ');
      }
      const spent = mission.charged_credits ?? mission.observed_credits;
      const seconds = mission.finished_at ? mission.finished_at - mission.created_at : null;
      const duration = seconds > 0 ? (seconds < 60 ? __(':count s').replace(':count', seconds) : __(':count min').replace(':count', Math.round(seconds / 60))) : '';
      return [creations, duration, spent != null && spent > 0 ? credits(spent) : ''].filter(Boolean).join(' · ');
    },

    unavailableReason() {
      return this.result?.status === 'unavailable' ? friendlyError({ code: this.result.reason }) : '';
    },

    modeLabel() { return agentModeLabel(this.result?.authorization_mode); },

    budgetValid() {
      const budget = Number(this.budget);
      return Number.isFinite(budget) && budget > 0 && (this.available == null || budget <= this.available);
    },

    /** Le plafond signé d'un travail lancé ; une tranche automatique n'en est pas un. */
    signedCap() {
      const mission = this.thread()?.mission;
      return mission?.auto_budget === false ? mission.credit_cap : null;
    },

    async launch() {
      if (this.busy || !this.result?.preparation_id || !this.budgetValid()) return;
      this.busy = true; this.error = '';
      this.launchKey ||= crypto.randomUUID();
      try {
        const mission = (await api.post('/missions/preparations/' + this.result.preparation_id + '/launch', { accepted: true, credit_cap: Number(this.budget) },
          { headers: { 'Idempotency-Key': this.launchKey } })).data;
        this.bind(mission.id);
      } catch (e) {
        this.error = friendlyError(e);
        if (e?.response) this.launchKey = null;
      } finally { this.busy = false; }
    },

    /** Annulé sur le serveur : la carte ne se relance plus, sur aucun appareil. */
    async cancel() {
      if (this.busy || !this.result?.preparation_id) return;
      this.busy = true; this.error = '';
      try {
        const proposal = (await api.post('/missions/preparations/' + this.result.preparation_id + '/cancel', {},
          { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
        if (proposal?.mission_id) { this.bind(proposal.mission_id); return; }
        this.pending = false;
        this.dismissed = true;
        try { localStorage.setItem(this.storageKey(), '1'); } catch { /* préférence locale seulement */ }
      } catch (e) {
        this.error = friendlyError(e);
      } finally { this.busy = false; }
    },

    stop() { this.thread()?.stop(); },
  }));

  /**
   * Un automatisme proposé par le chat. Rien ne tourne avant « Activer » :
   * c'est l'accord de la personne, pas celui du modèle.
   */
  Alpine.data('agentSchedule', (part) => ({
    result: null,
    proposal: null,
    busy: false,
    error: '',
    /** Ce que chaque exécution pourra dépenser, signé en activant. */
    budget: null,

    init() {
      try { this.result = JSON.parse(part.result || 'null'); } catch { this.result = null; }
      this.load();
    },

    get task() { return String(part.params?.task || ''); },
    get agentName() { return this.proposal?.agent || this.result?.agent || __('Agent'); },

    async load() {
      if (this.result?.status !== 'awaiting_confirmation' || !this.result.schedule_id) return;
      try {
        this.proposal = (await api.get('/missions/schedules/' + this.result.schedule_id)).data;
        this.budget = this.proposal.credit_cap;
      } catch (e) { this.error = friendlyError(e); }
    },

    rhythm() {
      const p = this.proposal || this.result || {};
      const every = { hour: __('Hourly'), day: __('Every day'), week: __('Every week'), month: __('Every month'), quarter: __('Every quarter') }[p.every] || '';
      const first = p.first_run ? new Date(p.first_run) : null;
      const from = first && !isNaN(first) ? first.toLocaleString(undefined, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }) : '';
      const until = p.until ? new Date(p.until + 'T12:00').toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }) : '';
      return [every, from && __('from :date').replace(':date', from), until && __('until :date').replace(':date', until)].filter(Boolean).join(' · ');
    },

    state() {
      if (this.result?.status === 'unavailable') return __('Unavailable');
      return { active: __('To enable'), accepted: __('Enabled'), declined: __('Aborted') }[this.proposal?.status] || '';
    },

    unavailableReason() {
      return this.result?.status === 'unavailable' ? friendlyError({ code: this.result.reason }) : '';
    },

    budgetValid() {
      const budget = Number(this.budget);
      return Number.isFinite(budget) && budget > 0;
    },

    async decide(action) {
      if (this.busy || !this.proposal) return;
      if (action === 'accept' && !this.budgetValid()) return;
      this.busy = true; this.error = '';
      try {
        this.proposal = (await api.post('/missions/schedules/' + this.proposal.id + '/' + action,
          { timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC', ...(action === 'accept' ? { credit_cap: Number(this.budget) } : {}) },
          { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
      } catch (e) { this.error = friendlyError(e); }
      finally { this.busy = false; }
    },
  }));
}
