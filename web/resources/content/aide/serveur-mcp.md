---
title: Connecter le Serveur MCP DemoBox
description: Relier les assistants IA externes de votre entreprise à votre base vérifiée DemoBox via OAuth 2.1 + PKCE ou clé personnelle.
order: 8
---
Le **Serveur MCP DemoBox** (`/mcp`, disponible sur les forfaits **Pro** et **Entreprise**) permet aux assistants IA externes de votre entreprise d'interroger vos formations, procédures et tutoriels vérifiés.

## Connexion sécurisée

1. **Via OAuth 2.1 + PKCE (`S256`)** : indiquez l'URL `https://votre-domaine/mcp` dans votre client MCP compatible. Une page de consentement scopée par entreprise s'ouvre pour autoriser l'accès.
2. **Via clé dédiée** : depuis **Configuration › Sécurité & accès (SSO / SCIM / MCP)**, créez une clé `dbx_mcp_…` hachée en base, affichée une seule fois et révocable instantanément.

## Garanties de sécurité

- **Forfait Pro** : accès en **lecture seule vérifiée** (recherche dans la base, formations, tutoriels, indicateurs de valeur).
- **Forfait Entreprise** : lecture vérifiée + préparation de **demandes de tutoriels en brouillon uniquement** — aucune formation ni vidéo n'est jamais lancée ou publiée sans validation humaine.
- Chaque appel est tracé dans le **journal d'audit signé HMAC** et décompté de votre **Crédit Unifié**.
