import api from './api.js';
import { friendlyError } from './missions.js';
import { __ } from '../base/translate';

/**
 * Les livrables restreints que le propriétaire de l'espace doit examiner.
 *
 * Le serveur décide qui peut ouvrir cette liste : elle revient vide pour
 * quelqu'un d'autre, et l'encart reste alors fermé. Rien n'est tranché ici —
 * un avis part à la plateforme, qui décide ensuite.
 *
 * Rendu par `x-data="missionPrivacyReviews()"` : la fonction rend l'objet
 * Alpine lui-même (elle l'enregistrait auparavant sans le rendre, d'où
 * « load is not defined » sur /app/workspace).
 */
export function missionPrivacyReviews() {
    return {
        documents: [], replacements: [], choice: 'keep', replacement: '', reason: '',
        busy: false, pendingKeys: {},

        async load() {
            try {
                const result = (await api.get('/missions/privacy')).data;
                this.documents = result.data;
                this.replacements = result.replacements;
            } catch {
                // Rien à examiner dans cet espace, ou ce lecteur n'en a pas le
                // droit : dans les deux cas l'encart ne s'affiche pas.
                this.documents = [];
            }
        },

        async submitOpinion(document) {
            if (this.busy) {
                return;
            }

            const replacement = this.replacements.find(d => d.document_id === this.replacement);
            const body = {
                document_id: document.document_id,
                fingerprint: document.fingerprint,
                decision: this.choice,
                reason: this.reason,
                replacement_id: replacement?.document_id,
                replacement_fingerprint: replacement?.fingerprint,
            };

            // Une réponse perdue ne doit pas déposer un second avis : le même
            // geste garde sa clé tant qu'il n'a pas abouti.
            const gesture = JSON.stringify(body);
            const key = this.pendingKeys[gesture] ||= crypto.randomUUID();

            this.busy = true;
                try {
                await api.post('/missions/privacy', body, { headers: { 'Idempotency-Key': key } });
                delete this.pendingKeys[gesture];
                this.reason = '';
                window.toast?.success(__('Your opinion is awaiting the platform’s Privacy approval.'));
                await this.load();
            } catch (e) {
                window.toast?.error(friendlyError(e));
            } finally {
                this.busy = false;
            }
        },
    };
}
