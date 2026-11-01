import { describe, it, expect } from 'vitest';
import { agentMessageParts, agentMessageFiles, agentArtifactLinks, readableCommand, agentStepSegments } from '../../resources/assets/js/app/agent-message.js';

describe('agent output uses the native chat contract', () => {
    it('resolves container links only to accessible artifacts with an exact path', () => {
        const artifacts = [{ path: '/workspace/outputs/result.md', url: '/api/files/1' },
            { path: '/workspace/outputs/private.md', url: '/api/files/2', review_required: true }];
        expect(agentArtifactLinks('[Fichier](file:///workspace/outputs/result.md)', artifacts)).toBe('[Fichier](/api/files/1)');
        expect(agentArtifactLinks('[Fichier](sandbox:/workspace/outputs/result.md)', artifacts)).toBe('[Fichier](/api/files/1)');
        const hidden = '[Fichier](file:///workspace/outputs/private.md)';
        expect(agentArtifactLinks(hidden, artifacts)).toBe(hidden);
    });
    it('shows delegated work as a native tool detail, never as the main answer', () => {
        const parts = agentMessageParts([
            { id: '1', role: 'assistant', text: 'Résultat délégué', subagent_id: 'sub-1' },
            { id: '2', role: 'action', text: 'Vérification', subagent_id: 'sub-1' },
            { id: '3', role: 'assistant', text: 'Réponse principale' },
        ], '', '', [{ id: 'sub-1', name: 'Relecteur', status: 'running' }]);
        expect(parts).toHaveLength(2);
        expect(parts[0]).toMatchObject({ type: 'tool', label: 'Relecteur', detail: 'Résultat délégué\n\nVérification', result: null });
        expect(parts[1]).toMatchObject({ type: 'text', text: 'Réponse principale' });
    });

    it('preserves commentary, tools, reasoning and answer order for the shared renderer', () => {
        const parts = agentMessageParts([
            { id: '1', role: 'commentary', text: 'Je prépare le PDF.' },
            { id: '2', role: 'action', type: 'command_execution', text: 'Créer le PDF', detail: 'PDF créé', status: 'completed' },
            { id: '3', role: 'reasoning', text: 'Vérification du résultat.' },
            { id: '4', role: 'assistant', text: 'Voici **votre PDF**.' },
            { id: '5', role: 'instruction', text: 'Texte utilisateur' },
        ], 'Suite en direct');
        expect(parts.map(part => part.type)).toEqual(['text', 'tool', 'thinking', 'text', 'text']);
        expect(parts[1]).toMatchObject({ label: 'Running a command', result: 'PDF créé', detail: 'Créer le PDF\n\nPDF créé' });
        expect(parts[3].text).toBe('Voici **votre PDF**.');
        expect(parts[4].text).toBe('Suite en direct');
    });

    it('tells the work as sentences, each followed by one box of its tools, same tools folded together', () => {
        const segments = agentStepSegments([
            { id: 's1', type: 'text', text: 'Je lis le `README`.' },
            { id: 't1', type: 'tool', name: 'read' },
            { id: 's2', type: 'text', text: 'Je génère les images.' },
            { id: 't2', type: 'tool', name: 'image' },
            { id: 't3', type: 'tool', name: 'image' },
            { id: 't4', type: 'tool', name: 'command' },
        ]);
        expect(segments.map(s => s.type === 'step' ? s.text : s.rows.map(r => r.name + ':' + r.tools.length).join(',')))
            .toEqual(['Je lis le README.', 'read:1', 'Je génère les images.', 'image:2,command:1']);
    });

    it('lets the person edit texts, numbers and seconds of a request, never the model or the takes', async () => {
        const { editableFields, editsFrom } = await import('../../resources/assets/js/app/agent-operations.js');
        const fields = editableFields({ model: 'fal-ai/x', prompt: 'Un livreur', images: ['a'], params: { music_length_ms: 30000, instrumental: true, output_format: 'mp3' } });
        expect(fields.map(f => [f.id, f.type, f.value])).toEqual([['prompt', 'text', 'Un livreur'], ['params.music_length_ms', 'number', 30], ['params.instrumental', 'boolean', true]]);
        fields[1].value = '20';
        expect(editsFrom(fields)).toEqual({ prompt: 'Un livreur', params: { music_length_ms: 20000, instrumental: true } });
    });

    it('places each creation right after the step that launched it, in one chronological thread', () => {
        const segments = agentStepSegments([
            { id: 's1', type: 'text', text: 'Je génère les images.', at: 100 },
            { id: 't1', type: 'tool', name: 'image', at: 101 },
            { id: 's2', type: 'text', text: 'Je compose la musique.', at: 200 },
            { id: 't2', type: 'tool', name: 'music', at: 201 },
            { id: 'live', type: 'thinking', text: 'Je monte le film.' },
        ], [
            { id: 'm', created_at: 202, type: 'music' },
            { id: 'a', created_at: 102, type: 'image' },
            { id: 'b', created_at: 103, type: 'image' },
        ]);
        expect(segments.map(s => s.type === 'creations' ? s.items.map(c => c.id).join('+') : s.type === 'step' ? s.text : s.rows.map(r => r.name).join(',')))
            .toEqual(['Je génère les images.', 'image', 'a+b', 'Je compose la musique.', 'music', 'm', 'Je monte le film.']);
    });

    it('shows what the person added during the work at its place, but not the platform’s own messages', () => {
        const parts = agentMessageParts([
            { id: 'c1', role: 'commentary', text: 'Je lis.' },
            { id: 'i1', role: 'instruction', text: 'Ajoute les témoignages.', from_person: true },
            { id: 'i2', role: 'instruction', text: 'Résultat confirmé de la validation.', from_person: false },
        ]);
        expect(agentStepSegments(parts).map(s => [s.type, s.text])).toEqual([['step', 'Je lis.'], ['you', 'Ajoute les témoignages.']]);
    });

    it('only creates native downloadable files for accessible artifacts', () => {
        expect(agentMessageFiles([
            { id: 'a', url: '/files/a', path: '/workspace/outputs/rapport.pdf', size: 1030 },
            { id: 'b', url: '/files/b', path: 'restricted.pdf', review_required: true },
            { id: 'c', path: 'unavailable.pdf' },
        ])).toEqual([{ id: 'a', object: 'file', url: '/files/a', missionId: null, name: 'rapport.pdf', extension: 'pdf', documentId: null, canvasArtifactId: null, canvasVersion: null, libraryItemId: null, kind: null, editable: false, operations: ['download'], format: 'pdf', version: null, lineageId: null, previousArtifactId: null, size: 1030, generated: true, agent: true }]);
    });

    it('shows an image the Agent delivered as a thumbnail, and marks a video or a sound to be played', () => {
        const files = agentMessageFiles([
            { id: 'i', url: 'https://cdn/plan.png', path: 'plan-1.png', kind: 'image', size_bytes: 10 },
            { id: 'v', url: 'https://cdn/plan.mp4', path: 'plan-1.mp4', kind: 'video', size_bytes: 20 },
            { id: 'a', url: 'https://cdn/musique.mp3', path: 'musique.mp3', kind: 'audio', size_bytes: 30 },
        ]);
        expect(files.map(file => [file.object, file.extension, file.media ?? null])).toEqual([['image_file', 'png', null], ['file', 'mp4', 'video'], ['file', 'mp3', 'audio']]);
        expect(files[0].operations).toEqual(['download', 'chat_canvas', 'image_studio']);
        expect(files[1].operations).toEqual(['download', 'chat_canvas', 'video_studio']);
    });

    it('marks the Agent’s steps apart from its answer, and reads a command without its shell wrapper', () => {
        const parts = agentMessageParts([
            { id: 'c1', role: 'commentary', text: 'Je lis les notes.' },
            { id: 'a1', role: 'action', type: 'command_execution', text: '/bin/bash -c "mkdir -p /workspace/outputs && cat > a.md"', status: 'completed' },
            { id: 'f1', role: 'assistant', text: 'Voici la synthèse.' },
        ]);
        expect(parts.map(p => [p.type, !!p.step])).toEqual([['text', true], ['tool', true], ['text', false]]);
        expect(parts[1].command).toBe('mkdir -p /workspace/outputs && cat > a.md');
        expect(readableCommand('ls -la')).toBe('ls -la');
    });
});

