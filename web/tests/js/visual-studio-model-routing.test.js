import { describe, expect, it } from 'vitest';
import { selectCompatibleVideoAdapter } from '../../resources/assets/js/app/visual-studio-model-routing.js';

const adapter = (key, granted = true) => ({
    model: { key, granted },
});

describe('Visual Studio video model routing', () => {
    const kling = adapter('fal-ai/kling-video/v3/standard');
    const seedance = adapter('bytedance/seedance-2.0/fast/text-to-video');
    const unavailable = adapter('example/unavailable', false);

    it('keeps an explicitly selected compatible node model', () => {
        expect(selectCompatibleVideoAdapter([kling, seedance], {
            requestedKey: seedance.model.key,
            globalKey: kling.model.key,
        })).toBe(seedance);
    });

    it('does not silently replace an explicitly selected incompatible model', () => {
        expect(selectCompatibleVideoAdapter([kling], {
            requestedKey: 'fal-ai/kling-video/lipsync/audio-to-video',
            globalKey: kling.model.key,
        })).toBeNull();
    });

    it('uses the configured default when the saved global model is incompatible', () => {
        expect(selectCompatibleVideoAdapter([seedance, kling], {
            globalKey: 'fal-ai/kling-video/lipsync/audio-to-video',
            preferredKey: kling.model.key,
        })).toBe(kling);
    });

    it('keeps a compatible global model ahead of the configured default', () => {
        expect(selectCompatibleVideoAdapter([seedance, kling], {
            globalKey: seedance.model.key,
            preferredKey: kling.model.key,
        })).toBe(seedance);
    });

    it('falls back only within compatible granted models', () => {
        expect(selectCompatibleVideoAdapter([unavailable, kling], {
            globalKey: 'fal-ai/kling-video/lipsync/audio-to-video',
        })).toBe(kling);
        expect(selectCompatibleVideoAdapter([], {
            globalKey: 'fal-ai/kling-video/lipsync/audio-to-video',
        })).toBeNull();
    });
});

it('la création vidéo ne réclame pas les médias réservés à l’édition', async () => {
    const {activeModelConfig}=await import('../../resources/assets/js/app/model-workflows.js');
    const {canvasFunction}=await import('./helpers/canva-callback.js');
    const adapter={model:{key:'kling',config:{product:{required_inputs:['image']},frames:{required:true,workflows:['video.create']},params:[{key:'duration'},{key:'keep_audio',workflows:['video.edit']}],media_inputs:[{key:'video',field:'video_url',required:true,workflows:['video.edit']}]}}};
    const pick=canvasFunction('pickVideoAdapterForNode',{
        videoWorkflowsForNode:()=>['video.motion','video.create'],adapterSupportsAnyWorkflow:(_adapter,workflows)=>workflows.includes('video.create'),filterVideoAdaptersForWorkflows:()=>[adapter],resolveAdapterAlias:()=>adapter,
        selectCompatibleVideoAdapter:()=>adapter,workflowActiveModelConfig:activeModelConfig,visualWorkflowForNode:()=> 'video.create',
    });
    const result=pick([adapter],adapter,{id:'video'},[],[],'kling');
    expect(result.model.config.media_inputs).toEqual([]);expect(result.model.config.frames.required).toBe(true);
    expect(result.model.config.params.map(p=>p.key)).toEqual(['duration']);expect(adapter.model.config.media_inputs).toHaveLength(1);
});


it('Kling O1 Standard ne propose que 5 et 10 s en création, sans réduire le parcours référence', async () => {
    const { activeModelConfig } = await import('../../resources/assets/js/app/model-workflows.js');
    const original = { model: { config: {
        endpoint: '/fal-ai/kling-video/o1/standard/image-to-video',
        params: [{ key: 'duration', options: [3,4,5,6,7,8,9,10].map(value=>({value:String(value)})) }],
    } } };
    const values = config => config.params[0].options.map(option=>option.value);
    expect(values(activeModelConfig(original,'video.create','video'))).toEqual(['5','10']);
    expect(values(activeModelConfig(original,'video.reference','video'))).toHaveLength(8);
    expect(values(original.model.config)).toHaveLength(8);
});

it('une ancienne durée vidéo invalide demande un choix explicite au lieu de changer le coût silencieusement', async () => {
    const { canvasFunction } = await import('./helpers/canva-callback.js');
    const validate = canvasFunction('videoDurationValidationMessage', { VS_LOCALE: 'fr' });
    const adapter = { model: { config: { params: [{key:'duration', options:[{value:'5'},{value:'10'}]}] } } };
    expect(validate({data:{params:{duration:'3'}}},adapter)).toContain('5, 10 secondes');
    expect(validate({data:{params:{duration:'5'}}},adapter)).toBe('');
    expect(validate({data:{params:{}}},adapter)).toBe('');
});
