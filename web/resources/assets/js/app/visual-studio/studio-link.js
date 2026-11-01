export function studioResultHref(kind, resource) {
    const route = { image: 'imagine', video: 'video' }[kind];
    const id = resource?.id;
    if (!route || typeof id !== 'string' || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(id)) return null;
    return '/app/' + route + '/' + encodeURIComponent(id);
}
