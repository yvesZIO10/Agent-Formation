import Alpine from 'alpinejs';
import api from './api.js';
import { statusLabel, friendlyError } from './missions.js';
import { __ } from '../base/translate';

/**
 * Autoriser un membre à utiliser son compte connecté.
 *
 * Cet écran vit avec les comptes eux-mêmes, dans « Outils connectés », et non
 * dans une seconde gestion des connexions : l'autorisation porte sur le compte
 * que la personne vient d'y brancher.
 */
export function agentDelegations() {
  Alpine.data('agentDelegations', () => ({
    capabilities: [],
    capability: '',
    connections: [],
    delegations: [],
    members: [],

    account: '',
    actions: [],
    users: [],
    endsAt: '',
    enterprise: false,

    busy: false,
    loading: true,
    loadError: false,
    // The grant awaiting confirmation in V5's delete-modal.
    revokeTarget: null,

    async init() {
      await this.reload();
    },

    async reload() {
      this.loading = true;
      this.loadError = false;

      try {
        this.capabilities = (await api.get('/missions/catalogue')).data.models || [];
        if (!this.capability && this.capabilities.length === 1) {
          this.capability = this.capabilities[0].id;
        }

        this.connections = (await api.get('/missions/connections')).data.data || [];
        this.delegations = (await api.get('/missions/delegations')).data.data || [];

        const workspace = Alpine.store?.('workspace');
        this.members = workspace?.id
          ? (await api.get('/workspaces/' + workspace.id)).data.users || []
          : [];
      } catch {
        this.loadError = true;
      } finally {
        this.loading = false;
      }
    },

    /** Rien à proposer tant qu'aucune capacité n'est publiée pour cet espace. */
    get available() {
      return this.capabilities.length > 0 && this.connections.length > 0;
    },

    label(status) {
      return statusLabel(status);
    },

    toolLabel(action) {
      return this.capabilities.find(c => c.id === this.capability)?.tool_labels?.[action]
        || action.replaceAll('_', ' ');
    },

    /** Actions que ce compte peut réellement porter pour la capacité choisie. */
    delegationActions() {
      if (this.account === '') {
        return [];
      }

      const connection = this.connections[Number(this.account)];
      if (connection?.provider === 'microsoft') {
        return connection.actions || [];
      }

      const tools = this.capabilities.find(c => c.id === this.capability)?.connection_tools || [];

      return tools.filter(action => !connection?.actions || connection.actions.includes(action));
    },

    accountLabel(grant) {
      const id = grant.payload.connection_id || grant.payload.binding_id;

      return this.connections.find(c => c.id === id)?.label || __('Authorized account');
    },

    grantMembers(grant) {
      return (grant.payload.user_ids || [])
        .map(id => this.members.find(m => m.id === id)?.name || __('Authorized member'))
        .join(', ');
    },

    grantActions(grant) {
      return (grant.payload.actions || []).map(a => this.toolLabel(a)).join(', ');
    },

    async save() {
      if (this.account === '' || !this.endsAt || !this.users.length || !this.actions.length) {
        return;
      }

      const connection = this.connections[Number(this.account)];
      if (!connection) {
        return;
      }

      const body = {
        provider: connection.provider || 'composio',
        ...(connection.provider === 'microsoft'
          ? { binding_id: connection.binding_id }
          : { connection_id: connection.id, model: this.capability }),
        user_ids: this.users,
        actions: this.actions,
        enterprise: this.enterprise,
        expires_at: Number(this.endsAt),
      };

      if (await this.post('/missions/delegations', body)) {
        window.toast?.success(__('Authorization saved.'));
        this.users = [];
        this.actions = [];
        this.endsAt = '';
        await this.reload();
      }
    },

    confirmRevoke(grant) {
      this.revokeTarget = grant;
      window.modal?.open('agent-delegation-revoke-modal');
    },

    async revoke(grant) {
      if (await this.post('/missions/delegations/' + grant.id + '/revoke', {})) {
        window.modal?.close();
        this.revokeTarget = null;
        window.toast?.success(__('Authorization revoked.'));
        await this.reload();
      }
    },

    /** Une clé d'idempotence par contenu : un double clic n'autorise pas deux fois. */
    async post(path, body) {
      this.busy = true;

      try {
        if (!globalThis.crypto?.subtle) {
          window.toast?.error(__('Open Avatawork over a secure connection to save this authorization.'));
          return null;
        }

        const digest = await crypto.subtle.digest(
          'SHA-256',
          new TextEncoder().encode(JSON.stringify([path, body])),
        );
        const key = Array.from(new Uint8Array(digest))
          .map(n => n.toString(16).padStart(2, '0'))
          .join('');

        return (await api.post(path, body, { headers: { 'Idempotency-Key': key } })).data;
      } catch (e) {
        window.toast?.error(friendlyError(e));
        return null;
      } finally {
        this.busy = false;
      }
    },
  }));
}
