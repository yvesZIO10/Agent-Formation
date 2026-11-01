import { __ } from '../base/translate';

const defaults = {
    claudeAgents: () => ({ type: 'specialist', model: '', instructions: '', tools: [], skills: [] }),
    claudeSkills: () => ({ type: 'custom', skill_id: '', version: '' }),
    claudeMemories: () => ({ id: '', access: 'read_only' }),
};
export function claudeProfileControls() {
    return {
        claudeFormError: '',
        providerModelChoices() { return (this.report.model_choices || []).filter(m => (m.provider || 'openai_agents') === this.profileForm.provider); },
        claudeRows(field) { try { const rows = JSON.parse(this.profileForm[field] || '[]'); return Array.isArray(rows) ? rows : []; } catch { return []; } },
        claudeWrite(field, change) {
            try {
                const rows = JSON.parse(this.profileForm[field] || '[]');
                if (!Array.isArray(rows) || !defaults[field]) throw new Error();
                change(rows); this.profileForm[field] = JSON.stringify(rows); this.claudeFormError = ''; this.scheduleFingerprint();
            } catch { this.claudeFormError = __('This list can’t be edited. Check its definition in the technical profile.'); }
        },
        claudeAdd(field) { this.claudeWrite(field, rows => rows.push(defaults[field]())); },
        claudeRemove(field, index) { this.claudeWrite(field, rows => rows.splice(index, 1)); },
        claudeSet(field, index, key, value) {
            this.claudeWrite(field, rows => {
                if (field === 'claudeAgents' && key === 'type') {
                    rows[index] = value === 'self' ? { type: 'self' } : value === 'advisor' ? { type: 'advisor', model: rows[index].model || '' } : { ...defaults.claudeAgents(), model: rows[index].model || '' };
                } else rows[index][key] = value;
            });
        },
        claudeList(value) { return [...new Set(value.split(',').map(v => v.trim()).filter(Boolean))]; },
    };
}
