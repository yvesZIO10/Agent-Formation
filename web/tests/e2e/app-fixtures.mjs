/**
 * Fixtures API complètes de A à Z pour tous les écrans de l'application DemoBox
 * (`/app/*` Espace Entreprise + Espace Apprenant, et `/admin/*` Back-office),
 * partagées entre la suite visuelle Playwright (`visual-design-system.mjs`) et
 * le serveur d'aperçu interactif (`preview-server.mjs`).
 */

const NOW_UNIX = 1797595200; // Dec 2026 Unix seconds
const DAY_S = 86400;

export const WORKSPACE = {
    id: 'ws-1',
    name: 'Atelier Sieni',
    is_personal: false,
    logo_url: null,
    created_at: NOW_UNIX - 60 * DAY_S,
    owner: { id: 'u-1', first_name: 'Yves', last_name: 'Sieni', name: 'Yves Sieni', email: 'yves@atelier-sieni.com' },
    assistant_show_names: true,
    appearance: {
        accent: null,
        captions: true,
        welcome: 'Bienvenue dans votre espace de formation DemoBox — retrouvez ici nos procédures Odoo, HubSpot et sécurité.',
    },
    webinar_defaults: {
        timezone: 'Africa/Abidjan',
        language: 'fr-FR',
        voice: 'alloy',
    },
    subscription: {
        id: 'sub-1',
        status: 'active',
        is_entitled: true,
        auto_renews: true,
        paid_until: NOW_UNIX + 30 * DAY_S,
        plan: {
            id: 'plan-pro',
            title: 'Pro',
            tier: 'pro',
            billing_cycle: 'monthly',
            creator_credits: 5000,
            feature_flags: {
                knowledge_base: true,
                brand_kit: true,
                live_agents: true,
                courses: true,
                paths: true,
                learner_assistant: true,
                workstations: true,
                cloud_capture: true,
                composio_integrations: true,
                marketplace_sales: true,
                ai_roleplay: true,
            },
            config: { quotas: { seats_creator: 10, seats_learner: 100 } },
        },
    },
    users: [
        { id: 'u-1', first_name: 'Yves', last_name: 'Sieni', name: 'Yves Sieni', email: 'yves@atelier-sieni.com', role: 'owner', created_at: NOW_UNIX - 60 * DAY_S },
        { id: 'u-2', first_name: 'Amina', last_name: 'Koné', name: 'Amina Koné', email: 'amina@atelier-sieni.com', role: 'creator', created_at: NOW_UNIX - 45 * DAY_S },
        { id: 'u-3', first_name: 'Marc', last_name: 'Kouadio', name: 'Marc Kouadio', email: 'marc@atelier-sieni.com', role: 'learner', created_at: NOW_UNIX - 25 * DAY_S },
        { id: 'u-4', first_name: 'Salimata', last_name: 'Bamba', name: 'Salimata Bamba', email: 'salimata@atelier-sieni.com', role: 'learner', created_at: NOW_UNIX - 12 * DAY_S },
    ],
    invitations: [
        { id: 'inv-1', email: 'david.mensah@atelier-sieni.com', role: 'learner', created_at: NOW_UNIX - 2 * DAY_S, expires_at: NOW_UNIX + 5 * DAY_S },
    ],
};

export const ACCOUNT = {
    id: 'u-1',
    first_name: 'Yves',
    last_name: 'Sieni',
    name: 'Yves Sieni',
    email: 'yves@atelier-sieni.com',
    role: 'admin',
    workspace_role: 'owner',
    is_email_verified: true,
    team_leads: [],
    preferences: { theme: 'light', locale: 'fr-FR' },
    workspace: WORKSPACE,
    workspaces: [WORKSPACE],
    owned_workspaces: [WORKSPACE],
    credits_status: { state: 'ok', balance: 4200, monthly_allowance: 5000 },
};

export const TEAMS = [
    { id: 't-1', name: 'Comptabilité', members: [WORKSPACE.users[0], WORKSPACE.users[1]], leads: [WORKSPACE.users[0]] },
    { id: 't-2', name: 'Ventes & CRM', members: [WORKSPACE.users[1], WORKSPACE.users[2]], leads: [WORKSPACE.users[1]] },
    { id: 't-3', name: 'Opérations Entrepôt', members: [WORKSPACE.users[2], WORKSPACE.users[3]], leads: [WORKSPACE.users[0]] },
];

export const ORG_ROLES = [
    {
        id: 'role-1',
        name: 'Comptable Fournisseurs',
        slug: 'comptable-fournisseurs',
        description: 'Saisie des factures, notes de crédit, rapprochement bancaire et clôture mensuelle Odoo.',
        color: 'orange',
        members_count: 2,
        members: [WORKSPACE.users[0], WORKSPACE.users[1]],
        team_ids: ['t-1'],
    },
    {
        id: 'role-2',
        name: 'Chargé d’Affaires B2B',
        slug: 'charge-affaires-b2b',
        description: 'Qualification entrante HubSpot, démonstrations produit et suivi des propositions commerciales.',
        color: 'blue',
        members_count: 2,
        members: [WORKSPACE.users[1], WORKSPACE.users[2]],
        team_ids: ['t-2'],
    },
];

export const COURSES = [
    {
        id: 'c-1',
        title: 'Facturation fournisseurs & avoirs dans Odoo 18',
        subtitle: 'Saisie complète, validation comptable et export FEC',
        description: 'Maîtrisez le cycle complet de facturation fournisseurs dans Odoo 18 : contrôle des pièces, génération d’un avoir partiel ou total, lettrage automatique et export comptable.',
        pitch: 'Formation opérationnelle certifiante sur la comptabilité fournisseurs Odoo 18.',
        status: 'published',
        level: 'intermediate',
        language: 'fr-FR',
        progressive: true,
        freshness: 'up_to_date',
        has_image: false,
        on_sale: false,
        lessons_count: 4,
        duration_ms: 842000,
        planned_count: 0,
        poster_url: null,
        category: { id: 'cat-1', name: 'Comptabilité' },
        software: { id: 'sw-1', name: 'Odoo', kind: 'web', version: '18.0' },
        objectives: [
            'Contrôler et enregistrer une facture fournisseur sans écart de TVA',
            'Émettre et lettrer un avoir fournisseur dans Odoo 18',
            'Exporter le journal d’achats conforme FEC',
        ],
        requirements: ['Accès lecteur ou comptable à l’environnement Odoo 18'],
        enrolled: true,
        completed: false,
        done: 2,
        last_lesson_id: 'les-1',
        progress: { 'les-1': { completed: true }, 'les-2': { completed: true } },
        rating: { average: 4.8, count: 14 },
        roleplay_entitlements: { enabled: true },
        updated_at: '2026-12-17 15:20:00',
    },
    {
        id: 'c-2',
        title: 'Onboarding CRM HubSpot : qualifier et convertir un prospect',
        subtitle: 'Pipeline commercial, tâches automatisées et comptes-rendus',
        description: 'Apprenez à structurer vos opportunités dans HubSpot CRM, planifier vos relances et maintenir un pipeline fiable.',
        status: 'draft',
        level: 'beginner',
        language: 'fr-FR',
        progressive: false,
        freshness: 'up_to_date',
        has_image: false,
        on_sale: false,
        lessons_count: 4,
        duration_ms: 510000,
        planned_count: 2,
        poster_url: null,
        category: { id: 'cat-2', name: 'Ventes' },
        software: { id: 'sw-3', name: 'HubSpot', kind: 'web', version: '2026' },
        objectives: ['Créer et qualifier une transaction HubSpot', 'Automatiser les séquences de suivi'],
        requirements: [],
        enrolled: true,
        completed: false,
        done: 1,
        progress: { done: 1, total: 4, completed: false },
        roleplay_entitlements: { enabled: true },
        updated_at: '2026-12-16 09:45:00',
    },
    {
        id: 'c-3',
        title: 'Sécurité entrepôt et gestes réflexes nouveaux arrivants',
        subtitle: 'Procédure obligatoire et quiz certifiant annuel',
        description: 'Les règles essentielles de circulation, d’équipement EPI et de signalement d’incident dès le premier jour sur site.',
        status: 'published',
        level: 'beginner',
        language: 'fr-FR',
        progressive: true,
        freshness: 'up_to_date',
        has_image: false,
        on_sale: false,
        lessons_count: 3,
        duration_ms: 635000,
        planned_count: 0,
        poster_url: null,
        category: { id: 'cat-3', name: 'Opérations' },
        software: null,
        objectives: ['Identifier les zones de circulation et EPI obligatoires', 'Valider le quiz annuel de sécurité'],
        requirements: [],
        enrolled: true,
        completed: true,
        done: 3,
        progress: { done: 3, total: 3, completed: true },
        rating: { average: 4.9, count: 26 },
        roleplay_entitlements: { enabled: true },
        updated_at: '2026-12-14 11:05:00',
    },
    {
        id: 'c-4',
        title: 'Clôture mensuelle de paie — édition précédente',
        subtitle: 'Archivée suite au passage en version 2027',
        description: 'Ancienne procédure de clôture conservée pour consultation historique.',
        status: 'archived',
        level: 'advanced',
        language: 'fr-FR',
        progressive: false,
        freshness: 'up_to_date',
        has_image: false,
        on_sale: false,
        lessons_count: 3,
        duration_ms: 390000,
        planned_count: 0,
        poster_url: null,
        category: { id: 'cat-1', name: 'Comptabilité' },
        software: null,
        objectives: [],
        requirements: [],
        roleplay_entitlements: { enabled: true },
        updated_at: '2026-11-28 16:00:00',
    },
];

export function buildCourseDetail(courseId) {
    const base = COURSES.find((c) => c.id === courseId) || COURSES[0];
    return {
        ...base,
        sections: [
            {
                id: 'sec-1',
                title: '1. Prise en main et vérifications préalables',
                lessons: [
                    {
                        id: 'les-1',
                        title: 'Contrôler la facture fournisseur d’origine',
                        type: 'tutorial',
                        request_id: 'lib-1',
                        duration_ms: 142000,
                        completed: true,
                        body: 'Vérifiez le numéro de pièce, les lignes de taxe et l’échéance avant d’initier un avoir.',
                    },
                    {
                        id: 'les-2',
                        title: 'Créer et lettrer la note de crédit dans Odoo 18',
                        type: 'text',
                        duration_ms: 180000,
                        completed: true,
                        body: '### Étapes clés\n\n1. Ouvrir la facture validée.\n2. Cliquer sur **Ajouter un avoir**.\n3. Renseigner le motif comptable puis confirmer.',
                    },
                ],
            },
            {
                id: 'sec-2',
                title: '2. Validation & évaluation certifiante',
                lessons: [
                    {
                        id: 'les-3',
                        title: 'Quiz de validation comptable',
                        type: 'quiz',
                        duration_ms: 120000,
                        completed: false,
                        quiz: {
                            pass_percent: 80,
                            max_attempts: 3,
                            questions_count: 3,
                            questions: [
                                {
                                    id: 'q-1',
                                    prompt: 'Quel bouton permet de générer un avoir directement depuis une facture validée dans Odoo 18 ?',
                                    options: ['Ajouter un avoir', 'Annuler le journal', 'Supprimer la pièce'],
                                    correct: 0,
                                },
                            ],
                        },
                    },
                    {
                        id: 'les-4',
                        title: 'Mise en situation orale : litige facture fournisseur',
                        type: 'roleplay',
                        duration_ms: 240000,
                        completed: false,
                    },
                ],
            },
        ],
    };
}

