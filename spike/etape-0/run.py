"""Étape 0 : l'agent pilote Word pendant qu'OpenScreen enregistre, et on mesure.

L'agent travaille comme sur le poste d'un utilisateur : il voit tout l'écran et peut agir
partout. Ctrl+Alt+Q l'arrête, comme le brief l'exige du produit.
"""
import argparse
import base64
import ctypes
import io
import json
import math
import os
import random
import subprocess
import threading
import time
from ctypes import wintypes
from datetime import datetime
from pathlib import Path

from PIL import ImageGrab

from taches import TACHES, controler, creer_modele

ICI = Path(__file__).parent
WORD = r"C:\Program Files\Microsoft Office\Root\Office16\WINWORD.EXE"
OPENSCREEN = Path(os.environ["LOCALAPPDATA"]) / "Programs/Openscreen/Openscreen.exe"
MAX_TOURS = 40
MAX_SECONDES = 300
# $ par million de jetons, relevés le 30/10/2026. Écriture cache : 1,25 fois l'entrée, supposé.
PRIX = {
    "claude-sonnet-5-5": {"in": 2.0, "out": 10.0, "lu": 0.20, "ecrit": 2.5},
    "claude-opus-5-5": {"in": 4.0, "out": 20.0, "lu": 0.20, "ecrit": 5.0},
    "claude-haiku-5-5": {"in": 0.10, "out": 0.50, "lu": 0.01, "ecrit": 0.125},
}
OUTILS = [{
    "type": "computer_toolset_20260801",
    "configs": {m: {"enabled": False} for m in ("left_mouse_down", "left_mouse_up", "hold_key", "middle_click")},
}]
ENV ={**os.environ, "DO_NOT_TRACK": "1"}

ctypes.WinDLL("shcore").SetProcessDpiAwareness(2)
user32 = ctypes.WinDLL("user32", use_last_error=True)
ULONG_PTR = ctypes.c_size_t
VK = {"return": 0x0D, "enter": 0x0D, "tab": 0x09, "escape": 0x1B, "esc": 0x1B, "backspace": 0x08,
      "delete": 0x2E, "home": 0x24, "end": 0x23, "page_up": 0x21, "pageup": 0x21, "page_down": 0x22,
      "pagedown": 0x22, "left": 0x25, "up": 0x26, "right": 0x27, "down": 0x28, "space": 0x20,
      "ctrl": 0x11, "control": 0x11, "shift": 0x10, "alt": 0x12, "win": 0x5B, "super": 0x5B,
      **{f"f{i}": 0x6F + i for i in range(1, 13)}}


class Arret(Exception):
    """Arrêt demandé par l'utilisateur."""


class KEYBDINPUT(ctypes.Structure):
    _fields_ = [("wVk", wintypes.WORD), ("wScan", wintypes.WORD), ("dwFlags", wintypes.DWORD),
                ("time", wintypes.DWORD), ("dwExtraInfo", ULONG_PTR)]


class MOUSEINPUT(ctypes.Structure):
    _fields_ = [("dx", wintypes.LONG), ("dy", wintypes.LONG), ("mouseData", wintypes.DWORD),
                ("dwFlags", wintypes.DWORD), ("time", wintypes.DWORD), ("dwExtraInfo", ULONG_PTR)]


class _UNION(ctypes.Union):
    _fields_ = [("ki", KEYBDINPUT), ("mi", MOUSEINPUT)]


class INPUT(ctypes.Structure):
    _fields_ = [("type", wintypes.DWORD), ("u", _UNION)]


def fenetres():
    trouvees = []

    @ctypes.WINFUNCTYPE(wintypes.BOOL, wintypes.HWND, wintypes.LPARAM)
    def rappel(hwnd, _):
        if user32.IsWindowVisible(hwnd):
            titre = ctypes.create_unicode_buffer(300)
            user32.GetWindowTextW(hwnd, titre, 300)
            pid = wintypes.DWORD()
            user32.GetWindowThreadProcessId(hwnd, ctypes.byref(pid))
            trouvees.append((hwnd, titre.value, pid.value))
        return True

    user32.EnumWindows(rappel, 0)
    return trouvees


def pid_premier_plan() -> int:
    pid = wintypes.DWORD()
    user32.GetWindowThreadProcessId(user32.GetForegroundWindow(), ctypes.byref(pid))
    return pid.value


