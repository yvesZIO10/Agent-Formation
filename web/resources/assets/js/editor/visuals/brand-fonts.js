const loadedGoogleFonts = new Set();

const SYSTEM_FONTS = new Set([
    'inter', 'arial', 'helvetica', 'helvetica neue', 'georgia', 'times new roman',
    'verdana', 'tahoma', 'trebuchet ms', 'courier new', 'system-ui', 'sans-serif',
    'serif', 'monospace', 'ui-sans-serif', 'ui-serif', 'ui-monospace', 'segoe ui',
]);

/** The page already brings this family, variable or not: nothing to fetch. */
const brought = (family) => [...(document.fonts || [])].some((face) =>
    face.family.replace(/["']/g, '').replace(/ Variable$/i, '').toLowerCase() === family.toLowerCase());

/** Lazily load any non-system Google Fonts specified by a visual's Brand Kit snapshot. */
export function ensureBrandFontsLoaded(brandKit) {
    if (typeof document === 'undefined' || !brandKit) return;
    const families = [brandKit.headingFont, brandKit.bodyFont, brandKit.monoFont]
        .filter((f) => typeof f === 'string' && f.trim())
        .map((f) => f.split(',')[0].replace(/^["']|["']$/g, '').trim())
        .filter((f) => f && !SYSTEM_FONTS.has(f.toLowerCase()) && !loadedGoogleFonts.has(f.toLowerCase()) && !brought(f));

    if (families.length === 0) return;

    for (const fam of families) {
        loadedGoogleFonts.add(fam.toLowerCase());
        const encoded = encodeURIComponent(fam).replace(/%20/g, '+');
        const href = `https://fonts.googleapis.com/css2?family=${encoded}:wght@400;500;600;700&display=swap`;
        if (document.querySelector(`link[data-brand-font="${fam.toLowerCase()}"]`)) continue;
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        link.setAttribute('data-brand-font', fam.toLowerCase());
        document.head.appendChild(link);
    }
}
