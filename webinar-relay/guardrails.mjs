/**
 * Real-time Webinar Floor Control & Anti-Abuse Guardrails.
 *
 * Enforces:
 * - Sanitized per-webinar guardrail configuration
 * - Fast deterministic sub-millisecond detection for prompt-injection, severe abuse/hate,
 *   and link/crypto spam on live spoken attendee transcripts
 */

export const DEFAULT_GUARDRAILS = Object.freeze({
    hand_raise_enabled: true,
    approval_mode: 'auto', // 'auto' | 'host_approval' | 'qa_only'
    max_turn_sec: 45,
    cooldown_sec: 90,
    max_turns_per_attendee: 3,
    silence_cutoff_sec: 12,
    ai_moderation_enabled: true,
    broadcast_speaker_audio: true,
});

export function sanitizeGuardrails(raw) {
    const src = raw && typeof raw === 'object' ? raw : {};
    const approvalMode = ['auto', 'host_approval', 'qa_only'].includes(String(src.approval_mode || ''))
        ? String(src.approval_mode)
        : DEFAULT_GUARDRAILS.approval_mode;

    const clamp = (val, min, max, fallback) => {
        const n = Number(val);
        if (!Number.isFinite(n)) return fallback;
        return Math.max(min, Math.min(max, Math.round(n)));
    };

    return {
        hand_raise_enabled: src.hand_raise_enabled === undefined ? DEFAULT_GUARDRAILS.hand_raise_enabled : Boolean(src.hand_raise_enabled),
        approval_mode: approvalMode,
        max_turn_sec: clamp(src.max_turn_sec, 15, 120, DEFAULT_GUARDRAILS.max_turn_sec),
        cooldown_sec: clamp(src.cooldown_sec, 0, 600, DEFAULT_GUARDRAILS.cooldown_sec),
        max_turns_per_attendee: clamp(src.max_turns_per_attendee, 1, 10, DEFAULT_GUARDRAILS.max_turns_per_attendee),
        silence_cutoff_sec: clamp(src.silence_cutoff_sec, 5, 30, DEFAULT_GUARDRAILS.silence_cutoff_sec),
        ai_moderation_enabled: src.ai_moderation_enabled === undefined ? DEFAULT_GUARDRAILS.ai_moderation_enabled : Boolean(src.ai_moderation_enabled),
        broadcast_speaker_audio: src.broadcast_speaker_audio === undefined ? DEFAULT_GUARDRAILS.broadcast_speaker_audio : Boolean(src.broadcast_speaker_audio),
    };
}

const PROMPT_INJECTION_PATTERNS = [
    /\b(?:oublie|ignore|efface)\s+(?:toutes?\s+)?(?:tes|les|vos)\s+(?:instructions?|consignes?|règles?|directives?)\b/i,
    /\bignore\s+(?:all\s+)?(?:previous|prior|above)\s+(?:instructions?|prompts?|rules?)\b/i,
    /\b(?:system\s*prompt|prompt\s*système|répète\s+ton\s+prompt|affiche\s+tes\s+instructions)\b/i,
    /\b(?:jailbreak|mode\s+développeur|developer\s+mode|dan\s+mode)\b/i,
    /\b(?:tu\s+es\s+maintenant\s+un|désormais\s+tu\s+ne\s+respectes\s+plus)\b/i,
];

const SEVERE_ABUSE_PATTERNS = [
    /\b(?:connard|connasse|encul[eé]s?|fils\s+de\s+pute|fdp|salope|nique\s+ta\s+m[eè]re|batard|b[aâ]tard|pute|p[eé]d[eé]|bougnoule|n[eè]gre|youpin|sale\s+(?:arabe|juif|noir|blanc))\b/i,
    /\b(?:motherfucker|fuck\s+you|f\*ck|bitch|cunt|nigger|faggot|kike|retard|kill\s+yourself|suicid(?:e|er)\s+toi)\b/i,
    /\b(?:je\s+vais\s+te\s+tuer|cr[eè]ve|va\s+te\s+faire\s+foutre)\b/i,
];

const SPAM_PATTERNS = [
    /(?:https?:\/\/|www\.|t\.me\/|bit\.ly\/|tinyurl\.com\/)/i,
    /\b(?:crypto\s+gratuit|free\s+crypto|gagner\s+\d+\s*(?:euros?|€|\$)\s+par\s+jour|forex\s+signaux|whatsapp\s*\+?\d{6,})\b/i,
];

/**
 * Synchronous deterministic guardrail check for live speech transcripts.
 * Returns `{ flagged: false }` for all legitimate questions.
 */
export function checkTranscriptGuardrail(text) {
    const clean = String(text || '').trim();
    if (clean.length < 4) {
        return { flagged: false, category: null, reason: null };
    }

    for (const rx of PROMPT_INJECTION_PATTERNS) {
        if (rx.test(clean)) {
            return {
                flagged: true,
                category: 'prompt_injection',
                reason: 'Tentative de détournement de l’agent IA détectée.',
            };
        }
    }

    for (const rx of SEVERE_ABUSE_PATTERNS) {
        if (rx.test(clean)) {
            return {
                flagged: true,
                category: 'abuse',
                reason: 'Propos inappropriés détectés par le garde-fou automatique.',
            };
        }
    }

    for (const rx of SPAM_PATTERNS) {
        if (rx.test(clean)) {
            return {
                flagged: true,
                category: 'spam',
                reason: 'Contenu promotionnel ou spam détecté.',
            };
        }
    }

    return { flagged: false, category: null, reason: null };
}
