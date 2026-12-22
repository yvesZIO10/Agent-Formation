import { __ } from '../base/translate';

/** Six subjects a film often starts from: each fills the request; the format and the length stay automatic. The film studio makes the film. */
export const ARCADE_USE_CASE_PILLS = () => [
    {
        id: 'launch-video',
        templateId: 'launch-video',
        label: 'Vidéo de lancement',
        creationMode: 'capsule',
        prompt: 'Crée une vidéo de lancement de notre produit : accroche visuelle forte, démonstration animée des bénéfices clés et appel à l\'action final.',
    },
    {
        id: 'changelog',
        templateId: 'product-announcement',
        label: 'Nouveautés',
        creationMode: 'capsule',
        prompt: 'Crée une vidéo de nouveautés annonçant nos dernières nouveautés produit : ce qui change, démonstration rapide des écrans clés et impact concret pour les utilisateurs.',
    },
    {
        id: 'talking-head',
        templateId: 'product-explainer',
        label: 'Présentation guidée',
        creationMode: 'capsule',
        prompt: 'Crée une vidéo explicative humaine et rythmée présentant notre produit, avec narration voix off naturelle, titres clairs et vues produit.',
    },
    {
        id: 'how-to-tutorial',
        templateId: 'prompt-walkthrough',
        label: 'Tutoriel pas à pas',
        creationMode: 'tutorial',
        prompt: 'Crée un tutoriel pas à pas montrant comment accomplir cette tâche clé dans notre logiciel, étape par étape avec zoom sur les clics et explications claires : ',
    },
    {
        id: 'article-to-video',
        templateId: 'product-story',
        label: 'Article en vidéo',
        creationMode: 'capsule',
        prompt: 'Transforme cet article ou cette documentation en une vidéo structurée, visuelle et dynamique résumant les idées principales à retenir : ',
    },
    {
        id: 'script',
        templateId: 'brand-film',
        label: 'Script',
        creationMode: 'capsule',
        prompt: 'Rédige puis mets en scène un script vidéo structuré (accroche, démonstration des bénéfices, preuve et conclusion) à partir de ces notes : ',
    },
];

/**
 * All 14 official built-in video templates from Arcade.software
 * (`docs.arcade.software/kb/ai-video/ai-video/templates`), each paired with its own
 * playable MP4 motion preview (`/videos/templates/<id>.mp4`) and matching WebP poster (`/images/templates/<id>.webp`).
 */
export const examples = () => [
    { title: __('Onboarding of a new accountant'), text: __('Five short tutorials on the accounting software: sign in, enter an invoice, find a supplier, export the ledger, close the month.') },
    { title: __('A new version of the ERP'), text: __('The agent replays the tutorials on the new version, shows the screens that changed, and records again only those steps.') },
    { title: __('A procedure for the help desk'), text: __('A step-by-step guide with its screenshots, to send to an employee who asks how to reset a password.') },
];
