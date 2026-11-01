"""Contrôle du banc sans API : accents, Ctrl+S, capture et arrêt d'urgence."""
import base64
import subprocess
import tempfile
import time
from pathlib import Path

from docx import Document

import run
from taches import creer_modele

TEXTE = "Été à Noël : ça coûte 5 € !"


def main():
    surveillance = run.Surveillance()
    surveillance.start()
    with tempfile.TemporaryDirectory() as dossier:
        doc = Path(dossier) / "controle.docx"
        creer_modele(doc)
        subprocess.Popen([run.WORD, "/q", doc])
        for _ in range(120):
            fenetre = next(((h, p) for h, t, p in run.fenetres() if t.lower().startswith("controle")), None)
            if fenetre:
                break
            time.sleep(0.5)
        hwnd, pid = fenetre
        run.activer(hwnd)
        assert run.pid_premier_plan() == pid, "Word n'a pas pris le premier plan : test annulé"
        ecran = run.Ecran(surveillance)
        ecran.executer("key", {"text": "ctrl+end"})
        ecran.executer("key", {"text": "Return"})
        ecran.executer("type", {"text": TEXTE})
        Path(__file__).with_name("controle.png").write_bytes(base64.b64decode(ecran.capture()))
        ecran.executer("key", {"text": "ctrl+s"})
        time.sleep(2.5)

        for vk in (0x11, 0x12, ord("Q")):
            run.user32.keybd_event(vk, 0, 0, 0)
        for vk in (ord("Q"), 0x12, 0x11):
            run.user32.keybd_event(vk, 0, 2, 0)
        debut = time.time()
        while not surveillance.stop.is_set() and time.time() - debut < 2:
            time.sleep(0.01)
        assert surveillance.stop.is_set(), "Ctrl+Alt+Q sans effet"
        print(f"arret d'urgence en {time.time() - debut:.3f} s")
        try:
            ecran.garde()
        except run.Arret:
            pass
        else:
            raise AssertionError("les actions continuent après l'arrêt")

        run.fermer_document(hwnd)
        texte = "\n".join(p.text for p in Document(doc).paragraphs)
        assert TEXTE in texte, texte
    print("entrees OK")


if __name__ == "__main__":
    main()
