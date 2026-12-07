# Agent-Formation : le suivi du projet

Le seul document de suivi. Je le mets à jour à chaque PR fusionnée et à chaque décision.

Dernière mise à jour : 07/12/2026, avec le **Lot 11 — PR 11.3** sur la branche `feat/lot11-pr3-paliers-rentabilite` (paliers de forfaits `Standard` / `Pro` / `Entreprise` + `feature_flags`, rentabilité réelle 30 jours par entreprise et alertes tarifs fournisseurs dans Admin › Modèles › Coûts et crédits, et pré-estimation de crédits `C19` sur les cartes de confirmation), juste après la fusion des **PR 11.1** (`#297`) et **PR 11.2** (`#298`). Avant, le 07/12/2026, avec Google à côté d'OpenAI pour la voix off et le vocal en direct, et aucun fournisseur nommé aux clients (PR 294). Avant, le 06/12/2026, avec le crédit unifié (PR 3a à 3d et 4 : chaque réponse de Claude, puis la voix, les fichiers, les médias, les films, Composio, les e-mails et le stockage payés en crédits, puis la fin des minutes, puis la voix en direct payée à la minute, puis les écrans du client : refus avec Recharger ou Demander une recharge, consommation par membre, e-mail sous 20 % ; la PR 2, l'écran « Coûts et crédits », est en relecture ; la PR 1, le moteur, est fusionnée). Avant, le 05/12/2026, avec le site mis à niveau d'un SaaS (PR 1 sur 7 : la technique). Avant, le 04/12/2026, avec la landing qui vend (voix, épisodes, corrections de vente). Avant, le 03/12/2026, avec l'atelier de films branché sur la plateforme (branche `feat/film-studio`, pas encore fusionnée). Avant cela, le 01/12, avec la landing en douze sections (PR 215 à 220), raccordée aux nouveaux thèmes sombre et clair (PR 226 et 227), et la CI remise au vert (PR 218). Avant cela, le 26/11, avec la livraison complète du **Lot 8** (Mise à jour automatique par chapitre, PR 138 à 140), du **Lot 9** (Supervision temps réel des postes Windows, export SCORM 1.2 autonome et connecteur xAPI 1.0.3 vers LRS externe, PR 141 à 143) et du **Lot 10** (Mode Webinaire Live, Webinar Funnel, salle GPT-Live interruptible, MCP via Composio et intégration E-Learning / Replay Qdrant / Analytics, PR 144 à 147), ainsi que la fermeture des PR obsolètes 69 et 76.

**Les états :** ☑ fait · ◐ en cours · ☐ à faire · ⏸ ta décision.

## 1. En un coup d'œil

- **Lot 11 — PR 11.3 : Paliers de forfaits (`Standard` / `Pro` / `Entreprise`), Rentabilité Réelle 30 j & pré-estimation `C19`** (◐, branche `feat/lot11-pr3-paliers-rentabilite`).
  - **Paliers et capacités de forfait** : colonnes `tier` (`standard` | `pro` | `enterprise`) et `feature_flags` (JSON) ajoutées sur `plan` et `plan_snapshot` (migration `Version20261207170000`), exposées dans l'API Admin, badges palier sur Admin › Forfaits (`lists.jsx`), Copie de forfait (`records.jsx`) et Forfaits en crédits (`credits.jsx`), matrice complète des 11 capacités avec `Switch` de surcharge et réinitialisation dans le formulaire Forfaits, resynchronisation `update_snapshots`, et application serveur via `PlanEntitlements` + `FeatureNotIncludedException`.
  - **Rentabilité réelle par entreprise (30 j)** : `WorkspaceProfitability` agrège les revenus nets après déduction des coupons (`percentage` en centièmes et `fixed`), applique les frais Paystack (`1,5 % + 100 FCFA`) uniquement sur `payment_gateway = 'paystack'` avec montant > 0, aligne le prorata annuel `365/30 = 12,17` partout (y compris `CreditRates::plans()` et `seatMax()`), distingue le statut `idle` (« Sans activité ») de `healthy` / `thin` / `loss`, et s'affiche dans un **onglet dédié `Rentabilité`** de Admin › Modèles (`models.jsx` + `credits.jsx`) avec 4 KPI synthétiques et filtres rapides par santé.
  - **Alertes tarifs fournisseurs** : détection proactive à 45 jours des hausses programmées (ex. doublement Gemini TTS au 01/01/2027) en bandeau sur « Coûts et crédits » et « Rentabilité ».
  - **Pré-estimation `C19` & garde-fou solde** : `CreditEstimator` retourne `null` si `per_usd` n'est pas configuré ou estimation ≤ 0, réserve et libère proprement l'estimation via `Credits::reserve()`/`release()` dans `ConversationTurns::decide()` (refus HTTP 402 `credits_exhausted` avant exécution si solde insuffisant), et affiche dans `ConfirmationCard` (`chat.jsx`) les montants formatés par locale + une alerte `Alert` avec action directe vers la recharge / demande de recharge.
  - **Vérification** : `PlanEntitlementsTest` (6 tests, 44 assertions), `ProfitabilityAndEntitlementsTest` (6 tests, 53 assertions), `CreditRatesTest` (6 tests, 45 assertions), `CreditsTest` (12 tests, 45 assertions), `PrivacyErasureClassificationTest` (3 tests, 4 assertions), PHPStan (0 erreur / 825 fichiers), PHPCS (0 erreur / 1 203 fichiers), `check-ui-primitives.mjs` (conforme) et build Vite verts.
