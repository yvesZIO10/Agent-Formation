/**
 * Self-contained vector icon catalog (24×24 stroke paths) with bilingual FR/EN keyword resolution.
 * Pure SVG primitives so icons export cleanly to SVG, PNG, PDF, and hand-drawn styles without external fonts.
 */

export const VISUAL_ICONS = {
    sparkles: {
        label: 'IA / Étincelle',
        keywords: 'ai ia magic spark sparkle auto intelligence generate assistant',
        paths: [
            'M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z',
            'M19 3v3M20.5 4.5h-3M5 17v3M6.5 18.5h-3',
        ],
    },
    users: {
        label: 'Équipe / Membres',
        keywords: 'users team members equipe membres groupe collaborateurs people community client',
        paths: [
            'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2',
            'M9 7a4 4 0 1 0 0 8 4 4 0 0 0 0-8z',
            'M22 21v-2a4 4 0 0 0-3-3.87',
            'M16 3.13a4 4 0 0 1 0 7.75',
        ],
    },
    user: {
        label: 'Utilisateur / Personne',
        keywords: 'user person personne profil avatar role manager lead',
        paths: [
            'M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2',
            'M12 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8z',
        ],
    },
    target: {
        label: 'Objectif / Cible',
        keywords: 'target goal objectif cible kpi focus aim strategy strategie',
        paths: [
            'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20z',
            'M12 6a6 6 0 1 0 0 12 6 6 0 0 0 0-12z',
            'M12 10a2 2 0 1 0 0 4 2 2 0 0 0 0-4z',
        ],
    },
    rocket: {
        label: 'Lancement / Croissance',
        keywords: 'rocket launch lancement demarrage start deploy deploiement growth',
        paths: [
            'M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z',
            'M12 15l-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z',
            'M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0',
            'M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5',
        ],
    },
    workflow: {
        label: 'Workflow / Flux',
        keywords: 'workflow flow flux process processus automation automatisation n8n pipeline',
        paths: [
            'M3 3h6v6H3z',
            'M15 15h6v6h-6z',
            'M9 6h4a2 2 0 0 1 2 2v7',
        ],
    },
    check: {
        label: 'Validation / Succès',
        keywords: 'check valid validation done ok success succes qualite controle approuve',
        paths: [
            'M20 6L9 17l-5-5',
        ],
    },
    'check-circle': {
        label: 'Vérifié / Terminé',
        keywords: 'check-circle verified complete termine conforme checklist',
        paths: [
            'M22 11.08V12a10 10 0 1 1-5.93-9.14',
            'M22 4L12 14.01l-3-3',
        ],
    },
    lightbulb: {
        label: 'Idée / Innovation',
        keywords: 'idea idee lightbulb innovation brainstorm concept insight creativite',
        paths: [
            'M15 14c.2-1 .7-1.7 1.5-2.5 1-.9 1.5-2.2 1.5-3.5A6 6 0 0 0 6 8c0 1 .2 2.2 1.5 3.5.7.7 1.3 1.5 1.5 2.5',
            'M9 18h6M10 22h4',
        ],
    },
    inbox: {
        label: 'Entrée / Réception',
        keywords: 'inbox entree reception brief form formulaire trigger declencheur mail',
        paths: [
            'M22 12h-6l-2 3h-4l-2-3H2',
            'M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z',
        ],
    },
    send: {
        label: 'Envoi / Diffusion',
        keywords: 'send envoyer share partager publish publier diffusion notification',
        paths: [
            'M22 2L11 13',
            'M22 2l-7 20-4-9-9-4 20-7z',
        ],
    },
    coins: {
        label: 'Finance / Budget',
        keywords: 'money argent finance budget contribution paiement pay revenue cout prix tontine',
        paths: [
            'M8 8a6 6 0 1 0 0 12 6 6 0 0 0 0-12z',
            'M18.09 10.37A6 6 0 1 1 10.34 18',
            'M7 6h1v4',
            'M16.71 13.88l.7.71-2.82 2.82',
        ],
    },
    chart: {
        label: 'Analytique / Données',
        keywords: 'chart data analytics donnees graphique stats kpi mesure reporting resultat',
        paths: [
            'M3 3v18h18',
            'M18 17V9M13 17V5M8 17v-3',
        ],
    },
    trending: {
        label: 'Croissance / Tendance',
        keywords: 'trending growth progression hausse performance evolution roi',
        paths: [
            'M22 7l-8.5 8.5-5-5L2 17',
            'M16 7h6v6',
        ],
    },
    shield: {
        label: 'Sécurité / Conformité',
        keywords: 'shield security securite conformite compliance protection regle gouvernance',
        paths: [
            'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
            'M9 12l2 2 4-4',
        ],
    },
    clock: {
        label: 'Temps / Délai',
        keywords: 'clock time temps delai sla schedule planning calendrier duree etape',
        paths: [
            'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20z',
            'M12 6v6l4 2',
        ],
    },
    calendar: {
        label: 'Calendrier / Jalons',
        keywords: 'calendar calendrier date jalon milestone roadmap tour cycle',
        paths: [
            'M3 6h18v15H3z',
            'M16 2v4M8 2v4M3 10h18',
        ],
    },
    file: {
        label: 'Document / SOP',
        keywords: 'file document doc sop guide procedure rapport contrat brief note',
        paths: [
            'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z',
            'M14 2v6h6M8 13h8M8 17h5',
        ],
    },
    layers: {
        label: 'Architecture / Niveaux',
        keywords: 'layers couches stack architecture structure niveaux module plateforme',
        paths: [
            'M12 2L2 7l10 5 10-5-10-5z',
            'M2 17l10 5 10-5',
            'M2 12l10 5 10-5',
        ],
    },
    settings: {
        label: 'Configuration / Outil',
        keywords: 'settings config configuration outil tool parametre systeme technique',
        paths: [
            'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8z',
            'M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41',
        ],
    },
    database: {
        label: 'Base de données',
        keywords: 'database bdd stockage storage data crm erp connaissances rag',
        paths: [
            'M12 3c-4.97 0-9 1.34-9 3s4.03 3 9 3 9-1.34 9-3-4.03-3-9-3z',
            'M3 6v12c0 1.66 4.03 3 9 3s9-1.34 9-3V6',
            'M3 12c0 1.66 4.03 3 9 3s9-1.34 9-3',
        ],
    },
    message: {
        label: 'Communication / Chat',
        keywords: 'message chat discussion slack support client avis feedback question',
        paths: [
            'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z',
        ],
    },
    mail: {
        label: 'Email / Courriel',
        keywords: 'mail email gmail courriel message contact newsletter',
        paths: [
            'M3 5h18v14H3z',
            'M3 7l9 6 9-6',
        ],
    },
    globe: {
        label: 'Web / Réseau',
        keywords: 'globe web internet site reseau international marche world api',
        paths: [
            'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20z',
            'M2 12h20',
            'M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z',
        ],
    },
    zap: {
        label: 'Action / Rapide',
        keywords: 'zap action energie rapide fast trigger automatiser boost',
        paths: [
            'M13 2L3 14h9l-1 8 10-12h-9l1-8z',
        ],
    },
    alert: {
        label: 'Risque / Alerte',
        keywords: 'alert warning risque probleme blocage erreur incident attention escalade',
        paths: [
            'M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z',
            'M12 9v4M12 17h.01',
        ],
    },
    search: {
        label: 'Analyse / Recherche',
        keywords: 'search recherche analyse audit diagnostic explorer inspecter decouverte',
        paths: [
            'M11 3a8 8 0 1 0 0 16 8 8 0 0 0 0-16z',
            'M21 21l-4.35-4.35',
        ],
    },
    award: {
        label: 'Qualité / Résultat',
        keywords: 'award trophee recompense certification excellence meilleur top',
        paths: [
            'M12 3a6 6 0 1 0 0 12 6 6 0 0 0 0-12z',
            'M8.21 13.89L7 23l5-3 5 3-1.21-9.12',
        ],
    },
    book: {
        label: 'Formation / Savoir',
        keywords: 'book livre formation apprentissage cours connaissance onboarding guide',
        paths: [
            'M4 19.5A2.5 2.5 0 0 1 6.5 17H20',
            'M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z',
        ],
    },
    compass: {
        label: 'Vision / Direction',
        keywords: 'compass boussole vision direction cap orientation feuille route',
        paths: [
            'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20z',
            'M16.24 7.76l-2.12 6.36-6.36 2.12 2.12-6.36 6.36-2.12z',
        ],
    },
    cpu: {
        label: 'Moteur / IA / Tech',
        keywords: 'cpu moteur engine tech systeme serveur algorithme modele llm',
        paths: [
            'M5 5h14v14H5z',
            'M9 9h6v6H9z',
            'M9 1v4M15 1v4M9 19v4M15 19v4M1 9h4M1 15h4M19 9h4M19 15h4',
        ],
    },
    flag: {
        label: 'Étape / Jalon',
        keywords: 'flag drapeau jalon milestone objectif priorite phase',
        paths: [
            'M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z',
            'M4 22v-7',
        ],
    },
    heart: {
        label: 'Satisfaction / Valeur',
        keywords: 'heart coeur satisfaction fidele engagement valeur humain',
        paths: [
            'M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z',
        ],
    },
    link: {
        label: 'Connexion / Intégration',
        keywords: 'link lien connexion integration connecteur pont sync',
        paths: [
            'M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71',
            'M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71',
        ],
    },
    lock: {
        label: 'Accès / Droits',
        keywords: 'lock cadenas acces droits permission prive confidentialite',
        paths: [
            'M5 11h14v10H5z',
            'M7 11V7a5 5 0 0 1 10 0v4',
        ],
    },
    repeat: {
        label: 'Cycle / Récurrence',
        keywords: 'repeat cycle boucle iteration continu amelioration boucle',
        paths: [
            'M17 1l4 4-4 4',
            'M3 11V9a4 4 0 0 1 4-4h14',
            'M7 23l-4-4 4-4',
            'M21 13v2a4 4 0 0 1-4 4H3',
        ],
    },
    star: {
        label: 'Clé / Priorité',
        keywords: 'star etoile favori cle priorite important premium',
        paths: [
            'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z',
        ],
    },
    briefcase: {
        label: 'Métier / Entreprise',
        keywords: 'briefcase business entreprise metier projet commercial vente',
        paths: [
            'M3 7h18v13H3z',
            'M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2',
        ],
    },
    filter: {
        label: 'Filtre / Qualification',
        keywords: 'filter filtre entonnoir funnel tri qualification selection',
        paths: [
            'M22 3H2l8 9.46V19l4 2v-8.54L22 3z',
        ],
    },
    git: {
        label: 'Branche / Décision',
        keywords: 'git branch branche decision condition choix option bifurcation',
        paths: [
            'M6 3v12',
            'M18 6a3 3 0 1 0 0 6 3 3 0 0 0 0-6z',
            'M6 15a3 3 0 1 0 0 6 3 3 0 0 0 0-6z',
            'M18 12a9 9 0 0 1-9 9',
        ],
    },
};

