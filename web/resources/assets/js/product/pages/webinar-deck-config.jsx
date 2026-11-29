import { useRef, useState } from 'react';
import {
    ChevronDown, ChevronRight, FileText, Globe, Layers, Loader2, Sparkles, Upload, Volume2,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError, upload, useResource } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

const STAGE_OPTIONS = () => [
    {
        id: 'pdf_deck',
        icon: FileText,
        label: __('PDF Deck'),
        description: __('Upload or pick a PDF presentation — your AI host presents it slide by slide.'),
    },
    {
        id: 'live_app',
        icon: Globe,
        label: __('Web link / Slides'),
        description: __('Pilot a Google Slides, Canva, Pitch, Figma or live product URL in the stage.'),
    },
    {
        id: 'hybrid',
        icon: Layers,
        label: __('Hybrid (PDF + App)'),
        description: __('Present your PDF slides and switch seamlessly to your live app mid-webinar.'),
    },
];

/**
 * Step 1 Webinar Presentation Stage & Slide-by-Slide Script Editor (Lot 2).
 *
 * Reuses the workspace Knowledge Base (`POST /knowledge/files`) so every uploaded PDF deck
 * is stored in private object storage AND indexed in RAG automatically, then extracts pages
 * and drafts editable spoken scripts via `POST /webinars/:wid/deck/prepare`.
 */