- **Lot 11 — PR 11.2 : Topologie 2 nœuds Hetzner & isolation réseau `film-studio`** (☑, fusionnée le 07/12, PR 298).
  - **Isolation `film_isolated`** : `film-studio` est placé sur un réseau Docker dédié `film_isolated` dans `web/docker-compose.yml` (avec `no-new-privileges:true` et `cap_drop: ALL`), sans aucun accès à MySQL, Qdrant, SeaweedFS, `webinar-relay` ni `demo-browser` ; seul `app:8080` lui reste joignable.
  - **Découplage 2 nœuds** : `web/docker-compose.control.yml` (Nœud 1 *Control Plane* : Caddy, `app`, MySQL, Qdrant, `webinar-relay`, `app:8080` publié sur l'IP privée uniquement et `extra_hosts` vers `demo-browser` du Nœud 2) + `web/docker-compose.workers.yml` et `web/.env.workers.example` (Nœud 2 *Compute Workers* : `media-worker`, `demo-browser`, `film-studio` isolé).
  - **Sonde inter-nœuds `/health`** : `HealthRequestHandler` expose `demo_browser` quand `DEMO_BROWSER_HEALTH_CHECK=true` (activé automatiquement sur le Nœud 1, vérifié par `HealthInterNodeTest`).
  - **Exploitation** : section 11 ajoutée dans `docs/EXPLOITATION.md` (réseau privé Hetzner / WireGuard, règles UFW strictes, déploiement Nœud 1 & Nœud 2).
- **Lot 11 — PR 11.1 : Durcissement sécurité, isolation webinaires publics & 2FA TOTP** (☑, fusionnée le 07/12, PR 297 ; plan complet dans `docs/PLAN-2027.md`).
  - **Isolation des webinaires publics** : `PublicWebinarIsolationTest` couvre désormais sur MySQL les 14 routes publiques de salle live (`/api/public/webinars/{slug}/live/*`), les routes funnel (brouillons et webinaires réservés à l'entreprise masqués), les attaques inter-entreprises par UUID (questions, sondages, clés audio, traversée de chemin) et le secret du relais interne (`/api/internal/webinar-relay/*`).
  - **CSP complète en mode actif** : `SecurityHeadersMiddleware` applique désormais la politique complète dans `Content-Security-Policy` (plus de doublon `Report-Only`), en autorisant `https:` et `wss:` (voix live et Google Live) sur HTTPS, et le stockage HTTP local + `ws:` uniquement en HTTP local.
  - **Double authentification 2FA TOTP (RFC 6238)** : tables `user_totp` et `user_totp_recovery_code` (migration `Version20261207150000`, classées dans `PrivacyDatabaseEraser`), secret chiffré par `EncrypterInterface` lié à l'utilisateur, protection anti-rejeu (`last_used_step`), 8 codes de secours hachés à usage unique, jeton de challenge 5 min refusé comme cookie de session par `UserJwt`, limitation de tentatives (`POST /api/auth/two-factor`), support sur connexion mot de passe et OAuth, et écrans dédiés dans Mon compte › Sécurité et Connexion.
  - **Vérification** : `tests/Unit/` (615 tests), `WorkspaceIsolationTest` (888 tests), `PublicWebinarIsolationTest` (50 assertions), `TwoFactorAuthTest` (39 assertions), `PrivacyErasureClassificationTest`, PHPStan (0 erreur), PHPCS (0 erreur), build Vite, et essai navigateur réel Playwright Chromium (CSP active sans erreur console, cycle complet 2FA TOTP + code de secours + désactivation) verts.
- **Google pour la voix, à côté d'OpenAI** (PR 294, fusionnée le 07/12). Décidé le 06/12 : les deux dans un seul lot, et Google comme un choix de plus, OpenAI restant le défaut.
  - **Voix off** : Google (Gemini TTS) rejoint OpenAI, ElevenLabs et Piper dans Admin › Réglages. Tu as choisi la voix Kore. Elle est payée en crédits, au jeton.
  - **Vocal en direct** : Gemini Live au choix, surface par surface, dans Admin › Réglages › Google : le chat du créateur (essayé par toi dans Chrome le 07/12), l'assistant des apprenants, l'entretien SOP et les Agents Live (chaque participant et la répétition). Le serveur fait un jeton à usage unique, la clé ne quitte jamais le serveur ; la conversation reprend seule quand Google coupe, toutes les 10 minutes ; les minutes sont payées en crédits.
  - **Reste sur OpenAI** : la voix partagée d'une salle de webinaire (le relais) et la dictée.
  - **Aucun fournisseur nommé aux clients** (ta règle du 07/12) : les messages d'erreur, les outils de l'agent, ses consignes et les écrans ne nomment plus OpenAI, Google, Claude, ElevenLabs… Le back office garde les vrais noms. Les noms des modèles affichés dans le chat viennent d'Admin › Modèles IA : à renommer en noms neutres de ton côté.
- **Le crédit unifié, comme dans Avatawork** (décidé le 06/12, quatre PR). Un seul solde de crédits par entreprise remplace les minutes de vidéo ; c'est le client qui paye tout, et il recharge quand c'est vide. **PR 1, le moteur** (✓, essayée et fusionnée le 06/12, PR 284) : le forfait donne des crédits par siège Créateur et par siège Apprenant, remis à neuf tous les 30 jours, même payé à l'année ; puis les crédits ajoutés, qui ne disparaissent pas tant que l'abonnement est actif. Une action longue met ses crédits de côté puis règle son vrai prix ; rien ne couvre : refusée avant de commencer ; solde négatif en option ; chaque débit est noté avec qui l'a fait. Les **packs de recharge** sont des forfaits « payés une fois » dans Admin › Forfaits ; le **montant libre** se règle dans Réglages › Facturation › Crédits. Le propriétaire voit le solde et recharge dans Abonnement. **PR 2, l'écran « Coûts et crédits »** (✓, fusionnée le 06/12, PR 285) : un onglet de Admin › Modèles, chaque service payant avec son coût réel en dollars (catalogue d'OpenRouter relu chaque jour, grille des prix du code avec sa date, Composio d'après son réglage ; les vidéos, la musique et les films au coût réel facturé), ta marge (20 % par défaut, une marge par modèle si tu veux), son prix en crédits ; une seule ligne par modèle avec ses variantes (entrée, sortie, cache), réglées dans une seule fenêtre ; le calculateur d'Aikeedo ; une ligne se fige à son prix en crédits ; les forfaits lus en crédits avec les « crédits max » du siège Créateur et du siège Apprenant, en rouge quand un siège donne plus ; chaque changement est noté dans un journal. **Audit du 06/12** : un seul taux de crédit, celui de « Coûts et crédits » (crédits par dollar ÷ francs par dollar), sert aux forfaits et au montant libre ; l'ancien réglage « crédits par franc » de Réglages › Facturation est retiré. Sous chaque marge, la phrase « le client paie N × le coût ; vous gardez X % du prix » lève le piège de la règle d'Aikeedo (99 % demande 100 × le coût, 100 % seulement 2 ×). Restent connus : un forfait annuel donne 12,17 fois ses crédits par an pour un max calculé sur 12 ; la marge réelle ne compte ni les frais Paystack, ni les coupons, ni les marges propres à un service. Le formulaire d'un pack ne montre plus que son prix et ses crédits. Le formulaire d'un forfait montre, sous chaque champ de crédits et pendant qu'on tape, une jauge avec la marge du siège aux taux de « Coûts et crédits ». **PR 3a, chaque réponse de Claude payée** (✓, fusionnée le 06/12, PR 286) : le chat, les agents, la réécriture, le quiz, les textes de voix off, les titres, le regroupement des questions sans réponse, le kit de marque, les webinaires et l'agent du poste paient chaque réponse de Claude ou d'un modèle d'OpenRouter d'après les jetons qu'elle a vraiment coûtés (entrée, sortie, cache lu, cache écrit), aux prix de « Coûts et crédits » ; le débit est noté avec la personne qui a demandé. L'entreprise dont le crédit est épuisé est refusée avant l'appel : un message du chat n'est pas gardé, l'écran reçoit « Le crédit de l’entreprise est épuisé. » (code `credits_exhausted`, que la PR 4 change en bouton). Une réponse en plusieurs étapes n'est jamais coupée en deux. Le super-admin et le travail propre de la plateforme ne débitent personne. **PR 3b, le reste payé en crédits** (✓, fusionnée le 06/12, PR 287) : les images, les vidéos et la musique au prix qu'OpenRouter a facturé ; les films de l'atelier au coût dit par le studio à chaque passage (scénario, film, retouche), au nom de celui qui l'a demandé ; la voix off (Realtime d'après ses jetons, anciens modèles à la minute, ElevenLabs au caractère) ; la transcription des fichiers (Whisper, à la minute) et la recherche par le sens (embeddings, au jeton) ; Composio, un appel réussi au prix d'un appel, en crédits et non plus en minutes, refusé quand le crédit est épuisé ; chaque e-mail envoyé pour une entreprise, par destinataire (ceux de la plateforme, comme un nouveau mot de passe, ne coûtent rien) ; le stockage, une journée de fichiers gardés débitée chaque jour. Aucune session vocale (vocal du chat, assistant, dictée) ne s'ouvre quand le crédit est épuisé. Une ligne « À renseigner » ne débite rien tant que tu n'y as pas mis son coût ; sans « crédits par dollar », rien n'est débité. **PR 3c, la fin des minutes** (✓, fusionnée le 06/12, PR 288) : les minutes d'avance encore valides deviennent des crédits à leur valeur (minutes × prix d'une minute d'avance du forfait × le taux de « Coûts et crédits »), notées « conversion » au journal ; puis les minutes disparaissent : le compteur de minutes par créateur, l'achat de minutes d'avance et leurs plafonds par personne et par entreprise, les deux champs « Prix d'une minute d'avance » et « Minutes de vidéo par siège » des forfaits, la ligne « minute de film » de la page Tarifs, le réglage « Part du forfait par appel » de Composio. Le stockage garde sa limite. Les reçus d'anciens achats de minutes restent lisibles. Perdu avec les minutes : le plafond par personne ; un plafond de crédits par membre peut revenir avec la PR 4. **PR 3d, la voix en direct payée à la minute** (✓, fusionnée le 07/12, PR 289) : le vocal du chat, l'assistant vocal des apprenants, l'interview SOP, la dictée et les Agents Live (visiteurs et répétition) ; le serveur note l'ouverture de l'appel, l'écran fait signe chaque minute et au raccroché, et chaque signe paie les minutes écoulées, à la ligne « minute » du modèle dans « Coûts et crédits » (gpt-live-1.1, gpt-4o-mini-transcribe), au nom de celui qui parle (l'entreprise de l'agent pour un visiteur). Crédit épuisé en cours d'appel : le vocal raccroche en le disant, la dictée continue avec le Whisper local, un Agent Live passe à l'écrit. Un appel jamais raccroché est payé 3 h au plus. La session partagée d'un webinaire 1-à-N est couverte par la PR 4b. **PR 4, les écrans du client** (✓, fusionnée le 07/12, PR 290) : tout refus pour crédit épuisé (chat, voix, films, envois) ouvre la même fenêtre « Le crédit de l’entreprise est épuisé. » ; le propriétaire y a « Recharger » (vers Abonnement), les autres « Demander une recharge », qui envoie un e-mail au propriétaire (une fois par heure et par membre au plus). La page Abonnement montre la consommation par membre sur les 30 jours en cours, par usage (réponses de l’IA, voix, fichiers, images et vidéos, films, applications, e-mails, stockage) ; ce qui n'a pas de personne (visiteurs des Agents Live, stockage, travail de la plateforme) est sur une ligne à part. Le propriétaire reçoit un e-mail, une fois, quand le crédit passe sous 20 % de ce que donne le forfait. **PR 4b, plafond par membre et webinaire partagé** (✓, fusionnée le 07/12, PR 291) : dans Abonnement, la carte « Plafond par membre » fixe les crédits que chaque personne peut dépenser sur les 30 jours du forfait (vide : pas de plafond), comme les anciennes minutes ; qui l'atteint est refusé (chat, voix, dictée, applications) avec « Votre plafond de crédits de ces 30 jours est atteint. », et peut demander au propriétaire de le relever (e-mail). La voix partagée d'un webinaire à plusieurs participants est désormais payée à la minute par l'entreprise : le relais fait signe chaque minute et à la fin ; crédit épuisé, la salle passe à l'écrit.
- **Production vidéo : deux sortes de vidéos, plus rien d'autre** (branche `feat/film-studio`, rien de commité). Décidé le 03/12 : DemoBox **filme vos logiciels** (les tutos, inchangés, avec leurs effets et retouches) et **réalise des films** (l'atelier de films). L'atelier **remplace** l'ancien moteur 2D : ses outils sont retirés de l'agent, les 14 Modèles sont **supprimés** avec leurs vidéos d'aperçu (60 Mo), les 14 Directions vidéo sont retirées de l'interface (leur fiche de données reste côté serveur), « Capsule vidéo » s'appelle « Film ». **Un seul endroit par chose** : l'accueil du chat montre tous les styles de film avec une recherche ; Inspiration sert à démarrer (styles de film, exemples, demandes des salariés) ; les créations vivent dans la Bibliothèque, où la vidéo se lit maintenant dans la fiche, et les créations récentes de l'accueil ont leur miniature. **L'atelier** : la bibliothèque Lemo-Opuscar entière dans son propre conteneur (`film-studio/`), avec le même moteur d'agent, la même skill et le même modèle que tes essais dans Claude Code. **Le parcours** : choix d'un style (99, les 3D en dernier) ; cadrage par l'agent du chat ; **scénario** écrit par l'atelier, avec des images du style, à relire dans le canevas ; correction dans le fil ; clic sur « Valider et lancer la fabrication » ; avancement en direct ; lecture avec sous-titres et MP4 ; retouche au clic. File d'attente (trois films non finis par entreprise), annulation depuis le canevas, reprise d'un essai interrompu. **Films hybrides** : les captures du produit, tutos déjà filmés, photos, visuels et plans générés se réunissent dans le fil et partent à l'atelier, qui les incruste. **Styles de l'entreprise** : carte « Créer mon style » ; l'atelier montre le style, le créateur valide, un court film de démonstration est fait, puis « Garder ce style » l'ajoute à la galerie de l'entreprise ; un style se supprime définitivement depuis la galerie, et l'atelier efface alors ses fichiers. **Mesuré** : 45 s en 2D, 52 min et 5,14 $ estimés (02/12) ; 15 s en 2D par le parcours complet, 3 min de scénario, 1 min de correction, 28 min de fabrication, 2,33 $ estimés (03/12) ; 2 min 30 en 3D, pas fini après cinq heures sans carte graphique. Sur ces 28 minutes, le rendu n'en prenait qu'une : douze partaient dans le téléchargement de modèles de voix, maintenant intégrés à l'atelier. **Réglé pour ton poste** : 4 cœurs, 3 Go, deux rendus en parallèle au plus. **Essayé pour de vrai le 03/12** : un style d'entreprise créé à partir du Tableau blanc (« Encre Sieni » : 3 min et 0,60 $ pour voir le style, 25 min et 2,28 $ pour son film de démonstration de 42 s), gardé, puis un **film hybride sur Word dans ce style**, avec le tuto filmé de la Bibliothèque incrusté dans un cadre dessiné (3 min de scénario, **7 min de fabrication**, 1,06 $ estimé pour 21 s). La fabrication est passée de 28 à 7 minutes une fois les modèles de voix intégrés. **Pas encore essayé pour de vrai** : la retouche d'un film fini, un style à images, l'annulation et la file en charge, la suppression d'un style côté atelier. **Corrigé au passage** : aucun tuto de la Bibliothèque ne pouvait être importé dans une vidéo ni inspecté par l'agent (la recherche de tutos lui donnait un identifiant que ces outils ne lisaient pas). **Défauts connus** : un film vertical est lu en 606×1080 (le préparateur plafonne la hauteur), le brouillon du prompt revient après rechargement, un onglet ouvert garde l'ancienne interface après une mise à jour. **Pas encore fait** : le prix et le comptage des films, un réseau à part pour l'atelier en production, la 3D sur carte graphique, l'image de plus de 10 Go à alléger. **Suite de tests verte** le 03/12 (2 092 tests) : les dossiers `tests/Agent` et `tests/Conversation`, jamais lancés jusque-là, y sont rattachés et quatre de leurs tests réparés ; les cinq routes du Brand Kit sont testées contre un accès d'une autre entreprise ; l'écart de schéma sur `conversation_folder` est corrigé.
- **Compositeur du chat selon le mode de création** (PR 295, validé et fusionné le 07/12) : le format (16:9…) et la durée ne s'affichent plus qu'avec aucun mode ou le mode Film, et ne partent à l'agent que dans ces cas ; ils sont gardés en mémoire et reviennent quand on repasse sur Film. Tuto logiciel, Webinaire live et Formation complète gardent la couleur, le modèle, le micro et le vocal. Nouvelles invites : « Quel logiciel, et quelle tâche montrer ? » (Tuto), « Décrivez votre film : sujet, public, message… » (Film), « Décrivez ce que vous voulez créer… » (sans mode). Reste pour toi : le nom « Claude Haiku 5.5 » du choix du modèle se renomme dans Admin › Modèles IA.
- **En cours** : la mise en service pilote (PR 1 à 5 bis fusionnées ; reste la PR 6, la mise en ligne sur serveur réel).
- **Livré cette semaine** : l'Agent autonome, le Studio Vidéo Cinéma (PR 118 à 134), les chantiers techniques « hors palier » (PR 135 à 137), le **Lot 8 — Mise à jour automatique par chapitre** (PR 138 à 140), le **Lot 9 — Industrialisation** (PR 141 à 143 : supervision temps réel des postes, export SCORM 1.2 autonome et connecteur xAPI / LRS) et le **Lot 10 — Mode Webinaire Live, Webinar Funnel & MCP via Composio** (PR 144 à 147 : 3 modes de création unifiés, Studio Webinaire, page publique `/w/{slug}` + `.ics` + rappels, salle Live GPT-Live interruptible, intégration LMS `webinar` + replay chapitré Q&A indexé Qdrant + SCORM/xAPI + analytics CSV).
- **Landing** : fusionnée le 01/12 (PR 215, 217, 219, 220, puis 226 et 227). Douze sections : le héros et son mode « Capsule vidéo », le bandeau des familles de logiciels, « Un prompt, quatre productions » en illustrations animées, « Comment ça marche » le long d'un fil qui se dessine au défilement, la mise à jour par chapitre, la sécurité, les tarifs par siège avec le calcul du mois, la FAQ, et un pied de page propre à la landing. Ses couleurs suivent maintenant le thème, en sombre (PR 226) comme en clair (PR 227) : elles passent par les variables de `product.css` au lieu d'être écrites en dur, et le ciel du héros prend le fond du thème. **Reste avant la mise en ligne** : remplacer les prix fictifs (25 000 et 2 500 F CFA, dans `ConversePricing.jsx`), relire deux réponses de la FAQ (l'appairage « en un clic », le paiement « par Paystack »), et mesurer la vitesse (le script de l'application pèse 2,2 Mo).
- **Landing racontée au défilement** : PR 262, fusionnée le 04/12. Le héros raconte le produit pendant qu'on défile, en cinq chapitres (vous demandez → l'agent travaille sur votre poste → il enregistre et explique → vous obtenez quatre productions → vos équipes apprennent). La scène reste épinglée sur environ 8 écrans de défilement, avec des temps d'arrêt sur chaque moment clé ; style Dark Tech Keynote de Lemo-Opuscar, dans l'identité DemoBox. **Ensuite** : un épisode non épinglé par module, dans le même style (productions, Agents Live avec l'agent de démo 24/7, SOP Studio, Assistant, capsule, cours, vitrine, mise à jour) ; comparatif, tarifs et FAQ restent fixes.
- **Landing qui vend : voix, épisodes, corrections de vente** : PR 264, fusionnée le 04/12 avec la 262 ; l'en-tête sur une ligne aux largeurs moyennes, PR 265.
  - **Le héros** s'ouvre sur un accueil (« Vos tutos logiciels, filmés par une IA. ») et une intro animée avec des personnages (style Stick-figure de Lemo), puis le titre et le formulaire.
  - **Voix off d'Yves et bruitages**, produits avec Lemo. Le défilement mène et la voix suit : aucune phrase n'est dite avant d'être atteinte, ni coupée ; la voix accélère quand on pousse. Le bouton « Voir l'histoire (30 s) » joue tout comme une vidéo, et une flèche « Continuer » marque la fin.
  - **Épisodes « Et aussi »** (capsule, webinaire, formation) : une voix off chacun, et les onglets tournent à la fin de la voix.
  - **Corrections de vente** (analyse Ogilvy et Halbert) :
    - un seul produit mis en avant, le tuto filmé ;
    - nouvel ordre : comment ça marche, toujours à jour, comparaison avec l'existant, programme pilote, sécurité, tarifs ;
    - la vitrine et la mosaïque des capacités sont retirées ;
    - la bannière et le menu ne mènent plus au catalogue ;
    - un bouton unique « Voir la démo en direct », vers une salle de démo existante, dont le lien se règle dans l'administration (`site.landing_demo_url`). Sans lien, le bouton propose « Inscrivez votre entreprise ».
  - **Reste à fournir par le fondateur** : la salle de démo DemoBox en production et son lien, le nombre de places du pilote, le contact direct, les noms de logiciels testés et les premiers témoignages.
- **Pages produit** : PR 266 (le son) et 267 (les pages), fusionnées le 04/12.
  - **Le son** : il n'est plus mémorisé comme « coupé » ; tant que la voix ne peut pas parler, le bouton clignote avec « Activer le son ».
  - **Cinq pages prévues** (`/produit/…`), décidées par le fondateur : trois modules (Agents Live, SOP Studio, Capsules) et deux pages qui rangent les fonctionnalités (Formations, Apprenants).
  - **Un gabarit commun** (`pages/modules/`) : la promesse et l'épisode du module joué avec sa voix, le problème, comment ça marche, ce que vous recevez, les fonctionnalités, les autres pages, la FAQ et le bouton unique.
  - **Navigation** : un menu « Produit » et une colonne « Produit » en pied de page.
  - **Référencement** : titre et description par page ; un réglage d'administration « Moteurs de recherche » lèvera le `noindex` à la mise en ligne.
  - **Livrées dans la PR 267** : les cinq pages (Agents Live, SOP Studio, Capsules, Formations, Apprenants), avec deux nouveaux épisodes et leurs voix (SOP Studio, Apprenants) ; SOP Studio rejoint les onglets « Et aussi ».
  - **Agents Live refaite (04/12)**, à la demande du fondateur, qui a jugé la première version « très mauvaise ». Les autres pages seront refaites une par une de la même façon.
    - **Un vrai film animé** de 49 s, fait avec Lemo-Opuscar dans l'identité de la landing, en clair et en sombre. Voix Andrew Multilingual : « Agents Live » est dit en anglais. Sous-titres incrustés, bruitages sans musique. Ses sources sont dans `agents-live-film/`, non suivi.
    - **Le haut de page est le film** : la promesse est posée sur le film, qui tourne en fond sans son. « Voir le film » le déplie sur place avec le son ; les chapitres sont cliquables.
    - **Des sections jouables** :
      - le bouton « Sans agent / Avec Agents Live » ;
      - une session racontée au défilement, en quatre scènes (inscription, main levée, replay, mode démo) ;
      - un cadran de 24 h.
    - **Uniquement les primitives du produit** (`Button`, `Switch`, `Input`, `Badge`).
  - **SOP Studio refaite (04/12)**, de la même façon.
    - **Un film de 38 s** (`sop-studio-film/`, non suivi), dans le même style et avec la même voix ; « SOP Studio » est dit en anglais. Il raconte : quatre versions, le document déposé, les étapes et les rôles, la correction à plusieurs, la publication (v2), les productions (guide PDF, logigramme, tuto filmé), puis l'assistant qui répond avec l'étape exacte.
    - **Des sections jouables** :
      - les quatre fichiers éparpillés, puis le bouton « Avec SOP Studio » ;
      - une procédure racontée au défilement, en quatre scènes (import, correction à plusieurs, publication avec ce qui a changé, productions) ;
      - l'assistant, à qui l'on pose une question.
    - **Le héros-film et le récit au défilement sont devenus communs** (`pages/modules/FilmPage.jsx`) : les pages suivantes s'en servent.
  - **La voix des deux films, vérifiée phrase par phrase (04/12)**. La voix Andrew devine la langue sur le début de chaque phrase, et une phrase coupée en morceaux courts pouvait partir en anglais (« 40 pages » l'était). Ces phrases sont réécrites d'un seul tenant : « Quarante pages, trois versions… » pour SOP Studio, « À neuf heures, à quatorze heures… » et « Le matin, à midi ou à minuit… » pour Agents Live. Whisper vérifie désormais la langue du début de chaque phrase ; seuls les noms des modules restent en anglais.
  - **Capsules refaite (04/12)**, de la même façon.
    - **Un film de 36 s** (`capsules-film/`, non suivi). Il raconte :
      - une vidéo sécurité pour lundi, puis la chaîne habituelle (script, illustrateur, voix, monteur, trois semaines) ;
      - la demande décrite et le style choisi ;
      - le scénario en quatre scènes à valider ;
      - chaque étape de fabrication ;
      - les écrans filmés mêlés à l'animation ;
      - une retouche qui ne refait qu'une scène sur cinq.
    - **Des sections jouables** :
      - la bascule « La chaîne habituelle / Avec Capsules » ;
      - le choix d'un style, que suivent les quatre scènes ;
      - une capsule racontée au défilement (la demande, avec la question de l'agent sur le public ; le scénario à valider ; les étapes ; la retouche).
  - **Formations refaite (04/12)**, de la même façon ; « Formations » se dit en français, ce n'est pas un module.
    - **Un film de 37 s** (`formations-film/`, non suivi). Il raconte :
      - les tutos éparpillés (qui a été formé ?) ;
      - la formation (modules, leçons, quiz) ;
      - l'assignation à une équipe, avec échéance et relances ;
      - le suivi (terminé, en cours, en retard) ;
      - l'attestation vérifiable en ligne ;
      - la mise à jour par chapitre, qui attend votre accord.
    - **Des sections jouables** :
      - la bascule « Dans des dossiers / En formation » ;
      - une formation racontée au défilement (la demande, le plan à corriger et valider, la fabrication, le suivi filtrable) ;
      - « Simuler une nouvelle version » : deux chapitres sur cinq refilmés, puis validés ;
      - la vérification d'une attestation par son code ;
      - la grille des huit fonctionnalités.
  - **Apprenants refaite (04/12)**, de la même façon ; « Côté apprenants » se dit en français. Les cinq pages produit ont maintenant leur film.
    - **Un film de 33 s** (`apprenants-film/`, non suivi). Il raconte :
      - Awa bloquée sur une facture à 15 h ;
      - sa question, avec ses mots ;
      - la réponse de l'assistant, avec sa source et la vidéo ouverte à 01:24 ;
      - une question sans réponse, qui part aux créateurs (« Demandé par vos salariés ») ;
      - sa formation sur téléphone ;
      - le quiz, l'attestation, et sa responsable qui le voit dans le suivi d'équipe.
    - **Des sections jouables** :
      - la bascule « En demandant autour / Avec l'assistant » ;
      - « Essayez l'assistant », avec trois questions dont une sans réponse ;
      - une apprenante racontée au défilement ;
      - un téléphone avec ses onglets (formations, catalogue filtrable, attestations) ;
      - la grille des huit fonctionnalités.
    - **Au passage**, sur téléphone, une colonne pouvait s'élargir à la taille d'un bouton et faire déborder la page. C'est corrigé sur les cinq pages, désormais vérifiées à 375 px.
    - **Ajusté le 05/12** : la carte de l'assistant et le téléphone tiennent dans la hauteur de l'écran ; la conversation et le contenu du téléphone défilent à l'intérieur. Vérifié à 800 et 700 px de haut. Aucun bloc des quatre autres pages ne dépasse non plus.
  - **Les menus de l'en-tête refaits façon Firecrawl (05/12)**, avec nos primitives (`ui/mega-menu.jsx`, bâti sur `DropdownMenu`, `Badge` et `badgeLink`).
    - **Deux menus larges** :
      - **Produit** : les modules (Agents Live, SOP Studio, Capsules) ; « Former » (Formations, la mise à jour par chapitre, les attestations) ; « À la une » (le programme pilote en orange, le tuto filmé) ;
      - **Apprenants**, son propre menu : « Apprendre » (l'assistant, leur espace, le parcours d'une apprenante) ; « Suivre et prouver » (le suivi d'équipe, la vérification d'une attestation) ; « À la une ».
    - **Chaque entrée mène à une page ou à une section qui existe** : des ancres sont posées sur les sections, et l'arrivée sur une ancre saute directement à la section. Le menu compact sur téléphone reprend les deux groupes avec leurs icônes.
    - **Retouché le 05/12** : les menus s'ouvrent au survol, à la souris, comme au clic et au clavier ; ils attendent un instant avant de se fermer, le temps de rejoindre le panneau. Le panneau s'ouvre un peu sous l'en-tête, au lieu d'y être collé.
- **Le site comme un SaaS, PR 1 sur 7 : la technique (05/12)**. Le plan en sept PR, validé le 05/12 : la technique, le contact et l'agent de démo, la page Tarifs, la sécurité et le juridique, les cas d'usage, les ressources, puis les preuves et la page À propos.
  - **Le partage** : chaque page publique a son aperçu (titre, description, image) quand on la partage sur LinkedIn ou WhatsApp, et son adresse de référence. Images dans `public/images/og/`.
  - **`/sitemap.xml` et `/robots.txt`** : le plan du site liste la landing et les cinq pages produit ; `robots.txt` ferme tout tant que « moteurs de recherche » est désactivé dans les réglages.
  - **`/en-US` s'affiche** au lieu de « Page introuvable », comme toutes les pages précédées d'une langue ; la langue choisie reste pour les pages suivantes.
  - **Mesure d'audience et cookies** : Google Analytics, Tag Manager et Intercom (Réglages › Balises) n'étaient chargés nulle part. Ils le sont maintenant, mais seulement après « Accepter » dans un bandeau où « Refuser » pèse autant. Sans balise réglée, pas de bandeau.
  - **Plus léger** : la landing chargeait 2,5 Mo de JavaScript, elle en charge 586 Ko. Chaque écran de l'app se charge à sa première ouverture.
  - **Pieds de page** : le lien vers la politique de remboursement, et les réseaux sociaux de Réglages › Coordonnées publiques s'ils sont remplis.
- **Le site comme un SaaS, PR 2 sur 7 : parler à quelqu'un (05/12)**.
  - **Une page `/contact`** :
    - un formulaire : nom, entreprise, e-mail, téléphone, ce que la personne souhaite (une démo, un devis, le pilote), la taille de l'équipe, le logiciel à apprendre et un message ;
    - le message t'arrive par e-mail, et tu y réponds directement à la personne ;
    - rien n'est gardé en base ;
    - 5 messages par heure au plus depuis une même connexion, et un champ caché écarte les robots.
  - **Trois nouveaux réglages** dans Admin › Réglages › Général : e-mail de contact, numéro WhatsApp, lien de prise de rendez-vous.
    - Chacun s'affiche sur la page Contact s'il est rempli.
    - Sans e-mail de contact, les messages partent à `ADMIN_EMAIL`.
  - **La démo en direct s'ouvre sur place** : si le lien de démo des réglages est une page `/w/…` de la plateforme, le bouton principal du site l'ouvre par-dessus la page, sans la quitter.
  - **Partout** : « Contact » dans l'en-tête et les pieds de page, et « Candidater au pilote » dans la section du programme pilote.
- **Le site comme un SaaS, PR 3 sur 7 : la page Tarifs (05/12)**.
  - **Les prix viennent des forfaits de l'admin**, plus d'un code fixe : le prix du siège Créateur, du siège Apprenant et de la minute en plus du forfait actif mensuel (et annuel). Tu changes un prix dans Admin › Forfaits, le site suit, sans redéploiement. Sans forfait actif, le site affiche « Sur devis ».
  - **Une page `/tarifs`** : le calculateur avec « Payer à l'année » si un forfait annuel est actif, la minute de film en plus, payer en ligne (Paystack) ou sur devis, et cinq questions de facturation vérifiées dans le code (sièges ajoutés au prorata, retirés au renouvellement, arrêt en fin de période payée, reçu à imprimer, devis pour un bon de commande).
  - **La section Tarifs de la landing** lit les mêmes prix et mène à la page ; le menu et le pied de page aussi.
- **Le site comme un SaaS, PR 4 sur 7 : la confiance et le juridique (05/12)**.
  - **Une page `/securite`** : les garanties autour de l'agent, puis six protections des données, chacune vérifiée dans le code avant d'être écrite (cloisonnement testé, vidéos privées et chiffrées, secrets chiffrés et aucune carte gardée, comptes et connexions, sauvegardes chiffrées de la nuit, serveur surveillé). Le journal de l'agent est dit « signé, toute modification se voit » au lieu d'« infalsifiable », sur la landing aussi.
  - **Deux nouvelles politiques**, Mentions légales et Accord de traitement des données (DPA), dans Admin › Réglages › Politiques, servies sur `/policies/legal` et `/policies/dpa`. Les mentions légales commencent seules par le nom et l'adresse de Coordonnées publiques.
  - **Deux modèles à relire** : `docs/modeles/mentions-legales.md` et `docs/modeles/dpa.md`, avec les sous-traitants trouvés dans le code. Les points entre crochets restent à remplir ou à confirmer.
  - **Un réglage « Page d'état du service »** dans Admin › Réglages › Général (ta page Better Stack), en lien dans les pieds de page s'il est rempli.
  - **Une colonne « Confiance »** dans le pied de page de la landing : Sécurité, les politiques remplies et l'état du service ; le pied de page court des autres pages publiques a les mêmes liens.
  - **Relevé en vérifiant, sans être promis sur la page** : pas de double authentification ; le floutage est une retouche, pas une détection automatique ; la CSP complète est en observation seulement.
- **Une entreprise supprimée ne laisse plus rien dans le stockage (05/12)**. Trouvé par la revue de sécurité du 05/12, avant de promettre dans le DPA l'effacement des données en fin de contrat. Jusqu'ici, supprimer une entreprise effaçait ses lignes en base mais gardait dans R2 ses vidéos, leurs versions HLS, ses fichiers de formation, son logo, ses captures, ses mémoires et ses documents, et ses points dans l'index de recherche des documents d'entreprise (Qdrant). Maintenant, tout part juste après les lignes ; un fichier qui refuse de partir est noté dans les journaux sans bloquer la suppression. Les sauvegardes chiffrées gardent encore ces données jusqu'à 30 jours.
- **Le site comme un SaaS, PR 5 sur 7 : les cas d'usage (05/12)**.
  - **Quatre pages `/solutions/…`** : intégrer les nouveaux arrivants, procédures RH et qualité, comptabilité et ERP, former les équipes de vente.
  - **Un seul gabarit** : le besoin et son épisode animé, ce qu'il coûte aujourd'hui, le parcours avec DemoBox au défilement (scènes reprises des pages produit), les modules qui le font, les autres besoins, la FAQ, le bouton unique.
  - **Rien de nouveau n'est promis** : chaque phrase reprend une affirmation déjà vérifiée des pages produit.
  - **Un menu « Solutions »** dans l'en-tête et une colonne dans le pied de page ; les quatre pages sont dans le plan du site.
- **Le site comme un SaaS, PR 6 sur 7 : les ressources (05/12)**.
  - **Un centre d'aide `/aide`** en cinq articles : installer l'agent, appairer un poste, filmer un premier tuto, publier et attribuer une formation, inviter vos équipes. Chaque bouton et chaque écran cité a été relu dans l'app.
  - **Deux guides `/guides`** pour le référencement : former ses équipes à un logiciel, garder ses tutos à jour quand le logiciel change.
  - **Une page `/nouveautes`** : ce qui a changé ces dernières semaines, tiré de ce suivi.
  - **Écrit en Markdown dans le dépôt** (`web/resources/content/`) : un fichier ajouté suffit pour un nouvel article, qui entre seul dans le plan du site.
  - **Un menu « Ressources »** dans l'en-tête et trois liens dans le pied de page. Avec cinq menus, « Comment ça marche » ne s'affiche dans l'en-tête qu'au-delà de 1280 px (il reste dans le menu Produit et le pied de page).
  - **Une page `/webinaires`** : les prochaines sessions des webinaires que tu y mets, la date à venir d'abord, ceux à la demande ensuite ; une session à date seule part de la liste une fois passée. Dans le studio, onglet Planning & Diffusion, l'interrupteur « Afficher dans la liste des webinaires du site » n'apparaît qu'au super-admin, et le serveur l'ignore pour tout autre compte : une entreprise cliente ne peut pas s'annoncer sur le site de DemoBox. Un webinaire réservé à l'entreprise sort de la liste. Nouvelle colonne `webinar.listed` (migration).
  - **La forme au niveau du contenu** : les pages des PR 2 à 6 reprennent le design de la landing et des pages produit (en-tête en deux parties, fenêtres animées, cartes à icône, séparateurs hachurés), avec les seules primitives de l'app.
    - **En-tête** : « Mon espace » ne passe plus à la ligne ; les liens tiennent à 1024 px.
    - **Contact** : le formulaire est présenté comme une fenêtre de message ; les choix sont des boutons de l'app ; une frise montre ce qui suit l'envoi, et une FAQ suit.
    - **Tarifs** : un ticket d'exemple (2 créateurs, 25 apprenants) aux vrais prix des forfaits, le calculateur, les deux façons de payer en trois étapes.
    - **Sécurité** : le test d'isolation joué comme une console ; chaque protection a sa preuve ; la section DSI renvoie aux documents.
    - **Solutions** : ce que le besoin coûte aujourd'hui s'affiche ligne à ligne et mène au parcours ; modules et autres besoins en cartes à icône.
    - **Ressources** : l'aide est un parcours numéroté, les nouveautés un journal daté, les webinaires ont leur bloc de date ; un article a son sommaire et l'étape suivante.
- **CI au vert** : fusionnée le 01/12 (PR 218). La suite PHP repasse (2023 tests), avec le style et l'analyse statique. Trois régressions corrigées au passage : la voix par défaut qui faisait échouer le montage, l'effacement des données d'une personne qui refusait de tourner (13 tables non classées), et une erreur de l'agent dès qu'il modifiait une formation existante. 110 routes nouvelles sont maintenant testées contre un accès d'une autre entreprise. **À revoir** : les routes publiques des webinaires en direct, ouvertes sans compte, ne sont couvertes par aucun test d'isolation.
- **Prochaine étape** : la PR 6 de mise en ligne part dès que tes comptes sont créés (Cloudflare, Hetzner, Brevo, Better Stack, Microsoft Partner Center ; essai MSIX sur ton PC en mode développeur).
- **En parallèle** : ton test du lot 7 et du palier 7, en une séance (section 3).
- **Ce qui t'attend** : 9 choses à faire, 2 décisions, 6 tests à jouer (section 3).

## 2. Maintenant : la mise en service pilote

Ce qu'il faut du lot 9 pour un premier client : le serveur en HTTPS, les vidéos sur un vrai stockage, les sauvegardes, les e-mails et les alertes, et l'agent installable sans avertissement. Tes choix du 18/11 : Hetzner en Allemagne, Cloudflare R2, Brevo, le Microsoft Store, le domaine chez Cloudflare.

| | PR | Contenu |
| --- | --- | --- |
| ☑ | Plan | Validé le 18/11 |
| ☑ | 1. Le déploiement | Fusionné le 18/11 (PR 111). Le HTTPS automatique par Caddy (Let's Encrypt). La préparation du serveur : mises à jour de sécurité chaque nuit, SSH par clé seule, pare-feu, Docker, journaux limités. Le premier démarrage en mode serveur, la mise à jour en une commande, et le guide `docs/EXPLOITATION.md` |
| ☑ | 2. Les vidéos sur R2 | Fusionné le 19/11 (PR 112). Le stockage accepte une clé R2 limitée à son compartiment. Le guide explique le compartiment, sa règle CORS et sa clé. Statut montre le stockage, la lecture dans le navigateur et le préparateur de vidéos ; l'index y était déjà. L'essai sur un vrai R2 attend ton compte Cloudflare |
| ☑ | 3. Les sauvegardes | Fusionné le 19/11 (PR 113). Chaque nuit à 3 h, la base et les fichiers envoyés, chiffrés, vont dans un second compartiment R2 avec sa propre clé, gardés 30 jours. La restauration vérifie la sauvegarde puis demande RESTAURER ; essayée en local sur une pile jetable : base et fichiers identiques |
| ☑ | 4. Les e-mails et les alertes | Fusionné le 19/11 (PR 114). Chaque erreur grave t'arrive par e-mail, 15 minutes au moins entre deux, la même comptée une fois. /health dit aussi les tâches planifiées, le stockage, le préparateur et la sauvegarde de la nuit, que Better Stack (gratuit) surveille. Statut montre la dernière sauvegarde. Le guide pose Brevo, DKIM et DMARC |
| ☑ | 5. L'agent au Microsoft Store | Fusionné le 22/11 (PR 115, et PR 3 du dépôt de capture). Le paquet MSIX avec l'agent : démarrage avec la session et liens agent-formation://, identité provisoire jusqu'à Partner Center. L'agent sans console. Postes montre le Store et l'installateur de secours, réglés dans le super-admin. La fiche et la publication dans le guide. Les PR 1 et 2 du dépôt de capture fusionnées, avec sa CI activée. Reste l'essai du paquet sur ton PC (mode développeur) |
| ☑ | 5 bis. Les finitions avant la mise en ligne | Fusionné le 23/11 (PR 117), après ton test dans Chrome. 8 bugs corrigés (en-tête de la vitrine sur téléphone, accueil après une formation finie, fiche du super-admin, sièges d'un abonnement offert, « Titre : », composants natifs, favicon) et améliorations d'expérience (menu en groupes, e-mails soignés, fin de formation avec l'attestation, page de vérification à l'entreprise, page d'accueil publique, libellés) |
| ☐ | **6. La mise en ligne, ensemble** ← prochaine | Le vrai serveur, le domaine, tes clés, et le parcours client complet |

**Ton test du lot** : à la PR 6, sur le vrai serveur. Tu inscris une entreprise, tu reçois ses e-mails, un tuto est filmé, la vidéo se lit, et une sauvegarde se restaure.

## 3. Ce qui t'attend

### À faire, dans cet ordre

| | Quoi | Pourquoi |
| --- | --- | --- |
| ☐ | **Paystack** : garder l'argent sur ton solde au lieu de le verser sur ton compte bancaire | Sinon les virements aux entreprises échouent faute de fonds |
| ☐ | **Paystack** : désactiver le code par SMS des virements, s'il est actif | Pour que les reversements partent seuls |
| ☐ | **Paystack** : réactiver le compte « en sommeil » par un paiement réussi | Même raison |
| ☐ | Saisir de nouveau les clés de test Paystack et OpenRouter | Pour les essais de paiement en mode test |
| ☐ | Dans Réglages, Facturation : la commission, le délai de remboursement, le rythme des reversements | Sinon : 20 %, 14 jours, chaque mois |
| ☐ | Fixer les vrais prix des sièges et de la minute en plus | Les prix actuels sont provisoires |
| ☐ | Mettre à jour l'agent de ton PC | Il a encore l'ancienne version |
| ☐ | Créer les comptes du pilote : Cloudflare (le domaine, deux compartiments R2), Hetzner (CPX31, environ 15 € par mois), Brevo, Better Stack Uptime (gratuit), Microsoft Partner Center (particulier, gratuit) | Pour les PR 2 à 6 de la mise en service |
| ☐ | Fixer un plafond de dépense dans la console d'Anthropic | 50 $ par mois proposé |
| ☐ | Créer une clé Anthropic réservée à l'atelier de films, avec son propre plafond, et la mettre dans `web/.env.film` | L'agent de l'atelier voit cette clé : elle ne doit servir qu'à lui. Aujourd'hui c'est ta clé d'essai |

### À décider

| | Question | Aujourd'hui |
| --- | --- | --- |
| ⏸ | Les frais de chaque virement Paystack vers une entreprise : la plateforme ou l'entreprise ? | La plateforme les paie. Les frais de l'encaissement, eux, sont déjà retirés à l'entreprise |
| ⏸ | Le prix d'un film d'atelier, et son plafond par entreprise | Rien n'est compté : un film coûte environ 5 $ à fabriquer. Seules limites : trois films non finis par entreprise, 30 $ au plus par essai |
| ✓ | Supprimer les données d'essai locales | Fait le 07/12, sauvegarde de la base prise avant : les formations « Essai … (à supprimer) », Moussa Essai et ses achats, le coupon ESSAI30, le compte de reversement fictif, Support Essai, Créateur Essai, les salariés d'essai et leurs entreprises (Essai Appairage, Atelier Essai). puis les six formations « Test palier 3 » et « P4 · … (à supprimer) ». Gardée : Awa Essai, pour le test du lot 7 ; il lui faudra une formation publiée qui couvre sa question |

### À tester

| | Test | Ce que tu vérifies |
| --- | --- | --- |
| ☐ | **Google : le vocal en direct ailleurs que dans le chat** | Dans Admin › Réglages › Google, mets « Google » pour l'assistant des apprenants, l'entretien SOP et les Agents Live. En apprenant, parle à l'assistant d'une leçon : il cherche dans les formations et répond à voix haute. Dans un SOP, lance l'entretien vocal : les étapes s'ajoutent au document pendant que tu parles. Fais la répétition d'un Agent Live, puis rejoins-le comme participant : il présente et pilote la scène. Dans « Coûts et crédits », la ligne « google/gemini-4-live » compte les minutes. Aucun écran ni message ne nomme le fournisseur |
| ☑ | **Google : voix off et vocal du chat** | Joué le 07/12 : la voix Kore choisie à l'écoute dans le back office, puis le vocal en direct du chat avec Google dans Chrome |
| ☐ | **Crédit unifié, PR 3b : le reste payé en crédits** | Dans « Coûts et crédits », mets un coût à la ligne « E-mails envoyés ». En créateur, fais une image et une musique dans le chat, puis une voix off : le solde baisse à chaque fois. Branche une application (Composio) et lis une page : un appel est débité. Envoie une annonce aux apprenants : l'e-mail est débité. Mets 0 crédit au siège Créateur : le vocal du chat et la dictée refusent de s'ouvrir, un appel à une application est refusé. Chaque jour, le solde baisse aussi d'une journée de stockage, une seule fois. |
| ☐ | **Crédit unifié, PR 3c : la fin des minutes** | En propriétaire, ouvre Configuration › Abonnement : plus de carte « Minutes de vidéo » ni de tuile « Minutes de vidéo cette période », le crédit seul. En super-admin, ouvre un forfait dans Admin › Forfaits : plus de champs de minutes. La page Tarifs ne parle plus de minute de film. Une entreprise qui avait des minutes d'avance les retrouve en crédits, notées « conversion ». |
| ☐ | **Crédit unifié, PR 3d : la voix en direct à la minute** | Dans « Coûts et crédits », mets un coût à « Vocal du chat et Agents Live (gpt-live-1.1) » et à « Transcription de la voix en direct ». En créateur, parle 2 à 3 minutes en vocal dans le chat, puis raccroche : le solde baisse d'environ une ligne par minute. Dicte un message : pareil. Mets 0 crédit au siège Créateur pendant un appel : à la minute suivante, le vocal raccroche avec « Le crédit de l’entreprise est épuisé. » |
| ☐ | **Crédit unifié, PR 4 : les écrans du client** | En propriétaire, ouvre Configuration › Abonnement : la carte « Consommation par membre » montre qui a dépensé quoi. Mets peu de crédits au forfait et dépense-les : un e-mail « Il reste moins de 20 % du crédit » arrive, une fois. Crédit à 0 : en créateur, un message du chat ouvre « Le crédit de l’entreprise est épuisé. » avec « Demander une recharge » ; le propriétaire reçoit l'e-mail ; en propriétaire, la même fenêtre propose « Recharger », qui ouvre Abonnement. |
| ☐ | **Crédit unifié, PR 4b : plafond par membre et webinaire partagé** | En propriétaire, dans Abonnement, mets 10 crédits de plafond à un créateur et enregistre. En créateur, dépense-les dans le chat : le message suivant ouvre « Votre plafond de crédits de ces 30 jours est atteint. » avec « Demander à relever mon plafond » ; le propriétaire reçoit l'e-mail. Les autres membres continuent. Vide le plafond : le créateur reprend. Lance un webinaire à plusieurs participants quelques minutes : le solde baisse chaque minute. |
| ☐ | **Crédit unifié, PR 3a : chaque réponse de Claude payée** | En propriétaire d'une entreprise abonnée, note le solde dans Abonnement. En créateur, pose une question dans le chat : le solde baisse de quelques crédits (au prix des lignes Claude de « Coûts et crédits »). Dans Admin › Forfaits, mets 0 crédit au siège Créateur de son forfait (et aucun crédit ajouté) : un nouveau message du chat est refusé avec « Le crédit de l’entreprise est épuisé. », et il n'apparaît pas dans la conversation. Remets les crédits : le chat répond de nouveau. |
| ☐ | **Crédit unifié, PR 2 : l'écran « Coûts et crédits »** | Dans Admin › Facturation › Coûts et crédits, tu règles les crédits par dollar, la marge par défaut et les francs par dollar : le calculateur et les crédits de chaque ligne suivent. Les lignes « À renseigner » (vocal gpt-live, ElevenLabs, e-mails…) attendent le coût du fournisseur : tu le tapes, la ligne passe « Saisi par vous ». Tu changes la marge d'une ligne, tu la figes (cadenas) : changer son coût ne bouge plus ses crédits. Les forfaits montrent leurs crédits et leurs crédits max. Le journal en bas dit qui a changé quoi. Un pack, dans Admin › Forfaits, n'a plus que son prix et ses crédits. |
| ☑ | **Crédit unifié, PR 1 : le moteur** | Dans Admin › Forfaits, ton forfait mensuel a « Crédits par siège Créateur » et « par siège Apprenant » ; tu en mets. Tu crées un forfait « Payé une fois » (un pack : son prix, ses crédits), actif. Dans Réglages › Facturation › Crédits, tu mets 0,1 crédit par franc et tu actives le montant libre. Puis, en propriétaire d'une entreprise abonnée, Abonnement montre le solde (crédits du forfait, remis à neuf à la date dite) ; tu achètes le pack par Mobile Money en mode test : le reçu dit « Recharge de … crédits », le solde monte, l'abonnement reste. Pareil avec un montant libre. Le pack n'apparaît pas parmi les forfaits à choisir. |
| ☐ | **Compositeur selon le mode** | Dans le chat ou un dossier, ouvre « + » et choisis chaque mode : Tuto logiciel, Webinaire live et Formation complète n'ont plus « 16:9 » ni « Durée » ; Film les a. L'invite change à chaque mode. Choisis 9:16 en Film, passe en Tuto puis reviens en Film : 9:16 est toujours là. |
| ☐ | **Atelier de films** (`docker compose --profile films up -d film-studio`) | Dans Inspiration, « Films d'atelier » montre les styles avec leur affiche. Tu en choisis un et tu décris ton sujet : l'agent te pose ses questions s'il lui manque la durée, le public ou le ton. Le scénario arrive dans le canevas avec des images du style ; tu demandes une correction dans le fil, puis tu valides par le bouton. Le canevas montre l'étape en cours et le temps écoulé. Le film se lit avec ses sous-titres et se télécharge. Tu demandes une retouche, et tu annules un film en cours |
| ☐ | **Bibliothèque, recherche et petits écrans** | Dans la Bibliothèque, un clic sur une carte lit la vidéo ; le bouton « Détails » de la carte ouvre sa fiche, avec une seule action principale et le reste sous « … ». Les barres de recherche et les cartes de styles sont celles du reste du produit. Tu réduis la fenêtre du chat : la carte vidéo ne déborde plus, et l'en-tête du canevas range ses actions sous « … ». Dans « Ajouter à une formation », tu tapes quelques mots du titre : la liste propose les formations trouvées, même s'il y en a des milliers. Dès qu'une liste dépasse six éléments (Bibliothèque, Formations, Parcours, Agents Live, Attributions, Suivi, Mes achats, Équipes, Postes, Ventes, Annonces et Avis d'une formation, Modération, et côté super-admin le marché, les reversements et la modération), une barre « Rechercher » et un tri de A à Z apparaissent au-dessus |
| ☐ | **Images et plans générés : règles de rédaction** | Tu demandes un film hybride qui a besoin d'images ou de plans générés (un cariste qui contrôle son chariot, un accueil au bureau) : l'image montre le geste précis, les visages sont visibles, le lieu fait vrai pour le pays, sans usure qui contredise le message. L'essai vidéo reste à faire une fois le compte du fournisseur rechargé |
| ☐ | **Menu en trois vues** | En haut du menu, un sélecteur « Vue » : Back office (la plateforme, toi seul), Espace entreprise (créer, suivre, gérer, avec le chat) et Espace apprenant (catalogue, mes formations, SOP, attestations, achats). Chaque vue ne montre que ses entrées, et l'accueil de l'espace apprenant n'a plus la configuration de l'entreprise. Un apprenant ne voit pas le sélecteur. Dans l'espace entreprise, une seule entrée « Configuration » ouvre une page à onglets : Membres & équipes, Suivi & pilotage, Postes, Paramètres, Ventes, Abonnement, Mon compte (chacun garde son adresse). Dans l'espace apprenant, Mon compte n'a plus d'entrée : il est dans le menu du profil. Le menu suit la page ouverte : un lien vers le catalogue passe dans l'espace apprenant |
| ☐ | **Menu selon les accès** | Chacun ne voit que ce que ses accès lui ouvrent. Un compte sans entreprise (acheteur, nouvel inscrit) n'a que l'espace apprenant. Un apprenant responsable d'équipe trouve « Suivi de mon équipe » dans son espace. L'espace entreprise s'ouvre sur le chat, après la carte de configuration tant qu'elle n'est pas terminée. Le reçu d'abonnement s'ouvre dans Configuration. Brand Kit et Inspiration affichent « Accès refusé » à un apprenant. Dans Mon compte, le mode de création par défaut a disparu : il ne reste que le thème d'affichage |
| ☑ | **Connecteurs dans le chat** | Joué le 06/12 avec Gmail (Notion et Slack non essayés, faute de compte) : branché par le fondateur ; lecture des derniers e-mails sans clic ; envoi d'un e-mail de test parti après la carte de confirmation ; chaque appel journalisé (auteur, conversation, 0,005 $) et retiré du forfait (1 seconde). Défaut trouvé et corrigé : Gmail restait « Expiré » car la synchronisation gardait un vieil essai abandonné. Fusionné le 06/12 (PR 276) |
| ☐ | **D'abord : le lot 7 et le palier 7, en une séance** | Lot 7 : Awa demande « Comment mettre un texte en gras ? », et la source ouvre la vidéo au bon moment. Une question que rien ne couvre arrive dans Inspiration, « Demandé par vos salariés », et « En faire un tuto » ouvre la conversation écrite. Palier 7 : la ligne suivante |
| ☐ | Lot 6, palier 1 : construire et publier | Tu crées une formation et tu la publies |
| ☐ | Lot 6, palier 2 : apprendre | Un salarié suit la formation jusqu'au bout |
| ☐ | Lot 6, palier 6 : place de marché | Mise en vente, achat, coupon, remboursement, reversement |
| ☐ | Lot 6, palier 7 | Le tableau de bord montre ton entreprise ; tu masques un avis signalé ; tu changes l'attestation par défaut ; un responsable ne voit que son équipe ; un salarié voit ton logo et ton mot d'accueil ; tu ouvres ton entreprise en lecture seule et tu vois la consultation dans « Entreprise » |
| ☐ | SOP : importer un Word ou un PDF (branche `feat/sop-import-pdf-word`) | Dans un SOP, tu tapes « / » puis « Importer un fichier » et tu choisis un Word (.docx) ou un PDF exporté : les titres, les listes, les tableaux, le gras, les liens et les images arrivent dans le même ordre que dans le document. Un PDF scanné est refusé avec « Ce document est un scan… » et rien n'est inséré ; un PDF protégé par mot de passe aussi. Non repris : la mise en page en colonnes, les en-têtes et pieds de page, les polices et les couleurs, les cases de tableau fusionnées ; une case sur plusieurs lignes tient sur une seule |
| ⏸ | Lot 5 : le test client des 10 tutos, et la reprise du guide PDF | Mis de côté par toi le 11/11 ; quand tu le décides |

## 4. La feuille de route

| | Lot | En bref |
| --- | --- | --- |
| ☑ | 0. Preuve du rejeu | L'agent refait une tâche à l'identique (58 sur 60) |
| ☑ | 1. Socle SaaS | Inscription, abonnement en francs CFA par Paystack, rôles, équipes, cloisonnement par entreprise |
| ☑ | 2. Agent local | Le programme Windows qui pilote les logiciels et filme ; appairage, actions interdites, journal signé, installateur |
| ☑ | 3. Conversation du créateur | Demander et corriger un tuto en conversation, canevas du scénario, confirmations par bouton |
| ☑ | 4. Envoi et lecture | La vidéo part sur la plateforme et se lit en streaming chiffré |
| ◐ | 5. Montage automatique | Tout est codé ; reste ton test client (section 3) |
| ◐ | 6. Système e-learning | Les 7 paliers faits ; reste ton test du palier 7 (détail ci-dessous) |
| ◐ | 7. Assistant des apprenants | Les 5 PR sont fusionnées le 18/11 (106 à 110). L'assistant répond à partir des formations de l'entreprise et ouvre la vidéo au bon moment. Reste ton test (section 3) |
| ◐ | **Mise en service pilote** | Tirée du lot 9 pour un premier client : serveur, vidéos sur R2, sauvegardes, e-mails et alertes, agent au Store (section 2) |
| ◐ | **Agent autonome** | Demandé le 23/11 : tout retoucher et tout créer depuis l'agent, comme Claude Code (détail ci-dessous) |
| ☑ | 8. Mise à jour automatique | Fusionné le 26/11 (PR 138 à 140). Suivi de version des logiciels, détection d'écarts par chapitre, ré-enregistrement sélectif et assemblage partiel (`splice_chapters` dans `media-worker`), comparaison Avant/Après avec bascule atomique des formations publiées, ré-indexation Qdrant, retour arrière en 1 clic et outils chat |
| ☑ | 9. Industrialisation | Fusionné le 26/11 (PR 141 à 143). Supervision temps réel des postes Windows (heartbeat, télémétrie, alertes file bloquée / échecs répétés, console `/admin/workstations`), export ADL SCORM 1.2 autonome par formation (modes embarqué hors ligne et liens signés) et connecteur xAPI 1.0.3 vers LRS externe (identifiants chiffrés, protection SSRF, file asynchrone avec backoff et journal d'envois) |
| ☑ | 10. Mode Webinaire Live & Funnel | Fusionné le 26/11 (PR 144 à 147). Sélecteur 3 modes (*Tuto logiciel*, *Capsule vidéo / Documentaire*, *Webinaire live*) dans le chat, Studio Webinaire & outil `draft_webinar`, tunnel public `/w/{slug}` avec `.ics` et rappels automatisés, connecteur MCP via Composio cloisonné par entreprise (`ws_{id}`) avec liste blanche anti-injection, salle Live GPT-Live interruptible avec scène pilotée et mode répétition, intégration native en leçon `webinar` dans le LMS, replay chapitré + Q&A indexé dans Qdrant, support SCORM/xAPI et analytics funnel + export CSV |
| ⏸ | Fonctions C1 à C13 | Seulement quand tu les demandes |

**Le lot 6, palier par palier**

| | Palier | PR | Ton test |
| --- | --- | --- | --- |
| ☑ | 1. Construire et publier | 58 à 63 | À jouer |
| ☑ | 2. Apprendre | 65 à 68 | À jouer |
| ☑ | 3. Quiz et règles | 70 à 73, 75 | Joué le 14/11 |
| ☑ | 4. Attribuer, suivre, attester | 77 à 81, 83 | Joué le 15/11 |
| ☑ | 5. Communauté | 85 à 88 | Joué le 15/11 |
| ☑ | 6. Place de marché | 89 à 97 | À jouer |
| ◐ | 7. Super-admin et finitions | 98 à 105 | À jouer |

**L'agent autonome, PR par PR** (ta demande du 23/11)

| | PR | Contenu |
| --- | --- | --- |
| ☑ | 1. Retouches de la vidéo | Fusionné le 25/11 (PR 118). Le titre de l'écran de titre, le style des sous-titres (taille, couleur, fond, position ; incrustés ou lecteur, masquables), le rythme de la voix, une étape retirée. Aperçu en quelques secondes, puis « Monter la vidéo » d'un clic. Style de départ dans Entreprise, Apparence |
| ◐ | 2. Retouches dans OpenScreen | Sur le PC qui a filmé, l'agent retouche le projet OpenScreen sans changer le minutage : textes et bulles, flèches, flou qui suit les zooms, zooms, fond et cadre ; il place chaque élément en voyant l'image, réexporte, et la vidéo revient avec sa voix off. Coupes dans une étape, vitesse et musique : plus tard, sur le serveur |
| ☑ | 3. HyperFrames & Studio Cinéma | Fusionné du 25 au 26/11 (PR 121, 126, 127, 128, 131, 134). Scènes animées et leçons 2D serveur 60 ips (16:9, 1:1, 9:16), flou optique 8 sous-images, Whisper mot-à-mot, musique Lyria 3 synchro BPM/drop, mixage 3 bandes -14 LUFS, QA Vision 24 frames, bibliothèque Style DNA (`/app/inspiration`) et rendu chunké en flux pour les films longs de 3 min+ (zéro saturation `/work`, recyclage Chromium et reprise par segment) |
| ☑ | 4. Formation complète | Fusionné le 25/11 (PR 122). Le programme entier, avec des leçons « à produire » qui bloquent la publication, remplies au fil de l'eau |
| ☑ | 5. Toute l'application | Fusionné le 25/11 (PR 123). Un outil général sur toute l'API, avec les droits du créateur ; le clic reste pour l'irréversible et ce qui sort |
| ☑ | 6. Chat moderne, Inspiration & GPT-Live | Fusionné du 23 au 26/11 (PR 119, 124, 125, 129, 132, 133). Chat moderne (étapes en direct, Thinking, sources, code, tableaux, Cmd+K, Mémoire, édition in-place, Mermaid, Canvas mobile), cartes d'élicitation `ask_questions` avec garde-fous de palettes, accueil en galerie Inspiration Pinterest par catégories, et refonte GPT-Live (outils atomiques non bloquants, navigation dans l'app, console studio et dock persistant) |

| ◐ | 7. Atelier de films | Branche `feat/film-studio` (03/12). La bibliothèque Lemo-Opuscar figée à une version, un agent sans écran, le scénario à valider avant la fabrication, l'avancement en direct, la file et l'annulation, la livraison au lecteur avec sous-titres et MP4, la galerie des styles, les retouches. Détail en section 1 |

**L'ordre de la suite** : la mise en service pilote, puis les lots 8 et 9. Au début de chaque lot, je te soumets son plan et je ne code rien avant ton accord.

## 5. De mon côté, hors palier

- ☑ Le mode vocal du chat passe sur GPT-Live 1.1 (ta décision du 22/11) : fusionné le 22/11 (PR 116).
- ☑ L'administration : retrait complet d'Alpine/Avatawork (-11 365 lignes, `/policies/*` migré en React), vérification et correctifs responsive téléphone (`390×844`) et ordinateur (`1440×900`) : fusionné le 26/11 (PR 135).
- ☑ Le nettoyage planifié des fichiers de cours envoyés puis abandonnés (`CourseFiles::purgeOrphans()` + tâche `PurgeOrphanCourseFiles` dans `cron.php` + test d'intégration MySQL/S3) : fusionné le 26/11 (PR 136).
- ☑ Les tests de parcours dans le navigateur (Playwright `parcours.spec.js`, ordinateur et téléphone : 2/2 verts) + correctif CSP `data:` dans `RenderRequestHandler` : PR 137 (26/11).
- ☐ Une exploration n'a envoyé aucun aperçu (vu le 09/11, côté dépôt de capture Windows).
- ☑ Les PR 69 et 76 : anciens plans des paliers 3 et 4 du lot 6 (code déjà fusionné dans les PR 70 à 83) — fermées le 26/11.

## 6. Les décisions qui comptent

**Produit**
- Un seul standard pour tous les logiciels : l'agent ouvre n'importe quel logiciel installé et juge à l'écran.
- Des PC indépendants, et des sièges comme Claude Team : un siège Créateur et un siège Apprenant à petit prix.
- La voix off d'OpenAI (« coral »). Pas de floutage : on filme avec des données non sensibles.
- Google à côté d'OpenAI pour la voix (06/12) : un choix de plus, réglé au back office surface par surface ; OpenAI reste le défaut.
- Aucun fournisseur technique n'est nommé aux clients (07/12) : ni dans les écrans, ni dans les erreurs, ni par l'agent. Le back office les nomme.
- Le mode vocal du chat sur GPT-Live 1.1, voix « brise », qui confie la réflexion et les outils à GPT-6 Luna. La voix off reste sur Realtime mini.
- Aucun composant natif : nos propres primitives (date, nombre, case à cocher, liste…). Jamais de lien en texte nu.

**Agent autonome** (23/11)
- L'agent agit sur toute l'application avec les droits du créateur, rien de plus. Le clic sur une carte reste exigé pour supprimer, publier, mettre en vente, envoyer aux salariés, inviter, payer, rembourser et monter une vidéo.
- Une retouche montre d'abord un aperçu (l'écran de titre, une image avec ses sous-titres), puis le montage part d'un clic.
- Les sous-titres : incrustés dans l'image pour un rendu soigné, ou dessinés par le lecteur, que l'apprenant peut masquer.
- Les retouches OpenScreen se font sur le PC du créateur, allumé. HyperFrames tourne sur le serveur.

**E-learning**
- C'est la formation qui se publie. Un salarié voit tout le catalogue de son entreprise.
- Quiz à 80 % par défaut ; chronomètre, essais et déblocage progressif en option.
- Communauté : notes, annonces, avis et forum, avec modération.
- Le responsable d'équipe est une marque posée dans l'équipe ; elle ajoute des droits sans en retirer. Il attribue à ses équipes et à leurs membres, jamais à toute l'entreprise.
- Le super-admin modère toute la plateforme en tant que « la plateforme » : les entreprises ne voient pas son nom. Tout visiteur, même sans compte, peut signaler une formation de la vitrine (5 signalements par heure au plus par connexion).
- Le support ouvre une entreprise en lecture seule, dans le super-admin, avec un motif choisi dans une liste ; sans inscription au journal d'audit, rien ne s'ouvre. L'entreprise voit quand et pourquoi, signé « La plateforme ».

**Assistant des apprenants**
- Il ne répond qu'à partir des formations publiées que la personne peut lire, et le dit quand il ne sait pas ; jamais un quiz, jamais un brouillon, jamais une autre entreprise.
- L'index : Qdrant, à côté de MySQL qui garde les fragments et leurs vecteurs (l'index se reconstruit sans rien payer de nouveau). Le sens par OpenAI (text-embedding-3-small, la clé de la voix off), les mots en plus.
- Il lit les tutos, les leçons texte, les documents joints et les vidéos envoyées, transcrites.
- L'acheteur de la place de marché l'a sur ses seuls achats.

**Mise en service pilote**
- Le serveur chez Hetzner, en Allemagne. Les vidéos sur Cloudflare R2 (aucun frais de lecture). Les e-mails par Brevo. Le domaine chez Cloudflare.
- L'agent passe par le Microsoft Store : Microsoft signe le paquet, il n'y a aucun avertissement, et les mises à jour sont automatiques. L'installateur actuel reste téléchargeable en attendant.
- Tes clés, c'est toi qui les saisis, sur le serveur ou dans l'administration.

**Place de marché**
- La plateforme encaisse, garde sa commission et reverse aux entreprises par Paystack Transfers.
- Chaque formation est validée par le super-admin avant sa mise en ligne.
- L'acheteur a un compte sans entreprise ; il ne voit que ce qu'il achète.
- Le panier ; des coupons de 1 à 90 % ; le remboursement dans le délai, tant que moins de la moitié est suivie, et l'attestation est alors révoquée.

## 7. Comment on travaille

- Rien ne passe à l'étape suivante sans ton accord. Une idée nouvelle, une divergence ou une ambiguïté, je te la signale avec une proposition.
- Une branche et une PR par étape ; aucune fusion sans ton « Fusionne » et une CI verte ; aucun secret commité.
- Pas de paiement à GitHub. Pour qu'une CI tourne, je vérifie d'abord que l'historique ne contient aucun secret ; le dépôt passe ensuite public le temps de la vérification, puis redevient privé.
- À chaque PR : les tests (cloisonnement entre entreprises, accès aux vidéos, actions interdites, confirmations), un essai à l'écran, et la mise à jour de ce document.
- Avatawork reste en lecture seule. Tes mots de passe et tes clés, je ne les saisis ni ne les répète jamais.

**Les autres documents** (pas du suivi) : `docs/BRIEF.md` (ton brief), `docs/DESIGN.md` (la charte du design), `docs/EXPLOITATION.md` (le serveur : installation et exploitation), `docs/notes/api-agent.md` (le contrat de l'API de l'agent). Les anciens plans et rapports restent dans l'historique de Git.
