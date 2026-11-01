'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import {
    normalizeTimePickerValue,
} from '../base/time-picker.js';

const VOCAB = {
    mastery: (score) =>
        score >= 80 ? __('Strong') : score >= 60 ? __('In progress') : __('Shaky'),

    verdict: {
        pass: __('Passed'),
        retry: __('To revisit'),
        remediate: __('Needs work'),
        fail: __('Needs work'),
    },

    activityType: {
        diagnostic_probe: __('Calibration'),
        micro_lesson: __('Method'),
        memory_flashcard: __('Reflex'),
        cloze_exercise: __('Practice'),
        phrase_builder: __('Practice'),
        translation_drill: __('Role-play'),
        choice_challenge: __('Tactical choice'),
        roleplay_simulation: __('Role-play'),
        rewrite_task: __('Practice'),
        case_study: __('Case study'),
        decision_audit: __('Case study'),
        prioritization_drill: __('Case study'),
        process_builder: __('Case study'),
        objection_handling: __('Role-play'),
        management_feedback: __('Role-play'),
        project_triage: __('Case study'),
        action_plan_challenge: __('Wrap-up'),
        final_assessment: __('Wrap-up'),
    },

    goalTypeLabel: {
        professional_english: __('Business English'),
        job_skills: __('Job skills'),
        communication: __('Communication'),
        project_management: __('Project management'),
        productivity: __('Productivity'),
        leadership: __('Leadership'),
        sales: __('Sales'),
        customer_success: __('Customer success'),
        strategy: __('Strategy'),
    },

    goalTypeDefault: {
        professional_english: __('Master professional English'),
        job_skills: __('Build my job skills'),
        communication: __('Improve my communication'),
        project_management: __('Manage my projects effectively'),
        productivity: __('Boost my productivity'),
        leadership: __('Develop my leadership'),
        sales: __('Get better at sales'),
        customer_success: __('Excel at customer success'),
        strategy: __('Sharpen my strategy'),
    },

    goalTypeIcon: {
        professional_english: 'ti-language',
        job_skills: 'ti-briefcase',
        communication: 'ti-messages',
        project_management: 'ti-checklist',
        productivity: 'ti-bolt',
        leadership: 'ti-crown',
        sales: 'ti-chart-line',
        customer_success: 'ti-heart-handshake',
        strategy: 'ti-chess',
    },

    frequencyLabel: {
        daily: __('Daily'),
        selected_days: __('Selected days'),
        weekly: __('Once a week'),
        manual: __('On demand'),
    },

    intensityLabel: {
        light: __('Light · ~5 min'),
        standard: __('Standard · ~15 min'),
        deep: __('Intensive · ~30 min'),
    },

    weekdayLabel: {
        monday: __('Mo'),
        tuesday: __('Tu'),
        wednesday: __('We'),
        thursday: __('Th'),
        friday: __('Fr'),
        saturday: __('Sa'),
        sunday: __('Su'),
    },

    sourceTypeLabel: {
        ai_conversation: __('Conversations'),
        task: __('Tasks'),
        note: __('Notes'),
        project: __('Projects'),
        document: __('Documents'),
    },
};

// --- Subtle UI sounds (WebAudio, no assets, locally toggleable) ---
let coachAudioContext = null;

function coachTone(frequency, duration = 0.1, volume = 0.04, delay = 0) {
    try {
        coachAudioContext = coachAudioContext
            || new (window.AudioContext || window.webkitAudioContext)();
        const ctx = coachAudioContext;
        const start = ctx.currentTime + delay;
        const oscillator = ctx.createOscillator();
        const gain = ctx.createGain();

        oscillator.type = 'sine';
        oscillator.frequency.value = frequency;
        gain.gain.setValueAtTime(0, start);
        gain.gain.linearRampToValueAtTime(volume, start + 0.01);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + duration);
        oscillator.connect(gain).connect(ctx.destination);
        oscillator.start(start);
        oscillator.stop(start + duration + 0.02);
    } catch {
        // Audio unavailable: stay silent, never block.
    }
}

const COACH_SOUNDS = {
    record_start: () => coachTone(660, 0.08),
    record_stop: () => coachTone(440, 0.08),
    success: () => {
        coachTone(523.25, 0.08);
        coachTone(783.99, 0.12, 0.04, 0.09);
    },
    soft_error: () => coachTone(233.08, 0.16, 0.03),
};

function speechRecognitionConstructor() {
    return window.SpeechRecognition || window.webkitSpeechRecognition || null;
}

function defaultInteractionState() {
    return {
        text: '',
        explanation: '',
        selected: [],
        order: [],
        matches: {},
        leftSelected: null,
        matrixScores: {},
        transcript: '',
        turns: [],
    };
}

const ALL_GOAL_TYPES = [
    'professional_english',
    'job_skills',
    'communication',
    'project_management',
    'productivity',
    'leadership',
    'sales',
    'customer_success',
    'strategy',
];

const ALL_WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
const DEFAULT_SOURCE_TYPES = ['ai_conversation', 'task', 'note', 'project', 'document'];
const DEFAULT_COACH_SETTINGS = {
    default_goal_type: 'professional_english',
    default_frequency: 'daily',
    default_schedule_time: '09:00',
    default_schedule_days: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
    default_intensity: 'standard',
    default_allowed_source_types: DEFAULT_SOURCE_TYPES,
    auto_prepare_on_create: true,
    default_notifications_enabled: true,
    speech_model: '',
    transcription_model: '',
};

function normalizeCoachSettings(settings = {}) {
    const sourceTypes = Array.isArray(settings.default_allowed_source_types)
        ? settings.default_allowed_source_types.filter((type) => DEFAULT_SOURCE_TYPES.includes(type))
        : DEFAULT_COACH_SETTINGS.default_allowed_source_types;
    const scheduleDays = Array.isArray(settings.default_schedule_days)
        ? settings.default_schedule_days.filter((day) => ALL_WEEKDAYS.includes(day))
        : DEFAULT_COACH_SETTINGS.default_schedule_days;
    const frequency = Object.keys(VOCAB.frequencyLabel).includes(settings.default_frequency)
        ? settings.default_frequency
        : DEFAULT_COACH_SETTINGS.default_frequency;
    const intensity = Object.keys(VOCAB.intensityLabel).includes(settings.default_intensity)
        ? settings.default_intensity
        : DEFAULT_COACH_SETTINGS.default_intensity;
    const goalType = ALL_GOAL_TYPES.includes(settings.default_goal_type)
        ? settings.default_goal_type
        : DEFAULT_COACH_SETTINGS.default_goal_type;

    return {
        default_goal_type: goalType,
        default_frequency: frequency,
        default_schedule_time: normalizeCoachTime(settings.default_schedule_time || DEFAULT_COACH_SETTINGS.default_schedule_time),
        default_schedule_days: scheduleDays.length ? scheduleDays : [...DEFAULT_COACH_SETTINGS.default_schedule_days],
        default_intensity: intensity,
        default_allowed_source_types: sourceTypes.length ? sourceTypes : [...DEFAULT_COACH_SETTINGS.default_allowed_source_types],
        auto_prepare_on_create: normalizeCoachBoolean(
            settings.auto_prepare_on_create,
            DEFAULT_COACH_SETTINGS.auto_prepare_on_create
        ),
        default_notifications_enabled: normalizeCoachBoolean(
            settings.default_notifications_enabled,
            DEFAULT_COACH_SETTINGS.default_notifications_enabled
        ),
        speech_model: normalizeCoachModel(settings.speech_model),
        transcription_model: normalizeCoachModel(settings.transcription_model),
    };
}