def activer(hwnd):
    """Met la fenêtre devant, au départ de la tâche."""
    # Windows exige une saisie récente. F24 ne fait rien, alors qu'Alt ouvre les raccourcis du ruban.
    user32.keybd_event(0x87, 0, 0, 0)
    user32.keybd_event(0x87, 0, 2, 0)
    user32.SetForegroundWindow(hwnd)
    time.sleep(0.3)


class Surveillance(threading.Thread):
    """Ctrl+Alt+Q arrête tout."""

    def __init__(self):
        super().__init__(daemon=True)
        self.stop = threading.Event()

    def run(self):
        user32.RegisterHotKey(None, 1, 0x0001 | 0x0002, ord("Q"))
        msg = wintypes.MSG()
        while not self.stop.is_set():
            if user32.PeekMessageW(ctypes.byref(msg), None, 0, 0, 1) and msg.message == 0x0312:
                self.stop.set()
            time.sleep(0.02)


def trajet(depart, cible) -> list[tuple[int, int]]:
    """Trajet de souris : une courbe légère, qui accélère puis ralentit, en 0,35 à 0,9 s."""
    (x0, y0), (x1, y1) = depart, cible
    distance = math.hypot(x1 - x0, y1 - y0)
    duree = min(0.9, 0.35 + distance / 2000)
    pas = max(2, int(duree / 0.008))
    ecart = random.uniform(-0.12, 0.12) * distance
    cx = (x0 + x1) / 2 - ecart * (y1 - y0) / max(distance, 1)
    cy = (y0 + y1) / 2 + ecart * (x1 - x0) / max(distance, 1)
    points = []
    for i in range(1, pas + 1):
        t = i / pas
        t = t * t * (3 - 2 * t)
        points.append((round((1 - t) ** 2 * x0 + 2 * (1 - t) * t * cx + t * t * x1),
                       round((1 - t) ** 2 * y0 + 2 * (1 - t) * t * cy + t * t * y1)))
    return points


