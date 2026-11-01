import { expect, test, type Page } from '@playwright/test';

const baseUrl = process.env.AVATAWORK_E2E_BASE_URL ?? 'http://avatawork.localhost';
const liveAi = process.env.AVATAWORK_E2E_LIVE === '1';
const authJwt = process.env.AVATAWORK_E2E_JWT;
const authCookieName = process.env.AVATAWORK_E2E_COOKIE_NAME ?? 'user';
const requireAuth = process.env.AVATAWORK_E2E_REQUIRE_AUTH === '1';

test.beforeAll(() => {
  if (requireAuth && !authJwt) {
    throw new Error('AVATAWORK_E2E_JWT is required when AVATAWORK_E2E_REQUIRE_AUTH=1.');
  }
});

test.beforeEach(async ({ context }) => {
  if (!authJwt) {
    return;
  }

  await context.addCookies([{
    name: authCookieName,
    value: authJwt,
    url: baseUrl,
    httpOnly: true,
    sameSite: 'Lax',
  }]);
});

test.describe('chat and assistants smoke', () => {
  test.describe.configure({ timeout: 90_000 });

  test('main chat shell loads without skills UI', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');

    await expect(page.getByTestId('chat-compose-input')).toBeVisible();
    // A new chat starts from the shell's « + » menu (e23), where the page's own entry leads.
    const newButton = page.locator('[data-new-button="sidebar"]');
    await expect(newButton).toBeVisible();
    await newButton.click();
    await expect(page.locator('[data-new-offer="here"] a')).toHaveAttribute('href', 'app/chat');
    await expectNoSkillsRuntimeText(page);
  });

  test('main chat exposes the V5 reasoning controls for every configured mode', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');
    await waitForChatState(page);

    const hasAdapter = await page.evaluate(() => Boolean(
      (window as any).Alpine?.$data?.(document.body)?.adapter
    ));
    if (!hasAdapter) {
      test.skip(true, 'A granted chat model is required.');
      return;
    }

    await page.evaluate(() => {
      const state = (window as any).Alpine.$data(document.body);
      state.adapter.model.capabilities ??= {};
      state.adapter.model.capabilities.reasoning = {
        mode: 'extended',
        effort: { options: ['minimal', 'high'] },
      };
      state.reasoning = false;
    });

    // The effort has its own button and slider, as Claude's (13/10): no thinking, then each effort.
    await page.getByTestId('chat-effort-toggle').click();
    const effortMenu = page.getByTestId('chat-effort-menu');
    await expect(effortMenu).toBeVisible();

    const menuBounds = await effortMenu.boundingBox();
    const viewport = page.viewportSize();
    expect(menuBounds).not.toBeNull();
    expect(viewport).not.toBeNull();
    expect(menuBounds!.x).toBeGreaterThanOrEqual(0);
    expect(menuBounds!.x + menuBounds!.width).toBeLessThanOrEqual(viewport!.width);
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);

    await page.getByTestId('chat-effort-slider').focus();
    await page.keyboard.press('End');
    await expect(page.getByTestId('chat-effort-toggle')).toContainText(/high|élevé/i);
    await expect.poll(() => page.evaluate(() => (
      (window as any).Alpine.$data(document.body).reasoning
    ))).toBe('high');
    await page.keyboard.press('Escape');
    await expect(effortMenu).toBeHidden();

    await page.route('**/api/ai/conversations', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(conversationPayload()),
    }));
    const preserved = await page.evaluate(async () => {
      const state = (window as any).Alpine.$data(document.body);
      const model = state.adapter.model.key;
      state.startActiveRun({ prompt: 'Reasoning state', addUser: true });
      await state.createConversation();
      const result = {
        model: state.adapter.model.key,
        expectedModel: model,
        reasoning: state.reasoning,
      };
      state.stopActiveRun();
      return result;
    });
    expect(preserved.model).toBe(preserved.expectedModel);
    expect(preserved.reasoning).toBe('high');

    // Picking a model starts it on its recommended effort (medium, else the middle one).
    const modelName = await page.evaluate(() => (
      (window as any).Alpine.$data(document.body).adapter.model.name
    ));
    await openModelMenu(page);
    await page.getByTestId('chat-model-more').click();
    await page.getByTestId('chat-model-picker-all').click();
    const modelsModal = page.locator('modal-element[name="models"]');
    await expect(modelsModal).toHaveClass(/open/);
    await modelsModal.locator('h3', { hasText: modelName }).first().click();
    await expect(modelsModal).not.toHaveClass(/open/);
    await expect(page.getByTestId('chat-model-picker-open')).toContainText(modelName);
    await expect.poll(() => page.evaluate(() => (
      (window as any).Alpine.$data(document.body).reasoning
    ))).toBe('minimal');

    await page.evaluate(() => {
      const state = (window as any).Alpine.$data(document.body);
      state.adapter.model.capabilities.reasoning = { mode: 'optional' };
      state.reasoning = false;
    });
    await page.getByTestId('chat-effort-toggle').click();
    await page.getByTestId('chat-effort-slider').focus();
    await page.keyboard.press('ArrowRight');
    await expect.poll(() => page.evaluate(() => (
      (window as any).Alpine.$data(document.body).reasoning
    ))).toBe(true);
    await page.keyboard.press('Escape');

    await page.evaluate(() => {
      const state = (window as any).Alpine.$data(document.body);
      state.adapter.model.capabilities.reasoning = { mode: 'intrinsic' };
      state.applyModel(state.adapter.model.key);
    });
    await expect(page.getByTestId('chat-effort-toggle')).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => (
      (window as any).Alpine.$data(document.body).reasoning
    ))).toBe(true);
  });

  test('embedded quote content is rendered as text, never executable HTML', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');
    await waitForChatState(page);
    const payload = '<img src=x onerror="window.__quoteExecuted=true">';

    await page.evaluate(value => {
      (window as any).__quoteExecuted = false;
      const state = (window as any).Alpine?.$data?.(document.body);
      state.quote = value;
    }, payload);

    await expect(page.getByText(payload, { exact: true })).toBeVisible();
    expect(await page.evaluate(() => (window as any).__quoteExecuted)).toBe(false);
    await expect(page.locator('img[src="x"]')).toHaveCount(0);
  });

  test('chat remains stable when no model adapter is available', async ({ page }) => {
    const errors = captureAlpineErrors(page);
    await gotoOrSkip(page, '/app/chat');
    await waitForChatState(page);

    await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      state.adapter = null;
      state.adapters = [];
      state.files = [];
    });
    await page.waitForTimeout(100);

    expect(errors).toEqual([]);
    await expect(page.getByTestId('chat-compose-submit')).toHaveCount(0);
  });

  test('main chat stages attachments in the V5 pile and sends them with the prompt', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');
    await waitForChatState(page);
    if (!await currentChatModel(page)) {
      test.skip(true, 'A granted chat model is required.');
      return;
    }

    // The file types come from the model and the plan; pin one down.
    await page.evaluate(() => {
      const state = (window as any).Alpine.$data(document.body);
      state.adapter.file_types = ['text/plain'];
      state.adapter.file_accept = 'text/plain';
    });

    const conversation = conversationPayload();
    let upload = '';
    await page.route('**/api/ai/conversations', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(conversation),
    }));
    await page.route('**/api/ai/conversations/*/messages', route => {
      upload = route.request().postDataBuffer()?.toString('latin1') || '';
      return route.fulfill({
        status: 200,
        headers: { 'Content-Type': 'text/event-stream' },
        body: finishSse(conversation.id, null),
      });
    });

    await page.locator('form:has([data-testid="chat-composer"]) input[name="files[]"]').setInputFiles({
      name: 'brief-du-banc.txt',
      mimeType: 'text/plain',
      buffer: Buffer.from('Brief du banc'),
    });
    await expect(page.getByTestId('chat-attachment-stack')).toBeVisible();

    await sendChatPrompt(page, 'Résume la pièce jointe');
    await expect.poll(() => upload).toContain('filename="brief-du-banc.txt"');
    expect(upload).toContain('Brief du banc');
    await expect(page.getByTestId('chat-attachment-stack')).toHaveCount(0);
  });

  test('main chat shows an optimistic waiting state before the stream opens', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');

    const conversation = conversationPayload();
    const userMessageId = '019f0000-0000-7000-9000-000000000101';
    const assistantMessageId = '019f0000-0000-7000-9000-000000000102';
    const metadataRequests: string[] = [];
    let idempotencyKey: string | undefined;

    await page.route('**/api/ai/conversations', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(conversation),
      });
    });

    await page.route('**/api/ai/conversations/*/messages', async route => {
      idempotencyKey = route.request().headers()['idempotency-key'];
      await delay(1200);
      await route.fulfill({
        status: 200,
        headers: {
          'Content-Type': 'text/event-stream',
          'Cache-Control': 'no-cache',
        },
        body: [
          sse('message', messagePayload(conversation, userMessageId, 'user', 'Test attente optimiste')),
          sse('phase', {
            data: { phase: 'accepted', label: null },
            attributes: { message_id: userMessageId },
          }),
          sse('message', messagePayload(conversation, assistantMessageId, 'assistant', '')),
          sse('phase', {
            data: { phase: 'model', label: null },
            attributes: { message_id: assistantMessageId },
          }),
          sse('token', {
            data: 'Réponse finale',
            attributes: { message_id: assistantMessageId },
          }),
          finishSse(conversation.id, assistantMessageId),
        ].join(''),
      });
    });

    await page.route('**/api/library/conversations/*', async route => {
      metadataRequests.push(route.request().url());
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          ...conversation,
          meta: {
            last_message_id: assistantMessageId,
          },
        }),
      });
    });

    await sendChatPrompt(page, 'Test attente optimiste');

    await expect(page.getByText('Test attente optimiste')).toBeVisible({ timeout: 500 });
    await expect(page.locator('[data-testid="chat-message"][data-role="assistant"]')).toBeVisible({ timeout: 500 });
    await expect(page.getByText(/Préparation de la réponse|Traitement|Connexion au modèle/i)).toBeVisible({ timeout: 500 });

    await expect(page.getByText('Réponse finale')).toBeVisible({ timeout: 5_000 });
    expect(idempotencyKey).toBeTruthy();
    await expect(page.getByText('Test attente optimiste')).toHaveCount(1);
    expect(metadataRequests.join('\n')).not.toMatch(/\/(?:tmp-)?conversation-\d+/);
  });

  test('main chat allows only one active generation per conversation', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');
    const conversation = conversationPayload();
    const userMessageId = '019f0000-0000-7000-9000-000000000111';
    const assistantMessageId = '019f0000-0000-7000-9000-000000000112';
    let messageRequests = 0;

    await page.route('**/api/ai/conversations', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(conversation),
    }));
    await page.route('**/api/ai/conversations/*/messages', async route => {
      messageRequests++;
      await delay(750);
      await route.fulfill({
        status: 200,
        headers: { 'Content-Type': 'text/event-stream' },
        body: [
          sse('message', messagePayload(conversation, userMessageId, 'user', 'First generation')),
          sse('message', messagePayload(conversation, assistantMessageId, 'assistant', 'Only response', {
            parentId: userMessageId,
          })),
          finishSse(conversation.id, assistantMessageId),
        ].join(''),
      });
    });

    await sendChatPrompt(page, 'First generation');
    await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      state.prompt = 'Second generation';
      state.submit();
    });

    await expect(page.getByText('Only response')).toBeVisible({ timeout: 5_000 });
    expect(messageRequests).toBe(1);
  });

  test('main chat reconciles persisted content when the stream ends without finish', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');
    const conversation = conversationPayload();
    const userMessageId = '019f0000-0000-7000-9000-000000000121';
    const assistantMessageId = '019f0000-0000-7000-9000-000000000122';
    const persisted = {
      ...conversation,
      meta: { last_message_id: assistantMessageId },
      messages: [
        { ...messagePayload(conversation, userMessageId, 'user', 'Interrupted stream'), conversation: conversation.id },
        { ...messagePayload(conversation, assistantMessageId, 'assistant', 'Recovered persisted answer', { parentId: userMessageId }), conversation: conversation.id },
      ],
    };

    await page.route('**/api/ai/conversations', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(conversation),
    }));
    await page.route('**/api/ai/conversations/*/messages', route => route.fulfill({
      status: 200,
      headers: { 'Content-Type': 'text/event-stream' },
      body: [
        sse('message', persisted.messages[0]),
        sse('message', { ...persisted.messages[1], content: '', parts: [] }),
        sse('token', { data: 'Partial', attributes: { message_id: assistantMessageId } }),
      ].join(''),
    }));
    await page.route('**/api/library/conversations/*', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(persisted),
    }));

    await sendChatPrompt(page, 'Interrupted stream');
    await expect(page.getByText('Recovered persisted answer')).toBeVisible({ timeout: 5_000 });
  });

  test('main chat falls back to the selected model when regenerating a stale response model', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');

    const selectedModel = await currentChatModel(page);
    if (!selectedModel) {
      test.skip(true, 'A granted chat model is required.');
      return;
    }
    const grantedModel = selectedModel;

    const conversation = conversationPayload();
    const userMessageId = '019f0000-0000-7000-9000-000000000201';
    const assistantMessageId = '019f0000-0000-7000-9000-000000000202';
    const regeneratedMessageId = '019f0000-0000-7000-9000-000000000203';
    const submittedModels: string[] = [];
    const { messages: _messages, ...conversationSummary } = conversation;

    await page.route('**/api/ai/conversations', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(conversation),
      });
    });

    await page.route('**/api/ai/conversations/*/messages', async route => {
      submittedModels.push(formField(route.request().postData() || '', 'model') || '');

      if (submittedModels.length === 1) {
        await route.fulfill({
          status: 200,
          headers: {
            'Content-Type': 'text/event-stream',
            'Cache-Control': 'no-cache',
          },
          body: [
            sse('message', messagePayload(conversation, userMessageId, 'user', 'Premier message', {
              model: grantedModel,
              parentId: null,
            })),
            sse('message', messagePayload(conversation, assistantMessageId, 'assistant', 'Réponse avec ancien modèle', {
              model: 'test-chat-model',
              parentId: userMessageId,
            })),
            finishSse(conversation.id, assistantMessageId),
          ].join(''),
        });
        return;
      }

      await route.fulfill({
        status: 200,
        headers: {
          'Content-Type': 'text/event-stream',
          'Cache-Control': 'no-cache',
        },
        body: [
          sse('message', messagePayload(conversation, regeneratedMessageId, 'assistant', 'Réponse régénérée', {
            model: grantedModel,
            parentId: userMessageId,
          })),
          finishSse(conversation.id, regeneratedMessageId),
        ].join(''),
      });
    });

    await page.route('**/api/library/conversations/*', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(conversationSummary),
      });
    });

    await sendChatPrompt(page, 'Premier message');
    await expect(page.getByText('Réponse avec ancien modèle')).toBeVisible({ timeout: 5_000 });
    await page.waitForFunction(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return state?.hasActiveGeneration === false;
    });
    const selectedAtRegeneration = await currentChatModel(page);
    expect(selectedAtRegeneration).not.toBeNull();
    const regenerationState = await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return {
        ids: (state?.conversation?.messages || []).map((message: any) => message.id),
        assistantParent: (state?.conversation?.messages || [])
          .find((message: any) => message.role === 'assistant')?.parent_id || null,
        runnableModel: state?.resolveRunnableModel?.('test-chat-model') || null,
      };
    });
    expect(regenerationState).toEqual({
      ids: [userMessageId, assistantMessageId],
      assistantParent: userMessageId,
      runnableModel: selectedAtRegeneration,
    });

    const regeneratedFrom = page.locator(
      `[data-testid="chat-message"][data-role="assistant"][data-id="${assistantMessageId}"]`
    );
    await expect(regeneratedFrom).toHaveCount(1);
    await regeneratedFrom.hover();
    const regenerateButton = regeneratedFrom.getByRole('button', { name: /^(Régénérer|Regenerate)$/ });
    await expect(regenerateButton).toBeVisible();
    await expect(regenerateButton).toBeEnabled();
    await regenerateButton.click();

    await expect.poll(() => submittedModels.length).toBe(2);
    expect(submittedModels[1]).toBe(selectedAtRegeneration);
    expect(submittedModels[1]).not.toBe('test-chat-model');
    await expect(page.getByText('Réponse régénérée')).toBeVisible({ timeout: 5_000 });
  });

  test('main chat hides raw reasoning tokens while streaming', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');

    const selectedModel = await currentChatModel(page);
    if (!selectedModel) {
      test.skip(true, 'A granted chat model is required.');
      return;
    }
    const grantedModel = selectedModel;

    const conversation = conversationPayload();
    const userMessageId = '019f0000-0000-7000-9000-000000000301';
    const assistantMessageId = '019f0000-0000-7000-9000-000000000302';

    await page.route('**/api/ai/conversations', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(conversation),
      });
    });

    await page.route('**/api/ai/conversations/*/messages', async route => {
      await route.fulfill({
        status: 200,
        headers: {
          'Content-Type': 'text/event-stream',
          'Cache-Control': 'no-cache',
        },
        body: [
          sse('message', messagePayload(conversation, userMessageId, 'user', 'Test raisonnement masqué', {
            model: grantedModel,
            parentId: null,
          })),
          sse('message', messagePayload(conversation, assistantMessageId, 'assistant', '', {
            model: grantedModel,
            parentId: userMessageId,
          })),
          sse('reasoning-token', {
            data: "**Refining the French Phrase** I'm currently focusing on a smoother draft.",
            attributes: { message_id: assistantMessageId },
          }),
          sse('token', {
            data: 'Réponse finale propre',
            attributes: { message_id: assistantMessageId },
          }),
          finishSse(conversation.id, assistantMessageId),
        ].join(''),
      });
    });

    await sendChatPrompt(page, 'Test raisonnement masqué');

    await expect(page.getByText('Réponse finale propre')).toBeVisible({ timeout: 5_000 });
    await expect(page.getByText('Refining the French Phrase', { exact: true }).first()).toBeVisible();
    await expect(page.getByText(/currently focusing/i)).toBeVisible();
    await expect(page.getByText(/\*\*Refining the French Phrase\*\*/i)).toHaveCount(0);
  });

  test('main chat restores a persisted answer after a late stream error', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');

    const selectedModel = await currentChatModel(page);
    if (!selectedModel) {
      test.skip(true, 'A granted chat model is required.');
      return;
    }

    const conversation = conversationPayload();
    const userMessageId = '019f0000-0000-7000-9000-000000000351';
    const assistantMessageId = '019f0000-0000-7000-9000-000000000352';
    const userMessage = {
      ...messagePayload(conversation, userMessageId, 'user', 'Late stream error', {
        model: selectedModel,
        parentId: null,
      }),
      conversation: conversation.id,
    };
    const assistantMessage = {
      ...messagePayload(conversation, assistantMessageId, 'assistant', 'Persisted answer recovered', {
        model: selectedModel,
        parentId: userMessageId,
      }),
      conversation: conversation.id,
    };
    const persistedConversation = {
      ...conversation,
      meta: { last_message_id: assistantMessageId },
      messages: [userMessage, assistantMessage],
    };
    let refreshCount = 0;

    await page.route('**/api/ai/conversations', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(conversation),
      });
    });

    await page.route('**/api/ai/conversations/*/messages', async route => {
      await route.fulfill({
        status: 200,
        headers: {
          'Content-Type': 'text/event-stream',
          'Cache-Control': 'no-cache',
        },
        body: [
          sse('message', userMessage),
          sse('message', {
            ...assistantMessage,
            content: '',
            parts: [],
          }),
          sse('error', 'Conversation title generation failed.'),
        ].join(''),
      });
    });

    await page.route('**/api/library/conversations/*', async route => {
      if (route.request().method() === 'GET') {
        refreshCount++;
      }
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(persistedConversation),
      });
    });

    await sendChatPrompt(page, 'Late stream error');

    await expect(page.getByText('Persisted answer recovered')).toBeVisible({ timeout: 5_000 });
    expect(refreshCount).toBeGreaterThan(0);
  });

  test('main chat renders canonical structured message parts without Alpine errors', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');

    const conversation = conversationPayload();
    const userMessageId = '019f0000-0000-7000-9000-000000000401';
    const assistantMessageId = '019f0000-0000-7000-9000-000000000402';
    const pageErrors: string[] = [];
    page.on('pageerror', error => {
      if (/Alpine Expression Error|ReferenceError|TypeError|Unable to bootstrap/i.test(error.message)) {
        pageErrors.push(error.message);
      }
    });

    await page.route('**/api/ai/conversations', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(conversation),
    }));

    await page.route('**/api/ai/conversations/*/messages', route => route.fulfill({
      status: 200,
      headers: {
        'Content-Type': 'text/event-stream',
        'Cache-Control': 'no-cache',
      },
      body: [
        sse('message', messagePayload(conversation, userMessageId, 'user', 'Structured response')),
        sse('message', messagePayload(conversation, assistantMessageId, 'assistant', 'Canonical final text', {
          parentId: userMessageId,
          parts: [
            { type: 'reasoning', text: 'Internal reasoning', sections: [] },
            { type: 'tool', id: 'tool-1', name: 'google_search', params: { query: 'Avatawork' }, state: 'result', result: 'Done' },
            { type: 'source', url: 'https://example.com/source', title: 'Example source', snippet: null },
            { type: 'error', message: 'Structured test error' },
            { type: 'file', id: 'file-1', object: 'document' },
            { type: 'text', text: 'Canonical final text' },
          ],
        })),
        finishSse(conversation.id, assistantMessageId),
      ].join(''),
    }));

    await sendChatPrompt(page, 'Structured response');

    await expect(page.getByText('Canonical final text')).toBeVisible({ timeout: 5_000 });
    await expect(page.getByText('Structured test error')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Example source' })).toBeVisible();
    const assistantMessage = page.locator('[data-testid="chat-message"][data-role="assistant"]');
    // The assistant sits in the + menu (t06).
    await page.getByTestId('chat-plus').click();
    const composerAvatar = page.getByTestId('chat-composer-avatar').locator('x-avatar');
    if (await composerAvatar.getAttribute('src')) {
      await expect(assistantMessage.locator('x-avatar img')).toHaveCount(1);
      await expect(composerAvatar.locator('img')).toHaveCount(1);
      expect(await composerAvatar.locator('img').evaluate(
        image => (image as HTMLImageElement).complete && (image as HTMLImageElement).naturalWidth > 0
      )).toBe(true);
    } else {
      // No chat avatar configured: both fall back to their icon.
      await expect(assistantMessage.locator('x-avatar i.ti')).toHaveCount(1);
      await expect(composerAvatar.locator('i.ti')).toHaveCount(1);
    }

    await page.evaluate(() => {
      const probe = document.createElement('x-avatar');
      probe.dataset.testid = 'broken-avatar-probe';
      probe.setAttribute('src', 'data:image/png;base64,broken');
      probe.setAttribute('icon', 'box');
      document.body.appendChild(probe);
    });
    await expect(page.getByTestId('broken-avatar-probe').locator('img')).toHaveCount(0);
    await expect(page.getByTestId('broken-avatar-probe').locator('i.ti-box')).toHaveCount(1);
    expect(pageErrors).toEqual([]);
  });

  test('incognito chat sends temporary flag and can be saved to history', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');
    await waitForChatState(page);

    const conversation = { ...conversationPayload(), is_temporary: true };
    let createPayload: Record<string, unknown> | null = null;
    let savePayload: Record<string, unknown> | null = null;

    await page.route('**/api/ai/conversations', async route => {
      createPayload = route.request().postDataJSON() as Record<string, unknown>;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(conversation),
      });
    });

    await page.route('**/api/ai/conversations/*/messages', route => route.fulfill({
      status: 200,
      headers: { 'Content-Type': 'text/event-stream' },
      body: finishSse(conversation.id, null),
    }));

    // A reply-less stream makes the chat re-read the conversation: until it is
    // saved, the server still has it as temporary.
    await page.route('**/api/library/conversations/*', async route => {
      const saving = route.request().method() === 'POST';
      if (saving) {
        savePayload = route.request().postDataJSON() as Record<string, unknown>;
      }
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ ...conversation, is_temporary: !saving }),
      });
    });

    await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      state?.turnOnIncognito();
    });
    await expect.poll(() => page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return {
        enabled: state?.isTemporary,
        conversation: state?.conversation ?? null,
        marker: document.documentElement.dataset.temporary,
      };
    })).toEqual({ enabled: true, conversation: null, marker: 'true' });
    await sendChatPrompt(page, 'Temporary prompt');

    await expect(page.getByTestId('chat-incognito-bar')).toBeVisible();
    await expect.poll(() => createPayload).toEqual({ temporary: true });
    expect(new URL(page.url()).pathname).toBe('/app/chat');

    await page.getByTestId('chat-save-temporary').click();
    await expect(page.getByTestId('chat-incognito-bar')).toHaveCount(0);
    expect(savePayload).toEqual({ temporary: false });
  });

  // V5: closing only leaves incognito; the server copy goes on its retention
  // schedule, so no DELETE is sent from the browser.
  test('closing an incognito chat leaves the mode without deleting it', async ({ page }) => {
    await gotoOrSkip(page, '/app/chat');
    await waitForChatState(page);

    const conversation = { ...conversationPayload(), is_temporary: true };
    let deleteRequested = false;

    await page.route('**/api/ai/conversations', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(conversation),
    }));

    await page.route('**/api/ai/conversations/*/messages', route => route.fulfill({
      status: 200,
      headers: { 'Content-Type': 'text/event-stream' },
      body: finishSse(conversation.id, null),
    }));

    await page.route('**/api/library/conversations/*', route => {
      if (route.request().method() === 'DELETE') {
        deleteRequested = true;
        return route.fulfill({ status: 204, body: '' });
      }

      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(conversation),
      });
    });

    await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      state?.turnOnIncognito();
    });
    await sendChatPrompt(page, 'Discard this temporary prompt');

    await expect(page.getByTestId('chat-incognito-bar')).toBeVisible();
    // Closing waits for the run to end, as the button does.
    await page.waitForFunction(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return Boolean(state?.conversation) && state.hasActiveGeneration === false;
    });
    expect(new URL(page.url()).pathname).toBe('/app/chat');
    await page.getByTestId('chat-close-temporary').click();

    await expect(page.getByTestId('chat-incognito-bar')).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return {
        enabled: state?.isTemporary,
        conversation: state?.conversation ?? null,
        marker: document.documentElement.dataset.temporary ?? null,
      };
    })).toEqual({ enabled: false, conversation: null, marker: null });
    expect(new URL(page.url()).pathname).toBe('/app/chat');
    expect(deleteRequested).toBe(false);
  });

  test('conversation library persists pin and unpin changes', async ({ page }) => {
    test.setTimeout(60_000);
    const conversation = {
      ...conversationPayload(),
      title: 'Pinned conversation test',
      is_pinned: false,
      pinned_at: null,
      assistant: {
        id: '019f0000-0000-7000-9000-000000000299',
        name: 'Assistant Finance',
      },
    };
    const pinnedConversation = {
      ...conversationPayload(),
      id: '019f0000-0000-7000-9000-000000000199',
      title: 'Already pinned conversation',
      is_pinned: true,
      pinned_at: Math.floor(Date.now() / 1000),
    };
    const payloads: Array<Record<string, unknown>> = [];

    await page.route('**/api/library/conversations**', async route => {
      if (route.request().method() === 'POST') {
        const payload = route.request().postDataJSON() as Record<string, unknown>;
        payloads.push(payload);
        conversation.is_pinned = Boolean(payload.is_pinned);
        conversation.pinned_at = conversation.is_pinned ? Math.floor(Date.now() / 1000) : null;
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify(conversation),
        });
        return;
      }

      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          object: 'list',
          data: [conversation, pinnedConversation],
          has_more: false,
        }),
      });
    });

    await gotoOrSkip(page, '/app/library/conversations');
    await expect(page.getByText('Pinned conversation test')).toBeVisible();
    const rows = page.getByTestId('conversation-row');
    await expect(rows).toHaveCount(2);
    expect(await page.getByTestId('conversation-title').allTextContents()).toEqual([
      'Already pinned conversation',
      'Pinned conversation test',
    ]);
    const pinnedRow = page.locator(`[data-conversation-id="${pinnedConversation.id}"]`);
    await expect(pinnedRow.getByTestId('conversation-pinned-indicator')).toBeVisible();

    const row = page.locator(`[data-conversation-id="${conversation.id}"]`);
    await expect(row.getByTestId('conversation-assistant-badge')).toContainText('Assistant Finance');
    await expect(pinnedRow.getByTestId('conversation-assistant-badge')).toBeHidden();
    await row.getByTestId('conversation-actions').click();
    await row.getByTestId('conversation-pin-toggle').click();
    await expect.poll(() => payloads.length).toBe(1);
    expect(payloads).toEqual([{ is_pinned: true }]);
    await expect(row.getByTestId('conversation-pin-toggle')).toHaveText(/^\s*(Désépingler|Unpin)\s*$/);
    await expect(row.getByTestId('conversation-pinned-indicator')).toBeVisible();

    await row.getByTestId('conversation-pin-toggle').click();
    await expect.poll(() => payloads.length).toBe(2);
    expect(payloads).toEqual([
      { is_pinned: true },
      { is_pinned: false },
    ]);
    await expect(row.getByTestId('conversation-pin-toggle')).toHaveText(/^\s*(Épingler|Pin)\s*$/);
    await expect(row.getByTestId('conversation-pinned-indicator')).toBeHidden();
  });

  test('app assistant pages load without skills UI', async ({ page }) => {
    await gotoOrSkip(page, '/app/assistants');
    await expectNoSkillsRuntimeText(page);

    await gotoOrSkip(page, '/app/assistants/new');
    await expectNoSkillsRuntimeText(page);
  });

  test('admin assistant pages load without skills UI', async ({ page }) => {
    await gotoOrSkip(page, '/admin/assistants');
    await expectNoSkillsRuntimeText(page);

    await gotoOrSkip(page, '/admin/assistants/new');
    await expectNoSkillsRuntimeText(page);
  });

  test('admin tool toggles include generated PDF capability', async ({ page }) => {
    test.setTimeout(90_000);

    await gotoOrSkip(page, '/admin/settings/features/chat');

    const body = await page.locator('body').innerText();
    expect(body).toMatch(/PDF|Génération du PDF|generate_pdf/i);
    await expectNoSkillsRuntimeText(page);
  });

  test('main chat can submit a simple prompt when live AI is enabled', async ({ page }) => {
    test.skip(!liveAi, 'Set AVATAWORK_E2E_LIVE=1 to run live AI chat checks.');

    await gotoOrSkip(page, '/app/chat');
    await sendChatPrompt(page, 'Réponds uniquement avec: pong');

    await expect(page.getByText('pong')).toBeVisible({ timeout: 90_000 });
  });

  test('main chat can request a generated PDF when live AI is enabled', async ({ page }) => {
    test.skip(!liveAi, 'Set AVATAWORK_E2E_LIVE=1 to run live AI tool checks.');

    await gotoOrSkip(page, '/app/chat');
    await sendChatPrompt(page, 'Génère un PDF court intitulé Test PDF avec une phrase.');

    const pdfLink = page.locator('a[download][href*=".pdf"]');
    await expect(pdfLink).toBeVisible({ timeout: 120_000 });
    const href = await pdfLink.getAttribute('href');
    expect(href).toBeTruthy();

    const response = await page.request.get(new URL(href!, page.url()).toString());
    expect(response.ok()).toBeTruthy();
    expect(response.headers()['content-type']).toContain('application/pdf');
    expect((await response.body()).subarray(0, 5).toString()).toBe('%PDF-');
    await expect(page.getByText(/outil non disponible|No service found/i)).toHaveCount(0);
  });

  test('main chat can request image generation when live AI is enabled', async ({ page }) => {
    test.skip(!liveAi, 'Set AVATAWORK_E2E_LIVE=1 to run live AI tool checks.');

    await gotoOrSkip(page, '/app/chat');
    await sendChatPrompt(page, 'Génère une image simple d’un carré bleu sur fond blanc.');

    await expect(page.getByText(/image|Image générée|Generated image/i)).toBeVisible({ timeout: 120_000 });
    await expect(page.getByText(/outil non disponible|No service found/i)).toHaveCount(0);
  });
});

