'use strict';

import { imageOutputFiles } from './image-outputs.js';

import Alpine from 'alpinejs';
import React, {
    createContext,
    lazy,
    memo,
    Suspense,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { createPortal, render, unmountComponentAtNode } from 'react-dom';
import {
    Background,
    Handle,
    MarkerType,
    Position,
    ReactFlow,
    SelectionMode,
    addEdge,
} from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import { delegate } from 'tippy.js';
import './visual-studio.css';

import api from './api';
import { useConfirmation } from './visual-studio/confirmation-dialog.jsx';
import { projectLocation } from './visual-studio/project-location.js';
import { contextDate } from './visual-studio/context-date.js';
import { studioResultHref } from './visual-studio/studio-link.js';
import { updateRunProgress } from './visual-studio/run-progress.js';
import FlowRunProgress from './visual-studio/run-progress.jsx';
import { ACTION_BUTTON, ADD_TILE, ICON_BUTTON, MEDIA_TILE, MODAL_CLOSE, ROW_ICON_BUTTON, TILE_REMOVE } from './visual-studio/v5.js';
import { selectCompatibleVideoAdapter } from './visual-studio-model-routing';
import { createAdapterCostEstimate, findCycleNodeIds, hasPathBetween } from './visual-studio/graph';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { pins } from '../base/pin';
import { modelPicker } from './model-picker';
import { lastUsed } from './last-used';
import {
    activeModelConfig as workflowActiveModelConfig,
    applyAliasGrants,
    adapterDisplayName as workflowAdapterDisplayName,
    adapterMatchesWorkflow as workflowAdapterMatches,
    adapterWorkflows as workflowAdapterWorkflows,
    resolveAdapterAlias,
    visibleStudioAdapters,
} from './model-workflows';
import {
    describeModelParam,
    elementFieldLabel,
    elementFieldPlaceholder,
    elementMediaUrls,
    groupModelParams,
    getVoiceModeDescription,
    getVoiceModeIcon,
    getVoiceModeLabel,
    hexToRgb,
    audioRecordingExtension,
    formatRecordingTime,
    isAudioSampleFile,
    isElementMediaField,
    isElementMediaListField,
    jsonItemTemplate,
    paramOptions,
    parseJsonParam,
    prepareKlingVoiceSample,
    randomSeed,
    rgbToHex,
    supportedAudioRecordingMimeType,
    uploadImageToLibrary,
    VOICE_MODE_OPTIONS,
} from './model-params';

const MediaPreviewModal = lazy(() => import('./visual-studio/media-preview.jsx'));


// ─── Localisation ─────────────────────────────────────────────────────────────
const VS_LOCALE = typeof document !== 'undefined' && document.documentElement.lang?.startsWith('fr') ? 'fr' : 'en';
// The product's name set in Settings › General (r05), as the page's application-name meta gives it.
const VS_PRODUCT = (typeof document !== 'undefined' && document.querySelector('meta[name="application-name"]')?.content?.trim()) || 'Avatawork';
const VS_STRINGS = {
    en: {
        confirmCancel: 'Cancel', confirmChanged: 'The project, target or permissions changed. Please try again.', confirmLeave: 'Leave without saving', confirmTrash: 'Move to trash', confirmRevoke: 'Revoke link', confirmRevokeMessage: 'Readers will no longer be able to use this link.', confirmResetFlow: 'Reset canvas', confirmResetFlowMessage: 'The current flow will be replaced by the default flow.', confirmTemplate: 'Replace flow', confirmTemplateMessage: 'The current nodes and connections will be replaced by this template.', confirmDeleteTemplate: 'Delete template', confirmDeleteTemplateMessage: 'Delete the saved template “:title”?', confirmResetNode: 'Reset node', confirmResetNodeMessage: 'Reset “:title”? Settings, outputs and history will be cleared. Connections will be preserved.', confirmDeleteOutput: 'Delete output', confirmDeleteOutputMessage: 'This flow will no longer have a final output node.',
        pickerTitle: 'Choose a model', pickerSearch: 'Search models',
        openImageStudio: 'Open in Image Studio', openVideoStudio: 'Open in Video Studio', studioNewTab: 'Opens in a new tab; your canvas stays open.',
        flowProgress: 'Flow progress', flowWave: 'Wave', flowCompleted: 'completed', flowRunning: 'running', flowFailed: 'failed', flowQueued: 'waiting',
        emptyCanvasTitle: 'Build your first flow',
        emptyCanvasHelp: 'Start from a ready-made flow, or add a node and connect the next steps.',
        emptyCanvasTemplates: 'Choose a flow template',
        emptyCanvasAddNode: 'Add the first node',
        // Palette tabs
        tabFlows: 'Flows', tabPinned: 'Pinned',
        // Node groups
        groupInputs: 'Inputs', groupGeneration: 'Generation', groupMotion: 'Motion',
        groupOutput: 'Output', groupOrganization: 'Organization', groupModifiers: 'Modifiers',
        // Group hints
        hintInputs: 'Prompts, source images and references.',
        hintGeneration: 'Image and video generation blocks.',
        hintMotion: 'Camera, action and timing direction.',
        hintOutput: 'Final deliverables and result collectors.',
        hintOrganization: 'Structure large flows into visual sections.',
        hintModifiers: 'Style, colors and character direction applied to generation nodes.',
        // Role labels (also used as palette item titles)
        roleLabels: { finalOutput: 'Final output', groupFrame: 'Group frame', imageGeneration: 'Image generation', imageInput: 'Image input', videoInput: 'Video input', maskInput: 'Mask input', motionPrompt: 'Motion prompt', prompt: 'Prompt', referenceImage: 'Reference image', videoGeneration: 'Video generation', imageEdit: 'Instruction edit', removeBackground: 'Remove background', backgroundReplace: 'Replace background', cameraControl: 'Camera control', endFrame: 'End frame', audioGeneration: 'Audio generation', upscale: 'Upscale', stylePreset: 'Style preset', colorPalette: 'Color palette', batchVariants: 'Batch variants', modelCompare: 'Model comparison', characterConsistency: 'Character' },
        // Short palette item descriptions (by role)
        paletteDescriptions: { prompt: 'Text direction', imageInput: 'Source image', videoInput: 'Source video', maskInput: 'Edit mask', referenceImage: 'Style guide', imageGeneration: 'Still frame', videoGeneration: 'Animate image', motionPrompt: 'Camera / action', finalOutput: 'Result', groupFrame: 'Visual section', imageEdit: 'Edit with a prompt', removeBackground: 'Cut out subject', backgroundReplace: 'New backdrop', cameraControl: 'Directed camera move', endFrame: 'Last keyframe', audioGeneration: 'Text to speech', upscale: 'Scale up', stylePreset: 'Curated look', colorPalette: 'Color direction', batchVariants: 'Parallel variations', modelCompare: 'Side-by-side', characterConsistency: 'Lock appearance' },
        // Status labels
        statusLabels: { cancelled: 'Cancelled', complete: 'Complete', failed: 'Error', idle: 'Idle', queued: 'Queued', running: 'Running' },
        // Review status
        reviewLabels: { open: 'Open', approved: 'Approved', needs_work: 'Needs work' },
        // Template categories
        catHybrid: 'Hybrid', catImageVideo: 'Image to video', catProduct: 'Product', catCampaign: 'Campaign', catSocial: 'Social', catCustom: 'Custom',
        // Template sources
        srcAll: 'All sources', srcFavorite: 'Favorites', srcSystem: 'System', srcMine: 'Mine', srcPublished: 'Published', srcLocal: 'Local',
        // Image model params
        paramAspectRatio: 'Aspect ratio', paramBackground: 'Background', paramQuality: 'Quality', paramSize: 'Size', paramStyle: 'Style',
        paramDuration: 'Duration', paramLoop: 'Loop', paramResolution: 'Resolution',
        // Sync states
        syncLoading: 'Loading', syncSaving: 'Saving', syncReady: 'Workspace', syncLocal: 'Local',
        // Canvas controls
        zoomOut: 'Zoom out', zoomIn: 'Zoom in', autoArrange: 'Auto arrange', fitView: 'Fit view',
        centerOutput: 'Center on output', hideGrid: 'Hide grid', showGrid: 'Show grid', resetViewport: 'Reset viewport',
        canvasToolAdd: 'Add node', canvasToolSelect: 'Select and move', canvasToolPan: 'Move canvas and blocks',
        canvasToolLasso: 'Area select', canvasToolFit: 'Fit canvas', canvasToolGrid: 'Toggle grid',
        groupSelection: 'Group nodes', groupSelectionTitle: 'Group selected nodes as a workflow',
        groupSelectionDisabled: 'Select at least 2 nodes to create a workflow group',
        workflowGroupTitle: 'Workflow',
        workflowGroupDescription: 'Grouped workflow',
        // Header
        saveStateSaving: 'Saving', saveStateLocal: 'Local',
        switchProject: 'Switch project', currentProject: 'Current project', newProjectBtn: 'New', newProjectTitle: 'New project',
        newProjectDialogTitle: 'Start a new project', newProjectDialogDesc: 'Choose a blank canvas or start from a Canva template.',
        newProjectBlankTitle: 'Blank canvas', newProjectBlankDesc: 'Start from an empty board and add only the nodes you need.',
        newProjectTemplateTitle: 'Start from template', newProjectTemplateDesc: 'Use a ready-made workflow as the first version of your project.',
        newProjectNoTemplates: 'No template is available for your current plan.', newProjectCreateBlank: 'Create blank canvas',
        newProjectUseTemplate: 'Use template',
        noFolder: 'No folder', linkFolder: 'Link project folder',
        projectPickerTitle: 'Canva projects', projectPickerSearch: 'Search projects', projectPickerEmpty: 'No project found.',
        folderPickerTitle: 'Work context', folderPickerSearch: 'Search folders', folderPickerEmpty: 'No folder found.',
        folderPickerNoneDesc: 'Use this flow without a linked project folder.',
        projectContextBadge: 'Canva project', projectContextFallback: 'Image and video flow',
        cancelRun: 'Cancel run', runFlow: 'Run flow', moreActions: 'More actions',
        refreshProjects: 'Refresh projects', duplicateProject: 'Duplicate project',
        deleteProject: 'Delete project', deleteProjectConfirm: 'Delete ":title"? It will be removed from your Canva projects.',
        deleteProjectUnsaved: 'Save this flow as a project before deleting it.',
        deleteProjectRunning: 'Cancel the active generation before deleting this project.',
        deleteProjectSuccess: 'Project deleted.', deleteProjectError: 'Unable to delete this Canva project.',
        refreshFolders: 'Refresh folders', openLinkedFolder: 'Open linked folder',
        copyReadOnlyLink: 'Copy read-only link', createReadOnlyLink: 'Create read-only link', revokeReadOnlyLink: 'Revoke read-only link',
        exportFlowJson: 'Export flow JSON', importFlowJson: 'Import flow JSON', resetCanvas: 'Reset canvas',
        openPanel: 'Open', collapsePanel: 'Collapse',
        // Palette
        searchPalette: 'Search Canva palette', searchFlows: 'Search flows', searchPinned: 'Search pinned nodes',
        flowLibraryEyebrow: 'Flow library', templatesHeading: 'Templates',
        templatesDesc: 'System and workspace starting points for image and video flows.',
        saveTemplate: 'Save current flow as template', importTemplates: 'Import templates JSON', exportTemplates: 'Export saved templates JSON',
        allCategories: 'All categories', filterByCategory: 'Filter templates by category', filterBySource: 'Filter templates by source',
        systemGroup: 'System', noSystemMatch: 'No system templates match', noSystem: 'No system templates',
        workspaceGroup: 'Workspace', noWorkspaceMatch: 'No workspace templates match', noWorkspace: 'No workspace templates',
        pinnedHeading: 'Pinned nodes', pinnedHint: 'Your fastest access to the building blocks you reuse most.',
        pinnedEmpty: 'No pinned nodes match your search.', pinnedPrompt: 'Pin nodes with the star button to build a faster palette.',
        // Inspector
        flowKicker: 'Flow', nodeKicker: 'Node', noNodeSelected: 'Overview',
        titleField: 'Title', resetNode: 'Reset node', duplicateNode: 'Duplicate node', deleteNode: 'Delete node',
        // Preflight
        readyToRun: 'Ready', preflightNeeded: 'Review',
        metricNodes: 'Nodes', metricLinks: 'Links', metricGenerators: 'Gen.',
        metricCredits: 'Credits', metricLastRun: 'Last', metricErrors: 'Errors',
        fixBeforeRun: 'Blocking', lastRunErrors: 'Errors', runReadiness: 'To do',
        // Panel labels
        paletteLabel: 'Palette', inspectorLabel: 'Inspector',
        // Review panel
        reviewSection: 'Review', reviewStatus: 'Status', reviewComment: 'Note',
        reviewNotePlaceholder: 'Node note',
        reviewThread: 'Thread', reviewNoComments: 'No comments.',
        reviewAddPlaceholder: 'Add note', reviewAddBtn: 'Add',
        reviewDeleteComment: 'Delete comment',
        // Library picker
        libraryEyebrow: 'Library', refreshLibrary: 'Refresh library images',
        refreshLibraryVideos: 'Refresh library videos',
        libraryLoading: 'Loading images...', libraryVideoLoading: 'Loading videos...',
        libraryRefreshPrompt: 'Refresh to load recent library images.',
        libraryVideoRefreshPrompt: 'Refresh to load recent library videos.',
        librarySearch: 'Search images', librarySearchAriaLabel: 'Search library images',
        libraryVideoSearch: 'Search videos', libraryVideoSearchAriaLabel: 'Search library videos',
        libraryNoMatch: 'No images match this search.', libraryVideoNoMatch: 'No videos match this search.',
        libraryPrevPage: 'Previous page', libraryNextPage: 'Next page',
        imageAssetLabel: 'Image', uploadImage: 'Upload', replaceImage: 'Replace', clearImage: 'Clear',
        imageAssetEmpty: 'Upload an image or choose one from the library.',
        imageUploadSuccess: 'Image uploaded to library.', imageUploadError: 'Unable to upload image.',
        imageUploadInvalid: 'Choose an image file.',
        videoAssetLabel: 'Video', uploadVideo: 'Upload', replaceVideo: 'Replace', clearVideo: 'Clear',
        videoAssetEmpty: 'Upload a video or choose one from the library.',
        videoUploadSuccess: 'Video uploaded to library.', videoUploadError: 'Unable to upload video.',
        videoUploadInvalid: 'Choose a video file.',
        noNodeMatch: 'No nodes match your search.',
        // Canvas node descriptions (keyed by role)
        nodeDescriptions: {
            prompt: 'Text direction',
            imageInput: 'Use an existing image as a source.',
            videoInput: 'Use an existing video as a source.',
            maskInput: 'Use a mask image for local edits.',
            referenceImage: 'Style guide',
            imageGeneration: 'Create or transform a still frame.',
            imageEdit: 'Edit via instruction.',
            removeBackground: 'Remove the background.',
            backgroundReplace: 'Replace background, keep subject.',
            videoGeneration: 'Animate the selected image.',
            motionPrompt: 'Camera and motion direction.',
            cameraControl: 'Camera direction for the clip.',
            endFrame: 'Final keyframe for the transition.',
            finalOutput: 'Collect outputs and compare runs.',
            groupFrame: '',
            audioGeneration: 'Convert text to an audio file.',
            upscale: 'Upscale image 2× or 4×.',
            stylePreset: 'Curated visual style.',
            colorPalette: 'Color direction.',
            batchVariants: 'N parallel variations.',
            modelCompare: 'Side-by-side model results.',
            characterConsistency: 'Lock character appearance.',
        },
        customColorsPlaceholder: 'Describe colors: forest green, warm ivory, deep charcoal…',
        // Canvas buttons & placeholders
        generateImage: 'Generate image', generateVideo: 'Generate video', generateAudio: 'Generate audio', upscaleImage: 'Upscale', generating: 'Running',
        applyEdit: 'Apply edit', clearResult: 'Clear result',
        generate: 'Generate', rerun: 'Run again', expand: 'Expand', download: 'Download', animateToVideo: 'Animate to video',
        revertToCanvasModel: 'Back to the canvas model', generatingProgress: 'Generating…', done: 'Done',
        missingPrompt: 'Missing prompt', missingImage: 'Missing image', missingVideo: 'Missing source video', missingInstruction: 'Missing instruction',
        promptPlaceholder: 'Describe the visual direction',
        instructionPlaceholder: 'Describe the change (e.g. make the jacket red)',
        backgroundPromptPlaceholder: 'Describe the new background',
        motionPlaceholder: 'Camera movement, pacing, timing',
        cameraPlaceholder: 'Camera', pacingPlaceholder: 'Pacing',
        // NodeSpecificInspector fields
        fieldPrompt: 'Prompt', fieldNegativePrompt: 'Negative prompt', fieldStyleNotes: 'Style notes',
        fieldNotes: 'Notes', fieldMotionPrompt: 'Motion prompt', fieldCameraMovement: 'Camera movement',
        fieldPacing: 'Pacing', fieldSubjectAction: 'Subject action', fieldDurationIntent: 'Duration intent',
        fieldFrameColor: 'Frame color', fieldWidth: 'Width', fieldHeight: 'Height',
        fieldDescription: 'Description', fieldImageUrl: 'Image source',
        fieldPreviewRatio: 'Preview ratio', fieldPreviewFit: 'Preview fit',
        fieldReferenceRole: 'Reference role', fieldWeight: 'Weight',
        fieldOutputName: 'Output name', fieldDecisionNote: 'Decision note',
        fieldInstruction: 'Instruction', fieldBackgroundPrompt: 'New background',
        fieldCameraMove: 'Camera movement', fieldCameraDirection: 'Direction', fieldCameraIntensity: 'Intensity', fieldCameraSpeed: 'Speed',
        // Select options
        optNeutral: 'Neutral', optCropFill: 'Crop to fill', optFitInside: 'Fit inside',
        optStyle: 'Style', optComposition: 'Composition', optCharacter: 'Character', optProduct: 'Product',
        // Camera control enums
        camMovements: { static: 'Static', pan: 'Pan', tilt: 'Tilt', zoom: 'Zoom', dolly: 'Dolly', orbit: 'Orbit', crane: 'Crane' },
        camDirections: { none: 'None', left: 'Left', right: 'Right', up: 'Up', down: 'Down', in: 'In', out: 'Out' },
        camSpeeds: { slow: 'Slow', medium: 'Medium', fast: 'Fast' },
        // Preview & image
        previewImage: 'Preview image', previewVideo: 'Preview video', refreshLibraryImages: 'Refresh library images',
        // Run history
        runLog: 'Log', clearLog: 'Clear log',
        saveStateSaved: 'Saved', saveStateConflict: 'Changed elsewhere',
        saveFailed: 'This canvas could not be saved.',
        saveConflict: 'This canvas was changed elsewhere. Reload it before continuing, or your changes will overwrite theirs.',
        saveLeaveUnsaved: 'The latest changes could not be saved. Leave anyway and lose them?',
        selectAsFinal: 'Select as final', selectedFinal: 'Selected', selectedFinalLabel: 'Selected final',
        beforeAfterLabel: 'Before/after',
        // Model options
        modelImage: 'Image', modelVideo: 'Video', modelAudio: 'Audio',
        // Audio node
        noVoiceAvailable: 'No voice found. Add voices in Voiceover settings.',
        voiceModelUnavailable: 'Audio model is not enabled for this workspace',
        audioOutputLabel: 'Audio output',
        voiceLabel: 'Voice', voiceAuto: 'Select a voice',
        audioMissingPrompt: 'Add a prompt before generating audio.',
        audioModelUnavailable: 'Select an audio model enabled for this workspace first.',
        audioMissingVoice: 'Select a compatible voice before generating audio.',
        modelUnavailable: 'Model not included in this workspace plan', upgradePlan: 'Manage access',
        imageModelUnavailable: 'Select an image model included in this workspace plan.',
        videoModelUnavailable: 'Select a video model included in this workspace plan.',
        upscaleModelUnavailable: 'Select an upscale model included in this workspace plan.',
        compareModelUnavailable: 'Select at least one image model included in this workspace plan.',
        costUnavailable: 'Cost unavailable', costUnknown: 'Unknown',
        estimatePrefix: 'Est.', actualPrefix: 'Actual', creditOne: 'credit', creditMany: 'credits',
        minimumCreditsRequired: 'Minimum credits required',
        unavailableModelSingular: 'model not enabled', unavailableModelPlural: 'models not enabled',
        unavailableModelShort: 'not enabled',
        imageFeatureDisabled: 'Image generation is disabled for this workspace.',
        videoFeatureDisabled: 'Video generation is disabled for this workspace.',
        audioFeatureDisabled: 'Voiceover is disabled for this workspace.',
        workFolderContextUnavailable: 'Linked project folder context is unavailable; continuing without it.',
        // Template preview
        previewTemplateBack: 'Back', loadTemplate: 'Load template',
        previewNodeCount: 'nodes', previewEdgeCount: 'edges',
        // Node model override
        nodeModelOverride: 'Node model override — resets to global on next model change',
        // Batch variants
        fieldCount: 'Variants', batchGenerate: 'Generate variants', batchSelectHint: 'Click to select',
        batchVariantLabel: 'Variant',
        // Model comparison
        compareGenerate: 'Compare models', compareSelectHint: 'Click to select winner',
        compareSlotLabel: 'Model slot', compareGlobalModel: 'Global model',
        // Character consistency
        fieldCharacterName: 'Character name', fieldCharacterDesc: 'Description', fieldStrength: 'Strength',
        characterPlaceholder: 'Describe the character appearance…',
        // Node action tooltips (context: active run locked)
        resetNodeLocked: 'Cancel the active generation before resetting',
        deleteNodeLocked: 'Cancel the active generation before deleting',
    },
    fr: {
        confirmCancel: 'Annuler', confirmChanged: 'Le projet, la cible ou les droits ont changé. Recommencez cette action.', confirmLeave: 'Quitter sans enregistrer', confirmTrash: 'Mettre à la corbeille', confirmRevoke: 'Révoquer le lien', confirmRevokeMessage: 'Les lecteurs ne pourront plus utiliser ce lien.', confirmResetFlow: 'Réinitialiser le canva', confirmResetFlowMessage: 'Le flux courant sera remplacé par le flux par défaut.', confirmTemplate: 'Remplacer le flux', confirmTemplateMessage: 'Les nœuds et liens courants seront remplacés par ce modèle.', confirmDeleteTemplate: 'Supprimer le modèle', confirmDeleteTemplateMessage: 'Supprimer le modèle enregistré « :title » ?', confirmResetNode: 'Réinitialiser le nœud', confirmResetNodeMessage: 'Réinitialiser « :title » ? Réglages, sorties et historique seront effacés. Les liens seront conservés.', confirmDeleteOutput: 'Supprimer la sortie', confirmDeleteOutputMessage: 'Le flux ne comportera plus de nœud de sortie finale.',
        pickerTitle: 'Choisir un modèle', pickerSearch: 'Rechercher un modèle',
        openImageStudio: 'Ouvrir dans le Studio Image', openVideoStudio: 'Ouvrir dans le Studio Vidéo', studioNewTab: 'S’ouvre dans un nouvel onglet ; votre canva reste ouvert.',
        flowProgress: 'Progression du flux', flowWave: 'Vague', flowCompleted: 'terminés', flowRunning: 'en cours', flowFailed: 'en erreur', flowQueued: 'en attente',
        emptyCanvasTitle: 'Créez votre premier flux',
        emptyCanvasHelp: 'Partez d’un modèle prêt à l’emploi, ou ajoutez un nœud puis reliez les étapes suivantes.',
        emptyCanvasTemplates: 'Choisir un modèle de flux',
        emptyCanvasAddNode: 'Ajouter le premier nœud',
        // Onglets palette
        tabFlows: 'Flux', tabPinned: 'Épinglés',
        // Groupes de nœuds
        groupInputs: 'Entrées', groupGeneration: 'Génération', groupMotion: 'Mouvement',
        groupOutput: 'Sortie', groupOrganization: 'Organisation', groupModifiers: 'Modificateurs',
        // Descriptions des groupes
        hintInputs: 'Invites, images sources et références.',
        hintGeneration: 'Blocs de génération image et vidéo.',
        hintMotion: 'Direction caméra, action et timing.',
        hintOutput: 'Livrables finaux et collecteurs de résultats.',
        hintOrganization: 'Structurez les grands flux en sections visuelles.',
        hintModifiers: 'Style, couleurs et personnage appliqués aux nœuds de génération.',
        // Labels de rôle (servent aussi de titres d'items de palette)
        roleLabels: { finalOutput: 'Sortie finale', groupFrame: 'Cadre de groupe', imageGeneration: 'Génération d\'image', imageInput: 'Image source', videoInput: 'Vidéo source', maskInput: 'Masque', motionPrompt: 'Direction de mouvement', prompt: 'Invite', referenceImage: 'Image de référence', videoGeneration: 'Génération vidéo', imageEdit: 'Édition par instruction', removeBackground: 'Suppression de fond', backgroundReplace: 'Remplacement de fond', cameraControl: 'Contrôle caméra', endFrame: 'Frame de fin', audioGeneration: 'Génération audio', upscale: 'Amélioration', stylePreset: 'Style préréglé', colorPalette: 'Palette de couleurs', batchVariants: 'Variantes groupées', modelCompare: 'Comparaison de modèles', characterConsistency: 'Personnage' },
        // Descriptions courtes des items de palette (par rôle)
        paletteDescriptions: { prompt: 'Direction textuelle', imageInput: 'Image source', videoInput: 'Vidéo source', maskInput: 'Masque d\'édition', referenceImage: 'Guide de style', imageGeneration: 'Image fixe', videoGeneration: 'Animer l\'image', motionPrompt: 'Caméra / action', finalOutput: 'Résultat', groupFrame: 'Section visuelle', imageEdit: 'Éditer avec une invite', removeBackground: 'Détourer le sujet', backgroundReplace: 'Nouveau décor', cameraControl: 'Mouvement caméra dirigé', endFrame: 'Dernière image clé', audioGeneration: 'Texte en audio', upscale: 'Agrandir', stylePreset: 'Direction stylistique', colorPalette: 'Direction couleur', batchVariants: 'Variations parallèles', modelCompare: 'Côte à côte', characterConsistency: 'Fixer l\'apparence' },
        // Labels de statut
        statusLabels: { cancelled: 'Annulé', complete: 'Terminé', failed: 'Erreur', idle: 'En attente', queued: 'En file', running: 'En cours' },
        // Statut de révision
        reviewLabels: { open: 'Ouvert', approved: 'Approuvé', needs_work: 'À retravailler' },
        // Catégories de modèles
        catHybrid: 'Hybride', catImageVideo: 'Image vers vidéo', catProduct: 'Produit', catCampaign: 'Campagne', catSocial: 'Social', catCustom: 'Personnalisé',
        // Sources de modèles
        srcAll: 'Sources', srcFavorite: 'Favoris', srcSystem: 'Système', srcMine: 'Les miens', srcPublished: 'Publiés', srcLocal: 'Local',
        // Paramètres modèle image
        paramAspectRatio: 'Format', paramBackground: 'Arrière-plan', paramQuality: 'Qualité', paramSize: 'Taille', paramStyle: 'Style',
        paramDuration: 'Durée', paramLoop: 'Boucle', paramResolution: 'Résolution',
        // États de synchronisation
        syncLoading: 'Chargement', syncSaving: 'Enregistrement', syncReady: 'Espace de travail', syncLocal: 'Local',
        // Contrôles du canvas
        zoomOut: 'Zoom arrière', zoomIn: 'Zoom avant', autoArrange: 'Organiser', fitView: 'Ajuster la vue',
        centerOutput: 'Centrer la sortie', hideGrid: 'Masquer la grille', showGrid: 'Afficher la grille', resetViewport: 'Réinitialiser la vue',
        canvasToolAdd: 'Ajouter un nœud', canvasToolSelect: 'Sélectionner et déplacer', canvasToolPan: 'Déplacer canvas et blocs',
        canvasToolLasso: 'Sélection de zone', canvasToolFit: 'Ajuster le canvas', canvasToolGrid: 'Afficher ou masquer la grille',
        groupSelection: 'Grouper', groupSelectionTitle: 'Grouper les nœuds sélectionnés en workflow',
        groupSelectionDisabled: 'Sélectionne au moins 2 nœuds pour créer un workflow',
        workflowGroupTitle: 'Workflow',
        workflowGroupDescription: 'Workflow groupé',
        // En-tête
        saveStateSaving: 'Enregistrement…', saveStateLocal: 'Local',
        switchProject: 'Changer de projet', currentProject: 'Projet actuel', newProjectBtn: 'Nouveau', newProjectTitle: 'Nouveau projet',
        newProjectDialogTitle: 'Démarrer un nouveau projet', newProjectDialogDesc: 'Choisissez un canvas vierge ou un modèle Canva.',
        newProjectBlankTitle: 'Canvas vierge', newProjectBlankDesc: 'Partez d\'un tableau vide et ajoutez seulement les nœuds utiles.',
        newProjectTemplateTitle: 'Depuis un modèle', newProjectTemplateDesc: 'Utilisez un workflow prêt à adapter pour votre projet.',
        newProjectNoTemplates: 'Aucun modèle disponible avec votre forfait actuel.', newProjectCreateBlank: 'Créer un canvas vierge',
        newProjectUseTemplate: 'Utiliser le modèle',
        noFolder: 'Sans dossier', linkFolder: 'Lier un dossier',
        projectPickerTitle: 'Canvas', projectPickerSearch: 'Rechercher un canva', projectPickerEmpty: 'Aucun canva trouvé.',
        folderPickerTitle: 'Contexte de travail', folderPickerSearch: 'Rechercher un dossier', folderPickerEmpty: 'Aucun dossier trouvé.',
        folderPickerNoneDesc: 'Utiliser ce flux sans dossier projet lié.',
        projectContextBadge: 'Canva', projectContextFallback: 'Workflow image et vidéo',
        cancelRun: 'Annuler', runFlow: 'Lancer', moreActions: 'Plus d\'options',
        refreshProjects: 'Actualiser les projets', duplicateProject: 'Dupliquer le projet',
        deleteProject: 'Supprimer le canva', deleteProjectConfirm: 'Supprimer ":title" ? Il sera retiré de vos canvas.',
        deleteProjectUnsaved: 'Enregistrez ce flux comme projet avant de le supprimer.',
        deleteProjectRunning: 'Annulez la génération en cours avant de supprimer ce projet.',
        deleteProjectSuccess: 'Canva supprimé.', deleteProjectError: 'Impossible de supprimer ce canva.',
        refreshFolders: 'Actualiser les dossiers', openLinkedFolder: 'Ouvrir le dossier lié',
        copyReadOnlyLink: 'Copier le lien lecture seule', createReadOnlyLink: 'Créer un lien lecture seule', revokeReadOnlyLink: 'Révoquer le lien',
        exportFlowJson: 'Exporter le flux JSON', importFlowJson: 'Importer un flux JSON', resetCanvas: 'Réinitialiser le canvas',
        openPanel: 'Ouvrir', collapsePanel: 'Réduire',
        // Palette
        searchPalette: 'Rechercher dans la palette', searchFlows: 'Rechercher des flux', searchPinned: 'Rechercher dans les épinglés',
        flowLibraryEyebrow: 'Bibliothèque de flux', templatesHeading: 'Modèles',
        templatesDesc: 'Points de départ système et espace de travail pour les flux image et vidéo.',
        saveTemplate: 'Enregistrer le flux actuel comme modèle', importTemplates: 'Importer des modèles JSON', exportTemplates: 'Exporter les modèles enregistrés',
        allCategories: 'Catégories', filterByCategory: 'Filtrer par catégorie', filterBySource: 'Filtrer par source',
        systemGroup: 'Système', noSystemMatch: 'Aucun modèle système ne correspond', noSystem: 'Aucun modèle système',
        workspaceGroup: 'Espace de travail', noWorkspaceMatch: 'Aucun modèle d\'espace de travail ne correspond', noWorkspace: 'Aucun modèle d\'espace de travail',
        pinnedHeading: 'Nœuds épinglés', pinnedHint: 'Accédez rapidement aux blocs que vous réutilisez le plus.',
        pinnedEmpty: 'Aucun nœud épinglé ne correspond à votre recherche.', pinnedPrompt: 'Épinglez des nœuds avec l\'étoile pour personnaliser votre palette.',
        // Inspecteur
        flowKicker: 'Flux', nodeKicker: 'Nœud', noNodeSelected: 'Vue d’ensemble',
        titleField: 'Titre', resetNode: 'Réinitialiser le nœud', duplicateNode: 'Dupliquer le nœud', deleteNode: 'Supprimer le nœud',
        // Prévol
        readyToRun: 'Prêt', preflightNeeded: 'À vérifier',
        metricNodes: 'Nœuds', metricLinks: 'Liens', metricGenerators: 'Gén.',
        metricCredits: 'Crédits', metricLastRun: 'Dernier', metricErrors: 'Erreurs',
        fixBeforeRun: 'Bloquants', lastRunErrors: 'Erreurs', runReadiness: 'À faire',
        // Labels des panneaux
        paletteLabel: 'Palette', inspectorLabel: 'Inspecteur',
        // Panneau de révision
        reviewSection: 'Suivi', reviewStatus: 'État', reviewComment: 'Note',
        reviewNotePlaceholder: 'Note du nœud',
        reviewThread: 'Fil', reviewNoComments: 'Aucun commentaire.',
        reviewAddPlaceholder: 'Ajouter une note', reviewAddBtn: 'Ajouter',
        reviewDeleteComment: 'Supprimer le commentaire',
        // Sélecteur de bibliothèque
        libraryEyebrow: 'Bibliothèque', refreshLibrary: 'Actualiser les images de la bibliothèque',
        libraryLoading: 'Chargement des images…', libraryRefreshPrompt: 'Actualisez pour charger les images récentes.',
        librarySearch: 'Rechercher', librarySearchAriaLabel: 'Rechercher dans la bibliothèque',
        libraryNoMatch: 'Aucune image ne correspond à cette recherche.',
        libraryPrevPage: 'Page précédente', libraryNextPage: 'Page suivante',
        imageAssetLabel: 'Image', uploadImage: 'Importer', replaceImage: 'Remplacer', clearImage: 'Effacer',
        imageAssetEmpty: 'Importez une image ou choisissez dans la bibliothèque.',
        imageUploadSuccess: 'Image ajoutée à la bibliothèque.', imageUploadError: 'Import de l’image impossible.',
        imageUploadInvalid: 'Choisissez un fichier image.',
        noNodeMatch: 'Aucun nœud ne correspond à votre recherche.',
        // Descriptions des nœuds sur le canvas (par rôle)
        refreshLibraryVideos: 'Actualiser les vidéos de la bibliothèque',
        libraryVideoLoading: 'Chargement des vidéos...',
        libraryVideoRefreshPrompt: 'Actualisez pour charger les vidéos récentes.',
        libraryVideoSearch: 'Rechercher',
        libraryVideoSearchAriaLabel: 'Rechercher dans les vidéos',
        libraryVideoNoMatch: 'Aucune vidéo ne correspond à cette recherche.',
        videoAssetLabel: 'Vidéo',
        uploadVideo: 'Importer',
        replaceVideo: 'Remplacer',
        clearVideo: 'Effacer',
        videoAssetEmpty: 'Importez une vidéo ou choisissez dans la bibliothèque.',
        videoUploadSuccess: 'Vidéo ajoutée à la bibliothèque.',
        videoUploadError: 'Import de la vidéo impossible.',
        videoUploadInvalid: 'Choisissez un fichier vidéo.',
        nodeDescriptions: {
            prompt: 'Direction textuelle',
            imageInput: 'Image source existante.',
            videoInput: 'Vidéo source existante.',
            maskInput: 'Masque d\'édition localisée.',
            referenceImage: 'Guide de style',
            imageGeneration: 'Créer ou transformer une image fixe.',
            imageEdit: 'Éditer par instruction.',
            removeBackground: 'Détourer le sujet.',
            backgroundReplace: 'Remplacer l\'arrière-plan.',
            videoGeneration: 'Animer l\'image sélectionnée.',
            motionPrompt: 'Direction caméra et mouvement.',
            cameraControl: 'Mouvement caméra du clip.',
            endFrame: 'Image clé finale pour la transition.',
            finalOutput: 'Comparer les générations.',
            groupFrame: '',
            audioGeneration: 'Texte en audio.',
            upscale: 'Agrandir 2× ou 4× par IA.',
            stylePreset: 'Style visuel préréglé.',
            colorPalette: 'Direction couleur.',
            batchVariants: 'N variations en parallèle.',
            modelCompare: 'Résultats côte à côte.',
            characterConsistency: 'Fixer l\'apparence du personnage.',
        },
        customColorsPlaceholder: 'Décrivez les couleurs : vert forêt, ivoire chaud, anthracite…',
        // Boutons & placeholders du canvas
        generateImage: 'Générer l\'image', generateVideo: 'Générer la vidéo', generateAudio: 'Générer l\'audio', upscaleImage: 'Améliorer', generating: 'En cours',
        applyEdit: 'Appliquer', clearResult: 'Effacer',
        generate: 'Générer', rerun: 'Relancer', expand: 'Agrandir', download: 'Télécharger', animateToVideo: 'Animer en vidéo',
        revertToCanvasModel: 'Revenir au modèle du canva', generatingProgress: 'Génération en cours…', done: 'Terminé',
        missingPrompt: 'Invite manquante', missingImage: 'Image manquante', missingVideo: 'Vidéo source manquante', missingInstruction: 'Instruction manquante',
        promptPlaceholder: 'Décrivez la direction visuelle',
        instructionPlaceholder: 'Décrivez la modification (ex. veste en rouge)',
        backgroundPromptPlaceholder: 'Décrivez le nouvel arrière-plan',
        motionPlaceholder: 'Mouvement caméra, rythme, timing',
        cameraPlaceholder: 'Caméra', pacingPlaceholder: 'Rythme',
        // Champs de l'inspecteur spécifique
        fieldPrompt: 'Invite', fieldNegativePrompt: 'Invite négative', fieldStyleNotes: 'Notes de style',
        fieldNotes: 'Notes', fieldMotionPrompt: 'Direction de mouvement', fieldCameraMovement: 'Mouvement caméra',
        fieldPacing: 'Rythme', fieldSubjectAction: 'Action du sujet', fieldDurationIntent: 'Durée visée',
        fieldFrameColor: 'Couleur du cadre', fieldWidth: 'Largeur', fieldHeight: 'Hauteur',
        fieldDescription: 'Description', fieldImageUrl: 'Image source',
        fieldPreviewRatio: 'Format d\'aperçu', fieldPreviewFit: 'Ajustement d\'aperçu',
        fieldReferenceRole: 'Rôle de référence', fieldWeight: 'Poids',
        fieldOutputName: 'Nom de la sortie', fieldDecisionNote: 'Note de décision',
        fieldInstruction: 'Instruction', fieldBackgroundPrompt: 'Nouveau fond',
        fieldCameraMove: 'Mouvement caméra', fieldCameraDirection: 'Direction', fieldCameraIntensity: 'Intensité', fieldCameraSpeed: 'Vitesse',
        // Options de sélection
        optNeutral: 'Neutre', optCropFill: 'Recadrer pour remplir', optFitInside: 'Ajuster à l\'intérieur',
        optStyle: 'Style', optComposition: 'Composition', optCharacter: 'Personnage', optProduct: 'Produit',
        // Enums du contrôle caméra
        camMovements: { static: 'Fixe', pan: 'Panoramique', tilt: 'Inclinaison', zoom: 'Zoom', dolly: 'Travelling', orbit: 'Orbite', crane: 'Grue' },
        camDirections: { none: 'Aucune', left: 'Gauche', right: 'Droite', up: 'Haut', down: 'Bas', in: 'Avant', out: 'Arrière' },
        camSpeeds: { slow: 'Lent', medium: 'Moyen', fast: 'Rapide' },
        // Aperçu & images
        previewImage: 'Aperçu de l\'image', refreshLibraryImages: 'Actualiser les images',
        // Historique des runs
        previewVideo: 'Aperçu de la vidéo',
        runLog: 'Log', clearLog: 'Vider le journal',
        saveStateSaved: 'Enregistré', saveStateConflict: 'Modifié ailleurs',
        saveFailed: 'Ce canva n’a pas pu être enregistré.',
        saveConflict: 'Ce canva a été modifié ailleurs. Rechargez-le avant de continuer, sinon vos changements écraseront les leurs.',
        saveLeaveUnsaved: 'Les dernières modifications n’ont pas pu être enregistrées. Quitter quand même et les perdre ?',
        selectAsFinal: 'Sélectionner comme sortie finale', selectedFinal: 'Sélectionné', selectedFinalLabel: 'Sortie sélectionnée',
        beforeAfterLabel: 'Avant/après',
        // Options modèle
        modelImage: 'Image', modelVideo: 'Vidéo', modelAudio: 'Audio',
        // Nœud audio
        noVoiceAvailable: 'Aucune voix disponible. Configurez des voix dans les paramètres Voix.',
        voiceModelUnavailable: 'Modèle audio non inclus dans votre forfait',
        audioOutputLabel: 'Sortie audio',
        voiceLabel: 'Voix', voiceAuto: 'Choisir une voix',
        audioMissingPrompt: 'Ajoutez une invite avant de générer l’audio.',
        audioModelUnavailable: 'Choisissez d’abord un modèle audio actif dans cet espace.',
        audioMissingVoice: 'Choisissez une voix compatible avant de générer l’audio.',
        modelUnavailable: 'Modèle non inclus dans votre forfait', upgradePlan: 'Gérer l’accès',
        imageModelUnavailable: 'Sélectionnez un modèle image inclus dans votre forfait.',
        videoModelUnavailable: 'Sélectionnez un modèle vidéo inclus dans votre forfait.',
        upscaleModelUnavailable: 'Sélectionnez un modèle d’amélioration inclus dans votre forfait.',
        compareModelUnavailable: 'Sélectionnez au moins un modèle image inclus dans votre forfait.',
        costUnavailable: 'Coût indisponible', costUnknown: 'À confirmer',
        estimatePrefix: 'Est.', actualPrefix: 'Réel', creditOne: 'crédit', creditMany: 'crédits',
        minimumCreditsRequired: 'Credits minimum requis',
        unavailableModelSingular: 'modèle à activer', unavailableModelPlural: 'modèles à activer',
        unavailableModelShort: 'à activer',
        imageFeatureDisabled: 'La génération image est désactivée pour cet espace de travail.',
        videoFeatureDisabled: 'La génération vidéo est désactivée pour cet espace de travail.',
        audioFeatureDisabled: 'La voix off est désactivée pour cet espace de travail.',
        workFolderContextUnavailable: 'Le contexte du dossier projet lié est indisponible ; génération sans ce contexte.',
        // Aperçu de template
        previewTemplateBack: 'Retour', loadTemplate: 'Charger le modèle',
        previewNodeCount: 'nœuds', previewEdgeCount: 'liaisons',
        // Remplacement de modèle par nœud
        nodeModelOverride: 'Modèle par nœud — réinitialisé au modèle global au prochain changement',
        // Variantes groupées
        fieldCount: 'Variantes', batchGenerate: 'Générer les variantes', batchSelectHint: 'Cliquez pour sélectionner',
        batchVariantLabel: 'Variante',
        // Comparaison de modèles
        compareGenerate: 'Comparer les modèles', compareSelectHint: 'Cliquez pour choisir le gagnant',
        compareSlotLabel: 'Slot de modèle', compareGlobalModel: 'Modèle global',
        // Cohérence personnage
        fieldCharacterName: 'Nom du personnage', fieldCharacterDesc: 'Description', fieldStrength: 'Intensité',
        characterPlaceholder: 'Décrivez l\'apparence du personnage…',
        // Tooltips (run verrouillé)
        resetNodeLocked: 'Annulez la génération en cours avant de réinitialiser',
        deleteNodeLocked: 'Annulez la génération en cours avant de supprimer',
    },
};
const S = VS_STRINGS[VS_LOCALE] || VS_STRINGS.en;


function formatUnavailableModelCount(count, compact = false) {
    const total = Number(count || 0);

    if (compact) {
        return `${total} ${S.unavailableModelShort}`;
    }

    const label = total > 1 ? S.unavailableModelPlural : S.unavailableModelSingular;

    return `${total} ${label}`;
}

// Known catalog description values — translated at render time, user text preserved
const CATALOG_DESC_SET = new Set([
    'Text direction', 'Use an existing image as a source.', 'Source image',
    'Guide style, character, product, or composition.', 'Style guide',
    'Existing product or campaign asset.', 'Lighting, mood, or art direction reference.',
    'Create or transform a still frame.', 'Create the first still frame.',
    'Create the campaign still frame.', 'Create a source image for video.',
    'Animate the selected image.', 'Animate image', 'Animate the selected still.', 'Animate the source image.',
    'Camera and motion direction.', 'Camera/action',
    'Collect outputs and compare runs.', 'Label and frame canvas sections.',
    'Text to speech', 'Convert text to an audio file.', 'Convertir du texte en fichier audio.',
    'Scale up', 'Enhance and enlarge an image 2× or 4× with neural AI.', 'Améliorer et agrandir une image 2× ou 4× par IA neurale.',
    'Curated look', 'Apply a curated visual style to connected generation nodes.', 'Applique un style visuel préréglé aux nœuds de génération connectés.',
    'Color direction', 'Constrain the color direction of connected generation nodes.', 'Contraint la direction couleur des nœuds de génération connectés.',
    // Old descriptions being shortened (needed for canvas migration of existing nodes)
    'Edit an image from a written instruction.', 'Cut the subject out of its background.',
    'Regenerate the background, keep the subject.', 'Directed camera movement for the clip.',
    'Collect outputs and compare runs.',
    'Utiliser une image existante comme source.', 'Éditer une image à partir d\'une instruction.',
    'Détourer le sujet de son arrière-plan.', 'Régénérer le fond en gardant le sujet.',
    'Mouvement de caméra dirigé pour le clip.', 'Collecter les sorties et comparer les générations.',
    // Phase 3 nodes (old long descriptions → now short)
    'Generate N parallel image variations from the same prompt.', 'N parallel variations.',
    'Run the same prompt on multiple models and pick the winner.', 'Side-by-side model results.',
    'Lock a character appearance for consistent image and video generation.', 'Lock character appearance.',
    'N variations en parallèle.', 'Résultats côte à côte.', 'Fixer l\'apparence du personnage.',
    'Génère N variations d\'image en parallèle depuis la même invite.',
    'Lance la même invite sur plusieurs modèles et choisissez le gagnant.',
    'Fixe l\'apparence d\'un personnage pour une génération cohérente.',
]);
const getNodeDesc = (data) => {
    const raw = data?.description;
    const translated = S.nodeDescriptions[data?.role];
    return (translated && (!raw || CATALOG_DESC_SET.has(raw))) ? translated : (raw || '');
};
// ──────────────────────────────────────────────────────────────────────────────

const STORAGE_KEY = 'avatawork.visual-studio.flow.v2';
const USER_TEMPLATE_STORAGE_KEY = 'avatawork.visual-studio.templates.v1';
const PALETTE_FAVORITES_STORAGE_KEY = 'avatawork.visual-studio.palette-favorites.v1';
const LEGACY_STORAGE_KEYS = ['avatawork.visual-studio.flow.v1'];
// Objet stable : un objet neuf à chaque rendu relance la synchronisation du store React Flow sans fin.
const REACT_FLOW_PRO_OPTIONS = { hideAttribution: true };
const DEFAULT_PROJECT_TITLE = VS_LOCALE === 'fr' ? 'Flux image + vidéo' : 'Hybrid image + video flow';
const RUN_LOG_LIMIT = 25;
const MAX_USER_TEMPLATES = 12;
const LIBRARY_IMAGE_LIMIT = 24;
const LIBRARY_IMAGE_PAGE_SIZE = 6;
const LIBRARY_IMAGE_NODE_ROLES = new Set(['imageInput', 'referenceImage', 'maskInput', 'endFrame', 'characterConsistency']);
const LIBRARY_VIDEO_LIMIT = 24;
const LIBRARY_VIDEO_PAGE_SIZE = 6;
const LIBRARY_VIDEO_NODE_ROLES = new Set(['videoInput']);
const TEMPLATE_CATEGORY_OPTIONS = [
    { id: 'hybrid', label: S.catHybrid },
    { id: 'image-video', label: S.catImageVideo },
    { id: 'product', label: S.catProduct },
    { id: 'campaign', label: S.catCampaign },
    { id: 'social', label: S.catSocial },
    { id: 'custom', label: S.catCustom },
];
const TEMPLATE_SOURCE_OPTIONS = [
    { id: 'all', label: S.srcAll },
    { id: 'favorite', label: S.srcFavorite },
    { id: 'system', label: S.srcSystem },
    { id: 'mine', label: S.srcMine },
    { id: 'published', label: S.srcPublished },
    { id: 'local', label: S.srcLocal },
];
const IMAGE_LEGACY_MODEL_PARAM_KEYS = {
    aspect_ratio: 'ratio',
    quality: 'quality',
    seed: 'seed',
    style_strength: 'styleStrength',
};
const VIDEO_LEGACY_MODEL_PARAM_KEYS = {
    aspect_ratio: 'aspectRatio',
    duration: 'duration',
    motion_strength: 'motionStrength',
    resolution: 'resolution',
};
const IMAGE_MODEL_PARAM_PRESENTATION = {
    aspect_ratio: { icon: 'ti-crop-portrait', label: S.paramAspectRatio },
    background: { icon: 'ti-background', label: S.paramBackground },
    quality: { icon: 'ti-grid-dots', label: S.paramQuality },
    size: { icon: 'ti-maximize', label: S.paramSize },
    style: { icon: 'ti-palette', label: S.paramStyle },
};
const VIDEO_MODEL_PARAM_PRESENTATION = {
    aspect_ratio: { icon: 'ti-crop-portrait', label: S.paramAspectRatio },
    duration: { icon: 'ti-clock', label: S.paramDuration },
    loop: { icon: 'ti-infinity', label: S.paramLoop },
    resolution: { icon: 'ti-maximize', label: S.paramResolution },
};
const DEFAULT_VIEWPORT = {
    x: 40,
    y: 40,
    zoom: 0.72,
};
const FLOW_MIN_ZOOM = 0.25;
const FLOW_MAX_ZOOM = 1.4;
const CANVAS_MODES = {
    select: 'select',
    lasso: 'lasso',
};
const TRANSIENT_NODE_STATUSES = new Set(['queued', 'running']);
const FAILED_NODE_STATUSES = new Set(['failed', 'error']);
const AUTO_LAYOUT_START_X = 120;
const AUTO_LAYOUT_START_Y = 120;
const AUTO_LAYOUT_COLUMN_GAP = 340;
const AUTO_LAYOUT_ROW_GAP = 260;
const AUTO_LAYOUT_ROLE_COLUMNS = {
    prompt: 0,
    imageInput: 0,
    videoInput: 0,
    referenceImage: 0,
    maskInput: 0,
    endFrame: 0,
    stylePreset: 0,
    colorPalette: 0,
    characterConsistency: 0,
    imageGeneration: 1,
    batchVariants: 1,
    modelCompare: 1,
    imageEdit: 2,
    removeBackground: 2,
    backgroundReplace: 2,
    upscale: 2,
    motionPrompt: 3,
    cameraControl: 3,
    videoGeneration: 4,
    audioGeneration: 4,
    finalOutput: 5,
};
const AUTO_LAYOUT_ROLE_ORDER = {
    stylePreset: 0,
    colorPalette: 1,
    prompt: 2,
    imageInput: 3,
    videoInput: 4,
    referenceImage: 5,
    maskInput: 6,
    endFrame: 7,
    characterConsistency: 8,
    imageGeneration: 9,
    batchVariants: 10,
    modelCompare: 11,
    imageEdit: 12,
    removeBackground: 13,
    backgroundReplace: 14,
    upscale: 15,
    motionPrompt: 16,
    cameraControl: 17,
    videoGeneration: 18,
    audioGeneration: 19,
    finalOutput: 20,
};
const IMAGE_PREVIEW_RATIO_OPTIONS = ['16:9', '9:16', '1:1', '4:3', '3:4'];
const IMAGE_PREVIEW_FIT_OPTIONS = ['cover', 'contain'];
const STYLE_PRESET_OPTIONS = [
    { value: '', label: VS_LOCALE === 'fr' ? '— Aucun —' : '— None —', text: '' },
    { value: 'cinematic', label: __('Cinematic'), text: 'Cinematic film look — anamorphic lens, warm shadow depth, premium commercial grade lighting, shallow depth of field, high contrast.' },
    { value: 'editorial', label: __('Editorial'), text: 'Editorial photography — studio high-key lighting, neutral clean backdrop, fashion composition, sharp detail, magazine-quality finish.' },
    { value: 'luxury', label: __('Luxury'), text: 'Luxury brand aesthetic — impeccable surface texture, indirect warm light, premium material sheen, aspirational minimalism, rich shadow depth.' },
    { value: 'documentary', label: __('Documentary'), text: 'Documentary photography — natural available light, authentic unposed moment, handheld energy, raw candid expression, grain texture.' },
    { value: 'soft_film', label: __('Soft film'), text: 'Soft film grain, pastel color grading, hazy highlights, vintage Kodak palette, gentle bokeh, warm romantic atmosphere.' },
    { value: 'bold_graphic', label: __('Bold graphic'), text: 'Bold graphic design aesthetic — strong geometric composition, high contrast color blocks, powerful typography influence, flat graphic elements.' },
    { value: 'dark_moody', label: __('Dark & moody'), text: 'Dark atmospheric mood — deep shadow pools, low-key dramatic lighting, noir influence, moody color palette, cinematic tension.' },
    { value: 'clean_commercial', label: __('Clean commercial'), text: 'Clean commercial photography — crisp neutral light, sharp product detail, modern minimal background, premium advertising finish.' },
];
const COLOR_PALETTE_OPTIONS = [
    { value: '', label: VS_LOCALE === 'fr' ? '— Aucune —' : '— None —', colors: [], text: '' },
    { value: 'earth', label: __('Earth tones'), colors: ['#C4866A', '#D9C4A7', '#6B4A2A', '#8A9E7E'], text: 'Warm earth tones — terracotta, warm linen, deep umber, sage green.' },
    { value: 'cool_minimal', label: __('Cool minimal'), colors: ['#F2F4F7', '#C8D3DE', '#526070', '#2C3E4C'], text: 'Cool minimal palette — off-white, pale blue-grey, cool stone, dark slate.' },
    { value: 'jewel', label: __('Rich jewel'), colors: ['#1A3A6B', '#2E7D5F', '#8B1A3A', '#5C2D8C'], text: 'Rich jewel tones — deep sapphire, emerald, ruby, amethyst.' },
    { value: 'monochrome', label: 'Monochrome', colors: ['#F5F5F5', '#808080', '#404040', '#121212'], text: 'Monochrome — white, mid grey, dark charcoal, near-black.' },
    { value: 'warm_sunset', label: __('Warm sunset'), colors: ['#F5C842', '#F4883E', '#E85D3A', '#B8334A'], text: 'Warm sunset — golden yellow, amber, deep coral, crimson.' },
    { value: 'nordic', label: __('Nordic'), colors: ['#F0EDE8', '#C8BFB2', '#8DAE9E', '#4A7C6F'], text: 'Nordic palette — warm cream, birch grey, eucalyptus green, deep moss.' },
    { value: 'custom', label: VS_LOCALE === 'fr' ? 'Personnalisé…' : 'Custom…', colors: [], text: '' },
];
const VisualStudioContext = createContext(null);
const resizeObserverGuard = {
    count: 0,
    native: null,
};

const seedPrompt = VS_LOCALE === 'fr'
    ? 'Concept de branding sportif dynamique, photo d’action cinématographique, athlète vu de dos, typographie de maillot affirmée, ciel bleu dégagé, lumière commerciale premium, image de campagne haut de gamme, détail produit net.'
    : 'Dynamic sports branding concept, cinematic action photo, athlete seen from behind, bold jersey typography, clear blue sky, premium commercial lighting, high-end campaign image, sharp product detail.';

const FLOW_STORAGE_VERSION = 3;
// A function, so its texts are translated when the catalogue is read, not when the module loads.
const nodeCatalog = () => [
    {
        group: 'Inputs',
        items: [
            {
                id: 'prompt',
                type: 'promptNode',
                icon: 'ti-message-2',
                title: __('Prompt'),
                description: __('Text direction'),
                data: {
                    role: 'prompt',
                    title: __('Prompt'),
                    prompt: '',
                    negativePrompt: '',
                    styleNotes: '',
                    notes: '',
                },
            },
            {
                id: 'imageInput',
                type: 'assetNode',
                icon: 'ti-photo-up',
                title: __('Input image'),
                description: __('Source image'),
                data: {
                    role: 'imageInput',
                    kind: 'image',
                    title: __('Input image'),
                    description: S.nodeDescriptions.imageInput,
                    imageUrl: '',
                    previewFit: 'cover',
                    previewRatio: '16:9',
                    status: 'idle',
                },
            },
            {
                id: 'videoInput',
                type: 'assetNode',
                icon: 'ti-video-plus',
                title: __('Input video'),
                description: __('Source video'),
                data: {
                    role: 'videoInput',
                    kind: 'video',
                    title: __('Input video'),
                    description: S.nodeDescriptions.videoInput,
                    videoUrl: '',
                    previewFit: 'cover',
                    previewRatio: '16:9',
                    status: 'idle',
                },
            },
            {
                id: 'referenceImage',
                type: 'assetNode',
                icon: 'ti-photo-search',
                title: __('Reference image'),
                description: __('Style guide'),
                data: {
                    role: 'referenceImage',
                    kind: 'reference',
                    title: __('Reference image'),
                    description: S.nodeDescriptions.referenceImage,
                    imageUrl: '',
                    previewFit: 'cover',
                    previewRatio: '16:9',
                    referenceRole: 'style',
                    weight: 50,
                    status: 'idle',
                },
            },
            {
                id: 'maskInput',
                type: 'assetNode',
                icon: 'ti-mask',
                title: __('Mask'),
                description: __('Edit mask'),
                data: {
                    role: 'maskInput',
                    kind: 'image',
                    title: __('Mask'),
                    description: S.nodeDescriptions.maskInput,
                    imageUrl: '',
                    previewFit: 'cover',
                    previewRatio: '16:9',
                    status: 'idle',
                },
            },
            {
                id: 'endFrame',
                type: 'assetNode',
                icon: 'ti-photo-down',
                title: __('Final image'),
                description: __('Last keyframe'),
                data: {
                    role: 'endFrame',
                    kind: 'image',
                    title: __('Final image'),
                    description: S.nodeDescriptions.endFrame,
                    imageUrl: '',
                    previewFit: 'cover',
                    previewRatio: '16:9',
                    status: 'idle',
                },
            },
            {
                id: 'characterConsistency',
                type: 'characterNode',
                icon: 'ti-user-circle',
                title: __('Character'),
                description: __('Lock appearance'),
                data: {
                    role: 'characterConsistency',
                    title: __('Character'),
                    description: S.nodeDescriptions.characterConsistency,
                    characterName: __('Character'),
                    characterDesc: '',
                    strength: 75,
                    imageUrl: '',
                    status: 'idle',
                },
            },
        ],
    },
    {
        group: 'Modifiers',
        items: [
            {
                id: 'stylePreset',
                type: 'modifierNode',
                icon: 'ti-palette',
                title: __('Style preset'),
                description: __('Polished look'),
                data: {
                    role: 'stylePreset',
                    title: __('Style preset'),
                    description: S.nodeDescriptions.stylePreset,
                    preset: '',
                    notes: '',
                },
            },
            {
                id: 'colorPalette',
                type: 'modifierNode',
                icon: 'ti-color-swatch',
                title: __('Color palette'),
                description: __('Color direction'),
                data: {
                    role: 'colorPalette',
                    title: __('Color palette'),
                    description: S.nodeDescriptions.colorPalette,
                    paletteKey: '',
                    customColors: '',
                },
            },
        ],
    },
    {
        group: 'Generation',
        items: [
            {
                id: 'imageGeneration',
                type: 'mediaNode',
                icon: 'ti-photo-spark',
                title: __('Image generation step'),
                description: __('Still frame'),
                data: {
                    role: 'imageGeneration',
                    kind: 'image',
                    title: __('Image generation step'),
                    description: S.nodeDescriptions.imageGeneration,
                    status: 'idle',
                    ratio: '16:9',
                    quality: '',
                    seed: '',
                    styleStrength: 50,
                    modelKey: '',
                },
            },
            {
                id: 'imageEdit',
                type: 'mediaNode',
                icon: 'ti-wand',
                title: __('Edit with instructions'),
                description: __('Edit with a prompt'),
                data: {
                    role: 'imageEdit',
                    kind: 'image',
                    title: __('Edit with instructions'),
                    description: S.nodeDescriptions.imageEdit,
                    status: 'idle',
                    instruction: '',
                    ratio: '',
                    quality: '',
                    params: {},
                    modelKey: '',
                },
            },
            {
                id: 'removeBackground',
                type: 'mediaNode',
                icon: 'ti-eraser',
                title: __('Remove background'),
                description: __('Cut out subject'),
                data: {
                    role: 'removeBackground',
                    kind: 'image',
                    title: __('Remove background'),
                    description: S.nodeDescriptions.removeBackground,
                    status: 'idle',
                    instruction: 'Supprimer le fond et garder le sujet sur un fond transparent.',
                    params: { background: 'transparent' },
                    modelKey: '',
                },
            },
            {
                id: 'backgroundReplace',
                type: 'mediaNode',
                icon: 'ti-photo-edit',
                title: __('Replace background'),
                description: __('New backdrop'),
                data: {
                    role: 'backgroundReplace',
                    kind: 'image',
                    title: __('Replace background'),
                    description: S.nodeDescriptions.backgroundReplace,
                    status: 'idle',
                    instruction: '',
                    ratio: '',
                    quality: '',
                    params: {},
                    modelKey: '',
                },
            },
            {
                id: 'videoGeneration',
                type: 'mediaNode',
                icon: 'ti-video',
                title: __('Video generation'),
                description: __('Animate image'),
                data: {
                    role: 'videoGeneration',
                    kind: 'video',
                    title: __('Video generation'),
                    description: S.nodeDescriptions.videoGeneration,
                    status: 'idle',
                    duration: '5',
                    aspectRatio: '16:9',
                    resolution: '',
                    motionStrength: 50,
                    modelKey: '',
                },
            },
            {
                id: 'audioGeneration',
                type: 'mediaNode',
                icon: 'ti-speakerphone',
                title: __('Audio generation'),
                description: __('Text to speech'),
                data: {
                    role: 'audioGeneration',
                    kind: 'audio',
                    title: __('Audio generation'),
                    description: S.nodeDescriptions.audioGeneration,
                    status: 'idle',
                    voiceId: '',
                    voiceName: '',
                    modelKey: '',
                },
            },
            {
                id: 'upscale',
                type: 'mediaNode',
                icon: 'ti-zoom-in',
                title: __('Upscale'),
                description: __('Scale up'),
                data: {
                    role: 'upscale',
                    kind: 'image',
                    title: __('Upscale'),
                    description: S.nodeDescriptions.upscale,
                    status: 'idle',
                    params: {},
                    modelKey: '',
                },
            },
            {
                id: 'batchVariants',
                type: 'batchNode',
                icon: 'ti-copy',
                title: __('Batch variants'),
                description: __('Parallel variations'),
                data: {
                    role: 'batchVariants',
                    kind: 'image',
                    title: __('Batch variants'),
                    description: S.nodeDescriptions.batchVariants,
                    status: 'idle',
                    count: 3,
                    outputs: [],
                    selectedIndex: 0,
                    output: null,
                    ratio: '16:9',
                    quality: '',
                    params: {},
                    modelKey: '',
                },
            },
            {
                id: 'modelCompare',
                type: 'compareNode',
                icon: 'ti-layout-columns',
                title: __('Model comparison'),
                description: __('Models side by side'),
                data: {
                    role: 'modelCompare',
                    kind: 'image',
                    title: __('Model comparison'),
                    description: S.nodeDescriptions.modelCompare,
                    status: 'idle',
                    slots: [{ modelKey: '' }, { modelKey: '' }],
                    outputs: [],
                    selectedIndex: null,
                    output: null,
                    ratio: '16:9',
                    params: {},
                },
            },
        ],
    },
    {
        group: 'Motion',
        items: [
            {
                id: 'motionPrompt',
                type: 'motionNode',
                icon: 'ti-movie',
                title: __('Motion prompt'),
                description: __('Camera/action'),
                data: {
                    role: 'motionPrompt',
                    title: __('Motion prompt'),
                    prompt: '',
                    cameraMotion: '',
                    pacing: '',
                    subjectAction: '',
                    durationIntent: '',
                },
            },
            {
                id: 'cameraControl',
                type: 'motionNode',
                icon: 'ti-video-plus',
                title: __('Camera control'),
                description: __('Directed camera move'),
                data: {
                    role: 'cameraControl',
                    title: __('Camera control'),
                    cameraMove: 'static',
                    cameraDirection: 'none',
                    cameraIntensity: 50,
                    cameraSpeed: 'medium',
                },
            },
        ],
    },
    {
        group: 'Output',
        items: [
            {
                id: 'finalOutput',
                type: 'outputNode',
                icon: 'ti-package-export',
                title: __('Final output'),
                description: __('Result'),
                data: {
                    role: 'finalOutput',
                    title: __('Final output'),
                    decisionNote: '',
                    outputName: __('Final output'),
                },
            },
        ],
    },
    {
        group: 'Organization',
        items: [
            {
                id: 'groupFrame',
                type: 'frameNode',
                icon: 'ti-frame',
                title: __('Group frame'),
                description: __('Visual section'),
                data: {
                    role: 'groupFrame',
                    title: __('Creative sequence'),
                    description: __('Organize image and video steps.'),
                    frameColor: 'neutral',
                    frameHeight: 340,
                    frameWidth: 720,
                },
            },
        ],
    },
];
const PALETTE_NODE_GROUP_META = {
    Inputs: {
        id: 'inputs',
        icon: 'ti-layout-grid-add',
        label: S.groupInputs,
        hint: S.hintInputs,
    },
    Generation: {
        id: 'generation',
        icon: 'ti-bolt',
        label: S.groupGeneration,
        hint: S.hintGeneration,
    },
    Motion: {
        id: 'motion',
        icon: 'ti-movie',
        label: S.groupMotion,
        hint: S.hintMotion,
    },
    Output: {
        id: 'output',
        icon: 'ti-package-export',
        label: S.groupOutput,
        hint: S.hintOutput,
    },
    Organization: {
        id: 'organization',
        icon: 'ti-frame',
        label: S.groupOrganization,
        hint: S.hintOrganization,
    },
    Modifiers: {
        id: 'modifiers',
        icon: 'ti-adjustments-horizontal',
        label: S.groupModifiers,
        hint: S.hintModifiers,
    },
};
const nodeCatalogItems = () => nodeCatalog().flatMap((group) => group.items);
const NODE_RULES = {
    groupFrame: [],
    stylePreset: ['imageGeneration', 'imageEdit', 'backgroundReplace', 'videoGeneration', 'batchVariants', 'modelCompare'],
    colorPalette: ['imageGeneration', 'imageEdit', 'backgroundReplace', 'videoGeneration', 'batchVariants', 'modelCompare'],
    characterConsistency: ['imageGeneration', 'imageEdit', 'backgroundReplace', 'videoGeneration', 'batchVariants', 'modelCompare'],
    prompt: ['imageGeneration', 'imageEdit', 'removeBackground', 'backgroundReplace', 'motionPrompt', 'cameraControl', 'videoGeneration', 'audioGeneration', 'batchVariants', 'modelCompare'],
    imageInput: ['imageGeneration', 'imageEdit', 'removeBackground', 'backgroundReplace', 'upscale', 'videoGeneration', 'finalOutput', 'batchVariants', 'modelCompare'],
    videoInput: ['videoGeneration'],
    maskInput: ['imageEdit', 'backgroundReplace'],
    referenceImage: ['imageGeneration', 'imageEdit', 'backgroundReplace', 'videoGeneration', 'batchVariants', 'modelCompare'],
    imageGeneration: ['imageEdit', 'removeBackground', 'backgroundReplace', 'upscale', 'videoGeneration', 'finalOutput'],
    imageEdit: ['imageEdit', 'removeBackground', 'backgroundReplace', 'upscale', 'videoGeneration', 'finalOutput'],
    removeBackground: ['imageEdit', 'backgroundReplace', 'upscale', 'videoGeneration', 'finalOutput'],
    backgroundReplace: ['imageEdit', 'upscale', 'videoGeneration', 'finalOutput'],
    upscale: ['imageEdit', 'removeBackground', 'backgroundReplace', 'upscale', 'videoGeneration', 'finalOutput'],
    batchVariants: ['imageEdit', 'removeBackground', 'backgroundReplace', 'upscale', 'videoGeneration', 'finalOutput'],
    modelCompare: ['imageEdit', 'removeBackground', 'backgroundReplace', 'upscale', 'videoGeneration', 'finalOutput'],
    endFrame: ['videoGeneration'],
    motionPrompt: ['videoGeneration'],
    cameraControl: ['videoGeneration'],
    videoGeneration: ['finalOutput'],
    audioGeneration: ['finalOutput'],
    finalOutput: [],
};
const ROLE_LABELS = S.roleLabels;
const STATUS_LABELS = S.statusLabels;
const STATUS_ICONS = {
    cancelled: 'ti-player-stop-filled',
    complete: 'ti-check',
    failed: 'ti-alert-square-rounded',
    idle: 'ti-circle',
    queued: 'ti-clock',
    running: 'spinner',
};
const REVIEW_STATUS_LABELS = S.reviewLabels;
const REVIEW_STATUS_ICONS = {
    open: 'ti-message-circle',
    approved: 'ti-circle-check',
    needs_work: 'ti-flag',
};

const defaultNodes = [
    {
        id: 'prompt',
        type: 'promptNode',
        position: { x: 360, y: 190 },
        data: {
            role: 'prompt',
            title: S.roleLabels.prompt,
            prompt: seedPrompt,
        },
    },
    {
        id: 'image',
        type: 'mediaNode',
        position: { x: 700, y: 150 },
        data: {
            role: 'imageGeneration',
            kind: 'image',
            title: S.roleLabels.imageGeneration,
            description: S.nodeDescriptions.imageGeneration,
            status: 'idle',
            ratio: '16:9',
        },
    },
    {
        id: 'motion',
        type: 'motionNode',
        position: { x: 1040, y: 190 },
        data: {
            role: 'motionPrompt',
            title: S.roleLabels.motionPrompt,
            prompt: (VS_LOCALE === 'fr' ? 'Travelling avant lent et cinématographique, énergie caméra à l’épaule, mouvement du tissu, rythme publicitaire premium.' : 'Slow cinematic push-in, natural handheld energy, fabric movement, premium ad pacing.'),
        },
    },
    {
        id: 'video',
        type: 'mediaNode',
        position: { x: 1360, y: 150 },
        data: {
            role: 'videoGeneration',
            kind: 'video',
            title: S.roleLabels.videoGeneration,
            description: S.nodeDescriptions.videoGeneration,
            status: 'idle',
            duration: '5',
            aspectRatio: '16:9',
            motionStrength: 50,
        },
    },
    {
        id: 'output',
        type: 'outputNode',
        position: { x: 1690, y: 160 },
        data: {
            role: 'finalOutput',
            title: S.roleLabels.finalOutput,
        },
    },
];

const defaultEdges = [
    {
        id: 'prompt-image',
        source: 'prompt',
        target: 'image',
        animated: true,
        markerEnd: { type: MarkerType.ArrowClosed },
    },
    {
        id: 'image-video',
        source: 'image',
        target: 'video',
        markerEnd: { type: MarkerType.ArrowClosed },
    },
    {
        id: 'image-output',
        source: 'image',
        target: 'output',
        markerEnd: { type: MarkerType.ArrowClosed },
    },
    {
        id: 'motion-video',
        source: 'motion',
        target: 'video',
        animated: true,
        markerEnd: { type: MarkerType.ArrowClosed },
    },
    {
        id: 'video-output',
        source: 'video',
        target: 'output',
        markerEnd: { type: MarkerType.ArrowClosed },
    },
];

const ROLE_ICON_MAP = {
    prompt: 'ti-message-2', imageInput: 'ti-photo-up', videoInput: 'ti-video-plus',
    maskInput: 'ti-mask', referenceImage: 'ti-photo-search',
    endFrame: 'ti-photo-down', imageGeneration: 'ti-photo-spark',
    imageEdit: 'ti-wand', removeBackground: 'ti-eraser', backgroundReplace: 'ti-photo-edit',
    upscale: 'ti-zoom-in', motionPrompt: 'ti-movie', cameraControl: 'ti-video-plus',
    videoGeneration: 'ti-video', audioGeneration: 'ti-speakerphone',
    finalOutput: 'ti-package-export', stylePreset: 'ti-palette', colorPalette: 'ti-color-swatch',
    batchVariants: 'ti-copy', modelCompare: 'ti-layout-columns', characterConsistency: 'ti-user-circle',
};

const SYSTEM_FLOW_TEMPLATES = [
    {
        id: 'system-hybrid-campaign',
        title: DEFAULT_PROJECT_TITLE,
        description: (VS_LOCALE === 'fr' ? 'Invite → image → mouvement → vidéo → sortie' : 'Prompt → image → motion → video → output'),
        category: 'hybrid',
        tags: ['campaign', 'image', 'video'],
        system: true,
        createFlow: () => ({
            nodes: defaultNodes,
            edges: defaultEdges,
            models: {},
        }),
    },
    {
        id: 'system-product-motion',
        title: (VS_LOCALE === 'fr' ? 'Étude d’animation produit' : 'Product motion study'),
        description: (VS_LOCALE === 'fr' ? 'Image source + référence → image → vidéo' : 'Source image + reference → image → video'),
        category: 'product',
        tags: ['product', 'reference', 'motion'],
        system: true,
        createFlow: () => ({
            nodes: [
                {
                    id: 'prompt',
                    type: 'promptNode',
                    position: { x: 340, y: 160 },
                    data: {
                        role: 'prompt',
                        title: __('Product prompt'),
                        prompt: (VS_LOCALE === 'fr' ? 'Packshot produit premium, lumière studio épurée, détail net des matières, composition commerciale.' : 'Premium product hero shot, clean studio lighting, sharp material detail, commercial composition.'),
                    },
                },
                {
                    id: 'source',
                    type: 'assetNode',
                    position: { x: 340, y: 430 },
                    data: {
                        role: 'imageInput',
                        kind: 'image',
                        title: __('Source image'),
                        description: __('Existing product or campaign asset.'),
                        imageUrl: '',
                        previewFit: 'cover',
                        previewRatio: '16:9',
                        status: 'idle',
                    },
                },
                {
                    id: 'reference',
                    type: 'assetNode',
                    position: { x: 650, y: 430 },
                    data: {
                        role: 'referenceImage',
                        kind: 'reference',
                        title: __('Style reference'),
                        description: __('Lighting, mood, or art direction reference.'),
                        imageUrl: '',
                        previewFit: 'cover',
                        previewRatio: '16:9',
                        referenceRole: 'style',
                        weight: 45,
                        status: 'idle',
                    },
                },
                {
                    id: 'image',
                    type: 'mediaNode',
                    position: { x: 760, y: 160 },
                    data: {
                        role: 'imageGeneration',
                        kind: 'image',
                        title: S.roleLabels.imageGeneration,
                        description: VS_LOCALE === 'fr' ? 'Crée l’image fixe de campagne.' : 'Create the campaign still frame.',
                        status: 'idle',
                        ratio: '16:9',
                    },
                },
                {
                    id: 'motion',
                    type: 'motionNode',
                    position: { x: 1100, y: 160 },
                    data: {
                        role: 'motionPrompt',
                        title: S.roleLabels.motionPrompt,
                        prompt: (VS_LOCALE === 'fr' ? 'Travelling avant lent, parallaxe subtile, révélation premium, mouvement de caméra maîtrisé.' : 'Slow dolly-in, subtle parallax, premium reveal, controlled camera movement.'),
                    },
                },
                {
                    id: 'video',
                    type: 'mediaNode',
                    position: { x: 1400, y: 160 },
                    data: {
                        role: 'videoGeneration',
                        kind: 'video',
                        title: S.roleLabels.videoGeneration,
                        description: VS_LOCALE === 'fr' ? 'Anime l’image sélectionnée.' : 'Animate the selected still.',
                        status: 'idle',
                        duration: '5',
                        aspectRatio: '16:9',
                        motionStrength: 35,
                    },
                },
                {
                    id: 'output',
                    type: 'outputNode',
                    position: { x: 1730, y: 190 },
                    data: {
                        role: 'finalOutput',
                        title: S.roleLabels.finalOutput,
                        outputName: VS_LOCALE === 'fr' ? 'Sortie animation produit' : 'Product motion output',
                    },
                },
            ],
            edges: [
                createFlowEdge('prompt', 'image'),
                createFlowEdge('source', 'image'),
                createFlowEdge('reference', 'image'),
                createFlowEdge('image', 'video'),
                createFlowEdge('motion', 'video'),
                createFlowEdge('video', 'output'),
            ],
            models: {},
        }),
    },
    {
        id: 'system-image-to-video',
        title: (VS_LOCALE === 'fr' ? 'Image vers vidéo' : 'Image to video'),
        description: (VS_LOCALE === 'fr' ? 'Image source → invite de mouvement → sortie vidéo' : 'Source image → motion prompt → video output'),
        category: 'image-video',
        tags: ['animation', 'source image', 'video'],
        system: true,
        createFlow: () => ({
            nodes: [
                {
                    id: 'source',
                    type: 'assetNode',
                    position: { x: 420, y: 190 },
                    data: {
                        role: 'imageInput',
                        kind: 'image',
                        title: S.roleLabels.imageInput,
                        description: VS_LOCALE === 'fr' ? 'Importez ou choisissez une image à animer.' : 'Upload or choose an image to animate.',
                        imageUrl: '',
                        previewFit: 'cover',
                        previewRatio: '16:9',
                        status: 'idle',
                    },
                },
                {
                    id: 'motion',
                    type: 'motionNode',
                    position: { x: 760, y: 200 },
                    data: {
                        role: 'motionPrompt',
                        title: S.roleLabels.motionPrompt,
                        prompt: (VS_LOCALE === 'fr' ? 'Mouvement de caméra naturel, profondeur subtile, mouvement réaliste du sujet.' : 'Natural camera motion, subtle depth, realistic subject movement.'),
                    },
                },
                {
                    id: 'video',
                    type: 'mediaNode',
                    position: { x: 1110, y: 190 },
                    data: {
                        role: 'videoGeneration',
                        kind: 'video',
                        title: S.roleLabels.videoGeneration,
                        description: VS_LOCALE === 'fr' ? 'Anime l’image source.' : 'Animate the source image.',
                        status: 'idle',
                        duration: '5',
                        aspectRatio: '16:9',
                        motionStrength: 50,
                    },
                },
                {
                    id: 'output',
                    type: 'outputNode',
                    position: { x: 1440, y: 190 },
                    data: {
                        role: 'finalOutput',
                        title: S.roleLabels.finalOutput,
                        outputName: VS_LOCALE === 'fr' ? 'Sortie image vers vidéo' : 'Image to video output',
                    },
                },
            ],
            edges: [
                createFlowEdge('source', 'video'),
                createFlowEdge('motion', 'video'),
                createFlowEdge('video', 'output'),
            ],
            models: {},
        }),
    },
];

function createDefaultFlowForCapabilities(capabilities) {
    if (isCapabilityEnabled(capabilities, 'imagine') && !isCapabilityEnabled(capabilities, 'video')) {
        const nodes = defaultNodes
            .filter((node) => ['prompt', 'image', 'output'].includes(node.id))
            .map(structuredCloneSafe);

        return {
            edges: [
                createFlowEdge('prompt', 'image'),
                createFlowEdge('image', 'output'),
            ],
            nodes,
        };
    }

    if (!isCapabilityEnabled(capabilities, 'imagine') && isCapabilityEnabled(capabilities, 'video')) {
        const template = SYSTEM_FLOW_TEMPLATES.find((candidate) => candidate.id === 'system-image-to-video');
        const flow = template?.createFlow?.() || { nodes: defaultNodes, edges: defaultEdges };

        return {
            edges: (flow.edges || []).map(structuredCloneSafe),
            nodes: (flow.nodes || []).map(structuredCloneSafe),
        };
    }

    return {
        edges: defaultEdges.map(structuredCloneSafe),
        nodes: defaultNodes.map(structuredCloneSafe),
    };
}

function createBlankFlow() {
    return {
        edges: [],
        models: {},
        nodes: [],
        viewport: DEFAULT_VIEWPORT,
    };
}

const nodeTypes = {
    assetNode: memo(AssetNode),
    frameNode: memo(FrameNode),
    promptNode: memo(PromptNode),
    modifierNode: memo(ModifierNode),
    motionNode: memo(MotionNode),
    mediaNode: memo(MediaNode),
    outputNode: memo(OutputNode),
    batchNode: memo(BatchNode),
    compareNode: memo(CompareNode),
    characterNode: memo(CharacterNode),
};

export function visualStudioView() {
    Alpine.data('visualStudio', (config = {}) => ({
        root: null,
        restoreResizeObserver: null,

        init() {
            this.$nextTick(() => {
                const mount = this.$refs.visualStudioMount?.firstElementChild || this.$refs.visualStudioMount;

                if (!mount || this.root) {
                    return;
                }

                this.restoreResizeObserver = installResizeObserverGuard();
                this.restoreShellScrollGuard = installShellScrollGuard(mount);
                this.restoreTooltips = installTooltips(mount);
                // Rendu synchrone volontaire : sous createRoot, la synchronisation
                // du store React Flow avec Alpine boucle sans fin (erreur #185).
                render(<VisualStudioRoot config={config} />, mount);
                this.root = mount;
            });
        },

        destroy() {
            if (this.root) {
                unmountComponentAtNode(this.root);
            }

            this.root = null;
            this.restoreResizeObserver?.();
            this.restoreResizeObserver = null;
            this.restoreShellScrollGuard?.();
            this.restoreShellScrollGuard = null;
            this.restoreTooltips?.();
            this.restoreTooltips = null;
        },
    }));
}

/**
 * The V5 x-tooltip, for a tree Alpine does not walk: the same tippy with
 * the same props (`arrow: false`), shown for any control that carries a
 * `title`. The title is lifted while the tooltip shows, so the browser's own
 * never doubles it, and put back after, so it still names the control.
 */
function installTooltips(mount) {
    const instance = delegate(mount, {
        target: 'button[title], a[title], [data-tooltip]',
        arrow: false,
        onShow(tip) {
            const el = tip.reference;
            const text = el.getAttribute('title') || el.dataset.tooltip || '';

            if (el.hasAttribute('title')) {
                el.dataset.tooltip = text;
                el.removeAttribute('title');
            }

            if (!text) {
                return false;
            }

            // The node and template lists run down the left edge: open beside
            // them so a tip never covers the rows being read.
            tip.setProps({ placement: el.closest('.avs-palette') ? 'right' : 'top' });
            tip.setContent(text);
            return undefined;
        },
        onHidden(tip) {
            const el = tip.reference;

            if (!el.hasAttribute('title') && el.dataset.tooltip) {
                el.setAttribute('title', el.dataset.tooltip);
            }
        },
    });

    return () => instance.destroy();
}

function VisualStudioRoot({ config }) {
    return <VisualStudioApp config={config} />;
}

/**
 * La coquille de l'application (`overflow: hidden`) reste défilable par
 * programme : une mise au focus hors champ la décale et la barre latérale
 * disparaît. Le Canva la remet en place dès qu'elle bouge.
 */
function installShellScrollGuard(mount) {
    let shell = mount?.parentElement || null;
    while (shell && !shell.classList.contains('lg:min-h-screen')) {
        shell = shell.parentElement;
    }

    if (!shell) {
        return () => {};
    }

    const reset = () => {
        if (shell.scrollLeft !== 0) {
            shell.scrollLeft = 0;
        }
    };

    // En capture sur le document : l'événement scroll ne remonte pas.
    const onScroll = (event) => {
        if (event.target === shell) {
            reset();
        }
    };

    // La cause réelle est une mise au focus hors champ : on remet la coquille
    // en place au prochain rendu après chaque focus, et sur tout défilement.
    const onFocus = () => window.requestAnimationFrame(reset);

    document.addEventListener('scroll', onScroll, { capture: true, passive: true });
    document.addEventListener('focusin', onFocus, true);
    reset();

    return () => {
        document.removeEventListener('scroll', onScroll, { capture: true });
        document.removeEventListener('focusin', onFocus, true);
    };
}

function installResizeObserverGuard() {
    if (typeof window === 'undefined' || !window.ResizeObserver) {
        return () => {};
    }

    if (window.ResizeObserver.__visualStudioGuarded) {
        resizeObserverGuard.count += 1;
        return createResizeObserverGuardCleanup();
    }

    const NativeResizeObserver = window.ResizeObserver;
    resizeObserverGuard.native = NativeResizeObserver;
    resizeObserverGuard.count += 1;

    class GuardedResizeObserver {
        constructor(callback) {
            this.lastSizes = new WeakMap();
            this.pendingEntries = new Map();
            this.frame = null;
            this.observer = new NativeResizeObserver((entries, observer) => {
                const changedEntries = entries.filter((entry) => {
                    const width = Math.round(Number(entry.contentRect?.width || 0));
                    const height = Math.round(Number(entry.contentRect?.height || 0));
                    const signature = `${width}:${height}`;

                    if (this.lastSizes.get(entry.target) === signature) {
                        return false;
                    }

                    this.lastSizes.set(entry.target, signature);
                    return true;
                });

                if (changedEntries.length === 0) {
                    return;
                }

                changedEntries.forEach((entry) => {
                    this.pendingEntries.set(entry.target, entry);
                });

                if (!this.frame) {
                    this.frame = window.requestAnimationFrame(() => {
                        this.frame = null;
                        const nextEntries = [...this.pendingEntries.values()];
                        this.pendingEntries.clear();

                        if (nextEntries.length > 0) {
                            callback(nextEntries, observer);
                        }
                    });
                }
            });
        }

        observe(target, options) {
            this.observer.observe(target, options);
        }

        unobserve(target) {
            this.lastSizes.delete(target);
            this.observer.unobserve(target);
        }

        disconnect() {
            if (this.frame) {
                window.cancelAnimationFrame(this.frame);
                this.frame = null;
            }

            this.pendingEntries.clear();
            this.lastSizes = new WeakMap();
            this.observer.disconnect();
        }
    }

    GuardedResizeObserver.__visualStudioGuarded = true;
    window.ResizeObserver = GuardedResizeObserver;

    return createResizeObserverGuardCleanup();
}

function createResizeObserverGuardCleanup() {
    let released = false;

    return () => {
        if (released) {
            return;
        }

        released = true;
        resizeObserverGuard.count = Math.max(resizeObserverGuard.count - 1, 0);

        if (resizeObserverGuard.count === 0 && resizeObserverGuard.native) {
            window.ResizeObserver = resizeObserverGuard.native;
            resizeObserverGuard.native = null;
        }
    };
}

function VisualStudioApp({ config }) {
    const [modelPinRevision, setModelPinRevision] = useState(0);
    const imageAdapters = useMemo(
        () => normalizeAdapters(config.imageServices || []),
        [config.imageServices, modelPinRevision]
    );
    const videoAdapters = useMemo(
        () => normalizeAdapters(config.videoServices || []),
        [config.videoServices, modelPinRevision]
    );
    const ttsAdapters = useMemo(
        () => normalizeAdapters(config.ttsServices || []),
        [config.ttsServices, modelPinRevision]
    );
    const currentUser = useMemo(
        () => normalizeCurrentUserSnapshot(config.currentUser),
        [config.currentUser]
    );
    const capabilities = useMemo(
        () => normalizeVisualStudioCapabilities(config.capabilities, config),
        [config]
    );

    const restored = useMemo(() => restoreFlow(capabilities), [capabilities]);
    const initialProjectId = useMemo(() => getProjectIdFromLocation() || restored.projectId || null, [restored.projectId]);
    const returnChatId = useMemo(() => {
        const id = new URLSearchParams(window.location.search).get('return') || '';
        return /^[0-9a-f-]{36}$/i.test(id) ? id : null;
    }, []);
    const flowInstanceRef = useRef(null);
    const flowShellRef = useRef(null);
    const projectIdRef = useRef(initialProjectId);
    const projectTitleRef = useRef(restored.title || DEFAULT_PROJECT_TITLE);
    const saveFrameRef = useRef(null);
    const serverSaveTimeoutRef = useRef(null);
    const projectCreationRef = useRef(null);
    const createOnNextPersistRef = useRef(false);
    const hasServerHydratedRef = useRef(false);
    // Tant que le serveur n'a pas répondu pour le projet de l'URL, rien ne
    // part vers lui : sinon le graphe local du dernier projet ouvert
    // écraserait le projet demandé.
    const serverHydrationDoneRef = useRef(false);
    // Numéro de la dernière sauvegarde envoyée : la réponse d'une plus
    // ancienne ne doit pas repasser l'état à « Enregistré ».
    const saveSequenceRef = useRef(0);
    // Version connue du projet côté serveur (updated_at), renvoyée à chaque
    // sauvegarde : le serveur répond 409 si quelqu'un a sauvé entre-temps.
    const projectUpdatedAtRef = useRef(null);
    const lastSaveErrorRef = useRef(null);
    const saveInFlightRef = useRef(null);
    const pendingSaveRef = useRef(null);
    const projectActionVersionRef = useRef(0);
    const validationSignatureRef = useRef('');
    const activeRunRef = useRef(null);
    const importInputRef = useRef(null);
    const importTemplatesInputRef = useRef(null);
    const projectMetadataRef = useRef(normalizeProjectMetadata(restored.metadata));
    const runLogRef = useRef(normalizeRunLogEntries(restored.runLog));
    const initialSelectedNode = useMemo(
        () => sanitizeNode(restored.nodes.find((node) => node.id === restored.selectedNodeId)) || null,
        [restored.nodes, restored.selectedNodeId]
    );
    const selectedNodeRef = useRef(initialSelectedNode);
    const [selectedNode, setSelectedNodeState] = useState(initialSelectedNode);
    const [selectedNodeIds, setSelectedNodeIds] = useState(() => (
        initialSelectedNode ? [initialSelectedNode.id] : []
    ));
    const [validation, setValidation] = useState(() => {
        const initialVideoModel = pickInitialModel(
            videoAdapters,
            restored.models?.video,
            config.videoDefaultModel,
            'video.model'
        );

        return validateFlow(restored.nodes, restored.edges, {
            capabilities,
            preferredVideoModelKey: config.videoDefaultModel,
            videoAdapter: videoAdapters.find((adapter) => adapter.model.key === initialVideoModel) || null,
            videoAdapters,
        });
    });
    const [saveState, setSaveState] = useState('saved');
    const [activeRun, setActiveRun] = useState(null);
    const [flowProgress, setFlowProgress] = useState(null);
    const [projectTitle, setProjectTitleState] = useState(restored.title || DEFAULT_PROJECT_TITLE);
    const [projects, setProjects] = useState([]);
    const [activeProjectId, setActiveProjectId] = useState(initialProjectId || '');
    const [projectMetadata, setProjectMetadataState] = useState(() => normalizeProjectMetadata(restored.metadata));
    const [runLog, setRunLog] = useState(() => normalizeRunLogEntries(restored.runLog));
    const [libraryImages, setLibraryImages] = useState([]);
    const [libraryImagesState, setLibraryImagesState] = useState('idle');
    const [libraryImagesError, setLibraryImagesError] = useState(null);
    const [libraryVideos, setLibraryVideos] = useState([]);
    const [libraryVideosState, setLibraryVideosState] = useState('idle');
    const [libraryVideosError, setLibraryVideosError] = useState(null);
    const [workFolders, setWorkFolders] = useState([]);
    const [workFoldersState, setWorkFoldersState] = useState('idle');
    const [workFoldersError, setWorkFoldersError] = useState(null);
    const [shareState, setShareState] = useState('idle');
    const [showGrid, setShowGrid] = useState(true);
    const [canvasMode, setCanvasMode] = useState(CANVAS_MODES.select);
    const [paletteCollapsed, setPaletteCollapsed] = useState(true);
    const [paletteInitialTab, setPaletteInitialTab] = useState('nodes');
    const [inspectorCollapsed, setInspectorCollapsed] = useState(true);
    const [flowInstance, setFlowInstance] = useState(null);
    const [miniMapSnapshot, setMiniMapSnapshot] = useState(
        () => createMiniMapSnapshot(restored.nodes, restored.edges, restored.viewport || DEFAULT_VIEWPORT)
    );
    const [previewMedia, setPreviewMedia] = useState(null);
    const [incomingAsset, setIncomingAsset] = useState(null);
    const [incomingAssetError, setIncomingAssetError] = useState('');

    useEffect(() => {
        const id = new URLSearchParams(window.location.search).get('asset');
        if (!id) return;
        if (!/^[0-9a-f-]{36}$/i.test(id)) {
            setIncomingAssetError(VS_LOCALE === 'fr' ? 'Lien de livrable invalide.' : 'Invalid deliverable link.');
            return;
        }
        let mounted = true;
        api.get('/library/' + id, {}, { errorHandler: false }).then((response) => {
            if (!mounted) return;
            const asset = response.data;
            if (!['image', 'video'].includes(asset?.object) || !asset?.output_file?.url) {
                throw new Error(VS_LOCALE === 'fr' ? 'Ce livrable ne peut pas être ajouté au canva.' : 'This deliverable cannot be added to the canvas.');
            }
            setIncomingAsset(asset);
        }).catch((error) => {
            if (mounted) setIncomingAssetError(error.message || (VS_LOCALE === 'fr' ? 'Livrable inaccessible.' : 'Deliverable unavailable.'));
        });
        return () => { mounted = false; };
    }, []);
    const [userTemplates, setUserTemplates] = useState(() => restoreUserTemplates());
    const [templateSyncState, setTemplateSyncState] = useState('local');
    const [newProjectDialogOpen, setNewProjectDialogOpen] = useState(false);
    const [templateDialogOpen, setTemplateDialogOpen] = useState(false);
    const [templateDraft, setTemplateDraft] = useState(() => createTemplateDraft(DEFAULT_PROJECT_TITLE, 0, 0));
    const [paletteFavorites, setPaletteFavorites] = useState(() => restorePaletteFavorites());
    const [modelPickerKind, setModelPickerKind] = useState('image');
    const [modelOptionsNode, setModelOptionsNode] = useState(null);
    const [modelPickerFromNode, setModelPickerFromNode] = useState(false);
    const [inspectorSettingsRequest, setInspectorSettingsRequest] = useState(0);
    const updateNodeDataRef = useRef(null);
    const [imageModel, setImageModelValue] = useState(
        () => pickInitialModel(
            filterImageAdaptersForRole(imageAdapters, 'imageGeneration'),
            restored.models?.image,
            config.imageDefaultModel,
            'imagine.model'
        )
    );
    const [videoModel, setVideoModelValue] = useState(
        () => pickInitialModel(videoAdapters, restored.models?.video, config.videoDefaultModel, 'video.model')
    );
    const [ttsModel, setTtsModelValue] = useState(
        () => pickInitialModel(ttsAdapters, restored.models?.tts, null, 'tts.model')
    );

    const setImageModel = useCallback((key) => {
        const adapter = pickImageAdapterForRole(
            imageAdapters,
            null,
            'imageGeneration',
            key
        );
        const safeKey = adapter?.model?.key || '';

        if (!safeKey) {
            return;
        }

        setImageModelValue(safeKey);
        createOnNextPersistRef.current = true;
        lastUsed.setLastUsed(safeKey, 'imagine.model');
    }, [imageAdapters]);
    const setVideoModel = useCallback((key) => {
        if (!key) {
            return;
        }

        setVideoModelValue(key);
        createOnNextPersistRef.current = true;
        lastUsed.setLastUsed(key, 'video.model');
    }, []);
    const setTtsModel = useCallback((key) => {
        if (!key) {
            return;
        }

        setTtsModelValue(key);
        createOnNextPersistRef.current = true;
        lastUsed.setLastUsed(key, 'tts.model');
    }, []);
    const openModelPicker = useCallback((kind, fromNode = false, nodeId = null) => {
        const normalizedKind = kind === 'video' ? 'video' : kind === 'audio' ? 'audio' : 'image';

        if (fromNode && nodeId) {
            const node = flowInstanceRef.current?.getNodes?.().find((candidate) => candidate.id === nodeId) || null;

            if (node) {
                setModelOptionsNode(sanitizeNode(node));
            }
        } else if (!fromNode) {
            setModelOptionsNode(null);
        }

        setModelPickerKind(normalizedKind);
        setModelPickerFromNode(Boolean(fromNode));
        window.requestAnimationFrame(() => window.modal?.open('visual-studio-models'));
    }, []);
    const selectModelFromPicker = useCallback((kind, key) => {
        if (modelPickerFromNode && modelOptionsNode) {
            const patch = getNodeRole(modelOptionsNode) === 'audioGeneration'
                ? { modelKey: key, voiceId: '', voiceName: '' }
                : { modelKey: key };

            updateNodeDataRef.current?.(modelOptionsNode.id, patch);
        } else if (kind === 'video') {
            setVideoModel(key);
        } else if (kind === 'audio') {
            setTtsModel(key);
        } else {
            setImageModel(key);
        }

        window.modal?.close();
    }, [modelOptionsNode, modelPickerFromNode, setImageModel, setTtsModel, setVideoModel]);
    const toggleModelPin = useCallback((adapter) => {
        if (!adapter?.model?.key) {
            return;
        }

        pins.toggle(adapter.model.key, 'model');
        setModelPinRevision((revision) => revision + 1);
    }, []);
    const defaultEdgeOptions = useMemo(() => ({
        type: 'smoothstep',
        pathOptions: { borderRadius: 12 },
        markerEnd: { type: MarkerType.ArrowClosed },
    }), []);
    const defaultViewport = useMemo(() => restored.viewport || DEFAULT_VIEWPORT, [restored.viewport]);

    const imageAdapter = useMemo(
        () => imageAdapters.find((adapter) => adapter.model.key === imageModel) || null,
        [imageAdapters, imageModel]
    );
    const videoAdapter = useMemo(
        () => videoAdapters.find((adapter) => adapter.model.key === videoModel) || null,
        [videoAdapters, videoModel]
    );
    const ttsAdapter = useMemo(
        () => ttsAdapters.find((adapter) => adapter.model.key === ttsModel) || null,
        [ttsAdapters, ttsModel]
    );
    const validationModelContext = useMemo(() => ({
        capabilities,
        preferredVideoModelKey: config.videoDefaultModel,
        videoAdapter,
        videoAdapters,
    }), [capabilities, config.videoDefaultModel, videoAdapter, videoAdapters]);
    const flowCostEstimate = useMemo(
        () => createFlowCostEstimate(
            miniMapSnapshot.nodes || [],
            imageAdapter,
            videoAdapter,
            ttsAdapter,
            imageAdapters,
            videoAdapters,
            ttsAdapters
        ),
        [imageAdapter, imageAdapters, miniMapSnapshot.nodes, ttsAdapter, ttsAdapters, videoAdapter, videoAdapters]
    );
    const modelPickerNodeRole = modelPickerFromNode && modelOptionsNode
        ? getNodeRole(modelOptionsNode)
        : null;
    const getCurrentFlowNodes = () => flowInstanceRef.current?.getNodes?.() || miniMapSnapshot.nodes || [];
    const getCurrentFlowEdges = () => flowInstanceRef.current?.getEdges?.() || miniMapSnapshot.edges || [];
    const modelPickerAdapters = useMemo(() => {
        if (modelPickerKind === 'video') {
            if (!isCapabilityEnabled(capabilities, 'video')) {
                return [];
            }

            if (modelPickerFromNode && modelOptionsNode) {
                return filterVideoAdaptersForNode(
                    videoAdapters,
                    modelOptionsNode,
                    getCurrentFlowNodes(),
                    getCurrentFlowEdges()
                );
            }

            return videoAdapters;
        }

        if (modelPickerKind === 'audio') {
            return isCapabilityEnabled(capabilities, 'voiceover') ? ttsAdapters : [];
        }

        if (!isCapabilityEnabled(capabilities, 'imagine')) {
            return [];
        }

        return filterImageAdaptersForRole(
            imageAdapters,
            modelPickerNodeRole || 'imageGeneration'
        );
    }, [capabilities, imageAdapters, miniMapSnapshot.edges, miniMapSnapshot.nodes, modelOptionsNode, modelPickerFromNode, modelPickerKind, modelPickerNodeRole, ttsAdapters, videoAdapters]);
    const modelPickerActiveModel = useMemo(() => {
        if (modelPickerFromNode && modelOptionsNode) {
            if (modelPickerKind === 'video') {
                return pickVideoAdapterForNode(
                    videoAdapters,
                    videoAdapter,
                    modelOptionsNode,
                    getCurrentFlowNodes(),
                    getCurrentFlowEdges(),
                    modelOptionsNode.data?.modelKey,
                    config.videoDefaultModel
                )?.model?.key || '';
            }

            if (modelPickerKind === 'audio') {
                return pickAdapterByKey(ttsAdapters, ttsAdapter, modelOptionsNode.data?.modelKey)?.model?.key || '';
            }

            return pickImageAdapterForRole(
                imageAdapters,
                imageAdapter,
                modelPickerNodeRole || 'imageGeneration',
                modelOptionsNode.data?.modelKey
            )?.model?.key || '';
        }

        if (modelPickerKind === 'video') {
            return videoModel;
        }

        if (modelPickerKind === 'audio') {
            return ttsModel;
        }

        return imageModel;
    }, [
        imageAdapter,
        imageAdapters,
        imageModel,
        modelOptionsNode,
        modelPickerFromNode,
        modelPickerKind,
        modelPickerNodeRole,
        ttsAdapter,
        ttsAdapters,
        ttsModel,
        videoAdapter,
        videoAdapters,
        videoModel,
        config.videoDefaultModel,
        miniMapSnapshot.edges,
        miniMapSnapshot.nodes,
    ]);
    const linkedWorkFolderId = projectMetadata.work_folder_id || '';
    const linkedWorkFolder = useMemo(
        () => resolveLinkedWorkFolder(projectMetadata, workFolders),
        [projectMetadata, workFolders]
    );
    const readOnlyShareUrl = useMemo(
        () => createReadOnlyShareUrl(activeProjectId || projectIdRef.current, projectMetadata),
        [activeProjectId, projectMetadata]
    );
    const templates = useMemo(() => [
        ...SYSTEM_FLOW_TEMPLATES,
        ...userTemplates,
    ], [userTemplates]);
    const availableTemplates = useMemo(
        () => filterTemplatesForCapabilities(templates, capabilities),
        [capabilities, templates]
    );
    const activeProjectAccess = useMemo(
        () => projects.find((project) => project.id === activeProjectId)?.access || null,
        [activeProjectId, projects]
    );
    const canEditActiveProject = !activeProjectId || activeProjectAccess?.capabilities?.edit !== false;
    const canMoveActiveProject = !activeProjectId || activeProjectAccess?.capabilities?.move !== false;
    const canPublishActiveProject = !activeProjectId || activeProjectAccess?.capabilities?.publish !== false;
    const canShareActiveProject = !activeProjectId || activeProjectAccess?.capabilities?.share !== false;
    const canTrashActiveProject = !activeProjectId || activeProjectAccess?.capabilities?.trash !== false;

    const { confirmAction: requestConfirmation, confirmationDialog } = useConfirmation(activeProjectId, S.confirmCancel);
    const actionAccessRef = useRef(null);
    actionAccessRef.current = { edit: canEditActiveProject, trash: canTrashActiveProject, share: canShareActiveProject, userTemplates, templates };
    const actionLocksRef = useRef(new Set());
    const captureActionContext = useCallback(() => ({ projectId: projectIdRef.current, version: projectActionVersionRef.current }), []);
    const actionContextValid = useCallback((context, permission = 'edit', target = {}) => {
        const valid = context.projectId === projectIdRef.current
            && context.version === projectActionVersionRef.current
            && !activeRunRef.current
            && (permission === 'leave' || actionAccessRef.current[permission])
            && (!target.nodeId || flowInstanceRef.current?.getNodes().some((node) => node.id === target.nodeId))
            && (!target.templateId || actionAccessRef.current.userTemplates.some((template) => template.id === target.templateId && isTemplateEditable(template)))
            && (!target.flowTemplateId || actionAccessRef.current.templates.some((template) => template.id === target.flowTemplateId));
        if (!valid) toast.error(S.confirmChanged);
        return Boolean(valid);
    }, []);
    const confirmAction = useCallback(async (options, permission = 'edit', target = {}) => {
        const context = captureActionContext();
        if (!actionContextValid(context, permission, target)) return false;
        const accepted = await requestConfirmation({ destructive: true, ...options });
        return accepted && actionContextValid(context, permission, target);
    }, [actionContextValid, captureActionContext, requestConfirmation]);

    const setProjectTitle = useCallback((title) => {
        if (!canEditActiveProject) {
            return;
        }

        const nextTitle = String(title || '').slice(0, 255);

        createOnNextPersistRef.current = true;
        projectTitleRef.current = nextTitle;
        setProjectTitleState(nextTitle);
    }, [canEditActiveProject]);

    const setProjectMetadata = useCallback((metadata) => {
        const normalized = normalizeProjectMetadata(metadata);

        projectMetadataRef.current = normalized;
        setProjectMetadataState(normalized);
    }, []);

    const setSelectedNode = useCallback((updater) => {
        setSelectedNodeState((current) => {
            const next = typeof updater === 'function' ? updater(current) : updater;
            const normalized = sanitizeNode(next);

            selectedNodeRef.current = normalized;
            return normalized;
        });
    }, []);

    const addRunLog = useCallback((level, message, details = {}) => {
        const entry = {
            id: `run-log-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
            level,
            message,
            details,
            createdAt: new Date().toISOString(),
        };

        setRunLog((current) => {
            const next = normalizeRunLogEntries([entry, ...current]);

            runLogRef.current = next;
            persistRunLogToStoredFlow(next);
            return next;
        });
    }, []);

    const clearRunLog = useCallback(() => {
        runLogRef.current = [];
        persistRunLogToStoredFlow([]);
        setRunLog([]);
    }, []);

    const loadServerTemplates = useCallback(async () => {
        setTemplateSyncState('loading');

        try {
            const response = await api.get('/visual-studio/projects/templates', {
                limit: MAX_USER_TEMPLATES,
            }, { errorHandler: false });
            const serverTemplates = normalizeServerTemplateList(response.data?.data || []);

            setUserTemplates((current) => {
                const nextTemplates = mergeServerUserTemplates(serverTemplates, current);

                saveUserTemplates(nextTemplates);
                return nextTemplates;
            });
            setTemplateSyncState('ready');
        } catch (error) {
            setTemplateSyncState('local');
            addRunLog('warning', (VS_LOCALE === 'fr' ? 'Synchronisation des modèles indisponible ; modèles locaux utilisés.' : 'Template server sync unavailable; using local templates.'), {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
        }
    }, [addRunLog]);

    const createRunSession = useCallback((label, scope = 'node') => {
        if (activeRunRef.current) {
            toast.error((VS_LOCALE === 'fr' ? 'Une génération est déjà en cours.' : 'A generation is already running.'));
            return null;
        }

        const session = {
            id: `run-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
            controller: new AbortController(),
            label,
            scope,
            startedAt: new Date().toISOString(),
        };

        activeRunRef.current = session;
        setActiveRun({
            id: session.id,
            label,
            scope,
            startedAt: session.startedAt,
        });

        return session;
    }, []);

    const finishRunSession = useCallback((session) => {
        if (!session || activeRunRef.current?.id !== session.id) {
            return;
        }

        activeRunRef.current = null;
        setActiveRun(null);
    }, []);

    const openMediaPreview = useCallback((media) => {
        if (!media?.url) {
            return;
        }

        const type = media.type === 'video'
            ? 'video'
            : media.type === 'audio'
                ? 'audio'
                : 'image';

        setPreviewMedia({
            label: media.label || (type === 'video' ? (VS_LOCALE === 'fr' ? 'Aperçu vidéo' : 'Video preview') : type === 'audio' ? (VS_LOCALE === 'fr' ? 'Aperçu audio' : 'Audio preview') : (VS_LOCALE === 'fr' ? 'Aperçu image' : 'Image preview')),
            poster: media.poster || '',
            resource: media.resource || null,
            type,
            url: media.url,
        });
    }, []);

    const closeMediaPreview = useCallback(() => {
        setPreviewMedia(null);
    }, []);

    const copyRunLog = useCallback(async () => {
        try {
            await navigator.clipboard.writeText(formatRunLog(runLog));
            toast.success((VS_LOCALE === 'fr' ? 'Journal copié.' : 'Run log copied.'));
        } catch (error) {
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de copier le journal.' : 'Unable to copy run log.'));
        }
    }, [runLog]);

    const loadLibraryImages = useCallback(async ({ force = false } = {}) => {
        if (libraryImagesState === 'loading') {
            return;
        }

        if (!force && libraryImages.length) {
            return;
        }

        setLibraryImagesState('loading');
        setLibraryImagesError(null);

        try {
            const response = await api.get('/library/images', { limit: LIBRARY_IMAGE_LIMIT }, { errorHandler: false });
            const payload = response.data || await response.json?.() || {};
            const images = (payload.data || [])
                .filter((image) => image?.output_file?.url)
                .slice(0, LIBRARY_IMAGE_LIMIT);

            setLibraryImages(images);
            setLibraryImagesState('ready');
        } catch (error) {
            setLibraryImagesError(error.message || (VS_LOCALE === 'fr' ? 'Impossible de charger les images de la bibliothèque.' : 'Unable to load library images.'));
            setLibraryImagesState('error');
        }
    }, [libraryImages.length, libraryImagesState]);

    const loadLibraryVideos = useCallback(async ({ force = false } = {}) => {
        if (libraryVideosState === 'loading') {
            return;
        }

        if (!force && libraryVideos.length) {
            return;
        }

        setLibraryVideosState('loading');
        setLibraryVideosError(null);

        try {
            const response = await api.get('/library/videos', { limit: LIBRARY_VIDEO_LIMIT }, { errorHandler: false });
            const payload = response.data || await response.json?.() || {};
            const videos = (payload.data || [])
                .filter((video) => video?.output_file?.url)
                .slice(0, LIBRARY_VIDEO_LIMIT);

            setLibraryVideos(videos);
            setLibraryVideosState('ready');
        } catch (error) {
            setLibraryVideosError(error.message || (VS_LOCALE === 'fr' ? 'Impossible de charger les vidéos de la bibliothèque.' : 'Unable to load library videos.'));
            setLibraryVideosState('error');
        }
    }, [libraryVideos.length, libraryVideosState]);

    const loadWorkFolders = useCallback(async ({ force = false, throwOnError = false } = {}) => {
        if (workFoldersState === 'loading') {
            return workFolders;
        }

        if (!force && workFolders.length) {
            return workFolders;
        }

        setWorkFoldersState('loading');
        setWorkFoldersError(null);

        try {
            const response = await api.get('/work-folders', {
                limit: 100,
                sort: 'name:asc',
                status: 'active',
                type: 'project',
            }, { errorHandler: false });
            const folders = (response.data?.data || [])
                .filter((folder) => folder?.id && folder?.type === 'project')
                .map(normalizeWorkFolder)
                .filter(Boolean);

            setWorkFolders(folders);
            setWorkFoldersState('ready');
            return folders;
        } catch (error) {
            setWorkFoldersError(error.message || (VS_LOCALE === 'fr' ? 'Impossible de charger les dossiers.' : 'Unable to load project folders.'));
            setWorkFoldersState('error');
            if (throwOnError) {
                throw error;
            }
            return null;
        }
    }, [workFolders, workFoldersState]);

    const openWorkFolderPicker = useCallback(() => {
        loadWorkFolders({ force: true });
        window.requestAnimationFrame(() => window.modal?.open('visual-studio-work-folder-context'));
    }, [loadWorkFolders]);

    useEffect(() => {
        const href = projectLocation(window.location.href, activeProjectId);
        if (href !== window.location.href) {
            window.history.replaceState(window.history.state, '', href);
        }
    }, [activeProjectId]);
    const rememberProject = useCallback((project) => {
        if (!project?.id) {
            return;
        }

        setProjects((current) => {
            const compact = {
                access: project.access || null,
                id: project.id,
                metadata: normalizeProjectMetadata(project.metadata),
                title: project.title || DEFAULT_PROJECT_TITLE,
                updated_at: project.updated_at || project.created_at || null,
            };
            const next = [
                compact,
                ...current.filter((candidate) => candidate.id !== project.id),
            ];

            return next.slice(0, 20);
        });
    }, []);

    const getFlowSnapshot = useCallback(() => {
        const instance = flowInstanceRef.current;
        const nodes = instance?.getNodes() || restored.nodes;

        return {
            nodes,
            edges: instance?.getEdges() || restored.edges,
            selectedNodeId: getSelectedNodeIdForNodes(selectedNodeRef.current?.id, nodes),
            viewport: instance?.getViewport?.() || defaultViewport,
        };
    }, [defaultViewport, restored.edges, restored.nodes]);

    const getFlowShellSize = useCallback(() => {
        const rect = flowShellRef.current?.getBoundingClientRect();

        if (!rect?.width || !rect?.height) {
            return null;
        }

        return {
            width: rect.width,
            height: rect.height,
        };
    }, []);

    const syncMiniMapSnapshot = useCallback((flow = null) => {
        const instance = flowInstanceRef.current;
        const nodes = flow?.nodes || instance?.getNodes() || restored.nodes;
        const edges = flow?.edges || instance?.getEdges() || restored.edges;
        const viewport = flow?.viewport || instance?.getViewport?.() || defaultViewport;

        setMiniMapSnapshot(createMiniMapSnapshot(nodes, edges, viewport, getFlowShellSize()));
    }, [defaultViewport, getFlowShellSize, restored.edges, restored.nodes]);

    const refreshFlowMeta = useCallback((nodes, edges) => {
        const nextValidation = validateFlow(nodes, edges, validationModelContext);
        const signature = createValidationSignature(nextValidation);

        if (validationSignatureRef.current !== signature) {
            validationSignatureRef.current = signature;
            setValidation(nextValidation);
        }

        setSelectedNode((current) => {
            if (!current) {
                return current;
            }

            return sanitizeNode(nodes.find((node) => node.id === current.id)) || null;
        });
    }, [validationModelContext]);

    const cancelQueuedSave = useCallback(() => {
        if (saveFrameRef.current) {
            window.cancelAnimationFrame(saveFrameRef.current);
            saveFrameRef.current = null;
        }

        if (serverSaveTimeoutRef.current) {
            window.clearTimeout(serverSaveTimeoutRef.current);
            serverSaveTimeoutRef.current = null;
        }
    }, []);

    const sendProjectToServer = useCallback(async (flow, options = {}) => {
        const projectId = options.projectId || projectIdRef.current;
        const title = options.title ?? projectTitleRef.current;

        if (!projectId || projectId !== projectIdRef.current || !serverHydrationDoneRef.current) {
            return false;
        }

        const sequence = ++saveSequenceRef.current;
        const isLatest = () => sequence === saveSequenceRef.current;

        try {
            const snapshot = createStoredFlow(flow.nodes, flow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                metadata: projectMetadataRef.current,
                projectId,
                runLog: runLogRef.current,
                selectedNodeId: flow.selectedNodeId,
                title,
                viewport: flow.viewport,
            });
            const metadata = normalizeProjectMetadata({
                ...projectMetadataRef.current,
                saved_from: 'visual_studio',
                visual_studio_run_log: normalizeRunLogEntries(runLogRef.current),
            });

            setSaveState('saving');
            const response = await api.patch(`/visual-studio/projects/${projectId}`, {
                title: title || DEFAULT_PROJECT_TITLE,
                flow: snapshot,
                metadata,
                schema_version: FLOW_STORAGE_VERSION,
                expected_updated_at: projectUpdatedAtRef.current,
            }, { errorHandler: false });

            if (!isLatest()) {
                return true;
            }

            if (response.data?.id) {
                projectIdRef.current = response.data.id;
                projectUpdatedAtRef.current = response.data.updated_at || projectUpdatedAtRef.current;
                setActiveProjectId(response.data.id);
                rememberProject(response.data);
            }

            saveFlow(flow.nodes, flow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                metadata: projectMetadataRef.current,
                projectId: projectIdRef.current,
                runLog: runLogRef.current,
                selectedNodeId: flow.selectedNodeId,
                title: projectTitleRef.current,
                viewport: flow.viewport,
            });
            lastSaveErrorRef.current = null;
            setSaveState('saved');
            return true;
        } catch (error) {
            if (!isLatest()) {
                return false;
            }

            const conflict = error?.response?.status === 409;
            setSaveState(conflict ? 'conflict' : 'local');

            // Une seule alerte par cause : l'autosave rejoue à chaque édition.
            const cause = conflict ? 'conflict' : String(error?.message || 'save');
            if (lastSaveErrorRef.current !== cause) {
                lastSaveErrorRef.current = cause;
                const message = conflict
                    ? S.saveConflict
                    : `${S.saveFailed}${error?.message ? ` ${error.message}` : ''}`;
                toast.error(message);
                addRunLog('error', message);
            }

            return false;
        }
    }, [addRunLog, imageModel, rememberProject, ttsModel, videoModel]);

    /**
     * Une seule sauvegarde à la fois. Deux PATCH qui se croisent portent la
     * même version connue : le second est refusé (409) et le canva affiche
     * « Modifié ailleurs » alors que personne d'autre n'a touché au projet.
     * La suivante attend la réponse de la précédente et repart avec la
     * version qu'elle a rapportée ; seule la dernière demandée est gardée.
     */
    const persistProjectToServer = useCallback((flow, options = {}) => {
        pendingSaveRef.current = { flow, options };
        if (saveInFlightRef.current) return saveInFlightRef.current;

        // Tous les appelants attendent la vidange, y compris avant de naviguer.
        saveInFlightRef.current = (async () => {
            let saved = false;
            try {
                while (pendingSaveRef.current) {
                    const next = pendingSaveRef.current;
                    pendingSaveRef.current = null;
                    saved = await sendProjectToServer(next.flow, next.options);
                }
                return saved;
            } finally {
                saveInFlightRef.current = null;
            }
        })();
        return saveInFlightRef.current;
    }, [sendProjectToServer]);

    const createProjectOnFirstChange = useCallback((flow) => {
        if (projectIdRef.current) {
            return Promise.resolve(projectIdRef.current);
        }
        if (projectCreationRef.current) {
            return projectCreationRef.current;
        }

        const snapshot = createStoredFlow(flow.nodes, flow.edges, {
            models: {
                image: imageModel,
                video: videoModel,
                tts: ttsModel,
            },
            metadata: projectMetadataRef.current,
            runLog: runLogRef.current,
            selectedNodeId: flow.selectedNodeId,
            title: projectTitleRef.current,
            viewport: flow.viewport,
        });

        setSaveState('saving');
        projectCreationRef.current = api.post('/visual-studio/projects', {
            title: projectTitleRef.current || DEFAULT_PROJECT_TITLE,
            flow: snapshot,
            metadata: {
                ...projectMetadataRef.current,
                created_from: 'visual_studio_first_change',
            },
            schema_version: FLOW_STORAGE_VERSION,
        }, { errorHandler: false })
            .then((response) => {
                if (!response.data?.id) {
                    throw new Error((VS_LOCALE === 'fr' ? 'La création du canva n’a renvoyé aucun identifiant.' : 'Project creation returned no identifier.'));
                }

                projectIdRef.current = response.data.id;
                projectUpdatedAtRef.current = response.data.updated_at || null;
                serverHydrationDoneRef.current = true;
                setActiveProjectId(response.data.id);
                setProjectMetadata(response.data.metadata || projectMetadataRef.current);
                rememberProject(response.data);
                createOnNextPersistRef.current = false;
                lastSaveErrorRef.current = null;
                setSaveState('saved');
                return response.data.id;
            })
            .catch((error) => {
                createOnNextPersistRef.current = true;
                setSaveState('local');
                const cause = String(error?.message || 'create');
                if (lastSaveErrorRef.current !== cause) {
                    lastSaveErrorRef.current = cause;
                    toast.error(`${S.saveFailed}${error?.message ? ` ${error.message}` : ''}`);
                }
                throw error;
            })
            .finally(() => {
                projectCreationRef.current = null;
            });

        return projectCreationRef.current;
    }, [imageModel, rememberProject, setProjectMetadata, ttsModel, videoModel]);

    const scheduleServerSave = useCallback((flow) => {
        const projectId = projectIdRef.current;
        const title = projectTitleRef.current;
        const shouldCreate = !projectId && createOnNextPersistRef.current;

        if (!projectId && !shouldCreate) {
            return;
        }

        if (projectId && !serverHydrationDoneRef.current) {
            return;
        }

        if (serverSaveTimeoutRef.current) {
            window.clearTimeout(serverSaveTimeoutRef.current);
        }

        serverSaveTimeoutRef.current = window.setTimeout(() => {
            serverSaveTimeoutRef.current = null;
            if (projectIdRef.current) {
                persistProjectToServer(flow, { projectId: projectIdRef.current, title });
            } else {
                createProjectOnFirstChange(flow).catch(() => {});
            }
        }, 1000);
    }, [createProjectOnFirstChange, persistProjectToServer]);

    const persistFlow = useCallback((userInitiated = false) => {
        const instance = flowInstanceRef.current;

        if (!canEditActiveProject || !instance) {
            return;
        }

        if (userInitiated === true) {
            createOnNextPersistRef.current = true;
        }

        if (saveFrameRef.current) {
            window.cancelAnimationFrame(saveFrameRef.current);
        }

        saveFrameRef.current = window.requestAnimationFrame(() => {
            saveFrameRef.current = null;
            const flow = getFlowSnapshot();

            saveFlow(flow.nodes, flow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                metadata: projectMetadataRef.current,
                projectId: projectIdRef.current,
                runLog: runLogRef.current,
                selectedNodeId: flow.selectedNodeId,
                title: projectTitleRef.current,
                viewport: flow.viewport,
            });
            refreshFlowMeta(flow.nodes, flow.edges);
            syncMiniMapSnapshot(flow);
            // « Enregistrement… » seulement si une sauvegarde va vraiment partir.
            setSaveState(projectIdRef.current && serverHydrationDoneRef.current ? 'saving' : 'local');
            scheduleServerSave(flow);
        });
    }, [canEditActiveProject, getFlowSnapshot, imageModel, refreshFlowMeta, scheduleServerSave, syncMiniMapSnapshot, ttsModel, videoModel]);

    useEffect(() => () => {
        if (activeRunRef.current) {
            activeRunRef.current.cancelled = true;
            activeRunRef.current.controller.abort();
            activeRunRef.current = null;
        }

        if (saveFrameRef.current) {
            window.cancelAnimationFrame(saveFrameRef.current);
        }

        if (serverSaveTimeoutRef.current) {
            window.clearTimeout(serverSaveTimeoutRef.current);
        }
    }, []);

    useEffect(() => {
        persistFlow();
    }, [imageModel, persistFlow, ttsModel, videoModel]);

    useEffect(() => {
        projectTitleRef.current = projectTitle;
        persistFlow();
    }, [persistFlow, projectTitle]);

    useEffect(() => {
        persistFlow();
    }, [persistFlow, selectedNode?.id]);

    useEffect(() => {
        if (!previewMedia) {
            return undefined;
        }

        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                closeMediaPreview();
            }
        };

        window.addEventListener('keydown', handleKeyDown);

        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [closeMediaPreview, previewMedia]);

    const getFlowNodes = useCallback(() => getFlowSnapshot().nodes, [getFlowSnapshot]);
    const getFlowEdges = useCallback(() => getFlowSnapshot().edges, [getFlowSnapshot]);

    const updateFlowNodes = useCallback((updater) => {
        const instance = flowInstanceRef.current;

        if (!instance) {
            return;
        }

        instance.setNodes(updater);
        persistFlow(true);
    }, [persistFlow]);

    const cancelActiveRun = useCallback(() => {
        const session = activeRunRef.current;

        if (!session) {
            return;
        }

        session.cancelled = true;
        session.controller.abort();
        activeRunRef.current = null;
        setActiveRun(null);
        addRunLog('warning', (VS_LOCALE === 'fr' ? 'Génération annulée par l’utilisateur.' : 'Generation cancelled by user.'), {
            label: session.label,
        });
        toast.success((VS_LOCALE === 'fr' ? 'Génération annulée.' : 'Generation cancelled.'));

        const runningStatuses = new Set(['queued', 'running']);
        updateFlowNodes((current) => current.map((node) => (
            runningStatuses.has(node.data?.status)
                ? {
                    ...node,
                    data: {
                        ...node.data,
                        error: null,
                        progress: null,
                        status: 'cancelled',
                    },
                }
                : node
        )));
    }, [addRunLog, updateFlowNodes]);

    const updateFlowEdges = useCallback((updater) => {
        const instance = flowInstanceRef.current;

        if (!instance) {
            return;
        }

        instance.setEdges(updater);
        persistFlow(true);
    }, [persistFlow]);

    const handleCanvasMove = useCallback((event, viewport) => {
        if (!viewport) {
            return;
        }

        setMiniMapSnapshot((current) => ({
            ...current,
            viewport,
        }));
    }, []);

    const handleCanvasMoveEnd = useCallback(() => {
        syncMiniMapSnapshot();
        persistFlow();
    }, [persistFlow, syncMiniMapSnapshot]);

    const applyProject = useCallback((project, instance = flowInstanceRef.current) => {
        if (!project?.flow || !Array.isArray(project.flow.nodes) || !instance) {
            return false;
        }

        // Une sauvegarde encore en file appartient au projet précédent.
        cancelQueuedSave();
        pendingSaveRef.current = null;
        saveSequenceRef.current += 1;

        const nodes = project.flow.nodes.map(sanitizeNodeForStorage).filter(Boolean);
        const edges = (project.flow.edges || []).map(sanitizeEdge).filter(Boolean);
        const models = project.flow.models || {};
        const metadata = normalizeProjectMetadata(project.metadata || project.flow.metadata);
        const projectRunLog = restoreRunLogFromFlow(project.flow, metadata);
        const title = String(project.title || DEFAULT_PROJECT_TITLE).slice(0, 255);

        projectIdRef.current = project.id;
        projectUpdatedAtRef.current = project.updated_at || null;
        serverHydrationDoneRef.current = true;
        lastSaveErrorRef.current = null;
        setActiveProjectId(project.id);
        // Directement, sans passer par setProjectTitle : le droit d'édition
        // de la fermeture est encore celui du projet précédent.
        projectTitleRef.current = title;
        setProjectTitleState(title);
        setProjectMetadata(metadata);
        runLogRef.current = projectRunLog;
        setRunLog(projectRunLog);
        instance.setNodes(nodes);
        instance.setEdges(edges);
        const viewport = project.flow.viewport || defaultViewport;

        instance.setViewport?.(viewport, { duration: 0 });

        if (models.image) {
            setImageModel(models.image);
        }

        if (models.video) {
            setVideoModel(models.video);
        }

        if (models.tts) {
            setTtsModel(models.tts);
        }

        const nextSelectedNode = nodes.find((node) => node.id === project.flow.selectedNodeId) || null;
        setSelectedNodeIds(nextSelectedNode ? [nextSelectedNode.id] : []);
        setSelectedNode(nextSelectedNode);
        refreshFlowMeta(nodes, edges);
        syncMiniMapSnapshot({
            nodes,
            edges,
            viewport,
        });
        saveFlow(nodes, edges, {
            metadata,
            models,
            projectId: project.id,
            runLog: projectRunLog,
            selectedNodeId: project.flow.selectedNodeId,
            title: project.title || DEFAULT_PROJECT_TITLE,
            viewport,
        });
        rememberProject(project);
        setSaveState('saved');
        return true;
    }, [
        defaultViewport,
        refreshFlowMeta,
        rememberProject,
        setImageModel,
        setProjectMetadata,
        setProjectTitle,
        setTtsModel,
        setVideoModel,
        syncMiniMapSnapshot,
    ]);

    const refreshProjectList = useCallback(async ({ throwOnError = false } = {}) => {
        try {
            const response = await api.get('/visual-studio/projects', { limit: 50 }, { errorHandler: false });
            const list = response.data?.data || [];

            setProjects(list.map((project) => ({
                access: project.access || null,
                id: project.id,
                metadata: normalizeProjectMetadata(project.metadata),
                title: project.title || DEFAULT_PROJECT_TITLE,
                updated_at: project.updated_at || project.created_at || null,
            })));
            return list;
        } catch (error) {
            if (throwOnError) {
                throw error;
            }
            return [];
        }
    }, []);

    const openProjectPicker = useCallback(() => {
        refreshProjectList();
        window.requestAnimationFrame(() => window.modal?.open('visual-studio-project-context'));
    }, [refreshProjectList]);

    const hydrateProjectFromServer = useCallback(async (instance) => {
        if (hasServerHydratedRef.current) {
            return;
        }

        hasServerHydratedRef.current = true;

        try {
            const hydrationVersion = projectActionVersionRef.current;
            const restoredProjectId = projectIdRef.current;
            let project = null;

            if (restoredProjectId) {
                try {
                    const response = await api.get(`/visual-studio/projects/${restoredProjectId}`, {}, { errorHandler: false });
                    project = response.data || null;
                } catch (error) {
                    project = null;
                }
            }

            if (projectActionVersionRef.current !== hydrationVersion) {
                return;
            }

            if (applyProject(project, instance)) {
                return;
            }

            // Le projet de l'URL n'a pas pu être chargé : le graphe local ne
            // doit surtout pas partir vers son identifiant.
            if (restoredProjectId) {
                projectIdRef.current = null;
                setActiveProjectId(null);
            }

            // A fresh Untitled canvas remains local until the first explicit
            // edit. Projects and their lists are loaded only from their panel.
            setSaveState('local');
        } catch (error) {
            setSaveState('local');
        } finally {
            serverHydrationDoneRef.current = true;
        }
    }, [applyProject]);

    const onInit = useCallback((instance) => {
        flowInstanceRef.current = instance;
        setFlowInstance(instance);
        const nodes = instance.getNodes();
        const edges = instance.getEdges();
        const viewport = instance.getViewport?.() || defaultViewport;

        refreshFlowMeta(nodes, edges);
        syncMiniMapSnapshot({ nodes, edges, viewport });
        saveFlow(nodes, edges, {
            models: {
                image: imageModel,
                video: videoModel,
                tts: ttsModel,
            },
            metadata: projectMetadataRef.current,
            projectId: projectIdRef.current,
            title: projectTitleRef.current,
            viewport,
        });
        hydrateProjectFromServer(instance);
    }, [defaultViewport, hydrateProjectFromServer, imageModel, refreshFlowMeta, syncMiniMapSnapshot, ttsModel, videoModel]);

    const saveCurrentProjectNow = useCallback(async () => {
        cancelQueuedSave();

        const flow = getFlowSnapshot();
        const projectId = projectIdRef.current;
        const title = projectTitleRef.current;

        saveFlow(flow.nodes, flow.edges, {
            models: {
                image: imageModel,
                video: videoModel,
                tts: ttsModel,
            },
            metadata: projectMetadataRef.current,
            projectId,
            selectedNodeId: flow.selectedNodeId,
            title,
            viewport: flow.viewport,
        });

        if (projectId) {
            return persistProjectToServer(flow, { projectId, title });
        }

        if (createOnNextPersistRef.current) {
            try {
                await createProjectOnFirstChange(flow);
            } catch (error) {
                return false;
            }
        }

        return true;
    }, [cancelQueuedSave, createProjectOnFirstChange, getFlowSnapshot, imageModel, persistProjectToServer, ttsModel, videoModel]);

    /**
     * Avant de quitter le projet courant : sa sauvegarde a-t-elle abouti ?
     * Sinon on demande, plutôt que d'écraser en silence le stockage local.
     */
    const leaveCurrentProject = useCallback(async () => {
        const context = captureActionContext();
        const saved = await saveCurrentProjectNow();
        // La première sauvegarde peut attribuer l’identifiant sans changer de projet.
        if (saved && !context.projectId && context.version === projectActionVersionRef.current) context.projectId = projectIdRef.current;
        if (!actionContextValid(context, 'leave')) return false;
        return saved || await confirmAction({ title: S.confirmLeave, message: S.saveLeaveUnsaved, confirmLabel: S.confirmLeave }, 'leave');
    }, [saveCurrentProjectNow, confirmAction, captureActionContext, actionContextValid]);

    const switchProject = useCallback(async (projectId) => {
        const instance = flowInstanceRef.current;

        if (!instance || !projectId || projectId === projectIdRef.current) {
            return;
        }

        try {
            projectActionVersionRef.current += 1;
            if (!(await leaveCurrentProject())) {
                return;
            }
            setSaveState('saving');
            const response = await api.get(`/visual-studio/projects/${projectId}`, {}, { errorHandler: false });

            if (!applyProject(response.data, instance)) {
                toast.error(__('Couldn’t load this canvas.'));
            }
        } catch (error) {
            toast.error(__('Couldn’t load this canvas.'));
            setSaveState(projectIdRef.current ? 'saved' : 'local');
        }
    }, [applyProject, leaveCurrentProject]);

    const openNewProjectDialog = useCallback(() => {
        loadServerTemplates();
        setNewProjectDialogOpen(true);
    }, [loadServerTemplates]);

    const createProjectFromStarter = useCallback(async (starter = { type: 'default' }) => {
        const instance = flowInstanceRef.current;

        if (!instance) {
            return;
        }

        try {
            projectActionVersionRef.current += 1;
            if (!(await leaveCurrentProject())) {
                return;
            }

            const starterType = starter?.type || 'default';
            const template = starterType === 'template'
                ? availableTemplates.find((candidate) => candidate.id === starter.templateId)
                : null;

            if (starterType === 'template' && !template) {
                toast.error((VS_LOCALE === 'fr' ? 'Ce modèle n’est pas disponible.' : 'This template is not available.'));
                return;
            }

            if (template && !templateHasAvailableRoles(template, capabilities)) {
                toast.error(__('This template uses a disabled Canva capability.'));
                return;
            }

            const flow = starterType === 'blank'
                ? createBlankFlow()
                : template
                    ? materializeTemplate(template)
                    : createDefaultFlowForCapabilities(capabilities);
            const fallbackTitle = starterType === 'blank'
                ? S.newProjectBlankTitle
                : template?.title || DEFAULT_PROJECT_TITLE;
            const title = uniqueProjectTitle(projects, fallbackTitle);
            const models = flow.models || {
                image: imageModel,
                video: videoModel,
                tts: ttsModel,
            };
            const viewport = flow.viewport || defaultViewport;
            const snapshot = createStoredFlow(flow.nodes, flow.edges, {
                models,
                metadata: {},
                runLog: [],
                title,
                viewport,
            });
            const response = await api.post('/visual-studio/projects', {
                title,
                flow: snapshot,
                metadata: {
                    created_from: template
                        ? 'visual_studio_template'
                        : starterType === 'blank'
                            ? 'visual_studio_blank_canvas'
                            : 'visual_studio_new_project',
                    template_id: template?.id || '',
                    template_title: template?.title || '',
                },
                schema_version: FLOW_STORAGE_VERSION,
            }, { errorHandler: false });

            if (applyProject(response.data, instance)) {
                setActiveProjectId(response.data.id);
                projectIdRef.current = response.data.id;
            }

            setNewProjectDialogOpen(false);
            toast.success((VS_LOCALE === 'fr' ? 'Canva créé.' : 'Project created.'));
        } catch (error) {
            toast.error(__('Couldn’t create a new canvas.'));
        }
    }, [
        applyProject,
        availableTemplates,
        capabilities,
        defaultViewport,
        imageModel,
        projects,
        saveCurrentProjectNow,
        ttsModel,
        videoModel,
    ]);

    const duplicateCurrentProject = useCallback(async () => {
        const instance = flowInstanceRef.current;

        if (!instance) {
            toast.error((VS_LOCALE === 'fr' ? 'Le canva n’est pas encore prêt.' : 'Canvas is not ready yet.'));
            return;
        }

        if (activeRunRef.current) {
            toast.error((VS_LOCALE === 'fr' ? 'Annulez la génération en cours avant de dupliquer ce canva.' : 'Cancel the active generation before duplicating this project.'));
            return;
        }

        try {
            projectActionVersionRef.current += 1;
            if (!(await leaveCurrentProject())) {
                return;
            }

            const flow = getFlowSnapshot();
            const sourceProjectId = projectIdRef.current || null;
            const sourceTitle = projectTitleRef.current || DEFAULT_PROJECT_TITLE;
            const title = uniqueProjectTitle(projects, `${sourceTitle} ${VS_LOCALE === 'fr' ? '(copie)' : 'copy'}`);
            const metadata = normalizeProjectMetadata({
                ...projectMetadataRef.current,
                created_from: 'visual_studio_duplicate',
                duplicated_at: new Date().toISOString(),
                duplicated_from_project_id: sourceProjectId,
            });
            const snapshot = createStoredFlow(flow.nodes, flow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                metadata,
                projectId: null,
                runLog: runLogRef.current,
                selectedNodeId: flow.selectedNodeId,
                title,
                viewport: flow.viewport,
            });
            const response = await api.post('/visual-studio/projects', {
                title,
                flow: snapshot,
                metadata,
                schema_version: FLOW_STORAGE_VERSION,
            }, { errorHandler: false });

            if (applyProject(response.data, instance)) {
                setActiveProjectId(response.data.id);
                projectIdRef.current = response.data.id;
                addRunLog('success', (VS_LOCALE === 'fr' ? 'Canva dupliqué.' : 'Project duplicated.'), {
                    projectId: response.data.id,
                    sourceProjectId,
                    nodes: snapshot.nodes.length,
                    edges: snapshot.edges.length,
                });
                toast.success((VS_LOCALE === 'fr' ? 'Canva dupliqué.' : 'Project duplicated.'));
                return;
            }

            toast.error((VS_LOCALE === 'fr' ? 'Impossible de charger le canva dupliqué.' : 'Unable to load the duplicated project.'));
        } catch (error) {
            toast.error(__('Couldn’t duplicate this canvas.'));
        }
    }, [
        addRunLog,
        applyProject,
        getFlowSnapshot,
        imageModel,
        projects,
        saveCurrentProjectNow,
        ttsModel,
        videoModel,
    ]);

    const deleteCurrentProject = useCallback(async () => {
        if (actionLocksRef.current.has('trash')) return;
        const instance = flowInstanceRef.current;
        const projectId = projectIdRef.current;
        const title = projectTitleRef.current || DEFAULT_PROJECT_TITLE;

        if (!instance || !projectId) {
            toast.error(S.deleteProjectUnsaved);
            return;
        }

        if (activeRunRef.current) {
            toast.error(S.deleteProjectRunning);
            return;
        }

        if (!await confirmAction({ title: S.confirmTrash, message: S.deleteProjectConfirm.replace(':title', title), confirmLabel: S.confirmTrash }, 'trash')) {
            return;
        }

        const actionContext = captureActionContext();
        actionLocksRef.current.add('trash');
        try {
            projectActionVersionRef.current += 1;
            actionContext.version = projectActionVersionRef.current;
            cancelQueuedSave();
            setSaveState('saving');

            await api.delete(`/visual-studio/projects/${projectId}`, { errorHandler: false });

            if (!actionContextValid(actionContext, 'trash')) return;
            const list = await refreshProjectList();
            if (!actionContextValid(actionContext, 'trash')) return;
            const nextProject = list.find((project) => project.id !== projectId) || null;

            if (nextProject && applyProject(nextProject, instance)) {
                addRunLog('success', (VS_LOCALE === 'fr' ? 'Canva supprimé.' : 'Project deleted.'), {
                    deletedProjectId: projectId,
                    deletedProjectTitle: title,
                });
                toast.success(S.deleteProjectSuccess);
                return;
            }

            const fallbackFlow = createDefaultFlowForCapabilities(capabilities);

            projectIdRef.current = null;
            setActiveProjectId('');
            setProjectTitle(DEFAULT_PROJECT_TITLE);
            setProjectMetadata({});
            runLogRef.current = [];
            setRunLog([]);
            instance.setNodes(fallbackFlow.nodes);
            instance.setEdges(fallbackFlow.edges);
            setSelectedNodeIds([]);
            setSelectedNode(null);
            refreshFlowMeta(fallbackFlow.nodes, fallbackFlow.edges);
            syncMiniMapSnapshot({
                nodes: fallbackFlow.nodes,
                edges: fallbackFlow.edges,
                viewport: fallbackFlow.viewport || defaultViewport,
            });
            saveFlow(fallbackFlow.nodes, fallbackFlow.edges, {
                metadata: {},
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                projectId: null,
                runLog: [],
                title: DEFAULT_PROJECT_TITLE,
                viewport: fallbackFlow.viewport || defaultViewport,
            });
            setSaveState('saved');
            toast.success(S.deleteProjectSuccess);
        } catch (error) {
            setSaveState(projectIdRef.current ? 'saved' : 'local');
            toast.error(S.deleteProjectError);
        } finally {
            actionLocksRef.current.delete('trash');
        }
    }, [confirmAction, captureActionContext, actionContextValid,
        addRunLog,
        applyProject,
        capabilities,
        cancelQueuedSave,
        defaultViewport,
        imageModel,
        refreshFlowMeta,
        refreshProjectList,
        setProjectMetadata,
        setProjectTitle,
        syncMiniMapSnapshot,
        ttsModel,
        videoModel,
    ]);

    const copyReadOnlyShareLink = useCallback(async (metadata = projectMetadataRef.current, projectId = projectIdRef.current) => {
        const url = createReadOnlyShareUrl(projectId, metadata);

        if (!url) {
            toast.error(__('Create a read-only link first.'));
            return false;
        }

        try {
            await navigator.clipboard.writeText(url);
            toast.success((VS_LOCALE === 'fr' ? 'Lien en lecture seule copié.' : 'Read-only link copied.'));
            return true;
        } catch (error) {
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de copier le lien en lecture seule.' : 'Unable to copy read-only link.'));
            return false;
        }
    }, []);

    const shareCurrentProjectReadOnly = useCallback(async () => {
        const projectId = projectIdRef.current;

        if (!projectId) {
            toast.error((VS_LOCALE === 'fr' ? 'Enregistrez ce canva avant de le partager.' : 'Save this project before sharing it.'));
            return;
        }

        if (activeRunRef.current) {
            toast.error((VS_LOCALE === 'fr' ? 'Annulez la génération en cours avant de partager ce canva.' : 'Cancel the active generation before sharing this project.'));
            return;
        }

        const actionContext = captureActionContext();
        try {
            setShareState('saving');
            if (!(await leaveCurrentProject())) {
                return;
            }
            if (!actionContextValid(actionContext, 'share')) return;
            const response = await api.post(`/visual-studio/projects/${projectId}/share`, {}, { errorHandler: false });
            if (!actionContextValid(actionContext, 'share')) return;
            const project = response.data || {};
            const metadata = normalizeProjectMetadata(project.metadata || projectMetadataRef.current);
            const flow = getFlowSnapshot();

            if (project.updated_at != null) projectUpdatedAtRef.current = project.updated_at;
            setProjectMetadata(metadata);
            rememberProject(project);
            saveFlow(flow.nodes, flow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                metadata,
                projectId: project.id || projectId,
                selectedNodeId: flow.selectedNodeId,
                title: project.title || projectTitleRef.current,
                viewport: flow.viewport || defaultViewport,
            });
            await copyReadOnlyShareLink(metadata, project.id || projectId);
        } catch (error) {
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de créer un lien en lecture seule.' : 'Unable to create a read-only link.'));
        } finally {
            if (projectIdRef.current === actionContext.projectId) setShareState('idle');
        }
    }, [
        captureActionContext, actionContextValid, leaveCurrentProject,
        copyReadOnlyShareLink,
        defaultViewport,
        getFlowSnapshot,
        imageModel,
        rememberProject,
        saveCurrentProjectNow,
        setProjectMetadata,
        ttsModel,
        videoModel,
    ]);

    const revokeReadOnlyShare = useCallback(async () => {
        if (actionLocksRef.current.has('revoke')) return;
        const projectId = projectIdRef.current;

        if (!projectId || !readOnlyShareUrl) {
            return;
        }

        if (!await confirmAction({ title: S.confirmRevoke, message: S.confirmRevokeMessage, confirmLabel: S.confirmRevoke }, 'share')) {
            return;
        }

        const actionContext = captureActionContext();
        actionLocksRef.current.add('revoke');
        try {
            setShareState('saving');
            const response = await api.delete(`/visual-studio/projects/${projectId}/share`, { errorHandler: false });
            if (!actionContextValid(actionContext, 'share')) return;
            const project = response.data || {};
            const metadata = normalizeProjectMetadata(project.metadata || projectMetadataRef.current);
            const flow = getFlowSnapshot();

            if (project.updated_at != null) projectUpdatedAtRef.current = project.updated_at;
            setProjectMetadata(metadata);
            rememberProject(project);
            saveFlow(flow.nodes, flow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                metadata,
                projectId: project.id || projectId,
                selectedNodeId: flow.selectedNodeId,
                title: project.title || projectTitleRef.current,
                viewport: flow.viewport || defaultViewport,
            });
            toast.success((VS_LOCALE === 'fr' ? 'Lien en lecture seule révoqué.' : 'Read-only link revoked.'));
        } catch (error) {
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de révoquer le lien en lecture seule.' : 'Unable to revoke the read-only link.'));
        } finally {
            actionLocksRef.current.delete('revoke');
            if (projectIdRef.current === actionContext.projectId) setShareState('idle');
        }
    }, [confirmAction, captureActionContext, actionContextValid,
        defaultViewport,
        getFlowSnapshot,
        imageModel,
        readOnlyShareUrl,
        rememberProject,
        setProjectMetadata,
        ttsModel,
        videoModel,
    ]);

    const shareCurrentProjectWorkspace = useCallback(() => {
        const projectId = projectIdRef.current;

        if (!projectId) {
            toast.error((VS_LOCALE === 'fr' ? 'Enregistrez ce canva avant de le partager.' : 'Save this project before sharing it.'));
            return;
        }

        if (typeof window.openResourceAccessPanel !== 'function') {
            toast.error((VS_LOCALE === 'fr' ? 'Le partage dans l’espace de travail n’est pas disponible.' : 'Workspace sharing is not available.'));
            return;
        }

        window.openResourceAccessPanel('visual_studio_project', projectId);
    }, []);

    const exportFlowJson = useCallback(() => {
        try {
            const flow = getFlowSnapshot();
            const snapshot = createStoredFlow(flow.nodes, flow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                metadata: exportableProjectMetadata(projectMetadataRef.current),
                projectId: projectIdRef.current,
                runLog: runLogRef.current,
                selectedNodeId: flow.selectedNodeId,
                title: projectTitleRef.current,
                viewport: flow.viewport,
            });

            downloadJsonFile(createFlowExportPayload(snapshot), createFlowFilename(snapshot.title));
            addRunLog('success', (VS_LOCALE === 'fr' ? 'Flux exporté en JSON.' : 'Flow JSON exported.'), {
                nodes: snapshot.nodes.length,
                edges: snapshot.edges.length,
                title: snapshot.title,
            });
            toast.success((VS_LOCALE === 'fr' ? 'Flux exporté.' : 'Flow exported.'));
        } catch (error) {
            addRunLog('error', (VS_LOCALE === 'fr' ? 'Échec de l’export JSON du flux.' : 'Flow JSON export failed.'), {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            toast.error((VS_LOCALE === 'fr' ? 'Impossible d’exporter ce flux.' : 'Unable to export this flow.'));
        }
    }, [addRunLog, getFlowSnapshot, imageModel, ttsModel, videoModel]);

    const triggerImportFlowJson = useCallback(() => {
        if (activeRunRef.current) {
            toast.error((VS_LOCALE === 'fr' ? 'Annulez la génération en cours avant d’importer un flux.' : 'Cancel the active generation before importing a flow.'));
            return;
        }

        if (!importInputRef.current) {
            toast.error((VS_LOCALE === 'fr' ? 'Le contrôle d’import n’est pas encore prêt.' : 'Import control is not ready yet.'));
            return;
        }

        importInputRef.current.click();
    }, []);

    const importFlowJsonFile = useCallback(async (event) => {
        const file = event.target.files?.[0] || null;
        event.target.value = '';

        if (!file) {
            return;
        }

        const instance = flowInstanceRef.current;

        if (!instance) {
            toast.error((VS_LOCALE === 'fr' ? 'Le canva n’est pas encore prêt.' : 'Canvas is not ready yet.'));
            return;
        }

        try {
            const payload = JSON.parse(await file.text());
            const snapshot = normalizeImportedFlowPayload(payload, file.name);

            if (!snapshot) {
                toast.error((VS_LOCALE === 'fr' ? 'Ce fichier JSON de flux ne peut pas être importé.' : 'This flow JSON cannot be imported.'));
                addRunLog('error', (VS_LOCALE === 'fr' ? 'Échec de l’import JSON du flux : contenu invalide.' : 'Flow JSON import failed: invalid payload.'), {
                    file: file.name,
                });
                return;
            }

            projectActionVersionRef.current += 1;
            if (!(await leaveCurrentProject())) {
                return;
            }

            try {
                const response = await api.post('/visual-studio/projects', {
                    title: uniqueProjectTitle(projects, snapshot.title || DEFAULT_PROJECT_TITLE),
                    flow: snapshot,
                    metadata: {
                        ...(snapshot.metadata || {}),
                        created_from: 'visual_studio_import',
                        imported_file: file.name,
                    },
                    schema_version: FLOW_STORAGE_VERSION,
                }, { errorHandler: false });

                if (applyProject(response.data, instance)) {
                    addRunLog('success', (VS_LOCALE === 'fr' ? 'Flux JSON importé dans un nouveau canva.' : 'Flow JSON imported as a new project.'), {
                        file: file.name,
                        projectId: response.data?.id || null,
                        nodes: snapshot.nodes.length,
                        edges: snapshot.edges.length,
                    });
                    toast.success((VS_LOCALE === 'fr' ? 'Flux importé.' : 'Flow imported.'));
                    return;
                }
            } catch (serverError) {
                addRunLog('warning', (VS_LOCALE === 'fr' ? 'Échec de l’import côté serveur ; le flux importé est conservé localement.' : 'Server import failed, keeping imported flow locally.'), {
                    file: file.name,
                    error: serverError.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
                });
            }

            projectIdRef.current = null;
            setActiveProjectId('');
            setProjectTitle(snapshot.title || DEFAULT_PROJECT_TITLE);
            setProjectMetadata(snapshot.metadata || {});
            instance.setNodes(snapshot.nodes);
            instance.setEdges(snapshot.edges);

            if (snapshot.models?.image) {
                setImageModel(snapshot.models.image);
            }

            if (snapshot.models?.video) {
                setVideoModel(snapshot.models.video);
            }

            if (snapshot.models?.tts) {
                setTtsModel(snapshot.models.tts);
            }

            const nextSelectedNode = snapshot.nodes.find((node) => node.id === snapshot.selectedNodeId) || null;
            setSelectedNodeIds(nextSelectedNode ? [nextSelectedNode.id] : []);
            setSelectedNode(nextSelectedNode);
            refreshFlowMeta(snapshot.nodes, snapshot.edges);
            syncMiniMapSnapshot({
                nodes: snapshot.nodes,
                edges: snapshot.edges,
                viewport: snapshot.viewport || instance.getViewport?.() || defaultViewport,
            });
            saveFlow(snapshot.nodes, snapshot.edges, {
                metadata: snapshot.metadata || {},
                models: snapshot.models || {},
                projectId: null,
                selectedNodeId: snapshot.selectedNodeId,
                title: snapshot.title || DEFAULT_PROJECT_TITLE,
                viewport: snapshot.viewport || instance.getViewport?.() || defaultViewport,
            });
            setSaveState('local');
            toast.success((VS_LOCALE === 'fr' ? 'Flux importé localement.' : 'Flow imported locally.'));
        } catch (error) {
            addRunLog('error', (VS_LOCALE === 'fr' ? 'Échec de l’import JSON du flux.' : 'Flow JSON import failed.'), {
                file: file.name,
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            toast.error((VS_LOCALE === 'fr' ? 'Impossible d’importer ce flux.' : 'Unable to import this flow.'));
        }
    }, [
        addRunLog,
        applyProject,
        defaultViewport,
        projects,
        refreshFlowMeta,
        saveCurrentProjectNow,
        setImageModel,
        setTtsModel,
        setVideoModel,
        setProjectMetadata,
        setProjectTitle,
        syncMiniMapSnapshot,
    ]);

    const exportUserTemplatesJson = useCallback(() => {
        const exportableTemplates = userTemplates.filter((template) => !isTemplateSystem(template));

        if (!exportableTemplates.length) {
            toast.error((VS_LOCALE === 'fr' ? 'Enregistrez un modèle avant d’exporter.' : 'Save a template before exporting.'));
            return;
        }

        downloadJsonFile(
            createTemplateExportPayload(exportableTemplates),
            createTemplateExportFilename()
        );
        addRunLog('success', (VS_LOCALE === 'fr' ? 'Modèles exportés en JSON.' : 'Template JSON exported.'), {
            templates: exportableTemplates.length,
        });
        toast.success((VS_LOCALE === 'fr' ? 'Modèles exportés.' : 'Templates exported.'));
    }, [addRunLog, userTemplates]);

    const triggerImportTemplatesJson = useCallback(() => {
        importTemplatesInputRef.current?.click();
    }, []);

    const importTemplatesJsonFile = useCallback(async (event) => {
        const file = event.target.files?.[0] || null;
        event.target.value = '';

        if (!file) {
            return;
        }

        try {
            const payload = JSON.parse(await file.text());
            const importedTemplates = normalizeImportedTemplatesPayload(payload, file.name);

            if (!importedTemplates.length) {
                toast.error((VS_LOCALE === 'fr' ? 'Ce fichier JSON de modèles ne peut pas être importé.' : 'This template JSON cannot be imported.'));
                addRunLog('error', (VS_LOCALE === 'fr' ? 'Échec de l’import JSON des modèles : contenu invalide.' : 'Template JSON import failed: invalid payload.'), {
                    file: file.name,
                });
                return;
            }

            setTemplateSyncState('saving');
            const syncedTemplates = await syncTemplatesToServer(importedTemplates, projectIdRef.current);
            const nextTemplates = mergeManyUserTemplates(syncedTemplates, userTemplates);
            const syncedCount = syncedTemplates.filter((template) => template.serverId).length;

            setUserTemplates(nextTemplates);
            saveUserTemplates(nextTemplates);
            setTemplateSyncState(syncedCount === syncedTemplates.length ? 'ready' : 'local');
            addRunLog('success', (VS_LOCALE === 'fr' ? 'Modèles JSON importés.' : 'Template JSON imported.'), {
                file: file.name,
                imported: importedTemplates.length,
                synced: syncedCount,
                templates: nextTemplates.length,
            });
            toast.success(syncedCount === importedTemplates.length ? (VS_LOCALE === 'fr' ? 'Modèles importés dans l’espace de travail.' : 'Templates imported to workspace.') : (VS_LOCALE === 'fr' ? 'Modèles importés localement.' : 'Templates imported locally.'));
        } catch (error) {
            addRunLog('error', (VS_LOCALE === 'fr' ? 'Échec de l’import JSON des modèles.' : 'Template JSON import failed.'), {
                file: file.name,
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            setTemplateSyncState('local');
            toast.error((VS_LOCALE === 'fr' ? 'Impossible d’importer les modèles.' : 'Unable to import templates.'));
        }
    }, [addRunLog, userTemplates]);

    const updateProjectWorkFolder = useCallback(async (folderId) => {
        const folder = folderId
            ? workFolders.find((candidate) => candidate.id === folderId) || null
            : null;
        const nextMetadata = folder
            ? mergeWorkFolderMetadata(projectMetadataRef.current, folder)
            : clearWorkFolderMetadata(projectMetadataRef.current);
        const flow = getFlowSnapshot();
        const projectId = projectIdRef.current;

        setProjectMetadata(nextMetadata);
        saveFlow(flow.nodes, flow.edges, {
            metadata: nextMetadata,
            models: {
                image: imageModel,
                video: videoModel,
                tts: ttsModel,
            },
            projectId,
            selectedNodeId: flow.selectedNodeId,
            title: projectTitleRef.current,
            viewport: flow.viewport,
        });

        if (!projectId) {
            setSaveState('local');
            addRunLog('info', folder ? (VS_LOCALE === 'fr' ? 'Dossier lié localement.' : 'Project folder linked locally.') : (VS_LOCALE === 'fr' ? 'Lien au dossier retiré localement.' : 'Project folder link cleared locally.'), {
                folderId: folder?.id || null,
                folderName: folder?.name || null,
            });
            return;
        }

        try {
            setSaveState('saving');
            const response = await api.patch(`/visual-studio/projects/${projectId}`, {
                metadata: normalizeProjectMetadata({
                    ...nextMetadata,
                    saved_from: 'visual_studio',
                }),
                schema_version: FLOW_STORAGE_VERSION,
            }, { errorHandler: false });

            if (response.data?.id) {
                setProjectMetadata(response.data.metadata || nextMetadata);
                rememberProject(response.data);
            }

            setSaveState('saved');
            addRunLog('success', folder ? (VS_LOCALE === 'fr' ? 'Dossier lié.' : 'Project folder linked.') : (VS_LOCALE === 'fr' ? 'Lien au dossier retiré.' : 'Project folder link cleared.'), {
                folderId: folder?.id || null,
                folderName: folder?.name || null,
            });
            toast.success(folder ? (VS_LOCALE === 'fr' ? 'Dossier lié.' : 'Project folder linked.') : (VS_LOCALE === 'fr' ? 'Lien au dossier retiré.' : 'Project folder link cleared.'));
        } catch (error) {
            setSaveState('local');
            addRunLog('error', (VS_LOCALE === 'fr' ? 'Impossible de mettre à jour le lien au dossier.' : 'Unable to update project folder link.'), {
                folderId: folder?.id || null,
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de mettre à jour le lien au dossier.' : 'Unable to update project folder link.'));
        }
    }, [
        addRunLog,
        getFlowSnapshot,
        imageModel,
        rememberProject,
        setProjectMetadata,
        videoModel,
        workFolders,
    ]);

    const updateNodeData = useCallback((id, patch) => {
        const edges = getFlowEdges();
        const shouldClearFailure = shouldClearStaleFailureFromPatch(patch);
        const applyPatch = (node) => {
            const patched = {
                ...node,
                data: {
                    ...node.data,
                    ...patch,
                },
            };

            return shouldClearFailure ? clearStaleNodeFailure(patched) : patched;
        };

        setSelectedNode((current) => current?.id === id
            ? applyPatch(current)
            : current);
        updateFlowNodes((current) => syncStaticImageInputOutputs(
            current.map((node) => {
                if (node.id !== id) {
                    return node;
                }

                return applyPatch(node);
            }),
            edges,
            id
        ));
    }, [getFlowEdges, updateFlowNodes]);

    updateNodeDataRef.current = updateNodeData;

    const useLibraryImage = useCallback((nodeId, image) => {
        const imageUrl = image?.output_file?.url;
        const providerImageUrl = getResourceProviderOutputUrl(image);

        if (!imageUrl) {
            toast.error((VS_LOCALE === 'fr' ? 'Cette image de la bibliothèque n’a pas de fichier de sortie.' : 'This library image has no output file.'));
            return;
        }

        updateNodeData(nodeId, {
            imageUrl,
            providerImageUrl,
            sourceImageId: image.id || null,
            sourceImageTitle: image.title || null,
            status: 'complete',
        });
        addRunLog('info', (VS_LOCALE === 'fr' ? 'Image choisie dans la bibliothèque.' : 'Image selected from library.'), {
            resourceId: image.id || null,
            title: image.title || __('Untitled image'),
        });
    }, [addRunLog, updateNodeData]);

    const uploadLibraryImage = useCallback(async (nodeId, file) => {
        if (!file || !String(file.type || '').startsWith('image/')) {
            toast.error(S.imageUploadInvalid);
            return null;
        }

        const title = String(file.name || '')
            .replace(/\.[^.]+$/, '')
            .trim() || S.imageAssetLabel;
        const body = new FormData();
        body.append('file', file);
        body.append('title', title);

        try {
            const response = await api.post('/library/images', body, { errorHandler: false });
            const image = response.data || await response.json();

            useLibraryImage(nodeId, image);
            setLibraryImages((current) => [
                image,
                ...current.filter((item) => item?.id !== image?.id),
            ].filter((item) => item?.output_file?.url).slice(0, LIBRARY_IMAGE_LIMIT));
            setLibraryImagesState('ready');
            setLibraryImagesError(null);

            addRunLog('success', S.imageUploadSuccess, {
                resourceId: image?.id || null,
                title,
            });
            toast.success(S.imageUploadSuccess);

            return image;
        } catch (error) {
            toast.error(error.message || S.imageUploadError);
            addRunLog('error', S.imageUploadError, {
                message: error.message || (VS_LOCALE === 'fr' ? 'Échec de l’import' : 'Upload failed'),
            });
            return null;
        }
    }, [addRunLog, useLibraryImage]);

    const useLibraryVideo = useCallback((nodeId, video) => {
        const videoUrl = video?.output_file?.url;

        if (!videoUrl) {
            toast.error((VS_LOCALE === 'fr' ? 'Cette vidéo de la bibliothèque n’a pas de fichier de sortie.' : 'This library video has no output file.'));
            return;
        }

        updateNodeData(nodeId, {
            videoUrl,
            sourceVideoId: video.id || null,
            sourceVideoTitle: video.title || null,
            status: 'complete',
        });
        addRunLog('info', (VS_LOCALE === 'fr' ? 'Vidéo choisie dans la bibliothèque.' : 'Video selected from library.'), {
            resourceId: video.id || null,
            title: video.title || __('Untitled video'),
        });
    }, [addRunLog, updateNodeData]);

    const uploadLibraryVideo = useCallback(async (nodeId, file) => {
        if (!file || !String(file.type || '').startsWith('video/')) {
            toast.error(S.videoUploadInvalid);
            return null;
        }

        const title = String(file.name || '')
            .replace(/\.[^.]+$/, '')
            .trim() || S.videoAssetLabel;
        const body = new FormData();
        body.append('file', file);
        body.append('title', title);

        try {
            const response = await api.post('/library/videos', body, { errorHandler: false });
            const video = response.data || await response.json();

            useLibraryVideo(nodeId, video);
            setLibraryVideos((current) => [
                video,
                ...current.filter((item) => item?.id !== video?.id),
            ].filter((item) => item?.output_file?.url).slice(0, LIBRARY_VIDEO_LIMIT));
            setLibraryVideosState('ready');
            setLibraryVideosError(null);

            addRunLog('success', S.videoUploadSuccess, {
                resourceId: video?.id || null,
                title,
            });
            toast.success(S.videoUploadSuccess);

            return video;
        } catch (error) {
            toast.error(error.message || S.videoUploadError);
            addRunLog('error', S.videoUploadError, {
                message: error.message || (VS_LOCALE === 'fr' ? 'Échec de l’import' : 'Upload failed'),
            });
            return null;
        }
    }, [addRunLog, useLibraryVideo]);

    useEffect(() => {
        const role = getNodeRole(selectedNode);

        if (LIBRARY_IMAGE_NODE_ROLES.has(role) && libraryImagesState === 'idle') {
            loadLibraryImages();
        }

        if (LIBRARY_VIDEO_NODE_ROLES.has(role) && libraryVideosState === 'idle') {
            loadLibraryVideos();
        }
    }, [libraryImagesState, libraryVideosState, loadLibraryImages, loadLibraryVideos, selectedNode]);

    const resetFlow = useCallback(async () => {
        if (!actionContextValid(captureActionContext())) return;
        const currentFlow = getFlowSnapshot();

        if (hasMeaningfulFlow(currentFlow.nodes, currentFlow.edges)
            && !await confirmAction({ title: S.confirmResetFlow, message: S.confirmResetFlowMessage, confirmLabel: S.confirmResetFlow })
        ) {
            return;
        }

        localStorage.removeItem(STORAGE_KEY);
        LEGACY_STORAGE_KEYS.forEach((key) => localStorage.removeItem(key));
        const flow = createDefaultFlowForCapabilities(capabilities);

        flowInstanceRef.current?.setNodes(flow.nodes);
        flowInstanceRef.current?.setEdges(flow.edges);
        setSelectedNodeIds([]);
        setSelectedNode(null);
        refreshFlowMeta(flow.nodes, flow.edges);
        saveFlow(flow.nodes, flow.edges, {
            models: {
                image: imageModel,
                video: videoModel,
                tts: ttsModel,
            },
            projectId: projectIdRef.current,
            selectedNodeId: null,
            title: projectTitleRef.current,
            viewport: defaultViewport,
        });
        createOnNextPersistRef.current = true;
        scheduleServerSave({
            nodes: flow.nodes,
            edges: flow.edges,
            selectedNodeId: null,
            viewport: defaultViewport,
        });
        setSaveState(projectIdRef.current ? 'saving' : 'saved');
    }, [confirmAction, captureActionContext, actionContextValid, capabilities, defaultViewport, getFlowSnapshot, imageModel, refreshFlowMeta, scheduleServerSave, ttsModel, videoModel]);

    const applyTemplate = useCallback(async (templateId) => {
        const instance = flowInstanceRef.current;
        let template = templates.find((candidate) => candidate.id === templateId);

        if (!instance || !template) {
            return;
        }

        if (!templateHasAvailableRoles(template, capabilities)) {
            toast.error(__('This template uses a disabled Canva capability.'));
            return;
        }

        if (!actionContextValid(captureActionContext())) return;
        const currentFlow = getFlowSnapshot();

        if (hasMeaningfulFlow(currentFlow.nodes, currentFlow.edges)
            && !await confirmAction({ title: S.confirmTemplate, message: S.confirmTemplateMessage, confirmLabel: S.confirmTemplate }, 'edit', { flowTemplateId: templateId })
        ) {
            return;
        }

        template = actionAccessRef.current.templates.find((candidate) => candidate.id === templateId);
        if (!template || !templateHasAvailableRoles(template, capabilities)) {
            toast.error(S.confirmChanged);
            return;
        }
        const flow = materializeTemplate(template);

        instance.setNodes(flow.nodes);
        instance.setEdges(flow.edges);
        setSelectedNodeIds([]);
        setSelectedNode(null);
        setProjectTitle(template.title || DEFAULT_PROJECT_TITLE);

        if (flow.models?.image) {
            setImageModel(flow.models.image);
        }

        if (flow.models?.video) {
            setVideoModel(flow.models.video);
        }

        if (flow.models?.tts) {
            setTtsModel(flow.models.tts);
        }

        refreshFlowMeta(flow.nodes, flow.edges);
        saveFlow(flow.nodes, flow.edges, {
            models: flow.models || {
                image: imageModel,
                video: videoModel,
                tts: ttsModel,
            },
            projectId: projectIdRef.current,
            selectedNodeId: null,
            title: template.title || DEFAULT_PROJECT_TITLE,
            viewport: flow.viewport || defaultViewport,
        });
        createOnNextPersistRef.current = true;
        scheduleServerSave({
            nodes: flow.nodes,
            edges: flow.edges,
            selectedNodeId: null,
            viewport: flow.viewport || defaultViewport,
        });
        setSaveState(projectIdRef.current ? 'saving' : 'saved');
        toast.success((VS_LOCALE === 'fr' ? 'Modèle appliqué.' : 'Template applied.'));
        return true;
    }, [confirmAction, captureActionContext, actionContextValid,
        capabilities,
        defaultViewport,
        getFlowSnapshot,
        imageModel,
        refreshFlowMeta,
        scheduleServerSave,
        setImageModel,
        setProjectTitle,
        setTtsModel,
        setVideoModel,
        templates,
        ttsModel,
        videoModel,
    ]);

    const openSaveTemplateDialog = useCallback(() => {
        const flow = getFlowSnapshot();
        const nodes = flow.nodes.map(sanitizeNode).filter(Boolean);
        const edges = flow.edges.map(sanitizeEdge).filter(Boolean);

        if (!nodes.length) {
            toast.error((VS_LOCALE === 'fr' ? 'Ajoutez au moins un nœud avant d’enregistrer un modèle.' : 'Add at least one node before saving a template.'));
            return;
        }

        setTemplateDraft(createTemplateDraft(projectTitleRef.current, nodes.length, edges.length));
        setTemplateDialogOpen(true);
    }, [getFlowSnapshot]);

    const saveCurrentAsTemplate = useCallback(async (draft) => {
        const flow = getFlowSnapshot();
        const template = createUserTemplateFromFlow(flow, draft, {
            image: imageModel,
            video: videoModel,
            tts: ttsModel,
        }, currentUser);

        if (!template) {
            toast.error((VS_LOCALE === 'fr' ? 'Impossible d’enregistrer ce modèle.' : 'Unable to save this template.'));
            return;
        }

        let savedTemplate = template;
        let savedToServer = false;

        try {
            setTemplateSyncState('saving');
            const response = await api.post('/visual-studio/projects/templates', createServerTemplatePayload(template, {
                sourceProjectId: projectIdRef.current,
            }), { errorHandler: false });
            savedTemplate = normalizeServerTemplate(response.data) || template;
            savedToServer = Boolean(savedTemplate.serverId);
            setTemplateSyncState(savedToServer ? 'ready' : 'local');
        } catch (error) {
            savedTemplate = {
                ...template,
                syncStatus: 'local',
            };
            setTemplateSyncState('local');
            addRunLog('warning', (VS_LOCALE === 'fr' ? 'Modèle enregistré localement : la synchronisation serveur a échoué.' : 'Template saved locally because server sync failed.'), {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
        }

        const nextTemplates = mergeManyUserTemplates([savedTemplate], userTemplates);

        setUserTemplates(nextTemplates);
        saveUserTemplates(nextTemplates);
        setTemplateDialogOpen(false);
        toast.success(savedToServer ? (VS_LOCALE === 'fr' ? 'Modèle enregistré dans l’espace de travail.' : 'Template saved to workspace.') : (VS_LOCALE === 'fr' ? 'Modèle enregistré localement.' : 'Template saved locally.'));
    }, [addRunLog, currentUser, getFlowSnapshot, imageModel, ttsModel, userTemplates, videoModel]);

    const deleteUserTemplate = useCallback(async (templateId) => {
        if (actionLocksRef.current.has('template')) return;
        let template = userTemplates.find((candidate) => candidate.id === templateId);

        if (!template || !await confirmAction({ title: S.confirmDeleteTemplate, message: S.confirmDeleteTemplateMessage.replace(':title', template.title), confirmLabel: S.confirmDeleteTemplate }, 'edit', { templateId })) {
            return;
        }

        template = actionAccessRef.current.userTemplates.find((candidate) => candidate.id === templateId);
        if (!template || !isTemplateEditable(template)) return;
        const actionContext = captureActionContext();
        actionLocksRef.current.add('template');
        if (template.serverId) {
            try {
                setTemplateSyncState('saving');
                await api.delete(`/visual-studio/projects/templates/${template.serverId}`, { errorHandler: false });
                if (!actionContextValid(actionContext)) return;
                setTemplateSyncState('ready');
            } catch (error) {
                if (!actionContextValid(actionContext)) return;
                setTemplateSyncState('local');
                toast.error((VS_LOCALE === 'fr' ? 'Impossible de supprimer ce modèle d’espace de travail.' : 'Unable to delete this workspace template.'));
                return;
            } finally {
                actionLocksRef.current.delete('template');
            }
        }

        actionLocksRef.current.delete('template');
        if (!actionContextValid(actionContext)) return;
        const nextTemplates = actionAccessRef.current.userTemplates.filter((candidate) => candidate.id !== templateId);

        setUserTemplates(nextTemplates);
        saveUserTemplates(nextTemplates);
        toast.success((VS_LOCALE === 'fr' ? 'Modèle supprimé.' : 'Template deleted.'));
    }, [confirmAction, captureActionContext, actionContextValid, userTemplates]);

    const toggleTemplateVisibility = useCallback(async (templateId) => {
        const template = userTemplates.find((candidate) => candidate.id === templateId);

        if (!template?.serverId || !isTemplateEditable(template)) {
            toast.error((VS_LOCALE === 'fr' ? 'Seuls vos propres modèles d’espace de travail peuvent être publiés.' : 'Only workspace templates you own can be published.'));
            return;
        }

        const nextVisibility = isTemplatePublished(template) ? 'private' : 'published';

        try {
            setTemplateSyncState('saving');
            const response = await api.patch(`/visual-studio/projects/templates/${template.serverId}`, {
                visibility: nextVisibility,
            }, { errorHandler: false });
            const updatedTemplate = normalizeServerTemplate(response.data) || {
                ...template,
                publishedAt: nextVisibility === 'published' ? new Date().toISOString() : '',
                visibility: nextVisibility,
            };
            const nextTemplates = mergeManyUserTemplates([updatedTemplate], userTemplates);

            setUserTemplates(nextTemplates);
            saveUserTemplates(nextTemplates);
            setTemplateSyncState('ready');
            toast.success(nextVisibility === 'published' ? (VS_LOCALE === 'fr' ? 'Modèle publié dans l’espace de travail.' : 'Template published to workspace.') : (VS_LOCALE === 'fr' ? 'Le modèle est privé.' : 'Template is private.'));
        } catch (error) {
            setTemplateSyncState('ready');
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de modifier la visibilité du modèle.' : 'Unable to update template visibility.'));
            addRunLog('error', (VS_LOCALE === 'fr' ? 'Échec de la mise à jour de la visibilité du modèle.' : 'Template visibility update failed.'), {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
                templateId: template.serverId,
            });
        }
    }, [addRunLog, userTemplates]);

    const toggleTemplateSystem = useCallback(async (templateId) => {
        const template = userTemplates.find((candidate) => candidate.id === templateId);

        if (!canManageSystemTemplate(template, currentUser)) {
            toast.error((VS_LOCALE === 'fr' ? 'Seuls les administrateurs peuvent promouvoir un modèle d’espace de travail.' : 'Only admins can promote workspace templates.'));
            return;
        }

        const nextSystem = !isTemplateSystem(template);

        try {
            setTemplateSyncState('saving');
            const response = await api.patch(`/visual-studio/projects/templates/${template.serverId}`, {
                system: nextSystem,
                visibility: 'published',
            }, { errorHandler: false });
            const updatedTemplate = normalizeServerTemplate(response.data) || {
                ...template,
                publishedAt: template.publishedAt || new Date().toISOString(),
                system: nextSystem,
                visibility: 'published',
            };
            const nextTemplates = mergeManyUserTemplates([updatedTemplate], userTemplates);

            setUserTemplates(nextTemplates);
            saveUserTemplates(nextTemplates);
            setTemplateSyncState('ready');
            toast.success(nextSystem ? (VS_LOCALE === 'fr' ? 'Modèle promu en modèle système.' : 'Template promoted to system.') : (VS_LOCALE === 'fr' ? 'Modèle ramené dans l’espace de travail.' : 'Template moved back to workspace.'));
        } catch (error) {
            setTemplateSyncState('ready');
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de modifier le statut système du modèle.' : 'Unable to update template system status.'));
            addRunLog('error', (VS_LOCALE === 'fr' ? 'Échec de la promotion du modèle en modèle système.' : 'Template system promotion failed.'), {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
                templateId: template.serverId,
            });
        }
    }, [addRunLog, currentUser, userTemplates]);

    const toggleTemplateFavorite = useCallback((templateId) => {
        setPaletteFavorites((current) => {
            const next = togglePaletteFavorite(current, 'templateIds', templateId);

            savePaletteFavorites(next);
            return next;
        });
    }, []);

    const toggleNodeFavorite = useCallback((nodeId) => {
        setPaletteFavorites((current) => {
            const next = togglePaletteFavorite(current, 'nodeIds', nodeId);

            savePaletteFavorites(next);
            return next;
        });
    }, []);

    const addNodeToCanvas = useCallback((catalogId) => {
        const instance = flowInstanceRef.current;
        const role = nodeCatalogItems().find((candidate) => candidate.id === catalogId)?.data?.role;

        if (!canEditActiveProject || !instance) {
            return;
        }

        if (role && !isNodeRoleAvailable(role, capabilities)) {
            toast.error(getRoleUnavailableMessage(role));
            return;
        }

        const currentNodes = instance.getNodes();
        const currentEdges = instance.getEdges();
        const position = getCanvasCenter(instance, currentNodes.length);
        const node = createNodeFromCatalog(catalogId, position);

        if (!node) {
            return;
        }

        let nextEdges = currentEdges;
        const source = selectedNode
            ? currentNodes.find((current) => current.id === selectedNode.id)
            : null;
        const nextNodes = [...currentNodes, node];

        if (source && isConnectionAllowed({ source: source.id, target: node.id }, nextNodes, currentEdges)) {
            nextEdges = addEdge(createFlowEdge(source.id, node.id), currentEdges);
        }

        instance.setNodes(nextNodes);
        instance.setEdges(nextEdges);
        setSelectedNodeIds([node.id]);
        setSelectedNode(sanitizeNode(node));
        refreshFlowMeta(nextNodes, nextEdges);
        persistFlow(true);
    }, [canEditActiveProject, capabilities, persistFlow, refreshFlowMeta, selectedNode]);

    const addNodeAtPosition = useCallback((catalogId, position) => {
        const instance = flowInstanceRef.current;
        const role = nodeCatalogItems().find((candidate) => candidate.id === catalogId)?.data?.role;

        if (!canEditActiveProject || !instance) {
            return;
        }

        if (role && !isNodeRoleAvailable(role, capabilities)) {
            toast.error(getRoleUnavailableMessage(role));
            return;
        }

        const currentNodes = instance.getNodes();
        const currentEdges = instance.getEdges();
        const node = createNodeFromCatalog(catalogId, position);

        if (!node) {
            return;
        }

        const nextNodes = [...currentNodes, node];

        instance.setNodes(nextNodes);
        setSelectedNodeIds([node.id]);
        setSelectedNode(sanitizeNode(node));
        refreshFlowMeta(nextNodes, currentEdges);
        persistFlow(true);
    }, [canEditActiveProject, capabilities, persistFlow, refreshFlowMeta]);

    const addIncomingAsset = useCallback(() => {
        const asset = incomingAsset;
        const instance = flowInstanceRef.current;
        if (!asset || !instance || !canEditActiveProject) return;
        const role = asset.object === 'video' ? 'videoInput' : 'imageInput';
        if (!isNodeRoleAvailable(role, capabilities)) {
            toast.error(getRoleUnavailableMessage(role));
            return;
        }
        const nodes = instance.getNodes();
        const node = createNodeFromCatalog(role, getCanvasCenter(instance, nodes.length));
        if (!node) return;
        node.data = asset.object === 'video'
            ? { ...node.data, videoUrl: asset.output_file.url, sourceVideoId: asset.id, sourceVideoTitle: asset.title, status: 'complete' }
            : { ...node.data, imageUrl: asset.output_file.url, sourceImageId: asset.id, sourceImageTitle: asset.title, status: 'complete' };
        const nextNodes = [...nodes, node];
        instance.setNodes(nextNodes);
        setSelectedNodeIds([node.id]);
        setSelectedNode(sanitizeNode(node));
        refreshFlowMeta(nextNodes, instance.getEdges());
        persistFlow(true);
        setIncomingAsset(null);
        const url = new URL(window.location.href);
        url.searchParams.delete('asset');
        window.history.replaceState(window.history.state, '', url);
        toast.success(VS_LOCALE === 'fr' ? 'Livrable ajouté au canva.' : 'Deliverable added to canvas.');
    }, [incomingAsset, canEditActiveProject, capabilities, persistFlow, refreshFlowMeta]);

    const onDragOver = useCallback((event) => {
        if (!canEditActiveProject) {
            return;
        }

        if (!event.dataTransfer?.types?.includes('application/x-avatawork-node')) {
            return;
        }

        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
    }, [canEditActiveProject]);

    const onDrop = useCallback((event) => {
        const catalogId = event.dataTransfer?.getData('application/x-avatawork-node');
        const instance = flowInstanceRef.current;

        if (!catalogId || !instance) {
            return;
        }

        event.preventDefault();
        const position = instance.screenToFlowPosition
            ? instance.screenToFlowPosition({ x: event.clientX, y: event.clientY })
            : getCanvasCenter(instance, instance.getNodes().length);

        addNodeAtPosition(catalogId, position);
    }, [addNodeAtPosition]);

    const animateNodeToVideo = useCallback((nodeId) => {
        const instance = flowInstanceRef.current;
        const source = instance?.getNodes().find((node) => node.id === nodeId);

        if (!canEditActiveProject || !instance || !source) {
            return;
        }

        if (!isNodeRoleAvailable('videoGeneration', capabilities)) {
            toast.error(getRoleUnavailableMessage('videoGeneration'));
            return;
        }

        const currentNodes = instance.getNodes();
        const node = createNodeFromCatalog('videoGeneration', {
            x: (source.position?.x || 0) + (source.measured?.width || source.width || 272) + 80,
            y: source.position?.y || 0,
        });

        if (!node) {
            return;
        }

        const nextNodes = [...currentNodes, node];
        const nextEdges = addEdge(createFlowEdge(source.id, node.id), instance.getEdges());

        instance.setNodes(nextNodes);
        instance.setEdges(nextEdges);
        setSelectedNodeIds([node.id]);
        setSelectedNode(sanitizeNode(node));
        refreshFlowMeta(nextNodes, nextEdges);
        persistFlow(true);
    }, [canEditActiveProject, capabilities, persistFlow, refreshFlowMeta, setSelectedNode]);

    const duplicateNode = useCallback((nodeId) => {
        const instance = flowInstanceRef.current;
        const targetNodeId = String(nodeId || '').trim();

        if (!instance || !targetNodeId) {
            return;
        }

        const currentNodes = instance.getNodes();
        const current = currentNodes.find((node) => node.id === targetNodeId);

        if (!current) {
            return;
        }

        const duplicate = createNodeDuplicate(current);
        const nextNodes = [...currentNodes, duplicate];
        const edges = instance.getEdges();

        instance.setNodes(nextNodes);
        setSelectedNodeIds([duplicate.id]);
        setSelectedNode(sanitizeNode(duplicate));
        refreshFlowMeta(nextNodes, edges);
        persistFlow(true);
    }, [persistFlow, refreshFlowMeta, setSelectedNode]);

    const resetNode = useCallback(async (nodeId) => {
        const instance = flowInstanceRef.current;
        const targetNodeId = String(nodeId || '').trim();

        if (!instance || !targetNodeId || !actionContextValid(captureActionContext(), 'edit')) {
            return;
        }

        if (activeRunRef.current) {
            toast.error((VS_LOCALE === 'fr' ? 'Annulez la génération en cours avant de réinitialiser un nœud.' : 'Cancel the active generation before resetting a node.'));
            return;
        }

        let currentNodes = instance.getNodes();
        let current = currentNodes.find((node) => node.id === targetNodeId);

        if (!current) {
            return;
        }

        if (!await confirmAction({ title: S.confirmResetNode, message: S.confirmResetNodeMessage.replace(':title', current.data?.title || S.confirmResetNode), confirmLabel: S.confirmResetNode }, 'edit', { nodeId: targetNodeId })) {
            return;
        }

        currentNodes = instance.getNodes();
        current = currentNodes.find((node) => node.id === targetNodeId);
        if (!current) return;
        const edges = instance.getEdges();
        const nextResetNode = createNodeReset(current);

        if (!nextResetNode) {
            toast.error((VS_LOCALE === 'fr' ? 'Impossible de réinitialiser ce nœud.' : 'Unable to reset this node.'));
            return;
        }

        const nextNodes = resetOutputsForSourceNode(
            currentNodes.map((node) => node.id === current.id ? nextResetNode : node),
            edges,
            current.id
        );

        instance.setNodes(nextNodes);
        setSelectedNodeIds([nextResetNode.id]);
        setSelectedNode(sanitizeNode(nextResetNode));
        refreshFlowMeta(nextNodes, edges);
        persistFlow(true);
        toast.success((VS_LOCALE === 'fr' ? 'Nœud réinitialisé.' : 'Node reset.'));
    }, [confirmAction, captureActionContext, actionContextValid, persistFlow, refreshFlowMeta, setSelectedNode]);

    const deleteNode = useCallback(async (nodeId) => {
        const instance = flowInstanceRef.current;
        const targetNodeId = String(nodeId || '').trim();

        if (!instance || !targetNodeId || !actionContextValid(captureActionContext(), 'edit')) {
            return;
        }

        let currentNodes = instance.getNodes();
        let current = currentNodes.find((node) => node.id === targetNodeId);

        if (!current) {
            return;
        }

        const outputNodes = currentNodes.filter((node) => getNodeRole(node) === 'finalOutput');

        if (getNodeRole(current) === 'finalOutput'
            && outputNodes.length <= 1
            && !await confirmAction({ title: S.confirmDeleteOutput, message: S.confirmDeleteOutputMessage, confirmLabel: S.confirmDeleteOutput }, 'edit', { nodeId: targetNodeId })
        ) {
            return;
        }

        currentNodes = instance.getNodes();
        current = currentNodes.find((node) => node.id === targetNodeId);
        if (!current) return;
        const ungroupedNodes = getNodeRole(current) === 'groupFrame'
            ? ungroupFrameChildren(currentNodes, targetNodeId)
            : currentNodes;
        const nextNodes = ungroupedNodes.filter((node) => node.id !== targetNodeId);
        const nextEdges = instance.getEdges().filter((edge) => (
            edge.source !== targetNodeId && edge.target !== targetNodeId
        ));

        instance.setNodes(nextNodes);
        instance.setEdges(nextEdges);
        setSelectedNode(null);
        setSelectedNodeIds([]);
        refreshFlowMeta(nextNodes, nextEdges);
        persistFlow(true);
    }, [confirmAction, captureActionContext, actionContextValid, persistFlow, refreshFlowMeta, setSelectedNode]);

    const duplicateSelectedNode = useCallback(() => {
        duplicateNode(selectedNode?.id);
    }, [duplicateNode, selectedNode?.id]);

    const resetSelectedNode = useCallback(async () => {
        await resetNode(selectedNode?.id);
    }, [resetNode, selectedNode?.id]);

    const deleteSelectedNode = useCallback(async () => {
        await deleteNode(selectedNode?.id);
    }, [deleteNode, selectedNode?.id]);

    /** Toute la sélection, par le même chemin que la suppression d'un nœud : confirmation et dégroupage compris. */
    const deleteSelectedNodes = useCallback(async () => {
        const ids = selectedNodeIds.length > 1 ? selectedNodeIds : [selectedNode?.id];

        const context = captureActionContext();
        for (const id of ids.filter(Boolean)) {
            if (!actionContextValid(context)) break;
            await deleteNode(id);
        }
    }, [deleteNode, selectedNode?.id, selectedNodeIds, captureActionContext, actionContextValid]);

    const groupSelectedNodes = useCallback(() => {
        const instance = flowInstanceRef.current;

        if (!instance) {
            return;
        }

        if (activeRunRef.current) {
            toast.error(VS_LOCALE === 'fr'
                ? 'Termine ou annule la génération active avant de grouper des nœuds.'
                : (VS_LOCALE === 'fr' ? 'Terminez ou annulez la génération en cours avant de grouper des nœuds.' : 'Finish or cancel the active generation before grouping nodes.'));
            return;
        }

        const nodes = instance.getNodes();
        const edges = instance.getEdges();
        const grouped = createWorkflowGroupFromSelection(nodes, selectedNodeIds);

        if (!grouped) {
            toast.error(S.groupSelectionDisabled);
            return;
        }

        const viewport = instance.getViewport?.() || defaultViewport;

        instance.setNodes(grouped.nodes);
        setSelectedNode(sanitizeNode(grouped.frame));
        setSelectedNodeIds([grouped.frame.id]);
        refreshFlowMeta(grouped.nodes, edges);
        syncMiniMapSnapshot({ nodes: grouped.nodes, edges, viewport });
        addRunLog('info', (VS_LOCALE === 'fr' ? 'Groupe créé.' : 'Workflow group created.'), {
            group: grouped.frame.data?.title || grouped.frame.id,
            nodes: grouped.selectedCount,
        });
        toast.success(VS_LOCALE === 'fr'
            ? `${grouped.selectedCount} nœuds groupés.`
            : `${grouped.selectedCount} nodes grouped.`);
        persistFlow(true);
    }, [addRunLog, defaultViewport, persistFlow, refreshFlowMeta, selectedNodeIds, setSelectedNode, syncMiniMapSnapshot]);

    useEffect(() => {
        const onKeyDown = (event) => {
            // Sous une modale ou dans un champ, le canva n'écoute pas.
            if (isTextInputElement(event.target) || document.querySelector('modal-element.open, [role="dialog"][open]')) {
                return;
            }

            if ((event.key === 'Delete' || event.key === 'Backspace') && selectedNode) {
                event.preventDefault();
                deleteSelectedNodes();
            }

            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'd' && selectedNode) {
                event.preventDefault();
                duplicateSelectedNode();
            }
        };

        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [deleteSelectedNodes, duplicateSelectedNode, selectedNode]);

    const isValidConnection = useCallback((connection) => (
        isConnectionAllowed(connection, getFlowNodes(), getFlowEdges())
    ), [getFlowEdges, getFlowNodes]);

    const onConnect = useCallback((connection) => {
        const nodes = getFlowNodes();
        const edges = getFlowEdges();

        if (!isConnectionAllowed(connection, nodes, edges)) {
            toast.error(hasPathBetween(connection.target, connection.source, edges)
                ? (VS_LOCALE === 'fr' ? 'Cette connexion créerait une boucle : un flux ne peut pas revenir sur lui-même.' : 'This connection would create a loop: a flow cannot feed back into itself.')
                : (VS_LOCALE === 'fr' ? 'Cette connexion n’est pas prise en charge dans Canva.' : 'This connection is not supported in Canva.'));
            refreshFlowMeta(nodes, edges);
            return;
        }

        const instance = flowInstanceRef.current;

        if (hasEquivalentFlowEdge(edges, connection)) {
            refreshFlowMeta(nodes, edges);
            persistFlow(true);
            return;
        }

        const nextEdges = addEdge(createFlowEdge(connection.source, connection.target, connection), edges);
        const nextNodes = syncStaticImageInputOutputs(nodes, nextEdges, connection.source);

        if (instance) {
            instance.setNodes(nextNodes);
            instance.setEdges(nextEdges);
        }

        refreshFlowMeta(nextNodes, nextEdges);
        persistFlow(true);
    }, [getFlowEdges, getFlowNodes, persistFlow, refreshFlowMeta]);

    const openInspectorForNodeSelection = useCallback(() => {
        setPaletteCollapsed(true);
        setInspectorCollapsed(false);
    }, []);

    const applySelectedNodeIdsToFlow = useCallback((nodeIds) => {
        const instance = flowInstanceRef.current;

        if (!instance) {
            return;
        }

        const selectedIds = new Set(nodeIds);

        instance.setNodes((currentNodes) => currentNodes.map((currentNode) => {
            const selected = selectedIds.has(currentNode.id);

            return currentNode.selected === selected
                ? currentNode
                : { ...currentNode, selected };
        }));
    }, []);

    const onNodeClick = useCallback((event, node) => {
        const isMultiSelectGesture = event?.ctrlKey || event?.metaKey || event?.shiftKey;

        if (isMultiSelectGesture && node?.id) {
            const nextSelectedNodeIds = selectedNodeIds.includes(node.id) && selectedNodeIds.length > 1
                ? selectedNodeIds.filter((nodeId) => nodeId !== node.id)
                : Array.from(new Set([...selectedNodeIds, node.id]));

            setSelectedNodeIds(nextSelectedNodeIds);
            applySelectedNodeIdsToFlow(nextSelectedNodeIds);

            window.requestAnimationFrame(() => {
                setSelectedNodeIds(nextSelectedNodeIds);
                applySelectedNodeIdsToFlow(nextSelectedNodeIds);
            });
        } else {
            setSelectedNodeIds(node?.id ? [node.id] : []);
        }

        setSelectedNode(sanitizeNode(node));
        openInspectorForNodeSelection();
    }, [applySelectedNodeIdsToFlow, openInspectorForNodeSelection, selectedNodeIds, setSelectedNode]);

    const onSelectionChange = useCallback(({ nodes: selectedNodes = [] } = {}) => {
        const nextNode = sanitizeNode(selectedNodes[0] || null);
        const previousNodeId = selectedNodeRef.current?.id || null;
        const nextSelectedIds = selectedNodes
            .map((node) => node?.id)
            .filter(Boolean);

        setSelectedNodeIds(nextSelectedIds);
        setSelectedNode(nextNode);

        if (canvasMode === CANVAS_MODES.lasso && nextSelectedIds.length > 0) {
            setCanvasMode(CANVAS_MODES.select);
        }

        if (nextNode && nextNode.id !== previousNodeId) {
            openInspectorForNodeSelection();
        }
    }, [canvasMode, openInspectorForNodeSelection, setSelectedNode]);

    const onPaneClick = useCallback(() => {
        setSelectedNodeIds([]);
        setSelectedNode(null);
        setInspectorCollapsed(true);
    }, [setSelectedNode]);

    const setNodeStatus = useCallback((id, status, extra = {}) => {
        setSelectedNode((current) => current?.id === id
            ? {
                ...current,
                data: {
                    ...current.data,
                    status,
                    ...extra,
                },
            }
            : current);
        updateFlowNodes((current) => current.map((node) => node.id === id
            ? {
                ...node,
                data: {
                    ...node.data,
                    status,
                    ...extra,
                },
            }
            : node));
    }, [updateFlowNodes]);

    const setMediaResult = useCallback((id, kind, resource, runContext = {}) => {
        const edges = getFlowEdges();

        updateFlowNodes((current) => applyMediaResult(current, edges, id, kind, resource, runContext));
    }, [getFlowEdges, updateFlowNodes]);

    const promoteRun = useCallback((nodeId, run) => {
        if (!run?.resource) {
            return;
        }

        const edges = getFlowEdges();

        updateFlowNodes((current) => promoteMediaRun(current, edges, nodeId, run));
    }, [getFlowEdges, updateFlowNodes]);

    const clearNodeOutput = useCallback((nodeId) => {
        if (activeRunRef.current) {
            toast.error(VS_LOCALE === 'fr' ? 'Annulez la génération en cours avant d’effacer une sortie.' : 'Cancel the active generation before clearing an output.');
            return;
        }

        const edges = getFlowEdges();
        let cleared = false;
        let nodeTitle = nodeId;

        updateFlowNodes((current) => {
            const node = current.find((candidate) => candidate.id === nodeId);

            if (!node?.data?.output && !node?.data?.runs?.length) {
                return current;
            }

            cleared = true;
            nodeTitle = node.data?.title || nodeId;
            return clearNodeMediaOutput(current, edges, nodeId);
        });

        if (cleared) {
            addRunLog('info', VS_LOCALE === 'fr' ? 'Sortie du nœud effacée.' : 'Node output cleared.', {
                node: nodeTitle,
            });
            toast.success(VS_LOCALE === 'fr' ? 'Sortie du nœud effacée.' : 'Node output cleared.');
        }
    }, [addRunLog, getFlowEdges, updateFlowNodes]);

    const clearOutputResult = useCallback((nodeId, kind) => {
        if (activeRunRef.current) {
            toast.error((VS_LOCALE === 'fr' ? 'Annulez la génération en cours avant d’effacer une sortie.' : 'Cancel the active generation before clearing an output.'));
            return;
        }

        let cleared = false;

        updateFlowNodes((current) => current.map((node) => {
            if (node.id !== nodeId || !node.data?.[kind]) {
                return node;
            }

            cleared = true;
            return clearOutputKindData(node, kind);
        }));

        if (cleared) {
            const label = VS_LOCALE === 'fr'
                ? (kind === 'video' ? 'Vidéo' : kind === 'audio' ? 'Audio' : 'Image')
                : (kind === 'video' ? 'Video' : kind === 'audio' ? 'Audio' : 'Image');
            addRunLog('info', VS_LOCALE === 'fr' ? 'Sortie finale effacée.' : 'Final output cleared.', {
                kind,
            });
            toast.success(VS_LOCALE === 'fr' ? `Sortie ${label.toLowerCase()} effacée.` : `${label} output cleared.`);
        }
    }, [addRunLog, updateFlowNodes]);

    const linkOutputToWorkFolder = useCallback(async (resource, kind, title) => {
        const folderId = projectMetadataRef.current.work_folder_id || '';

        if (!folderId || !resource?.id) {
            return 'skipped';
        }

        try {
            await api.post(`/work-folders/${folderId}/links`, {
                type: 'library_item',
                resource_id: resource.id,
                title,
            }, { errorHandler: false });

            addRunLog('success', VS_LOCALE === 'fr' ? 'Sortie liée au dossier projet.' : 'Output linked to project folder.', {
                folderId,
                folderName: projectMetadataRef.current.work_folder_name || null,
                kind,
                resourceId: resource.id,
            });
            return 'linked';
        } catch (error) {
            const message = error.message || '';

            if (/already linked|deja|d[eé]j[aà]/i.test(message)) {
                addRunLog('info', VS_LOCALE === 'fr' ? 'Sortie déjà liée au dossier projet.' : 'Output already linked to project folder.', {
                    folderId,
                    kind,
                    resourceId: resource.id,
                });
                return 'already-linked';
            }

            addRunLog('warning', VS_LOCALE === 'fr' ? 'Impossible de lier la sortie au dossier projet.' : 'Unable to link output to project folder.', {
                error: message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
                folderId,
                kind,
                resourceId: resource.id,
            });
            return 'failed';
        }
    }, [addRunLog]);

    const saveOutputToWorkFolderMemory = useCallback(async (resource, kind, title, outputContext = {}) => {
        const folderId = projectMetadataRef.current.work_folder_id || '';

        if (!folderId || !resource?.id) {
            return 'skipped';
        }

        try {
            const item = await api.post(`/work-folders/${folderId}/items`, {
                type: 'artifact',
                title: createOutputMemoryTitle(kind, title),
                body: createOutputMemoryBody(resource, kind, title, {
                    decisionNote: outputContext.decisionNote || '',
                    projectTitle: projectTitleRef.current || DEFAULT_PROJECT_TITLE,
                }),
                metadata: createOutputMemoryMetadata(resource, kind, {
                    decisionNote: outputContext.decisionNote || '',
                    folderId,
                    folderName: projectMetadataRef.current.work_folder_name || '',
                    projectId: projectIdRef.current || '',
                    projectTitle: projectTitleRef.current || DEFAULT_PROJECT_TITLE,
                }),
            }, { errorHandler: false });

            addRunLog('success', (VS_LOCALE === 'fr' ? 'Sortie ajoutée à la mémoire du projet.' : 'Output added to project memory.'), {
                folderId,
                itemId: item.data?.id || null,
                kind,
                resourceId: resource.id,
            });
            return 'created';
        } catch (error) {
            addRunLog('warning', (VS_LOCALE === 'fr' ? 'Impossible d’ajouter la sortie à la mémoire du projet.' : 'Unable to add output to project memory.'), {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
                folderId,
                kind,
                resourceId: resource.id,
            });
            return 'failed';
        }
    }, [addRunLog]);

    const saveOutputToLibrary = useCallback(async (resource, kind, outputContext = {}) => {
        if (!resource?.id) {
            toast.error((VS_LOCALE === 'fr' ? 'Cette sortie n’est pas prête à être enregistrée.' : 'This output is not ready to save.'));
            return;
        }

        const type = kind === 'video'
            ? 'videos'
            : kind === 'audio'
                ? (resource?.object === 'composition' ? 'compositions' : 'speeches')
                : 'images';
        const title = String(outputContext.outputName || resource.title || `${projectTitleRef.current || DEFAULT_PROJECT_TITLE} ${kind}`).slice(0, 255);

        try {
            await api.post(`/library/${type}/${resource.id}`, {
                title,
                meta: {
                    visual_studio_project_id: String(projectIdRef.current || ''),
                    visual_studio_project_title: String(projectTitleRef.current || DEFAULT_PROJECT_TITLE),
                    visual_studio_output_kind: String(kind),
                },
            }, { errorHandler: false });
            const folderLinkState = await linkOutputToWorkFolder(resource, kind, title);
            const folderMemoryState = await saveOutputToWorkFolderMemory(resource, kind, title, {
                decisionNote: outputContext.decisionNote || '',
            });

            addRunLog('success', (VS_LOCALE === 'fr' ? 'Sortie enregistrée dans la bibliothèque.' : 'Output saved to library metadata.'), {
                folderLinkState,
                folderMemoryState,
                kind,
                resourceId: resource.id,
                title,
            });
            toast.success(createOutputSaveToast(folderLinkState, folderMemoryState));
        } catch (error) {
            addRunLog('error', (VS_LOCALE === 'fr' ? 'Impossible d’enregistrer la sortie dans la bibliothèque.' : 'Unable to save output to library.'), {
                kind,
                resourceId: resource.id,
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            toast.error((VS_LOCALE === 'fr' ? 'Impossible d’enregistrer la sortie dans la bibliothèque.' : 'Unable to save output to library.'));
        }
    }, [addRunLog, linkOutputToWorkFolder, saveOutputToWorkFolderMemory]);

    const resolveLiveProjectContextPrompt = useCallback(async (signal = null, session = null) => {
        const folderId = String(projectMetadataRef.current.work_folder_id || '').trim();

        if (!folderId) {
            return '';
        }

        // Une vague lance N nœuds en parallèle : le contexte se charge une fois par session.
        if (session && session.projectContextPrompt !== undefined) {
            return session.projectContextPrompt;
        }

        if (session?.projectContextPromise) {
            return session.projectContextPromise;
        }

        const load = async () => {
        try {
            const response = await api.get(`/work-folders/${folderId}/context`, {
                top_n: 8,
            }, {
                errorHandler: false,
                signal,
            });
            const payload = response.data || await response.json?.() || {};

            return createProjectContextPrompt(payload);
        } catch (error) {
            if (isAbortError(error)) {
                throw error;
            }

            addRunLog('warning', S.workFolderContextUnavailable, {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
                folderId,
            });
            toast.show?.(S.workFolderContextUnavailable, 'ti ti-alert-square-rounded');
            return '';
        }
        };

        if (!session) {
            return load();
        }

        session.projectContextPromise = load().then((value) => {
            session.projectContextPrompt = value;
            return value;
        });

        return session.projectContextPromise;
    }, [addRunLog]);

    const runImage = useCallback(async (nodeId = 'image', options = {}) => {
        const nodes = getFlowNodes();
        const edges = getFlowEdges();
        const node = nodes.find((candidate) => candidate.id === nodeId);
        const nodeRole = getNodeRole(node);
        const prompt = resolveImagePromptForNode(nodes, edges, nodeId);
        const negativePrompt = String(node?.data?.negativePrompt || '').trim()
            || resolveNegativePromptForNode(nodes, edges, nodeId);
        const imageInputs = resolveImageInputsForNode(nodes, edges, nodeId);
        const isUpscale = UPSCALE_ROLES.includes(nodeRole);
        const effectiveImageAdapter = pickImageAdapterForRole(
            imageAdapters,
            imageAdapter,
            nodeRole,
            node?.data?.modelKey
        );
        const session = options.session || createRunSession(`Image: ${node?.data?.title || nodeId}`, 'node');
        const ownsSession = !options.session;

        if (!session) {
            return null;
        }

        if (!isCapabilityEnabled(capabilities, 'imagine')) {
            toast.error(S.imageFeatureDisabled);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération image bloquée : fonctionnalité désactivée.' : 'Image generation blocked: feature disabled.', {
                node: node?.data?.title || nodeId,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (!isUpscale && !prompt) {
            toast.error(VS_LOCALE === 'fr' ? 'Ajoutez une invite avant de générer une image.' : 'Add a prompt before generating an image.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération image bloquée : invite manquante.' : 'Image generation blocked: missing prompt.', {
                node: node?.data?.title || nodeId,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (isUpscale && imageInputs.length === 0) {
            toast.error(VS_LOCALE === 'fr' ? 'Connectez une image source avant d’améliorer.' : 'Connect a source image before upscaling.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Amélioration bloquée : image source manquante.' : 'Upscale blocked: missing source image.', {
                node: node?.data?.title || nodeId,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (!effectiveImageAdapter?.model?.granted) {
            toast.error(isUpscale ? S.upscaleModelUnavailable : S.imageModelUnavailable);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération image bloquée : modèle indisponible.' : 'Image generation blocked: unavailable model.', {
                node: node?.data?.title || nodeId,
                model: effectiveImageAdapter?.model?.name || imageModel || null,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (effectiveImageAdapter.model.config?.images?.required && imageInputs.length === 0) {
            toast.error(VS_LOCALE === 'fr' ? 'Connectez une image source avant de lancer ce modèle image.' : 'Connect a source image before running this image model.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération image bloquée : image source requise manquante.' : 'Image generation blocked: missing required image input.', {
                node: node?.data?.title || nodeId,
                model: effectiveImageAdapter.model.name || effectiveImageAdapter.model.key,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        const missingImageMediaInput = findMissingRequiredConnectedMediaInput(effectiveImageAdapter, nodes, edges, nodeId);
        if (missingImageMediaInput) {
            toast.error(VS_LOCALE === 'fr'
                ? `Connectez ${missingImageMediaInput.label || missingImageMediaInput.key} avant de lancer ce modèle image.`
                : (VS_LOCALE === 'fr' ? `Connectez ${missingImageMediaInput.label || missingImageMediaInput.key} avant de lancer ce modèle image.` : `Connect ${missingImageMediaInput.label || missingImageMediaInput.key} before running this image model.`));
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération image bloquée : média requis manquant.' : 'Image generation blocked: missing required media input.', {
                input: missingImageMediaInput.key,
                node: node?.data?.title || nodeId,
                model: effectiveImageAdapter.model.name || effectiveImageAdapter.model.key,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        addRunLog('info', VS_LOCALE === 'fr' ? 'Génération image démarrée.' : 'Image generation started.', {
            node: node?.data?.title || nodeId,
            model: effectiveImageAdapter.model.name || effectiveImageAdapter.model.key,
            projectContext: Boolean(projectMetadataRef.current.work_folder_id),
            references: imageInputs.length,
            ratio: node?.data?.ratio || null,
        });
        setNodeStatus(nodeId, 'running', { progress: null, error: null });

        try {
            const endpoint = getGenerationEndpoint('image');
            const projectContextPrompt = isUpscale
                ? ''
                : await resolveLiveProjectContextPrompt(session.controller.signal, session);
            const effectivePrompt = enrichPromptWithProjectContext(prompt, projectContextPrompt);
            const body = new FormData();
            if (!isUpscale) {
                body.append('prompt', effectivePrompt);
            }
            body.append('model', effectiveImageAdapter.model.key);
            appendNodeModelParams(body, effectiveImageAdapter, node, IMAGE_LEGACY_MODEL_PARAM_KEYS);
            appendModelParam(body, effectiveImageAdapter, 'negative_prompt', negativePrompt);
            body.append('visual_studio_node', nodeId);

            if (effectiveImageAdapter.model.config?.images) {
                for (const input of imageInputs) {
                    throwIfRunCancelled(session);
                    const file = await fileFromUrl(input.url, `${input.id}.png`, session.controller.signal);
                    body.append('images[]', file);
                }
            }

            await appendConnectedMediaInputs(body, effectiveImageAdapter, nodes, edges, nodeId, session);

            throwIfRunCancelled(session);
            addRunLog('info', VS_LOCALE === 'fr' ? 'Requête image préparée.' : 'Image request prepared.', {
                node: node?.data?.title || nodeId,
                negativePrompt: Boolean(negativePrompt),
                prompt: summarizeText(effectivePrompt),
                inputs: imageInputs.length,
                projectContext: Boolean(projectContextPrompt),
            });
            const response = await api.post(
                endpoint,
                body,
                { signal: session.controller.signal }
            );
            const image = response.data || await response.json();
            throwIfRunCancelled(session);
            addRunLog('info', VS_LOCALE === 'fr' ? 'Job image en file d’attente.' : 'Image job queued.', {
                node: node?.data?.title || nodeId,
                resourceId: image.id || null,
            });
            setNodeStatus(nodeId, 'running', { output: image, progress: image.progress || 0 });

            const completed = await pollLibraryItem('images', image.id, { signal: session.controller.signal });
            throwIfRunCancelled(session);
            addRunLog('success', VS_LOCALE === 'fr' ? 'Génération image terminée.' : 'Image generation completed.', {
                node: node?.data?.title || nodeId,
                resourceId: completed?.id || image.id || null,
            });
            setMediaResult(nodeId, 'image', completed, {
                model: effectiveImageAdapter.model.key,
                projectContext: projectContextPrompt || null,
                prompt: effectivePrompt,
                sourcePrompt: prompt,
            });
            return completed;
        } catch (error) {
            if (activeRunRef.current?.id !== session.id) return null;
            if (isAbortError(error) || isRunSessionCancelled(session)) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération image annulée.' : 'Image generation cancelled.', {
                    node: node?.data?.title || nodeId,
                });
                setNodeStatus(nodeId, 'cancelled', { error: null, progress: null });
                return null;
            }

            addRunLog('error', VS_LOCALE === 'fr' ? 'Génération image échouée.' : 'Image generation failed.', {
                node: node?.data?.title || nodeId,
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            setNodeStatus(nodeId, 'failed', { error: error.message || (VS_LOCALE === 'fr' ? 'La génération image a échoué.' : 'Image generation failed.') });
            return null;
        } finally {
            if (ownsSession) {
                finishRunSession(session);
            }
        }
    }, [addRunLog, capabilities, createRunSession, finishRunSession, getFlowEdges, getFlowNodes, imageAdapter, imageAdapters, imageModel, resolveLiveProjectContextPrompt, setMediaResult, setNodeStatus]);

    const runVideo = useCallback(async (nodeId = 'video', options = {}) => {
        const nodes = getFlowNodes();
        const edges = getFlowEdges();
        const node = nodes.find((candidate) => candidate.id === nodeId);
        const prompt = resolveVideoPromptForNode(nodes, edges, nodeId);
        const negativePrompt = String(node?.data?.negativePrompt || '').trim()
            || resolveNegativePromptForNode(nodes, edges, nodeId);
        let frameSet = resolveVideoFramesForNode(nodes, edges, nodeId);
        const hasFrame = frameSet.frames.length > 0;
        const effectiveVideoAdapter = pickVideoAdapterForNode(
            videoAdapters,
            videoAdapter,
            node,
            nodes,
            edges,
            node?.data?.modelKey,
            config.videoDefaultModel
        );
        const session = options.session || createRunSession(`${VS_LOCALE === 'fr' ? 'Vidéo' : 'Video'}: ${node?.data?.title || nodeId}`, 'node');
        const ownsSession = !options.session;

        if (!session) {
            return null;
        }

        if (!isCapabilityEnabled(capabilities, 'video')) {
            toast.error(S.videoFeatureDisabled);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération vidéo bloquée : fonctionnalité désactivée.' : 'Video generation blocked: feature disabled.', {
                node: node?.data?.title || nodeId,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        const durationIssue = videoDurationValidationMessage(node, effectiveVideoAdapter);
        if (durationIssue) {
            toast.error(durationIssue);
            addRunLog('warning', durationIssue, { node: node?.data?.title || nodeId });
            if (ownsSession) finishRunSession(session);
            return null;
        }

        const requiresPrompt = effectiveVideoAdapter?.model?.config?.prompt !== false;

        if (requiresPrompt && !prompt) {
            toast.error(VS_LOCALE === 'fr' ? 'Ajoutez une invite de mouvement avant de générer une vidéo.' : 'Add a motion prompt before generating a video.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération vidéo bloquée : invite de mouvement manquante.' : 'Video generation blocked: missing motion prompt.', {
                node: node?.data?.title || nodeId,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (!effectiveVideoAdapter?.model?.granted) {
            toast.error(S.videoModelUnavailable);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération vidéo bloquée : modèle indisponible.' : 'Video generation blocked: unavailable model.', {
                node: node?.data?.title || nodeId,
                model: effectiveVideoAdapter?.model?.name || videoModel || null,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (effectiveVideoAdapter.model.config?.frames?.required && !hasFrame) {
            toast.error(VS_LOCALE === 'fr' ? 'Générez ou connectez d’abord une image. Ce modèle vidéo a besoin d’une frame de départ.' : 'Generate or connect an image first. This video model needs a start frame.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération vidéo bloquée : frame de départ manquante.' : 'Video generation blocked: missing start frame.', {
                node: node?.data?.title || nodeId,
                model: effectiveVideoAdapter.model.name || effectiveVideoAdapter.model.key,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        const missingVideoMediaInput = findMissingRequiredConnectedMediaInput(effectiveVideoAdapter, nodes, edges, nodeId);
        if (missingVideoMediaInput) {
            toast.error(VS_LOCALE === 'fr'
                ? `Connectez ${missingVideoMediaInput.label || missingVideoMediaInput.key} avant de lancer ce modèle vidéo.`
                : (VS_LOCALE === 'fr' ? `Connectez ${missingVideoMediaInput.label || missingVideoMediaInput.key} avant de lancer ce modèle vidéo.` : `Connect ${missingVideoMediaInput.label || missingVideoMediaInput.key} before running this video model.`));
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération vidéo bloquée : média requis manquant.' : 'Video generation blocked: missing required media input.', {
                input: missingVideoMediaInput.key,
                node: node?.data?.title || nodeId,
                model: effectiveVideoAdapter.model.name || effectiveVideoAdapter.model.key,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        addRunLog('info', VS_LOCALE === 'fr' ? 'Génération vidéo démarrée.' : 'Video generation started.', {
            node: node?.data?.title || nodeId,
            model: effectiveVideoAdapter.model.name || effectiveVideoAdapter.model.key,
            duration: node?.data?.duration || null,
            aspectRatio: node?.data?.aspectRatio || null,
            hasFrame,
            frameMode: frameSet.mode,
            frameCount: frameSet.frames.length,
            projectContext: Boolean(projectMetadataRef.current.work_folder_id),
        });
        setNodeStatus(nodeId, 'running', { progress: null, error: null });

        try {
            const endpoint = getGenerationEndpoint('video');
            const projectContextPrompt = prompt
                ? await resolveLiveProjectContextPrompt(session.controller.signal, session)
                : '';
            const effectivePrompt = prompt
                ? enrichPromptWithProjectContext(prompt, projectContextPrompt)
                : '';
            const body = new FormData();
            if (requiresPrompt || effectivePrompt) {
                body.append('prompt', effectivePrompt);
            }
            body.append('model', effectiveVideoAdapter.model.key);
            appendNodeModelParams(body, effectiveVideoAdapter, node, VIDEO_LEGACY_MODEL_PARAM_KEYS);
            appendModelParam(body, effectiveVideoAdapter, 'negative_prompt', negativePrompt);
            body.append('visual_studio_node', nodeId);

            const frameLimit = Number(effectiveVideoAdapter.model.config?.frames?.limit || 0);
            if (frameLimit > 0 && frameSet.frames.length > frameLimit) {
                throw new Error(VS_LOCALE === 'fr'
                    ? `${effectiveVideoAdapter.model.name} n’accepte que ${frameLimit} image${frameLimit > 1 ? 's' : ''} en entrée ; ${frameSet.frames.length} sont connectées.`
                    : `${effectiveVideoAdapter.model.name} accepts only ${frameLimit} input image${frameLimit > 1 ? 's' : ''}; ${frameSet.frames.length} are connected.`);
            }

            // Les références d'un modèle qui les déclare comme entrée média
            // partent par cette entrée (appendConnectedMediaInputs), pas en frames.
            const referencesViaMediaInput = frameSet.mode === 'reference'
                && (effectiveVideoAdapter.model.config?.media_inputs || []).some((input) => input.field === 'image_urls');

            // Deterministic frame routing overrides any stray frame_type param so the
            // backend (FalAi/VideoService) selects endpoint_reference / endpoint_2 / endpoint_1.
            if (hasFrame && !referencesViaMediaInput) {
                body.set('frame_type', frameSet.mode === 'reference' ? 'reference' : 'auto');

                const hasLibraryFrameIds = frameSet.frames.every((frame) => frame.resourceId);

                if (hasLibraryFrameIds) {
                    for (const frame of frameSet.frames) {
                        body.append('frame_library_item_ids[]', frame.resourceId);
                    }
                } else {
                    for (const frame of frameSet.frames) {
                        throwIfRunCancelled(session);
                        const file = await fileFromUrl(frame.url, `${frame.id || nodeId}.png`, session.controller.signal);
                        body.append('frames[]', file);
                    }
                }
            }

            await appendConnectedMediaInputs(body, effectiveVideoAdapter, nodes, edges, nodeId, session);

            throwIfRunCancelled(session);
            addRunLog('info', VS_LOCALE === 'fr' ? 'Requête vidéo préparée.' : 'Video request prepared.', {
                node: node?.data?.title || nodeId,
                prompt: summarizeText(effectivePrompt),
                hasFrame,
                projectContext: Boolean(projectContextPrompt),
            });
            const response = await api.post(
                endpoint,
                body,
                { signal: session.controller.signal }
            );
            const video = response.data || await response.json();
            throwIfRunCancelled(session);
            addRunLog('info', VS_LOCALE === 'fr' ? 'Job vidéo en file d’attente.' : 'Video job queued.', {
                node: node?.data?.title || nodeId,
                resourceId: video.id || null,
            });
            setNodeStatus(nodeId, 'running', { output: video, progress: video.progress || 0 });

            const completed = await pollLibraryItem('videos', video.id, { signal: session.controller.signal });
            throwIfRunCancelled(session);
            addRunLog('success', VS_LOCALE === 'fr' ? 'Génération vidéo terminée.' : 'Video generation completed.', {
                node: node?.data?.title || nodeId,
                resourceId: completed?.id || video.id || null,
            });
            setMediaResult(nodeId, 'video', completed, {
                model: effectiveVideoAdapter.model.key,
                projectContext: projectContextPrompt || null,
                prompt: effectivePrompt,
                sourcePrompt: prompt,
            });
            return completed;
        } catch (error) {
            if (activeRunRef.current?.id !== session.id) return null;
            if (isAbortError(error) || isRunSessionCancelled(session)) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération vidéo annulée.' : 'Video generation cancelled.', {
                    node: node?.data?.title || nodeId,
                });
                setNodeStatus(nodeId, 'cancelled', { error: null, progress: null });
                return null;
            }

            addRunLog('error', VS_LOCALE === 'fr' ? 'Génération vidéo échouée.' : 'Video generation failed.', {
                node: node?.data?.title || nodeId,
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            setNodeStatus(nodeId, 'failed', { error: error.message || (VS_LOCALE === 'fr' ? 'La génération vidéo a échoué.' : 'Video generation failed.') });
            return null;
        } finally {
            if (ownsSession) {
                finishRunSession(session);
            }
        }
    }, [addRunLog, capabilities, config.videoDefaultModel, createRunSession, finishRunSession, getFlowEdges, getFlowNodes, resolveLiveProjectContextPrompt, setMediaResult, setNodeStatus, videoAdapter, videoAdapters, videoModel]);

    const runAudio = useCallback(async (nodeId = 'audio', options = {}) => {
        const nodes = getFlowNodes();
        const edges = getFlowEdges();
        const node = nodes.find((candidate) => candidate.id === nodeId);
        const prompt = resolveSpeechPromptForNode(nodes, edges, nodeId);
        const effectiveAudioAdapter = pickAdapterByKey(ttsAdapters, ttsAdapter, node?.data?.modelKey);
        const session = options.session || createRunSession(`Audio: ${node?.data?.title || nodeId}`, 'node');
        const ownsSession = !options.session;

        if (!session) {
            return null;
        }

        if (!isCapabilityEnabled(capabilities, 'voiceover')) {
            toast.error(S.audioFeatureDisabled);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération audio bloquée : fonctionnalité désactivée.' : 'Audio generation blocked: feature disabled.', {
                node: node?.data?.title || nodeId,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (!effectiveAudioAdapter?.model?.granted) {
            toast.error(S.audioModelUnavailable);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération audio bloquée : modèle indisponible.' : 'Audio generation blocked: unavailable model.', {
                node: node?.data?.title || nodeId,
                model: effectiveAudioAdapter?.model?.name || ttsModel || null,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        if (!prompt) {
            toast.error(S.audioMissingPrompt);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération audio bloquée : invite manquante.' : 'Audio generation blocked: missing prompt.', {
                node: node?.data?.title || nodeId,
            });
            if (ownsSession) {
                finishRunSession(session);
            }
            return null;
        }

        addRunLog('info', VS_LOCALE === 'fr' ? 'Génération audio démarrée.' : 'Audio generation started.', {
            node: node?.data?.title || nodeId,
            model: effectiveAudioAdapter.model.name || effectiveAudioAdapter.model.key,
        });
        setNodeStatus(nodeId, 'running', { progress: null, error: null });

        try {
            const isComposition = effectiveAudioAdapter.model.type === 'composition';
            const endpoint = getGenerationEndpoint('audio', effectiveAudioAdapter.model);
            throwIfRunCancelled(session);
            const voiceId = String(node?.data?.voiceId || '').trim();
            const voiceName = String(node?.data?.voiceName || '').trim();
            if (!isComposition && !voiceId) {
                const message = S.audioMissingVoice;
                toast.error(message);
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération audio bloquée : voix manquante.' : 'Audio generation blocked: missing voice.', {
                    node: node?.data?.title || nodeId,
                    model: effectiveAudioAdapter.model.key,
                });
                setNodeStatus(nodeId, 'failed', { error: message });
                return null;
            }

            throwIfRunCancelled(session);
            addRunLog('info', VS_LOCALE === 'fr' ? 'Requête audio préparée.' : 'Audio request prepared.', {
                node: node?.data?.title || nodeId,
                prompt: summarizeText(prompt),
                voice: isComposition ? null : (voiceName || voiceId),
            });

            const payload = {
                model: effectiveAudioAdapter.model.key,
                prompt,
                visual_studio_node: nodeId,
            };

            if (!isComposition) {
                payload.voice_id = voiceId;
            }

            const response = await api.post(
                endpoint,
                payload,
                { signal: session.controller.signal }
            );
            const result = response.data || await response.json();
            const speech = Array.isArray(result) ? result[0] : result;

            throwIfRunCancelled(session);
            addRunLog('success', VS_LOCALE === 'fr' ? 'Génération audio terminée.' : 'Audio generation completed.', {
                node: node?.data?.title || nodeId,
                resourceId: speech.id || null,
            });
            setMediaResult(nodeId, 'audio', speech, {
                model: effectiveAudioAdapter.model.key,
                prompt,
            });
            return speech;
        } catch (error) {
            if (activeRunRef.current?.id !== session.id) return null;
            if (isAbortError(error) || isRunSessionCancelled(session)) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération audio annulée.' : 'Audio generation cancelled.', {
                    node: node?.data?.title || nodeId,
                });
                setNodeStatus(nodeId, 'cancelled', { error: null, progress: null });
                return null;
            }

            addRunLog('error', VS_LOCALE === 'fr' ? 'Génération audio échouée.' : 'Audio generation failed.', {
                node: node?.data?.title || nodeId,
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
            setNodeStatus(nodeId, 'failed', { error: error.message || (VS_LOCALE === 'fr' ? 'La génération audio a échoué.' : 'Audio generation failed.') });
            return null;
        } finally {
            if (ownsSession) {
                finishRunSession(session);
            }
        }
    }, [addRunLog, capabilities, createRunSession, finishRunSession, getFlowEdges, getFlowNodes, setMediaResult, setNodeStatus, ttsAdapter, ttsAdapters, ttsModel]);

    const runBatch = useCallback(async (nodeId, options = {}) => {
        const nodes = getFlowNodes();
        const edges = getFlowEdges();
        const node = nodes.find((n) => n.id === nodeId);
        const nodeRole = getNodeRole(node);
        const count = Math.min(Math.max(1, Number(node?.data?.count) || 3), 4);
        const prompt = resolveImagePromptForNode(nodes, edges, nodeId);
        const negativePrompt = String(node?.data?.negativePrompt || '').trim()
            || resolveNegativePromptForNode(nodes, edges, nodeId);
        const imageInputs = resolveImageInputsForNode(nodes, edges, nodeId);
        const effectiveAdapter = pickImageAdapterForRole(
            imageAdapters,
            imageAdapter,
            nodeRole,
            node?.data?.modelKey
        );
        const session = options.session || createRunSession(`${VS_LOCALE === 'fr' ? 'Variantes' : 'Batch'}: ${node?.data?.title || nodeId}`, 'node');
        const ownsSession = !options.session;

        if (!session) return null;

        if (!isCapabilityEnabled(capabilities, 'imagine')) {
            toast.error(S.imageFeatureDisabled);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Variantes bloquées : fonctionnalité désactivée.' : 'Batch generation blocked: feature disabled.', { node: node?.data?.title || nodeId });
            if (ownsSession) finishRunSession(session);
            return null;
        }

        if (!prompt) {
            toast.error(VS_LOCALE === 'fr' ? 'Ajoutez une invite avant de générer des variantes.' : 'Add a prompt before generating batch variants.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Variantes bloquées : invite manquante.' : 'Batch generation blocked: missing prompt.', { node: node?.data?.title || nodeId });
            if (ownsSession) finishRunSession(session);
            return null;
        }
        if (!effectiveAdapter?.model?.granted) {
            toast.error(S.imageModelUnavailable);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Variantes bloquées : modèle indisponible.' : 'Batch generation blocked: unavailable model.', { node: node?.data?.title || nodeId });
            if (ownsSession) finishRunSession(session);
            return null;
        }

        addRunLog('info', VS_LOCALE === 'fr' ? `Génération de variantes démarrée (${count}).` : `Batch generation started (${count} variants).`, { node: node?.data?.title || nodeId, model: effectiveAdapter.model.name || effectiveAdapter.model.key });
        setNodeStatus(nodeId, 'running', { progress: null, error: null, outputs: [] });

        try {
            const endpoint = getGenerationEndpoint('image');
            const imageInputFiles = [];
            for (const input of imageInputs) {
                throwIfRunCancelled(session);
                const file = await fileFromUrl(input.url, `${input.id}.png`, session.controller.signal);
                imageInputFiles.push(file);
            }

            const projectContextPrompt = await resolveLiveProjectContextPrompt(session.controller.signal, session);
            const effectivePrompt = enrichPromptWithProjectContext(prompt, projectContextPrompt);

            const runVariant = async (variantIndex) => {
                throwIfRunCancelled(session);
                const body = new FormData();
                body.append('prompt', effectivePrompt);
                body.append('model', effectiveAdapter.model.key);
                appendNodeModelParams(body, effectiveAdapter, node, IMAGE_LEGACY_MODEL_PARAM_KEYS);
                appendModelParam(body, effectiveAdapter, 'negative_prompt', negativePrompt);
                body.append('visual_studio_node', nodeId);
                for (const file of imageInputFiles) {
                    body.append('images[]', file);
                }
                const response = await api.post(
                    endpoint,
                    body,
                    { signal: session.controller.signal }
                );
                const image = response.data || await response.json();
                throwIfRunCancelled(session);
                const completed = await pollLibraryItem('images', image.id, { signal: session.controller.signal });
                throwIfRunCancelled(session);
                return completed;
            };

            const settled = await Promise.allSettled(
                Array.from({ length: count }, (_, index) => runVariant(index))
            );

            if (
                isRunSessionCancelled(session)
                || settled.some((result) => result.status === 'rejected' && isAbortError(result.reason))
            ) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération de variantes annulée.' : 'Batch generation cancelled.', { node: node?.data?.title || nodeId });
                setNodeStatus(nodeId, 'cancelled', { error: null, progress: null });
                return null;
            }

            const outputs = settled
                .filter((result) => result.status === 'fulfilled' && result.value)
                .map((result) => result.value);
            const failedCount = Math.max(0, count - outputs.length);

            if (!outputs.length) {
                addRunLog('error', VS_LOCALE === 'fr' ? 'Génération de variantes échouée : aucune variante terminée.' : 'Batch generation failed: no variants completed.', {
                    failures: failedCount,
                    node: node?.data?.title || nodeId,
                });
                setNodeStatus(nodeId, 'failed', { error: VS_LOCALE === 'fr' ? 'Toutes les variantes ont échoué.' : 'All variants failed.', outputs: [], selectedIndex: null });
                return null;
            }

            const currentEdges = getFlowEdges();
            updateFlowNodes((current) => {
                const withOutputs = current.map((n) => n.id === nodeId
                    ? { ...n, data: { ...n.data, outputs, selectedIndex: 0 } }
                    : n);
                return applyMediaResult(withOutputs, currentEdges, nodeId, 'image', outputs[0], {
                    model: effectiveAdapter.model.key,
                    prompt: effectivePrompt,
                    sourcePrompt: prompt,
                });
            });

            addRunLog(failedCount ? 'warning' : 'success', VS_LOCALE === 'fr' ? `Variantes terminées (${outputs.length}/${count} réussies).` : `Batch completed (${outputs.length}/${count} succeeded).`, {
                failures: failedCount,
                node: node?.data?.title || nodeId,
            });
            return outputs[0];
        } catch (error) {
            if (activeRunRef.current?.id !== session.id) return null;
            if (isAbortError(error) || isRunSessionCancelled(session)) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Génération de variantes annulée.' : 'Batch generation cancelled.', { node: node?.data?.title || nodeId });
                setNodeStatus(nodeId, 'cancelled', { error: null, progress: null });
                return null;
            }
            addRunLog('error', VS_LOCALE === 'fr' ? 'Génération de variantes échouée.' : 'Batch generation failed.', { node: node?.data?.title || nodeId, error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error') });
            setNodeStatus(nodeId, 'failed', { error: error.message || (VS_LOCALE === 'fr' ? 'La génération de variantes a échoué.' : 'Batch generation failed.') });
            return null;
        } finally {
            if (ownsSession) finishRunSession(session);
        }
    }, [addRunLog, capabilities, createRunSession, finishRunSession, getFlowEdges, getFlowNodes, imageAdapter, imageAdapters, resolveLiveProjectContextPrompt, setNodeStatus, updateFlowNodes]);

    const runComparison = useCallback(async (nodeId, options = {}) => {
        const nodes = getFlowNodes();
        const edges = getFlowEdges();
        const node = nodes.find((n) => n.id === nodeId);
        const slots = Array.isArray(node?.data?.slots) ? node.data.slots : [{ modelKey: '' }, { modelKey: '' }];
        const prompt = resolveImagePromptForNode(nodes, edges, nodeId);
        const negativePrompt = String(node?.data?.negativePrompt || '').trim()
            || resolveNegativePromptForNode(nodes, edges, nodeId);
        const imageInputs = resolveImageInputsForNode(nodes, edges, nodeId);
        const slotAdapters = slots.map((slot) => pickImageAdapterForRole(
            imageAdapters,
            imageAdapter,
            'modelCompare',
            slot.modelKey
        ));
        const session = options.session || createRunSession(`${VS_LOCALE === 'fr' ? 'Comparaison' : 'Compare'}: ${node?.data?.title || nodeId}`, 'node');
        const ownsSession = !options.session;

        if (!session) return null;

        if (!isCapabilityEnabled(capabilities, 'imagine')) {
            toast.error(S.imageFeatureDisabled);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Comparaison bloquée : fonctionnalité désactivée.' : 'Model comparison blocked: feature disabled.', { node: node?.data?.title || nodeId });
            if (ownsSession) finishRunSession(session);
            return null;
        }

        if (!prompt) {
            toast.error(VS_LOCALE === 'fr' ? 'Ajoutez une invite avant de comparer les modèles.' : 'Add a prompt before comparing models.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Comparaison bloquée : invite manquante.' : 'Model comparison blocked: missing prompt.', { node: node?.data?.title || nodeId });
            if (ownsSession) finishRunSession(session);
            return null;
        }

        if (!slotAdapters.some((adapter) => adapter?.model?.granted)) {
            const message = S.compareModelUnavailable;
            toast.error(message);
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Comparaison bloquée : aucun modèle disponible.' : 'Model comparison blocked: no available model slots.', { node: node?.data?.title || nodeId });
            setNodeStatus(nodeId, 'failed', { error: message, outputs: [], selectedIndex: null });
            if (ownsSession) finishRunSession(session);
            return null;
        }

        addRunLog('info', VS_LOCALE === 'fr' ? `Comparaison de modèles démarrée (${slots.length}).` : `Model comparison started (${slots.length} models).`, { node: node?.data?.title || nodeId });
        setNodeStatus(nodeId, 'running', { progress: null, error: null, outputs: [], selectedIndex: null });

        try {
            const endpoint = getGenerationEndpoint('image');
            const imageInputFiles = [];
            for (const input of imageInputs) {
                throwIfRunCancelled(session);
                const file = await fileFromUrl(input.url, `${input.id}.png`, session.controller.signal);
                imageInputFiles.push(file);
            }

            const projectContextPrompt = await resolveLiveProjectContextPrompt(session.controller.signal, session);
            const effectivePrompt = enrichPromptWithProjectContext(prompt, projectContextPrompt);

            const runSlot = async (slotAdapter, slotIndex) => {
                if (!slotAdapter?.model?.granted) return null;
                throwIfRunCancelled(session);
                const body = new FormData();
                body.append('prompt', effectivePrompt);
                body.append('model', slotAdapter.model.key);
                appendNodeModelParams(body, slotAdapter, node, IMAGE_LEGACY_MODEL_PARAM_KEYS);
                appendModelParam(body, slotAdapter, 'negative_prompt', negativePrompt);
                body.append('visual_studio_node', nodeId);
                for (const file of imageInputFiles) {
                    body.append('images[]', file);
                }
                const response = await api.post(
                    endpoint,
                    body,
                    { signal: session.controller.signal }
                );
                const image = response.data || await response.json();
                throwIfRunCancelled(session);
                const completed = await pollLibraryItem('images', image.id, { signal: session.controller.signal });
                throwIfRunCancelled(session);
                return completed;
            };

            const settled = await Promise.allSettled(
                slotAdapters.map((slotAdapter, index) => runSlot(slotAdapter, index))
            );

            if (
                isRunSessionCancelled(session)
                || settled.some((result) => result.status === 'rejected' && isAbortError(result.reason))
            ) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Comparaison de modèles annulée.' : 'Model comparison cancelled.', { node: node?.data?.title || nodeId });
                setNodeStatus(nodeId, 'cancelled', { error: null, progress: null });
                return null;
            }

            const outputs = settled.map((result) => (
                result.status === 'fulfilled' ? result.value || null : null
            ));
            const winnerIndex = outputs.findIndex(Boolean);
            const winner = winnerIndex >= 0 ? outputs[winnerIndex] : null;
            const attemptedCount = slotAdapters.filter((adapter) => adapter?.model?.granted).length;
            const successCount = outputs.filter(Boolean).length;
            const failedCount = Math.max(0, attemptedCount - successCount);

            if (!winner) {
                const message = VS_LOCALE === 'fr' ? 'Aucun modèle de comparaison n’a produit de sortie.' : 'No comparison model produced an output.';
                addRunLog('error', VS_LOCALE === 'fr' ? 'Comparaison de modèles échouée : aucune sortie.' : 'Model comparison failed: no outputs.', {
                    attempted: attemptedCount,
                    failures: failedCount,
                    node: node?.data?.title || nodeId,
                });
                setNodeStatus(nodeId, 'failed', { error: message, outputs, selectedIndex: null });
                return null;
            }

            const currentEdges = getFlowEdges();
            updateFlowNodes((current) => {
                const withOutputs = current.map((n) => n.id === nodeId
                    ? { ...n, data: { ...n.data, outputs, selectedIndex: winnerIndex } }
                    : n);
                return applyMediaResult(withOutputs, currentEdges, nodeId, 'image', winner, {
                    model: slotAdapters[winnerIndex]?.model?.key || null,
                    prompt: effectivePrompt,
                    sourcePrompt: prompt,
                });
            });

            addRunLog(failedCount ? 'warning' : 'success', failedCount
                ? (VS_LOCALE === 'fr' ? `Comparaison terminée avec ${successCount}/${attemptedCount} modèles.` : `Model comparison completed with ${successCount}/${attemptedCount} models.`)
                : (VS_LOCALE === 'fr' ? 'Comparaison de modèles terminée.' : 'Model comparison completed.'), {
                attempted: attemptedCount,
                failures: failedCount,
                node: node?.data?.title || nodeId,
                selectedIndex: winnerIndex,
            });
            return winner;
        } catch (error) {
            if (activeRunRef.current?.id !== session.id) return null;
            if (isAbortError(error) || isRunSessionCancelled(session)) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Comparaison de modèles annulée.' : 'Model comparison cancelled.', { node: node?.data?.title || nodeId });
                setNodeStatus(nodeId, 'cancelled', { error: null, progress: null });
                return null;
            }
            addRunLog('error', VS_LOCALE === 'fr' ? 'Comparaison de modèles échouée.' : 'Model comparison failed.', { node: node?.data?.title || nodeId, error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error') });
            setNodeStatus(nodeId, 'failed', { error: error.message || (VS_LOCALE === 'fr' ? 'La comparaison a échoué.' : 'Comparison failed.') });
            return null;
        } finally {
            if (ownsSession) finishRunSession(session);
        }
    }, [addRunLog, capabilities, createRunSession, finishRunSession, getFlowEdges, getFlowNodes, imageAdapter, imageAdapters, resolveLiveProjectContextPrompt, setNodeStatus, updateFlowNodes]);

    const selectBatchVariant = useCallback((nodeId, index, resource) => {
        const edges = getFlowEdges();
        updateFlowNodes((current) => {
            const withSelection = current.map((n) => n.id === nodeId
                ? { ...n, data: { ...n.data, selectedIndex: index } }
                : n);
            return applyMediaResult(withSelection, edges, nodeId, 'image', resource, {});
        });
    }, [getFlowEdges, updateFlowNodes]);

    const selectCompareWinner = useCallback((nodeId, index, resource) => {
        const edges = getFlowEdges();
        updateFlowNodes((current) => {
            const withSelection = current.map((n) => n.id === nodeId
                ? { ...n, data: { ...n.data, selectedIndex: index } }
                : n);
            return applyMediaResult(withSelection, edges, nodeId, 'image', resource, {});
        });
    }, [getFlowEdges, updateFlowNodes]);

    const runFlow = useCallback(async () => {
        if (!canEditActiveProject) {
            return;
        }

        const flow = getFlowSnapshot();
        const nextValidation = validateFlow(flow.nodes, flow.edges, validationModelContext);

        if (activeRunRef.current) {
            toast.error(VS_LOCALE === 'fr' ? 'Une génération est déjà en cours.' : 'A generation is already running.');
            return;
        }

        refreshFlowMeta(flow.nodes, flow.edges);

        if (!nextValidation.isValid) {
            toast.error(VS_LOCALE === 'fr' ? 'Corrigez le flux avant de le lancer.' : 'Fix the flow before running it.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Lancement du flux bloqué par la validation.' : 'Flow run blocked by validation.', {
                issues: nextValidation.issues.length,
                issueTypes: [...new Set(nextValidation.issues.map((issue) => issue.type))],
                firstIssues: nextValidation.issues.slice(0, 5).map(createValidationIssueLogItem),
            });
            return;
        }

        const executableNodes = getExecutableNodes(flow.nodes, flow.edges);

        if (executableNodes.length === 0) {
            toast.error(VS_LOCALE === 'fr' ? 'Ajoutez d’abord un nœud de génération image, vidéo ou audio.' : 'Add an image, video, or audio generation node first.');
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Lancement du flux bloqué : aucun nœud exécutable.' : 'Flow run blocked: no executable node.');
            return;
        }

        const session = createRunSession(VS_LOCALE === 'fr' ? 'Lancement du flux' : 'Flow run', 'flow');

        if (!session) {
            return;
        }

        const executableNodeIds = new Set(executableNodes.map((node) => node.id));

        updateFlowNodes((current) => current.map((node) => (
            executableNodeIds.has(node.id)
                ? {
                    ...node,
                    data: {
                        ...node.data,
                        error: null,
                        progress: null,
                        status: 'queued',
                    },
                }
                : node
        )));

        try {
            const waves = buildExecutionWaves(executableNodes, flow.nodes, flow.edges);
            setFlowProgress({
                sessionId: session.id, wave: 0, waves: waves.length,
                statuses: Object.fromEntries(executableNodes.map((node) => [node.id, 'queued'])),
            });
            const reportProgress = (patch) => setFlowProgress((current) => (
                updateRunProgress(current, session.id, patch)
            ));

            addRunLog('info', VS_LOCALE === 'fr' ? 'Flux lancé.' : 'Flow run started.', {
                executableNodes: executableNodes.length,
                waves: waves.length,
                parallel: waves.some((w) => w.length > 1),
            });

            for (let waveIdx = 0; waveIdx < waves.length; waveIdx++) {
                throwIfRunCancelled(session);

                const wave = waves[waveIdx];
                reportProgress({ wave: waveIdx + 1 });

                if (wave.length > 1) {
                    addRunLog('info', VS_LOCALE === 'fr' ? `Exécution de ${wave.length} nœuds en parallèle.` : `Running ${wave.length} nodes in parallel.`, {
                        nodes: wave.map((n) => n.data?.title || n.id),
                    });
                }

                const runNode = async (node) => {
                    const nodeRole = getNodeRole(node);
                    if (nodeRole === 'batchVariants') return runBatch(node.id, { session });
                    if (nodeRole === 'modelCompare') return runComparison(node.id, { session });
                    if (IMAGE_PRODUCER_ROLES.includes(nodeRole)) return runImage(node.id, { session });
                    if (nodeRole === 'videoGeneration') return runVideo(node.id, { session });
                    if (AUDIO_ROLES.includes(nodeRole)) return runAudio(node.id, { session });
                    return null;
                };

                const results = await Promise.all(wave.map(async (node) => {
                    reportProgress({ nodeId: node.id, status: 'running' });
                    try {
                        const result = await runNode(node);
                        if (!isRunSessionCancelled(session)) {
                            reportProgress({ nodeId: node.id, status: result == null ? 'failed' : 'completed' });
                        }
                        return result;
                    } catch (error) {
                        if (!isRunSessionCancelled(session)) {
                            reportProgress({ nodeId: node.id, status: 'failed' });
                        }
                        throw error;
                    }
                }));

                if (isRunSessionCancelled(session)) {
                    addRunLog('warning', VS_LOCALE === 'fr' ? 'Lancement du flux annulé.' : 'Flow run cancelled.', {
                        executableNodes: executableNodes.length,
                    });
                    return;
                }

                const failedIndex = results.findIndex((r) => r === null);
                if (failedIndex !== -1) {
                    addRunLog('warning', VS_LOCALE === 'fr' ? 'Flux arrêté après l’échec d’un nœud.' : 'Flow run stopped after node failure.', {
                        node: wave[failedIndex].data?.title || wave[failedIndex].id,
                    });
                    return;
                }

                if (waveIdx < waves.length - 1) {
                    await wait(80, session.controller.signal);
                }
            }

            addRunLog('success', VS_LOCALE === 'fr' ? 'Flux terminé.' : 'Flow run finished.', {
                executableNodes: executableNodes.length,
                waves: waves.length,
            });
        } catch (error) {
            if (isAbortError(error) || isRunSessionCancelled(session)) {
                addRunLog('warning', VS_LOCALE === 'fr' ? 'Lancement du flux annulé.' : 'Flow run cancelled.', {
                    executableNodes: executableNodes.length,
                });
                return;
            }

            addRunLog('error', VS_LOCALE === 'fr' ? 'Lancement du flux échoué.' : 'Flow run failed.', {
                error: error.message || (VS_LOCALE === 'fr' ? 'Erreur inconnue' : 'Unknown error'),
            });
        } finally {
            // Un nœud encore « en file » après l'arrêt du flux n'attend plus rien.
            if (activeRunRef.current?.id === session.id) updateFlowNodes((current) => current.map((node) => (
                executableNodeIds.has(node.id) && node.data?.status === 'queued'
                    ? { ...node, data: { ...node.data, status: 'idle', progress: null } }
                    : node
            )));
            finishRunSession(session);
        }
    }, [addRunLog, canEditActiveProject, createRunSession, finishRunSession, getFlowSnapshot, refreshFlowMeta, runAudio, runBatch, runComparison, runImage, runVideo, updateFlowNodes, validationModelContext]);

    const rerunOutputSource = useCallback(async (outputNodeId, kind) => {
        const nodes = getFlowNodes();
        const edges = getFlowEdges();
        const outputNode = nodes.find((node) => node.id === outputNodeId);
        const sourceNode = resolveOutputSourceNode(nodes, edges, outputNode, kind);

        if (!sourceNode) {
            toast.error(VS_LOCALE === 'fr'
                ? `Connectez d’abord un nœud de génération ${kind === 'video' ? 'vidéo' : kind === 'audio' ? 'audio' : 'image'}.`
                : (VS_LOCALE === 'fr' ? `Connectez d’abord un nœud de génération ${kind === 'video' ? 'vidéo' : kind}.` : `Connect a ${kind} generation node first.`));
            addRunLog('warning', VS_LOCALE === 'fr' ? 'Relance de la sortie bloquée : nœud source manquant.' : 'Output rerun blocked: missing source node.', {
                kind,
                output: outputNode?.data?.title || outputNodeId,
            });
            return;
        }

        addRunLog('info', VS_LOCALE === 'fr' ? 'Relance de la source de sortie démarrée.' : 'Output source rerun started.', {
            kind,
            node: sourceNode.data?.title || sourceNode.id,
        });

        const sourceRole = getNodeRole(sourceNode);

        if (kind === 'video') {
            await runVideo(sourceNode.id);
            return;
        }

        if (kind === 'audio') {
            await runAudio(sourceNode.id);
            return;
        }

        if (kind === 'image' && sourceRole === 'imageInput') {
            updateFlowNodes((current) => syncStaticImageInputOutputs(current, edges, sourceNode.id));
            addRunLog('info', VS_LOCALE === 'fr' ? 'Sortie image statique actualisée.' : 'Static image output refreshed.', {
                node: sourceNode.data?.title || sourceNode.id,
            });
            toast.success(VS_LOCALE === 'fr' ? 'Sortie image statique actualisée.' : 'Static image output refreshed.');
            return;
        }

        if (sourceRole === 'batchVariants') {
            await runBatch(sourceNode.id);
            return;
        }

        if (sourceRole === 'modelCompare') {
            await runComparison(sourceNode.id);
            return;
        }

        await runImage(sourceNode.id);
    }, [addRunLog, getFlowEdges, getFlowNodes, runAudio, runBatch, runComparison, runImage, runVideo, updateFlowNodes]);

    const syncCanvasCamera = useCallback((instance, fallbackViewport = defaultViewport, delay = 0) => {
        if (!instance) {
            return;
        }

        const sync = () => {
            syncMiniMapSnapshot({
                nodes: instance.getNodes?.() || [],
                edges: instance.getEdges?.() || [],
                viewport: instance.getViewport?.() || fallbackViewport,
            });
            persistFlow();
        };

        if (delay > 0) {
            window.setTimeout(sync, delay);
            return;
        }

        window.requestAnimationFrame(sync);
    }, [defaultViewport, persistFlow, syncMiniMapSnapshot]);

    const zoomCanvas = useCallback((direction) => {
        const instance = flowInstance || flowInstanceRef.current;

        if (!instance) {
            return;
        }

        const viewport = instance.getViewport?.() || defaultViewport;
        const zoom = Math.max(FLOW_MIN_ZOOM, Math.min(FLOW_MAX_ZOOM, viewport.zoom * (direction > 0 ? 1.2 : 0.84)));

        if (typeof instance.setViewport === 'function') {
            instance.setViewport({ ...viewport, zoom }, { duration: 160 });
            syncCanvasCamera(instance, { ...viewport, zoom }, 180);
            return;
        }

        if (direction > 0 && typeof instance.zoomIn === 'function') {
            instance.zoomIn({ duration: 160 });
            syncCanvasCamera(instance, defaultViewport, 180);
            return;
        }

        if (direction < 0 && typeof instance.zoomOut === 'function') {
            instance.zoomOut({ duration: 160 });
            syncCanvasCamera(instance, defaultViewport, 180);
        }
    }, [defaultViewport, flowInstance, syncCanvasCamera]);

    const fitCanvas = useCallback(() => {
        const instance = flowInstance || flowInstanceRef.current;

        if (!instance) {
            return;
        }

        const nodes = instance.getNodes?.() || [];

        if (!nodes.length) {
            instance.setViewport?.(defaultViewport, { duration: 200 });
            syncCanvasCamera(instance, defaultViewport, 220);
            return;
        }

        if (typeof instance.fitView === 'function') {
            instance.fitView({ duration: 200, padding: 0.18 });
            syncCanvasCamera(instance, defaultViewport, 220);
        }
    }, [defaultViewport, flowInstance, syncCanvasCamera]);

    const autoArrangeFlow = useCallback(() => {
        const instance = flowInstance || flowInstanceRef.current;

        if (!instance) {
            return;
        }

        const nodes = instance.getNodes();
        const edges = instance.getEdges();

        if (nodes.length === 0) {
            return;
        }

        const arrangedNodes = arrangeFlowNodes(nodes);
        const viewport = instance.getViewport?.() || defaultViewport;

        instance.setNodes(() => arrangedNodes);
        refreshFlowMeta(arrangedNodes, edges);
        syncMiniMapSnapshot({ nodes: arrangedNodes, edges, viewport });
        addRunLog('info', (VS_LOCALE === 'fr' ? 'Flux réorganisé automatiquement.' : 'Flow auto arranged.'), {
            nodes: arrangedNodes.length,
        });
        toast.success((VS_LOCALE === 'fr' ? 'Flux réorganisé.' : 'Flow arranged.'));
        window.requestAnimationFrame(() => {
            const nextFlow = {
                nodes: instance.getNodes(),
                edges: instance.getEdges(),
                selectedNodeId: getSelectedNodeIdForNodes(selectedNodeRef.current?.id, instance.getNodes()),
                viewport: instance.getViewport?.() || viewport,
            };

            saveFlow(nextFlow.nodes, nextFlow.edges, {
                models: {
                    image: imageModel,
                    video: videoModel,
                    tts: ttsModel,
                },
                projectId: projectIdRef.current,
                selectedNodeId: nextFlow.selectedNodeId,
                title: projectTitleRef.current,
                viewport: nextFlow.viewport,
            });
            setSaveState(projectIdRef.current ? 'saving' : 'saved');
            scheduleServerSave(nextFlow);
        });
    }, [addRunLog, defaultViewport, flowInstance, imageModel, refreshFlowMeta, scheduleServerSave, syncMiniMapSnapshot, ttsModel, videoModel]);

    const resetCanvasViewport = useCallback(() => {
        const instance = flowInstance || flowInstanceRef.current;

        if (!instance) {
            return;
        }

        const nodes = instance.getNodes?.() || [];

        if (nodes.length > 0 && typeof instance.fitView === 'function') {
            instance.fitView({ duration: 220, padding: 0.22 });
            syncCanvasCamera(instance, defaultViewport, 240);
            return;
        }

        instance.setViewport?.(defaultViewport, { duration: 200 });
        syncCanvasCamera(instance, defaultViewport, 220);
    }, [defaultViewport, flowInstance, syncCanvasCamera]);

    const centerOutputNode = useCallback(() => {
        const instance = flowInstance || flowInstanceRef.current;

        if (!instance) {
            return;
        }

        const output = instance.getNodes().find((node) => getNodeRole(node) === 'finalOutput');

        if (!output) {
            fitCanvas();
            return;
        }

        if (typeof instance.setCenter === 'function') {
            const zoom = instance.getViewport?.().zoom || defaultViewport.zoom;
            instance.setCenter(output.position.x + 130, output.position.y + 90, { duration: 220, zoom });
            syncCanvasCamera(instance, defaultViewport, 240);
            return;
        }

        fitCanvas();
    }, [defaultViewport, fitCanvas, flowInstance, syncCanvasCamera]);

    const selectNodeById = useCallback((nodeId) => {
        const instance = flowInstanceRef.current;

        if (!nodeId || !instance) {
            return;
        }

        const node = instance.getNodes().find((candidate) => candidate.id === nodeId);

        if (!node) {
            return;
        }

        setSelectedNodeIds([node.id]);
        setSelectedNode(sanitizeNode(node));
        openInspectorForNodeSelection();
    }, [openInspectorForNodeSelection, setSelectedNode]);

    const openModelOptions = useCallback((kind, nodeId) => {
        selectNodeById(nodeId);
        setInspectorSettingsRequest((current) => current + 1);
    }, [selectNodeById]);

    const openEmptyCanvasPalette = useCallback((tab) => {
        setPaletteInitialTab(tab);
        setInspectorCollapsed(true);
        setPaletteCollapsed(false);
        loadServerTemplates();
    }, [loadServerTemplates]);

    const closePalettePanel = useCallback(() => {
        setPaletteCollapsed(true);
    }, []);

    const closeInspectorPanel = useCallback(() => {
        setInspectorCollapsed(true);
    }, []);

    const toggleInspectorPanel = useCallback(() => {
        setInspectorCollapsed((current) => {
            if (current) {
                setPaletteCollapsed(true);
            }

            return !current;
        });
    }, []);

    const togglePaletteFromCanvasTool = useCallback(() => {
        setPaletteCollapsed((current) => {
            const next = !current;

            if (!next) {
                setInspectorCollapsed(true);
                loadServerTemplates();
            }

            return next;
        });
    }, [loadServerTemplates]);

    const contextValue = useMemo(() => ({
        activeRun,
        animateNodeToVideo,
        capabilities,
        clearNodeOutput,
        clearOutputResult,
        currentUser,
        deleteNode,
        duplicateNode,
        imageAdapter,
        imageAdapters,
        imageModel,
        openMediaPreview,
        openModelPicker,
        openModelOptions,
        resetNode,
        runAudio,
        runBatch,
        runComparison,
        runImage,
        runVideo,
        rerunOutputSource,
        saveOutputToLibrary,
        selectBatchVariant,
        selectCompareWinner,
        setImageModel,
        setTtsModel,
        setVideoModel,
        toggleModelPin,
        ttsAdapter,
        ttsAdapters,
        ttsModel,
        updateNodeData,
        validation,
        videoAdapter,
        videoAdapters,
        videoModel,
    }), [
        activeRun,
        animateNodeToVideo,
        capabilities,
        clearNodeOutput,
        clearOutputResult,
        currentUser,
        deleteNode,
        duplicateNode,
        imageAdapter,
        imageAdapters,
        imageModel,
        openMediaPreview,
        openModelPicker,
        openModelOptions,
        resetNode,
        rerunOutputSource,
        runAudio,
        runBatch,
        runComparison,
        runImage,
        runVideo,
        saveOutputToLibrary,
        selectBatchVariant,
        selectCompareWinner,
        setImageModel,
        setTtsModel,
        setVideoModel,
        toggleModelPin,
        ttsAdapter,
        ttsAdapters,
        ttsModel,
        updateNodeData,
        validation,
        videoAdapter,
        videoAdapters,
        videoModel,
    ]);
    const isCanvasLassoMode = canvasMode === CANVAS_MODES.lasso;
    const isCanvasEditMode = canvasMode === CANVAS_MODES.select;

    return (
        <VisualStudioContext.Provider value={contextValue}>
            <div className="avs" data-usage-mode={config.usageMode === 'session' ? 'session' : 'unpaced'}>
                <div className="avs-header-group">
                    {returnChatId && <a className="flex min-h-11 gap-2 items-center px-4 text-sm text-info border-b border-line-dimmed bg-info/5 hover:underline" href={`/app/chat/${returnChatId}`}><i className="ti ti-arrow-left" aria-hidden="true"></i>{VS_LOCALE === 'fr' ? 'Retour au chat' : 'Back to chat'}</a>}
                    <StudioDocumentHeader
                        activeProjectId={activeProjectId}
                        activeRun={activeRun}
                        canEdit={canEditActiveProject}
                        canMoveProject={canMoveActiveProject}
                        canPublishProject={canPublishActiveProject}
                        canShareProject={canShareActiveProject}
                        canTrashProject={canTrashActiveProject}
                        createNewProject={openNewProjectDialog}
                        deleteCurrentProject={deleteCurrentProject}
                        duplicateCurrentProject={duplicateCurrentProject}
                        exportFlowJson={exportFlowJson}
                        flowCostEstimate={flowCostEstimate}
                        linkedWorkFolder={linkedWorkFolder}
                        onImportFlowJson={triggerImportFlowJson}
                        onOpenProjectPicker={openProjectPicker}
                        onOpenWorkFolderPicker={openWorkFolderPicker}
                        onRevokeReadOnlyShare={revokeReadOnlyShare}
                        onShareReadOnly={readOnlyShareUrl ? () => copyReadOnlyShareLink() : shareCurrentProjectReadOnly}
                        onShareWorkspace={shareCurrentProjectWorkspace}
                        projectTitle={projectTitle}
                        projects={projects}
                        readOnlyShareUrl={readOnlyShareUrl}
                        resetFlow={resetFlow}
                        saveState={saveState}
                        setProjectTitle={setProjectTitle}
                        shareState={shareState}
                        workFoldersError={workFoldersError}
                        workFoldersState={workFoldersState}
                    />
                    {(incomingAsset || incomingAssetError) && (
                        <div className="flex flex-wrap gap-3 items-center px-4 py-2 text-sm border-b border-line-dimmed" role="status">
                            {incomingAsset?.object === 'image' && <img src={incomingAsset.output_file.url} alt="" className="object-cover size-10 rounded-lg" />}
                            <span className="min-w-0 truncate">{incomingAsset ? (incomingAsset.title || (VS_LOCALE === 'fr' ? 'Livrable de l’Agent' : 'Agent deliverable')) : incomingAssetError}</span>
                            {incomingAsset && <button type="button" className="button button-xs ms-auto shrink-0" disabled={!canEditActiveProject || !flowInstance} onClick={addIncomingAsset}>{VS_LOCALE === 'fr' ? 'Ajouter au canva' : 'Add to canvas'}</button>}
                        </div>
                    )}
                    {activeRun?.scope === 'flow' && flowProgress?.sessionId === activeRun.id && (
                        <FlowRunProgress progress={flowProgress} strings={S} />
                    )}
                    </div>
                <div className="avs-footer-bar">
                    <StudioCommandBar
                        activeRun={activeRun}
                        canEditProject={canEditActiveProject}
                        cancelActiveRun={cancelActiveRun}
                        canvasMode={canvasMode}
                        inspectorOpen={!inspectorCollapsed}
                        isReady={Boolean(flowInstance)}
                        onAddNode={togglePaletteFromCanvasTool}
                        onAutoArrange={autoArrangeFlow}
                        onFit={fitCanvas}
                        onSetMode={setCanvasMode}
                        onToggleInspector={toggleInspectorPanel}
                        onZoomIn={() => zoomCanvas(1)}
                        onZoomOut={() => zoomCanvas(-1)}
                        runFlow={runFlow}
                    />
                    <input
                        ref={importInputRef}
                        className="avs-file-input"
                        type="file"
                        accept="application/json,.json"
                        onChange={importFlowJsonFile}
                    />
                    <input
                        ref={importTemplatesInputRef}
                        className="avs-file-input"
                        type="file"
                        accept="application/json,.json"
                        onChange={importTemplatesJsonFile}
                    />
                </div>

                {confirmationDialog}
                {newProjectDialogOpen && (
                    <NewProjectModal
                        onClose={() => setNewProjectDialogOpen(false)}
                        onCreateBlank={() => createProjectFromStarter({ type: 'blank' })}
                        onCreateFromTemplate={(templateId) => createProjectFromStarter({ type: 'template', templateId })}
                        templates={availableTemplates}
                    />
                )}

                <div
                    className="avs-flow-shell"
                    data-ready="true"
                    data-canvas-mode={canvasMode}
                    data-inspector-open={inspectorCollapsed ? 'false' : 'true'}
                    ref={flowShellRef}
                >
                    {canEditActiveProject && <div className="avs-floating avs-floating-palette">
                        <FloatingPanelShell
                            collapsed={paletteCollapsed}
                        >
                            <NodePalette
                                initialTab={paletteInitialTab}
                                capabilities={capabilities}
                                currentUser={currentUser}
                                favoriteNodeIds={paletteFavorites.nodeIds}
                                favoriteTemplateIds={paletteFavorites.templateIds}
                                onAddNode={addNodeToCanvas}
                                onApplyTemplate={applyTemplate}
                                onClose={closePalettePanel}
                                onDeleteTemplate={deleteUserTemplate}
                                onExportTemplates={exportUserTemplatesJson}
                                onImportTemplates={triggerImportTemplatesJson}
                                onSaveTemplate={openSaveTemplateDialog}
                                onToggleNodeFavorite={toggleNodeFavorite}
                                onToggleTemplateFavorite={toggleTemplateFavorite}
                                onToggleTemplateSystem={toggleTemplateSystem}
                                onToggleTemplateVisibility={toggleTemplateVisibility}
                                templateSyncState={templateSyncState}
                                templates={availableTemplates}
                            />
                        </FloatingPanelShell>
                    </div>}

                    {canEditActiveProject && <div className="avs-floating avs-floating-inspector">
                        <FloatingPanelShell
                            collapsed={inspectorCollapsed}
                        >
                            <NodeInspector
                                flowSnapshot={miniMapSnapshot}
                                libraryImages={libraryImages}
                                libraryImagesError={libraryImagesError}
                                libraryImagesState={libraryImagesState}
                                libraryVideos={libraryVideos}
                                libraryVideosError={libraryVideosError}
                                libraryVideosState={libraryVideosState}
                                logEntries={runLog}
                                node={selectedNode}
                                validation={validation}
                                onClearRunLog={clearRunLog}
                                onChangeNode={updateNodeData}
                                onClose={closeInspectorPanel}
                                onCopyRunLog={copyRunLog}
                                onDeleteNode={deleteSelectedNode}
                                onDuplicateNode={duplicateSelectedNode}
                                onPromoteRun={promoteRun}
                                onRefreshLibraryImages={() => loadLibraryImages({ force: true })}
                                onRefreshLibraryVideos={() => loadLibraryVideos({ force: true })}
                                onResetNode={resetSelectedNode}
                                onSelectIssue={(issue) => selectNodeById(issue?.nodeId)}
                                onUploadLibraryImage={uploadLibraryImage}
                                onUploadLibraryVideo={uploadLibraryVideo}
                                onUseLibraryImage={useLibraryImage}
                                onUseLibraryVideo={useLibraryVideo}
                                settingsRequest={inspectorSettingsRequest}
                                videoDefaultModel={config.videoDefaultModel}
                            />
                        </FloatingPanelShell>
                    </div>}

                    {canEditActiveProject && flowInstance && miniMapSnapshot.nodes.length === 0
                        && paletteCollapsed && inspectorCollapsed && (
                        // The V5 empty state (sections/empty.twig), with the
                        // two ways to start below it.
                        <div className="avs-canvas-empty">
                            <section className="flex flex-col gap-8 items-center px-4 text-center pointer-events-auto" aria-labelledby="avs-empty-title">
                                <div className="flex relative justify-center text-content-dimmed">
                                    <i className="absolute flex items-center justify-center size-16 -mx-8 -mt-6 text-3xl outline-4 top-1/2 left-1/2 ti ti-help-square-rounded-filled bg-line-dimmed rounded-3xl outline-main rotate-[-15deg] -translate-y-14 -translate-x-5 opacity-50 scale-110 border border-line"></i>
                                    <i className="absolute flex items-center justify-center size-16 -mx-8 -mt-8 text-3xl outline-4 top-1/2 left-1/2 ti ti-square-rounded-plus-filled bg-line-dimmed rounded-3xl outline-main rotate-[20deg] -translate-y-8 translate-x-6 opacity-75 scale-105 border border-line"></i>
                                    <i className="flex relative justify-center items-center text-3xl rounded-3xl border size-16 outline-4 ti ti-affiliate bg-line-dimmed outline-main border-line"></i>
                                </div>

                                <div className="flex flex-col gap-1 items-center">
                                    <h2 id="avs-empty-title">{S.emptyCanvasTitle}</h2>
                                    <p className="max-w-sm text-sm text-content-dimmed">{S.emptyCanvasHelp}</p>
                                </div>

                                <div className="flex flex-wrap gap-2 justify-center">
                                    <button type="button" className="button" onClick={() => openEmptyCanvasPalette('templates')}>
                                        {S.emptyCanvasTemplates}
                                    </button>
                                    <button type="button" className="button button-outline" onClick={() => openEmptyCanvasPalette('nodes')}>
                                        {S.emptyCanvasAddNode}
                                    </button>
                                </div>
                            </section>
                        </div>
                    )}

                    <ReactFlow
                        proOptions={REACT_FLOW_PRO_OPTIONS}
                        defaultNodes={restored.nodes}
                        defaultEdges={restored.edges}
                        nodeTypes={nodeTypes}
                        onInit={onInit}
                        onNodesChange={(changes) => persistFlow(changes.some((change) => (
                            ['add', 'remove', 'position'].includes(change.type)
                        )))}
                        onEdgesChange={(changes) => persistFlow(changes.some((change) => (
                            ['add', 'remove', 'replace'].includes(change.type)
                        )))}
                        onMove={handleCanvasMove}
                        onMoveEnd={handleCanvasMoveEnd}
                        onConnect={onConnect}
                        onNodeClick={onNodeClick}
                        onPaneClick={onPaneClick}
                        onSelectionChange={onSelectionChange}
                        onDragOver={onDragOver}
                        onDrop={onDrop}
                        isValidConnection={isValidConnection}
                        defaultViewport={defaultViewport}
                        minZoom={FLOW_MIN_ZOOM}
                        maxZoom={FLOW_MAX_ZOOM}
                        elementsSelectable={canEditActiveProject}
                        nodesConnectable={canEditActiveProject && isCanvasEditMode}
                        nodesDraggable={canEditActiveProject && isCanvasEditMode}
                        panOnDrag={isCanvasLassoMode ? [1, 2] : true}
                        selectionOnDrag={isCanvasLassoMode}
                        selectionMode={SelectionMode.Partial}
                        deleteKeyCode={null}
                        selectionKeyCode="Shift"
                        multiSelectionKeyCode={['Shift', 'Control', 'Meta']}
                        panActivationKeyCode="Space"
                        defaultEdgeOptions={defaultEdgeOptions}
                        onlyRenderVisibleElements
                        fitView={false}
                    >
                        {showGrid && <Background gap={28} size={1} />}
                    </ReactFlow>
                </div>

                {previewMedia && (
                    <Suspense fallback={null}>
                        <MediaPreviewModal
                            media={previewMedia}
                            onClose={closeMediaPreview}
                            onCopy={copyMediaUrl}
                            onSave={saveOutputToLibrary}
                        />
                    </Suspense>
                )}

                {templateDialogOpen && (
                    <SaveTemplateModal
                        draft={templateDraft}
                        onChangeDraft={setTemplateDraft}
                        onClose={() => setTemplateDialogOpen(false)}
                        onSave={saveCurrentAsTemplate}
                    />
                )}

                <VisualStudioModelPickerModal
                    activeModel={modelPickerActiveModel}
                    adapters={modelPickerAdapters}
                    kind={modelPickerKind}
                    nodeRole={modelPickerNodeRole}
                    onSelect={selectModelFromPicker}
                    onTogglePin={toggleModelPin}
                />

                <VisualStudioProjectPickerModal
                    activeProjectId={activeProjectId}
                    activeProjectTitle={projectTitle}
                    projects={projects}
                    onSelect={switchProject}
                />

                <VisualStudioWorkFolderPickerModal
                    activeFolderId={linkedWorkFolderId}
                    linkedWorkFolder={linkedWorkFolder}
                    state={workFoldersState}
                    workFolders={workFolders}
                    onSelect={updateProjectWorkFolder}
                />
            </div>
        </VisualStudioContext.Provider>
    );
}

// Like the V5 right panel, a pane stays open until its close button or its
// toggle closes it.
function FloatingPanelShell({ children, collapsed }) {
    if (collapsed) {
        return null;
    }

    return <div className="avs-panel-shell">{children}</div>;
}

function AdnMenu({ children, disabled = false, icon, label, placement = 'bottom', title }) {
    const [open, setOpen] = useState(false);
    const rootRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handlePointerDown = (event) => {
            if (!rootRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };

        document.addEventListener('pointerdown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('pointerdown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [open]);

    return (
        <div className="relative avs-menu-root" ref={rootRef}>
            <button
                type="button"
                className={label
                    ? 'button button-outline button-sm'
                    : `${ICON_BUTTON}${open ? ' bg-intermediate text-content' : ''}`}
                disabled={disabled}
                onClick={() => setOpen((current) => !current)}
                aria-expanded={open ? 'true' : 'false'}
                aria-haspopup="menu"
                aria-label={title || label}
                title={label ? undefined : title}
            >
                {icon === 'spinner' ? <Spinner size={18} /> : <i className={`ti ${icon}`}></i>}
                {label && <span>{label}</span>}
                {label && <i className="ti ti-chevron-down"></i>}
            </button>
            {open && (
                <div className={`min-w-56 menu${placement === 'top' ? ' menu-tr' : ''}`} data-open role="menu" onClick={() => setOpen(false)}>
                    <ul className="flex flex-col">
                        {children}
                    </ul>
                </div>
            )}
        </div>
    );
}

function StudioDocumentHeader({
    activeProjectId,
    activeRun,
    canEdit = true,
    canMoveProject,
    canPublishProject,
    canShareProject,
    canTrashProject,
    createNewProject,
    deleteCurrentProject,
    duplicateCurrentProject,
    exportFlowJson,
    flowCostEstimate,
    linkedWorkFolder,
    onImportFlowJson,
    onOpenProjectPicker,
    onOpenWorkFolderPicker,
    onRevokeReadOnlyShare,
    onShareReadOnly,
    onShareWorkspace,
    projectTitle,
    projects,
    readOnlyShareUrl,
    resetFlow,
    saveState,
    setProjectTitle,
    shareState,
    workFoldersError,
    workFoldersState,
}) {
    const [pendingAction, setPendingAction] = useState(null);
    const isPending = Boolean(pendingAction);
    const projectPickerLabel = projectTitle
        || projects.find((project) => project.id === activeProjectId)?.title
        || S.currentProject;
    const folderPickerLabel = linkedWorkFolder ? formatWorkFolderOption(linkedWorkFolder) : S.noFolder;
    const runAction = useCallback(async (action, actionKey = 'action') => {
        if (isPending || !action) {
            return;
        }

        const trigger = document.querySelector('.avs-document-menus .avs-menu-root [aria-expanded="true"]');
        setPendingAction(actionKey);

        try {
            await Promise.resolve(action());
        } catch (error) {
            toast.error((VS_LOCALE === 'fr' ? 'Cette action n’a pas pu aboutir.' : 'This action could not be completed.'));
        } finally {
            setPendingAction(null);
            queueMicrotask(() => {
                if (document.activeElement === document.body && trigger?.isConnected) trigger.focus({ preventScroll: true });
            });
        }
    }, [isPending]);
    const saveLabel = saveState === 'saving'
        ? S.saveStateSaving
        : saveState === 'local'
            ? S.saveStateLocal
            : saveState === 'conflict'
                ? S.saveStateConflict
                : S.saveStateSaved;
    const saveIcon = saveState === 'saving'
        ? '' // drawn as <Spinner>
        : saveState === 'local'
            ? 'ti-check'
            : saveState === 'conflict'
                ? 'ti-alert-square-rounded'
                : 'ti-cloud-check';
    const menuBusyIcon = isPending ? 'spinner' : 'ti-dots';

    // The V5 head bar (snippets/head.twig): the title on the left, reading
    // as text until hovered; icon buttons, share and "…" on the right.
    return (
        <section className="flex gap-2 items-center px-4 h-head shrink-0 bg-main avs-document-header" aria-label="Canva">
            <div className="flex flex-1 gap-2 items-center min-w-0">
                <span className="text-sm autogrow-input" data-replicated-value={projectTitle}>
                    <input
                        type="text"
                        size="1"
                        className="px-2 py-1 text-sm bg-transparent rounded-lg border border-transparent transition-colors min-w-24 outline-hidden hover:border-line hover:bg-intermediate hover:text-intermediate-content focus:border-line focus:bg-transparent focus:ring-0"
                        value={projectTitle}
                        onChange={(event) => setProjectTitle(event.target.value)}
                        readOnly={!canEdit}
                        aria-label={VS_LOCALE === 'fr' ? 'Titre du canva' : 'Project title'}
                    />
                </span>

                <span className={`flex shrink-0 gap-1 items-center text-xs ${saveState === 'local' || saveState === 'conflict' ? 'text-failure' : 'text-content-dimmed'}`} data-state={saveState}>
                    {saveState === 'saving' ? <Spinner size={14} /> : <i className={`ti ${saveIcon}`}></i>}
                    <span className="max-md:hidden">{saveLabel}</span>
                </span>
            </div>

            <div className="flex gap-1 items-center ms-auto shrink-0 avs-document-menus">
                <FlowCostPill estimate={flowCostEstimate} />

                <button type="button" className={ICON_BUTTON} onClick={onOpenProjectPicker} title={`${S.switchProject} · ${projectPickerLabel}`}>
                    <i className="ti ti-layout-grid"></i>
                </button>

                <button type="button" className={ICON_BUTTON} onClick={createNewProject} title={S.newProjectTitle}>
                    <i className="ti ti-plus"></i>
                </button>

                <button
                    type="button"
                    className={linkedWorkFolder
                        ? 'flex gap-2 items-center px-2 h-8 max-w-48 text-sm rounded-lg transition-colors hover:bg-intermediate hover:text-intermediate-content disabled:opacity-50'
                        : ICON_BUTTON}
                    disabled={workFoldersState === 'loading' || !canMoveProject}
                    onClick={onOpenWorkFolderPicker}
                    title={workFoldersError || `${S.linkFolder} · ${folderPickerLabel}`}
                >
                    <i className={`ti ${linkedWorkFolder ? 'ti-folder text-xl' : 'ti-folder-off'}`}></i>
                    {linkedWorkFolder && <span className="truncate">{folderPickerLabel}</span>}
                </button>

                <AdnMenu disabled={isPending} icon="ti-share-2" title={VS_LOCALE === 'fr' ? 'Partage' : 'Share'}>
                    <HeaderMenuButton
                        icon="ti-users"
                        label={VS_LOCALE === 'fr' ? 'Accès workspace' : 'Workspace access'}
                        disabled={isPending || !activeProjectId || !canShareProject}
                        onClick={() => runAction(onShareWorkspace, 'workspace-access')}
                    />
                    <HeaderMenuButton
                        icon="ti-link"
                        label={readOnlyShareUrl ? S.copyReadOnlyLink : S.createReadOnlyLink}
                        disabled={isPending || shareState === 'saving' || !canPublishProject}
                        onClick={() => runAction(onShareReadOnly, 'share-project')}
                    />
                    {readOnlyShareUrl && (
                        <HeaderMenuButton
                            icon="ti-link-off"
                            label={S.revokeReadOnlyLink}
                            disabled={isPending || shareState === 'saving' || !canPublishProject}
                            onClick={() => runAction(onRevokeReadOnlyShare, 'revoke-share')}
                        />
                    )}
                </AdnMenu>

                <AdnMenu disabled={isPending} icon={menuBusyIcon} title={VS_LOCALE === 'fr' ? 'Projet' : 'Project'}>
                    <HeaderMenuButton icon="ti-copy" label={S.duplicateProject} disabled={isPending || Boolean(activeRun) || !canEdit} onClick={() => runAction(duplicateCurrentProject, 'duplicate-project')} />
                    <HeaderMenuButton icon="ti-download" label={S.exportFlowJson} disabled={isPending} onClick={() => runAction(exportFlowJson, 'export-flow')} />
                    <HeaderMenuButton icon="ti-upload" label={S.importFlowJson} disabled={isPending || Boolean(activeRun) || !canEdit} onClick={() => runAction(onImportFlowJson, 'import-flow')} />
                    <HeaderMenuButton icon="ti-refresh" label={S.resetCanvas} disabled={isPending || !canEdit} onClick={() => runAction(resetFlow, 'reset-canvas')} />
                    {linkedWorkFolder?.href && (
                        <HeaderMenuLink href={linkedWorkFolder.href} icon="ti-external-link" label={S.openLinkedFolder} />
                    )}
                    <HeaderMenuDivider />
                    <HeaderMenuButton icon="ti-trash" label={S.deleteProject} tone="danger" disabled={isPending || Boolean(activeRun) || !activeProjectId || !canTrashProject} onClick={() => runAction(deleteCurrentProject, 'delete-project')} />
                </AdnMenu>
            </div>
        </section>
    );
}

/** The V5 spinner.twig. */
function Spinner({ size = 24, className = '' }) {
    return (
        <svg width={size} height={size} viewBox="0 0 50 50" className={className} aria-hidden="true">
            <circle cx="25" cy="25" r="20" fill="none" stroke="currentColor" strokeWidth="4" strokeLinecap="round" strokeDasharray="31.4 94.2">
                <animateTransform attributeName="transform" type="rotate" from="0 25 25" to="360 25 25" dur="0.6s" repeatCount="indefinite" />
            </circle>
        </svg>
    );
}

function StudioCommandBar({
    activeRun,
    canEditProject,
    cancelActiveRun,
    canvasMode,
    inspectorOpen,
    isReady,
    onAddNode,
    onAutoArrange,
    onFit,
    onSetMode,
    onToggleInspector,
    onZoomIn,
    onZoomOut,
    runFlow,
}) {
    const loadingHint = VS_LOCALE === 'fr' ? 'Canva en cours de chargement' : 'Canvas is loading';
    const tools = [
        { key: 'pan', icon: 'ti-hand-stop', label: VS_LOCALE === 'fr' ? 'Main' : 'Hand', active: canvasMode === CANVAS_MODES.select, onClick: () => onSetMode(CANVAS_MODES.select), needsReady: true },
        { key: 'lasso', icon: 'ti-marquee', label: VS_LOCALE === 'fr' ? 'Sélection' : 'Select', active: canvasMode === CANVAS_MODES.lasso, onClick: () => onSetMode(CANVAS_MODES.lasso), needsReady: true },
        { key: 'add', icon: 'ti-plus', label: S.canvasToolAdd, onClick: onAddNode, hidden: !canEditProject },
        { key: 'arrange', icon: 'ti-layout-dashboard', label: VS_LOCALE === 'fr' ? 'Agencer automatiquement' : 'Auto arrange', onClick: onAutoArrange, needsReady: true, hidden: !canEditProject },
    ].filter((tool) => !tool.hidden);
    const viewActions = [
        { key: 'zoom-out', icon: 'ti-zoom-out', label: S.zoomOut, onClick: onZoomOut },
        { key: 'zoom-in', icon: 'ti-zoom-in', label: S.zoomIn, onClick: onZoomIn },
        { key: 'fit', icon: 'ti-maximize', label: VS_LOCALE === 'fr' ? 'Vue d’ensemble' : 'Overview', onClick: onFit },
    ];

    return (
        <div className="avs-command-bar" aria-label={VS_LOCALE === 'fr' ? 'Outils du canva' : 'Canvas tools'}>
            <div className="avs-command-tools tabs">
                {tools.map((tool) => {
                    const blocked = tool.needsReady && !isReady;

                    return (
                        <button
                            key={tool.key}
                            type="button"
                            className={tool.active ? 'active' : ''}
                            aria-pressed={tool.active ? 'true' : 'false'}
                            aria-label={tool.label}
                            disabled={blocked}
                            onClick={tool.onClick}
                            title={blocked ? `${tool.label} · ${loadingHint}` : tool.label}
                        >
                            <i className={`ti ${tool.icon}`}></i>
                        </button>
                    );
                })}
            </div>

            <button
                type="button"
                className={`button button-sm${activeRun ? ' button-failure' : ''}`}
                onClick={activeRun ? cancelActiveRun : runFlow}
                disabled={!activeRun && !canEditProject}
            >
                <i className={`ti ${activeRun ? 'ti-player-stop-filled' : 'ti-player-play-filled'}`}></i>
                {activeRun ? S.cancelRun : S.runFlow}
            </button>

            <div className="avs-command-view">
                {viewActions.map((action) => (
                    <button
                        key={action.key}
                        type="button"
                        className={`${ICON_BUTTON} avs-command-view-action`}
                        disabled={!isReady}
                        onClick={action.onClick}
                        title={isReady ? action.label : `${action.label} · ${loadingHint}`}
                        aria-label={action.label}
                    >
                        <i className={`ti ${action.icon}`}></i>
                    </button>
                ))}
                <div className="avs-command-view-more">
                    <AdnMenu disabled={!isReady} icon="ti-dots-vertical" placement="top" title={S.moreActions}>
                        {viewActions.map((action) => (
                            <HeaderMenuButton key={action.key} icon={action.icon} label={action.label} onClick={action.onClick} />
                        ))}
                    </AdnMenu>
                </div>
                {canEditProject && (
                    <button
                        type="button"
                        className={`button button-sm avs-inspector-button${inspectorOpen ? '' : ' button-outline'}`}
                        aria-pressed={inspectorOpen ? 'true' : 'false'}
                        onClick={onToggleInspector}
                        title={inspectorOpen ? `${S.collapsePanel} ${S.inspectorLabel}` : `${S.openPanel} ${S.inspectorLabel}`}
                    >
                        <i className="ti ti-layout-sidebar-right"></i>
                        <span>{S.inspectorLabel}</span>
                    </button>
                )}
            </div>
        </div>
    );
}

function VisualStudioProjectPickerModal({ activeProjectId, activeProjectTitle, onSelect, projects }) {
    const items = useMemo(() => {
        const mapped = projects
            .filter((project) => project?.id)
            .map((project) => {
                const metadata = normalizeProjectMetadata(project.metadata);
                const folderLabel = metadata.work_folder_name
                    ? (metadata.work_folder_parent_name
                        ? `${metadata.work_folder_parent_name} / ${metadata.work_folder_name}`
                        : metadata.work_folder_name)
                    : S.projectContextFallback;
                const updatedAt = formatContextDate(project.updated_at);

                return {
                    badge: S.projectContextBadge,
                    description: folderLabel,
                    icon: 'ti-apps',
                    meta: updatedAt,
                    title: project.title || DEFAULT_PROJECT_TITLE,
                    value: project.id,
                };
            });

        if (activeProjectId && !mapped.some((item) => item.value === activeProjectId)) {
            mapped.unshift({
                badge: S.projectContextBadge,
                description: S.projectContextFallback,
                icon: 'ti-apps',
                meta: '',
                title: activeProjectTitle || DEFAULT_PROJECT_TITLE,
                value: activeProjectId,
            });
        }

        return mapped;
    }, [activeProjectId, activeProjectTitle, projects]);

    return (
        <VisualStudioContextPickerModal
            emptyLabel={S.projectPickerEmpty}
            heading={S.projectPickerTitle}
            items={items}
            name="visual-studio-project-context"
            searchPlaceholder={S.projectPickerSearch}
            selectedValue={activeProjectId}
            onSelect={onSelect}
        />
    );
}

function VisualStudioWorkFolderPickerModal({ activeFolderId, linkedWorkFolder, onSelect, state, workFolders }) {
    const items = useMemo(() => {
        const mapped = workFolders
            .filter((folder) => folder?.id)
            .map((folder) => ({
                badge: folder.typeLabel || (VS_LOCALE === 'fr' ? 'Dossier projet' : 'Project folder'),
                description: folder.summary || '',
                icon: folder.type === 'client' ? 'ti-building' : 'ti-folder',
                meta: folder.parentName || '',
                title: folder.name || formatWorkFolderOption(folder),
                value: folder.id,
            }));

        if (linkedWorkFolder?.id && !mapped.some((item) => item.value === linkedWorkFolder.id)) {
            mapped.unshift({
                badge: linkedWorkFolder.typeLabel || (VS_LOCALE === 'fr' ? 'Dossier projet' : 'Project folder'),
                description: linkedWorkFolder.summary || '',
                icon: linkedWorkFolder.type === 'client' ? 'ti-building' : 'ti-folder',
                meta: linkedWorkFolder.parentName || '',
                title: linkedWorkFolder.name || formatWorkFolderOption(linkedWorkFolder),
                value: linkedWorkFolder.id,
            });
        }

        return mapped;
    }, [linkedWorkFolder, workFolders]);
    const pinnedItem = useMemo(() => ({
        badge: '',
        description: S.folderPickerNoneDesc,
        icon: 'ti-folder-off',
        meta: '',
        title: S.noFolder,
        value: '',
    }), []);

    return (
        <VisualStudioContextPickerModal
            emptyLabel={S.folderPickerEmpty}
            heading={S.folderPickerTitle}
            isLoading={state === 'loading'}
            items={items}
            name="visual-studio-work-folder-context"
            pinnedItem={pinnedItem}
            searchPlaceholder={S.folderPickerSearch}
            selectedValue={activeFolderId || ''}
            onSelect={onSelect}
        />
    );
}

function VisualStudioContextPickerModal({
    emptyLabel,
    heading,
    isLoading = false,
    items,
    name,
    onSelect,
    pinnedItem = null,
    searchPlaceholder,
    selectedValue,
}) {
    const [query, setQuery] = useState('');
    const filteredItems = useMemo(() => {
        const needle = query.trim().toLocaleLowerCase();

        if (!needle) {
            return items;
        }

        return items.filter((item) => matchesContextPickerItem(item, needle));
    }, [items, query]);
    const chooseItem = useCallback((value) => {
        onSelect?.(value);
        setQuery('');
        window.modal?.close();
    }, [onSelect]);

    useEffect(() => {
        if (typeof document === 'undefined') {
            return undefined;
        }

        const modal = document.querySelector(`modal-element[name="${name}"]`);

        if (!modal || typeof MutationObserver === 'undefined') {
            return undefined;
        }

        const observer = new MutationObserver(() => {
            if (modal.classList.contains('open')) {
                setQuery('');
            }
        });

        observer.observe(modal, { attributeFilter: ['class'], attributes: true });

        return () => observer.disconnect();
    }, [name]);

    return (
        <modal-element name={name}>
            <div className="flex flex-col gap-8 modal" role="dialog" aria-modal="true" aria-label={heading}>
                <div className="flex justify-between items-center">
                    <h2 className="text-xl">{heading}</h2>
                    <ModalClose />
                </div>

                <div className="flex flex-col gap-2">
                    <input
                        type="text"
                        className="mt-2 input"
                        autoComplete="off"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={searchPlaceholder}
                        aria-label={searchPlaceholder}
                    />

                <div className="flex flex-col gap-1 scroll-area" role="listbox">
                    {pinnedItem && (
                        <ContextPickerOption
                            item={pinnedItem}
                            selected={String(selectedValue || '') === String(pinnedItem.value || '')}
                            onSelect={chooseItem}
                        />
                    )}

                    {isLoading && filteredItems.length === 0 && [0, 1, 2].map((index) => (
                        <div className="h-16 rounded-2xl loading" key={index} aria-hidden="true"></div>
                    ))}

                    {!isLoading && filteredItems.length === 0 && (
                        <p className="py-4 text-sm text-content-dimmed">{emptyLabel}</p>
                    )}

                    {filteredItems.map((item) => (
                        <ContextPickerOption
                            item={item}
                            key={`${item.value}-${item.title}`}
                            selected={String(selectedValue || '') === String(item.value || '')}
                            onSelect={chooseItem}
                        />
                    ))}
                </div>
                </div>
            </div>
        </modal-element>
    );
}

// A row of the V5 selectable boxes (`.box`, `.box-selected`).
function ContextPickerOption({ item, onSelect, selected }) {
    return (
        <button
            type="button"
            className={`flex gap-3 items-center w-full box text-start${selected ? ' box-selected' : ''}`}
            onClick={() => onSelect(item.value)}
            role="option"
            aria-selected={selected ? 'true' : 'false'}
        >
            <span className="tool-icon size-8 shrink-0">
                <i className={`ti ${item.icon} text-base`}></i>
            </span>

            <span className="flex flex-col gap-1 min-w-0 grow">
                <span className="text-sm font-semibold truncate">{item.title}</span>
                {(item.badge || item.meta) && (
                    <span className="flex flex-wrap gap-2 items-center text-xs text-content-dimmed">
                        {item.badge && <span className="badge">{item.badge}</span>}
                        {item.meta && <span>{item.meta}</span>}
                    </span>
                )}
                {item.description && <span className="text-xs text-content-dimmed line-clamp-2">{item.description}</span>}
            </span>

            {selected && <i className="ti ti-check text-success"></i>}
        </button>
    );
}

function HeaderMenuButton({ disabled = false, icon, label, onClick, tone = 'default' }) {
    return (
        <li role="none">
            <button
                type="button"
                className={`menu-item disabled:opacity-50 disabled:cursor-not-allowed${tone === 'danger' ? ' text-failure' : ''}`}
                role="menuitem"
                disabled={disabled}
                onClick={onClick}
            >
                <i className={`ti ${icon}`}></i>
                <span>{label}</span>
            </button>
        </li>
    );
}

function HeaderMenuLink({ href, icon, label }) {
    return (
        <li role="none">
            <a className="menu-item" role="menuitem" href={href}>
                <i className={`ti ${icon}`}></i>
                <span>{label}</span>
            </a>
        </li>
    );
}

function HeaderMenuDivider() {
    return <li className="my-1 h-px bg-line-dimmed" role="separator" aria-hidden="true"></li>;
}

function FlowCostPill({ estimate }) {
    if (!estimate?.executableCount) {
        return null;
    }

    const state = estimate.unavailableCount > 0
        ? 'warning'
        : estimate.total > 0
            ? 'ready'
            : 'unknown';
    const label = estimate.unavailableCount > 0
        ? formatUnavailableModelCount(estimate.unavailableCount)
        : estimate.total > 0
            ? `Est. ${formatCredits(estimate.total)}`
            : S.costUnavailable;

    return (
        <span className={`badge avs-usage-cost max-md:hidden${state === 'warning' ? ' badge-alert' : ''}`} title={S.minimumCreditsRequired}>
            <i className="ti ti-coins"></i>
            {label}
        </span>
    );
}

// V5 keeps the browser's select, dressed as `.input`. `nodrag` stops
// React Flow from dragging a node when the select inside it is used.
function AvataSelect({ ariaLabel, className = '', disabled = false, onChange, options = [], title, value }) {
    const current = options.find((option) => String(option.value) === String(value))
        || options.find((option) => option.selected)
        || options[0];

    return (
        <select
            className={`input nodrag ${className}`.trim()}
            aria-label={ariaLabel}
            title={title}
            disabled={disabled}
            value={current ? String(current.value) : ''}
            onChange={(event) => {
                const option = options.find((candidate) => String(candidate.value) === event.target.value);
                onChange?.(option ? option.value : event.target.value);
            }}
        >
            {options.map((option) => (
                <option key={String(option.value)} value={String(option.value)} disabled={Boolean(option.disabled)}>
                    {option.label}
                </option>
            ))}
        </select>
    );
}

function NodeCostBadge({ actualCost = 0, estimate }) {
    if (!estimate) {
        return null;
    }

    const normalizedActualCost = Number(actualCost || 0);
    const state = normalizedActualCost > 0
        ? 'actual'
        : !estimate.available
        ? 'warning'
        : estimate.cost > 0
            ? 'ready'
            : 'unknown';
    const label = normalizedActualCost > 0
        ? formatCredits(normalizedActualCost)
        : formatCostEstimateLabel(estimate);

    return (
        <div className="avs-node-cost avs-usage-cost" data-state={state} title={normalizedActualCost > 0 ? `${S.actualPrefix} ${label}` : S.minimumCreditsRequired}>
            <i className="ti ti-coins"></i>
            <span>{label}</span>
        </div>
    );
}

function InspectorCostSummary({ actualCost = 0, estimate }) {
    if (!estimate) {
        return null;
    }

    const normalizedActualCost = Number(actualCost || 0);
    const state = normalizedActualCost > 0
        ? 'actual'
        : !estimate.available
            ? 'warning'
            : estimate.cost > 0
                ? 'ready'
                : 'unknown';
    const label = normalizedActualCost > 0
        ? `${S.actualPrefix} ${formatCredits(normalizedActualCost)}`
        : formatCostEstimateLabel(estimate);

    return (
        <div className="flex flex-col gap-1 box bg-line-super-dimmed avs-usage-cost">
            <div className="flex gap-1 items-center text-xs truncate text-content-dimmed">
                <i className="ti ti-coins text-content"></i>
                {__('Credits')}
            </div>
            <span className={`text-xl font-bold${state === 'warning' ? ' text-failure' : state === 'actual' ? ' text-success' : ''}`}>{label}</span>
            <span className="text-xs truncate text-content-dimmed">{estimate.modelName || S.noNodeSelected}</span>
        </div>
    );
}

function TemplateTileThumb({ template, large = false }) {
    return (
        <span className={`tool-icon shrink-0 ${large ? 'size-10' : 'size-8'}`}>
            <i className={`ti ${template.system ? 'ti-template' : 'ti-bookmark'} ${large ? 'text-xl' : 'text-base'}`}></i>
        </span>
    );
}

function TemplateOriginBadge({ template }) {
    return (
        <span className="self-start badge">
            {template.system ? VS_PRODUCT : (VS_LOCALE === 'fr' ? 'Équipe' : 'Team')}
        </span>
    );
}

function TemplatePreviewCard({ template, onConfirm, onCancel }) {
    const previewNodes = useMemo(() => {
        const flow = typeof template.createFlow === 'function' ? template.createFlow() : template;
        return flow.nodes || [];
    }, [template]);

    const roleCounts = useMemo(() => {
        const counts = {};
        for (const node of previewNodes) {
            const role = node.data?.role || '';
            if (role) counts[role] = (counts[role] || 0) + 1;
        }
        return counts;
    }, [previewNodes]);

    const nodeCount = template.nodeCount || previewNodes.length;
    const edgeCount = template.edgeCount || (typeof template.createFlow === 'function'
        ? (template.createFlow().edges || []).length
        : (template.edges || []).length);

    return (
        <div className="flex flex-col gap-4 box">
            <div className="flex gap-3 items-start">
                <TemplateTileThumb template={template} large />
                <div className="flex flex-col gap-1 items-start min-w-0">
                    <span className="font-semibold">{template.title}</span>
                    <TemplateOriginBadge template={template} />
                </div>
            </div>

            {template.description && (
                <p className="text-sm text-content-dimmed">{template.description}</p>
            )}

            <div className="flex flex-wrap gap-1">
                <span className="badge badge-outline">{nodeCount} {S.previewNodeCount}</span>
                <span className="badge badge-outline">{edgeCount} {S.previewEdgeCount}</span>
                {template.category && template.category !== 'custom' && (
                    <span className="badge badge-outline">{formatTemplateCategory(template.category)}</span>
                )}
            </div>

            {Object.keys(roleCounts).length > 0 && (
                <div className="flex flex-wrap gap-1">
                    {Object.entries(roleCounts).map(([role, count]) => (
                        <span key={role} className="badge">
                            <i className={`ti ${ROLE_ICON_MAP[role] || 'ti-square'}`}></i>
                            {count > 1
                                ? `${S.roleLabels?.[role] || role} ×${count}`
                                : S.roleLabels?.[role] || role}
                        </span>
                    ))}
                </div>
            )}

            <div className="flex gap-2 items-center">
                <button type="button" className="grow button button-outline button-sm" onClick={onCancel}>
                    {S.previewTemplateBack}
                </button>
                <button type="button" className="grow button button-sm" onClick={onConfirm}>
                    <i className="ti ti-layout-grid-add"></i>
                    {S.loadTemplate}
                </button>
            </div>
        </div>
    );
}

function NodePalette({
    initialTab = 'nodes',
    capabilities,
    currentUser,
    favoriteNodeIds = [],
    favoriteTemplateIds = [],
    onAddNode,
    onApplyTemplate,
    onClose,
    onDeleteTemplate,
    onExportTemplates,
    onImportTemplates,
    onSaveTemplate,
    onToggleNodeFavorite,
    onToggleTemplateFavorite,
    onToggleTemplateSystem,
    onToggleTemplateVisibility,
    templateSyncState,
    templates,
}) {
    const [activeTab, setActiveTab] = useState(initialTab);
    const [paletteQuery, setPaletteQuery] = useState('');
    const [templateCategory, setTemplateCategory] = useState('all');
    const [templateSource, setTemplateSource] = useState('all');
    const [pendingTemplateId, setPendingTemplateId] = useState(null);
    const pendingTemplate = pendingTemplateId ? templates.find((t) => t.id === pendingTemplateId) || null : null;
    const favoriteNodeSet = useMemo(() => new Set(favoriteNodeIds), [favoriteNodeIds]);
    const favoriteTemplateSet = useMemo(() => new Set(favoriteTemplateIds), [favoriteTemplateIds]);
    const availableNodeCatalog = useMemo(
        () => filterNodeCatalogForCapabilities(nodeCatalog(), capabilities),
        [capabilities]
    );
    const templateCategoryOptions = useMemo(() => createTemplateCategoryOptions(templates), [templates]);
    const filteredTemplates = useMemo(
        () => filterTemplates(templates, paletteQuery, templateCategory, templateSource, favoriteTemplateSet),
        [favoriteTemplateSet, paletteQuery, templateCategory, templateSource, templates]
    );
    const filteredFavoriteNodes = useMemo(
        () => filterNodeItems(
            availableNodeCatalog.flatMap((group) => group.items).filter((item) => favoriteNodeSet.has(item.id)),
            paletteQuery
        ),
        [availableNodeCatalog, favoriteNodeSet, paletteQuery]
    );
    const nodeSections = useMemo(() => {
        const sections = availableNodeCatalog
            .map((group) => ({
                id: group.group,
                label: getPaletteNodeGroupMeta(group.group).label || group.group,
                items: filterNodeItems(group.items, paletteQuery),
            }))
            .filter((section) => section.items.length > 0);

        if (filteredFavoriteNodes.length > 0) {
            sections.unshift({
                id: 'pinned',
                label: VS_LOCALE === 'fr' ? 'Épinglés' : 'Pinned',
                items: filteredFavoriteNodes,
            });
        }

        return sections;
    }, [availableNodeCatalog, filteredFavoriteNodes, paletteQuery]);
    const systemTemplates = filteredTemplates.filter((template) => template.system);
    const userTemplates = filteredTemplates.filter((template) => !template.system);
    const hasTemplateFilter = Boolean(paletteQuery.trim()) || templateCategory !== 'all' || templateSource !== 'all';
    const isTemplatesTab = activeTab === 'templates';
    const searchPlaceholder = isTemplatesTab
        ? (VS_LOCALE === 'fr' ? 'Rechercher un modèle' : 'Search a template')
        : (VS_LOCALE === 'fr' ? 'Rechercher un nœud' : 'Search a node');
    const syncLabel = templateSyncState === 'saving' || templateSyncState === 'loading'
        ? (VS_LOCALE === 'fr' ? 'Synchronisation…' : 'Syncing…')
        : null;

    const firstActionable = isTemplatesTab
        ? (filteredTemplates[0] ? { kind: 'template', id: filteredTemplates[0].id } : null)
        : (nodeSections[0]?.items[0] ? { kind: 'node', id: nodeSections[0].items[0].id } : null);

    const handlePreviewTemplate = useCallback((id) => {
        setPendingTemplateId(id);
    }, []);

    const handleConfirmTemplate = useCallback(async () => {
        if (pendingTemplateId) {
            if (await onApplyTemplate(pendingTemplateId)) setPendingTemplateId(null);
        }
    }, [onApplyTemplate, pendingTemplateId]);

    const handleCancelPreview = useCallback(() => {
        setPendingTemplateId(null);
    }, []);

    const handleSearchKeyDown = useCallback((event) => {
        if (event.key !== 'Enter' || !firstActionable) {
            return;
        }

        event.preventDefault();

        if (firstActionable.kind === 'template') {
            handlePreviewTemplate(firstActionable.id);
        } else {
            onAddNode(firstActionable.id);
        }
    }, [firstActionable, handlePreviewTemplate, onAddNode]);

    const tabs = [
        { id: 'nodes', label: VS_LOCALE === 'fr' ? 'Nœuds' : 'Nodes' },
        { id: 'templates', label: VS_LOCALE === 'fr' ? 'Modèles' : 'Templates' },
    ];

    return (
        // A side panel on the V5 Details geometry: tabs and search on top,
        // a body that scrolls on its own.
        <div className="flex flex-col h-full min-h-0 border-e border-line-dimmed bg-main w-panel max-w-full avs-palette">
            <div className="flex flex-col gap-2 px-4 pt-4 shrink-0">
                <div className="flex gap-2 items-center">
                <div className="tabs tabs-sm grow" role="tablist" aria-label={S.paletteLabel}>
                    {tabs.map((tab) => (
                        <button
                            type="button"
                            key={tab.id}
                            role="tab"
                            className={`grow${activeTab === tab.id ? ' active' : ''}`}
                            aria-selected={activeTab === tab.id ? 'true' : 'false'}
                            onClick={() => setActiveTab(tab.id)}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
                <button type="button" className={ICON_BUTTON} onClick={onClose} aria-label={VS_LOCALE === 'fr' ? 'Fermer' : 'Close'}>
                    <i className="ti ti-x"></i>
                </button>
                </div>

                <input
                    type="text"
                    className="input"
                    autoComplete="off"
                    value={paletteQuery}
                    onChange={(event) => setPaletteQuery(event.target.value)}
                    onKeyDown={handleSearchKeyDown}
                    placeholder={searchPlaceholder}
                    aria-label={searchPlaceholder}
                />
            </div>

            <div className="overflow-y-auto overscroll-contain px-4 py-4 min-h-0 grow scrollbar-hairline">
                {pendingTemplate ? (
                    <TemplatePreviewCard
                        template={pendingTemplate}
                        onConfirm={handleConfirmTemplate}
                        onCancel={handleCancelPreview}
                    />
                ) : isTemplatesTab ? (
                    <section className="flex flex-col gap-6">
                        <div className="flex gap-2 items-center">
                            <AvataSelect
                                className="min-w-0 input-sm"
                                value={templateCategory}
                                ariaLabel={S.filterByCategory}
                                onChange={setTemplateCategory}
                                options={[
                                    { label: S.allCategories, value: 'all' },
                                    ...templateCategoryOptions.map((category) => ({
                                        label: category.label,
                                        value: category.id,
                                    })),
                                ]}
                            />
                            <AvataSelect
                                className="min-w-0 input-sm"
                                value={templateSource}
                                ariaLabel={S.filterBySource}
                                onChange={setTemplateSource}
                                options={TEMPLATE_SOURCE_OPTIONS.map((source) => ({
                                    label: source.label,
                                    value: source.id,
                                }))}
                            />
                            {syncLabel && <span className="shrink-0 text-content-dimmed" role="status" aria-label={syncLabel} title={syncLabel}><Spinner size={14} /></span>}
                            <AdnMenu icon="ti-dots-vertical" title={S.moreActions}>
                                <HeaderMenuButton icon="ti-check" label={S.saveTemplate} onClick={onSaveTemplate} />
                                <HeaderMenuButton icon="ti-upload" label={S.importTemplates} onClick={onImportTemplates} />
                                <HeaderMenuButton icon="ti-download" label={S.exportTemplates} onClick={onExportTemplates} />
                            </AdnMenu>
                        </div>
                        <TemplateGroup
                            emptyLabel={hasTemplateFilter ? S.noSystemMatch : S.noSystem}
                            label={VS_PRODUCT}
                            currentUser={currentUser}
                            onApplyTemplate={handlePreviewTemplate}
                            onToggleTemplateFavorite={onToggleTemplateFavorite}
                            onToggleTemplateSystem={onToggleTemplateSystem}
                            favoriteTemplateIds={favoriteTemplateIds}
                            templates={systemTemplates}
                        />
                        <TemplateGroup
                            emptyLabel={hasTemplateFilter
                                ? S.noWorkspaceMatch
                                : (VS_LOCALE === 'fr'
                                    ? 'Aucun modèle d\'équipe. Enregistrez un canva comme modèle depuis le menu des options de cet onglet.'
                                    : 'No team templates yet. Save a canvas as a template from the options menu in this tab.')}
                            label={VS_LOCALE === 'fr' ? 'Équipe' : 'Team'}
                            currentUser={currentUser}
                            onApplyTemplate={handlePreviewTemplate}
                            onDeleteTemplate={onDeleteTemplate}
                            onToggleTemplateFavorite={onToggleTemplateFavorite}
                            onToggleTemplateSystem={onToggleTemplateSystem}
                            onToggleTemplateVisibility={onToggleTemplateVisibility}
                            favoriteTemplateIds={favoriteTemplateIds}
                            templates={userTemplates}
                        />
                    </section>
                ) : (
                    <section className="flex flex-col gap-6">
                        {nodeSections.length === 0 ? (
                            <p className="text-sm text-content-dimmed">{S.noNodeMatch}</p>
                        ) : nodeSections.map((section) => (
                            <div className="flex flex-col gap-1" key={section.id}>
                                <h3 className="px-3 text-xs font-normal text-content-dimmed">{section.label}</h3>
                                <div className="flex flex-col">
                                    {section.items.map((item) => (
                                        <NodePaletteItem
                                            key={item.id}
                                            favorite={favoriteNodeSet.has(item.id)}
                                            item={item}
                                            onAddNode={onAddNode}
                                            onToggleFavorite={onToggleNodeFavorite}
                                        />
                                    ))}
                                </div>
                            </div>
                        ))}
                    </section>
                )}
            </div>
        </div>
    );
}

/** Ce que le nœud accepte en amont et alimente en aval, d'après NODE_RULES. */
function describeNodeConnections(role) {
    if (!role) {
        return '';
    }

    const label = (value) => S.roleLabels?.[value] || value;
    const accepts = Object.keys(NODE_RULES).filter((source) => NODE_RULES[source].includes(role)).map(label);
    const feeds = (NODE_RULES[role] || []).map(label);
    const parts = [];

    if (accepts.length) {
        parts.push(`${VS_LOCALE === 'fr' ? 'Accepte' : 'Accepts'} : ${accepts.join(', ')}`);
    }

    if (feeds.length) {
        parts.push(`${VS_LOCALE === 'fr' ? 'Alimente' : 'Feeds'} : ${feeds.join(', ')}`);
    }

    return parts.join('\n');
}

function NodePaletteItem({ favorite = false, item, onAddNode, onToggleFavorite }) {
    const role = item.data?.role;
    const title = (role && S.roleLabels[role]) || item.title;
    const description = item.data?.description || item.description || '';
    const tooltip = [description, describeNodeConnections(role)].filter(Boolean).join('\n');

    return (
        <div className="relative group">
            <button
                type="button"
                className="flex gap-3 items-center py-2 pe-10 ps-3 w-full rounded-xl transition-colors text-start hover:bg-intermediate hover:text-intermediate-content"
                draggable
                title={tooltip}
                onDragStart={(event) => {
                    event.dataTransfer.setData('application/x-avatawork-node', item.id);
                    event.dataTransfer.effectAllowed = 'copy';
                }}
                onClick={() => onAddNode(item.id)}
            >
                <span className="tool-icon size-8 shrink-0">
                    <i className={`ti ${item.icon} text-base`}></i>
                </span>
                <span className="flex flex-col min-w-0">
                    <span className="text-sm truncate">{title}</span>
                    <span className="text-xs truncate text-content-dimmed">{item.description || description}</span>
                </span>
            </button>
            <button
                type="button"
                className={`ti ${favorite ? 'ti-star-filled' : 'ti-star opacity-0 group-hover:opacity-100 focus:opacity-100'} absolute top-1/2 -translate-y-1/2 end-3 text-base text-content-dimmed hover:text-content`}
                aria-pressed={favorite ? 'true' : 'false'}
                onClick={() => onToggleFavorite?.(item.id)}
                title={favorite ? (VS_LOCALE === 'fr' ? 'Retirer des nœuds favoris' : 'Remove from favorite nodes') : (VS_LOCALE === 'fr' ? 'Ajouter aux nœuds favoris' : 'Add to favorite nodes')}
            ></button>
        </div>
    );
}

function TemplateGroup({
    currentUser,
    emptyLabel = (VS_LOCALE === 'fr' ? 'Aucun modèle' : 'No templates'),
    favoriteTemplateIds = [],
    label,
    onApplyTemplate,
    onDeleteTemplate,
    onToggleTemplateFavorite,
    onToggleTemplateSystem,
    onToggleTemplateVisibility,
    templates,
}) {
    const favoriteTemplateSet = useMemo(() => new Set(favoriteTemplateIds), [favoriteTemplateIds]);

    return (
        <div className="flex flex-col gap-2">
            <h3 className="text-xs font-normal text-content-dimmed">{label}</h3>
            {templates.length === 0 ? (
                <p className="text-sm text-content-dimmed">{emptyLabel}</p>
            ) : (
                <div className="flex flex-col gap-1">
                    {templates.map((template) => {
                        const favoriteId = getTemplateFavoriteId(template);
                        const favorite = favoriteTemplateSet.has(favoriteId);
                        const canManageSystem = canManageSystemTemplate(template, currentUser);
                        const published = isTemplatePublished(template);

                        // The V5 .box card; its actions show on hover, as
                        // the pin of the models modal does.
                        return (
                            <div key={template.id} className="relative group">
                                <button
                                    type="button"
                                    className="flex gap-3 items-start w-full box text-start"
                                    title={template.description || template.title}
                                    onClick={() => onApplyTemplate(template.id)}
                                >
                                    <TemplateTileThumb template={template} />
                                    <span className="flex flex-col gap-1 min-w-0 pe-16">
                                        <span className="text-sm font-semibold line-clamp-1">{template.title}</span>
                                        {template.description && <span className="text-xs text-content-dimmed line-clamp-2">{template.description}</span>}
                                        <TemplateOriginBadge template={template} />
                                    </span>
                                </button>
                                <div className="flex absolute top-3 gap-1 items-center end-3">
                                    <button
                                        type="button"
                                        className={`${ROW_ICON_BUTTON}${favorite ? '' : ' opacity-0 group-hover:opacity-100 focus:opacity-100'}`}
                                        aria-pressed={favorite ? 'true' : 'false'}
                                        onClick={() => onToggleTemplateFavorite?.(favoriteId)}
                                        title={favorite ? (VS_LOCALE === 'fr' ? 'Retirer des modèles favoris' : 'Remove from favorite templates') : (VS_LOCALE === 'fr' ? 'Ajouter aux modèles favoris' : 'Add to favorite templates')}
                                    >
                                        <i className={`ti ${favorite ? 'ti-star-filled' : 'ti-star'}`}></i>
                                    </button>
                                    {!template.system && isTemplateEditable(template) && template.serverId && (
                                        <button
                                            type="button"
                                            className={`${ROW_ICON_BUTTON} opacity-0 group-hover:opacity-100 focus:opacity-100`}
                                            onClick={() => onToggleTemplateVisibility(template.id)}
                                            title={published ? (VS_LOCALE === 'fr' ? 'Rendre le modèle privé' : 'Make template private') : (VS_LOCALE === 'fr' ? 'Publier dans l’espace de travail' : 'Publish to workspace')}
                                        >
                                            <i className={`ti ${published ? 'ti-lock' : 'ti-world-upload'}`}></i>
                                        </button>
                                    )}
                                    {canManageSystem && (
                                        <button
                                            type="button"
                                            className={`${ROW_ICON_BUTTON} opacity-0 group-hover:opacity-100 focus:opacity-100`}
                                            onClick={() => onToggleTemplateSystem?.(template.id)}
                                            title={isTemplateSystem(template) ? (VS_LOCALE === 'fr' ? 'Ramener dans les modèles de l’équipe' : 'Move back to team templates') : (VS_LOCALE === 'fr' ? 'Promouvoir en modèle Avatawork' : 'Promote to Avatawork templates')}
                                        >
                                            <i className={`ti ${isTemplateSystem(template) ? 'ti-shield-off' : 'ti-shield-star'}`}></i>
                                        </button>
                                    )}
                                    {!template.system && isTemplateEditable(template) && (
                                        <button
                                            type="button"
                                            className={`${ROW_ICON_BUTTON} opacity-0 group-hover:opacity-100 focus:opacity-100 hover:text-failure`}
                                            onClick={() => onDeleteTemplate(template.id)}
                                            title={VS_LOCALE === 'fr' ? 'Supprimer le modèle' : 'Delete template'}
                                        >
                                            <i className="ti ti-trash"></i>
                                        </button>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

/** Échap ferme, le focus entre dans le panneau à l'ouverture et revient à l'ouvreur à la fermeture. */
function useDialogBehaviour(onClose, panelRef) {
    useEffect(() => {
        const opener = document.activeElement;
        panelRef.current?.focus?.({ preventScroll: true });

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                event.stopPropagation();
                onClose?.();
            }
        };

        document.addEventListener('keydown', onKeyDown, true);

        return () => {
            document.removeEventListener('keydown', onKeyDown, true);
            opener?.focus?.({ preventScroll: true });
        };
    }, [onClose, panelRef]);
}

function NewProjectModal({ onClose, onCreateBlank, onCreateFromTemplate, templates = [] }) {
    const visibleTemplates = useMemo(() => templates.filter(Boolean), [templates]);
    const panelRef = useRef(null);
    useDialogBehaviour(onClose, panelRef);

    const getTemplateCounts = (template) => {
        const flow = typeof template?.createFlow === 'function' ? template.createFlow() : template;

        return {
            edges: template.edgeCount || (flow?.edges || []).length,
            nodes: template.nodeCount || (flow?.nodes || []).length,
        };
    };

    return (
        <MountedModal>
            <div className="flex flex-col gap-8 modal" ref={panelRef} tabIndex={-1} role="dialog" aria-modal="true" aria-label={S.newProjectDialogTitle}>
                <div className="flex justify-between items-center">
                    <h2 className="text-xl">{S.newProjectDialogTitle}</h2>
                    <ModalClose onClick={onClose} />
                </div>

                <p className="text-content-dimmed">{S.newProjectDialogDesc}</p>

                <button type="button" className="flex gap-3 items-center w-full box text-start" onClick={onCreateBlank}>
                    <span className="tool-icon size-10 shrink-0"><i className="text-xl ti ti-square-rounded-plus"></i></span>
                    <span className="flex flex-col gap-1 min-w-0 grow">
                        <span className="text-sm font-semibold">{S.newProjectBlankTitle}</span>
                        <span className="text-xs text-content-dimmed">{S.newProjectBlankDesc}</span>
                    </span>
                    <i className="text-xl ti ti-arrow-right text-content-dimmed"></i>
                </button>

                <div className="flex flex-col gap-2">
                    <div className="flex gap-2 justify-between items-center">
                        <span className="label">{S.newProjectTemplateTitle}</span>
                        <span className="badge">{visibleTemplates.length}</span>
                    </div>
                    <p className="text-xs text-content-dimmed">{S.newProjectTemplateDesc}</p>

                    <div className="flex flex-col gap-1 scroll-area">
                        {visibleTemplates.length === 0 ? (
                            <p className="py-4 text-sm text-content-dimmed">{S.newProjectNoTemplates}</p>
                        ) : visibleTemplates.map((template) => {
                            const counts = getTemplateCounts(template);

                            return (
                                <button key={template.id} type="button" className="flex gap-3 items-start w-full box text-start" onClick={() => onCreateFromTemplate(template.id)}>
                                    <TemplateTileThumb template={template} />
                                    <span className="flex flex-col gap-1 min-w-0">
                                        <span className="text-sm font-semibold">{template.title}</span>
                                        {template.description && <span className="text-xs text-content-dimmed line-clamp-2">{template.description}</span>}
                                        <span className="text-xs text-content-dimmed">
                                            {formatTemplateCategory(template.category)}
                                            {' / '}
                                            {counts.nodes} {VS_LOCALE === 'fr' ? (counts.nodes === 1 ? 'nœud' : 'nœuds') : (counts.nodes === 1 ? 'node' : 'nodes')}
                                            {' / '}
                                            {counts.edges} {VS_LOCALE === 'fr' ? (counts.edges === 1 ? 'lien' : 'liens') : (counts.edges === 1 ? 'link' : 'links')}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>
            </div>
        </MountedModal>
    );
}

/**
 * A modal React mounts and unmounts itself: the V5 modal-element, opened
 * on mount so its fade runs. A click on the scrim bounces the card, as V5's.
 */
function MountedModal({ children }) {
    const ref = useRef(null);

    useEffect(() => {
        const frame = requestAnimationFrame(() => ref.current?.classList.add('open'));
        return () => cancelAnimationFrame(frame);
    }, []);

    return <modal-element ref={ref}>{children}</modal-element>;
}

function SaveTemplateModal({ draft, onChangeDraft, onClose, onSave }) {
    const canSave = Boolean(String(draft.title || '').trim());
    const panelRef = useRef(null);
    useDialogBehaviour(onClose, panelRef);

    return (
        <MountedModal>
            <form
                className="flex flex-col gap-8 modal"
                ref={panelRef}
                tabIndex={-1}
                role="dialog"
                aria-modal="true"
                aria-label={VS_LOCALE === 'fr' ? 'Enregistrer le modèle' : 'Save template'}
                onSubmit={(event) => {
                    event.preventDefault();

                    if (canSave) {
                        onSave(draft);
                    }
                }}
            >
                <div className="flex justify-between items-center">
                    <h2 className="text-xl">{__('Save current flow')}</h2>
                    <ModalClose onClick={onClose} />
                </div>
                <InspectorField label={VS_LOCALE === 'fr' ? 'Nom' : 'Name'}>
                    <input
                        className="input"
                        type="text"
                        maxLength={80}
                        placeholder={VS_LOCALE === 'fr' ? 'ex. Présentation produit avec retouches' : 'e.g. Product presentation with edits'}
                        value={draft.title}
                        onChange={(event) => onChangeDraft((current) => ({
                            ...current,
                            title: event.target.value,
                        }))}
                    />
                </InspectorField>
                <InspectorField label={__('Description')}>
                    <textarea
                        className="input"
                        maxLength={140}
                        rows={3}
                        placeholder={VS_LOCALE === 'fr' ? 'Expliquez quand utiliser ce modèle' : 'Describe when to use this template'}
                        value={draft.description}
                        onChange={(event) => onChangeDraft((current) => ({
                            ...current,
                            description: event.target.value,
                        }))}
                    />
                </InspectorField>
                <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                    <InspectorField label={VS_LOCALE === 'fr' ? 'Catégorie' : 'Category'}>
                        <AvataSelect
                            value={draft.category || 'custom'}
                            onChange={(nextCategory) => onChangeDraft((current) => ({
                                ...current,
                                category: nextCategory,
                            }))}
                            options={TEMPLATE_CATEGORY_OPTIONS.map((category) => ({
                                label: category.label,
                                value: category.id,
                            }))}
                        />
                    </InspectorField>
                    <InspectorField label={__('Tags')}>
                        <input
                            className="input"
                            type="text"
                            maxLength={120}
                            value={draft.tags}
                            onChange={(event) => onChangeDraft((current) => ({
                                ...current,
                                tags: event.target.value,
                            }))}
                            placeholder={VS_LOCALE === 'fr' ? 'campagne, produit' : 'campaign, product'}
                        />
                    </InspectorField>
                </div>
                <div className="flex flex-wrap gap-1">
                    <span className="badge badge-outline">{draft.nodeCount} {__('nodes')}</span>
                    <span className="badge badge-outline">{draft.edgeCount} {__('links')}</span>
                </div>
                <div className="flex gap-2 items-center">
                    <button type="button" className="grow button button-outline" onClick={onClose}>{VS_LOCALE === 'fr' ? 'Annuler' : 'Cancel'}</button>
                    <button type="submit" className="grow button" disabled={!canSave}>{__('Save template')}</button>
                </div>
            </form>
        </MountedModal>
    );
}

function NodeInspector({
    flowSnapshot,
    libraryImages,
    libraryImagesError,
    libraryImagesState,
    libraryVideos,
    libraryVideosError,
    libraryVideosState,
    logEntries,
    node,
    onChangeNode,
    onClearRunLog,
    onClose,
    onCopyRunLog,
    onDeleteNode,
    onDuplicateNode,
    onPromoteRun,
    onRefreshLibraryImages,
    onRefreshLibraryVideos,
    onResetNode,
    onSelectIssue,
    onUploadLibraryImage,
    onUploadLibraryVideo,
    onUseLibraryImage,
    onUseLibraryVideo,
    settingsRequest = 0,
    validation,
    videoDefaultModel = '',
}) {
    const {
        activeRun,
        capabilities,
        currentUser,
        imageAdapter,
        imageAdapters,
        openMediaPreview,
        openModelPicker,
        runAudio,
        runImage,
        runVideo,
        ttsAdapter,
        ttsAdapters,
        videoAdapter,
        videoAdapters,
    } = useVisualStudio();
    const [comparisonRunId, setComparisonRunId] = useState(null);
    const [activeInspectorTab, setActiveInspectorTab] = useState('config');
    const inspectorBodyRef = useRef(null);

    useEffect(() => {
        if (inspectorBodyRef.current) inspectorBodyRef.current.scrollTop = 0;
    }, [node?.id, activeInspectorTab]);
    const [commentDraft, setCommentDraft] = useState('');
    const nodeIssues = node
        ? validation.issues.filter((issue) => issue.nodeId === node.id)
        : validation.issues;
    const runs = node?.data?.runs || [];
    const nodeCostEstimate = useMemo(
        () => node
            ? createExecutableCostEstimate(
                node,
                imageAdapter,
                videoAdapter,
                ttsAdapter,
                imageAdapters,
                videoAdapters,
                ttsAdapters
            )
            : null,
        [imageAdapter, imageAdapters, node, ttsAdapter, ttsAdapters, videoAdapter, videoAdapters]
    );
    const preflightSummary = useMemo(
        () => createFlowPreflightSummary(
            flowSnapshot?.nodes || [],
            flowSnapshot?.edges || [],
            validation,
            imageAdapter,
            videoAdapter,
            ttsAdapter,
            imageAdapters,
            videoAdapters,
            ttsAdapters
        ),
        [flowSnapshot?.edges, flowSnapshot?.nodes, imageAdapter, imageAdapters, ttsAdapter, ttsAdapters, validation, videoAdapter, videoAdapters]
    );
    const nodeActualCost = getNodeActualCost(node);
    const previewRun = useCallback((run) => {
        if (!run?.url) {
            return;
        }

        openMediaPreview({
            label: `${node?.data?.title || (VS_LOCALE === 'fr' ? 'Génération' : 'Run')} ${run.kind === 'video' && VS_LOCALE === 'fr' ? 'vidéo' : run.kind || (VS_LOCALE === 'fr' ? 'sortie' : 'output')}`,
            poster: run.resource?.cover_image?.url || '',
            resource: run.resource || null,
            type: run.kind,
            url: run.url,
        });
    }, [node?.data?.title, openMediaPreview]);

    useEffect(() => {
        setComparisonRunId(null);
        setCommentDraft('');
        setActiveInspectorTab('config');
    }, [node?.id]);

    useEffect(() => {
        if (settingsRequest > 0) {
            setActiveInspectorTab('config');
        }
    }, [settingsRequest]);

    const addComment = useCallback(() => {
        const body = commentDraft.trim();

        if (!body || !node) {
            return;
        }

        onChangeNode(node.id, {
            reviewComments: [
                ...normalizeReviewComments(node.data?.reviewComments),
                createReviewComment(body, currentUser),
            ],
        });
        setCommentDraft('');
    }, [commentDraft, currentUser, node, onChangeNode]);

    const isMediaNode = node?.type === 'mediaNode';
    const mediaKind = node?.data?.kind === 'audio' ? 'audio' : node?.data?.kind === 'video' ? 'video' : 'image';
    const isRunning = node?.data?.status === 'running';
    const roleAvailable = node ? isNodeRoleAvailable(node.data?.role, capabilities) : false;
    const runDisabled = isRunning || Boolean(activeRun) || !roleAvailable;
    const runNode = () => {
        if (!node) return;
        if (mediaKind === 'audio') return runAudio(node.id);
        if (mediaKind === 'image') return runImage(node.id);
        return runVideo(node.id);
    };
    const roleLabel = node ? ROLE_LABELS[getNodeRole(node)] || S.nodeKicker : '';

    return (
        // The V5 Details pane (snippets/details.twig): 360px, a 56px head
        // with the title and a close button, a body that scrolls on its own.
        <aside className="flex flex-col h-full min-h-0 border-s border-line-dimmed bg-main w-panel max-w-full avs-inspector" data-has-node={Boolean(node)}>
            <div className="flex gap-2 justify-between items-center px-4 border-b h-head shrink-0 border-line-dimmed">
                <div className="flex flex-col min-w-0">
                    <h2 className="truncate">{node?.data?.title || S.noNodeSelected}</h2>
                    {node && roleLabel !== node.data?.title && <span className="text-xs truncate text-content-dimmed">{roleLabel}</span>}
                </div>

                <div className="flex gap-1 items-center shrink-0">
                    {node && (
                        <>
                            <button type="button" className={ICON_BUTTON} onClick={onResetNode} title={S.resetNode}>
                                <i className="ti ti-refresh"></i>
                            </button>
                            <button type="button" className={ICON_BUTTON} onClick={onDuplicateNode} title={S.duplicateNode}>
                                <i className="ti ti-copy"></i>
                            </button>
                            <button type="button" className={ICON_BUTTON} onClick={onDeleteNode} title={S.deleteNode}>
                                <i className="ti ti-trash"></i>
                            </button>
                        </>
                    )}
                    <button type="button" className={ICON_BUTTON} onClick={onClose} aria-label={VS_LOCALE === 'fr' ? 'Fermer' : 'Close'}>
                        <i className="ti ti-x"></i>
                    </button>
                </div>
            </div>

            {node && (
                <div className="px-4 pt-4 shrink-0">
                    <InspectorTabs
                        activeTab={activeInspectorTab}
                        onChange={setActiveInspectorTab}
                    />
                </div>
            )}

            <div className="overflow-y-auto overscroll-contain px-4 py-4 min-h-0 grow scrollbar-hairline" ref={inspectorBodyRef}>
                {!node ? (
                    <div className="flex flex-col gap-6" data-tab="overview">
                        <FlowPreflightPanel
                            onSelectIssue={onSelectIssue}
                            summary={preflightSummary}
                        />
                        <ValidationSummary issues={nodeIssues} onSelectIssue={onSelectIssue} />
                        <RunLogPanel
                            entries={logEntries}
                            onClear={onClearRunLog}
                            onCopy={onCopyRunLog}
                        />
                    </div>
                ) : activeInspectorTab === 'config' ? (
                    <div className="flex flex-col gap-6" data-tab="config">
                        <InspectorField label={S.titleField}>
                            <input
                                type="text"
                                value={node.data?.title || ''}
                                onChange={(event) => onChangeNode(node.id, { title: event.target.value })}
                            />
                        </InspectorField>

                        {isMediaNode && (
                            <MediaNodeSettings
                                key={node.id}
                                edges={flowSnapshot?.edges || []}
                                kind={mediaKind}
                                node={node}
                                nodes={flowSnapshot?.nodes || []}
                                onChangeNode={onChangeNode}
                                onOpenModelPicker={openModelPicker}
                                videoDefaultModel={videoDefaultModel}
                            />
                        )}

                        <NodeSpecificInspector
                            libraryImages={libraryImages}
                            libraryImagesError={libraryImagesError}
                            libraryImagesState={libraryImagesState}
                            libraryVideos={libraryVideos}
                            libraryVideosError={libraryVideosError}
                            libraryVideosState={libraryVideosState}
                            node={node}
                            onChangeNode={onChangeNode}
                            onRefreshLibraryImages={onRefreshLibraryImages}
                            onRefreshLibraryVideos={onRefreshLibraryVideos}
                            onUploadLibraryImage={onUploadLibraryImage}
                            onUploadLibraryVideo={onUploadLibraryVideo}
                            onUseLibraryImage={onUseLibraryImage}
                            onUseLibraryVideo={onUseLibraryVideo}
                        />

                        {isMediaNode && (
                            <InspectorConnectedInputs
                                edges={flowSnapshot?.edges || []}
                                node={node}
                                nodes={flowSnapshot?.nodes || []}
                                validation={validation}
                            />
                        )}

                        <ValidationSummary issues={nodeIssues} onSelectIssue={onSelectIssue} />
                    </div>
                ) : activeInspectorTab === 'result' ? (
                    <div className="flex flex-col gap-6" data-tab="result">
                        <InspectorResultPreview node={node} onPreview={openMediaPreview} onSelectOutput={(file) => {
                            const resource = { ...node.data.output, output_file: file };
                            const run = runs.find(run => run.runId === node.data.currentRunId)
                                || createRunRecord('image', resource);
                            onPromoteRun(node.id, { ...run, resource });
                        }} />
                        <InspectorCostSummary actualCost={nodeActualCost} estimate={nodeCostEstimate} />
                        <RunHistory
                            onPromoteRun={(run) => onPromoteRun(node.id, run)}
                            onCompareRun={(run) => setComparisonRunId(run?.id || null)}
                            onPreviewRun={previewRun}
                            runs={runs}
                        />
                        <RunComparison
                            nodeTitle={node.data?.title || (VS_LOCALE === 'fr' ? 'Nœud' : 'Node')}
                            onCompareRun={(run) => setComparisonRunId(run?.id || null)}
                            onPreviewRun={previewRun}
                            onPromoteRun={(run) => onPromoteRun(node.id, run)}
                            runs={runs}
                            selectedRunId={comparisonRunId}
                        />
                        <RunLogPanel
                            entries={logEntries}
                            onClear={onClearRunLog}
                            onCopy={onCopyRunLog}
                        />
                    </div>
                ) : (
                    <div className="flex flex-col gap-6" data-tab="notes">
                        <NodeReviewInspector
                            node={node}
                            onChangeNode={onChangeNode}
                        />
                    </div>
                )}
            </div>

            {node && activeInspectorTab === 'notes' && (
                <div className="flex flex-col gap-2 p-4 border-t shrink-0 border-line-dimmed">
                    <textarea
                        rows={2}
                        className="input"
                        aria-label={S.reviewAddPlaceholder}
                        value={commentDraft}
                        onChange={(event) => setCommentDraft(event.target.value)}
                        placeholder={S.reviewAddPlaceholder}
                    />
                    <button type="button" className="button w-full" onClick={addComment} disabled={!commentDraft.trim()}>
                        <i className="ti ti-message-plus"></i>
                        {S.reviewAddBtn}
                    </button>
                </div>
            )}

            {node && isMediaNode && activeInspectorTab !== 'notes' && (
                <div className="p-4 border-t shrink-0 border-line-dimmed">
                    <button type="button" className="button w-full" onClick={runNode} disabled={runDisabled}>
                        <i className="ti ti-player-play-filled"></i>
                        {node.data?.output?.output_file?.url ? S.rerun : S.generate}
                    </button>
                </div>
            )}
        </aside>
    );
}

function InspectorTabs({ activeTab, onChange }) {
    const tabs = [
        { id: 'config', icon: 'ti-adjustments-horizontal', label: VS_LOCALE === 'fr' ? 'Réglages' : 'Settings' },
        { id: 'result', icon: 'ti-photo', label: VS_LOCALE === 'fr' ? 'Résultat' : 'Result' },
        { id: 'notes', icon: 'ti-message', label: VS_LOCALE === 'fr' ? 'Notes' : 'Notes' },
    ];

    return (
        <div className="tabs tabs-sm" role="tablist" aria-label={VS_LOCALE === 'fr' ? 'Sections inspecteur' : 'Inspector sections'}>
            {tabs.map((tab) => (
                <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    className={`grow${activeTab === tab.id ? ' active' : ''}`}
                    aria-selected={activeTab === tab.id}
                    onClick={() => onChange(tab.id)}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

function InspectorResultPreview({ node, onPreview, onSelectOutput }) {
    const output = node?.data?.output;
    const outputUrl = output?.output_file?.url;

    if (!outputUrl) {
        return (
            <p className="text-sm text-content-dimmed">
                {VS_LOCALE === 'fr'
                    ? 'Aucun résultat pour l’instant. Générez ce nœud pour voir son résultat ici.'
                    : 'No result yet. Generate this node to see its result here.'}
            </p>
        );
    }

    const kind = node.data?.kind;
    const studioHref = studioResultHref(kind, output);
    const coverUrl = output?.cover_image?.url || outputUrl;
    const preview = () => onPreview({
        label: node.data?.title,
        poster: coverUrl,
        resource: output,
        type: kind === 'image' ? 'image' : 'video',
        url: outputUrl,
    });

    return (
        <div className="flex flex-col gap-4">
            <div className="flex overflow-hidden justify-center items-center rounded-2xl bg-line-dimmed">
                {kind === 'audio' ? (
                    <audio src={outputUrl} controls className="p-4 w-full" />
                ) : kind === 'image' ? (
                    <img src={outputUrl} alt="" className="object-contain max-w-full max-h-80" />
                ) : (
                    <video src={outputUrl} poster={coverUrl} controls muted className="max-w-full max-h-80" />
                )}
            </div>

            {kind === 'image' && imageOutputFiles(output).length > 1 && (
                <div className="flex flex-wrap gap-2" role="group" aria-label={VS_LOCALE === 'fr' ? 'Images générées' : 'Generated images'}>
                    {imageOutputFiles(output).map((file, index) => (
                        <button key={file.id || file.url} type="button" className={`overflow-hidden rounded-lg border-2 size-16 ${file.url === outputUrl ? 'border-content' : 'border-transparent'}`}
                            aria-label={`Image ${index + 1}`} aria-pressed={file.url === outputUrl} onClick={() => onSelectOutput(file)}>
                            <img src={file.url} alt={`Image ${index + 1}`} className="object-cover w-full h-full" />
                        </button>
                    ))}
                </div>
            )}

            <div className="flex flex-wrap gap-2 items-center">
                {kind !== 'audio' && (
                    <button type="button" className={ACTION_BUTTON} onClick={preview}>
                        <i className="text-xl ti ti-maximize"></i>
                        <span className="text-sm font-medium">{S.expand}</span>
                    </button>
                )}
                <a className={ACTION_BUTTON} href={outputUrl} download>
                    <i className="text-xl ti ti-download"></i>
                    <span className="text-sm font-medium">{S.download}</span>
                </a>
                {studioHref && (
                    <a className={ACTION_BUTTON} href={studioHref} target="_blank" rel="noopener noreferrer" title={S.studioNewTab}>
                        <i className="text-xl ti ti-external-link" aria-hidden="true"></i>
                        <span className="text-sm font-medium">{kind === 'image' ? S.openImageStudio : S.openVideoStudio}</span>
                    </a>
                )}
            </div>
        </div>
    );
}

function InspectorConnectedInputs({ edges, node, nodes, validation }) {
    const sourceIds = edges.filter((edge) => edge.target === node.id).map((edge) => edge.source);
    const inputs = nodes.filter((candidate) => sourceIds.includes(candidate.id));
    const missingIssue = (validation?.issues || []).find((issue) => issue.nodeId === node.id && MEDIA_NODE_MISSING_INPUT_ISSUES[issue.type]);
    const missingLabel = missingIssue ? S[MEDIA_NODE_MISSING_INPUT_ISSUES[missingIssue.type]] : '';

    return (
        <div className="flex flex-col gap-2">
            <span className="label">{VS_LOCALE === 'fr' ? 'Entrées connectées' : 'Connected inputs'}</span>
            {inputs.length > 0 ? (
                <ul className="flex flex-col gap-1">
                    {inputs.map((input) => (
                        <li className="flex gap-2 justify-between items-center px-3 py-2 text-sm box" key={input.id}>
                            <span className="truncate">{input.data?.title || ROLE_LABELS[getNodeRole(input)] || input.id}</span>
                            <span className="text-xs shrink-0 text-content-dimmed">{ROLE_LABELS[getNodeRole(input)] || ''}</span>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-content-dimmed">{VS_LOCALE === 'fr' ? 'Aucune entrée connectée.' : 'No connected input.'}</p>
            )}
            {missingLabel && (
                <span className="avs-node-missing" role="status" title={missingIssue.message}>
                    <i className="ti ti-alert-square-rounded"></i>
                    {missingLabel}
                </span>
            )}
        </div>
    );
}

function MediaNodeSettings({ edges, kind, node, nodes, onChangeNode, onOpenModelPicker, videoDefaultModel }) {
    const { activeRun, imageAdapter, imageAdapters, ttsAdapter, ttsAdapters, videoAdapter, videoAdapters } = useVisualStudio();
    const role = getNodeRole(node);
    const legacyParamKeys = kind === 'video' ? VIDEO_LEGACY_MODEL_PARAM_KEYS : IMAGE_LEGACY_MODEL_PARAM_KEYS;
    const adapter = kind === 'video'
        ? pickVideoAdapterForNode(videoAdapters, videoAdapter, node, nodes, edges, node.data?.modelKey, videoDefaultModel)
        : kind === 'audio'
            ? pickAdapterByKey(ttsAdapters, ttsAdapter, node.data?.modelKey)
            : pickImageAdapterForRole(imageAdapters, imageAdapter, role || 'imageGeneration', node.data?.modelKey);
    const activeWorkflow = kind === 'video'
        ? videoWorkflowsForNode(node, nodes, edges).find((workflow) => adapterSupportsAnyWorkflow(adapter, [workflow])) || 'video.create'
        : visualWorkflowForNode(node, kind, nodes, edges);
    const params = node.data?.params || {};
    const activeConfig = workflowActiveModelConfig(adapter, activeWorkflow, kind);
    const fields = [
        ...(activeConfig?.params || []),
        ...(activeConfig?.json_params || []),
    ];
    const paramGroups = useMemo(
        () => groupModelParams(fields.filter((field) => shouldShowVisualModelParam(field, params))),
        [adapter?.model?.key, activeWorkflow, params.generate_audio]
    );
    // Ouvert d'emblée, comme dans les Studios Image et Vidéo : les réglages
    // d'un modèle n'ont pas à se deviner.
    const [showAdvanced, setShowAdvanced] = useState(true);
    const hasChanges = hasModelOptionChanges(node, adapter, legacyParamKeys);

    const updateParam = useCallback((key, value) => {
        const nextParams = { ...params };
        const hasParamOverride = Object.prototype.hasOwnProperty.call(params, key);
        const legacyKey = legacyParamKeys[key];
        const hasLegacyValue = legacyKey && Object.prototype.hasOwnProperty.call(node?.data || {}, legacyKey);
        const currentValue = getNodeModelParamValue(node, key, legacyParamKeys);

        if (modelParamEquals(currentValue, value)) {
            if (hasParamOverride && !hasLegacyValue) {
                delete nextParams[key];
            } else {
                nextParams[key] = null;
            }
        } else {
            nextParams[key] = value;
        }

        if (key === 'generate_audio' && !isTruthyModelParam(value)) {
            delete nextParams.voice_mode;
            delete nextParams.voice_source_id;
        }

        if (key === 'voice_mode' && (!value || value === 'auto')) {
            delete nextParams.voice_source_id;
        }

        onChangeNode(node.id, { params: nextParams });
    }, [legacyParamKeys, node, onChangeNode, params]);

    const updateParams = useCallback((patch) => {
        const nextParams = { ...params };
        Object.entries(patch).forEach(([key, value]) => {
            if (value === undefined || value === null || value === '') {
                delete nextParams[key];
            } else {
                nextParams[key] = value;
            }
        });

        if (Object.prototype.hasOwnProperty.call(patch, 'voice_mode') && (!patch.voice_mode || patch.voice_mode === 'auto')) {
            delete nextParams.voice_source_id;
        }

        onChangeNode(node.id, { params: nextParams });
    }, [node, onChangeNode, params]);

    const inputHints = createModelInputHints(adapter, node, kind, activeConfig);
    const modelDisplayName = workflowAdapterDisplayName(adapter, activeWorkflow, visualWorkflowTabs(kind), kind);
    const advancedGroup = paramGroups.find((group) => group.advanced);

    return (
        <>
            {/* The model box and Reset of the studios' options modal. */}
            <div className="flex flex-col gap-2">
                <div className="flex gap-2 justify-between items-center">
                    <span className="label">{VS_LOCALE === 'fr' ? 'Modèle' : 'Model'}</span>
                    {hasChanges && (
                        <button
                            type="button"
                            className="button button-xs button-dimmed"
                            onClick={() => onChangeNode(node.id, createModelOptionResetPatch(node, adapter, legacyParamKeys))}
                        >
                            {VS_LOCALE === 'fr' ? 'Réinitialiser' : 'Reset'}
                        </button>
                    )}
                </div>
                <button
                    type="button"
                    className="flex gap-2 items-center w-full box text-start disabled:opacity-50"
                    onClick={() => onOpenModelPicker(kind, true, node.id)}
                    disabled={Boolean(activeRun)}
                >
                    <ModelAvatar adapter={adapter} className="contain avatar-outline" />

                    <div className="min-w-0">
                        <div className="font-bold truncate">{modelDisplayName}</div>
                        <div className="text-xs truncate text-content-dimmed">
                            {adapter?.model?.provider?.name || adapter?.name || adapter?.model?.name}
                        </div>
                    </div>

                    <i className="text-base ti ti-caret-up-down-filled ms-auto"></i>
                </button>
            </div>

            <ModelInputHintPanel items={inputHints} />

            {paramGroups.filter((group) => !group.advanced).map((group) => (
                <div className="flex flex-col gap-6" key={group.key}>
                    {group.fields.map((field) => (
                        <ModelParamField
                            field={field}
                            key={field.key}
                            kind={kind}
                            onChangeParams={updateParams}
                            value={getNodeModelParamValue(node, field.key, legacyParamKeys)}
                            onChange={updateParam}
                        />
                    ))}
                </div>
            ))}

            {advancedGroup && (
                <div className="flex flex-col gap-6">
                    <button
                        type="button"
                        className="flex gap-1 items-center self-start text-sm transition-colors text-content-dimmed hover:text-content"
                        aria-expanded={showAdvanced ? 'true' : 'false'}
                        onClick={() => setShowAdvanced((value) => !value)}
                    >
                        <i className={`ti ${showAdvanced ? 'ti-chevron-down' : 'ti-chevron-right'}`}></i>
                        <span>{`${VS_LOCALE === 'fr' ? 'Paramètres avancés' : 'Advanced settings'} (${advancedGroup.fields.length})`}</span>
                    </button>

                    {showAdvanced && (
                        <div className="flex flex-col gap-6">
                            {advancedGroup.fields.map((field) => (
                                <ModelParamField
                                    field={field}
                                    key={field.key}
                                    kind={kind}
                                    onChangeParams={updateParams}
                                    value={getNodeModelParamValue(node, field.key, legacyParamKeys)}
                                    onChange={updateParam}
                                />
                            ))}
                        </div>
                    )}
                </div>
            )}

            {adapter?.model?.config?.negative_prompt && (
                <InspectorField label={S.fieldNegativePrompt}>
                    <input
                        type="text"
                        autoComplete="off"
                        placeholder={VS_LOCALE === 'fr' ? 'Saisissez l’invite négative ici' : 'Type the negative prompt here'}
                        value={node.data?.negativePrompt || ''}
                        onChange={(event) => onChangeNode(node.id, { negativePrompt: event.target.value })}
                    />
                </InspectorField>
            )}
        </>
    );
}

function FlowPreflightPanel({ onSelectIssue, summary }) {
    const issues = summary.issues || [];
    const runErrors = summary.runErrors || [];
    const warnings = summary.warnings || [];
    const issueRow = 'flex gap-2 items-start px-3 py-2 w-full text-sm rounded-xl transition-colors text-start hover:bg-intermediate disabled:hover:bg-transparent';

    return (
        <section className="flex flex-col gap-4" data-state={summary.isReady ? 'ready' : 'blocked'}>
            <div className="flex gap-3 items-start">
                <i className={`text-xl ti ${summary.isReady ? 'ti-circle-check text-success' : 'ti-alert-square-rounded text-failure'}`}></i>
                <div className="flex flex-col gap-1 min-w-0">
                    <h3 className="text-base font-semibold">{summary.isReady ? S.readyToRun : S.preflightNeeded}</h3>
                    {!summary.isReady && <p className="text-sm text-content-dimmed">{summary.message}</p>}
                </div>
            </div>

            <div className="grid grid-cols-2 gap-1">
                <StatTile label={S.metricNodes} value={summary.nodeCount} />
                <StatTile label={S.metricLinks} value={summary.edgeCount} />
                <StatTile label={S.metricGenerators} value={summary.executableCount} />
                <StatTile className="avs-usage-cost" label={S.metricCredits} value={summary.costLabel} warning={summary.costState === 'warning'} />
                <StatTile label={S.metricLastRun} value={summary.lastRunLabel} />
                <StatTile label={S.metricErrors} value={summary.errorLabel} warning={summary.errorState === 'warning'} />
            </div>

            {issues.length > 0 && (
                <div className="flex flex-col gap-1">
                    <span className="label">{S.fixBeforeRun}</span>
                    {issues.slice(0, 6).map((issue) => (
                        <button
                            key={`${issue.type}-${issue.nodeId || issue.edgeId}-${issue.message}`}
                            type="button"
                            className={issueRow}
                            disabled={!issue.nodeId}
                            onClick={() => onSelectIssue?.(issue)}
                        >
                            <i className="text-base ti ti-alert-square-rounded text-alert"></i>
                            <span>{issue.message}</span>
                        </button>
                    ))}
                </div>
            )}

            {runErrors.length > 0 && (
                <div className="flex flex-col gap-1">
                    <span className="label">{S.lastRunErrors}</span>
                    {runErrors.slice(0, 4).map((error) => (
                        <button
                            key={`${error.type}-${error.nodeId}-${error.message}`}
                            type="button"
                            className={issueRow}
                            disabled={!error.nodeId}
                            onClick={() => onSelectIssue?.(error)}
                        >
                            <i className="text-base ti ti-circle-x text-failure"></i>
                            <span>{error.message}</span>
                        </button>
                    ))}
                </div>
            )}

            {warnings.length > 0 && (
                <div className="flex flex-col gap-2">
                    <span className="label">{S.runReadiness}</span>
                    <ul className="info">
                        {warnings.map((warning) => <li key={warning}>{warning}</li>)}
                    </ul>
                </div>
            )}
        </section>
    );
}

/** The V5 stats.tile (snippets/details/stats.twig). */
function StatTile({ className = '', icon = null, label, value, warning = false }) {
    return (
        <div className={`flex flex-col gap-1 box bg-line-super-dimmed ${className}`.trim()}>
            <div className="flex gap-1 items-center text-xs truncate text-content-dimmed">
                {icon && <i className={`ti ${icon} text-content`}></i>}
                {label}
            </div>
            <div className="whitespace-nowrap">
                <span className={`text-xl font-bold${warning ? ' text-failure' : ''}`}>{value}</span>
            </div>
        </div>
    );
}

function VoiceSelector({ modelAvailable = true, modelKey, voiceId, onChange }) {
    const [voices, setVoices] = useState(null);

    useEffect(() => {
        let cancelled = false;

        if (!modelAvailable) {
            setVoices([]);
            return () => {
                cancelled = true;
            };
        }

        const params = { limit: 100 };

        if (modelKey) {
            params.model = modelKey;
        }

        setVoices(null);
        api.get('/voices', params)
            .then((res) => {
                if (!cancelled) {
                    setVoices(res.data?.data || []);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setVoices([]);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [modelAvailable, modelKey]);

    useEffect(() => {
        if (voices === null || !voiceId) {
            return;
        }

        if (!voices.some((voice) => voice.id === voiceId)) {
            onChange('', '');
        }
    }, [onChange, voiceId, voices]);

    return (
        <select
            className="input"
            value={voiceId || ''}
            onChange={(e) => {
                const id = e.target.value;
                const voice = (voices || []).find((v) => v.id === id);
                onChange(id, voice?.name || '');
            }}
            disabled={voices === null || !modelAvailable}
        >
            <option value="">{!modelAvailable ? S.voiceModelUnavailable : voices === null ? '...' : S.voiceAuto}</option>
            {(voices || []).map((v) => (
                <option key={v.id} value={v.id}>{v.name || v.id}</option>
            ))}
        </select>
    );
}

function NodeSpecificInspector({
    libraryImages,
    libraryImagesError,
    libraryImagesState,
    libraryVideos,
    libraryVideosError,
    libraryVideosState,
    node,
    onChangeNode,
    onRefreshLibraryImages,
    onRefreshLibraryVideos,
    onUploadLibraryImage,
    onUploadLibraryVideo,
    onUseLibraryImage,
    onUseLibraryVideo,
}) {
    const role = getNodeRole(node);
    const { ttsAdapter, ttsAdapters } = useVisualStudio();

    if (role === 'stylePreset') {
        return (
            <>
                <InspectorField label={S.roleLabels.stylePreset}>
                    <select
                        value={node.data?.preset || ''}
                        onChange={(event) => onChangeNode(node.id, { preset: event.target.value })}
                    >
                        {STYLE_PRESET_OPTIONS.map((o) => (
                            <option key={o.value} value={o.value}>{o.label}</option>
                        ))}
                    </select>
                </InspectorField>
                <InspectorField label={S.fieldNotes}>
                    <textarea
                        rows={3}
                        value={node.data?.notes || ''}
                        onChange={(event) => onChangeNode(node.id, { notes: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Précisions supplémentaires sur le style' : 'Additional style notes'}
                    />
                </InspectorField>
            </>
        );
    }

    if (role === 'colorPalette') {
        return (
            <>
                <InspectorField label={S.roleLabels.colorPalette}>
                    <select
                        value={node.data?.paletteKey || ''}
                        onChange={(event) => onChangeNode(node.id, { paletteKey: event.target.value })}
                    >
                        {COLOR_PALETTE_OPTIONS.map((o) => (
                            <option key={o.value} value={o.value}>{o.label}</option>
                        ))}
                    </select>
                </InspectorField>
                {node.data?.paletteKey === 'custom' && (
                    <InspectorField label={VS_LOCALE === 'fr' ? 'Couleurs personnalisées' : 'Custom colors'}>
                        <textarea
                            rows={3}
                            value={node.data?.customColors || ''}
                            onChange={(event) => onChangeNode(node.id, { customColors: event.target.value })}
                            placeholder={S.customColorsPlaceholder}
                        />
                    </InspectorField>
                )}
            </>
        );
    }

    if (AUDIO_ROLES.includes(role)) {
        const effectiveAudioAdapter = pickAdapterByKey(ttsAdapters, ttsAdapter, node.data?.modelKey);

        return (
            <InspectorField label={S.voiceLabel}>
                <VoiceSelector
                    modelAvailable={Boolean(effectiveAudioAdapter?.model?.granted)}
                    modelKey={effectiveAudioAdapter?.model?.key || ''}
                    voiceId={node.data?.voiceId || ''}
                    onChange={(id, name) => onChangeNode(node.id, { voiceId: id, voiceName: name })}
                />
            </InspectorField>
        );
    }

    if (role === 'characterConsistency') {
        const imageUrl = String(node.data?.imageUrl || '').trim();
        return (
            <>
                <InspectorField label={S.fieldCharacterName}>
                    <input
                        type="text"
                        value={node.data?.characterName || ''}
                        onChange={(event) => onChangeNode(node.id, { characterName: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'ex. Sophie, Agent 42' : 'e.g. Sophie, Agent 42'}
                    />
                </InspectorField>
                <ImageAssetInput
                    imageUrl={imageUrl}
                    label={S.imageAssetLabel}
                    libraryImages={libraryImages}
                    libraryImagesError={libraryImagesError}
                    libraryImagesState={libraryImagesState}
                    node={node}
                    onChangeNode={onChangeNode}
                    onRefreshLibraryImages={onRefreshLibraryImages}
                    onUploadImage={onUploadLibraryImage}
                    onUseLibraryImage={onUseLibraryImage}
                />
                <InspectorField label={S.fieldCharacterDesc}>
                    <textarea
                        rows={4}
                        value={node.data?.characterDesc || ''}
                        onChange={(event) => onChangeNode(node.id, { characterDesc: event.target.value })}
                        placeholder={S.characterPlaceholder}
                    />
                </InspectorField>
                <InspectorField label={S.fieldStrength}>
                    <RangeControl
                        min={0}
                        max={100}
                        step={5}
                        suffix=" %"
                        value={Number(node.data?.strength ?? 75)}
                        onChange={(value) => onChangeNode(node.id, { strength: Number(value) })}
                    />
                </InspectorField>
            </>
        );
    }

    if (role === 'batchVariants') {
        return (
            <InspectorField label={S.fieldCount}>
                <OptionButtons
                    options={[2, 3, 4].map((n) => ({ value: n, label: String(n) }))}
                    value={node.data?.count}
                    onSelect={(count) => onChangeNode(node.id, { count })}
                />
            </InspectorField>
        );
    }

    if (IMAGE_EDIT_ROLES.includes(role)) {
        const isBackgroundReplace = role === 'backgroundReplace';
        return (
            <InspectorField label={isBackgroundReplace ? S.fieldBackgroundPrompt : S.fieldInstruction}>
                <textarea
                    rows={4}
                    value={node.data?.instruction || ''}
                    onChange={(event) => onChangeNode(node.id, { instruction: event.target.value })}
                    placeholder={isBackgroundReplace ? S.backgroundPromptPlaceholder : S.instructionPlaceholder}
                />
            </InspectorField>
        );
    }

    if (role === 'cameraControl') {
        return (
            <>
                <InspectorField label={S.fieldCameraMove}>
                    <AvataSelect
                        value={node.data?.cameraMove || 'static'}
                        onChange={(cameraMove) => onChangeNode(node.id, { cameraMove })}
                        options={Object.entries(S.camMovements).map(([value, label]) => ({ value, label }))}
                    />
                </InspectorField>
                <InspectorField label={S.fieldCameraDirection}>
                    <AvataSelect
                        value={node.data?.cameraDirection || 'none'}
                        onChange={(cameraDirection) => onChangeNode(node.id, { cameraDirection })}
                        options={Object.entries(S.camDirections).map(([value, label]) => ({ value, label }))}
                    />
                </InspectorField>
                <InspectorField label={S.fieldCameraSpeed}>
                    <AvataSelect
                        value={node.data?.cameraSpeed || 'medium'}
                        onChange={(cameraSpeed) => onChangeNode(node.id, { cameraSpeed })}
                        options={Object.entries(S.camSpeeds).map(([value, label]) => ({ value, label }))}
                    />
                </InspectorField>
                <InspectorField label={S.fieldCameraIntensity}>
                    <RangeControl
                        min={0}
                        max={100}
                        value={Number(node.data?.cameraIntensity ?? 50)}
                        onChange={(value) => onChangeNode(node.id, { cameraIntensity: Number(value) })}
                    />
                </InspectorField>
            </>
        );
    }

    if (role === 'prompt') {
        return (
            <>
                <InspectorField label={S.fieldPrompt}>
                    <textarea
                        rows={7}
                        value={node.data?.prompt || ''}
                        onChange={(event) => onChangeNode(node.id, { prompt: event.target.value })}
                        placeholder={S.promptPlaceholder}
                    />
                </InspectorField>
                <InspectorField label={S.fieldNegativePrompt}>
                    <textarea
                        rows={3}
                        value={node.data?.negativePrompt || ''}
                        onChange={(event) => onChangeNode(node.id, { negativePrompt: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Éléments à éviter' : 'Elements to avoid'}
                    />
                </InspectorField>
                <InspectorField label={S.fieldStyleNotes}>
                    <textarea
                        rows={3}
                        value={node.data?.styleNotes || ''}
                        onChange={(event) => onChangeNode(node.id, { styleNotes: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Lumière, optique, texture, composition' : 'Lighting, lens, texture, composition'}
                    />
                </InspectorField>
                <InspectorField label={S.fieldNotes}>
                    <textarea
                        rows={3}
                        value={node.data?.notes || ''}
                        onChange={(event) => onChangeNode(node.id, { notes: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Ajoutez les contraintes ou le contexte de création' : 'Add constraints or creative context'}
                    />
                </InspectorField>
            </>
        );
    }

    if (role === 'motionPrompt') {
        return (
            <>
                <InspectorField label={S.fieldMotionPrompt}>
                    <textarea
                        rows={6}
                        value={node.data?.prompt || ''}
                        onChange={(event) => onChangeNode(node.id, { prompt: event.target.value })}
                        placeholder={S.motionPlaceholder}
                    />
                </InspectorField>
                <InspectorField label={S.fieldCameraMovement}>
                    <input
                        type="text"
                        value={node.data?.cameraMotion || ''}
                        onChange={(event) => onChangeNode(node.id, { cameraMotion: event.target.value })}
                        placeholder={S.cameraPlaceholder}
                    />
                </InspectorField>
                <InspectorField label={S.fieldPacing}>
                    <input
                        type="text"
                        value={node.data?.pacing || ''}
                        onChange={(event) => onChangeNode(node.id, { pacing: event.target.value })}
                        placeholder={S.pacingPlaceholder}
                    />
                </InspectorField>
                <InspectorField label={S.fieldSubjectAction}>
                    <input
                        type="text"
                        value={node.data?.subjectAction || ''}
                        onChange={(event) => onChangeNode(node.id, { subjectAction: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Tourne, court, produit pivote' : 'Turns, runs, product rotates'}
                    />
                </InspectorField>
                <InspectorField label={S.fieldDurationIntent}>
                    <input
                        type="text"
                        value={node.data?.durationIntent || ''}
                        onChange={(event) => onChangeNode(node.id, { durationIntent: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Révélation première seconde, fin lente' : 'First second reveal, slow ending'}
                    />
                </InspectorField>
            </>
        );
    }

    if (role === 'groupFrame') {
        return (
            <>
                <InspectorField label={S.fieldFrameColor}>
                    <AvataSelect
                        value={node.data?.frameColor || 'neutral'}
                        onChange={(frameColor) => onChangeNode(node.id, { frameColor })}
                        options={[
                            { label: S.optNeutral, value: 'neutral' },
                            { label: S.modelImage, value: 'image' },
                            { label: S.modelVideo, value: 'video' },
                            { label: S.groupOutput, value: 'output' },
                        ]}
                    />
                </InspectorField>
                <InspectorField label={S.fieldWidth}>
                    <input
                        type="number"
                        min="320"
                        max="1400"
                        step="20"
                        value={Number(node.data?.frameWidth || 720)}
                        onChange={(event) => onChangeNode(node.id, { frameWidth: Number(event.target.value) })}
                    />
                </InspectorField>
                <InspectorField label={S.fieldHeight}>
                    <input
                        type="number"
                        min="180"
                        max="900"
                        step="20"
                        value={Number(node.data?.frameHeight || 340)}
                        onChange={(event) => onChangeNode(node.id, { frameHeight: Number(event.target.value) })}
                    />
                </InspectorField>
                <InspectorField label={S.fieldDescription}>
                    <textarea
                        rows={3}
                        value={node.data?.description || ''}
                        onChange={(event) => onChangeNode(node.id, { description: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Décrivez le rôle de ce groupe ou le résultat attendu' : 'Describe this group purpose or expected result'}
                    />
                </InspectorField>
            </>
        );
    }

    if (role === 'videoInput') {
        const videoUrl = String(node.data?.videoUrl || '').trim();

        return (
            <>
                <VideoAssetInput
                    libraryVideos={libraryVideos}
                    libraryVideosError={libraryVideosError}
                    libraryVideosState={libraryVideosState}
                    node={node}
                    onChangeNode={onChangeNode}
                    onRefreshLibraryVideos={onRefreshLibraryVideos}
                    onUploadVideo={onUploadLibraryVideo}
                    onUseLibraryVideo={onUseLibraryVideo}
                    videoUrl={videoUrl}
                />
                <InspectorField label={S.fieldPreviewRatio}>
                    <AvataSelect
                        value={IMAGE_PREVIEW_RATIO_OPTIONS.includes(node.data?.previewRatio) ? node.data.previewRatio : '16:9'}
                        onChange={(previewRatio) => onChangeNode(node.id, { previewRatio })}
                        options={IMAGE_PREVIEW_RATIO_OPTIONS.map((ratio) => ({
                            label: ratio,
                            value: ratio,
                        }))}
                    />
                </InspectorField>
                <InspectorField label={S.fieldPreviewFit}>
                    <AvataSelect
                        value={IMAGE_PREVIEW_FIT_OPTIONS.includes(node.data?.previewFit) ? node.data.previewFit : 'cover'}
                        onChange={(previewFit) => onChangeNode(node.id, { previewFit })}
                        options={[
                            { label: S.optCropFill, value: 'cover' },
                            { label: S.optFitInside, value: 'contain' },
                        ]}
                    />
                </InspectorField>
            </>
        );
    }

    if (role === 'imageInput' || role === 'referenceImage' || role === 'maskInput' || role === 'endFrame') {
        const imageUrl = String(node.data?.imageUrl || '').trim();

        return (
            <>
                <ImageAssetInput
                    imageUrl={imageUrl}
                    label={S.imageAssetLabel}
                    libraryImages={libraryImages}
                    libraryImagesError={libraryImagesError}
                    libraryImagesState={libraryImagesState}
                    node={node}
                    onChangeNode={onChangeNode}
                    onRefreshLibraryImages={onRefreshLibraryImages}
                    onUploadImage={onUploadLibraryImage}
                    onUseLibraryImage={onUseLibraryImage}
                />
                <InspectorField label={S.fieldPreviewRatio}>
                    <AvataSelect
                        value={IMAGE_PREVIEW_RATIO_OPTIONS.includes(node.data?.previewRatio) ? node.data.previewRatio : '16:9'}
                        onChange={(previewRatio) => onChangeNode(node.id, { previewRatio })}
                        options={IMAGE_PREVIEW_RATIO_OPTIONS.map((ratio) => ({
                            label: ratio,
                            value: ratio,
                        }))}
                    />
                </InspectorField>
                <InspectorField label={S.fieldPreviewFit}>
                    <AvataSelect
                        value={IMAGE_PREVIEW_FIT_OPTIONS.includes(node.data?.previewFit) ? node.data.previewFit : 'cover'}
                        onChange={(previewFit) => onChangeNode(node.id, { previewFit })}
                        options={[
                            { label: S.optCropFill, value: 'cover' },
                            { label: S.optFitInside, value: 'contain' },
                        ]}
                    />
                </InspectorField>
                {role === 'referenceImage' && (
                    <>
                        <InspectorField label={S.fieldReferenceRole}>
                            <AvataSelect
                                value={node.data?.referenceRole || 'style'}
                                onChange={(referenceRole) => onChangeNode(node.id, { referenceRole })}
                                options={[
                                    { label: S.optStyle, value: 'style' },
                                    { label: S.optComposition, value: 'composition' },
                                    { label: S.optCharacter, value: 'character' },
                                    { label: S.optProduct, value: 'product' },
                                ]}
                            />
                        </InspectorField>
                        <InspectorField label={S.fieldWeight}>
                            <RangeControl
                                min={0}
                                max={100}
                                value={Number(node.data?.weight ?? 50)}
                                onChange={(value) => onChangeNode(node.id, { weight: Number(value) })}
                            />
                        </InspectorField>
                    </>
                )}
            </>
        );
    }

    if (role === 'imageGeneration') {
        return (
            <InspectorField label={S.fieldDescription}>
                <textarea
                    rows={3}
                    value={node.data?.description || ''}
                    onChange={(event) => onChangeNode(node.id, { description: event.target.value })}
                    placeholder={VS_LOCALE === 'fr' ? 'Intention du nœud, style attendu ou consignes d’usage' : 'Node intent, expected style, or usage notes'}
                />
            </InspectorField>
        );
    }

    if (role === 'videoGeneration' || UPSCALE_ROLES.includes(role)) {
        return (
            <InspectorField label={S.fieldDescription}>
                <textarea
                    rows={3}
                    value={node.data?.description || ''}
                    onChange={(event) => onChangeNode(node.id, { description: event.target.value })}
                    placeholder={VS_LOCALE === 'fr' ? 'Objectif vidéo, source attendue ou résultat à obtenir' : 'Video goal, expected source, or target result'}
                />
            </InspectorField>
        );
    }

    if (role === 'finalOutput') {
        return (
            <>
                <InspectorField label={S.fieldOutputName}>
                    <input
                        type="text"
                        value={node.data?.outputName || ''}
                        onChange={(event) => onChangeNode(node.id, { outputName: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'ex. Version finale client' : 'e.g. Final client version'}
                    />
                </InspectorField>
                <InspectorField label={S.fieldDecisionNote}>
                    <textarea
                        rows={4}
                        value={node.data?.decisionNote || ''}
                        onChange={(event) => onChangeNode(node.id, { decisionNote: event.target.value })}
                        placeholder={VS_LOCALE === 'fr' ? 'Pourquoi cette sortie a été sélectionnée' : 'Why this output is the selected direction'}
                    />
                </InspectorField>
            </>
        );
    }

    return null;
}

function NodeReviewInspector({ node, onChangeNode }) {
    const reviewStatus = node.data?.reviewStatus || 'open';
    const reviewComments = normalizeReviewComments(node.data?.reviewComments);

    const deleteComment = useCallback((commentId) => {
        onChangeNode(node.id, {
            reviewComments: reviewComments.filter((comment) => comment.id !== commentId),
        });
    }, [node.id, onChangeNode, reviewComments]);

    return (
        <section className="flex flex-col gap-6">
            <div className="flex gap-2 justify-between items-center">
                <span className="label">{S.reviewSection}</span>
                <span className="badge">{REVIEW_STATUS_LABELS[reviewStatus] || S.reviewLabels.open}</span>
            </div>
            <InspectorField label={S.reviewStatus}>
                <AvataSelect
                    value={reviewStatus}
                    onChange={(nextReviewStatus) => onChangeNode(node.id, { reviewStatus: nextReviewStatus })}
                    options={[
                        { label: S.reviewLabels.open, value: 'open' },
                        { label: S.reviewLabels.approved, value: 'approved' },
                        { label: S.reviewLabels.needs_work, value: 'needs_work' },
                    ]}
                />
            </InspectorField>
            <InspectorField label={S.reviewComment}>
                <textarea
                    rows={3}
                    value={node.data?.reviewNote || ''}
                    onChange={(event) => onChangeNode(node.id, { reviewNote: event.target.value })}
                    placeholder={S.reviewNotePlaceholder}
                />
            </InspectorField>
            <div className="flex flex-col gap-2">
                <div className="flex gap-2 justify-between items-center">
                    <span className="label">{S.reviewThread}</span>
                    <span className="badge">{reviewComments.length}</span>
                </div>
                {reviewComments.length > 0 ? (
                    <div className="flex flex-col gap-1">
                        {reviewComments.map((comment) => (
                            <article key={comment.id} className="flex flex-col gap-2 px-3 py-2 box">
                                <div className="flex gap-2 items-center">
                                    <x-avatar
                                        className="avatar-xs"
                                        src={comment.authorAvatar || undefined}
                                        title={comment.author}
                                    ></x-avatar>
                                    <span className="text-sm font-semibold truncate">{comment.author}</span>
                                    <time className="text-xs text-content-dimmed">{formatRunTime(comment.createdAt)}</time>
                                    <button
                                        type="button"
                                        className={`${ROW_ICON_BUTTON} ms-auto`}
                                        onClick={() => deleteComment(comment.id)}
                                        title={S.reviewDeleteComment}
                                    >
                                        <i className="text-base ti ti-x"></i>
                                    </button>
                                </div>
                                <p className="text-sm break-words">{comment.body}</p>
                            </article>
                        ))}
                    </div>
                ) : (
                    <p className="text-sm text-content-dimmed">{S.reviewNoComments}</p>
                )}
            </div>
        </section>
    );
}

function ImageAssetInput({
    imageUrl,
    label = S.imageAssetLabel,
    libraryImages,
    libraryImagesError,
    libraryImagesState,
    node,
    onChangeNode,
    onRefreshLibraryImages,
    onUploadImage,
    onUseLibraryImage,
}) {
    const { openMediaPreview } = useVisualStudio();
    const inputRef = useRef(null);
    const [libraryOpen, setLibraryOpen] = useState(false);
    const [isUploading, setIsUploading] = useState(false);
    const normalizedUrl = String(imageUrl || '').trim();
    const title = String(node.data?.sourceImageTitle || node.data?.characterName || node.data?.title || label).trim();

    const clearImage = useCallback(() => {
        onChangeNode(node.id, {
            imageUrl: '',
            providerImageUrl: '',
            sourceImageId: null,
            sourceImageTitle: null,
            status: 'idle',
        });
    }, [node.id, onChangeNode]);

    const previewImage = useCallback(() => {
        if (!normalizedUrl) {
            return;
        }

        openMediaPreview({
            label: title || S.imageAssetLabel,
            type: 'image',
            url: normalizedUrl,
        });
    }, [normalizedUrl, openMediaPreview, title]);

    const toggleLibrary = useCallback(() => {
        setLibraryOpen((current) => !current);
        if (libraryImagesState === 'idle' || libraryImagesState === 'error') {
            onRefreshLibraryImages?.();
        }
    }, [libraryImagesState, onRefreshLibraryImages]);

    const uploadImage = useCallback(async (event) => {
        const file = event.target.files?.[0] || null;
        event.target.value = '';

        if (!file || !onUploadImage) {
            return;
        }

        setIsUploading(true);
        try {
            const image = await onUploadImage(node.id, file);

            if (image) {
                setLibraryOpen(false);
            }
        } finally {
            setIsUploading(false);
        }
    }, [node.id, onUploadImage]);

    return (
        <>
            <InspectorField label={label}>
                <div className="flex flex-wrap gap-1">
                    <input
                        ref={inputRef}
                        className="hidden"
                        type="file"
                        accept="image/*"
                        onChange={uploadImage}
                    />
                    {normalizedUrl && (
                        <div className={MEDIA_TILE} title={title || S.imageAssetLabel}>
                            <button type="button" className="w-full h-full" onClick={previewImage} aria-label={S.previewImage}>
                                <img src={normalizedUrl} alt="" className="object-cover w-full h-full rounded-lg transition-all duration-1000 group-hover:scale-105" />
                            </button>
                            <button type="button" className={TILE_REMOVE} onClick={clearImage} title={S.clearImage}>
                                <i className="ti ti-x"></i>
                            </button>
                        </div>
                    )}
                    <button type="button" className={ADD_TILE} disabled={isUploading} onClick={() => inputRef.current?.click()}>
                        {isUploading ? <Spinner size={16} /> : <i className="ti ti-plus"></i>}
                        <span className="text-sm font-medium uppercase">{normalizedUrl ? S.replaceImage : S.uploadImage}</span>
                    </button>
                    <button type="button" className={ADD_TILE} onClick={toggleLibrary}>
                        <i className="ti ti-books"></i>
                        <span className="text-sm font-medium uppercase">{S.libraryEyebrow}</span>
                    </button>
                </div>
            </InspectorField>
            {libraryOpen && (
                <LibraryImagePicker
                    images={libraryImages}
                    state={libraryImagesState}
                    error={libraryImagesError}
                    selectedImageId={node.data?.sourceImageId || null}
                    onRefresh={onRefreshLibraryImages}
                    onPreviewImage={(image) => openMediaPreview({
                        label: getLibraryImageTitle(image),
                        resource: image,
                        type: 'image',
                        url: getLibraryImageUrl(image),
                    })}
                    onUseImage={(image) => {
                        onUseLibraryImage(node.id, image);
                        setLibraryOpen(false);
                    }}
                />
            )}
        </>
    );
}

function VideoAssetInput({
    libraryVideos,
    libraryVideosError,
    libraryVideosState,
    node,
    onChangeNode,
    onRefreshLibraryVideos,
    onUploadVideo,
    onUseLibraryVideo,
    videoUrl,
}) {
    const { openMediaPreview } = useVisualStudio();
    const inputRef = useRef(null);
    const [libraryOpen, setLibraryOpen] = useState(false);
    const [isUploading, setIsUploading] = useState(false);
    const normalizedUrl = String(videoUrl || '').trim();
    const title = String(node.data?.sourceVideoTitle || node.data?.title || S.videoAssetLabel).trim();

    const clearVideo = useCallback(() => {
        onChangeNode(node.id, {
            videoUrl: '',
            sourceVideoId: null,
            sourceVideoTitle: null,
            status: 'idle',
        });
    }, [node.id, onChangeNode]);

    const previewVideo = useCallback(() => {
        if (!normalizedUrl) {
            return;
        }

        openMediaPreview({
            label: title || S.videoAssetLabel,
            poster: node.data?.posterUrl || '',
            type: 'video',
            url: normalizedUrl,
        });
    }, [node.data?.posterUrl, normalizedUrl, openMediaPreview, title]);

    const toggleLibrary = useCallback(() => {
        setLibraryOpen((current) => !current);
        if (libraryVideosState === 'idle' || libraryVideosState === 'error') {
            onRefreshLibraryVideos?.();
        }
    }, [libraryVideosState, onRefreshLibraryVideos]);

    const uploadVideo = useCallback(async (event) => {
        const file = event.target.files?.[0] || null;
        event.target.value = '';

        if (!file || !onUploadVideo) {
            return;
        }

        setIsUploading(true);
        try {
            const video = await onUploadVideo(node.id, file);

            if (video) {
                setLibraryOpen(false);
            }
        } finally {
            setIsUploading(false);
        }
    }, [node.id, onUploadVideo]);

    return (
        <>
            <InspectorField label={S.videoAssetLabel}>
                <div className="flex flex-wrap gap-1">
                    <input
                        ref={inputRef}
                        className="hidden"
                        type="file"
                        accept="video/mp4,video/quicktime,video/webm,video/x-m4v,video/x-msvideo,video/x-matroska"
                        onChange={uploadVideo}
                    />
                    {normalizedUrl && (
                        <div className={MEDIA_TILE} title={title || S.videoAssetLabel}>
                            <button type="button" className="w-full h-full" onClick={previewVideo} aria-label={S.previewVideo}>
                                <video src={normalizedUrl} muted playsInline preload="metadata" className="object-cover w-full h-full rounded-lg" />
                            </button>
                            <button type="button" className={TILE_REMOVE} onClick={clearVideo} title={S.clearVideo}>
                                <i className="ti ti-x"></i>
                            </button>
                        </div>
                    )}
                    <button type="button" className={ADD_TILE} disabled={isUploading} onClick={() => inputRef.current?.click()}>
                        {isUploading ? <Spinner size={16} /> : <i className="ti ti-plus"></i>}
                        <span className="text-sm font-medium uppercase">{normalizedUrl ? S.replaceVideo : S.uploadVideo}</span>
                    </button>
                    <button type="button" className={ADD_TILE} onClick={toggleLibrary}>
                        <i className="ti ti-books"></i>
                        <span className="text-sm font-medium uppercase">{S.libraryEyebrow}</span>
                    </button>
                </div>
            </InspectorField>
            {libraryOpen && (
                <LibraryVideoPicker
                    error={libraryVideosError}
                    onPreviewVideo={(video) => openMediaPreview({
                        label: getLibraryVideoTitle(video),
                        poster: getLibraryVideoPoster(video),
                        resource: video,
                        type: 'video',
                        url: getLibraryVideoUrl(video),
                    })}
                    onRefresh={onRefreshLibraryVideos}
                    onUseVideo={(video) => {
                        onUseLibraryVideo(node.id, video);
                        setLibraryOpen(false);
                    }}
                    selectedVideoId={node.data?.sourceVideoId || null}
                    state={libraryVideosState}
                    videos={libraryVideos}
                />
            )}
        </>
    );
}

function LibraryImagePicker({
    error,
    images,
    onPreviewImage,
    onRefresh,
    onUseImage,
    selectedImageId,
    state,
}) {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(0);
    const isLoading = state === 'loading';
    const filteredImages = useMemo(() => filterLibraryImages(images, query), [images, query]);
    const pageCount = Math.max(1, Math.ceil(filteredImages.length / LIBRARY_IMAGE_PAGE_SIZE));
    const pageIndex = Math.min(page, pageCount - 1);
    const visibleImages = filteredImages.slice(
        pageIndex * LIBRARY_IMAGE_PAGE_SIZE,
        pageIndex * LIBRARY_IMAGE_PAGE_SIZE + LIBRARY_IMAGE_PAGE_SIZE
    );

    useEffect(() => {
        setPage(0);
    }, [images.length, query]);

    return (
        <section className="flex flex-col gap-3 box">
            <div className="flex gap-2 justify-between items-center">
                <div className="flex flex-col min-w-0">
                    <span className="text-xs text-content-dimmed">{S.libraryEyebrow}</span>
                    <span className="text-sm font-semibold">{images.length ? `${images.length} ${VS_LOCALE === 'fr' ? 'images récentes' : 'recent images'}` : (VS_LOCALE === 'fr' ? 'Images récentes' : 'Recent images')}</span>
                </div>
                <button type="button" className={ROW_ICON_BUTTON} onClick={onRefresh} disabled={isLoading} title={S.refreshLibrary}>
                    {isLoading ? <Spinner size={16} /> : <i className="ti ti-refresh"></i>}
                </button>
            </div>

            {error && (
                <div className="text-sm text-failure">
                    {error}
                </div>
            )}

            {!images.length && !error && (
                <div className="text-sm text-content-dimmed">
                    {isLoading ? S.libraryLoading : S.libraryRefreshPrompt}
                </div>
            )}

            {images.length > 0 && (
                <>
                    <input
                        type="text"
                        className="input input-sm"
                        autoComplete="off"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={S.librarySearch}
                        aria-label={S.librarySearchAriaLabel}
                    />
                    {!visibleImages.length ? (
                        <div className="text-sm text-content-dimmed">
                            {S.libraryNoMatch}
                        </div>
                    ) : (
                        <div className="grid grid-cols-3 gap-2">
                            {visibleImages.map((image) => (
                                <div
                                    key={image.id}
                                    className={`relative group rounded-lg${selectedImageId === image.id ? ' ring-2 ring-button' : ''}`}
                                >
                                    <button
                                        type="button"
                                        className="flex flex-col gap-1 w-full text-start"
                                        onClick={() => onUseImage(image)}
                                        title={getLibraryImageTitle(image)}
                                    >
                                        <img src={getLibraryImageUrl(image)} alt="" className="object-cover w-full rounded-lg aspect-square bg-line-dimmed" />
                                        <span className="text-xs truncate">{getLibraryImageTitle(image)}</span>
                                        <span className="text-xs truncate text-content-dimmed">{formatLibraryImageMeta(image)}</span>
                                    </button>
                                    <button
                                        type="button"
                                        className="hidden absolute top-2 justify-center items-center rounded-full group-hover:flex end-2 size-6 bg-button text-button-content"
                                        onClick={() => onPreviewImage(image)}
                                        title={VS_LOCALE === 'fr' ? 'Aperçu de l’image' : 'Preview image'}
                                    >
                                        <i className="ti ti-maximize"></i>
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                    {filteredImages.length > LIBRARY_IMAGE_PAGE_SIZE && (
                        <div className="flex gap-2 justify-center items-center text-sm text-content-dimmed">
                            <button
                                type="button"
                                className={ROW_ICON_BUTTON}
                                onClick={() => setPage((current) => Math.max(0, current - 1))}
                                disabled={pageIndex === 0}
                                title={S.libraryPrevPage}
                            >
                                <i className="ti ti-chevron-left"></i>
                            </button>
                            <span>{pageIndex + 1} / {pageCount}</span>
                            <button
                                type="button"
                                className={ROW_ICON_BUTTON}
                                onClick={() => setPage((current) => Math.min(pageCount - 1, current + 1))}
                                disabled={pageIndex >= pageCount - 1}
                                title={S.libraryNextPage}
                            >
                                <i className="ti ti-chevron-right"></i>
                            </button>
                        </div>
                    )}
                </>
            )}
        </section>
    );
}

function LibraryVideoPicker({
    error,
    onPreviewVideo,
    onRefresh,
    onUseVideo,
    selectedVideoId,
    state,
    videos,
}) {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(0);
    const isLoading = state === 'loading';
    const filteredVideos = useMemo(() => filterLibraryVideos(videos, query), [videos, query]);
    const pageCount = Math.max(1, Math.ceil(filteredVideos.length / LIBRARY_VIDEO_PAGE_SIZE));
    const pageIndex = Math.min(page, pageCount - 1);
    const visibleVideos = filteredVideos.slice(
        pageIndex * LIBRARY_VIDEO_PAGE_SIZE,
        pageIndex * LIBRARY_VIDEO_PAGE_SIZE + LIBRARY_VIDEO_PAGE_SIZE
    );

    useEffect(() => {
        setPage(0);
    }, [query, videos.length]);

    return (
        <section className="flex flex-col gap-3 box">
            <div className="flex gap-2 justify-between items-center">
                <div className="flex flex-col min-w-0">
                    <span className="text-xs text-content-dimmed">{S.libraryEyebrow}</span>
                    <span className="text-sm font-semibold">{videos.length ? `${videos.length} ${VS_LOCALE === 'fr' ? 'vidéos récentes' : 'recent videos'}` : (VS_LOCALE === 'fr' ? 'Vidéos récentes' : 'Recent videos')}</span>
                </div>
                <button type="button" className={ROW_ICON_BUTTON} onClick={onRefresh} disabled={isLoading} title={S.refreshLibraryVideos}>
                    {isLoading ? <Spinner size={16} /> : <i className="ti ti-refresh"></i>}
                </button>
            </div>

            {error && (
                <div className="text-sm text-failure">
                    {error}
                </div>
            )}

            {!videos.length && !error && (
                <div className="text-sm text-content-dimmed">
                    {isLoading ? S.libraryVideoLoading : S.libraryVideoRefreshPrompt}
                </div>
            )}

            {videos.length > 0 && (
                <>
                    <input
                        type="text"
                        className="input input-sm"
                        autoComplete="off"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={S.libraryVideoSearch}
                        aria-label={S.libraryVideoSearchAriaLabel}
                    />
                    {!visibleVideos.length ? (
                        <div className="text-sm text-content-dimmed">
                            {S.libraryVideoNoMatch}
                        </div>
                    ) : (
                        <div className="grid grid-cols-3 gap-2">
                            {visibleVideos.map((video) => (
                                <div
                                    key={video.id}
                                    className={`relative group rounded-lg${selectedVideoId === video.id ? ' ring-2 ring-button' : ''}`}
                                >
                                    <button
                                        type="button"
                                        className="flex flex-col gap-1 w-full text-start"
                                        onClick={() => onUseVideo(video)}
                                        title={getLibraryVideoTitle(video)}
                                    >
                                        <video
                                            src={getLibraryVideoUrl(video)}
                                            muted
                                            playsInline
                                            poster={getLibraryVideoPoster(video)}
                                            preload="metadata"
                                            className="object-cover w-full rounded-lg aspect-square bg-line-dimmed"
                                        />
                                        <span className="text-xs truncate">{getLibraryVideoTitle(video)}</span>
                                        <span className="text-xs truncate text-content-dimmed">{formatLibraryVideoMeta(video)}</span>
                                    </button>
                                    <button
                                        type="button"
                                        className="hidden absolute top-2 justify-center items-center rounded-full group-hover:flex end-2 size-6 bg-button text-button-content"
                                        onClick={() => onPreviewVideo(video)}
                                        title={S.previewVideo}
                                    >
                                        <i className="ti ti-maximize"></i>
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                    {filteredVideos.length > LIBRARY_VIDEO_PAGE_SIZE && (
                        <div className="flex gap-2 justify-center items-center text-sm text-content-dimmed">
                            <button
                                type="button"
                                className={ROW_ICON_BUTTON}
                                onClick={() => setPage((current) => Math.max(0, current - 1))}
                                disabled={pageIndex === 0}
                                title={S.libraryPrevPage}
                            >
                                <i className="ti ti-chevron-left"></i>
                            </button>
                            <span>{pageIndex + 1} / {pageCount}</span>
                            <button
                                type="button"
                                className={ROW_ICON_BUTTON}
                                onClick={() => setPage((current) => Math.min(pageCount - 1, current + 1))}
                                disabled={pageIndex >= pageCount - 1}
                                title={S.libraryNextPage}
                            >
                                <i className="ti ti-chevron-right"></i>
                            </button>
                        </div>
                    )}
                </>
            )}
        </section>
    );
}

// The V5 label over its field. Only a lone native field sits inside the
// <label>: a label around buttons would pass every click to the first one.
function InspectorField({ children, label }) {
    const items = React.Children.toArray(children);
    const Wrapper = items.length === 1 && ['input', 'textarea', 'select', AvataSelect, RangeControl, VoiceSelector].includes(items[0]?.type) ? 'label' : 'div';

    return (
        <Wrapper className="flex flex-col gap-2 items-stretch font-normal">
            <span className="label">{label}</span>
            {items.map((child) => (
                React.isValidElement(child) && ['input', 'textarea', 'select'].includes(child.type)
                    ? React.cloneElement(child, { className: ['input', child.props.className].filter(Boolean).join(' ') })
                    : child
            ))}
        </Wrapper>
    );
}

function ValidationSummary({ issues, onSelectIssue }) {
    if (!issues.length) {
        return null;
    }

    return (
        <div className="flex flex-col gap-1">
            {issues.slice(0, 5).map((issue) => (
                <div className="flex gap-2 items-start px-3 py-2 box" key={`${issue.type}-${issue.nodeId || issue.edgeId}-${issue.message}`}>
                    <button
                        type="button"
                        className={`${ROW_ICON_BUTTON} text-alert`}
                        disabled={!issue.nodeId}
                        onClick={() => onSelectIssue?.(issue)}
                        title={issue.nodeId ? (VS_LOCALE === 'fr' ? 'Sélectionner le nœud' : 'Select node') : (VS_LOCALE === 'fr' ? 'Problème de connexion' : 'Connection issue')}
                    >
                        <i className="text-base ti ti-alert-square-rounded"></i>
                    </button>
                    <div className="flex flex-col gap-1 py-1 min-w-0 grow">
                        <span className="text-sm">{issue.message}</span>
                        <span className="text-xs text-content-dimmed">{formatValidationIssueTarget(issue)}</span>
                    </div>
                    <button
                        type="button"
                        className={ROW_ICON_BUTTON}
                        onClick={() => copyValidationIssue(issue)}
                        title={VS_LOCALE === 'fr' ? 'Copier les infos de débogage' : 'Copy issue debug info'}
                    >
                        <i className="text-base ti ti-copy"></i>
                    </button>
                </div>
            ))}
            {issues.length > 5 && (
                <p className="text-xs text-content-dimmed">{issues.length - 5} more issue{issues.length - 5 > 1 ? 's' : ''} hidden.</p>
            )}
        </div>
    );
}

function formatValidationIssueTarget(issue) {
    if (issue.nodeId) {
        return `${issue.nodeLabel || (VS_LOCALE === 'fr' ? 'Nœud' : 'Node')} (${issue.nodeRole || (VS_LOCALE === 'fr' ? 'nœud' : 'node')})`;
    }

    if (issue.edgeId) {
        return `${issue.sourceLabel || issue.sourceId || 'Source'} -> ${issue.targetLabel || issue.targetId || (VS_LOCALE === 'fr' ? 'Cible' : 'Target')}`;
    }

    return 'Flow';
}

function createValidationIssueLogItem(issue) {
    return {
        edgeId: issue.edgeId || null,
        message: issue.message || '',
        nodeId: issue.nodeId || null,
        target: formatValidationIssueTarget(issue),
        type: issue.type || 'validation_issue',
    };
}

async function copyValidationIssue(issue) {
    try {
        await navigator.clipboard.writeText(JSON.stringify({
            debug: issue.debug || {},
            edgeId: issue.edgeId || null,
            message: issue.message || '',
            nodeId: issue.nodeId || null,
            target: formatValidationIssueTarget(issue),
            type: issue.type || 'validation_issue',
        }, null, 2));
        toast.success((VS_LOCALE === 'fr' ? 'Infos de débogage copiées.' : 'Issue debug info copied.'));
    } catch (error) {
        toast.error((VS_LOCALE === 'fr' ? 'Impossible de copier les infos de débogage.' : 'Unable to copy issue debug info.'));
    }
}

const RUN_LOG_BADGES = { success: 'badge-success', warning: 'badge-alert', error: 'badge-failure' };

function RunLogPanel({ entries, onClear, onCopy }) {
    const logCount = entries.length ? (VS_LOCALE === 'fr' ? `${entries.length} entrée${entries.length > 1 ? 's' : ''}` : `${entries.length} logs`) : (VS_LOCALE === 'fr' ? '0 entrée' : '0 logs');

    return (
        <section className="flex flex-col gap-2">
            <div className="flex gap-2 justify-between items-center">
                <span className="label">
                    {S.runLog}
                    <span className="font-normal text-content-dimmed">{logCount}</span>
                </span>
                <div className="flex gap-1 items-center">
                    <button type="button" className={ROW_ICON_BUTTON} onClick={onCopy} disabled={!entries.length} title={VS_LOCALE === 'fr' ? 'Copier le debug' : 'Copy debug info'}>
                        <i className="text-base ti ti-copy"></i>
                    </button>
                    <button type="button" className={ROW_ICON_BUTTON} onClick={onClear} disabled={!entries.length} title={S.clearLog}>
                        <i className="text-base ti ti-trash"></i>
                    </button>
                </div>
            </div>

            {entries.length ? (
                <ul className="flex flex-col gap-1">
                    {entries.slice(0, 8).map((entry) => (
                        <li key={entry.id} className="flex flex-col gap-1 px-3 py-2 text-sm box" data-level={entry.level}>
                            <div className="flex gap-2 items-center">
                                <span className={`badge ${RUN_LOG_BADGES[entry.level] || ''}`.trim()}>{entry.level}</span>
                                <time className="text-xs ms-auto text-content-dimmed">{formatRunTime(entry.createdAt)}</time>
                            </div>
                            <span>{entry.message}</span>
                            {formatRunLogDetails(entry.details) && (
                                <span className="text-xs break-words text-content-dimmed">{formatRunLogDetails(entry.details)}</span>
                            )}
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-content-dimmed">{VS_LOCALE === 'fr' ? 'Aucun log.' : 'No logs.'}</p>
            )}
        </section>
    );
}

function RunHistory({ onCompareRun, onPreviewRun, onPromoteRun, runs }) {
    const normalizedRuns = normalizeRunHistory(runs);

    if (!normalizedRuns.length) {
        return null;
    }

    return (
        <div className="flex flex-col gap-2">
            <span className="label">{VS_LOCALE === 'fr' ? 'Générations' : 'Runs'}</span>
            {normalizedRuns.slice(0, 5).map((run) => {
                const icon = run.kind === 'video'
                    ? 'ti-video'
                    : run.kind === 'audio'
                        ? 'ti-speakerphone'
                        : 'ti-photo';

                return (
                    <div key={run.id} className={`flex gap-3 items-center px-3 py-2 box${run.active ? ' box-selected' : ''}`}>
                        <div className="flex overflow-hidden justify-center items-center rounded-lg size-12 shrink-0 bg-line-dimmed text-content-dimmed">
                            {run.url && run.kind === 'video' && <video src={run.url} muted className="object-cover w-full h-full" />}
                            {run.url && run.kind === 'image' && <img src={run.url} alt="" className="object-cover w-full h-full" />}
                            {(!run.url || run.kind === 'audio') && <i className={`text-xl ti ${icon}`}></i>}
                        </div>
                        <div className="flex flex-col min-w-0 grow">
                            <span className="flex gap-1 items-center text-xs text-content-dimmed">
                                {run.kind}
                                <span className="badge">{formatRunVersion(run)}</span>
                            </span>
                            <span className="text-sm truncate">{run.model || (VS_LOCALE === 'fr' ? 'Modèle' : 'Model')}</span>
                            <time className="text-xs text-content-dimmed">{formatRunTime(run.createdAt)}</time>
                        </div>
                        <div className="flex items-center shrink-0">
                            <button type="button" className={ROW_ICON_BUTTON} onClick={() => onPreviewRun(run)} disabled={!run.url} title={VS_LOCALE === 'fr' ? 'Ouvrir en grand' : 'Open large preview'}>
                                <i className="text-base ti ti-maximize"></i>
                            </button>
                            <button type="button" className={ROW_ICON_BUTTON} onClick={() => onCompareRun(run)} disabled={!run.url || run.kind === 'audio'} title={S.beforeAfterLabel}>
                                <i className="text-base ti ti-columns-2"></i>
                            </button>
                            <button type="button" className={ROW_ICON_BUTTON} onClick={() => onPromoteRun(run)} title={S.selectAsFinal}>
                                <i className="text-base ti ti-check"></i>
                            </button>
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

function RunComparison({
    nodeTitle,
    onCompareRun,
    onPreviewRun,
    onPromoteRun,
    runs,
    selectedRunId,
}) {
    const comparableRuns = useMemo(() => (
        normalizeRunHistory(runs).filter((run) => run?.url && ['image', 'video'].includes(run.kind))
    ), [runs]);
    const selectedRun = comparableRuns.find((run) => run.id === selectedRunId) || null;
    const selectedKindIsComparable = selectedRun
        ? comparableRuns.filter((run) => run.kind === selectedRun.kind).length >= 2
        : false;
    const preferredKind = selectedKindIsComparable
        ? selectedRun.kind
        : getFirstComparableRunKind(comparableRuns);
    const kindRuns = comparableRuns.filter((run) => run.kind === preferredKind);

    if (kindRuns.length < 2) {
        return null;
    }

    const activeRun = kindRuns.find((run) => run.active) || kindRuns[0];
    const comparisonRun = kindRuns.find((run) => run.id === selectedRunId && run.id !== activeRun.id)
        || kindRuns[1];

    return (
        <section className="flex flex-col gap-2">
            <div className="flex gap-2 justify-between items-center">
                <span className="label">
                    {__('Compare')}
                    <span className="font-normal text-content-dimmed">{preferredKind === 'video' ? __('Video results') : __('Image results')}</span>
                </span>
                <div className="tabs tabs-sm" aria-label={VS_LOCALE === 'fr' ? 'Générations comparables' : 'Comparable runs'}>
                    {kindRuns.slice(0, 5).map((run, index) => (
                        <button
                            key={run.id}
                            type="button"
                            className={run.id === comparisonRun.id ? 'active' : ''}
                            onClick={() => onCompareRun(run)}
                            title={VS_LOCALE === 'fr' ? `Comparer la génération ${run.kind === 'video' ? 'vidéo' : run.kind} ${index + 1}` : `Compare ${run.kind} run ${index + 1}`}
                        >
                            {formatRunVersion(run).replace(/^v/, '')}
                        </button>
                    ))}
                </div>
            </div>

            <div className="grid grid-cols-2 gap-2">
                <RunComparisonCard
                    label={S.selectedFinalLabel}
                    nodeTitle={nodeTitle}
                    run={activeRun}
                    selected
                    onPreviewRun={onPreviewRun}
                    onPromoteRun={onPromoteRun}
                />
                <RunComparisonCard
                    label={S.beforeAfterLabel}
                    nodeTitle={nodeTitle}
                    run={comparisonRun}
                    onPreviewRun={onPreviewRun}
                    onPromoteRun={onPromoteRun}
                />
            </div>
        </section>
    );
}

function RunComparisonCard({
    label,
    nodeTitle,
    onPreviewRun,
    onPromoteRun,
    run,
    selected = false,
}) {
    if (!run) {
        return null;
    }

    const prompt = summarizeText(run.prompt || run.resource?.params?.prompt || '', 118);

    return (
        <article className={`flex flex-col gap-2 p-2 box${selected ? ' box-selected' : ''}`}>
            <div className="overflow-hidden rounded-lg aspect-square bg-line-dimmed">
                {run.kind === 'video' ? (
                    <video src={run.url} poster={run.resource?.cover_image?.url} muted className="object-cover w-full h-full" />
                ) : (
                    <img src={run.url} alt="" className="object-cover w-full h-full" />
                )}
            </div>

            <div className="flex flex-col gap-1 px-1 min-w-0">
                <span className="text-xs text-content-dimmed">{label} · {formatRunVersion(run)}</span>
                <span className="text-sm truncate">{run.model || __('Model not recorded')}</span>
                <p className="text-xs text-content-dimmed line-clamp-2">{prompt || (VS_LOCALE === 'fr' ? `Sortie de ${nodeTitle}` : `${nodeTitle} output`)}</p>
                <time className="text-xs text-content-dimmed">{formatRunTime(run.createdAt)}</time>
            </div>

            <div className="flex flex-col gap-1">
                <button type="button" className="button button-xs button-dimmed" onClick={() => onPreviewRun(run)}>
                    <i className="ti ti-maximize"></i>
                    {__('Preview')}
                </button>
                <button type="button" className="button button-xs" onClick={() => onPromoteRun(run)} disabled={selected}>
                    <i className="ti ti-check"></i>
                    {selected ? S.selectedFinal : S.selectAsFinal}
                </button>
            </div>
        </article>
    );
}

function VisualStudioModelPickerModal({ activeModel, adapters, kind, nodeRole, onSelect, onTogglePin }) {
    // The V5 models modal (snippets/models-modal.twig), the one the Studios
    // show too: search, a two-column grid of boxes, pin, upgrade, details.
    // The adapters arrive sorted the V5 way (granted, pinned, rank).
    const [query, setQuery] = useState('');
    const workflowTabs = useMemo(() => visualWorkflowTabs(kind), [kind]);
    const workflow = visualWorkflowForNode({ data: { role: nodeRole || '' } }, kind);
    const visible = useMemo(() => visibleStudioAdapters(adapters), [adapters]);
    const nameOf = (adapter) => workflowAdapterDisplayName(adapter, workflow, workflowTabs, kind);
    const needle = query.trim().toLowerCase();
    const shown = visible.filter((adapter) => modelPicker.searchAdapter(query, adapter)
        || nameOf(adapter).toLowerCase().includes(needle));

    useEffect(() => setQuery(''), [adapters, kind, nodeRole]);

    return (
        <modal-element name="visual-studio-models">
            <form
                className="flex flex-col gap-8 modal"
                onSubmit={(event) => {
                    event.preventDefault();
                    window.modal?.close();
                }}
            >
                <div className="flex justify-between items-center">
                    <h2 className="text-xl">{S.pickerTitle}</h2>
                    <ModalClose />
                </div>

                <div className="flex flex-col gap-2">
                    <input
                        type="text"
                        className="mt-2 input"
                        placeholder={S.pickerSearch}
                        aria-label={S.pickerSearch}
                        autoComplete="off"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                    />

                    <div className="scroll-area">
                        {shown.length === 0 && (
                            <p className="py-4 text-sm text-content-dimmed">
                                {VS_LOCALE === 'fr' ? 'Aucun modèle ne correspond.' : 'No matching models.'}
                            </p>
                        )}

                        <div className="grid grid-cols-2 gap-1">
                            {shown.map((adapter) => {
                                const { model } = adapter;
                                const name = nameOf(adapter);

                                return (
                                    <div className={`relative flex group${model.granted ? '' : ' opacity-50 hover:opacity-100'}`} key={`${adapter.key}-${model.key}`}>
                                        <button
                                            type="button"
                                            className={`box w-full flex flex-col text-start gap-4${model.key === activeModel ? ' box-selected' : ''}`}
                                            onClick={() => model.granted && onSelect(kind, model.key)}
                                        >
                                            <div className="flex items-center gap-2">
                                                <ModelAvatar adapter={adapter} className="contain avatar-outline" />

                                                <div className="flex flex-col">
                                                    <h3 className="text-sm line-clamp-1" title={name}>{name}</h3>
                                                    <div className="text-xs text-content-dimmed line-clamp-1">{model.provider?.name || adapter.name}</div>
                                                </div>
                                            </div>

                                            {model.description && (
                                                <p className="text-xs text-content-dimmed line-clamp-3">{model.description}</p>
                                            )}

                                            <div className="flex items-center gap-1 mt-auto">
                                                {model.attributes?.preview && (
                                                    <i className="ti ti-test-pipe text-content-dimmed hover:text-content" data-tooltip={VS_LOCALE === 'fr' ? 'Expérimental' : 'Experimental'}></i>
                                                )}
                                                {model.attributes?.turbo && (
                                                    <i className="ti ti-progress-bolt text-content-dimmed hover:text-content" data-tooltip={VS_LOCALE === 'fr' ? 'Optimisé pour la vitesse' : 'Optimized for speed'}></i>
                                                )}
                                            </div>

                                            {!model.granted && (
                                                <span className="flex items-center w-full gap-1">
                                                    <i className="ti ti-diamond"></i>
                                                    <span className="text-xs">{S.upgradePlan}</span>
                                                </span>
                                            )}
                                        </button>

                                        {model.granted && (
                                            <button
                                                type="button"
                                                className={`ti ${adapter.pinned ? 'ti-pinned-filled' : 'ti-pin opacity-0 group-hover:opacity-100'} text-base text-content-dimmed hover:text-content absolute top-7 right-4`}
                                                title={adapter.pinned ? (VS_LOCALE === 'fr' ? 'Désépingler' : 'Unpin') : (VS_LOCALE === 'fr' ? 'Épingler' : 'Pin')}
                                                onClick={() => onTogglePin(adapter)}
                                            ></button>
                                        )}

                                        {!model.granted && <a href="app/billing" className="full"></a>}

                                        <a
                                            href={`app/models/?model=${encodeURIComponent(model.key)}`}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="ti ti-arrow-up-right absolute bottom-4 text-content-dimmed hover:text-content right-4 transition-all invisible group-hover:visible translate-y-2 -translate-x-2 group-hover:translate-y-0 group-hover:translate-x-0 group-hover:delay-1000"
                                            title={VS_LOCALE === 'fr' ? 'Voir les détails du modèle' : 'View model details'}
                                        ></a>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </div>
            </form>
        </modal-element>
    );
}

/** The V5 modal-close.twig. */
function ModalClose({ disabled = false, onClick = () => window.modal?.close() }) {
    return (
        <button
            type="button"
            className={MODAL_CLOSE}
            aria-label={VS_LOCALE === 'fr' ? 'Fermer' : 'Close'}
            disabled={disabled}
            onClick={onClick}
        >
            <i className="text-xl ti ti-x"></i>
        </button>
    );
}

function shouldShowVisualModelParam(field, params = {}) {
    const meta = describeModelParam(field);
    if (meta.hidden) {
        return false;
    }

    if (field.key === 'voice_mode') {
        return isTruthyModelParam(params.generate_audio);
    }

    return true;
}

function isTruthyModelParam(value) {
    return value === true || value === 1 || value === '1' || value === 'true';
}

function ModelParamField({ field, kind, onChange, onChangeParams, value }) {
    // The studios' snippets/model-param-field.twig, in React: a field with
    // choices is the V5 row of option buttons (click the active one again
    // for Auto — updateParam toggles it off), the rest are V5 inputs.
    const meta = describeModelParam(field);
    const type = field.type || 'string';

    if (meta.hidden) {
        return null;
    }

    const options = meta.control === 'voice' ? [] : paramOptions(field);
    const isOn = value === true || value === 'true' || value === 1 || value === '1';
    const showRange = meta.control === 'slider' && options.length === 0 && field.min !== undefined && field.max !== undefined;

    return (
        <div className="flex flex-col gap-2">
            {(meta.control !== 'toggle' || options.length > 0) && (
                <label>
                    <i className={`text-xl ti ${meta.icon}`}></i>
                    <span>{meta.label}</span>
                </label>
            )}

            {options.length > 0 ? (
                <OptionButtons options={options} value={value} onSelect={(next) => onChange(field.key, next)} />
            ) : meta.control === 'voice' ? (
                <ModelParamVoiceControl field={field} value={value} onChangeParams={onChangeParams} />
            ) : meta.control === 'toggle' ? (
                <label className="flex gap-4 justify-between items-center cursor-pointer">
                    <span className="flex gap-2 items-center font-semibold">
                        <i className={`text-xl ti ${meta.icon}`}></i>
                        <span>{meta.label}</span>
                    </span>

                    <input type="checkbox" className="hidden peer" checked={isOn} onChange={() => onChange(field.key, !isOn)} />
                    <span className="block relative w-10 h-6 rounded-3xl transition-all shrink-0 bg-line peer-checked:bg-success after:h-5 after:w-5 after:top-0.5 after:absolute after:left-0 after:ms-0.5 after:transition-all after:rounded-full after:bg-white peer-checked:after:left-4"></span>
                </label>
            ) : ['slider', 'number', 'stepper'].includes(meta.control) ? (
                <input
                    type="number"
                    className="input"
                    autoComplete="off"
                    min={field.min ?? undefined}
                    max={field.max ?? undefined}
                    step={field.step || (type === 'integer' ? 1 : 'any')}
                    placeholder={field.placeholder ?? ''}
                    value={value ?? ''}
                    onChange={(event) => onChange(field.key, event.target.value === '' ? null : Number(event.target.value))}
                />
            ) : meta.control === 'seed' ? (
                <ModelParamSeed field={field} value={value} onChange={onChange} />
            ) : meta.control === 'color' ? (
                <ModelParamColor field={field} meta={meta} value={value} onChange={onChange} />
            ) : meta.control === 'color-list' ? (
                <ModelParamColorList field={field} meta={meta} value={value} onChange={onChange} />
            ) : meta.control === 'custom-size' ? (
                <ModelParamCustomSize field={field} value={value} onChange={onChange} />
            ) : meta.control === 'loras' ? (
                <ModelParamLoras field={field} value={value} onChange={onChange} />
            ) : meta.control === 'chips' ? (
                <ModelParamChips field={field} meta={meta} value={value} onChange={onChange} />
            ) : meta.control === 'timeline' ? (
                <ModelParamTimeline field={field} value={value} onChange={onChange} />
            ) : meta.control === 'elements' ? (
                <ModelParamElements field={field} value={value} onChange={onChange} />
            ) : meta.control === 'json' ? (
                <textarea
                    className="font-mono text-sm input"
                    rows={4}
                    autoComplete="off"
                    placeholder={field.placeholder || '[]'}
                    value={typeof value === 'object' && value !== null ? JSON.stringify(value, null, 2) : (value ?? '')}
                    onChange={(event) => onChange(field.key, event.target.value)}
                />
            ) : (
                <input
                    type="text"
                    className="input"
                    autoComplete="off"
                    placeholder={field.placeholder || meta.label}
                    value={value ?? ''}
                    onChange={(event) => onChange(field.key, event.target.value)}
                />
            )}

            {(meta.help || showRange) && (
                <ul className="info">
                    {showRange && (
                        <li>{`${meta.minLabel ? `${meta.minLabel} ` : ''}${field.min} – ${field.max}${meta.maxLabel ? ` ${meta.maxLabel}` : ''}`}</li>
                    )}
                    {meta.help && <li>{meta.help}</li>}
                </ul>
            )}
        </div>
    );
}

function ModelParamVoiceControl({ field, value, onChangeParams }) {
    const [voices, setVoices] = useState(null);
    const [loadingVoices, setLoadingVoices] = useState(false);
    const [preparing, setPreparing] = useState(false);
    const [status, setStatus] = useState('idle');
    const [error, setError] = useState('');
    const [avataworkVoiceId, setAvataworkVoiceId] = useState('');
    const [recording, setRecording] = useState(false);
    const [recordingPaused, setRecordingPaused] = useState(false);
    const [recordingTime, setRecordingTime] = useState('00:00');
    const [recordingSeconds, setRecordingSeconds] = useState(0);
    const [recordingLevel, setRecordingLevel] = useState(0);
    const [recordedFile, setRecordedFile] = useState(null);
    const [recordedUrl, setRecordedUrl] = useState('');
    const [consent, setConsent] = useState(false);
    const recorderRef = useRef(null);
    const chunksRef = useRef([]);
    const recordingMimeTypeRef = useRef('');
    const recordingStreamRef = useRef(null);
    const recordingTimerRef = useRef(null);
    const audioContextRef = useRef(null);
    const analyserRef = useRef(null);
    const animationFrameRef = useRef(null);
    const pausedRef = useRef(false);
    const mode = value || 'auto';
    const options = field.options?.length ? field.options : VOICE_MODE_OPTIONS;

    const cleanupRecording = useCallback(() => {
        setRecording(false);
        setRecordingPaused(false);
        pausedRef.current = false;
        setRecordingLevel(0);

        if (recordingTimerRef.current) {
            clearInterval(recordingTimerRef.current);
            recordingTimerRef.current = null;
        }

        if (animationFrameRef.current) {
            cancelAnimationFrame(animationFrameRef.current);
            animationFrameRef.current = null;
        }

        if (recordingStreamRef.current) {
            recordingStreamRef.current.getTracks().forEach((track) => track.stop());
            recordingStreamRef.current = null;
        }

        if (audioContextRef.current) {
            audioContextRef.current.close().catch(() => {});
            audioContextRef.current = null;
            analyserRef.current = null;
        }
    }, []);

    const discardRecording = useCallback(() => {
        setRecordedFile(null);
        setRecordedUrl((current) => {
            if (current) {
                URL.revokeObjectURL(current);
            }
            return '';
        });
        setRecordingTime('00:00');
        setRecordingSeconds(0);
        onChangeParams?.({ voice_source_id: null });
        setStatus((current) => (mode === 'record' ? 'pending' : current));
    }, [mode, onChangeParams]);

    useEffect(() => () => cleanupRecording(), [cleanupRecording]);

    useEffect(() => () => {
        if (recordedUrl) {
            URL.revokeObjectURL(recordedUrl);
        }
    }, [recordedUrl]);

    const loadVoices = useCallback(() => {
        if (voices || loadingVoices) {
            return;
        }

        setLoadingVoices(true);
        api.get('/voices', { limit: 100 })
            .then((response) => setVoices(response.data?.data || []))
            .catch(() => {
                setVoices([]);
                setError((VS_LOCALE === 'fr' ? 'Impossible de charger les voix.' : 'Unable to load voices.'));
            })
            .finally(() => setLoadingVoices(false));
    }, [loadingVoices, voices]);

    const setMode = useCallback((nextMode) => {
        setError('');
        setStatus(nextMode === 'auto' ? 'idle' : 'pending');
        onChangeParams?.({
            voice_mode: nextMode,
            voice_source_id: null,
        });

        if (nextMode === 'avatawork') {
            loadVoices();
        }
    }, [loadVoices, onChangeParams]);

    const prepare = useCallback(async (nextMode, payload) => {
        // g01: cloning a person's voice needs their consent, checked again by the server.
        const cloning = nextMode === 'record' || nextMode === 'upload';
        if (cloning && !consent) {
            toast.error(__('Confirm that this voice is yours, or that you have the person’s written consent, before cloning it.'));
            return;
        }
        payload = { ...payload, consent: cloning };
        setPreparing(true);
        setStatus('preparing');
        setError('');

        try {
            const prepared = await prepareKlingVoiceSample(nextMode, payload);
            onChangeParams?.({
                voice_mode: nextMode,
                voice_source_id: prepared.id,
            });
            setStatus('ready');
        } catch (prepareError) {
            onChangeParams?.({ voice_source_id: null });
            setStatus('error');
            const message = prepareError.message || __('Couldn’t prepare the voice.');
            setError(message);
            toast.error(message);
        } finally {
            setPreparing(false);
        }
    }, [onChangeParams, consent]);

    const chooseAvataworkVoice = useCallback((voiceId) => {
        setAvataworkVoiceId(voiceId);
        if (!voiceId) {
            onChangeParams?.({ voice_mode: 'avatawork', voice_source_id: null });
            setStatus('pending');
            return;
        }

        prepare('avatawork', { voiceId });
    }, [onChangeParams, prepare]);

    const prepareUpload = useCallback((event) => {
        const file = event.target.files?.[0] || null;
        event.target.value = '';
        if (!file) {
            return;
        }

        if (!isAudioSampleFile(file)) {
            toast.error((VS_LOCALE === 'fr' ? 'Choisissez un fichier audio.' : 'Please choose an audio file.'));
            return;
        }

        prepare('upload', { file, label: file.name?.replace(/\.[^.]+$/, '') || null });
    }, [prepare]);

    const setupLevelMeter = useCallback((stream) => {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (!AudioContextClass) {
            return;
        }

        audioContextRef.current = new AudioContextClass();
        if (audioContextRef.current.state === 'suspended') {
            audioContextRef.current.resume();
        }

        const source = audioContextRef.current.createMediaStreamSource(stream);
        analyserRef.current = audioContextRef.current.createAnalyser();
        analyserRef.current.fftSize = 32;
        source.connect(analyserRef.current);

        const data = new Uint8Array(analyserRef.current.frequencyBinCount);
        const loop = () => {
            if (!recorderRef.current || !analyserRef.current) {
                return;
            }

            analyserRef.current.getByteFrequencyData(data);
            const average = data.slice(0, 10).reduce((sum, item) => sum + item, 0) / 10;
            setRecordingLevel(pausedRef.current ? 0 : Math.min(1, average / 180));
            animationFrameRef.current = requestAnimationFrame(loop);
        };

        loop();
    }, []);

    const startRecording = useCallback(() => {
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            toast.error((VS_LOCALE === 'fr' ? 'L’enregistrement audio n’est pas pris en charge par ce navigateur.' : 'Audio recording is not supported in this browser.'));
            return;
        }

        navigator.mediaDevices.getUserMedia({ audio: true })
            .then((stream) => {
                const mimeType = supportedAudioRecordingMimeType();
                if (!mimeType) {
                    stream.getTracks().forEach((track) => track.stop());
                    toast.error((VS_LOCALE === 'fr' ? 'L’enregistrement audio n’est pas pris en charge par ce navigateur.' : 'Audio recording is not supported in this browser.'));
                    return;
                }

                let recorder;
                try {
                    recorder = new MediaRecorder(stream, {
                        mimeType,
                        audioBitsPerSecond: 32000,
                    });
                } catch {
                    stream.getTracks().forEach((track) => track.stop());
                    toast.error((VS_LOCALE === 'fr' ? 'Impossible de démarrer l’enregistrement audio.' : 'Could not start audio recording.'));
                    return;
                }

                discardRecording();
                recorderRef.current = recorder;
                recordingStreamRef.current = stream;
                recordingMimeTypeRef.current = mimeType;
                chunksRef.current = [];
                pausedRef.current = false;
                setRecording(true);
                setRecordingPaused(false);
                setRecordingSeconds(0);
                setRecordingTime('00:00');
                setRecordingLevel(0);
                recordingTimerRef.current = setInterval(() => {
                    setRecordingSeconds((current) => {
                        if (pausedRef.current) {
                            return current;
                        }

                        const next = current + 1;
                        setRecordingTime(formatRecordingTime(next));
                        if (next >= 30 && recorderRef.current?.state !== 'inactive') {
                            toast.show((VS_LOCALE === 'fr' ? 'Enregistrement arrêté : l’échantillon vocal est limité à 30 secondes.' : 'Recording stopped at the 30 second voice sample limit.'), 'ti ti-microphone');
                            recorderRef.current.stop();
                            cleanupRecording();
                        }
                        return next;
                    });
                }, 1000);
                setupLevelMeter(stream);

                recorder.ondataavailable = (event) => {
                    if (event.data?.size) {
                        chunksRef.current.push(event.data);
                    }
                };

                recorder.onstop = async () => {
                    cleanupRecording();

                    try {
                        const type = String(recordingMimeTypeRef.current || mimeType).split(';')[0] || 'audio/webm';
                        const blob = new Blob(chunksRef.current, { type });
                        const file = new File([blob], `voice-sample-${Date.now()}.${audioRecordingExtension(type)}`, { type });
                        setRecordedFile(file);
                        setRecordedUrl((current) => {
                            if (current) {
                                URL.revokeObjectURL(current);
                            }
                            return URL.createObjectURL(file);
                        });
                        setStatus('pending');
                    } catch {
                        setStatus('error');
                        setError((VS_LOCALE === 'fr' ? 'Impossible de traiter l’enregistrement.' : 'Unable to process the recording.'));
                    }
                };

                recorder.start();
            })
            .catch(() => toast.error((VS_LOCALE === 'fr' ? 'Impossible d’accéder au micro.' : 'Could not access the microphone.')));
    }, [cleanupRecording, discardRecording, setupLevelMeter]);

    const stopRecording = useCallback(() => {
        if (recording && recorderRef.current) {
            recorderRef.current.stop();
            cleanupRecording();
        }
    }, [cleanupRecording, recording]);

    const pauseRecording = useCallback(() => {
        if (recorderRef.current?.state === 'recording') {
            recorderRef.current.pause();
            pausedRef.current = true;
            setRecordingPaused(true);
            setRecordingLevel(0);
        }
    }, []);

    const resumeRecording = useCallback(() => {
        if (recorderRef.current?.state === 'paused') {
            recorderRef.current.resume();
            pausedRef.current = false;
            setRecordingPaused(false);
        }
    }, []);

    const statusLabel = status === 'preparing'
        ? __('Preparing voice')
        : status === 'ready'
            ? __('Voice ready')
            : status === 'error'
                ? __('Couldn’t prepare the voice')
                : '';
    const statusIcon = status === 'preparing'
        ? '' // drawn as <Spinner>
        : status === 'ready'
            ? 'ti-circle-check'
            : status === 'error'
                ? 'ti-alert-square-rounded'
                : 'ti-microphone';

    // Where the audio's voice comes from: the V5 selectable boxes, as in
    // the studios' model-param-field.twig.
    return (
        <div className="flex flex-col gap-1" role="radiogroup" aria-label={VS_LOCALE === 'fr' ? 'Source de la voix' : 'Voice source'}>
            {options.map((option) => {
                const selected = mode === option.value;

                return (
                    <div className={`flex flex-col gap-3 box${selected ? ' box-selected' : ''}`} key={option.value}>
                        <button type="button" className="flex gap-3 items-start text-start" role="radio" aria-checked={selected} onClick={() => setMode(option.value)}>
                            <i className={`text-xl ti ${option.icon || getVoiceModeIcon(option.value)}`}></i>
                            <span className="min-w-0 grow">
                                <span className="block text-sm font-semibold">{getVoiceModeLabel(option)}</span>
                                <span className="block text-xs text-content-dimmed">{getVoiceModeDescription(option)}</span>
                            </span>
                            {selected && <i className="ti ti-check text-success"></i>}
                        </button>

                        {selected && mode === 'avatawork' && (
                            <select className="input" disabled={loadingVoices || preparing} value={avataworkVoiceId} onFocus={loadVoices} onChange={(event) => chooseAvataworkVoice(event.target.value)}>
                                <option value="">{loadingVoices ? __('Loading voices...') : __('Choose an Avatawork voice')}</option>
                                {(voices || []).map((voice) => (
                                    <option key={voice.id} value={voice.id}>{voice.name || (VS_LOCALE === 'fr' ? `Voix ${VS_PRODUCT}` : `${VS_PRODUCT} voice`)}</option>
                                ))}
                            </select>
                        )}

                        {selected && mode === 'record' && (
                            <div className="flex flex-col gap-2">
                                {!recording && !recordedFile && (
                                    <button type="button" className="button button-sm button-dimmed" onClick={startRecording} disabled={preparing}>
                                        <i className="ti ti-microphone"></i>
                                        {__('Start recording')}
                                    </button>
                                )}

                                {recording && (
                                    <div className="flex gap-2 items-center">
                                        <i className="animate-pulse ti ti-point-filled text-failure"></i>
                                        <span className="text-sm tabular-nums">{recordingTime}</span>
                                        <div className="overflow-hidden h-1.5 rounded-full grow bg-line">
                                            <div className="h-full transition-all bg-content" style={{ width: `${Math.round(recordingLevel * 100)}%` }}></div>
                                        </div>
                                        <button type="button" className={ROW_ICON_BUTTON} onClick={recordingPaused ? resumeRecording : pauseRecording} title={VS_LOCALE === 'fr' ? 'Pause / reprise' : 'Pause / resume'}>
                                            <i className={`text-xl ti ${recordingPaused ? 'ti-player-play-filled' : 'ti-player-pause-filled'}`}></i>
                                        </button>
                                        <button type="button" className="p-0 rounded-xl size-8 button" onClick={stopRecording} title={VS_LOCALE === 'fr' ? 'Arrêter l’enregistrement' : 'Stop recording'}>
                                            <i className="ti ti-player-stop-filled"></i>
                                        </button>
                                    </div>
                                )}

                                {recordedFile && !recording && (
                                    <div className="flex flex-col gap-2">
                                        <x-wave src={recordedUrl} className="flex gap-2 items-center group">
                                            <button type="button" play-pause="" className="text-content-dimmed">
                                                <i className="text-2xl ti ti-player-play-filled group-[[state=loading]]:hidden group-[[state=loaded]]:hidden group-[[state=playing]]:hidden"></i>
                                                <i className="hidden text-2xl ti ti-player-pause-filled group-[[state=playing]]:block"></i>
                                                <i className="hidden text-2xl animate-spin ti ti-loader-2 group-[[state=loading]]:block group-[[state=loaded]]:block"></i>
                                            </button>
                                            <span process="" className="text-xs text-content-dimmed w-9 group-[[state=loading]]:hidden">00:00</span>
                                            <div className="h-10 grow" wave=""></div>
                                            <span duration="" className="text-xs text-content-dimmed w-9 group-[[state=loading]]:hidden">00:00</span>
                                        </x-wave>

                                        <div className="flex flex-wrap gap-2 items-center">
                                            <button type="button" className="button button-sm button-dimmed" onClick={startRecording} disabled={preparing}>
                                                <i className="ti ti-refresh"></i>
                                                {__('Redo')}
                                            </button>
                                            <button
                                                type="button"
                                                className="button button-sm"
                                                onClick={() => prepare('record', { file: recordedFile, label: (VS_LOCALE === 'fr' ? 'Voix enregistrée' : 'Recorded voice') })}
                                                disabled={preparing || recordingSeconds < 5}
                                            >
                                                <i className="ti ti-check"></i>
                                                {__('Use recording')}
                                            </button>
                                            <button type="button" className={ROW_ICON_BUTTON} onClick={discardRecording} title={VS_LOCALE === 'fr' ? 'Supprimer l’enregistrement' : 'Remove recording'}>
                                                <i className="text-xl ti ti-trash"></i>
                                            </button>
                                        </div>

                                        {recordingSeconds < 5 && (
                                            <ul className="info"><li>{__('Minimum 5 seconds')}</li></ul>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}

                        {selected && mode === 'upload' && (
                            <div>
                                <input
                                    type="file"
                                    id="avs-kling-voice-upload"
                                    className="hidden"
                                    accept="audio/mpeg,audio/mp3,audio/wav,audio/x-wav,audio/m4a,audio/aac,audio/ogg,.mp3,.wav,.m4a,.aac,.ogg"
                                    onChange={prepareUpload}
                                />
                                <label htmlFor="avs-kling-voice-upload" className={`cursor-pointer button button-sm button-dimmed${preparing ? ' opacity-50 pointer-events-none' : ''}`}>
                                    <i className="ti ti-upload"></i>
                                    {VS_LOCALE === 'fr' ? 'Choisir un audio' : 'Choose audio'}
                                </label>
                            </div>
                        )}

                        {selected && (mode === 'record' || mode === 'upload') && (
                            <label className="flex gap-2 items-start text-xs font-normal text-content-dimmed">
                                <input type="checkbox" className="mt-0.5" checked={consent} onChange={(event) => setConsent(event.target.checked)} />
                                <span>{__('This is my voice, and I consent to it being cloned, or I am an intermediary or representative for the person to whom this voice belongs, and I have received explicit written consent to clone it for their use.')}</span>
                            </label>
                        )}

                        {selected && mode !== 'auto' && statusLabel && (
                            <div className={`flex gap-2 items-center text-sm ${status === 'error' ? 'text-failure' : 'text-content-dimmed'}`}>
                                {status === 'preparing' ? <Spinner size={16} /> : <i className={`ti ${statusIcon}`}></i>}
                                <span>{statusLabel}</span>
                                {status === 'error' && mode === 'avatawork' && avataworkVoiceId && (
                                    <button type="button" className="button button-xs button-dimmed" onClick={() => chooseAvataworkVoice(avataworkVoiceId)}>
                                        {VS_LOCALE === 'fr' ? 'Réessayer' : 'Retry'}
                                    </button>
                                )}
                                {error && <span className="text-xs">{error}</span>}
                            </div>
                        )}
                    </div>
                );
            })}
        </div>
    );
}

// V5 has no slider: a bounded number is drawn the way the studios draw
// one, an `.input` with its range said below.
function RangeControl({ min = 0, max = 100, step = undefined, suffix = '', value = 0, onChange }) {
    const numericValue = Number.isFinite(Number(value)) ? Number(value) : Number(min) || 0;

    return (
        <div className="flex flex-col gap-2">
            <input
                type="number"
                className="input nodrag"
                min={min}
                max={max}
                step={step}
                value={numericValue}
                onChange={(event) => {
                    if (event.target.value !== '') {
                        onChange(Math.min(Number(max), Math.max(Number(min), Number(event.target.value))));
                    }
                }}
            />
            <ul className="info"><li>{`${min} – ${max}${suffix}`}</li></ul>
        </div>
    );
}

// The V5 option buttons (the options modal of Imagine and Video): the
// active one filled, a second click on it goes back to Auto.
function OptionButtons({ onSelect, options, value }) {
    return (
        <div className="flex flex-wrap gap-1 items-center">
            {options.map((option) => {
                const active = value !== undefined && value !== null && value !== '' && modelParamEquals(value, option.value);

                return (
                    <button
                        type="button"
                        key={String(option.value)}
                        className={`flex gap-2 items-center px-3 py-1 text-base rounded-lg nodrag ${active ? 'bg-button text-button-content' : 'bg-transparent hover:bg-intermediate border border-line'}`}
                        aria-pressed={active ? 'true' : 'false'}
                        onClick={() => onSelect(option.value)}
                    >
                        <span>{option.label}</span>
                    </button>
                );
            })}
        </div>
    );
}

function ModelParamSeed({ field, value, onChange }) {
    const [locked, setLocked] = useState(false);

    return (
        <div className="flex items-center gap-2">
            <input
                type="number"
                className="input"
                autoComplete="off"
                placeholder={field.placeholder || (VS_LOCALE === 'fr' ? 'Aléatoire' : 'Random')}
                min={field.min ?? undefined}
                max={field.max ?? undefined}
                disabled={locked}
                value={value ?? ''}
                onChange={(event) => onChange(field.key, event.target.value === '' ? null : Number(event.target.value))}
            />
            <button
                type="button"
                className="p-0 w-12 shrink-0 button button-dimmed"
                disabled={locked}
                title={VS_LOCALE === 'fr' ? 'Tirer au hasard' : 'Randomize'}
                onClick={() => onChange(field.key, randomSeed(field))}
            >
                <i className="text-xl ti ti-dice-5"></i>
            </button>
            <button
                type="button"
                className={`p-0 w-12 shrink-0 button${locked ? '' : ' button-dimmed'}`}
                aria-pressed={locked ? 'true' : 'false'}
                title={VS_LOCALE === 'fr' ? 'Verrouiller la seed' : 'Lock seed'}
                onClick={() => setLocked((current) => !current)}
            >
                <i className={`text-xl ti ${locked ? 'ti-lock' : 'ti-lock-open'}`}></i>
            </button>
        </div>
    );
}

// A colour: the round swatch of the V5 preset form (admin/preset.twig),
// with the colour input stretched under it, and its hex beside.
function ColorSwatch({ className = 'size-8', label, onChange, value }) {
    return (
        <div className={`flex overflow-hidden relative justify-center items-center rounded-full border border-line ${className}`}>
            <input
                type="color"
                className="w-[300%] h-[300%] absolute -top-full -start-full rounded-full border-none cursor-pointer appearance-none"
                value={value}
                aria-label={label}
                onChange={(event) => onChange(event.target.value)}
            />
        </div>
    );
}

function ModelParamColor({ field, meta, value, onChange }) {
    const color = parseJsonParam(value, null);
    const hex = rgbToHex(color);

    return (
        <div className="relative">
            <div className="absolute top-1/2 -translate-y-1/2 start-3">
                <ColorSwatch className="size-6" label={meta.label} value={hex} onChange={(next) => onChange(field.key, hexToRgb(next))} />
            </div>

            <input
                type="text"
                className="ps-12 input"
                autoComplete="off"
                maxLength={7}
                placeholder={VS_LOCALE === 'fr' ? 'Par défaut' : 'Default'}
                defaultValue={color ? hex : ''}
                key={color ? hex : 'empty'}
                onBlur={(event) => {
                    const next = event.target.value.trim();
                    onChange(field.key, /^#[0-9a-f]{6}$/i.test(next) ? hexToRgb(next) : null);
                }}
            />
        </div>
    );
}

function ModelParamColorList({ field, meta, value, onChange }) {
    const colors = parseJsonParam(value, []);
    const commit = (list) => onChange(field.key, list.length ? list : null);

    return (
        <div className="flex flex-wrap gap-2 items-center">
            {colors.map((color, index) => (
                <div className="relative group" key={index}>
                    <ColorSwatch
                        label={`${meta.label} ${index + 1}`}
                        value={rgbToHex(color)}
                        onChange={(next) => commit(colors.map((item, i) => (i === index ? hexToRgb(next) : item)))}
                    />
                    <button
                        type="button"
                        className="hidden absolute top-0 justify-center items-center rounded-full border translate-x-1/2 -translate-y-1/2 end-0 size-4 bg-main border-main text-content-dimmed hover:text-content group-hover:flex"
                        title={`${VS_LOCALE === 'fr' ? 'Retirer la couleur' : 'Remove color'} ${index + 1}`}
                        onClick={() => commit(colors.filter((item, i) => i !== index))}
                    >
                        <i className="text-xl ti ti-circle-x-filled"></i>
                    </button>
                </div>
            ))}
            <button
                type="button"
                className="flex justify-center items-center rounded-full border border-dashed size-8 border-line text-content-dimmed hover:bg-intermediate hover:text-content"
                title={VS_LOCALE === 'fr' ? 'Ajouter' : 'Add'}
                onClick={() => commit([...colors, { r: 255, g: 255, b: 255 }])}
            >
                <i className="ti ti-plus"></i>
            </button>
        </div>
    );
}

function ModelParamCustomSize({ field, value, onChange }) {
    const size = parseJsonParam(value, {}) || {};

    const update = (dimension, raw) => {
        const next = { ...size };
        const parsed = raw === '' ? undefined : Number(raw);

        if (parsed === undefined || Number.isNaN(parsed)) {
            delete next[dimension];
        } else {
            next[dimension] = parsed;
        }

        onChange(field.key, Object.keys(next).length ? next : null);
    };

    return (
        <div className="grid grid-cols-2 gap-2">
            <input type="number" className="input" autoComplete="off" min="1" placeholder={VS_LOCALE === 'fr' ? 'Largeur' : 'Width'} value={size.width ?? ''} onChange={(event) => update('width', event.target.value)} />
            <input type="number" className="input" autoComplete="off" min="1" placeholder={VS_LOCALE === 'fr' ? 'Hauteur' : 'Height'} value={size.height ?? ''} onChange={(event) => update('height', event.target.value)} />
        </div>
    );
}

// LoRA: a hosted weights file and its influence, one row each.
function ModelParamLoras({ field, value, onChange }) {
    const loras = parseJsonParam(value, []);
    const commit = (list) => onChange(field.key, list.length ? list : null);
    const update = (index, patch) => commit(loras.map((item, i) => (i === index ? { ...item, ...patch } : item)));

    return (
        <div className="flex flex-col gap-2">
            {loras.map((lora, index) => (
                <div className="flex gap-2 items-center" key={index}>
                    <input
                        type="url"
                        className="input"
                        autoComplete="off"
                        placeholder={VS_LOCALE === 'fr' ? 'Lien du fichier .safetensors' : '.safetensors file link'}
                        value={lora.path || ''}
                        onChange={(event) => update(index, { path: event.target.value })}
                    />
                    <input
                        type="number"
                        className="w-24 input shrink-0"
                        min="0"
                        max="2"
                        step="0.05"
                        aria-label="Influence"
                        data-tooltip="Influence"
                        value={lora.scale ?? 0.8}
                        onChange={(event) => update(index, { scale: event.target.value === '' ? 0.8 : Number(event.target.value) })}
                    />
                    <button type="button" className={ROW_ICON_BUTTON} title={__('Remove')} onClick={() => commit(loras.filter((item, i) => i !== index))}>
                        <i className="text-xl ti ti-trash"></i>
                    </button>
                </div>
            ))}
            <button type="button" className="self-start button button-xs button-dimmed" onClick={() => commit([...loras, { path: '', scale: 0.8 }])}>
                <i className="ti ti-plus"></i>
                {__('Add LoRA')}
            </button>
        </div>
    );
}

function ModelParamChips({ field, meta, value, onChange }) {
    const chips = parseJsonParam(value, []);
    const [draft, setDraft] = useState('');

    const add = () => {
        const chip = draft.trim();
        if (!chip) {
            return;
        }

        if (!chips.includes(chip)) {
            onChange(field.key, [...chips, chip]);
        }
        setDraft('');
    };

    return (
        <div className="flex flex-col gap-2">
            {chips.length > 0 && (
                <div className="flex items-center flex-wrap gap-1">
                    {chips.map((chip) => (
                        <span className="badge" key={chip}>
                            <span>{chip}</span>
                            <button type="button" className="flex items-center" aria-label={__('Remove')} onClick={() => onChange(field.key, chips.filter((item) => item !== chip).length ? chips.filter((item) => item !== chip) : null)}>
                                <i className="ti ti-x"></i>
                            </button>
                        </span>
                    ))}
                </div>
            )}
            <input
                type="text"
                className="input"
                autoComplete="off"
                placeholder={meta.label}
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                onBlur={add}
                onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        add();
                    }
                }}
            />
        </div>
    );
}

function ModelParamTimeline({ field, value, onChange }) {
    const segments = parseJsonParam(value, []);
    const commit = (list) => onChange(field.key, list.length ? list : null);

    return (
        <div className="flex flex-col gap-2">
            {segments.map((segment, index) => (
                <div className="flex gap-2 items-center" key={index}>
                    <input
                        type="number"
                        className="w-20 input shrink-0"
                        min="0"
                        aria-label={VS_LOCALE === 'fr' ? 'Seconde' : 'Second'}
                        data-tooltip={VS_LOCALE === 'fr' ? 'Seconde' : 'Second'}
                        value={segment.timestamp ?? 0}
                        onChange={(event) => commit(segments.map((item, i) => (i === index ? { ...item, timestamp: event.target.value === '' ? 0 : Number(event.target.value) } : item)))}
                    />
                    <input
                        type="text"
                        className="input"
                        autoComplete="off"
                        placeholder={VS_LOCALE === 'fr' ? 'Ce qui se passe à ce moment' : 'What happens at this moment'}
                        value={segment.prompt || ''}
                        onChange={(event) => commit(segments.map((item, i) => (i === index ? { ...item, prompt: event.target.value } : item)))}
                    />
                    <button type="button" className={ROW_ICON_BUTTON} title={__('Remove')} onClick={() => commit(segments.filter((item, i) => i !== index))}>
                        <i className="text-xl ti ti-trash"></i>
                    </button>
                </div>
            ))}
            <button
                type="button"
                className="self-start button button-xs button-dimmed"
                onClick={() => {
                    const last = segments[segments.length - 1];
                    commit([...segments, { timestamp: last ? Number(last.timestamp || 0) + 2 : 0, prompt: '' }]);
                }}
            >
                <i className="ti ti-plus"></i>
                {__('Add moment')}
            </button>
        </div>
    );
}

function ModelParamElements({ field, value, onChange }) {
    const items = parseJsonParam(value, []);
    const [uploading, setUploading] = useState({});
    const commit = (list) => onChange(field.key, list.length ? list : null);

    const updateItem = (index, key, itemValue) => {
        commit(items.map((item, i) => (i === index ? { ...item, [key]: itemValue } : item)));
    };

    const uploadKey = (index, key) => `${field.key}:${index}:${key}`;
    const uploadInputId = (index, key) => `avs-element-media-${uploadKey(index, key).replace(/[^a-z0-9_-]/gi, '-')}`;

    const setUploadingState = (index, key, state) => {
        const keyName = uploadKey(index, key);
        setUploading((current) => {
            const next = { ...current };
            if (state) {
                next[keyName] = true;
            } else {
                delete next[keyName];
            }
            return next;
        });
    };

    const uploadElementFiles = async (event, index, key, currentValue) => {
        const files = Array.from(event.target.files || []);
        event.target.value = '';

        if (!files.length) {
            return;
        }

        setUploadingState(index, key, true);
        try {
            const uploaded = [];
            for (const file of files) {
                const { url } = await uploadImageToLibrary(file, elementFieldLabel(key));
                uploaded.push(url);
            }

            updateItem(
                index,
                key,
                isElementMediaListField(key, currentValue)
                    ? [...elementMediaUrls(currentValue), ...uploaded]
                    : (uploaded[0] || currentValue || '')
            );
        } catch (error) {
            toast.error(error.message || S.imageUploadError);
        } finally {
            setUploadingState(index, key, false);
        }
    };

    const removeElementMedia = (index, key, currentValue, mediaIndex) => {
        if (isElementMediaListField(key, currentValue)) {
            updateItem(index, key, elementMediaUrls(currentValue).filter((_, i) => i !== mediaIndex));
            return;
        }

        updateItem(index, key, '');
    };

    return (
        <div className="flex flex-col gap-2">
            {items.map((item, index) => (
                <div className="flex flex-col gap-3 box" key={index}>
                    {Object.keys(item).map((key) => (
                        <div className="flex flex-col gap-2" key={key}>
                            <span className="text-xs text-content-dimmed">{elementFieldLabel(key)}</span>
                            {isElementMediaField(key) ? (
                                <div className="flex flex-col gap-2">
                                    <input
                                        id={uploadInputId(index, key)}
                                        className="hidden"
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp,image/gif"
                                        multiple={isElementMediaListField(key, item[key])}
                                        onChange={(event) => uploadElementFiles(event, index, key, item[key])}
                                    />
                                    <div className="flex flex-wrap gap-2">
                                        {elementMediaUrls(item[key]).map((url, mediaIndex) => (
                                            <div className="overflow-hidden relative w-28 h-36 rounded-lg border group border-line bg-line-dimmed" key={`${url}-${mediaIndex}`}>
                                                <img src={url} className="object-cover w-full h-full rounded-lg" alt="" />
                                                <button
                                                    type="button"
                                                    className="hidden group-hover:flex absolute top-2 end-2 size-6 items-center justify-center rounded-full bg-button text-button-content"
                                                    onClick={() => removeElementMedia(index, key, item[key], mediaIndex)}
                                                >
                                                    <i className="ti ti-x"></i>
                                                </button>
                                            </div>
                                        ))}
                                        <label
                                            htmlFor={uploadInputId(index, key)}
                                            className="flex flex-col gap-2 justify-between items-start p-4 w-28 h-36 rounded-lg border border-dashed cursor-pointer text-start border-line hover:bg-intermediate hover:text-intermediate-content"
                                        >
                                            <i className={`ti ${uploading[uploadKey(index, key)] ? 'ti-loader-2 animate-spin' : 'ti-photo-plus'}`}></i>
                                            <span className="text-sm">
                                                {isElementMediaListField(key, item[key])
                                                    ? (elementMediaUrls(item[key]).length ? (VS_LOCALE === 'fr' ? 'Ajouter d’autres' : 'Add more') : (VS_LOCALE === 'fr' ? 'Ajouter des images' : 'Add images'))
                                                    : (elementMediaUrls(item[key]).length ? (VS_LOCALE === 'fr' ? 'Remplacer' : 'Replace') : (VS_LOCALE === 'fr' ? 'Ajouter une image' : 'Add image'))}
                                            </span>
                                        </label>
                                    </div>
                                </div>
                            ) : Array.isArray(item[key]) ? (
                                <textarea
                                    className="input" rows={2}
                                    placeholder={elementFieldPlaceholder(key, true)}
                                    value={item[key].join('\n')}
                                    onChange={(event) => updateItem(index, key, event.target.value.split(/\n|,/).map((part) => part.trim()).filter(Boolean))}
                                />
                            ) : (
                                <input
                                    type="text"
                                    className="input"
                                    autoComplete="off"
                                    placeholder={elementFieldPlaceholder(key, false)}
                                    value={item[key] ?? ''}
                                    onChange={(event) => updateItem(index, key, event.target.value)}
                                />
                            )}
                        </div>
                    ))}
                    <button type="button" className="button button-xs button-dimmed self-start" onClick={() => commit(items.filter((entry, i) => i !== index))}>
                        <i className="ti ti-trash"></i>
                        {__('Remove')}
                    </button>
                </div>
            ))}
            <button type="button" className="self-start button button-xs button-dimmed" onClick={() => commit([...items, jsonItemTemplate(field)])}>
                <i className="ti ti-plus"></i>
                {__('Add element')}
            </button>
        </div>
    );
}

function ModelAvatar({ adapter, className }) {
    const mask = adapter?.model?.icon || '';

    return (
        <x-avatar
            className={className}
            mask={mask || undefined}
            icon={mask ? undefined : 'cpu'}
        ></x-avatar>
    );
}

function ModelNodeControls({
    adapter,
    disabled,
    id,
    kind,
    node,
    onOpenModelOptions,
    onOpenModelPicker,
    onRevertModel = null,
    optionsTitle = '',
}) {
    const baseOptionsTitle = VS_LOCALE === 'fr' ? 'Afficher les options du modèle' : 'Show model related options';

    return (
        <div className="avs-node-model-row">
            <ModelNodeButton
                adapter={adapter}
                disabled={disabled}
                id={id}
                kind={kind}
                node={node}
                onOpenModelPicker={onOpenModelPicker}
            />
            {onRevertModel && (
                <button
                    type="button"
                    className={`${ROW_ICON_BUTTON} avs-node-model-revert nodrag`}
                    onClick={onRevertModel}
                    disabled={disabled}
                    title={S.revertToCanvasModel}
                    aria-label={S.revertToCanvasModel}
                >
                    <i className="ti ti-pin"></i>
                </button>
            )}
            {onOpenModelOptions && (
                <button
                    type="button"
                    className={`${ROW_ICON_BUTTON} avs-node-config-button nodrag`}
                    onClick={() => onOpenModelOptions(kind, id)}
                    disabled={disabled}
                    title={optionsTitle ? `${baseOptionsTitle}\n${optionsTitle}` : baseOptionsTitle}
                >
                    <i className="ti ti-settings"></i>
                </button>
            )}
        </div>
    );
}

function ModelNodeButton({ adapter, disabled, id, kind, node, onOpenModelPicker }) {
    const modelDisplayName = visualAdapterDisplayName(adapter, node, kind);

    return (
        <button
            type="button"
            className="button button-xs button-outline avs-node-model-button nodrag"
            onClick={() => onOpenModelPicker(kind, true, id)}
            disabled={disabled}
            title={modelDisplayName || (kind === 'image' ? (VS_LOCALE === 'fr' ? 'Modèle image' : 'Image model') : kind === 'audio' ? (VS_LOCALE === 'fr' ? 'Modèle audio' : 'Audio model') : (VS_LOCALE === 'fr' ? 'Modèle vidéo' : 'Video model'))}
        >
            <ModelAvatar adapter={adapter} className="contain avatar-sm bg-transparent -mx-1" />
            <span>{modelDisplayName}</span>
            <i className="ti ti-caret-up-down-filled"></i>
        </button>
    );
}

function modelNodeParamSummaryItems({ activeWorkflow, adapter, kind, legacyParamKeys, node }) {
    const config = workflowActiveModelConfig(adapter, activeWorkflow, kind);
    const fields = [
        ...(config?.params || []),
        ...(config?.json_params || []),
    ];

    return fields
        .filter((field) => shouldShowVisualModelParam(field, node?.data?.params || {}))
        .map((field) => createModelParamSummaryItem(field, getNodeModelParamValue(node, field.key, legacyParamKeys)))
        .filter(Boolean);
}

function ModelNodeParamSummary({ activeWorkflow, adapter, kind, legacyParamKeys, node }) {
    const activeParams = modelNodeParamSummaryItems({ activeWorkflow, adapter, kind, legacyParamKeys, node });

    if (!activeParams.length) {
        return null;
    }

    const visibleParams = activeParams.slice(0, 4);
    const hiddenCount = activeParams.length - visibleParams.length;

    return (
        <div className="avs-node-model-summary">
            {visibleParams.map((param) => (
                <span className="badge avs-node-model-summary-badge" key={param.key} title={param.title || param.label}>
                    <i className={`ti ${param.icon}`}></i>
                    {param.label}
                </span>
            ))}
            {hiddenCount > 0 && (
                <span className="badge avs-node-model-summary-badge" title={VS_LOCALE === 'fr' ? `${hiddenCount} autres réglages du modèle` : `${hiddenCount} more model settings`}>
                    +{hiddenCount}
                </span>
            )}
        </div>
    );
}

function ModelInputHintPanel({ items }) {
    if (!items.length) {
        return null;
    }

    return (
        <section className="flex flex-col gap-3 box">
            <span className="label">
                <i className="text-xl ti ti-plug-connected"></i>
                <span>{VS_LOCALE === 'fr' ? 'Entrées attendues' : 'Expected inputs'}</span>
            </span>

            {items.map((item) => (
                <div className="flex gap-3 items-start" key={item.key}>
                    <i className={`text-xl ti ${item.icon} text-content-dimmed`}></i>
                    <div className="flex flex-col gap-1 min-w-0">
                        <div className="flex flex-wrap gap-2 items-center">
                            <span className="text-sm font-semibold">{item.label}</span>
                            <span className={`badge${item.required ? '' : ' badge-outline'}`}>
                                {item.required ? (VS_LOCALE === 'fr' ? 'Requis' : 'Required') : (VS_LOCALE === 'fr' ? 'Optionnel' : 'Optional')}
                            </span>
                        </div>
                        <p className="text-xs text-content-dimmed">{item.description}</p>
                    </div>
                </div>
            ))}
        </section>
    );
}

function createModelInputHints(adapter, node, kind = 'image', configOverride = null) {
    const config = configOverride || adapter?.model?.config || {};
    const role = getNodeRole(node) || node?.data?.role || '';
    const workflows = adapterProductWorkflows(adapter);
    const features = Array.isArray(config.product?.features) ? config.product.features : [];
    const fields = [
        ...(config.params || []),
        ...(config.json_params || []),
    ];
    const hasParam = (key) => fields.some((field) => field.key === key);
    const isFr = VS_LOCALE === 'fr';
    const items = [];

    const copy = {
        prompt: {
            label: isFr ? 'Invite' : 'Prompt',
            description: isFr ? 'Connectez un nœud Invite pour guider la génération.' : 'Connect a Prompt node to guide the generation.',
            badge: isFr ? 'Requis invite' : 'Needs prompt',
            icon: 'ti-message',
        },
        motionPrompt: {
            label: isFr ? 'Invite de mouvement' : 'Motion prompt',
            description: isFr ? 'Connectez une invite ou une direction de mouvement pour décrire l’action vidéo.' : 'Connect a prompt or motion direction to describe the video action.',
            badge: isFr ? 'Requis mouvement' : 'Needs motion',
            icon: 'ti-route',
        },
        editInstruction: {
            label: 'Instruction',
            description: isFr ? 'Écrivez l’instruction du nœud ou connectez une Invite.' : 'Write the node instruction or connect a Prompt node.',
            badge: isFr ? 'Requis instruction' : 'Needs instruction',
            icon: 'ti-wand',
        },
        sourceImage: {
            label: isFr ? 'Image source' : 'Source image',
            description: isFr ? 'Connectez une Image source ou le résultat d’un nœud image.' : 'Connect an Image input or the output of an image node.',
            badge: isFr ? 'Requis image' : 'Needs image',
            icon: 'ti-photo',
        },
        optionalSourceImage: {
            label: isFr ? 'Image source' : 'Source image',
            description: isFr ? 'Connectez une image si vous voulez guider ou transformer un visuel existant.' : 'Connect an image when you want to guide or transform an existing visual.',
            badge: isFr ? 'Image optionnelle' : 'Optional image',
            icon: 'ti-photo',
        },
        mask: {
            label: isFr ? 'Masque' : 'Mask',
            description: isFr ? 'Connectez un nœud Masque pour limiter l’édition à une zone précise.' : 'Connect a Mask node to limit the edit to a specific area.',
            badge: isFr ? 'Masque optionnel' : 'Optional mask',
            icon: 'ti-mask',
        },
        requiredMask: {
            label: isFr ? 'Masque' : 'Mask',
            description: isFr ? 'Connectez un nœud Masque avant de lancer ce modèle.' : 'Connect a Mask node before running this model.',
            badge: isFr ? 'Requis masque' : 'Needs mask',
            icon: 'ti-mask',
        },
        referenceImage: {
            label: isFr ? 'Image de référence' : 'Reference image',
            description: isFr ? 'Connectez une référence pour guider le style, l’identité ou la continuité.' : 'Connect a reference to guide style, identity, or continuity.',
            badge: isFr ? 'Référence optionnelle' : 'Optional reference',
            icon: 'ti-photo-search',
        },
        sourceVideo: {
            label: isFr ? 'Vidéo source' : 'Source video',
            description: isFr ? 'Connectez un nœud Vidéo source ou une sortie vidéo existante.' : 'Connect a Video input node or an existing video output.',
            badge: isFr ? 'Requis vidéo' : 'Needs video',
            icon: 'ti-video',
        },
        startFrame: {
            label: isFr ? 'Image de départ' : 'Start frame',
            description: isFr ? 'Connectez l’image qui sert de première frame vidéo.' : 'Connect the image that should become the first video frame.',
            badge: isFr ? 'Requis départ' : 'Needs start',
            icon: 'ti-photo-up',
        },
        optionalStartFrame: {
            label: isFr ? 'Image de départ' : 'Start frame',
            description: isFr ? 'Connectez une image si vous voulez animer un visuel précis.' : 'Connect an image when you want to animate a specific visual.',
            badge: isFr ? 'Départ optionnel' : 'Optional start',
            icon: 'ti-photo-up',
        },
        endFrame: {
            label: isFr ? 'Frame de fin' : 'End frame',
            description: isFr ? 'Connectez une frame de fin pour contrôler l’arrivée de la vidéo.' : 'Connect an end frame to control where the video lands.',
            badge: isFr ? 'Fin optionnelle' : 'Optional end',
            icon: 'ti-photo-down',
        },
        requiredEndFrame: {
            label: isFr ? 'Frame de fin' : 'End frame',
            description: isFr ? 'Connectez une frame de fin avant de lancer ce modèle.' : 'Connect an end frame before running this model.',
            badge: isFr ? 'Requis fin' : 'Needs end',
            icon: 'ti-photo-down',
        },
        voice: {
            label: isFr ? 'Voix' : 'Voice',
            description: isFr ? `Activez Générer l’audio puis choisissez Auto, une voix ${VS_PRODUCT}, un enregistrement ou un sample.` : `Enable Generate audio, then choose Auto, a ${VS_PRODUCT} voice, a recording, or a sample.`,
            badge: isFr ? 'Voix si audio' : 'Voice if audio',
            icon: 'ti-microphone',
        },
        patternSource: {
            label: isFr ? 'Image motif' : 'Pattern source',
            description: isFr ? 'Connectez l’image à transformer en motif ou texture.' : 'Connect the image to turn into a pattern or texture.',
            badge: isFr ? 'Image motif' : 'Pattern image',
            icon: 'ti-texture',
        },
    };

    const add = (key, item, required = true) => {
        const existing = items.find((candidate) => candidate.key === key);
        const next = { key, required, ...item };

        if (!existing) {
            items.push(next);
            return;
        }

        if (required && !existing.required) {
            Object.assign(existing, next);
        }
    };

    if (kind === 'image') {
        if (role === 'imageGeneration' && config.prompt !== false) {
            add('prompt', copy.prompt, true);
        }

        if (role === 'imageEdit') {
            add('source-image', copy.sourceImage, true);
            add('edit-instruction', copy.editInstruction, true);
        }

        if (role === 'backgroundReplace') {
            add('source-image', copy.sourceImage, true);
            add('edit-instruction', {
                ...copy.editInstruction,
                description: isFr ? 'Décrivez le nouveau décor dans l’instruction du nœud ou via une Invite.' : 'Describe the new backdrop in the node instruction or with a Prompt.',
            }, true);
        }

        if (role === 'removeBackground' || role === 'upscale') {
            add('source-image', copy.sourceImage, true);
        }

        if (BATCH_ROLES.includes(role)) {
            add('prompt', copy.prompt, true);
        }

        if (config.images) {
            add(
                'source-image',
                config.images.required ? copy.sourceImage : copy.optionalSourceImage,
                Boolean(config.images.required)
            );
        }
    }

    if (kind === 'video' || role === 'videoGeneration') {
        if (config.prompt !== false) {
            add('motion-prompt', copy.motionPrompt, true);
        }

        if (config.frames) {
            add(
                'start-frame',
                config.frames.required ? copy.startFrame : copy.optionalStartFrame,
                Boolean(config.frames.required)
            );
        }

        if (workflows.includes('video.motion') || features.includes('motion-control')) {
            add('motion-control', {
                label: isFr ? 'Contrôle mouvement' : 'Motion control',
                description: isFr ? 'Connectez une direction caméra ou un mouvement pour piloter l’animation.' : 'Connect camera direction or motion guidance to steer the animation.',
                badge: isFr ? 'Mouvement' : 'Motion',
                icon: 'ti-route',
            }, false);
        }
    }

    if (kind === 'audio' || role === 'audioGeneration') {
        add('prompt', {
            ...copy.prompt,
            description: isFr ? 'Connectez ou écrivez le texte à convertir en audio.' : 'Connect or write the text to turn into audio.',
        }, true);
    }

    for (const input of config.media_inputs || []) {
        const meta = mediaInputHintMeta(input, copy);
        add(meta.key, meta.item, Boolean(input.required));
    }

    if (hasParam('generate_audio') || hasParam('voice_mode')) {
        add('voice', copy.voice, false);
    }

    return items;
}

function mediaInputHintMeta(input, copy) {
    const key = String(input?.key || '').toLowerCase();
    const field = String(input?.field || '').toLowerCase();
    const required = Boolean(input?.required);

    if (key.includes('mask') || field.includes('mask')) {
        return {
            key: 'mask',
            item: required ? copy.requiredMask : copy.mask,
        };
    }

    if (field === 'video_url' || key.includes('video')) {
        return {
            key: 'source-video',
            item: copy.sourceVideo,
        };
    }

    if (field.includes('end_image') || key.includes('end')) {
        return {
            key: 'end-frame',
            item: required ? copy.requiredEndFrame : copy.endFrame,
        };
    }

    if (key.includes('tile')) {
        return {
            key: 'pattern-source',
            item: copy.patternSource,
        };
    }

    if (field.includes('image_urls') || key.includes('reference')) {
        return {
            key: 'reference-image',
            item: copy.referenceImage,
        };
    }

    if (field.includes('start_image') || field.includes('image_url') || key.includes('image')) {
        return {
            key: 'source-image',
            item: required ? copy.sourceImage : copy.optionalSourceImage,
        };
    }

    return {
        key: key || field || 'media-input',
        item: {
            label: input?.label || input?.short_label || input?.key || 'Media input',
            description: input?.required
                ? (VS_LOCALE === 'fr' ? 'Connectez ce média avant de lancer le modèle.' : 'Connect this media before running the model.')
                : (VS_LOCALE === 'fr' ? 'Connectez ce média si votre workflow en a besoin.' : 'Connect this media when your workflow needs it.'),
            badge: input?.required
                ? (VS_LOCALE === 'fr' ? 'Média requis' : 'Needs media')
                : (VS_LOCALE === 'fr' ? 'Média optionnel' : 'Optional media'),
            icon: 'ti-paperclip',
        },
    };
}

function createModelParamSummaryItem(field, value) {
    if (!hasMeaningfulModelParamValue(value)) {
        return null;
    }

    const meta = describeModelParam(field);
    const label = summarizeModelParamValue(field, value, meta);

    if (!label) {
        return null;
    }

    return {
        icon: meta.icon,
        key: field.key,
        label,
        title: `${meta.label}: ${label}`,
    };
}

function hasMeaningfulModelParamValue(value) {
    if (value === undefined || value === null || value === '') {
        return false;
    }

    if (Array.isArray(value)) {
        return value.length > 0;
    }

    if (typeof value === 'object') {
        return Object.keys(value).length > 0;
    }

    return true;
}

function summarizeModelParamValue(field, value, meta) {
    const option = (field.options || []).find((candidate) => modelParamEquals(candidate.value, value));
    if (option) {
        return option.label;
    }

    const type = field.type || 'string';
    if (['json', 'array', 'object', 'list'].includes(type) || typeof value === 'object') {
        const parsed = typeof value === 'string' ? parseJsonParam(value, null) : value;
        return summarizeModelJsonParam(field, parsed, meta);
    }

    if (type === 'boolean' || typeof value === 'boolean') {
        return value ? meta.label : `${meta.label}: ${VS_LOCALE === 'fr' ? 'Désactivé' : 'Off'}`;
    }

    return String(value);
}

function summarizeModelJsonParam(field, value, meta) {
    if (!hasMeaningfulModelParamValue(value)) {
        return null;
    }

    if (Array.isArray(value)) {
        const count = value.length;
        if (count === 0) {
            return null;
        }

        if (field.key === 'loras') {
            return `${count} LoRA${count > 1 ? 's' : ''}`;
        }
        if (field.key === 'styles') {
            return `${count} style${count > 1 ? 's' : ''}`;
        }
        if (field.key === 'moodboards') {
            return `${count} moodboard${count > 1 ? 's' : ''}`;
        }
        if (field.key === 'multi_prompt') {
            return `Storyboard ${count}`;
        }
        if (field.key === 'elements') {
            return `${count} ${VS_LOCALE === 'fr' ? 'élément' : 'element'}${count > 1 ? 's' : ''}`;
        }
        if (field.key === 'colors') {
            return `${VS_LOCALE === 'fr' ? 'Couleurs' : 'Colors'} ${count}`;
        }

        return `${count} ${meta.label}`;
    }

    if (typeof value === 'object') {
        if (field.key === 'custom_image_size' && value.width && value.height) {
            return `${value.width} x ${value.height}`;
        }

        if (field.key === 'background_color') {
            return rgbToHex(value);
        }

        return meta.label;
    }

    return String(value);
}

function PromptNode({ id, data }) {
    const { updateNodeData } = useVisualStudio();

    return (
        <BaseNode
            id={id}
            icon="ti-message-2"
            title={data.title}
            className="avs-node-prompt"
            reviewComments={data.reviewComments}
            reviewNote={data.reviewNote}
            reviewStatus={data.reviewStatus}
        >
            <Handle type="source" position={Position.Right} />
            <textarea
                className="nodrag"
                value={data.prompt || ''}
                rows={8}
                onChange={(event) => updateNodeData(id, { prompt: event.target.value })}
                placeholder={S.promptPlaceholder}
            />
        </BaseNode>
    );
}

function MotionNode({ id, data }) {
    const { updateNodeData } = useVisualStudio();
    const isCameraControl = data.role === 'cameraControl';

    return (
        <BaseNode
            id={id}
            icon={isCameraControl ? 'ti-video-plus' : 'ti-movie'}
            title={data.title}
            className="avs-node-motion"
            reviewComments={data.reviewComments}
            reviewNote={data.reviewNote}
            reviewStatus={data.reviewStatus}
        >
            <Handle type="target" position={Position.Left} />
            <Handle type="source" position={Position.Right} />
            {isCameraControl ? (
                <>
                    <p>{getNodeDesc(data)}</p>
                    <div className="flex flex-wrap gap-1 px-3 pb-3">
                        <span className="badge">{S.camMovements[data.cameraMove] || S.camMovements.static}</span>
                        {data.cameraMove !== 'static' && data.cameraDirection && data.cameraDirection !== 'none' && (
                            <span className="badge">{S.camDirections[data.cameraDirection]}</span>
                        )}
                        {data.cameraMove !== 'static' && (
                            <span className="badge">{S.camSpeeds[data.cameraSpeed] || S.camSpeeds.medium}</span>
                        )}
                    </div>
                </>
            ) : (
                <>
                    <textarea
                        className="nodrag"
                        value={data.prompt || ''}
                        rows={5}
                        onChange={(event) => updateNodeData(id, { prompt: event.target.value })}
                        placeholder={S.motionPlaceholder}
                    />
                    <div className="avs-motion-chips">
                        <input
                            className="input input-sm nodrag"
                            type="text"
                            value={data.cameraMotion || ''}
                            onChange={(event) => updateNodeData(id, { cameraMotion: event.target.value })}
                            placeholder={S.cameraPlaceholder}
                        />
                        <input
                            className="input input-sm nodrag"
                            type="text"
                            value={data.pacing || ''}
                            onChange={(event) => updateNodeData(id, { pacing: event.target.value })}
                            placeholder={S.pacingPlaceholder}
                        />
                    </div>
                </>
            )}
        </BaseNode>
    );
}

function ModifierNode({ id, data }) {
    const { updateNodeData } = useVisualStudio();
    const isStyle = data.role === 'stylePreset';
    const options = isStyle ? STYLE_PRESET_OPTIONS : COLOR_PALETTE_OPTIONS;
    const value = isStyle ? (data.preset || '') : (data.paletteKey || '');
    const selectedOption = options.find((o) => o.value === value) || options[0];
    const swatches = !isStyle ? (selectedOption?.colors || []) : [];

    return (
        <BaseNode
            id={id}
            icon={isStyle ? 'ti-palette' : 'ti-color-swatch'}
            title={data.title}
            className="avs-node-modifier"
            reviewComments={data.reviewComments}
            reviewNote={data.reviewNote}
            reviewStatus={data.reviewStatus}
        >
            <Handle type="source" position={Position.Right} />
            <div className="avs-modifier-body">
                <select
                    className="input input-sm nodrag"
                    value={value}
                    onChange={(e) => updateNodeData(id, isStyle ? { preset: e.target.value } : { paletteKey: e.target.value })}
                >
                    {options.map((o) => (
                        <option key={o.value} value={o.value}>{o.label}</option>
                    ))}
                </select>
                {swatches.length > 0 && (
                    <div className="avs-color-swatches">
                        {swatches.map((c) => (
                            <span key={c} className="avs-color-dot" style={{ background: c }} title={c} />
                        ))}
                    </div>
                )}
                {!isStyle && data.paletteKey === 'custom' && (
                    <textarea
                        className="nodrag avs-modifier-custom"
                        rows={2}
                        value={data.customColors || ''}
                        onChange={(e) => updateNodeData(id, { customColors: e.target.value })}
                        placeholder={S.customColorsPlaceholder}
                    />
                )}
            </div>
        </BaseNode>
    );
}

function FrameNode({ data, id }) {
    const width = clampFrameSize(data.frameWidth, 320, 1400, 720);
    const height = clampFrameSize(data.frameHeight, 180, 900, 340);
    const tone = ['neutral', 'image', 'video', 'output'].includes(data.frameColor)
        ? data.frameColor
        : 'neutral';

    return (
        <div
            className="avs-frame-node"
            data-tone={tone}
            style={{ width: `${width}px`, height: `${height}px` }}
        >
            <div className="avs-frame-node-head">
                <span>
                    <i className="ti ti-frame"></i>
                    {data.title || (VS_LOCALE === 'fr' ? 'Cadre de groupe' : 'Group frame')}
                </span>
                <ReviewBadge comments={data.reviewComments} note={data.reviewNote} status={data.reviewStatus} />
                <NodeInlineActions nodeId={id} />
                {getNodeDesc(data) && <small>{getNodeDesc(data)}</small>}
            </div>
        </div>
    );
}

const ASSET_NODE_ICONS = {
    endFrame: 'ti-photo-down',
    imageInput: 'ti-photo-up',
    maskInput: 'ti-mask',
    referenceImage: 'ti-photo-search',
    videoInput: 'ti-video-plus',
};

const VISUAL_IMAGE_WORKFLOW_TABS = [
    { key: 'image.create', label: 'Create' },
    { key: 'image.edit', label: 'Edit' },
    { key: 'image.remove-background', label: 'Background' },
    { key: 'image.remove-object', label: 'Object' },
    { key: 'image.product-shot', label: 'Product' },
    { key: 'image.face-enhance', label: 'Face' },
    { key: 'image.virtual-tryon', label: 'Try-on' },
    { key: 'image.pattern', label: 'Pattern' },
    { key: 'image.vector', label: 'Vectorize' },
    { key: 'image.upscale', label: 'Upscale' },
];

const VISUAL_VIDEO_WORKFLOW_TABS = [
    { key: 'video.create', label: 'Create' },
    { key: 'video.reference', label: 'Reference' },
    { key: 'video.edit', label: 'Edit' },
    { key: 'video.motion', label: 'Motion' },
    { key: 'video.upscale', label: 'Upscale' },
    { key: 'video.lipsync', label: __('Lip sync') },
    { key: 'video.swap', label: __('Swap') },
    { key: 'video.sound-effects', label: 'Sound' },
];

function AssetNode({ data, id }) {
    const { openMediaPreview } = useVisualStudio();
    const isVideo = data.kind === 'video' || data.role === 'videoInput';
    const imageUrl = data.imageUrl?.trim();
    const videoUrl = data.videoUrl?.trim();
    const mediaUrl = isVideo ? videoUrl : imageUrl;
    const previewFit = IMAGE_PREVIEW_FIT_OPTIONS.includes(data.previewFit) ? data.previewFit : 'cover';
    const previewRatio = IMAGE_PREVIEW_RATIO_OPTIONS.includes(data.previewRatio) ? data.previewRatio : '16:9';

    return (
        <BaseNode
            id={id}
            icon={ASSET_NODE_ICONS[data.role] || 'ti-photo-up'}
            title={data.title}
            status={data.status}
            className="avs-node-asset"
            reviewComments={data.reviewComments}
            reviewNote={data.reviewNote}
            reviewStatus={data.reviewStatus}
        >
            <Handle type="source" position={Position.Right} />

            <p>{getNodeDesc(data)}</p>

            {mediaUrl ? (
                <div className="avs-preview" data-fit={previewFit} data-ratio={previewRatio}>
                    <button
                        type="button"
                        className="avs-preview-action"
                        onClick={() => openMediaPreview({
                            label: data.title,
                            type: isVideo ? 'video' : 'image',
                            url: mediaUrl,
                        })}
                        title={VS_LOCALE === 'fr' ? 'Aperçu' : 'Preview'}
                    >
                        <i className="ti ti-maximize"></i>
                    </button>
                    {isVideo ? (
                        <video src={mediaUrl} muted playsInline />
                    ) : (
                        <img src={mediaUrl} alt="" />
                    )}
                </div>
            ) : (
                <div className="avs-node-placeholder">
                    <i className={`ti ${isVideo ? 'ti-video-plus' : 'ti-photo-plus'}`}></i>
                </div>
            )}
        </BaseNode>
    );
}

const MEDIA_NODE_MISSING_INPUT_ISSUES = {
    missing_image_prompt: 'missingPrompt',
    missing_edit_instruction: 'missingInstruction',
    missing_edit_source: 'missingImage',
    missing_upscale_source: 'missingImage',
    missing_video_image: 'missingImage',
    missing_video_source: 'missingVideo',
};

function MediaNode({ id, data }) {
    const {
        activeRun,
        animateNodeToVideo,
        capabilities,
        clearNodeOutput,
        imageAdapter,
        imageAdapters,
        openMediaPreview,
        openModelPicker,
        openModelOptions,
        runAudio,
        runImage,
        runVideo,
        ttsAdapter,
        ttsAdapters,
        updateNodeData,
        validation,
        videoAdapter,
        videoAdapters,
    } = useVisualStudio();
    const isImage = data.kind === 'image';
    const isAudio = data.kind === 'audio';
    const globalAdapter = isAudio ? ttsAdapter : isImage ? imageAdapter : videoAdapter;
    const adaptersArray = isAudio ? ttsAdapters : isImage ? imageAdapters : videoAdapters;
    const adapter = isImage
        ? pickImageAdapterForRole(imageAdapters, imageAdapter, data.role, data.modelKey)
        : pickAdapterByKey(adaptersArray, globalAdapter, data.modelKey);
    const output = data.output;
    const costEstimate = createAdapterCostEstimate(adapter, isAudio ? 'tts' : isImage ? 'image' : 'video', data.params || {});
    const actualCost = getResourceCost(output);
    const outputUrl = output?.output_file?.url;
    const coverUrl = output?.cover_image?.url || outputUrl;
    const isRunning = data.status === 'running';
    const roleAvailable = isNodeRoleAvailable(data.role, capabilities);
    const roleUnavailableMessage = roleAvailable ? '' : getRoleUnavailableMessage(data.role);
    const nodeIcon = isAudio ? 'ti-speakerphone' : isImage ? 'ti-photo-spark' : 'ti-video';
    const nodeKindLabel = isAudio ? 'audio' : isImage ? 'image' : 'video';
    const activeWorkflow = visualWorkflowForNode({ data }, nodeKindLabel);
    const runDisabled = isRunning || Boolean(activeRun) || !roleAvailable;
    const progress = Math.max(Number(data.progress || 12), 12);
    const missingIssue = (validation?.issues || []).find((issue) => issue.nodeId === id && MEDIA_NODE_MISSING_INPUT_ISSUES[issue.type]);
    const missingLabel = missingIssue ? S[MEDIA_NODE_MISSING_INPUT_ISSUES[missingIssue.type]] : '';
    const paramSummaryTitle = isAudio
        ? ''
        : modelNodeParamSummaryItems({
            activeWorkflow,
            adapter,
            kind: nodeKindLabel,
            legacyParamKeys: isImage ? IMAGE_LEGACY_MODEL_PARAM_KEYS : VIDEO_LEGACY_MODEL_PARAM_KEYS,
            node: { data },
        }).map((param) => param.title || param.label).join(' · ');
    const previewLabel = VS_LOCALE === 'fr' ? 'Aperçu' : 'Preview';

    function handleRun() {
        if (isAudio) return runAudio(id);
        if (isImage) return runImage(id);
        return runVideo(id);
    }

    function handlePreview() {
        openMediaPreview({
            label: data.title,
            poster: coverUrl,
            resource: output,
            type: isImage ? 'image' : 'video',
            url: outputUrl,
        });
    }

    const headActions = isRunning ? (
        <span className="text-xs tabular-nums shrink-0 text-info">{Math.round(progress)} %</span>
    ) : outputUrl ? (
        <span className="flex gap-1 items-center shrink-0 nodrag">
            <button type="button" className={NODE_TOOL_BUTTON} onClick={handleRun} disabled={runDisabled} title={S.rerun} aria-label={S.rerun}>
                <i className="ti ti-refresh"></i>
            </button>
            {!isAudio && (
                <button type="button" className={NODE_TOOL_BUTTON} onClick={handlePreview} title={S.expand} aria-label={S.expand}>
                    <i className="ti ti-maximize"></i>
                </button>
            )}
        </span>
    ) : (
        <button type="button" className="button button-xs avs-node-run nodrag" onClick={handleRun} disabled={runDisabled}>
            <i className="ti ti-player-play-filled"></i>
            {S.generate}
        </button>
    );

    return (
        <BaseNode
            id={id}
            icon={nodeIcon}
            title={data.title}
            status={data.status}
            className="avs-node-media"
            headActions={headActions}
            reviewComments={data.reviewComments}
            reviewNote={data.reviewNote}
            reviewStatus={data.reviewStatus}
        >
            <Handle type="target" position={Position.Left} />
            <Handle type="source" position={Position.Right} />

            <div className="avs-node-body">
                {outputUrl && (
                    <div className="avs-preview">
                        {isAudio ? (
                            <audio src={outputUrl} controls className="avs-audio-player" />
                        ) : (
                            <>
                                {isImage ? (
                                    <img src={outputUrl} alt="" />
                                ) : (
                                    <video src={outputUrl} poster={coverUrl} controls muted />
                                )}
                                <div className="avs-preview-actions nodrag">
                                    <button type="button" className="avs-preview-action" onClick={handlePreview} title={previewLabel} aria-label={previewLabel}>
                                        <i className="ti ti-maximize"></i>
                                    </button>
                                    <a className="avs-preview-action" href={outputUrl} download title={S.download} aria-label={S.download}>
                                        <i className="ti ti-download"></i>
                                    </a>
                                    {isImage && (
                                        <button type="button" className="avs-preview-action" onClick={() => animateNodeToVideo(id)} disabled={Boolean(activeRun)} title={S.animateToVideo} aria-label={S.animateToVideo}>
                                            <i className="ti ti-video"></i>
                                        </button>
                                    )}
                                    <button type="button" className="avs-preview-action" onClick={() => clearNodeOutput(id)} disabled={Boolean(activeRun)} title={S.clearResult} aria-label={S.clearResult}>
                                        <i className="ti ti-trash"></i>
                                    </button>
                                </div>
                            </>
                        )}
                    </div>
                )}

                <ModelNodeControls
                    adapter={adapter}
                    disabled={Boolean(activeRun) || isRunning || !roleAvailable}
                    id={id}
                    kind={nodeKindLabel}
                    node={{ data }}
                    onOpenModelPicker={openModelPicker}
                    onOpenModelOptions={isAudio ? null : openModelOptions}
                    onRevertModel={data.modelKey ? () => updateNodeData(id, { modelKey: '' }) : null}
                    optionsTitle={paramSummaryTitle}
                />

                {missingLabel && !isRunning && (
                    <span className="avs-node-missing" role="status" title={missingIssue.message}>
                        <i className="ti ti-alert-square-rounded"></i>
                        {missingLabel}
                    </span>
                )}

                {isRunning && (
                    <div className="avs-progress" role="progressbar" aria-valuenow={Math.round(progress)} aria-valuemin={0} aria-valuemax={100}>
                        <span style={{ width: `${progress}%` }}></span>
                    </div>
                )}

                {(data.error || roleUnavailableMessage) && (
                    <div className="avs-error" title={data.error || roleUnavailableMessage} role="status">
                        <i className="ti ti-alert-square-rounded"></i>
                        <span>{data.error || roleUnavailableMessage}</span>
                    </div>
                )}

                <div className="avs-node-foot">
                    <p>{isRunning ? S.generatingProgress : outputUrl ? S.done : getNodeDesc(data)}</p>
                    <NodeCostBadge actualCost={actualCost} estimate={costEstimate} />
                </div>
            </div>
        </BaseNode>
    );
}

function OutputNode({ data, id }) {
    const { activeRun, clearOutputResult, rerunOutputSource, saveOutputToLibrary } = useVisualStudio();

    return (
        <BaseNode
            id={id}
            icon="ti-package-export"
            title={data.title}
            className="avs-node-output"
            reviewComments={data.reviewComments}
            reviewNote={data.reviewNote}
            reviewStatus={data.reviewStatus}
        >
            <Handle type="target" position={Position.Left} />

            <div className="avs-output-stack">
                {data.decisionNote && (
                    <p className="avs-output-decision">
                        <i className="ti ti-message-check"></i>
                        <span>{data.decisionNote}</span>
                    </p>
                )}
                <OutputPreview
                    label={S.modelImage}
                    resource={data.image}
                    type="image"
                    rerunDisabled={Boolean(activeRun)}
                    clearDisabled={Boolean(activeRun)}
                    onClear={() => clearOutputResult(id, 'image')}
                    onRerun={() => rerunOutputSource(id, 'image')}
                    onSave={(resource, type) => saveOutputToLibrary(resource, type, {
                        decisionNote: data.decisionNote,
                        outputName: data.outputName,
                    })}
                />
                <OutputPreview
                    label={S.modelVideo}
                    resource={data.video}
                    poster={data.video?.cover_image?.url}
                    type="video"
                    rerunDisabled={Boolean(activeRun)}
                    clearDisabled={Boolean(activeRun)}
                    onClear={() => clearOutputResult(id, 'video')}
                    onRerun={() => rerunOutputSource(id, 'video')}
                    onSave={(resource, type) => saveOutputToLibrary(resource, type, {
                        decisionNote: data.decisionNote,
                        outputName: data.outputName,
                    })}
                />
                <OutputPreview
                    label="Audio"
                    resource={data.audio}
                    type="audio"
                    rerunDisabled={Boolean(activeRun)}
                    clearDisabled={Boolean(activeRun)}
                    onClear={() => clearOutputResult(id, 'audio')}
                    onRerun={() => rerunOutputSource(id, 'audio')}
                    onSave={(resource, type) => saveOutputToLibrary(resource, type, {
                        decisionNote: data.decisionNote,
                        outputName: data.outputName,
                    })}
                />
            </div>
        </BaseNode>
    );
}

function OutputPreview({ clearDisabled = false, label, onClear, onRerun, onSave, poster, rerunDisabled = false, resource, type }) {
    const { openMediaPreview } = useVisualStudio();
    const url = resource?.output_file?.url;

    return (
        <div className="avs-output-preview">
            <div className="avs-output-preview-head">
                <span>{label}</span>
                {(url || onRerun) && (
                    <div>
                        {onRerun && (
                            <button
                                type="button"
                                disabled={rerunDisabled}
                                onClick={onRerun}
                                title={VS_LOCALE === 'fr' ? `Relancer la source (${label.toLowerCase()})` : `Rerun ${label.toLowerCase()} source`}
                            >
                                <i className="ti ti-refresh"></i>
                            </button>
                        )}
                        {url && (
                            <>
                                <button
                                    type="button"
                                    onClick={() => openMediaPreview({ label, poster, resource, type, url })}
                                    title={VS_LOCALE === 'fr' ? 'Aperçu' : 'Preview'}
                                >
                                    <i className="ti ti-maximize"></i>
                                </button>
                                <button type="button" onClick={() => copyMediaUrl(url)} title={VS_LOCALE === 'fr' ? 'Copier le lien' : 'Copy link'}>
                                    <i className="ti ti-copy"></i>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => onSave(resource, type)}
                                    disabled={!resource?.id}
                                    title={resource?.id ? (VS_LOCALE === 'fr' ? 'Enregistrer dans la bibliothèque' : 'Save to library') : (VS_LOCALE === 'fr' ? 'Aucune ressource de bibliothèque à enregistrer' : 'No library resource to save')}
                                >
                                    <i className="ti ti-check"></i>
                                </button>
                                <a href={url} download title={__('Download')}>
                                    <i className="ti ti-download"></i>
                                </a>
                                {onClear && (
                                    <button
                                        type="button"
                                        disabled={clearDisabled}
                                        onClick={onClear}
                                        title={VS_LOCALE === 'fr' ? `Effacer la sortie (${label.toLowerCase()})` : `Clear ${label.toLowerCase()} output`}
                                    >
                                        <i className="ti ti-trash"></i>
                                    </button>
                                )}
                            </>
                        )}
                    </div>
                )}
            </div>
            {url ? (
                type === 'image'
                    ? <img src={url} alt="" />
                    : type === 'audio'
                        ? <audio src={url} controls className="avs-audio-player" />
                        : <video src={url} poster={poster} controls muted />
            ) : (
                <div className="avs-empty-output">
                    <i className={`ti ${type === 'image' ? 'ti-photo' : type === 'audio' ? 'ti-speakerphone' : 'ti-video'}`}></i>
                </div>
            )}
        </div>
    );
}

function BatchNode({ id, data }) {
    const {
        activeRun, clearNodeOutput, imageAdapter, imageAdapters,
        openModelPicker, openModelOptions, runBatch, selectBatchVariant, updateNodeData,
    } = useVisualStudio();
    const adapter = pickImageAdapterForRole(imageAdapters, imageAdapter, data.role, data.modelKey);
    const isRunning = data.status === 'running';
    const outputs = Array.isArray(data.outputs) ? data.outputs : [];
    const count = Number(data.count) || 3;
    const activeWorkflow = visualWorkflowForNode({ data }, 'image');
    const modelDisplayName = workflowAdapterDisplayName(adapter, activeWorkflow, visualWorkflowTabs('image'), 'image');

    return (
        <BaseNode id={id} icon="ti-copy" title={data.title} status={data.status}
            className="avs-node-batch"
            reviewComments={data.reviewComments} reviewNote={data.reviewNote} reviewStatus={data.reviewStatus}
        >
            <Handle type="target" position={Position.Left} />
            <Handle type="source" position={Position.Right} />
            <p>{getNodeDesc(data)}</p>
            <div className="flex gap-2 justify-between items-center px-3 nodrag">
                <span className="text-xs text-content-dimmed">{S.fieldCount}</span>
                <OptionButtons
                    options={[2, 3, 4].map((n) => ({ value: n, label: String(n) }))}
                    value={count}
                    onSelect={(n) => !activeRun && !isRunning && updateNodeData(id, { count: n })}
                />
            </div>
            <ModelNodeControls adapter={adapter} disabled={Boolean(activeRun) || isRunning}
                id={id} kind="image" node={{ data }} onOpenModelPicker={openModelPicker} onOpenModelOptions={openModelOptions} />
            {data.modelKey && (
                <div className="avs-model-override nodrag" title={S.nodeModelOverride}>
                    <i className="ti ti-pin"></i>
                    <span>{modelDisplayName || data.modelKey}</span>
                    <button type="button" className="avs-model-override-clear"
                        onClick={() => updateNodeData(id, { modelKey: '' })}
                        disabled={Boolean(activeRun) || isRunning} title={__('Back to the global model')}>
                        <i className="ti ti-x"></i>
                    </button>
                </div>
            )}
            {outputs.length > 0 && (
                <div className="avs-batch-grid nodrag">
                    {outputs.map((resource, i) => {
                        const url = resource?.output_file?.url || resource?.cover_image?.url;
                        const isSelected = data.selectedIndex === i;
                        return url ? (
                            <button key={i} type="button"
                                className={`avs-batch-thumb${isSelected ? ' selected' : ''}`}
                                title={isSelected ? S.selectedFinal : S.batchSelectHint}
                                onClick={() => !activeRun && !isRunning && selectBatchVariant(id, i, resource)}
                            >
                                <img src={url} alt={`${S.batchVariantLabel} ${i + 1}`} />
                                {isSelected && <span className="avs-batch-thumb-check"><i className="ti ti-check" /></span>}
                            </button>
                        ) : null;
                    })}
                </div>
            )}
            {data.error && (
                <div className="avs-error" title={data.error} role="status">
                    <i className="ti ti-alert-square-rounded"></i>
                    <span>{data.error}</span>
                </div>
            )}
            <div className="avs-node-actions" data-has-secondary={outputs.length > 0 ? 'true' : 'false'}>
                <button type="button" className="button button-sm grow"
                    disabled={Boolean(activeRun) || isRunning}
                    onClick={() => runBatch(id)}
                >
                    {isRunning ? <Spinner size={16} /> : <i className="ti ti-copy"></i>}
                    {isRunning ? S.generating : S.batchGenerate}
                </button>
                {outputs.length > 0 && (
                    <button type="button" className="px-0 w-9 button button-sm button-outline hover:text-failure"
                        onClick={() => clearNodeOutput(id)}
                        disabled={Boolean(activeRun) || isRunning}
                        title={S.clearResult}
                    ><i className="ti ti-trash"></i></button>
                )}
            </div>
        </BaseNode>
    );
}

function CompareNode({ id, data }) {
    const {
        activeRun, clearNodeOutput, imageAdapter, imageAdapters,
        runComparison, selectCompareWinner, updateNodeData,
    } = useVisualStudio();
    const isRunning = data.status === 'running';
    const slots = Array.isArray(data.slots) ? data.slots : [{ modelKey: '' }, { modelKey: '' }];
    const outputs = Array.isArray(data.outputs) ? data.outputs : [];
    const hasOutputs = outputs.some(Boolean);
    const compareAdapters = filterImageAdaptersForRole(imageAdapters, 'modelCompare');

    function updateSlotModel(slotIndex, modelKey) {
        const newSlots = slots.map((s, i) => i === slotIndex ? { ...s, modelKey } : s);
        updateNodeData(id, { slots: newSlots });
    }

    return (
        <BaseNode id={id} icon="ti-layout-columns" title={data.title} status={data.status}
            className="avs-node-compare"
            reviewComments={data.reviewComments} reviewNote={data.reviewNote} reviewStatus={data.reviewStatus}
        >
            <Handle type="target" position={Position.Left} />
            <Handle type="source" position={Position.Right} />
            <p>{getNodeDesc(data)}</p>
            <div className="avs-compare-slots nodrag">
                {slots.map((slot, i) => {
                    const slotAdapter = pickImageAdapterForRole(imageAdapters, imageAdapter, 'modelCompare', slot.modelKey);
                    const outputResource = outputs[i] || null;
                    const outputUrl = outputResource?.output_file?.url || outputResource?.cover_image?.url;
                    const isSelected = data.selectedIndex === i;

                    return (
                        <div key={i} className={`avs-compare-slot${isSelected ? ' selected' : ''}`}>
                            <div className="avs-compare-slot-header">
                                <select
                                    className="input input-sm nodrag"
                                    value={slot.modelKey || ''}
                                    onChange={(e) => updateSlotModel(i, e.target.value)}
                                    disabled={Boolean(activeRun) || isRunning}
                                    title={S.compareSlotLabel}
                                >
                                    <option value="">{S.compareGlobalModel}</option>
                                    {compareAdapters.map((a) => (
                                        <option key={a.model.key} value={a.model.key} disabled={!a.model.granted}>
                                            {a.model.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            {outputUrl ? (
                                <button type="button"
                                    className={`avs-compare-thumb nodrag${isSelected ? ' selected' : ''}`}
                                    title={isSelected ? S.selectedFinal : S.compareSelectHint}
                                    onClick={() => !activeRun && !isRunning && selectCompareWinner(id, i, outputResource)}
                                >
                                    <img src={outputUrl} alt={`${slotAdapter?.model?.name || S.compareSlotLabel} ${i + 1}`} />
                                    {isSelected && <span className="avs-compare-thumb-check"><i className="ti ti-trophy" /></span>}
                                </button>
                            ) : (
                                <div className="avs-compare-thumb-empty">
                                    <i className="ti ti-photo"></i>
                                    <span>{slotAdapter?.model?.name || S.compareGlobalModel}</span>
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>
            {data.error && (
                <div className="avs-error" title={data.error} role="status">
                    <i className="ti ti-alert-square-rounded"></i>
                    <span>{data.error}</span>
                </div>
            )}
            <div className="avs-node-actions" data-has-secondary={hasOutputs ? 'true' : 'false'}>
                <button type="button" className="button button-sm grow"
                    disabled={Boolean(activeRun) || isRunning}
                    onClick={() => runComparison(id)}
                >
                    {isRunning ? <Spinner size={16} /> : <i className="ti ti-layout-columns"></i>}
                    {isRunning ? S.generating : S.compareGenerate}
                </button>
                {hasOutputs && (
                    <button type="button" className="px-0 w-9 button button-sm button-outline hover:text-failure"
                        onClick={() => clearNodeOutput(id)}
                        disabled={Boolean(activeRun) || isRunning}
                        title={S.clearResult}
                    ><i className="ti ti-trash"></i></button>
                )}
            </div>
        </BaseNode>
    );
}

function CharacterNode({ id, data }) {
    const { openMediaPreview } = useVisualStudio();
    const imageUrl = String(data.imageUrl || '').trim();
    const strength = Number(data.strength ?? 75);

    return (
        <BaseNode id={id} icon="ti-user-circle" title={data.title} status={data.status}
            className="avs-node-character"
            reviewComments={data.reviewComments} reviewNote={data.reviewNote} reviewStatus={data.reviewStatus}
        >
            <Handle type="source" position={Position.Right} />
            <p>{getNodeDesc(data)}</p>
            {imageUrl ? (
                <div className="avs-preview" data-fit="cover" data-ratio="1:1">
                    <button type="button" className="avs-preview-action"
                        onClick={() => openMediaPreview({ label: data.title || (VS_LOCALE === 'fr' ? 'Personnage' : 'Character'), type: 'image', url: imageUrl })}
                        title={S.previewImage}
                    >
                        <i className="ti ti-maximize"></i>
                    </button>
                    <img src={imageUrl} alt="" />
                </div>
            ) : (
                <div className="avs-node-placeholder">
                    <i className="ti ti-user-circle"></i>
                </div>
            )}
            <div className="avs-character-meta nodrag">
                <span className="avs-character-name">{data.characterName || (VS_LOCALE === 'fr' ? 'Personnage' : 'Character')}</span>
                <div className="avs-character-strength">
                    <span>{S.fieldStrength}</span>
                    <span>{strength}%</span>
                </div>
            </div>
        </BaseNode>
    );
}

function BaseNode({ children, className = '', headActions = null, icon, id, reviewComments, reviewNote, reviewStatus, status, title }) {
    return (
        <div className={`avs-node ${className}`} data-status={status || 'idle'}>
            <div className="avs-node-head">
                <span className="tool-icon size-7 shrink-0">
                    <i className={`ti ${icon} text-sm`}></i>
                </span>
                <strong>{title}</strong>
                <ReviewBadge comments={reviewComments} note={reviewNote} status={reviewStatus} />
                {headActions}
                {status && <StatusDot status={status} />}
                <NodeInlineActions nodeId={id} />
            </div>
            {children}
        </div>
    );
}

// The small icon buttons of the node's floating toolbar.
const NODE_TOOL_BUTTON = 'flex justify-center items-center rounded-lg size-6 text-content-dimmed transition-colors hover:bg-intermediate hover:text-content disabled:opacity-50 disabled:pointer-events-none';

function NodeInlineActions({ nodeId }) {
    const { activeRun, deleteNode, duplicateNode, resetNode } = useVisualStudio();
    const isRunLocked = Boolean(activeRun);

    if (!nodeId) {
        return null;
    }

    const handleAction = (event, action) => {
        event.preventDefault();
        event.stopPropagation();
        action?.(nodeId);
    };
    const stopNodeInteraction = (event) => event.stopPropagation();

    return (
        <div className="avs-node-manage nodrag nopan" onPointerDown={stopNodeInteraction}>
            <button
                type="button"
                className={NODE_TOOL_BUTTON}
                onClick={(event) => handleAction(event, resetNode)}
                disabled={isRunLocked}
                title={isRunLocked ? S.resetNodeLocked : S.resetNode}
            >
                <i className="ti ti-refresh"></i>
            </button>
            <button
                type="button"
                className={NODE_TOOL_BUTTON}
                onClick={(event) => handleAction(event, duplicateNode)}
                title={S.duplicateNode}
            >
                <i className="ti ti-copy"></i>
            </button>
            <button
                type="button"
                className={NODE_TOOL_BUTTON}
                onClick={(event) => handleAction(event, deleteNode)}
                disabled={isRunLocked}
                title={isRunLocked ? S.deleteNodeLocked : S.deleteNode}
            >
                <i className="ti ti-trash"></i>
            </button>
        </div>
    );
}

function ReviewBadge({ comments, note, status }) {
    const normalizedStatus = status || 'open';
    const commentCount = normalizeReviewComments(comments).length;
    const hasSignal = Boolean(String(note || '').trim()) || normalizedStatus !== 'open' || commentCount > 0;

    if (!hasSignal) {
        return null;
    }

    const label = REVIEW_STATUS_LABELS[normalizedStatus] || REVIEW_STATUS_LABELS.open;
    const icon = REVIEW_STATUS_ICONS[normalizedStatus] || REVIEW_STATUS_ICONS.open;
    const titleParts = [label];
    const cleanNote = String(note || '').trim();

    if (cleanNote) {
        titleParts.push(summarizeText(cleanNote, 120));
    }

    if (commentCount > 0) {
        titleParts.push(`${commentCount} ${VS_LOCALE === 'fr' ? 'commentaire' : 'comment'}${commentCount > 1 ? 's' : ''}`);
    }

    return (
        <span
            className={`badge shrink-0${normalizedStatus === 'approved' ? ' badge-success' : normalizedStatus === 'needs_work' ? ' badge-failure' : ''}`}
            data-tooltip={titleParts.join(' - ')}
            aria-label={titleParts.join(' - ')}
        >
            <i className={`ti ${icon}`}></i>
            {commentCount > 0 && commentCount}
        </span>
    );
}

function createReviewComment(body, currentUser = null) {
    const user = normalizeCurrentUserSnapshot(currentUser);

    return {
        author: user.name,
        authorAvatar: user.avatar,
        authorId: user.id,
        body: String(body || '').trim().slice(0, 500),
        createdAt: new Date().toISOString(),
        id: `review-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    };
}

function normalizeReviewComments(comments) {
    if (!Array.isArray(comments)) {
        return [];
    }

    return comments
        .map((comment, index) => {
            const body = String(comment?.body || comment?.comment || '').trim();

            if (!body) {
                return null;
            }

            return {
                author: String(comment?.author || (VS_LOCALE === 'fr' ? 'Vous' : 'You')).trim().slice(0, 80) || (VS_LOCALE === 'fr' ? 'Vous' : 'You'),
                authorAvatar: comment?.authorAvatar || comment?.author_avatar || '',
                authorId: comment?.authorId || comment?.author_id || null,
                body: body.slice(0, 500),
                createdAt: comment?.createdAt || comment?.created_at || new Date().toISOString(),
                id: String(comment?.id || `review-imported-${index}`),
            };
        })
        .filter(Boolean)
        .slice(-50);
}

function normalizeCurrentUserSnapshot(user = {}) {
    const source = user && typeof user === 'object' ? user : {};
    const name = [
        source.first_name || source.firstName,
        source.last_name || source.lastName,
    ].filter(Boolean).join(' ').trim()
        || source.name
        || source.email
        || (VS_LOCALE === 'fr' ? 'Vous' : 'You');

    return {
        avatar: source.avatar || '',
        id: source.id ? String(source.id) : null,
        isAdmin: Boolean(source.is_admin || source.isAdmin || source.role === 'admin' || source.role === 1),
        name: String(name).trim().slice(0, 80) || (VS_LOCALE === 'fr' ? 'Vous' : 'You'),
    };
}

function StatusDot({ status }) {
    const label = STATUS_LABELS[status] || status;
    const icon = STATUS_ICONS[status] || STATUS_ICONS.idle;

    return (
        <span className="avs-status" data-status={status} title={label} aria-label={label}>
            {icon === 'spinner' ? <Spinner size={14} /> : <i className={`ti ${icon}`}></i>}
            <span>{label}</span>
        </span>
    );
}

function useVisualStudio() {
    const context = useContext(VisualStudioContext);

    if (!context) {
        throw new Error((VS_LOCALE === 'fr' ? 'Le contexte du canva n’est pas disponible.' : 'Canva context is not available.'));
    }

    return context;
}

function normalizeAdapters(services) {
    const adapters = [];

    for (const service of services) {
        for (const model of service.models || []) {
            const adapter = {
                ...service,
                model,
                pinned: pins.isPinned(model.key, 'model'),
            };

            delete adapter.models;
            adapters.push(adapter);
        }
    }

    return applyAliasGrants(adapters).sort(sortModelAdapters);
}

function visualWorkflowTabs(kind = 'image') {
    if (kind === 'video') {
        return VISUAL_VIDEO_WORKFLOW_TABS;
    }

    if (kind === 'image') {
        return VISUAL_IMAGE_WORKFLOW_TABS;
    }

    return [];
}

function visualWorkflowForNode(node, kind = 'image', nodes = [], edges = []) {
    const role = getNodeRole(node) || node?.data?.role || '';

    if (kind === 'video' || role === 'videoGeneration') {
        const workflows = videoWorkflowsForNode(node, nodes, edges);
        return workflows[0] || 'video.create';
    }

    if (role === 'upscale') {
        return 'image.upscale';
    }

    if (role === 'removeBackground') {
        return 'image.remove-background';
    }

    if (IMAGE_EDIT_ROLES.includes(role)) {
        return 'image.edit';
    }

    if (role === 'modelCompare' || role === 'batchVariants' || role === 'imageGeneration') {
        return 'image.create';
    }

    return 'image.create';
}

function visualAdapterDisplayName(adapter, nodeOrRole = null, kind = 'image') {
    const workflow = typeof nodeOrRole === 'string'
        ? visualWorkflowForNode({ data: { role: nodeOrRole } }, kind)
        : visualWorkflowForNode(nodeOrRole, kind);

    return workflowAdapterDisplayName(adapter, workflow, visualWorkflowTabs(kind), kind);
}

function isImageUpscaleAdapter(adapter) {
    const config = adapter?.model?.config || {};

    return config.prompt === false && Boolean(config.images?.required);
}

function adapterProductWorkflows(adapter) {
    const kind = adapter?.model?.type === 'video' ? 'video' : 'image';
    return workflowAdapterWorkflows(adapter, kind);
}

function adapterSupportsAnyWorkflow(adapter, workflows = []) {
    if (!adapter?.model || !visibleStudioAdapters([adapter]).length) {
        return false;
    }

    if (!workflows.length) {
        return true;
    }

    const kind = workflows.some((workflow) => String(workflow).startsWith('video.'))
        ? 'video'
        : 'image';

    return workflows.some((workflow) => workflowAdapterMatches(adapter, workflow, kind));
}

function imageWorkflowsForRole(role) {
    if (role === 'upscale') {
        return ['image.upscale'];
    }

    if (role === 'removeBackground') {
        return ['image.remove-background'];
    }

    if (IMAGE_EDIT_ROLES.includes(role)) {
        return ['image.edit', 'image.remove-object', 'image.pattern'];
    }

    return ['image.create', 'image.pattern', 'image.vector'];
}

function isImageAdapterCompatibleWithRole(adapter, role) {
    if (!adapter?.model) {
        return false;
    }

    const workflows = imageWorkflowsForRole(role);

    if (role === 'upscale') {
        return isImageUpscaleAdapter(adapter) || workflowAdapterMatches(adapter, 'image.upscale', 'image');
    }

    return !isImageUpscaleAdapter(adapter) && adapterSupportsAnyWorkflow(adapter, workflows);
}

function filterImageAdaptersForRole(adapters, role) {
    return visibleStudioAdapters(adapters || []).filter((adapter) => isImageAdapterCompatibleWithRole(adapter, role));
}

function pickImageAdapterForRole(adapters, globalAdapter, role, modelKey = '') {
    const compatible = filterImageAdaptersForRole(adapters, role);
    const requestedKey = String(modelKey || '').trim();

    if (requestedKey) {
        const requestedAdapter = resolveAdapterAlias(adapters, requestedKey);
        return compatible.find((adapter) => adapter.model?.key === requestedAdapter?.model?.key) || null;
    }

    if (globalAdapter && compatible.some((adapter) => adapter.model?.key === globalAdapter.model?.key)) {
        return globalAdapter;
    }

    return compatible.find((adapter) => adapter.model?.granted)
        || compatible[0]
        || null;
}

function videoWorkflowsForInboundRoles(inboundRoles = []) {
    const hasVideoInput = inboundRoles.includes('videoInput');
    const hasAudioInput = inboundRoles.includes('audioGeneration');
    const hasMotionControl = inboundRoles.includes('motionPrompt') || inboundRoles.includes('cameraControl');
    const hasReferenceInput = inboundRoles.includes('referenceImage') || inboundRoles.includes('characterConsistency');
    const hasImageInput = inboundRoles.some((role) => (
        ['imageInput', 'endFrame'].includes(role)
        || IMAGE_PRODUCER_ROLES.includes(role)
    ));

    if (hasVideoInput) {
        if (hasAudioInput) {
            return ['video.lipsync', 'video.sound-effects', 'video.edit', 'video.upscale'];
        }

        if (hasImageInput || hasReferenceInput) {
            return ['video.swap', 'video.edit', 'video.upscale'];
        }

        return hasMotionControl
            ? ['video.motion', 'video.edit', 'video.upscale']
            : ['video.sound-effects', 'video.edit', 'video.upscale'];
    }

    if (hasMotionControl) {
        return ['video.motion', 'video.create'];
    }

    if (hasReferenceInput) {
        return ['video.reference', 'video.create'];
    }

    if (hasImageInput) {
        return ['video.create'];
    }

    return ['video.create', 'video.reference', 'video.motion'];
}

function videoWorkflowsForNode(node, nodes = [], edges = []) {
    const inboundRoles = edges
        .filter((edge) => edge.target === node?.id)
        .map((edge) => nodes.find((candidate) => candidate.id === edge.source))
        .filter(Boolean)
        .map(getNodeRole);

    return videoWorkflowsForInboundRoles(inboundRoles);
}

function filterVideoAdaptersForWorkflows(adapters, workflows = []) {
    return visibleStudioAdapters(adapters || []).filter((adapter) => adapterSupportsAnyWorkflow(adapter, workflows));
}

function filterVideoAdaptersForNode(adapters, node, nodes = [], edges = []) {
    return filterVideoAdaptersForWorkflows(adapters, videoWorkflowsForNode(node, nodes, edges));
}

function pickVideoAdapterForNode(adapters, globalAdapter, node, nodes = [], edges = [], modelKey = '', preferredModelKey = '') {
    const requestedKey = String(modelKey || '').trim();
    const workflows = videoWorkflowsForNode(node, nodes, edges);
    const compatible = filterVideoAdaptersForWorkflows(adapters, workflows);
    const canonicalKey = (key) => resolveAdapterAlias(adapters, key)?.model?.key || String(key || '').trim();

    const selected = selectCompatibleVideoAdapter(compatible, {
        requestedKey: canonicalKey(requestedKey),
        globalKey: canonicalKey(globalAdapter?.model?.key),
        preferredKey: canonicalKey(preferredModelKey),
    });
    if (!selected) return selected;
    const activeWorkflow = workflows.find((workflow) => adapterSupportsAnyWorkflow(selected, [workflow])) || 'video.create';
    return {
        ...selected,
        model: {
            ...selected.model,
            config: workflowActiveModelConfig(selected, activeWorkflow, 'video'),
        },
    };
}

function pickAdapterByKey(adapters, globalAdapter, modelKey = '') {
    const requestedKey = String(modelKey || '').trim();

    if (requestedKey) {
        return resolveAdapterAlias(adapters, requestedKey);
    }

    return globalAdapter || null;
}

function sortModelAdapters(a, b) {
    const grantedA = a.model.granted || false;
    const grantedB = b.model.granted || false;

    if (grantedA !== grantedB) {
        return Number(grantedB) - Number(grantedA);
    }

    const pinnedA = a.pinned || false;
    const pinnedB = b.pinned || false;

    if (pinnedA !== pinnedB) {
        return Number(pinnedB) - Number(pinnedA);
    }

    if (pinnedA && pinnedB) {
        return pins.getPinOrder(a.model.key, 'model') - pins.getPinOrder(b.model.key, 'model');
    }

    const rankA = Number(a.model.config?.product?.rank ?? 999);
    const rankB = Number(b.model.config?.product?.rank ?? 999);
    if (rankA !== rankB) {
        return rankA - rankB;
    }

    return String(a.model.name || '').localeCompare(String(b.model.name || ''));
}

function pickModel(adapters, preferred) {
    return adapters.find((adapter) => adapter.model.key === preferred)?.model.key
        || adapters.find((adapter) => adapter.model.granted)?.model.key
        || adapters[0]?.model.key
        || '';
}

function pickInitialModel(adapters, restored, preferred, lastUsedNamespace) {
    const lastUsedModel = getLastUsedModel(lastUsedNamespace);
    const candidates = [restored, lastUsedModel, preferred].filter(Boolean);

    for (const candidate of candidates) {
        if (adapters.some((adapter) => adapter.model.key === candidate)) {
            return candidate;
        }
    }

    return pickModel(adapters, preferred);
}

function getLastUsedModel(namespace) {
    if (typeof window === 'undefined') {
        return null;
    }

    return lastUsed.getLastUsed(namespace);
}

function getModelParamPresentation(kind, field) {
    const lookup = kind === 'video'
        ? VIDEO_MODEL_PARAM_PRESENTATION
        : IMAGE_MODEL_PARAM_PRESENTATION;

    return lookup[field.key] || {
        icon: 'ti-adjustments-horizontal',
        label: field.label || field.key,
    };
}

function modelParamEquals(left, right) {
    if ((typeof left === 'object' && left !== null) || (typeof right === 'object' && right !== null)) {
        try {
            return JSON.stringify(left ?? null) === JSON.stringify(right ?? null);
        } catch (error) {
            return false;
        }
    }

    return String(left ?? '') === String(right ?? '');
}

function hasModelOptionChanges(node, adapter, legacyParamKeys = {}) {
    if (!node) {
        return false;
    }

    const params = node.data?.params || {};

    if (Object.keys(params).length > 0) {
        return true;
    }

    if (String(node.data?.negativePrompt || '').trim()) {
        return true;
    }

    for (const field of adapter?.model?.config?.params || []) {
        const legacyKey = legacyParamKeys[field.key];

        if (legacyKey && node.data?.[legacyKey] !== undefined && node.data?.[legacyKey] !== null && node.data?.[legacyKey] !== '') {
            return true;
        }
    }

    return false;
}

function createModelOptionResetPatch(node, adapter, legacyParamKeys = {}) {
    const patch = {
        negativePrompt: '',
        params: {},
    };

    for (const field of adapter?.model?.config?.params || []) {
        const legacyKey = legacyParamKeys[field.key];

        if (legacyKey && Object.prototype.hasOwnProperty.call(node?.data || {}, legacyKey)) {
            patch[legacyKey] = null;
        }
    }

    return patch;
}

function getNodeRole(node) {
    if (!node) {
        return null;
    }

    if (node.data?.role) {
        return node.data.role;
    }

    if (node.type === 'promptNode') {
        return 'prompt';
    }

    if (node.type === 'motionNode') {
        return 'motionPrompt';
    }

    if (node.type === 'outputNode') {
        return 'finalOutput';
    }

    if (node.type === 'mediaNode') {
        return node.data?.kind === 'video' ? 'videoGeneration' : 'imageGeneration';
    }

    if (node.type === 'assetNode') {
        return node.data?.kind === 'reference' ? 'referenceImage' : 'imageInput';
    }

    if (node.type === 'frameNode') {
        return 'groupFrame';
    }

    return null;
}

function createNodeFromCatalog(catalogId, position) {
    const item = nodeCatalogItems().find((candidate) => candidate.id === catalogId);

    if (!item) {
        return null;
    }

    const role = item.data?.role;

    return {
        id: createNodeId(catalogId),
        type: item.type,
        position,
        data: {
            ...structuredCloneSafe(item.data),
            title: (role && S.roleLabels[role]) || item.title,
        },
    };
}

function createNodeDuplicate(node) {
    const { parentId, extent, expandParent, ...base } = sanitizeNode(node);
    // La copie repart sans historique d'exécution ni média de sortie.
    const data = Object.fromEntries(
        Object.entries(node.data || {}).filter(([key]) => !/^(runs|currentRunId.*|lastRunAt|image|video|audio)$/.test(key)),
    );

    return {
        ...base,
        id: createNodeId(getNodeRole(node) || node.type),
        position: {
            x: Number(node.position?.x || 0) + 36,
            y: Number(node.position?.y || 0) + 36,
        },
        data: {
            ...data,
            title: `${node.data?.title || (VS_LOCALE === 'fr' ? 'Nœud' : 'Node')} ${VS_LOCALE === 'fr' ? '(copie)' : 'copy'}`,
            status: TRANSIENT_NODE_STATUSES.has(node.data?.status) ? 'idle' : node.data?.status,
            error: null,
            output: null,
        },
    };
}

function createNodeReset(node) {
    const current = sanitizeNode(node);

    if (!current) {
        return null;
    }

    const role = getNodeRole(current);
    const item = nodeCatalogItems().find((candidate) => (
        candidate.id === role || candidate.data?.role === role
    ));
    const defaultData = item
        ? {
            ...structuredCloneSafe(item.data),
            title: item.title,
        }
        : {
            role,
            title: current.data?.title || (VS_LOCALE === 'fr' ? 'Nœud' : 'Node'),
        };
    const reviewData = {
        ...(current.data?.reviewStatus ? { reviewStatus: current.data.reviewStatus } : {}),
        ...(current.data?.reviewNote ? { reviewNote: current.data.reviewNote } : {}),
        ...(normalizeReviewComments(current.data?.reviewComments).length
            ? { reviewComments: normalizeReviewComments(current.data.reviewComments) }
            : {}),
    };
    const frameData = role === 'groupFrame'
        ? {
            frameHeight: clampFrameSize(current.data?.frameHeight, 180, 900, defaultData.frameHeight || 340),
            frameWidth: clampFrameSize(current.data?.frameWidth, 320, 1400, defaultData.frameWidth || 720),
        }
        : {};

    return {
        ...current,
        type: item?.type || current.type,
        data: {
            ...defaultData,
            ...reviewData,
            ...frameData,
        },
    };
}

function clearStaleNodeFailure(node) {
    const status = String(node?.data?.status || '').toLowerCase();

    if (!FAILED_NODE_STATUSES.has(status) && status !== 'cancelled') {
        return node;
    }

    return {
        ...node,
        data: {
            ...node.data,
            error: null,
            progress: null,
            status: getResourceOutputUrl(node.data?.output) ? 'complete' : 'idle',
        },
    };
}

function shouldClearStaleFailureFromPatch(patch) {
    if (!patch || typeof patch !== 'object') {
        return false;
    }

    if (['status', 'error', 'progress', 'output', 'runs'].some((key) => Object.prototype.hasOwnProperty.call(patch, key))) {
        return false;
    }

    return Object.keys(patch).some((key) => ![
        'title',
        'reviewStatus',
        'reviewNote',
        'reviewComments',
    ].includes(key));
}

function resetOutputsForSourceNode(nodes, edges, sourceId) {
    const sourceNode = nodes.find((node) => node.id === sourceId);
    const sourceRole = getNodeRole(sourceNode);
    const kinds = [];

    if (IMAGE_PRODUCER_ROLES.includes(sourceRole) || ['imageInput', 'referenceImage'].includes(sourceRole)) {
        kinds.push('image');
    }

    if (sourceRole === 'videoGeneration') {
        kinds.push('video');
    }

    if (AUDIO_ROLES.includes(sourceRole)) {
        kinds.push('audio');
    }

    if (kinds.length === 0) {
        return nodes;
    }

    const downstreamOutputIds = new Set(edges
        .filter((edge) => edge.source === sourceId)
        .map((edge) => nodes.find((node) => node.id === edge.target))
        .filter((node) => getNodeRole(node) === 'finalOutput')
        .map((node) => node.id));

    if (downstreamOutputIds.size === 0) {
        return nodes;
    }

    return nodes.map((node) => {
        if (!downstreamOutputIds.has(node.id)) {
            return node;
        }

        const nextData = { ...(node.data || {}) };

        kinds.forEach((kind) => {
            const sourceKey = `${kind}SourceNodeId`;

            if (!nextData[sourceKey] || nextData[sourceKey] === sourceId) {
                delete nextData[kind];
                delete nextData[sourceKey];
                delete nextData[`${kind}SourceRunId`];
                delete nextData[`${kind}SourceRunVersion`];
                delete nextData[`${kind}SourceNodeTitle`];
            }
        });

        return {
            ...node,
            data: nextData,
        };
    });
}

function clearNodeMediaOutput(nodes, edges, sourceId) {
    const sourceNode = nodes.find((node) => node.id === sourceId);

    if (!EXECUTABLE_ROLES.includes(getNodeRole(sourceNode))) {
        return nodes;
    }

    const nextNodes = nodes.map((node) => {
        if (node.id !== sourceId) {
            return node;
        }

        const nextData = { ...(node.data || {}) };

        delete nextData.output;
        delete nextData.currentRunId;
        delete nextData.currentRunVersion;
        delete nextData.runs;
        delete nextData.lastRunAt;
        delete nextData.error;
        delete nextData.progress;
        // Batch/compare nodes
        if (Array.isArray(nextData.outputs)) nextData.outputs = [];
        if ('selectedIndex' in nextData) nextData.selectedIndex = BATCH_ROLES.includes(getNodeRole(node)) ? 0 : null;

        return {
            ...node,
            data: {
                ...nextData,
                status: 'idle',
            },
        };
    });

    return resetOutputsForSourceNode(nextNodes, edges, sourceId);
}

function clearOutputKindData(node, kind) {
    const nextData = { ...(node.data || {}) };

    delete nextData[kind];
    delete nextData[`${kind}SourceNodeId`];
    delete nextData[`${kind}SourceRunId`];
    delete nextData[`${kind}SourceRunVersion`];
    delete nextData[`${kind}SourceNodeTitle`];

    return {
        ...node,
        data: nextData,
    };
}

function createNodeId(seed) {
    const suffix = Math.random().toString(36).slice(2, 7);

    return `${seed}-${Date.now()}-${suffix}`;
}

function clampFrameSize(value, min, max, fallback) {
    const numeric = Number(value || fallback);

    if (!Number.isFinite(numeric)) {
        return fallback;
    }

    return Math.min(Math.max(numeric, min), max);
}

function createFlowEdge(source, target, connection = {}) {
    return {
        ...connection,
        id: `${source}-${target}-${Date.now()}`,
        source,
        target,
        type: 'smoothstep',
        pathOptions: { borderRadius: 12 },
        markerEnd: { type: MarkerType.ArrowClosed },
    };
}

function getGroupableSelectedNodes(nodes, selectedNodeIds) {
    const selected = new Set(selectedNodeIds || []);

    return (nodes || []).filter((node) => (
        selected.has(node.id)
        && getNodeRole(node) !== 'groupFrame'
    ));
}

function createWorkflowGroupFromSelection(nodes, selectedNodeIds) {
    const nodeMap = new Map((nodes || []).map((node) => [node.id, node]));
    const selectedNodes = getGroupableSelectedNodes(nodes, selectedNodeIds);

    if (selectedNodes.length < 2) {
        return null;
    }

    const bounds = getNodesAbsoluteBounds(selectedNodes, nodeMap);

    if (!bounds) {
        return null;
    }

    const paddingX = 44;
    const paddingTop = 64;
    const paddingBottom = 44;
    const frameId = createNodeId('workflow');
    const existingWorkflowCount = (nodes || []).filter((node) => getNodeRole(node) === 'groupFrame').length;
    const framePosition = {
        x: Math.floor(bounds.x - paddingX),
        y: Math.floor(bounds.y - paddingTop),
    };
    const frameWidth = clampFrameSize(
        Math.ceil(bounds.width + (paddingX * 2)),
        320,
        1400,
        720
    );
    const frameHeight = clampFrameSize(
        Math.ceil(bounds.height + paddingTop + paddingBottom),
        180,
        900,
        340
    );
    const selectedIds = new Set(selectedNodes.map((node) => node.id));
    const frameNode = {
        id: frameId,
        type: 'frameNode',
        position: framePosition,
        selected: true,
        data: {
            role: 'groupFrame',
            title: `${S.workflowGroupTitle} ${existingWorkflowCount + 1}`,
            description: `${S.workflowGroupDescription} · ${selectedNodes.length} ${S.previewNodeCount}`,
            frameColor: inferWorkflowFrameTone(selectedNodes),
            frameHeight,
            frameWidth,
            isWorkflowGroup: true,
            workflowGroupId: frameId,
            workflowNodeIds: Array.from(selectedIds),
        },
    };
    const nextNodes = [];
    let insertedFrame = false;

    (nodes || []).forEach((node) => {
        if (!insertedFrame && selectedIds.has(node.id)) {
            nextNodes.push(frameNode);
            insertedFrame = true;
        }

        if (!selectedIds.has(node.id)) {
            nextNodes.push({ ...node, selected: false });
            return;
        }

        const absolutePosition = getNodeAbsolutePosition(node, nodeMap);

        nextNodes.push({
            ...node,
            parentId: frameId,
            extent: 'parent',
            expandParent: false,
            selected: false,
            position: {
                x: Math.round(absolutePosition.x - framePosition.x),
                y: Math.round(absolutePosition.y - framePosition.y),
            },
            data: {
                ...(node.data || {}),
                workflowGroupId: frameId,
            },
        });
    });

    if (!insertedFrame) {
        nextNodes.unshift(frameNode);
    }

    return {
        frame: frameNode,
        nodes: nextNodes,
        selectedCount: selectedNodes.length,
    };
}

function ungroupFrameChildren(nodes, frameId) {
    const nodeMap = new Map((nodes || []).map((node) => [node.id, node]));

    return (nodes || []).map((node) => {
        if (node.parentId !== frameId) {
            return node;
        }

        const absolutePosition = getNodeAbsolutePosition(node, nodeMap);
        const nextData = { ...(node.data || {}) };

        if (nextData.workflowGroupId === frameId) {
            delete nextData.workflowGroupId;
        }

        const nextNode = {
            ...node,
            position: absolutePosition,
            data: nextData,
        };

        delete nextNode.parentId;
        delete nextNode.extent;
        delete nextNode.expandParent;

        return nextNode;
    });
}

function getNodesAbsoluteBounds(nodes, nodeMap) {
    const boxes = (nodes || []).map((node) => {
        const position = getNodeAbsolutePosition(node, nodeMap);
        const size = getMiniMapNodeSize(node);

        return {
            x: position.x,
            y: position.y,
            width: size.width,
            height: size.height,
        };
    });

    if (!boxes.length) {
        return null;
    }

    const minX = Math.min(...boxes.map((box) => box.x));
    const minY = Math.min(...boxes.map((box) => box.y));
    const maxX = Math.max(...boxes.map((box) => box.x + box.width));
    const maxY = Math.max(...boxes.map((box) => box.y + box.height));

    return {
        x: minX,
        y: minY,
        width: maxX - minX,
        height: maxY - minY,
    };
}

function getNodeAbsolutePosition(node, nodeMap, visited = new Set()) {
    const x = Number(node?.position?.x || 0);
    const y = Number(node?.position?.y || 0);
    const parentId = node?.parentId;

    if (!parentId || visited.has(node.id)) {
        return { x, y };
    }

    visited.add(node.id);
    const parent = nodeMap instanceof Map ? nodeMap.get(parentId) : null;

    if (!parent) {
        return { x, y };
    }

    const parentPosition = getNodeAbsolutePosition(parent, nodeMap, visited);

    return {
        x: parentPosition.x + x,
        y: parentPosition.y + y,
    };
}

function inferWorkflowFrameTone(nodes) {
    const roles = new Set((nodes || []).map(getNodeRole));

    if (roles.has('finalOutput')) {
        return 'output';
    }

    if (roles.has('videoGeneration')) {
        return 'video';
    }

    if ([...roles].some((role) => IMAGE_PRODUCER_ROLES.includes(role) || IMAGE_EDIT_ROLES.includes(role))) {
        return 'image';
    }

    return 'neutral';
}

function hasEquivalentFlowEdge(edges, connection) {
    return (edges || []).some((edge) => (
        edge.source === connection?.source
        && edge.target === connection?.target
        && (edge.sourceHandle || null) === (connection?.sourceHandle || null)
        && (edge.targetHandle || null) === (connection?.targetHandle || null)
    ));
}

function getCanvasCenter(instance, count) {
    const rect = document.querySelector('.avs-flow-shell')?.getBoundingClientRect();
    const offset = (count % 5) * 18;

    if (rect && typeof instance.screenToFlowPosition === 'function') {
        const position = instance.screenToFlowPosition({
            x: rect.left + (rect.width / 2),
            y: rect.top + (rect.height / 2),
        });

        return {
            x: position.x + offset,
            y: position.y + offset,
        };
    }

    const viewport = instance.getViewport?.() || { x: 0, y: 0, zoom: 1 };
    const width = rect?.width || 1200;
    const height = rect?.height || 700;

    return {
        x: ((width / 2) - viewport.x) / viewport.zoom + offset,
        y: ((height / 2) - viewport.y) / viewport.zoom + offset,
    };
}

function isConnectionAllowed(connection, nodes, edges = []) {
    if (!connection?.source || !connection?.target || connection.source === connection.target) {
        return false;
    }

    const source = nodes.find((node) => node.id === connection.source);
    const target = nodes.find((node) => node.id === connection.target);
    const sourceRole = getNodeRole(source);
    const targetRole = getNodeRole(target);

    if (!sourceRole || !targetRole) {
        return false;
    }

    // Une boucle ne s'exécute jamais : la cible ne doit pas déjà mener à la source.
    if (hasPathBetween(connection.target, connection.source, edges)) {
        return false;
    }

    return (NODE_RULES[sourceRole] || []).includes(targetRole);
}

function resolveVideoValidationAdapter(node, modelContext = {}, nodes = [], edges = []) {
    return pickVideoAdapterForNode(
        modelContext.videoAdapters || [],
        modelContext.videoAdapter || null,
        node,
        nodes,
        edges,
        node?.data?.modelKey,
        modelContext.preferredVideoModelKey
    );
}

function videoNodeRequiresSourceImage(node, modelContext = {}, nodes = [], edges = []) {
    const adapter = resolveVideoValidationAdapter(node, modelContext, nodes, edges);

    return Boolean(adapter?.model?.config?.frames?.required);
}

function videoNodeRequiresSourceVideo(node, modelContext = {}, nodes = [], edges = []) {
    const adapter = resolveVideoValidationAdapter(node, modelContext, nodes, edges);
    const mediaInputs = adapter?.model?.config?.media_inputs || [];

    return mediaInputs.some((input) => input.required && input.field === 'video_url');
}

function validateFlow(nodes, edges, modelContext = {}) {
    const issues = [];
    const nodeIds = new Set(nodes.map((node) => node.id));
    const validEdges = [];

    for (const edge of edges) {
        if (!nodeIds.has(edge.source) || !nodeIds.has(edge.target)) {
            issues.push(createEdgeValidationIssue(
                edge,
                'missing_node',
                (VS_LOCALE === 'fr' ? 'Une connexion pointe vers un nœud manquant.' : 'A connection points to a missing node.'),
                nodes
            ));
            continue;
        }

        if (!isConnectionAllowed(edge, nodes)) {
            issues.push(createEdgeValidationIssue(
                edge,
                'invalid_connection',
                (VS_LOCALE === 'fr' ? 'Une connexion n’est pas prise en charge par ce flux.' : 'A connection is not supported by this flow.'),
                nodes
            ));
            continue;
        }

        validEdges.push(edge);
    }

    for (const nodeId of findCycleNodeIds(nodes, validEdges)) {
        const node = nodes.find((candidate) => candidate.id === nodeId);
        issues.push(createNodeValidationIssue(
            node,
            'cycle',
            VS_LOCALE === 'fr'
                ? `${node?.data?.title || 'Un nœud'} fait partie d’une boucle : le flux ne peut pas s’exécuter.`
                : `${node?.data?.title || 'A node'} is part of a loop: the flow cannot run.`
        ));
    }

    for (const node of nodes) {
        const role = getNodeRole(node);
        const inbound = validEdges.filter((edge) => edge.target === node.id);
        const outbound = validEdges.filter((edge) => edge.source === node.id);

        if (!isNodeRoleAvailable(role, modelContext.capabilities)) {
            issues.push(createNodeValidationIssue(
                node,
                'feature_disabled',
                getRoleUnavailableMessage(role)
            ));
            continue;
        }

        if (role === 'prompt' && outbound.length > 0 && !String(node.data?.prompt || '').trim()) {
            issues.push(createNodeValidationIssue(node, 'missing_prompt', (VS_LOCALE === 'fr' ? `${node.data?.title || 'Invite'} a besoin d’un texte.` : `${node.data?.title || 'Prompt'} needs text.`)));
        }

        if (role === 'imageInput' && outbound.length > 0 && !String(node.data?.imageUrl || '').trim()) {
            issues.push(createNodeValidationIssue(node, 'missing_image_url', (VS_LOCALE === 'fr' ? `${node.data?.title || 'Image source'} a besoin d’une image importée ou issue de la bibliothèque.` : `${node.data?.title || 'Image input'} needs an uploaded or library image.`)));
        }

        if (role === 'videoInput' && outbound.length > 0 && !String(node.data?.videoUrl || '').trim()) {
            issues.push(createNodeValidationIssue(node, 'missing_video_url', (VS_LOCALE === 'fr' ? `${node.data?.title || 'Vidéo source'} a besoin d’une source vidéo.` : `${node.data?.title || 'Video input'} needs a video source.`)));
        }

        if (role === 'maskInput' && outbound.length > 0 && !String(node.data?.imageUrl || '').trim()) {
            issues.push(createNodeValidationIssue(node, 'missing_mask_url', (VS_LOCALE === 'fr' ? `${node.data?.title || 'Masque'} a besoin d’une image importée ou issue de la bibliothèque.` : `${node.data?.title || 'Mask input'} needs an uploaded or library image.`)));
        }

        if (role === 'referenceImage' && outbound.length > 0 && !String(node.data?.imageUrl || '').trim()) {
            issues.push(createNodeValidationIssue(
                node,
                'missing_reference_url',
                VS_LOCALE === 'fr'
                    ? `${node.data?.title || 'Image de référence'} a besoin d’une image importée ou issue de la bibliothèque.`
                    : `${node.data?.title || 'Reference image'} needs an uploaded or library image.`
            ));
        }

        if (role === 'imageGeneration' && !hasInboundRole(inbound, nodes, ['prompt'])) {
            issues.push(createNodeValidationIssue(
                node,
                'missing_image_prompt',
                VS_LOCALE === 'fr'
                    ? `${node.data?.title || 'Génération d’image'} a besoin d’une invite en entrée.`
                    : `${node.data?.title || 'Image generation'} needs a prompt input.`
            ));
        }

        if (IMAGE_EDIT_ROLES.includes(role)) {
            const sourceRoles = role === 'backgroundReplace'
                ? [...IMAGE_SOURCE_ROLES, ...IMAGE_PRODUCER_ROLES]
                : [...EDIT_IMAGE_SOURCE_ROLES, ...IMAGE_PRODUCER_ROLES];

            if (!hasInboundRole(inbound, nodes, sourceRoles)) {
                issues.push(createNodeValidationIssue(node, 'missing_edit_source', (VS_LOCALE === 'fr' ? `${node.data?.title || 'Édition d’image'} a besoin d’une image source.` : `${node.data?.title || 'Image edit'} needs a source image.`)));
            }

            if (role === 'imageEdit' && !hasInboundRole(inbound, nodes, ['prompt']) && !String(node.data?.instruction || '').trim()) {
                issues.push(createNodeValidationIssue(
                    node,
                    'missing_edit_instruction',
                    VS_LOCALE === 'fr'
                        ? `${node.data?.title || 'Édition image'} a besoin d’une instruction ou d’une invite.`
                        : `${node.data?.title || 'Image edit'} needs an instruction or a prompt input.`
                ));
            }
        }

        if (UPSCALE_ROLES.includes(role)) {
            if (!hasInboundRole(inbound, nodes, [...EDIT_IMAGE_SOURCE_ROLES, ...IMAGE_PRODUCER_ROLES])) {
                issues.push(createNodeValidationIssue(
                    node,
                    'missing_upscale_source',
                    VS_LOCALE === 'fr'
                        ? `${node.data?.title || 'Amélioration'} a besoin d’une image source.`
                        : `${node.data?.title || 'Upscale'} needs a source image.`
                ));
            }
        }

        if (
            role === 'videoGeneration'
            && String(node.data?.modelKey || '').trim()
            && !resolveVideoValidationAdapter(node, modelContext, nodes, validEdges)
        ) {
            issues.push(createNodeValidationIssue(
                node,
                'incompatible_video_model',
                VS_LOCALE === 'fr'
                    ? `${node.data?.title || 'Génération vidéo'} utilise un modèle incompatible avec ses entrées connectées.`
                    : `${node.data?.title || 'Video generation'} uses a model that does not match its connected inputs.`
            ));
        }

        if (role === 'videoGeneration') {
            const frameAdapter = resolveVideoValidationAdapter(node, modelContext, nodes, validEdges);
            const durationIssue = videoDurationValidationMessage(node, frameAdapter);
            if (durationIssue) {
                issues.push(createNodeValidationIssue(node, 'unsupported_video_duration', durationIssue));
            }
            const frameLimit = Number(frameAdapter?.model?.config?.frames?.limit || 0);
            const connectedFrames = resolveVideoFramesForNode(nodes, validEdges, node.id).frames.length;

            if (frameLimit > 0 && connectedFrames > frameLimit) {
                issues.push(createNodeValidationIssue(
                    node,
                    'too_many_frames',
                    VS_LOCALE === 'fr'
                        ? `${node.data?.title || 'Génération vidéo'} : ${frameAdapter.model.name} n’accepte que ${frameLimit} image${frameLimit > 1 ? 's' : ''} en entrée, ${connectedFrames} sont connectées.`
                        : `${node.data?.title || 'Video generation'}: ${frameAdapter.model.name} accepts only ${frameLimit} input image${frameLimit > 1 ? 's' : ''}, ${connectedFrames} are connected.`
                ));
            }
        }

        if (
            role === 'videoGeneration'
            && videoNodeRequiresSourceImage(node, modelContext, nodes, validEdges)
            && !hasInboundRole(inbound, nodes, [...IMAGE_SOURCE_ROLES, ...IMAGE_PRODUCER_ROLES, 'endFrame'])
        ) {
            issues.push(createNodeValidationIssue(
                node,
                'missing_video_image',
                VS_LOCALE === 'fr'
                    ? `${node.data?.title || 'Génération vidéo'} a besoin d’une image en entrée.`
                    : `${node.data?.title || 'Video generation'} needs an image input.`
            ));
        }

        if (
            role === 'videoGeneration'
            && videoNodeRequiresSourceVideo(node, modelContext, nodes, validEdges)
            && !hasInboundRole(inbound, nodes, VIDEO_SOURCE_ROLES)
        ) {
            issues.push(createNodeValidationIssue(
                node,
                'missing_video_source',
                VS_LOCALE === 'fr'
                    ? `${node.data?.title || 'Génération vidéo'} a besoin d’une vidéo source.`
                    : `${node.data?.title || 'Video generation'} needs a source video.`
            ));
        }

        if (role === 'finalOutput' && inbound.length === 0) {
            issues.push(createNodeValidationIssue(
                node,
                'missing_output_input',
                VS_LOCALE === 'fr'
                    ? `${node.data?.title || 'Sortie finale'} a besoin d’un résultat entrant.`
                    : `${node.data?.title || 'Final output'} needs an incoming result.`
            ));
        }
    }

    return {
        isValid: issues.length === 0,
        issues,
    };
}

function videoDurationValidationMessage(node, adapter) {
    const duration = node?.data?.params?.duration;
    const options = adapter?.model?.config?.params?.find(param => param.key === 'duration')?.options || [];
    if (duration == null || duration === '' || !options.length
        || options.some(option => String(option.value) === String(duration))) return '';
    const allowed = options.map(option => option.value).join(', ');
    return VS_LOCALE === 'fr'
        ? `${node?.data?.title || 'Génération vidéo'} : choisissez une durée compatible (${allowed} secondes) dans les réglages du modèle.`
        : `${node?.data?.title || 'Video generation'}: choose a supported duration (${allowed} seconds) in the model settings.`;
}

function createNodeValidationIssue(node, type, message) {
    const role = getNodeRole(node);

    return {
        debug: {
            nodeId: node.id,
            nodeLabel: node.data?.title || ROLE_LABELS[role] || (VS_LOCALE === 'fr' ? 'Nœud' : 'Node'),
            nodeRole: role || 'unknown',
        },
        message,
        nodeId: node.id,
        nodeLabel: node.data?.title || ROLE_LABELS[role] || (VS_LOCALE === 'fr' ? 'Nœud' : 'Node'),
        nodeRole: role || 'unknown',
        type,
    };
}

function createEdgeValidationIssue(edge, type, message, nodes) {
    const source = nodes.find((node) => node.id === edge.source);
    const target = nodes.find((node) => node.id === edge.target);
    const sourceRole = getNodeRole(source);
    const targetRole = getNodeRole(target);

    return {
        debug: {
            edgeId: edge.id,
            sourceId: edge.source,
            sourceLabel: source?.data?.title || ROLE_LABELS[sourceRole] || (VS_LOCALE === 'fr' ? 'Source manquante' : 'Missing source'),
            sourceRole: sourceRole || 'missing',
            targetId: edge.target,
            targetLabel: target?.data?.title || ROLE_LABELS[targetRole] || (VS_LOCALE === 'fr' ? 'Cible manquante' : 'Missing target'),
            targetRole: targetRole || 'missing',
        },
        edgeId: edge.id,
        message,
        sourceId: edge.source,
        sourceLabel: source?.data?.title || ROLE_LABELS[sourceRole] || (VS_LOCALE === 'fr' ? 'Source manquante' : 'Missing source'),
        sourceRole: sourceRole || 'missing',
        targetId: edge.target,
        targetLabel: target?.data?.title || ROLE_LABELS[targetRole] || (VS_LOCALE === 'fr' ? 'Cible manquante' : 'Missing target'),
        targetRole: targetRole || 'missing',
        type,
    };
}

function hasInboundRole(inboundEdges, nodes, roles) {
    return inboundEdges.some((edge) => roles.includes(getNodeRole(nodes.find((node) => node.id === edge.source))));
}

function createValidationSignature(validation) {
    return validation.issues
        .map((issue) => `${issue.type}:${issue.nodeId || issue.edgeId || ''}:${issue.message}`)
        .join('|');
}

function compileStylePreset(node) {
    if (!node) return '';
    const key = node.data?.preset || '';
    const option = STYLE_PRESET_OPTIONS.find((o) => o.value === key);
    const base = option?.text || '';
    const notes = String(node.data?.notes || '').trim();
    if (!base && !notes) return '';
    return [base, notes].filter(Boolean).join(' ');
}

function compileColorPalette(node) {
    if (!node) return '';
    const key = node.data?.paletteKey || '';
    if (!key) return '';
    if (key === 'custom') {
        const custom = String(node.data?.customColors || '').trim();
        return custom ? (VS_LOCALE === 'fr' ? `Palette de couleurs : ${custom}` : `Color palette: ${custom}`) : '';
    }
    const option = COLOR_PALETTE_OPTIONS.find((o) => o.value === key);
    return option?.text || '';
}

function compileCharacterConsistency(node) {
    if (!node) return '';
    const name = String(node.data?.characterName || '').trim() || 'the character';
    const desc = String(node.data?.characterDesc || '').trim();
    const strength = Number(node.data?.strength ?? 75);
    const lines = [`Character consistency: ${name}`];
    if (desc) lines.push(desc);
    if (strength >= 80) {
        lines.push('Maintain exact likeness and character design strictly.');
    } else if (strength >= 50) {
        lines.push('Maintain character likeness and key design elements.');
    } else {
        lines.push('Use as a loose character reference.');
    }
    return lines.join('\n');
}

function resolvePromptForNode(nodes, edges, targetId) {
    const promptNode = findNearestInboundNode(nodes, edges, targetId, ['prompt']);
    const styleNode = findNearestInboundNode(nodes, edges, targetId, ['stylePreset']);
    const colorNode = findNearestInboundNode(nodes, edges, targetId, ['colorPalette']);
    const charNode = findNearestInboundNode(nodes, edges, targetId, ['characterConsistency']);
    const prompt = String(promptNode?.data?.prompt || '').trim();
    const styleNotes = String(promptNode?.data?.styleNotes || '').trim();
    const styleText = compileStylePreset(styleNode);
    const colorText = compileColorPalette(colorNode);
    const charText = compileCharacterConsistency(charNode);

    if (!prompt) {
        // Edit-style nodes carry their own instruction when no Prompt node is connected.
        const targetNode = nodes.find((node) => node.id === targetId);
        const instruction = String(targetNode?.data?.instruction || '').trim();
        const modifiers = [charText, styleText, colorText].filter(Boolean).join('\n\n');
        if (!instruction && !modifiers) return '';
        if (!instruction) return modifiers;
        return modifiers ? `${instruction}\n\n${modifiers}` : instruction;
    }

    const parts = [prompt];
    if (styleNotes) parts.push(`Style notes: ${styleNotes}`);
    if (charText) parts.push(charText);
    if (styleText) parts.push(styleText);
    if (colorText) parts.push(colorText);
    return parts.join('\n\n');
}

function resolveNegativePromptForNode(nodes, edges, targetId) {
    const promptNode = findNearestInboundNode(nodes, edges, targetId, ['prompt']);

    return String(promptNode?.data?.negativePrompt || '').trim();
}

function resolvePromptTextForNode(nodes, edges, targetId) {
    const promptNode = findNearestInboundNode(nodes, edges, targetId, ['prompt']);

    return String(promptNode?.data?.prompt || '').trim();
}

function resolveSpeechPromptForNode(nodes, edges, targetId) {
    return resolvePromptTextForNode(nodes, edges, targetId);
}

function resolveImagePromptForNode(nodes, edges, targetId) {
    const targetNode = nodes.find((node) => node.id === targetId);

    if (getNodeRole(targetNode) !== 'removeBackground') {
        return resolvePromptForNode(nodes, edges, targetId);
    }

    const instruction = String(
        targetNode?.data?.instruction
        || 'Remove the background and keep the subject on a transparent background.'
    ).trim();
    const promptNode = findNearestInboundNode(nodes, edges, targetId, ['prompt']);
    const upstreamPrompt = promptNode ? resolvePromptForNode(nodes, edges, targetId) : '';

    if (upstreamPrompt) {
        return `${instruction}\n\nAdditional context:\n${upstreamPrompt}`;
    }

    const modifiers = [
        compileCharacterConsistency(findNearestInboundNode(nodes, edges, targetId, ['characterConsistency'])),
        compileStylePreset(findNearestInboundNode(nodes, edges, targetId, ['stylePreset'])),
        compileColorPalette(findNearestInboundNode(nodes, edges, targetId, ['colorPalette'])),
    ].filter(Boolean).join('\n\n');

    return modifiers ? `${instruction}\n\n${modifiers}` : instruction;
}

function compileCameraTokens(cameraNode) {
    if (!cameraNode) {
        return '';
    }

    const move = cameraNode.data?.cameraMove || 'static';

    if (move === 'static') {
        return 'static camera';
    }

    const direction = cameraNode.data?.cameraDirection || 'none';
    const speed = cameraNode.data?.cameraSpeed || 'medium';
    const intensity = Number(cameraNode.data?.cameraIntensity ?? 50);
    const phrase = [speed !== 'medium' ? speed : '', move, direction !== 'none' ? direction : '']
        .filter(Boolean).join(' ');
    const intensityWord = intensity >= 75 ? 'strong camera motion' : intensity <= 25 ? 'subtle camera motion' : '';

    return [`${phrase} camera move`.trim(), intensityWord].filter(Boolean).join(', ');
}

function resolveMotionPromptForNode(nodes, edges, targetId) {
    const motionNode = findNearestInboundNode(nodes, edges, targetId, ['motionPrompt']);
    const cameraNode = findNearestInboundNode(nodes, edges, targetId, ['cameraControl']);
    const prompt = [
        motionNode ? resolvePromptTextForNode(nodes, edges, motionNode.id) : '',
        motionNode?.data?.prompt,
        motionNode?.data?.cameraMotion,
        motionNode?.data?.pacing,
        motionNode?.data?.subjectAction,
        motionNode?.data?.durationIntent,
        cameraNode ? resolvePromptTextForNode(nodes, edges, cameraNode.id) : '',
        compileCameraTokens(cameraNode),
    ].filter(Boolean).join(', ');

    return prompt.trim();
}

function resolveVideoPromptForNode(nodes, edges, targetId) {
    const visualPrompt = resolvePromptForNode(nodes, edges, targetId);
    const motionPrompt = resolveMotionPromptForNode(nodes, edges, targetId);

    if (visualPrompt && motionPrompt) {
        return `${visualPrompt}\n\nMotion direction: ${motionPrompt}`;
    }

    return motionPrompt || visualPrompt;
}

function createProjectContextPrompt(payload) {
    const context = payload?.context || {};
    const folder = context.folder || {};
    const parent = context.parent || {};
    const folderName = String(payload?.work_folder_name || folder.name || '').trim();
    const blocks = Array.isArray(payload?.relevant_context) ? payload.relevant_context : [];

    if (!folderName && !blocks.length) {
        return '';
    }

    const lines = [
        'Use this Avatawork work folder context as private working context for the generation.',
        'Do not reproduce this context block verbatim. Use it only to improve relevance and accuracy.',
    ];
    const parentName = String(parent.name || '').trim();
    const summary = summarizeText(folder.summary || '', 420);

    if (parentName) {
        lines.push(`Workspace: ${parentName}.`);
    }

    lines.push(`Project folder: ${folderName}.`);

    if (summary) {
        lines.push(`Brief: ${summary}`);
    }

    if (blocks.length) {
        lines.push('Relevant project context:');
        blocks.slice(0, 8).forEach((block, index) => {
            const title = String(block?.title || block?.type || `Context ${index + 1}`).trim();
            const text = summarizeText(block?.text || '', 700);

            if (text) {
                lines.push(`- ${title}: ${text}`);
            }
        });
    }

    return lines.join('\n');
}

function enrichPromptWithProjectContext(prompt, projectContext) {
    const basePrompt = String(prompt || '').trim();
    const context = String(projectContext || '').trim();

    if (!basePrompt || !context) {
        return basePrompt;
    }

    return `${context}\n\nGeneration prompt:\n${basePrompt}`;
}

// Resolves the ordered frames + routing mode for a video node.
// Precedence (matches FalAi/VideoService endpoint selection): reference > first-last > image.
function resolveVideoFramesForNode(nodes, edges, targetId) {
    const inbound = edges
        .filter((edge) => edge.target === targetId)
        .map((edge) => nodes.find((node) => node.id === edge.source))
        .filter(Boolean);

    const toFrame = (node) => ({
        id: node.id,
        providerUrl: resolveNodeProviderImageUrl(node),
        resourceId: resolveNodeImageResourceId(node),
        url: resolveNodeImageUrl(node),
    });

    const references = inbound
        .filter((node) => getNodeRole(node) === 'referenceImage')
        .map(toFrame)
        .filter((frame) => frame.url);

    if (references.length) {
        return { mode: 'reference', frames: references };
    }

    const startNode = inbound.find((node) => [...IMAGE_PRODUCER_ROLES, 'imageInput'].includes(getNodeRole(node)));
    const start = startNode ? toFrame(startNode) : null;
    const endNode = inbound.find((node) => getNodeRole(node) === 'endFrame');
    const end = endNode ? toFrame(endNode) : null;

    if (start?.url && end?.url) {
        return { mode: 'first-last', frames: [start, end] };
    }

    return { mode: 'image', frames: start?.url ? [start] : [] };
}

function resolveOutputSourceNode(nodes, edges, outputNode, kind) {
    if (!outputNode) {
        return null;
    }

    const matchesKind = kind === 'video'
        ? (node) => getNodeRole(node) === 'videoGeneration'
        : kind === 'audio'
            ? (node) => AUDIO_ROLES.includes(getNodeRole(node))
            : (node) => [...IMAGE_PRODUCER_ROLES, 'imageInput'].includes(getNodeRole(node));
    const storedSourceId = outputNode.data?.[`${kind}SourceNodeId`];
    const storedSource = storedSourceId
        ? nodes.find((node) => node.id === storedSourceId && matchesKind(node))
        : null;

    if (storedSource) {
        return storedSource;
    }

    return edges
        .filter((edge) => edge.target === outputNode.id)
        .map((edge) => nodes.find((node) => node.id === edge.source))
        .find(matchesKind) || null;
}

const IMAGE_SOURCE_ROLES = ['imageInput', 'referenceImage'];
const EDIT_IMAGE_SOURCE_ROLES = ['imageInput'];
const VIDEO_SOURCE_ROLES = ['videoInput'];
const IMAGE_EDIT_ROLES = ['imageEdit', 'removeBackground', 'backgroundReplace'];
const UPSCALE_ROLES = ['upscale'];
const BATCH_ROLES = ['batchVariants', 'modelCompare'];
const IMAGE_PRODUCER_ROLES = ['imageGeneration', ...IMAGE_EDIT_ROLES, ...UPSCALE_ROLES, ...BATCH_ROLES];
const AUDIO_ROLES = ['audioGeneration'];
const EXECUTABLE_ROLES = [...IMAGE_PRODUCER_ROLES, 'videoGeneration', ...AUDIO_ROLES];
const VIDEO_SUPPORT_ROLES = ['videoGeneration', 'videoInput', 'motionPrompt', 'cameraControl', 'endFrame'];
const SHARED_VISUAL_ROLES = ['prompt', 'imageInput', 'maskInput', 'referenceImage', 'stylePreset', 'colorPalette', 'characterConsistency'];

function normalizeVisualStudioCapabilities(raw = {}, config = {}) {
    const fromServices = (key) => Array.isArray(config[key]) && config[key].some((service) => (service.models || []).length);
    const normalizeCapability = (key, fallbackEnabled, defaultModel = null) => {
        const value = raw?.[key] || {};

        return {
            defaultModel: value.default_model ?? defaultModel,
            enabled: Boolean(value.enabled ?? fallbackEnabled),
            grantedModels: Array.isArray(value.granted_models) ? value.granted_models : [],
            servicesAvailable: Boolean(value.services_available ?? fallbackEnabled),
        };
    };

    return {
        imagine: normalizeCapability('imagine', fromServices('imageServices'), config.imageDefaultModel || null),
        video: normalizeCapability('video', fromServices('videoServices'), config.videoDefaultModel || null),
        voiceover: normalizeCapability('voiceover', fromServices('ttsServices'), null),
        visualStudio: {
            enabled: Boolean(raw?.visual_studio?.enabled ?? (fromServices('imageServices') || fromServices('videoServices'))),
        },
    };
}

function getGenerationEndpoint(kind, model = null) {
    if (kind === 'audio') {
        return model?.type === 'composition' ? '/ai/compositions' : '/ai/speeches';
    }

    return `/ai/${kind}s`;
}

function isCapabilityEnabled(capabilities, key) {
    return Boolean(capabilities?.[key]?.enabled);
}

function getRoleCapability(role) {
    if (IMAGE_PRODUCER_ROLES.includes(role)) {
        return 'imagine';
    }

    if (VIDEO_SUPPORT_ROLES.includes(role)) {
        return 'video';
    }

    if (AUDIO_ROLES.includes(role)) {
        return 'voiceover';
    }

    return null;
}

function isNodeRoleAvailable(role, capabilities) {
    const capability = getRoleCapability(role);

    if (capability) {
        return isCapabilityEnabled(capabilities, capability);
    }

    if (SHARED_VISUAL_ROLES.includes(role)) {
        return isCapabilityEnabled(capabilities, 'imagine')
            || isCapabilityEnabled(capabilities, 'video')
            || isCapabilityEnabled(capabilities, 'voiceover');
    }

    return true;
}

function getRoleUnavailableMessage(role) {
    const capability = getRoleCapability(role);

    if (capability === 'video') {
        return S.videoFeatureDisabled;
    }

    if (capability === 'voiceover') {
        return S.audioFeatureDisabled;
    }

    return S.imageFeatureDisabled;
}

function filterNodeCatalogForCapabilities(catalog, capabilities) {
    return catalog
        .map((group) => ({
            ...group,
            items: group.items.filter((item) => isNodeRoleAvailable(item.data?.role, capabilities)),
        }))
        .filter((group) => group.items.length > 0);
}

function templateHasAvailableRoles(template, capabilities) {
    const flow = typeof template?.createFlow === 'function'
        ? template.createFlow()
        : template?.flow || template;
    const nodes = Array.isArray(flow?.nodes) ? flow.nodes : [];

    return nodes.every((node) => isNodeRoleAvailable(getNodeRole(node), capabilities));
}

function filterTemplatesForCapabilities(templates, capabilities) {
    return templates.filter((template) => templateHasAvailableRoles(template, capabilities));
}

function resolveNodeImageUrl(node) {
    const role = getNodeRole(node);

    if (IMAGE_PRODUCER_ROLES.includes(role)) {
        return String(node?.data?.output?.output_file?.url || '').trim();
    }

    return String(node?.data?.imageUrl || '').trim();
}

function resolveNodeVideoUrl(node) {
    const role = getNodeRole(node);

    if (role === 'videoGeneration') {
        return String(node?.data?.output?.output_file?.url || '').trim();
    }

    return String(node?.data?.videoUrl || '').trim();
}

function resolveNodeAudioUrl(node) {
    const role = getNodeRole(node);

    if (role === 'audioGeneration') {
        return String(node?.data?.output?.output_file?.url || '').trim();
    }

    return String(node?.data?.audioUrl || '').trim();
}

function resolveNodeProviderImageUrl(node) {
    const role = getNodeRole(node);

    if (IMAGE_PRODUCER_ROLES.includes(role)) {
        return getResourceProviderOutputUrl(node?.data?.output);
    }

    return String(node?.data?.providerImageUrl || '').trim();
}

function resolveNodeImageResourceId(node) {
    const role = getNodeRole(node);

    if (IMAGE_PRODUCER_ROLES.includes(role)) {
        return String(node?.data?.output?.id || '').trim();
    }

    return String(node?.data?.sourceImageId || '').trim();
}

function resolveImageInputsForNode(nodes, edges, targetId) {
    const targetRole = getNodeRole(nodes.find((node) => node.id === targetId));
    const imageSourceRoles = (
        UPSCALE_ROLES.includes(targetRole)
        || (IMAGE_EDIT_ROLES.includes(targetRole) && targetRole !== 'backgroundReplace')
    )
        ? EDIT_IMAGE_SOURCE_ROLES
        : IMAGE_SOURCE_ROLES;
    const allowedRoles = [...imageSourceRoles, ...IMAGE_PRODUCER_ROLES, 'characterConsistency'];

    return edges
        .filter((edge) => edge.target === targetId)
        .map((edge) => nodes.find((node) => node.id === edge.source))
        .filter((node) => allowedRoles.includes(getNodeRole(node)))
        .map((node) => ({
            id: node.id,
            role: getNodeRole(node),
            url: resolveNodeImageUrl(node),
        }))
        .filter((input) => input.url);
}

function findNearestInboundNode(nodes, edges, targetId, roles) {
    const direct = edges
        .filter((edge) => edge.target === targetId)
        .map((edge) => nodes.find((node) => node.id === edge.source))
        .filter(Boolean);

    return direct.find((node) => roles.includes(getNodeRole(node))) || null;
}

function applyMediaResult(nodes, edges, sourceId, kind, resource, runContext = {}) {
    const sourceNode = nodes.find((node) => node.id === sourceId);
    const existingRuns = normalizeRunHistory(sourceNode?.data?.runs || []);
    const downstreamNodes = edges
        .filter((edge) => edge.source === sourceId)
        .map((edge) => nodes.find((node) => node.id === edge.target))
        .filter(Boolean);
    const downstreamOutputIds = new Set(downstreamNodes
        .filter((node) => getNodeRole(node) === 'finalOutput')
        .map((node) => node.id));
    const downstreamExecutableIds = new Set(downstreamNodes
        .filter((node) => EXECUTABLE_ROLES.includes(getNodeRole(node)))
        .map((node) => node.id));
    const run = createRunRecord(kind, resource, runContext, existingRuns);
    const failedResource = isFailedResource(resource);

    return nodes.map((node) => {
        if (node.id === sourceId) {
            const runs = [
                run,
                ...existingRuns.map((candidate) => ({
                    ...candidate,
                    active: false,
                })),
            ].filter(Boolean).slice(0, 8);

            return {
                ...node,
                data: {
                    ...node.data,
                    status: failedResource ? 'failed' : 'complete',
                    error: failedResource ? getResourceFailureMessage(
                        resource,
                        VS_LOCALE === 'fr'
                            ? `La génération ${kind === 'video' ? 'vidéo' : kind === 'audio' ? 'audio' : 'image'} a échoué.`
                            : `${kind} generation failed.`
                    ) : null,
                    output: resource,
                    currentRunId: run?.runId || run?.id || null,
                    currentRunVersion: run?.version || null,
                    runs,
                    lastRunAt: run?.createdAt || new Date().toISOString(),
                },
            };
        }

        if (downstreamOutputIds.has(node.id)) {
            return {
                ...node,
                data: {
                    ...node.data,
                    [kind]: resource,
                    [`${kind}SourceNodeId`]: sourceId,
                    [`${kind}SourceRunId`]: run?.runId || run?.id || null,
                    [`${kind}SourceRunVersion`]: run?.version || null,
                    [`${kind}SourceNodeTitle`]: sourceNode?.data?.title || null,
                },
            };
        }

        if (downstreamExecutableIds.has(node.id)) {
            return clearStaleNodeFailure(node);
        }

        return node;
    });
}

function syncStaticImageInputOutputs(nodes, edges, sourceId = null) {
    const sourceIds = sourceId
        ? new Set([sourceId])
        : new Set(nodes
            .filter((node) => getNodeRole(node) === 'imageInput')
            .map((node) => node.id));

    if (sourceIds.size === 0) {
        return nodes;
    }

    const sourceById = new Map(nodes.map((node) => [node.id, node]));
    const updatesByOutputId = new Map();

    for (const edge of edges || []) {
        if (!sourceIds.has(edge.source)) {
            continue;
        }

        const sourceNode = sourceById.get(edge.source);
        const outputNode = sourceById.get(edge.target);

        if (getNodeRole(sourceNode) !== 'imageInput' || getNodeRole(outputNode) !== 'finalOutput') {
            continue;
        }

        updatesByOutputId.set(outputNode.id, {
            resource: createStaticImageInputResource(sourceNode),
            sourceNode,
        });
    }

    if (updatesByOutputId.size === 0) {
        return nodes;
    }

    return nodes.map((node) => {
        const update = updatesByOutputId.get(node.id);

        if (!update) {
            return node;
        }

        const nextData = { ...(node.data || {}) };

        if (!update.resource) {
            if (!nextData.imageSourceNodeId || nextData.imageSourceNodeId === update.sourceNode?.id) {
                delete nextData.image;
                delete nextData.imageSourceNodeId;
                delete nextData.imageSourceRunId;
                delete nextData.imageSourceRunVersion;
                delete nextData.imageSourceNodeTitle;
            }
        } else {
            nextData.image = update.resource;
            nextData.imageSourceNodeId = update.sourceNode.id;
            nextData.imageSourceRunId = null;
            nextData.imageSourceRunVersion = null;
            nextData.imageSourceNodeTitle = update.sourceNode.data?.title || null;
        }

        return {
            ...node,
            data: nextData,
        };
    });
}

function createStaticImageInputResource(node) {
    const url = String(node?.data?.imageUrl || '').trim();

    if (!url) {
        return null;
    }

    return {
        object: 'image',
        id: node.data?.sourceImageId || null,
        model: null,
        title: node.data?.sourceImageTitle || node.data?.title || (VS_LOCALE === 'fr' ? 'Image source' : 'Image input'),
        cost: null,
        params: {},
        output_file: {
            object: 'file',
            id: null,
            url,
        },
        meta: {
            source: 'visual_studio_image_input',
        },
    };
}

function createRunRecord(kind, resource, context = {}, existingRuns = []) {
    if (!resource) {
        return null;
    }

    const previousRun = existingRuns[0] || null;
    const runId = `${kind}-run-${resource.id || Date.now()}-${Math.random().toString(36).slice(2, 6)}`;
    const failedResource = isFailedResource(resource);

    return {
        id: runId,
        runId,
        parentRunId: getRunRecordId(previousRun) || null,
        version: getNextRunVersion(existingRuns),
        active: true,
        kind,
        model: context.model || resource.model || null,
        prompt: context.prompt || resource.params?.prompt || null,
        resourceId: resource.id || null,
        resource: sanitizeMediaResourceForStorage(resource),
        error: failedResource ? getResourceFailureMessage(
            resource,
            VS_LOCALE === 'fr'
                ? `La génération ${kind === 'video' ? 'vidéo' : kind === 'audio' ? 'audio' : 'image'} a échoué.`
                : `${kind} generation failed.`
        ) : null,
        state: resource.state ?? null,
        url: resource.output_file?.url || null,
        createdAt: new Date().toISOString(),
    };
}

function normalizeRunHistory(runs = []) {
    const total = Array.isArray(runs) ? runs.length : 0;

    return (Array.isArray(runs) ? runs : [])
        .map((run, index) => normalizeRunRecord(run, index, total))
        .filter(Boolean);
}

function normalizeRunRecord(run, index = 0, total = 1) {
    if (!run || typeof run !== 'object') {
        return null;
    }

    const runId = getRunRecordId(run) || `run-${Date.now()}-${index}`;
    const version = Number(run.version || Math.max(1, total - index));

    return {
        ...run,
        id: String(run.id || runId),
        runId: String(runId),
        parentRunId: run.parentRunId ? String(run.parentRunId) : null,
        resource: sanitizeMediaResourceForStorage(run.resource),
        version: Number.isFinite(version) && version > 0 ? version : 1,
        active: run.active === true || index === 0,
        createdAt: run.createdAt || new Date().toISOString(),
    };
}

function getRunRecordId(run) {
    return run?.runId || run?.id || '';
}

function getNextRunVersion(runs = []) {
    const versions = normalizeRunHistory(runs).map((run) => Number(run.version || 0));
    const maxVersion = versions.length ? Math.max(...versions) : 0;

    return maxVersion + 1;
}

function formatRunVersion(run) {
    return `v${Number(run?.version || 1)}`;
}

function getFirstComparableRunKind(runs) {
    const counts = runs.reduce((acc, run) => {
        if (run?.kind) {
            acc[run.kind] = (acc[run.kind] || 0) + 1;
        }

        return acc;
    }, {});

    if (counts.image >= 2) {
        return 'image';
    }

    if (counts.video >= 2) {
        return 'video';
    }

    return runs[0]?.kind || null;
}

function promoteMediaRun(nodes, edges, sourceId, run) {
    const selectedRun = normalizeRunRecord(run, 0, 1);

    if (!selectedRun?.resource) {
        return nodes;
    }

    const kind = selectedRun.kind;
    const sourceNode = nodes.find((node) => node.id === sourceId);
    const promotedRun = {
        ...selectedRun,
        active: true,
        promotedAt: new Date().toISOString(),
    };
    const failedResource = isFailedResource(promotedRun.resource);
    const downstreamOutputIds = new Set(edges
        .filter((edge) => edge.source === sourceId)
        .map((edge) => nodes.find((node) => node.id === edge.target))
        .filter((node) => getNodeRole(node) === 'finalOutput')
        .map((node) => node.id));

    return nodes.map((node) => {
        if (node.id === sourceId) {
            const runs = [
                promotedRun,
                ...normalizeRunHistory(node.data?.runs || [])
                    .filter((candidate) => getRunRecordId(candidate) !== getRunRecordId(promotedRun))
                    .map((candidate) => ({
                        ...candidate,
                        active: false,
                    })),
            ].slice(0, 8);

            return {
                ...node,
                data: {
                    ...node.data,
                    status: failedResource ? 'failed' : 'complete',
                    error: failedResource ? getResourceFailureMessage(
                        promotedRun.resource,
                        VS_LOCALE === 'fr'
                            ? `La génération ${kind === 'video' ? 'vidéo' : kind === 'audio' ? 'audio' : 'image'} a échoué.`
                            : `${kind} generation failed.`
                    ) : null,
                    output: promotedRun.resource,
                    currentRunId: promotedRun.runId,
                    currentRunVersion: promotedRun.version,
                    runs,
                    lastRunAt: new Date().toISOString(),
                },
            };
        }

        if (downstreamOutputIds.has(node.id)) {
            return {
                ...node,
                data: {
                    ...node.data,
                    [kind]: promotedRun.resource,
                    [`${kind}SourceNodeId`]: sourceId,
                    [`${kind}SourceRunId`]: promotedRun.runId,
                    [`${kind}SourceRunVersion`]: promotedRun.version,
                    [`${kind}SourceNodeTitle`]: sourceNode?.data?.title || null,
                },
            };
        }

        return node;
    });
}

function getExecutableNodes(nodes, edges = []) {
    const depthByNodeId = createExecutionDepthMap(nodes, edges);

    return nodes
        .filter((node) => EXECUTABLE_ROLES.includes(getNodeRole(node)))
        .sort((a, b) => {
            const depthA = depthByNodeId.get(a.id) ?? 0;
            const depthB = depthByNodeId.get(b.id) ?? 0;

            if (depthA !== depthB) {
                return depthA - depthB;
            }

            const xDelta = Number(a.position?.x || 0) - Number(b.position?.x || 0);

            if (xDelta !== 0) {
                return xDelta;
            }

            return Number(a.position?.y || 0) - Number(b.position?.y || 0);
        });
}

function createExecutionDepthMap(nodes, edges) {
    const nodeIds = new Set(nodes.map((node) => node.id));
    const inboundByTarget = new Map();
    const depthByNodeId = new Map();

    for (const edge of edges || []) {
        if (!nodeIds.has(edge.source) || !nodeIds.has(edge.target)) {
            continue;
        }

        const inbound = inboundByTarget.get(edge.target) || [];
        inbound.push(edge.source);
        inboundByTarget.set(edge.target, inbound);
    }

    const visit = (nodeId, stack = new Set()) => {
        if (depthByNodeId.has(nodeId)) {
            return depthByNodeId.get(nodeId);
        }

        if (stack.has(nodeId)) {
            depthByNodeId.set(nodeId, 0);
            return 0;
        }

        const nextStack = new Set(stack);
        nextStack.add(nodeId);
        const parents = inboundByTarget.get(nodeId) || [];
        const depth = parents.length
            ? Math.max(...parents.map((parentId) => visit(parentId, nextStack))) + 1
            : 0;

        depthByNodeId.set(nodeId, depth);
        return depth;
    };

    for (const node of nodes) {
        visit(node.id);
    }

    return depthByNodeId;
}

/**
 * Groups executable nodes into sequential waves of parallel work.
 *
 * Wave 0: all executable nodes with no upstream executable dependencies.
 * Wave N: nodes whose deepest executable ancestor is in wave N-1.
 *
 * Nodes within a wave share no data dependencies and can be run concurrently.
 * The relative order of nodes inside each wave is preserved from the input
 * (which getExecutableNodes already sorts by depth → x → y).
 */
function buildExecutionWaves(executableNodes, nodes, edges) {
    if (!executableNodes.length) return [];

    const nodeIds = new Set(nodes.map((n) => n.id));
    const executableIds = new Set(executableNodes.map((n) => n.id));

    // Build predecessor map for the full graph
    const predecessors = new Map(nodes.map((n) => [n.id, []]));
    for (const edge of (edges || [])) {
        if (nodeIds.has(edge.source) && nodeIds.has(edge.target)) {
            predecessors.get(edge.target).push(edge.source);
        }
    }

    // For each executable node, discover all executable ancestors via BFS
    // through the full graph (including non-executable intermediary nodes).
    const execAncestors = new Map();
    for (const execNode of executableNodes) {
        const ancestors = new Set();
        const visited = new Set();
        const stack = [execNode.id];

        while (stack.length) {
            const id = stack.pop();
            if (visited.has(id)) continue;
            visited.add(id);

            for (const pred of (predecessors.get(id) || [])) {
                if (executableIds.has(pred)) {
                    ancestors.add(pred);
                }
                stack.push(pred);
            }
        }

        execAncestors.set(execNode.id, ancestors);
    }

    // Assign wave index: 0 if no executable ancestors, else 1 + max ancestor wave.
    const waveOf = new Map();
    const computeWave = (nodeId) => {
        if (waveOf.has(nodeId)) return waveOf.get(nodeId);
        const ancestors = execAncestors.get(nodeId) || new Set();
        const wave = ancestors.size
            ? 1 + Math.max(...[...ancestors].map(computeWave))
            : 0;
        waveOf.set(nodeId, wave);
        return wave;
    };
    for (const node of executableNodes) computeWave(node.id);

    // Group into ordered waves, preserving input order within each wave.
    const maxWave = Math.max(...[...waveOf.values()]);
    const waves = [];
    for (let i = 0; i <= maxWave; i++) {
        const group = executableNodes.filter((n) => waveOf.get(n.id) === i);
        if (group.length) waves.push(group);
    }

    return waves;
}

function createFlowCostEstimate(
    nodes,
    imageAdapter,
    videoAdapter,
    ttsAdapter,
    imageAdapters = [],
    videoAdapters = [],
    ttsAdapters = []
) {
    return (nodes || []).reduce((estimate, node) => {
        const cost = createExecutableCostEstimate(
            node,
            imageAdapter,
            videoAdapter,
            ttsAdapter,
            imageAdapters,
            videoAdapters,
            ttsAdapters
        );

        if (!cost) {
            return estimate;
        }

        estimate.executableCount += 1;
        estimate.total += cost.available ? cost.cost : 0;

        if (!cost.available) {
            estimate.unavailableCount += 1;
        }

        if (cost.available && cost.cost <= 0) {
            estimate.unknownCount += 1;
        }

        return estimate;
    }, {
        executableCount: 0,
        total: 0,
        unavailableCount: 0,
        unknownCount: 0,
    });
}

function createFlowPreflightSummary(
    nodes,
    edges,
    validation,
    imageAdapter,
    videoAdapter,
    ttsAdapter,
    imageAdapters = [],
    videoAdapters = [],
    ttsAdapters = []
) {
    const isFr = VS_LOCALE === 'fr';
    const normalizedNodes = Array.isArray(nodes) ? nodes : [];
    const normalizedEdges = Array.isArray(edges) ? edges : [];
    const issues = Array.isArray(validation?.issues) ? validation.issues : [];
    const executableNodes = getExecutableNodes(normalizedNodes, normalizedEdges);
    const estimate = createFlowCostEstimate(
        normalizedNodes,
        imageAdapter,
        videoAdapter,
        ttsAdapter,
        imageAdapters,
        videoAdapters,
        ttsAdapters
    );
    const lastRunAt = deriveFlowLastRunAt(normalizedNodes);
    const runErrors = deriveFlowErrors(normalizedNodes);
    const warnings = [];
    const hasUnavailableModels = estimate.unavailableCount > 0;
    const hasNoExecutableNodes = executableNodes.length === 0;
    const errorCount = issues.length + runErrors.length;

    if (!normalizedNodes.length) {
        warnings.push(isFr ? 'Ajouter un modèle ou un nœud.' : 'Add a template or node.');
    } else if (hasNoExecutableNodes) {
        warnings.push(isFr ? 'Ajouter un générateur image, vidéo ou audio.' : 'Add an image, video, or audio generator.');
    }

    if (hasUnavailableModels) {
        warnings.push(`${formatUnavailableModelCount(estimate.unavailableCount)}.`);
    }

    if (estimate.unknownCount > 0) {
        warnings.push(isFr
            ? `${estimate.unknownCount} coût${estimate.unknownCount > 1 ? 's' : ''} à confirmer.`
            : `${estimate.unknownCount} cost${estimate.unknownCount > 1 ? 's' : ''} to confirm.`);
    }

    const isReady = issues.length === 0 && !hasNoExecutableNodes && !hasUnavailableModels;
    const costState = hasUnavailableModels
        ? 'warning'
        : estimate.total > 0
            ? 'ready'
            : estimate.executableCount > 0
                ? 'unknown'
                : 'idle';
    const costLabel = hasUnavailableModels
        ? formatUnavailableModelCount(estimate.unavailableCount, true)
        : estimate.total > 0
            ? formatCredits(estimate.total)
            : estimate.executableCount > 0
                ? isFr ? 'À confirmer' : 'Unknown'
                : '0';
    const pendingCount = issues.length + runErrors.length + warnings.length;

    return {
        costLabel: costLabel === 'Unknown' ? S.costUnknown : costLabel,
        costState,
        edgeCount: normalizedEdges.length,
        executableCount: executableNodes.length,
        executableLabels: executableNodes.map((node) => node.data?.title || ROLE_LABELS[getNodeRole(node)] || node.id),
        errorLabel: String(errorCount),
        errorState: errorCount > 0 ? 'warning' : 'ready',
        isReady,
        issues,
        lastRunAt,
        lastRunLabel: formatPreflightLastRunAt(lastRunAt),
        lastRunState: lastRunAt ? 'ready' : 'idle',
        message: isReady
            ? (isFr ? 'Prêt' : 'OK')
            : `${pendingCount || 1} ${isFr ? 'point' : 'item'}${pendingCount > 1 ? 's' : ''}`,
        nodeCount: normalizedNodes.length,
        runErrors,
        warnings,
    };
}

function formatPreflightLastRunAt(value) {
    const date = value ? new Date(value) : null;

    if (!date || Number.isNaN(date.getTime())) {
        return VS_LOCALE === 'fr' ? 'Jamais' : 'Never';
    }

    const today = new Date();
    const sameDay = date.toDateString() === today.toDateString();

    if (sameDay) {
        return date.toLocaleTimeString([], {
            hour: '2-digit',
            minute: '2-digit',
        });
    }

    return date.toLocaleDateString(VS_LOCALE === 'fr' ? 'fr-FR' : 'en-US', {
        day: '2-digit',
        month: 'short',
    });
}

function createExecutableCostEstimate(
    nodeOrRole,
    imageAdapter,
    videoAdapter,
    ttsAdapter,
    imageAdapters = [],
    videoAdapters = [],
    ttsAdapters = []
) {
    const role = typeof nodeOrRole === 'string'
        ? nodeOrRole
        : getNodeRole(nodeOrRole) || nodeOrRole?.role;
    const data = typeof nodeOrRole === 'string'
        ? {}
        : (nodeOrRole?.data || nodeOrRole || {});

    if (role === 'batchVariants') {
        const adapter = pickImageAdapterForRole(imageAdapters, imageAdapter, role, data.modelKey);
        const count = Math.min(Math.max(1, Number(data.count) || 3), 4);

        return multiplyCostEstimate(createAdapterCostEstimate(adapter, 'image'), count);
    }

    if (role === 'modelCompare') {
        const slots = Array.isArray(data.slots) && data.slots.length
            ? data.slots
            : [{ modelKey: '' }, { modelKey: '' }];
        const estimates = slots.map((slot) => createAdapterCostEstimate(
            pickImageAdapterForRole(imageAdapters, imageAdapter, role, slot.modelKey),
            'image'
        ));

        return mergeCostEstimates(estimates, 'image');
    }

    if (IMAGE_PRODUCER_ROLES.includes(role)) {
        return createAdapterCostEstimate(
            pickImageAdapterForRole(imageAdapters, imageAdapter, role, data.modelKey),
            'image',
            data.params || {}
        );
    }

    if (role === 'videoGeneration') {
        return createAdapterCostEstimate(
            pickAdapterByKey(videoAdapters, videoAdapter, data.modelKey),
            'video',
            data.params || {}
        );
    }

    if (AUDIO_ROLES.includes(role)) {
        return createAdapterCostEstimate(
            pickAdapterByKey(ttsAdapters, ttsAdapter, data.modelKey),
            'tts'
        );
    }

    return null;
}

function multiplyCostEstimate(estimate, count) {
    const multiplier = Math.max(1, Number(count) || 1);

    return {
        ...estimate,
        cost: estimate.cost * multiplier,
    };
}

function mergeCostEstimates(estimates, kind) {
    const normalized = (estimates || []).filter(Boolean);
    const unavailable = normalized.filter((estimate) => !estimate.available);
    const names = normalized.map((estimate) => estimate.modelName).filter(Boolean);

    return {
        available: unavailable.length === 0 && normalized.length > 0,
        cost: normalized.reduce((total, estimate) => total + (estimate.available ? estimate.cost : 0), 0),
        kind,
        modelName: names.length ? names.join(', ') : null,
    };
}

function getNodeActualCost(node) {
    if (!node) {
        return 0;
    }

    return getResourceCost(node.data?.output);
}

function getResourceCost(resource) {
    const cost = Number(resource?.cost || 0);

    return Number.isFinite(cost) && cost > 0 ? cost : 0;
}

function formatCostEstimateLabel(estimate) {
    if (!estimate.available) {
        return S.modelUnavailable;
    }

    if (estimate.cost <= 0) {
        return S.costUnavailable;
    }

    return `${S.estimatePrefix} ${formatCredits(estimate.cost)}`;
}

function formatCredits(value) {
    const amount = Number(value || 0);

    if (!Number.isFinite(amount) || amount <= 0) {
        return `0 ${S.creditMany}`;
    }

    const formatted = amount % 1 === 0
        ? String(amount)
        : amount.toFixed(2).replace(/\.?0+$/, '');

    return `${formatted} ${amount === 1 ? S.creditOne : S.creditMany}`;
}

function createMiniMapSnapshot(nodes = [], edges = [], viewport = DEFAULT_VIEWPORT, shellSize = null) {
    const nodeMap = new Map(nodes.map((node) => [node.id, node]));
    const miniNodes = nodes.map((node) => {
        const role = getNodeRole(node);
        const size = getMiniMapNodeSize(node);
        const position = getNodeAbsolutePosition(node, nodeMap);

        return {
            data: createMiniMapNodeData(node),
            id: node.id,
            role,
            title: node.data?.title || ROLE_LABELS[role] || node.id,
            x: Number(position.x || 0),
            y: Number(position.y || 0),
            width: size.width,
            height: size.height,
        };
    });
    const miniEdges = edges.map((edge) => ({
        id: edge.id || `${edge.source}-${edge.target}`,
        source: edge.source,
        target: edge.target,
    }));
    const safeViewport = sanitizeViewport(viewport) || DEFAULT_VIEWPORT;

    return {
        edges: miniEdges,
        nodes: miniNodes,
        viewport: safeViewport,
        viewportRect: createMiniMapViewportRect(safeViewport, shellSize),
    };
}

function createMiniMapNodeData(node) {
    const data = node?.data || {};

    return {
        role: getNodeRole(node),
        kind: data.kind || null,
        modelKey: data.modelKey || '',
        params: { ...(data.params || {}) },
        count: data.count ?? null,
        slots: Array.isArray(data.slots)
            ? data.slots.map((slot) => ({ modelKey: slot?.modelKey || '' }))
            : null,
    };
}

function getMiniMapNodeSize(node) {
    const role = getNodeRole(node);

    if (role === 'groupFrame') {
        return {
            width: clampFrameSize(node.data?.frameWidth, 320, 1400, 720),
            height: clampFrameSize(node.data?.frameHeight, 180, 900, 340),
        };
    }

    const measured = node.measured || {};
    const width = Number(measured.width || node.width || (role === 'finalOutput' ? 280 : 240));
    const height = Number(measured.height || node.height || (role === 'finalOutput' ? 210 : role === 'motionPrompt' ? 150 : 180));

    return {
        width: Math.max(width, 120),
        height: Math.max(height, 80),
    };
}

function createMiniMapViewportRect(viewport, shellSize) {
    if (!shellSize?.width || !shellSize?.height || !viewport?.zoom) {
        return null;
    }

    return {
        x: -viewport.x / viewport.zoom,
        y: -viewport.y / viewport.zoom,
        width: shellSize.width / viewport.zoom,
        height: shellSize.height / viewport.zoom,
    };
}

function arrangeFlowNodes(nodes) {
    const rowsByColumn = new Map();
    const arrangedCandidates = nodes.filter((node) => getNodeRole(node) !== 'groupFrame' && !node.parentId);
    const sorted = [...arrangedCandidates].sort((a, b) => {
        const roleA = getNodeRole(a);
        const roleB = getNodeRole(b);
        const columnA = AUTO_LAYOUT_ROLE_COLUMNS[roleA] ?? 5;
        const columnB = AUTO_LAYOUT_ROLE_COLUMNS[roleB] ?? 5;

        if (columnA !== columnB) {
            return columnA - columnB;
        }

        const orderA = AUTO_LAYOUT_ROLE_ORDER[roleA] ?? 99;
        const orderB = AUTO_LAYOUT_ROLE_ORDER[roleB] ?? 99;

        if (orderA !== orderB) {
            return orderA - orderB;
        }

        const yA = Number(a.position?.y || 0);
        const yB = Number(b.position?.y || 0);

        if (yA !== yB) {
            return yA - yB;
        }

        return Number(a.position?.x || 0) - Number(b.position?.x || 0);
    });
    const positions = new Map();

    sorted.forEach((node) => {
        const role = getNodeRole(node);
        const column = AUTO_LAYOUT_ROLE_COLUMNS[role] ?? 5;
        const row = rowsByColumn.get(column) || 0;

        rowsByColumn.set(column, row + 1);
        positions.set(node.id, {
            x: AUTO_LAYOUT_START_X + column * AUTO_LAYOUT_COLUMN_GAP,
            y: AUTO_LAYOUT_START_Y + row * AUTO_LAYOUT_ROW_GAP,
        });
    });

    return nodes.map((node) => ({
        ...node,
        position: positions.get(node.id) || node.position,
    }));
}

function hasMeaningfulFlow(nodes, edges) {
    if (nodes.length !== defaultNodes.length || edges.length !== defaultEdges.length) {
        return true;
    }

    return nodes.some((node) => {
        const defaultNode = defaultNodes.find((candidate) => candidate.id === node.id);

        if (!defaultNode) {
            return true;
        }

        const data = node.data || {};
        const defaultData = defaultNode.data || {};

        return data.output
            || data.image
            || data.video
            || data.imageUrl
            || data.runs?.length
            || data.title !== defaultData.title
            || data.prompt !== defaultData.prompt;
    });
}

function uniqueProjectTitle(projects, baseTitle) {
    const used = new Set(projects.map((project) => String(project.title || '').trim()));

    if (!used.has(baseTitle)) {
        return baseTitle;
    }

    for (let index = 2; index < 100; index += 1) {
        const title = `${baseTitle} ${index}`;

        if (!used.has(title)) {
            return title;
        }
    }

    return `${baseTitle} ${Date.now()}`;
}

function isTextInputElement(target) {
    if (!(target instanceof HTMLElement)) {
        return false;
    }

    return ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)
        || target.isContentEditable;
}

function createTemplateFlowProposal(request, context = {}) {
    const normalized = String(request || '').toLowerCase();
    const hasIssues = Boolean(context.validation?.issues?.length);
    const wantsFix = /\b(fix|repair|correct|corrige|invalide|invalid)\b/.test(normalized);
    const wantsAdd = /\b(add|insert|ajoute|ajouter|ajout|mets|met)\b/.test(normalized);
    const wantsReference = /\b(reference|ref|style|composition|character|personnage|produit|product)\b/.test(normalized);
    const wantsImageToVideo = /\b(image to video|image-to-video|animate|animation|anime|video from image|source image)\b/.test(normalized)
        || normalized.includes('image en video');
    const wantsSport = /\b(sport|sports|athlete|football|jersey|pub sport|campagne sport)\b/.test(normalized);
    const wantsProduct = /\b(product|produit|packshot|hero shot|commercial)\b/.test(normalized);
    const promptText = createTemplateFlowPrompt(request, 'hybrid', wantsSport, wantsProduct);
    const motionText = createTemplateFlowMotion(request, 'hybrid', wantsSport, wantsProduct);

    if (wantsAdd && wantsReference && context.currentNodes?.length) {
        return createFlowReferenceAugmentProposal(context, {
            promptText,
            title: wantsProduct ? (VS_LOCALE === 'fr' ? 'Ajout d’une référence produit' : 'Product reference update') : (VS_LOCALE === 'fr' ? 'Ajout d’une référence' : 'Reference update'),
            wantsProduct,
        });
    }

    if ((wantsFix || hasIssues) && context.currentNodes?.length) {
        return createFlowRepairProposal(context, {
            motionText,
            promptText,
            title: createTemplateFlowTitle('fix-invalid-flow', wantsSport, wantsProduct),
            wantsProduct,
            wantsSport,
        });
    }

    let intent = 'hybrid';
    let template = SYSTEM_FLOW_TEMPLATES[0];

    if (wantsReference || wantsProduct) {
        intent = 'reference';
        template = SYSTEM_FLOW_TEMPLATES.find((candidate) => candidate.id === 'system-product-motion') || template;
    } else if (wantsImageToVideo && !wantsFix) {
        intent = 'image-to-video';
        template = SYSTEM_FLOW_TEMPLATES.find((candidate) => candidate.id === 'system-image-to-video') || template;
    } else if (wantsFix && hasIssues) {
        intent = 'fix-invalid-flow';
    }

    const flow = materializeTemplate(template);
    const title = createTemplateFlowTitle(intent, wantsSport, wantsProduct);
    const summary = createTemplateFlowSummary(intent, hasIssues);

    flow.nodes = flow.nodes.map((node) => {
        const role = getNodeRole(node);
        const data = { ...(node.data || {}) };

        if (role === 'prompt') {
            data.title = wantsProduct ? (VS_LOCALE === 'fr' ? 'Invite de campagne' : 'Campaign prompt') : wantsSport ? (VS_LOCALE === 'fr' ? 'Invite sport' : 'Sports prompt') : data.title;
            data.prompt = promptText;
        }

        if (role === 'motionPrompt') {
            data.prompt = motionText;
        }

        if (role === 'finalOutput') {
            data.outputName = VS_LOCALE === 'fr' ? `Sortie ${title}` : `${title} output`;
        }

        if (role === 'referenceImage' && wantsReference) {
            data.referenceRole = wantsProduct ? 'product' : 'style';
            data.weight = wantsProduct ? 55 : 45;
        }

        return {
            ...node,
            data,
        };
    });

    return {
        flow: {
            ...flow,
            viewport: flow.viewport || DEFAULT_VIEWPORT,
        },
        actions: [VS_LOCALE === 'fr' ? `Créer ${flow.nodes.length} nœuds à partir d’un modèle système.` : `Create ${flow.nodes.length} nodes from a system template.`],
        intent,
        mode: 'replace',
        summary,
        title,
    };
}

function createFlowRepairProposal(context = {}, options = {}) {
    const actions = [];
    let nodes = (context.currentNodes || []).map(sanitizeNode).filter(Boolean);
    let edges = (context.currentEdges || [])
        .map(sanitizeEdge)
        .filter((edge) => {
            const allowed = edge && isConnectionAllowed(edge, nodes);

            if (!allowed && edge) {
                actions.push(VS_LOCALE === 'fr' ? `Retirer la connexion non prise en charge ${edge.source} -> ${edge.target}.` : `Remove unsupported edge ${edge.source} -> ${edge.target}.`);
            }

            return allowed;
        });

    if (nodes.length === 0) {
        return createTemplateFlowProposal(options.promptText || seedPrompt, {});
    }

    const ensureNode = (role, dataPatch = {}) => {
        const existing = nodes.find((node) => getNodeRole(node) === role);

        if (existing) {
            return existing;
        }

        const node = createNodeFromCatalog(role, createFlowRepairNodePosition(nodes, role));

        if (!node) {
            return null;
        }

        node.data = {
            ...(node.data || {}),
            ...dataPatch,
        };
        nodes = [...nodes, node];
        actions.push(VS_LOCALE === 'fr' ? `Ajouter un nœud ${ROLE_LABELS[role] || role}.` : `Add ${ROLE_LABELS[role] || role} node.`);

        return node;
    };
    const connect = (source, target) => {
        if (!source || !target) {
            return;
        }

        if (edges.some((edge) => edge.source === source.id && edge.target === target.id)) {
            return;
        }

        if (!isConnectionAllowed({ source: source.id, target: target.id }, nodes)) {
            return;
        }

        edges = [...edges, createFlowEdge(source.id, target.id)];
        actions.push(`${VS_LOCALE === 'fr' ? 'Connecter' : 'Connect'} ${source.data?.title || source.id} -> ${target.data?.title || target.id}.`);
    };
    const ensurePrompt = () => {
        const prompt = ensureNode('prompt', {
            prompt: options.promptText || seedPrompt,
            title: options.wantsProduct ? (VS_LOCALE === 'fr' ? 'Invite de campagne' : 'Campaign prompt') : options.wantsSport ? (VS_LOCALE === 'fr' ? 'Invite sport' : 'Sports prompt') : (VS_LOCALE === 'fr' ? 'Invite' : 'Prompt'),
        });

        if (prompt && !String(prompt.data?.prompt || '').trim()) {
            prompt.data = {
                ...(prompt.data || {}),
                prompt: options.promptText || seedPrompt,
            };
            actions.push((VS_LOCALE === 'fr' ? 'Remplir l’invite vide avec la demande.' : 'Fill empty prompt with the request.'));
        }

        return prompt;
    };
    const ensureMotion = () => {
        const motion = ensureNode('motionPrompt', {
            prompt: options.motionText || (VS_LOCALE === 'fr' ? 'Travelling avant lent et cinématographique, mouvement naturel, rythme publicitaire premium.' : 'Slow cinematic push-in, natural movement, premium ad pacing.'),
        });

        if (motion && !String(motion.data?.prompt || '').trim()) {
            motion.data = {
                ...(motion.data || {}),
                prompt: options.motionText || (VS_LOCALE === 'fr' ? 'Travelling avant lent et cinématographique, mouvement naturel, rythme publicitaire premium.' : 'Slow cinematic push-in, natural movement, premium ad pacing.'),
            };
            actions.push((VS_LOCALE === 'fr' ? 'Remplir l’invite de mouvement vide.' : 'Fill empty motion prompt.'));
        }

        return motion;
    };
    const issueTypes = new Set((context.validation?.issues || []).map((issue) => issue.type));
    const hasAnyMedia = nodes.some((node) => ['imageGeneration', 'videoGeneration', 'imageInput'].includes(getNodeRole(node)));
    const needsMedia = issueTypes.has('missing_output_input') || !hasAnyMedia;

    if (issueTypes.has('missing_prompt')) {
        const promptText = options.promptText || seedPrompt;

        nodes = nodes.map((node) => {
            if (getNodeRole(node) !== 'prompt' || String(node.data?.prompt || '').trim()) {
                return node;
            }

            actions.push(VS_LOCALE === 'fr' ? `Remplir l’invite « ${node.data?.title || node.id} ».` : `Fill prompt "${node.data?.title || node.id}".`);
            return {
                ...node,
                data: {
                    ...(node.data || {}),
                    prompt: promptText,
                },
            };
        });
    }

    if (needsMedia && !nodes.some((node) => getNodeRole(node) === 'imageGeneration')) {
        ensureNode('imageGeneration', {
            description: __('Create the campaign still frame.'),
            ratio: '16:9',
        });
    }

    let prompt = nodes.find((node) => getNodeRole(node) === 'prompt');

    nodes
        .filter((node) => getNodeRole(node) === 'imageGeneration')
        .forEach((imageNode) => {
            const inbound = edges.filter((edge) => edge.target === imageNode.id);

            if (!hasInboundRole(inbound, nodes, ['prompt'])) {
                prompt = prompt || ensurePrompt();
                connect(prompt, imageNode);
            }
        });

    nodes
        .filter((node) => getNodeRole(node) === 'videoGeneration')
        .forEach((videoNode) => {
            const inbound = edges.filter((edge) => edge.target === videoNode.id);

            if (!hasInboundRole(inbound, nodes, [...IMAGE_SOURCE_ROLES, ...IMAGE_PRODUCER_ROLES])) {
                const image = nodes.find((node) => getNodeRole(node) === 'imageGeneration')
                    || ensureNode('imageGeneration', {
                        description: __('Create a source image for video.'),
                        ratio: '16:9',
                    });
                const imageInbound = edges.filter((edge) => edge.target === image?.id);

                if (image && !hasInboundRole(imageInbound, nodes, ['prompt'])) {
                    prompt = prompt || ensurePrompt();
                    connect(prompt, image);
                }

                connect(image, videoNode);
            }

            if (!hasInboundRole(inbound, nodes, ['motionPrompt'])) {
                connect(ensureMotion(), videoNode);
            }
        });

    if (!nodes.some((node) => getNodeRole(node) === 'finalOutput')) {
        ensureNode('finalOutput', {
            outputName: VS_LOCALE === 'fr' ? `Sortie ${options.title || 'Flux réparé'}` : `${options.title || 'Repaired flow'} output`,
        });
    }

    nodes
        .filter((node) => getNodeRole(node) === 'finalOutput')
        .forEach((outputNode) => {
            const inbound = edges.filter((edge) => edge.target === outputNode.id);

            if (inbound.length > 0) {
                return;
            }

            const video = nodes.find((node) => getNodeRole(node) === 'videoGeneration');
            const image = nodes.find((node) => getNodeRole(node) === 'imageGeneration')
                || nodes.find((node) => getNodeRole(node) === 'imageInput');

            connect(video || image, outputNode);
        });

    nodes = arrangeFlowNodes(nodes);

    return {
        actions: actions.length ? actions : [(VS_LOCALE === 'fr' ? 'Aucune réparation nécessaire : le flux actuel est déjà valide.' : 'No structural repair needed; current flow is already valid.')],
        flow: {
            edges,
            nodes,
            viewport: DEFAULT_VIEWPORT,
        },
        intent: 'repair-current-flow',
        mode: 'repair',
        summary: actions.length
            ? (VS_LOCALE === 'fr' ? 'Proposition de réparation à partir du canva actuel : les nœuds existants sont conservés, seule la structure manquante est ajoutée.' : 'Repair proposal based on the current canvas, preserving existing nodes and adding only missing structure.')
            : (VS_LOCALE === 'fr' ? 'Le flux actuel ne présente aucun problème structurel que la réparation automatique puisse résoudre.' : 'The current flow has no structural issue the automatic repair can resolve.'),
        title: options.title || (VS_LOCALE === 'fr' ? 'Flux actuel réparé' : 'Repaired current flow'),
    };
}

function createFlowReferenceAugmentProposal(context = {}, options = {}) {
    const actions = [];
    let nodes = (context.currentNodes || []).map(sanitizeNode).filter(Boolean);
    let edges = (context.currentEdges || [])
        .map(sanitizeEdge)
        .filter((edge) => edge && isConnectionAllowed(edge, nodes));

    if (nodes.length === 0) {
        return createTemplateFlowProposal(options.promptText || seedPrompt, {});
    }

    let imageNode = nodes.find((node) => getNodeRole(node) === 'imageGeneration');

    if (!imageNode) {
        imageNode = createNodeFromCatalog('imageGeneration', createFlowRepairNodePosition(nodes, 'imageGeneration'));

        if (imageNode) {
            nodes = [...nodes, imageNode];
            actions.push((VS_LOCALE === 'fr' ? 'Ajouter un nœud de génération d’image pour la référence.' : 'Add image generation node for the reference.'));
        }
    }

    let referenceNode = nodes.find((node) => getNodeRole(node) === 'referenceImage'
        && edges.some((edge) => edge.source === node.id && edge.target === imageNode?.id));

    if (!referenceNode) {
        referenceNode = createNodeFromCatalog('referenceImage', createFlowRepairNodePosition(nodes, 'referenceImage'));

        if (referenceNode) {
            referenceNode.data = {
                ...(referenceNode.data || {}),
                referenceRole: options.wantsProduct ? 'product' : 'style',
                title: options.wantsProduct ? (VS_LOCALE === 'fr' ? 'Référence produit' : 'Product reference') : (VS_LOCALE === 'fr' ? 'Référence de style' : 'Style reference'),
                weight: options.wantsProduct ? 55 : 45,
            };
            nodes = [...nodes, referenceNode];
            actions.push(VS_LOCALE === 'fr' ? `Ajouter un nœud ${referenceNode.data.title}.` : `Add ${referenceNode.data.title} node.`);
        }
    }

    const prompt = nodes.find((node) => getNodeRole(node) === 'prompt');

    if (prompt && imageNode && !edges.some((edge) => edge.source === prompt.id && edge.target === imageNode.id)) {
        edges = [...edges, createFlowEdge(prompt.id, imageNode.id)];
        actions.push(VS_LOCALE === 'fr'
            ? `Connectez ${prompt.data?.title || 'Invite'} -> ${imageNode.data?.title || 'Génération d’image'}.`
            : `${VS_LOCALE === 'fr' ? 'Connecter' : 'Connect'} ${prompt.data?.title || (VS_LOCALE === 'fr' ? 'Invite' : 'Prompt')} -> ${imageNode.data?.title || (VS_LOCALE === 'fr' ? 'Génération d’image' : 'Image generation')}.`);
    }

    if (referenceNode && imageNode && !edges.some((edge) => edge.source === referenceNode.id && edge.target === imageNode.id)) {
        edges = [...edges, createFlowEdge(referenceNode.id, imageNode.id)];
        actions.push(VS_LOCALE === 'fr'
            ? `Connectez ${referenceNode.data?.title || 'Image de référence'} -> ${imageNode.data?.title || 'Génération d’image'}.`
            : `${VS_LOCALE === 'fr' ? 'Connecter' : 'Connect'} ${referenceNode.data?.title || (VS_LOCALE === 'fr' ? 'Image de référence' : 'Reference image')} -> ${imageNode.data?.title || (VS_LOCALE === 'fr' ? 'Génération d’image' : 'Image generation')}.`);
    }

    nodes = arrangeFlowNodes(nodes);

    return {
        actions: actions.length ? actions : [VS_LOCALE === 'fr' ? 'L’entrée de référence existe déjà avant la génération d’image.' : 'Reference input already exists before image generation.'],
        flow: {
            edges,
            nodes,
            viewport: DEFAULT_VIEWPORT,
        },
        intent: 'add-reference-image',
        mode: 'update',
        summary: actions.length
            ? (VS_LOCALE === 'fr' ? 'Proposition de mise à jour à partir du canva actuel : ajout d’une image de référence avant la génération d’image.' : 'Update proposal based on the current canvas, adding a reference image before image generation.')
            : (VS_LOCALE === 'fr' ? 'Le flux actuel a déjà une image de référence connectée à la génération d’image.' : 'The current flow already has a reference image connected to image generation.'),
        title: options.title || (VS_LOCALE === 'fr' ? 'Ajout d’une référence' : 'Reference update'),
    };
}

function createFlowRepairNodePosition(nodes, role) {
    const column = AUTO_LAYOUT_ROLE_COLUMNS[role] ?? 5;
    const sameColumnCount = nodes.filter((node) => {
        const currentRole = getNodeRole(node);

        return (AUTO_LAYOUT_ROLE_COLUMNS[currentRole] ?? 5) === column;
    }).length;

    return {
        x: AUTO_LAYOUT_START_X + column * AUTO_LAYOUT_COLUMN_GAP,
        y: AUTO_LAYOUT_START_Y + sameColumnCount * AUTO_LAYOUT_ROW_GAP,
    };
}

function createTemplateFlowTitle(intent, wantsSport, wantsProduct) {
    if (intent === 'image-to-video') {
        return (VS_LOCALE === 'fr' ? 'Flux image vers vidéo' : 'Image to video flow');
    }

    if (intent === 'reference' && wantsProduct) {
        return (VS_LOCALE === 'fr' ? 'Flux animation produit' : 'Product motion flow');
    }

    if (wantsSport) {
        return (VS_LOCALE === 'fr' ? 'Flux campagne sport' : 'Sports campaign flow');
    }

    if (intent === 'fix-invalid-flow') {
        return (VS_LOCALE === 'fr' ? 'Flux hybride réparé' : 'Repaired hybrid flow');
    }

    return (VS_LOCALE === 'fr' ? 'Flux de génération hybride' : 'Hybrid generation flow');
}

function createTemplateFlowSummary(intent, hasIssues) {
    if (intent === 'image-to-video') {
        return (VS_LOCALE === 'fr' ? 'Image source, invite de mouvement, génération vidéo et sortie finale.' : 'Source image, motion prompt, video generation, and final output.');
    }

    if (intent === 'reference') {
        return (VS_LOCALE === 'fr' ? 'Invite, image source, image de référence, génération d’image, invite de mouvement, génération vidéo et sortie finale.' : 'Prompt, source image, reference image, still generation, motion prompt, video generation, and final output.');
    }

    if (intent === 'fix-invalid-flow' && hasIssues) {
        return (VS_LOCALE === 'fr' ? 'Flux hybride propre et valide, remplaçant les connexions incomplètes ou non prises en charge.' : 'Clean valid hybrid flow replacing unsupported or incomplete connections.');
    }

    return (VS_LOCALE === 'fr' ? 'Invite, génération d’image, invite de mouvement, génération vidéo et sortie finale.' : 'Prompt, image generation, motion prompt, video generation, and final output.');
}

function createTemplateFlowPrompt(request, intent, wantsSport, wantsProduct) {
    const cleanRequest = String(request || '').trim();

    if (wantsSport) {
        return 'Dynamic sports advertising concept, cinematic athlete action, bold graphic typography, premium lighting, confident campaign composition, sharp commercial detail.';
    }

    if (wantsProduct || intent === 'reference') {
        return (VS_LOCALE === 'fr' ? 'Image de campagne produit premium, composition hero épurée, lumière soignée, détail net des matières, finition commerciale haut de gamme.' : 'Premium product campaign image, clean hero composition, refined lighting, sharp material detail, high-end commercial finish.');
    }

    if (cleanRequest) {
        return VS_LOCALE === 'fr' ? `Créer un concept visuel soigné pour : ${cleanRequest}` : `Create a polished visual concept for: ${cleanRequest}`;
    }

    return seedPrompt;
}

function createTemplateFlowMotion(request, intent, wantsSport, wantsProduct) {
    if (wantsSport) {
        return (VS_LOCALE === 'fr' ? 'Travelling avant cinématographique, parallaxe énergique, mouvement caméra à l’épaule naturel, rythme publicitaire maîtrisé.' : 'Cinematic push-in, energetic parallax, natural handheld movement, controlled commercial pacing.');
    }

    if (wantsProduct || intent === 'reference') {
        return (VS_LOCALE === 'fr' ? 'Travelling avant lent, parallaxe subtile, révélation premium, mouvement de caméra maîtrisé.' : 'Slow dolly-in, subtle parallax, premium reveal, controlled camera movement.');
    }

    if (intent === 'image-to-video') {
        return (VS_LOCALE === 'fr' ? 'Mouvement de caméra naturel, profondeur subtile, mouvement réaliste du sujet.' : 'Natural camera motion, subtle depth, realistic subject movement.');
    }

    return (VS_LOCALE === 'fr' ? 'Travelling avant lent et cinématographique, mouvement naturel, rythme publicitaire premium.' : 'Slow cinematic push-in, natural movement, premium ad pacing.');
}

function materializeTemplate(template) {
    const flow = typeof template.createFlow === 'function' ? template.createFlow() : template;

    return {
        nodes: (flow.nodes || []).map((node) => sanitizeNodeForStorage(structuredCloneSafe(node))).filter(Boolean),
        edges: (flow.edges || []).map((edge) => sanitizeEdge(structuredCloneSafe(edge))).filter(Boolean),
        models: flow.models || {},
        viewport: sanitizeViewport(flow.viewport),
    };
}

function createTemplateDraft(title, nodeCount, edgeCount) {
    const baseTitle = String(title || DEFAULT_PROJECT_TITLE).trim() || DEFAULT_PROJECT_TITLE;

    return {
        category: 'custom',
        description: (VS_LOCALE === 'fr' ? `${nodeCount} nœuds / ${edgeCount} liens` : (VS_LOCALE === 'fr' ? `${nodeCount} nœuds / ${edgeCount} liens` : (VS_LOCALE === 'fr' ? `${nodeCount} nœuds / ${edgeCount} liens` : `${nodeCount} nodes / ${edgeCount} links`))),
        edgeCount,
        nodeCount,
        tags: '',
        title: (VS_LOCALE === 'fr' ? `Modèle ${baseTitle}` : `${baseTitle} template`).slice(0, 80),
    };
}

function createUserTemplateFromFlow(flow, draft, models, currentUser = null) {
    const nodes = (flow.nodes || []).map(sanitizeNodeForStorage).filter(Boolean);
    const edges = (flow.edges || []).map(sanitizeEdge).filter(Boolean);
    const title = String(draft?.title || (VS_LOCALE === 'fr' ? 'Modèle enregistré' : 'Saved template')).trim().slice(0, 80);
    const createdBy = normalizeTemplateAuthor(currentUser);

    if (!title || !nodes.length) {
        return null;
    }

    return {
        category: normalizeTemplateCategory(draft?.category),
        createdAt: new Date().toISOString(),
        createdBy,
        description: String(draft?.description || (VS_LOCALE === 'fr' ? `${nodes.length} nœuds / ${edges.length} liens` : (VS_LOCALE === 'fr' ? `${nodes.length} nœuds / ${edges.length} liens` : `${nodes.length} nodes / ${edges.length} links`))).trim().slice(0, 140),
        edgeCount: edges.length,
        edges,
        id: `user-template-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
        models: {
            image: models.image,
            video: models.video,
            tts: models.tts,
        },
        nodeCount: nodes.length,
        nodes,
        system: false,
        tags: normalizeTemplateTags(draft?.tags),
        title,
        viewport: sanitizeViewport(flow.viewport),
    };
}

function formatTemplateStats(template) {
    const nodeCount = template.nodeCount || (template.nodes || []).length;
    const edgeCount = template.edgeCount || (template.edges || []).length;

    return (VS_LOCALE === 'fr' ? `${nodeCount} nœuds / ${edgeCount} liens` : (VS_LOCALE === 'fr' ? `${nodeCount} nœuds / ${edgeCount} liens` : (VS_LOCALE === 'fr' ? `${nodeCount} nœuds / ${edgeCount} liens` : `${nodeCount} nodes / ${edgeCount} links`)));
}

function normalizeTemplateAuthor(author) {
    if (!author || typeof author !== 'object') {
        return null;
    }

    const name = String(author.name || [
        author.first_name || author.firstName,
        author.last_name || author.lastName,
    ].filter(Boolean).join(' ') || author.email || '').trim();

    if (!name && !author.id) {
        return null;
    }

    return {
        avatar: author.avatar || '',
        id: author.id ? String(author.id) : null,
        name: name.slice(0, 80) || 'Creator',
    };
}

function normalizeTemplateCategory(category) {
    const normalized = String(category || '').trim().toLowerCase();

    return TEMPLATE_CATEGORY_OPTIONS.some((option) => option.id === normalized)
        ? normalized
        : 'custom';
}

function formatTemplateCategory(category) {
    const normalized = normalizeTemplateCategory(category);

    return TEMPLATE_CATEGORY_OPTIONS.find((option) => option.id === normalized)?.label || (VS_LOCALE === 'fr' ? 'Personnalisé' : 'Custom');
}

function formatTemplateSource(template) {
    if (template?.system) {
        return 'System';
    }

    return template?.serverId ? 'Workspace' : 'Local';
}

function isTemplateEditable(template) {
    if (!template || template.system) {
        return false;
    }

    return !template.serverId || template.isOwner !== false;
}

function isTemplateSystem(template) {
    return template?.system === true;
}

function canManageSystemTemplate(template, currentUser) {
    return Boolean(
        currentUser?.isAdmin
        && template?.serverId
        && template?.isOwner !== false
    );
}

function isTemplatePublished(template) {
    return template?.visibility === 'published';
}

function formatTemplateAuthor(template) {
    return normalizeTemplateAuthor(template?.createdBy)?.name || '';
}

function formatTemplateSyncState(state) {
    switch (state) {
        case 'loading':
            return S.syncLoading;
        case 'saving':
            return S.syncSaving;
        case 'ready':
            return S.syncReady;
        default:
            return S.syncLocal;
    }
}

function normalizeTemplateTags(tags) {
    const source = Array.isArray(tags) ? tags : String(tags || '').split(',');
    const normalized = [];
    const seen = new Set();

    source.forEach((tag) => {
        const value = String(tag || '').trim().replace(/\s+/g, ' ').slice(0, 32);
        const key = value.toLowerCase();

        if (!value || seen.has(key)) {
            return;
        }

        seen.add(key);
        normalized.push(value);
    });

    return normalized.slice(0, 8);
}

function createTemplateCategoryOptions(templates) {
    const categoryIds = new Set(templates.map((template) => normalizeTemplateCategory(template.category)));

    return TEMPLATE_CATEGORY_OPTIONS.filter((category) => categoryIds.has(category.id));
}

function filterTemplates(templates, query, category, source = 'all', favoriteTemplateIds = new Set()) {
    const normalizedQuery = String(query || '').trim().toLowerCase();
    const normalizedCategory = category === 'all' ? 'all' : normalizeTemplateCategory(category);
    const normalizedSource = TEMPLATE_SOURCE_OPTIONS.some((option) => option.id === source)
        ? source
        : 'all';
    const favoriteSet = favoriteTemplateIds instanceof Set
        ? favoriteTemplateIds
        : new Set(Array.isArray(favoriteTemplateIds) ? favoriteTemplateIds : []);

    return templates.filter((template) => {
        const categoryMatches = normalizedCategory === 'all'
            || normalizeTemplateCategory(template.category) === normalizedCategory;
        const sourceMatches = normalizedSource === 'all' || templateMatchesSource(template, normalizedSource, favoriteSet);

        if (!categoryMatches || !sourceMatches) {
            return false;
        }

        if (!normalizedQuery) {
            return true;
        }

        return createTemplateSearchText(template).includes(normalizedQuery);
    });
}

function getPaletteNodeGroupMeta(group) {
    return PALETTE_NODE_GROUP_META[group] || {
        id: String(group || 'nodes').toLowerCase().replace(/[^a-z0-9]+/g, '-'),
        icon: 'ti-layout-grid',
        hint: 'Blocs Canva.',
    };
}

function filterNodeItems(items, query) {
    const normalizedQuery = String(query || '').trim().toLowerCase();
    const sourceItems = Array.isArray(items) ? items : [];

    if (!normalizedQuery) {
        return sourceItems;
    }

    return sourceItems.filter((item) => [
        item.id,
        item.title,
        item.description,
        item.data?.role,
    ].join(' ').toLowerCase().includes(normalizedQuery));
}

function templateMatchesSource(template, source, favoriteTemplateIds = new Set()) {
    switch (source) {
        case 'favorite':
            return favoriteTemplateIds.has(getTemplateFavoriteId(template));
        case 'system':
            return Boolean(template?.system);
        case 'mine':
            return !template?.system && isTemplateEditable(template);
        case 'published':
            return !template?.system && isTemplatePublished(template);
        case 'local':
            return !template?.system && !template?.serverId;
        default:
            return true;
    }
}

function getTemplateFavoriteId(template) {
    return String(template?.serverId || template?.id || '');
}

function createTemplateSearchText(template) {
    return [
        template.title,
        template.description,
        formatTemplateSource(template),
        formatTemplateCategory(template.category),
        formatTemplateAuthor(template),
        ...normalizeTemplateTags(template.tags),
    ].join(' ').toLowerCase();
}

function structuredCloneSafe(value) {
    return JSON.parse(JSON.stringify(value));
}

function getProjectIdFromLocation() {
    if (typeof window === 'undefined') {
        return null;
    }

    return new URLSearchParams(window.location.search).get('project') || null;
}

function restoreFlow(capabilities = null) {
    const fallbackFlow = createBlankFlow();

    try {
        const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');

        if (stored && Array.isArray(stored.nodes)) {
            const nodes = stored.nodes.map(sanitizeNodeForStorage).filter(Boolean);
            const edges = (stored.edges || []).map(sanitizeEdge).filter(Boolean);

            if (!nodes.length && stored.nodes.length > 0) {
                localStorage.removeItem(STORAGE_KEY);
                return {
                    nodes: fallbackFlow.nodes,
                    edges: fallbackFlow.edges,
                    errors: [],
                    lastRunAt: null,
                    metadata: {},
                    models: {},
                    projectId: null,
                    runLog: [],
                    selectedNodeId: null,
                    title: DEFAULT_PROJECT_TITLE,
                    viewport: null,
                };
            }

            const metadata = normalizeProjectMetadata(stored.metadata);

            return {
                nodes,
                edges,
                errors: Array.isArray(stored.errors) ? stored.errors : deriveFlowErrors(nodes),
                lastRunAt: stored.lastRunAt || deriveFlowLastRunAt(nodes),
                metadata,
                models: stored.models || {},
                projectId: stored.projectId || null,
                runLog: restoreRunLogFromFlow(stored, metadata),
                selectedNodeId: getSelectedNodeIdForNodes(stored.selectedNodeId, nodes),
                title: stored.title || DEFAULT_PROJECT_TITLE,
                viewport: sanitizeViewport(stored.viewport),
            };
        }
    } catch (error) {
        localStorage.removeItem(STORAGE_KEY);
    }

    return {
        nodes: fallbackFlow.nodes,
        edges: fallbackFlow.edges,
        errors: [],
        lastRunAt: null,
        metadata: {},
        models: {},
        projectId: null,
        runLog: [],
        selectedNodeId: null,
        title: DEFAULT_PROJECT_TITLE,
        viewport: null,
    };
}

function saveFlow(nodes, edges, meta = {}) {
    const runLog = Object.prototype.hasOwnProperty.call(meta, 'runLog')
        ? meta.runLog
        : readStoredRunLog();
    const selectedNodeId = Object.prototype.hasOwnProperty.call(meta, 'selectedNodeId')
        ? meta.selectedNodeId
        : readStoredSelectedNodeId();

    localStorage.setItem(STORAGE_KEY, JSON.stringify(createStoredFlow(nodes, edges, {
        ...meta,
        runLog,
        selectedNodeId,
    })));
}

function readStoredSelectedNodeId() {
    try {
        const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');

        return stored?.selectedNodeId || null;
    } catch (error) {
        return null;
    }
}

function restoreRunLogFromFlow(flow = {}, metadata = {}) {
    return normalizeRunLogEntries(
        flow?.runLog
        || flow?.run_log
        || metadata?.visual_studio_run_log
        || metadata?.run_log
        || []
    );
}

function readStoredRunLog() {
    try {
        const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');

        return restoreRunLogFromFlow(stored, normalizeProjectMetadata(stored?.metadata));
    } catch (error) {
        return [];
    }
}

function persistRunLogToStoredFlow(entries) {
    try {
        const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');

        if (!stored || typeof stored !== 'object') {
            return;
        }

        localStorage.setItem(STORAGE_KEY, JSON.stringify({
            ...stored,
            runLog: normalizeRunLogEntries(entries),
            savedAt: new Date().toISOString(),
        }));
    } catch (error) {
        // Local run logs are a recovery aid; ignore malformed local storage.
    }
}

function normalizeRunLogEntries(entries) {
    if (!Array.isArray(entries)) {
        return [];
    }

    return entries
        .map((entry, index) => {
            const message = String(entry?.message || '').trim();

            if (!message) {
                return null;
            }

            return {
                createdAt: normalizeRunLogDate(entry?.createdAt || entry?.created_at),
                details: normalizeRunLogDetails(entry?.details),
                id: String(entry?.id || `run-log-import-${index}`),
                level: normalizeRunLogLevel(entry?.level),
                message: message.slice(0, 180),
            };
        })
        .filter(Boolean)
        .slice(0, RUN_LOG_LIMIT);
}

function normalizeRunLogDate(value) {
    const date = value ? new Date(value) : new Date();

    return Number.isNaN(date.getTime()) ? new Date().toISOString() : date.toISOString();
}

function normalizeRunLogLevel(level) {
    const normalized = String(level || '').toLowerCase();

    return ['success', 'warning', 'error', 'info'].includes(normalized) ? normalized : 'info';
}

function normalizeRunLogDetails(details) {
    if (!details || typeof details !== 'object' || Array.isArray(details)) {
        return {};
    }

    return Object.entries(details).reduce((normalized, [key, value]) => {
        if (!key || value === undefined || typeof value === 'function') {
            return normalized;
        }

        normalized[key] = normalizeRunLogValue(value, 0);
        return normalized;
    }, {});
}

function normalizeRunLogValue(value, depth) {
    if (value === null || value === undefined) {
        return value ?? null;
    }

    if (typeof value === 'string') {
        return value.slice(0, 220);
    }

    if (typeof value === 'number' || typeof value === 'boolean') {
        return value;
    }

    if (depth >= 2) {
        return '[object]';
    }

    if (Array.isArray(value)) {
        return value.slice(0, 8).map((item) => normalizeRunLogValue(item, depth + 1));
    }

    if (typeof value === 'object') {
        return Object.entries(value)
            .slice(0, 12)
            .reduce((normalized, [key, item]) => {
                normalized[key] = normalizeRunLogValue(item, depth + 1);
                return normalized;
            }, {});
    }

    return String(value).slice(0, 220);
}

function normalizeProjectMetadata(metadata) {
    if (!metadata || typeof metadata !== 'object' || Array.isArray(metadata)) {
        return {};
    }

    return Object.entries(metadata).reduce((normalized, [key, value]) => {
        if (!key || value === undefined || value === null || typeof value === 'function') {
            return normalized;
        }

        normalized[key] = value;
        return normalized;
    }, {});
}

/**
 * Ce qu'un fichier exporté peut emporter : ni le jeton du lien public, ni
 * le dossier de travail de cet espace. Le fichier circule, le jeton non.
 */
export function exportableProjectMetadata(metadata) {
    return Object.entries(normalizeProjectMetadata(metadata)).reduce((kept, [key, value]) => {
        if (key === 'read_only_share' || key.startsWith('work_folder_')) {
            return kept;
        }

        kept[key] = value;
        return kept;
    }, {});
}

function getReadOnlyShare(metadata) {
    const share = metadata?.read_only_share;

    if (!share || typeof share !== 'object' || share.enabled !== true || !share.token) {
        return null;
    }

    return {
        createdAt: share.created_at || null,
        token: String(share.token),
        updatedAt: share.updated_at || null,
    };
}

function createReadOnlyShareUrl(projectId, metadata) {
    const share = getReadOnlyShare(metadata);

    if (!projectId || !share?.token || typeof window === 'undefined') {
        return '';
    }

    return `${window.location.origin}/visual-studio/shared/${projectId}/${share.token}`;
}

function normalizeWorkFolder(folder) {
    if (!folder?.id) {
        return null;
    }

    return {
        href: folder.href || `/app/work-folders/${folder.id}`,
        id: String(folder.id),
        name: String(folder.name || __('Untitled folder')),
        parentId: folder.parent?.id ? String(folder.parent.id) : '',
        // The whole readable path above the folder, e.g. "Client / Project".
        parentName: (folder.ancestors || []).map((ancestor) => ancestor.name).join(' / ')
            || (folder.parent?.name ? String(folder.parent.name) : ''),
        summary: folder.summary || '',
        type: folder.type || 'project',
        typeLabel: folder.type_label || 'Project folder',
    };
}

function resolveLinkedWorkFolder(metadata, workFolders) {
    const folderId = metadata?.work_folder_id || '';

    if (!folderId) {
        return null;
    }

    return workFolders.find((folder) => folder.id === folderId) || {
        href: metadata.work_folder_href || `/app/work-folders/${folderId}`,
        id: folderId,
        name: metadata.work_folder_name || 'Linked folder',
        parentId: metadata.work_folder_parent_id || '',
        parentName: metadata.work_folder_parent_name || '',
        summary: metadata.work_folder_summary || '',
        type: metadata.work_folder_type || 'project',
        typeLabel: 'Project folder',
    };
}

function mergeWorkFolderMetadata(metadata, folder) {
    return normalizeProjectMetadata({
        ...clearWorkFolderMetadata(metadata),
        work_folder_href: folder.href,
        work_folder_id: folder.id,
        work_folder_name: folder.name,
        work_folder_parent_id: folder.parentId || '',
        work_folder_parent_name: folder.parentName || '',
        work_folder_summary: folder.summary || '',
        work_folder_type: folder.type || 'project',
    });
}

function clearWorkFolderMetadata(metadata) {
    const next = normalizeProjectMetadata(metadata);

    [
        'work_folder_href',
        'work_folder_id',
        'work_folder_name',
        'work_folder_parent_id',
        'work_folder_parent_name',
        'work_folder_summary',
        'work_folder_type',
    ].forEach((key) => {
        delete next[key];
    });

    return next;
}

function formatWorkFolderOption(folder) {
    return folder.parentName ? `${folder.parentName} / ${folder.name}` : folder.name;
}

function matchesContextPickerItem(item, needle) {
    return [
        item.title,
        item.badge,
        item.meta,
        item.description,
    ]
        .filter(Boolean)
        .some((value) => String(value).toLocaleLowerCase().includes(needle));
}

function formatContextDate(value) {
    const date = contextDate(value);
    if (!date) return '';

    try {
        return new Intl.DateTimeFormat(VS_LOCALE === 'fr' ? 'fr-FR' : 'en-US', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
        }).format(date);
    } catch (error) {
        return date.toLocaleDateString();
    }
}

function createOutputSaveToast(folderLinkState, folderMemoryState) {
    if (folderMemoryState === 'created' && (folderLinkState === 'linked' || folderLinkState === 'already-linked')) {
        return (VS_LOCALE === 'fr' ? 'Enregistré et ajouté au dossier.' : 'Saved and added to project folder.');
    }

    if (folderMemoryState === 'created') {
        return (VS_LOCALE === 'fr' ? 'Enregistré dans la mémoire du projet.' : 'Saved as project memory.');
    }

    if (folderMemoryState === 'failed' && folderLinkState === 'failed') {
        return VS_LOCALE === 'fr' ? 'Enregistré ; mise à jour du dossier échouée.' : 'Saved; folder update failed.';
    }

    if (folderMemoryState === 'failed') {
        return (VS_LOCALE === 'fr' ? 'Enregistré ; échec de la mémoire du projet.' : 'Saved; project memory failed.');
    }

    if (folderLinkState === 'linked') {
        return (VS_LOCALE === 'fr' ? 'Enregistré et lié au dossier.' : 'Saved and linked to folder.');
    }

    if (folderLinkState === 'already-linked') {
        return (VS_LOCALE === 'fr' ? 'Enregistré ; déjà lié au dossier.' : 'Saved; already linked to folder.');
    }

    if (folderLinkState === 'failed') {
        return VS_LOCALE === 'fr' ? 'Enregistré ; liaison au dossier échouée.' : 'Saved; folder link failed.';
    }

    return VS_LOCALE === 'fr' ? 'Enregistré dans la bibliothèque.' : 'Saved to library.';
}

function createOutputMemoryTitle(kind, title) {
    const label = VS_LOCALE === 'fr'
        ? (kind === 'video' ? 'Sortie vidéo' : kind === 'audio' ? 'Sortie audio' : 'Sortie image')
        : (kind === 'video' ? 'Video output' : kind === 'audio' ? 'Audio output' : 'Image output');
    const baseTitle = String(title || label).trim();

    return `${label}: ${baseTitle}`.slice(0, 255);
}

function createOutputMemoryBody(resource, kind, title, context = {}) {
    const outputUrl = getResourceOutputUrl(resource);
    const prompt = getResourcePrompt(resource);
    const decisionNote = String(context.decisionNote || '').trim();
    const lines = [
        VS_LOCALE === 'fr'
            ? `Sortie ${kind === 'video' ? 'vidéo' : kind} du canva enregistrée depuis ${context.projectTitle || DEFAULT_PROJECT_TITLE}.`
            : `Canva ${kind} output saved from ${context.projectTitle || DEFAULT_PROJECT_TITLE}.`,
        '',
        `${VS_LOCALE === 'fr' ? 'Titre' : 'Title'}: ${title}`,
        `${VS_LOCALE === 'fr' ? 'Ressource de bibliothèque' : 'Library resource'}: ${resource?.id || (VS_LOCALE === 'fr' ? 'inconnue' : 'unknown')}`,
    ];

    if (outputUrl) {
        lines.push(`${VS_LOCALE === 'fr' ? 'Lien de sortie' : 'Output link'}: ${outputUrl}`);
    }

    if (prompt) {
        lines.push('', `${VS_LOCALE === 'fr' ? 'Invite' : 'Prompt'}: ${summarizeText(prompt, 900)}`);
    }

    if (decisionNote) {
        lines.push('', `Decision note: ${summarizeText(decisionNote, 900)}`);
    }

    return lines.join('\n');
}

function createOutputMemoryMetadata(resource, kind, context = {}) {
    return {
        resource_id: resource?.id || '',
        resource_object: resource?.object || '',
        resource_url: getResourceOutputUrl(resource),
        source: 'visual_studio',
        visual_studio_decision_note: String(context.decisionNote || '').trim(),
        visual_studio_folder_id: context.folderId || '',
        visual_studio_folder_name: context.folderName || '',
        visual_studio_output_kind: kind,
        visual_studio_project_id: context.projectId || '',
        visual_studio_project_title: context.projectTitle || DEFAULT_PROJECT_TITLE,
        visual_studio_resource_state: resource?.state ?? null,
    };
}

function getResourceOutputUrl(resource) {
    return resource?.output_file?.url
        || resource?.url
        || resource?.image?.url
        || resource?.video?.url
        || '';
}

function getResourceProviderOutputUrl(resource) {
    const candidates = [
        resource?.meta?.provider_output_url,
        resource?.meta?.falai_output_url,
        resource?.meta?.source_output_url,
        resource?.meta?.source_url,
        resource?.provider_output_url,
    ];

    return candidates
        .map((url) => String(url || '').trim())
        .find((url) => /^https?:\/\//i.test(url)) || '';
}

function isFailedResource(resource) {
    const state = resource?.state;

    if (Number(state) === 4) {
        return true;
    }

    return ['failed', 'error'].includes(String(state || '').toLowerCase());
}

function getResourceFailureMessage(resource, fallback = (VS_LOCALE === 'fr' ? 'Échec de la génération.' : 'Generation failed.')) {
    const candidates = [
        resource?.meta?.failure_reason,
        resource?.meta?.error,
        resource?.meta?.message,
        resource?.failure_reason,
        resource?.error_message,
        resource?.error,
        resource?.message,
    ];

    for (const candidate of candidates) {
        const message = normalizeFailureMessage(candidate);

        if (message) {
            // Failure reasons are stored in English by the provider webhooks.
            return summarizeText(__(message), 220);
        }
    }

    return fallback;
}

function normalizeFailureMessage(value) {
    if (!value) {
        return '';
    }

    if (typeof value === 'string') {
        return value.trim();
    }

    if (Array.isArray(value)) {
        return value.map(normalizeFailureMessage).filter(Boolean).join(' ');
    }

    if (typeof value === 'object') {
        return normalizeFailureMessage(value.message || value.msg || value.detail || JSON.stringify(value));
    }

    return String(value).trim();
}

function getResourcePrompt(resource) {
    return resource?.params?.prompt
        || resource?.metadata?.prompt
        || resource?.prompt
        || '';
}

function getLibraryImageUrl(image) {
    return image?.output_file?.url || '';
}

function getLibraryImageTitle(image) {
    return String(image?.title || image?.name || __('Untitled image')).trim() || __('Untitled image');
}

function getLibraryVideoUrl(video) {
    return video?.output_file?.url || '';
}

function getLibraryVideoPoster(video) {
    return video?.cover_image?.url || '';
}

function getLibraryVideoTitle(video) {
    return String(video?.title || video?.name || __('Untitled video')).trim() || __('Untitled video');
}

function formatLibraryImageMeta(image) {
    const createdAt = image?.created_at || image?.updated_at || null;
    const date = contextDate(createdAt);
    const parts = [];

    if (date && !Number.isNaN(date.getTime())) {
        parts.push(date.toLocaleDateString(VS_LOCALE === 'fr' ? 'fr-FR' : 'en-US', {
            day: '2-digit',
            month: 'short',
        }));
    }

    if (image?.model?.name) {
        parts.push(image.model.name);
    } else if (typeof image?.model === 'string') {
        parts.push(image.model);
    }

    return summarizeText(parts.join(' / '), 80) || (VS_LOCALE === 'fr' ? 'Image de bibliothèque' : 'Library image');
}

function formatLibraryVideoMeta(video) {
    const createdAt = video?.created_at || video?.updated_at || null;
    const date = contextDate(createdAt);
    const parts = [];

    if (date && !Number.isNaN(date.getTime())) {
        parts.push(date.toLocaleDateString(VS_LOCALE === 'fr' ? 'fr-FR' : 'en-US', {
            day: '2-digit',
            month: 'short',
        }));
    }

    if (video?.model?.name) {
        parts.push(video.model.name);
    } else if (typeof video?.model === 'string') {
        parts.push(video.model);
    }

    return summarizeText(parts.join(' / '), 80) || (VS_LOCALE === 'fr' ? 'Vidéo de bibliothèque' : 'Library video');
}

function filterLibraryImages(images, query) {
    const normalizedQuery = String(query || '').trim().toLowerCase();

    if (!normalizedQuery) {
        return images;
    }

    return images.filter((image) => createLibraryImageSearchText(image).includes(normalizedQuery));
}

function filterLibraryVideos(videos, query) {
    const normalizedQuery = String(query || '').trim().toLowerCase();

    if (!normalizedQuery) {
        return videos;
    }

    return videos.filter((video) => createLibraryVideoSearchText(video).includes(normalizedQuery));
}

function createLibraryImageSearchText(image) {
    return [
        image?.id,
        getLibraryImageTitle(image),
        getLibraryImageUrl(image),
        getResourcePrompt(image),
        image?.model?.name,
        typeof image?.model === 'string' ? image.model : '',
    ].filter(Boolean).join(' ').toLowerCase();
}

function createLibraryVideoSearchText(video) {
    return [
        video?.id,
        getLibraryVideoTitle(video),
        getLibraryVideoUrl(video),
        getResourcePrompt(video),
        video?.model?.name,
        typeof video?.model === 'string' ? video.model : '',
    ].filter(Boolean).join(' ').toLowerCase();
}

function createFlowExportPayload(snapshot) {
    return {
        exportType: 'avatawork_visual_studio_flow',
        exportedAt: new Date().toISOString(),
        ...snapshot,
    };
}

function createTemplateExportPayload(templates) {
    return {
        exportType: 'avatawork_visual_studio_templates',
        exportedAt: new Date().toISOString(),
        templates: templates.map((template) => ({
            category: normalizeTemplateCategory(template.category),
            createdAt: template.createdAt || null,
            createdBy: normalizeTemplateAuthor(template.createdBy),
            description: template.description || '',
            edgeCount: template.edgeCount || (template.edges || []).length,
            edges: (template.edges || []).map(sanitizeEdge).filter(Boolean),
            models: template.models || {},
            nodeCount: template.nodeCount || (template.nodes || []).length,
            nodes: (template.nodes || []).map(sanitizeNodeForStorage).filter(Boolean),
            publishedAt: template.publishedAt || '',
            tags: normalizeTemplateTags(template.tags),
            title: template.title || (VS_LOCALE === 'fr' ? 'Modèle enregistré' : 'Saved template'),
            viewport: sanitizeViewport(template.viewport),
            visibility: isTemplatePublished(template) ? 'published' : 'private',
        })).filter((template) => template.nodes.length > 0),
        version: 1,
    };
}

function normalizeServerTemplateList(items) {
    return (Array.isArray(items) ? items : [])
        .map(normalizeServerTemplate)
        .filter(Boolean)
        .slice(0, MAX_USER_TEMPLATES);
}

function normalizeServerTemplate(template) {
    if (!template?.id) {
        return null;
    }

    const nodes = (template.nodes || []).map(sanitizeNodeForStorage).filter(Boolean);
    const nodeIds = new Set(nodes.map((node) => node.id));
    const edges = (template.edges || [])
        .map(sanitizeEdge)
        .filter((edge) => edge && nodeIds.has(edge.source) && nodeIds.has(edge.target));

    if (!nodes.length) {
        return null;
    }

    return {
        category: normalizeTemplateCategory(template.category),
        createdAt: template.created_at || null,
        createdBy: normalizeTemplateAuthor(template.created_by),
        description: String(template.description || __('Saved canvas')).trim().slice(0, 140),
        edgeCount: Number(template.edge_count || edges.length || 0),
        edges,
        id: String(template.id),
        isOwner: template.is_owner !== false,
        models: template.models || {},
        nodeCount: Number(template.node_count || nodes.length || 0),
        nodes,
        publishedAt: template.published_at || '',
        serverId: String(template.id),
        sourceProjectId: template.source_project_id || '',
        system: template.system === true,
        tags: normalizeTemplateTags(template.tags),
        title: String(template.title || (VS_LOCALE === 'fr' ? 'Modèle d’espace de travail' : 'Workspace template')).trim().slice(0, 80),
        updatedAt: template.updated_at || null,
        viewport: sanitizeViewport(template.viewport),
        visibility: template.visibility === 'published' ? 'published' : 'private',
    };
}

function createServerTemplatePayload(template, options = {}) {
    return {
        category: normalizeTemplateCategory(template.category),
        description: String(template.description || '').slice(0, 500),
        flow: {
            edges: (template.edges || []).map(sanitizeEdge).filter(Boolean),
            models: template.models || {},
            nodes: (template.nodes || []).map(sanitizeNodeForStorage).filter(Boolean),
            version: FLOW_STORAGE_VERSION,
            viewport: sanitizeViewport(template.viewport),
        },
        source_project_id: options.sourceProjectId || template.sourceProjectId || '',
        tags: normalizeTemplateTags(template.tags),
        title: String(template.title || (VS_LOCALE === 'fr' ? 'Modèle enregistré' : 'Saved template')).slice(0, 255),
        visibility: isTemplatePublished(template) ? 'published' : 'private',
    };
}

async function syncTemplatesToServer(templates, sourceProjectId = '') {
    return Promise.all(templates.map(async (template) => {
        try {
            const response = await api.post('/visual-studio/projects/templates', createServerTemplatePayload(template, {
                sourceProjectId,
            }), { errorHandler: false });

            return normalizeServerTemplate(response.data) || template;
        } catch (error) {
            return {
                ...template,
                syncStatus: 'local',
            };
        }
    }));
}

function mergeServerUserTemplates(serverTemplates, currentTemplates) {
    const localOnly = currentTemplates.filter((template) => !template.serverId);

    return dedupeUserTemplates([
        ...serverTemplates,
        ...localOnly,
    ]);
}

function mergeManyUserTemplates(incomingTemplates, currentTemplates) {
    return dedupeUserTemplates([
        ...incomingTemplates,
        ...currentTemplates,
    ]);
}

function dedupeUserTemplates(templates) {
    const seen = new Set();
    const normalized = [];

    templates.forEach((template) => {
        const clean = normalizeStoredUserTemplate(template);

        if (!clean) {
            return;
        }

        const key = clean.serverId || clean.id;

        if (seen.has(key)) {
            return;
        }

        seen.add(key);
        normalized.push(clean);
    });

    return normalized.slice(0, MAX_USER_TEMPLATES);
}

function normalizeImportedTemplatesPayload(payload, filename = '') {
    const rawTemplates = Array.isArray(payload?.templates)
        ? payload.templates
        : Array.isArray(payload)
            ? payload
            : payload?.nodes
                ? [payload]
                : [];

    return rawTemplates
        .map((template, index) => normalizeImportedTemplate(template, index, filename))
        .filter(Boolean)
        .slice(0, MAX_USER_TEMPLATES);
}

function normalizeImportedTemplate(template, index, filename = '') {
    const nodes = (template.nodes || []).map(sanitizeNodeForStorage).filter(Boolean);
    const nodeIds = new Set(nodes.map((node) => node.id));
    const edges = (template.edges || [])
        .map(sanitizeEdge)
        .filter((edge) => edge && nodeIds.has(edge.source) && nodeIds.has(edge.target));

    if (!nodes.length) {
        return null;
    }

    const fallbackTitle = createTitleFromFilename(filename) || (VS_LOCALE === 'fr' ? 'Modèle importé' : 'Imported template');
    const title = String(template.title || fallbackTitle).trim().slice(0, 80) || (VS_LOCALE === 'fr' ? 'Modèle importé' : 'Imported template');
    const description = String(template.description || `${VS_LOCALE === 'fr' ? 'Importé depuis' : 'Imported from'} ${filename || 'JSON'}`).trim().slice(0, 140);

    return {
        category: normalizeTemplateCategory(template.category),
        createdAt: new Date().toISOString(),
        createdBy: normalizeTemplateAuthor(template.createdBy || template.created_by),
        description,
        edgeCount: edges.length,
        edges,
        id: `user-template-import-${Date.now()}-${index}-${Math.random().toString(36).slice(2, 6)}`,
        isOwner: true,
        models: template.models || {},
        nodeCount: nodes.length,
        nodes,
        publishedAt: template.publishedAt || template.published_at || '',
        system: false,
        tags: normalizeTemplateTags(template.tags),
        title,
        viewport: sanitizeViewport(template.viewport),
        visibility: template.visibility === 'published' ? 'published' : 'private',
    };
}

function normalizeImportedFlowPayload(payload, filename = '') {
    if (!payload || typeof payload !== 'object') {
        return null;
    }

    const source = payload.flow && typeof payload.flow === 'object'
        ? payload.flow
        : payload;
    const metadata = normalizeProjectMetadata(source.metadata || payload.metadata);
    const nodes = (source.nodes || payload.nodes || [])
        .map(sanitizeNodeForStorage)
        .filter(Boolean);

    if (!nodes.length) {
        return null;
    }

    const nodeIds = new Set(nodes.map((node) => node.id));
    const edges = (source.edges || payload.edges || [])
        .map(sanitizeEdge)
        .filter((edge) => edge && nodeIds.has(edge.source) && nodeIds.has(edge.target));
    const title = source.title
        || payload.title
        || createTitleFromFilename(filename)
        || DEFAULT_PROJECT_TITLE;

    return createStoredFlow(nodes, edges, {
        metadata,
        models: source.models || payload.models || {},
        projectId: null,
        selectedNodeId: source.selectedNodeId || payload.selectedNodeId,
        title,
        viewport: source.viewport || payload.viewport,
    });
}

function createTitleFromFilename(filename) {
    return String(filename || '')
        .replace(/\.[^.]+$/, '')
        .replace(/[-_]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 80);
}

function createFlowFilename(title) {
    const slug = String(title || DEFAULT_PROJECT_TITLE)
        .normalize('NFKD')
        .replace(/[^\w\s.-]/g, '')
        .replace(/[\s_]+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '')
        .toLowerCase()
        .slice(0, 80) || 'visual-studio-flow';
    const date = new Date().toISOString().slice(0, 10);

    return `${slug}-${date}.json`;
}

function createTemplateExportFilename() {
    const date = new Date().toISOString().slice(0, 10);

    return `visual-studio-templates-${date}.json`;
}

function downloadJsonFile(payload, filename) {
    const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');

    anchor.href = url;
    anchor.download = filename;
    anchor.rel = 'noopener';
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 0);
}

function normalizeStoredUserTemplate(template) {
    if (!template || typeof template !== 'object') {
        return null;
    }

    const nodes = (template.nodes || []).map(sanitizeNodeForStorage).filter(Boolean);
    const nodeIds = new Set(nodes.map((node) => node.id));
    const edges = (template.edges || [])
        .map(sanitizeEdge)
        .filter((edge) => edge && nodeIds.has(edge.source) && nodeIds.has(edge.target));

    if (!nodes.length) {
        return null;
    }

    return {
        category: normalizeTemplateCategory(template.category),
        createdAt: template.createdAt || template.created_at || null,
        createdBy: normalizeTemplateAuthor(template.createdBy || template.created_by),
        description: String(template.description || (VS_LOCALE === 'fr' ? 'Flux enregistré' : 'Saved flow')).slice(0, 140),
        edgeCount: Number(template.edgeCount || template.edge_count || edges.length || 0),
        edges,
        id: String(template.id || template.serverId || createNodeId('template')),
        isOwner: template.isOwner !== false && template.is_owner !== false,
        models: template.models || {},
        nodeCount: Number(template.nodeCount || template.node_count || nodes.length || 0),
        nodes,
        publishedAt: template.publishedAt || template.published_at || '',
        serverId: template.serverId ? String(template.serverId) : '',
        sourceProjectId: template.sourceProjectId || template.source_project_id || '',
        syncStatus: template.syncStatus || '',
        system: template.system === true,
        tags: normalizeTemplateTags(template.tags),
        title: String(template.title || (VS_LOCALE === 'fr' ? 'Modèle enregistré' : 'Saved template')).slice(0, 80),
        updatedAt: template.updatedAt || template.updated_at || null,
        viewport: sanitizeViewport(template.viewport),
        visibility: template.visibility === 'published' ? 'published' : 'private',
    };
}

function restoreUserTemplates() {
    try {
        const stored = JSON.parse(localStorage.getItem(USER_TEMPLATE_STORAGE_KEY) || '[]');

        if (!Array.isArray(stored)) {
            return [];
        }

        return stored
            .map(normalizeStoredUserTemplate)
            .filter(Boolean)
            .slice(0, MAX_USER_TEMPLATES);
    } catch (error) {
        localStorage.removeItem(USER_TEMPLATE_STORAGE_KEY);
        return [];
    }
}

function saveUserTemplates(templates) {
    const normalized = dedupeUserTemplates(templates);

    localStorage.setItem(USER_TEMPLATE_STORAGE_KEY, JSON.stringify(normalized.map((template) => ({
        category: normalizeTemplateCategory(template.category),
        createdAt: template.createdAt || null,
        createdBy: normalizeTemplateAuthor(template.createdBy),
        description: template.description,
        edgeCount: template.edgeCount || (template.edges || []).length,
        edges: (template.edges || []).map(sanitizeEdge).filter(Boolean),
        id: template.id,
        isOwner: template.isOwner !== false,
        models: template.models || {},
        nodeCount: template.nodeCount || (template.nodes || []).length,
        nodes: (template.nodes || []).map(sanitizeNodeForStorage).filter(Boolean),
        publishedAt: template.publishedAt || '',
        serverId: template.serverId || '',
        sourceProjectId: template.sourceProjectId || '',
        syncStatus: template.syncStatus || '',
        system: template.system === true,
        tags: normalizeTemplateTags(template.tags),
        title: template.title,
        updatedAt: template.updatedAt || null,
        viewport: sanitizeViewport(template.viewport),
        visibility: isTemplatePublished(template) ? 'published' : 'private',
    }))));
}

function normalizePaletteFavorites(favorites) {
    const normalizeIds = (ids, limit = 80) => {
        const values = Array.isArray(ids) ? ids : [];
        const seen = new Set();

        return values
            .map((id) => String(id || '').trim())
            .filter((id) => {
                if (!id || seen.has(id)) {
                    return false;
                }

                seen.add(id);
                return true;
            })
            .slice(0, limit);
    };

    return {
        nodeIds: normalizeIds(favorites?.nodeIds, 20),
        templateIds: normalizeIds(favorites?.templateIds, 80),
    };
}

function restorePaletteFavorites() {
    try {
        return normalizePaletteFavorites(JSON.parse(localStorage.getItem(PALETTE_FAVORITES_STORAGE_KEY) || '{}'));
    } catch (error) {
        localStorage.removeItem(PALETTE_FAVORITES_STORAGE_KEY);
        return normalizePaletteFavorites({});
    }
}

function savePaletteFavorites(favorites) {
    const normalized = normalizePaletteFavorites(favorites);

    localStorage.setItem(PALETTE_FAVORITES_STORAGE_KEY, JSON.stringify(normalized));
}

function togglePaletteFavorite(current, key, id) {
    const normalized = normalizePaletteFavorites(current);
    const value = String(id || '').trim();

    if (!value || !Object.prototype.hasOwnProperty.call(normalized, key)) {
        return normalized;
    }

    const values = new Set(normalized[key]);

    if (values.has(value)) {
        values.delete(value);
    } else {
        values.add(value);
    }

    return normalizePaletteFavorites({
        ...normalized,
        [key]: Array.from(values),
    });
}

function createStoredFlow(nodes, edges, meta = {}) {
    const storedNodes = nodes.map(sanitizeNodeForStorage).filter(Boolean);
    const runLog = normalizeRunLogEntries(meta.runLog);

    return {
        version: FLOW_STORAGE_VERSION,
        projectId: meta.projectId || null,
        title: meta.title || DEFAULT_PROJECT_TITLE,
        metadata: normalizeProjectMetadata(meta.metadata),
        nodes: storedNodes,
        edges: edges.map(sanitizeEdge).filter(Boolean),
        errors: deriveFlowErrors(storedNodes),
        lastRunAt: meta.lastRunAt || deriveFlowLastRunAt(storedNodes),
        models: meta.models || {},
        runLog,
        selectedNodeId: getSelectedNodeIdForNodes(meta.selectedNodeId, storedNodes),
        viewport: sanitizeViewport(meta.viewport),
        savedAt: new Date().toISOString(),
    };
}

function deriveFlowLastRunAt(nodes) {
    const timestamps = [];

    (Array.isArray(nodes) ? nodes : []).forEach((node) => {
        if (node?.data?.lastRunAt) {
            timestamps.push(node.data.lastRunAt);
        }

        (Array.isArray(node?.data?.runs) ? node.data.runs : []).forEach((run) => {
            if (run?.createdAt) {
                timestamps.push(run.createdAt);
            }
        });
    });

    return timestamps
        .map((value) => new Date(value))
        .filter((date) => !Number.isNaN(date.getTime()))
        .sort((a, b) => b.getTime() - a.getTime())[0]
        ?.toISOString() || null;
}

function deriveFlowErrors(nodes) {
    return (Array.isArray(nodes) ? nodes : [])
        .filter((node) => node?.data?.error || ['failed', 'error'].includes(String(node?.data?.status || '').toLowerCase()))
        .map((node) => ({
            message: String(node.data?.error || (VS_LOCALE === 'fr' ? `${node.data?.title || 'Nœud'} : échec.` : `${node.data?.title || 'Node'} failed.`)).slice(0, 220),
            nodeId: node.id,
            nodeLabel: node.data?.title || ROLE_LABELS[getNodeRole(node)] || (VS_LOCALE === 'fr' ? 'Nœud' : 'Node'),
            nodeRole: getNodeRole(node) || 'unknown',
            status: node.data?.status || 'error',
            type: 'node_error',
        }))
        .slice(0, 12);
}

function getSelectedNodeIdForNodes(selectedNodeId, nodes) {
    const id = String(selectedNodeId || '').trim();

    return id && nodes.some((node) => node.id === id) ? id : null;
}

function sanitizeNode(node) {
    if (!node?.id || !node?.type) {
        return null;
    }

    return {
        id: node.id,
        type: node.type,
        position: {
            x: Number(node.position?.x || 0),
            y: Number(node.position?.y || 0),
        },
        ...(node.parentId ? { parentId: node.parentId } : {}),
        ...(node.extent ? { extent: node.extent } : {}),
        ...(node.expandParent ? { expandParent: node.expandParent } : {}),
        data: {
            ...(node.data || {}),
        },
    };
}

function sanitizeNodeForStorage(node) {
    const normalized = sanitizeNode(node);

    if (!normalized) {
        return null;
    }

    const status = normalized.data?.status;

    if (!TRANSIENT_NODE_STATUSES.has(status)) {
        if (FAILED_NODE_STATUSES.has(String(status || '').toLowerCase()) && !normalized.data?.error) {
            const resource = normalized.data?.output || null;

            if (isFailedResource(resource)) {
                return {
                    ...normalized,
                    data: sanitizeNodeStorageData({
                        ...normalized.data,
                        error: getResourceFailureMessage(resource, (VS_LOCALE === 'fr' ? `${normalized.data?.title || 'Nœud'} : échec.` : `${normalized.data?.title || 'Node'} failed.`)),
                        progress: null,
                        status: 'failed',
                    }),
                };
            }

            return {
                ...normalized,
                data: sanitizeNodeStorageData({
                    ...normalized.data,
                    error: null,
                    progress: null,
                    status: getResourceOutputUrl(resource) ? 'complete' : 'idle',
                }),
            };
        }

        return {
            ...normalized,
            data: sanitizeNodeStorageData(normalized.data),
        };
    }

    return {
        ...normalized,
        data: sanitizeNodeStorageData({
            ...normalized.data,
            error: normalized.data?.error || (VS_LOCALE === 'fr' ? 'Génération interrompue avant la fin.' : 'Run interrupted before completion.'),
            progress: null,
            status: 'cancelled',
        }),
    };
}

function sanitizeNodeStorageData(data = {}) {
    const next = { ...(data || {}) };

    if (next.output) {
        next.output = sanitizeMediaResourceForStorage(next.output);
    }

    if (next.image) {
        next.image = sanitizeMediaResourceForStorage(next.image);
    }

    if (next.video) {
        next.video = sanitizeMediaResourceForStorage(next.video);
    }

    if (Array.isArray(next.runs)) {
        next.runs = normalizeRunHistory(next.runs)
            .map(sanitizeRunRecordForStorage)
            .filter(Boolean)
            .slice(0, 8);
    }

    if (typeof next.error === 'string') {
        next.error = summarizeText(next.error, 260);
    }

    return next;
}

function sanitizeRunRecordForStorage(run) {
    if (!run || typeof run !== 'object') {
        return null;
    }

    return {
        ...run,
        error: run.error ? summarizeText(run.error, 260) : null,
        prompt: run.prompt ? summarizeText(run.prompt, 1200) : null,
        resource: sanitizeMediaResourceForStorage(run.resource),
    };
}

function sanitizeMediaResourceForStorage(resource) {
    if (!resource || typeof resource !== 'object') {
        return resource || null;
    }

    return {
        object: resource.object || null,
        id: resource.id || null,
        model: resource.model || null,
        title: resource.title || null,
        cost: resource.cost ?? null,
        created_at: resource.created_at || null,
        updated_at: resource.updated_at || null,
        state: resource.state ?? null,
        progress: resource.progress ?? null,
        params: sanitizeResourceParams(resource.params),
        output_file: sanitizeMediaFile(resource.output_file),
        output_files: (Array.isArray(resource.output_files) ? resource.output_files : []).map(sanitizeMediaFile).filter(Boolean),
        cover_image: sanitizeMediaFile(resource.cover_image),
        meta: sanitizeResourceMeta(resource.meta),
    };
}

function sanitizeMediaFile(file) {
    if (!file || typeof file !== 'object') {
        return null;
    }

    return {
        object: file.object || null,
        id: file.id || null,
        name: file.name || null,
        size: file.size ?? null,
        storage: file.storage || null,
        url: String(file.url || '').trim() || null,
        width: file.width ?? null,
        height: file.height ?? null,
        blurhash: file.blurhash || null,
    };
}

function sanitizeResourceParams(params) {
    if (!params || typeof params !== 'object' || Array.isArray(params)) {
        return {};
    }

    return Object.entries(params).reduce((normalized, [key, value]) => {
        if (!key || value === undefined || typeof value === 'function') {
            return normalized;
        }

        normalized[key] = typeof value === 'string'
            ? summarizeText(value, key === 'prompt' ? 1800 : 260)
            : normalizeRunLogValue(value, 0);
        return normalized;
    }, {});
}

function sanitizeResourceMeta(meta) {
    if (!meta || typeof meta !== 'object' || Array.isArray(meta)) {
        return {};
    }

    const allowedKeys = [
        'error',
        'failure_reason',
        'falai_output_url',
        'message',
        'provider_output_content_type',
        'provider_output_url',
        'source_output_url',
        'source_url',
    ];

    return allowedKeys.reduce((normalized, key) => {
        if (!Object.prototype.hasOwnProperty.call(meta, key)) {
            return normalized;
        }

        const value = meta[key];
        normalized[key] = typeof value === 'string' ? summarizeText(value, 1200) : normalizeRunLogValue(value, 0);
        return normalized;
    }, {});
}

function sanitizeEdge(edge) {
    if (!edge?.id || !edge?.source || !edge?.target) {
        return null;
    }

    return {
        id: edge.id,
        source: edge.source,
        target: edge.target,
        ...(edge.sourceHandle ? { sourceHandle: edge.sourceHandle } : {}),
        ...(edge.targetHandle ? { targetHandle: edge.targetHandle } : {}),
        ...(edge.type ? { type: edge.type } : {}),
        ...(edge.animated ? { animated: edge.animated } : {}),
        ...(edge.markerEnd ? { markerEnd: edge.markerEnd } : {}),
    };
}

function sanitizeViewport(viewport) {
    if (!viewport) {
        return null;
    }

    return {
        x: Number(viewport.x || 0),
        y: Number(viewport.y || 0),
        zoom: Number(viewport.zoom || 1),
    };
}

function appendModelParam(body, adapter, key, value) {
    if (value === undefined || value === null || value === '' || !supportsModelParam(adapter, key)) {
        return;
    }

    body.append(key, typeof value === 'object' ? JSON.stringify(value) : value);
}

function appendNodeModelParams(body, adapter, node, legacyParamKeys = {}) {
    const fields = [
        ...(adapter?.model?.config?.params || []),
        ...(adapter?.model?.config?.json_params || []),
    ];

    for (const param of fields) {
        appendModelParam(body, adapter, param.key, getNodeModelParamValue(node, param.key, legacyParamKeys));
    }
}

async function appendConnectedMediaInputs(body, adapter, nodes, edges, targetId, session) {
    const mediaInputs = adapter?.model?.config?.media_inputs || [];

    for (const input of mediaInputs) {
        const candidates = resolveConnectedMediaInputCandidates(input, nodes, edges, targetId);
        const limit = input.limit || (input.multiple || String(input.field || '').endsWith('s') ? candidates.length : 1);

        for (const candidate of candidates.slice(0, limit || candidates.length)) {
            throwIfRunCancelled(session);
            const file = await fileFromUrl(
                candidate.url,
                `${candidate.id || input.key}.${candidate.extension || 'png'}`,
                session.controller.signal
            );
            body.append(`media_${input.key}[]`, file);
        }
    }
}

function findMissingRequiredConnectedMediaInput(adapter, nodes, edges, targetId) {
    return (adapter?.model?.config?.media_inputs || []).find((input) => (
        input.required && resolveConnectedMediaInputCandidates(input, nodes, edges, targetId).length === 0
    )) || null;
}

function resolveConnectedMediaInputCandidates(input, nodes, edges, targetId) {
    const inbound = edges
        .filter((edge) => edge.target === targetId)
        .map((edge) => nodes.find((node) => node.id === edge.source))
        .filter(Boolean);
    const key = String(input?.key || '').toLowerCase();
    const field = String(input?.field || '').toLowerCase();

    if (field === 'video_url' || key === 'video') {
        return inbound
            .filter((node) => VIDEO_SOURCE_ROLES.includes(getNodeRole(node)))
            .map((node) => ({
                id: node.id,
                extension: 'mp4',
                url: resolveNodeVideoUrl(node),
            }))
            .filter((candidate) => candidate.url);
    }

    if (field === 'audio_url' || key === 'audio') {
        return inbound
            .filter((node) => getNodeRole(node) === 'audioGeneration')
            .map((node) => ({
                id: node.id,
                extension: 'mp3',
                url: resolveNodeAudioUrl(node),
            }))
            .filter((candidate) => candidate.url);
    }

    const roleGroups = key === 'mask'
        ? ['maskInput']
        : key === 'tile_image'
            ? ['imageInput', 'referenceImage', ...IMAGE_PRODUCER_ROLES]
            : key === 'image'
                ? ['imageInput', 'referenceImage', ...IMAGE_PRODUCER_ROLES]
                : ['referenceImage', 'characterConsistency'];

    return inbound
        .filter((node) => roleGroups.includes(getNodeRole(node)))
        .map((node) => ({
            id: node.id,
            extension: 'png',
            url: resolveNodeImageUrl(node),
        }))
        .filter((candidate) => candidate.url);
}

function getNodeModelParamValue(node, key, legacyParamKeys = {}) {
    const params = node?.data?.params || {};

    if (Object.prototype.hasOwnProperty.call(params, key)) {
        return params[key];
    }

    const legacyKey = legacyParamKeys[key];

    if (legacyKey && Object.prototype.hasOwnProperty.call(node?.data || {}, legacyKey)) {
        return node.data[legacyKey];
    }

    return undefined;
}

function supportsModelParam(adapter, key) {
    if (key === 'negative_prompt' && adapter?.model?.config?.negative_prompt) {
        return true;
    }

    return [
        ...(adapter?.model?.config?.params || []),
        ...(adapter?.model?.config?.json_params || []),
    ].some((param) => param.key === key);
}

function summarizeText(value, maxLength = 120) {
    const text = String(value || '').replace(/\s+/g, ' ').trim();

    if (text.length <= maxLength) {
        return text;
    }

    return `${text.slice(0, maxLength - 1)}...`;
}

function formatRunLog(entries) {
    if (!entries.length) {
        return __('The Canva log is empty.');
    }

    return entries
        .map((entry) => {
            const details = formatRunLogDetails(entry.details);
            const suffix = details ? ` | ${details}` : '';

            return `[${entry.createdAt}] ${entry.level.toUpperCase()} ${entry.message}${suffix}`;
        })
        .join('\n');
}

function formatRunLogDetails(details = {}) {
    const parts = Object.entries(details)
        .filter(([, value]) => value !== undefined && value !== null && value !== '')
        .map(([key, value]) => `${key}: ${formatRunLogDetailValue(value)}`);

    return summarizeText(parts.join(' | '), 180);
}

function formatRunLogDetailValue(value) {
    if (Array.isArray(value)) {
        return value.map(formatRunLogDetailValue).join(', ');
    }

    if (value && typeof value === 'object') {
        return JSON.stringify(value);
    }

    return String(value);
}

function formatRunTime(value) {
    const date = value ? new Date(value) : null;

    if (!date || Number.isNaN(date.getTime())) {
        return '';
    }

    return date.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });
}

async function copyMediaUrl(url) {
    try {
        await navigator.clipboard.writeText(url);
        toast.success((VS_LOCALE === 'fr' ? 'Lien copié.' : 'Link copied.'));
    } catch (error) {
        toast.error((VS_LOCALE === 'fr' ? 'Impossible de copier le lien.' : 'Unable to copy link.'));
    }
}

async function pollLibraryItem(type, id, options = {}) {
    let latest = null;
    const { signal } = options;

    for (let attempt = 0; attempt < 120; attempt += 1) {
        throwIfAborted(signal);
        const response = await api.get(`/library/${type}/${id}`, {}, {
            errorHandler: false,
            signal,
        });
        latest = response.data || await response.json();

        if (isFailedResource(latest)) {
            throw new Error(getResourceFailureMessage(
                latest,
                VS_LOCALE === 'fr'
                    ? `La génération ${type === 'videos' ? 'vidéo' : 'image'} a échoué.`
                    : `${type === 'videos' ? 'Video' : 'Image'} generation failed.`
            ));
        }

        if (Number(latest.state) >= 3 || String(latest.state || '').toLowerCase() === 'completed') {
            return latest;
        }

        await wait(5000, signal);
    }

    throw new Error(VS_LOCALE === 'fr'
        ? `Délai dépassé : la génération ${type === 'videos' ? 'vidéo' : 'image'} n’a pas abouti en 10 minutes.`
        : `Timed out: the ${type === 'videos' ? 'video' : 'image'} generation did not finish within 10 minutes.`);
}

async function fileFromUrl(url, filename, signal = null) {
    const response = await fetch(url, { signal });
    const blob = await response.blob();
    const fallbackType = String(filename || '').toLowerCase().endsWith('.mp4')
        ? 'video/mp4'
        : 'image/png';
    const contentType = String(blob.type || fallbackType).toLowerCase().split(';')[0];
    const extension = {
        'audio/aac': 'aac',
        'audio/flac': 'flac',
        'audio/mpeg': 'mp3',
        'audio/mp4': 'm4a',
        'audio/ogg': 'ogg',
        'audio/wav': 'wav',
        'audio/webm': 'webm',
        'image/gif': 'gif',
        'image/jpeg': 'jpg',
        'image/png': 'png',
        'image/webp': 'webp',
        'video/mp4': 'mp4',
        'video/quicktime': 'mov',
        'video/webm': 'webm',
        'video/x-m4v': 'm4v',
    }[contentType] || '';
    const requestedName = String(filename || 'provider-media');
    const safeFilename = extension
        ? `${requestedName.replace(/\.[^./\\]+$/, '')}.${extension}`
        : requestedName;

    return new File([blob], safeFilename, {
        type: contentType,
    });
}

function wait(ms, signal = null) {
    if (signal?.aborted) {
        return Promise.reject(createAbortError());
    }

    return new Promise((resolve, reject) => {
        const timeout = window.setTimeout(() => {
            signal?.removeEventListener?.('abort', onAbort);
            resolve();
        }, ms);
        const onAbort = () => {
            window.clearTimeout(timeout);
            reject(createAbortError());
        };

        signal?.addEventListener?.('abort', onAbort, { once: true });
    });
}

function throwIfRunCancelled(session) {
    if (isRunSessionCancelled(session)) {
        throw createAbortError();
    }
}

function throwIfAborted(signal) {
    if (signal?.aborted) {
        throw createAbortError();
    }
}

function isRunSessionCancelled(session) {
    return Boolean(session?.cancelled || session?.controller?.signal?.aborted);
}

function isAbortError(error) {
    return error?.name === 'AbortError' || error?.message === 'Run cancelled';
}

function createAbortError() {
    try {
        return new DOMException('Run cancelled', 'AbortError');
    } catch (error) {
        const abortError = new Error('Run cancelled');
        abortError.name = 'AbortError';
        return abortError;
    }
}