class Ecran:
    """L'écran principal entier, en pixels réels."""

    def __init__(self, surveillance, humain=False):
        self.surveillance = surveillance
        self.humain = humain
        self.premier_clic = None
        self.x, self.y = 0, 0
        self.w, self.h = user32.GetSystemMetrics(0), user32.GetSystemMetrics(1)

    def garde(self):
        if self.surveillance.stop.is_set():
            raise Arret("arrêt demandé")

    def capture(self) -> str:
        self.garde()
        image = ImageGrab.grab(bbox=(self.x, self.y, self.x + self.w, self.y + self.h), all_screens=True)
        tampon = io.BytesIO()
        image.save(tampon, "PNG")
        return base64.b64encode(tampon.getvalue()).decode()

    def _vers_ecran(self, coord):
        x, y = coord
        if not (0 <= x < self.w and 0 <= y < self.h):
            raise ValueError(f"coordonnées hors de l'écran : {coord}")
        return self.x + int(x), self.y + int(y)

    def _aller(self, cible):
        if not self.humain:
            user32.SetCursorPos(*cible)
            return
        p = wintypes.POINT()
        user32.GetCursorPos(ctypes.byref(p))
        for x, y in trajet((p.x, p.y), cible):
            self.garde()
            user32.SetCursorPos(x, y)
            time.sleep(0.008)

    def _bouton(self, bas, haut, coord, nombre=1, modificateurs=""):
        self.garde()
        if coord:
            self._aller(self._vers_ecran(coord))
            # Office ignore un clic sur un élément qu'il n'a pas encore vu survolé. Un geste lent déclenche
            # en plus l'aperçu en direct de Word : on attend qu'il soit passé.
            time.sleep(random.uniform(0.8, 1.0) if self.humain else 0.2)
        touches = [VK[m] for m in modificateurs.lower().split("+") if m]
        for vk in touches:
            user32.keybd_event(vk, 0, 0, 0)
        self.premier_clic = self.premier_clic or time.time()
        for _ in range(nombre):
            user32.mouse_event(bas, 0, 0, 0, 0)
            if self.humain:  # Un doigt reste enfoncé un instant.
                time.sleep(random.uniform(0.06, 0.1))
            user32.mouse_event(haut, 0, 0, 0, 0)
            time.sleep(0.03)
        for vk in reversed(touches):
            user32.keybd_event(vk, 0, 2, 0)

    def taper(self, texte: str):
        for car in texte:
            self.garde()
            if car == "\n":
                self.combo("return")
                continue
            for drapeau in (0x0004, 0x0004 | 0x0002):
                saisie = INPUT(1, _UNION(ki=KEYBDINPUT(0, ord(car), drapeau, 0, 0)))
                user32.SendInput(1, ctypes.byref(saisie), ctypes.sizeof(INPUT))
            if self.humain:
                time.sleep(random.uniform(0.05, 0.12) + (0.1 if car in " .,:(" else 0))
            else:
                time.sleep(0.008)

    def combo(self, texte: str):
        nom = texte.lower().strip()
        self.garde()
        codes = []
        for partie in nom.split("+"):
            if partie in VK:
                codes.append(VK[partie])
            elif len(partie) == 1:
                codes.append(user32.VkKeyScanW(ord(partie)) & 0xFF)
            else:
                raise ValueError(f"touche inconnue : {texte}")
        for vk in codes:
            user32.keybd_event(vk, 0, 0, 0)
        for vk in reversed(codes):
            user32.keybd_event(vk, 0, 2, 0)

    def executer(self, nom: str, e: dict) -> str | None:
        """Exécute une action. Renvoie une image pour screenshot et zoom, sinon None."""
        coord, mod = e.get("coordinate"), e.get("text", "")
        if nom == "screenshot":
            return self.capture()
        if nom == "zoom":
            x0, y0, x1, y1 = e["region"]
            self.garde()
            image = ImageGrab.grab(bbox=(self.x + x0, self.y + y0, self.x + x1, self.y + y1), all_screens=True)
            tampon = io.BytesIO()
            image.resize((self.w, int(self.w * (y1 - y0) / max(x1 - x0, 1)))).save(tampon, "PNG")
            return base64.b64encode(tampon.getvalue()).decode()
        if nom == "left_click":
            self._bouton(2, 4, coord, 1, mod)
        elif nom == "double_click":
            self._bouton(2, 4, coord, 2, mod)
        elif nom == "triple_click":
            self._bouton(2, 4, coord, 3, mod)
        elif nom == "right_click":
            self._bouton(8, 16, coord, 1, mod)
        elif nom == "mouse_move":
            self.garde()
            user32.SetCursorPos(*self._vers_ecran(coord))
        elif nom == "left_click_drag":
            self.garde()
            user32.SetCursorPos(*self._vers_ecran(e["start_coordinate"]))
            user32.mouse_event(2, 0, 0, 0, 0)
            time.sleep(0.1)
            user32.SetCursorPos(*self._vers_ecran(coord))
            time.sleep(0.1)
            user32.mouse_event(4, 0, 0, 0, 0)
        elif nom == "scroll":
            self.garde()
            if coord:
                user32.SetCursorPos(*self._vers_ecran(coord))
            sens = {"up": 1, "down": -1, "right": 1, "left": -1}[e["scroll_direction"]]
            drapeau = 0x0800 if e["scroll_direction"] in ("up", "down") else 0x1000
            user32.mouse_event(drapeau, 0, 0, sens * 120 * int(e.get("scroll_amount", 3)), 0)
        elif nom == "type":
            self.taper(e["text"])
        elif nom == "key":
            for _ in range(int(e.get("repeat", 1))):
                self.combo(e["text"])
        elif nom == "wait":
            fin = time.time() + min(float(e.get("duration", 1)), 10)
            while time.time() < fin:
                self.garde()
                time.sleep(0.1)
        elif nom == "cursor_position":
            p = wintypes.POINT()
            user32.GetCursorPos(ctypes.byref(p))
            raise LookupError(f"[{p.x - self.x}, {p.y - self.y}]")
        else:
            raise ValueError(f"action non prise en charge : {nom}")
        time.sleep(0.15)
        return None


class Enregistrement:
    def __init__(self, titre: str, projet: Path):
        self.evenements = []
        self.demarre = threading.Event()
        self.p = subprocess.Popen(
            [OPENSCREEN, "record", "--window", titre, "--project", projet, "--json"],
            stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True, encoding="utf-8", env=ENV)
        threading.Thread(target=self._lire, daemon=True).start()
        if not self.demarre.wait(45):
            self.arreter()
            raise RuntimeError(f"OpenScreen n'a pas démarré : {self.evenements[-3:]}")

    def _lire(self):
        for ligne in self.p.stdout:
            if ligne.startswith("{"):
                ev = json.loads(ligne)
                self.evenements.append(ev)
                if ev.get("event") == "log" and "started" in ev.get("message", "").lower():
                    self.demarre.set()

    def arreter(self) -> dict:
        try:
            self.p.stdin.write("stop\n")
            self.p.stdin.flush()
        except OSError:
            pass
        self.p.wait(120)
        time.sleep(0.2)
        return next((e for e in reversed(self.evenements) if e.get("event") == "done"), {})


