import { startServer } from './visual-design-system.mjs';

const port = Number(process.env.PREVIEW_PORT || 4173);
const { baseUrl } = await startServer(port);
console.log(`DemoBox Visual Preview Server listening on ${baseUrl}`);
