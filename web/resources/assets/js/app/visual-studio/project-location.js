export function projectLocation(href, projectId) {
    const url = new URL(href);
    if (projectId) url.searchParams.set('project', projectId);
    else url.searchParams.delete('project');
    return url.href;
}
