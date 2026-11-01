import cinemaCatalogue from '../../../../config/studio/cinema.json';
import { __ } from '../base/translate';

const amount = (value, label) => {
    if (String(value ?? '').trim() === '' || !Number.isFinite(Number(value)) || Number(value) < 0) throw new Error(__('Enter the “:label” rate. An unknown value doesn’t count as zero.').replace(':label', label));
    return Number(value);
};

/**
 * Les actions d'écriture qu'on peut publier sans passer par le JSON.
 *
 * Elles travaillent toutes sur une source que l'utilisateur a confirmee pour
 * sa demande : d'où le `source_index` que le moteur lit avant de brancher sur
 * le bon handler. Une écriture ne peut jamais être `read_only` — le serveur
 * refuse la publication — donc chacune passe par le mode d'autorisation.
 */
export const WRITE_TOOLS = [
    {
        id: 'fill_work_folder', handler: 'work_system',
        label: 'Fill in the work folder',
        description: 'Écrire les informations structurées dans le dossier client sélectionné (pas un dossier projet) : des blocs « phase » (sous-dossiers), puis chaque tâche, check-list, échéance, décision, risque, note ou livrable comme un bloc à part dont parent_key est la clé de sa phase.',
        price: 'writing to the work folder',
        // Un « blueprint » décrit par { type: 'object' } seul laissait le modèle
        // deviner un format que le serveur valide ensuite (WorkSystemBlueprintValidator).
        parameters: {
            type: 'object',
            properties: {
                source_index: { type: 'integer', minimum: 0 },
                blueprint: {
                    type: 'object',
                    properties: {
                        title: { type: 'string', minLength: 1, maxLength: 255 },
                        summary: { type: 'string', maxLength: 1000 },
                        blocks: {
                            type: 'array', minItems: 1, maxItems: 80,
                            items: {
                                type: 'object',
                                properties: {
                                    key: { type: 'string', maxLength: 120 },
                                    type: { type: 'string', enum: ['phase', 'task', 'checklist', 'note', 'document', 'deliverable', 'contact_role', 'deadline', 'decision', 'risk', 'resource'] },
                                    title: { type: 'string', minLength: 1, maxLength: 255 },
                                    description: { type: 'string', maxLength: 3000 },
                                    parent_key: { type: 'string', maxLength: 120 },
                                    due_at: { type: 'string', maxLength: 80 },
                                    items: { type: 'array', maxItems: 50, items: { type: 'string', maxLength: 500 } },
                                },
                                required: ['type', 'title'], additionalProperties: false,
                            },
                        },
                    },
                    required: ['title', 'blocks'], additionalProperties: false,
                },
            },
            required: ['source_index', 'blueprint'], additionalProperties: false,
        },
    },
    {
        id: 'render_deliverable', handler: 'render_template',
        label: 'Produce a deliverable from a template',
        description: 'Remplir un modèle de document du preset sélectionné et déposer le livrable.',
        price: 'producing a deliverable',
        parameters: {
            type: 'object',
            properties: {
                source_index: { type: 'integer', minimum: 0 },
                template_id: { type: 'string', maxLength: 100 },
                title: { type: 'string', maxLength: 200 },
                data: { type: 'object' },
            },
            required: ['source_index'], additionalProperties: false,
        },
    },
];

/**
 * Ce que le Studio ajoute à l'invite, offert aux Agents : un style (#wax…), les
 * choix Cinéma (le catalogue partagé avec le serveur) et le prompt négatif.
 */
// La palette admet aussi « custom:<id> » avec paletteColors : pas de liste fermée pour elle.
const CINEMA = Object.fromEntries(cinemaCatalogue.groups.map(group => [group.key, group.key === 'palette' ? { type: 'string', maxLength: 60 } : { type: 'string', enum: group.options.map(o => o.value) }]));
const STUDIO_PROPERTIES = {
    style: { type: 'string', maxLength: 100, description: 'Un style du Studio (#wax, #maquis…) : list_media_models kind style.' },
    cinema: { type: 'object', description: 'Choix Cinéma du Studio (caméra, objectif, focale, ouverture, plan, pellicule, look, lumière, palette) : list_media_models kind cinema.',
        properties: { ...CINEMA, paletteColors: { type: 'array', items: { type: 'string', maxLength: 7 }, maxItems: 12 } }, additionalProperties: false },
    negative_prompt: { type: 'string', maxLength: 2000, description: 'Ce qu’il faut éviter, si le modèle l’accepte (negative_prompt dans la liste des modèles).' },
    preset: { type: 'string', maxLength: 100, description: 'Un préréglage du Studio (list_media_models kind preset), par son titre ou son id : ouvert, son invite précède la tienne ; verrouillé, il impose aussi son modèle et ses réglages.' },
    brief_override: { type: 'string', maxLength: 300, description: 'Seulement si la personne a fixé des réglages du Studio dans le chat : pourquoi tu t’en écartes (autre modèle ou réglages). Sans lui, ses réglages s’imposent.' },
};