test.describe('Alpine configuration smoke', () => {
  test.describe.configure({ timeout: 90_000 });

  test('credit packs load and expose a registered Alpine component', async ({ page }) => {
    const alpineErrors = captureAlpineErrors(page);
    await page.route('**/api/billing/plans**', route => {
      const url = new URL(route.request().url());
      const data = url.searchParams.has('starting_after') ? [] : [{
        id: '019f0000-0000-7000-9000-000000000501',
        title: 'Test pack',
        description: 'Regression fixture',
        billing_cycle: 'one-time',
        price: 5000,
        credit_count: 10000,
        is_featured: false,
      }];

      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data }),
      });
    });

    await gotoOrSkip(page, '/app/billing/packs');
    await expect.poll(() => page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return { state: state?.state, count: state?.packs?.length };
    })).toEqual({ state: 'normal', count: 1 });
    expect(alpineErrors).toEqual([]);
  });

  test('credit packs fall back to the empty state for empty and failed responses', async ({ page }) => {
    const alpineErrors = captureAlpineErrors(page);
    let shouldFail = false;
    await page.route('**/api/billing/plans**', route => {
      if (shouldFail) {
        return route.abort('failed');
      }

      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: [] }),
      });
    });

    await gotoOrSkip(page, '/app/billing/packs');
    await expect.poll(() => page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return { state: state?.state, count: state?.packs?.length };
    })).toEqual({ state: 'empty', count: 0 });

    shouldFail = true;
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect.poll(() => page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return { state: state?.state, count: state?.packs?.length };
    })).toEqual({ state: 'empty', count: 0 });
    expect(alpineErrors).toEqual([]);
  });

  test('admin model reasoning form boots with all effort levels', async ({ page }) => {
    test.setTimeout(90_000);

    const alpineErrors = captureAlpineErrors(page);
    await gotoOrSkip(page, '/admin/settings/models');

    await expect.poll(() => page.evaluate(() => ({
      alpine: Boolean((window as any).Alpine),
      moduleScripts: document.querySelectorAll('script[type="module"]').length,
      nestedModules: [...document.querySelectorAll('template')]
        .reduce((count, template) => count + template.content.querySelectorAll('script[type="module"]').length, 0),
      owners: [...document.querySelectorAll('template')]
        .filter(template => template.content.querySelector('script[type="module"]'))
        .map(template => ({
          if: template.getAttribute('x-if'),
          for: template.getAttribute('x-for'),
          parent: template.parentElement?.tagName || null,
        })),
    }))).toEqual({ alpine: true, moduleScripts: 2, nestedModules: 0, owners: [] });
    await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      state?.openNewModelModal();
      state.model.type = 'llm';
      state.step = 3;
      state.toggleReasoningProfile(true);
      state.model.capabilities.reasoning.mode = 'adaptive';
    });

    await expect(page.locator('[id="model.capabilities.reasoning.mode"]')).toBeVisible();
    await expect(page.locator('button[x-text="value"]')).toHaveCount(6);
    expect(alpineErrors).toEqual([]);
  });

  test('image and video pages render a safe empty-model state', async ({ page }) => {
    const alpineErrors = captureAlpineErrors(page);

    await gotoOrSkip(page, '/app/imagine');
    test.skip(new URL(page.url()).pathname !== '/app/imagine', 'The studios are disabled here.');
    await expect.poll(() => page.evaluate(() => Boolean(
      (window as any).Alpine?.$data?.(document.body)
    ))).toBe(true);
    await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      state.adapter = null;
      state.adapters = [];
    });
    // V5's empty state points to the models page.
    await expect(page.getByRole('link', { name: 'Configurer les modèles' })).toBeVisible();

    await gotoOrSkip(page, '/app/video');
    test.skip(new URL(page.url()).pathname !== '/app/video', 'The studios are disabled here.');
    await expect.poll(() => page.evaluate(() => Boolean(
      (window as any).Alpine?.$data?.(document.body)
    ))).toBe(true);
    await page.evaluate(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      state.adapter = null;
      state.adapters = [];
    });
    await expect(page.getByRole('link', { name: 'Configurer les modèles' })).toBeVisible();
    expect(alpineErrors).toEqual([]);
  });

  test('disabled Coach redirects instead of returning a server error', async ({ page }) => {
    await gotoOrSkip(page, '/app/coach');
    expect(new URL(page.url()).pathname).toBe('/app');
  });

  test('main application and administration routes boot without Alpine errors', async ({ page }) => {
    test.setTimeout(600_000);

    const routes = [
      '/app',
      '/app/chat',
      '/app/library',
      '/app/sources',
      '/app/assistants',
      '/app/work-folders',
      '/app/presets',
      '/app/models',
      '/app/imagine',
      '/app/video',
      '/app/visual-studio',
      '/app/transcriber',
      '/app/voiceover',
      '/app/voice-isolator',
      '/app/classifier',
      '/app/composer',
      '/app/coder',
      '/app/billing',
      '/app/billing/plans',
      '/app/billing/packs',
      '/app/account',
      '/admin',
      '/admin/analytics',
      '/admin/categories',
      '/admin/templates',
      '/admin/assistants',
      '/admin/voices',
      '/admin/plans',
      '/admin/orders',
      '/admin/subscriptions',
      '/admin/coupons',
      '/admin/users',
      '/admin/workspaces',
      '/admin/plugins',
      '/admin/themes',
      '/admin/settings',
      '/admin/settings/models',
      '/admin/status',
    ];
    const errors: string[] = [];
    let activeRoute = '';
    const relevant = /Alpine Expression Error|ReferenceError|TypeError|Unable to bootstrap/i;

    page.on('pageerror', error => {
      if (relevant.test(error.message) && !/TypeError: Failed to fetch/i.test(error.message)) {
        errors.push(`${activeRoute}: ${error.message}`);
      }
    });
    page.on('console', message => {
      if (message.type() === 'error'
        && relevant.test(message.text())
        && !/TypeError: Failed to fetch/i.test(message.text())) {
        errors.push(`${activeRoute}: ${message.text()}`);
      }
    });

    for (const route of routes) {
      activeRoute = route;
      const response = await page.goto(`${baseUrl}${route}`, {
        waitUntil: 'domcontentloaded',
        timeout: 60_000,
      });

      expect(response?.status() ?? 599, `${route} returned a server error`).toBeLessThan(500);
      if (/\/login|\/auth\//.test(page.url())) {
        test.skip(true, 'Authenticated local Avatawork session required.');
      }
      await page.waitForTimeout(150);
    }

    expect(errors).toEqual([]);
  });
});

