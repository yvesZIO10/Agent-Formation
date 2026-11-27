/**
 * Pure text normalization, accent-insensitive highlight segmentation, and
 * suggestion scoring/grouping utilities shared by SearchWithSuggestions.
 */

/** Lowercase and strip combining diacritics so "ecran" matches "Écran". */
export function foldText(text) {
    return String(text ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
}

/** Lowercase, accent-free, and stripped of spaces/hyphens/dots for verification codes. */
export function compactText(text) {
    return foldText(text).replace(/[\s\-_·.:/]+/g, '');
}

/** Split query into normalized non-empty tokens. */
export function queryTokens(query) {
    return foldText(query).split(/\s+/).filter(Boolean);
}

/**
 * Score how well `candidate` matches `query`. Returns 0 if it does not match.
 * Higher score = closer match (exact > prefix > word boundary > substring > compact).
 */
export function scoreMatch(candidate, query, { compact = false } = {}) {
    const raw = foldText(query).trim();
    if (!raw) {
        return 0;
    }
    const target = foldText(candidate);
    if (!target) {
        return 0;
    }
    if (target === raw) {
        return 100;
    }
    if (target.startsWith(raw)) {
        return 85;
    }
    const wordIdx = target.indexOf(raw);
    if (wordIdx > 0 && /[\s\-_·/.,(]/.test(target[wordIdx - 1])) {
        return 70;
    }
    if (wordIdx !== -1) {
        return 55;
    }

    const tokens = raw.split(/\s+/).filter(Boolean);
    if (tokens.length > 1 && tokens.every((t) => target.includes(t))) {
        return 45;
    }

    if (compact) {
        const cq = compactText(query);
        const ct = compactText(candidate);
        if (cq && ct) {
            if (ct === cq) {
                return 95;
            }
            if (ct.startsWith(cq)) {
                return 80;
            }
            if (ct.includes(cq)) {
                return 50;
            }
        }
    }

    return 0;
}

/**
 * Splits `label` into `{ text, match }[]` segments highlighting every token of `query`
 * (or compact code match) in an accent-insensitive way while preserving exact original characters.
 */
export function highlightSegments(label, query) {
    const source = String(label ?? '');
    const tokens = queryTokens(query);
    if (!source || tokens.length === 0) {
        return [{ text: source, match: false }];
    }

    // Build folded string alongside an index map back to `source` character indices.
    let folded = '';
    const map = [];
    for (let i = 0; i < source.length; i += 1) {
        const piece = foldText(source[i]);
        for (let j = 0; j < piece.length; j += 1) {
            folded += piece[j];
            map.push(i);
        }
    }

    const marks = new Array(source.length).fill(false);

    for (const token of tokens) {
        if (!token) {
            continue;
        }
        let from = 0;
        let found = false;
        while (from < folded.length) {
            const idx = folded.indexOf(token, from);
            if (idx === -1) {
                break;
            }
            found = true;
            for (let k = idx; k < idx + token.length; k += 1) {
                if (map[k] !== undefined) {
                    marks[map[k]] = true;
                }
            }
            from = idx + token.length;
        }

        // Also highlight compact matches (e.g. "7ldnauv3" inside "7LDN-AUV3-DBPG").
        if (!found) {
            const compactToken = compactText(token);
            if (compactToken.length >= 2) {
                let compactStr = '';
                const compactMap = [];
                for (let i = 0; i < source.length; i += 1) {
                    const piece = compactText(source[i]);
                    for (let j = 0; j < piece.length; j += 1) {
                        compactStr += piece[j];
                        compactMap.push(i);
                    }
                }
                const cIdx = compactStr.indexOf(compactToken);
                if (cIdx !== -1) {
                    const startOrig = compactMap[cIdx];
                    const endOrig = compactMap[cIdx + compactToken.length - 1];
                    for (let i = startOrig; i <= endOrig; i += 1) {
                        marks[i] = true;
                    }
                }
            }
        }
    }

    const segments = [];
    let start = 0;
    let current = marks[0];
    for (let i = 1; i <= source.length; i += 1) {
        if (i === source.length || marks[i] !== current) {
            segments.push({ text: source.slice(start, i), match: Boolean(current) });
            start = i;
            current = marks[i];
        }
    }
    return segments;
}

/**
 * Groups flat suggestion objects by `group` (preserving insertion order)
 * and assigns sequential visual `flatIndex` values for keyboard navigation.
 */
export function groupSuggestions(items = []) {
    const groups = [];
    const byName = new Map();

    for (const item of items) {
        const groupName = item.group || '';
        let bucket = byName.get(groupName);
        if (!bucket) {
            bucket = { group: groupName, items: [] };
            byName.set(groupName, bucket);
            groups.push(bucket);
        }
        bucket.items.push(item);
    }

    let flatIndex = 0;
    for (const bucket of groups) {
        bucket.items = bucket.items.map((item) => {
            const indexed = { ...item, flatIndex };
            flatIndex += 1;
            return indexed;
        });
    }

    return { groups, flatCount: flatIndex };
}
