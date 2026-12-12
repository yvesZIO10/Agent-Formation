import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { generateHTML } from '@tiptap/core';
import { EditorContent, useEditor } from '@tiptap/react';
import { ChevronLeft, ChevronRight, Plus, Presentation, Trash2, X } from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { IconButton } from '../ui/icon-button';
import { markdown, wordExtensions } from './extensions.js';
import { joinSlides, splitSlides } from './slide-split.js';

export { joinSlides, splitSlides };

const md = markdown();
const OUTSIDE_IMAGE = /!\[[^\]]*\]\((?!\/)[^)]*\)/g;
/** One slide, read only, at the size of its frame: the text scales with it. */
function SlidePage({ content }) {
    const parse = () => md.parse((content || '').replace(OUTSIDE_IMAGE, ''));
    const editor = useEditor({
        extensions: wordExtensions(),
        content: parse(),
        editable: false,
        immediatelyRender: true,
        editorProps: { attributes: { class: 'prose-thread canvas-doc outline-none' } },
    });
    useEffect(() => {
        if (editor && !editor.isDestroyed) {
            editor.commands.setContent(parse(), { emitUpdate: false });
        }
    }, [editor, content]); // eslint-disable-line react-hooks/exhaustive-deps
    return editor ? <EditorContent editor={editor} /> : null;
}

export function SlideFrame({ content, className, children, ...rest }) {
    return (
        <div className={cn('canvas-slide aspect-video w-full overflow-hidden rounded-xl border border-hairline bg-surface shadow-[0_1px_2px_rgba(17,17,19,0.05)]', className)} {...rest}>
            {children ?? <SlidePage content={content} />}
        </div>
    );
}

/** Full screen, a slide at a time: arrows, space, Home and End; Escape leaves. */
export function Presenter({ slides, start = 0, onClose }) {
    const [index, setIndex] = useState(start);
    const ref = useRef(null);
    const close = useRef(onClose);
    close.current = onClose;
    const last = slides.length - 1;
    useEffect(() => {
        const onClose = () => close.current();
        const el = ref.current;
        el?.requestFullscreen?.().catch(() => {});
        const leave = () => !document.fullscreenElement && onClose();
        const key = (e) => {
            if (['ArrowRight', 'ArrowDown', 'PageDown', ' ', 'Enter'].includes(e.key)) {
                setIndex((i) => Math.min(last, i + 1));
            } else if (['ArrowLeft', 'ArrowUp', 'PageUp', 'Backspace'].includes(e.key)) {
                setIndex((i) => Math.max(0, i - 1));
            } else if (e.key === 'Home') {
                setIndex(0);
            } else if (e.key === 'End') {
                setIndex(last);
            } else if (e.key === 'Escape') {
                onClose();
            } else {
                return;
            }
            e.preventDefault();
        };
        document.addEventListener('fullscreenchange', leave);
        window.addEventListener('keydown', key);
        return () => {
            document.removeEventListener('fullscreenchange', leave);
            window.removeEventListener('keydown', key);
            if (document.fullscreenElement) {
                document.exitFullscreen().catch(() => {});
            }
        };
    }, [last]);

    return createPortal(
        <div ref={ref} className="fixed inset-0 z-[70] flex items-center justify-center bg-black" data-testid="slides-presenter">
            <div className="w-[min(100vw,177.78vh)]">
                <SlideFrame content={slides[index]} className="rounded-none border-0" />
            </div>
            <div className="group absolute inset-x-0 bottom-0 flex justify-center p-4">
                <div className="flex items-center gap-1 rounded-xl bg-black/60 p-1 text-white opacity-0 transition-opacity duration-200 group-hover:opacity-100 focus-within:opacity-100">
                    <button type="button" aria-label={__('Previous slide')} disabled={index === 0} onClick={() => setIndex(index - 1)} className="grid size-8 place-items-center rounded-lg hover:bg-white/15 disabled:opacity-40"><ChevronLeft className="size-4" /></button>
                    <span className="px-2 text-xs tabular-nums">{index + 1} / {slides.length}</span>
                    <button type="button" aria-label={__('Next slide')} disabled={index === last} onClick={() => setIndex(index + 1)} className="grid size-8 place-items-center rounded-lg hover:bg-white/15 disabled:opacity-40"><ChevronRight className="size-4" /></button>
                    <button type="button" aria-label={__('Close')} onClick={onClose} className="grid size-8 place-items-center rounded-lg hover:bg-white/15"><X className="size-4" /></button>
                </div>
            </div>
        </div>,
        document.body,
    );
}