async function gotoOrSkip(page: Page, path: string): Promise<void> {
  try {
    await page.goto(`${baseUrl}${path}`, {
      waitUntil: 'domcontentloaded',
      timeout: 60_000,
    });
  } catch (error) {
    test.skip(true, `Local app unavailable at ${baseUrl}: ${String(error)}`);
  }

  if (/\/login|\/auth\//.test(page.url())) {
    if (requireAuth) {
      throw new Error(`Authenticated E2E session required for ${path}.`);
    }
    test.skip(true, 'Authenticated local Avatawork session required.');
  }
}

async function waitForChatState(page: Page): Promise<void> {
  await page.waitForFunction(() => {
    const state = (window as any).Alpine?.$data?.(document.body);
    return Boolean(state && typeof state.submit === 'function');
  }, undefined, { timeout: 15_000 });
}

function captureAlpineErrors(page: Page): string[] {
  const errors: string[] = [];
  const relevant = /Alpine Expression Error|ReferenceError|TypeError|Unable to bootstrap/i;

  page.on('pageerror', error => {
    if (relevant.test(error.message)) {
      errors.push(error.message);
    }
  });
  page.on('console', message => {
    if (message.type() === 'error' && relevant.test(message.text())) {
      errors.push(message.text());
    }
  });

  return errors;
}