function normalizeCoachBoolean(value, fallback) {
    if (typeof value === 'boolean') {
        return value;
    }

    if (typeof value === 'number') {
        return value === 1;
    }

    if (typeof value === 'string') {
        return ['1', 'true', 'on', 'yes'].includes(value.toLowerCase());
    }

    return fallback;
}

function normalizeCoachTime(value) {
    const match = String(value || '').match(/^(\d{1,2}):(\d{1,2})(?::\d{1,2})?$/);
    if (!match) {
        return DEFAULT_COACH_SETTINGS.default_schedule_time;
    }

    const hour = Math.min(23, Math.max(0, Number.parseInt(match[1], 10)));
    const minute = Math.min(59, Math.max(0, Number.parseInt(match[2], 10)));

    return `${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}

function normalizeCoachModel(value) {
    return typeof value === 'string' ? value.trim() : '';
}

export function coachView() {
    Alpine.data('coachApp', (settings = {}) => {
        const defaults = normalizeCoachSettings(settings);

        return ({
        screen: 'today',
        isLoading: true,
        isProcessing: false,
        loadError: null,
        isGeneratingFirstSession: false,
        isGeneratingSession: false,
        sessionPreparationProgramId: null,
        sessionPreparationState: null,
        sessionPreparationStage: null,
        sessionPreparationStageTimer: null,
        sessionPreparationErrorMessage: null,
        sessionPreparationErrorReason: null,

        programs: [],
        selectedProgramId: null,
        pendingDeleteProgram: null,
        notificationsEnabled: true,

        activeSession: null,
        activities: [],
        currentIndex: 0,
        answer: '',
        currentAttempt: null,
        showCorrection: false,

        // Interaction engine
        interaction: defaultInteractionState(),
        soundsEnabled: localStorage.getItem('coach_sounds') !== 'off',
        voiceState: 'idle',
        ttsState: 'idle',
        speechRecognizer: null,
        coachVoice: null,
        speechAudio: null,
        mediaRecorder: null,
        mediaStream: null,
        audioChunks: [],
        draggingItemId: null,
        roleplayBusy: false,
        roleplayUnavailable: false,
        roleplayDraft: '',
        roleplayEnded: false,
        useVoiceTextFallback: false,

        recap: null,
        pastSessions: [],
        journalLoadedFor: null,

        obStep: 1,
        coachDefaults: defaults,
        obGoalType: defaults.default_goal_type,
        obTitle: '',
        obFrequency: defaults.default_frequency,
        obScheduleTime: defaults.default_schedule_time,
        obScheduleDays: [...defaults.default_schedule_days],
        obIntensity: defaults.default_intensity,
        editTitle: '',
        editGoalType: 'professional_english',
        editFrequency: 'daily',
        editScheduleTime: '09:00',
        editScheduleDays: [],
        editIntensity: 'standard',
        allGoalTypes: ALL_GOAL_TYPES,
        allWeekdays: ALL_WEEKDAYS,
        vocab: VOCAB,

        init() {
            // The sidebar's "New" button lands here with ?new=1.
            const url = new URL(window.location.href);
            const wantsNew = url.searchParams.has('new');
            if (wantsNew) {
                url.searchParams.delete('new');
                window.history.replaceState({}, '', url);
            }

            this.fetchToday().then(() => {
                if (wantsNew && this.screen !== 'error') {
                    this.startOnboarding();
                }
            });
        },

        fetchToday(showLoading = true) {
            if (showLoading) {
                this.isLoading = true;
            }

            return api.get('/coach/today')
                .then((r) => {
                    this.loadError = null;
                    const d = r.data;
                    this.programs = d.programs || [];

                    if (!this.programs.length) {
                        this.selectedProgramId = null;
                        this.screen = 'onboarding';
                        return;
                    }

                    const stillExists = this.programs.some((entry) => entry.program?.id === this.selectedProgramId);
                    if (!stillExists) {
                        this.selectedProgramId = this.programs[0]?.program?.id || null;
                    }

                    this.notificationsEnabled = this.program?.notifications_enabled ?? true;

                    if (this.screen === 'onboarding') {
                        this.screen = 'today';
                    }

                    if (
                        this.sessionPreparationProgramId
                        && this.currentEntry?.program?.id === this.sessionPreparationProgramId
                        && this.currentEntry?.session_state === 'ready'
                    ) {
                        this.clearSessionPreparationState();
                    }
                })
                .catch(() => {
                    this.loadError = __('Coach couldn’t load your programs.');
                    if (!this.programs.length) {
                        this.screen = 'error';
                    }
                    toast.error(__('Coach couldn’t load your programs. Try again.'));
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        selectProgram(id) {
            if (!id) return;
            if (id === this.selectedProgramId) {
                // From the sidebar: back to the programme's day, unless a
                // session is under way.
                if (this.screen !== 'session') this.screen = 'today';
                return;
            }
            this.selectedProgramId = id;
            this.notificationsEnabled = this.program?.notifications_enabled ?? true;
            this.pastSessions = [];
            this.journalLoadedFor = null;
            this.screen = 'today';
        },

        toggleNotifications() {
            if (!this.program) return;
            const next = !this.notificationsEnabled;
            this.notificationsEnabled = next;

            api.patch(`/coach/programs/${this.program.id}`, { notifications_enabled: next })
                .catch(() => {
                    this.notificationsEnabled = !next;
                });
        },

        findProgram(id) {
            return this.programs.find((entry) => entry.program?.id === id)?.program || null;
        },

        startOnboarding() {
            this.resetOnboardingDefaults();
            this.screen = 'onboarding';
            this.obStep = 1;
        },

        resetOnboardingDefaults() {
            this.obStep = 1;
            this.obGoalType = this.coachDefaults.default_goal_type;
            this.obTitle = VOCAB.goalTypeDefault[this.obGoalType] || '';
            this.obFrequency = this.coachDefaults.default_frequency;
            this.obScheduleTime = this.coachDefaults.default_schedule_time;
            this.obScheduleDays = [...this.coachDefaults.default_schedule_days];
            this.obIntensity = this.coachDefaults.default_intensity;
        },

        openProgramSettings(id = null) {
            const program = id ? this.findProgram(id) : this.program;
            if (!program) return;

            this.selectedProgramId = program.id;
            this.editTitle = program.title || '';
            this.editGoalType = program.goal_type || 'professional_english';
            this.editFrequency = program.frequency || 'daily';
            this.editScheduleTime = this.normalizeTime(program.schedule_time || '09:00');
            this.editScheduleDays = Array.isArray(program.schedule_days)
                ? [...program.schedule_days]
                : [];
            this.editIntensity = program.intensity || 'standard';
            this.screen = 'settings';
        },

        editToggleDay(day) {
            const i = this.editScheduleDays.indexOf(day);
            if (i >= 0) {
                this.editScheduleDays.splice(i, 1);
            } else {
                this.editScheduleDays.push(day);
            }
        },

        saveProgram() {
            if (!this.program || this.isProcessing) return;

            const id = this.program.id;
            const payload = {
                title: this.editTitle.trim() || VOCAB.goalTypeDefault[this.editGoalType] || this.editGoalType,
                goal_type: this.editGoalType,
                frequency: this.editFrequency,
                intensity: this.editIntensity,
                schedule_time: this.editFrequency === 'manual' ? null : this.normalizeTime(this.editScheduleTime),
                schedule_days: this.editFrequency === 'selected_days'
                    ? this.editScheduleDays
                    : this.editFrequency === 'weekly'
                        ? this.editScheduleDays.slice(0, 1)
                        : [],
            };

            this.isProcessing = true;
            api.patch(`/coach/programs/${id}`, payload)
                .then(() => {
                    this.selectedProgramId = id;
                    toast.success(__('Program updated.'));
                    return this.fetchToday();
                })
                .then(() => {
                    this.screen = 'today';
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        askDeleteProgram(id = null) {
            const program = id ? this.findProgram(id) : this.program;
            if (!program || this.isProcessing) return;

            this.pendingDeleteProgram = program;
            window.modal.open('coach-delete-modal');
        },

        deleteProgram(program) {
            if (!program || this.isProcessing) return;

            this.isProcessing = true;
            api.delete(`/coach/programs/${program.id}`)
                .then(() => {
                    window.modal.close();
                    this.pendingDeleteProgram = null;
                    toast.success(__('Program deleted.'));
                    if (this.selectedProgramId === program.id) {
                        this.selectedProgramId = null;
                    }
                    this.pastSessions = [];
                    this.journalLoadedFor = null;
                    return this.fetchToday();
                })
                .then(() => {
                    if (this.programs.length > 0) {
                        this.screen = 'today';
                    }
                })
                .catch(() => {
                    toast.error(__('Couldn’t delete this program.'));
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        selectGoalType(type) {
            this.obGoalType = type;
            this.obTitle = VOCAB.goalTypeDefault[type] || '';
            this.obStep = 2;
        },

        obToggleDay(day) {
            const i = this.obScheduleDays.indexOf(day);
            if (i >= 0) {
                this.obScheduleDays.splice(i, 1);
            } else {
                this.obScheduleDays.push(day);
            }
        },

        normalizeTime(value) {
            return normalizeTimePickerValue(value);
        },


        createProgram() {
            if (this.isProcessing) return;
            this.isProcessing = true;
            this.isGeneratingFirstSession = false;

            const payload = {
                title: this.obTitle.trim() || VOCAB.goalTypeDefault[this.obGoalType] || this.obGoalType,
                goal_type: this.obGoalType,
                frequency: this.obFrequency,
                intensity: this.obIntensity,
                allowed_source_types: [...this.coachDefaults.default_allowed_source_types],
                notifications_enabled: this.coachDefaults.default_notifications_enabled,
            };

            if (this.obFrequency !== 'manual') {
                payload.schedule_time = this.normalizeTime(this.obScheduleTime);
            }

            if (this.obFrequency === 'selected_days') {
                payload.schedule_days = this.obScheduleDays;
            } else if (this.obFrequency === 'weekly') {
                payload.schedule_days = this.obScheduleDays.slice(0, 1);
            }

            api.post('/coach/programs', payload, { errorHandler: false })
                .then((r) => {
                    const program = r.data;
                    this.selectedProgramId = program.id;
                    this.resetOnboardingDefaults();
                    this.screen = 'today';
                    const autoPrepare = this.coachDefaults.auto_prepare_on_create;
                    this.programs = [
                        {
                            program,
                            session_state: autoPrepare ? 'preparing' : 'no_session',
                            generation: autoPrepare ? { status: 'running', reason: null } : null,
                            session: null,
                            context: {
                                eligible_source_count: 0,
                                source_type_counts: {},
                                status: 'unknown',
                            },
                            reflexes: [],
                            progress: [],
                            message: autoPrepare
                                ? __('I’m preparing a reliable session from your recent work.')
                                : __('Prepare a first reliable session from your recent work.'),
                        },
                        ...this.programs.filter((entry) => entry.program?.id !== program.id),
                    ];
                    if (autoPrepare) {
                        this.setSessionPreparationState(program.id, 'running');
                    }

                    toast.success(__('Program created.'));
                    if (autoPrepare) {
                        toast.show(__('I’m preparing a reliable session from your recent work.'), 'ti ti-clock-hour-4');
                    }

                    return this.fetchToday(false)
                        .catch(() => null)
                        .then(() => {
                            if (autoPrepare) {
                                this.prepareFirstSession(program.id);
                            }
                        });
                })
                .catch((error) => {
                    toast.error(error?.message || __('Couldn’t create the program. Try again.'));
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        prepareFirstSession(programId) {
            if (!programId || this.isGeneratingFirstSession) return;

            this.isGeneratingFirstSession = true;
            this.isGeneratingSession = true;
            this.setSessionPreparationState(programId, 'running');

            api.post(`/coach/programs/${programId}/prepare`, { trigger: 'onboarding' }, { errorHandler: false })
                .then((r) => {
                    if (this.isPrepareBlockedResponse(r)) {
                        this.selectedProgramId = programId;
                        this.applyPrepareBlocked(programId, r.data);
                        return this.fetchToday(false).catch(() => null).then(() => 'blocked');
                    }

                    this.selectedProgramId = programId;
                    return this.fetchToday(false);
                })
                .then((state) => {
                    this.screen = 'today';
                    if (state === 'blocked') {
                        return;
                    }

                    if (this.currentEntry?.session_state === 'ready') {
                        this.clearSessionPreparationState(programId);
                        toast.success(__('First session ready.'));
                    } else {
                        this.setSessionPreparationState(programId, 'waiting');
                        toast.show(__('I’m preparing a reliable session from your recent work.'), 'ti ti-clock-hour-4');
                    }
                })
                .catch((error) => {
                    if (this.applyPrepareError(programId, error)) {
                        return;
                    }

                    const message = error?.message || __('Couldn’t prepare a session right now.');
                    const reason = error?.response?.data?.reason || null;
                    this.setSessionPreparationState(programId, 'failed', message, reason);
                    toast.error(message);
                })
                .finally(() => {
                    this.isGeneratingFirstSession = false;
                    this.isGeneratingSession = false;
                });
        },

        generateSession() {
            if (!this.program || this.isProcessing || this.isGeneratingSession) return;

            const id = this.program.id;
            this.isProcessing = true;
            this.isGeneratingSession = true;
            this.setSessionPreparationState(id, 'running');

            api.post(`/coach/programs/${id}/prepare`, { trigger: 'manual' }, { errorHandler: false })
                .then((r) => {
                    if (this.isPrepareBlockedResponse(r)) {
                        this.selectedProgramId = id;
                        this.applyPrepareBlocked(id, r.data);
                        return this.fetchToday(false).catch(() => null).then(() => 'blocked');
                    }

                    this.selectedProgramId = id;
                    return this.fetchToday(false);
                })
                .then((state) => {
                    this.screen = 'today';
                    if (state === 'blocked') {
                        return;
                    }

                    if (this.currentEntry?.session_state === 'ready') {
                        this.clearSessionPreparationState(id);
                        toast.success(__('Session ready.'));
                    } else {
                        this.setSessionPreparationState(id, 'waiting');
                        toast.show(__('I’m preparing a reliable session from your recent work.'), 'ti ti-clock-hour-4');
                    }
                })
                .catch((error) => {
                    if (this.applyPrepareError(id, error)) {
                        return;
                    }

                    const message = error?.message || __('Couldn’t prepare a session right now.');
                    const reason = error?.response?.data?.reason || null;
                    this.setSessionPreparationState(id, 'failed', message, reason);
                    toast.error(message);
                })
                .finally(() => {
                    this.isProcessing = false;
                    this.isGeneratingSession = false;
                });
        },

        startSession() {
            if (!this.todaySession || this.isProcessing) return;
            this.isProcessing = true;

            api.post(`/coach/sessions/${this.todaySession.id}/start`, {})
                .then((r) => {
                    this.activeSession = r.data;
                    return api.get(`/coach/sessions/${this.activeSession.id}/activities`);
                })
                .then((r) => {
                    this.activities = r.data.data || [];
                    this.currentIndex = 0;
                    this.answer = '';
                    this.currentAttempt = null;
                    this.showCorrection = false;
                    this.resetInteraction();
                    this.screen = 'session';
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        submitActivity() {
            if (this.isProcessing || !this.canSubmitInteraction) return;
            const activity = this.activities[this.currentIndex];
            if (!activity) return;

            const payload = this.buildAttemptPayload();
            if (!payload) return;

            this.stopVoice();
            this.isProcessing = true;
            api.post(`/coach/activities/${activity.id}/attempts`, payload)
                .then((r) => {
                    this.currentAttempt = r.data;
                    this.answer = r.data.answer_text || this.answer;
                    this.showCorrection = true;
                    if (this.currentAttempt?.evaluation_status === 'pending') {
                        toast.show(__('Your answer is saved. The reliable correction isn’t ready yet.'), 'ti ti-clock-hour-4');
                    } else {
                        this.playSound(this.currentAttempt?.verdict === 'pass' ? 'success' : 'soft_error');
                    }
                })
                .catch((error) => {
                    this.playSound('soft_error');
                    toast.error(error?.message || __('Couldn’t send your answer right now.'));
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        skipActivity() {
            if (this.isProcessing) return;
            this.stopVoice();
            this.showCorrection = false;
            this.answer = '';
            this.currentAttempt = null;

            if (this.currentIndex < this.activities.length - 1) {
                this.currentIndex++;
                this.resetInteraction();
                return;
            }

            this.completeSession();
        },

        exitSession() {
            this.stopVoice();
            this.screen = 'today';
            this.fetchToday();
        },

        // --- Interaction engine ---

        resetInteraction() {
            this.stopVoice();
            this.interaction = defaultInteractionState();
            this.voiceState = 'idle';
            this.draggingItemId = null;
            this.roleplayBusy = false;
            this.roleplayUnavailable = false;
            this.roleplayDraft = '';
            this.roleplayEnded = false;
            this.useVoiceTextFallback = false;

            const payload = this.iPayload;

            if (this.interactionType === 'drag_sort') {
                this.interaction.order = (payload.items || []).map((item) => item.id);
            }

            if (this.interactionType === 'conversation_roleplay' && payload.opening_message) {
                this.interaction.turns = [{ role: 'assistant', text: payload.opening_message }];
            }
        },

        playSound(name) {
            if (!this.soundsEnabled) return;
            COACH_SOUNDS[name]?.();
        },

        toggleSounds() {
            this.soundsEnabled = !this.soundsEnabled;
            localStorage.setItem('coach_sounds', this.soundsEnabled ? 'on' : 'off');
        },

        get interactionType() {
            return this.currentActivity?.interaction_type || 'free_text';
        },

        get iPayload() {
            return this.currentActivity?.interaction_payload || {};
        },

        get freeTextMin() {
            return Number(this.iPayload.min_length) || 0;
        },

        get freeTextMax() {
            return Number(this.iPayload.max_length) || 0;
        },

        get freeTextCounter() {
            const length = this.interaction.text.trim().length;
            return this.freeTextMax ? `${length} / ${this.freeTextMax}` : String(length);
        },

        get canSubmitInteraction() {
            const i = this.interaction;

            switch (this.interactionType) {
                case 'multiple_choice':
                    return i.selected.length === 1;
                case 'checkbox_list':
                    return i.selected.length >= (Number(this.iPayload.min_selected) || 1);
                case 'drag_sort':
                    return i.order.length >= 2;
                case 'matching_cards':
                    return Object.keys(i.matches).length >= (this.iPayload.left || []).length;
                case 'decision_matrix':
                    return (this.iPayload.items || []).every((item) =>
                        (this.iPayload.axes || []).every((axis) => this.matrixScore(item.id, axis.id) > 0));
                case 'voice_answer':
                case 'listen_repeat':
                    return Boolean(i.transcript.trim() || i.text.trim());
                case 'conversation_roleplay':
                    return i.turns.some((turn) => turn.role === 'user');
                default:
                    return i.text.trim().length >= Math.max(1, this.freeTextMin);
            }
        },

        buildAttemptPayload() {
            const i = this.interaction;

            switch (this.interactionType) {
                case 'multiple_choice':
                case 'checkbox_list': {
                    const payload = { selected_option_ids: [...i.selected] };
                    if (i.explanation.trim()) payload.explanation = i.explanation.trim();
                    return payload;
                }
                case 'drag_sort':
                    return { ordered_item_ids: [...i.order] };
                case 'matching_cards':
                    return {
                        matches: { ...i.matches },
                        matched_pairs: this.matchingPairs(),
                    };
                case 'decision_matrix':
                    return { matrix_scores: JSON.parse(JSON.stringify(i.matrixScores)) };
                case 'voice_answer':
                case 'listen_repeat': {
                    const payload = {};
                    if (i.transcript.trim()) payload.transcript = i.transcript.trim();
                    if (i.text.trim()) payload.text = i.text.trim();
                    return payload;
                }
                case 'conversation_roleplay':
                    return { conversation_turns: i.turns.map((turn) => ({ role: turn.role, text: turn.text })) };
                default:
                    return { answer_text: i.text };
            }
        },

        matchingPairs() {
            return Object.entries(this.interaction.matches).map(([leftId, rightId]) => ({
                left_id: leftId,
                right_id: rightId,
            }));
        },

        // Choices
        toggleOption(id) {
            if (this.interactionType === 'multiple_choice') {
                this.interaction.selected = this.interaction.selected.includes(id) ? [] : [id];
                return;
            }

            const index = this.interaction.selected.indexOf(id);
            if (index >= 0) {
                this.interaction.selected.splice(index, 1);
            } else {
                this.interaction.selected.push(id);
            }
        },

        // Drag & sort (mouse drag + keyboard/touch up-down fallback)
        get sortedItems() {
            const items = this.iPayload.items || [];
            return this.interaction.order
                .map((id) => items.find((item) => item.id === id))
                .filter(Boolean);
        },

        moveItem(id, delta) {
            const order = this.interaction.order;
            const from = order.indexOf(id);
            const to = from + delta;
            if (from < 0 || to < 0 || to >= order.length) return;
            order.splice(from, 1);
            order.splice(to, 0, id);
        },

        dragStart(event, id) {
            this.draggingItemId = id;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', id);
        },

        dragOverItem(event, id) {
            event.preventDefault();
            if (!this.draggingItemId || this.draggingItemId === id) return;
            const order = this.interaction.order;
            const from = order.indexOf(this.draggingItemId);
            const to = order.indexOf(id);
            if (from < 0 || to < 0) return;
            order.splice(from, 1);
            order.splice(to, 0, this.draggingItemId);
        },

        dragEnd() {
            this.draggingItemId = null;
        },

        // Matching cards
        selectLeftCard(id) {
            if (this.interaction.matches[id]) {
                delete this.interaction.matches[id];
                return;
            }
            this.interaction.leftSelected = this.interaction.leftSelected === id ? null : id;
        },

        selectRightCard(id) {
            if (!this.interaction.leftSelected) {
                const matchedLeft = Object.keys(this.interaction.matches)
                    .find((left) => this.interaction.matches[left] === id);
                if (matchedLeft) delete this.interaction.matches[matchedLeft];
                return;
            }

            Object.keys(this.interaction.matches).forEach((left) => {
                if (this.interaction.matches[left] === id) delete this.interaction.matches[left];
            });
            this.interaction.matches[this.interaction.leftSelected] = id;
            this.interaction.leftSelected = null;
        },

        rightCardMatched(id) {
            return Object.values(this.interaction.matches).includes(id);
        },

        // Decision matrix
        matrixScore(itemId, axisId) {
            return Number(this.interaction.matrixScores?.[itemId]?.[axisId]) || 0;
        },

        setMatrixScore(itemId, axisId, value) {
            if (!this.interaction.matrixScores[itemId]) {
                this.interaction.matrixScores[itemId] = {};
            }
            this.interaction.matrixScores[itemId][axisId] = value;
        },

        matrixTotal(itemId) {
            return (this.iPayload.axes || [])
                .reduce((total, axis) => total + this.matrixScore(itemId, axis.id), 0);
        },

        // Voice: Avatawork AI services first, browser APIs as non-blocking fallback.
        get voiceAvailable() {
            return Boolean(
                (navigator.mediaDevices?.getUserMedia && window.MediaRecorder)
                || speechRecognitionConstructor()
            );
        },

        get ttsAvailable() {
            return typeof window.Audio !== 'undefined'
                || typeof window.speechSynthesis !== 'undefined';
        },

        speakText(text, locale = null) {
            if (!text) return;
            this.stopSpeechAudio();
            this.ttsState = 'preparing';

            this.playServerSpeech(text)
                .catch(() => {
                    this.playBrowserSpeech(text, locale);
                })
                .finally(() => {
                    if (this.ttsState === 'preparing') {
                        this.ttsState = 'idle';
                    }
                });
        },

        playBrowserSpeech(text, locale = null) {
            if (typeof window.speechSynthesis === 'undefined' || !text) {
                this.ttsState = 'unavailable';
                return;
            }

            window.speechSynthesis.cancel();
            const utterance = new SpeechSynthesisUtterance(text);
            utterance.lang = locale || this.iPayload.locale || document.documentElement.lang || 'fr-FR';
            utterance.rate = 0.95;
            utterance.onstart = () => { this.ttsState = 'playing'; };
            utterance.onend = () => { this.ttsState = 'idle'; };
            utterance.onerror = () => { this.ttsState = 'unavailable'; };
            window.speechSynthesis.speak(utterance);
        },

        playServerSpeech(text) {
            return this.getCoachVoice()
                .then((voice) => {
                    if (!voice?.id) {
                        throw new Error('No Avatawork voice available.');
                    }

                    const payload = {
                        voice_id: voice.id,
                        prompt: text,
                    };

                    if (this.coachDefaults.speech_model) {
                        payload.model = this.coachDefaults.speech_model;
                    }

                    return api.post('/ai/speeches', payload, { errorHandler: false });
                })
                .then((r) => {
                    const url = r.data?.output_file?.url;
                    if (!url) {
                        throw new Error('Speech audio URL missing.');
                    }

                    return new Promise((resolve, reject) => {
                        const audio = new Audio(url);
                        this.speechAudio = audio;
                        audio.onplay = () => { this.ttsState = 'playing'; };
                        audio.onended = () => {
                            this.ttsState = 'idle';
                            this.speechAudio = null;
                            resolve();
                        };
                        audio.onerror = () => {
                            this.speechAudio = null;
                            reject(new Error('Speech playback failed.'));
                        };
                        audio.play().catch(reject);
                    });
                });
        },

        getCoachVoice() {
            if (this.coachVoice) {
                return Promise.resolve(this.coachVoice);
            }

            const params = { limit: 1 };
            if (this.coachDefaults.speech_model) {
                params.model = this.coachDefaults.speech_model;
            }

            return api.get('/voices', params, { errorHandler: false })
                .then((r) => {
                    this.coachVoice = (r.data?.data || [])[0] || null;
                    return this.coachVoice;
                });
        },

        stopSpeechAudio() {
            if (this.speechAudio) {
                try {
                    this.speechAudio.pause();
                    this.speechAudio.currentTime = 0;
                } catch {
                    // Audio already stopped.
                }
                this.speechAudio = null;
            }

            if (typeof window.speechSynthesis !== 'undefined') {
                window.speechSynthesis.cancel();
            }
        },

        startVoice(locale = null) {
            if (navigator.mediaDevices?.getUserMedia && window.MediaRecorder) {
                this.startServerVoiceRecording();
                return;
            }

            this.startBrowserVoiceRecognition(locale);
        },

        startServerVoiceRecording() {
            this.stopVoice();
            this.voiceState = 'recording';
            this.audioChunks = [];
            this.playSound('record_start');

            navigator.mediaDevices.getUserMedia({ audio: true })
                .then((stream) => {
                    this.mediaStream = stream;
                    this.mediaRecorder = new MediaRecorder(stream);

                    this.mediaRecorder.ondataavailable = (event) => {
                        if (event.data?.size > 0) {
                            this.audioChunks.push(event.data);
                        }
                    };

                    this.mediaRecorder.onstop = () => {
                        const blob = new Blob(this.audioChunks, { type: this.mediaRecorder?.mimeType || 'audio/webm' });
                        this.cleanupMediaStream();
                        this.playSound('record_stop');

                        if (!blob.size) {
                            this.voiceState = 'unavailable';
                            this.useVoiceTextFallback = true;
                            return;
                        }

                        this.transcribeAudio(blob);
                    };

                    this.mediaRecorder.onerror = () => {
                        this.cleanupMediaStream();
                        this.voiceState = 'unavailable';
                        this.useVoiceTextFallback = true;
                        this.playSound('soft_error');
                    };

                    this.mediaRecorder.start();
                })
                .catch(() => {
                    this.cleanupMediaStream();
                    this.startBrowserVoiceRecognition();
                });
        },

        transcribeAudio(blob) {
            this.voiceState = 'transcribing';
            const body = new FormData();
            body.append('file', blob, 'coach-answer.webm');
            if (this.coachDefaults.transcription_model) {
                body.append('model', this.coachDefaults.transcription_model);
            }

            api.post('/ai/transcriptions', body, { errorHandler: false })
                .then((r) => {
                    const transcript = String(r.data?.content || '').trim();
                    if (!transcript) {
                        throw new Error('Empty transcription.');
                    }

                    this.interaction.transcript = `${this.interaction.transcript} ${transcript}`.trim();
                    this.voiceState = 'idle';
                })
                .catch(() => {
                    this.voiceState = 'unavailable';
                    this.useVoiceTextFallback = true;
                    this.playSound('soft_error');
                });
        },

        cleanupMediaStream() {
            this.mediaStream?.getTracks?.().forEach((track) => track.stop());
            this.mediaStream = null;
            this.mediaRecorder = null;
        },

        startBrowserVoiceRecognition(locale = null) {
            const Recognizer = speechRecognitionConstructor();
            if (!Recognizer) {
                this.voiceState = 'unavailable';
                this.useVoiceTextFallback = true;
                return;
            }

            try {
                const recognizer = new Recognizer();
                recognizer.lang = locale || this.iPayload.locale || document.documentElement.lang || 'fr-FR';
                recognizer.continuous = true;
                recognizer.interimResults = false;

                recognizer.onresult = (event) => {
                    for (let index = event.resultIndex; index < event.results.length; index++) {
                        if (event.results[index].isFinal) {
                            const chunk = event.results[index][0].transcript.trim();
                            if (chunk) {
                                this.interaction.transcript = `${this.interaction.transcript} ${chunk}`.trim();
                            }
                        }
                    }
                };
                recognizer.onerror = () => {
                    this.voiceState = 'unavailable';
                    this.useVoiceTextFallback = true;
                };
                recognizer.onend = () => {
                    if (this.voiceState === 'recording') {
                        this.voiceState = 'idle';
                        this.playSound('record_stop');
                    }
                };

                this.speechRecognizer = recognizer;
                recognizer.start();
                this.voiceState = 'recording';
                this.playSound('record_start');
            } catch {
                this.voiceState = 'unavailable';
                this.useVoiceTextFallback = true;
            }
        },

        stopVoice() {
            if (this.mediaRecorder && this.mediaRecorder.state !== 'inactive') {
                try {
                    this.mediaRecorder.stop();
                } catch {
                    this.cleanupMediaStream();
                }
                return;
            }

            this.cleanupMediaStream();

            if (this.speechRecognizer) {
                try {
                    this.speechRecognizer.stop();
                } catch {
                    // already stopped
                }
                this.speechRecognizer = null;
            }

            if (this.voiceState === 'recording') {
                this.voiceState = 'idle';
                this.playSound('record_stop');
            }

            this.stopSpeechAudio();
        },

        // Conversation roleplay
        get roleplayMaxTurns() {
            return Number(this.iPayload.max_turns) || 6;
        },

        get roleplayUserTurns() {
            return this.interaction.turns.filter((turn) => turn.role === 'user').length;
        },

        get roleplayCanSend() {
            return !this.roleplayBusy
                && !this.roleplayEnded
                && this.roleplayUserTurns < this.roleplayMaxTurns;
        },

        roleplaySend() {
            const text = (this.roleplayDraft || this.interaction.transcript || '').trim();
            if (!text || !this.roleplayCanSend) return;

            this.stopVoice();
            this.interaction.turns.push({ role: 'user', text });
            this.roleplayDraft = '';
            this.interaction.transcript = '';

            if (this.roleplayUserTurns >= this.roleplayMaxTurns) {
                this.roleplayEnded = true;
                return;
            }

            this.roleplayBusy = true;
            api.post(`/coach/activities/${this.currentActivity.id}/roleplay-turns`, {
                turns: this.interaction.turns.map((turn) => ({ role: turn.role, text: turn.text })),
            }, { errorHandler: false })
                .then((r) => {
                    if (r.data?.status === 'ok' && r.data.message) {
                        this.interaction.turns.push({ role: 'assistant', text: r.data.message });
                        if (this.iPayload.voice_enabled && this.ttsAvailable && this.voiceState !== 'unavailable' && !this.useVoiceTextFallback) {
                            this.speakText(r.data.message);
                        }
                    } else {
                        this.roleplayUnavailable = true;
                    }
                })
                .catch(() => {
                    this.roleplayUnavailable = true;
                })
                .finally(() => {
                    this.roleplayBusy = false;
                });
        },

        retryActivityEvaluation() {
            if (this.isProcessing || !this.currentActivity || !this.currentAttempt) return;

            const answerText = this.currentAttempt.answer_text || this.answer || '';
            const answerJson = this.currentAttempt.answer_json || {};
            const payload = {};

            if (answerText.trim()) {
                payload.answer_text = answerText;
            }

            if (Object.keys(answerJson).length) {
                payload.answer_json = answerJson;
            }

            if (!payload.answer_text && !payload.answer_json) return;

            this.isProcessing = true;
            api.post(`/coach/activities/${this.currentActivity.id}/attempts`, payload)
                .then((r) => {
                    this.currentAttempt = r.data;
                    this.answer = r.data.answer_text || answerText;
                    this.showCorrection = true;

                    if (this.currentAttempt?.evaluation_status === 'pending') {
                        toast.show(__('The reliable correction isn’t ready yet. You can try again later.'), 'ti ti-clock-hour-4');
                        return;
                    }

                    toast.success(__('Correction ready.'));
                })
                .catch((error) => {
                    toast.error(error?.message || __('Couldn’t restart the correction right now.'));
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        editPendingAnswer() {
            this.answer = this.currentAttempt?.answer_text || this.answer || '';
            this.interaction.text = this.answer;
            this.currentAttempt = null;
            this.showCorrection = false;
        },

        nextActivity() {
            if (this.evaluationPending) {
                this.exitSession();
                return;
            }

            this.showCorrection = false;
            this.answer = '';
            this.currentAttempt = null;

            if (this.currentIndex < this.activities.length - 1) {
                this.currentIndex++;
                this.resetInteraction();
                return;
            }

            this.completeSession();
        },

        completeSession() {
            if (this.isProcessing) return;
            this.isProcessing = true;

            api.post(`/coach/sessions/${this.activeSession.id}/complete`, {})
                .then(() => this.fetchDebrief(this.activeSession.id))
                .catch(() => {
                    toast.show(__('The session will be complete once all reliable corrections are ready.'), 'ti ti-clock-hour-4');
                    this.screen = 'today';
                    this.fetchToday();
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        fetchDebrief(sessionId) {
            api.get(`/coach/sessions/${sessionId}/recap`).then((r) => {
                this.recap = r.data;
                this.screen = 'debrief';
            });
        },

        copyToWork(text) {
            if (!text || !navigator.clipboard?.writeText) return;
            navigator.clipboard.writeText(text).then(() => {
                toast.success(__('Copied. Paste it into your work.'));
            });
        },

        submitFeedback(rating) {
            if (!this.activeSession) return;
            const ratingMap = { easy: 'too_easy', good: 'useful', hard: 'too_difficult' };
            api.post(`/coach/sessions/${this.activeSession.id}/feedback`, {
                rating: ratingMap[rating] || rating,
            }).then(() => {
                this.screen = 'today';
                this.fetchToday();
            });
        },

        goToJournal() {
            this.screen = 'journal';
            this.fetchJournal();
        },

        fetchJournal() {
            if (!this.program || this.journalLoadedFor === this.program.id) return;

            api.get(`/coach/programs/${this.program.id}/sessions`, {
                status: 'completed',
                limit: 20,
            }).then((r) => {
                this.pastSessions = r.data.data || [];
                this.journalLoadedFor = this.program.id;
            });
        },

        setSessionPreparationState(programId, state, message = null, reason = null) {
            this.stopSessionPreparationStageTimer();
            this.sessionPreparationProgramId = programId;
            this.sessionPreparationState = state;
            this.sessionPreparationStage = state === 'running' ? 'context' : null;
            this.sessionPreparationErrorMessage = state === 'failed' ? message : null;
            this.sessionPreparationErrorReason = state === 'failed' ? reason : null;

            if (state === 'running') {
                this.startSessionPreparationStageTimer();
            }
        },

        clearSessionPreparationState(programId = this.sessionPreparationProgramId) {
            if (programId && this.sessionPreparationProgramId !== programId) return;

            this.stopSessionPreparationStageTimer();
            this.sessionPreparationProgramId = null;
            this.sessionPreparationState = null;
            this.sessionPreparationStage = null;
            this.sessionPreparationErrorMessage = null;
            this.sessionPreparationErrorReason = null;
        },

        startSessionPreparationStageTimer() {
            if (typeof window === 'undefined') return;

            const stages = ['context', 'session', 'quality'];
            let index = 0;
            const advance = () => {
                index = Math.min(index + 1, stages.length - 1);
                this.sessionPreparationStage = stages[index];

                if (index < stages.length - 1) {
                    this.sessionPreparationStageTimer = window.setTimeout(advance, 2600);
                }
            };

            this.sessionPreparationStageTimer = window.setTimeout(advance, 1800);
        },

        stopSessionPreparationStageTimer() {
            if (this.sessionPreparationStageTimer && typeof window !== 'undefined') {
                window.clearTimeout(this.sessionPreparationStageTimer);
            }

            this.sessionPreparationStageTimer = null;
        },

        isPrepareBlockedResponse(response) {
            return response?.data?.object === 'coach_generation_state'
                && response.data.status === 'blocked';
        },

        isPrepareBlockedError(error) {
            return error?.response?.data?.object === 'coach_generation_state'
                && error.response.data.status === 'blocked';
        },

        applyPrepareError(programId, error) {
            if (!this.isPrepareBlockedError(error)) {
                return false;
            }

            this.applyPrepareBlocked(programId, error.response.data);
            this.fetchToday(false).catch(() => null);
            toast.show(error.response.data.message || this.sessionPreparationMessage(this.currentEntry), 'ti ti-info-square-rounded');

            return true;
        },

        applyPrepareBlocked(programId, data = {}) {
            this.setSessionPreparationState(
                programId,
                'failed',
                data.message || this.reasonMessage(data.reason || 'quality_rejected'),
                data.reason || 'quality_rejected'
            );
        },

        reasonMessage(reason) {
            if (reason === 'insufficient_sources') {
                return __('I can’t find a usable source for this program yet.');
            }

            if (reason === 'quality_rejected') {
                return __('I found sources, but the session isn’t reliable enough yet.');
            }

            return __('The session couldn’t be prepared right now. You can try again.');
        },

        qualityRejectedMessage(entry = this.currentEntry) {
            const count = entry?.context?.eligible_source_count || 0;
            const status = entry?.context?.status;

            if (count >= 5 || ['usable', 'strong'].includes(status)) {
                return __('I found sources, but I need to strengthen the session. Try again.');
            }

            return this.reasonMessage('quality_rejected');
        },

        sessionPreparationStageTitle() {
            if (this.sessionPreparationStage === 'session') {
                return __('Building session');
            }

            if (this.sessionPreparationStage === 'quality') {
                return __('Quality check');
            }

            return __('Analyzing context');
        },

        sessionPreparationStageMessage() {
            if (this.sessionPreparationStage === 'session') {
                return __('I’m building a session from the selected evidence.');
            }

            if (this.sessionPreparationStage === 'quality') {
                return __('I’m checking that the session is reliable before showing it to you.');
            }

            return __('I’m analyzing the usable sources for this program.');
        },

        isSessionPreparationActive(entry = this.currentEntry) {
            return Boolean(
                entry?.program?.id
                && this.sessionPreparationProgramId === entry.program.id
                && ['running', 'waiting', 'failed'].includes(this.sessionPreparationState)
            );
        },

        isSessionPreparationLocked(entry = this.currentEntry) {
            return this.isSessionPreparationActive(entry)
                && ['running', 'waiting'].includes(this.sessionPreparationState);
        },

        isSessionPreparationQualityBlocked(entry = this.currentEntry) {
            return this.isSessionPreparationActive(entry)
                && this.sessionPreparationState === 'failed'
                && this.sessionPreparationErrorReason === 'quality_rejected';
        },

        isSessionPreparationSourceBlocked(entry = this.currentEntry) {
            return this.isSessionPreparationActive(entry)
                && this.sessionPreparationState === 'failed'
                && this.sessionPreparationErrorReason === 'insufficient_sources';
        },

        isSessionPreparationNeedsSources(entry = this.currentEntry) {
            return this.isSessionPreparationQualityBlocked(entry)
                || this.isSessionPreparationSourceBlocked(entry)
                || ['quality_rejected', 'insufficient_sources'].includes(entry?.generation?.reason);
        },

        canPrepareSession(entry = this.currentEntry) {
            const reason = this.sessionPreparationErrorReason || entry?.generation?.reason;

            return reason !== 'insufficient_sources'
                && !this.isSessionPreparationSourceBlocked(entry);
        },

        sessionPreparationTitle(entry = this.currentEntry) {
            if (this.isSessionPreparationActive(entry) && this.sessionPreparationState === 'running') {
                return this.sessionPreparationStageTitle();
            }

            if (this.isSessionPreparationActive(entry)) {
                if (this.sessionPreparationState === 'running') {
                    return __('Preparing now');
                }

                if (this.sessionPreparationState === 'waiting') {
                    return __('Preparation requested');
                }

                if (this.isSessionPreparationQualityBlocked(entry)) {
                    return __('Session needs more material');
                }

                if (this.isSessionPreparationSourceBlocked(entry)) {
                    return __('Sources needed');
                }

                return __('Preparation to restart');
            }

            if (entry?.session_state === 'blocked') {
                return entry?.generation?.reason === 'insufficient_sources'
                    ? __('Sources needed')
                    : __('Session needs more material');
            }

            if (entry?.session_state === 'failed') {
                return __('Preparation to restart');
            }

            return __('Session being prepared');
        },

        sessionPreparationMessage(entry = this.currentEntry) {
            if (this.isSessionPreparationActive(entry) && this.sessionPreparationState === 'running') {
                return this.sessionPreparationStageMessage();
            }

            if (this.isSessionPreparationActive(entry)) {
                if (this.sessionPreparationState === 'running') {
                    return __('Request sent. I’m preparing a reliable session from your recent work.');
                }

                if (this.sessionPreparationState === 'waiting') {
                    return __('Request received. I’ll show you the session as soon as it’s ready.');
                }

                if (this.isSessionPreparationQualityBlocked(entry)) {
                    return this.sessionPreparationErrorMessage || this.reasonMessage('quality_rejected');
                }

                if (this.isSessionPreparationSourceBlocked(entry)) {
                    return this.sessionPreparationErrorMessage || this.reasonMessage('insufficient_sources');
                }

                return this.sessionPreparationErrorMessage
                    || __('The session couldn’t be prepared right now. You can try again.');
            }

            return this.blockedLabel(entry);
        },

        sessionPreparationButtonLabel(entry = this.currentEntry) {
            if (this.isSessionPreparationActive(entry)) {
                if (this.sessionPreparationState === 'running') {
                    return __('Preparing now');
                }

                if (this.sessionPreparationState === 'waiting') {
                    return __('Preparation requested');
                }

                if (this.isSessionPreparationSourceBlocked(entry)) {
                    return __('Add sources');
                }

                return __('Try again');
            }

            return __('Prepare a session');
        },

        // The prepare button shows its spinner through :processing; the icon
        // stays the resting one.
        isSessionPreparationRunning(entry = this.currentEntry) {
            return this.isSessionPreparationActive(entry)
                && this.sessionPreparationState === 'running';
        },

        sessionPreparationButtonIcon(entry = this.currentEntry) {
            if (this.isSessionPreparationActive(entry)) {
                if (this.sessionPreparationState === 'waiting') {
                    return 'ti ti-clock-hour-4';
                }

                if (this.isSessionPreparationSourceBlocked(entry)) {
                    return 'ti ti-folder-plus';
                }
            }

            return 'ti ti-sparkles';
        },

        blockedLabel(entry) {
            const reason = entry?.generation?.reason;
            if (reason === 'insufficient_sources') {
                return this.reasonMessage('insufficient_sources');
            }

            if (reason === 'quality_rejected') {
                return this.qualityRejectedMessage(entry);
            }

            if (entry?.context?.eligible_source_count === 0) {
                return this.reasonMessage('insufficient_sources');
            }

            return __('I’m preparing a reliable session from your recent work.');
        },

        sourceTypeBadges(entry = this.currentEntry) {
            const counts = entry?.context?.source_type_counts || {};

            return Object.keys(counts)
                .filter((type) => counts[type] > 0)
                .map((type) => ({
                    type,
                    label: VOCAB.sourceTypeLabel[type] || type,
                    count: counts[type],
                }));
        },

        sourceSummaryText(entry = this.currentEntry) {
            const count = entry?.context?.eligible_source_count || 0;
            const status = this.contextStatusLabel(entry);

            if (count <= 0) {
                return __('No usable sources for this program.');
            }

            return count === 1
                ? `${__('Usable sources')} : ${status} · ${__('1 source')}`
                : `${__('Usable sources')} : ${status} · ${count} ${__('sources')}`;
        },

        contextStatusLabel(entry = this.currentEntry) {
            return {
                empty: __('empty'),
                weak: __('weak'),
                usable: __('usable'),
                strong: __('strong'),
            }[entry?.context?.status] || __('to check');
        },

        sourceActionHref(entry = this.currentEntry) {
            const reason = this.sessionPreparationErrorReason || entry?.generation?.reason;

            if (reason === 'quality_rejected') {
                return '/app/work-folders';
            }

            return '/app/library/documents';
        },

        sourceActionLabel(entry = this.currentEntry) {
            const reason = this.sessionPreparationErrorReason || entry?.generation?.reason;

            if (reason === 'quality_rejected') {
                return __('Open folders');
            }

            return __('Add documents');
        },

        masteryLabel(score) {
            return VOCAB.mastery(score ?? 0);
        },

        get currentEntry() {
            return this.programs.find((entry) => entry.program?.id === this.selectedProgramId) || this.programs[0] || null;
        },

        get program() {
            return this.currentEntry?.program || null;
        },

        get sessionAvailable() {
            return this.currentEntry?.session_state === 'ready';
        },

        get todaySession() {
            return this.currentEntry?.session || null;
        },

        get dueReflexes() {
            return this.currentEntry?.reflexes || [];
        },

        get reflexSectionTitle() {
            return this.sessionAvailable
                ? __('Warm-up')
                : __('Reflexes to review');
        },

        get reflexSectionMessage() {
            return this.sessionAvailable
                ? __('Before you start, review these points from your validated corrections.')
                : __('These reflexes stay available even if the next session isn’t ready yet.');
        },

        get snapshots() {
            return this.currentEntry?.progress || [];
        },

        get continuityMessage() {
            return this.currentEntry?.message || '';
        },

        get canGenerateManualSession() {
            return this.program && !this.sessionAvailable && !this.isSessionPreparationLocked(this.currentEntry);
        },

        get currentActivity() {
            return this.activities[this.currentIndex] || null;
        },

        get progressPercent() {
            if (!this.activities.length) return 0;
            return Math.min(100, Math.round(((this.currentIndex + 1) / this.activities.length) * 100));
        },

        get activityLabel() {
            return this.currentActivity?.label || __('Activity');
        },

        get evaluationPending() {
            return this.currentAttempt?.evaluation_status === 'pending';
        },

        get verdictLabel() {
            return VOCAB.verdict[this.currentAttempt?.verdict] || '';
        },

        get verdictIsPass() {
            return this.currentAttempt?.verdict === 'pass';
        },
        });
    });
}
