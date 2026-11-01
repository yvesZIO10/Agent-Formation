import { describe, expect, it } from 'vitest';
import {
    CINEMA_GROUPS,
    cinemaBindings,
    composeCinemaPrompt,
    parseCinemaPrompt,
} from '../../resources/assets/js/app/studio-cinema.js';

const palette = CINEMA_GROUPS.find(g => g.key === 'palette');

/** Un faux compte : GET rend les palettes, PUT les remplace (comme Preferences). */
function fakeApi(stored = []) {
    const api = {
        stored,
        options: [],
        fail: null,
        async get(_url, _params, options) {
            api.options.push(options);
            return { json: async () => ({ preferences: { color_palettes: api.stored } }) };
        },
        async put(_url, body, options) {
            api.options.push(options);
            if (api.fail) throw api.fail;
            api.stored = body.preferences.color_palettes.slice(0, 24);
            return { json: async () => ({ preferences: { color_palettes: api.stored } }) };
        },
    };
    return api;
}

describe('palettes de l’utilisateur', () => {
    it('reçoit les palettes avec la page et les place après Auto dans la grille', () => {
        const scope = cinemaBindings(fakeApi(), [{ id: 'dakar', name: 'Dakar', colors: ['#F4F2F0'] }]);

        const values = scope.cinemaGridOptions(palette).map(o => o.value);
        expect(values.slice(0, 3)).toEqual(['', 'custom:dakar', palette.options[1].value]);
    });

    it('enregistre une nouvelle palette, la choisit et l’écrit en hexadécimal dans l’invite', async () => {
        const api = fakeApi();
        const scope = cinemaBindings(api);
        scope.cinema.on = true;

        scope.cinemaPaletteNew();
        scope.paletteEditor.colors = ['#F4F2F0', '#776C50'];
        scope.paletteEditor.name = '  Crépuscule  ';
        await scope.cinemaPaletteSave();

        expect(api.stored).toHaveLength(1);
        expect(api.stored[0]).toMatchObject({ name: 'Crépuscule', colors: ['#F4F2F0', '#776C50'] });
        expect(scope.paletteEditor).toBe(null);
        expect(scope.cinema.palette).toBe('custom:' + api.stored[0].id);
        expect(scope.cinemaPrompt('Une rue')).toBe('Une rue. Cinematic: colour palette limited to #F4F2F0, #776C50.');
        expect(scope.cinemaChoices().map(c => c.option.label)).toEqual(['Crépuscule']);
    });

    it('modifie une palette sans en créer une autre, puis la supprime', async () => {
        const initial = [{ id: 'a', name: 'A', colors: ['#000000'] }, { id: 'b', name: 'B', colors: ['#FFFFFF'] }];
        const api = fakeApi(initial);
        const scope = cinemaBindings(api, initial);

        scope.cinemaPaletteEdit(scope.cinemaPalettes[0]);
        scope.cinemaPaletteHex(0, 'ff0000');
        await scope.cinemaPaletteSave();
        expect(api.stored.map(p => [p.id, p.colors[0]])).toEqual([['a', '#FF0000'], ['b', '#FFFFFF']]);
        expect(scope.cinema.palette).toBe('custom:a');

        scope.cinemaPaletteEdit(scope.cinemaPalettes[0]);
        await scope.cinemaPaletteDelete();
        expect(api.stored.map(p => p.id)).toEqual(['b']);
        // La palette supprimée ne reste pas choisie.
        expect(scope.cinema.palette).toBe('');
    });

    it('n’écrase pas une palette créée depuis un autre appareil', async () => {
        const api = fakeApi([{ id: 'a', name: 'A', colors: ['#000000'] }]);
        const scope = cinemaBindings(api, [...api.stored]);

        // Entre-temps, le téléphone en a ajouté une.
        api.stored = [{ id: 'phone', name: 'Téléphone', colors: ['#111111'] }, ...api.stored];

        scope.cinemaPaletteNew();
        scope.paletteEditor.colors = ['#222222'];
        await scope.cinemaPaletteSave();

        expect(api.stored.map(p => p.id).slice(1)).toEqual(['phone', 'a']);
        expect(scope.cinemaPalettes).toHaveLength(3);
    });

    it('refuse une 25e palette au lieu de laisser le serveur effacer la plus ancienne', async () => {
        const full = Array.from({ length: 24 }, (_, i) => ({ id: `p${i}`, name: `P${i}`, colors: ['#000000'] }));
        const api = fakeApi(full);
        const scope = cinemaBindings(api, full);
        expect(scope.cinemaPalettesFull()).toBe(true);

        scope.cinemaPaletteNew();
        scope.paletteEditor.colors = ['#123456'];
        await scope.cinemaPaletteSave();

        expect(scope.paletteEditor.error).toMatch(/24 palettes/);
        expect(api.stored.map(p => p.id)).toEqual(full.map(p => p.id));
    });

    it('affiche l’erreur du serveur dans l’éditeur sans fermer le modal', async () => {
        const api = fakeApi();
        api.fail = Object.assign(new Error('Conflit de version, réessayez.'), { response: { status: 409 } });
        const scope = cinemaBindings(api);

        scope.cinemaPaletteNew();
        scope.paletteEditor.colors = ['#123456'];
        await scope.cinemaPaletteSave();

        expect(scope.paletteEditor.error).toBe('Conflit de version, réessayez.');
        expect(scope.paletteEditor.saving).toBe(false);
        expect(scope.cinema.palette).toBe('');
        // Chaque appel désactive le toast + fermeture de modal de api.js.
        expect(api.options.every(o => o?.errorHandler === false)).toBe(true);
    });

    it('ne crie pas victoire si le serveur n’a pas gardé la palette', async () => {
        const api = fakeApi();
        api.put = async () => ({ json: async () => ({ preferences: { color_palettes: [] } }) });
        const scope = cinemaBindings(api);

        scope.cinemaPaletteNew();
        scope.paletteEditor.colors = ['#123456'];
        await scope.cinemaPaletteSave();

        expect(scope.paletteEditor.error).toBeTruthy();
        expect(scope.cinema.palette).toBe('');
    });

    it('fait tourner une harmonie d’un bloc sur la roue', () => {
        const scope = cinemaBindings(fakeApi());
        scope.cinemaPaletteNew();
        scope.paletteEditor.mode = 'wheel';
        scope.paletteEditor.colors = ['#FF0000'];

        scope.cinemaPaletteHarmony('complementary');
        expect(scope.paletteEditor.colors).toEqual(['#FF0000', '#00FFFF']);

        // La poignée complémentaire amenée en haut (rouge) : la principale passe au cyan.
        scope.cinemaWheelMove(1, { x: 0.5, y: 0 });
        expect(scope.paletteEditor.colors).toEqual(['#00FFFF', '#FF0000']);
    });

    it('ajoute, retire et borne les nuances ; ignore un hexadécimal incomplet', () => {
        const scope = cinemaBindings(fakeApi());
        scope.cinemaPaletteNew();
        scope.paletteEditor.mode = 'wheel';

        for (let i = 0; i < 15; i++) scope.cinemaPaletteAdd();
        expect(scope.paletteEditor.colors).toHaveLength(12);

        scope.cinemaPaletteRemove(0);
        expect(scope.paletteEditor.colors).toHaveLength(11);

        const before = scope.paletteEditor.colors[0];
        scope.cinemaPaletteHex(0, '#12');
        expect(scope.paletteEditor.colors[0]).toBe(before);
    });
});