async function expectNoSkillsRuntimeText(page: Page): Promise<void> {
  const body = await page.locator('body').innerText();
  const removedRuntimePattern = new RegExp([
    'assistant' + '_skill',
    'assistant runtime',
    'Assistant' + 'Skill',
    'Assistant' + 'Runtime',
  ].join('|'), 'i');

  expect(body).not.toMatch(removedRuntimePattern);
  expect(body).not.toMatch(/\bskills\b|Compétences d'assistant|Compétences de l'assistant/i);
}

/**
 * Types into V5's `x-composer-input`: a Lexical editor mounted on demand
 * inside the element. `data-idle` only appears once it is mounted; text typed
 * before that would be replaced by the editor's initial value.
 */
async function fillComposer(page: Page, prompt: string): Promise<void> {
  const input = page.getByTestId('chat-compose-input');
  await expect(input).toHaveAttribute('data-idle', '', { timeout: 15_000 });
  await input.getByRole('textbox').fill(prompt);
  await expect(input).toHaveJSProperty('value', prompt);
}

async function sendChatPrompt(page: Page, prompt: string): Promise<void> {
  await fillComposer(page, prompt);
  await page.getByTestId('chat-compose-input').getByRole('textbox').press('Enter');
}

async function currentChatModel(page: Page): Promise<string | null> {
  try {
    await page.waitForFunction(() => {
      const state = (window as any).Alpine?.$data?.(document.body);
      return Boolean(state?.adapter?.model?.key && state.adapter.model.granted);
    }, undefined, { timeout: 15_000 });
  } catch {
    return null;
  }

  return page.evaluate(() => {
    const alpine = (window as any).Alpine;
    const state = alpine?.$data?.(document.body);
    return state?.adapter?.model?.granted
      ? state.adapter.model.key
      : null;
  });
}

