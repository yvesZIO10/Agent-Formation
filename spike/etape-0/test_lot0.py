"""Contrôles du lot 0 sans toucher à la souris : comparaison d'écran et modèles de départ."""
import tempfile
from pathlib import Path

from PIL import Image, ImageDraw

import lot0


def essai_deroule(reponses, etapes):
    """Rejoue `deroule` avec des vues écrites d'avance et renvoie l'arrêt et les actions faites."""
    vues = iter(reponses)
    faites = []
    arret = lot0.deroule(etapes, lambda fait, suivante: next(vues), lambda etape, vue: faites.append(etape["action"]))
    return arret, faites


def controles_guide():
    ok = {"conforme": True, "pret": True, "raison": ""}
    non = {"conforme": False, "pret": True, "raison": "effet absent"}
    bloque = {"conforme": True, "pret": False, "raison": "mauvaise cellule"}
    clic, texte = {"action": "left_click"}, {"action": "type"}

    assert essai_deroule([ok, ok, ok], [clic, texte]) == (None, ["left_click", "type"])
    arret, faites = essai_deroule([bloque], [texte])
    assert arret["avant"] and not faites, "rien ne doit partir si l'écran n'est pas celui attendu"
    arret, faites = essai_deroule([ok, bloque], [clic, texte])
    assert arret["etape"] == 2 and faites == ["left_click"]
    arret, faites = essai_deroule([ok, non, ok, ok], [clic])
    assert arret is None and faites == ["left_click", "left_click"], "un clic sans effet se refait une fois"
    arret, faites = essai_deroule([ok, non, ok, non], [clic])
    assert arret["etape"] == 1 and len(faites) == 2
    arret, faites = essai_deroule([ok, non, bloque], [clic])
    assert arret["etape"] == 1 and len(faites) == 1, "rien ne se refait si l'écran relu ne s'y prête plus"
    arret, faites = essai_deroule([ok, non], [texte])
    assert arret["etape"] == 1 and faites == ["type"], "du texte ne se retape jamais"


def main():
    controles_guide()
    base = Image.new("RGB", (1600, 900), "white")
    ImageDraw.Draw(base).text((100, 100), "Enregistrer", fill="black")

    assert lot0.ecart(base, base.copy())[0] == 0

    curseur_texte = base.copy()
    ImageDraw.Draw(curseur_texte).line([(600, 300), (600, 318)], fill="black", width=1)
    assert lot0.ecart(base, curseur_texte)[0] < lot0.SEUIL_ECART, "un curseur de texte ne doit pas arrêter le rejeu"

    bouton = base.copy()
    ImageDraw.Draw(bouton).rectangle([500, 300, 530, 320], fill="black")
    mesure, position = lot0.ecart(base, bouton)
    assert mesure > lot0.SEUIL_ECART and position == (480, 300), (mesure, position)

    avatar = base.copy()
    ImageDraw.Draw(avatar).rectangle([1500, 5, 1540, 45], fill="red")
    assert lot0.ecart(base, avatar)[0] == 0, "la barre de titre doit être ignorée"

    defilement = base.copy()
    ImageDraw.Draw(defilement).rectangle([1585, 200, 1595, 500], fill="gray")
    assert lot0.ecart(base, defilement)[0] == 0, "la barre de défilement doit être ignorée"

    assert lot0.ecart(base, base.resize((1280, 720)))[0] == 1.0

    with tempfile.TemporaryDirectory() as dossier:
        racine = Path(dossier)
        lot0.modele_excel(racine / "budget.xlsx")
        assert not lot0.controle_excel(racine / "budget.xlsx")
        lot0.modele_word(racine / "tache.docx")
        assert not lot0.controle_word(racine / "tache.docx")
        lot0.modele_access(racine / "formation.accdb")
        assert "Traore|Bouake" in lot0.lignes_access(racine / "formation.accdb")
        assert "Dupont|Abidjan" not in lot0.lignes_access(racine / "formation.accdb")
    print("lot 0 : controles OK")


if __name__ == "__main__":
    main()
