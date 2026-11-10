// Essai du 10/11 : un tuto web piloté de l'intérieur (CDP), dans le navigateur de l'agent mis en arrière-plan,
// filmé par OpenScreen, le curseur redessiné par setPointerTrack. La vraie souris n'est jamais touchée.
// node essai.mjs <exe OpenScreen> <dossier de sortie>
import { spawn, execFileSync } from "node:child_process";
import { mkdirSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const [openscreen, sortie] = process.argv.slice(2);
mkdirSync(sortie, { recursive: true });
const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const journal = [];
const noter = (...t) => { const l = `${new Date().toISOString()} ${t.join(" ")}`; journal.push(l); console.log(l); };

// --- Le navigateur de l'agent : un profil à part, et jamais mis en veille quand il est caché.
const chrome = spawn("C:/Program Files/Google/Chrome/Application/chrome.exe", [
	`--user-data-dir=${join(sortie, "profil")}`, "--remote-debugging-port=9333", "--no-first-run", "--no-default-browser-check",
	"--disable-backgrounding-occluded-windows", "--disable-renderer-backgrounding", "--disable-background-timer-throttling",
	"--disable-features=CalculateNativeWinOcclusion", "--window-position=80,60", "--window-size=1280,860",
	"--new-window", "https://fr.wikipedia.org/wiki/Wikip%C3%A9dia:Accueil_principal",
], { stdio: "ignore" });

let page;
for (let i = 0; i < 50 && !page; i++) {
	await pause(300);
	try { page = (await (await fetch("http://127.0.0.1:9333/json/list")).json()).find((t) => t.type === "page"); } catch {}
}
if (!page) throw new Error("Chrome ne répond pas");

const ws = new WebSocket(page.webSocketDebuggerUrl);
await new Promise((r, e) => { ws.onopen = r; ws.onerror = e; });
let n = 0; const attente = new Map();
ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && attente.has(d.id)) { attente.get(d.id)(d); attente.delete(d.id); } };
const cdp = (method, params = {}) => new Promise((r, e) => { const id = ++n; attente.set(id, (d) => d.error ? e(new Error(`${method} : ${d.error.message}`)) : r(d.result)); ws.send(JSON.stringify({ id, method, params })); });
const evaluer = async (expr) => (await cdp("Runtime.evaluate", { expression: expr, returnByValue: true, awaitPromise: true })).result.value;
await cdp("Page.enable");
await pause(3000);

// --- Derrière les autres fenêtres, sans prendre le focus.
const titre = await evaluer("document.title");
noter("page :", titre);
execFileSync("powershell", ["-NoProfile", "-Command", `
Add-Type -Name W -Namespace N -MemberDefinition '[DllImport("user32.dll")] public static extern bool SetWindowPos(IntPtr h, IntPtr a, int x, int y, int cx, int cy, uint f);'
$p = Get-Process chrome | Where-Object { $_.MainWindowHandle -ne 0 -and $_.MainWindowTitle -like '*Wikip*' } | Select-Object -First 1
[N.W]::SetWindowPos($p.MainWindowHandle, [IntPtr]1, 0, 0, 0, 0, 0x13) | Out-Null`]);
noter("fenêtre mise en arrière-plan");

