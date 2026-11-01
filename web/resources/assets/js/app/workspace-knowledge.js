import { __ } from '../base/translate.js';

function defaultTranslate(value) {
    // `window.__` never existed: the card only read French because its keys were French.
    return __(value);
}

function documentCountLabel(count, translate) {
    if (count === 0) {
        return translate('0 documents available');
    }
    if (count === 1) {
        return translate('1 document available');
    }
    return translate(':count documents available').replace(':count', String(count));
}

export function workspaceKnowledgePresentation(capability = {}, translator = defaultTranslate) {
    const translate = translator || defaultTranslate;
    const workspaceName = capability.workspace_name || translate('this workspace');
    const count = Number(capability.ready_document_count || 0);
    const readyDocuments = Number.isFinite(count) ? Math.max(0, Math.floor(count)) : 0;
    const stages = capability.stages || {};
    const configurationReasons = [
        'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED',
        'SHAREPOINT_EFFECTIVE_ACCESS_APPROVAL_REQUIRED',
    ];
    let statusLabel = translate('Action required');
    let message = translate('Action is needed to prepare this workspace’s knowledge.');
    let chatLabel = message;

    if (capability.status === 'ready') {
        statusLabel = translate('Available');
        message = translate('Authorized documents are ready to use in Chat.');
        chatLabel = translate('Knowledge for “:workspace” available').replace(':workspace', workspaceName);
    } else if (capability.reason === 'KNOWLEDGE_MODEL_NOT_APPROVED') {
        statusLabel = translate('Model not allowed');
        message = translate('The selected model can’t read internal documents. Choose a model your administration allows to read them.');
        chatLabel = message;
    } else if (capability.reason === 'KNOWLEDGE_CORPUS_LIMIT_EXCEEDED') {
        statusLabel = translate('Document limit reached');
        message = translate('The number of documents exceeds this workspace’s approved capacity. Administration must adjust the scope or capacity before searches can resume.');
        chatLabel = message;
    } else if (configurationReasons.includes(capability.reason)) {
        statusLabel = translate('Avatawork setup in progress');
        message = stages.microsoft === 'ready'
            ? translate('Microsoft 365 is ready. Avatawork administration must finish setting up the knowledge service.')
            : translate('The knowledge service must be set up by Avatawork administration.');
        chatLabel = translate('Knowledge for “:workspace” being set up').replace(':workspace', workspaceName);
    } else if (capability.reason === 'WORKSPACE_KNOWLEDGE_DISABLED') {
        statusLabel = translate('To enable');
        message = translate('Knowledge isn’t turned on for this workspace yet.');
        chatLabel = translate('Knowledge for “:workspace” to turn on').replace(':workspace', workspaceName);
    } else if (capability.reason === 'MICROSOFT_WORKSPACE_CONNECTION_REQUIRED') {
        statusLabel = translate('Microsoft 365 to set up');
        message = translate('Link this workspace’s Microsoft organization before choosing documents.');
        chatLabel = translate('Microsoft 365 must be set up for “:workspace”').replace(':workspace', workspaceName);
    } else if (capability.reason === 'MICROSOFT_LINK_REQUIRED') {
        statusLabel = translate('Personal check required');
        message = translate('Link your work Microsoft account to check your own SharePoint access.');
        chatLabel = message;
    } else if (capability.reason === 'MICROSOFT_RECONNECT_REQUIRED') {
        statusLabel = translate('Reconnection required');
        message = translate('Your Microsoft connection must be renewed to check your access.');
        chatLabel = message;
    } else if (capability.reason === 'KNOWLEDGE_SOURCE_ACCESS_REQUIRED') {
        statusLabel = translate('No authorized documents');
        message = translate('Your Microsoft account can’t access any ready document in the selected sources. Ask the owner to check the sources and your SharePoint permissions.');
        chatLabel = message;
    } else if (capability.reason === 'KNOWLEDGE_SOURCE_REQUIRED') {
        statusLabel = stages.documents === 'interrupted' ? translate('Preparation interrupted') : translate('Documents to choose');
        message = stages.documents === 'interrupted'
            ? translate('Document preparation was interrupted. Check the sources to see why and restart the sync.')
            : translate('Choose at least one SharePoint source to use.');
        chatLabel = translate('No documents are ready yet for “:workspace”').replace(':workspace', workspaceName);
    } else if (capability.status === 'preparing') {
        statusLabel = translate('Preparing now');
        message = translate('The selected documents are being prepared.');
        chatLabel = capability.reason === 'SHAREPOINT_ACCESS_CHECK_IN_PROGRESS'
            ? translate('Checking your SharePoint access')
            : translate('Preparing documents for “:workspace”…').replace(':workspace', workspaceName);
    } else if (capability.reason === 'AUTOMATIC_PROCESSING_UNAVAILABLE') {
        statusLabel = translate('Automatic processing interrupted');
        message = translate('Avatawork can’t refresh the knowledge right now. Avatawork administration must restore automatic processing. Reconnecting Microsoft won’t fix this.');
        chatLabel = translate('Knowledge for “:workspace” temporarily unavailable').replace(':workspace', workspaceName);
    } else if (capability.status === 'unavailable') {
        statusLabel = translate('Temporarily unavailable');
        message = translate('The knowledge service is temporarily unavailable. General Chat is still available.');
        chatLabel = translate('Knowledge for “:workspace” temporarily unavailable').replace(':workspace', workspaceName);
    } else if (capability.reason === 'WORKSPACE_KNOWLEDGE_NOT_INCLUDED') {
        statusLabel = translate('Not included');
        message = translate('SharePoint knowledge isn’t included in this workspace’s plan.');
        chatLabel = message;
    } else if (capability.status === 'disabled') {
        statusLabel = translate('Disabled');
        message = translate('SharePoint knowledge is turned off by Avatawork administration.');
        chatLabel = message;
    } else if (capability.status === 'forbidden') {
        statusLabel = translate('Access not allowed');
        message = translate('You don’t have access to this workspace’s knowledge.');
        chatLabel = message;
    }

    // One label per action, everywhere: the chat, the workspace and Sources.
    const actions = {
        configure_microsoft: { label: translate('Set up Microsoft 365'), href: '/app/workspace/microsoft' },
        review_sources: { label: translate('Choose the documents'), href: '/app/sources?add=sharepoint' },
        link_microsoft: { label: translate('Link my Microsoft account'), href: null, delegated: true },
        reconnect_microsoft: { label: translate('Renew my Microsoft connection'), href: null, delegated: true },
        activate_knowledge: { label: translate('Turn on knowledge'), href: null, activate: true },
    };
    const primaryAction = actions[capability.action] || null;
    // Use an explicitly authorized server action; a stage alone never enables consent.
    const personalActionKey = [capability.personal_action, capability.action]
        .find(key => ['link_microsoft', 'reconnect_microsoft'].includes(key));
    const personalAction = personalActionKey && !['disabled', 'forbidden', 'ready'].includes(capability.status)
        ? { ...actions[personalActionKey], key: personalActionKey }
        : null;
    const action = primaryAction || personalAction;
    const personalActionHint = personalAction && !primaryAction?.delegated
        ? personalAction.key === 'reconnect_microsoft'
            ? translate('Your Microsoft connection must be renewed to check your access.')
            : translate('Link your work Microsoft account to check your own SharePoint access.')
        : '';

    const documentLabel = documentCountLabel(readyDocuments, translate);
    const actionHint = {
        contact_owner: translate('The owner of this workspace must complete this step.'),
        contact_platform_admin: translate('Avatawork administration must finish setting up the knowledge service.'),
    }[capability.action] || '';
    // Who has to act for the next step: the reader, the owner or Avatawork.
    const who = action
        ? 'you'
        : ({ contact_owner: 'owner', contact_platform_admin: 'admin' })[capability.action] || '';
    return {
        status: capability.status || 'unavailable',
        reason: capability.reason || '',
        statusLabel,
        message,
        chatLabel,
        action,
        actionHint,
        who,
        personalAction,
        personalActionHint,
        ready: capability.status === 'ready',
        preparing: capability.status === 'preparing',
        steps: [
            {
                key: 'microsoft',
                title: translate('Microsoft 365'),
                label: stages.microsoft === 'ready' ? translate('Ready') : translate('To set up'),
                complete: stages.microsoft === 'ready',
            },
            {
                key: 'service',
                title: translate('Knowledge service'),
                label: {
                    ready: translate('Ready'),
                    preparing: translate('Preparing now'),
                    unavailable: translate('Temporarily unavailable'),
                    activation_required: translate('To enable'),
                    security_review: translate('Avatawork setup in progress'),
                    configuration_required: translate('Avatawork setup in progress'),
                    capacity_required: translate('Document limit reached'),
                    disabled: translate('Disabled'),
                    not_included: translate('Not included'),
                }[stages.service] || translate('To set up'),
                complete: stages.service === 'ready',
            },
            {
                key: 'documents',
                title: translate('Documents'),
                label: stages.documents === 'ready'
                    ? documentLabel
                    : stages.documents === 'preparing'
                        ? `${translate('Selected · preparing')} · ${documentLabel}`
                        : stages.documents === 'interrupted'
                            ? `${translate('Selected · preparation interrupted')} · ${documentLabel}`
                            : stages.documents === 'selected'
                                ? `${translate('Selected documents')} · ${documentLabel}`
                                : translate('No documents selected'),
                complete: stages.documents === 'ready' && readyDocuments > 0,
            },
            {
                key: 'user_access',
                title: translate('Your SharePoint access'),
                label: {
                    ready: translate('Verified documents'),
                    link_required: translate('Microsoft account to link'),
                    reconnect_required: translate('Connection to renew'),
                    checking: translate('Verifying'),
                    denied: translate('No authorized documents'),
                }[stages.user_access] || translate('Needs review'),
                complete: stages.user_access === 'ready',
            },
        ],
    };
}