describe('native agent tools read as one plain sentence', async () => {
    const { plainAction } = await import('../../resources/assets/js/app/agent-operations.js');
    it('names the file a command produces instead of showing the code', () => {
        const command = "pip install python-docx -q 2>/dev/null; python3 -c \"\nfrom docx import Document\ndoc = Document()\ndoc.save('/mnt/session/outputs/test.docx')\n\"";
        expect(plainAction('bash', { command })).toBe('Create the file “test.docx”');
        expect(plainAction('bash', { command: 'pip install pandas' })).toBe('Install the tools it needs');
        expect(plainAction('bash', { command: 'ls -la /workspace' })).toBe('Look through its working files');
        expect(plainAction('bash', {})).toBe('Run a step in its workspace');
        expect(plainAction('write', { file_path: '/workspace/outputs/rapport.md' })).toBe('Write the file “rapport.md”');
        expect(plainAction('web_fetch', { url: 'https://www.anthropic.com/research' })).toBe('Read the page anthropic.com');
        expect(plainAction('read', {})).toBe('Read one of its files');
        expect(plainAction('gmail_send', {})).toBeNull();
    });
    it('shows the sentence in the work timeline and keeps the command for the detail', () => {
        const [part] = agentMessageParts([{ id: '1', role: 'action', type: 'mcp_call', text: 'Claude · bash', detail: 'done', status: 'completed',
            tool: { name: 'bash', arguments: { command: "python3 -c \"doc.save('/mnt/session/outputs/test.docx')\"" } } }]);
        expect(part).toMatchObject({ label: 'Create the file “test.docx”', plain: true, output: 'done' });
        expect(part.command).toContain('test.docx');
    });
});
