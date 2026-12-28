// Offline UI regression suite. All API data in this process is synthetic.
import assert from 'node:assert/strict';
import { readFileSync, mkdirSync } from 'node:fs';
import path from 'node:path';
import { chromium } from '@playwright/test';
import { startServer } from './visual-design-system.mjs';
import { buildCourseDetail, CONVERSATION_DETAIL, PATHS } from './app-fixtures.mjs';

const styles = JSON.parse(readFileSync(new URL('../../resources/styles/film_styles.json', import.meta.url)));
const out = process.env.ATLAS_SCREENSHOTS;
if (out) mkdirSync(out, { recursive: true });
const { server, baseUrl } = await startServer();
const errors = [];
let browser;

async function openPage(mode, mobile = false) {
    const page = await browser.newPage({
        viewport: mobile ? { width: 390, height: 844 } : { width: 1320, height: 930 },
        reducedMotion: mobile ? 'reduce' : 'no-preference',
    });
    page.setDefaultTimeout(10000);
    page.on('pageerror', err => errors.push(err.message));
    await page.addInitScript(theme => {
        localStorage.setItem('mode_preference', theme);
        const view = location.pathname.includes('/learn/') ? 'learner' : 'company';
        localStorage.setItem('demobox.view', view);
        document.cookie = 'demobox_view=' + view + '; path=/; SameSite=Lax';
    }, mode);
    await page.route('**/style-references*', r => r.fulfill({ json: {
        film_styles: styles,
        company_film_styles: [{ slug: 'custom-atlas', base: 'ink-wash', name: 'Atlas lavis' }],
        film_previews: { 'custom-atlas': '/unavailable.mp4' },
        film_estimates: [{ seconds: 15, standard: 412, advanced: 1375 }],
    } }));
    await page.route('**/unavailable.mp4', r => r.fulfill({ status: 404, body: '' }));
    return page;
}

async function assemble(mode, mobile) {
    const page = await openPage(mode, mobile);
    const id = 'atlas-proposal-' + mode;
    const root = '**/conversations/' + id;
    const detail = { ...structuredClone(CONVERSATION_DETAIL), id, last_event: 2 };
    detail.messages[0].text = 'Prépare la consigne de rangement des lanternes du festival.';
    detail.messages[1].text = 'Le tutoriel sur les lanternes est prêt. Ouvrez-le ou assemblez le programme.';
    const video = { id, title: 'Trier les lanternes', status: 'ready', is_ingested: true };
    const job = { id: id + '-analysis', mode: 'training', status: 'completed', asset_id: video.id, quiz_count: mobile ? 0 : 1 };
    const label = mobile ? 'Assembler la formation' : 'Assembler la formation avec le quiz';
    const card = {
        tool_call_id: 'build-atlas', tool_use_id: 'auto_atlas', message_id: 'atlas-proposal',
        name: 'build_course', status: 'pending', confirm: true, input: {
            video_job_id: job.id, title: video.title, sections: [{ title: 'À l’atelier', lessons: [
                { type: 'tutorial', title: video.title, request_id: id },
                ...(!mobile ? [{ type: 'quiz', title: 'Vérifier ses acquis' }] : []),
            ] }],
        },
    };
    let sent = null;
    let clicks = 0;
    await page.route(root, r => r.fulfill({ json: detail }));
    await page.route(root + '/request', r => r.fulfill({ json: { data: {
        id, prompt: video.title, version: 1, software: 'ingested_video', status: 'completed', video,
    } } }));
    await page.route('**/media/' + id, r => r.fulfill({ json: { data: { ...video, chapters: [], montage_version: 1 } } }));
    await page.route('**/api/workspaces/ws-1/library', r => r.fulfill({ json: { data: [{request_id: id, title: video.title}] } }));
    await page.route(root + '/video-jobs', r => r.fulfill({ json: { data: [job] } }));
    await page.route(root + '/messages', r => {
        sent = r.request().postDataJSON();
        return r.fulfill({ status: 202, json: { message_id: 'atlas-click', after: 2 } });
    });
    await page.route(root + '/events?*', r => r.fulfill({
        contentType: 'text/event-stream',
        body: [
            ['user-message', {message_id: 'atlas-click', text: label}],
            ['message', {message_id: 'atlas-proposal', text: 'Le tutoriel est prêt à être assemblé.'}],
            ['note', {message_id: 'atlas-background', text: 'Les images sont disponibles.'}],
            ['confirmation', card],
            ['finish', {status: 'waiting'}],
        ].map(([name, data], index) => 'id: ' + (index + 3) + '\nevent: ' + name + '\ndata: ' + JSON.stringify(data) + '\n\n').join(''),
    }));
    await page.route(root + '/tool-calls/build-atlas', r => {
        clicks++;
        const result = {url: '/app/courses/atlas-result', course:{title:video.title, status:'draft'}};
        return r.fulfill({ status: 202, json: { after: 7, answering: false, tool_call: {...card, status:'done', result} } });
    });
    try {
        await page.goto(baseUrl + '/app/chat/' + id);
        const shortcut = page.getByRole('button', {name:label, exact:true});
        const close = page.getByTestId('canvas').getByRole('button', {name:'Fermer le canevas', exact:true});
        if (mobile) await close.click();
        await shortcut.click();
        const confirm = page.getByRole('button', {name:'Confirmer', exact:true});
        await confirm.waitFor();
        assert.deepEqual(sent, {course_from_video: job.id});
        assert.equal(clicks, 0);
        assert.equal(await confirm.count(), 1);
        const owner = page.getByTestId('assistant-message').filter({has: confirm});
        assert.ok((await owner.innerText()).includes('Le tutoriel est prêt à être assemblé.'));
        if (out) await page.screenshot({path:path.join(out,'proposal-' + mode + '.png')});
        await confirm.click();
        const link = page.getByRole('link', {name:'Ouvrir la formation'});
        await link.waitFor();
        assert.equal(await link.getAttribute('href'), '/app/courses/atlas-result');
        assert.equal(clicks, 1);
        assert.equal(await shortcut.count(), 0);
        console.log('Direct draft without reload', mode, job.quiz_count, 'quiz, one confirmation');
    } catch (error) {
        console.error((await page.locator('body').innerText()).slice(-650), errors.slice(-3));
        throw error;
    } finally {
        await page.close();
    }
}

