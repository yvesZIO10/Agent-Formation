# L'éditeur, dans un autre projet

Documents, présentations (avec leur mode présentation), schémas, fichiers Word et PowerPoint. DemoBox utilise ces mêmes
fichiers : il n'y a pas de copie. `editor-demo/` est un projet d'une page qui s'en sert, sans compte, sans serveur et sans IA :

```
npx vite editor-demo
```

## Ce que le projet fournit

| Quoi | Comment |
| --- | --- |
| Le texte à ouvrir (Markdown) | `content` |
| Quoi faire quand il change, quand on enregistre | `onChange(texte)`, `onSave()` (Ctrl+S dans un document) |
| Où envoyer les images | `onUploadImage(fichier)`, qui rend leur adresse |
| Un nom d'espace, qui range les schémas gardés dans le navigateur et montre les boutons de schémas | `workspaceId` |
| Les couleurs | les variables `--ds-*`, après `css/editor.css` |
| La langue | `window.locale = { code, messages }`, avant de charger l'éditeur ; sans cela, l'anglais |
| Les messages « fichier prêt » | un `<Toaster />` de `sonner` dans la page |

L'IA est en option : `assist` pour réécrire un passage d'un document ou d'une diapositive, `onToggleAi` pour le bouton
« Demander à l'IA » des présentations, `generateVisual` pour les schémas. Sans `assist` ni `onToggleAi`, leurs boutons
n'apparaissent pas ; sans `generateVisual`, le schéma est tiré des lignes du texte.
Les services communs à toutes les pages (`generateVisual`, bibliothèque de schémas, couleurs de l'entreprise) se donnent une
fois avec `configureEditor` : voir `host.js`, et `product/editor-host.js` pour ce que fait DemoBox.

## La règle

Rien ici ne connaît DemoBox. Les seuls fichiers partagés sont dans la liste de `scripts/check-editor-module.mjs`, que la CI
exécute. Restent dans DemoBox : le partage, les versions, l'assistant, les commentaires enregistrés, le PDF fait par le serveur.
