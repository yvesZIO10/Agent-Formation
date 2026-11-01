import { describe, expect, it } from 'vitest';
import {
    CINEMA_GROUPS,
    CINEMA_TABS,
    cinemaBindings,
    cinemaSummary,
    composeCinemaPrompt,
} from '../../resources/assets/js/app/studio-cinema.js';

describe('mode cinéma', () => {
    it('résume la caméra comme Magnific : Standard · 50 mm · f/4', () => {
        expect(cinemaSummary({ focal: '50', aperture: '4' })).toBe('Standard · 50 mm · f/4');
    });

    it('n’écrit rien tant que tout est standard', () => {
        expect(composeCinemaPrompt('Une pirogue sur la lagune.', {})).toBe('Une pirogue sur la lagune.');
    });

    it('chaque choix enrichit la consigne sans que l’utilisateur l’écrive', () => {
        const prompt = composeCinemaPrompt('Une pirogue sur la lagune.', {
            camera: 'drone', focal: '24', aperture: '8', shot: 'wide', light: 'golden',
        });

        expect(prompt).toBe('Une pirogue sur la lagune. Cinematic: aerial drone shot, 24mm wide angle, f/8, deep focus, wide establishing shot, golden hour light.');
    });

    it('éteint, le mode ne touche pas à l’invite', () => {
        const scope = cinemaBindings();
        scope.cinema.camera = 'drone';
        expect(scope.cinemaPrompt('Pirogue')).toBe('Pirogue');
        scope.cinema.on = true;
        expect(scope.cinemaPrompt('Pirogue')).toContain('drone');
        scope.cinemaReset();
        expect(scope.cinemaPrompt('Pirogue')).toBe('Pirogue');
    });

    it('range les groupes par onglet Setup / Mouvement / Look', () => {
        expect(CINEMA_TABS.map(t => t.key)).toEqual(['setup', 'movement', 'look', 'palette', 'light']);

        const scope = cinemaBindings();
        expect(scope.cinemaTabGroups('setup').map(g => g.key)).toEqual(['lens', 'focal', 'aperture']);
        expect(scope.cinemaTabGroups('movement').map(g => g.key)).toEqual(['camera', 'shot']);
        expect(scope.cinemaTabGroups('look').map(g => g.key)).toEqual(['stock', 'look']);
        expect(scope.cinemaTabGroups('palette').map(g => g.key)).toEqual(['palette']);
        expect(scope.cinemaTabGrid('light')).toBe(true);
        expect(scope.cinemaTabGrid('setup')).toBe(false);
    });

    it('signale l’onglet touché pour la pastille verte', () => {
        const scope = cinemaBindings();
        expect(scope.cinemaTabTouched('setup')).toBe(false);

        scope.cinema.focal = '35';
        expect(scope.cinemaTabTouched('setup')).toBe(true);
        expect(scope.cinemaTabTouched('movement')).toBe(false);
        expect(scope.cinemaTabTouched('look')).toBe(false);
    });

    it('la palette et la lumière s’écrivent dans l’invite', () => {
        expect(composeCinemaPrompt('Une rue', { palette: 'wax', light: 'window' }))
            .toBe('Une rue. Cinematic: soft window light from the side, vibrant wax print colours: indigo, red, saffron and teal.');
    });

    it('chaque choix a sa vignette, sauf Auto', () => {
        const missing = CINEMA_GROUPS
            // Le défaut garde son icône, sauf en Lumière où la grille montre une photo.
            .flatMap(g => g.options.filter((o, i) => !o.image && (i > 0 || g.key === 'light')).map(o => `${g.key}/${o.value}`));

        expect(missing).toEqual([]);
    });

    it('liste les réglages retenus dans l’ordre du panneau', () => {
        const scope = cinemaBindings();
        expect(scope.cinemaChoices()).toEqual([]);

        scope.cinema.light = 'neon';
        scope.cinema.lens = 'anamorphic';
        expect(scope.cinemaChoices().map(c => `${c.group.label}: ${c.option.label}`))
            .toEqual(['Objectif: Anamorphique', 'Lumière: Néon']);
    });

    it('chaque option choisie part dans l’invite, le défaut n’ajoute rien', () => {
        for (const group of CINEMA_GROUPS) {
            group.options.forEach((option, i) => {
                const sent = composeCinemaPrompt('Base', { [group.key]: option.value });

                if (i === 0) {
                    expect(sent, `${group.key}/défaut`).toBe('Base');
                } else {
                    expect(option.prompt, `${group.key}/${option.value}`).toBeTruthy();
                    expect(sent, `${group.key}/${option.value}`).toBe(`Base. Cinematic: ${option.prompt}.`);
                }
            });
        }
    });

    it('se retire quand l’invite n’atteint pas le modèle', () => {
        const scope = cinemaBindings();
        scope.cinema.on = true;
        scope.cinema.look = 'noir';

        // Un modèle sans invite (lip sync) : le mode disparaît et n'écrit rien.
        Object.assign(scope, { activeModelConfig: () => ({ prompt: false }), isTemplateLocked: () => false, allowsExtraPrompt: () => true });
        expect(scope.cinemaAvailable()).toBe(false);
        expect(scope.cinemaPrompt('Base')).toBe('Base');

        // Un modèle verrouillé qui accepte du texte libre : le mode y passe.
        Object.assign(scope, { activeModelConfig: () => ({}), isTemplateLocked: () => true, allowsExtraPrompt: () => true });
        expect(scope.cinemaAvailable()).toBe(true);
        expect(scope.cinemaPrompt('Base')).toBe('Base. Cinematic: neo-noir, deep shadows and high contrast.');

        // Verrouillé sans texte libre : rien ne passe, le panneau se masque.
        scope.allowsExtraPrompt = () => false;
        expect(scope.cinemaAvailable()).toBe(false);
    });

    it('fait tourner le tambour : un cran par pas, arrêt aux bords', () => {
        const scope = cinemaBindings();
        const lens = scope.cinemaTabGroups('setup').find(g => g.key === 'lens');

        expect(scope.cinemaIndex(lens)).toBe(0);
        scope.cinemaStep(lens, -1);
        expect(scope.cinemaIndex(lens)).toBe(0);
        scope.cinemaStep(lens, 1);
        expect(scope.cinema.lens).toBe('anamorphic');
        expect(scope.cinemaTabTouched('setup')).toBe(true);
        // Glissé de deux crans vers le haut (slot 88 px) : suit le doigt, puis se cale.
        scope.cinemaDragStart(lens, { clientY: 300, pointerId: 1 });
        scope.cinemaDragMove(lens, { clientY: 130 });
        expect(scope.cinemaDragOffset(lens)).toBe(-170);
        scope.cinemaDragEnd(lens, 88);
        expect(scope.cinema.lens).toBe('vintage');
        expect(scope.cinemaDragOffset(lens)).toBe(null);
        // Un petit geste ne change rien ; un grand s'arrête au bord.
        scope.cinemaDragStart(lens, { clientY: 300, pointerId: 1 });
        scope.cinemaDragMove(lens, { clientY: 280 });
        scope.cinemaDragEnd(lens, 88);
        expect(scope.cinema.lens).toBe('vintage');
        scope.cinemaDragStart(lens, { clientY: 0, pointerId: 1 });
        scope.cinemaDragMove(lens, { clientY: 2000 });
        scope.cinemaDragEnd(lens, 88);
        expect(scope.cinema.lens).toBe('standard');
        scope.cinemaSelect(lens, 'prime');
        scope.cinemaSelect(lens, 'fisheye');
        scope.cinemaStep(lens, 1);
        expect(scope.cinema.lens).toBe('fisheye');
    });
});
