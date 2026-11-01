import { mkdir } from 'node:fs/promises';
import { dirname } from 'node:path';

import { expect, test as setup } from '@playwright/test';

const storageState = process.env.AVATAWORK_E2E_STORAGE_STATE
  ?? 'test-results/release-authenticated/storage-state.json';

setup('authenticate through the public basic-auth endpoint', async ({
  request,
}) => {
  const email = process.env.AVATAWORK_E2E_EMAIL;
  const password = process.env.AVATAWORK_E2E_PASSWORD;
  if (!email || !password) {
    throw new Error(
      'Release-authenticated E2E credentials were not generated.'
    );
  }

  const response = await request.post('/api/auth/basic', {
    headers: {
      Origin: process.env.AVATAWORK_E2E_BASE_URL ?? '',
    },
    data: {
      email,
      password,
      locale: 'fr-FR',
    },
  });
  expect(response.status()).toBe(200);
  const payload = await response.json();
  expect(payload.authenticated).toBe(true);

  const state = await request.storageState();
  expect(state.cookies.some(({ name }) => name === 'user')).toBe(true);
  expect(state.cookies.some(({ name }) => name === 'csrf')).toBe(true);

  await mkdir(dirname(storageState), { recursive: true });
  await request.storageState({ path: storageState });
});
