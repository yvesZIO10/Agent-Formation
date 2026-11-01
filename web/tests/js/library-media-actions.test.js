import { beforeEach, describe, expect, it, vi } from 'vitest';
vi.mock('alpinejs', () => ({ default: {} }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../resources/assets/js/app/copy-generated-image', () => ({ copyGeneratedImage: vi.fn().mockResolvedValue(true) }));
import api from '../../resources/assets/js/app/api';
import { libraryMediaActions } from '../../resources/assets/js/app/library-media-actions';
import { copyGeneratedImage } from '../../resources/assets/js/app/copy-generated-image';

const image = () => ({ id: 'a', object: 'image', title: 'Photo', state: 3, user: { id: 'owner' }, output_file: { url: 'https://cdn.test/a.webp', extension: 'webp' } });
const list = (type = 'images') => ({ ...libraryMediaActions(`/library/${type}`), resources: [], total: 2, all: 4,
    $store: { user: { id: 'owner' }, recents: { find: vi.fn(), remove: vi.fn() } } });
beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('window', { modal: { open: vi.fn(), close: vi.fn() }, open: vi.fn(), openResourceAccessPanel: vi.fn(), dispatchEvent: vi.fn(), location: { href: 'https://app.test/app/library/images' } });
});
describe('V5 media actions in the library', () => {
    it.each([['images','imagine'],['videos','video'],['compositions','composer'],['speeches','voiceover'],['isolated-voices','voice-isolator']])('opens %s in its studio', (type, studio) => {
        const view = list(type);
        expect(view.itemUrl(image())).toBe(`app/${studio}/a`);
        view.openInNewTab(image());
        expect(window.open).toHaveBeenCalledWith(`app/${studio}/a`, '_blank', 'noopener');
    });
    it('does not change other generic lists', () => {
        expect(libraryMediaActions('/admin/images')).toEqual({});
        expect(libraryMediaActions('/library/documents')).toEqual({});
        expect(libraryMediaActions('library/images').config.api_type).toBe('images');
    });
    it('uses scoped capabilities and falls back to legacy ownership', () => {
        const view = list(), item = image();
        expect(view.mediaCan(item, 'share')).toBe(true);
        item.access = { capabilities: { read: true, download: true, edit: false, share: false, trash: false } };
        expect(view.mediaCan(item, 'download')).toBe(true);
        view.startMediaRename(item); view.shareMedia(item); view.confirmMediaRemove(item);
        expect(window.modal.open).not.toHaveBeenCalled();
        expect(window.openResourceAccessPanel).not.toHaveBeenCalled();
    });
    it('offers output actions only for successful media', () => {
        const view = list(), item = image();
        expect(view.mediaReady(item)).toBe(true);
        item.state = 4; expect(view.mediaReady(item)).toBe(false);
        item.state = 6; expect(view.mediaReady(item)).toBe(true);
        item.output_file = null; expect(view.mediaReady(item)).toBe(false);
    });
    it('retains the clicked resource for sharing and deletion after closing the menu', () => {
        const view = list(), item = image();
        view.menu = item; view.shareMedia(view.menu);
        expect(window.openResourceAccessPanel).toHaveBeenCalledWith('library_item', 'a');
        expect(view.menu).toBeNull();
        view.menu = item; view.confirmMediaRemove(view.menu);
        expect(view.currentResource).toBe(item);
        expect(window.modal.open).toHaveBeenCalledWith('delete-modal');
        expect(api.post).not.toHaveBeenCalled();
    });
    it('renames the row and its Recents copy without reloading the list', async () => {
        const view = list(), item = image(), twin = image(); view.resources = [item];
        view.$store.recents.find.mockReturnValue(twin);
        api.post.mockResolvedValue({ data: { title: 'Nouveau titre' } });
        view.startMediaRename(item); view.renameValue = ' Nouveau titre '; await view.saveMediaRename();
        expect(api.post).toHaveBeenCalledWith('/library/a', { title: 'Nouveau titre' });
        expect(item.title).toBe('Nouveau titre'); expect(twin.title).toBe('Nouveau titre');
        expect(window.modal.close).toHaveBeenCalled();
    });
    it('keeps the entered name and old title if saving fails', async () => {
        const view = list(), item = image(); api.post.mockRejectedValue(new Error('offline'));
        view.startMediaRename(item); view.renameValue = 'Retry'; await view.saveMediaRename();
        expect(item.title).toBe('Photo'); expect(view.renameValue).toBe('Retry');
        expect(view.isRenamingMedia).toBe(false); expect(window.modal.close).not.toHaveBeenCalled();
    });
    it('tracks read state in both the library and Recents', () => {
        const view = list(), item = image(), twin = image(); view.$store.recents.find.mockReturnValue(twin);
        api.post.mockResolvedValue({});
        view.markUnread(item);
        expect(item.state).toBe(6); expect(twin.state).toBe(6);
        expect(api.post).toHaveBeenCalledWith('/library/a', { read: false });
    });
    it('updates capabilities after sharing and synchronizes deletion counters', () => {
        const view = list(), item = image(); view.resources = [item];
        view.updateMediaAccess({ detail: { type: 'library_item', id: 'a', state: { access: { capabilities: { share: false } }, community: { enabled: true } } } });
        expect(view.mediaCan(item, 'share')).toBe(false); expect(item.is_community).toBe(true);
        view.afterMediaDelete(item);
        expect(view.total).toBe(1); expect(view.all).toBe(3); expect(view.$store.recents.remove).toHaveBeenCalledWith('a');
    });
    it('preserves extensions and exposes all outputs in a batch', () => {
        const view = list(), item = image();
        item.output_files = [item.output_file, { id: 'b', url: 'https://cdn.test/b.jpg' }];
        expect(view.mediaFiles(item)).toHaveLength(2);
        expect(view.mediaFilename(item, item.output_files[1], 1)).toBe('Photo-2.jpg');
        expect(view.mediaFilename(item)).toBe('Photo.webp');
    });
    it('copies the clicked image even after the popover is closed', async () => {
        const view = list(), item = image(); view.menu = item;
        await view.copyMediaImage(view.menu);
        expect(copyGeneratedImage).toHaveBeenCalledWith(item.output_file);
        expect(view.copyingMediaId).toBeNull();
    });
});
