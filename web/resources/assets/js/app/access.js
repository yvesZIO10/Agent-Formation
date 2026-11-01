'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

export function accessView() {
  window.openResourceAccessPanel = (resourceType, resourceId) => {
    window.dispatchEvent(new CustomEvent('resource-access-open', {
      detail: { type: resourceType, id: resourceId },
    }));
  };

  Alpine.data('resourceAccessPanel', (resourceType, resourceId) => ({
    resourceType,
    resourceId,
    state: null,
    loading: false,
    saving: false,
    scopeModel: 'PRIVATE',
    workspaceRole: 'VIEWER',
    memberIds: [],
    memberQuery: '',
    pickerUp: false,
    memberRole: 'VIEWER',
    transferUserId: '',
    publishing: false,
    publishingCommunity: false,
    pendingScope: null,
    linkCopied: false,

    endpoint(suffix = '') {
      return `/access/${this.resourceType}/${this.resourceId}${suffix}`;
    },

    open() {
      if (!this.resourceType || !this.resourceId) return Promise.resolve();
      window.modal.open(`resource-access-${this.resourceType}-${this.resourceId}`);
      return this.load();
    },

    openFor(resourceType, resourceId) {
      const type = String(resourceType || '').trim().toLowerCase();
      const id = String(resourceId || '').trim();
      if (!type || !id) return Promise.resolve();
      this.resourceType = type;
      this.resourceId = id;
      this.state = null;

      // The modal name is bound to resourceType/resourceId in the template.
      // Wait for Alpine to apply that binding before asking the modal
      // controller to resolve and open the newly named element.
      return this.$nextTick().then(() => this.open());
    },

    load() {
      this.loading = true;
      return api.get(this.endpoint())
        .then((response) => {
          this.state = response.data;
          this.scopeModel = response.data?.access?.scope || 'PRIVATE';
          const workspaceRole = response.data?.access?.workspace_role || 'VIEWER';
          this.workspaceRole = this.roleAvailable(workspaceRole, 'workspace') ? workspaceRole : 'VIEWER';
          if (!this.roleAvailable(this.memberRole, 'member')) {
            this.memberRole = 'VIEWER';
          }
          const available = new Set(this.availableMembers().map((member) => String(member.id)));
          this.memberIds = this.memberIds.filter((id) => available.has(id));
          if (!this.transferCandidates().some((member) => member.id === this.transferUserId)) {
            this.transferUserId = '';
          }
          window.dispatchEvent(new CustomEvent('resource-access-updated', {
            detail: {
              type: this.resourceType,
              id: this.resourceId,
              state: response.data,
            },
          }));
        })
        .finally(() => {
          this.loading = false;
        });
    },

    can(capability) {
      return Boolean(this.state?.access?.capabilities?.[capability]);
    },

    roleAvailable(role, principal = 'member') {
      return (this.state?.available_roles?.[principal] || []).includes(role);
    },

    isAdminOverride() {
      return this.state?.access?.effective_role === 'ADMIN';
    },

    /**
     * The API names the roles for the thing being shared: an assistant is used
     * rather than read, a folder is contributed to rather than edited. Owner
     * and admin are not grantable, so they keep their universal names.
     */
    roleLabel(role) {
      const named = this.state?.vocabulary?.roles?.[role]?.label;
      if (named) return named;

      return {
        OWNER: __('Owner'),
        ADMIN: 'Admin',
      }[role] || role || __('No access');
    },

    roleHint(role) {
      return this.state?.vocabulary?.roles?.[role]?.hint || '';
    },

    /** The noun to use when a sentence has to name the thing being shared. */
    resourceNoun() {
      return this.state?.vocabulary?.noun || __('this item');
    },

    /**
     * The three situations someone actually wants, named as situations. The
     * abstract "internal visibility" select asked people to translate their
     * intent into a value first.
     */
    scopeChoices() {
      return [
        {
          id: 'PRIVATE',
          icon: 'lock',
          label: __('Only you'),
          hint: __('No one else has access, even in your workspace.'),
        },
        {
          id: 'RESTRICTED',
          icon: 'user-check',
          label: __('People you invite'),
          hint: __('Only the members you add below have access.'),
        },
        {
          id: 'WORKSPACE',
          icon: 'building',
          label: __('The whole workspace'),
          hint: __('Every workspace member has access, at the chosen level.'),
        },
      ];
    },

    isCurrentScope(scope) {
      return (this.state?.access?.scope || 'PRIVATE') === scope;
    },

    /** Picking a row applies it, as V5's audience modal does. */
    setScope(scope) {
      if (this.isCurrentScope(scope)) return Promise.resolve();
      this.scopeModel = scope;
      this.pendingScope = scope;
      return Promise.resolve(this.saveScope()).finally(() => { this.pendingScope = null; });
    },

    setWorkspaceRole(role) {
      if (role === this.workspaceRole) return Promise.resolve();
      this.workspaceRole = role;
      this.scopeModel = 'WORKSPACE';
      return this.saveScope();
    },

    setMemberRole(grant, role) {
      if (grant.role === role) return Promise.resolve();
      grant.role = role;
      return this.updateMember(grant);
    },

    revokeWarning() {
      const count = (this.state?.grants?.members || []).length;
      return count === 1
        ? __('1 invited person will lose access.')
        : __(':count invited people will lose access.').replace(':count', count);
    },

    transferWarning() {
      return __('The new owner will be able to do anything with :noun, including removing your access.')
        .replace(':noun', this.resourceNoun());
    },

    publicLinkHint() {
      if (!this.state?.publication?.enabled) {
        return __('Anyone with the link will be able to view :noun, without an account.')
          .replace(':noun', this.resourceNoun());
      }

      const expiry = this.state?.publication?.expires_at;
      return expiry
        ? __('Active until :date.').replace(':date', new Date(expiry * 1000).toLocaleDateString())
        : __('Active, no end date.');
    },

    publicLinkUrl() {
      const path = this.state?.publication?.path;
      return path ? new URL(path, window.location.origin).toString() : '';
    },

    async togglePublication() {
      if (this.publishing || !this.can('publish')) return;
      this.publishing = true;
      const enabled = Boolean(this.state?.publication?.enabled);
      try {
        // The expiry stays whatever the resource's own panel set: this switch
        // turns the link on and off, it does not own the deadline.
        await (enabled
          ? api.delete(this.endpoint('/publication'))
          : api.put(this.endpoint('/publication'), {}));
        await this.load();
      } finally {
        this.publishing = false;
      }
    },

    /**
     * Listing in the community feed goes through the library endpoint, which
     * checks the owner-level right, the feature switch and the item type.
     * Withdrawing puts the item back to the reach its scope says, rather than
     * leaving it PUBLIC and readable by anyone.
     */
    async toggleCommunity() {
      if (this.publishingCommunity || !this.can('trash')) return;
      this.publishingCommunity = true;
      const listed = Boolean(this.state?.community?.enabled);
      const payload = listed
        ? { community: false, visibility: this.state?.access?.scope === 'WORKSPACE' ? 1 : 0 }
        : { community: true, visibility: 2 };
      try {
        await api.post(`/library/${this.resourceId}`, payload);
        await this.load();
      } finally {
        this.publishingCommunity = false;
      }
    },

    async copyPublicLink() {
      const url = this.publicLinkUrl();
      if (!url) return;
      try {
        await navigator.clipboard.writeText(url);
      } catch {
        // Clipboard permission can be refused; selecting the field still lets
        // the reader copy it by hand.
        this.$refs.publicLink?.select();
        return;
      }
      this.linkCopied = true;
      setTimeout(() => { this.linkCopied = false; }, 2000);
    },

    /** What the reader can do here, as a sentence rather than a list of flags. */
    ownRoleSentence() {
      const role = this.state?.access?.effective_role;
      const hint = this.roleHint(role);
      const label = this.roleLabel(role);

      return hint
        ? `${__('Your access:')} ${label} — ${hint}`
        : `${__('Your access:')} ${label}`;
    },

    inheritedLabel(source) {
      const name = String(source?.name || '').trim();
      const fallback = String(source?.id || '').slice(0, 8);
      return `${__('Inherited from')} ${name || fallback} · ${this.roleLabel(source?.role)}`;
    },

    memberLabel(member) {
      const name = String(member?.name || '').trim();
      const email = String(member?.email || '').trim();
      return name && email ? `${name} — ${email}` : name || email || String(member?.id || '');
    },

    availableMembers() {
      const ownerId = String(this.state?.owner?.id || '');
      const granted = new Set((this.state?.grants?.members || []).map((grant) => String(grant.user.id)));
      return (this.state?.workspace_members || []).filter((member) => (
        String(member.id) !== ownerId && !granted.has(String(member.id))
      ));
    },

    transferCandidates() {
      const ownerId = String(this.state?.owner?.id || '');
      return (this.state?.workspace_members || []).filter((member) => String(member.id) !== ownerId);
    },

    saveScope() {
      if (!this.can('share') || this.saving) return;
      this.saving = true;
      const removeWorkspace = () => api.delete(this.endpoint('/workspace'), { errorHandler: false })
        .catch(() => null);
      let request;
      if (this.scopeModel === 'WORKSPACE') {
        request = api.put(this.endpoint('/workspace'), { role: this.workspaceRole.toLowerCase() });
      } else if (this.scopeModel === 'PRIVATE') {
        const members = this.state?.grants?.members || [];
        request = removeWorkspace().then(() => Promise.all(members.map((grant) => (
          api.delete(this.endpoint(`/members/${grant.user.id}`), { errorHandler: false }).catch(() => null)
        ))));
      } else {
        request = removeWorkspace();
      }
      return request
        .then(() => this.load())
        .then(() => toast.success(__('Access updated.')))
        .finally(() => { this.saving = false; });
    },

    /** Up when the room below the field is short and there is more above: the select's own rule (27/10). */
    opensUpward(field) {
      const box = field.getBoundingClientRect();
      const below = window.innerHeight - box.bottom;
      return below < 340 && box.top > below;
    },

    /** The members still to invite, narrowed by name or email. */
    searchedMembers() {
      const query = this.memberQuery.trim().toLocaleLowerCase();
      return this.availableMembers().filter((member) => !query
        || `${member.name || ''} ${member.email || ''}`.toLocaleLowerCase().includes(query));
    },

    toggleMember(id) {
      const key = String(id);
      this.memberIds = this.memberIds.includes(key)
        ? this.memberIds.filter((item) => item !== key)
        : [...this.memberIds, key];
    },

    /** « Florencia KY, Hussein Sow » or « 4 members selected ». */
    pickedLabel() {
      const names = this.availableMembers()
        .filter((member) => this.memberIds.includes(String(member.id)))
        .map((member) => member.name || member.email);
      return names.length > 2
        ? __(':count members selected').replace(':count', names.length)
        : names.join(', ');
    },

    /** Every ticked member, with the role chosen beside the list (27/10). */
    addMembers() {
      const ids = [...this.memberIds];
      if (!ids.length || !this.can('share') || this.saving) return;
      this.saving = true;
      const role = this.memberRole.toLowerCase();
      return Promise.allSettled(ids.map((id) => api.put(this.endpoint(`/members/${id}`), { role }, { errorHandler: false })))
        .then((results) => {
          const added = results.filter((result) => result.status === 'fulfilled').length;
          this.memberIds = ids.filter((_, index) => results[index].status !== 'fulfilled');
          this.memberQuery = '';
          return this.load().then(() => {
            if (added === 1) toast.success(__('Member added.'));
            else if (added > 1) toast.success(__(':count members added.').replace(':count', added));
            if (added < ids.length) toast.error(__('Some members could not be added. They are still ticked: try again.'));
          });
        })
        .finally(() => { this.saving = false; });
    },

    updateMember(grant) {
      if (!this.can('share') || this.saving) return;
      this.saving = true;
      return api.put(this.endpoint(`/members/${grant.user.id}`), { role: grant.role.toLowerCase() })
        .then(() => this.load())
        .then(() => toast.success(__('Access updated.')))
        .finally(() => { this.saving = false; });
    },

    /**
     * A gesture that takes an access away is confirmed by a second click (r15):
     * the first arms it for a few seconds, the button says so.
     */
    armed: null,
    arm(key) {
      if (this.armed === key) return true;
      this.armed = key;
      setTimeout(() => { if (this.armed === key) this.armed = null; }, 4000);
      return false;
    },

    removeMember(grant) {
      if (!this.can('share') || this.saving) return;
      if (!this.arm('remove:' + grant.user.id)) return;
      this.armed = null;
      this.saving = true;
      return api.delete(this.endpoint(`/members/${grant.user.id}`))
        .then(() => this.load())
        .then(() => toast.success(__('Access removed.')))
        .finally(() => { this.saving = false; });
    },

    transfer() {
      const id = String(this.transferUserId || '').trim();
      if (!id || !this.can('transfer') || this.saving) return;
      // Irreversible for whoever transfers: a second click confirms it (r15).
      if (!this.arm('transfer:' + id)) return;
      this.armed = null;
      this.saving = true;
      return api.post(this.endpoint('/transfer'), { user_id: id })
        .then(() => {
          this.transferUserId = '';
          return this.load();
        })
        .then(() => toast.success(__('Ownership transferred.')))
        .finally(() => { this.saving = false; });
    },
  }));
}