export function WebinarDeckConfigPanel({ workspace, webinar, meta, setMeta, onReload }) {
    const fileInputRef = useRef(null);
    const [uploading, setUploading] = useState(false);
    const [preparing, setPreparing] = useState(false);
    const [renderingAudio, setRenderingAudio] = useState(false);
    const [expandedExtracted, setExpandedExtracted] = useState({});

    const { data: kbData, reload: reloadKb } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/knowledge?kind=document`),
        `webinar-kb-pdfs-${workspace.id}`,
    );

    const pdfItems = (kbData?.data?.items || []).filter(
        (it) => String(it.mime_type || '').toLowerCase().includes('pdf')
            || String(it.original_name || '').toLowerCase().endsWith('.pdf'),
    );

    const stageType = meta.stage_type || 'pdf_deck';
    const needsPdf = stageType === 'pdf_deck' || stageType === 'hybrid';
    const webinarCfg = meta.webinar_config || { deck_pages: [], qa_duration_min: 5, recurrence: { type: 'none', days: [2, 4], time: '17:00', skip_holidays: false } };
    const deckPages = Array.isArray(webinarCfg.deck_pages) ? webinarCfg.deck_pages : [];
    const renderedAudioCount = deckPages.filter((p) => Boolean(p.audio_key)).length;
    const totalScriptSec = deckPages.reduce((sum, p) => sum + (Number(p.duration_sec) || 35), 0);
    const totalScriptMin = deckPages.length > 0 ? Math.max(1, Math.round(totalScriptSec / 60)) : 0;

    const renderSlideAudio = async () => {
        if (deckPages.length === 0) return;
        setRenderingAudio(true);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars/${webinar.id}/audio/render`, {});
            if (res?.audio?.webinar_config) {
                setMeta((m) => ({
                    ...m,
                    webinar_config: res.audio.webinar_config,
                }));
            }
            await onReload?.();
            toast.success(__('Synchronized host voice generated for :n/:total slides.', {
                n: res?.audio?.rendered ?? deckPages.length,
                total: res?.audio?.total ?? deckPages.length,
            }));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setRenderingAudio(false);
        }
    };

    const updateWebinarConfig = (patch) => {
        setMeta((m) => ({
            ...m,
            webinar_config: {
                ...(m.webinar_config || { deck_pages: [], qa_duration_min: 5, recurrence: { type: 'none', days: [2, 4], time: '17:00', skip_holidays: false } }),
                ...patch,
            },
        }));
    };

    const prepareDeck = async (kbItemId, generateScripts = true) => {
        if (!kbItemId) return;
        setPreparing(true);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars/${webinar.id}/deck/prepare`, {
                kb_item_id: kbItemId,
                generate_scripts: generateScripts,
            });
            const deck = res?.deck;
            if (deck?.webinar_config) {
                setMeta((m) => ({
                    ...m,
                    deck_kb_item_id: deck.deck_kb_item_id,
                    stage_type: m.stage_type === 'hybrid' ? 'hybrid' : 'pdf_deck',
                    webinar_config: deck.webinar_config,
                }));
            }
            await onReload?.();
            toast.success(
                deck?.ai_generated
                    ? __('PDF deck prepared: :n slides extracted and AI speaker script drafted.', { n: deck.page_count })
                    : __('PDF deck attached: :n slides extracted.', { n: deck?.page_count ?? 1 }),
            );
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setPreparing(false);
        }
    };

    const handleUploadPdf = async (event) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) return;
        if (!file.name.toLowerCase().endsWith('.pdf') && file.type !== 'application/pdf') {
            toast.error(__('Please choose a PDF file (.pdf).'));
            return;
        }
        setUploading(true);
        try {
            const form = new FormData();
            form.append('files[]', file, file.name);
            form.append('description', `Support de présentation webinaire : ${webinar.title}`);
            const uploaded = await upload(`/api/workspaces/${workspace.id}/knowledge/files`, form);
            const firstItem = uploaded?.data?.items?.[0] || uploaded?.data?.[0] || null;
            if (!firstItem?.id) {
                throw new Error(__('PDF uploaded, but could not identify the Knowledge Base item.'));
            }
            await reloadKb();
            await prepareDeck(firstItem.id, true);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setUploading(false);
        }
    };

    const updatePage = (idx, patch) => {
        const next = deckPages.map((p, i) => (i === idx ? { ...p, ...patch } : p));
        updateWebinarConfig({ deck_pages: next });
    };

    const kbOptions = [
        { value: '__none__', label: __('Select a PDF from Knowledge Base…') },
        ...pdfItems.map((it) => ({
            value: it.id,
            label: `${it.title}${it.original_name && it.original_name !== it.title ? ` (${it.original_name})` : ''}`,
        })),
    ];

    return (
        <div className="grid gap-5" data-testid="webinar-deck-config">
            {/* Stage Source Selector Card */}
            <Card className="grid gap-4 p-5 sm:p-6">
                <div>
                    <h2 className="text-base font-semibold text-label-1">{__('Presentation stage source')}</h2>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        {__('Choose what your AI host displays and pilots in the presentation screen during the webinar.')}
                    </p>
                </div>

                <div className="grid gap-2.5 sm:grid-cols-3" role="radiogroup" aria-label={__('Stage type')}>
                    {STAGE_OPTIONS().map((opt) => {
                        const Icon = opt.icon;
                        const active = stageType === opt.id;
                        return (
                            <button
                                key={opt.id}
                                type="button"
                                role="radio"
                                aria-checked={active}
                                data-testid={`stage-type-${opt.id}`}
                                onClick={() => setMeta((m) => ({ ...m, stage_type: opt.id }))}
                                className={cn(
                                    'grid gap-1.5 rounded-xl border p-3.5 text-left transition-colors',
                                    active
                                        ? 'border-primary bg-primary/[0.05] ring-1 ring-primary/25'
                                        : 'border-stroke bg-surface hover:bg-fill-1/60',
                                )}
                            >
                                <div className="flex items-center gap-2">
                                    <span className={cn(
                                        'grid size-7 shrink-0 place-items-center rounded-lg',
                                        active ? 'bg-primary text-primary-foreground' : 'bg-fill-1 text-label-2',
                                    )}>
                                        <Icon className="size-3.5" />
                                    </span>
                                    <span className="text-sm font-semibold text-label-1">{opt.label}</span>
                                </div>
                                <p className="text-xs leading-relaxed text-muted-foreground">{opt.description}</p>
                            </button>
                        );
                    })}
                </div>

                {needsPdf && (
                    <div className="grid gap-3 border-t border-hairline pt-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p className="text-sm font-medium text-label-1">{__('PDF presentation deck')}</p>
                                <p className="text-xs text-muted-foreground">
                                    {__('Uploaded PDFs are automatically indexed in your Knowledge Base so the host answers questions accurately.')}
                                </p>
                            </div>
                            <input
                                ref={fileInputRef}
                                type="file"
                                accept="application/pdf,.pdf"
                                className="hidden"
                                onChange={handleUploadPdf}
                                data-testid="webinar-pdf-file-input"
                            />
                            <Button
                                type="button"
                                variant={meta.deck_kb_item_id ? 'outline' : 'default'}
                                size="sm"
                                busy={uploading || preparing}
                                onClick={() => fileInputRef.current?.click()}
                                data-testid="webinar-pdf-upload-btn"
                            >
                                <Upload className="size-3.5" />
                                {uploading
                                    ? __('Uploading PDF…')
                                    : meta.deck_kb_item_id
                                        ? __('Upload another PDF')
                                        : __('Upload PDF deck')}
                            </Button>
                        </div>

                        <div className="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-end">
                            <div className="grid gap-1.5">
                                <Label htmlFor="wb-kb-pdf">{__('Or pick an existing PDF from Knowledge Base')}</Label>
                                <Select
                                    id="wb-kb-pdf"
                                    value={meta.deck_kb_item_id || '__none__'}
                                    onValueChange={(v) => {
                                        if (v !== '__none__') {
                                            prepareDeck(v, true);
                                        }
                                    }}
                                    options={kbOptions}
                                />
                            </div>
                            {meta.deck_kb_item_id && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    busy={preparing}
                                    onClick={() => prepareDeck(meta.deck_kb_item_id, true)}
                                    data-testid="webinar-generate-script-btn"
                                >
                                    <Sparkles className="size-3.5" />
                                    {__('Regenerate AI script')}
                                </Button>
                            )}
                        </div>

                        {webinar?.deck_info && (
                            <div className="flex flex-wrap items-center gap-2 rounded-xl border border-hairline bg-fill-1/40 px-3.5 py-2.5 text-xs">
                                <FileText className="size-4 shrink-0 text-primary" />
                                <span className="font-medium text-label-1">
                                    {webinar.deck_info.original_name || webinar.deck_info.title}
                                </span>
                                <Badge variant="outline">{__(':n slide(s)', { n: deckPages.length || webinar.deck_info.page_count })}</Badge>
                                {renderedAudioCount > 0 && (
                                    <Badge variant="success" className="gap-1" data-testid="webinar-audio-ready-badge">
                                        <Volume2 className="size-3" />
                                        {__(':n/:total audio ready', { n: renderedAudioCount, total: deckPages.length })}
                                    </Badge>
                                )}
                                {totalScriptMin > 0 && (
                                    <span className="text-label-3">
                                        · {__('~ :min min spoken + :qa min Q&A', { min: totalScriptMin, qa: webinarCfg.qa_duration_min ?? 5 })}
                                    </span>
                                )}
                                {deckPages.length > 0 && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="ml-auto h-7 text-xs"
                                        busy={renderingAudio}
                                        onClick={renderSlideAudio}
                                        data-testid="webinar-render-audio-btn"
                                    >
                                        <Volume2 className="size-3.5" />
                                        {renderedAudioCount > 0 ? __('Re-synthesize voice') : __('Synthesize AI voice (1-to-N)')}
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </Card>

            {/* Slide-by-Slide Editable Speaker Script Card */}
            {needsPdf && deckPages.length > 0 && (
                <Card className="grid gap-4 p-5 sm:p-6" data-testid="webinar-slide-scripts-card">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="text-base font-semibold text-label-1">{__('Slide-by-slide speaker script')}</h2>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                {__('Review or edit what your AI host says on each slide. Remember to click Save at the bottom of the page.')}
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            <Label htmlFor="wb-qa-min" className="text-xs text-label-2">{__('Q&A block (min)')}</Label>
                            <Input
                                id="wb-qa-min"
                                type="number"
                                min={0}
                                max={30}
                                className="w-20"
                                value={webinarCfg.qa_duration_min ?? 5}
                                onChange={(e) => updateWebinarConfig({ qa_duration_min: Math.max(0, Math.min(30, Number(e.target.value) || 0)) })}
                            />
                        </div>
                    </div>

                    {preparing && (
                        <div className="flex items-center gap-2 rounded-xl border border-primary/25 bg-primary/[0.04] px-3.5 py-2.5 text-xs text-label-1">
                            <Loader2 className="size-4 animate-spin text-primary" />
                            {__('Extracting PDF pages and drafting slide narration…')}
                        </div>
                    )}

                    <div className="grid gap-3">
                        {deckPages.map((dp, idx) => {
                            const isExtractedOpen = Boolean(expandedExtracted[dp.page]);
                            return (
                                <div
                                    key={dp.page}
                                    className="grid gap-2.5 rounded-xl border border-hairline bg-fill-1/30 p-3.5"
                                    data-testid={`deck-slide-editor-${dp.page}`}
                                >
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="inline-flex h-6 min-w-[2.25rem] items-center justify-center rounded-md bg-primary/10 px-2 text-xs font-semibold tabular-nums text-primary">
                                            #{dp.page}
                                        </span>
                                        <Input
                                            value={dp.title || ''}
                                            onChange={(e) => updatePage(idx, { title: e.target.value })}
                                            placeholder={__('Slide title')}
                                            className="min-w-[180px] flex-1"
                                            maxLength={180}
                                        />
                                        <div className="flex items-center gap-1.5">
                                            <Input
                                                type="number"
                                                min={10}
                                                max={600}
                                                className="w-20"
                                                value={dp.duration_sec ?? 40}
                                                onChange={(e) => updatePage(idx, { duration_sec: Math.max(10, Math.min(600, Number(e.target.value) || 35)) })}
                                                aria-label={__('Duration (sec)')}
                                            />
                                            <span className="text-xs text-label-3">s</span>
                                        </div>
                                    </div>
                                    <Textarea
                                        rows={2}
                                        value={dp.speaker_script || ''}
                                        onChange={(e) => updatePage(idx, { speaker_script: e.target.value })}
                                        placeholder={__('What the AI host says aloud on this slide…')}
                                        maxLength={3500}
                                    />
                                    {dp.extracted_text && (
                                        <div>
                                            <button
                                                type="button"
                                                onClick={() => setExpandedExtracted((cur) => ({ ...cur, [dp.page]: !cur[dp.page] }))}
                                                className="inline-flex items-center gap-1 text-[11px] font-medium text-label-3 transition-colors hover:text-label-1"
                                            >
                                                {isExtractedOpen ? <ChevronDown className="size-3" /> : <ChevronRight className="size-3" />}
                                                {__('Extracted PDF text')}
                                            </button>
                                            {isExtractedOpen && (
                                                <p className="mt-1.5 whitespace-pre-wrap rounded-lg border border-hairline bg-surface px-3 py-2 text-xs text-label-2">
                                                    {dp.extracted_text}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </Card>
            )}
        </div>
    );
}