export function workspaceKnowledgeCard() {
    return {
        loading: true,
        view: null,
        timer: null,
        delay: 5000,
        requestId: 0,
        controller: null,
        destroyed: false,
        async load() {
            if (this.destroyed) return;
            clearTimeout(this.timer);
            this.controller?.abort();
            const controller = new AbortController();
            this.controller = controller;
            const requestId = ++this.requestId;
            const workspaceId = this.$store.workspace.id;
            const timeout = setTimeout(() => controller.abort(), 15000);
            this.loading = true;
            try {
                const response = await fetch(`/api/workspaces/${workspaceId}/knowledge/capability`, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    signal: controller.signal,
                });
                if (!response.ok) {
                    throw new Error('unavailable');
                }
                const capability = await response.json();
                if (this.destroyed || requestId !== this.requestId || workspaceId !== this.$store.workspace.id) return;
                this.view = workspaceKnowledgePresentation(capability);
            } catch (_) {
                if (this.destroyed || requestId !== this.requestId || workspaceId !== this.$store.workspace.id) return;
                this.view = workspaceKnowledgePresentation({ status: 'unavailable' });
            } finally {
                clearTimeout(timeout);
                if (!this.destroyed && requestId === this.requestId) {
                    if (workspaceId !== this.$store.workspace.id) this.view = null;
                    this.loading = false;
                    this.schedule();
                }
            }
        },
        schedule() {
            clearTimeout(this.timer);
            if (this.destroyed || (this.view && !this.view.preparing && this.view.status !== 'unavailable')) {
                this.delay = 5000;
                return;
            }
            this.timer = setTimeout(() => this.load(), this.delay);
            this.delay = Math.min(30000, this.delay + 5000);
        },
        destroy() {
            this.destroyed = true;
            ++this.requestId;
            clearTimeout(this.timer);
            this.controller?.abort();
        },
        async activate() {
            if (this.loading) {
                return;
            }
            this.loading = true;
            try {
                await window.api.put(`/workspaces/${this.$store.workspace.id}/rag`, { enabled: true }, { errorHandler: false });
                this.delay = 5000;
                await this.load();
            } catch (_) {
                window.toast?.error(defaultTranslate('Knowledge can’t be turned on right now.'));
                this.loading = false;
            }
        },
        delegatedHref() {
            return `/api/workspaces/${this.$store.workspace.id}/microsoft/link/start`;
        },
    };
}

