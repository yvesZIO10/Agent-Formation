"""Les 10 tâches Word de l'étape 0, le document de départ et le contrôle de chaque résultat."""
from pathlib import Path

from docx import Document
from docx.enum.section import WD_ORIENT
from docx.oxml.ns import qn

TITRES = ("Heading 1", "Titre 1")
TWIPS_MARGE_ETROITE = 0.5  # pouces


def creer_modele(chemin: Path) -> None:
    doc = Document()
    doc.add_paragraph("Rapport mensuel")
    doc.add_paragraph("La société a progressé ce mois-ci et la société prépare son budget.")
    doc.add_paragraph("Chaque service de la société a transmis ses chiffres.")
    doc.add_heading("Activité", level=2)
    doc.add_paragraph("Ventes")
    doc.add_paragraph("Achats")
    doc.add_paragraph("Stocks")
    doc.add_heading("Perspectives", level=2)
    doc.add_paragraph("Le prochain point aura lieu en décembre.")
    doc.save(chemin)


def _paragraphe(doc, debut: str):
    return next((p for p in doc.paragraphs if p.text.startswith(debut)), None)


def _xml_pieds(doc) -> str:
    return "".join(s.footer._element.xml for s in doc.sections)


def titre(doc, _):
    p = _paragraphe(doc, "Rapport mensuel")
    return p is not None and p.style.name in TITRES


def gras(doc, _):
    p = _paragraphe(doc, "La société a progressé")
    return p is not None and bool(p.runs) and all(r.bold or r.style.font.bold for r in p.runs)


def tableau(doc, _):
    if not doc.tables:
        return False
    t = doc.tables[-1]
    entetes = [c.text.strip() for c in t.rows[0].cells]
    return len(t.rows) == 3 and len(t.columns) == 4 and entetes == ["Nom", "Service", "Date", "Statut"]


def remplacer(doc, _):
    texte = "\n".join(p.text for p in doc.paragraphs)
    return "société" not in texte and texte.count("entreprise") == 3


def puces(doc, _):
    return all(
        (p := _paragraphe(doc, nom)) is not None and p._p.find(f".//{qn('w:numPr')}") is not None
        or (p is not None and "List" in p.style.name or p is not None and "Liste" in p.style.name)
        for nom in ("Ventes", "Achats", "Stocks")
    )


def pagination(doc, _):
    return "PAGE" in _xml_pieds(doc)


def sommaire(doc, _):
    return "TOC" in doc.element.body.xml


def paysage(doc, _):
    s = doc.sections[0]
    return s.orientation == WD_ORIENT.LANDSCAPE and abs(s.left_margin.inches - TWIPS_MARGE_ETROITE) < 0.02


def entete(doc, _):
    return any("Confidentiel" in p.text for s in doc.sections for p in s.header.paragraphs)


def pdf(_, chemin: Path):
    sortie = chemin.with_suffix(".pdf")
    return sortie.exists() and sortie.stat().st_size > 0


TACHES = [
    ("Applique le style Titre 1 au premier paragraphe, « Rapport mensuel ».", titre),
    ("Mets en gras tout le paragraphe qui commence par « La société a progressé ».", gras),
    ("À la fin du document, insère un tableau de 3 lignes et 4 colonnes. "
     "Écris Nom, Service, Date et Statut dans les cellules de la première ligne.", tableau),
    ("Remplace le mot « société » par « entreprise » dans tout le document.", remplacer),
    ("Transforme les trois lignes Ventes, Achats et Stocks en liste à puces.", puces),
    ("Ajoute une numérotation des pages en bas de page, centrée.", pagination),
    ("Insère une table des matières automatique juste après le paragraphe « Rapport mensuel ».", sommaire),
    ("Passe le document en orientation paysage avec des marges étroites.", paysage),
    ("Ajoute le texte « Confidentiel » dans l'en-tête du document.", entete),
    ("Enregistre aussi ce document au format PDF, dans le même dossier et sous le même nom.", pdf),
]


def controler(index: int, chemin: Path) -> dict:
    """Vérifie la tâche, et que le contenu d'origine n'a pas été abîmé."""
    doc = Document(chemin)
    intact = _paragraphe(doc, "Le prochain point") is not None
    return {"reussi": bool(TACHES[index][1](doc, chemin)), "contenu_intact": intact}


if __name__ == "__main__":
    import tempfile

    with tempfile.TemporaryDirectory() as dossier:
        modele = Path(dossier) / "modele.docx"
        creer_modele(modele)
        for i, (consigne, _) in enumerate(TACHES):
            assert not controler(i, modele)["reussi"], consigne
        assert controler(0, modele)["contenu_intact"]
    print("controles OK : aucune tache n'est reussie sur le document de depart")