export const VISUAL_ICON_KEYS = Object.keys(VISUAL_ICONS);

/** Resolve any icon name or French/English keyword phrase to a guaranteed valid icon key. */
export function resolveVisualIcon(query, fallbackIndex = 0) {
    const clean = String(query || '').trim().toLowerCase()
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    if (clean && VISUAL_ICONS[clean]) return clean;

    if (clean) {
        const tokens = clean.split(/[^a-z0-9]+/).filter((t) => t.length >= 3);
        let bestKey = null;
        let bestScore = 0;
        for (const [key, def] of Object.entries(VISUAL_ICONS)) {
            const hayWords = `${key} ${def.keywords} ${def.label}`.toLowerCase()
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .split(/[^a-z0-9]+/)
                .filter(Boolean);
            let score = 0;
            tokens.forEach((tok, idx) => {
                const weight = idx < 2 ? 2 : 1; // Early/label tokens matter more than trailing description words
                const stem = tok.endsWith('s') && tok.length >= 4 ? tok.slice(0, -1) : tok;
                if (key === tok || key === stem) {
                    score += 8 * weight;
                } else if (hayWords.some((w) => w === tok || w === stem)) {
                    score += 5 * weight;
                } else if (stem.length >= 6 && hayWords.some((w) => w.startsWith(stem.slice(0, 6)))) {
                    score += 2 * weight;
                }
            });
            if (score > bestScore) {
                bestScore = score;
                bestKey = key;
            }
        }
        if (bestKey) return bestKey;
    }

    const defaults = ['sparkles', 'workflow', 'users', 'target', 'lightbulb', 'check-circle', 'layers', 'rocket'];
    return defaults[Math.abs(fallbackIndex) % defaults.length];
}

/** Search icons for the interactive icon swap popover. */
export function searchVisualIcons(query = '') {
    const q = String(query || '').trim().toLowerCase()
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    return VISUAL_ICON_KEYS.filter((key) => {
        if (!q) return true;
        const def = VISUAL_ICONS[key];
        const hay = `${key} ${def.label} ${def.keywords}`.toLowerCase()
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        return hay.includes(q);
    }).map((key) => ({ key, ...VISUAL_ICONS[key] }));
}