describe('Remix : la phrase cinéma redevient des réglages', () => {
    it('relit exactement chaque option de chaque réglage', () => {
        for (const group of CINEMA_GROUPS) {
            for (const option of group.options.slice(1)) {
                const parsed = parseCinemaPrompt(composeCinemaPrompt('Une rue', { [group.key]: option.value }));
                expect(parsed, `${group.key}/${option.value}`).toEqual({ base: 'Une rue', choices: { [group.key]: option.value } });
            }
        }
    });

    it('relit une combinaison, plan le plus long d’abord et palette personnelle comprise', () => {
        const choices = { camera: 'dolly', shot: 'extreme', aperture: '2.8', light: 'neon', palette: 'custom:x', paletteColors: ['#8CD841', '#418CD8'] };
        const parsed = parseCinemaPrompt(composeCinemaPrompt('Une femme au marché.', choices));

        expect(parsed.base).toBe('Une femme au marché');
        expect(parsed.choices).toEqual({ camera: 'dolly', shot: 'extreme', aperture: '2.8', light: 'neon', palette: 'custom:', paletteColors: ['#8CD841', '#418CD8'] });
    });

    it('laisse tranquille un prompt qui n’est pas le nôtre', () => {
        expect(parseCinemaPrompt('Une rue la nuit')).toBe(null);
        expect(parseCinemaPrompt('Une rue. Cinematic: mon propre texte.')).toBe(null);
        expect(parseCinemaPrompt('')).toBe(null);
    });

    it('Remix : consigne rendue sans la phrase, réglages remis, rien en double', () => {
        const scope = cinemaBindings(fakeApi(), [{ id: 'mine', name: 'Mienne', colors: ['#8CD841', '#418CD8'] }]);
        const sent = composeCinemaPrompt('Une rue', { look: 'noir', palette: 'custom:mine', paletteColors: ['#8CD841', '#418CD8'] });

        const prompt = scope.cinemaRestoreFromPrompt(sent);

        expect(prompt).toBe('Une rue');
        expect(scope.cinema).toMatchObject({ on: true, look: 'noir', palette: 'custom:mine', paletteName: 'Mienne' });
        // Renvoyé tel quel : la même invite, une seule fois.
        expect(scope.cinemaPrompt(prompt)).toBe(sent);
    });

    it('Remix d’un prompt sans phrase cinéma : rendu tel quel, réglages intacts', () => {
        const scope = cinemaBindings(fakeApi());
        scope.cinema.look = 'noir';

        expect(scope.cinemaRestoreFromPrompt('Une rue')).toBe('Une rue');
        expect(scope.cinema.look).toBe('noir');
    });
});
