# DemoBox Copilote — Extension Chrome / Edge (Manifest V3)

Extension navigateur *In-The-Flow* pour guider vos collaborateurs pas à pas directement sur les outils métier autorisés par votre entreprise, **sans aucune capture d'écran**.

## Garanties sécurité & confidentialité
- **Liste blanche stricte** : l'extension reste totalement inerte sur tout domaine non autorisé par l'administrateur DemoBox (aucun appel réseau sortant).
- **Zéro capture d'écran** : aucune permission `captureVisibleTab` ni `desktopCapture` dans `manifest.json`.
- **Zéro fuite de PII** : les paramètres d'URL (`?token=...`), identifiants numériques, UUID et e-mails sont nettoyés localement avant tout envoi. Les champs sensibles (`password`, paiement, `data-pii`) ne sont jamais lus ni surlignés.
- **Clé personnelle révocable** : authentification par jeton scopé `dbx_cop_…` (haché SHA-256 côté serveur), révocable en un clic depuis DemoBox.

## Installation rapide (Chrome / Edge)
1. Ouvrez `chrome://extensions` (ou `edge://extensions`) et activez le **Mode développeur**.
2. Cliquez sur **Charger l'extension non empaquetée** et sélectionnez le dossier `copilot-extension/`.
3. Cliquez sur l'icône **DemoBox Copilote**, saisissez l'adresse de votre espace DemoBox et votre clé personnelle générée dans **Suivi › Copilote**.

## Tests unitaires
```bash
node --test copilot-extension/tests/policy.test.mjs
```
