export const IMAGE_COUNT_KEYS = ['num_images', 'num_results', 'num_samples'];

export function imageOutputCount(config, params = {}) {
    const field = (config?.params || []).find(field => IMAGE_COUNT_KEYS.includes(field.key));
    if (!field) return 1;
    const count = Number(params[field.key] ?? field.default ?? 1);
    return Math.max(Number(field.min ?? 1), Math.min(Number(field.max ?? 10), Number.isFinite(count) ? Math.trunc(count) : 1));
}

export function imageOutputFiles(resource) {
    const files = resource?.output_files?.length ? resource.output_files : [resource?.output_file];
    return files.filter(file => file?.url);
}
