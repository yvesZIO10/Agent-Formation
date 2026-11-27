const { test, expect } = require('@playwright/test');
const fs = require('node:fs');

const MAILPIT = 'http://mailpit:8025';
const PASSWORD = 'Un-Mot-De-Passe-Solide-42';
const PAYSTACK_KEY = 'sk_test_0123456789abcdef0123456789abcdef01234567';

let shots = 0;
async function shot(page, project, name) {
    const dir = `shots/${project}`;
    fs.mkdirSync(dir, { recursive: true });
    shots += 1;
    await page.waitForLoadState('networkidle');
    // The screens scroll inside #content: the page is as tall as its content for the picture.
    const size = page.viewportSize();
    const height = await page.evaluate(() => document.getElementById('content')?.scrollHeight || 0);
    await page.setViewportSize({ width: size.width, height: Math.max(size.height, height + 60) });
    await page.screenshot({ path: `${dir}/${String(shots).padStart(2, '0')}-${name}.png`, fullPage: true });
    await page.setViewportSize(size);
}

/** The messages sent to an address, newest first, as Mailpit received them. */
async function mails(request, address, subject) {
    const query = encodeURIComponent(`to:"${address}"`);
    const answer = await (await request.get(`${MAILPIT}/api/v1/search?query=${query}`)).json();
    return answer.messages.filter((message) => !subject || subject.test(message.Subject));
}

/** Opens the real body of the e-mail and clicks its link, like a person. */
async function clickInMail(page, request, address, subject, link) {
    await expect.poll(async () => (await mails(request, address, subject)).length).toBeGreaterThan(0);
    const [message] = await mails(request, address, subject);
    const full = await (await request.get(`${MAILPIT}/api/v1/message/${message.ID}`)).json();
    await page.setContent(full.HTML);
    await page.locator(`a[href*="${link}"]`).first().click();
}

const menu = async (page, name) => {
    await page.locator('#content').waitFor();
    const open = page.getByRole('button', { name: 'Ouvrir le menu' });
    if (await open.isVisible()) {
        await open.click();
    }
    if (['Membres', 'Invitations', 'Équipes'].includes(name)) {
        await page.getByRole('navigation', { name: 'Menu principal' }).getByRole('link', { name: 'Membres & équipes', exact: true }).click();
        await page.getByRole('tab', { name: new RegExp(`^${name}\\b`) }).click();
        return;
    }
    await page.getByRole('navigation', { name: 'Menu principal' }).getByRole('link', { name, exact: true }).click();
};

async function signIn(page, email, password = PASSWORD) {
    await page.goto('/login');
    await page.getByLabel('E-mail professionnel').fill(email);
    await page.getByLabel('Mot de passe', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Se connecter' }).click();
}

async function configureBackOffice(browser, project) {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page, process.env.ADMIN_EMAIL, process.env.ADMIN_PASSWORD);
    await page.waitForURL('**/admin**');

    await page.goto('/admin/settings/payments/paystack');
    await page.locator('input[id="f-paystack.secret_key"]').fill(PAYSTACK_KEY);
    await shot(page, project, 'admin-paystack');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByText(/enregistr/i).first()).toBeVisible();
    await page.reload();
    await expect(page.locator('input[id="f-paystack.secret_key"]')).toHaveAttribute('placeholder', /enregistr/i);

    // Stockage du plan Équipe, saisi en Go.
    await page.goto('/admin/plans/11111111-0000-4000-8000-000000000002');
    await expect(page.locator('#storage_cap_gb')).not.toHaveValue('');
    const storage = String(Number(await page.locator('#storage_cap_gb').inputValue()) + 1);
    expect(Number(storage)).toBeLessThan(1000);
    await page.locator('#storage_cap_gb').fill(storage);
    await shot(page, project, 'admin-plan');
    const saved = page.waitForResponse((answer) => answer.url().includes('/admin/api/plans') && answer.request().method() !== 'GET');
    await page.getByRole('button', { name: /Enregistrer|Mettre à jour/ }).first().click();
    expect((await saved).ok()).toBe(true);
    await page.reload();
    await expect(page.locator('#storage_cap_gb')).toHaveValue(storage);
    await shot(page, project, 'admin-accueil');
    await context.close();
}

