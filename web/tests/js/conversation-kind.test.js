import { describe, it, expect } from 'vitest';
import { isAgentConversation } from '../../resources/assets/js/app/conversation-kind';

describe('conversation identity', () => {
    it('identifies mission conversations even after the mission finishes', () => {
        expect(isAgentConversation({ meta: { agent: { assistant_id: 'assistant-1', mission_id: 'mission-1' } } })).toBe(true);
    });
    it.each([null, {}, { meta: {} }, { meta: { agent: {} } },
        { meta: { agent: { assistant_id: '' } } }, { meta: { agent: { assistant_id: ' ' } } },
        { title: 'Agent', assistant: { name: 'AW - Chat' } },
        { meta: { work_folder_id: 'folder' } }])('does not infer an agent from chat titles, assistants or work folders: %j', item => {
        expect(isAgentConversation(item)).toBe(false);
    });
});
