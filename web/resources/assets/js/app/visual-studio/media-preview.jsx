'use strict';

import React, { useEffect, useRef, useState } from 'react';
import api from '../api';
import { __ } from '../../base/translate';
import { ICON_BUTTON, MODAL_CLOSE } from './v5.js';

const CATEGORIES = [
    ['result_quality', __('Result quality')],
    ['prompt_adherence', __("Prompt adherence")],
    ['visual_artifact', __('Visual artifact')],
    ['audio_quality', __('Audio quality')],
    ['safety', __('Safety')],
    ['performance', __('Generation time')],
    ['other', __('Other')],
];

const TYPE_LABELS = { audio: 'Audio', image: 'Image', video: __('Video') };

export default function MediaPreviewModal({ media, onClose, onCopy, onSave }) {
    const canSave = Boolean(media.resource?.id);
    const [feedback, setFeedback] = useState(null);
    const [draft, setDraft] = useState({ sentiment: null, category: null, comment: '' });
    const [formOpen, setFormOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const scrim = useRef(null);

    useEffect(() => {
        const frame = requestAnimationFrame(() => scrim.current?.classList.add('open'));
        return () => cancelAnimationFrame(frame);
    }, []);

    useEffect(() => {
        let cancelled = false;
        const id = media.resource?.id;

        setFeedback(null);
        setDraft({ sentiment: null, category: null, comment: '' });
        setFormOpen(false);

        if (!id) {
            return () => { cancelled = true; };
        }

        api.get(`/generation-feedback/${id}`, {}, { errorHandler: false })
            .then((response) => {
                if (cancelled || !response.data.feedback) {
                    return;
                }

                const saved = response.data.feedback;
                setFeedback(saved);
                setDraft({
                    sentiment: saved.sentiment,
                    category: saved.category,
                    comment: saved.comment || '',
                });
            })
            .catch(() => {});

        return () => { cancelled = true; };
    }, [media.resource?.id]);

    const startFeedback = (sentiment) => {
        setDraft((current) => ({
            ...current,
            sentiment,
            category: current.category || (sentiment === 'useful' ? 'result_quality' : 'other'),
        }));
        setFormOpen(true);
    };

    const submitFeedback = async (event) => {
        event.preventDefault();
        if (!media.resource?.id || !draft.sentiment || !draft.category || saving) {
            return;
        }

        setSaving(true);
        try {
            const response = await api.post(`/generation-feedback/${media.resource.id}`, {
                ...draft,
                surface: 'visual_studio',
            });
            setFeedback(response.data);
            setFormOpen(false);
            window.dispatchEvent(new CustomEvent('avatawork:feedback-sent', {
                detail: {
                    surface: 'visual_studio',
                    media_type: media.type,
                    sentiment: response.data.sentiment,
                },
            }));
        } finally {
            setSaving(false);
        }
    };


    return (
        // The V5 modal (modal-element + .modal), widened for the media: the
        // head of the tool pages (title, icon buttons), then the stage.
        <modal-element ref={scrim}>
            <div className="flex flex-col gap-6 modal md:w-[min(56rem,calc(100%_-_3rem))]" role="dialog" aria-modal="true" aria-label={media.label}>
                <div className="flex gap-2 justify-between items-center">
                    <div className="flex flex-col min-w-0">
                        <span className="text-xs text-content-dimmed">{TYPE_LABELS[media.type] || media.type}</span>
                        <h2 className="text-xl truncate">{media.label}</h2>
                    </div>
                    <div className="flex gap-1 items-center shrink-0">
                        <button type="button" className={ICON_BUTTON} onClick={() => onCopy(media.url)} title={__('Copy link')}>
                            <i className="ti ti-copy"></i>
                        </button>
                        {canSave && (
                            <button type="button" className={ICON_BUTTON} onClick={() => onSave(media.resource, media.type)} title={__('Save to library')}>
                                <i className="ti ti-books"></i>
                            </button>
                        )}
                        <a href={media.url} download className={ICON_BUTTON} title={__('Download')}>
                            <i className="ti ti-download"></i>
                        </a>
                        <button type="button" className={MODAL_CLOSE} onClick={onClose} aria-label={__('Close')}>
                            <i className="text-xl ti ti-x"></i>
                        </button>
                    </div>
                </div>

                <div className="flex overflow-hidden justify-center items-center rounded-2xl bg-line-dimmed">
                    {media.type === 'image' ? (
                        <img src={media.url} alt="" className="object-contain max-w-full max-h-[65dvh]" />
                    ) : media.type === 'audio' ? (
                        <audio src={media.url} controls autoPlay className="p-6 w-full" />
                    ) : (
                        <video src={media.url} poster={media.poster} controls autoPlay muted className="max-w-full max-h-[65dvh]" />
                    )}
                </div>

                {canSave && (
                    <div className="flex flex-col gap-4">
                        <div className="flex flex-wrap gap-2 items-center">
                            <span className="text-sm text-content-dimmed grow">{feedback ? __('Thanks for your feedback.') : __('Is this result helpful?')}</span>
                            <button type="button" className={`button button-sm${draft.sentiment === 'useful' ? '' : ' button-outline'}`} onClick={() => startFeedback('useful')}>
                                <i className="ti ti-thumb-up"></i>
                                {__('Helpful')}
                            </button>
                            <button type="button" className={`button button-sm${draft.sentiment === 'problem' ? ' button-failure' : ' button-outline'}`} onClick={() => startFeedback('problem')}>
                                <i className="ti ti-thumb-down"></i>
                                {__('Something’s wrong')}
                            </button>
                        </div>

                        {formOpen && (
                            <form className="flex flex-col gap-2 sm:flex-row" onSubmit={submitFeedback}>
                                <select
                                    className="input sm:w-56 sm:shrink-0"
                                    value={draft.category || ''}
                                    onChange={(event) => setDraft((current) => ({ ...current, category: event.target.value }))}
                                    required
                                    aria-label={__('Feedback category')}
                                >
                                    {CATEGORIES.map(([value, label]) => (
                                        <option value={value} key={value}>{label}</option>
                                    ))}
                                </select>
                                <input
                                    type="text"
                                    className="input"
                                    maxLength="1000"
                                    value={draft.comment}
                                    onChange={(event) => setDraft((current) => ({ ...current, comment: event.target.value }))}
                                    placeholder={__('Optional comment')}
                                    aria-label={__('Optional comment')}
                                />
                                <button type="submit" className="button shrink-0" processing={saving ? '' : undefined} disabled={saving || !draft.category}>
                                    {__('Send')}
                                </button>
                            </form>
                        )}
                    </div>
                )}
            </div>
        </modal-element>
    );
}