export const PATHS = [
    {
        id: 'path-1',
        title: 'Parcours d’intégration Comptabilité & Finance',
        description: 'Toutes les formations indispensables pour prendre en main Odoo 18 et nos contrôles internes en première semaine.',
        status: 'published',
        ordered: true,
        courses_count: 2,
        courses_done: 1,
        started: true,
        completed: false,
        duration_ms: 1477000,
        poster_url: null,
        courses: [COURSES[0], COURSES[2]],
        updated_at: '2026-12-17 14:00:00',
    },
    {
        id: 'path-2',
        title: 'Académie Commerciale B2B HubSpot',
        description: 'Qualification entrante, démonstration produit et closing.',
        status: 'draft',
        ordered: true,
        courses_count: 1,
        courses_done: 0,
        started: false,
        completed: false,
        duration_ms: 510000,
        poster_url: null,
        courses: [COURSES[1]],
        updated_at: '2026-12-15 10:30:00',
    },
];

export const WEBINARS = [
    {
        id: 'w-1',
        slug: 'onboarding-odoo-18-live',
        title: 'Agent Live — Parcours guidé Odoo 18 Comptabilité',
        subtitle: 'Démonstration interactive 24/7 avec réponses vocales sur vos procédures',
        description: 'Cet agent accueille chaque nouveau collaborateur, partage l’écran Odoo 18 et répond en direct aux questions sur la saisie des factures et avoirs.',
        stage_type: 'live_demo',
        agent_mode: 'onboarding',
        agent_name: 'Clara (Coach Finance)',
        status: 'published',
        visibility: 'workspace',
        listed: true,
        schedule_mode: 'always_on',
        starts_at: null,
        duration_min: 15,
        max_seats: 100,
        language: 'fr-FR',
        timezone: 'Africa/Abidjan',
        voice: 'alloy',
        registrations_count: 34,
        attendees_count: 27,
        has_replay: true,
        hot_score_threshold: 70,
        product_url: 'https://erp.atelier-sieni.com',
        public_path: '/w/onboarding-odoo-18-live',
        public_url: 'https://app.demobox.app/w/onboarding-odoo-18-live',
        kb_folder_id: 'kf-1',
        kb_item_ids: ['k-1', 'k-3'],
        deck_kb_item_id: 'k-2',
        presenter_instructions: 'Adopter un ton clair, pédagogue et concis. Toujours citer la procédure interne de référence.',
        cta: { label: 'Ouvrir la formation certifiante', url: '/app/learn/c-1', description: 'Validez vos acquis en 10 minutes' },
        embed_config: { floating: true, position: 'bottom-right', button_label: 'Demander une démo live' },
        live_demo_config: {
            target_url: 'https://erp.atelier-sieni.com/web#action=account.move',
            login_url: 'https://erp.atelier-sieni.com/web/login',
            auto_login: false,
            demo_username: '',
            has_demo_password: false,
            allowed_domains: ['erp.atelier-sieni.com'],
            allow_improvisation: true,
            auto_complete_lesson: true,
            show_in_catalogue: true,
            forbidden_actions: ['Supprimer un exercice fiscal'],
            guide_steps: [
                { id: 'gs-1', title: 'Ouvrir le journal des factures fournisseurs', instruction: 'Naviguer vers Comptabilité → Fournisseurs → Factures.' },
                { id: 'gs-2', title: 'Générer un avoir', instruction: 'Cliquer sur Ajouter un avoir et expliquer le lettrage automatique.' },
            ],
            scoring_criteria: [],
            share_rules: { roles: ['role-1'], teams: ['t-1'], members: [] },
        },
        qualification_questions: [],
        live_polls: [],
        smart_links: [],
        mcp_policy: { enabled: false, tools: [] },
        webinar_config: {},
        updated_at: '2026-12-17 16:00:00',
    },
    {
        id: 'w-2',
        slug: 'webinaire-securite-q1',
        title: 'Webinaire Trimestriel — Nouveautés Sécurité & Conformité 2027',
        subtitle: 'Présentation commentée + session Q&R interactive pour toutes les équipes',
        description: 'Présentation des nouveaux réflexes conformité, protection des données et réponses en direct.',
        stage_type: 'slides',
        agent_mode: 'webinar',
        agent_name: 'Julien (Référent HSE)',
        status: 'draft',
        visibility: 'workspace',
        listed: true,
        schedule_mode: 'scheduled',
        starts_at: '2027-01-15T10:00:00Z',
        duration_min: 30,
        max_seats: 250,
        language: 'fr-FR',
        timezone: 'Africa/Abidjan',
        voice: 'echo',
        registrations_count: 18,
        attendees_count: 0,
        has_replay: false,
        hot_score_threshold: 65,
        public_path: '/w/webinaire-securite-q1',
        public_url: 'https://app.demobox.app/w/webinaire-securite-q1',
        kb_folder_id: null,
        kb_item_ids: ['k-2'],
        deck_kb_item_id: 'k-2',
        presenter_instructions: '',
        cta: { label: '', url: '', description: '' },
        embed_config: { floating: false, position: 'bottom-right', button_label: 'Rejoindre' },
        live_demo_config: { allowed_domains: [], guide_steps: [], forbidden_actions: [], share_rules: { roles: [], teams: [], members: [] } },
        qualification_questions: [],
        live_polls: [],
        smart_links: [],
        mcp_policy: { enabled: false, tools: [] },
        webinar_config: {},
        updated_at: '2026-12-16 11:30:00',
    },
];

export const KNOWLEDGE_ITEMS = [
    {
        id: 'k-1',
        kind: 'sop',
        title: 'Procédure — Créer un avoir fournisseur dans Odoo',
        status: 'indexed',
        published_version: 2,
        updated_at: '2026-12-17 14:10:00',
        tags: ['Odoo', 'Finance'],
        preview_lines: [
            { type: 'h', text: '1. Vérifier la facture d’origine' },
            { type: 'p', text: 'Ouvrir Comptabilité → Fournisseurs → Factures et contrôler la référence.' },
            { type: 'li', text: 'Cliquer sur « Ajouter un avoir » dans la barre d’actions' },
            { type: 'li', text: 'Saisir le motif comptable et confirmer la date de rapprochement' },
        ],
    },
    {
        id: 'k-2',
        kind: 'sop',
        title: 'Présentation — Architecture sécurité & conformité 2027',
        status: 'indexed',
        published_version: 1,
        sop_meta: { layout: 'slides' },
        updated_at: '2026-12-16 11:00:00',
        tags: ['Sécurité'],
        preview_lines: [
            { type: 'h', text: 'Hébergement européen & floutage PII local' },
            { type: 'p', text: 'Protection en temps réel avant téléversement.' },
        ],
    },
    {
        id: 'k-3',
        kind: 'document',
        title: 'Guide d’intégration des équipes support niveau 1.pdf',
        original_name: 'guide-support-n1.pdf',
        status: 'ready',
        size_bytes: 1482000,
        updated_at: '2026-12-15 08:30:00',
        tags: ['Support'],
        preview_lines: [
            { type: 'h', text: 'SLA & escalade des tickets prioritaires' },
            { type: 'p', text: 'Temps de première réponse sous 15 minutes en heures ouvrées.' },
        ],
    },
    {
        id: 'k-4',
        kind: 'url',
        title: 'Documentation API interne — portail développeurs',
        source_url: 'https://docs.atelier-sieni.com/api/v2',
        status: 'indexed',
        updated_at: '2026-12-13 17:40:00',
        tags: ['Technique'],
        preview_lines: [],
    },
];

export function buildSopDetail(sopId) {
    const isSlides = sopId === 'k-2';
    return {
        id: sopId,
        title: isSlides ? 'Présentation — Architecture sécurité & conformité 2027' : 'Procédure — Créer un avoir fournisseur dans Odoo 18',
        status: 'indexed',
        published_version: 2,
        draft_rev: 5,
        has_unpublished_changes: false,
        my_access: 'manage',
        sop_meta: { layout: isSlides ? 'slides' : 'document', template: 'operational' },
        draft_markdown: isSlides
            ? '# Architecture sécurité & conformité 2027\n\nProtection native des données d’entreprise et gouvernance des formations.\n\n---\n\n## Floutage PII temps réel\n\n- Détection automatique des e-mails, IBAN et numéros clients\n- Application locale avant tout envoi vers le Cloud DemoBox'
            : '# Créer un avoir fournisseur dans Odoo 18\n\n## Objectif\nCorriger une facture fournisseur validée tout en conservant une piste d’audit comptable irréprochable.\n\n## Étapes détaillées\n1. Ouvrir **Comptabilité → Fournisseurs → Factures** et rechercher la pièce d’origine.\n2. Cliquer sur **Ajouter un avoir** en haut de la fiche.\n3. Indiquer le **motif comptable** et choisir la date de comptabilisation.\n4. Vérifier les lignes inversées puis cliquer sur **Confirmer**.',
        access_rules: [
            { id: 'ar-1', subject_type: 'team', subject_id: 't-1', subject_name: 'Comptabilité', level: 'edit' },
        ],
        versions: [
            { version: 2, published_at: '2026-12-17T14:10:00Z', published_by: 'Yves Sieni', summary: 'Ajout du contrôle de lettrage automatique' },
            { version: 1, published_at: '2026-12-10T09:00:00Z', published_by: 'Amina Koné', summary: 'Version initiale Odoo 18' },
        ],
    };
}