def exporter(projet: Path, sortie: Path, zooms=False) -> dict:
    debut = time.time()
    r = subprocess.run([OPENSCREEN, "export", projet, "-o", sortie, "--quality", "good", "--json",
                        *(["--auto-zoom"] if zooms else [])],
                       capture_output=True, text=True, encoding="utf-8", env=ENV, timeout=600)
    fait = [json.loads(l) for l in r.stdout.splitlines() if l.startswith('{"event":"done"')]
    return {"secondes": round(time.time() - debut, 1), "reussi": r.returncode == 0 and bool(fait),
            "fichier": str(sortie), "octets": sortie.stat().st_size if sortie.exists() else 0}


def cout(usage, modele: str) -> float:
    p = PRIX[modele]
    return (usage["in"] * p["in"] + usage["out"] * p["out"] + usage["lu"] * p["lu"] + usage["ecrit"] * p["ecrit"]) / 1e6


def boucle_agent(client, modele, effort, consigne, ecran, journal, apres_action=None):
    systeme = (ICI / "prompts/pilote.md").read_text(encoding="utf-8")
    messages = [{"role": "user", "content": consigne}]
    usage = {"in": 0, "out": 0, "lu": 0, "ecrit": 0}
    debut, actions = time.time(), 0
    for tour in range(MAX_TOURS):
        if time.time() - debut > MAX_SECONDES:
            return {"statut": "ÉCHEC : délai dépassé", "tours": tour, "actions": actions, "usage": usage}
        ecran.garde()
        r = client.beta.messages.create(
            model=modele, max_tokens=16000, system=systeme, tools=OUTILS, messages=messages,
            cache_control={"type": "ephemeral"}, output_config={"effort": effort},
            betas=["server-side-fallback-2026-07-01"], fallbacks="default")
        u = r.usage
        usage["in"] += u.input_tokens
        usage["out"] += u.output_tokens
        usage["lu"] += u.cache_read_input_tokens or 0
        usage["ecrit"] += u.cache_creation_input_tokens or 0
        messages.append({"role": "assistant", "content": r.content})
        appels = [b for b in r.content if b.type == "tool_use"]
        journal({"tour": tour, "stop": r.stop_reason, "actions": [(b.name, b.input) for b in appels],
                 "secondes": round(time.time() - debut, 1)})
        if r.stop_reason == "refusal":
            return {"statut": "ÉCHEC : refus du modèle", "tours": tour, "actions": actions, "usage": usage}
        if not appels:
            texte = " ".join(b.text for b in r.content if b.type == "text").strip()
            journal({"reponse_finale": texte})
            return {"statut": texte.splitlines()[-1] if texte else "ÉCHEC : réponse vide",
                    "tours": tour + 1, "actions": actions, "usage": usage}
        resultats, panne = [], False
        for b in appels:
            base = {"type": "tool_result", "tool_use_id": b.id, "toolset_name": "computer"}
            if panne:
                resultats.append({**base, "is_error": True, "content": "Non exécuté : une action précédente a échoué."})
                continue
            actions += 1
            try:
                image = ecran.executer(b.name, b.input)
                if apres_action and image is None:
                    apres_action(b.name, b.input)
                contenu = "OK" if image is None else [
                    {"type": "image", "source": {"type": "base64", "media_type": "image/png", "data": image}}]
                resultats.append({**base, "content": contenu})
            except LookupError as position:
                resultats.append({**base, "content": position.args[0]})
            except (ValueError, KeyError) as erreur:
                panne = True
                resultats.append({**base, "is_error": True, "content": str(erreur)})
        if not panne and appels[-1].name not in ("screenshot", "zoom"):
            resultats[-1]["content"] = [{"type": "text", "text": "OK"}, {"type": "image", "source": {
                "type": "base64", "media_type": "image/png", "data": ecran.capture()}}]
        messages.append({"role": "user", "content": resultats})
    return {"statut": "ÉCHEC : trop de tours", "tours": MAX_TOURS, "actions": actions, "usage": usage}


