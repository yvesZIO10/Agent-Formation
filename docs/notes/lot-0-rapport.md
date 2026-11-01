# Lot 0 : rapport sur le rejeu

Essais des 31/10 et 01/11/2026 sur le PC du fondateur, avec 6 logiciels : Word, Excel, Access, WinSCP, ChatGPT et ERPNext.

## Résultat

**Le rejeu à l'aveugle échoue, le rejeu guidé atteint le seuil : 58 rejeux réussis sur 60, soit 9,7 sur 10.** ChatGPT reste à 8 sur 10, sous le seuil de 9 si on le lit logiciel par logiciel.

| Logiciel | À l'aveugle, 31/10 | Guidé, série finale du 01/11 |
| --- | --- | --- |
| Excel | 8 sur 20 | 10 sur 10 |
| Word | 4 sur 20 | 10 sur 10 |
| Access | 0 sur 20 | 10 sur 10 |
| WinSCP | 3 sur 10 | 10 sur 10 |
| ERPNext | 2 sur 10 | 10 sur 10 |
| ChatGPT | 0 sur 10 | 8 sur 10 |
| **Total** | **17 sur 90** | **58 sur 60** |

La série finale a tourné avec le même code et les mêmes scénarios pour tous les logiciels.

- **Contrôle des fichiers :** 30 sur 30 corrects sur Word, Excel et Access.
- **Écrans de fin :** relus à la main pour WinSCP et ERPNext, tous conformes. Sur ChatGPT, l'écran de fin ressemble au départ : ce sont les journaux d'étapes qui montrent le passage par les paramètres.
- **Vidéos :** 6 exportées, une par logiciel. Elles restent à juger par le fondateur.
- **Coût par rejeu :** environ 0,003 $ estimés. La série de 60 a coûté 0,18 $.
- **Durée moyenne :** 26 s, dont 16 s passées à regarder l'écran. Ces attentes sont dans la vidéo brute et devront être coupées au montage (lot 5).
- **Coût API du lot :** environ 2,7 $ estimés, dont 1,34 $ pour le rejeu à l'aveugle.

## Comment marche le rejeu guidé

1. **Le parcours brut est nettoyé.** Sonnet 5.5 relit l'exploration et écrit un scénario court : Excel passe de 17 à 6 étapes, Access de 32 à 7.
2. **Chaque étape est décrite en mots :** la cible, l'état attendu avant d'agir et l'état attendu après.
3. **Haiku 5.5 regarde une fois par étape.** Il vérifie l'étape faite, contrôle que la suivante peut partir et localise la cible.
4. **Si l'écran ne correspond pas, le rejeu s'arrête.** Un clic ou une touche sans effet se refait une seule fois, après relecture de l'écran. Du texte ne se retape jamais.

## Ce qui a fait échouer le rejeu à l'aveugle

- **L'écran n'est jamais identique :** avatar, barre de défilement, colonne surlignée par la souris.
- **La disposition change,** comme la fenêtre de WinSCP.
- **Le logiciel n'est pas synchrone,** et le contenu évolue sur ChatGPT et ERPNext.

**Le cas le plus grave est Access :** une touche perdue a écrit « DupontAbidjan » dans le champ Nom. Le rejeu guidé a réussi 10 fois sur 10 sur cette même tâche.

## Ce que les essais guidés ont appris

- **Il faut laisser à Office le temps de voir la souris.** Un clic parti à l'instant où elle arrive fermait le menu sans rien appliquer. Une pause de 0,2 s a réglé le problème.
- **Haiku doit réfléchir.** Sans réflexion, il lisait mal une ligne sélectionnée : 0 sur 4 sur un cas à réponse connue, contre 4 sur 4 avec réflexion.
- **Un critère doit se juger sur une seule capture.** Un enregistrement ne se voit pas, et une page en paysage se voit mal.
- **Un critère ne doit citer rien de variable :** nom de fichier, numéro généré, brouillon.

## Sécurité

- **Un faux succès a eu lieu dans une série précédente.** Sur Word, le regard a validé l'écran alors que les marges n'avaient pas changé, et seul le contrôle du fichier l'a vu. Il n'y en a eu aucun sur les 30 fichiers de la série finale, mais **le regard seul ne suffit pas à prouver le résultat.**
- **Changement réel de données :** sur Excel, où une ligne avait été insérée, le rejeu s'est arrêté avant d'agir aux 4 essais.
- **Changement mineur sur Word :** sur 4 essais, 1 a fini correctement, 3 se sont arrêtés, et aucun n'a produit de résultat faux. Deux arrêts ont une autre cause que la note ajoutée.
- **Imprévu réel :** une fenêtre de mise à jour d'ERPNext a arrêté le rejeu à raison. Je l'ai fermée une fois à la main, sans rien installer. Le produit devra permettre des étapes facultatives pour ce genre de fenêtre.

## Gestes humains (01/11/2026, après le retour du fondateur)

