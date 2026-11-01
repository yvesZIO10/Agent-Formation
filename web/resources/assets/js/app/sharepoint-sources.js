import { __ } from '../base/translate.js';
import { workspaceKnowledgePresentation, microsoftConnectionReturnNotice } from './workspace-knowledge.js';

/**
 * Why a file stays out of the answers, in the owner's words, and whether
 * retrying can change anything. Ordered: what the owner can act on first.
 */
const FILE_GROUPS = [
	{key:'retry', label:() => __('Interrupted, can be retried'), help:() => __('A service didn’t answer in time. Retry, or let the next sync pick it up.'), retry:true},
	{key:'malware', codes:['IMPORT_MALWARE_DETECTED'], label:() => __('Refused by the antivirus'), help:() => __('Check this file before using it again.')},
	{key:'checked', codes:['IMPORT_POLICY_FAILED'], label:() => __('Content check refused'), help:() => __('Antivirus or internal check: ask Avatawork administration if the file is safe.')},
	{key:'text', codes:['IMPORT_NO_EXTRACTABLE_TEXT'], label:() => __('No readable text'), help:() => __('A scan or an image: save it as a text PDF to have it read.')},
	{key:'unreadable', codes:['IMPORT_UNREADABLE'], label:() => __('Unreadable'), help:() => __('The file is damaged or protected by a password.')},
	{key:'mime', codes:['IMPORT_MIME_MISMATCH'], label:() => __('Inconsistent format'), help:() => __('Its extension doesn’t match its content.')},
	{key:'missing', codes:['GRAPH_NOT_FOUND', 'SHAREPOINT_ITEM_UNAVAILABLE', 'SHAREPOINT_SOURCE_CHANGED'], label:() => __('Moved or changed in SharePoint'), help:() => __('It will be picked up again at the next sync.')},
	{key:'size', codes:['FILE_TOO_LARGE', 'FILE_EMPTY'], label:() => __('Empty or larger than 25 MB'), help:() => __('Files above 25 MB aren’t imported.')},
	{key:'format', codes:['UNSUPPORTED_TYPE'], label:() => __('Format not read'), help:() => __('Only PDF, Word (.docx), text, Markdown, CSV, JSON and HTML files are read.')},
	{key:'other', label:() => __('Not checked'), help:() => __('This file couldn’t be examined. It will be tried again at the next sync.')},
];

function fileGroup(file) {
	if (file.retry_id) return FILE_GROUPS[0];
	return FILE_GROUPS.find(group => group.codes?.includes(file.reason)) || FILE_GROUPS.at(-1);
}