// --- OpenScreen, par MCP sur stdio.
const os = spawn(openscreen, ["mcp"], { stdio: ["pipe", "pipe", "ignore"] });
let tampon = ""; let m = 0; const reponses = new Map();
os.stdout.on("data", (b) => { tampon += b; let i; while ((i = tampon.indexOf("\n")) >= 0) { const l = tampon.slice(0, i); tampon = tampon.slice(i + 1); try { const d = JSON.parse(l); if (d.id && reponses.has(d.id)) { reponses.get(d.id)(d); reponses.delete(d.id); } } catch {} } });
const rpc = (method, params) => new Promise((r, e) => { const id = ++m; reponses.set(id, (d) => d.error ? e(new Error(`${method} : ${JSON.stringify(d.error)}`)) : r(d.result)); os.stdin.write(JSON.stringify({ jsonrpc: "2.0", id, method, params }) + "\n"); });
const outil = async (name, args) => { const r = await rpc("tools/call", { name, arguments: args }); const t = r.content.map((c) => c.text).join(""); if (r.isError) throw new Error(`${name} : ${t}`); return t; };
await rpc("initialize", { protocolVersion: "2025-06-18", capabilities: {}, clientInfo: { name: "essai-arriere-plan", version: "0" } });
os.stdin.write(JSON.stringify({ jsonrpc: "2.0", method: "notifications/initialized" }) + "\n");
const debut = JSON.parse((await outil("startRecording", { window: "Wikip" })).split("\n")[0]);
noter("prise lancée", JSON.stringify(debut));

// --- Les gestes, par la page elle-même. Chaque geste note où le curseur de la vidéo doit être.
const pointeur = [];
const ou = async (selecteur) => evaluer(`(() => {
	const el = [...document.querySelectorAll(${JSON.stringify(selecteur)})].find((e) => e.getClientRects().length && e.offsetParent !== null);
	if (!el) return null; el.scrollIntoView({ block: "center" }); const r = el.getBoundingClientRect();
	const b = (outerWidth - innerWidth) / 2;
	return { cx: r.x + r.width / 2, cy: r.y + r.height / 2, x: (b + r.x + r.width / 2) / outerWidth, y: (outerHeight - innerHeight - b + r.y + r.height / 2) / outerHeight };
})()`);
const cliquer = async (selecteur) => {
	const p = await ou(selecteur);
	if (!p) throw new Error(`introuvable : ${selecteur}`);
	pointeur.push({ at: Date.now() - 700, x: p.x, y: p.y });
	await pause(700);
	await cdp("Input.dispatchMouseEvent", { type: "mouseMoved", x: p.cx, y: p.cy });
	await cdp("Input.dispatchMouseEvent", { type: "mousePressed", x: p.cx, y: p.cy, button: "left", clickCount: 1 });
	pointeur.push({ at: Date.now(), x: p.x, y: p.y, click: true });
	await cdp("Input.dispatchMouseEvent", { type: "mouseReleased", x: p.cx, y: p.cy, button: "left", clickCount: 1 });
	noter("clic", selecteur);
};
const taper = async (texte) => { for (const c of texte) { await cdp("Input.insertText", { text: c }); await pause(120); } noter("saisie", texte); };
const entree = async () => {
	for (const type of ["rawKeyDown", "char", "keyUp"]) {
		await cdp("Input.dispatchKeyEvent", { type, key: "Enter", code: "Enter", windowsVirtualKeyCode: 13, ...(type === "char" ? { text: "\r" } : {}) });
	}
	noter("Entrée");
};

await pause(1500);
await cliquer('input[name="search"]');
await pause(500);
await taper("Abidjan");
await pause(800);
await entree();
await pause(4000);
noter("page :", await evaluer("document.title"));
await cliquer('#mw-content-text a[title="Côte d\'Ivoire"]');
await pause(4000);
noter("page :", await evaluer("document.title"));

// --- Arrêt, curseur redessiné, export.
const prise = JSON.parse((await outil("stopRecording", {})).split("\n")[0]);
noter("prise arrêtée", JSON.stringify(prise));
noter("setPointerTrack", await outil("setPointerTrack", { projectId: prise.projectId, events: pointeur }));
const video = join(sortie, "essai.mp4");
noter("export", await outil("exportVideo", { projectId: prise.projectId, path: video, quality: "good" }));
writeFileSync(join(sortie, "journal.txt"), journal.join("\n"));
writeFileSync(join(sortie, "pointeur.json"), JSON.stringify(pointeur, null, 1));
await cdp("Browser.close").catch(() => {});
os.kill(); chrome.kill();
process.exit(0);
