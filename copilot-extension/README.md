# DemoBox Copilote — Extension Chrome / Edge (Manifest V3)

Extension navigateur *In-The-Flow* pour guider vos collaborateurs pas à pas directement sur les outils métier autorisés par votre entreprise, **sans aucune capture d'écran**.

## Garanties sécurité & confidentialité
- **Liste blanche stricte** : l'extension reste totalement inerte sur tout domaine non autorisé par l'administrateur DemoBox (aucun appel réseau sortant).
- **Zéro capture d'écran** : aucune permission `captureVisibleTab` ni `desktopCapture` dans `manifest.json`.
- **Zéro fuite de PII** : les paramètres d'URL (`?token=...`), identifiants numériques, UUID et e-mails sont nettoyés localement avant tout envoi. Les champs sensibles (`password`, paiement, `data-pii`) ne sont jamais lus ni surlignés.
- **Clé personnelle révocable** : authentification par jeton scopé `dbx_cop_…` (haché SHA-256 côté serveur), révocable en un clic depuis DemoBox.

## Agent dans Chrome (créateurs)
L'agent de DemoBox ouvre et pilote ses propres onglets, dans un groupe orange « DemoBox », avec les comptes déjà connectés du créateur. Les autres onglets restent hors d'atteinte.
- **À l'activation**, Chrome demande au créateur l'accès aux sites et le pilotage des onglets. Sans l'accès aux sites, l'agent ne peut pas lire les pages.
- **Un clic, un texte ou une touche se fait en deux temps** : l'extension décrit d'abord ce que le geste touche et ce qu'il enverrait (`inspect`), puis le fait sur ce même élément. Si la page a changé entre-temps, rien n'est fait.
- **L'extension ne décide de rien** : c'est le serveur qui retient ce qui envoie, paie, supprime ou valide, et attend l'accord du créateur (`web/src/Conversation/Application/EngagingGesture.php`). Une règle change donc sans nouvelle version.
- **Mots de passe, codes et cartes bancaires** ne sont ni lus ni écrits.
- Avant la version 1.3.0, l'extension ne savait pas décrire un geste : le serveur ne lui laisse qu'ouvrir et lire des pages (`ChromeAgentBridge::GESTURES_SINCE`).

## Installation rapide (Chrome / Edge)
1. Ouvrez `chrome://extensions` (ou `edge://extensions`) et activez le **Mode développeur**.
2. Cliquez sur **Charger l'extension non empaquetée** et sélectionnez le dossier `copilot-extension/`.
3. Cliquez sur l'icône **DemoBox Copilote**, saisissez l'adresse de votre espace DemoBox et votre clé personnelle générée dans **Suivi › Copilote**.

## Tests
```bash
node --test copilot-extension/tests/policy.test.mjs
```
`tests/gestures.test.mjs` charge l'extension dans un vrai Chromium (`CHROMIUM_PATH` et `playwright-core`). La CI le lance dans l'image du navigateur cloud ; ailleurs, il est ignoré.