export function sharePointSources() {
	return {
		loading: true, sources: [], timer: null, delay: 5000, busyId: null, currentSource: null,
		error: '', destroyed: false, requestId: 0, controller: null,
		// The one place that says where the workspace's knowledge stands.
		knowledge: null, capability: null, files: {}, filesSource: null, retryingId: null,
		init() {
			const url = new URL(window.location.href);
			const notice = microsoftConnectionReturnNotice(url);
			if (notice) {
				window.toast?.[notice.type](notice.message);
				url.searchParams.delete('microsoft');
				url.searchParams.delete('reason');
				window.history.replaceState({}, '', url.pathname + url.search);
			}
		},
		get isOwner() {
			return String(this.$store.user?.id) === String(this.$store.workspace?.owner?.id);
		},
		get readyCount() {
			return this.sources.reduce((total, source) => total + (source.progress?.ready || 0), 0);
		},
		get reviewCount() {
			return Object.values(this.files).reduce((total, list) => total + list.length, 0);
		},
		/** Who has to act for the next step, with the owner named. */
		get whoLabel() {
			const owner = [this.$store.workspace?.owner?.first_name, this.$store.workspace?.owner?.last_name].filter(Boolean).join(' ');
			return ({
				you:__('To do by you'),
				owner:owner ? __('To do by the workspace owner (:name)').replace(':name', owner) : __('To do by the workspace owner'),
				admin:__('To do by Avatawork administration'),
			})[this.knowledge?.who] || '';
		},
		actionHref() {
			const action = this.knowledge?.action;
			if (!action) return null;
			return action.delegated
				? `/api/workspaces/${this.$store.workspace.id}/microsoft/link/start?return=${encodeURIComponent('/app/sources')}`
				: action.href;
		},
		async runAction() {
			if (!this.knowledge?.action?.activate || this.busyId) return;
			this.busyId = 'knowledge';
			try {
				await api.put(`/workspaces/${this.$store.workspace.id}/rag`, {enabled:true}, {errorHandler:false});
				this.delay = 5000;
				await this.load();
			} catch (_) { window.toast?.error(__('Knowledge can’t be turned on right now.')); }
			finally { this.busyId = null; }
		},
		async fetchCapability(workspaceId, signal) {
			try {
				const response = await fetch(`/api/workspaces/${workspaceId}/knowledge/capability`, {headers:{Accept:'application/json'}, cache:'no-store', signal});
				return response.ok ? await response.json() : null;
			} catch (_) { return null; }
		},
		async fetchFiles(workspaceId, signal) {
			const files = {};
			await Promise.all(this.sources.map(async source => {
				try {
					const response = await fetch(`/api/workspaces/${workspaceId}/sources/sharepoint/${source.id}/files`, {headers:{Accept:'application/json'}, cache:'no-store', signal});
					if (response.ok) files[source.id] = (await response.json()).files || [];
				} catch (_) { /* The list stays as it was. */ }
			}));
			return files;
		},
		fileGroups(source) {
			const groups = new Map();
			for (const file of this.files[source?.id] || []) {
				const group = fileGroup(file);
				if (!groups.has(group.key)) groups.set(group.key, {...group, files:[]});
				groups.get(group.key).files.push(file);
			}
			return FILE_GROUPS.filter(group => groups.has(group.key)).map(group => groups.get(group.key));
		},
		openFiles(source) {
			this.filesSource = source;
			window.modal.open('sharepoint-files-modal');
		},
		async retryFile(source, file) {
			if (this.retryingId) return;
			this.retryingId = file.retry_id;
			try {
				await api.post(`/workspaces/${this.$store.workspace.id}/sources/sharepoint/${source.id}/files/${file.retry_id}/retry`, {}, {errorHandler:false});
				this.files[source.id] = (this.files[source.id] || []).filter(item => item.retry_id !== file.retry_id);
				window.toast?.success(__('The file will be imported again.'));
				this.delay = 5000;
				this.schedule();
			} catch (_) { window.toast?.error(__('This file can’t be retried right now.')); }
			finally { this.retryingId = null; }
		},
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
				const [response, capability] = await Promise.all([
					fetch('/api/workspaces/' + workspaceId + '/sources/sharepoint', {headers:{Accept:'application/json'}, cache:'no-store', signal:controller.signal}),
					this.fetchCapability(workspaceId, controller.signal),
				]);
				if (this.destroyed || requestId !== this.requestId || workspaceId !== this.$store.workspace.id) return;
				this.capability = capability;
				this.knowledge = capability ? workspaceKnowledgePresentation(capability) : null;
				// Not in the plan or turned off: the block says so, nothing to retry.
				if (!response.ok && ['disabled', 'forbidden'].includes(capability?.status)) {
					this.sources = [];
					this.files = {};
					this.error = '';
					return;
				}
				if (!response.ok) throw new Error('unavailable');
				const payload = await response.json();
				if (!Array.isArray(payload.sources)) throw new Error('unavailable');
				if (this.destroyed || requestId !== this.requestId || workspaceId !== this.$store.workspace.id) return;
				this.sources = payload.sources;
				this.error = '';
				if (this.isOwner) {
					const files = await this.fetchFiles(workspaceId, controller.signal);
					if (!this.destroyed && requestId === this.requestId) this.files = files;
				}
			} catch (_) {
				if (this.destroyed || requestId !== this.requestId || workspaceId !== this.$store.workspace.id) return;
				this.sources = [];
				this.error = __('SharePoint sources can’t be checked right now. Try again in a few moments.');
			} finally {
				clearTimeout(timeout);
				if (!this.destroyed && requestId === this.requestId) {
					if (workspaceId !== this.$store.workspace.id) this.sources = [];
					this.loading = false;
					this.schedule();
				}
			}
		},
		schedule() {
			clearTimeout(this.timer);
			if (this.destroyed) return;
			if (this.error || this.knowledge?.preparing || this.sources.some(source => source.state !== 'suspended' && (source.is_syncing || source.state === 'preparing'))) {
				this.timer = setTimeout(() => this.load(), this.delay);
				this.delay = Math.min(30000, this.delay + 5000);
			}
		},
		destroy() {
			this.destroyed = true;
			++this.requestId;
			clearTimeout(this.timer);
			this.controller?.abort();
		},
		actionLink(source) {
			if (source.action === 'reconnect_microsoft') return {href:`/api/workspaces/${this.$store.workspace.id}/microsoft/link/start`, label:__('Renew my Microsoft connection')};
			if (source.action === 'contact_admin') return {href:'/app/workspace#microsoft-365', label:__('See the setup steps')};
			return null;
		},
		label(state) {
			return ({preparing:__('Preparation in progress'), available:__('Available'), action_required:__('Action required'), interrupted:__('Sync interrupted'), suspended:__('Suspended')})[state] || __('Action required');
		},
		/** One short line: how many documents are ready, or what blocks the source. */
		detail(source) {
			const progress = source.progress || {};
			const ready = progress.ready || 0;
			const readyLabel = ready === 0 ? __('No document ready yet') : (ready === 1 ? __('1 document ready') : __(':count documents ready').replace(':count', ready));
			const blocked = {
				TOKEN_ENDPOINT_UNAVAILABLE:__('Microsoft is temporarily unavailable. Sync will resume automatically'),
				TOKEN_ENDPOINT_REJECTED:__('Microsoft rejects the service credentials. Have its configuration checked'),
				KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED:__('Knowledge service being configured'),
				MICROSOFT_SERVICE_CONFIGURATION_REQUIRED:__('The Microsoft 365 setup must be completed by your administrators'),
				AUTOMATIC_PROCESSING_UNAVAILABLE:__('Automatic processing is temporarily interrupted'),
				MICROSOFT_RECONNECT_REQUIRED:__('Your Microsoft connection needs to be renewed'),
				SHAREPOINT_SOURCE_ACCESS_REQUIRED:__('Access to this source must be restored in Microsoft 365 by the owner or your administrators.'),
				NO_COMPATIBLE_DOCUMENTS:__('No compatible documents found. Check the content, formats and permissions of this SharePoint library.'),
			}[source.reason];
			if (source.state === 'suspended') return __('This source is suspended and its documents are no longer used in answers.');
			if (blocked) return ready > 0 ? `${blocked} · ${readyLabel}` : blocked;
			if (source.state === 'interrupted') return __('Sync needs to be restarted · :ready').replace(':ready', readyLabel);
			if (source.is_syncing || source.state === 'preparing') {
				const waiting = (progress.queued || 0) + (progress.processing || 0) + (progress.indexing || 0);
				return waiting > 0
					? __(':ready · :count being prepared').replace(':ready', readyLabel).replace(':count', waiting)
					: __(':ready · Sync in progress').replace(':ready', readyLabel);
			}
			return readyLabel;
		},
		async sync(source) {
			if (this.busyId) return;
			this.busyId = source.id;
			try {
				await api.post(`/workspaces/${this.$store.workspace.id}/sources/sharepoint/${source.id}/sync`, {}, {errorHandler:false});
				this.delay = 5000;
				await this.load();
			} catch (_) { window.toast?.error(__('Preparation can’t be restarted right now.')); }
			finally { this.busyId = null; }
		},
		async suspend(source) {
			if (this.busyId) return;
			this.busyId = source.id;
			try {
				await api.patch(`/workspaces/${this.$store.workspace.id}/sources/sharepoint/${source.id}`, {action:'suspend'}, {errorHandler:false});
				await this.load();
			} catch (_) { window.toast?.error(__('This source can’t be suspended right now.')); }
			finally { this.busyId = null; }
		},
		askRemove(source) {
			if (this.busyId) return;
			this.currentSource = source;
			window.modal.open('sharepoint-source-delete-modal');
		},
		async removeSource(source) {
			if (this.busyId) return;
			this.busyId = source.id;
			try {
				await api.delete(`/workspaces/${this.$store.workspace.id}/sources/sharepoint/${source.id}`, {errorHandler:false});
				this.sources = this.sources.filter(item => item.id !== source.id);
				this.schedule();
				window.modal.close();
				window.toast?.success(__('SharePoint source removed.'));
			} catch (_) { window.toast?.error(__('This source can’t be removed right now.')); }
			finally { this.busyId = null; }
		}
	};
}

