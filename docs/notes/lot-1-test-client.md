# Lot 1 : fiche de test client

**But :** une commande démarre tout. Tu inscris une entreprise, tu paies en mode test, tu crées 3 équipes et tu invites 15 membres en moins de 15 minutes.

## Avant de commencer

- Docker Desktop est lancé.
- Tu as ta clé secrète de test Paystack (`sk_test_...`), dans ton tableau de bord Paystack.
- Tu ne me transmets jamais cette clé : tu la saisis toi-même à l'étape 2.
- Tu prépares 15 adresses e-mail. Elles peuvent être inventées : en local, tous les e-mails arrivent dans Mailpit.

Lance le chronomètre à l'étape 1.

## Parcours

1. Ouvre Git Bash dans `web/`, puis lance :

   ```bash
   bash scripts/first-start.sh
   ```

   La commande affiche à la fin les adresses, l'identifiant et le mot de passe du super-admin. Il n'y a rien d'autre à configurer.

2. Connecte-toi au super-admin, ouvre http://127.0.0.1:8000/admin/settings/payments/paystack et enregistre ta clé `sk_test_`.

3. Dans une autre fenêtre, inscris ton entreprise sur http://127.0.0.1:8000/signup.

4. Dans **Abonnement**, choisis le plan Equipe. Le plan Essentiel plafonne à 10 membres. Paie avec une carte de test Paystack. Reviens sur l'application, puis vérifie que l'abonnement est actif et que le reçu existe.

5. Dans **Équipes**, crée 3 équipes.

6. Dans **Invitations**, colle les 15 adresses et envoie. Chaque ligne doit afficher son résultat.

7. Arrête le chronomètre et note le temps.

8. Ouvre http://127.0.0.1:8025, clique une invitation dans une fenêtre privée, crée le compte et regarde ce que voit un apprenant.

## Ce que je te demande de regarder

- Le parcours est-il clair sans explication ?
- La page Paystack accepte-t-elle le franc CFA, et le montant affiché est-il le bon ?
- Tes essais de mobile money, si Paystack te propose ce mode en test.
- Les textes, l'aspect des écrans et le rendu au téléphone.

## Si quelque chose bloque

Note l'étape et ce que tu vois à l'écran. Le journal de l'application s'obtient avec :

```bash
docker compose logs app
```

Pour tout arrêter :

```bash
docker compose down
```
