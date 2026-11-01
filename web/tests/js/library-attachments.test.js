import { describe, it, expect, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: vi.fn(), magic: vi.fn(), store: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn() } }));

const { libraryAttachmentsMethods, libraryAttachmentsState, selectableLibraryItems } = await import('../../resources/assets/js/app/library-attachments.js');

function composer(files = 0) {
    globalThis.window = { modal: { open: vi.fn(), close: vi.fn() } };
    return { files: Array.from({ length: files }, (_, i) => ({ id: `f${i}` })), maxFiles: 10, ...libraryAttachmentsState(), ...libraryAttachmentsMethods };
}

describe('library attachments in the chat', () => {
    it('only offers finished images with a file, once each', () => {
        const data = [
            { id: 'a', state: 3, output_file: { url: 'https://cdn/a.png' } },
            { id: 'b', state: 1, output_file: { url: 'https://cdn/b.png' } },
            { id: 'c', state: 3 },
            { id: 'a', state: 3, output_file: { url: 'https://cdn/a.png' } },
        ];
        expect(selectableLibraryItems(data, []).map(item => item.id)).toEqual(['a']);
        expect(selectableLibraryItems(data, ['a'])).toEqual([]);
        // Une musique n'a pas d'état : son fichier suffit.
        expect(selectableLibraryItems([{ id: 'm', output_file: { url: 'https://cdn/m.wav' } }], []).map(item => item.id)).toEqual(['m']);
    });

    it('keeps the kind of what was chosen, so a video or a sound goes to the Agent', () => {
        const chat = composer();
        chat.libraryPicker.remaining = 3; chat.libraryPicker.multiple = true; chat.libraryPicker.kind = 'videos';
        chat.toggleReferenceLibraryItem({ id: 'v', title: 'Plan', output_file: { url: 'https://cdn/v.mp4' } });
        chat.libraryPicker.kind = 'compositions';
        chat.toggleReferenceLibraryItem({ id: 'm', title: 'Musique', output_file: { url: 'https://cdn/m.wav' } });
        chat.confirmReferenceLibrary();
        expect(chat.libraryAttachments.map(item => [item.id, item.kind])).toEqual([['v', 'video'], ['m', 'audio']]);
    });

    it('counts library images with uploads against the ten-file limit, without duplicates', () => {
        const chat = composer(8);
        chat.libraryAttachments = [{ id: 'x', url: 'u', title: '' }];
        expect(chat.remainingAttachments()).toBe(1);
        chat.libraryPicker.remaining = 3; chat.libraryPicker.multiple = true;
        ['x', 'y', 'z'].forEach(id => chat.toggleReferenceLibraryItem({ id, output_file: { url: `https://cdn/${id}.png` } }));
        chat.confirmReferenceLibrary();
        expect(chat.libraryAttachments.map(item => item.id)).toEqual(['x', 'y']);
        chat.removeLibraryAttachment('x');
        expect(chat.libraryAttachments.map(item => item.id)).toEqual(['y']);
    });
});