export const BRAND_KIT = {
    name: 'Identité Atelier Sieni',
    colors: [
        { id: 'col-1', name: 'Orange DemoBox', hex: '#fa5d19', role: 'primary' },
        { id: 'col-2', name: 'Encre Anthracite', hex: '#0b0b0b', role: 'text' },
        { id: 'col-3', name: 'Sable Clair', hex: '#f6f3ee', role: 'background' },
    ],
    fonts: [
        { role: 'heading', family: 'Newsreader' },
        { role: 'body', family: 'Inter' },
    ],
    logos: [],
    assets: {
        photography: [],
        backgrounds: [],
        illustrations: [],
        product: [],
    },
    messaging: {
        summary: 'Atelier Sieni accompagne la transformation numérique des équipes finance et opérations.',
        tagline: 'Former chaque équipe sur ses vrais outils métier.',
        voice: 'Clair, précis, chaleureux et orienté action immédiate.',
        audience: 'Équipes Comptabilité, Ventes et Opérations',
        tones: ['Clair', 'Précis', 'Pédagogue'],
        pronunciations: [],
    },
    custom_elements: [],
    sources: {
        links: ['https://atelier-sieni.com'],
        files: [],
    },
};

export const LIBRARY_ITEMS = [
    {
        request_id: 'lib-1',
        title: 'Créer une note de crédit fournisseur (Odoo 18)',
        software_kind: 'web',
        software: { id: 'sw-1', name: 'Odoo', kind: 'web' },
        software_version: '18.0',
        category: { id: 'cat-1', name: 'Comptabilité' },
        duration_ms: 142000,
        freshness: 'up_to_date',
        archived: false,
        poster_url: null,
        video_id: null,
        updated_at: '2026-12-17 10:00:00',
    },
    {
        request_id: 'lib-2',
        title: 'Importer les écritures bancaires automatisées',
        software_kind: 'web',
        software: { id: 'sw-1', name: 'Odoo', kind: 'web' },
        software_version: '18.0',
        category: { id: 'cat-1', name: 'Comptabilité' },
        duration_ms: 198000,
        freshness: 'diff_ready',
        archived: false,
        poster_url: null,
        video_id: null,
        updated_at: '2026-12-15 09:00:00',
    },
    {
        request_id: 'lib-3',
        title: 'Configurer un tableau croisé dynamique mensuel',
        software_kind: 'excel',
        software: { id: 'sw-2', name: 'Excel', kind: 'excel' },
        software_version: '365',
        category: { id: 'cat-2', name: 'Opérations' },
        duration_ms: 215000,
        freshness: 'pending_validation',
        archived: false,
        poster_url: null,
        video_id: null,
        updated_at: '2026-12-12 16:30:00',
    },
];

export const CONVERSATIONS = [
    { id: 'conv-1', title: 'Tutoriel avoir fournisseur Odoo 18', pinned: true, folder_id: 'cf-1', updated_at: new Date().toISOString() },
    { id: 'conv-2', title: 'Formation sécurité entrepôt 2027', pinned: false, folder_id: null, updated_at: new Date(Date.now() - 3600_000).toISOString() },
    { id: 'conv-3', title: 'Capsule vidéo onboarding CRM', pinned: false, folder_id: null, updated_at: new Date(Date.now() - 86400_000).toISOString() },
];

export const CONVERSATION_DETAIL = {
    id: 'conv-1',
    title: 'Tutoriel avoir fournisseur Odoo 18',
    pinned: true,
    folder_id: 'cf-1',
    model: 'demobox-standard',
    effort: 'medium',
    execution_target: 'cloud',
    last_event: 2,
    running: false,
    messages: [
        {
            id: 'm-1',
            role: 'user',
            text: 'Prépare un tutoriel de 2 minutes sur la création d’un avoir fournisseur dans Odoo 18 avec voix off claire et fiche SOP.',
            tool_calls: [],
            files: [],
            created_at: new Date(Date.now() - 600_000).toISOString(),
        },
        {
            id: 'm-2',
            role: 'assistant',
            text: 'Voici le plan prêt à enregistrer pour **Créer un avoir fournisseur dans Odoo 18** :\n\n1. **Ouverture de la facture** — Menu *Comptabilité → Fournisseurs → Factures*.\n2. **Création de l’avoir** — Bouton **Ajouter un avoir**, choix du motif et date comptable.\n3. **Validation & lettrage** — Vérification de l’écriture inversée et confirmation.\n\nSouhaitez-vous que je lance la répétition sur votre session Cloud Capture ?',
            model: 'demobox-standard',
            tool_calls: [],
            files: [],
            created_at: new Date(Date.now() - 540_000).toISOString(),
        },
    ],
};

export const ADMIN_PLANS = [
    {
        id: 'plan-std',
        title: 'Standard',
        description: 'Pour démarrer vos premiers tutoriels logiciels et formations internes.',
        tier: 'standard',
        status: 1,
        billing_cycle: 'monthly',
        price: 19000,
        creator: 19000,
        learner: 2500,
        creator_seat_price: 19000,
        learner_seat_price: 2500,
        member_cap: 50,
        storage_cap_bytes: 5 * 1024 * 1024 * 1024,
        creator_credits: 1500,
        is_featured: false,
        features: ['Tutoriels logiciels filmés par IA', 'Formations, quiz et attestations', '5 captures Cloud offertes / mois'],
        feature_list: [
            { title: 'Tutoriels logiciels filmés par IA', is_included: true },
            { title: 'Formations, quiz et attestations', is_included: true },
            { title: '5 captures Cloud offertes / mois', is_included: true },
        ],
        created_at: NOW_UNIX - 90 * DAY_S,
    },
    {
        id: 'plan-pro',
        title: 'Pro',
        description: 'La suite complète pour industrialiser la formation de vos équipes.',
        tier: 'pro',
        status: 1,
        billing_cycle: 'monthly',
        price: 29000,
        creator: 29000,
        learner: 4500,
        creator_seat_price: 29000,
        learner_seat_price: 4500,
        member_cap: 250,
        storage_cap_bytes: 25 * 1024 * 1024 * 1024,
        creator_credits: 5000,
        is_featured: true,
        features: ['Cloud Capture illimité & Mirror N1/N2', 'Agents Live 24/7, Copilote Web & SOP Studio', 'Mises en situation orales IA & SSO'],
        feature_list: [
            { title: 'Cloud Capture illimité & Mirror N1/N2', is_included: true },
            { title: 'Agents Live 24/7, Copilote Web & SOP Studio', is_included: true },
            { title: 'Mises en situation orales IA & SSO', is_included: true },
        ],
        created_at: NOW_UNIX - 90 * DAY_S,
    },
    {
        id: 'plan-ent',
        title: 'Entreprise',
        description: 'Gouvernance, conformité audit, SCIM et déploiement sur mesure.',
        tier: 'enterprise',
        status: 1,
        billing_cycle: 'monthly',
        price: 59000,
        creator: 59000,
        learner: 7500,
        creator_seat_price: 59000,
        learner_seat_price: 7500,
        member_cap: null,
        storage_cap_bytes: null,
        creator_credits: 12000,
        is_featured: false,
        features: ['Floutage PII automatique & Copilote Bureau', 'Circuit d’approbation & dossier d’audit PDF/CSV', 'SCIM 2.0, Serveur MCP OAuth 2.1 & SLA dédié'],
        feature_list: [
            { title: 'Floutage PII automatique & Copilote Bureau', is_included: true },
            { title: 'Circuit d’approbation & dossier d’audit PDF/CSV', is_included: true },
            { title: 'SCIM 2.0, Serveur MCP OAuth 2.1 & SLA dédié', is_included: true },
        ],
        created_at: NOW_UNIX - 90 * DAY_S,
    },
];

