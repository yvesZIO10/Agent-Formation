import { drawing } from './drawing.mjs';
import { landscape, sketch, panels, poster, shapes } from './illustration.mjs';
import { model, mechanism, flow, scope, monitor, route } from './technical.mjs';
import { film, pixels, montage } from './cinema.mjs';

// An original, silent study of the movement. It is never stored as a workspace film.
// Stable variants, independent of the currently filtered list and its sort order.
export const samples = new Map();
function register(draw, description, slugs) {
    slugs.split(' ').forEach((slug, variant) => {
        samples.set(slug, { slug, variant, family: draw.name, draw, description });
    });
}

register(model, 'Une miniature se construit étage par étage, en perspective isométrique.',
    'brick-toy memphis-diorama lowpoly-island paper-popup tilt-shift crayon-world glass-product isometric-picture-book');
register(landscape, 'Des plans de paysage se dévoilent à des vitesses différentes.',
    'gilded-illumination ink-wash paper-lantern papercut-red shadow-puppet ukiyoe stained-glass');
register(landscape, 'Les touches de matière se superposent à mesure que la lumière monte.',
    'crayon-book watercolor urban-sketch colored-pencil impasto');
register(sketch, 'Le trait construit le dessin sous vos yeux, puis souligne un détail.',
    'stick-explainer ipad-sketch one-line marker-paper sketchnote whiteboard chalkboard');
register(panels, 'Le mouvement passe d’une case à l’autre avec des accents dessinés.',
    'cel-anime-80s rubber-hose midcentury-toon manga-panels comic-history scifi-toon');
register(route, 'Les tracés se rejoignent et les points clés apparaissent en séquence.',
    'map-explainer data-physical white-model transit-map dataviz pip-simulation');
register(monitor, 'Le pointeur active un élément et les données se mettent à jour.',
    'living-screencast spreadsheet hologram-hud dark-keynote desktop-flythrough one-bit-dither');
register(shapes, 'La composition se construit au rythme des formes et des lettres.',
    'art-deco bauhaus-shapes spy-titles swiss-motion pictogram-motion silhouette-rhythm text-flash-cuts flat-space-explainer');
register(poster, 'L’affiche se compose par passages successifs de motifs et de couleurs.',
    'silkscreen-poster vintage-collage halftone-dossier woodcut engraving risograph printed-long-take pop-art');
register(scope, 'Un balayage révèle des motifs et isole une zone à examiner.',
    'satellite-briefing thermal-camera dark-documentary security-xray lidar-survey microscope archive-lighttable briefing-board');
register(pixels, 'Un parcours se dévoile par étapes et les repères s’allument au passage.',
    'game-show microgame hd-2d pixel-rpg');
register(flow, 'Des impulsions parcourent les lignes et modifient leur intensité.',
    'circuit-board flow-field oscilloscope-math firefly-pointillism neon-tubes');
register(montage, 'Le cadrage se resserre et les repères apparaissent au fil des plans.',
    'caption-news newsreel countdown visual-investigation news-package kino-montage telestrator city-symphony');
register(film, 'Le défilement des plans joue sur le contraste et la texture de l’image.',
    'double-exposure silent-film scratch-film ascii-crt backrooms');
register(mechanism, 'Un mécanisme se déploie puis tourne, guidé par les traits de construction.',
    'hardcore-info iso-infographic precise-mechanism instruction-manual blueprint assembly-line-diagram pen-plotter teardown');

export function sampleFor(slug, base) {
    return samples.get(slug) || samples.get(base) || samples.get('swiss-motion');
}

export function drawSample(ctx, sample, fraction, palette) {
    ctx.save();
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    const pen = drawing(ctx);
    pen.box(0, 0, 640, 360, palette.paper);
    sample.draw(pen, palette, fraction, sample.variant, sample.slug);
    ctx.restore();
}
