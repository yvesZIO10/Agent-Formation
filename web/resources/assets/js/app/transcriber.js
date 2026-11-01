'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { buildTranscriptionExport, speakerName } from './transcription-export';
import { matchingPeople, memberNamed, talkShares } from './meeting-speakers.js';
import { actionGroups, linkTimes, matchingSegments, openTab, otherTasks, recordingKind, reportNotes, secondsOf, segmentAt, taskForAction } from './meeting-report.js';
import sidebar from '../base/sidebar.js';
import { resizablePanel } from '../base/panel-resize.js';
import { saveChunk, clearBackup, readBackup, newRecordingId } from './recording-backup.js';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

export function transcriberView() {
    // `embedded` (t24): the capture box hosted by another page (the edit editor's sound). It keeps out of
    // the backup of an interrupted meeting, which it would otherwise offer, overwrite or clear.
    Alpine.data('transcriber', (transcription = null, maxBytes = 25 * 1024 * 1024, creditsPerMinute = null, { embedded = false, people = [] } = {}) => ({
        /** The members of the space a voice can be linked to (29/10). */
        people,
        speakerMenu: null,
        maxBytes,
        creditsPerMinute,
        /** Length of the chosen file, read from its metadata, for the estimate shown before sending (t05). */
        fileSeconds: null,
        get estimatedCredits() {
            const seconds = this.isRecording ? this.recordingSeconds : this.fileSeconds;
            if (!this.creditsPerMinute || !seconds) return null;
            return Math.max(0.1, Math.round(seconds / 60 * this.creditsPerMinute * 10) / 10);
        },
        readFileSeconds(file) {
            this.fileSeconds = null;
            const url = URL.createObjectURL(file);
            const audio = new Audio();
            audio.preload = 'metadata';
            audio.onloadedmetadata = () => { this.fileSeconds = Number.isFinite(audio.duration) ? audio.duration : null; URL.revokeObjectURL(url); };
            audio.onerror = () => URL.revokeObjectURL(url);
            audio.src = url;
        },
        /**
         * Warns before leaving while a meeting is being recorded or sent: the audio
         * lives only in this tab. Set only then, so the page stays in the
         * back-forward cache the rest of the time (motion-navigation test).
         */
        /** Speakers of the open transcription, in order of first appearance (t05). */
        speakers() {
            return [...new Set((this.preview?.content?.segments || []).map((segment) => segment.speaker).filter(Boolean))];
        },
        speakerLabel(speaker) {
            const name = speakerName(this.preview, speaker);
            return name === speaker ? __('Speaker :name').replace(':name', speaker) : name;
        },
        /** The member a voice was linked to, if any (29/10). */
        speakerMember(speaker) {
            const id = this.preview?.meta?.speaker_members?.[speaker];
            return id ? this.people.find((person) => person.id === id) || null : null;
        },
        talkShare(speaker) {
            return Math.round((talkShares(this.preview?.content?.segments)[speaker] || 0) * 100);
        },
        /** The list opens downwards, over the capture box, as tall as the screen leaves room for. */
        openSpeakerMenu(speaker, input) {
            const room = window.innerHeight - input.getBoundingClientRect().bottom - 16;
            this.speakerMenu = { speaker, query: input.value, room: Math.min(256, Math.max(120, room)) };
        },
        speakerChoices() {
            return this.speakerMenu ? matchingPeople(this.people, this.speakerMenu.query) : [];
        },
        /** « C'est moi », once: the person recording is one voice at most. */
        canSayItsMe(speaker) {
            const me = this.people.find((person) => person.me);
            const members = this.preview?.meta?.speaker_members || {};
            return Boolean(me) && !Object.entries(members).some(([voice, id]) => id === me.id && voice !== speaker)
                && members[speaker] !== me?.id;
        },
        itsMe(speaker) {
            const me = this.people.find((person) => person.me);
            if (me) this.renameSpeaker(speaker, me.name, me);
        },
        pickSpeakerPerson(speaker, person) {
            this.speakerMenu = null;
            this.renameSpeaker(speaker, person.name, person);
        },
        /** A name typed exactly as a member's links the voice to them; two voices given one name are one person. */
        async renameSpeaker(speaker, name, member = undefined) {
            if (!this.preview?.id) return;
            const clean = String(name || '').trim();
            const person = member === undefined ? memberNamed(this.people, clean) : member;
            const speakers = { ...(this.preview.meta?.speakers || {}), [speaker]: clean };
            const speaker_members = { ...(this.preview.meta?.speaker_members || {}), [speaker]: person?.id || '' };
            this.preview.meta = { ...(this.preview.meta || {}), speakers, speaker_members };
            try { await api.post(`/library/transcriptions/${this.preview.id}`, { meta: { speakers, speaker_members } }); }
            catch { toast.error(__('The name could not be saved.')); return; }
            // The report takes the new name without being written again.
            if (this.report) this.loadReport();
        },
        /** A first name Portia heard for a voice nobody named yet, to confirm (29/10). */
        speakerSuggestion(speaker) {
            return this.preview?.meta?.speakers?.[speaker] ? null : this.preview?.meta?.speaker_suggestions?.[speaker] || null;
        },

        /** The meeting's shared report (29/10): null, or {id, markdown, cost}. */
        report: null,
        reportState: 'idle', // 'idle' | 'loading' | 'none'
        /** The meeting whose report is being written, so that it is paid once. */
        writingReport: null,
        /** The kind the microphone records, remembered for next time. */
        micKind: (() => { try { return localStorage.getItem('meetings.micKind') || 'meeting'; } catch { return 'meeting'; } })(),
        setMicKind(kind) {
            this.micKind = kind;
            try { localStorage.setItem('meetings.micKind', kind); } catch { /* private window */ }
        },
        kind() {
            return recordingKind(this.preview);
        },
        setKind(kind) {
            if (!this.preview?.id) return;
            this.preview.meta = { ...(this.preview.meta || {}), kind };
            api.post(`/library/transcriptions/${this.preview.id}`, { meta: { kind } });
            if (kind === 'meeting' && !this.report) this.loadReport();
        },
        /** The tab picked on the page, while it still applies; a meeting opens on its report. */
        tab: null,
        hasNotes() {
            return this.transcriptionMarkers(this.preview).length > 0 || this.transcriptionNotes(this.preview).trim() !== '';
        },
        currentTab() {
            return openTab(this.tab, {
                report: this.kind() === 'meeting',
                transcript: this.kind() !== 'meeting',
                speakers: this.kind() !== 'meeting' && this.speakers().length > 0,
                notes: this.hasNotes(),
            });
        },
        /** The tasks made from this meeting (lot 3), and who sees it. */
        meetingTasks: [],
        meetingSeeing: [],
        taskDraft: null,
        taskAssignees: [],
        taskMenu: null,
        isCreatingTask: false,
        async loadMeetingTasks() {
            const id = this.preview?.id;
            if (!id) return;
            try {
                const response = await api.get(`/library/transcriptions/${id}/tasks`, {}, { errorHandler: false });
                if (this.preview?.id !== id) return;
                this.meetingTasks = response.data.data || [];
                this.meetingSeeing = response.data.seeing || [];
            } catch { /* the actions stay usable */ }
        },
        actionTask(action) {
            return taskForAction(this.meetingTasks, action);
        },
        tasksWithoutAction() {
            return otherTasks(this.meetingTasks, this.report?.actions);
        },
        taskStatus(status) {
            return { todo: __('To do'), in_progress: __('In progress'), waiting: __('Waiting'), done: __('Done'), cancelled: __('Cancelled') }[status] || status;
        },
        reportActionGroups() {
            return actionGroups(this.report?.actions, (voice) => this.speakerLabel(voice), __('Unassigned'));
        },
        actionDue(action) {
            return action.due ? new Date(`${action.due}T12:00:00`).toLocaleDateString() : '';
        },
        projects() {
            return this.workFolders.filter((folder) => folder.type === 'project');
        },
        /** The window of a new task, with who the meeting says it falls to. */
        openMeetingTask(action) {
            this.taskDraft = {
                action: action.key,
                at: action.at,
                title: action.title,
                // The date picker holds a timestamp.
                due_at: action.due ? String(Date.parse(`${action.due}T00:00:00Z`) / 1000) : '',
                priority: 'normal',
                folder_id: '',
                assignee_id: '',
                wanted: (action.voice && this.speakerMember(action.voice)) || null,
            };
            this.taskAssignees = [];
            this.taskMenu = null;
            this.fetchWorkFolders();
            window.modal.open('meeting-task-modal');
        },
        /** Only the people who see the project can be given the task. */
        async pickTaskFolder(id) {
            const draft = this.taskDraft;
            draft.folder_id = id;
            draft.assignee_id = '';
            this.taskAssignees = [];
            const response = await api.get(`/work-folders/${draft.folder_id}/tasks/assignees`);
            this.taskAssignees = response.data.data || [];
            if (this.taskAssignees.some((person) => person.id === draft.wanted?.id)) draft.assignee_id = draft.wanted.id;
        },
        taskProjectName() {
            return this.workFolders.find((folder) => folder.id === this.taskDraft?.folder_id)?.name || '';
        },
        taskAssigneeName() {
            const person = this.taskAssignees.find((candidate) => candidate.id === this.taskDraft?.assignee_id);

            return person ? person.name || person.email : '';
        },
        /** The linked member cannot see the project: the page says so rather than dropping them. */
        taskWantedHidden() {
            const draft = this.taskDraft;

            return Boolean(draft?.folder_id && draft.wanted && this.taskAssignees.length
                && !this.taskAssignees.some((person) => person.id === draft.wanted.id));
        },
        /** Decision 5: the task keeps its text, the link to the meeting stays closed to them. */
        taskMeetingClosed() {
            const id = this.taskDraft?.assignee_id;

            return Boolean(id && !this.meetingSeeing.includes(id));
        },
        async createMeetingTask() {
            const draft = this.taskDraft;
            if (!draft?.folder_id || !draft.title.trim() || this.isCreatingTask) return;
            this.isCreatingTask = true;
            const source = __('From the meeting “:title”').replace(':title', this.preview.title || '');
            try {
                await api.post(`/work-folders/${draft.folder_id}/tasks`, {
                    title: draft.title.trim(),
                    description: `[${source}${draft.at ? ` · ${draft.at}` : ''}](/app/transcriber/${this.preview.id})`,
                    priority: draft.priority,
                    due_at: draft.due_at || null,
                    assignee_id: draft.assignee_id || null,
                    metadata: { meeting_id: this.preview.id, meeting_action: draft.action, meeting_at: draft.at },
                });
                window.modal.close();
                toast.success(__('Task created.'));
                this.taskDraft = null;
                this.loadMeetingTasks();
            } finally {
                this.isCreatingTask = false;
            }
        },
        reportHtml() {
            return linkTimes(reportNotes(this.report?.markdown, this.report?.heading));
        },
        /** The time in the report that is playing, and what it reads at rest. */
        playingTime: null,
        /** A time in the report plays its moment; clicked again, it stops. */
        playReportTime(event) {
            const link = event.target.closest('a[href^="#t="]');
            if (!link) return;
            event.preventDefault();
            const wave = this.$refs.previewWave;
            if (this.playingTime?.link === link) {
                wave?.wave?.pause();
                return;
            }
            this.stopReportTime();
            this.playingTime = { link, label: link.textContent };
            link.toggleAttribute('data-playing', true);
            const seconds = Number(link.getAttribute('href').slice(3));
            wave?.seekTo(seconds);
            wave?.wave?.play();
            this.revealMoment(seconds);
        },
        /** The meeting's panel (31/10): the transcript beside the report, opened on a meeting. */
        panelTab: 'transcript',
        transcriptSearch: '',
        meetingPanelOpen: false,
        audioSpeed: 1,
        /** The panel's chat (01/11): the report's own conversation, with what it is to send once it is there. */
        meetingChat: null,
        chatRequest: null,
        async openMeetingChat(request = null) {
            if (!this.report) return;
            this.panelTab = 'portia';
            sidebar.open('meeting');
            if (request) this.chatRequest = request;
            if (this.meetingChat) {
                this.sendChatRequest();
                return;
            }
            const report = this.report.id;
            const response = await api.post(`/editor/documents/${report}/conversation`, {});
            if (this.report?.id === report) this.meetingChat = response.data;
        },
        sendChatRequest() {
            if (!this.chatRequest) return;
            window.dispatchEvent(new CustomEvent('editor-ask-chat', { detail: { prompt: this.chatRequest, send: true } }));
            this.chatRequest = null;
        },
        portiaActions() {
            return (this.report?.actions || []).filter((action) => action.portia !== false);
        },
        /** Fireflies' Create: the action, written out for the assistant, the meeting in its context. */
        handToPortia(action) {
            const person = action.who ? __('For: :who').replace(':who', action.who) : '';
            const due = action.due ? __('Due: :date').replace(':date', this.actionDue(action)) : '';
            this.openMeetingChat([
                __('Do this action from the meeting “:title”: :action').replace(':title', this.preview?.title || '').replace(':action', action.title),
                ...(action.details || []),
                [person, due].filter(Boolean).join(' · '),
                __('Work from the report and the transcript. Put what you make in a new document, not in the report. Invent no address, price or name: leave a mark to fill in. If part of it takes a person or a tool you do not have, say so and prepare the rest.'),
            ].filter(Boolean).join('\n\n'));
        },
        shownSegments() {
            return matchingSegments(this.preview?.content?.segments, this.transcriptSearch);
        },
        showPlayer() {
            return Boolean(this.preview) && !this.isProcessing && !this.isRecording && !this.file;
        },
        wideScreen() {
            return window.matchMedia('(min-width: 64rem)').matches;
        },
        toggleMeetingPanel() {
            sidebar.toggle('meeting');
        },
        closeMeetingPanel() {
            sidebar.close();
        },
        /** Opens the panel on a meeting, unless the person closed it. */
        followMeeting() {
            let closed = false;
            try { closed = localStorage.getItem('meetings.panel') === 'closed'; } catch { /* no storage */ }
            if (this.preview && this.kind() === 'meeting') {
                if (!closed && this.wideScreen()) sidebar.open('meeting');
            } else if (sidebar.isOpen('meeting')) {
                sidebar.close();
            }
        },
        /** The transcript comes to the moment asked for. */
        revealMoment(seconds) {
            this.panelTab = 'transcript';
            this.transcriptSearch = '';
            if (this.wideScreen()) sidebar.open('meeting');
            this.$nextTick(() => {
                const list = this.$refs.transcriptList;
                const rows = [...(list?.querySelectorAll('[data-start]') || [])];
                const start = segmentAt(rows.map((row) => Number(row.dataset.start)), seconds);
                rows.find((row) => Number(row.dataset.start) === start)?.scrollIntoView({ block: 'center' });
            });
        },
        skipAudio(seconds) {
            this.$refs.previewWave?.wave?.skip(seconds);
        },
        cycleSpeed() {
            const speeds = [1, 1.25, 1.5, 2];
            this.audioSpeed = speeds[(speeds.indexOf(this.audioSpeed) + 1) % speeds.length];
            this.$refs.previewWave?.wave?.setPlaybackRate(this.audioSpeed);
        },
        stopReportTime() {
            if (!this.playingTime) return;
            this.playingTime.link.toggleAttribute('data-playing', false);
            this.playingTime.link.textContent = this.playingTime.label;
            this.playingTime = null;
        },
        playAt(seconds) {
            const wave = this.$refs.previewWave;
            this.stopReportTime();
            wave?.seekTo(seconds);
            wave?.wave?.play();
        },
        toSeconds(time) {
            return secondsOf(time);
        },
        /** Wrong report? Written again, over the edits: the page has asked first. */
        async rewriteReport() {
            const id = this.preview?.id;
            if (!id || this.writingReport === id) return;
            window.modal.close();
            const before = this.report?.markdown;
            this.report = null;
            this.writingReport = id;
            try {
                const response = await api.post(`/library/transcriptions/${id}/report`, { rewrite: true }, { errorHandler: false });
                if (this.preview?.id === id) this.showReport(response.data);
            } catch (error) {
                if (await this.reportArrives(id, error, before)) return;
                toast.error(__('The report could not be written.'));
                if (this.preview?.id === id) this.loadReport();
            } finally {
                this.writingReport = null;
            }
        },
        /**
         * A long meeting takes longer than the web server waits, which then
         * answers 504 while the report goes on being written: wait for it.
         */
        async reportArrives(id, error, before) {
            if (![502, 504].includes(error?.response?.status)) return false;
            for (let attempt = 0; attempt < 48; attempt += 1) {
                await new Promise((resolve) => { setTimeout(resolve, 5000); });
                if (this.preview?.id !== id) return true;
                try {
                    const response = await api.get(`/library/transcriptions/${id}/report`, {}, { errorHandler: false });
                    if (response.data?.markdown !== before) {
                        this.showReport(response.data);
                        return true;
                    }
                } catch { /* not written yet */ }
            }

            return false;
        },
        async loadReport() {
            const id = this.preview?.id;
            if (!id || this.kind() !== 'meeting' || this.writingReport === id) return;
            if (!this.report) this.reportState = 'loading';
            try {
                const response = await api.get(`/library/transcriptions/${id}/report`, {}, { errorHandler: false });
                if (this.preview?.id === id) this.showReport(response.data);
            } catch {
                if (this.preview?.id === id) { this.report = null; this.reportState = 'none'; }
            }
        },
        /** Written once for everyone who sees the meeting; its cost shows once written. */
        async writeReport() {
            const id = this.preview?.id;
            if (!id || this.writingReport === id) return;
            this.writingReport = id;
            try {
                const response = await api.post(`/library/transcriptions/${id}/report`, {}, { errorHandler: false });
                if (this.preview?.id === id) this.showReport(response.data);
            } catch (error) {
                if (await this.reportArrives(id, error, undefined)) return;
                if (this.preview?.id === id) this.reportState = 'none';
                toast.error(__('The report could not be written.'));
            } finally {
                this.writingReport = null;
            }
        },
        showReport(data) {
            this.report = data?.id ? { id: data.id, markdown: data.markdown, cost: data.cost, actions: data.actions, heading: data.actions_heading } : null;
            if (this.report) this.loadMeetingTasks();
            this.reportState = this.report ? 'idle' : 'none';
            // The meeting as the server has it now: the first names heard come with the report.
            if (data?.meta) this.preview.meta = { ...(this.preview.meta || {}), ...data.meta };
        },
        guardLeaving() {
            // Hosted, the page around it guards leaving, for its own work and this recording alike (t24).
            if (embedded) return;
            window.onbeforeunload = this.isRecording || this.isProcessing
                ? (event) => { event.preventDefault(); event.returnValue = ''; return ''; }
                : null;
        },
        isProcessing: false,
        isDeleting: false,
        isOpeningEditor: false,
        activeTranscriptionAction: null,
        workFolders: [],
        workFoldersLoaded: false,
        isLoadingWorkFolders: false,
        isLinkingWorkFolder: false,
        isSavingWorkFolderMemory: false,

        preview: transcription,
        previewTime: 0,
        file: null,
        viewSegments: true,
        error: null,

        // Capture hub
        captureMode: 'upload', // 'upload' | 'mic' | 'online'
        captureMarkers: [],
        captureNotes: '',
        captureExtraStreams: [],
        liveCaptionsEnabled: false,
        liveCaptions: '',
        liveInterim: '',
        liveWhisperText: '',
        recognition: null,
        isRecording: false,
        isPaused: false,
        recordingTime: '00:00',
        recordingLevel: 0,
        recordingSeconds: 0,
        mediaRecorder: null,
        audioChunks: [],
        recordingStream: null,
        audioContext: null,
        analyser: null,
        recordingTimer: null,
        animationFrame: null,
        workFolderLink: {
            folder_id: '',
            title: '',
        },
        workFolderMemory: {
            folder_id: '',
            title: '',
        },

        /** A recording interrupted by a crash or a closed tab, found in this browser (t05). */
        recovered: null,
        /**
         * The copy of the recording on hand, forgotten once the server has it (27/10).
         * undefined: none; null: a copy kept before copies had names.
         */
        backupId: undefined,
        async recover() {
            if (!this.recovered) return;
            this.backupId = this.recovered.id;
            this.audioChunks = [this.recovered.blob];
            this.recordingMimeType = this.recovered.mimeType;
            this.recovered = null;
            this.finalizeRecording();
        },
        async discardRecovered() {
            const id = this.recovered?.id ?? null;
            this.recovered = null;
            await clearBackup(id);
        },

        init() {
            if (!transcription && !embedded) { readBackup().then((backup) => { this.recovered = backup; }); }
            let shown = this.preview?.id;
            this.$watch('preview', (value) => {
                // Update the item in the history list
                if (value) {
                    this.$store.recents.upsert(value);
                }
                if (value?.id !== shown) {
                    shown = value?.id;
                    this.tab = null;
                    this.report = null;
                    this.meetingChat = null;
                    if (this.panelTab === 'portia') this.panelTab = 'transcript';
                    this.meetingTasks = [];
                    this.reportState = 'idle';
                    this.transcriptSearch = '';
                    if (!embedded) {
                        this.loadReport();
                        this.followMeeting();
                    }
                }
            });
            if (!embedded) {
                this.loadReport();
                this.meetingPanelOpen = sidebar.isOpen('meeting');
                window.addEventListener('editor-document-agent-edit', (event) => {
                    if (event.detail?.success && String(event.detail.document_id) === String(this.report?.id)) this.loadReport();
                });
                // A document or the details take the panel's place; closed, they give it back (01/11).
                let shownPane = sidebar.isOpen() ? sidebar.key : null;
                let goesBack = false;
                window.addEventListener('sidebar-change', (event) => {
                    const left = shownPane;
                    shownPane = event.detail.open ? event.detail.key : null;
                    this.meetingPanelOpen = shownPane === 'meeting';
                    if (left === 'meeting' && shownPane && shownPane !== 'meeting') goesBack = true;
                    if (left && left !== 'meeting' && !shownPane) {
                        if (goesBack) sidebar.open('meeting');
                        goesBack = false;
                        return;
                    }
                    if (this.meetingPanelOpen) {
                        goesBack = false;
                        window.dispatchEvent(new Event('resize'));
                    }
                    try {
                        if (this.meetingPanelOpen) localStorage.removeItem('meetings.panel');
                        else if (!shownPane && this.preview && this.kind() === 'meeting') localStorage.setItem('meetings.panel', 'closed');
                    } catch { /* no storage */ }
                });
                if (sidebar.hasPane('meeting')) {
                    resizablePanel({
                        handle: document.getElementById('sidebar-resizer'),
                        property: '--sidebar-width',
                        key: 'avatawork:meetings:panel-width',
                        min: 360,
                        free: 640,
                        initial: 460,
                        active: () => sidebar.isOpen('meeting'),
                    });
                }
                this.followMeeting();
            }
        },

        /** @param {File} file */
        selectFile(file) {
            if (!file) {
                this.file = null;
                return;
            }

            let isValid = this.isFileValid(file);
            this.file = isValid ? file : null;
            if (this.file) this.readFileSeconds(this.file);
        },

        /** @param {File} file */
        isFileValid(file) {
            const validTypes = [
                'audio/flac',
                'audio/mp3',
                'audio/mpeg',
                'audio/mpga',
                'audio/mp4',
                'audio/m4a',
                'audio/ogg',
                'audio/wav',
                'audio/webm',
                'video/mp4',
                'video/webm'
            ];

            if (file.size > this.maxBytes) {
                toast.error(__('The file must be :size MB or less.').replace(':size', Math.floor(this.maxBytes / 1048576)));
                return false;
            }

            const fileType = (file.type || '').split(';')[0].toLowerCase();
            if (!validTypes.includes(fileType)) {
                toast.error(__('File must be in a supported audio/video format.'));
                return false;
            }

            return true;
        },

        setCaptureMode(mode) {
            if (this.isRecording) {
                return;
            }

            this.captureMode = mode;
        },

        micUnavailableMessage() {
            if (!window.isSecureContext) {
                return __("Recording requires a secure connection (HTTPS or localhost).");
            }

            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
                return __("This browser doesn’t support audio recording.");
            }

            return null;
        },

        startRecording() {
            const message = this.micUnavailableMessage();
            if (message) {
                toast.error(message);
                return;
            }

            navigator.mediaDevices.getUserMedia({ audio: true })
                .then((stream) => this.beginRecorder(stream))
                .catch(() => toast.error(__('Could not access microphone. Please check your browser permissions.')));
        },

        /** @param {MediaStream} stream */
        beginRecorder(stream) {
            this.audioContext = null;
            this.recordingStream = stream;
            this.captureExtraStreams = [];
            this.launchRecorder(stream);
        },

        startOnlineCapture() {
            const message = this.micUnavailableMessage();
            if (message) {
                toast.error(message);
                return;
            }

            if (!navigator.mediaDevices?.getDisplayMedia) {
                toast.error(__("This browser doesn’t support tab capture (use Chrome or Edge)."));
                return;
            }

            navigator.mediaDevices.getDisplayMedia({ video: true, audio: true })
                .then(async (displayStream) => {
                    if (!displayStream.getAudioTracks().length) {
                        displayStream.getTracks().forEach((track) => track.stop());
                        toast.error(__("No tab audio captured. Check “Share tab audio” in the sharing window."));
                        return;
                    }

                    let micStream = null;
                    try {
                        micStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                    } catch (error) {
                        micStream = null; // Continue with tab audio only.
                    }

                    this.beginMixedRecorder(displayStream, micStream);
                })
                .catch(() => toast.error(__('Capture canceled or denied.')));
        },

        /**
         * @param {MediaStream} displayStream
         * @param {MediaStream|null} micStream
         */
        beginMixedRecorder(displayStream, micStream) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) {
                this.stopStreamTracks(displayStream);
                this.stopStreamTracks(micStream);
                toast.error(__("This browser doesn’t support audio recording."));
                return;
            }

            const context = new AudioContextClass();
            const destination = context.createMediaStreamDestination();
            context.createMediaStreamSource(displayStream).connect(destination);
            if (micStream) {
                context.createMediaStreamSource(micStream).connect(destination);
            }

            // Keep the display video track alive while sharing. Only the
            // mixed audio destination is passed to MediaRecorder, and all
            // display tracks are stopped together during cleanup.

            // Stop the recording if the user ends tab sharing from the browser bar.
            displayStream.getAudioTracks().forEach((track) => {
                track.addEventListener('ended', () => {
                    if (this.isRecording) {
                        this.stopRecording();
                    }
                });
            });

            this.audioContext = context;
            this.recordingStream = destination.stream;
            this.captureExtraStreams = [displayStream, micStream].filter(Boolean);
            this.launchRecorder(destination.stream);
        },

        /** @param {MediaStream} stream */
        launchRecorder(stream) {
            this.audioChunks = [];
            this.captureMarkers = [];
            this.captureNotes = '';
            this.isPaused = false;

            const mimeType = this.supportedRecordingMimeType();
            if (!mimeType) {
                toast.error(__("This browser doesn’t support any compatible recording format."));
                this.cleanupRecording();
                return;
            }

            try {
                // Low-bitrate opus/mp4 keeps long meetings under Whisper's 25MB limit.
                this.mediaRecorder = new MediaRecorder(stream, {
                    mimeType,
                    audioBitsPerSecond: 32000,
                });
            } catch (error) {
                toast.error(__("Couldn’t start audio recording in this browser."));
                this.mediaRecorder = null;
                this.cleanupRecording();
                return;
            }

            this.recordingMimeType = mimeType;

            // Its own copy: one recording no longer wipes another's, in this tab or another (27/10).
            const backupId = embedded ? undefined : newRecordingId();
            this.backupId = backupId;
            this.mediaRecorder.ondataavailable = (event) => {
                if (event.data && event.data.size > 0) {
                    this.audioChunks.push(event.data);
                    if (backupId) saveChunk(backupId, mimeType, event.data);
                }
            };

            this.mediaRecorder.onstop = () => {
                this.finalizeRecording();
                this.cleanupRecording();
            };
            // Periodic chunks keep long recordings recoverable and ensure the
            // final WebM/MP4 container is emitted before tracks are released.
            this.mediaRecorder.start(1000);

            this.isRecording = true;
            this.guardLeaving();
            this.recordingSeconds = 0;
            this.recordingTime = '00:00';
            this.recordingTimer = setInterval(() => this.tickRecording(), 1000);
            this.setupLevelMeter(stream);

            this.liveCaptions = '';
            this.liveInterim = '';
            this.liveWhisperText = '';
            if (this.liveCaptionsEnabled && this.liveSpeechSupported()) {
                this.startSpeechRecognition();
            }
        },

        supportedRecordingMimeType() {
            const candidates = [
                'audio/webm;codecs=opus',
                'audio/webm',
                'audio/mp4;codecs=mp4a.40.2',
                'audio/mp4',
            ];

            if (!window.MediaRecorder?.isTypeSupported) {
                return '';
            }

            return candidates.find((type) => window.MediaRecorder.isTypeSupported(type)) || '';
        },

        recordingExtension(mimeType) {
            return mimeType.includes('mp4') ? 'm4a' : 'webm';
        },

        stopStreamTracks(stream) {
            if (!stream) {
                return;
            }

            stream.getTracks().forEach((track) => track.stop());
        },

        liveSpeechSupported() {
            return Boolean(window.SpeechRecognition || window.webkitSpeechRecognition);
        },

        toggleLiveCaptions() {
            this.liveCaptionsEnabled = !this.liveCaptionsEnabled;

            if (!this.isRecording) {
                return;
            }

            if (this.liveCaptionsEnabled) {
                if (!this.isPaused) {
                    this.startSpeechRecognition();
                }
            } else {
                this.stopSpeechRecognition();
            }
        },

        startSpeechRecognition() {
            const SpeechRecognitionClass = window.SpeechRecognition || window.webkitSpeechRecognition;
            if (!SpeechRecognitionClass) return;
            if (this.recognition || this._srTimer) return;

            this._srErrors = 0;

            const launch = () => {
                this._srTimer = null;
                if (!this.isRecording || !this.liveCaptionsEnabled || this.isPaused || this.recognition) return;

                let rec;
                try {
                    rec = new SpeechRecognitionClass();
                } catch (e) {
                    return;
                }

                rec.continuous = true;
                rec.interimResults = true;
                rec.maxAlternatives = 1;
                rec.lang = document.documentElement.lang || 'fr-FR';

                rec.onresult = (event) => {
                    this._srErrors = 0;
                    let interim = '';
                    for (let i = event.resultIndex; i < event.results.length; i++) {
                        const r = event.results[i];
                        if (r.isFinal) {
                            this.liveCaptions += r[0].transcript;
                        } else {
                            interim += r[0].transcript;
                        }
                    }
                    this.liveInterim = interim;
                };

                rec.onerror = (event) => {
                    if (event.error === 'not-allowed' || event.error === 'service-not-allowed') {
                        this.liveCaptionsEnabled = false;
                        this.stopSpeechRecognition();
                        return;
                    }
                    // no-speech / network / aborted — let onend restart with backoff
                    this._srErrors = (this._srErrors || 0) + 1;
                };

                rec.onend = () => {
                    this.liveInterim = '';
                    if (this.recognition === rec) {
                        this.recognition = null;
                    }
                    if (!this.isRecording || !this.liveCaptionsEnabled || this.isPaused) return;
                    // Backoff: 50ms base, +150ms per consecutive error, max 1.5s
                    const delay = Math.min(50 + (this._srErrors || 0) * 150, 1500);
                    this._srTimer = setTimeout(launch, delay);
                };

                this.recognition = rec;
                try {
                    rec.start();
                } catch (e) {
                    this.recognition = null;
                    this._srTimer = setTimeout(launch, 300);
                }
            };

            launch();
        },

        stopSpeechRecognition() {
            clearTimeout(this._srTimer);
            this._srTimer = null;
            this._srErrors = 0;

            if (this.recognition) {
                this.recognition.onend = null;
                this.recognition.onerror = null;
                try {
                    this.recognition.stop();
                } catch (e) { }
                this.recognition = null;
            }

            this.liveInterim = '';
        },

        tickRecording() {
            if (this.isPaused) {
                return;
            }

            this.recordingSeconds++;
            const minutes = Math.floor(this.recordingSeconds / 60);
            const seconds = this.recordingSeconds % 60;
            this.recordingTime = `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;

            // 1 h 30 at 32 kb/s is about 21 MB: under the provider's 25 MB even without ffmpeg (t05).
            if (this.recordingSeconds >= 5400) {
                toast.show(__('Recording stopped at the 1 h 30 limit.'), 'ti ti-microphone');
                this.stopRecording();
            }
        },

        /** @param {MediaStream} stream */
        setupLevelMeter(stream) {
            if (!this.audioContext) {
                const AudioContextClass = window.AudioContext || window.webkitAudioContext;
                if (!AudioContextClass) {
                    return;
                }

                this.audioContext = new AudioContextClass();
            }

            if (this.audioContext.state === 'suspended') {
                this.audioContext.resume();
            }

            const source = this.audioContext.createMediaStreamSource(stream);
            this.analyser = this.audioContext.createAnalyser();
            this.analyser.fftSize = 32;
            source.connect(this.analyser);

            const data = new Uint8Array(this.analyser.frequencyBinCount);
            const loop = () => {
                if (!this.isRecording || !this.analyser) {
                    return;
                }

                this.analyser.getByteFrequencyData(data);
                const average = data.slice(0, 10).reduce((a, b) => a + b, 0) / 10;
                this.recordingLevel = this.isPaused ? 0 : Math.min(1, average / 180);
                this.animationFrame = requestAnimationFrame(loop);
            };

            loop();
        },

        pauseRecording() {
            if (this.mediaRecorder?.state === 'recording') {
                this.mediaRecorder.pause();
                this.isPaused = true;
                this.stopSpeechRecognition();
            }
        },

        resumeRecording() {
            if (this.mediaRecorder?.state === 'paused') {
                this.mediaRecorder.resume();
                this.isPaused = false;
                if (this.liveCaptionsEnabled && this.liveSpeechSupported()) {
                    this.startSpeechRecognition();
                }
            }
        },

        stopRecording() {
            if (this.mediaRecorder && this.mediaRecorder.state !== 'inactive') {
                this.mediaRecorder.stop();
                return;
            }

            this.cleanupRecording();
        },

        cleanupRecording() {
            this.stopSpeechRecognition();
            this.isRecording = false;
            this.guardLeaving();
            this.isPaused = false;
            this.recordingLevel = 0;

            clearInterval(this.recordingTimer);
            this.recordingTimer = null;

            if (this.animationFrame) {
                cancelAnimationFrame(this.animationFrame);
                this.animationFrame = null;
            }

            if (this.recordingStream) {
                this.stopStreamTracks(this.recordingStream);
                this.recordingStream = null;
            }

            if (this.captureExtraStreams.length) {
                this.captureExtraStreams.forEach((stream) => this.stopStreamTracks(stream));
                this.captureExtraStreams = [];
            }

            if (this.audioContext) {
                this.audioContext.close().catch(() => {});
                this.audioContext = null;
                this.analyser = null;
            }
        },

        finalizeRecording() {
            if (!this.audioChunks.length) {
                return;
            }

            const mimeType = this.recordingMimeType || 'audio/webm';
            const blob = new Blob(this.audioChunks, { type: mimeType });
            const extension = this.recordingExtension(mimeType);
            const file = new File([blob], `enregistrement-${Date.now()}.${extension}`, {
                type: mimeType.split(';')[0],
            });

            this.audioChunks = [];
            this.selectFile(file);

            // Inject the recorded file into the native file input so x-form's
            // checkValidity() sees a non-empty input and enables the submit button.
            try {
                const dt = new DataTransfer();
                dt.items.add(file);
                if (this.$refs?.file) {
                    this.$refs.file.files = dt.files;
                }
            } catch (e) { /* DataTransfer not supported */ }
        },

        discardRecordedFile() {
            this.file = null;
            this.resetCaptureDraft();

            if (this.$refs?.file) {
                this.$refs.file.value = null;
            }
        },

        resetCaptureDraft() {
            this.captureMarkers = [];
            this.captureNotes = '';
            this.liveCaptions = '';
            this.liveInterim = '';
            this.liveWhisperText = '';
        },

        transcriptionNotes(transcription) {
            const notes = transcription?.meta?.notes;
            return typeof notes === 'string' ? notes : '';
        },

        transcriptionMarkers(transcription) {
            const raw = transcription?.meta?.markers;

            if (Array.isArray(raw)) {
                return raw;
            }

            if (typeof raw === 'string' && raw) {
                try {
                    return JSON.parse(raw);
                } catch (error) {
                    return [];
                }
            }

            return [];
        },

        markerMeta(type) {
            const map = {
                decision: { icon: 'ti-flag-3', label: __('Decision') },
                action: { icon: 'ti-list-check', label: __('Action') },
                important: { icon: 'ti-star', label: __('Important') },
            };

            return map[type] || { icon: 'ti-bookmark', label: type };
        },

        addMarker(type) {
            if (!this.isRecording || this.isPaused) {
                return;
            }

            this.captureMarkers.push({
                id: `${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
                t: this.recordingSeconds,
                type,
            });
        },

        removeMarker(id) {
            this.captureMarkers = this.captureMarkers.filter((marker) => marker.id !== id);
        },

        // Text of the transcript segment covering a given second (for marker context).
        segmentTextAt(time) {
            const segments = this.preview?.content?.segments || [];
            if (!segments.length) {
                return '';
            }

            const inside = segments.find((segment) => time >= segment.start && time <= segment.end);
            if (inside) {
                return inside.text.trim();
            }

            const nearest = segments.reduce((best, segment) => (
                Math.abs(segment.start - time) < Math.abs((best?.start ?? Infinity) - time) ? segment : best
            ), null);

            return nearest?.text?.trim() || '';
        },

        /** @param {HTMLFormElement} [el] */
        async submit(el) {
            if (this.isProcessing || !this.file) {
                return;
            }

            this.isProcessing = true;
            this.guardLeaving();

            try {
                const formData = new FormData();
                formData.append('file', this.file, this.file.name || 'capture.webm');

                const response = await api.post('/ai/transcriptions', formData);
                let transcription = await response.json();
                // Received by the server: the copy kept in this browser is no longer needed.
                if (this.backupId !== undefined) clearBackup(this.backupId);
                this.backupId = undefined;
                let captureMetaSaved = true;
                // An online meeting is a meeting; the microphone records what was chosen; an import is guessed (29/10).
                const kind = this.captureMode === 'online' ? 'meeting'
                    : (this.captureMode === 'mic' ? this.micKind : recordingKind(transcription));

                if (this.captureMarkers.length || this.captureNotes.trim() || typeof this.onGenerated !== 'function') {
                    const meta = {
                        kind,
                        notes: this.captureNotes,
                        markers: JSON.stringify(this.captureMarkers),
                    };

                    transcription.meta = { ...(transcription.meta || {}), ...meta };

                    try {
                        const metaResponse = await api.post(
                            `/library/transcriptions/${transcription.id}`,
                            { meta },
                            { errorHandler: false }
                        );
                        const saved = await metaResponse.json();
                        if (saved?.id) {
                            transcription = saved;
                        }
                    } catch (error) {
                        captureMetaSaved = false;
                        toast.show(
                            __('The transcription was created, but the notes and markers couldn’t be saved. They remain visible in this session.'),
                            'ti ti-alert-square-rounded'
                        );
                    }
                }

                // A page hosting the capture (a document, e09) takes the transcription where it was asked for.
                if (typeof this.onGenerated === 'function') {
                    this.onGenerated(transcription);
                } else {
                    this.$store.recents.add(transcription);
                    this.select(transcription);
                    // A meeting's report is written as soon as it is transcribed (decision 1, 29/10).
                    if (kind === 'meeting' && !transcription.is_temporary) this.writeReport();
                }

                if (el?.reset) {
                    el.reset();
                }
                this.file = null;
                this.captureMode = 'upload';

                if (captureMetaSaved) {
                    this.resetCaptureDraft();
                }
            } catch (error) {
                // The API client already shows the backend error toast; keep the
                // selected file and capture draft so the user can retry.
            } finally {
                this.isProcessing = false;
                this.guardLeaving();
            }
        },

        save(transcription) {
            api.post(`/library/transcriptions/${transcription.id}`, {
                title: transcription.title,
            });
        },

        openInEditor(transcription) {
            if (!transcription?.id || this.isOpeningEditor) {
                return;
            }

            this.isOpeningEditor = true;

            api.post('/editor/documents/from-transcription', {
                transcription_id: transcription.id,
            }, { errorHandler: false })
                .then((response) => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                        return;
                    }

                    toast.error(__('Unable to open transcription in editor.'));
                })
                .catch(() => {
                    toast.error(__('Unable to open transcription in editor.'));
                })
                .finally(() => {
                    this.isOpeningEditor = false;
                });
        },

        runTranscriptionAction(transcription, action) {
            if (!transcription?.id || this.activeTranscriptionAction) {
                return;
            }

            this.activeTranscriptionAction = action;

            api.post(`/library/transcriptions/${transcription.id}/actions`, {
                action,
            }, { errorHandler: false })
                .then((response) => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                        return;
                    }

                    toast.error(__('Unable to create transcript workspace document.'));
                })
                .catch(() => {
                    toast.error(__('Unable to create transcript workspace document.'));
                })
                .finally(() => {
                    this.activeTranscriptionAction = null;
                });
        },

        openWorkFolderLink(transcription) {
            if (!transcription?.id) {
                return;
            }

            this.workFolderLink = {
                folder_id: '',
                title: transcription.title || __('Untitled resource'),
            };
            this.fetchWorkFolders();
            window.modal.open('link-work-folder-modal');
        },

        openWorkFolderMemoryModal(transcription) {
            if (!transcription?.id) {
                return;
            }

            this.workFolderMemory = {
                folder_id: '',
                title: __('Summary - :title').replace(':title', transcription.title || __('Transcription')),
            };
            this.fetchWorkFolders();
            window.modal.open('save-work-folder-memory-modal');
        },

        fetchWorkFolders() {
            if (this.workFoldersLoaded || this.isLoadingWorkFolders) {
                return;
            }

            this.isLoadingWorkFolders = true;

            api.get('/work-folders', { limit: 100, sort: 'name:asc', status: 'active' })
                .then((response) => {
                    this.workFolders = response.data.data || [];
                    this.workFoldersLoaded = true;
                })
                .finally(() => {
                    this.isLoadingWorkFolders = false;
                });
        },

        linkWorkFolder(transcription) {
            if (
                this.isLinkingWorkFolder
                || !transcription?.id
                || !this.workFolderLink.folder_id
                || !this.workFolderLink.title
            ) {
                return;
            }

            this.isLinkingWorkFolder = true;

            api.post(`/work-folders/${this.workFolderLink.folder_id}/links`, {
                type: 'library_item',
                resource_id: transcription.id,
                title: this.workFolderLink.title,
            })
                .then(() => {
                    window.modal.close();
                    toast.success(__('Item linked to the folder.'));
                })
                .finally(() => {
                    this.isLinkingWorkFolder = false;
                });
        },

        saveWorkFolderMemory(transcription) {
            if (
                this.isSavingWorkFolderMemory
                || !transcription?.id
                || !this.workFolderMemory.folder_id
                || !this.workFolderMemory.title
            ) {
                return;
            }

            this.isSavingWorkFolderMemory = true;

            api.post(`/library/transcriptions/${transcription.id}/work-folder-memory`, {
                work_folder_id: this.workFolderMemory.folder_id,
                title: this.workFolderMemory.title,
            }, { errorHandler: false })
                .then(() => {
                    window.modal.close();
                    toast.success(__('Summary saved to the folder’s memory.'));
                })
                .catch(() => {
                    toast.error(__('Couldn’t save the summary to the folder’s memory.'));
                })
                .finally(() => {
                    this.isSavingWorkFolderMemory = false;
                });
        },

        select(transcription) {
            this.preview = transcription;

            let url = new URL(window.location.href);
            url.pathname = '/app/transcriber/' + transcription.id;
            window.history.pushState({}, '', url);
        },

        remove(transcription) {
            this.isDeleting = true;

            api.delete(`/library/transcriptions/${transcription.id}`)
                .then(() => {
                    this.preview = null;
                    window.modal.close();

                    toast.show(__('Transcription deleted.'), 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/transcriber/';
                    window.history.pushState({}, '', url);

                    this.$store.recents.remove(transcription.id);
                })
                .catch(error => this.isDeleting = false);
        },

        getReadableDuration(duration) {
            let date = new Date(0);
            date.setSeconds(duration);

            if (duration > 3600) {
                return date.toISOString().substring(11, 19)
            }

            return date.toISOString().substring(14, 19)
        },

        download(transcription, format) {
            const output = buildTranscriptionExport(transcription, format);
            const blob = new Blob(
                [output.content],
                { type: `${output.mimeType};charset=utf-8` },
            );
            const url = URL.createObjectURL(blob);

            this.downloadFromUrl(
                url,
                transcription.title || __('Transcription'),
                output.extension,
            );
            window.setTimeout(() => URL.revokeObjectURL(url), 0);
        },

        downloadFromUrl(url, filename, ext) {
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = `${filename}.${ext}`;

            document.body.appendChild(anchor);
            anchor.click();

            // Clean up
            document.body.removeChild(anchor);
        }
    }));
}
