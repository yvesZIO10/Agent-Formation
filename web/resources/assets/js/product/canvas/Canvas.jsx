import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { EditorContent, ReactNodeViewRenderer, useEditor } from '@tiptap/react';
import { Placeholder } from '@tiptap/extensions';
import { FileText, History, Loader2, Play, X } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { etapeNode, markdown, wordExtensions } from './extensions.js';
import { EtapeView, StepsContext } from './EtapeView.jsx';
import { BlockHandle, BubbleBar, SlashCommand } from './menus.jsx';
import { fromDoc, sameDocument, sameGestures, toDoc } from './scenario-doc.js';

/** The statuses where the creator may change the scenario: the agent is not on it. */
const CORRECTABLE = ['proposed', 'validated'];
const SAVE_DELAY = 1000;
const FINISHED = ['completed', 'rejected', 'failed'];

const md = markdown();

function sourceLabel(source) {
    return { agent: __('by the agent'), conversation: __('from the conversation'), editor: __('edited by hand') }[source] || source;
}

function rehearsalLabel(rehearsal) {
    return { succeeded: __('rehearsed'), failed: __('rehearsal failed'), pending: __('not rehearsed yet') }[rehearsal] || '';
}

/**
 * The editor of one version. Its content is set once: the page gives it a new
 * key when the server has a newer version, so nothing typed is overwritten.
 */
function VersionEditor({ version, editable, onChange }) {
    // The editor keeps the callback it was made with: this one is always the page's latest.
    const change = useRef(onChange);
    change.current = onChange;
    const editor = useEditor({
        extensions: [
            ...wordExtensions(),
            etapeNode(ReactNodeViewRenderer(EtapeView)),
            Placeholder.configure({
                includeChildren: true,
                placeholder: ({ editor: e, node, pos }) => {
                    if (node.type.name !== 'paragraph') {
                        return '';
                    }
                    const inStep = e.state.doc.resolve(pos).parent.type.name === 'etape';
                    return inStep ? __('What the tutorial says at this step…') : __('Write, or type / for a block…');
                },
            }),
            SlashCommand,
        ],
        content: toDoc(version, md),
        editable,
        immediatelyRender: true,
        editorProps: { attributes: { class: 'prose-thread min-h-full px-6 py-4 outline-none', 'data-testid': 'canvas-editor' } },
        onUpdate: ({ editor: e }) => change.current(fromDoc(e.getJSON(), md)),
    });

    useEffect(() => {
        editor?.setEditable(editable);
    }, [editor, editable]);

    if (!editor) {
        return null;
    }
    return (
        <div className="relative">
            {editable && <BubbleBar editor={editor} />}
            {editable && <BlockHandle editor={editor} />}
            <EditorContent editor={editor} />
        </div>
    );
}

/** What Claude has written of the new version so far, read only, refreshed as it comes. */
function LiveEditor({ input }) {
    const draft = useMemo(() => ({
        introduction: typeof input?.introduction === 'string' ? input.introduction : '',
        conclusion: typeof input?.conclusion === 'string' ? input.conclusion : '',
        // A step is shown once its gesture is named.
        etapes: (Array.isArray(input?.steps) ? input.steps : []).filter((s) => s && typeof s.action === 'string'),
    }), [input]);
    const editor = useEditor({
        extensions: [...wordExtensions(), etapeNode(ReactNodeViewRenderer(EtapeView))],
        content: toDoc(draft, md),
        editable: false,
        immediatelyRender: true,
        editorProps: { attributes: { class: 'prose-thread min-h-full px-6 py-4 outline-none', 'data-testid': 'canvas-live' } },
    });

    useEffect(() => {
        if (editor && !editor.isDestroyed) {
            editor.commands.setContent(toDoc(draft, md), { emitUpdate: false });
        }
    }, [editor, draft]);

    return editor ? <EditorContent editor={editor} /> : null;
}

/**
 * On the right of the thread: the scenario of its request, as a document to
 * edit. Words are saved as they are typed; a gesture changed waits for
 * "Save and rehearse", which makes a new version and rehearses it. Nothing
 * here validates nor films: those stay the cards of the conversation.
 */
