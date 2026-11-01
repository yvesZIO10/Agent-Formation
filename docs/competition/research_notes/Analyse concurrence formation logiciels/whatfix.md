# Whatfix : fiche concurrent partiel (recherche publique, 30/10/2026)

**Conventions.** [Éditeur] = déclaration de Whatfix. [Utilisateurs] = avis indépendants. [Tiers] = presse ou agrégateur. [Biaisé] = rédigé par un concurrent ou un vendeur. « (>12 mois) » = source antérieure au 30/10/2025. « Non daté » = aucune date sur la page ; le pied de page indique seulement 2026.

**Limites de collecte.** G2, Capterra et TrustRadius ont refusé l'accès direct (HTTP 403). Je n'ai pas cherché à contourner ces refus : les avis cités viennent uniquement d'extraits de moteur de recherche, souvent des résumés générés par l'IA de ces sites, et valent comme indices, pas comme verbatims vérifiés. Aucun fil Reddit trouvé. La page support « Testing Whatfix Content » renvoie 404 au chargement direct, on ne la connaît que par extrait. Aucun compte créé, aucune application testée, aucun navigateur utilisé, donc aucune capture d'écran.

## Vérification de la section 13 : « très grandes entreprises, guides créés à la main »

### Takeaway
L'affirmation est à moitié juste et vieillit mal. Le desktop, Citrix et AVD sont confirmés. La cible « très grands comptes » est dominante mais pas exclusive (médiane Vendr d'environ 32 k$/an). « À la main » reste vrai pour le coeur du produit, mais Whatfix a ajouté depuis 2025-2026 une génération par prompt et une re-sélection automatique en bêta. Notre écart réel n'est plus « IA contre manuel », c'est « production vidéo et mise à jour autonomes, y compris sur poste de travail », ce que Whatfix ne documente pas.

