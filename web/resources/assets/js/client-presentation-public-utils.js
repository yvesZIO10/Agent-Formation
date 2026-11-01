export function buildPublicPresentationJsonRequest(payload, csrfToken = '') {
  const headers = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  };

  if (csrfToken) {
    headers['X-CSRF-Token'] = decodeCookieValue(csrfToken);
  }

  return {
    method: 'POST',
    credentials: 'same-origin',
    headers,
    body: JSON.stringify(payload),
  };
}

function decodeCookieValue(value) {
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}