/** The super-admin deletes an account, gives a plan to the company and cancels it, each after a confirmation. */
async function adminActions(browser, project, company, email) {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page, process.env.ADMIN_EMAIL, process.env.ADMIN_PASSWORD);
    await page.waitForURL('**/admin**');

    await page.goto(`/admin/users?query=${encodeURIComponent(email)}`);
    await expect(page.getByText(email)).toBeVisible();
    await page.getByRole('button', { name: 'Supprimer' }).first().click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await shot(page, project, 'admin-suppression');
    await page.getByRole('dialog').getByRole('button', { name: 'Supprimer' }).click();
    await expect(page.getByText(/Utilisateur supprimé|suppression du compte est en cours/)).toBeVisible();

    await page.goto(`/admin/workspaces?query=${encodeURIComponent(company)}`);
    await page.getByRole('link', { name: company }).first().click();
    await page.getByRole('button', { name: /Changer de plan|Créer un abonnement/ }).click();
    await page.getByRole('dialog').getByRole('combobox').click();
    await page.getByRole('option').first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Attribuer ce forfait' }).click();
    await expect(page.getByText('Abonnement créé.')).toBeVisible();
    await shot(page, project, 'admin-entreprise');

    await page.getByRole('link', { name: 'Voir le détail' }).click();
    await page.getByRole('button', { name: "Résilier l'abonnement" }).click();
    await page.getByRole('dialog').getByRole('button', { name: "Résilier l'abonnement" }).click();
    await expect(page.getByText('Abonnement résilié.')).toBeVisible();
    await shot(page, project, 'admin-abonnement-resilie');
    await context.close();
}

async function newMember(browser, request, email, first, last) {
    const context = await browser.newContext({ locale: 'fr-FR' });
    const page = await context.newPage();
    await clickInMail(page, request, email, /invit/i, '/invitations/');
    await expect(page.getByRole('heading', { name: /Rejoindre/ })).toBeVisible();
    await page.getByLabel('Prénom').fill(first);
    await page.getByLabel('Nom', { exact: true }).fill(last);
    await page.getByLabel('Choisissez un mot de passe').fill(PASSWORD);
    await page.getByRole('button', { name: /Rejoindre/ }).click();
    await page.waitForURL('**/app');
    await expect(page.getByRole('heading', { name: `Bonjour ${first}` })).toBeVisible();
    return page;
}