### Cited Findings
**Desktop, Citrix, AVD : confirmé**
- [Éditeur] La page produit desktop annonce le support de Citrix et d'Azure Virtual Desktop, et le mode hors ligne — [Desktop](https://whatfix.com/products/digital-adoption-platform/desktop/) (non daté, médias de 06/2026).
- [Éditeur] Procédure Citrix/AVD détaillée : installation sur la VM de streaming, paramètre `ENV="Citrix"` obligatoire, une application publiée par logiciel cible — [Install Player](https://support.whatfix.com/desktop/docs/install-whatfix-desktop-player) (13/08/2026).
- [Éditeur] Applications desktop nommées : MS Teams, SAP GUI, Slack ; applications Java également — [Desktop Studio](https://support.whatfix.com/desktop/docs/whatfix-desktop-studio) (25/07/2024, >12 mois).
- [Tiers] Whatfix couvrait environ 750 applications web et desktop — [TechCrunch](https://techcrunch.com/2024/09/25/whatfix-raises-125m-to-provide-in-app-guides-to-users) (25/09/2024, >12 mois).
- La paie n'est nommée nulle part en desktop. Un tiers cite CRM, ERP et HCM, sans préciser web ou desktop — [RFP.wiki](https://www.rfp.wiki/vendors/whatfix) (23/07/2026, compilation assistée par IA, déclare possibles inexactitudes).

**Cible : grands comptes dominants, pas exclusifs**
- [Éditeur] Plus de 700 entreprises, dont plus de 80 du Fortune 500 — [Communiqué Mirror](https://whatfix.com/newsroom/press-releases/whatfix-introduces-ai-roleplay-training-in-mirror-the-only-platform-combining-adaptive-ai-conversations-with-real-system-simulations/) (09/03/2026).
- [Tiers] Médiane de contrat 31 950 $/an, fourchette 26 210-37 914 $, seuil de négociation estimé à 25 k$, nombre d'achats non indiqué — [Vendr](https://vendr.com/marketplace/whatfix) (non daté). Un extrait de recherche de la même page donnait 23 750 $ : chiffre instable.
- [Tiers] Estimation : 40 % de clients de moins de 50 salariés, 28 % moyens, 32 % de plus de 1 000 — [iDataLabs/Enlyft](https://idatalabs.com/tech/products/whatfix) (non daté, extrait seulement, méthode de détection inconnue).
- [Biaisé] ZoomInfo juge Whatfix non rentable pour PME et mono-application, et situe la plupart des clients au-dessus de 50 M$ de chiffre d'affaires, sans source vérifiable — [ZoomInfo](https://pipeline.zoominfo.com/sales/whatfix-review) (2026, non daté précisément ; article d'un vendeur se présentant comme complémentaire).

**« À la main » : vrai pour l'essentiel, plus tout à fait exact**
- [Éditeur] L'Authoring Agent crée du contenu configuré (pop-ups, règles de visibilité, Flows) à partir de langage naturel — [AI Agents](https://support.whatfix.com/docs/whatfix-ai-agents) (08/10/2026, page marquée « stale »).
- [Éditeur] Contradiction interne : la liste des fonctions IA, datée du même jour, ne mentionne que la création de pop-ups et de règles de visibilité, en bêta, activées par le support, et aucune génération de Flow — [Fonctions IA](https://support.whatfix.com/docs/what-are-the-ai-features-powered-by-whatfix) (08/10/2026).
- [Éditeur] Auto reselect (bêta) re-sélectionne les éléments d'un guide après mise à jour de l'application — [Auto reselect](https://support.whatfix.com/docs/element-reselection-automation) (06/05/2026).
- [Éditeur] Mirror annonce capture d'écran automatique et génération automatique de Flow, pour les applications web — [Pricing](https://whatfix.com/pricing/) (non daté, assets 06/2026).

### Inferences
- Reformulation proposée pour la section 13 : Whatfix guide dans les applications web et de bureau (SAP GUI, Citrix et AVD confirmés), surtout pour les grands groupes multi-applications, à partir de 25-35 k$/an environ ; ses guides sont écrits par des auteurs, avec une IA par prompt et une réparation semi-automatique en bêta.
- « Entreprises moyennes » : un contrat médian à 32 k$ se situe à leur portée. Notre avantage prix doit donc être net et lisible, pas seulement « moins cher que les très grands comptes ».
- L'expression « ERP, CRM, paie » du brief mélange probablement web et desktop. Le CRM et l'ERP modernes sont souvent web, où Whatfix est le plus équipé (Auto Testing notamment).

### Gaps
- Répartition réelle par taille de client : non établie (segments G2 inaccessibles).
- Part du chiffre d'affaires ou des clients sur desktop, et existence de clients paie sur desktop : non établies.
- Génération de Flows par l'IA sur desktop : non établie.

## 1. Inscription et première valeur

### Takeaway
Pas de libre-service visible : démonstration ou demande d'essai, puis commercial et CSM. Beaucoup d'options passent par une activation via le support. C'est l'opposé de notre C13.

### Cited Findings
- [Éditeur] Plans Enterprise et Mobile sur « Talk to Sales » ; essai sur demande via un lien ; CSM nommé et formation des auteurs listés dans les services — [Pricing](https://whatfix.com/pricing/) (non daté).
- [Éditeur] L'installation du Player exige un ORG ID fourni par le représentant Whatfix — [Install Player](https://support.whatfix.com/desktop/docs/install-whatfix-desktop-player) (13/08/2026).
- [Éditeur] Bêta IA activées sur demande au support — [Fonctions IA](https://support.whatfix.com/docs/what-are-the-ai-features-powered-by-whatfix) (08/10/2026). Même chose pour Auto reselect — [Auto reselect](https://support.whatfix.com/docs/element-reselection-automation) (06/05/2026).
- [Utilisateurs] Courbe d'apprentissage élevée et aide IT nécessaire à la mise en place, selon résumé d'avis — [G2, extrait](https://g2.com/products/whatfix/reviews) (non daté).
- [Biaisé] Score de facilité d'installation SoftwareReviews 8,2 contre 9,0 pour le leader de catégorie, rapporté de seconde main — [ZoomInfo](https://pipeline.zoominfo.com/sales/whatfix-review) (2026).

### Inferences
- Le délai avant première valeur se compte probablement en semaines (commercial, sécurité, IT, déploiement), pas en heures. C'est une déduction, aucun chiffre public ne le confirme.

### Gaps
- Conditions, durée et limites de l'essai : non publiées. Nombre d'étapes et délai réel avant le premier guide : non établis.

## 2. Création de contenu

### Takeaway
L'auteur humain construit des contenus dans Studio, un éditeur no-code posé sur l'application. L'IA aide par prompt, sans capacité autonome documentée sur desktop. Sur desktop, Studio est une application Windows distincte.

### Cited Findings
- [Éditeur] Types de contenu : Flows, Smart Tips, Beacons, Task Lists, Self Help, Pop-ups — [Capacités Desktop](https://support.whatfix.com/desktop/docs/what-can-you-do-with-whatfix-desktop) (06/08/2026).
- [Éditeur] Studio pour les créateurs (.exe), Player pour les utilisateurs (.msi) ; Microsoft Accessibility Insights et FlaUInspect servent à analyser les applications — [Prérequis](https://support.whatfix.com/desktop/docs/pre-requisites-to-work-with-whatfix-desktop) (06/08/2026).
- [Éditeur] Studio tourne sous Windows 10 ou ultérieur — [Desktop Studio](https://support.whatfix.com/desktop/docs/whatfix-desktop-studio) (25/07/2024, >12 mois). Extrait : 8 Go de RAM, Java 1.7 ou plus pour les cibles Java — [Configuration](https://support.whatfix.com/desktop/docs/recommended-system-requirements) (date non vérifiée).
- [Éditeur] Whatfix recommande de créer les Flows en production, car les identifiants d'éléments diffèrent entre UAT et production — [Flow does not run correctly](https://support.whatfix.com/docs/flow-does-not-run-correctly) (extrait, date non vérifiée).
- [Éditeur] Agent de création par prompt — [Communiqué AI Agents](https://whatfix.com/newsroom/press-releases/whatfix-launches-ai-agents-to-accelerate-business-outcomes-for-enterprises/) (09/09/2025, >12 mois).
- [Éditeur] Mirror Standard : capture automatique, génération automatique de Flow, édition d'écran avec repérage IA des données personnelles, générateur de scénario assisté par IA — [Pricing](https://whatfix.com/pricing/) (non daté).

### Inferences
- La présence d'Accessibility Insights et de FlaUI suggère une détection fondée sur l'arbre d'accessibilité Windows. Les logiciels anciens ou à interface dessinée sur mesure pourraient être un point faible. Hypothèse à tester, non confirmée. Si elle se vérifie, c'est un argument direct pour notre premier différenciateur.
- Le conseil « créer en production » est un risque pour eux et pour nous : notre agent joue-t-il sur une recette ou sur la production ?

### Gaps
- Geste exact de création d'un Flow sur desktop : la page lue ne le décrit pas. Temps pour un tuto : non établi. Liste officielle des frameworks desktop pris en charge : non trouvée.

## 3. Montage et habillage

### Takeaway
Whatfix n'est pas un outil vidéo. La vidéo est un sous-produit exporté d'un Flow. L'habillage porte sur les bulles de guidage. Aucun zoom, curseur, avatar ou musique dans les pages lues.

### Cited Findings
- [Éditeur] Vidéo auto-générée depuis un Flow, MP4 dans un ZIP, voix off ajoutable, langue au choix ; lien envoyé par e-mail valable 24 h ; environ 2,5 h pour 10 Flows de 10 étapes, file vide — [Flows en vidéo](https://support.whatfix.com/desktop/docs/convert-whatfix-flows-as-videos) (07/09/2026).
- [Éditeur] AI Style Editor (bêta) pour des bulles conformes à la marque, sous réserve d'une personnalisation CSS elle aussi activée par le support — [Fonctions IA](https://support.whatfix.com/docs/what-are-the-ai-features-powered-by-whatfix) (08/10/2026).
- [Éditeur] Traduction manuelle en Standard, automatique à partir de Premium — [Pricing](https://whatfix.com/pricing/) (non daté).
- [Utilisateurs] Un avis indique devoir éditer CSS et HTML pour polices et coins arrondis — [G2, extrait](https://www.g2.com/products/whatfix/reviews) (non daté).

### Inferences
- Notre agent reste nettement au-dessus sur la qualité vidéo. Whatfix livre une vidéo de secours, pas une formation montée.

### Gaps
- Mode de génération de la voix off, sous-titres, édition de la vidéo, kit de marque : non documentés dans les pages lues. L'absence d'une mention ne prouve pas l'absence de la fonction.

## 4. Expérience conversationnelle et agentique

### Takeaway
Trois agents existent (création, analyse, réponse aux utilisateurs) plus Seek en bêta, mais rien de public ne montre un agent qui exécute et enregistre seul. La validation humaine est revendiquée. Le schéma le plus proche du nôtre est Auto reselect.

### Cited Findings
- [Éditeur] Authoring, Insights et Guidance reposent sur ScreenSense, moteur de contexte et d'intention — [Communiqué AI Agents](https://whatfix.com/newsroom/press-releases/whatfix-launches-ai-agents-to-accelerate-business-outcomes-for-enterprises/) (09/09/2025, >12 mois).
- [Éditeur] Whatfix Seek (bêta) : « collègue IA » automatisant des tâches multi-applications ; la FAQ affirme que l'humain garde la décision finale — [Page IA](https://website.whatfix.com/ai) (non datée, assets 10/2026).
- [Éditeur] Ask Whatfix AI (bêta) transforme les questions en graphiques ; Quick Read répond dans Self Help depuis articles, Flows et PDF — [Fonctions IA](https://support.whatfix.com/docs/what-are-the-ai-features-powered-by-whatfix) (08/10/2026).
- [Éditeur] Auto reselect ouvre Studio, parcourt les étapes, s'arrête quand une saisie est nécessaire, puis attend relecture et enregistrement — [Auto reselect](https://support.whatfix.com/docs/element-reselection-automation) (06/05/2026).
- [Éditeur] Modèles Azure OpenAI privés, modèles Google Vertex AI aussi cités, région alignée sur le client, pas d'entraînement sur les données clients, requêtes conservées jusqu'à 2 ans après la fin de la relation — [Données IA](https://support.whatfix.com/docs/en/data-security-and-privacy-policies-for-whatfix-ai-features) (02/05/2025, >12 mois).
- [Tiers] Whatfix expérimentait dès 2024 des agents agissant dans les applications — [TechCrunch](https://techcrunch.com/2024/09/25/whatfix-raises-125m-to-provide-in-app-guides-to-users) (25/09/2024, >12 mois).

### Inferences
- Seek est le signal à surveiller : si Whatfix fait exécuter des tâches à un agent, produire des tutos en devient une extension plausible.
- La conversation chez Whatfix est un assistant de plus dans un tableau de bord. Notre fil unique reste un parti pris différent.

### Gaps
- Comment l'IA montre son plan, son avancement et ses erreurs : non établi. Plateformes des agents (web ou desktop) : non précisées. Statut et date de lancement de Seek : non établis, la bêta figure sur la page IA, sans annonce datée trouvée.

## 5. Distribution, intégrations, exports

### Takeaway
La diffusion principale est la superposition dans l'application. Les exports existent mais sont secondaires et, pour SCORM, réservés à l'Enterprise.

### Cited Findings
- [Éditeur] Connecteurs de bases de connaissances : Confluence, Zendesk, Freshdesk, SharePoint, entre autres — [Capacités Desktop](https://support.whatfix.com/desktop/docs/what-can-you-do-with-whatfix-desktop) (06/08/2026).
- [Éditeur] Standard : 2 intégrations maximum, 2 000 articles agrégés ; illimité à partir de Premium — [Pricing](https://whatfix.com/pricing/) (non daté).
- [Éditeur] Export vidéo, présentations, articles, PDF sur desktop — [Desktop](https://whatfix.com/products/digital-adoption-platform/desktop/) (non daté). PDF à tout stade, multilingue — [PDF](https://support.whatfix.com/desktop/docs/download-whatfix-pdf) (extrait, date non vérifiée).
- [Éditeur] SCORM 1.2 ou xAPI, l'un ou l'autre, comptes Enterprise, activation support, Flows en production seulement — [SCORM](https://support.whatfix.com/docs/scorm-package-export) (extrait, date non vérifiée).

### Inferences
- Whatfix vit dans l'application, nous vivons dans une plateforme de parcours. Les deux se complètent chez un client, sauf si C11 arrive.

### Gaps
- Bot Teams ou Slack pour les apprenants, code d'intégration intranet : non vérifiés. Export SCORM depuis un contenu desktop : non établi.

## 6. Expérience de l'apprenant

### Takeaway
L'apprenant est guidé dans le vrai logiciel, au moment du besoin. Pas de lecteur de formation, pas de parcours vidéo. Mirror couvre la pratique sur réplique.

### Cited Findings
- [Éditeur] Guidage par étapes, aide contextuelle par champ, validation du format de saisie, aide filtrée selon la page, listes de tâches jusqu'à achèvement — [Capacités Desktop](https://support.whatfix.com/desktop/docs/what-can-you-do-with-whatfix-desktop) (06/08/2026).
- [Éditeur] Guidage hors ligne sur des postes sans internet — [Desktop](https://whatfix.com/products/digital-adoption-platform/desktop/) (non daté).
- [Éditeur] Mirror : simulations, mode évaluation, quiz, jeux de rôle IA voix et chat, multilingue, web uniquement au tableau de prix — [Pricing](https://whatfix.com/pricing/) (non daté) ; [Communiqué Mirror](https://whatfix.com/newsroom/press-releases/whatfix-introduces-ai-roleplay-training-in-mirror-the-only-platform-combining-adaptive-ai-conversations-with-real-system-simulations/) (09/03/2026).
- [Utilisateurs] Un avis signale qu'un écart par rapport aux étapes fait sortir du Flow et oblige à recommencer — [G2, extrait](https://www.g2.com/products/whatfix/reviews) (non daté).

### Inferences
- Mirror occupe le terrain de notre C7 (mode Essai) sur le web. Sur desktop, aucune simulation Mirror n'apparaît : l'écart C7 + desktop existe, sous réserve de confirmation.

### Gaps
- Mirror sur application desktop : seule la mention « web » au tableau de prix, aucun démenti ni confirmation ailleurs. Rendu réel du Player : non observé.

## 7. Administration et entreprise

### Takeaway
Socle grand compte complet : rôles, étapes de publication, SSO, résidence des données, certifications. SCIM non vérifié.

### Cited Findings
- [Éditeur] Rôles cités : Editors, Content Managers, Account Managers — [Notification](https://support.whatfix.com/docs/how-do-i-receive-flow-failure-notification-email) (11/08/2026). Étapes Draft, Ready, Production — [PDF](https://support.whatfix.com/desktop/docs/download-whatfix-pdf) (extrait).
- [Éditeur] SOC 2 Type 2 (rapport ajouté en 02/2026), ISO 27001:2022, 27701, 27017 — [Trust Center](https://trust.whatfix.com/) ; [Conformité](https://trust.whatfix.com/compliance) (non datés, extraits).
- [Éditeur] SSO SAML 2.0 pour les éditeurs — [Livre blanc sécurité](https://whatfix.com/wp-content/uploads/2023/09/Whatfix-Security-Sep2023.pdf) (09/2023, >12 mois).
- [Éditeur] Hébergement US ou UE pour les installateurs, à aligner sur le centre de données du client — [Install Player](https://support.whatfix.com/desktop/docs/install-whatfix-desktop-player) (13/08/2026).
- [Éditeur] Analyses desktop : cohortes, entonnoirs, parcours Sankey, tests A/B — [Capacités Desktop](https://support.whatfix.com/desktop/docs/what-can-you-do-with-whatfix-desktop) (06/08/2026). Mais auto-tracking et propriétés d'événements indisponibles sur desktop en Product Analytics Standard — [Pricing](https://whatfix.com/pricing/) (non daté).
- [Éditeur] Déploiement Citrix/AVD : installation système sans mise à jour automatique ; publication par application — [Install Player](https://support.whatfix.com/desktop/docs/install-whatfix-desktop-player) (13/08/2026). Studio système sur VM : droits admin, et mise à jour par réinstallation — [Install Studio](https://support.whatfix.com/desktop/docs/installing-whatfix-desktop-studio) (extrait, date non vérifiée).
- [Éditeur] Citrix : l'utilisateur final « does not have to install anything to use Whatfix guidance for virtual apps. » — [Blog Citrix](https://citrix.com/blogs/2023/03/27/maximize-your-roi-on-desktop-apps-with-citrix-and-whatfix) (27/03/2023, >12 mois, billet invité d'un salarié Whatfix).
- [Éditeur] Support 24/5 au tableau des plans, mais « 24x7 » sur la page desktop : incohérence — [Pricing](https://whatfix.com/pricing/) ; [Desktop](https://whatfix.com/products/digital-adoption-platform/desktop/) (non datés). Vendr liste le 24/7 en option — [Vendr](https://vendr.com/marketplace/whatfix) (non daté).

### Inferences
- Le « rien à installer » de 2023 et la procédure de 2026 se concilient : rien pour le salarié, mais le travail est reporté sur l'IT, qui installe sur la VM et publie chaque application séparément.

### Gaps
- SCIM, détail des droits, piste d'audit, hébergement auto-géré : non établis. La page prix évoque un déploiement auto-hébergé et Vendr une création sur site, sans détail.

## 8. Mise à jour quand le logiciel change

### Takeaway
C'est le point faible documenté et notre angle principal. Whatfix détecte automatiquement sur le web, par test programmé, et répare de façon assistée. Sur desktop, la seule procédure documentée pour un utilisateur est la re-sélection manuelle. Rien n'indique que l'application mise à jour déclenche quoi que ce soit, ni que la vidéo ou le texte suivent.

### Cited Findings
**Détection**
- [Éditeur] Auto Testing : suites de tests programmées ou manuelles, rapport par e-mail et dashboard, étape défaillante signalée ; Chrome, Edge, Firefox ; cas de test à créer, pas d'enregistrement automatique depuis les Flows existants — [Auto Testing](https://support.whatfix.com/docs/auto-testing-2) (11/08/2026). La page ne mentionne pas le desktop.
- [Éditeur] Web uniquement, Premium, activation par le support — [Testing Whatfix Content, extrait](https://support.whatfix.com/docs/testing-whatfix-content) (404 au chargement direct, date inconnue).
- [Éditeur] Notification de panne : e-mail quotidien, et un Flow n'est déclaré en échec que lorsqu'un utilisateur s'y heurte ; activation par le représentant ou le support — [Notification](https://support.whatfix.com/docs/how-do-i-receive-flow-failure-notification-email) (11/08/2026).
- [Éditeur] Diagnostics : statut « Not Found » et codes par étape (propriété modifiée, CSS) — [Diagnostics](https://support.whatfix.com/docs/troubleshoot-flows-using-diagnostics) (extrait, date non vérifiée).

**Réparation**
- [Éditeur] Desktop : ouvrir Launch live edit, revenir à l'étape, re-sélectionner l'élément, enregistrer. Aucune détection automatique sur cette page — [Edit a Flow](https://support.whatfix.com/desktop/docs/editing-a-flow) (13/08/2026).
- [Éditeur] Auto reselect (bêta) : mode standard par sélecteurs, mode IA qui « uses vision AI to detect and heal element detection failures », avec consentement explicite du client ; lancement manuel, relecture, enregistrement. Whatfix chiffre la re-sélection manuelle à 4-5 heures par changement d'application, contre quelques minutes — [Auto reselect](https://support.whatfix.com/docs/element-reselection-automation) (06/05/2026).
- [Éditeur] La page IA promet d'adapter les guides quand applications et processus changent, sans préciser le mécanisme — [Page IA](https://website.whatfix.com/ai) (non datée).
- [Éditeur] Dernier recours : ajouter un sélecteur CSS — [Flow does not run correctly](https://support.whatfix.com/docs/flow-does-not-run-correctly) (extrait).
- [Éditeur] Whatfix publie deux mises à jour majeures par trimestre, et le Player doit parfois être réinstallé après mise à jour — [Software Updates](https://support.whatfix.com/docs/whatfix-software-updates) ; [Player](https://support.whatfix.com/desktop/docs/whatfix-player) (extraits, dates non vérifiées).

**Coût observé**
- [Tiers, faible] La maintenance liée aux changements d'interface reste un coût d'exploitation notable après mise en service, Auto Testing ne supprimant pas ce travail — [RFP.wiki](https://www.rfp.wiki/vendors/whatfix) (23/07/2026).
- [Biaisé] Fragilité des Flows liés aux éléments d'interface, citation de SoftwareReviews de seconde main — [ZoomInfo](https://pipeline.zoominfo.com/sales/whatfix-review) (2026).
- [Utilisateurs] Maintenance continue pour les auteurs malgré le no-code, un avis — [G2, extrait](https://www.g2.com/products/whatfix/reviews) (non daté).

### Inferences
- Sur desktop, un Flow cassé peut rester invisible tant qu'un salarié ne s'y heurte pas : c'est notre meilleur message. Notre rejeu proactif de tous les scénarios (brief, étape 18) n'a pas d'équivalent documenté côté Whatfix.
- Auto reselect corrige « où cliquer », pas « quoi dire ». Si un écran change de logique, le texte reste à reprendre. La page ne le dit pas : déduction à vérifier.
- Le rythme d'amélioration est rapide (bêta en 05/2026). Considérer cet écart comme temporaire, de 12 à 24 mois à mon estimation, et le défendre aussi par la vidéo, la voix et la conservation de l'ancienne version jusqu'à validation.

### Gaps
- Auto reselect sur desktop : non précisé (la page est dans la documentation web). Auto Testing sur desktop : non documenté. Régénération des vidéos ou PDF exportés après correction : non établie. Sort des traductions : non établi. Conservation de l'ancienne version jusqu'à validation : non établie. Taux de réussite d'Auto reselect : aucun chiffre indépendant.

## 9. Interface et design

### Takeaway
Faible matière : cette fiche repose sur des textes, sans capture. Les documents montrent un tableau de bord classique et un lexique produit dense.

### Cited Findings
- [Éditeur] Navigation type : Content > Flows > Edit > More > Auto reselect ; partage par icône Share ; Launch live edit ouvre Studio sur l'application — [Auto reselect](https://support.whatfix.com/docs/element-reselection-automation) (06/05/2026) ; [Edit a Flow](https://support.whatfix.com/desktop/docs/editing-a-flow) (13/08/2026).
- [Éditeur] Messages d'erreur sous forme de codes techniques (PROP_001, CSS_001) — [Diagnostics](https://support.whatfix.com/docs/troubleshoot-flows-using-diagnostics) (extrait).
- [Utilisateurs] Critiques ponctuelles sur l'expérience de création et sur le délai de passage Draft à Ready — [G2, extrait](https://g2.com/products/whatfix/reviews) (non daté).

### Inferences
- Le vocabulaire (Flows, Smart Tips, Beacons, Blockers, Launchers, Task Lists, Self Help) impose un apprentissage aux auteurs. Notre fil de conversation peut masquer ces notions.
- La remise en contexte par « live edit », qui rouvre l'étape dans le vrai logiciel, est un bon geste d'interface à réinterpréter.

### Gaps
- États vides, chargements, micro-interactions, ton des textes : non observés. Captures annotées : non réalisées (pas de navigateur, pas de compte), à faire sur les démos publiques si utile.

## 10. Prix et limites

### Takeaway
Prix non publié. Forfait par produit et plan, plus licences. Repère réel : 26-38 k$/an selon Vendr, hors options. Les limites du plan d'entrée poussent vers le haut.

### Cited Findings
- [Éditeur] Forfait par produit et plan, plus licences ; applications internes facturées sur le total des utilisateurs ayant accès, applications clients sur les MAU ; remises sur demande — [Pricing](https://whatfix.com/pricing/) (non daté).
- [Éditeur] Répartition : Standard (2 intégrations, 2 000 articles, traduction manuelle, enquêtes standard) ; Premium (traduction auto, intégrations illimitées) ; Enterprise (déploiement multi-applications) ; support desktop virtuel et hors ligne listés sur les trois plans. SCORM Enterprise — [SCORM](https://support.whatfix.com/docs/scorm-package-export) (extrait).
- [Éditeur] Vendus à part : Mirror, Session Replay ; Product Analytics Standard offert avec la DAP Web & Desktop — [Pricing](https://whatfix.com/pricing/) (non daté).
- [Tiers] Médiane 31 950 $, 26 210-37 914 $, conditions : offres contre signature rapide, frais d'onboarding parfois offerts, fin d'exercice en décembre — [Vendr](https://vendr.com/marketplace/whatfix) (non daté).
- [Biaisé] Fourchette 23 710-37 126 $/an chez un concurrent — [Userpilot](https://userpilot.com/blog/whatfix-pricing/) (date non vérifiée).
- Écartés car inutilisables : 59 $/utilisateur/mois sur [CostBench](https://www.costbench.com/software/digital-adoption-platform/whatfix/), incohérent avec Vendr ; 150 k$ d'ARR moyen sur un site de modèles SWOT, sans source.

### Inferences
- La facturation sur le total des accès rend coûteux un déploiement large à faible usage. Un prix par compte ou par logiciel documenté serait plus lisible pour une entreprise moyenne.
- Vendr agrège ses propres clients : l'échantillon penche sans doute vers des contrats modestes et sous-estime les déploiements Fortune 500.

### Gaps
- Tarif réel selon le nombre d'utilisateurs, prix de Mirror et de Premium, frais d'implémentation : non publiés. Les fonctions IA par plan : non listées dans les plans DAP lus.

## 11. Plaintes récurrentes

### Takeaway
Satisfaction globale élevée. Les reproches portent sur le prix, la courbe d'apprentissage, la maintenance et la fragilité des Flows. Je n'ai trouvé aucun avis indépendant propre au desktop, à Citrix ou à AVD.

### Cited Findings
- [Utilisateurs] Notes : G2 environ 4,5-4,6/5 sur 518-549 avis — [G2](https://g2.com/products/whatfix/reviews) ; Capterra 4,6 sur 77 — [Capterra](https://capterra.com/p/143008/Whatfix/reviews/) ; Gartner 4,5 sur 239-249 — [Gartner](https://www.gartner.com/reviews/product/whatfix-digital-adoption-platform) (extraits non datés, snapshots divergents).
- [Utilisateurs] Prix élevé pour les petites structures et options en sus — [G2, pages comparatives](https://www.g2.com/compare/walkme-vs-whatfix) (page exacte non vérifiée) ; licences freinant l'extension en interne — [G2 Pricing](https://www.g2.com/products/whatfix/pricing) (résumés, non datés). Avis opposés existent : certains trouvent la tarification simple.
- [Utilisateurs] Tarif opaque et délai d'implémentation peu adaptés aux petites équipes — [TrustRadius, extrait](https://www.trustradius.com/products/whatfix/reviews?qs=pros-and-cons) (libellé 2024, >12 mois probable).
- [Utilisateurs] Courbe d'apprentissage et maintenance malgré le no-code ; CSS requis ; décrochage du Flow — [G2, extrait](https://www.g2.com/products/whatfix/reviews) (non daté).
- [Utilisateurs] Point fort récurrent : création no-code par des équipes non techniques — [G2, extrait](https://g2.com/products/whatfix/reviews) (non daté).

### Inferences
- Les plaintes de maintenance existent mais pèsent moins que le prix et l'apprentissage dans les extraits. Rester prudent : « faux dès la première mise à jour » n'est pas un cri général chez ses clients actuels, qui sont structurés avec des équipes dédiées.

### Gaps
- Fréquence réelle de chaque plainte : non mesurable sans accès aux avis complets. Reddit : aucun fil trouvé. Avis desktop ou Citrix : aucun trouvé, ce qui ne prouve pas leur absence.

## Idées absentes du brief et frustrations à éviter

### Takeaway
Six idées méritent un examen, dont une prioritaire : le test de contrôle programmé. Elles restent des propositions à valider avant d'entrer en section 13 (C14 et suivantes).

### Cited Findings
- Sources des idées : [Capacités Desktop](https://support.whatfix.com/desktop/docs/what-can-you-do-with-whatfix-desktop) (06/08/2026), [Auto Testing](https://support.whatfix.com/docs/auto-testing-2) (11/08/2026), [Diagnostics](https://support.whatfix.com/docs/troubleshoot-flows-using-diagnostics) (extrait), [Pricing](https://whatfix.com/pricing/) (non daté), [Communiqué Mirror](https://whatfix.com/newsroom/press-releases/whatfix-introduces-ai-roleplay-training-in-mirror-the-only-platform-combining-adaptive-ai-conversations-with-real-system-simulations/) (09/03/2026), [Flow does not run correctly](https://support.whatfix.com/docs/flow-does-not-run-correctly) (extrait).

### Inferences

**À reprendre (efforts estimés par moi)**

| Idée | Bénéfice | Adaptation chez nous | Effort |
|---|---|---|---|
| Test de contrôle programmé, avec rapport par étape | Prouver « toujours à jour » sans attendre une version déclarée | Rejeu sans enregistrement, planifié, avec rapport envoyé à l'admin : étape, cause, proposition de refaire | Moyen |
| Diagnostic par étape en langage clair | Comprendre vite une panne de rejeu | Causes « élément déplacé, libellé changé, écran nouveau », sans code d'erreur | Faible |
| Validation de la saisie par champ | Éviter les erreurs dans le logiciel, pas seulement former | Extension de C11 : format attendu vérifié au guidage | Moyen |
| Recherches sans réponse dans l'aide | Repérer les formations manquantes | Ajout à C6 : questions de l'assistant restées sans contenu | Faible |
| Mode hors ligne | Ouvrir les sites industriels et postes isolés | Paquet de formation lisible sans connexion, à arbitrer | Élevé |
| Jeu de rôle IA couplé au logiciel | Former service client et vente | Extension de C7, à garder pour plus tard | Élevé |

Le repérage IA de données personnelles est déjà couvert par notre floutage automatique (brief, section 8), et l'export SCORM/xAPI par notre section 7. Avertir qu'un scénario enregistré en recette peut différer de la production n'est pas prévu : à ajouter comme contrôle dans le rejeu.

**À éviter**

| Frustration observée | Comment l'éviter |
|---|---|
| Prix opaque, vente obligatoire | Prix publiés, essai en libre-service (C13) |
| Fonctions activées par e-mail au support | Options activables dans les réglages |
| Panne découverte par le salarié | Rejeu proactif, signalement C6 en secours |
| Sortie de parcours au moindre écart | En C11, reprise au bon endroit plutôt que redémarrage |
| CSS pour un habillage simple | Kit de marque sans code |
| Vidéo en file d'attente, lien par e-mail valable 24 h | Lien stable et état d'avancement visible |
| Citrix : une publication par logiciel, pas de mise à jour automatique en système | Pour C11, prévoir MSI et mise à jour centralisée dès la conception |
| Lexique produit lourd | Vocabulaire métier, tout passe par la conversation |

### Gaps
- La valeur commerciale du mode hors ligne et du jeu de rôle pour les entreprises moyennes n'a pas été mesurée.
- Comparaison détaillée avec WalkMe, Scribe ou les autres fiches : hors périmètre de cette note.