def fermer_document(hwnd):
    """Ferme ce seul document : tes autres fichiers Word restent ouverts."""
    user32.PostMessageW(hwnd, 0x0010, 0, 0)
    time.sleep(3)
    if user32.IsWindow(hwnd):
        print("  document resté ouvert, sans doute une question d'enregistrement", flush=True)


def tache(index, client, args, surveillance, dossier):
    nom = f"tache{index + 1:02d}"
    rep = dossier / nom
    rep.mkdir(parents=True)
    doc = rep / f"{nom}.docx"
    creer_modele(doc)
    consigne = f"Dans le document {nom} ouvert dans Word : {TACHES[index][0]}"
    print(f"\n{nom} : {consigne}", flush=True)
    subprocess.Popen([WORD, "/q", doc])
    fenetre = None
    for _ in range(120):
        fenetre = next(((h, p) for h, t, p in fenetres() if t.lower().startswith(nom)), None)
        if fenetre:
            break
        time.sleep(0.5)
    if not fenetre:
        raise RuntimeError("fenêtre Word introuvable")
    hwnd = fenetre[0]
    activer(hwnd)
    ecran = Ecran(surveillance)
    time.sleep(1)
    (rep / "depart.png").write_bytes(base64.b64decode(ecran.capture()))
    projet = rep / f"{nom}.openscreen"
    fichier_journal = (rep / "journal.jsonl").open("a", encoding="utf-8")
    journal = lambda d: (fichier_journal.write(json.dumps(d, ensure_ascii=False, default=str) + "\n"), fichier_journal.flush())

    debut = time.time()
    video = Enregistrement(nom, projet)
    try:
        if args.dry_run:
            time.sleep(3)
            res = {"statut": "essai à blanc", "tours": 0, "actions": 0, "usage": {"in": 0, "out": 0, "lu": 0, "ecrit": 0}}
        else:
            res = boucle_agent(client, args.modele, args.effort, consigne, ecran, journal)
    finally:
        duree = round(time.time() - debut, 1)
        fin_video = video.arreter()
        if not surveillance.stop.is_set():
            (rep / "fin.png").write_bytes(base64.b64decode(ecran.capture()))
        fermer_document(hwnd)

    res |= {"tache": index + 1, "consigne": consigne, "secondes": duree, "cout_usd": round(cout(res["usage"], args.modele), 4),
            "video_s": round(fin_video.get("durationMs", 0) / 1000, 1), "controle": controler(index, doc)}
    res["export"] = exporter(projet, rep / f"{nom}.mp4") if projet.exists() else {"reussi": False}
    res["reussite"] = res["controle"]["reussi"] and res["controle"]["contenu_intact"] and res["export"]["reussi"]
    print(json.dumps({k: res[k] for k in ("statut", "secondes", "cout_usd", "reussite")}, ensure_ascii=False), flush=True)
    return res


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--taches", default="1-10")
    ap.add_argument("--modele", default="claude-sonnet-5-5", choices=PRIX)
    ap.add_argument("--effort", default="medium")
    ap.add_argument("--dry-run", action="store_true")
    args = ap.parse_args()
    debut, _, fin = args.taches.partition("-")
    indices = range(int(debut) - 1, int(fin or debut))
    client = None
    if not args.dry_run:
        import anthropic
        client = anthropic.Anthropic()
        client.models.retrieve(args.modele)  # Clé invalide : on s'arrête avant d'ouvrir Word.
    surveillance = Surveillance()
    surveillance.start()
    dossier = ICI / "resultats" / datetime.now().strftime("%Y%m%d-%H%M%S")
    dossier.mkdir(parents=True)
    resultats = []
    try:
        for i in indices:
            resultats.append(tache(i, client, args, surveillance, dossier))
            (dossier / "resume.json").write_text(json.dumps(resultats, ensure_ascii=False, indent=2), encoding="utf-8")
    except Arret as raison:
        print(f"\nARRÊT : {raison}")
    surveillance.stop.set()
    ok = sum(r["reussite"] for r in resultats)
    print(f"\n{ok}/{len(resultats)} tâches réussies, {sum(r['cout_usd'] for r in resultats):.2f} $ ; détails dans {dossier}")


if __name__ == "__main__":
    main()