/** Les entrées du Studio : des take_id de ce travail ou des fichiers que la personne a confiés (ses sources). */
const IDS = { type: 'array', maxItems: 16, items: { type: 'string', maxLength: 64 } };
const MEDIA = { type: 'object', additionalProperties: IDS,
    description: 'Entrées nommées du modèle (media dans la liste des modèles : video, audio, mask, garment_image…), chacune une liste d’identifiants.' };

/**
 * Générer des images et des vidéos (fal). Sans tarif à saisir : chaque
 * génération se réserve et se facture au tarif de son modèle, dans le
 * plafond du travail (MissionMedia).
 */
export const MEDIA_TOOLS = {
    list_media_models: {
        handler: 'media_models', read_only: true, credits: 0, label: 'View image and video models',
        description: 'Liste les modèles d’image, de vidéo ou de musique permis, avec leurs réglages (durée, format, résolution…) et leur coût de base ; les voix disponibles (kind voice, language facultatif, ex. fr) ; les styles du Studio (kind style) ; les choix Cinéma (kind cinema) ; les préréglages image et vidéo du Studio (kind preset). À consulter avant de générer.',
        parameters: { type: 'object', properties: { kind: { type: 'string', enum: ['image', 'video', 'music', 'voice', 'style', 'cinema', 'preset'] }, language: { type: 'string', maxLength: 10 } }, required: ['kind'], additionalProperties: false },
    },
    generate_image: {
        handler: 'generate_image', credits: 0, label: 'Generate an image',
        description: 'Lance la génération d’une image avec un modèle de la liste : création, retouche, détourage, essayage, agrandissement… selon le modèle. Rend aussitôt un take_id ; l’image arrive dans un prochain message. Son coût est pris sur le budget du travail.',
        parameters: {
            type: 'object',
            properties: {
                model: { type: 'string', maxLength: 200 },
                prompt: { type: 'string', minLength: 1, maxLength: 5000, description: 'Obligatoire, sauf pour un modèle marqué prompt: false.' },
                params: { type: 'object', description: 'Réglages du modèle, tels que la liste les donne (ex. aspect_ratio, image_size).' },
                images: { ...IDS, description: 'Images d’entrée (références, image à retoucher), dans l’ordre : take_id de ce travail ou fichiers de la personne. Nombre maximal : images.max du modèle.' },
                media: MEDIA,
                ...STUDIO_PROPERTIES,
                title: { type: 'string', maxLength: 100 },
            },
            required: ['model'], additionalProperties: false,
        },
    },
    generate_video: {
        handler: 'generate_video', credits: 0, label: 'Generate a video',
        description: 'Lance la génération d’un plan vidéo avec un modèle de la liste : texte ou images vers vidéo, références, lipsync, retouche, agrandissement… selon le modèle. Rend aussitôt un take_id ; la vidéo arrive dans un prochain message. Son coût, selon la durée et la résolution, est pris sur le budget du travail.',
        parameters: {
            type: 'object',
            properties: {
                model: { type: 'string', maxLength: 200 },
                prompt: { type: 'string', minLength: 1, maxLength: 5000, description: 'Obligatoire, sauf pour un modèle marqué prompt: false.' },
                params: { type: 'object', description: 'Réglages du modèle, tels que la liste les donne (ex. duration, aspect_ratio, resolution, frame_type).' },
                frames: { ...IDS, description: 'Images d’entrée dans l’ordre : image de début, puis de fin, ou images de référence (@Image1…) en mode reference. take_id de ce travail ou fichiers de la personne. Nombre maximal : images.max du modèle.' },
                start_image_id: { type: 'string', maxLength: 64, description: 'Ancien nom de la première image de frames.' },
                media: MEDIA,
                ...STUDIO_PROPERTIES,
                title: { type: 'string', maxLength: 100 },
            },
            required: ['model'], additionalProperties: false,
        },
    },
    generate_voice: {
        handler: 'generate_voice', credits: 0, label: 'Generate a voice-over',
        description: 'Fait dire un texte par une voix de la liste. La voix off est prête aussitôt (take_id). Son coût, selon la longueur du texte, est pris sur le budget du travail.',
        parameters: {
            type: 'object',
            properties: {
                voice_id: { type: 'string', maxLength: 64 },
                text: { type: 'string', minLength: 1, maxLength: 5000 },
                title: { type: 'string', maxLength: 100 },
                acting: { type: 'boolean', description: 'Voix ElevenLabs seulement (acting: true dans la liste des voix) : joue le texte avec Eleven v3, qui interprète des balises entre crochets placées dans text : [excited], [whispers], [warmly], [laughs], [sighs], [pause], [curious]… Même prix. Sans acting, les balises sont retirées.' },
            },
            required: ['voice_id', 'text'], additionalProperties: false,
        },
    },
    generate_music: {
        handler: 'generate_music', credits: 0, label: 'Générer une musique',
        description: 'Lance la composition d’une musique ou d’un bruitage avec un modèle de la liste (kind music). Rend aussitôt un take_id ; la piste arrive dans un prochain message, avec son identifiant définitif. Son coût, selon la durée, est pris sur le budget du travail. '
            + 'Sur le montage verrouillé, donne sections (ElevenLabs Musique) : la musique suit le film section par section, à la seconde ; prompt est alors le style de tout le morceau.',
        parameters: {
            type: 'object',
            properties: {
                model: { type: 'string', maxLength: 200 },
                prompt: { type: 'string', minLength: 1, maxLength: 2000 },
                params: { type: 'object', description: 'Réglages du modèle, tels que la liste les donne (ex. duration en secondes).' },
                sections: { type: 'array', minItems: 1, maxItems: 30, description: 'Les sections dans l’ordre, leurs secondes faisant la durée du film.', items: { type: 'object', properties: {
                    name: { type: 'string', maxLength: 100, description: 'Ex. « Intro », « Montée », « Climax », « Signature ».' },
                    seconds: { type: 'number', minimum: 3, maximum: 120 },
                    styles: { type: 'array', items: { type: 'string', maxLength: 120 }, maxItems: 8, description: 'Ex. « sparse pulse », « full drop, 120 BPM ».' },
                    avoid: { type: 'array', items: { type: 'string', maxLength: 120 }, maxItems: 8 },
                    lyrics: { type: 'string', maxLength: 6000, description: 'Paroles de la section ; vide pour une musique instrumentale.' },
                }, required: ['seconds'], additionalProperties: false } },
            },
            required: ['model', 'prompt'], additionalProperties: false,
        },
    },
    mount_takes: {
        handler: 'mount_takes', read_only: true, credits: 0, label: 'Prepare the edit',
        description: 'Agent Claude seulement : copie dans ton bac à sable, en lecture seule sous /mnt/session/uploads, des prises terminées de ce travail (plans, voix, musique) ou des fichiers que la personne t’a confiés (clip, voix off, musique, image). Assemble-les ensuite avec ffmpeg dans le terminal et écris le film dans /mnt/session/outputs/ : il est livré à la fin du travail. Gratuit.',
        parameters: {
            type: 'object',
            properties: { take_ids: { type: 'array', items: { type: 'string', maxLength: 64 }, minItems: 1, maxItems: 20 } },
            required: ['take_ids'], additionalProperties: false,
        },
    },
    keep_output: {
        handler: 'keep_output', read_only: true, credits: 0, label: 'Keep a file from the edit',
        description: 'Agent Claude seulement : range dans la Bibliothèque une image, une vidéo ou un son que tu as écrit dans /mnt/session/outputs/ (dernière image d’un plan pour enchaîner le suivant, masque, piste mixée…) et rend son take_id, à reprendre dans generate_image ou generate_video (images, frames, media), mount_takes ou deposit_deliverable. Ce fichier n’est alors plus livré tel quel à la fin. Gratuit.',
        parameters: {
            type: 'object',
            properties: { path: { type: 'string', minLength: 1, maxLength: 300, description: 'Le fichier sous /mnt/session/outputs/, ex. /mnt/session/outputs/plan1-fin.png' } },
            required: ['path'], additionalProperties: false,
        },
    },
    render_timeline: {
        handler: 'render_timeline', read_only: true, credits: 0, label: 'Monter le film sur le serveur',
        description: 'Monte le film sur le serveur à partir d’une feuille de montage (timeline) et rend son take_id, prêt pour review_cut et deposit_deliverable. '
            + 'timeline = { format: {width, height, fps, fit: cover|contain|blur}, clips: [{take (vidéo, ou image tenue toute la durée du plan : carte de render_card), in, out, speed, speed_end (rampe : vitesse à la fin du plan), transition: {type: fade|dissolve|fadeblack|fadewhite|wipeleft|slideleft|circleopen|zoomin…, duration}, grade: {exposure, contrast, saturation, temperature}, motion (zoom ou déplacement lent) : {from: {zoom 1 à 3, x −1 gauche à 1 droite, y −1 haut à 1 bas}, to: {…}}, effects: [{type: blur|sharpen|grain|vignette|glow|chromatic|stutter, amount 0 à 1}], key (fond vert ou bleu remplacé) : {color #RRGGBB, similarity, blend, spill, background (take_id image ou vidéo)}, volume (son propre du plan, 0 coupé par défaut, 1 tel quel), focus (cadrage d’un plan recadré : "auto" suit le sujet, ou {x, y} de −1 à 1), fit (ce plan seulement : cover recadre, contain avec bandes, blur entier sur un fond flou de lui-même, pour un écran ou une carte dans l’autre orientation)}], grade (tout le film) : {look: none|warm|cool|film|bw|vivid|soft, exposure, contrast, saturation, temperature}, réglages de −1 à 1, 0 = inchangé, temperature > 0 plus chaud ; '
            + 'audio: [{take, start, in, out, volume, fade_in, fade_out, role: voice|music|sfx (sinon lu sur la prise : voix off = voice, le reste = music)}], titles: [{text, start, end, font (take_id d’une police), size, color #RRGGBB, position: top|center|bottom|lower-third, box, box_color, fade}], '
            + 'overlays: [{take (image, ex. logo), start, end, position: top-left|top-right|bottom-left|bottom-right|center, width (0 à 1)}], subtitles: {cues: [{text, start, end, words (karaoké) : [{text, start, end}]}], style: {size, color, highlight (couleur du mot dit, karaoké), position, box, box_color, uppercase, font}}, effects (tout le film, comme ceux d’un plan), match (plans accordés en couleur : {reference (take_id d’une image de style ou d’un plan, sinon la moyenne du film), amount 0 à 1}), lut (take_id d’un .cube), loudness (LUFS, −14 réseaux, −23 TV), ducking (0 à 1, 0,7 par défaut : de combien la musique baisse sous la voix) }. Le film rendu donne sa mesure (loudness : integrated, true_peak) : cite-la à la livraison. '
            + 'Temps en secondes ; la transition d’un plan le joint au précédent. Pour corriger un plan, change seulement sa ligne et relance avec le même name : chaque version est gardée. '
            + 'Sur un serveur qui a un service de rendu, le montage part en file (status queued) : le film, sa version et sa mesure arrivent dans un prochain message, termine ton tour en attendant. Gratuit.',
        parameters: {
            type: 'object',
            properties: {
                name: { type: 'string', maxLength: 60, description: 'Le nom du montage, repris à chaque version (ex. nkoa-15s).' },
                timeline: { type: 'object', description: 'La feuille de montage décrite ci-dessus.' },
                base_revision: { type: 'integer', minimum: 1, description: 'La version dont tu pars, lue avec read_timeline ; exigée quand la personne a retouché le montage.' },
            },
            required: ['timeline'], additionalProperties: false,
        },
    },
    read_timeline: {
        handler: 'read_timeline', read_only: true, credits: 0, label: 'Relire le montage',
        description: 'Rend la dernière version d’un montage (name, ou le plus récent) : sa timeline, sa version (revision), son auteur (agent ou person) et son take_id. Quand la personne l’a retouché dans l’éditeur, person_changes liste ce qu’elle a changé : garde ses choix, pars de cette timeline et relance render_timeline avec base_revision. Relis toujours le montage avant de le modifier. Gratuit.',
        parameters: {
            type: 'object',
            properties: { name: { type: 'string', maxLength: 60 } },
            additionalProperties: false,
        },
    },
    read_work: {
        handler: 'read_work', read_only: true, credits: 0, label: 'Relire le travail',
        description: 'Rend ce que ce travail a déjà produit : les prises (take_id, type, titre, modèle, durée, invite, in_edit quand un montage l’emploie), les montages et leur version, les livrables remis, les choix de la personne (decisions), le palier, tes derniers messages et le budget restant. Appelle-le d’abord quand tu reprends un travail commencé dans une session précédente, ou quand tu ne sais plus ce qui existe : rien de ce qui est « ready » ne se régénère. Gratuit.',
        parameters: { type: 'object', additionalProperties: false },
    },
    render_card: {
        handler: 'render_card', read_only: true, credits: 0, label: 'Dessiner une carte',
        description: 'Dessine sur le serveur une image où le texte doit être exact : carte de fin (logo, accroche, prix, mentions légales), écran d’application, étiquette, tableau de chiffres. Jamais un modèle d’image pour du texte lisible. '
            + 'card = { width, height (ceux du film où elle va, 1080×1920 par défaut ; une carte d’une autre orientation y serait rognée, sinon fit: blur), background: {color #RRGGBB} ou {take (take_id d’une image), blur true|false, darken 0 à 1}, '
            + 'elements (dessinés dans l’ordre) : [{type: box, x, y, w, h, color, radius (px), opacity}, {type: image, take, x, y, w, radius}, {type: text, text, x, y, size (px), color, font (take_id d’une police), align: left|center|right, max_width, line_height}] }. '
            + 'x, y, w, h, max_width en fraction de la carte (0 à 1) depuis le coin haut gauche ; un texte centré a x = son milieu, il passe à la ligne à max_width. Rend un take_id d’image : un plan de la timeline (take, out = sa durée), un livrable, ou l’image de départ d’un plan vidéo. Gratuit.',
        parameters: {
            type: 'object',
            properties: {
                name: { type: 'string', maxLength: 60, description: 'Le nom de la carte, ex. nkoa-fin.' },
                card: { type: 'object', description: 'La carte décrite ci-dessus.' },
            },
            required: ['card'], additionalProperties: false,
        },
    },
    choose_tier: {
        handler: 'choose_tier', read_only: true, credits: 0, label: 'Retenir le palier de production',
        description: 'Retient le palier de production que la personne a choisi au brief : brouillon (720p, un brouillon par plan, 30 min), pro (1080p, 2 brouillons, 3 pour un plan héros, 1 h 30) ou agence (1080p ou 4K, 4 brouillons, 8 pour un plan héros, finition complète, 3 h). '
            + 'Rend ce que le palier demande (brouillons, résolution, finition) et porte la durée maximale du travail à celle du palier ; l’attente des générations et du rendu ne compte pas dans cette durée. Gratuit.',
        parameters: {
            type: 'object',
            properties: { tier: { type: 'string', enum: ['brouillon', 'pro', 'agence'] } },
            required: ['tier'], additionalProperties: false,
        },
    },
    estimate_production: {
        handler: 'estimate_production', read_only: true, credits: 0, label: 'Chiffrer un découpage',
        description: 'Chiffre un découpage avant de produire, au tarif réel qui servira à réserver chaque génération : une ligne par type de génération, avec les mêmes arguments que generate_image, generate_video, generate_music ou generate_voice (modèle, durée, réglages) et le nombre de générations '
            + '(plans × brouillons du palier). Pour une voix, donne characters (longueur du texte) au lieu du texte. Rend le prix de chaque ligne, le total et le budget restant : reprends-les dans le plan montré à la personne. Gratuit.',
        parameters: {
            type: 'object',
            properties: {
                lines: { type: 'array', minItems: 1, maxItems: 80, items: { type: 'object', properties: {
                    label: { type: 'string', maxLength: 120, description: 'Ex. « Plans vidéo, Kling O3 5 s ».' },
                    tool: { type: 'string', enum: ['generate_image', 'generate_video', 'generate_music', 'generate_voice'] },
                    arguments: { type: 'object', description: 'Les arguments que tu passeras à cet outil (model, params…), sans les images.' },
                    count: { type: 'integer', minimum: 1, maximum: 200 },
                    characters: { type: 'integer', minimum: 1, maximum: 20000 },
                }, required: ['tool', 'count'], additionalProperties: false } },
            },
            required: ['lines'], additionalProperties: false,
        },
    },
    review_cut: {
        handler: 'review_cut', read_only: true, credits: 30, label: 'Visionner le montage',
        description: 'Fait regarder et écouter un film monté (son take_id, après render_timeline ou keep_output) par un modèle qui comprend la vidéo : il rend, avec leur minutage, les défauts d’image et de son (objet ou personnage qui change, texte faux, morphing, raccords, rythme, silences, niveau). Donne le brief et ce qui compte dans brief. Quelques crédits.',
        parameters: {
            type: 'object',
            properties: {
                take_id: { type: 'string', minLength: 1, maxLength: 64 },
                brief: { type: 'string', maxLength: 3000, description: 'Le brief, la bible (matières du produit, personnages) et ce qu’il faut surveiller.' },
            },
            required: ['take_id'], additionalProperties: false,
        },
    },
};