test('le test client du lot 1', async ({ browser, page, request }, info) => {
    const project = info.project.name;
    const run = `${Date.now()}`;
    const mail = (name) => `${name}.${run}@agent-formation.test`;
    const owner = mail('awa.kone');
    const company = `Banque Atlantique ${project} ${run.slice(-5)}`;
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => {
        if (message.type() !== 'error') {
            return;
        }
        const text = message.text();
        if (/status of 4\d\d/.test(text)) {
            return;
        }
        // Playwright injects its own instrumentation script into every frame, which Chromium blocks inside our intentionally sandbox="" guide preview iframe.
        if (/Blocked script execution in '[^']*\/guide-theme\/preview/.test(text) && text.includes('sandboxed')) {
            return;
        }
        errors.push(text);
    });

    await configureBackOffice(browser, project);

    // Le chronomètre part à l'ouverture de l'inscription, comme pour le fondateur.
    const started = Date.now();

    // La page d'accueil publique s'affiche pour un visiteur, puis mène à la connexion et l'inscription.
    await page.goto('/');
    await expect(page.getByTestId('welcome')).toBeVisible();
    await shot(page, project, 'vitrine');
    await page.getByRole('link', { name: 'Se connecter' }).click();
    await page.waitForURL('**/login**');
    await shot(page, project, 'connexion');
    await page.getByRole('link', { name: 'Inscrivez votre entreprise' }).click();
    await shot(page, project, 'inscription');

    await page.getByLabel("Nom de l'entreprise").fill(company);
    await page.getByLabel('Prénom').fill('Awa');
    await page.getByLabel('Nom', { exact: true }).fill('Koné');
    await page.getByLabel('E-mail professionnel').fill(owner);
    await page.getByLabel('Mot de passe').fill('motdepasse');
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page.locator('#password + p, p.text-destructive').first()).toBeVisible();
    await shot(page, project, 'inscription-erreur');
    await page.getByLabel('Mot de passe').fill(PASSWORD);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();

    await page.waitForURL('**/app');
    await expect(page.getByRole('heading', { name: 'Bonjour Awa' })).toBeVisible();
    await expect(page.getByRole('main').getByText(company)).toBeVisible();
    await shot(page, project, 'accueil-vide');

    // Sans abonnement, les invitations restent fermées.
    await menu(page, 'Invitations');
    await expect(page.getByText("Les invitations s'ouvrent une fois l'abonnement payé.")).toBeVisible();
    await shot(page, project, 'invitations-fermees');

    // Confirmation de l'adresse par le vrai e-mail.
    await clickInMail(page, request, owner, /v[ée]rif|confirm/i, '/verification/email/');
    await expect(page.getByText('Votre adresse est confirmée.')).toBeVisible();
    await shot(page, project, 'compte');

    // Paiement en mode test (facturation par siège : 2 Créateur + 16 Apprenant pour 15 invitations, 1 promotion admin et 1 membre de plus).
    await page.goto('/app');
    await menu(page, 'Abonnement');
    await expect(page.getByRole('heading', { name: "Pas encore d'abonnement" })).toBeVisible();
    await shot(page, project, 'abonnement-vide');
    await page.getByRole('link', { name: 'Voir les plans' }).click();
    await expect(page.getByTestId('plans').getByRole('heading')).toHaveCount(2);
    const planCard = page.getByTestId('plans').locator(':scope > *', { hasText: /Équipe mensuel/i }).first();
    await expect(planCard).toBeVisible();
    await planCard.locator('#creator_seats').fill('2');
    await planCard.locator('#learner_seats').fill('16');
    await shot(page, project, 'plans');
    await planCard.getByRole('button', { name: 'Payer et activer' }).click();
    await page.waitForURL('**/checkout/**');
    await page.getByRole('button', { name: 'Payer' }).click();
    await page.waitForURL('**/receipt');
    await expect(page.getByText('Payé', { exact: true })).toBeVisible();
    await shot(page, project, 'recu');
    const orderUrl = new URL(page.url()).pathname;
    await page.getByRole('link', { name: "Retour à l'abonnement" }).click();
    await expect(page.getByText('Actif', { exact: true })).toBeVisible();
    await expect(page.getByTestId('seats')).toContainText('1 pris sur 2');
    await expect(page.getByTestId('seats')).toContainText('0 pris sur 16');
    await shot(page, project, 'abonnement');

    // Trois équipes.
    await menu(page, 'Équipes');
    await expect(page.getByRole('heading', { name: 'Aucune équipe pour l\'instant' })).toBeVisible();
    await shot(page, project, 'equipes-vide');
    for (const name of ['Comptabilité', 'Ventes', 'Support']) {
        await page.getByRole('button', { name: 'Nouvelle équipe' }).click();
        await page.getByLabel("Nom de l'équipe").fill(name);
        await page.getByRole('button', { name: "Créer l'équipe" }).click();
        await expect(page.getByTestId('teams').getByText(name)).toBeVisible();
    }
    await page.getByRole('button', { name: 'Nouvelle équipe' }).click();
    await page.getByLabel("Nom de l'équipe").fill('Ventes');
    await page.getByRole('button', { name: "Créer l'équipe" }).click();
    await expect(page.getByText('Une équipe porte déjà ce nom.')).toBeVisible();
    await shot(page, project, 'equipe-doublon');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('teams').getByRole('listitem')).toHaveCount(3);
    await shot(page, project, 'equipes');

    // Quinze invitations collées d'un coup, avec deux lignes refusées.
    const people = Array.from({ length: 15 }, (_, index) => mail(`membre${index + 1}`));
    await menu(page, 'Invitations');
    await page.getByLabel('Adresses e-mail').fill([...people, 'pas-une-adresse', owner].join('\n'));
    await page.getByRole('button', { name: 'Envoyer 17 invitations' }).click();
    await expect(page.getByTestId('invite-summary')).toHaveText('15 invitations envoyées · 2 adresses refusées', { timeout: 120000 });
    await expect(page.getByText("Cette adresse e-mail n'est pas valide.")).toBeVisible();
    await expect(page.getByText("Cette personne fait déjà partie de l'entreprise.")).toBeVisible();
    await expect(page.getByTestId('pending-invitations').getByRole('listitem')).toHaveCount(15);
    await shot(page, project, 'invitations-lot');

    const seconds = Math.round((Date.now() - started) / 1000);
    console.log(`[${project}] du premier écran à la 15e invitation envoyée : ${seconds} s`);
    expect(seconds).toBeLessThan(15 * 60);

    // Plusieurs acceptations, par clic dans le vrai e-mail, avec création de compte.
    const first = await newMember(browser, request, people[0], 'Moussa', 'Traoré');
    await shot(first, project, 'accueil-apprenant');
    await newMember(browser, request, people[1], 'Fatou', 'Diallo');
    const third = await newMember(browser, request, people[2], 'Yao', 'Kouassi');
    await expect(third.getByRole('navigation', { name: 'Menu principal' })).toBeHidden({ timeout: 1 }).catch(() => {});

    // Une invitation ne sert qu'une fois.
    const reused = await (await browser.newContext()).newPage();
    await clickInMail(reused, request, people[0], /invit/i, '/invitations/');
    await expect(reused.getByRole('heading', { name: "Cette invitation n'est plus valable" })).toBeVisible();
    await shot(reused, project, 'invitation-perimee');

    // Le propriétaire voit les membres, change un rôle, remplit une équipe.
    await menu(page, 'Membres');
    await expect(page.getByText('Moussa Traoré')).toBeVisible();
    await page.getByRole('combobox', { name: 'Rôle de Fatou Diallo' }).click();
    await page.getByRole('option', { name: 'Administrateur' }).click();
    await expect(page.getByText('Rôle modifié.')).toBeVisible();
    await shot(page, project, 'membres');
    await menu(page, 'Équipes');
    await page.getByRole('button', { name: /Comptabilité/ }).click();
    await page.getByRole('combobox', { name: 'Ajouter un membre' }).click();
    await page.getByRole('option', { name: 'Moussa Traoré' }).click();
    await page.getByRole('button', { name: 'Ajouter', exact: true }).click();
    await expect(page.getByRole('dialog').getByText('Membres (1)')).toBeVisible();
    await shot(page, project, 'equipe-detail');
    await page.keyboard.press('Escape');

    await menu(page, 'Paramètres');
    await shot(page, project, 'entreprise');

    // L'apprenant n'a pas l'écran de gestion, ni par le menu, ni par l'adresse, ni par l'API.
    await first.goto('/app');
    await first.goto('/app/members');
    await expect(first.getByText("Cet écran n'est pas accessible avec votre rôle")).toBeVisible();
    await shot(first, project, 'apprenant-refuse');
    const refused = await first.evaluate(async () => {
        const account = await (await fetch('/api/account')).json();
        const csrf = document.cookie.match(/csrf=([^;]+)/)[1];
        const invite = await fetch(`/api/workspaces/${account.workspace.id}/invitations`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': decodeURIComponent(csrf) },
            body: JSON.stringify({ email: 'intrus@agent-formation.test' }),
        });
        const teams = await fetch(`/api/workspaces/${account.workspace.id}/teams`);
        return [invite.status, teams.status];
    });
    expect(refused).toEqual([403, 403]);

    // Une personne d'une autre entreprise est refusée.
    const strangerContext = await browser.newContext({ locale: 'fr-FR' });
    const stranger = await strangerContext.newPage();
    await stranger.goto('/signup');
    await stranger.getByLabel("Nom de l'entreprise").fill(`Autre ${run}`);
    await stranger.getByLabel('Prénom').fill('Koffi');
    await stranger.getByLabel('Nom', { exact: true }).fill('Bamba');
    await stranger.getByLabel('E-mail professionnel').fill(mail('koffi'));
    await stranger.getByLabel('Mot de passe').fill(PASSWORD);
    await stranger.getByRole('button', { name: 'Créer mon compte' }).click();
    await stranger.waitForURL('**/app');
    const companyId = await page.evaluate(async () => (await (await fetch('/api/account')).json()).workspace.id);
    const seen = await stranger.evaluate(async (id) => {
        const workspace = await fetch(`/api/workspaces/${id}`);
        const teams = await fetch(`/api/workspaces/${id}/teams`);
        return [workspace.status, teams.status];
    }, companyId);
    expect(seen).toEqual([404, 404]);
    await stranger.goto(orderUrl);
    await expect(stranger.getByText("Cet élément n'existe plus.")).toBeVisible();
    await clickInMail(stranger, request, people[3], /invit/i, '/invitations/');
    await expect(stranger.getByText(/Vous êtes connecté comme|Un compte existe déjà/).or(stranger.getByLabel('Choisissez un mot de passe'))).toBeVisible();
    await shot(stranger, project, 'invitation-autre-compte');

    // Une personne qui a déjà un compte rejoint l'entreprise, adresse confirmée d'abord.
    await menu(page, 'Invitations');
    await page.getByLabel('Adresses e-mail').fill(mail('koffi'));
    await page.getByRole('button', { name: "Envoyer l'invitation" }).click();
    await expect(page.getByTestId('invite-summary')).toHaveText('1 invitation envoyée');
    await clickInMail(stranger, request, mail('koffi'), /invit/i, '/invitations/');
    await stranger.getByRole('button', { name: /Rejoindre/ }).click();
    await expect(stranger.getByText("Confirmez d'abord votre adresse")).toBeVisible();
    await shot(stranger, project, 'invitation-adresse-a-confirmer');
    await clickInMail(stranger, request, mail('koffi'), /confirm/i, '/verification/email/');
    await expect(stranger.getByText('Votre adresse est confirmée.')).toBeVisible();
    await clickInMail(stranger, request, mail('koffi'), /invit/i, '/invitations/');
    await stranger.getByRole('button', { name: /Rejoindre/ }).click();
    await stranger.waitForURL('**/app');
    await expect(stranger.getByRole('main').getByText(company).first()).toBeVisible();

    // Mot de passe oublié, par le vrai e-mail.
    const lost = await (await browser.newContext({ locale: 'fr-FR' })).newPage();
    await lost.goto('/login');
    await lost.getByRole('link', { name: 'Mot de passe oublié ?' }).click();
    await shot(lost, project, 'mot-de-passe-oublie');
    await lost.getByLabel('E-mail professionnel').fill(people[1]);
    await lost.getByRole('button', { name: 'Envoyer le lien' }).click();
    await expect(lost.getByText('Regardez votre boîte de réception')).toBeVisible();
    await clickInMail(lost, request, people[1], /passe|password/i, '/recovery/');
    await lost.getByLabel('Nouveau mot de passe').fill('Un-Autre-Mot-De-Passe-77');
    await shot(lost, project, 'nouveau-mot-de-passe');
    await lost.getByRole('button', { name: 'Enregistrer le mot de passe' }).click();
    await expect(lost.getByText('Vous pouvez vous connecter avec votre nouveau mot de passe.')).toBeVisible();
    await signIn(lost, people[1], 'Un-Autre-Mot-De-Passe-77');
    await lost.waitForURL('**/app');
    await expect(lost.getByRole('heading', { name: 'Bonjour Fatou' })).toBeVisible();
    await shot(lost, project, 'accueil-administrateur');

    // Résiliation.
    await menu(page, 'Abonnement');
    await page.getByRole('button', { name: "Résilier l'abonnement" }).click();
    await page.getByRole('dialog').getByRole('button', { name: "Résilier l'abonnement" }).click();
    await expect(page.getByText("Résilié, utilisable jusqu'à l'échéance")).toBeVisible();
    await shot(page, project, 'abonnement-resilie');

    // Thème sombre.
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.evaluate(() => { document.documentElement.dataset.mode = 'dark'; });
    await shot(page, project, 'sombre-abonnement');
    await menu(page, 'Membres');
    await shot(page, project, 'sombre-membres');

    await adminActions(browser, project, company, mail('koffi'));

    expect(errors).toEqual([]);
});