async function study(mode, mobile) {
    const page = await openPage(mode, mobile);
    await page.goto(baseUrl + '/app/inspiration');
    const preview = slug => page.getByTestId('film-preview-' + slug);
    const dialog = page.getByRole('dialog');
    const button = name => dialog.getByRole('button', { name, exact: true });
    const range = dialog.getByRole('slider');
    const canvas = dialog.getByTestId('film-motion-study');
    const noOverflow = async () => assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1
        && el.querySelector('canvas').getBoundingClientRect().right <= innerWidth));
    await preview('ink-wash').waitFor();
    assert.equal(await page.locator('[data-testid^="film-preview-"]').count(), styles.length + 1);
    assert.equal(await page.locator('html').getAttribute('data-theme'), mode);
    await preview('ink-wash').click();
    await canvas.waitFor();
    await page.waitForFunction(() => document.querySelector('[role=dialog] input[type=range]')?.disabled === false);
    if (mobile) {
        assert.equal(await range.inputValue(), '2500');
        await button('Lire').click();
    }
    await page.waitForFunction(n => document.querySelector('[role=dialog] input[type=range]').valueAsNumber > n, mobile ? 2650 : 150);
    await button('Pause').click();
    const paused = await range.inputValue();
    await noOverflow();
    await page.evaluate(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(() => r()))));
    assert.equal(await range.inputValue(), paused);
    if (out) await dialog.screenshot({ path: path.join(out, 'galerie-' + mode + '.png') });
    await range.press('End');
    await button('Rejouer').click();
    await button('Pause').waitFor();
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });
    assert.ok(await preview('ink-wash').evaluate(el => document.activeElement === el));
    await preview('custom-atlas').click();
    await dialog.getByText(/L’extrait est indisponible/).waitFor();
    await canvas.waitFor();
    await button('Fermer l’animation').click();
    assert.equal(await page.locator('video').count(), 0);
    console.log('Animation, lecture, pause, fin, retour, extrait indisponible', mode, mobile ? '390px' : '1320px');
    if (!mobile && process.env.ATLAS_ALL_STYLES) {
        // Check each real poster and opening animation on the built gallery, no network providers.
        const examples = [];
        await page.emulateMedia({ reducedMotion: 'reduce' });
        for (const s of styles) {
            await preview(s.slug).click();
            await button('Lire').waitFor();
            await page.waitForFunction(() => !document.querySelector('[role=dialog] input[type=range]').disabled);
            const score = await canvas.evaluate(el => {
                const tile = document.createElement('canvas');
                tile.width = 96;
                tile.height = 54;
                const ctx = tile.getContext('2d');
                ctx.drawImage(el, 0, 0, 96, 54);
                const pixels = ctx.getImageData(0, 0, 96, 54).data;
                const colors = new Set();
                for (let i = 0; i < pixels.length; i += 4) colors.add(pixels[i] * 65536 + pixels[i + 1] * 256 + pixels[i + 2]);
                return colors.size;
            });
            assert.ok(score > 6, 'Almost empty: ' + s.slug);
            if (out && (!examples.includes(s.category) || ['blueprint', 'ink-wash', 'transit-map', 'chalkboard', 'risograph'].includes(s.slug))) {
                await canvas.screenshot({ path: path.join(out, s.slug + '.png') });
                examples.push(s.category);
            }
            await button('Fermer l’animation').click();
        }
        console.log(styles.length, 'animations ouvertes et mesurées dans Chromium');
    }
    await page.close();
}