/** Every slide on its own landscape page, through the browser's « Save as PDF ». */
export function printSlides(slides) {
    const host = document.createElement('div');
    host.className = 'slides-print';
    document.body.appendChild(host);
    document.body.classList.add('printing-slides');
    // Printed on white paper: the light theme while printing, the creator's own after.
    const mode = document.documentElement.dataset.mode;
    document.documentElement.dataset.mode = 'light';
    const done = () => {
        window.removeEventListener('afterprint', done);
        document.body.classList.remove('printing-slides');
        if (mode === undefined) {
            delete document.documentElement.dataset.mode;
        } else {
            document.documentElement.dataset.mode = mode;
        }
        host.remove();
    };
    window.addEventListener('afterprint', done);
    // The pages are written as HTML from the same blocks, without an editor each.
    const extensions = wordExtensions();
    host.innerHTML = slides.map((s) => {
        const html = generateHTML(md.parse((s || '').replace(OUTSIDE_IMAGE, '')), extensions);
        return `<section class="canvas-slide slides-print-page"><div class="prose-thread canvas-doc">${html}</div></section>`;
    }).join('');
    const images = [...host.querySelectorAll('img')].map((img) => (img.complete ? null : new Promise((r) => { img.onload = r; img.onerror = r; })));
    Promise.all(images).then(() => window.print());
}

/** Reading: the slides one under the other, numbered, as in a deck's overview. */
export function SlidesView({ content }) {
    const slides = splitSlides(content);
    return (
        <div className="mx-auto flex max-w-[960px] flex-col gap-5 px-4 py-5 sm:px-8" data-testid="canvas-slides">
            {slides.map((s, i) => (
                <div key={i} className="flex items-start gap-3">
                    <span className="w-5 shrink-0 pt-1 text-right text-xs tabular-nums text-label-3">{i + 1}</span>
                    <SlideFrame content={s} />
                </div>
            ))}
        </div>
    );
}

/**
 * Modifying: the slides on the left, the one chosen in its 16:9 frame, written
 * with the blocks of the page. « / » adds a slide after it.
 */
export function SlidesEditor({ content, onChange, renderEditor }) {
    const [slides, setSlides] = useState(() => splitSlides(content));
    const [index, setIndex] = useState(0);
    const [stamp, setStamp] = useState(0);
    // The editor and « / » call back later: they read the slides as they are then.
    const now = useRef({ slides, index });
    now.current = { slides, index };
    const change = (next) => {
        now.current.slides = next;
        setSlides(next);
        onChange(joinSlides(next));
    };
    const open = (i) => {
        now.current.index = i;
        setIndex(i);
        setStamp((n) => n + 1);
    };
    const add = () => {
        const { slides: cur, index: at } = now.current;
        change([...cur.slice(0, at + 1), `# ${__('New slide')}`, ...cur.slice(at + 1)]);
        open(at + 1);
    };
    const remove = () => {
        const { slides: cur, index: at } = now.current;
        if (cur.length < 2) {
            return;
        }
        change(cur.filter((_, i) => i !== at));
        open(Math.max(0, at - 1));
    };
    const slashItems = [{
        key: 'new-slide',
        group: __('Presentation'),
        label: __('New slide'),
        description: __('A slide after this one'),
        keywords: 'slide diapositive',
        icon: Plus,
        run: (ed, range) => {
            if (range) {
                ed.chain().focus().deleteRange(range).run();
            }
            setTimeout(add, 0);
        },
    }];

    return (
        <div className="flex min-h-0 flex-1" data-testid="canvas-slides-editor">
            <div className="chat-scroll flex w-32 shrink-0 flex-col gap-2 overflow-y-auto border-r border-hairline bg-surface-2/35 p-2">
                {slides.map((s, i) => (
                    <button
                        key={i}
                        type="button"
                        onClick={() => open(i)}
                        aria-current={i === index}
                        aria-label={__('Slide :n', { n: i + 1 })}
                        className="flex items-start gap-1.5 text-left"
                    >
                        <span className="w-3 shrink-0 text-[10px] tabular-nums text-label-3">{i + 1}</span>
                        <SlideFrame content={s} className={cn('pointer-events-none rounded-md', i === index && 'ring-2 ring-primary')} />
                    </button>
                ))}
                <button type="button" onClick={add} className="mx-auto mt-1 inline-flex h-7 items-center gap-1 rounded-lg px-2 text-xs text-label-2 hover:bg-fill-1 hover:text-label-1" data-testid="slides-add">
                    <Plus className="size-3.5" />{__('Add a slide')}
                </button>
            </div>
            <div className="flex min-w-0 flex-1 flex-col overflow-y-auto bg-surface-2/35 p-4">
                <div className="mb-2 flex items-center gap-2 text-xs text-label-3">
                    <Presentation className="size-3.5" />
                    <span>{__('Slide :n of :total', { n: index + 1, total: slides.length })}</span>
                    <IconButton size="sm" className="ml-auto" label={__('Delete the slide')} disabled={slides.length < 2} onClick={remove}><Trash2 /></IconButton>
                </div>
                <SlideFrame className="flex flex-col">
                    {renderEditor({
                        key: `${index}-${stamp}`,
                        content: slides[index],
                        slashItems,
                        onChange: (text) => change(now.current.slides.map((s, i) => (i === now.current.index ? text : s))),
                    })}
                </SlideFrame>
            </div>
        </div>
    );
}
