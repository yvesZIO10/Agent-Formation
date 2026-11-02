const OPTIONAL_INTEGER_SPECS = [
    'reasoning_level',
    'speed',
    'performance',
    'intelligence',
    'context_window',
    'max_output_tokens',
    'knowledge_cutoff',
];

export function normalizeModelConfigurationForSubmission(model) {
    if (!model?.specs || typeof model.specs !== 'object') {
        return model;
    }

    OPTIONAL_INTEGER_SPECS.forEach(field => {
        if (model.specs[field] === '') {
            model.specs[field] = null;
        }
    });

    return model;
}
