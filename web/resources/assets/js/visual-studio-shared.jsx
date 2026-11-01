'use strict';

import React, { memo, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Background, Controls, Handle, Position, ReactFlow } from '@xyflow/react';
import { getNodeMedia, normalizeReviewComments, normalizeSharedFlow } from './visual-studio-shared/flow.js';

const VS_LOCALE = document.documentElement.lang?.startsWith('fr') ? 'fr' : 'en';
const VS_STRINGS = {
    fr: {
        title: 'Canva partagé', readOnly: 'Lecture seule', reading: 'Lecture', flow: 'Flux',
        help: 'Consultez les contenus ci-dessous ou explorez leurs connexions dans la vue Flux.',
        flowHelp: 'Déplacez le canevas pour explorer le flux. Utilisez les commandes pour zoomer.',
        nodeSingular: 'nœud', nodes: 'nœuds', linkSingular: 'lien', links: 'liens', json: 'Exporter le JSON', search: 'Rechercher un contenu',
        empty: 'Ce canva ne contient pas encore de contenu.', noMatch: 'Aucun contenu ne correspond à votre recherche.',
        comments: 'Commentaires', openMedia: 'Voir le média en grand', newTab: 'nouvel onglet',
        node: 'Nœud', zoomIn: 'Zoom avant', zoomOut: 'Zoom arrière', fit: 'Vue d’ensemble',
        roles: { prompt: 'Invite', imageInput: 'Image source', videoInput: 'Vidéo source', referenceImage: 'Image de référence', maskInput: 'Masque', endFrame: 'Image de fin', characterConsistency: 'Personnage', stylePreset: 'Style préréglé', colorPalette: 'Palette de couleurs', imageGeneration: 'Génération d’image', imageEdit: 'Édition par instruction', removeBackground: 'Suppression de fond', backgroundReplace: 'Remplacement de fond', videoGeneration: 'Génération vidéo', audioGeneration: 'Génération audio', upscale: 'Amélioration', batchVariants: 'Variantes groupées', modelCompare: 'Comparaison de modèles', motionPrompt: 'Direction de mouvement', cameraControl: 'Contrôle caméra', finalOutput: 'Sortie finale', groupFrame: 'Cadre de groupe' },
        statuses: { cancelled: 'Annulé', complete: 'Terminé', failed: 'Échec', idle: 'En attente', queued: 'En attente', running: 'En cours', approved: 'Approuvé', needs_work: 'À retravailler', changes_requested: 'Modifications demandées' },
    },
    en: {
        title: 'Shared canvas', readOnly: 'Read-only', reading: 'Reading', flow: 'Flow',
        help: 'Read the content below or explore its connections in Flow view.',
        flowHelp: 'Pan to explore the flow. Use the controls to zoom.',
        nodeSingular: 'node', nodes: 'nodes', linkSingular: 'link', links: 'links', json: 'Export JSON', search: 'Search content',
        empty: 'This canvas has no content yet.', noMatch: 'No content matches your search.',
        comments: 'Comments', openMedia: 'View full-size media', newTab: 'new tab',
        node: 'Node', zoomIn: 'Zoom in', zoomOut: 'Zoom out', fit: 'Fit view',
        roles: { prompt: 'Prompt', imageInput: 'Image source', videoInput: 'Video source', referenceImage: 'Reference image', maskInput: 'Mask', endFrame: 'End frame', characterConsistency: 'Character', stylePreset: 'Style preset', colorPalette: 'Color palette', imageGeneration: 'Image generation', imageEdit: 'Image editing', removeBackground: 'Remove background', backgroundReplace: 'Replace background', videoGeneration: 'Video generation', audioGeneration: 'Audio generation', upscale: 'Upscale', batchVariants: 'Batch variants', modelCompare: 'Model comparison', motionPrompt: 'Motion prompt', cameraControl: 'Camera control', finalOutput: 'Final output', groupFrame: 'Group frame' },
        statuses: { cancelled: 'Cancelled', complete: 'Complete', failed: 'Failed', idle: 'Idle', queued: 'Queued', running: 'Running', approved: 'Approved', needs_work: 'Needs work', changes_requested: 'Changes requested' },
    },
};
const S = VS_STRINGS[VS_LOCALE];
const NODE_TYPES = { sharedNode: memo(SharedNode) };