export function guidedProfile(form, components = []) {
    if (!form.title.trim()) throw new Error(__('Give this capability a name.'));
    const selected = (form.components || []).map(id => {
        const row = components.find(c => c.id === id && c.status === 'published');
        if (!row) throw new Error(__('A selected component is no longer published.'));
        return { id, kind: row.payload.kind, fingerprint: row.payload.fingerprint };
    });
    const tools = {};
    if (form.readDocuments) tools.read_selected_document = {
        handler: 'source', label: __('Read the selected documents'), description: 'Lire uniquement un document ou un extrait confirmé pour cette mission.',
        read_only: true, credits: amount(form.readPrice, __('document reading')),
        parameters: { type: 'object', properties: { source_index: { type: 'integer', minimum: 0 } }, required: ['source_index'], additionalProperties: false },
    };
    for (const write of WRITE_TOOLS) {
        if (!(form.writeTools || []).includes(write.id)) continue;
        tools[write.id] = {
            handler: write.handler, label: __(write.label), description: write.description,
            credits: amount((form.writePrices || {})[write.id], __(write.price)),
            parameters: write.parameters,
            // Marquée sensible, l'action demande un accord même en mode « Auto ».
            ...((form.sensitiveTools || []).includes(write.id) ? { sensitive: true } : {}),
        };
    }
    if (form.mediaTools === true) Object.assign(tools, Object.fromEntries(Object.entries(structuredClone(MEDIA_TOOLS)).map(([id, tool]) => [id, { ...tool, label: __(tool.label) }])));
    // La recherche web est un outil du fournisseur, pas une action Avatawork :
    // elle ne passe pas par la passerelle et se déclare ici. Son tarif était
    // exigé à la publication alors que ce formulaire ne pouvait jamais
    // l'activer, donc il écrivait zéro.
    const webSearch = form.webSearch === true;
    const contextWindow = String(form.contextWindow ?? '').trim();
    if (contextWindow !== '' && (!Number.isInteger(Number(contextWindow)) || Number(contextWindow) < 1000)) {
        throw new Error(__('The context window is counted in tokens, at least one thousand.'));
    }
    // La recherche web peut se borner à des hôtes exacts, comme le réseau du
    // conteneur : mêmes règles, même refus des jokers.
    const searchDomains = hostNames(form.webSearchDomains, __('web search'));
    const nativeTools = [];
    if (webSearch) nativeTools.push({ type: 'web_search', ...(searchDomains.length ? { allowed_domains: searchDomains } : {}) });
    if (form.programmaticToolCalling === true) nativeTools.push({ type: 'programmatic_tool_calling' });
    // Les réglages de l'objet `agent` que le fournisseur accepte à côté du
    // modèle. Vides, ils restent au fournisseur : on n'invente pas un défaut.
    const effort = String(form.reasoningEffort ?? '').trim();
    if (effort && !(form.provider === 'anthropic_managed_agents' ? ['low', 'medium', 'high', 'xhigh', 'max'] : ['low', 'medium', 'high']).includes(effort)) throw new Error(__('Reasoning effort is low, medium or high.'));
    const verbosity = String(form.verbosity ?? '').trim();
    if (verbosity && !['low', 'medium', 'high'].includes(verbosity)) throw new Error(__('Response length is short, medium or long.'));
    const subagents = form.subagents === true;
    const maxSubagents = String(form.maxSubagents ?? '').trim();
    if (subagents && (!Number.isInteger(Number(maxSubagents)) || Number(maxSubagents) < 1 || Number(maxSubagents) > 20)) {
        throw new Error(__('Enter how many subagents can work at the same time, from 1 to 20.'));
    }
    const result = {
        qualified: true, label: form.title.trim(), instructions: form.instructions,
        ...(contextWindow === '' ? {} : { context_window: Number(contextWindow) }),
        // Le résumé de raisonnement est ce que le fil montre pendant qu'il réfléchit.
        ...(effort ? { reasoning: { effort, summary: 'auto' } } : {}),
        ...(verbosity ? { text: { verbosity } } : {}),
        ...(subagents ? { multi_agent: { enabled: true, max_concurrent_subagents: Number(maxSubagents) } } : {}),
        environment: { type: 'none' }, component_refs: selected, tools,
        native_tools: nativeTools,
        credits: { input: amount(form.input, __('input text')) / 1000000, cached_input: amount(form.cached, __('cached text')) / 1000000,
            output: amount(form.output, __('output text')) / 1000000, sandbox: form.provider === 'anthropic_managed_agents' ? 0 : amount(form.sandbox, __('environment')),
            web_search: webSearch ? amount(form.webSearchPrice, __('web search')) : 0 },
    };
    if (form.provider === 'anthropic_managed_agents') {
        const parse = (value, label) => { const data = JSON.parse(value || '[]'); if (!Array.isArray(data)) throw new Error(__(':label: a list is expected.').replace(':label', label)); return data; };
        result.provider = form.provider;
        result.environment = { type: form.claudeEnvironment || 'anthropic_hosted', ...(form.claudeEnvironmentId ? { environment_id: form.claudeEnvironmentId.trim() } : {}), ...(form.claudeEnvironment === 'anthropic_self_hosted' ? { worker_image: String(form.claudeWorkerImage || '').trim() } : {}) };
        result.native_tools = [{ type: 'agent_toolset_20260401', default_config: { enabled: true }, configs: [
            { name: 'web_search', type: 'web_search', enabled: webSearch, ...(searchDomains.length ? { allowed_domains: searchDomains } : {}) },
            { name: 'web_fetch', type: 'web_fetch', enabled: webSearch },
        ] }];
        delete result.reasoning; delete result.text; delete result.multi_agent;
        result.anthropic = {
            model_options: { ...(effort ? { effort: { type: effort } } : {}), ...(form.claudeSpeed ? { speed: form.claudeSpeed } : {}), ...(form.claudeRegion ? { inference_geo: form.claudeRegion } : {}) },
            agents: parse(form.claudeAgents, 'Équipe'), skills: parse(form.claudeSkills, 'Skills'),
            memory_refs: parse(form.claudeMemories, 'Mémoires'), persistent_learning: form.claudeLearning === true, dreams: form.claudeDreams === true,
            ...(form.claudeRubric?.trim() ? { outcome: { rubric: form.claudeRubric.trim(), max_iterations: Number(form.claudeIterations || 3) } } : {}),
        };
        result.credits.cache_write_5m = amount(form.claudeCache5m, __('5-minute cache write')) / 1000000;
        result.credits.cache_write_1h = amount(form.claudeCache1h, __('1-hour cache write')) / 1000000;
        result.credits.runtime_second = amount(form.claudeRuntime, __('active second'));
        result.credits.credits_per_usd = amount(form.claudeConversion, __('credits per dollar'));
        if (!result.credits.credits_per_usd) throw new Error(__('The dollar-to-credit conversion must be positive.'));
        if (form.claudeDreams) result.credits.dream_cache_write = amount(form.claudeDreamCache, __('Dreams cache')) / 1000000;
        delete result.credits.sandbox;
    }
    return result;
}