function conversationPayload() {
  return {
    object: 'conversation',
    id: '019f0000-0000-7000-9000-000000000100',
    title: null,
    cost: 0,
    meta: {},
    messages: [],
    is_pinned: false,
    pinned_at: null as number | null,
    created_at: new Date().toISOString(),
    updated_at: new Date().toISOString(),
  };
}

function messagePayload(
  conversation: ReturnType<typeof conversationPayload>,
  id: string,
  role: 'user' | 'assistant',
  content: string,
  options: {
    model?: string;
    parentId?: string | null;
    parts?: Array<Record<string, unknown>>;
  } = {}
) {
  return {
    object: 'message',
    id,
    model: options.model || 'test-chat-model',
    role,
    content,
    parts: options.parts ?? (content ? [{ type: 'text', text: content }] : []),
    quote: null,
    cost: 0,
    created_at: new Date().toISOString(),
    assistant: null,
    parent_id: options.parentId !== undefined
      ? options.parentId
      : (role === 'assistant' ? '019f0000-0000-7000-9000-000000000101' : null),
    user: role === 'user'
      ? {
        first_name: 'Yves',
        last_name: 'Sieni',
        avatar: null,
      }
      : null,
    files: [],
    speech: null,
    items: [],
    conversation,
  };
}

function formField(postData: string, name: string): string | null {
  const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const match = new RegExp(`name="${escaped}"\\r?\\n\\r?\\n([^\\r\\n]*)`).exec(postData);
  return match?.[1] ?? null;
}

function sse(event: string, data: unknown): string {
  return [
    `event: ${event}`,
    `data: ${JSON.stringify(data)}`,
    `id: ${Date.now()}`,
    '',
    '',
  ].join('\n');
}

function finishSse(conversationId: string, messageId: string | null): string {
  return sse('finish', {
    status: 'completed',
    run_id: `run-${messageId || conversationId}`,
    conversation_id: conversationId,
    message_id: messageId,
    persisted: true,
  });
}

function delay(ms: number): Promise<void> {
  return new Promise(resolve => setTimeout(resolve, ms));
}

/** The model menu: four models, « More models » and Supercharged (13/10); opened once. */
async function openModelMenu(page: Page) {
  const menu = page.getByTestId('chat-model-menu');
  if (!(await menu.isVisible())) {
    await page.getByTestId('chat-model-picker-open').click();
  }
  await expect(menu).toBeVisible();
}
