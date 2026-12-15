import { DesignCanvas, renderSlidePrintHtml } from './DesignCanvas.jsx';
import { SLIDE_H, SLIDE_W } from './slide-deck.js';
import { isDarkHexSurface } from '../visuals/visual-dark-adapt.js';

export { DesignCanvas, renderSlidePrintHtml };

/**
 * True 16:9 Slide Canvas powered by the unified 60fps `DesignCanvas` engine.
 * Bridges both multi-selection (`selectedIds`, `onSelectIds`, `onChangeElements`)
 * and single-selection legacy props (`selectedId`, `onSelect`, `onUpdateElement`, `onCommitElement`).
 */
export function SlideCanvas({
    slide,
    themeId = 'minimal',
    readOnly = false,
    showGrid = false,
    showEmptyPlaceholders = false,
    selectedId = null,
    selectedIds = null,
    editingId = null,
    activeTool = 'select',
    penSettings = null,
    onSelect = null,
    onSelectIds = null,
    onStartEdit = null,
    onStopEdit = null,
    onChangeElements = null,
    onUpdateElement = null,
    onCommitElement = null,
    onUploadImage = null,
    onActiveEditorChange = null,
    assist = null,
    onComment = null,
    comments = null,
    onOpenComment = null,
    onGenerateVisual = null,
    onEditVisual = null,
    className = '',
}) {
    const resolvedSelectedIds = Array.isArray(selectedIds)
        ? selectedIds
        : (selectedId ? [selectedId] : []);

    const handleSelectIds = (ids) => {
        if (onSelectIds) {
            onSelectIds(ids);
        } else if (onSelect) {
            onSelect(ids?.[0] || null);
        }
    };

    const isDarkSlide = slide?.bg ? isDarkHexSurface(slide.bg) : themeId === 'dark';

    return (
        <DesignCanvas
            elements={slide?.elements || []}
            width={SLIDE_W}
            height={SLIDE_H}
            background={slide?.bg || null}
            themeId={themeId}
            adaptDarkUi={isDarkSlide}
            darkCardBg="#1f1f24"
            readOnly={readOnly}
            showGrid={showGrid}
            showEmptyPlaceholders={showEmptyPlaceholders}
            selectedIds={resolvedSelectedIds}
            editingId={editingId}
            activeTool={activeTool}
            penSettings={penSettings}
            onSelectIds={handleSelectIds}
            onStartEdit={onStartEdit}
            onStopEdit={onStopEdit}
            onChangeElements={onChangeElements}
            onUpdateElement={onUpdateElement}
            onCommitElement={onCommitElement}
            onUploadImage={onUploadImage}
            onActiveEditorChange={onActiveEditorChange}
            assist={assist}
            onComment={onComment}
            comments={comments}
            onOpenComment={onOpenComment}
            onGenerateVisual={onGenerateVisual}
            onEditVisual={onEditVisual}
            className={className}
        />
    );
}
