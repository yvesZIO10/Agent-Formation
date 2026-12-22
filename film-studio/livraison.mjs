import { setTimeout as wait } from 'node:timers/promises';

// The signed URL identifies a single object. Retrying the same bytes never reruns the renderer.
export async function deposer(url, type, body, send = fetch, pause = wait) {
  for (let attempt = 0; attempt < 3; attempt++) {
    let response;
    try {
      response = await send(url, {
        method: 'PUT', headers: { 'Content-Type': type }, body,
        redirect: 'error', signal: AbortSignal.timeout((body.length || body.size) ? 900_000 : 10_000),
      });
    } catch {
      if (attempt === 2) throw new Error('Stockage inaccessible après trois tentatives.');
    }
    if (response) {
      await response.body?.cancel().catch(() => {});
      if (response.ok || attempt === 2 || (response.status < 500 && ![408, 429].includes(response.status))) {
        return response;
      }
    }
    await pause(1000 * (2 ** attempt));
  }
}
