# Guidde (guidde.com) : analyse concurrentielle à partir de sources publiques

Notes arrêtées au 30/10/2026. Sources publiques uniquement, aucun compte créé, aucun outil de navigateur.

**Légende de provenance.** [ÉDITEUR] = déclaration de Guidde (site, aide, notes de version, fiche Chrome). [UTILISATEUR] = avis d'utilisateur lu directement sur la plateforme d'avis. [UTILISATEUR, indirect] = avis rapporté par un tiers. [CONCURRENT] = texte écrit par un concurrent de Guidde, donc biaisé. [TIERS] = annuaire ou média sans intérêt commercial direct identifié. **[>12 mois]** = source ou fait antérieur au 30/10/2025.

**Dates.** « date relative » signifie que la page affiche seulement « mis à jour il y a X », sans date exacte (lecture du 30/10/2026). « © 2026 » signifie que seul le pied de page date le contenu.

**Limites de collecte.** G2, Capterra.com, Capterra.ca et GetApp ont refusé l'accès (403) : aucun contournement tenté, donc aucun avis G2 ni Capterra lu en direct. L'article d'aide 6576303 (capture pas à pas) répond 404 : seul son extrait dans l'index de recherche est connu. Aucun fil Reddit trouvé. Les pages ont été lues via un outil de récupération qui les résume : les points critiques (plans, Agent Skill) sont à revérifier mot pour mot lors du test en compte. Aucune capture d'écran dans ces notes, l'interface n'a pas été vue directement.

## Vérification de l'affirmation du brief : Guidde capture-t-il les applications de bureau ?

### Takeaway
**Oui, et le brief est faux sur ce point.** La section 2 du brief dit que Guidde ne travaille que sur des pages web publiques ou depuis le navigateur, et ne va ni dans les logiciels de bureau ni dans l'intranet. Guidde a une application de bureau Windows et macOS, disponible au moins depuis février 2025, et son extension fonctionne sur toute application web, y compris derrière une connexion. La vraie différence avec notre produit est ailleurs : chez Guidde, **un humain exécute la tâche**, et aucune source publique ne montre un agent qui pilote le logiciel ni un rejeu automatique.