export function handleMockApi(req, res, url) {
    const p = url.pathname;
    const method = req.method || 'GET';
    res.setHeader('Content-Type', 'application/json; charset=utf-8');
    const json = (obj, status = 200) => {
        res.statusCode = status;
        res.end(JSON.stringify(obj));
        return true;
    };

    // Generic mutating requests in interactive preview mode succeed gracefully
    if (method !== 'GET' && method !== 'HEAD') {
        if (p === '/api/auth/invitation') {
            return json({
                workspace: 'Atelier Sieni',
                email: 'david.mensah@atelier-sieni.com',
                role: 'learner',
                has_account: false,
            });
        }
        if (p.endsWith('/conversations')) {
            const newId = `conv-new-${Date.now()}`;
            return json({
                id: newId,
                title: '',
                messages: [],
                data: { id: newId, title: '', folder_id: null, messages: [] },
            });
        }
        return json({ ok: true, data: {} });
    }

    // --- Account & Auth ---
    if (p === '/api/account') return json(ACCOUNT);
    if (p === '/api/account/two-factor') return json({ data: { enabled: false, confirmed_at: null, recovery_codes_remaining: 0 } });
    if (p === '/api/oauth/mcp/consent') {
        return json({
            data: {
                client_id: 'claude-desktop',
                client_name: 'Claude Desktop',
                redirect_uri: 'https://claude.ai/oauth/callback',
                scopes: ['read', 'draft'],
                state: 'demo-state',
                workspaces: [
                    { id: 'ws-1', name: 'Atelier Sieni', entitled: true, can_draft: true },
                ],
            },
        });
    }

    // --- Public pricing / resources ---
    if (p === '/api/public/pricing') {
        return json({
            plans: {
                monthly: { id: 'plan-pro', title: 'Pro', creator: 29000, learner: 4500 },
                yearly: { id: 'plan-pro-y', title: 'Pro Annuel', creator: 24000, learner: 3800 },
            },
            items: ADMIN_PLANS,
        });
    }
    if (p === '/api/public/resources') return json({ data: [], categories: [] });

    // --- Billing & Subscription ---
    if (p === '/api/billing/overview') {
        return json({
            gateways: ['paystack'],
            subscription: WORKSPACE.subscription,
            credits: {
                available: 4200,
                included: 3700,
                plan: 5000,
                added: 500,
                added_cycle: 500,
                allocated: 0,
                renews_at: NOW_UNIX + 18 * DAY_S,
                days_elapsed: 12,
                days_total: 30,
                pace_pct: 40,
                custom_rate: 0.2,
                ledger: [
                    { id: 'led-1', kind: 'admin_adjustment', label: 'Allocation mensuelle Plan Pro', amount: 5000, created_at: NOW_UNIX - 12 * DAY_S },
                    { id: 'led-2', kind: 'purchase', label: 'Pack recharge crédits', amount: 500, created_at: NOW_UNIX - 8 * DAY_S },
                    { id: 'led-3', kind: 'film', label: 'Montage & voix off Odoo 18', amount: -820, created_at: NOW_UNIX - 3 * DAY_S },
                    { id: 'led-4', kind: 'text', label: 'Questions Assistant & Agents Live', amount: -480, created_at: NOW_UNIX - 1 * DAY_S },
                ],
            },
            seats: {
                by_seat: true,
                next_charge: 199500,
                creator: { used: 2, taken: 2, bought: 3, prorata: 15000, unit_price: 29000 },
                learner: { used: 2, taken: 2, bought: 25, prorata: 2500, unit_price: 4500 },
            },
            usage: {
                members: { used: 4, cap: 250 },
                storage_bytes: { used: 18400000, cap: 10 * 1024 * 1024 * 1024 },
            },
            spent: [
                { id: 'u-1', name: 'Yves Sieni', email: 'yves@atelier-sieni.com', role: 'owner', total: 940, kinds: { tutorial: 520, chat: 280, voice: 140 } },
                { id: 'u-2', name: 'Amina Koné', email: 'amina@atelier-sieni.com', role: 'creator', total: 360, kinds: { tutorial: 220, chat: 140 } },
                { id: 'u-3', name: 'Marc Kouadio', email: 'marc@atelier-sieni.com', role: 'learner', total: 45, kinds: { assistant: 45 } },
            ],
            caps: [
                { id: 'u-1', name: 'Yves Sieni', email: 'yves@atelier-sieni.com', role: 'owner', cap: null },
                { id: 'u-2', name: 'Amina Koné', email: 'amina@atelier-sieni.com', role: 'creator', cap: 2000 },
                { id: 'u-3', name: 'Marc Kouadio', email: 'marc@atelier-sieni.com', role: 'learner', cap: null },
            ],
            default_learner_cap: 300,
        });
    }
    if (p === '/api/billing/plans') {
        if (url.searchParams.get('billing_cycle') === 'one-time') {
            return json({
                data: [
                    { id: 'pack-1', title: 'Pack 2 000 crédits', billing_cycle: 'one-time', price: 10000, credits: 2000 },
                    { id: 'pack-2', title: 'Pack 10 000 crédits', billing_cycle: 'one-time', price: 45000, credits: 10000 },
                ],
            });
        }
        return json({ data: ADMIN_PLANS });
    }
    if (p === '/api/billing/orders') {
        return json({
            data: [
                { id: 'ord-1', number: 'DBX-2026-0142', status: 'completed', total: 200500, currency: { code: 'XOF' }, plan: { title: 'Pro — 3 Créateurs & 25 Apprenants' }, created_at: NOW_UNIX - 12 * DAY_S },
                { id: 'ord-2', number: 'DBX-2026-0118', status: 'completed', total: 10000, currency: { code: 'XOF' }, plan: { title: 'Pack 2 000 crédits' }, created_at: NOW_UNIX - 8 * DAY_S },
            ],
        });
    }
    if (p.startsWith('/api/billing/orders/')) {
        return json({
            id: 'ord-1',
            number: 'DBX-2026-0142',
            status: 'completed',
            total: 200500,
            subtotal: 200500,
            discount: 0,
            currency: { code: 'XOF' },
            workspace: { name: 'Atelier Sieni' },
            plan: { title: 'Pro' },
            created_at: NOW_UNIX - 12 * DAY_S,
        });
    }

    // --- Copilot tokens ---
    if (p === '/api/copilot/tokens') {
        return json({
            data: {
                plan_enabled: true,
                can_manage: true,
                tokens: [
                    { id: 'ct-1', label: 'Extension Chrome — Équipe Comptabilité', last_used_at: NOW_UNIX - 3600, created_at: NOW_UNIX - 20 * DAY_S },
                ],
            },
        });
    }

    // --- Workspace scoped endpoints ---
    if (p === '/api/workspaces/ws-1') return json(WORKSPACE);
    if (p === '/api/workspaces/ws-1/teams') return json({ data: TEAMS });
    if (p === '/api/workspaces/ws-1/members') return json({ data: WORKSPACE.users });
    if (p === '/api/workspaces/ws-1/invitations') return json({ data: WORKSPACE.invitations });
    if (p === '/api/workspaces/ws-1/roles') {
        return json({
            data: {
                roles: ORG_ROLES,
                teams: TEAMS,
                members: WORKSPACE.users,
            },
        });
    }
    if (p === '/api/workspaces/ws-1/notifications') {
        return json({
            data: [
                { id: 'n-1', kind: 'certificate', title: 'Attestation délivrée — Sécurité entrepôt', href: '/app/certificates', read: false, created_at: NOW_UNIX - 3600 },
                { id: 'n-2', kind: 'question', title: 'Nouvelle question sur Odoo 18 — Avoirs', href: '/app/questions', read: false, created_at: NOW_UNIX - 7200 },
            ],
            unread: 2,
        });
    }
    if (p === '/api/workspaces/ws-1/usage/me') {
        const nowUnix = Math.floor(Date.now() / 1000);
        return json({
            data: {
                workspace: { id: 'ws-1', name: 'Atelier Sieni', plan_title: 'Plan Pro', has_subscription: true },
                is_owner: true,
                updated_at: nowUnix - 120,
                cycle: {
                    renews_at: NOW_UNIX + 18 * DAY_S,
                    days_elapsed: 12,
                    days_total: 30,
                    pace_pct: 40,
                },
                me: {
                    used: 940,
                    spent_cycle: 940,
                    spent_today: 120,
                    cap: null,
                    cap_pct: null,
                    cap_source: null,
                    kinds: [
                        { kind: 'film', amount: 520, count: 4 },
                        { kind: 'text', amount: 280, count: 19 },
                        { kind: 'voice', amount: 140, count: 6 },
                    ],
                    recent: [
                        { id: 'rec-1', kind: 'film', amount: 120, created_at: nowUnix - 1800 },
                        { id: 'rec-2', kind: 'text', amount: 35, created_at: nowUnix - 7200 },
                    ],
                },
                company: {
                    available: 4200,
                    included_left: 3700,
                    plan_left: 3700,
                    plan: 5000,
                    plan_used: 1300,
                    plan_pct: 26,
                    my_share_pct: 18.8,
                    added: 500,
                    allocated: 0,
                },
            },
        });
    }

    // --- Courses, Course Editor & Preview ---
    if (p === '/api/workspaces/ws-1/courses') return json({ data: COURSES });
    const courseMatch = p.match(/^\/api\/workspaces\/ws-1\/courses\/([^/]+)$/);
    if (courseMatch) {
        return json({ data: buildCourseDetail(courseMatch[1]) });
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/courses\/[^/]+\/approvals$/)) {
        return json({ data: { required: false, status: 'approved', history: [] } });
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/courses\/[^/]+\/versions$/)) {
        return json({ data: [{ id: 'cv-2', version: 2, note: 'Mise à jour Odoo 18.0', created_at: NOW_UNIX - 2 * DAY_S }] });
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/courses\/[^/]+\/sale$/)) {
        return json({
            data: {
                status: 'draft',
                price: 35000,
                currency: 'XOF',
                listed: false,
                may_sell: true,
                payout_ready: true,
                commission_pct: 10,
                categories: [
                    { id: 'mc-1', name: 'ERP & Finance' },
                    { id: 'mc-2', name: 'Ventes & CRM' },
                ],
                coupons: [],
                preview_lessons: [],
            },
        });
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/courses\/[^/]+\/sale\/coupons$/)) {
        return json({ data: [] });
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/(?:courses|catalogue)\/[^/]+\/reviews$/)) {
        return json({
            data: {
                average: 4.8,
                count: 14,
                mine: null,
                may_write: true,
                stars: [
                    { star: 5, count: 12 },
                    { star: 4, count: 2 },
                    { star: 3, count: 0 },
                    { star: 2, count: 0 },
                    { star: 1, count: 0 },
                ],
                reviews: [
                    { id: 'rev-1', stars: 5, rating: 5, body: 'Très clair et directement applicable sur Odoo.', comment: 'Très clair et directement applicable sur Odoo.', author: 'Marc Kouadio', mine: false, created_at: NOW_UNIX - 3 * DAY_S, updated_at: NOW_UNIX - 3 * DAY_S },
                ],
            },
        });
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/(?:courses|catalogue)\/[^/]+\/questions$/)) {
        return json({ data: [] });
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/(?:courses|catalogue)\/[^/]+\/lessons\/[^/]+\/notes$/)) {
        return json({ data: [{ id: 'note-1', body: 'Penser à vérifier le code taxe TVA déductible avant validation.', at_ms: 42000, timestamp_ms: 42000, created_at: NOW_UNIX - DAY_S }] });
    }

    // --- Paths ---
    if (p === '/api/workspaces/ws-1/paths') return json({ data: PATHS });
    const pathMatch = p.match(/^\/api\/workspaces\/ws-1\/paths\/([^/]+)$/);
    if (pathMatch) {
        const found = PATHS.find((x) => x.id === pathMatch[1]) || PATHS[0];
        return json({ data: found });
    }

    // --- Webinars & Live Agents ---
    if (p === '/api/workspaces/ws-1/webinars') return json({ data: WEBINARS });
    const webAnalyticsMatch = p.match(/^\/api\/workspaces\/ws-1\/webinars\/([^/]+)\/analytics$/);
    if (webAnalyticsMatch) {
        return json({
            data: {
                metrics: { registrations: 34, attendees: 27, completion_rate: 84, avg_watch_min: 12.4, cta_clicks: 19 },
                funnel: { visited: 62, registered: 34, attended: 27, clicked_cta: 19 },
                score_mix: { hot: 14, warm: 9, cold: 4 },
                registrants: [
                    { id: 'reg-1', name: 'Marc Kouadio', email: 'marc@atelier-sieni.com', attended: true, watch_seconds: 780, score: 86, registered_at: '2026-12-16T09:00:00Z' },
                    { id: 'reg-2', name: 'Salimata Bamba', email: 'salimata@atelier-sieni.com', attended: true, watch_seconds: 710, score: 78, registered_at: '2026-12-16T11:20:00Z' },
                ],
                slide_retention: [],
                step_dropoff: [],
                top_questions: ['Peut-on émettre un avoir partiel sur une seule ligne ?'],
                top_objections: [],
                webinar_questions: [],
            },
        });
    }
    const webMatch = p.match(/^\/api\/workspaces\/ws-1\/webinars\/([^/]+)$/);
    if (webMatch) {
        const found = WEBINARS.find((w) => w.id === webMatch[1]) || WEBINARS[0];
        return json({ data: found });
    }

    // --- Knowledge Base & SOP Studio ---
    if (p === '/api/workspaces/ws-1/knowledge') {
        return json({
            data: {
                stats: { used_bytes: 18400000, quota_bytes: 250 * 1024 * 1024, items_count: 4, indexed_chunks: 186, assets_count: 2, urls_count: 1, vector_reachable: true },
                folders: [{ id: 'kf-1', name: 'Procédures Finance', parent_id: null, items_count: 2 }],
                items: KNOWLEDGE_ITEMS,
                creators: [{ id: 'u-1', name: 'Yves Sieni' }, { id: 'u-2', name: 'Amina Koné' }],
                tags: ['Odoo', 'Finance', 'Sécurité', 'Support', 'Technique'],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/knowledge/folders') return json({ data: [{ id: 'kf-1', name: 'Procédures Finance', parent_id: null, items_count: 2 }] });
    if (p === '/api/workspaces/ws-1/knowledge/sop/templates') {
        return json({
            data: [
                { id: 'tpl-sop', title: 'Procédure opérationnelle standard (SOP)', description: 'Objectif, prérequis, étapes numérotées et points de contrôle.' },
                { id: 'tpl-onb', title: 'Guide d’accueil nouveau collaborateur', description: 'Checklist J+1, outils métier et référents d’équipe.' },
            ],
        });
    }
    const sopSyncMatch = p.match(/^\/api\/workspaces\/ws-1\/knowledge\/sop\/([^/]+)\/sync$/);
    if (sopSyncMatch) {
        return json({ data: { changed: false, presence: [{ id: 'u-1', name: 'Yves Sieni' }] } });
    }
    const sopCommentsMatch = p.match(/^\/api\/workspaces\/ws-1\/knowledge\/sop\/([^/]+)\/comments$/);
    if (sopCommentsMatch) {
        return json({ data: [] });
    }
    const sopMatch = p.match(/^\/api\/workspaces\/ws-1\/knowledge\/sop\/([^/]+)$/);
    if (sopMatch) {
        return json({ data: buildSopDetail(sopMatch[1]) });
    }
    const kbItemMatch = p.match(/^\/api\/workspaces\/ws-1\/knowledge\/items\/([^/]+)$/);
    if (kbItemMatch) {
        const found = KNOWLEDGE_ITEMS.find((k) => k.id === kbItemMatch[1]) || KNOWLEDGE_ITEMS[0];
        return json({ data: { ...found, extracted_text: 'Contenu indexé dans la base documentaire RAG DemoBox.' } });
    }
    if (p === '/api/workspaces/ws-1/learner/sops') {
        return json({ data: KNOWLEDGE_ITEMS.filter((k) => k.kind === 'sop') });
    }

    // --- Brand Kit ---
    if (p === '/api/workspaces/ws-1/brand-kit') return json({ data: BRAND_KIT });

    // --- Library, Software, Categories & Replays ---
    if (p === '/api/workspaces/ws-1/library') {
        const active = LIBRARY_ITEMS.filter(v => !v.archived);
        const archived = LIBRARY_ITEMS.filter(v => v.archived);
        const updates = active.filter(v => v.freshness && v.freshness !== 'up_to_date');
        const list = { active, archived, updates }[url.searchParams.get('state')] ?? LIBRARY_ITEMS;
        return json({ data: list, catalogue: LIBRARY_ITEMS.length, offset: 0, total: list.length,
            counts: { active: active.length, archived: archived.length, updates: updates.length } });
    }
    if (p === '/api/workspaces/ws-1/software') {
        return json({
            data: [
                { id: 'sw-1', name: 'Odoo', kind: 'web', version: '18.0', outdated_count: 1 },
                { id: 'sw-2', name: 'Excel', kind: 'excel', version: '365', outdated_count: 0 },
                { id: 'sw-3', name: 'HubSpot', kind: 'web', version: '2026', outdated_count: 0 },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/categories') {
        return json({
            data: [
                { id: 'cat-1', name: 'Comptabilité', children: [] },
                { id: 'cat-2', name: 'Ventes', children: [] },
                { id: 'cat-3', name: 'Opérations', children: [] },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/replays') return json({ data: [] });

    // --- Inspiration & Style References ---
    if (p === '/api/workspaces/ws-1/assistant/unanswered') {
        return json({
            data: {
                open: [
                    {
                        id: 'ask-1',
                        ids: ['q-101', 'q-102'],
                        question: 'Comment annuler un lettrage partiel sur une facture en devise étrangère dans Odoo 18 ?',
                        people: 3,
                        count: 4,
                        buyers: 0,
                        last_at: NOW_UNIX - DAY_S,
                        names: ['Marc Kouadio', 'Salimata Bamba'],
                        phrasings: [
                            'Délettrer un paiement fournisseur en EUR/XOF',
                            'Corriger un écart de change sur avoir Odoo',
                        ],
                    },
                ],
                requested: [],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/style-references' || p === '/api/workspaces/ws-1/styles') {
        return json({
            data: [
                {
                    slug: 'clean-saas-walkthrough',
                    title: 'SaaS Éditorial Épuré',
                    description: 'Zoom fluide sur le curseur, fond clair minimaliste et sous-titres synchronisés.',
                    own: false,
                    poster_url: null,
                },
                {
                    slug: 'executive-briefing',
                    title: 'Briefing Direction & Conformité',
                    description: 'Rythme posé, cartons typographiques serif et mise en avant des contrôles clés.',
                    own: true,
                    poster_url: null,
                },
            ],
        });
    }

    // --- Conversations & Folders ---
    if (p === '/api/workspaces/ws-1/conversations') return json({ data: CONVERSATIONS, has_more: false });
    if (p === '/api/workspaces/ws-1/conversation-folders') {
        return json({
            data: [
                { id: 'cf-1', name: 'ERP Odoo 18', instructions: 'Toujours mentionner le plan comptable SYSCOHADA et la validation double signature.', pinned: true, kb_item_ids: ['k-1'] },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/conversation-models') {
        return json({
            data: [
                { key: 'demobox-fast', name: 'Rapide', description: 'Réponses rapides', efforts: ['low', 'medium'], default_effort: 'low' },
                { key: 'demobox-standard', name: 'Équilibré', description: 'Équilibre qualité/coût', efforts: ['low', 'medium', 'high'], default_effort: 'medium' },
                { key: 'demobox-deep', name: 'Approfondi', description: 'Scénarios complexes', efforts: ['medium', 'high'], default_effort: 'high' },
            ],
        });
    }
    const convDetailMatch = p.match(/^\/api\/workspaces\/ws-1\/conversations\/([^/]+)$/);
    if (convDetailMatch) {
        if (convDetailMatch[1].startsWith('conv-new-')) {
            return json({ id: convDetailMatch[1], title: '', folder_id: null, messages: [] });
        }
        return json(CONVERSATION_DETAIL);
    }
    if (p.match(/^\/api\/workspaces\/ws-1\/conversations\/[^/]+\/request$/)) return json({ data: null });
    if (p.match(/^\/api\/workspaces\/ws-1\/conversations\/[^/]+\/video-jobs$/)) return json({ data: [] });
    if (p === '/api/workspaces/ws-1/memory') return json({ data: { content: '- ERP utilisé : Odoo 18 Enterprise\n- CRM : HubSpot Pro', updated_at: NOW_UNIX - DAY_S } });

    // --- Tracking, Assignments, Questions, Moderation, Certificates, Value, Copilot, Roleplays ---
    if (p === '/api/workspaces/ws-1/tracking') {
        return json({
            data: {
                scope: 'company',
                teams: TEAMS.map((t) => ({ id: t.id, name: t.name })),
                people: [
                    { id: 'u-2', name: 'Amina Koné', email: 'amina@atelier-sieni.com', teams: ['t-1', 't-2'] },
                    { id: 'u-3', name: 'Marc Kouadio', email: 'marc@atelier-sieni.com', teams: ['t-2', 't-3'] },
                    { id: 'u-4', name: 'Salimata Bamba', email: 'salimata@atelier-sieni.com', teams: ['t-3'] },
                ],
                rows: [
                    { user: 'u-2', kind: 'course', id: 'c-1', title: COURSES[0].title, started: true, completed: true, completed_at: NOW_UNIX - 3 * DAY_S, assigned: true, mandatory: true, due_on: '2026-12-25', overdue: false, done: 4, total: 4, quizzes: [{ lesson: 'les-3', title: 'Quiz de validation comptable', best_percent: 100, used: 1, allowed: 3, passed: true, blocked: false }] },
                    { user: 'u-3', kind: 'course', id: 'c-1', title: COURSES[0].title, started: true, completed: false, completed_at: null, assigned: true, mandatory: true, due_on: '2026-12-23', overdue: false, done: 2, total: 4, quizzes: [] },
                    { user: 'u-4', kind: 'course', id: 'c-3', title: COURSES[2].title, started: true, completed: false, completed_at: null, assigned: true, mandatory: true, due_on: '2026-12-16', overdue: true, done: 1, total: 3, quizzes: [] },
                    { user: 'u-3', kind: 'path', id: 'path-1', title: PATHS[0].title, started: true, completed: false, completed_at: null, assigned: true, mandatory: false, due_on: '2027-01-05', overdue: false, done: 1, total: 2, quizzes: [] },
                ],
                reminders: [
                    { id: 'rem-1', user: 'u-4', user_name: 'Salimata Bamba', title: COURSES[2].title, kind: 'late', sent_at: NOW_UNIX - DAY_S },
                ],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/assignments') {
        return json({
            data: [
                {
                    id: 'asg-1',
                    item: { id: 'c-1', kind: 'course', title: COURSES[0].title },
                    target: 'team',
                    team: { id: 't-1', name: 'Comptabilité' },
                    people: 2,
                    mandatory: true,
                    due_on: '2026-12-25',
                    created_at: NOW_UNIX - 10 * DAY_S,
                },
                {
                    id: 'asg-2',
                    item: { id: 'c-3', kind: 'course', title: COURSES[2].title },
                    target: 'team',
                    team: { id: 't-3', name: 'Opérations Entrepôt' },
                    people: 2,
                    mandatory: true,
                    due_on: '2026-12-16',
                    created_at: NOW_UNIX - 14 * DAY_S,
                },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/assignments/choices') {
        return json({
            data: {
                courses: COURSES.filter((c) => c.status === 'published').map((c) => ({ id: c.id, title: c.title })),
                paths: PATHS.filter((x) => x.status === 'published').map((x) => ({ id: x.id, title: x.title })),
                items: COURSES.filter((c) => c.status === 'published').map((c) => ({ id: c.id, kind: 'course', title: c.title })),
                teams: TEAMS.map((t) => ({ id: t.id, name: t.name })),
                people: WORKSPACE.users.map((u) => ({ id: u.id, name: u.name, email: u.email })),
            },
        });
    }
    if (p === '/api/workspaces/ws-1/assignments/mine') {
        return json({
            data: [
                {
                    id: 'c-1',
                    kind: 'course',
                    title: COURSES[0].title,
                    poster_url: null,
                    mandatory: true,
                    due_on: '2026-12-25',
                    overdue: false,
                    completed: false,
                    course: COURSES[0],
                },
                {
                    id: 'path-1',
                    kind: 'path',
                    title: PATHS[0].title,
                    poster_url: null,
                    mandatory: false,
                    due_on: '2027-01-05',
                    overdue: false,
                    completed: false,
                    path: PATHS[0],
                },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/questions') {
        return json({
            data: [
                {
                    id: 'qst-1',
                    title: 'Faut-il joindre le bon de retour signé avant de valider l’avoir Odoo ?',
                    excerpt: 'Pour un litige quantité entrepôt, la pièce jointe PDF est-elle obligatoire au moment du clic sur Confirmer ?',
                    course: { id: 'c-1', title: COURSES[0].title },
                    lesson: { id: 'les-2', title: 'Créer et lettrer la note de crédit dans Odoo 18' },
                    at_ms: 42000,
                    author: 'Marc Kouadio',
                    answers: 1,
                    solved: false,
                    hidden: false,
                    created_at: NOW_UNIX - 2 * DAY_S,
                },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/moderation') {
        return json({
            data: {
                reported: [],
                hidden: [],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/certificates/preview' || p.startsWith('/api/workspaces/ws-1/certificates/sample')) {
        res.setHeader('Content-Type', 'text/html; charset=utf-8');
        res.statusCode = 200;
        res.end(`<!doctype html><html lang="fr"><head><meta charset="utf-8"><style>body{margin:0;height:100vh;display:grid;place-items:center;background:#fcfcfc;font-family:Georgia,serif;color:#0b0b0b}.sheet{width:960px;padding:64px;border:2px solid rgba(11,11,11,.12);border-radius:16px;background:#fff;text-align:center}p.k{color:#fa5d19;font:600 13px/1 system-ui,sans-serif;letter-spacing:.14em;text-transform:uppercase}h1{font-size:38px;margin:18px 0 12px}p.sub{color:#515151;font:400 18px/1.5 system-ui,sans-serif}</style></head><body><div class="sheet"><p class="k">Attestation de réussite · Atelier Sieni</p><h1>Facturation fournisseurs &amp; avoirs dans Odoo 18</h1><p class="sub">Décernée à <strong>Amina Koné</strong> · Signée par Yves Sieni (Directeur des Opérations)</p></div></body></html>`);
        return true;
    }
    if (p === '/api/workspaces/ws-1/certificates') {
        return json({
            data: {
                template: {
                    title: 'Attestation de réussite',
                    intro: 'Atteste que le collaborateur a validé avec succès la formation',
                    signer_name: 'Yves Sieni',
                    signer_role: 'Directeur des Opérations',
                },
                defaults: {
                    title: 'Attestation de réussite',
                    intro: 'Atteste que le collaborateur a validé avec succès la formation',
                    signer_name: 'Yves Sieni',
                    signer_role: 'Responsable Formation',
                },
                certificates: [
                    {
                        id: 'cert-1',
                        code: 'DBX-2026-8F4A',
                        kind: 'course',
                        title: COURSES[0].title,
                        name: 'Amina Koné',
                        recipient_name: 'Amina Koné',
                        email: 'amina@atelier-sieni.com',
                        recipient_email: 'amina@atelier-sieni.com',
                        version_number: 2,
                        completed_on: '2026-12-15',
                        issued_at: NOW_UNIX - 3 * DAY_S,
                        revoked: false,
                        valid: true,
                    },
                    {
                        id: 'cert-2',
                        code: 'DBX-2026-9C1B',
                        kind: 'course',
                        title: COURSES[2].title,
                        name: 'Marc Kouadio',
                        recipient_name: 'Marc Kouadio',
                        email: 'marc@atelier-sieni.com',
                        recipient_email: 'marc@atelier-sieni.com',
                        version_number: 1,
                        completed_on: '2026-12-12',
                        issued_at: NOW_UNIX - 6 * DAY_S,
                        revoked: false,
                        valid: true,
                    },
                ],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/certificates/mine') {
        return json({
            data: [
                {
                    id: 'cert-2',
                    code: 'DBX-2026-9C1B',
                    kind: 'course',
                    course_id: 'c-3',
                    title: COURSES[2].title,
                    issuer_name: 'Atelier Sieni',
                    name: 'Yves Sieni',
                    recipient_name: 'Yves Sieni',
                    version_number: 1,
                    completed_on: '2026-12-12',
                    issued_at: NOW_UNIX - 6 * DAY_S,
                    revoked: false,
                    valid: true,
                },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/value-report') {
        return json({
            data: {
                generated_at: NOW_UNIX,
                value: {
                    total_hours_saved: 148,
                    authoring_hours_saved: 92,
                    support_hours_saved: 56,
                    tutorials_produced: 18,
                    simulations_produced: 19,
                    assistant_deflections: 224,
                    questions_resolved: 42,
                    open_knowledge_gaps: 3,
                },
                freshness: {
                    up_to_date: 12,
                    total: 14,
                    reviews_due: 2,
                    pending_approvals: 1,
                },
                learning: {
                    enrollments: 64,
                    completions: 54,
                    certificates_issued: 38,
                    active_learners: 24,
                },
                compliance: {
                    compliance_rate: 91,
                    overdue_assignments: 1,
                    deltas_completed: 14,
                    deltas_pending: 2,
                },
                entitlements: { audit_export: true },
                top_courses: [
                    { id: 'c-1', title: COURSES[0].title, version_label: 'v2.0', completed: 22, enrolled: 24, approval_status: 'approved', completion_rate: 92 },
                    { id: 'c-3', title: COURSES[2].title, version_label: 'v1.0', completed: 32, enrolled: 34, approval_status: 'approved', completion_rate: 94 },
                ],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/copilot/domains') {
        return json({
            data: {
                can_manage: true,
                allowed_domains: ['erp.atelier-sieni.com', 'app.hubspot.com'],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/copilot/desktop-settings') {
        return json({
            data: {
                entitled_desktop: true,
                can_manage: true,
                desktop_enabled: true,
                desktop_visual_opt_in: false,
                auto_pii_blur: true,
            },
        });
    }
    if (p === '/api/workspaces/ws-1/copilot/insights') {
        return json({
            data: {
                entitled_web: true,
                entitled_desktop: true,
                kpis: { total_hits: 128, coverage_rate: 89, total_frictions: 7, open_gaps_count: 1 },
                friction_steps: [
                    { id: 'fs-1', step_index: 2, step_label: 'Validation de l’avoir multi-devises', channel: 'web', context: 'erp.atelier-sieni.com', hits_count: 25, friction_rate: 16 },
                ],
                unanswered_gaps: [
                    { id: 'ug-1', query_text: 'Fusionner deux fiches entreprises doublons', occurrences: 3, channel: 'web', context: 'app.hubspot.com', last_seen_at: NOW_UNIX - 3600 },
                ],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/roleplay-attempts') {
        return json({
            data: [
                {
                    id: 'rp-1',
                    learner_name: 'Marc Kouadio',
                    learner_email: 'marc@atelier-sieni.com',
                    persona_name: 'Directrice financière',
                    course_title: COURSES[0].title,
                    lesson_title: 'Mise en situation orale : litige facture fournisseur',
                    score: 88,
                    passed: true,
                    duration_seconds: 195,
                    summary: 'Excellente vérification du bon de réception et explication claire de l’avoir partiel.',
                    created_at: '2026-12-17T15:40:00Z',
                },
            ],
        });
    }

    // --- Workstations, Cloud Sessions & Chrome Agent ---
    if (p === '/api/workspaces/ws-1/workstations') {
        return json({
            data: [
                {
                    id: 'wk-1',
                    name: 'POSTE-COMPTA-01',
                    os: 'Windows 11 Pro',
                    agent_version: '2.4.0',
                    online: true,
                    paired: true,
                    revoked: false,
                    state: 'online',
                    status: 'online',
                    busy: false,
                    last_seen_at: NOW_UNIX - 60,
                    capabilities: ['web', 'excel', 'desktop'],
                },
            ],
            summary: { total: 1, online: 1, offline: 0, busy: 0, queued_requests: 0, success_rate_7d: 98, runs_7d: 24 },
        });
    }
    if (p === '/api/workspaces/ws-1/workstations/forbidden') return json({ data: [] });
    if (p === '/api/workspaces/ws-1/training-requests') return json({ data: [] });
    if (p === '/api/workspaces/ws-1/cloud-sessions') {
        return json({
            data: [
                {
                    id: 'cs-1',
                    name: 'Odoo 18 — Pré-production Comptabilité',
                    domain: 'erp.atelier-sieni.com',
                    target_url: 'https://erp.atelier-sieni.com/web',
                    status: 'ready',
                    auth_state: 'authenticated',
                    updated_at: NOW_UNIX - 3600,
                    created_at: NOW_UNIX - 5 * DAY_S,
                },
            ],
            quota: { discovery_mode: false, used: 6, monthly_limit: null, remaining: null },
        });
    }
    if (p === '/api/workspaces/ws-1/chrome-agent') {
        return json({
            data: {
                connected: true,
                enabled: true,
                tabs: [{ tab_id: 101, host: 'erp.atelier-sieni.com', title: 'Odoo 18 — Factures fournisseurs' }],
            },
        });
    }

    // --- Company Settings, SSO/SCIM, MCP, Announcements, Reminders, xAPI, Integrations ---
    if (p === '/api/workspaces/ws-1/support-visits') return json({ data: [] });
    if (p === '/api/workspaces/ws-1/sso') {
        return json({
            data: {
                entitled: true,
                enabled: true,
                provider: 'oidc',
                tenant_id: 'atelier-sieni.onmicrosoft.com',
                allowed_domains: ['atelier-sieni.com'],
                default_role: 'learner',
                enforce_sso: false,
            },
        });
    }
    if (p === '/api/workspaces/ws-1/scim/tokens') {
        return json({
            data: {
                entitled: true,
                tokens: [{ id: 'scim-1', prefix: 'scim_live_8f4a', label: 'Entra ID Provisioning', last_used_at: NOW_UNIX - 3600, created_at: NOW_UNIX - 45 * DAY_S }],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/onboarding-rules') return json({ data: [] });
    if (p === '/api/workspaces/ws-1/privacy') return json({ data: { entitled: true, auto_pii_blur: true } });
    if (p === '/api/workspaces/ws-1/mcp-tokens') {
        return json({
            data: {
                entitled: true,
                endpoint: 'https://app.demobox.app/api/mcp',
                tokens: [{ id: 'mcp-1', prefix: 'mcp_live_3c9d', label: 'Claude Desktop — Direction', scopes: ['read'], last_used_at: NOW_UNIX - 1800, created_at: NOW_UNIX - 17 * DAY_S }],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/announcements') {
        return json({
            data: [
                { id: 'ann-1', title: 'Passage à Odoo 18 finalisé', body: 'Merci de suivre la formation « Facturation fournisseurs & avoirs » avant vendredi.', pinned: true, author: 'Yves Sieni', created_at: NOW_UNIX - 3 * DAY_S },
            ],
        });
    }
    if (p === '/api/workspaces/ws-1/reminders') {
        return json({
            data: {
                rule: { enabled: true, days_before: 3, days_after: 2 },
                defaults: { days_before: 3, days_after: 2 },
                message: 'Bonjour, pensez à finaliser votre formation assignée sur DemoBox.',
                history: [],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/xapi') {
        return json({
            data: {
                configured: false,
                config: { enabled: false, endpoint: '', auth_type: 'basic', auth_username: '', updated_at: null },
                summary: { sent: 0, failed: 0, pending: 0 },
                deliveries: [],
                logs: [],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/integrations/composio') {
        return json({
            data: {
                configured: true,
                entitled: true,
                connections: [
                    { id: 'conn-1', toolkit: 'hubspot', name: 'HubSpot CRM', status: 'active', connected_at: '2026-12-02T11:00:00Z' },
                    { id: 'conn-2', toolkit: 'slack', name: 'Slack Entreprise', status: 'active', connected_at: '2026-12-05T15:30:00Z' },
                ],
                usage: { calls: 142, chat_calls: 98, cost_usd: 1.42 },
                logs: [],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/integrations/composio/catalog') {
        return json({
            data: {
                items: [
                    { slug: 'hubspot', name: 'HubSpot CRM', category: 'CRM', description: 'Synchroniser les prospects, contacts et comptes-rendus de démos Live.', connected: true },
                    { slug: 'slack', name: 'Slack', category: 'Communication', description: 'Notifier les équipes lors des nouvelles formations et attestations.', connected: true },
                    { slug: 'googlecalendar', name: 'Google Calendar', category: 'Agenda', description: 'Planifier automatiquement des rendez-vous depuis vos Agents Live.', connected: false },
                    { slug: 'notion', name: 'Notion', category: 'Connaissances', description: 'Importer vos pages wiki internes dans la Base de connaissances.', connected: false },
                ],
                categories: ['CRM', 'Communication', 'Agenda', 'Connaissances'],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/integrations/composio/tools') return json({ data: [] });

    // --- Sales (Marketplace Seller) ---
    if (p === '/api/workspaces/ws-1/sales') {
        return json({
            data: {
                may_edit_account: true,
                account: {
                    kind: 'bank',
                    bank_name: 'SGCI Côte d’Ivoire',
                    bank_code: 'SGCI',
                    account_number: 'CI93 •••• •••• 4821',
                    account_name: 'ATELIER SIENI SAS',
                    updated_at: NOW_UNIX - 20 * DAY_S,
                },
                summary: {
                    every: 'month',
                    refund_days: 14,
                    sold: 1450000,
                    commission: 145000,
                    fees: 29000,
                    net: 1276000,
                    waiting: 140000,
                    due: 316000,
                    paying: 0,
                    paid: 820000,
                },
                payouts: [
                    { id: 'pay-1', created_at: NOW_UNIX - 15 * DAY_S, recipient: 'SGCI •••• 4821', amount: 820000, status: 'success' },
                ],
                sales: [
                    { paid_at: NOW_UNIX - 4 * DAY_S, title: COURSES[0].title, buyer: 'AfricPay FinTech', price: 75000, list_price: 75000, commission: 7500, fees: 1500, net: 66000, state: 'due' },
                    { paid_at: NOW_UNIX - 18 * DAY_S, title: COURSES[2].title, buyer: 'LogiPort Abidjan', price: 50000, list_price: 50000, commission: 5000, fees: 1000, net: 44000, state: 'in_payout' },
                ],
            },
        });
    }
    if (p === '/api/workspaces/ws-1/payout-account/banks') {
        return json({
            data: [
                { code: 'SGCI', name: 'SGCI Côte d’Ivoire', kind: 'bank' },
                { code: 'WAVE', name: 'Wave Mobile Money', kind: 'mobile_money' },
            ],
        });
    }

    // --- Learner Space: Catalogue, LearnCourse, LearnPath, Live Agents, Assistant ---
    if (p === '/api/workspaces/ws-1/catalogue') {
        return json({ data: COURSES.filter((c) => c.status === 'published') });
    }
    if (p === '/api/workspaces/ws-1/catalogue/paths') {
        return json({ data: PATHS.filter((x) => x.status === 'published') });
    }
    const catPathMatch = p.match(/^\/api\/workspaces\/ws-1\/catalogue\/paths\/([^/]+)$/);
    if (catPathMatch) {
        const found = PATHS.find((x) => x.id === catPathMatch[1]) || PATHS[0];
        return json({ data: found });
    }
    const catCourseMatch = p.match(/^\/api\/workspaces\/ws-1\/catalogue\/([^/]+)$/);
    if (catCourseMatch && catCourseMatch[1] !== 'onboarding-agents') {
        return json({ data: buildCourseDetail(catCourseMatch[1]) });
    }
    if (p === '/api/workspaces/ws-1/catalogue/onboarding-agents') {
        return json({ data: WEBINARS.filter((w) => w.status === 'published') });
    }
    if (p === '/api/workspaces/ws-1/assistant/questions') {
        return json({
            data: [
                {
                    id: 'aq-1',
                    question: 'Quelle est la procédure exacte pour émettre un avoir fournisseur dans Odoo 18 ?',
                    answer: 'Depuis la facture fournisseur validée (`Comptabilité → Fournisseurs → Factures`), cliquez sur **Ajouter un avoir**, renseignez le motif comptable et la date, puis confirmez pour lettrer automatiquement la pièce.',
                    citations: [{ id: 'k-1', kind: 'sop', title: 'Procédure — Créer un avoir fournisseur dans Odoo' }],
                    created_at: NOW_UNIX - 3600,
                },
            ],
        });
    }

    // =========================================================================
    // Back-office Super-Admin (`/admin/api/*`)
    // =========================================================================
    if (p === '/admin/api/dashboard') {
        return json({
            setup: { plans: true, payments: true, company: true, claude: true, films: true, openai: true, openrouter: true, composio: true },
        });
    }
    if (p === '/admin/api/dashboard/figures') {
        return json({
            data: {
                active_days: 30,
                platform: {
                    teaching: 18,
                    courses: 42,
                    active: 312,
                    completed: 1460,
                    completed_recent: 194,
                    on_sale: 14,
                    sales: 68,
                    sold: 4850000,
                    commission: 485000,
                    due: 320000,
                    paid_out: 4045000,
                },
                companies: [
                    { id: 'ws-1', name: 'Atelier Sieni', members: 28, courses: 9, active: 24, completed: 142, on_sale: 4, sold: 1450000, commission: 145000 },
                    { id: 'ws-2', name: 'AfricPay FinTech', members: 64, courses: 14, active: 52, completed: 380, on_sale: 3, sold: 980000, commission: 98000 },
                    { id: 'ws-3', name: 'LogiPort Abidjan', members: 45, courses: 11, active: 39, completed: 295, on_sale: 2, sold: 640000, commission: 64000 },
                ],
            },
        });
    }
    if (p.startsWith('/admin/api/dashboard/figures/')) {
        return json({
            data: {
                active_days: 30,
                company: { id: 'ws-1', name: 'Atelier Sieni', members: 28, courses: 9, active: 24, completed: 142, on_sale: 4, sold: 1450000, commission: 145000 },
            },
        });
    }
    if (p === '/admin/api/plans/count') return json({ count: ADMIN_PLANS.length });
    if (p === '/admin/api/plans') return json({ data: ADMIN_PLANS });
    if (p.startsWith('/admin/api/plans/')) return json(ADMIN_PLANS[1]);
    if (p === '/admin/api/users') {
        return json({
            data: [
                { id: 'u-1', first_name: 'Yves', last_name: 'Sieni', email: 'yves@atelier-sieni.com', role: 'admin', status: 1, is_email_verified: true, created_at: NOW_UNIX - 30 * DAY_S },
                { id: 'u-2', first_name: 'Amina', last_name: 'Koné', email: 'amina@atelier-sieni.com', role: 'user', status: 1, is_email_verified: true, created_at: NOW_UNIX - 20 * DAY_S },
                { id: 'u-3', first_name: 'Marc', last_name: 'Kouadio', email: 'marc@atelier-sieni.com', role: 'user', status: 1, is_email_verified: true, created_at: NOW_UNIX - 10 * DAY_S },
            ],
        });
    }
    if (p.startsWith('/admin/api/users') && p.endsWith('/count')) return json({ count: 486 });
    if (p.startsWith('/admin/api/users/')) {
        return json({ id: 'u-1', first_name: 'Yves', last_name: 'Sieni', email: 'yves@atelier-sieni.com', role: 'admin', status: 1, is_email_verified: true, workspaces: [WORKSPACE], created_at: NOW_UNIX - 30 * DAY_S });
    }
    if (p === '/admin/api/workspaces') {
        return json({
            data: [
                { id: 'ws-1', name: 'Atelier Sieni', is_personal: false, owner: WORKSPACE.owner, users_count: 28, subscription: WORKSPACE.subscription, created_at: NOW_UNIX - 60 * DAY_S },
                { id: 'ws-2', name: 'AfricPay FinTech', is_personal: false, owner: { id: 'u-9', first_name: 'Koffi', last_name: 'Assi', name: 'Koffi Assi', email: 'koffi@africpay.ci' }, users_count: 64, subscription: { id: 'sub-2', status: 'active', plan: ADMIN_PLANS[2] }, created_at: NOW_UNIX - 45 * DAY_S },
            ],
        });
    }
    if (p.startsWith('/admin/api/workspaces') && p.endsWith('/count')) return json({ count: 34 });
    if (p.startsWith('/admin/api/workspaces/')) {
        return json({ ...WORKSPACE, credits: { available: 4200, plan: 5000, added: 500 } });
    }
    if (p === '/admin/api/subscriptions') {
        return json({
            data: [
                { id: 'sub-1', status: 'active', workspace: { id: 'ws-1', name: 'Atelier Sieni' }, plan: { id: 'plan-pro', title: 'Pro', billing_cycle: 'monthly' }, created_at: NOW_UNIX - 30 * DAY_S, paid_until: NOW_UNIX + 18 * DAY_S },
                { id: 'sub-2', status: 'active', workspace: { id: 'ws-2', name: 'AfricPay FinTech' }, plan: { id: 'plan-ent', title: 'Entreprise', billing_cycle: 'monthly' }, created_at: NOW_UNIX - 25 * DAY_S, paid_until: NOW_UNIX + 22 * DAY_S },
            ],
        });
    }
    if (p.startsWith('/admin/api/subscriptions') && p.endsWith('/count')) return json({ count: 29 });
    if (p.startsWith('/admin/api/subscriptions/')) {
        return json({
            id: 'sub-1',
            status: 'active',
            workspace: { id: 'ws-1', name: 'Atelier Sieni' },
            plan: { id: 'plan-pro', title: 'Pro', billing_cycle: 'monthly' },
            order: { id: 'ord-1', total: 290000, currency: { code: 'XOF' }, created_at: NOW_UNIX - 30 * DAY_S },
            created_at: NOW_UNIX - 30 * DAY_S,
            paid_until: NOW_UNIX + 18 * DAY_S,
        });
    }
    if (p === '/admin/api/orders') {
        return json({
            data: [
                { id: 'ord-1', number: 'DBX-2026-0142', status: 'completed', total: 290000, currency: { code: 'XOF' }, workspace: { id: 'ws-1', name: 'Atelier Sieni' }, plan: { title: 'Pro', billing_cycle: 'monthly' }, created_at: NOW_UNIX - 4 * DAY_S },
                { id: 'ord-2', number: 'DBX-2026-0141', status: 'completed', total: 590000, currency: { code: 'XOF' }, workspace: { id: 'ws-2', name: 'AfricPay FinTech' }, plan: { title: 'Entreprise', billing_cycle: 'monthly' }, created_at: NOW_UNIX - 6 * DAY_S },
            ],
        });
    }
    if (p.startsWith('/admin/api/orders') && p.endsWith('/count')) return json({ count: 142 });
    if (p.startsWith('/admin/api/orders/')) {
        return json({
            id: 'ord-1',
            number: 'DBX-2026-0142',
            status: 'completed',
            total: 290000,
            subtotal: 290000,
            discount: 0,
            currency: { code: 'XOF' },
            workspace: { id: 'ws-1', name: 'Atelier Sieni' },
            plan: { id: 'plan-pro', title: 'Pro', billing_cycle: 'monthly' },
            created_at: NOW_UNIX - 4 * DAY_S,
        });
    }
    if (p === '/admin/api/coupons') {
        return json({
            data: [
                { id: 'cp-1', code: 'PILOTE2027', title: 'Remise lancement Pilote', discount_type: 'percentage', amount: 2000, status: 1, redemption_count: 8, cycle_limit: 3, created_at: NOW_UNIX - 30 * DAY_S },
            ],
        });
    }
    if (p.startsWith('/admin/api/coupons') && p.endsWith('/count')) return json({ count: 1 });
    if (p.startsWith('/admin/api/coupons/')) {
        return json({
            id: 'cp-1',
            code: 'PILOTE2027',
            title: 'Remise lancement Pilote',
            discount_type: 'percentage',
            amount: 2000,
            status: 1,
            redemption_count: 8,
            cycle_limit: 3,
            created_at: NOW_UNIX - 30 * DAY_S,
        });
    }
    if (p === '/admin/api/market/listings') return json({ data: { submitted: [], live: [] } });
    if (p === '/admin/api/market/refunds') return json({ data: { days: 14, requested: [], decided: [] } });
    if (p === '/admin/api/market/payouts') return json({ data: [] });
    if (p === '/admin/api/market/categories') return json({ data: [{ id: 'mc-1', name: 'ERP & Finance', slug: 'erp-finance', courses_count: 6 }] });
    if (p === '/admin/api/moderation') return json({ data: { reported: [], hidden: [], listings: [], journal: [], late_days: 7 } });
    if (p === '/admin/api/audit') {
        return json({
            data: [
                {
                    id: 'aud-1',
                    type: 'course.published',
                    outcome: 'success',
                    at: NOW_UNIX - 3600,
                    actor: { type: 'user', name: 'Yves Sieni' },
                    company: { id: 'ws-1', name: 'Atelier Sieni' },
                    subject: { name: 'Facturation fournisseurs & avoirs dans Odoo 18' },
                    metadata: { version: 2 },
                },
                {
                    id: 'aud-2',
                    type: 'sop.published',
                    outcome: 'success',
                    at: NOW_UNIX - 7200,
                    actor: { type: 'user', name: 'Amina Koné' },
                    company: { id: 'ws-1', name: 'Atelier Sieni' },
                    subject: { name: 'Procédure — Créer un avoir fournisseur dans Odoo' },
                    metadata: { version: 2 },
                },
            ],
            next: null,
        });
    }
    if (p === '/admin/api/audit/verify') return json({ data: { ok: true, checked: 2 } });
    if (p === '/admin/api/cms/articles') {
        return json({
            data: [
                { id: 'art-1', section: 'guides', kind: 'guide', slug: 'creer-premier-tutoriel-ia', public_path: '/guides/creer-premier-tutoriel-ia', title: 'Créer son premier tutoriel logiciel filmé par IA', status: 'published', category: 'Démarrage', updated_at: NOW_UNIX - 2 * DAY_S },
                { id: 'art-2', section: 'aide', kind: 'help', slug: 'configurer-cloud-capture', public_path: '/aide/configurer-cloud-capture', title: 'Connecter une session Cloud Capture sans extension', status: 'published', category: 'Capture', updated_at: NOW_UNIX - 5 * DAY_S },
            ],
        });
    }
    if (p.startsWith('/admin/api/cms/articles/')) {
        return json({
            data: {
                id: 'art-1',
                section: 'aide',
                kind: 'guide',
                slug: 'creer-premier-tutoriel-ia',
                public_path: '/aide/creer-premier-tutoriel-ia',
                title: 'Créer son premier tutoriel logiciel filmé par IA',
                excerpt: 'De la description en langage naturel au montage final avec voix off.',
                body_markdown: '# Créer son premier tutoriel\n\nDécrivez simplement la tâche métier dans le Chat DemoBox.',
                status: 'published',
                category: 'Démarrage',
            },
        });
    }
    if (p === '/admin/api/contacts/counts') return json({ counts: { new: 3, open: 5, closed: 18 } });
    if (p === '/admin/api/contacts') {
        return json({
            data: [
                { id: 'cnt-1', name: 'Fatou Diallo', email: 'f.diallo@banque-atlantique.ci', company: 'Banque Atlantique', subject: 'Déploiement Entreprise 300 sièges', message: 'Bonjour, nous souhaitons organiser un pilote sur nos outils métiers.', status: 'new', created_at: NOW_UNIX - 7200 },
                { id: 'cnt-2', name: 'Olivier Yao', email: 'o.yao@logiport.ci', company: 'LogiPort Abidjan', subject: 'Connexion SSO Entra ID & SCIM', message: 'Pouvez-vous nous transmettre la fiche sécurité et conformité ?', status: 'new', created_at: NOW_UNIX - 18000 },
                { id: 'cnt-3', name: 'Nadia Béké', email: 'nadia@africpay.ci', company: 'AfricPay FinTech', subject: 'Agent Live pour l’onboarding client', message: 'Nous aimerions activer un Agent Live sur notre portail marchand.', status: 'new', created_at: NOW_UNIX - 36000 },
            ],
        });
    }
    if (p === '/admin/api/ai-models') {
        return json({
            models: [
                { key: 'demobox-fast', name: 'Rapide', provider: 'anthropic', model_id: 'claude-haiku-4-5', enabled: true, default_effort: 'low', efforts: ['low', 'medium'] },
                { key: 'demobox-standard', name: 'Équilibré', provider: 'anthropic', model_id: 'claude-sonnet-4-5', enabled: true, default_effort: 'medium', efforts: ['low', 'medium', 'high'] },
                { key: 'demobox-deep', name: 'Approfondi', provider: 'anthropic', model_id: 'claude-opus-4-5', enabled: true, default_effort: 'high', efforts: ['medium', 'high'] },
            ],
            providers: { anthropic: true, openai: true, openrouter: true },
        });
    }
    if (p === '/admin/api/ai-models/catalog') return json({ data: [], total: 0, fetched_at: NOW_UNIX });
    if (p === '/admin/api/credit-rates') {
        return json({
            rate_alerts: [],
            settings: { per_usd: 100, default_margin: 35 },
            lines: [
                { key: 'chat_standard', label: 'Conversation créateur (Équilibré)', unit: '1k tokens', cost_usd: 0.015, margin_pct: 35, credits: 2 },
                { key: 'tutorial_film', label: 'Tournage & montage tutoriel IA', unit: 'minute', cost_usd: 0.45, margin_pct: 35, credits: 60 },
            ],
            plans: [],
            journal: [],
            profitability: [
                { workspace_id: 'ws-1', name: 'Atelier Sieni', plan: 'Pro', revenue_xof: 290000, cost_xof: 42000, margin_pct: 85.5 },
            ],
        });
    }
    if (p === '/admin/api/workstations') {
        return json({
            data: [
                { id: 'wk-1', name: 'POSTE-COMPTA-01', workspace_id: 'ws-1', workspace_name: 'Atelier Sieni', os: 'Windows 11 Pro', agent_version: '2.4.0', online: true, status: 'online', busy: false, last_seen_at: NOW_UNIX - 60 },
            ],
        });
    }
    if (p === '/admin/api/settings') {
        return json({
            options: {
                site_name: 'DemoBox',
                currency: 'XOF',
                company_name: 'DemoBox SAS',
                support_email: 'contact@demobox.app',
            },
            currencies: [{ code: 'XOF', label: 'Franc CFA (XOF)' }, { code: 'EUR', label: 'Euro (EUR)' }],
        });
    }
    if (p === '/admin/api/voices') return json({ data: [{ key: 'openai', name: 'OpenAI Audio', configured: true }] });
    if (p === '/admin/api/options/composio/usage') return json({ data: { composio_available: true, companies: [] } });
    if (p === '/admin/api/knowledge') return json({ data: { reachable: true, points: 186, chunks: 186, waiting: 0, courses: 42, courses_waiting: 0, meaning: true } });
    if (p === '/admin/api/status') {
        return json({
            environment: 'prod',
            debug: false,
            cache: true,
            database: true,
            version: '2026.12',
            opcache: true,
            route_cache: true,
            subscriber_cache: true,
            asset_manifest: true,
            asset_version: 'vite-prod',
            file_uploads: true,
            upload_max_filesize: '128M',
            post_max_size: '128M',
            memory_limit: '512M',
            disk_free_space: '84 Go',
            disk_total_space: '120 Go',
            cron: { health: 'healthy', last_run_at: '2026-12-18T13:05:00Z' },
            backup: { fresh: true, at: '2026-12-18T02:00:00Z' },
            videos: { ffmpeg: true, queued: 0, failed: 0 },
            integrations: { claude: true, openai: true, openrouter: true, composio: true, paystack: true, mail_transport: 'smtp' },
        });
    }
    if (p.endsWith('/count')) return json({ count: 12 });
    return json({ data: [] });
}