export function sharePointSourcePicker() {
	return {
		open: false, loading: true, busy: false, status: 'loading',
		connection: null, sites: [], workFolders: [], driveChoices: {}, folderChoices: {}, siteUrl: '', notice: null, authorization: null, guide: false,
		scopeModes: {}, scopeChoices: {}, folderBrowsers: {}, subfolderChoices: {},
		destroyed: false, requestId: 0, controller: null,
		// One decision per screen: the site, then the documents, then the Avatawork folder.
		step: 'site', siteId: null, addingSite: false,
		async init() {
			if (new URL(window.location.href).searchParams.get('add') === 'sharepoint') await this.show();
		},
		/** Opens the SharePoint modal (V5 add-source pattern) and checks Microsoft 365. */
		async show() {
			this.open = true;
			this.step = 'site'; this.notice = null; this.authorization = null; this.guide = false;
			await this.$nextTick?.();
			window.modal?.open('sharepoint-source-modal');
			await this.load();
			if (!this.sites.some(site => site.id === this.siteId)) this.siteId = this.sites.length === 1 ? this.sites[0].id : null;
			this.addingSite = !this.sites.length;
		},
		get site() {
			return this.sites.find(site => site.id === this.siteId) || null;
		},
		/** A site's name as SharePoint shows it: the last segment of its address. */
		siteLabel(site) {
			try {
				const name = decodeURIComponent(new URL(site.web_url).pathname.split('/').filter(Boolean).at(-1) || '');
				return name || site.hostname;
			} catch (_) { return site?.hostname || ''; }
		},
		chooseSite(site) {
			this.siteId = site.id; this.addingSite = false; this.notice = null; this.authorization = null;
		},
		chooseOtherSite() {
			this.siteId = null; this.addingSite = true; this.notice = null;
			this.$nextTick?.(() => this.$refs?.siteUrl?.focus());
		},
		async openDocuments() {
			const site = this.site;
			if (!site) return;
			this.step = 'documents';
			if (!site.drive) {
				if (!(this.driveChoices[site.id] || []).length) await this.loadDrives(site);
				return;
			}
			if (!this.folderBrowsers[site.id]) await this.chooseScope(site, 'folder');
		},
		isAtLibraryRoot(site) {
			const browser = this.folderBrowsers[site?.id];
			return !!browser && !!site.drive?.root_item_id && browser.currentId === site.drive.root_item_id;
		},
		canUseHere(site) {
			const browser = this.folderBrowsers[site?.id];
			return !!browser && !browser.loading && !browser.error && (this.isAtLibraryRoot(site) || this.canSelectCurrentFolder(site));
		},
		hereLabel(site) {
			const crumb = this.folderBrowsers[site?.id]?.breadcrumbs.at(-1);
			if (!crumb || crumb.id === site.drive?.root_item_id) return __('Use the whole library');
			return __('Use “%s”', crumb.name);
		},
		/** Takes the place being browsed as the source: the library at its root, else the folder. */
		useHere() {
			const site = this.site;
			if (!this.canUseHere(site)) return;
			if (this.isAtLibraryRoot(site)) {
				this.scopeChoices[site.id] = {id:site.drive.root_item_id, name:site.drive.name, path:'/', drive_id:site.drive.id};
			} else {
				this.selectCurrentFolder(site);
			}
			if (this.selectedScope(site)) this.step = 'folder';
		},
		scopeSummary(site) {
			const scope = this.selectedScope(site);
			if (!site || !scope) return '';
			return [this.siteLabel(site), site.drive?.name, ...scope.path.split('/')].filter(Boolean).join(' › ');
		},
		back() {
			this.step = this.step === 'folder' ? 'documents' : 'site';
		},
		close() {
			this.open = false;
			window.modal?.close();
			this.controller?.abort();
			Object.values(this.folderBrowsers).forEach(browser => browser.controller?.abort());
			window.history.replaceState({}, '', '/app/sources');
		},
		destroy() {
			this.destroyed = true;
			++this.requestId;
			this.controller?.abort();
			Object.values(this.folderBrowsers).forEach(browser => browser.controller?.abort());
		},
		async load() {
			if (this.destroyed) return;
			this.controller?.abort();
			const controller = new AbortController();
			this.controller = controller;
			const requestId = ++this.requestId;
			const workspaceId = this.$store.workspace.id;
			const timeout = setTimeout(() => controller.abort(), 15000);
			this.loading = true;
			try {
				const response = await fetch('/api/workspaces/' + workspaceId + '/sources/sharepoint/options', {headers:{Accept:'application/json'}, cache:'no-store', signal:controller.signal});
				if (!response.ok) throw new Error('unavailable');
				const options = await response.json();
				if (!Array.isArray(options.sites)) throw new Error('unavailable');
				let workFolders = [];
				if (options.status === 'connected') {
					const folders = await api.get('/work-folders', {limit:100, sort:'name:asc', status:'active'}, {errorHandler:false, signal:controller.signal});
					workFolders = (folders.data.data || [])
						.map(folder => ({...folder, path:[...(folder.ancestors || []).map(ancestor => ancestor.name), folder.name].join(' / ')}))
						.sort((a, b) => a.path.localeCompare(b.path));
				}
				if (this.destroyed || requestId !== this.requestId || workspaceId !== this.$store.workspace.id) return;
				this.connection = options.connection || null;
				this.sites = options.sites;
				this.workFolders = workFolders;
				this.status = options.status || 'unavailable';
			} catch (_) {
				if (this.destroyed || requestId !== this.requestId || workspaceId !== this.$store.workspace.id) return;
				this.status = 'unavailable';
				this.connection = null;
				this.sites = [];
			} finally {
				clearTimeout(timeout);
				if (!this.destroyed && requestId === this.requestId) this.loading = false;
			}
		},
		async connectSite() {
			if (!this.connection || this.busy || !this.siteUrl) return;
			this.busy = true; this.notice = null;
			if (this.authorization && this.normalizedSiteUrl(this.authorization.url) !== this.normalizedSiteUrl(this.siteUrl)) this.authorization = null;
			let next = null;
			try {
				const normalizedInput = this.normalizedSiteUrl(this.siteUrl);
				// A site already open is simply carried on with.
				next = this.sites.find(site => this.normalizedSiteUrl(site.web_url) === normalizedInput) || null;
				if (!next) {
					const added = await api.post('/workspaces/' + this.$store.workspace.id + '/microsoft/connections/' + this.connection.id + '/sites', {site:this.siteUrl}, {errorHandler:false});
					this.authorization = null; await this.load(); window.toast?.success(__('SharePoint site added.'));
					next = this.sites.find(item => item.id === added?.data?.id) || null;
				}
				this.siteUrl = '';
			} catch (error) {
				const payload = error?.response?.data || {};
				if (payload.code === 'SHAREPOINT_SITE_AUTHORIZATION_REQUIRED') {
					// What Microsoft still has to open, and what to hand over.
					this.authorization = {
						url: this.siteUrl,
						missing: Array.isArray(payload.missing) ? payload.missing : ['delegated', 'service'],
						applications: payload.applications || {}
					};
					this.guide = false;
				} else if (payload.code === 'SHAREPOINT_SITE_NOT_FOUND' || payload.code === 'SHAREPOINT_SITE_ADDRESS_INVALID') {
					this.notice = {
						title: payload.code === 'SHAREPOINT_SITE_NOT_FOUND' ? __('No SharePoint site at this address') : __('This isn’t a SharePoint site address'),
						message: __('Open the site in your browser, copy the address of its home page, then paste it here. It looks like https://your-organization.sharepoint.com/sites/team.')
					};
				} else {
					window.toast?.error(payload.message || __('This SharePoint site can’t be added right now.'));
				}
			}
			finally { this.busy = false; }
			if (next) { this.chooseSite(next); await this.openDocuments(); }
		},
		/** The two reads Microsoft has to give, granted or still to grant. */
		get authorizationRows() {
			const missing = this.authorization?.missing || [];
			return [
				{key:'delegated', label:__('Read access to check your members’ permissions'), granted:!missing.includes('delegated')},
				{key:'service', label:__('Read access to synchronize the documents'), granted:!missing.includes('service')}
			];
		},
		get authorizationApps() {
			const apps = this.authorization?.applications || {};
			return (this.authorization?.missing || [])
				.filter(key => apps[key])
				.map(key => ({key, name:key === 'service' ? 'Avatawork SharePoint Service' : 'Avatawork SharePoint Delegated', id:apps[key]}));
		},
		async copyInstructions() {
			const site = this.authorization?.url || '';
			const lines = [
				__('Avatawork asks for read access to a SharePoint site (Sites.Selected permission).'),
				'',
				__('Site: %s', site),
				...this.authorizationApps.map(app => __('Application: %s (%s)', app.name, app.id)),
				__('Right: read'),
				'',
				__('With PnP PowerShell, for each application:'),
				...this.authorizationApps.map(app => `Grant-PnPEntraIDAppSitePermission -AppId ${app.id} -DisplayName "${app.name}" -Site ${site} -Permissions Read`)
			];
			try {
				await navigator.clipboard.writeText(lines.join('\n'));
				window.toast?.success(__('Instructions copied.'));
			} catch (_) { window.toast?.error(__('The instructions can’t be copied.')); }
		},
		async recheck() {
			if (!this.authorization) return;
			this.siteUrl = this.authorization.url;
			await this.connectSite();
		},
		normalizedSiteUrl(value) {
			try {
				const url = new URL(String(value || '').trim());
				return (url.origin + url.pathname.replace(/\/+$/, '')).toLowerCase();
			} catch (_) { return ''; }
		},
		async loadDrives(site) {
			try {
				const response = await api.get('/workspaces/' + this.$store.workspace.id + '/microsoft/sites/' + site.id + '/drives', {}, {errorHandler:false});
				this.driveChoices[site.id] = response.data.data || [];
			} catch (_) { window.toast?.error(__('Libraries aren’t available right now.')); }
		},
		async selectDrive(site, drive) {
			if (this.busy) return; this.busy = true;
			try {
				await api.put('/workspaces/' + this.$store.workspace.id + '/microsoft/sites/' + site.id + '/drive', {drive_id:drive.id}, {errorHandler:false});
				delete this.scopeChoices[site.id];
				delete this.scopeModes[site.id];
				this.folderBrowsers[site.id]?.controller?.abort();
				delete this.folderBrowsers[site.id];
				await this.load();
			}
			catch (_) { window.toast?.error(__('This library can’t be selected.')); return; }
			finally { this.busy = false; }
			if (this.step === 'documents' && this.site?.drive) await this.openDocuments();
		},
		async chooseScope(site, mode) {
			if (!site.drive || this.busy || !['library', 'folder'].includes(mode)) return;
			this.scopeModes[site.id] = mode;
			delete this.scopeChoices[site.id];
			this.folderBrowsers[site.id]?.controller?.abort();
			if (mode === 'library') {
				if (!site.drive.root_item_id) await this.browseFolder(site);
				if (!site.drive.root_item_id || this.scopeModes[site.id] !== mode) return;
				this.scopeChoices[site.id] = {id:site.drive.root_item_id, name:site.drive.name, path:'/', drive_id:site.drive.id};
			} else {
				await this.browseFolder(site);
			}
		},
		selectedScope(site) {
			const scope = this.scopeChoices[site.id];
			return scope?.id && scope.drive_id === site.drive?.id ? scope : null;
		},
		async browseFolder(site, parentId = null, continuation = null) {
			if (!site.drive || this.destroyed || !this.scopeModes[site.id]) return;
			const mode = this.scopeModes[site.id];
			const previous = this.folderBrowsers[site.id];
			previous?.controller?.abort();
			const controller = new AbortController();
			const workspaceId = this.$store.workspace.id;
			const currentId = parentId || site.drive.root_item_id || 'root';
			const browser = {
				currentId, items:continuation ? (previous?.items || []) : [],
				breadcrumbs:continuation ? (previous?.breadcrumbs || []) : [],
				continuation:null, loading:true, error:'', controller,
			};
			this.folderBrowsers[site.id] = browser;
			const isCurrent = () => !this.destroyed && workspaceId === this.$store.workspace.id
				&& this.folderBrowsers[site.id]?.controller === controller && this.scopeModes[site.id] === mode;
			const timeout = setTimeout(() => controller.abort(), 15000);
			try {
				const params = new URLSearchParams({parent_id:currentId, limit:'50'});
				if (continuation) params.set('continuation', continuation);
				const response = await fetch('/api/workspaces/' + workspaceId + '/microsoft/drives/' + site.drive.id + '/children?' + params, {
					headers:{Accept:'application/json'}, cache:'no-store', signal:controller.signal,
				});
				if (!response.ok) throw new Error('unavailable');
				const page = await response.json();
				if (!Array.isArray(page.data) || !Array.isArray(page.breadcrumbs)) throw new Error('unavailable');
				if (!isCurrent()) return;
				if (!site.drive.root_item_id && page.breadcrumbs[0]?.id) site.drive.root_item_id = page.breadcrumbs[0].id;
				const folders = page.data.filter(item => item.type === 'folder');
				const seen = new Set(browser.items.map(item => item.id));
				this.folderBrowsers[site.id] = {
					...browser,
					currentId: currentId === 'root' ? site.drive.root_item_id : currentId,
					items:[...browser.items, ...folders.filter(item => !seen.has(item.id))],
					breadcrumbs:page.breadcrumbs,
					continuation:page.continuation || null, loading:false,
				};
			} catch (_) {
				if (isCurrent()) this.folderBrowsers[site.id] = {...browser, loading:false, error:__('SharePoint folders can’t be loaded. Try again.')};
			} finally {
				clearTimeout(timeout);
			}
		},
		canSelectCurrentFolder(site) {
			const browser = this.folderBrowsers[site.id];
			return !!browser && !browser.loading && !browser.error
				&& browser.currentId !== site.drive?.root_item_id
				&& browser.breadcrumbs.at(-1)?.id === browser.currentId;
		},
		selectCurrentFolder(site) {
			if (!this.canSelectCurrentFolder(site)) return;
			const browser = this.folderBrowsers[site.id];
			const folder = browser.breadcrumbs.at(-1);
			this.scopeChoices[site.id] = {
				id:folder.id, name:folder.name, drive_id:site.drive.id,
				path:'/' + browser.breadcrumbs.filter(item => item.id !== site.drive.root_item_id).map(item => item.name).join('/'),
			};
		},
		async addSource(site) {
			const scope = this.selectedScope(site);
			if (!site.drive || !scope || !this.folderChoices[site.id] || this.busy) return;
			this.busy = true;
			try {
				const selectedFolderId = this.folderChoices[site.id];
				const existingBinding = (site.bindings || []).find(binding => binding.work_folder_id === selectedFolderId
					&& binding.drive_id === site.drive.id && binding.root_item_id === scope.id);
				const binding = existingBinding
					? {data: {id: existingBinding.id}}
					: await api.post('/workspaces/' + this.$store.workspace.id + '/microsoft/drives/' + site.drive.id + '/bindings', {
						work_folder_id:selectedFolderId, folder_item_id:scope.id, display_path:scope.path,
						include_subfolders:this.subfolderChoices[site.id] !== false,
					}, {errorHandler:false});
				if (!existingBinding) {
					site.bindings = [...(site.bindings || []), {id:binding.data.id, work_folder_id:selectedFolderId,
						drive_id:site.drive.id, root_item_id:scope.id, display_path:scope.path}];
				}
				await api.post('/workspaces/' + this.$store.workspace.id + '/sources/sharepoint', {binding_id:binding.data.id, name:scope.name}, {errorHandler:false});
				window.toast?.success(__('SharePoint source added. Preparation starts automatically.'));
				window.location.href = '/app/sources';
			} catch (error) {
				const payload = error?.response?.data || {};
				if (payload.code === 'WORK_FOLDER_ALREADY_BOUND_TO_SHAREPOINT') {
					window.toast?.error(__('This folder, or a folder above or below it, already imports these SharePoint files. Choose another folder.'));
				} else {
					window.toast?.error(payload.message || __('The SharePoint source couldn’t be added.'));
				}
			}
			finally { this.busy = false; }
		}
	};
}
