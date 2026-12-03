#!/usr/bin/env python3
"""Une image pour le film en cours, par le générateur d'images de la plateforme.

Ce fichier remplace `core/image/gen_image.py` de la bibliothèque dans l'atelier (Dockerfile) : mêmes arguments, mêmes
codes de sortie, même fichier écrit, mais l'image vient de la plateforme au lieu du Codex CLI. La demande passe par le
relais du facteur (atelier.mjs), sur la machine même : la clé du générateur ne quitte jamais la plateforme.

  gen_image.py --check
  gen_image.py "<prompt>" [--aspect 16:9] [--ref <image> ...] [--edit] [--out <dir>] [--name <base>] [--retries 1] [--timeout 480]
      Écrit <out>/<name>_<date-heure>.png et affiche son chemin.

La plateforme dessine au format demandé, ou au plus proche que son modèle connaît ; s'il reste un écart de plus de
5 %, l'image est recadrée au centre au format exact (le dire sur la sortie d'erreur), plutôt que rendue fausse.

Codes de sortie : 0 ok · 2 pas d'image · 4 réglage (relais absent, référence manquante).
"""
import argparse
import base64
import json
import os
import subprocess
import sys
import time
import urllib.error
import urllib.request

RELAIS = os.environ.get("FILM_IMAGE_RELAY", "http://127.0.0.1:8090")


def appel(chemin, corps=None, delai=30):
    donnees = None if corps is None else json.dumps(corps).encode()
    requete = urllib.request.Request(RELAIS + chemin, data=donnees, headers={"Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(requete, timeout=delai) as reponse:
            return reponse.status, json.loads(reponse.read() or b"{}")
    except urllib.error.HTTPError as erreur:
        try:
            return erreur.code, json.loads(erreur.read() or b"{}")
        except ValueError:
            return erreur.code, {}
    except OSError as erreur:
        return 0, {"message": str(erreur)}


def taille(fichier):
    sortie = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "v:0", "-show_entries", "stream=width,height",
                             "-of", "csv=p=0:s=x", fichier], capture_output=True, text=True).stdout.strip()
    largeur, hauteur = sortie.split("x")[:2]
    return int(largeur), int(hauteur)


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("prompt", nargs="?")
    ap.add_argument("--check", action="store_true")
    ap.add_argument("--aspect")
    ap.add_argument("--ref", action="append", default=[])
    ap.add_argument("--edit", action="store_true")
    ap.add_argument("--out", default=".")
    ap.add_argument("--name", default="image")
    ap.add_argument("--reasoning", default="low", help="sans effet ici : gardé pour les commandes de la bibliothèque")
    ap.add_argument("--retries", type=int, default=1)
    ap.add_argument("--timeout", type=int, default=480)
    a = ap.parse_args()

    if a.check:
        statut, corps = appel("/check")
        if statut == 200:
            print("✓ générateur d'images de la plateforme joignable. La première image confirme qu'il répond.")
            return 0
        print(f"✗ pas de générateur d'images pour ce film ({statut or 'relais absent'} {corps.get('message', '')})", file=sys.stderr)
        return 4
    if not a.prompt:
        ap.error("un prompt est attendu (ou --check)")
    for ref in a.ref:
        if not os.path.isfile(ref):
            print(f"reference not found: {ref}", file=sys.stderr)
            return 4
    if a.edit and not a.ref:
        print("--edit needs the image to edit as the first --ref", file=sys.stderr)
        return 4
    voulu = None
    if a.aspect:
        try:
            largeur, hauteur = (float(x) for x in a.aspect.split(":"))
            voulu = largeur / hauteur
        except ValueError:
            print(f"bad --aspect: {a.aspect}", file=sys.stderr)
            return 4

    prompt = a.prompt
    if a.edit:
        prompt = "Edit the first reference image: change only what follows and keep everything else as it is.\n" + prompt
    if a.aspect:
        prompt = f"Aspect ratio {a.aspect} (width:height).\n" + prompt
    refs = [base64.b64encode(open(r, "rb").read()).decode() for r in a.ref]

    os.makedirs(a.out, exist_ok=True)
    cible = os.path.abspath(os.path.join(a.out, f"{a.name}_{time.strftime('%Y%m%d-%H%M%S')}.png"))
    brut = cible + ".recu"
    dernier = ""
    for _ in range(a.retries + 1):
        statut, corps = appel("/image", {"prompt": prompt, "aspect": a.aspect or "16:9", "references": refs}, a.timeout)
        if statut != 200 or not corps.get("image"):
            dernier = f"{statut or 'relais absent'} {corps.get('message', '')}".strip()
            if statut in (0, 404, 422):   # rien à réessayer : pas de relais, film fini, demande refusée ou quota d'images atteint
                break
            continue
        octets = base64.b64decode(corps["image"])
        if len(octets) < 8192:
            dernier = "image de moins de 8 Ko"
            continue
        with open(brut, "wb") as f:
            f.write(octets)
        # Toujours un PNG, quel que soit le format rendu par le générateur.
        subprocess.run(["ffmpeg", "-loglevel", "error", "-y", "-i", brut, "-frames:v", "1", cible], check=True)
        os.remove(brut)
        if voulu is None:
            print(cible)
            return 0
        largeur, hauteur = taille(cible)
        if abs(largeur / hauteur - voulu) / voulu > 0.05:
            # Le modèle n'a pas ce format : on garde le centre, au format exact. Redemander donnerait la même image.
            if largeur / hauteur > voulu:
                coupe = f"crop={int(hauteur * voulu) // 2 * 2}:{hauteur}"
            else:
                coupe = f"crop={largeur}:{int(largeur / voulu) // 2 * 2}"
            subprocess.run(["ffmpeg", "-loglevel", "error", "-y", "-i", cible, "-vf", coupe, "-frames:v", "1", brut + ".png"], check=True)
            os.replace(brut + ".png", cible)
            print(f"cropped to {a.aspect} from {largeur}x{hauteur}: check that nothing important sat at the edges", file=sys.stderr)
        print(cible)
        return 0
    print(f"no image: {dernier}", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main())