/**
 * Des noms d'hôtes exacts : le fournisseur refuse les jokers, les protocoles,
 * les chemins et les ports, et un sous-domaine compte pour lui-même.
 */
function hostNames(text, what) {
    const domains = [...new Set((text || '').split(/[\s,]+/).map(v => v.trim().toLowerCase()).filter(Boolean))];
    if (domains.length > 100) throw new Error(__('Enter at most 100 domains for the :what.').replace(':what', what));
    for (const domain of domains) {
        if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test(domain)) {
            throw new Error(__('“:domain” isn’t a hostname: no wildcard, no protocol, no path, no port.').replace(':domain', domain));
        }
    }
    return domains;
}

/**
 * Les variables du conteneur, une par ligne (`NOM=valeur`). Le fournisseur
 * réserve `PATH`, `CODEX_*` et `OPENAI_API_KEY` ; un secret n'a rien à faire
 * ici, il vit dans un coffre.
 */
function environmentVariables(text) {
    const env = {};
    for (const line of (text || '').split(/\r?\n/).map(v => v.trim()).filter(Boolean)) {
        const match = line.match(/^([A-Z_][A-Z0-9_]*)=(.*)$/);
        if (!match) throw new Error(__('“:line” isn’t a variable: write NAME=value, in uppercase.').replace(':line', line));
        const [, name, value] = match;
        if (name === 'PATH' || name === 'OPENAI_API_KEY' || name.startsWith('CODEX_')) throw new Error(__('“:name” is reserved by the provider.').replace(':name', name));
        if (/(?:SECRET|PASSWORD|TOKEN|API_?KEY|CREDENTIAL)/i.test(name)) throw new Error(__('“:name” looks like a secret: it belongs in a vault, not in a published component.').replace(':name', name));
        env[name] = value;
    }
    return env;
}