### Cited Findings
- [ÉDITEUR] Page d'accueil : la capture se fait par extension de navigateur, application mobile ou application de bureau, avec une page de téléchargement dédiée — [Guidde, accueil, © 2026](https://www.guidde.com/).
- [ÉDITEUR] FAQ : l'application Desktop Capture (Mac et Windows) capture toute application de bureau, sur les plans Business et Enterprise — [FAQ, 16/04/2026](https://help.guidde.com/en/articles/8110021-guidde-faq).
- [ÉDITEUR] Prérequis : Windows 10 ou plus, macOS 11 ou plus, plus un installeur Windows distinct compatible NPU. Sur macOS : droit d'enregistrement d'écran et bascule Accessibilité. Capture de l'écran entier ou d'une fenêtre choisie sur aperçu. Le son système n'est pas capté — [Aide, Desktop Application, date relative](https://help.guidde.com/en/articles/9760354-desktop-application).
- [ÉDITEUR] Modèles disponibles à la capture de bureau : procédure (SOP), démo produit, parcours d'écran, annonce de fonction, tutoriel, onboarding, article de base de connaissances, documentation de processus, démo interactive — [Aide, Desktop Application, date relative](https://help.guidde.com/en/articles/9760354-desktop-application).
- [ÉDITEUR] Logiciels cités : Excel, PowerPoint, Word, Outlook, Slack, Teams, Zoom, QuickBooks Desktop, Sage, SAP, Oracle, Microsoft Dynamics 365, Adobe, Figma, Sketch, CAO. Article marketing dont les chiffres de plans sont incohérents avec la page de prix (voir point 10) — [Guidde Knowledge Hub, 08/09/2026](https://www.guidde.com/knowledge-hub/scribe-desktop-capture-pricing-guide-2026).
- [TIERS] Annonce du lancement pour Mac et Windows, avec Excel, Tableau et SAP en exemples **[>12 mois]** — [AlternativeTo, 27/02/2025](https://alternativeto.net/news/2025/2/guidde-launches-ai-desktop-capture-for-windows-and-mac/).
- [ÉDITEUR] La narration Magic Mic est disponible dans l'application de bureau depuis novembre 2025 — [Notes de version 2025](https://help.guidde.com/en/articles/11748276-release-notes-2025-discover-what-s-new-in-guidde).
- [ÉDITEUR] Web derrière connexion : le plan gratuit annonce « Any web app » — [Prix, © 2026](https://www.guidde.com/pricing). Les intégrations visent Salesforce et ServiceNow — [Intégrations, © 2026](https://www.guidde.com/integrations). L'extension se déploie par stratégie de groupe ou Intune — [Collection Broadcast, consultée le 30/10/2026](https://help.guidde.com/en/collections/10126379-broadcast).
- [ÉDITEUR] Pages refusées par l'extension : onglet vide et adresses localhost. Aucune mention d'une exclusion de l'intranet **[>12 mois]** — [Aide, page non prise en charge, 12/05/2024](https://help.guidde.com/en/articles/8232434-i-receive-a-message-that-the-page-is-not-supported-by-the-browser).
- [ÉDITEUR] Limite de la capture de bureau : le floutage pendant la capture (Magic Blur, Manual Blur) est réservé à l'extension — [Aide, informations sensibles, 03/05/2026](https://help.guidde.com/en/articles/10383126-how-to-hide-sensitive-information).
- [ÉDITEUR] Panne documentée sous Windows : écran vide ou message indiquant qu'aucune fenêtre n'est détectée, attribué à un conflit entre GPU dédié et GPU intégré, résolu en forçant le GPU intégré — [Aide, dépannage Windows, 13/05/2026](https://help.guidde.com/en/articles/15081515-troubleshooting-windows-desktop-app-blank-screen-capture-not-starting).
- [ÉDITEUR] Le flux mobile se fait par application de recopie d'écran via la version bureau, et non par une application mobile dédiée, ce qui contredit la formule de la page d'accueil — [FAQ, 16/04/2026](https://help.guidde.com/en/articles/8110021-guidde-faq).

### Inferences
- Le brief doit être corrigé. Formulation proposée : « Guidde va sur le bureau, mais un humain doit faire la tâche devant la caméra, et refaire la capture quand le logiciel change. Notre agent exécute, rejoue et garde les captures brutes sur le poste. »
- Le différenciateur 1 (« il va où les autres ne vont pas ») n'est plus défendable tel quel contre Guidde. Les différenciateurs 2 (mise à jour) et 3 (captures locales) tiennent à ce stade.
- Pour un environnement Citrix ou RDP, une capture de fenêtre devrait produire une image, mais la qualité de la détection d'étapes y est inconnue. C'est une hypothèse, à tester.
- La bascule Accessibilité sur macOS suggère une lecture de l'interface au-delà des pixels, sans preuve.

### Gaps
- Aucun document public n'explique comment l'application de bureau identifie les éléments cliqués ni si elle capte le texte saisi : l'article parle des clics, et ne mentionne la saisie que pour les zooms et surlignages.
- Aucune source sur Citrix, Azure Virtual Desktop, RDP ou les vieux clients lourds (Win32, Java). L'article du 08/09/2026 n'en parle pas.
- Aucune confirmation explicite pour un intranet sur réseau privé ou VPN : le fonctionnement sur session connectée est établi, l'accès réseau privé est déduit.
- Qualité réelle de la capture de bureau face à la capture navigateur : aucun retour indépendant trouvé. À tester en compte.

## 1. Inscription et première valeur

### Takeaway
Entrée très légère : sans mot de passe, sans carte, essai Business de 7 jours qui démarre à la création de l'espace. Le temps réel jusqu'au premier guide n'est mesuré par aucune source indépendante.

### Cited Findings
- [ÉDITEUR] Connexion par Google, Microsoft ou lien magique par e-mail, sans mot de passe **[>12 mois]** — [Aide, connexion, 04/07/2024](https://help.guidde.com/en/articles/6360998-signing-in-to-guidde). Toujours confirmé par la [FAQ, 16/04/2026](https://help.guidde.com/en/articles/8110021-guidde-faq).
- [ÉDITEUR] Essai : 7 jours, déclenché par la création de l'espace, avec un bandeau de décompte. Inclus : guides pas à pas, voix IA, capture de bureau, création depuis PDF/PPTX/DOCX, floutage après capture, un kit de marque, copie en HTML ou Word. Exclus : exports MP4, PDF et PPTX — [Aide, essai, date relative](https://help.guidde.com/en/articles/10107786-free-7-days-business-trial).
- [ÉDITEUR] Pas de carte bancaire demandée pour l'essai — [Prix, © 2026](https://www.guidde.com/pricing).
- [ÉDITEUR] Fin d'essai : bascule automatique vers le plan gratuit. Rien n'est supprimé, mais seules les 25 vidéos les plus récentes restent modifiables — [Aide, essai, date relative](https://help.guidde.com/en/articles/10107786-free-7-days-business-trial).
- [ÉDITEUR] Un collègue invité à modifier reçoit 5 jours de droits Créateur, puis redevient Lecteur sans siège payé — [Aide, partage, 22/03/2026](https://help.guidde.com/en/articles/6362194-share-guiddes-and-playlists).
- [ÉDITEUR] Frictions retirées en 2026 : plus de description obligatoire avant capture, en mars pour l'extension, en mai pour le bureau. Modèles « Que créez-vous aujourd'hui ? » en juillet, sur tous les plans — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Kit de marque automatique : logos, couleurs et couvertures détectés depuis le site de l'entreprise — [Aide, Brand Kit, date relative](https://help.guidde.com/en/articles/6721444-brand-kit).
- [ÉDITEUR] Point de friction technique : si le lien magique s'ouvre dans un autre navigateur que celui de l'extension, il faut copier le lien ; seuls Chrome et Edge sont pris en charge **[>12 mois]** — [Aide, connexion, 04/07/2024](https://help.guidde.com/en/articles/6360998-signing-in-to-guidde).

### Inferences
- Parcours probable : connexion, création d'espace, installation de l'extension, épingle, capture, génération. Soit environ 5 gestes avant le premier résultat, à vérifier en compte.
- L'absence d'export MP4 en essai retient la valeur juste assez pour pousser à payer, sans bloquer la démonstration. Notre C13 (tuto offert) doit décider explicitement ce qui sort de l'essai.

### Gaps
- Nombre exact d'écrans, questions d'onboarding, durée réelle jusqu'au premier guide : non documentés. À établir par le test en compte.
- Le déclenchement de l'essai au moment où l'on crée l'espace, et non au premier usage, n'a pas de retour utilisateur connu.

## 2. Création de contenu

### Takeaway
L'humain fait la tâche, l'IA transforme ensuite la trace en vidéo et en document. Six entrées assistées par l'IA existent : capture pas à pas, enregistrement d'écran, Magic Mic, téléversement vidéo, fichier PDF/PPTX/DOCX, et mobile. Les gains de temps annoncés (11x, 90 %) ne sont pas vérifiés de façon indépendante.

### Cited Findings
- [ÉDITEUR] Capture pas à pas : lancement depuis l'icône « G » rouge, suivi des clics, saisies et changements d'URL (extrait d'index seulement, l'article répond 404) — [Aide, capture automatisée, 6576303, extrait](https://help.guidde.com/en/articles/6576303-recording-automated-step-by-step-videos).
- [ÉDITEUR] Enregistrement d'écran : temps réel, voix ou caméra de l'utilisateur, ou Magic Mic. Résultat : une seule étape vidéo, plus couverture et fin automatiques. Durée maximale de 10 min, 30 min en Enterprise. Magic Mic réservé à Business et Enterprise — [Aide, Screen Recording, date relative](https://help.guidde.com/en/articles/11045453-screen-recording).
- [ÉDITEUR] Magic Mic transforme la narration en voix off IA modifiable. Parler en cliquant crée une étape vidéo sans bulle ; cliquer en silence crée une étape fixe avec bulle automatique. L'article affirme que la voix d'origine n'est ni enregistrée ni stockée — [Aide, Desktop Application, date relative](https://help.guidde.com/en/articles/9760354-desktop-application).
- [ÉDITEUR] Téléversement MP4 ou WebM : transcription, voix IA et découpage en chapitres (Business et Enterprise). Fichiers PDF, PPTX, DOCX jusqu'à 100 Mo depuis mars 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Depuis mobile ou tablette (navigateur) : téléversement ou enregistrement, IA sur la narration, pas de surlignage ni de bulles automatiques, montage sur ordinateur uniquement — [Aide, mobile, 21/07/2026](https://help.guidde.com/en/articles/15287711-create-a-guidde-from-mobile-or-tablet-recordings).
- [ÉDITEUR] Création manuelle : bouton « New » en haut à droite, choix du format (paysage, standard, portrait, tablette), format figé ensuite, sans IA — [Aide, création, 06/05/2026](https://help.guidde.com/en/articles/10657059-how-to-create-a-new-guidde-from-scratch).
- [ÉDITEUR] Généré automatiquement : vidéo et document de référence, voix off, sous-titres, couverture et fin, bulles, texte ALT — [Aide, Document Editor, date relative](https://help.guidde.com/en/articles/9997243-the-document-editor).
- [ÉDITEUR] Corrections d'une capture ratée : mettre en pause, refaire l'action, reprendre, réordonner les étapes — [Extrait d'aide, Add Steps](https://help.guidde.com/en/articles/9113291-add-steps-in-the-video-editor).
- [ÉDITEUR] Assistant de rédaction : réécriture en masse de plusieurs étapes depuis mai 2026, sur Business et Enterprise — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Gain revendiqué : 11 fois plus rapide — [Guidde, accueil, © 2026](https://www.guidde.com/). Témoignage d'un VP de Nayax : 90 % de temps de production en moins — [Chrome Web Store, 15/10/2026](https://chromewebstore.google.com/detail/guidde-video-documentatio/oacmmmjedhheaijfjidilonpngccnhdl).
- [CONCURRENT] Les scripts IA demanderaient des retouches manuelles, sans source citée — [Dupple, mai 2026 selon la page](https://dupple.com/reviews/guidde).

### Inferences
- La qualité dépend de l'exécutant : une hésitation ou une erreur humaine se retrouve dans la trace. C'est un argument pour un agent qui répète avant d'enregistrer.
- La distinction étape fixe ou étape vidéo, pilotée par le fait de parler ou non, est une convention d'interaction subtile. Elle risque de surprendre et devrait être rendue visible dans notre produit, si nous proposons un jour une capture humaine.

### Gaps
- Temps total réel pour un tuto de 2 minutes : aucun chronométrage indépendant trouvé.
- Taux d'erreur de la détection d'étapes : inconnu.
- La limite de 100 étapes : voir point 10.

## 3. Montage et habillage

### Takeaway
Éditeur complet, orienté étapes plutôt que timeline libre. Beaucoup de finitions restent manuelles (zoom, placement des éléments) ; l'automatique dépend du modèle choisi. Les avatars sont une option Enterprise payante.

### Cited Findings
- [ÉDITEUR] **Zooms** : manuels par défaut, étape par étape. Automatiques seulement en cas d'usage Employee Training avec Magic Mic, sur les zones de clic détectées — [Aide, Motion, date relative](https://help.guidde.com/en/articles/8173774-add-motion-to-your-guiddes-with-animations-pan-zoom-and-transitions).
- [ÉDITEUR] **Curseur** : modèle Screen Walkthrough avec curseur animé et effets de clic, tous plans, septembre 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde). Article dédié : [Control the Cursor Effect](https://help.guidde.com/en/articles/17229764-control-the-cursor-effect-in-the-video-editor), non lu.
- [ÉDITEUR] **Coupes** : découpe au repère, rognage par les bords, vitesse de 1x à 2x, étapes silencieuses à 1,5x par défaut. La vitesse ne touche pas la voix. L'article ne décrit pas de suppression des silences — [Aide, édition manuelle, 29/09/2026](https://help.guidde.com/en/articles/10009935-manual-editing-of-video-steps).
- [ÉDITEUR] **Voix off** : script modifiable par étape, 6 000 caractères par étape, pauses personnalisées, vitesse, enregistrement propre limité à 60 s par étape, import MP3 ou WAV de 10 Mo. Voix IA en Business et Enterprise, voix premium en Enterprise ou option Business, voix clonées en option — [Aide, Speaker Editor, date relative](https://help.guidde.com/en/articles/10200246-speaker-editor-edit-the-ai-generated-voiceover-or-record-upload-your-own).
- [ÉDITEUR] **Dictionnaire d'espace** : termes, orthographe et prononciation appliqués aux transcriptions, avril 2026, Business et Enterprise — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] **Sous-titres** : éditeur dédié, téléchargement, incrustation dans le MP4 depuis août 2026 sur Pro, Business et Enterprise — [Aide, éditeur vidéo, date relative](https://help.guidde.com/en/articles/9790578-editing-guidde-videos) et [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] **Chapitres** : les étapes servent de structure ; une vidéo importée peut être découpée en chapitres — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] **Kit de marque** : couvertures, logos, 5 couleurs, polices de bulles, voix par défaut, apparence des étapes. 1 kit en Pro et Business, 5 en Enterprise — [Aide, Brand Kit, date relative](https://help.guidde.com/en/articles/6721444-brand-kit).
- [ÉDITEUR] **Consignes rédactionnelles de marque** : ton et règles déduits de contenus existants, étendus aux sous-titres, transcriptions et traductions, Enterprise — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] **Modèles** : prêts à l'emploi sur tous les plans, personnalisés en Enterprise — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] **Avatars** : option Enterprise, avatars de stock, personnalisés ou aux couleurs de la marque, formats pied, buste, bulle. Pas d'aperçu animé dans l'éditeur, e-mail une fois le traitement fini **[>12 mois]** — [Aide, avatars, 29/07/2025](https://help.guidde.com/en/articles/10714551-ai-avatars-bring-your-videos-to-life).
- [ÉDITEUR] **Musique** : pistes de fond, volume réglable sous 5 % depuis mai 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] **Transitions** : l'article en annonce 22 et, plus haut, 13, ce qui est incohérent — [Aide, Motion, date relative](https://help.guidde.com/en/articles/8173774-add-motion-to-your-guiddes-with-animations-pan-zoom-and-transitions).
- [ÉDITEUR] Limites de l'éditeur : flou statique sur les étapes vidéo, sans suivi du contenu qui bouge — [Aide, informations sensibles, 03/05/2026](https://help.guidde.com/en/articles/10383126-how-to-hide-sensitive-information). Couleur de la barre de navigateur non modifiable — [Aide, éditeur vidéo, date relative](https://help.guidde.com/en/articles/9790578-editing-guidde-videos).
- [CONCURRENT, erreur] Le comparatif Trupeer affirme que Guidde n'a pas d'avatar. C'est contredit par l'aide de Guidde — [Trupeer, 29/10/2026](https://www.trupeer.ai/tools-comparison/guidde-vs-trupeer-features).

### Inferences
- Le zoom automatique n'est pas généralisé chez Guidde. Notre montage automatique (brief, étape 10) peut être un vrai argument si la qualité suit.
- Le flou statique sur vidéo est un risque de fuite que notre floutage automatique doit traiter en suivant l'élément.

### Gaps
- Nombre et qualité des voix françaises : non établis.
- Présence réelle de chapitres dans le lecteur final : voir point 6.
- Prix des options avatars et voix clonées : non publics.

## 4. Expérience conversationnelle et agentique

### Takeaway
Guidde n'a pas d'agent de création conversationnel visible. L'IA parle à l'utilisateur à trois endroits : **Ask Guidde** (questions sur la bibliothèque), **Collections** (plan proposé puis validé), et l'assistant de rédaction. Rien ne montre un agent qui exécute une tâche, affiche son avancement ou se corrige seul.

### Cited Findings
- [ÉDITEUR] **Collections** est le flux le plus proche d'un plan à valider : décrire objectif et public, répondre à quelques questions, recevoir une structure avec guides notés High, Good ou Fair, modifier ou régénérer, approuver, puis générer. Enterprise, 5 collections par mois et par utilisateur — [Aide, Collections, 02/09/2026](https://help.guidde.com/en/articles/15164053-create-ai-powered-collections).
- [ÉDITEUR] **Ask Guidde** : question en langage naturel, réponse pas à pas puis guides liés, suite de conversation, réponse copiable avec liens, respect des droits d'accès, bouton de retour. Si rien n'est trouvé, le système le dit. Accès depuis l'accueil ou un canal. Enterprise — [Aide, Ask Guidde, 23/08/2026](https://help.guidde.com/en/articles/16425822-ask-guidde-to-find-answers-across-your-library-and-channels).
- [ÉDITEUR] **Serveur MCP** en lecture seule pour Claude, Microsoft 365 Copilot, Glean, Slackbot et autres clients. Outils de recherche, lecture d'un guide, liste des canaux, identité. Aucun outil de création ou de modification. Option Enterprise — [Aide, Guidde MCP, date relative](https://help.guidde.com/en/articles/16645297-guidde-mcp).
- [ÉDITEUR] L'agent connecté peut préférer le web à la bibliothèque Guidde, d'où une formulation explicite parfois nécessaire ; une seule connexion d'espace à la fois ; jetons de 14 jours — [Aide, Guidde MCP, date relative](https://help.guidde.com/en/articles/16645297-guidde-mcp).
- [ÉDITEUR] Avancement : la traduction montre une fenêtre de progression par langue — [Aide, traduction, date relative](https://help.guidde.com/en/articles/10994223-multi-language-translation-automatic-localization). Les avatars prévoient un e-mail à la fin — [Aide, avatars, 29/07/2025](https://help.guidde.com/en/articles/10714551-ai-avatars-bring-your-videos-to-life) **[>12 mois]**.
- [ÉDITEUR] Le chatbot de support se déclare IA et permet de demander un humain — [Aide, transparence IA, 29/07/2026](https://help.guidde.com/en/articles/14935500-ai-transparency-content-disclosure).

### Inferences
- Notre fil unique piloté par un agent n'a pas d'équivalent public chez Guidde. Le risque vient plutôt de leur assemblage : Ask, MCP, Skill et modèles de capture pourraient se réunir en agent, sans preuve que ce soit prévu.
- Le système de notation High, Good, Fair est un bon modèle d'explication sobre pour notre agent lorsqu'il propose de réutiliser des contenus.

### Gaps
- Aucun élément public sur une correction par l'IA de ses propres erreurs de capture.
- Langues d'Ask Guidde non documentées.
- Pertinence réelle d'Ask et du MCP : aucun avis indépendant trouvé.

## 5. Distribution

### Takeaway
Diffusion très large dans les outils d'entreprise, avec un choix net : **intégration vivante** (iframe, mise à jour seule) ou **export figé**. Le web est couvert, y compris par un widget contextuel, mais je n'ai trouvé **aucune intégration Microsoft Teams** ni guidage in-app documenté pour les logiciels de bureau.

### Cited Findings
- [ÉDITEUR] Trois niveaux d'accès : toute personne avec le lien (non indexé), tout l'espace, ou accès restreint. Partage par e-mail, canaux ou individus, avec vidéo, document ou les deux. Pas de compte requis pour ouvrir un lien. Public par défaut sur Free et Pro — [Aide, partage, 22/03/2026](https://help.guidde.com/en/articles/6362194-share-guiddes-and-playlists).
- [ÉDITEUR] Export : copie figée, sans mise à jour. Embed : iframe vivante, vidéo, document ou les deux. Formats d'export : contenu intégré, MP4, PDF, HTML **[>12 mois]** — [Aide, Export vs Embed, 14/09/2025](https://help.guidde.com/en/articles/12281670-export-guiddes-vs-embed-guiddes). Le document existe aussi en Word et Markdown — [Aide, Document Editor, date relative](https://help.guidde.com/en/articles/9997243-the-document-editor).
- [ÉDITEUR] Exports MP4, GIF, PDF sur plans payants uniquement — [FAQ, 16/04/2026](https://help.guidde.com/en/articles/8110021-guidde-faq).
- [ÉDITEUR] **SCORM** 1.2 ou 2004, guide ou playlist, en Enterprise depuis juin 2025 — [Notes de version 2025](https://help.guidde.com/en/articles/11748276-release-notes-2025-discover-what-s-new-in-guidde) **[>12 mois]**. Le paquet embarque le lecteur en iframe, donc les modifications publiées s'y reflètent sans nouveau dépôt — [Aide SCORM, extrait](https://help.guidde.com/en/articles/11718601-export-your-guiddes-as-a-scorm-package-for-lms).
- [ÉDITEUR] **Intégrations listées (20)** : Beamer, Bitbucket, Chrome, ClickUp, Confluence, GitHub, GitLab, Google Drive, Intercom, Edge, OneDrive, Notion, ServiceNow, Salesforce, SharePoint, Slack, Webflow, WordPress, Zendesk, Zoom. Teams et LMS absents de la liste — [Intégrations, © 2026](https://www.guidde.com/integrations).
- [ÉDITEUR] Aide supplémentaire : Document360, GitBook, Guru, monday.com, PowerPoint, Trainual, Freshdesk, HubSpot — [Collection Share, Embed, Export](https://help.guidde.com/en/collections/3536669-share-embed-export). Fin (Intercom) et Gmail — [Collection Intégrations](https://help.guidde.com/en/collections/3536676-integrations).
- [ÉDITEUR] **Slack** : recherche, lecture et partage dans Slack, tous plans **[>12 mois]** — [Aide, Slack, 12/03/2025](https://help.guidde.com/en/articles/6362281-guidde-for-slack).
- [ÉDITEUR] Publication d'un guide en page Confluence ou SharePoint synchronisée, Enterprise, juillet 2026 ; embed.ly en juin 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde). SharePoint : embed connecté ou collage figé — [Aide, SharePoint, 20/09/2026](https://help.guidde.com/en/articles/6976528-adding-guiddes-to-microsoft-sharepoint).
- [ÉDITEUR] Incohérence : l'article Export vs Embed classe Confluence parmi les plateformes sans iframe, alors que l'article Confluence décrit l'embed par la commande iframe — [Export vs Embed, 14/09/2025](https://help.guidde.com/en/articles/12281670-export-guiddes-vs-embed-guiddes) **[>12 mois]** ; [Confluence, 27/07/2025](https://help.guidde.com/en/articles/6364643-embed-guidde-videos-in-confluence) **[>12 mois]**.
- [ÉDITEUR] **Broadcast** : widget dans les applications web. Recommandations par URL exacte, puis playlist, URL partielle, date. Lecture muette au premier passage, recherche sur transcriptions avec saut au bon instant. L'article parle d'applications sur navigateur **[>12 mois]** — [Aide, Broadcast, 22/09/2025](https://help.guidde.com/en/articles/10434881-guidde-broadcast).
- [ÉDITEUR] L'analyse du contexte se fait localement dans le navigateur, avec une identité par employé — [Aide, extension Broadcast, date relative](https://help.guidde.com/en/articles/10831502-guidde-broadcast-browser-extension). Une API JavaScript ouvre vidéo, playlist ou recherche **[>12 mois]** — [Aide, API Broadcast, 29/09/2025](https://help.guidde.com/en/articles/9736604-broadcast-api). Correspondance d'URL par joker en février 2026, panneau de diagnostic en mars 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Prix de Broadcast non public, sur démonstration — [Prix, © 2026](https://www.guidde.com/pricing).
- [CONCURRENT] Trupeer dit qu'il n'y a pas de base de connaissances hébergée avec domaine personnalisé ni recherche IA. Ask Guidde et les Collections contredisent en partie cette affirmation, le domaine personnalisé restant à vérifier — [Trupeer, 29/10/2026](https://www.trupeer.ai/tools-comparison/guidde-vs-trupeer-features).

### Inferences
- La logique est : la plateforme reste la source, le reste n'est qu'une fenêtre sur elle. Même le SCORM est une iframe. C'est simple, mais rend le contenu dépendant de la disponibilité de Guidde et des droits d'accès de l'apprenant dans un LMS.
- Une absence de Teams serait une ouverture directe pour notre C4, à vérifier car elle reste un constat d'absence.
- Le contraste Export/Embed devrait être repris tel quel dans notre interface : l'utilisateur doit savoir si son contenu restera à jour.

### Gaps
- Teams : aucun document trouvé, ni preuve formelle d'absence.
- Authentification de l'apprenant dans une iframe (SharePoint, Confluence) : non documentée.
- Remontée de la complétion dans le LMS via le paquet SCORM : non établie, l'extrait lu n'en parle pas.
- Domaine personnalisé pour une bibliothèque publique : non établi.

## 6. Expérience de l'apprenant

### Takeaway
Le spectateur reçoit vidéo et document par un simple lien. Le lecteur est riche en mode Broadcast, avec trois tailles et une recherche dans les transcriptions. L'expérience mobile est peu documentée, et il n'y a pas d'application dédiée.

### Cited Findings
- [ÉDITEUR] Lecteur Broadcast : Mini (muet avec sous-titres), Élargi (texte à côté de la vidéo), Théâtre (80 % de l'écran). Commandes : lecture, volume, sous-titres, navigation dans la playlist, partage, vitesse **[>12 mois]** — [Aide, lecteur, 10/02/2025](https://help.guidde.com/en/articles/10490905-using-the-broadcast-player).
- [ÉDITEUR] Recherche sur titres, transcriptions, tags et descriptions, avec saut horodaté si le terme apparaît dans la transcription **[>12 mois]** — [Aide, Broadcast, 22/09/2025](https://help.guidde.com/en/articles/10434881-guidde-broadcast).
- [ÉDITEUR] Le spectateur choisit sa langue par une icône ; le widget intégré peut suivre la langue de la page hôte (désactivé par défaut) — [Aide, traduction, date relative](https://help.guidde.com/en/articles/10994223-multi-language-translation-automatic-localization) et [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Interactions : actions de fin d'étape (une sur tous les plans, jusqu'à six en Business et Enterprise) renvoyant vers une étape, un guide ou un lien — [Aide, interactions, 05/07/2026](https://help.guidde.com/en/articles/8173735-how-to-add-interactions-action-items-to-your-guiddes).
- [ÉDITEUR] Démo interactive : points chauds créés depuis les clics, modifiables, avec branchements ; la vidéo attend le clic à chaque étape. Perdu en MP4, marqueurs statiques en PDF, plein écran désactivé sur iOS — [Aide, démos interactives, 03/09/2026](https://help.guidde.com/en/articles/16801254-create-interactive-demos-in-guidde).
- [ÉDITEUR] Quiz : générés depuis le contenu placé avant eux, 2 à 5 questions, score minimal bloquant possible, repassage, statistiques par question, résultats par apprenant, CSV. Enterprise — [Aide, quiz, date relative](https://help.guidde.com/en/articles/15870533-create-and-manage-generative-quizzes).
- [ÉDITEUR] Les Collections sont des pages d'apprentissage, sans notification ni suivi décrit, et sans quiz pour le moment — [Aide, Collections, 02/09/2026](https://help.guidde.com/en/articles/15164053-create-ai-powered-collections).
- [ÉDITEUR] Pas d'application mobile dédiée — [FAQ, 16/04/2026](https://help.guidde.com/en/articles/8110021-guidde-faq).
- [CONCURRENT] Trainn reproche l'absence de cours, quiz et certifications, ce que les quiz Enterprise contredisent en partie ; les attestations restent absentes de mes sources — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/).

### Inferences
- Guidde remonte vers la formation (quiz en juillet, Collections en août 2026). Il n'est plus seulement un générateur de vidéos, mais les parcours avec attribution, échéances et attestations ne sont pas visibles publiquement.
- Le mode muet avec sous-titres au premier passage peut gêner ou aider, à évaluer selon nos cas d'usage.

### Gaps
- Lecture sur téléphone (mise en page, vidéo et document) : pas d'article trouvé.
- Navigation par étapes dans le lecteur standard hors Broadcast : à observer en compte.
- Recherche à l'intérieur d'une seule vidéo : non établie.

## 7. Administration et entreprise

### Takeaway
Socle entreprise crédible : rôles, SSO et SCIM, statistiques par utilisateur, validation, multi-espaces, SOC 2 Type 2. Presque tout le contrôle se paie en Enterprise. Résidence des données, sous-traitants et usage par l'IA restent flous dans les pages lues.

### Cited Findings
- [ÉDITEUR] Quatre rôles : Administrateur, Gestionnaire de contenu, Créateur, Lecteur. Seuls les trois premiers consomment un siège, les Lecteurs sont gratuits — [Aide, rôles, date relative](https://help.guidde.com/en/articles/9795731-assign-user-roles-add-user-tags-and-personalize-channels-assignment) et [Prix, © 2026](https://www.guidde.com/pricing).
- [ÉDITEUR] Tags d'utilisateurs ; en Enterprise, règles automatiques d'affectation aux canaux selon les tags — [Aide, rôles, date relative](https://help.guidde.com/en/articles/9795731-assign-user-roles-add-user-tags-and-personalize-channels-assignment).
- [ÉDITEUR] SSO et SCIM (Okta, Microsoft, OneLogin) en Enterprise — [Prix, © 2026](https://www.guidde.com/pricing). La FAQ présente le SSO comme option du plan Enterprise, ce qui diffère légèrement — [FAQ, 16/04/2026](https://help.guidde.com/en/articles/8110021-guidde-faq). Le SCIM couvre le multi-espace depuis février 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Validation Enterprise : mode imposé ou souple, relecteurs désignés, commentaire exigé pour approuver, statuts En attente, Changements demandés, Approuvé — [Aide, Content Review, date relative](https://help.guidde.com/en/articles/13107110-content-review-quality-control).
- [ÉDITEUR] Statistiques en Business et Enterprise : vues, spectateurs uniques, temps moyen, pourcentage regardé, par vidéo, playlist et utilisateur, flux d'activité incluant les recherches, source de la vue, CSV. Retard possible de 24 h. Rien par étape — [Aide, Insights, date relative](https://help.guidde.com/en/articles/6364587-guidde-s-insights).
- [ÉDITEUR] Historique : 3 mois en Business et 6 mois en Enterprise — [Aide, Insights, date relative](https://help.guidde.com/en/articles/6364587-guidde-s-insights). La page de prix mentionne 30 et 180 jours, sans correspondance claire — [Prix, © 2026](https://www.guidde.com/pricing).
- [ÉDITEUR] Sécurité : SOC 2 Type 2, badges GDPR, CCPA et DPF, hébergement Google Cloud sans région nommée, AES-256 au repos, tests d'intrusion annuels, disponibilité annoncée de 99,9 % ou plus. ISO et HIPAA non cités, sous-traitants non listés, usage IA absent, journaux d'audit archivés sans durée — [Sécurité, © 2026](https://www.guidde.com/security).
- [ÉDITEUR] La page d'accueil parle de flux alignés sur HIPAA, sans certification — [Guidde, accueil, © 2026](https://www.guidde.com/).
- [ÉDITEUR] Fiche Chrome : données clients et processus métiers jamais utilisés pour entraîner les modèles. Données déclarées traitées : identifiants personnels, authentification, localisation, activité, contenu des sites — [Chrome Web Store, 15/10/2026](https://chromewebstore.google.com/detail/guidde-video-documentatio/oacmmmjedhheaijfjidilonpngccnhdl).
- [ÉDITEUR] Page transparence IA citant l'AI Act européen (articles 50(1) et 50(2)) : mention « Generated with AI Assistance », marquage lisible par machine. Modèles non nommés, données d'entraînement non traitées — [Aide, transparence IA, 29/07/2026](https://help.guidde.com/en/articles/14935500-ai-transparency-content-disclosure). La page d'accueil mentionne GPT pour la scénarisation — [Guidde, accueil, © 2026](https://www.guidde.com/).
- [ÉDITEUR] Données sensibles : Magic Blur (e-mails, images, montants, téléphones, dates, IP, nombres, numéros de sécurité sociale) en Enterprise, mode confidentialité d'espace — [Aide, informations sensibles, 03/05/2026](https://help.guidde.com/en/articles/10383126-how-to-hide-sensitive-information).
- [ÉDITEUR] Multi-espaces en Enterprise Scale — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [UTILISATEUR] Un avis Product Hunt demande plus de clarté sur le stockage, le traitement et l'usage des enregistrements **[>12 mois, date relative : environ 1 an]** — [Product Hunt, consulté le 30/10/2026](https://www.producthunt.com/products/guidde-2/reviews).

### Inferences
- Toutes les captures montent vers une plateforme Google Cloud (l'AlternativeTo de 2025 parle de synchronisation automatique). Notre stockage local des captures brutes reste un vrai argument de vente face aux services juridiques.
- Absence d'ISO 27001 dans mes sources : argument à manier avec prudence, car je n'ai pas consulté de portail de confiance.
- Je n'ai vu aucune attestation liée à la version du contenu : notre C8 semble en avance sur ce point, sans preuve d'absence totale.

### Gaps
- Portail de confiance, DPA et liste des sous-traitants : non trouvés publiquement dans mes recherches.
- Région de données, hébergement européen, durée de conservation : non établis.
- Fournisseur actuel des modèles : seule la mention de GPT est disponible.
- Contenu réel du plan « Enterprise Scale » : absent de la page de prix lue.

## 8. Mise à jour des contenus quand le logiciel change

### Takeaway
**Guidde facilite la mise à jour manuelle, il ne l'automatise pas.** Il propose édition du script, recapture d'une étape, propagation aux intégrations vivantes, synchronisation des traductions, et rappels périodiques de vérification humaine. Je n'ai trouvé **aucune détection de changement de version, aucune recapture ni rejeu automatique**.

### Cited Findings
**Ce qui est proposé :**
- [ÉDITEUR] Recapture ciblée : enregistrer une étape depuis l'éditeur et l'insérer, tous plans, extension 84.0.1 ou plus, août 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde). Le flux ouvre un onglet avec la dernière URL préremplie — [Extrait d'aide, Add Steps](https://help.guidde.com/en/articles/9113291-add-steps-in-the-video-editor).
- [ÉDITEUR] Script et audio modifiables sans réenregistrer — [Chrome Web Store, 15/10/2026](https://chromewebstore.google.com/detail/guidde-video-documentatio/oacmmmjedhheaijfjidilonpngccnhdl).
- [ÉDITEUR] Propagation : les intégrations vivantes (vidéo et document) suivent les modifications, les exports non **[>12 mois]** — [Export vs Embed, 14/09/2025](https://help.guidde.com/en/articles/12281670-export-guiddes-vs-embed-guiddes). Le SCORM suit aussi — [Aide SCORM, extrait](https://help.guidde.com/en/articles/11718601-export-your-guiddes-as-a-scorm-package-for-lms).
- [ÉDITEUR] Traductions : à la publication, choix des langues à mettre à jour. Seules les étapes changées comptent dans les minutes. Mention d'une option de mise à jour automatique à la publication — [Aide, traduction, date relative](https://help.guidde.com/en/articles/10994223-multi-language-translation-automatic-localization). Fonction « Sync Translated Guiddes » en Enterprise Scale, juillet 2026 — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Vérification de contenu Enterprise : rappel à 3, 6, 12 mois ou personnalisé, statut « Unverified » après 7 jours de retard, statut visible des spectateurs en option, actions Renouveler, Modifier, Corbeille, Réaffecter. Contrôle entièrement humain — [Aide, Content Review, date relative](https://help.guidde.com/en/articles/13107110-content-review-quality-control).
- [ÉDITEUR] Historique des versions Enterprise : 60 jours par défaut, restauration de la version entière uniquement — [Aide, Version History, 15/07/2026](https://help.guidde.com/en/articles/10696558-version-history-control).

**Ce qui n'est pas proposé, ou limité :**
- [ÉDITEUR] L'historique ne mentionne aucune détection de changement logiciel — [Aide, Version History, 15/07/2026](https://help.guidde.com/en/articles/10696558-version-history-control).
- [ÉDITEUR] Les notes de version 2025 et 2026 lues ne contiennent aucune entrée sur la détection de changement, le rejeu ou la recapture automatique — [Notes 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde), [Notes 2025](https://help.guidde.com/en/articles/11748276-release-notes-2025-discover-what-s-new-in-guidde).
- [ÉDITEUR] Le discours marketing promet une mise à jour en quelques minutes, sans décrire de mécanisme automatique — [Guidde, accueil, © 2026](https://www.guidde.com/).
- [ÉDITEUR] Le lien document-vidéo est fragile : modifier le document le détache, et resynchroniser écrase les modifications détachées — [Aide, Document Editor, date relative](https://help.guidde.com/en/articles/9997243-the-document-editor).
- [ÉDITEUR] Le skill exporté et les exports sont figés et doivent être refaits — [Aide, Guidde to Skill, 23/09/2026](https://help.guidde.com/en/articles/16430772-guidde-to-skill).
- [CONCURRENT] Cor, citant Tango, signale que les guides sont lents à actualiser quand un processus change. Source de seconde main — [Cor, octobre 2026](https://getcor.ai/blog/reviews/guidde).
- [CONCURRENT] Des produits concurrents traitent déjà ce sujet : Videate, cité par Trainn, se connecte au code du produit et recapture les écrans au déploiement. Hors périmètre Guidde, mais à surveiller — [Trainn, 29/04/2026](https://trainn.co/blog/keep-training-videos-updated-when-product-ui-changes/).

### Inferences
- Notre différenciateur 2 tient face à Guidde au vu des sources publiques.
- La vérification périodique montre que Guidde a identifié le problème, mais le traite par des rappels. La réponse la plus nette serait : « Vérifié par rejeu automatique le JJ/MM ».
- Le danger stratégique est l'ajout d'un rejeu par agent. La combinaison Agent Skill et Claude for Chrome fournit déjà les briques côté web, hypothèse sans preuve d'un tel projet.

### Gaps
- Une feuille de route non publique peut exister.
- Le test en compte doit confirmer le coût réel d'une recapture d'étape : la voix et le document se régénèrent-ils correctement ?

## 9. Interface et design (sources publiques)

### Takeaway
Selon la documentation, l'interface sépare un accueil bibliothèque, un éditeur vidéo à panneaux et un éditeur de document. Le vocabulaire est propre à la marque (« guidde »). La description vient de l'aide, pas d'une observation directe.

### Cited Findings
- [ÉDITEUR] Éditeur vidéo : panneau gauche (arrière-plan, éléments, médias, interactions, transitions), aperçu central, barre d'étapes réordonnables, menu d'actions par étape, barre haute avec annuler, rétablir et « Done » pour appliquer — [Aide, éditeur vidéo, date relative](https://help.guidde.com/en/articles/9790578-editing-guidde-videos).
- [ÉDITEUR] En-tête revu en juillet 2025 : état d'enregistrement en temps réel, sélecteur de langue en icône ; sauvegarde automatique de la voix **[>12 mois]** — [Notes de version 2025](https://help.guidde.com/en/articles/11748276-release-notes-2025-discover-what-s-new-in-guidde). Nouvelle timeline en décembre 2025 — [même source](https://help.guidde.com/en/articles/11748276-release-notes-2025-discover-what-s-new-in-guidde).
- [ÉDITEUR] Modifications en brouillon automatique invisibles des autres, « Done » publie vidéo et document ensemble — [Aide, Document Editor, date relative](https://help.guidde.com/en/articles/9997243-the-document-editor).
- [ÉDITEUR] Enregistrement : compte à rebours, panneau de contrôle (terminer, pause, relancer, supprimer) hors de la vidéo finale, ouverture du guide dans un nouvel onglet — [Aide, Desktop Application, date relative](https://help.guidde.com/en/articles/9760354-desktop-application).
- [ÉDITEUR] Ton des erreurs, exemple : message simple indiquant qu'aucune fenêtre n'est détectée, avec invitation à en ouvrir une — [Aide, dépannage Windows, 13/05/2026](https://help.guidde.com/en/articles/15081515-troubleshooting-windows-desktop-app-blank-screen-capture-not-starting).
- [ÉDITEUR] Le sélecteur de voix filtre par qualité, genre, langue, avec aperçu, et remonte les 3 dernières voix — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).

### Inferences
- Le modèle d'« étapes » rend la correction simple : chaque unité a image, voix, bulle. Cela rejoint notre `ScenarioStep`, qui devrait porter la même granularité dans l'interface.
- La séparation brouillon et publication avec un seul bouton « Done » est un bon repère, à rendre plus explicite dans un fil de conversation.

### Gaps
- États vides, chargements, micro-interactions, densité visuelle : non observables par ces sources. À couvrir par le test en compte avec captures annotées.

## 10. Prix et limites

### Takeaway
Prix par créateur, spectateurs gratuits. Les fonctions de notre périmètre sont surtout en Enterprise sur devis : Ask, quiz, Collections, SCORM, traduction, redaction, SSO, version et validation. Les prix publics sont confirmés par deux relevés concurrents de septembre 2026, mais d'autres chiffres circulent.

### Cited Findings
| Plan | Mensuel | Annuel | Points clés |
|---|---|---|---|
| Free | 0 $ | 0 $ | 25 guides au total, voix personnelle, filigrane, pas d'export, capture web |
| Pro | 29 $/créateur | 19 $/créateur | Vidéos illimitées, pas de filigrane, kit de marque, exports, flou. Pas de voix IA |
| Business | 59 $/créateur | 39 $/créateur | Jusqu'à 5 créateurs, voix IA, web et bureau, fichiers vers vidéo, démos interactives, Insights |
| Enterprise | Devis | Devis | Ask, traduction, redaction, SSO/SCIM, validation, versions, SCORM, avatars personnalisés |

- [ÉDITEUR] Tableau ci-dessus et options : voix premium, Ask dans Broadcast, Broadcast, contenu certifié tiers, voix clonée, avatar, traduction, traduction des sous-titres. Le mensuel et l'annuel ne sont pas libellés explicitement sur la page, l'interprétation vient du bouton « Save 34% » — [Prix, © 2026](https://www.guidde.com/pricing).
- [CONCURRENT] Confirmation de 19/29 $ et 39/59 $ : [Supademo, septembre 2026](https://supademo.com/blog/guidde-pricing) ; [Trupeer, 12 ou 29/10/2026, prix vérifiés en septembre](https://www.trupeer.ai/blog/guidde-alternatives).
- [CONFLIT] Autres chiffres : Pro 24/20 $ et Business 52/44 $ — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/) ; 25 $ et 55 $ — [Trupeer, comparatif, 29/10/2026](https://www.trupeer.ai/tools-comparison/guidde-vs-trupeer-features) ; 23 $ et 50 $ avec capture de bureau gratuite à 25 vidéos par mois — [Guidde Knowledge Hub, 08/09/2026](https://www.guidde.com/knowledge-hub/scribe-desktop-capture-pricing-guide-2026). Cette dernière information contredit l'aide de Guidde (Business et Enterprise uniquement).
- [ÉDITEUR] Limites d'étapes : FAQ déconseillant de dépasser 100 étapes et orientant vers les playlists — [FAQ, 16/04/2026](https://help.guidde.com/en/articles/8110021-guidde-faq). Limite ferme de 100 étapes quel que soit le plan, selon l'extrait d'un article devenu 404 — [Aide 6576303, extrait](https://help.guidde.com/en/articles/6576303-recording-automated-step-by-step-videos). Trainn parle de 100 clics — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/).
- [ÉDITEUR] Enregistrement d'écran : 10 min, 30 min en Enterprise ; disponible sur tous les plans depuis juillet 2026 — [Aide, Screen Recording, date relative](https://help.guidde.com/en/articles/11045453-screen-recording) ; [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Stockage : 5 Go en gratuit, 1 To en payant ; images de 10 Mo maximum — [Aide, éditeur vidéo, date relative](https://help.guidde.com/en/articles/9790578-editing-guidde-videos).
- [ÉDITEUR] Langues : 53 entrées, dont français et français du Canada, plus de 400 voix annoncées — [Aide, langues, 19/03/2026](https://help.guidde.com/en/articles/9352146-supported-languages). La page d'accueil et le kit de marque disent 200+, les deux chiffres coexistent — [Guidde, accueil, © 2026](https://www.guidde.com/).
- [ÉDITEUR] Traduction automatique : option Enterprise, une traduction gratuite incluse en Business et Enterprise, 10 langues supplémentaires au maximum en option — [Aide, traduction, date relative](https://help.guidde.com/en/articles/10994223-multi-language-translation-automatic-localization) ; [Aide, Brand Kit, date relative](https://help.guidde.com/en/articles/6721444-brand-kit).
- [ÉDITEUR] Kits de marque : 1 en Pro et Business, 5 en Enterprise. Un tableau de la page de prix semble afficher 5 en Business, incohérent — [Aide, Brand Kit, date relative](https://help.guidde.com/en/articles/6721444-brand-kit).
- [ÉDITEUR] Résiliation : annulation à effet en fin de cycle, sans remboursement du temps non utilisé ; certains changements annuels passent par le support — [Prix, © 2026](https://www.guidde.com/pricing).

### Inferences
- Les fonctions réellement comparables à notre produit coûtent un devis Enterprise. Le plan Business, à 39-59 $, ne suffit pas pour la formation interne suivie. Notre « prix pour entreprises moyennes » a donc un espace réel.
- La limite de 5 créateurs en Business signale une marche d'escalier vers Enterprise.

### Gaps
- Prix réel d'Enterprise et des options : non publics.
- Définition d'Enterprise Scale : non publique dans mes sources.
- La page de prix peut varier selon la région : seule une version a été lue.

## 11. Ce que les utilisateurs reprochent

### Takeaway
Les notes sont hautes (G2 et Product Hunt à 4,8), mais la note Chrome est plus basse à 4,3. Les griefs récurrents sont la voix trop artificielle, la personnalisation limitée, les erreurs de capture ou d'IA, le blocage par plan et le coût par créateur. La plupart des griefs arrivent de seconde main, car G2 et Capterra ont bloqué la lecture directe.

### Cited Findings
- [TIERS] G2 : 4,8/5 sur 96 ou 97 avis selon la source (non vérifié en direct) — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/), [Dupple, G2 oct. 2026](https://dupple.com/reviews/guidde).
- [UTILISATEUR] Product Hunt : 4,8/5 sur 110 avis — [Product Hunt, consulté le 30/10/2026](https://www.producthunt.com/products/guidde-2/reviews).
- [UTILISATEUR] Chrome Web Store : 4,3/5 sur 131 notes, 100 000 utilisateurs, version 90.0.0 du 15/10/2026. Les avis individuels n'étaient pas lisibles — [Chrome Web Store, 15/10/2026](https://chromewebstore.google.com/detail/guidde-video-documentatio/oacmmmjedhheaijfjidilonpngccnhdl).
- [TIERS] Capterra et GetApp sans avis selon Cor, non vérifié (403) — [Cor, octobre 2026](https://getcor.ai/blog/reviews/guidde). Software Advice et Gartner affichent zéro avis selon l'extrait de recherche — [Software Advice](https://www.softwareadvice.com/product/518755-Guidde/), [Gartner](https://www.gartner.com/reviews/product/guidde-1031116373).
- [UTILISATEUR, indirect] **Voix** : voix parfois trop robotiques ou trop rapides, selon un chef de produit cité depuis G2 — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/). Plainte la plus fréquente selon Trupeer, sans lien vers les avis — [Trupeer, 12 ou 29/10/2026](https://www.trupeer.ai/blog/guidde-alternatives).
- [UTILISATEUR] **Synchronisation** : narration parfois décalée, surtout avec bruit de fond ou voix superposées **[>12 mois, date relative : environ 1 an]** — [Product Hunt, consulté le 30/10/2026](https://www.producthunt.com/products/guidde-2/reviews).
- [UTILISATEUR, indirect] **Personnalisation** : limitée au-delà de la marque, cité depuis G2 — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/). Options jugées basiques (police, couleurs), rapport de seconde main ; à noter que l'éditeur a évolué depuis — [Cor, octobre 2026](https://getcor.ai/blog/reviews/guidde).
- [UTILISATEUR, indirect] **Erreurs de capture et d'IA** : clics manqués, voix fausses, résumés étranges, et peu de contrôle en cas d'échec. Reddit rapporté par Knowby, lui-même cité par Cor, donc très indirect. Un avis G2 juge aussi l'IA parfois pas assez intelligente — [Cor, octobre 2026](https://getcor.ai/blog/reviews/guidde).
- [UTILISATEUR, indirect] **Fiabilité de l'extension** : une note Chrome dit que l'extension a cessé de fonctionner — [Cor, octobre 2026](https://getcor.ai/blog/reviews/guidde).
- [UTILISATEUR, indirect] **Support** : un avis Chrome se plaint de robots IA et d'un agent par e-mail — [Cor, octobre 2026](https://getcor.ai/blog/reviews/guidde).
- [UTILISATEUR, indirect] **Montée en gamme** : sentiment que chaque fonction marginale pousse vers un plan plus cher — [Cor, octobre 2026](https://getcor.ai/blog/reviews/guidde).
- [CONCURRENT] **Coût** : la facturation par créateur grimpe avec l'équipe — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/). 25 guides à vie pour le gratuit — [Trupeer, 29/10/2026](https://www.trupeer.ai/tools-comparison/guidde-vs-trupeer-features). Exemple de 5 créateurs à 195 $ par mois en annuel — [Supademo, septembre 2026](https://supademo.com/blog/guidde-pricing).
- [UTILISATEUR] **Clarté** : plan incluant les voix d'avatar difficile à identifier **[>12 mois, date relative : environ 3 ans]** — [Product Hunt, consulté le 30/10/2026](https://www.producthunt.com/products/guidde-2/reviews).
- [UTILISATEUR, indirect] **Organisation** : gestion des dossiers plus difficile quand la bibliothèque grandit, sans citation — [Trainn, 03/09/2026](https://trainn.co/blog/guidde-reviews/).
- [CONCURRENT] Mémoire d'environ 1,3 Go pour l'éditeur, sans source ni test déclaré. À ignorer sauf confirmation — [Dupple, mai 2026 selon la page](https://dupple.com/reviews/guidde).
- [UTILISATEUR] **Interactivité** : une demande d'arrêt obligatoire sur clic **[>12 mois, date relative : environ 2 ans]** — [Product Hunt, consulté le 30/10/2026](https://www.producthunt.com/products/guidde-2/reviews). Elle est désormais traitée par la démo interactive de septembre 2026.

### Inferences
- L'écart entre 4,8 sur plateformes d'avis et 4,3 sur Chrome suggère que la satisfaction sur le produit dépasse la satisfaction sur l'extension elle-même, ou que les plateformes d'avis sont davantage sollicitées. Hypothèse seulement.
- Les griefs concernent surtout la finition et le plan, rarement le principe. Le produit est apprécié pour sa vitesse.

### Gaps
- Fréquence réelle de chaque grief : impossible sans accès à G2 et Capterra.
- Aucun fil Reddit direct trouvé.
- Aucun avis sur la capture de bureau, Ask ou Broadcast.

## Agent Skill (« Guidde to Skill »)

### Takeaway
Fonction de septembre 2026 qui exporte un guide en instructions pour agent IA, sous forme d'instantané figé. Elle va dans le sens inverse de notre produit : Guidde part d'une démonstration humaine pour instruire un agent, nous partons d'un agent pour former des humains.

### Cited Findings
- [ÉDITEUR] Lancement en septembre 2026, option Enterprise, à côté de la connexion MCP à Claude — [Notes de version 2026](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde).
- [ÉDITEUR] Fonction : un guide devient un ensemble structuré d'instructions pour qu'un agent suive le même flux. Procédure : ouvrir le guide, Share, onglet Export, Agent Skill, choisir l'agent, « Copy the Prompt » — [Aide, Guidde to Skill, 23/09/2026](https://help.guidde.com/en/articles/16430772-guidde-to-skill).
- [ÉDITEUR] Agents cités : Claude for Chrome, Claude Desktop, Claude Code ; Gemini et « d'autres » en introduction — [Aide, Guidde to Skill, 23/09/2026](https://help.guidde.com/en/articles/16430772-guidde-to-skill).
- [ÉDITEUR] Limites : instantané au moment de l'export, à réexporter après toute modification. Conseillé pour un flux précis, et surtout pour les outils internes, configurations personnalisées et processus propriétaires — [Aide, Guidde to Skill, 23/09/2026](https://help.guidde.com/en/articles/16430772-guidde-to-skill).
- [CONFLIT, plan et agents] La page lue indique **Enterprise Scale**, sur demande au CSM. Un extrait d'index, apparemment plus ancien, indiquait Pro, Business et Enterprise et citait Claude for Chrome et Perplexity Comet — [même URL, extrait de recherche du 30/10/2026](https://help.guidde.com/en/articles/16430772-guidde-to-skill). Je retiens la page lue et les notes de version.
- [ÉDITEUR] Incohérence interne : l'étape 4 parle de téléchargement, l'étape 7 de copie dans le presse-papiers. Le format de fichier et la structure ne sont pas décrits. Sécurité non traitée — [Aide, Guidde to Skill, 23/09/2026](https://help.guidde.com/en/articles/16430772-guidde-to-skill).
- [ÉDITEUR] Différence avec le MCP : le MCP interroge la bibliothèque à jour en lecture seule, avec les droits de l'utilisateur, et renvoie texte et liens, sans URL de vidéo ni d'image — [Aide, Guidde MCP, date relative](https://help.guidde.com/en/articles/16645297-guidde-mcp).

### Inferences
- Un export au format Agent Skills ouvert (dossier avec `SKILL.md`) est probable mais non confirmé par Guidde.
- Le skill décrit la procédure, mais c'est l'agent qui l'exécute avec ses propres capacités, sans vérification de réussite documentée. L'angle de Guidde est la capitalisation du savoir pour agents, pas la production.
- Idée pour nous : un `ScenarioStep` rejouable est déjà plus solide qu'un guide textuel, et pourrait être exporté avec garantie de version.
- Risque : si Guidde relie Skill, navigateur piloté et recapture, il se rapprocherait de notre boucle pour le web. Aucune source ne l'annonce.

### Gaps
- Contenu exact du skill exporté, taux de réussite des agents, journalisation : inconnus.
- Coût de l'option : non public.

## Idées absentes du brief (« À reprendre »)

### Takeaway
Dix idées méritent une décision du fondateur. Les plus rentables à court terme sont le dictionnaire d'espace, les consignes rédactionnelles et le badge de vérification. Effort estimé par moi : S (jours), M (semaines), L (mois). Selon la méthode du brief, rien ne s'ajoute à la section 13 sans validation.

### Cited Findings
| # | Idée | Origine | Bénéfice attendu | Adaptation chez nous | Effort |
|---|---|---|---|---|---|
| 1 | **Dictionnaire d'espace** (prononciation, orthographe) | [Notes 2026, avril](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde) | Noms de logiciels, sigles et jargon métier corrects dans la voix et les sous-titres, en français | Table par entreprise, appliquée au script et à la voix, et outil de l'agent conversationnel | S |
| 2 | **Consignes rédactionnelles de marque** | [Notes 2026, février, avril](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde) | Ton homogène sans relire chaque script | Déduites des procédures déposées, injectées dans la rédaction du scénario | S |
| 3 | **Badge de vérification visible de l'apprenant** | [Aide, Content Review](https://help.guidde.com/en/articles/13107110-content-review-quality-control) | Confiance, et preuve concrète de notre promesse | Badge « Rejoué avec succès le JJ/MM sur la version X », complément à C8 | S |
| 4 | **Kit de marque détecté depuis le site** | [Aide, Brand Kit](https://help.guidde.com/en/articles/6721444-brand-kit) | Premier rendu personnalisé dès l'essai | Extraction de logo et couleurs à l'inscription, à valider en conversation | M |
| 5 | **Mode de secours avec démonstration humaine et voix (Magic Mic)** | [Aide, Screen Recording](https://help.guidde.com/en/articles/11045453-screen-recording) | Continuer quand l'agent échoue ou n'a pas accès (VDI, écran protégé) | L'expert montre, le poste capture localement, l'agent structure et produit le scénario | M |
| 6 | **Import de vidéos existantes** avec voix IA et chapitres | [Notes 2026, février](https://help.guidde.com/en/articles/13589516-release-notes-2026-discover-what-s-new-in-guidde) | Valoriser les enregistrements Teams et Zoom dès l'inscription | Réutiliser le module de montage, avec un signalement que le contenu n'est pas rejouable | M |
| 7 | **Export ou connexion pour agents** (skill, MCP lecture seule) | [Guidde to Skill](https://help.guidde.com/en/articles/16430772-guidde-to-skill), [MCP](https://help.guidde.com/en/articles/16645297-guidde-mcp) | Nos procédures utilisables dans Copilot et Claude, avec droits conservés | Connecteur MCP avec droits de l'utilisateur et citations vers le bon chapitre, repère sur la version | M |
| 8 | **Proposition de plan notée** pour construire un parcours | [Aide, Collections](https://help.guidde.com/en/articles/15164053-create-ai-powered-collections) | Réutiliser au lieu de refaire, décision plus rapide | En mode Parcours, l'agent propose le plan et note la pertinence de chaque tuto | S à M |
| 9 | **Transparence IA intégrée** (mention et marquage) | [Aide, transparence IA](https://help.guidde.com/en/articles/14935500-ai-transparency-content-disclosure) | Rassurer les services juridiques européens | Mention et métadonnées sur chaque vidéo produite, paramétrables par l'admin | S |
| 10 | **Traduction facturée au delta** et attribution de la source de vue | [Aide, traduction](https://help.guidde.com/en/articles/10994223-multi-language-translation-automatic-localization), [Aide, Insights](https://help.guidde.com/en/articles/6364587-guidde-s-insights) | Coût maîtrisé en C5 et C12, lecture fine de C1 | Ne régénérer que les étapes modifiées, et distinguer portail, intégration et assistant | S à M |

Autres pistes secondaires : branchements dans le mode Essai ([démos interactives](https://help.guidde.com/en/articles/16801254-create-interactive-demos-in-guidde)), et quiz placés dans la vidéo à partir du contenu qui précède ([quiz](https://help.guidde.com/en/articles/15870533-create-and-manage-generative-quizzes)).

### Inferences
- L'idée 5 est la plus importante pour le risque technique, car l'étape 0 du brief peut échouer sur certains logiciels.
- L'idée 3 est la moins chère à forte valeur commerciale, car elle matérialise la promesse de mise à jour.

### Gaps
- Efforts estimés sans connaître l'architecture finale d'OpenScreen ni le socle Avatawork.
- Valeur client des idées non testée.

## Frustrations à éviter (« À éviter »)

### Takeaway
Les enseignements les plus utiles concernent la transparence des plans, la fiabilité de la voix, le contrôle en cas d'échec, et les exports qui se périment sans alerter.

### Cited Findings
| Frustration | Preuve | Ce que notre produit doit faire |
|---|---|---|
| Voix robotique ou trop rapide | [Trainn](https://trainn.co/blog/guidde-reviews/) (indirect) | Choisir et tester les voix françaises, proposer vitesse, pauses et dictionnaire |
| Audio décalé | [Product Hunt, >12 mois](https://www.producthunt.com/products/guidde-2/reviews) | Générer la voix par étape, avec une vérification de synchronisation |
| Erreurs sans contrôle en cas d'échec | [Cor](https://getcor.ai/blog/reviews/guidde) (très indirect) | Note de passation, reprise à l'étape, explication claire dans le fil |
| Fonctions essentielles réservées au haut de gamme | [Cor](https://getcor.ai/blog/reviews/guidde) (indirect), [Prix](https://www.guidde.com/pricing) | Inclure voix, SSO de base et parcours dès le plan moyen, et afficher les limites par plan |
| Coût qui suit le nombre de créateurs | [Trainn](https://trainn.co/blog/guidde-reviews/) (concurrent) | Tarifer aux logiciels couverts ou à l'enregistrement, pas au créateur, à arbitrer |
| Prix illisibles et incohérents | [Point 10](https://www.guidde.com/pricing), [Knowledge Hub](https://www.guidde.com/knowledge-hub/scribe-desktop-capture-pricing-guide-2026) | Une seule source de vérité, sans chiffres divergents dans le marketing |
| Lien document et vidéo qui casse à la modification | [Aide, Document Editor](https://help.guidde.com/en/articles/9997243-the-document-editor) | Le scénario reste la source, vidéo et guide en sont dérivés, sans écrasement silencieux |
| Export périmé sans alerte | [Export vs Embed, >12 mois](https://help.guidde.com/en/articles/12281670-export-guiddes-vs-embed-guiddes) | Lister les exports et prévenir quand leur version est dépassée |
| Flou fixe sur vidéo, et absent sur le bureau pendant la capture | [Aide, informations sensibles](https://help.guidde.com/en/articles/10383126-how-to-hide-sensitive-information) | Floutage suivi sur vidéo, disponible en priorité sur le bureau, à confirmer en relecture |
| Essai qui bloque la sortie du contenu | [Aide, essai](https://help.guidde.com/en/articles/10107786-free-7-days-business-trial) | Rendre partageable le tuto offert de C13, y compris à 3 collègues |
| Limite de 100 étapes découverte tard | [FAQ](https://help.guidde.com/en/articles/8110021-guidde-faq) | Prévenir avant l'exécution et proposer un découpage en chapitres |
| Déploiement fragile du poste (GPU) | [Dépannage Windows](https://help.guidde.com/en/articles/15081515-troubleshooting-windows-desktop-app-blank-screen-capture-not-starting) | Diagnostic de capture à l'appairage, avec correctif guidé |
| Questions sans réponse sur le stockage | [Product Hunt, >12 mois](https://www.producthunt.com/products/guidde-2/reviews) | Page de confiance publique : hébergement, sous-traitants, IA, conservation |
| Support jugé peu humain | [Cor](https://getcor.ai/blog/reviews/guidde) (indirect) | Passage humain visible dès le premier blocage |

### Inferences
- Le classement par importance reste mon jugement, et la fréquence de ces griefs n'est pas mesurée.

### Gaps
- Les griefs liés à Broadcast, au bureau et à Ask n'ont pas de preuve utilisateur.
