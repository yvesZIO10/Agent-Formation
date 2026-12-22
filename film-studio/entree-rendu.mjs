// Installed beside the pinned renderer. Keep all upstream output/locking logic unchanged.
import { parametresRendu } from '/opt/film-studio/concurrence.mjs';

const args = parametresRendu(process.argv.slice(2));
const index = args.indexOf('--workers');
console.log('Parallélisme du rendu vidéo :', args[index + 1]);
process.argv.splice(2, process.argv.length - 2, ...args);
await import('./video.lemo.mjs');
