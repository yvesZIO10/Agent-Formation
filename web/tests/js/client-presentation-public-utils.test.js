import { describe, expect, it } from 'vitest';
import {
  buildPublicPresentationJsonRequest,
} from '../../resources/assets/js/client-presentation-public-utils.js';

describe('public presentation requests', () => {
  it('sends the decoded CSRF cookie for a signed-in visitor', () => {
    const options = buildPublicPresentationJsonRequest(
      { message: 'Validé' },
      'csrf%2Btoken%3D'
    );

    expect(options).toEqual({
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-Token': 'csrf+token=',
      },
      body: JSON.stringify({ message: 'Validé' }),
    });
  });

  it('keeps anonymous public links free of a synthetic CSRF header', () => {
    const options = buildPublicPresentationJsonRequest({ block_ids: ['intro'] });

    expect(options.credentials).toBe('same-origin');
    expect(options.headers).not.toHaveProperty('X-CSRF-Token');
  });

  it('does not break a request when a legacy cookie is not URI encoded correctly', () => {
    const options = buildPublicPresentationJsonRequest({}, '%invalid');

    expect(options.headers['X-CSRF-Token']).toBe('%invalid');
  });
});
