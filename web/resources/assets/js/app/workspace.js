'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';

import { __ } from '../base/translate';

export function workspace() {
    Alpine.data('workspace', (workspace = null, user = null) => ({
        workspace: workspace,
        user: user,
        isSwithcing: null,
        isProcessing: false,
        currentResource: null,
        openaiApiKey: '',
        anthropicApiKey: '',
        pendingKeyProvider: null,

        voices: [],
        voiceCount: 0,

        assistants: [],
        assistantCount: 0,

        init() {
        },

        switchWorkspace(id) {
            if (this.isSwithcing) {
                return;
            }

            this.isSwithcing = id;

            api.post('/account/workspace', { id: id }).then(() => {
                toast.defer(__('Workspace switched!'));
                window.location.reload();
            });
        },

        /** What this workspace calls its teams, e.g. « BU » (trou n°7); blank goes back to « Team ». */
        saveTeamLabels(id, singular, plural) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;
            api.patch(`/workspaces/${id}`, { team_label_singular: singular || null, team_label_plural: plural || null })
                .then(response => response.json())
                .then(ws => {
                    this.$store.workspace = ws;
                    this.isProcessing = false;
                    toast.success(__('Changes saved.'));
                }).catch(() => this.isProcessing = false);
        },

        rename(id, name) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.patch(`/workspaces/${id}`, { name: name })
                .then(response => response.json())
                .then(ws => {
                    this.$store.workspace = ws;
                    this.isProcessing = false;

                    toast.success(__('Workspace name updated!'));

                    window.modal.close();
                }).catch(error => this.isProcessing = false);
        },

        saveKeys(id) {
            if (this.isProcessing) {
                return;
            }

            const payload = {};
            const openai = this.openaiApiKey.trim();
            const anthropic = this.anthropicApiKey.trim();

            if (openai) {
                payload.openai_api_key_action = 'replace';
                payload.openai_api_key = openai;
            }
            if (anthropic) {
                payload.anthropic_api_key_action = 'replace';
                payload.anthropic_api_key = anthropic;
            }

            if (!Object.keys(payload).length) {
                toast.show(__('Enter a replacement key or use Delete.'));
                return;
            }

            this.isProcessing = true;

            api.patch(`/workspaces/${id}`, payload)
                .then(response => {
                    this.$store.workspace = response.data;
                    this.openaiApiKey = '';
                    this.anthropicApiKey = '';
                    this.isProcessing = false;

                    toast.success(__('Changes saved successfully!'));
                }).catch(() => this.isProcessing = false);
        },

        deleteKey(id, provider) {
            if (this.isProcessing || !['openai', 'anthropic'].includes(provider)) {
                return;
            }
            this.isProcessing = true;
            api.patch(`/workspaces/${id}`, {
                [`${provider}_api_key_action`]: 'delete',
            }).then(response => {
                this.$store.workspace = response.data;
                this.isProcessing = false;
                this.pendingKeyProvider = null;
                window.modal.close();
                toast.success(__('Workspace key deleted.'));
            }).catch(() => this.isProcessing = false);
        },

        create(name) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.post(`/workspaces`, { name: name })
                .then(() => {
                    toast.defer(__('Workspace created!'));
                    window.location = '/app/workspace'
                }).catch(error => this.isProcessing = false);
        },

        removeMember(wsid, uid) {
            this.isProcessing = true;

            api.delete(`/workspaces/${wsid}/users/${uid}`)
                .then(response => {
                    this.isProcessing = false;

                    response.json()
                        .then(ws => {
                            this.$store.workspace = ws;
                            toast.success(__('Member removed!'));
                        })
                        .catch(error => {
                            toast.show(
                                __('Leaving workspace...'),
                                'ti ti-progress'
                            );

                            setTimeout(() => window.location.reload(), 2000);
                        });
                }).catch(error => this.isProcessing = false);
        },

        inviteMember(wsid, email) {
            this.isProcessing = true;

            api.post(`/workspaces/${wsid}/invitations`, { email: email })
                .then(response => response.json())
                .then(ws => {
                    this.isProcessing = false;
                    this.$store.workspace = ws;

                    toast.success(__('Invitation sent!'));

                    window.modal.close();
                }).catch(error => this.isProcessing = false);
        },

        acceptInvitation(token) {
            this.isProcessing = true;

            api.post('/workspaces/invitations/accept', { token: token })
                .then(() => {
                    toast.defer(__('Invitation accepted!'), 'ti ti-square-rounded-check-filled');
                    window.location.href = '/app/workspace';
                }).catch(error => this.isProcessing = false);
        },

        deleteInvitation(wsid, uid) {
            this.isProcessing = true;

            api.delete(`/workspaces/${wsid}/invitations/${uid}`)
                .then(response => response.json())
                .then(ws => {
                    this.isProcessing = false;
                    this.$store.workspace = ws;

                    toast.success(__('Invitation removed!'));
                }).catch(error => this.isProcessing = false);
        },

        deleteWorkspace(wsid) {
            this.isProcessing = true;

            api.delete(`/workspaces/${wsid}`)
                .then(() => {
                    toast.defer(__('Workspace deleted!'), 'ti ti-trash');
                    window.location.reload();
                }).catch(error => this.isProcessing = false);
        },

        transferOwnership(wsid, uid) {
            this.isProcessing = true;

            api.patch(`/workspaces/${wsid}`, { owner_id: uid })
                .then(response => response.json())
                .then(ws => {
                    this.isProcessing = false;
                    this.$store.workspace = ws;

                    toast.success(__('Workspace ownership transferred!'));
                    window.modal.close();
                }).catch(error => this.isProcessing = false);
        },

        fetchClonedVoices() {
            api.get(`/voices/count?owner=workspace`)
                .then(response => this.voiceCount = response.data.count);

            api.get(`/voices?owner=workspace&limit=3`)
                .then(response => this.voices = response.data.data);
        },

        fetchAssistants() {
            api.get(`/assistants/count?owner=workspace`)
                .then(response => this.assistantCount = response.data.count);

            api.get(`/assistants?owner=workspace&limit=3`)
                .then(response => this.assistants = response.data.data);
        }
    }));
}
