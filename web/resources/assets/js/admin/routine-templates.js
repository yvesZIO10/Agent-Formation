'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { toast } from '../base/toast.js';
import { __ } from '../base/translate.js';
import { monthDayOptions, monthlyLabel } from '../app/monthly-label.js';

const blank = () => ({
    id: null, name: '', description: '', task: '', agent_id: '', icon: 'clock',
    every: 'weekdays', time: '09:00', weekday: 1, month_day: 1, connectors: [], notify_only_when: false,
});

/** Les modèles de routine : l'onglet « Modèles » de la page Routines, préparé par l'admin. */
export function routineTemplatesView() {
    Alpine.data('routineTemplates', () => ({
        state: 'initial', items: [], icons: [], agents: [], connectors: [], form: blank(), saving: false,

        async init() {
            await Promise.all([this.load(), this.loadCatalogue()]);
        },

        async load() {
            try {
                const data = (await api.get('/routine-templates')).data;
                this.items = data.data || []; this.icons = data.icons || []; this.connectors = data.connectors || [];
                this.state = this.items.length ? 'list' : 'empty';
            } catch { this.state = 'empty'; toast.error(__('Templates can’t be loaded.')); }
        },

        async loadCatalogue() {
            try {
                const agents = await api.get('/agents');
                // Seuls les Agents actifs et automatisables : les autres ne tournent pas en routine,
                // et leurs modèles sont masqués aux utilisateurs. Même règle qu'AgentDefinitions::automation().
                const automatable = (agent) => agent.automation ? agent.automation.enabled === true : (agent.modes || []).includes('bypass');
                this.agents = (agents.data.data || []).filter((agent) => agent.status && automatable(agent))
                    .map((agent) => ({ id: agent.id, name: agent.name || agent.definition?.name || agent.id }));
            } catch { this.agents = []; }
        },

        open(template = null) {
            this.form = template ? {
                ...blank(), ...template, agent_id: template.agent_id || '', every: template.schedule?.every || 'weekdays',
                time: template.schedule?.time || '09:00', weekday: template.schedule?.weekday || 1, month_day: template.schedule?.month_day ?? 1, connectors: [...(template.connectors || [])],
            } : blank();
            window.modal?.open('routine-template-modal');
        },

        agentName(id) {
            if (!id) return __('Chosen by the person');
            return this.agents.find((agent) => agent.id === id)?.name || __('Agent can’t run on its own: template hidden from users');
        },

        monthDayOptions() {
            return monthDayOptions();
        },

        scheduleLabel(template) {
            const s = template.schedule || {};
            if (s.every === 'month' || s.every === 'quarter') return monthlyLabel(s.every, s.month_day, s.time);
            return { hour: __('Hourly'), day: __('Every day'), weekdays: __('Weekdays'), week: __('Every week'), none: __('Unscheduled') }[s.every]
                + (s.time && s.every !== 'none' ? ' · ' + s.time : '');
        },

        async save() {
            const f = this.form;
            if (!f.name.trim() || !f.task.trim()) { toast.error(__('Give the template a name and instructions.')); return; }
            this.saving = true;
            try {
                const saved = (await api.post(f.id ? `/routine-templates/${f.id}` : '/routine-templates', {
                    name: f.name, description: f.description, task: f.task, agent_id: f.agent_id || null, icon: f.icon,
                    schedule: { every: f.every, time: f.time, weekday: Number(f.weekday), month_day: Number(f.month_day) }, connectors: f.connectors, notify_only_when: f.notify_only_when,
                }, { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
                toast.success(f.id ? __('Template updated.') : __('Template created.'));
                window.modal?.close();
                // Le modèle enregistré s'affiche tout de suite ; la liste se relit ensuite
                // (elle restait vide quelques secondes après une création, 24/09).
                if (saved?.id) {
                    this.items = [saved, ...this.items.filter((item) => item.id !== saved.id)];
                    this.state = 'list';
                }
                this.load();
            } catch { toast.error(__('The template couldn’t be saved.')); }
            finally { this.saving = false; }
        },

        async archive(template) {
            try { await api.post(`/routine-templates/${template.id}/archive`, {}); toast.success(__('Template removed.')); await this.load(); }
            catch { toast.error(__('The template couldn’t be removed.')); }
        },
    }));
}
