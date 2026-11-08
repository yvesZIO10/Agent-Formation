import { createContext, useContext, useState } from 'react';
import { NodeViewContent, NodeViewWrapper, useEditorState } from '@tiptap/react';
import { CircleAlert, CircleCheck, ImageOff, X } from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { ACTIONS } from './scenario-doc.js';

/** What the steps show besides their gesture: the previews of the version, the result of its rehearsal. */
export const StepsContext = createContext({ previewUrl: () => null, rehearsal: null, failedStep: null });

export const ACTION_LABELS = () => ({
    left_click: __('Click'),
    double_click: __('Double-click'),
    triple_click: __('Triple-click'),
    right_click: __('Right-click'),
    type: __('Typing'),
    key: __('Key'),
});

function Field({ label, value, onChange, disabled, multiline = false, placeholder }) {
    const Tag = multiline ? 'textarea' : 'input';
    return (
        <label className="grid gap-1 text-xs text-label-3">
            {label}
            <Tag
                value={value}
                disabled={disabled}
                placeholder={placeholder}
                rows={multiline ? 2 : undefined}
                onChange={(e) => onChange(e.target.value)}
                className="w-full resize-none rounded-md border border-stroke bg-surface px-2 py-1.5 text-sm text-label-1 outline-none focus:border-accent disabled:bg-fill-1 disabled:text-label-2"
            />
        </label>
    );
}

/** One step: its number, the gesture the agent plays, its preview, and the words of the tutorial about it. */
export function EtapeView({ node, updateAttributes, editor, getPos }) {
    const { previewUrl, failedStep, rehearsal } = useContext(StepsContext);
    const [zoom, setZoom] = useState(false);
    const [broken, setBroken] = useState(false);
    const editable = useEditorState({ editor, selector: ({ editor: e }) => e.isEditable });
    // The number follows the order of the document: a step moved is renumbered at once.
    const number = useEditorState({
        editor,
        selector: ({ editor: e }) => {
            const at = typeof getPos === 'function' ? getPos() : null;
            let n = 0;
            e.state.doc.forEach((child, offset) => {
                if (child.type.name === 'etape' && (at === null || offset <= at)) {
                    n++;
                }
            });
            return n;
        },
    });
    const a = node.attrs;
    const set = (field) => (value) => updateAttributes({ [field]: value });
    const labels = ACTION_LABELS();
    const url = previewUrl(number);
    const failed = failedStep === number;
    const needsValue = a.action === 'type' || a.action === 'key';

    return (
        <NodeViewWrapper as="section" className={cn('my-3 rounded-xl border bg-surface-2/40', failed ? 'border-destructive' : 'border-stroke')} data-testid="etape" data-etape="">
            <div contentEditable={false} className="grid gap-2 p-3">
                <div className="flex items-center gap-2">
                    <span className="grid size-6 shrink-0 place-items-center rounded-full bg-fill-2 text-xs font-semibold text-label-1">{number}</span>
                    <select
                        value={a.action}
                        disabled={!editable}
                        onChange={(e) => set('action')(e.target.value)}
                        aria-label={__('Gesture')}
                        className="h-8 rounded-md border border-stroke bg-surface px-2 text-sm text-label-1 disabled:bg-fill-1"
                    >
                        {ACTIONS.map((action) => <option key={action} value={action}>{labels[action]}</option>)}
                    </select>
                    {failed && <span className="flex items-center gap-1 text-xs text-destructive"><CircleAlert className="size-3.5" />{__('The rehearsal stopped here')}</span>}
                    {!failed && rehearsal === 'succeeded' && <CircleCheck className="size-4 text-success" aria-label={__('Rehearsed')} />}
                    {a.irreversible && <span className="ml-auto rounded-full bg-fill-2 px-2 py-0.5 text-xs text-label-2">{__('Irreversible')}</span>}
                </div>
                <Field label={__('Target')} value={a.cible} onChange={set('cible')} disabled={!editable} placeholder={__('What the gesture aims at')} />
                {needsValue && <Field label={a.action === 'key' ? __('Keys') : __('Text typed')} value={a.valeur} onChange={set('valeur')} disabled={!editable} />}
                <details className="text-xs text-label-3">
                    <summary className="cursor-pointer select-none">{__('Before and after')}</summary>
                    <div className="mt-2 grid gap-2">
                        <Field label={__('Screen before')} value={a.avant} onChange={set('avant')} disabled={!editable} multiline />
                        <Field label={__('Expected result')} value={a.attendu} onChange={set('attendu')} disabled={!editable} multiline />
                        <div className="flex gap-4 text-sm text-label-2">
                            <label className="flex items-center gap-1.5"><input type="checkbox" checked={a.facultative} disabled={!editable} onChange={(e) => set('facultative')(e.target.checked)} />{__('Optional')}</label>
                            <label className="flex items-center gap-1.5"><input type="checkbox" checked={a.irreversible} disabled={!editable} onChange={(e) => set('irreversible')(e.target.checked)} />{__('Irreversible')}</label>
                        </div>
                    </div>
                </details>
                {url && !broken && (
                    <button type="button" onClick={() => setZoom(true)} className="overflow-hidden rounded-lg border border-hairline" aria-label={__('Enlarge the preview')}>
                        <img src={url} alt={__('Screen after step :n', { n: number })} loading="lazy" onError={() => setBroken(true)} className="block w-full" />
                    </button>
                )}
                {url && broken && <p className="flex items-center gap-1 text-xs text-label-3"><ImageOff className="size-3.5" />{__('The preview is no longer available.')}</p>}
            </div>
            <NodeViewContent className="prose-thread px-3 pb-3 text-sm" />
            {zoom && (
                <div contentEditable={false} className="fixed inset-0 z-50 grid place-items-center bg-black/70 p-6" onClick={() => setZoom(false)} role="dialog" aria-label={__('Preview')}>
                    <button type="button" className="absolute top-4 right-4 grid size-9 place-items-center rounded-full bg-surface text-label-1" aria-label={__('Close')}><X className="size-4" /></button>
                    <img src={url} alt="" className="max-h-full max-w-full rounded-lg" />
                </div>
            )}
        </NodeViewWrapper>
    );
}
