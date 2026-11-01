import { readFileSync } from 'node:fs';
const source = readFileSync(new URL('../../../resources/assets/js/app/visual-studio.jsx', import.meta.url), 'utf8').replace(/\r\n/g, '\n');
// Exécute le vrai gestionnaire, sans monter les Studios ni appeler un fournisseur.
export function canvasCallback(name, dependencies) {
    const marker = `    const ${name} = useCallback(`;
    const start = source.indexOf(marker);
    if (start < 0) throw new Error(`Gestionnaire absent : ${name}`);
    const end = source.indexOf('\n    }, [', start);
    if (end < 0) throw new Error(`Fin du gestionnaire absente : ${name}`);
    const expression = source.slice(start + marker.length, end) + '\n    }';
    return new Function(...Object.keys(dependencies), `return (${expression});`)(...Object.values(dependencies));
}

export function canvasFunction(name, dependencies = {}) {
    const marker = `function ${name}(`;
    let start = source.indexOf(marker);
    if (start < 0) throw new Error(`Fonction absente : ${name}`);
    if (source.slice(start - 6, start) === 'async ') start -= 6;
    const end = source.indexOf('\n}', start);
    if (end < 0) throw new Error(`Fin absente : ${name}`);
    const expression = source.slice(start, end + 2);
    return new Function(...Object.keys(dependencies), `return (${expression});`)(...Object.values(dependencies));
}
