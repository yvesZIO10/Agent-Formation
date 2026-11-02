/** A mission link identifies an agent thread, independently of its title or model. */
export function isAgentConversation(item) {
    const agent = item?.meta?.agent;
    return typeof agent?.assistant_id === 'string' && agent.assistant_id.trim() !== '';
}