Le test client a montré que les vidéos faisaient « computer use ». Le rejeu reçoit donc une option de gestes humains : souris en courbe, arrêt sur la cible, clic d'une durée réelle et frappe irrégulière. Le montage coupe les attentes du regard et ajoute les zooms d'OpenScreen. Les vidéos passent d'environ 40 s à 14 à 20 s.

| Logiciel | Gestes humains, série complète | Après correction |
| --- | --- | --- |
| Excel | 10 sur 10 | Non rejoué |
| Word | 5 sur 10 | 8 sur 10 |
| Access | 10 sur 10 | Non rejoué |
| WinSCP | 9 sur 10 | Non rejoué |
| ChatGPT | 9 sur 10 | Non rejoué |
| ERPNext | 10 sur 10 | Non rejoué |
| **Total** | **53 sur 60** | |

La correction porte l'arrêt de la souris sur la cible à environ 1 s. Les deux colonnes ne s'additionnent pas : seul Word a été rejoué avec ce réglage.

- **Sécurité :** tous les fichiers des rejeux arrivés au bout sont corrects, soit 33 sur 33 sur la série complète et le rejeu Word. Les 7 échecs de la série et les 2 du rejeu Word sont des arrêts, dont une saisie incomplète sur WinSCP, repérée juste après la frappe (« deexample.com »).
- **Changement de données :** Excel s'arrête avant d'agir. Word a fini correctement avec la note ajoutée.
- **Ce qui reste fragile :** le menu Marges de Word. Un clic ferme encore parfois le menu sans rien appliquer. L'aperçu en direct explique sans doute une partie des échecs, mais la cause n'est pas entièrement trouvée.
- **Prix de la fiabilité :** avec des gestes lents, le rejeu passe de 26 s à environ 31 s de moyenne, avant coupes.

**Prise continue :** le fondateur a vu des morceaux collés. Aucun mouvement de souris n'avait été retiré : c'est le saut dans le temps pendant que l'écran change qui donnait cette impression. Seuls le début et la fin sont maintenant coupés, et les attentes sont accélérées jusqu'à 16 fois. Sur 5 vidéos remontées, les changements d'image nets passent de 25 à 5. Les 4 d'ERPNext sont de vrais changements d'écran (liste de la barre d'adresse, fenêtre client). Celui de WinSCP n'est pas contrôlé. Les vidéos durent 12 à 22 s. Cette mesure compte les sauts d'image : la sensation reste à juger par le fondateur.

**Recommandation :** ne pas chercher 100 % au geste près. Comme un échec s'arrête sans rien produire, le produit peut relancer la prise depuis le départ, et seule une prise réussie donne une vidéo. Cette reprise automatique n'est ni codée ni mesurée : elle est à prévoir au lot 2.

**Critère ajouté au plan :** la vidéo doit donner l'impression d'un collègue qui montre le logiciel. Le fondateur en est seul juge.

## Limites

- **Le résultat est sans doute optimiste.** J'ai corrigé les critères sur ces mêmes tâches. Il faudra le vérifier sur des tâches nouvelles au lot 2.
- **11 critères ont été corrigés à la main,** sur Word surtout. La validation humaine du scénario reste donc indispensable.
- **Word utilise un seuil en pixels** (texte à moins de 90 px du bord) : il dépend du zoom.
- **Les arrêts de ChatGPT :** à 2 reprises, le clic sur Paramètres a refermé le menu sans ouvrir la page. Le rejeu s'est arrêté, mais je n'ai pas trouvé la cause.
- **Une console noire est apparue seule** sur le PC pendant un essai WinSCP et un essai Word. Elle n'a rien faussé, mais un vol de focus peut envoyer du texte ailleurs.
- **La machine virtuelle n'a pas été testée,** ni aucun logiciel de gestion ancien.
- **Toutes les séries ont tourné sur un seul PC,** et les rejeux non filmés n'ont pas de vidéo.

## À valider par le fondateur

1. **Modifier le brief :** le rejeu n'est plus « sans modèle ». Le scénario reste fixe, mais Haiku regarde chaque étape, pour environ 0,003 $ par rejeu.
2. **Confidentialité :** chaque rejeu envoie désormais des captures d'écran à Anthropic, en plus de l'exploration. Sur un poste réel, elles contiennent des données du client. C'est un argument de plus pour le poste dédié et les comptes de test.

## Test client

À faire par le fondateur :

1. Regarder les vidéos dans `spike/etape-0/resultats/lot0-guider-20261101-114917/`, une par logiciel.
2. Relancer un rejeu toi-même depuis `spike/etape-0`, avec la clé API dans l'environnement :

```bash
.venv/Scripts/python.exe lot0.py guider --fois 1 --taches word
```

3. Noter ce qui ne ressemble pas à ce qu'attendrait un client.

## Ce qui reste à faire

- Commit et Pull Request de ce lot : rien n'est encore commité.
- Essai de la machine virtuelle.
- Étapes facultatives, contrôles de résultat autres que le regard, et test sur des tâches nouvelles : à intégrer aux lots 2 et 3.

## À signaler

- ERPNext affichait « Your trial ends in 2 days » le 31/10.
- Les captures contiennent des données réelles du poste, comme des noms de dossiers, de projets et de favoris Chrome.