export function microsoftConnectionReturnNotice(url) {
    const state = url.searchParams.get('microsoft');
    if (!['connected', 'error'].includes(state)) return null;
    if (state === 'connected') return {type:'success', message:__('Your Microsoft connection has been verified. Knowledge is available according to your SharePoint permissions and document preparation.')};
    const messages = {
        consent_cancelled:__('You canceled the Microsoft authorization. You can restart it from this screen.'),
        connection_expired:__('The sign-in attempt expired. Start checking your SharePoint access again.'),
        account_mismatch:__('Choose the Microsoft account already linked to your Avatawork account.'),
        wrong_organization:__('Choose a Microsoft account from the organization linked to this workspace.'),
        account_already_linked:__('This Microsoft account is already linked to another Avatawork account. Use your own account or contact the owner.'),
        permissions_invalid:__('The required SharePoint permissions weren’t granted. Sign in again.'),
        consent_required:__('Microsoft is asking for a new authorization to check your SharePoint access.'),
        connection_unavailable:__('The Microsoft connection must be checked by this workspace’s owner.'),
        temporarily_unavailable:__('Microsoft is temporarily unavailable. Try again in a few moments.'),
        identity_verification_failed:__('Microsoft didn’t confirm your identity. Check the chosen account and try again.'),
    };
    return {type:'error', message:messages[url.searchParams.get('reason')] || __('The Microsoft sign-in didn’t go through. Try again with your work account.')};
}
