import {describe,it,expect,vi,beforeEach} from 'vitest';
vi.mock('alpinejs',()=>({default:{data:vi.fn()}}));
vi.mock('../../resources/assets/js/admin/api.js',()=>({default:{}}));
vi.mock('../../resources/assets/js/app/api.js',()=>({default:{}}));
vi.mock('../../resources/assets/js/base/translate.js',()=>({__:s=>s}));
import {agentAdministrationData} from '../../resources/assets/js/admin/agent-administration.js';
beforeEach(()=>vi.stubGlobal('window',{modal:{open:vi.fn()}}));
const profile=()=>({provider:'openai_agents',label:'Agent',instructions:'Original',qualified:true,
 environment:{type:'openai_hosted',network:{access:'disabled'}},tools:{custom:{label:'Existing custom action',credits:3}},
 native_tools:[{type:'web_search',allowed_domains:['example.test']}],text:{verbosity:'high'},reasoning:{effort:'medium',summary:'detailed'},
 credits:{input:0.001,cached_input:0.002,output:0.003,sandbox:1,web_search:2},extra_setting:{keep:true}});
describe('Unified administration',()=>{
 it('loads existing rates and resources into the guided editor without dropping unknown fields',async()=>{
  const p=profile(); const state=agentAdministrationData({get:vi.fn().mockResolvedValue({data:{profile:p}})});
  state.report={model_choices:[{id:'model',provider:'openai_agents'}],components:[]};state.scheduleFingerprint=vi.fn();
  await state.editProfile({id:'version',payload:{model:'model'}});
  expect(state.profileAdvanced).toBe(false);expect(state.profileForm.input).toBe(1000);expect(state.profileForm.webSearchDomains).toBe('example.test');
  const next=state.rawProfile();expect(next.tools.custom).toEqual(p.tools.custom);expect(next.environment).toEqual(p.environment);expect(next.extra_setting).toEqual({keep:true});expect(next.native_tools[0].allowed_domains).toEqual(['example.test']);expect(next.reasoning.summary).toBe('detailed');
 });
 it('applies an explicit removal of optional model controls',async()=>{
  const p={...profile(),multi_agent:{enabled:true,max_concurrent_subagents:6},context_window:2000};
  const state=agentAdministrationData({get:vi.fn().mockResolvedValue({data:{profile:p}})});
  state.report={model_choices:[{id:'model',provider:'openai_agents'}],components:[]};state.scheduleFingerprint=vi.fn();
  await state.editProfile({id:'version',payload:{model:'model'}});
  Object.assign(state.profileForm,{reasoningEffort:'',verbosity:'',contextWindow:'',subagents:false});
  const next=state.rawProfile();expect(next.reasoning).toEqual({summary:'detailed'});expect(next.text).toBeUndefined();expect(next.multi_agent).toBeUndefined();expect(next.context_window).toBeUndefined();
 });
 it('does not retain another provider draft when preparing a new engine',()=>{const state=agentAdministrationData({});state.profileForm.title='Old';state.editingBaseProfile=profile();state.newEngine('anthropic_managed_agents');expect(state.profileForm.title).toBe('');expect(state.editingBaseProfile).toBeNull();expect(state.profileForm.provider).toBe('anthropic_managed_agents');});
 it('round trips guided and technical edits without losing unknown fields',()=>{
  const state=agentAdministrationData({});state.report={components:[]};state.scheduleFingerprint=vi.fn();
  state.hydrateProfile(profile());state.profileForm.instructions='Guided edit';
  state.toggleProfileTechnical(true);expect(JSON.parse(state.profileJson).instructions).toBe('Guided edit');
  const raw=JSON.parse(state.profileJson);raw.instructions='Technical edit';raw.extra_setting.keep='updated';state.profileJson=JSON.stringify(raw);
  state.toggleProfileTechnical(false);expect(state.profileForm.instructions).toBe('Technical edit');expect(state.rawProfile().extra_setting.keep).toBe('updated');
 });
 it('hydrates resources extracted from legacy profiles, including their provider',async()=>{
  const get=vi.fn().mockResolvedValue({data:{payload:{name:'Hosted',kind:'environment',provider:'openai_agents',workspace_ids:[],definition:{type:'openai_hosted',network:{access:'disabled'}}}}});
  const state=agentAdministrationData({get});await state.editResource({id:'environment:legacy',kind:'environment'});
  expect(get).toHaveBeenCalledWith('/agents/resource-definition',{reference:'environment:legacy'});expect(state.resourceForm.provider).toBe('openai_agents');expect(state.resourceTechnical).toBe(false);expect(state.resourceDefinition().network).toEqual({access:'disabled'});
 });
 it('includes configuration-file profiles without duplicating database publications',()=>{
  const state=agentAdministrationData({});state.report={profiles:[{id:'new',payload:{model:'same'}}]};state.runtimeModels=[{id:'same',payload:{model:'same'}},{id:'legacy',payload:{model:'legacy'}}];
  expect(state.availableProfiles().map(p=>p.id)).toEqual(['new','legacy']);
 });
});
