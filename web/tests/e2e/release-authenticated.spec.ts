import { randomUUID } from 'node:crypto';

import {
  expect,
  test,
  type APIRequestContext,
  type APIResponse,
} from '@playwright/test';

const providerBaseUrl = process.env.AVATAWORK_E2E_PROVIDER_BASE_URL;
if (!providerBaseUrl) {
  throw new Error('The deterministic provider URL is required.');
}

test.describe.serial('release-authenticated', () => {
  test('covers Chat and a workspace-scoped Brainstorm conversation', async ({
    request,
  }) => {
    const page = await request.get('/app/chat');
    expect(page.status()).toBe(200);
    expect(await page.text()).toContain(
      'data-testid="chat-compose-input"',
    );

    const conversationResponse = await mutate(
      request,
      'POST',
      '/api/ai/conversations',
      {},
    );
    expect(conversationResponse.status()).toBe(200);
    const conversation = await conversationResponse.json();
    expect(conversation.id).toBeTruthy();

    const brainstormResponse = await mutate(
      request,
      'POST',
      '/api/ai/conversations/brainstorm',
      {
        module: 'chat',
        context_id: conversation.id,
      },
    );
    expect(brainstormResponse.status()).toBe(201);
    const brainstorm = await brainstormResponse.json();
    expect(brainstorm.id).toBeTruthy();
    expect(brainstorm.id).not.toBe(conversation.id);

    const reopenedResponse = await mutate(
      request,
      'POST',
      '/api/ai/conversations/brainstorm',
      {
        module: 'chat',
        context_id: conversation.id,
      },
    );
    expect(reopenedResponse.status()).toBe(200);
    expect((await reopenedResponse.json()).id).toBe(brainstorm.id);

    const unknownResponse = await mutate(
      request,
      'POST',
      '/api/ai/conversations/brainstorm',
      {
        module: 'chat',
        context_id: randomUUID(),
      },
    );
    expect(unknownResponse.status()).toBe(400);
    const unknown = await unknownResponse.json();
    expect(unknown.message).toBe('Unknown source conversation');

    const messageResponse = await mutate(
      request,
      'POST',
      `/api/ai/conversations/${conversation.id}/messages`,
      {
        model: 'openrouter/perplexity/sonar',
        content: 'Run the authenticated release generation.',
      },
      {
        'Idempotency-Key': randomUUID(),
      },
    );
    expect(messageResponse.status()).toBe(200);
    expect(messageResponse.headers()['content-type']).toContain(
      'text/event-stream',
    );
    expect(await messageResponse.text()).toContain(
      'Release E2E assistant response.',
    );
  });

  test('creates and reads two independent Work Folders', async ({
    request,
  }) => {
    const first = await createWorkFolder(request, 'Release Alpha');
    const second = await createWorkFolder(request, 'Release Beta');
    expect(first.id).not.toBe(second.id);

    for (const folder of [first, second]) {
      const response = await request.get(`/api/work-folders/${folder.id}`);
      expect(response.status()).toBe(200);
      const current = await response.json();
      expect(current.id).toBe(folder.id);
      expect(current.name).toBe(folder.name);
    }
  });

  test('previews Web content through the deterministic provider', async ({
    request,
  }) => {
    const folder = await createWorkFolder(request, 'Release Web');
    const before = await providerStats();
    const preview = await mutate(
      request,
      'POST',
      `/api/work-folders/${folder.id}/web-import/preview`,
      {
        url: 'https://example.com/release-positive-preview',
        limit: 1,
      },
    );

    expect(preview.status()).toBe(200);
    const payload = await preview.json();
    expect(payload.links).toHaveLength(1);
    expect(payload.credits_used).toBeGreaterThanOrEqual(1);
    const after = await providerStats();
    expect(after.total).toBe(before.total + 1);
  });

  test('persists a memory without requiring an embedding provider', async ({
    request,
  }) => {
    const content = `Release memory ${randomUUID()}`;
    const create = await mutate(
      request,
      'POST',
      '/api/library/memories',
      { content },
    );
    expect(create.status()).toBe(201);
    const memory = await create.json();
    expect(memory.id).toBeTruthy();
    expect(memory.content).toBe(content);

    const quota = await request.get('/api/library/memories/quota');
    expect(quota.status()).toBe(200);
    const quotaPayload = await quota.json();
    expect(quotaPayload.used).toBeGreaterThanOrEqual(1);
  });

  test('runs a Watch once and blocks the next run at the monthly cap', async ({
    request,
  }) => {
    const folder = await createWorkFolder(request, 'Release Watch');
    const create = await mutate(
      request,
      'POST',
      `/api/work-folders/${folder.id}/watches`,
      {
        name: 'Quota Watch',
        mode: 'url',
        urls: ['https://example.com/release-watch'],
        frequency_minutes: 1440,
        timezone: 'UTC',
      },
    );
    expect(create.status()).toBe(201);
    const watch = await create.json();
    expect(watch.id).toBeTruthy();

    const admitted = await mutate(
      request,
      'POST',
      `/api/watches/${watch.id}/run`,
      {},
      {
        'Idempotency-Key': `release-watch-${randomUUID()}`,
      },
    );
    expect(admitted.status()).toBe(202);
    const admittedRun = await admitted.json();
    expect(admittedRun.status).toBe('succeeded');
    expect(admittedRun.usage.provider_credits).toBe(1);

    const blocked = await mutate(
      request,
      'POST',
      `/api/watches/${watch.id}/run`,
      {},
      {
        'Idempotency-Key': `release-watch-${randomUUID()}`,
      },
    );
    expect(blocked.status()).toBe(429);
    const error = await blocked.json();
    expect(error.code).toBe('monthly_provider_credit_cap');
    expect(error.required).toBeGreaterThan(0);
    expect(error.remaining).toBe(4);
    expect(error.required).toBeGreaterThan(error.remaining);
    expect(Date.parse(error.resets_at)).not.toBeNaN();
  });

  test('rejects an unaffordable Web preview before provider egress', async ({
    request,
  }) => {
    const folder = await createWorkFolder(request, 'Release Credits');
    const before = await providerStats();
    const preview = await mutate(
      request,
      'POST',
      `/api/work-folders/${folder.id}/web-import/preview`,
      {
        url: 'https://example.com/release-credit-check',
        limit: 25,
      },
    );
    expect(preview.status()).toBe(403);
    expect((await preview.json()).code).toBe('insufficient_credits');
    const after = await providerStats();
    expect(after.total).toBe(before.total);
  });
});