function SharedVisualStudioViewer({ project }) {
    const flow = useMemo(() => normalizeSharedFlow(project?.flow), [project?.flow]);
    const [view, setView] = useState('reading');
    const [query, setQuery] = useState('');
    const needle = query.trim().toLocaleLowerCase();
    const visibleNodes = flow.nodes.filter(({ data }) => (
        [data.title, S.roles[data.role], getNodeText(data)].join(' ').toLocaleLowerCase().includes(needle)
    ));

    return (
        <div className="avs-shared">
            <header className="avs-shared-header">
                <div className="avs-shared-title">
                    <span>Canva</span>
                    <h1>{project?.title || S.title}</h1>
                    <p>{flow.nodes.length} {flow.nodes.length === 1 ? S.nodeSingular : S.nodes} · {flow.edges.length} {flow.edges.length === 1 ? S.linkSingular : S.links}</p>
                </div>
                <div className="avs-shared-actions">
                    <span className="badge"><i className="ti ti-eye" aria-hidden="true" />{S.readOnly}</span>
                    <a className="button button-outline button-sm" href={getSnapshotUrl()} target="_blank" rel="noopener noreferrer">{S.json}</a>
                </div>
            </header>
            <div className="avs-shared-toolbar">
                <div className="tabs" role="tablist" aria-label={S.title}>
                    {['reading', 'flow'].map((key) => (
                        <button key={key} type="button" role="tab" id={`shared-tab-${key}`} aria-selected={view === key} aria-controls={`shared-${key}`} className={view === key ? 'active' : ''} onClick={() => setView(key)}>{S[key]}</button>
                    ))}
                </div>
                <p>{view === 'reading' ? S.help : S.flowHelp}</p>
                {view === 'reading' && flow.nodes.length > 0 && <input className="input" type="search" aria-label={S.search} placeholder={S.search} value={query} onChange={(event) => setQuery(event.target.value)} />}
            </div>
            {!flow.nodes.length ? <p className="avs-shared-empty">{S.empty}</p> : view === 'reading' ? (
                <section id="shared-reading" role="tabpanel" aria-labelledby="shared-tab-reading" className="avs-shared-reading">
                    {visibleNodes.map((node) => <SharedNode key={node.id} data={node.data} reading />)}
                    {!visibleNodes.length && <p className="avs-shared-empty" role="status">{S.noMatch}</p>}
                </section>
            ) : (
                <section id="shared-flow" role="tabpanel" aria-labelledby="shared-tab-flow" className="avs-shared-canvas">
                    <ReactFlow nodes={flow.nodes} edges={flow.edges} nodeTypes={NODE_TYPES} defaultViewport={flow.viewport} fitView fitViewOptions={{ padding: 0.18 }} minZoom={0.1} maxZoom={1.8} nodesDraggable={false} nodesConnectable={false} elementsSelectable={false} panOnScroll proOptions={{ hideAttribution: true }} ariaLabelConfig={{ 'controls.zoomIn.ariaLabel': S.zoomIn, 'controls.zoomOut.ariaLabel': S.zoomOut, 'controls.fitView.ariaLabel': S.fit }}>
                        <Background gap={28} size={1} />
                        <Controls showInteractive={false} />
                    </ReactFlow>
                </section>
            )}
        </div>
    );
}

function SharedNode({ data, reading = false }) {
    const label = S.roles[data?.role] || S.node;
    const media = getNodeMedia(data);
    const text = getNodeText(data);
    const comments = normalizeReviewComments(data?.reviewComments);
    return (
        <article className="avs-shared-node" data-reading={reading}>
            {!reading && <Handle type="target" position={Position.Left} isConnectable={false} />}
            <header className="avs-shared-node-head">
                <h2>{data?.title || label}</h2>
                {data?.title !== label && <span className="badge">{label}</span>}
            </header>
            <div className="avs-shared-node-body">
                {media && <div className="avs-shared-media nodrag nowheel">
                    {media.type === 'video' ? <video src={media.url} poster={media.poster || undefined} controls preload="metadata" /> : <img src={media.url} alt={data?.title || label} loading="lazy" />}
                </div>}
                {reading && media && <a className="button button-outline button-sm" href={media.url} target="_blank" rel="noopener noreferrer">{S.openMedia}<span className="sr-only"> ({S.newTab})</span></a>}
                {text && <p className="avs-shared-text">{text}</p>}
                <div className="avs-shared-meta">
                    {[S.statuses[data?.status], data?.ratio || data?.aspectRatio, data?.duration ? `${data.duration} s` : null, S.statuses[data?.reviewStatus]].filter(Boolean).map((value, index) => <span className="badge" key={index}>{value}</span>)}
                </div>
                {comments.length > 0 && <details className="avs-shared-comments" open={reading || undefined}>
                    <summary>{S.comments} ({comments.length})</summary>
                    {comments.map((comment) => <blockquote key={comment.id}><strong>{comment.author}</strong><p>{comment.body}</p></blockquote>)}
                </details>}
            </div>
            {!reading && <Handle type="source" position={Position.Right} isConnectable={false} />}
        </article>
    );
}

function getNodeText(data = {}) {
    return data.prompt || data.description || data.decisionNote || data.outputName || data.sourceImageTitle || data.reviewNote || '';
}
function getSnapshotUrl() {
    return document.getElementById('visual-studio-shared-root')?.dataset.snapshotUrl || `${window.location.pathname}?format=json`;
}
function readProjectPayload() {
    try { return JSON.parse(document.getElementById('visual-studio-shared-project')?.textContent || 'null'); }
    catch { return null; }
}
const mount = document.getElementById('visual-studio-shared-root');
if (mount) createRoot(mount).render(<SharedVisualStudioViewer project={readProjectPayload()} />);
