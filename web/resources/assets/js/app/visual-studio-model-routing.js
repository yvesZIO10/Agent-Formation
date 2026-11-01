export function selectCompatibleVideoAdapter(compatibleAdapters = [], keys = {}) {
    const adapters = Array.isArray(compatibleAdapters) ? compatibleAdapters : [];
    const findByKey = (key) => {
        const normalizedKey = String(key || '').trim();

        if (!normalizedKey) {
            return null;
        }

        return adapters.find((adapter) => adapter?.model?.key === normalizedKey) || null;
    };
    const requestedKey = String(keys.requestedKey || '').trim();

    if (requestedKey) {
        return findByKey(requestedKey);
    }

    return findByKey(keys.globalKey)
        || findByKey(keys.preferredKey)
        || adapters.find((adapter) => adapter?.model?.granted)
        || adapters[0]
        || null;
}