async function createWorkFolder(
  request: APIRequestContext,
  prefix: string,
) {
  const response = await mutate(
    request,
    'POST',
    '/api/work-folders',
    {
      name: `${prefix} ${randomUUID()}`,
      type: 'project',
      summary: 'release-authenticated E2E',
    },
  );
  expect(response.status()).toBe(201);
  return response.json();
}

async function mutate(
  request: APIRequestContext,
  method: 'DELETE' | 'PATCH' | 'POST' | 'PUT',
  path: string,
  data?: unknown,
  extraHeaders: Record<string, string> = {},
): Promise<APIResponse> {
  const state = await request.storageState();
  const csrf = state.cookies.find(({ name }) => name === 'csrf')?.value;
  if (!csrf) {
    throw new Error('Authenticated request context has no CSRF cookie.');
  }

  return request.fetch(path, {
    method,
    data,
    headers: {
      Origin: process.env.AVATAWORK_E2E_BASE_URL ?? '',
      'X-CSRF-Token': decodeURIComponent(csrf),
      ...extraHeaders,
    },
  });
}

async function providerStats() {
  const response = await fetch(`${providerBaseUrl}/__stats`, {
    headers: { Accept: 'application/json' },
    redirect: 'error',
    signal: AbortSignal.timeout(10_000),
  });
  expect(response.status).toBe(200);
  return response.json();
}
