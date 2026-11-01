import Alpine from 'alpinejs';
import { Modal, ModalController } from '../../resources/assets/js/base/modal.js';
import { AvatarElement } from '../../resources/assets/js/base/avatar-element.js';
import { MarkdownElement } from '../../resources/assets/js/base/markdown-element.js';
import { TimeElement } from '../../resources/assets/js/base/time-element.js';
import { agentResources } from '../../resources/assets/js/app/agent-resources.js';
import { missionAdministrationData } from '../../resources/assets/js/admin/missions.js';
import { statusLabel } from '../../resources/assets/js/app/missions.js';
for (const [name, element] of [['modal-element', Modal], ['x-avatar', AvatarElement], ['x-markdown', MarkdownElement], ['x-time', TimeElement]]) customElements.define(name, element);
window.Alpine = Alpine; window.modal = new ModalController();
Alpine.directive('tooltip', () => {});
const available = { status: 'accessible', data: [] };
const report = { stage: 'recette', missions: [], profiles: [], components: [], qualification: {}, model_choices: [{ id: 'claude-fixture', provider: 'anthropic_managed_agents', label: 'Claude · modèle de recette' }, { id: 'openai-fixture', provider: 'openai_agents', label: 'OpenAI · modèle de recette' }] };
const diagnostics = { agents: { ...available, data: [{ id: 'agent_fixture', name: 'Analyste documentaire', version: '3' }] }, models: available, skills: available, environments: available, deployments: available, memory_stores: available, dreams: { status: 'unavailable', reason: 'anthropic_http_403' }, native_scheduling: { status: 'blocked', reason: 'native_deployment_bypasses_credit_reservation' } };
const memory = { id: 'memory_fixture', name: 'Préférences de rédaction', scope: 'user', can_edit: true, status: 'active' };
const config = { id: 'config_fixture', status: 'published', payload: { title: 'Analyse et synthèse', execution_profile: { profile: { provider: 'anthropic_managed_agents', anthropic: { dreams: true } } } } };
const fakeApi = {
 async get(path) {
  if (path === '/missions/memories') return { data: { data: [memory], provider: { configured: true } } };
  if (path.includes('/contents')) return { data: { data: [{ id: 'entry_fixture', path: '/redaction.md', content: '# Rédaction\n\nUtiliser des phrases courtes et citer les sources.', content_sha256: 'fixture' }] } };
  if (path.includes('/versions')) return { data: { data: [{ id: 'v1', operation: 'create', created_at: '2026-09-18T10:00:00Z' }, { id: 'v2', operation: 'update', created_at: '2026-09-19T11:30:00Z' }] } };
  if (path === '/missions/configurations') return { data: { data: [config] } };
  if (['/assistants', '/work-folders'].includes(path)) return { data: { data: [{ id: 'scope_fixture', name: 'Communication client' }] } };
  return { data: report };
 },
 async post(path, body) {
  if (body.action === 'inspect') return { data: diagnostics };
  if (body.action === 'plugin_diagnostic') return { data: { complete: false, skills: [{ type: 'anthropic', skill_id: 'docx', version: '1' }], mcp: [], unsupported: ['hooks_requires_adaptation'] } };
  return { data: { id: 'simulation', skill_id: 'skill_fixture', version: 'version_3', type: 'custom' } };
 }
};
Alpine.data('missionAdministration', () => {
 const state = missionAdministrationData(fakeApi);
 Object.assign(state.profileForm, { provider: 'anthropic_managed_agents', title: 'Analyse et synthèse', input: '100', cached: '10', output: '500', claudeAgents: JSON.stringify([{ type: 'specialist', model: 'claude-fixture', instructions: 'Vérifier les sources et les chiffres.', tools: [], skills: [] }]), claudeSkills: JSON.stringify([{ type: 'anthropic', skill_id: 'docx', version: '20260901' }]) });
 state.model = 'claude-fixture'; state.claudeReport = diagnostics; state.section = 'claude'; state.scheduleFingerprint = () => {}; return state;
});
Alpine.data('memoryFixture', () => ({ ...agentResources(fakeApi), busy: false, notice: '', repeatable: [{ id: 'm1', provider: 'anthropic_managed_agents', status: 'succeeded', prompt: 'Synthétiser les échanges du projet Communication et préparer le compte rendu' }], selected: { id: 'm1', artifacts: [{ id: 'a1', title: 'Compte rendu du comité de pilotage et recommandations pour septembre.docx' }] }, async submit() { this.notice = 'Simulation enregistrée, sans modification distante.'; return { id: 'simulation' }; }, async open() { window.modal.close(); } }));
Alpine.data('qa', () => ({ screen: 'claude', dark: false, tabs: [{ id: 'claude', label: 'Administration Claude' }, { id: 'configuration', label: 'Capacités' }, { id: 'memories', label: 'Mémoires' }, { id: 'details', label: 'Suivi' }, { id: 'assistant', label: 'Assistant' }],
 label: statusLabel, notice: '', members: [], isEditing: false, isProcessing: false, assistant: { agent: { enabled: true, available: true, outdated: false } }, agent: { enabled: true, tools: [], authorization_mode: 'manual' }, agentCatalogue: [{ id: 'fixture' }], agentModes: [{ id: 'manual', label: 'Demander mon accord', help: 'Les actions sensibles attendent votre validation.' }, { id: 'auto', label: 'Validation automatique', help: 'Les actions sont vérifiées avant exécution.' }], agentConnections: [], agentCapability() { return { label: 'Analyse et synthèse', provider_label: 'Claude Managed Agents', environment: 'hosted', web_search: true, subagents: true, skills: 2, memory: true, outcomes: true }; }, agentTools() { return [{ id: 'write', label: 'Créer un livrable', sensitive: true }]; }, agentWritesSomething() { return false; }, agentCountLabel(n,s,p) { return n + ' ' + (n > 1 ? p : s); }, agentReasoningLabel() { return 'Approfondi'; }, agentUnavailableMessage() { return ''; }, onAgentToggle() {}, toggleAgentTool(id) { this.agent.tools = this.agent.tools.includes(id) ? [] : [id]; },
 item: { provider: 'anthropic_managed_agents', environment_type: 'anthropic_hosted', status: 'running', charged_credits: null, observed_credits: 12, attempt_number: 1, operations: [], artifacts: [{ id: 'a1' }], agent_capabilities: { skills: [{ skill_id: 'docx', version: '20260901' }] }, subagents: [{ id: 'primary', name: 'Coordinateur', status: 'running', model: 'Claude' }, { id: 'child', name: 'Vérification des sources', status: 'idle', parent_thread_id: 'primary', model: 'Claude' }], outcome_evaluations: [{ result: 'satisfied', explanation: 'Les sources sont citées et chaque recommandation est justifiée.' }], items: [{ item: { id: 'msg', subagent_id: 'child', content: [{ text: '**Sources vérifiées.** Les références concordent avec les informations du dossier.' }] } }] }
}));
Alpine.start();
