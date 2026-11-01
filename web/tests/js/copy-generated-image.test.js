import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
import { toast } from '../../resources/assets/js/base/toast';
import { copyGeneratedImage } from '../../resources/assets/js/app/copy-generated-image';
beforeEach(() => { vi.clearAllMocks(); vi.stubGlobal('ClipboardItem', class { constructor(data) { this.data = data; } }); });
afterEach(() => vi.unstubAllGlobals());
describe('copying generated images', () => {
    it('starts the clipboard write during the click and supplies a PNG', async () => {
        const png = new Blob(['png'], {type:'image/png'});
        const write = vi.fn(async items => { expect(await items[0].data['image/png']).toBe(png); });
        vi.stubGlobal('navigator', {clipboard:{write}});
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok:true,blob:async()=>png}));
        const result = copyGeneratedImage({url:'/image.png'});
        expect(write).toHaveBeenCalledOnce();
        expect(await result).toBe(true); expect(toast.success).toHaveBeenCalledOnce();
    });
    it('converts WebP to PNG and releases the decoded bitmap', async () => {
        const bitmap = {width:10,height:20,close:vi.fn()}, png = new Blob(['png'],{type:'image/png'}), drawImage=vi.fn();
        vi.stubGlobal('createImageBitmap',vi.fn().mockResolvedValue(bitmap));
        vi.stubGlobal('document',{createElement:()=>({getContext:()=>({drawImage}),toBlob:callback=>callback(png)})});
        vi.stubGlobal('fetch',vi.fn().mockResolvedValue({ok:true,blob:async()=>new Blob(['webp'],{type:'image/webp'})}));
        vi.stubGlobal('navigator',{clipboard:{write:async items=>expect(await items[0].data['image/png']).toBe(png)}});
        expect(await copyGeneratedImage({url:'/image.webp'})).toBe(true);
        expect(drawImage).toHaveBeenCalledWith(bitmap,0,0); expect(bitmap.close).toHaveBeenCalledOnce();
    });
    it('reports denied clipboard access without claiming success', async () => {
        vi.stubGlobal('fetch',vi.fn().mockResolvedValue({ok:true,blob:async()=>new Blob(['png'],{type:'image/png'})}));
        vi.stubGlobal('navigator',{clipboard:{write:vi.fn().mockRejectedValue(new Error('denied'))}});
        expect(await copyGeneratedImage({url:'/image.png'})).toBe(false);
        expect(toast.error).toHaveBeenCalledOnce(); expect(toast.success).not.toHaveBeenCalled();
    });
    it('reports a download failure and never copies an error page', async () => {
        vi.stubGlobal('fetch',vi.fn().mockResolvedValue({ok:false}));
        vi.stubGlobal('navigator',{clipboard:{write:async items=>await items[0].data['image/png']}});
        expect(await copyGeneratedImage({url:'/missing'})).toBe(false);
        expect(toast.error).toHaveBeenCalledOnce();
    });
});
