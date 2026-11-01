'use strict';

import { MarkerType } from '@xyflow/react';

const DEFAULT_VIEWPORT = {
    x: 40,
    y: 40,
    zoom: 0.72,
};

export function normalizeSharedFlow(flow = {}) {
    const nodes = Array.isArray(flow.nodes)
        ? flow.nodes.map(normalizeSharedNode).filter(Boolean)
        : [];
    const nodeIds = new Set(nodes.map((node) => node.id));
    const edges = Array.isArray(flow.edges)
        ? flow.edges
            .map((edge) => normalizeSharedEdge(edge, nodeIds))
            .filter(Boolean)
        : [];

    return {
        edges,
        nodes,
        viewport: sanitizeViewport(flow.viewport),
    };
}

function normalizeSharedNode(node) {
    if (!node?.id) {
        return null;
    }

    return {
        ...node,
        data: node.data || {},
        draggable: false,
        id: String(node.id),
        position: {
            x: Number(node.position?.x || 0),
            y: Number(node.position?.y || 0),
        },
        selectable: false,
        type: 'sharedNode',
    };
}

function normalizeSharedEdge(edge, nodeIds) {
    if (!edge?.id || !nodeIds.has(edge.source) || !nodeIds.has(edge.target)) {
        return null;
    }

    return {
        ...edge,
        animated: false,
        id: String(edge.id),
        markerEnd: { type: MarkerType.ArrowClosed },
        selectable: false,
        source: String(edge.source),
        target: String(edge.target),
        type: 'smoothstep',
    };
}

function sanitizeViewport(viewport) {
    return {
        x: Number(viewport?.x ?? DEFAULT_VIEWPORT.x),
        y: Number(viewport?.y ?? DEFAULT_VIEWPORT.y),
        zoom: Number(viewport?.zoom ?? DEFAULT_VIEWPORT.zoom),
    };
}

/** L'adresse d'un média, dans le format publié (`output_file.url`) ou ancien (`url`). */
function mediaUrl(resource) {
    return resource?.output_file?.url || resource?.url || '';
}

export function getNodeMedia(data = {}) {
    const video = data.video?.output_file ? data.video : (data.output?.type === 'video' ? data.output : null);
    const videoUrl = mediaUrl(video) || data.videoUrl || '';

    if (videoUrl) {
        return {
            poster: video?.cover_image?.url || video?.poster || data.output?.poster || '',
            type: 'video',
            url: videoUrl,
        };
    }

    const url = data.imageUrl
        || mediaUrl(data.image)
        || (data.output?.type === 'image' ? mediaUrl(data.output) : '')
        || data.output?.imageUrl
        || '';

    return url ? { type: 'image', url } : null;
}

export function normalizeReviewComments(comments) {
    if (!Array.isArray(comments)) {
        return [];
    }

    return comments
        .map((comment, index) => {
            const body = String(comment?.body || comment?.comment || '').trim();

            if (!body) {
                return null;
            }

            return {
                author: String(comment?.author || 'Relecteur').trim().slice(0, 80) || 'Relecteur',
                body: body.slice(0, 240),
                id: String(comment?.id || `review-${index}`),
            };
        })
        .filter(Boolean)
        .slice(-50);
}