export async function guidedComponent(form) {
    if (form.kind === 'environment') {
        if (form.environment !== 'openai_hosted') return { type: form.environment };
        // Le réseau du conteneur est une décision de celui qui publie la
        // brique, pas une constante : un agent qui doit installer un paquet ou
        // lire une page en a besoin, un agent qui traite des documents non.
        if (!['disabled', 'enabled', 'restricted'].includes(form.network)) throw new Error(__('Choose this environment’s network access.'));
        const env = environmentVariables(form.env);
        const template = String(form.templateId || '').trim();
        const extras = { ...(Object.keys(env).length ? { env } : {}), ...(template ? { environment_template_id: template } : {}) };
        if (form.network !== 'restricted') return { type: 'openai_hosted', network: { access: form.network }, ...extras };
        const domains = hostNames(form.domains, __('component'));
        if (!domains.length) throw new Error(__('Enter 1 to 100 allowed domains.'));
        return { type: 'openai_hosted', network: { access: 'restricted', allowed_domains: domains }, ...extras };
    }
    // Un skill déjà enregistré chez le fournisseur (`/v1/skills`) : rien à
    // téléverser, on le référence par son identifiant et sa version.
    if (form.kind === 'skill' && form.source === 'reference') {
        const skillId = String(form.skillId || '').trim();
        if (!/^[A-Za-z0-9_-]{1,100}$/.test(skillId)) throw new Error(__('Enter the skill ID exactly as the provider gave it.'));
        const raw = String(form.skillVersion ?? '').trim().toLowerCase();
        const version = raw === '' || raw === 'latest' ? 'latest' : Number(raw);
        if (version !== 'latest' && (!Number.isInteger(version) || version < 1)) throw new Error(__('The version is an integer, or “latest”.'));
        const reference = { skill_id: skillId, version };
        const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(JSON.stringify(reference)));
        return { integrity: 'sha256:' + [...new Uint8Array(digest)].map(b => b.toString(16).padStart(2, '0')).join(''), reference };
    }
    if (form.kind === 'dependency') {
        const packages = {};
        for (const manager of ['python', 'npm', 'system']) {
            const list = (form[manager] || '').split(/\r?\n/).map(v => v.trim()).filter(Boolean);
            if (list.length) packages[manager] = list;
        }
        const commands = (form.commands || '').split(/\r?\n/).map(v => v.trim()).filter(Boolean);
        if (!Object.keys(packages).length && !commands.length) throw new Error(__('Add at least one dependency with its version, or a setup command.'));
        const definition = { packages, ...(commands.length ? { setup_commands: commands.map(command => ({ command })) } : {}) };
        const bytes = new TextEncoder().encode(JSON.stringify(definition));
        const digest = await crypto.subtle.digest('SHA-256', bytes);
        return { ...definition, integrity: 'sha256:' + [...new Uint8Array(digest)].map(b => b.toString(16).padStart(2, '0')).join('') };
    }
    if (!form.file || form.file.size > 100 * 1024 || !form.file.name.toLowerCase().endsWith('.zip')) throw new Error(__('Choose a ZIP archive of 100 KB or less for this inline import.'));
    if (!form.description.trim()) throw new Error(__('Describe what this skill or extension does.'));
    const bytes = new Uint8Array(await form.file.arrayBuffer());
    const digest = await crypto.subtle.digest('SHA-256', bytes);
    let binary = '';
    for (let i = 0; i < bytes.length; i += 8192) binary += String.fromCharCode(...bytes.subarray(i, i + 8192));
    return { integrity: 'sha256:' + [...new Uint8Array(digest)].map(b => b.toString(16).padStart(2, '0')).join(''),
        attachment: { type: 'inline', name: form.name, description: form.description,
            source: { type: 'base64', media_type: 'application/zip', data: btoa(binary) } } };
}
