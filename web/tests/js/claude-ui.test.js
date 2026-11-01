import { describe, it, expect, vi } from 'vitest';
vi.mock('../../resources/assets/js/app/missions.js', () => ({ friendlyError: () => 'Indisponible' }));
import { claudeProfileControls } from '../../resources/assets/js/admin/claude-profile.js';
import { agentResources } from '../../resources/assets/js/app/agent-resources.js';
const profile = () => ({ ...claudeProfileControls(), profileForm: { claudeAgents: '[]' }, scheduleFingerprint: vi.fn() });
describe('Claude V5 configuration controls', () => {
 it('preserves specialist fields when editing its model', () => { const s=profile(); s.profileForm.claudeAgents=JSON.stringify([{type:'specialist',model:'old',skills:[{version:'pinned'}],instructions:'Keep'}]); s.claudeSet('claudeAgents',0,'model','new'); expect(s.claudeRows('claudeAgents')[0]).toEqual({type:'specialist',model:'new',skills:[{version:'pinned'}],instructions:'Keep'}); });
 it('removes incompatible specialist overrides for a coordinator copy', () => { const s=profile(); s.claudeAdd('claudeAgents'); s.claudeSet('claudeAgents',0,'type','self'); expect(s.claudeRows('claudeAgents')).toEqual([{type:'self'}]); });
 it('does not overwrite malformed advanced configuration', () => { const s=profile(); s.profileForm.claudeAgents='{invalid'; s.claudeAdd('claudeAgents'); expect(s.profileForm.claudeAgents).toBe('{invalid'); expect(s.claudeFormError).not.toBe(''); });
 it('keeps available models within the selected provider', () => { const s=profile(); s.profileForm.provider='anthropic_managed_agents'; s.report={model_choices:[{id:'o'},{id:'c',provider:'anthropic_managed_agents'}]}; expect(s.providerModelChoices().map(m=>m.id)).toEqual(['c']); });
});
describe('Memory navigation', () => {
 it('ignores a previous memory response after another selection', async () => { let resolve; const api={get:vi.fn().mockImplementationOnce(()=>new Promise(r=>resolve=r)).mockResolvedValue({data:{data:[{path:'/second.md'}]}})}; const s=agentResources(api); const first=s.selectMemory({id:'first'}); await s.selectMemory({id:'second'}); resolve({data:{data:[{path:'/first.md'}]}}); await first; expect(s.memoryContents).toEqual([{path:'/second.md'}]); expect(s.memory.id).toBe('second'); });
 it('clears the target spinner when returning to personal scope', async () => { let resolve; const s=agentResources({get:()=>new Promise(r=>resolve=r)}); s.memoryScope='assistant'; const request=s.loadMemoryTargets(); s.memoryScope='user'; await s.loadMemoryTargets(); expect(s.memoryTargetsLoading).toBe(false); resolve({data:{data:[{id:'stale'}]}}); await request; expect(s.memoryTargets).toEqual([]); });
 it('labels read-only content as consultation', () => { const s=agentResources({}); s.memory={can_edit:false}; s.editMemory({path:'/read.md',content:'text'}); expect(s.memoryHeading()).toBe('View text'); });
});
