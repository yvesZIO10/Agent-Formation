'use strict';

export function mergeRequestHeaders(defaultHeaders = {}, requestedHeaders = {}) {
    const result = { ...(defaultHeaders || {}) };
    const normalizedRequested = requestedHeaders ? new Headers(requestedHeaders) : new Headers();

    normalizedRequested.forEach((value, key) => {
        const existing = Object.keys(result).find(
            candidate => candidate.toLowerCase() === key.toLowerCase()
        );
        if (existing) {
            delete result[existing];
        }
        result[key] = value;
    });

    return result;
}

export function resolveSameOriginApiUrl(input, base = '', origin) {
    const value = typeof input === 'string' ? input.trim() : input;
    const isAbsoluteString = typeof value === 'string' && (
        /^[A-Za-z][A-Za-z\d+.-]*:/.test(value)
        || value.startsWith('//')
        || value.startsWith('\\\\')
    );
    const url = input instanceof URL || isAbsoluteString
        ? new URL(value, origin)
        : new URL(
            ((base || '') + '/' + value).replace(/([^:]\/)\/+/g, '$1'),
            origin
        );

    if (url.origin !== origin) {
        throw new TypeError('Cross-origin API requests are not allowed.');
    }

    return url;
}
