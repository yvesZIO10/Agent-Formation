/** A project of one page that uses the editor: no account, no server, no AI. The texts stay in this browser. */
import './locale.js';
import './style.css';
import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';
import { DocumentEditor, SlidesEditor, downloadDocx, downloadPptx } from '../resources/assets/js/editor/index.js';

const START = {
    document: '# Accueil d’un client\n\nÉcrivez ici, ou tapez / pour ajouter un bloc.\n',
    slides: '# Accueil d’un client\n\nEn trois étapes\n\n---\n\n# Les étapes\n\n- Saluer\n- Écouter\n- Proposer\n',
};
const read = (kind) => localStorage.getItem(`exemple:${kind}`) ?? START[kind];

/** Here a picture is kept inside the text. A real project sends it to its server and gives back its address. */
const onUploadImage = (file) => new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(file);
});

function App() {
    const [kind, setKind] = useState('document');
    const [text, setText] = useState(() => read('document'));
    const open = (next) => { setText(read(next)); setKind(next); };
    const onChange = (next) => { setText(next); localStorage.setItem(`exemple:${kind}`, next); };
    const Editor = kind === 'document' ? DocumentEditor : SlidesEditor;
    const button = 'rounded-md border border-[var(--ds-border)] px-3 py-1.5 text-sm aria-pressed:border-[var(--ds-brand)] aria-pressed:text-[var(--ds-brand)]';
    return (
        <div className="flex h-dvh flex-col">
            <header className="flex gap-2 border-b border-[var(--ds-border)] p-2">
                <button type="button" className={button} aria-pressed={kind === 'document'} onClick={() => open('document')}>Document</button>
                <button type="button" className={button} aria-pressed={kind === 'slides'} onClick={() => open('slides')}>Présentation</button>
                {kind === 'document'
                    ? <button type="button" className={button} onClick={() => downloadDocx({ title: 'Exemple', read: async () => ({ content: text }) })}>Exporter en Word</button>
                    : <button type="button" className={button} onClick={() => downloadPptx({ title: 'Exemple', read: async () => text })}>Exporter en PowerPoint</button>}
            </header>
            <main className="flex min-h-0 flex-1 flex-col">
                <Editor key={kind} content={read(kind)} onChange={onChange} onUploadImage={onUploadImage} workspaceId="exemple" title="Exemple" />
            </main>
            <Toaster />
        </div>
    );
}

createRoot(document.getElementById('app')).render(<App />);