export function Canvas({ workspace, thread, request, live, onSaved, onClose }) {
    const path = `/api/workspaces/${workspace.id}/conversations/${thread}/request`;
    const [versions, setVersions] = useState(null);
    const [shown, setShown] = useState(null);
    const [draft, setDraft] = useState(null);
    const [saving, setSaving] = useState(false);
    const [stamp, setStamp] = useState(0);
    const timer = useRef(null);

    const load = useCallback(async () => {
        try {
            const { data } = await api('GET', `${path}/versions`);
            setVersions(data);
            setDraft(null);
            setStamp((s) => s + 1);
        } catch (e) {
            toast.error(humanError(e));
        }
    }, [path]);

    // A new version (Claude, the agent, another tab) or a new state: read again.
    useEffect(() => {
        if (request?.version) {
            load();
        }
    }, [request?.version, request?.status, load]);

    useEffect(() => () => clearTimeout(timer.current), []);

    const current = versions?.find((v) => v.current) || null;
    const version = versions?.find((v) => v.number === shown) || current;
    const isCurrent = version && current && version.number === current.number;
    const editable = Boolean(isCurrent && request && CORRECTABLE.includes(request.status));
    const gesturesChanged = Boolean(draft && version && !sameGestures(draft.etapes, version.etapes));

    const save = useCallback(async (document, { rehearse = false } = {}) => {
        if (!current) {
            return;
        }
        setSaving(true);
        try {
            const { data } = await api('PUT', `${path}/scenario`, { ...document, base: current.number });
            if (data.rehearsed) {
                toast.success(__('Version :n saved: the agent rehearses it.', { n: data.request.version }));
            }
            onSaved?.(data.request);
            if (rehearse || data.rehearsed) {
                setShown(null);
                await load();
            } else {
                // The words are saved; the version on screen is the one just sent.
                setVersions((list) => list.map((v) => (v.number === current.number ? { ...v, ...document } : v)));
                setDraft(null);
            }
        } catch (e) {
            if (e.code === 'scenario_changed') {
                toast.error(__('The scenario changed meanwhile: here is the latest version.'));
                await load();
            } else {
                toast.error(humanError(e));
            }
        } finally {
            setSaving(false);
        }
    }, [current, path, load, onSaved]);

    const onChange = useCallback((document) => {
        clearTimeout(timer.current);
        // A version read only sends nothing, and neither does the editor settling what it was given.
        if (!editable || !version || sameDocument(document, version)) {
            setDraft(null);
            return;
        }
        setDraft(document);
        if (sameGestures(document.etapes, version.etapes)) {
            timer.current = setTimeout(() => save(document), SAVE_DELAY);
        }
    }, [editable, version, save]);

    const steps = useMemo(() => ({
        previewUrl: (n) => (version?.previews?.includes(n) && request
            ? `/api/workspaces/${workspace.id}/training-requests/${request.id}/previews/${version.number}/${n}`
            : null),
        rehearsal: version?.rehearsal ?? null,
        failedStep: isCurrent && version?.rehearsal === 'failed' && request?.run?.kind === 'rehearsal' ? request.run.step : null,
    }), [version, request, workspace.id, isCurrent]);

    return (
        <aside className="flex w-full flex-col border-l border-hairline bg-surface md:w-[min(46vw,640px)]" aria-label={__('Canvas')} data-testid="canvas">
            <div className="flex h-[52px] shrink-0 items-center gap-2 px-4">
                <FileText className="size-[18px] text-label-2" />
                <p className="text-base text-label-1">{__('Scenario')}</p>
                {versions?.length > 0 && (
                    <label className="ml-2 flex items-center gap-1 text-sm text-label-2">
                        <History className="size-4" aria-hidden />
                        <select
                            value={version?.number ?? ''}
                            onChange={(e) => {
                                setShown(Number(e.target.value));
                                setDraft(null);
                                setStamp((s) => s + 1);
                            }}
                            aria-label={__('Version')}
                            className="h-8 rounded-md border border-stroke bg-surface px-2 text-sm text-label-1"
                            data-testid="canvas-version"
                        >
                            {versions.slice().reverse().map((v) => (
                                <option key={v.number} value={v.number}>
                                    {__('Version :n', { n: v.number })} · {sourceLabel(v.source)} · {rehearsalLabel(v.rehearsal)}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                {saving && <Loader2 className="size-4 animate-spin text-label-3" aria-label={__('Saving')} />}
                <IconButton className="ml-auto" label={__('Close the canvas')} onClick={onClose}><X /></IconButton>
            </div>

            {live ? (
                <>
                    <p className="mx-4 mb-2 flex items-center gap-2 rounded-lg bg-fill-1 px-3 py-2 text-sm text-label-2" role="status" data-testid="canvas-writing">
                        <Loader2 className="size-4 animate-spin" />
                        {__('Claude is writing the new version of the scenario…')}
                    </p>
                    <div className="min-h-0 flex-1 overflow-y-auto">
                        <LiveEditor input={live.input} />
                    </div>
                </>
            ) : !request?.version || !version ? (
                <div className="flex flex-1 items-center justify-center p-6 text-center text-sm text-label-3">
                    {versions === null && request?.version ? <Loader2 className="size-5 animate-spin" /> : __('The scenario of the request will show here, step by step, with its screenshots.')}
                </div>
            ) : (
                <>
                    {!isCurrent && (
                        <div className="mx-4 mb-2 flex items-center gap-3 rounded-lg bg-fill-1 px-3 py-2 text-sm text-label-2">
                            <span className="flex-1">{__('An earlier version, read only.')}</span>
                            <Button size="sm" variant="secondary" disabled={!request || !CORRECTABLE.includes(request.status) || saving} onClick={() => save({ introduction: version.introduction, conclusion: version.conclusion, etapes: version.etapes }, { rehearse: true })}>
                                {__('Start again from this version')}
                            </Button>
                        </div>
                    )}
                    {isCurrent && !editable && (
                        <p className="mx-4 mb-2 rounded-lg bg-fill-1 px-3 py-2 text-sm text-label-2">
                            {FINISHED.includes(request?.status)
                                ? __('This request is over: its scenario stays to read.')
                                : __('The agent is working on the request: the scenario can be changed again once it is done.')}
                        </p>
                    )}
                    {gesturesChanged && editable && (
                        <div className="mx-4 mb-2 flex items-center gap-3 rounded-lg bg-fill-1 px-3 py-2 text-sm text-label-2" data-testid="gestures-changed">
                            <span className="flex-1">{__('A gesture changed: saving makes a new version, rehearsed at once.')}</span>
                            <Button size="sm" disabled={saving} onClick={() => save(draft, { rehearse: true })}>
                                <Play className="size-4" />{__('Save and rehearse')}
                            </Button>
                        </div>
                    )}
                    <div className={cn('min-h-0 flex-1 overflow-y-auto')}>
                        <StepsContext.Provider value={steps}>
                            <VersionEditor key={`${version.number}-${stamp}`} version={version} editable={editable} onChange={onChange} />
                        </StepsContext.Provider>
                    </div>
                </>
            )}
        </aside>
    );
}