async function coursePreview(mode, mobile) {
    const page = await openPage(mode, mobile);
    const course = buildCourseDetail('atlas');
    const id = 'atlas-' + mode;
    const stamp = 'Accueillir au vestiaire ' + mode;
    const sheet = { id: 'note', type: 'text', title: 'Points clés', body: '# Points clés — ' + stamp + '\n\n## Avant la remise\n\nComparer les deux numéros.' };
    const quiz = { id: 'quiz', title: 'Quiz', type: 'quiz', duration_ms: 0 };
    const data = { ...course, id, title: stamp, status: 'draft', lessons_count: 2, sections: [
        {id: 'at', title: 'Contrôles à effectuer', lessons: [sheet, quiz]},
    ] };
    await page.route('**/api/workspaces/ws-1/courses/' + id, r => r.fulfill({json: {data}}));
    await page.route('**/api/workspaces/ws-1/courses/' + id + '/lessons/quiz/quiz', r => r.fulfill({json: {data: {
        attempts_max: 1, pass_percent: 80, questions: [{id: 'q', type: 'single', prompt: 'Les numéros correspondent-ils ?', choices: ['Oui', 'Non'], answers: [0]}],
    }}}));
    await page.goto(baseUrl + '/app/courses/' + id);
    const link = page.getByTestId('course-learner-preview');
    await link.waitFor({timeout:6000}).catch(async error => {
        console.error(page.url(), errors.slice(-3), (await page.locator('body').innerText()).slice(-425));
        throw error;
    });
    if (out) await page.screenshot({path: path.join(out, 'edition-' + mode + '.png')});
    const programme = page.getByTestId('programme');
    const offScreen = await programme.evaluate(el => [...el.querySelectorAll('button, input')].filter(control => {
        const rect = control.getBoundingClientRect();
        return rect.right > document.documentElement.clientWidth + 1 || rect.left < -1;
    }).map(control => control.getAttribute('aria-label') || control.innerText));
    assert.deepEqual(offScreen, [], 'All editing actions must be visible on a small screen');
    await link.click();
    await page.getByTestId('course-preview').waitFor();
    await page.getByRole('button', {name: /^1 Points clés/}).click();
    const preview = page.getByTestId('lesson-preview');
    await preview.getByText('Comparer les deux numéros.').waitFor();
    assert.equal(await preview.locator('h1').count(), 1);
    await preview.getByRole('heading', {name:stamp,exact:true}).waitFor();
    const quizLink = preview.getByRole('button', {name:'2 Quiz', exact:true});
    await quizLink.click();
    await preview.getByText('1 question', {exact:true}).waitFor();
    await preview.getByText(/1 tentative/).waitFor();
    assert.equal(await page.getByText('1 questions', {exact:true}).count(), 0);
    if (out) await page.screenshot({path: path.join(out,'quiz-' + mode + '.png')});
    console.log('Aperçu, fiche et question au singulier', mode, mobile ? '390px' : '1320px');
    await page.close();
}

async function learner(mode, mobile) {
    const page = await openPage(mode, mobile);
    const pathData = {
        ...PATHS[0], title: 'Atlas · Orientation', pinned: true, version_number: 2, unavailable_count: 1,
        courses_count: 3, courses_done: 1, started: true, completed: false,
        courses: PATHS[0].courses.map((c, i) => ({
            ...c, title: i ? 'Remettre le manteau' : 'Vérifier le reçu', position: i ? 3 : 1,
            completed: !i, enrolled: !i, locked: !!i, enrolled_version: 'v1.0',
        })),
    };
    await page.route('**/catalogue/paths/path-1', r => r.fulfill({ json: { data: pathData } }));
    await page.goto(baseUrl + '/app/learn/paths/path-1');
    const view = page.getByTestId('learn-path');
    await view.getByText('Inscription en version 2').waitFor();
    await view.getByText(/1 sur 3/).waitFor();
    await view.getByText(/progression est conservée/).waitFor();
    assert.equal(await view.locator('ol a').count(), 1);
    assert.equal(await view.locator('ol [aria-disabled="true"]').count(), 1);
    assert.ok(await view.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
    if (out) await view.screenshot({path: path.join(out, 'inscrit-' + mode + '.png')});
    console.log('Progression et prérequis', mode, mobile ? '390px' : '1320px');
    await page.close();
}

try {
    browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || (process.platform === 'win32'
        ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined) });
    for (const [mode, mobile] of [['dark', true], ['light', false]]) {
        await assemble(mode, mobile);
        await coursePreview(mode, mobile);
        if (process.env.ATLAS_COURSE_ONLY) continue;
        await learner(mode, mobile);
        await study(mode, mobile);
    }
    assert.deepEqual(errors, []);
} finally {
    await browser?.close();
    server.close();
}
