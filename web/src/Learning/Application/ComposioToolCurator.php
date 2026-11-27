<?php

declare(strict_types=1);

namespace Learning\Application;

/**
 * Curates raw Composio v3.1 toolkit actions for non-technical business users:
 * - Filters out deprecated, destructive, batch/bulk, ACL, webhook, schema and API-plumbing tools
 * - Ranks high-value business/webinar actions first (Create, Send, Schedule, Update, Search)
 * - Translates every action label into natural French (curated dictionary + automatic English->French fallback)
 */
final class ComposioToolCurator
{
    /** Curated French labels for high-value actions across popular SaaS apps. */
    private const EXACT_LABELS = [
        // HubSpot
        'HUBSPOT_CREATE_CONTACT' => 'Créer un contact',
        'HUBSPOT_UPDATE_CONTACT' => 'Mettre à jour un contact',
        'HUBSPOT_SEARCH_CONTACTS_BY_CRITERIA' => 'Rechercher un contact',
        'HUBSPOT_SEARCH_CONTACTS' => 'Rechercher un contact',
        'HUBSPOT_READ_CONTACT' => 'Consulter un contact',
        'HUBSPOT_GET_CONTACT' => 'Consulter un contact',
        'HUBSPOT_LIST_CONTACTS' => 'Lister les contacts',
        'HUBSPOT_CREATE_COMPANY' => 'Créer une entreprise',
        'HUBSPOT_UPDATE_COMPANY' => 'Mettre à jour une entreprise',
        'HUBSPOT_SEARCH_COMPANIES' => 'Rechercher une entreprise',
        'HUBSPOT_LIST_COMPANIES' => 'Lister les entreprises',
        'HUBSPOT_CREATE_DEAL' => 'Créer une opportunité',
        'HUBSPOT_UPDATE_DEAL' => 'Mettre à jour une opportunité',
        'HUBSPOT_SEARCH_DEALS' => 'Rechercher une opportunité',
        'HUBSPOT_LIST_DEALS' => 'Lister les opportunités',
        'HUBSPOT_CREATE_MEETING' => 'Planifier un rendez-vous',
        'HUBSPOT_LIST_COMPANY_MEETINGS' => 'Lister les rendez-vous d’une entreprise',
        'HUBSPOT_LIST_COMPANY_ACTIVITIES' => 'Lister les activités d’une entreprise',
        'HUBSPOT_CREATE_NOTE' => 'Ajouter une note',
        'HUBSPOT_CREATE_TASK' => 'Créer une tâche',
        'HUBSPOT_CREATE_TICKET' => 'Créer un ticket support',
        'HUBSPOT_CREATE_TICKETS' => 'Créer un ticket support',
        'HUBSPOT_CREATE_PRODUCT' => 'Créer un produit',
        'HUBSPOT_CREATE_EMAIL' => 'Enregistrer un e-mail',
        'HUBSPOT_CREATE_CALL' => 'Enregistrer un appel',
        'HUBSPOT_ADD_CONTACT_TO_LIST' => 'Ajouter un contact à une liste',
        // Slack
        'SLACK_SEND_MESSAGE' => 'Envoyer un message dans un canal',
        'SLACK_SENDS_A_MESSAGE_TO_A_SLACK_CHANNEL' => 'Envoyer un message dans un canal',
        'SLACK_SCHEDULE_MESSAGE' => 'Programmer un message',
        'SLACK_CREATE_A_REMINDER' => 'Créer un rappel',
        'SLACK_ADD_REACTION_TO_AN_ITEM' => 'Ajouter une réaction à un message',
        'SLACK_LIST_ALL_CHANNELS' => 'Lister les canaux',
        'SLACK_LIST_CHANNELS' => 'Lister les canaux',
        'SLACK_CREATE_CHANNEL' => 'Créer un canal',
        'SLACK_INVITE_USER_TO_CHANNEL' => 'Inviter un membre dans un canal',
        'SLACK_INVITE_USERS_TO_A_SLACK_CHANNEL' => 'Inviter des membres dans un canal',
        'SLACK_FIND_USER_BY_EMAIL' => 'Trouver un membre par e-mail',
        'SLACK_SEARCH_MESSAGES' => 'Rechercher des messages',
        'SLACK_CREATE_CANVAS' => 'Créer un document Canvas',
        'SLACK_CREATE_SLACK_LIST' => 'Créer une liste Slack',
        'SLACK_CREATE_SLACK_LIST_ITEM' => 'Ajouter un élément à une liste Slack',
        'SLACK_GET_UNREAD_MESSAGES_FROM_USER' => 'Consulter les messages non lus d’un membre',
        // Google Calendar
        'GOOGLECALENDAR_CREATE_EVENT' => 'Créer un événement dans l’agenda',
        'GOOGLECALENDAR_FIND_FREE_SLOTS' => 'Chercher un créneau disponible',
        'GOOGLECALENDAR_EVENTS_LIST' => 'Consulter les événements à venir',
        'GOOGLECALENDAR_EVENTS_LIST_ALL_CALENDARS' => 'Lister les événements de tous les agendas',
        'GOOGLECALENDAR_EVENTS_GET' => 'Consulter un événement',
        'GOOGLECALENDAR_EVENTS_MOVE' => 'Déplacer un événement',
        'GOOGLECALENDAR_GET_CALENDAR' => 'Consulter un agenda',
        'GOOGLECALENDAR_FIND_EVENT' => 'Rechercher un événement',
        'GOOGLECALENDAR_UPDATE_EVENT' => 'Modifier un événement',
        'GOOGLECALENDAR_QUICK_ADD' => 'Ajouter rapidement un événement',
        'GOOGLECALENDAR_CREATE_CALENDAR' => 'Créer un nouvel agenda',
        // Calendly
        'CALENDLY_CREATE_SCHEDULING_LINK' => 'Générer un lien de prise de rendez-vous',
        'CALENDLY_CREATE_SINGLE_USE_SCHEDULING_LINK' => 'Générer un lien de rendez-vous à usage unique',
        'CALENDLY_LIST_EVENT_TYPES' => 'Lister les types de rendez-vous',
        'CALENDLY_CREATE_EVENT_TYPE' => 'Créer un type de rendez-vous',
        'CALENDLY_CREATE_ONE_OFF_EVENT_TYPE' => 'Créer un rendez-vous ponctuel',
        'CALENDLY_UPDATE_EVENT_TYPE' => 'Modifier un type de rendez-vous',
        'CALENDLY_GET_EVENT_TYPE' => 'Consulter un type de rendez-vous',
        'CALENDLY_GET_EVENT_TYPE_AVAILABILITY' => 'Consulter les créneaux d’un type de rendez-vous',
        'CALENDLY_LIST_EVENTS' => 'Lister les rendez-vous planifiés',
        'CALENDLY_LIST_SCHEDULED_EVENTS' => 'Lister les rendez-vous planifiés',
        'CALENDLY_LIST_EVENT_INVITEES' => 'Lister les participants d’un rendez-vous',
        'CALENDLY_POST_INVITEE' => 'Inscrire un participant à un rendez-vous',
        'CALENDLY_GET_EVENT_INVITEE' => 'Consulter un participant',
        'CALENDLY_GET_USER_AVAILABILITY_SCHEDULE' => 'Consulter les disponibilités',
        'CALENDLY_CANCEL_SCHEDULED_EVENT' => 'Annuler un rendez-vous planifié',
        // Notion
        'NOTION_CREATE_NOTION_PAGE' => 'Créer une page Notion',
        'NOTION_INSERT_ROW_DATABASE' => 'Ajouter une ligne dans une base Notion',
        'NOTION_UPDATE_ROW_DATABASE' => 'Mettre à jour une ligne Notion',
        'NOTION_CREATE_DATABASE' => 'Créer une base Notion',
        'NOTION_FETCH_ROW' => 'Consulter une ligne Notion',
        'NOTION_GET_PAGE_MARKDOWN' => 'Lire une page Notion',
        'NOTION_UPDATE_PAGE_MARKDOWN' => 'Mettre à jour une page Notion',
        'NOTION_QUERY_DATABASE' => 'Rechercher dans une base Notion',
        'NOTION_SEARCH_NOTION_PAGE' => 'Rechercher une page Notion',
        'NOTION_APPEND_BLOCK_CHILDREN' => 'Ajouter du contenu à une page',
        'NOTION_ADD_MULTIPLE_PAGE_CONTENT' => 'Ajouter du contenu à une page Notion',
        'NOTION_APPEND_TASK_BLOCKS' => 'Ajouter des tâches dans une page Notion',
        'NOTION_CREATE_COMMENT' => 'Ajouter un commentaire',
        // Gmail
        'GMAIL_SEND_EMAIL' => 'Envoyer un e-mail',
        'GMAIL_CREATE_EMAIL_DRAFT' => 'Créer un brouillon d’e-mail',
        'GMAIL_REPLY_TO_THREAD' => 'Répondre à une conversation e-mail',
        'GMAIL_FETCH_EMAILS' => 'Consulter les e-mails récents',
        'GMAIL_UPDATE_CONTACT' => 'Mettre à jour un contact Google',
        // Salesforce / Pipedrive / Airtable / Mailchimp / Sheets / Teams
        'SALESFORCE_CREATE_LEAD' => 'Créer un prospect',
        'SALESFORCE_CREATE_CONTACT' => 'Créer un contact',
        'SALESFORCE_CREATE_OPPORTUNITY' => 'Créer une opportunité',
        'SALESFORCE_CREATE_ACCOUNT' => 'Créer un compte client',
        'SALESFORCE_CREATE_TASK' => 'Créer une tâche',
        'PIPEDRIVE_ADD_A_PERSON' => 'Créer un contact',
        'PIPEDRIVE_ADD_A_DEAL' => 'Créer une affaire',
        'PIPEDRIVE_ADD_AN_ORGANIZATION' => 'Créer une organisation',
        'PIPEDRIVE_ADD_AN_ACTIVITY' => 'Planifier une activité',
        'PIPEDRIVE_ADD_A_NOTE' => 'Ajouter une note',
        'AIRTABLE_CREATE_RECORD' => 'Ajouter une entrée dans une table',
        'AIRTABLE_UPDATE_RECORD' => 'Mettre à jour une entrée',
        'AIRTABLE_LIST_RECORDS' => 'Consulter les entrées d’une table',
        'MAILCHIMP_ADD_LIST_MEMBER' => 'Inscrire un contact à une audience',
        'MAILCHIMP_ADD_OR_UPDATE_LIST_MEMBER' => 'Inscrire ou mettre à jour un abonné',
        'MAILCHIMP_ADD_MEMBER_TAGS' => 'Ajouter une étiquette à un abonné',
        'GOOGLESHEETS_BATCH_UPDATE' => 'Ajouter une ligne dans Google Sheets',
        'GOOGLESHEETS_APPEND_VALUES' => 'Ajouter une ligne dans Google Sheets',
        'GOOGLESHEETS_VALUES_APPEND' => 'Ajouter une ligne dans Google Sheets',
        'MICROSOFT_TEAMS_SEND_MESSAGE' => 'Envoyer un message sur Teams',
        'MICROSOFT_TEAMS_CREATE_MEETING' => 'Planifier une réunion Teams',
        'BREVO_CREATE_CONTACT' => 'Créer un contact Brevo',
        'BREVO_SEND_TRANSACTIONAL_EMAIL' => 'Envoyer un e-mail transactionnel',
        'TRELLO_ADD_CARDS' => 'Créer une carte Trello',
        'STRIPE_CREATE_CUSTOMER' => 'Créer un client Stripe',
        'STRIPE_CREATE_PAYMENT_LINK' => 'Créer un lien de paiement',
    ];

    /** Tags that mark destructive, batch, or technical/admin plumbing tools. */
    private const BLOCKED_TAGS = [
        'destructivehint',
        'deletehint',
        'batch',
        'access_control',
        'notifications_and_channels',
        'pipeline stage audits',
        'tokens',
        'asset',
        'webhooks',
        'webhook',
        'schema',
        'properties',
        'associations',
        'import',
        'export',
        'gdpr',
        'audit',
        'admin',
        'scim',
        'oauth',
        'developer',
        'system',
    ];

    /** Slug / uppercase name fragments that indicate destructive or low-level technical endpoints. */
    private const TECHNICAL_PATTERNS = [
        'ARCHIVE',
        'DELETE',
        'REMOVE',
        'PURGE',
        'DESTROY',
        'REVOKE',
        'UNINSTALL',
        'DROP_',
        'WIPE',
        'NO_SHOW',
        'CANCEL_SUBSCRIPTION',
        'DEACTIVATE',
        'SUSPEND',
        'BAN_',
        'KICK_',
        'UNSUBSCRIBE',
        'BATCH',
        'BULK_',
        '_BULK',
        'ACL_',
        '_ACL',
        'CHANNELS_STOP',
        'STOP_CHANNEL',
        'WATCH_',
        '_WATCH',
        'WEBHOOK',
        'SCHEMA',
        'PROPERTY',
        'PROPERTIES',
        'ASSOCIATION',
        'TOKEN',
        'OAUTH',
        'AUDIT',
        'DIAGNOSTIC',
        'DEBUG',
        'PERMISSION',
        'ADMIN_',
        '_ADMIN_',
        'IMPORT_',
        '_IMPORT',
        'EXPORT_',
        '_EXPORT',
        'METADATA',
        'MIGRAT',
        'CURSOR',
        'RAW_',
        'GRAPHQL',
        'SQL_',
        'API_KEY',
        'SECRET',
        'PUBLIC_APP',
        'EVENT_TEMPLATE',
        'FEEDBACK_SUBMISSION',
        'LINE_ITEM',
        'FROM_NL',
        '_BY_ID',
        'PATCH_',
        'CRM_OBJECT',
        'CUSTOM_OBJECT',
        'OBJECT_TYPE',
        'PIPELINE_STAGE',
        'ENGAGEMENT_',
        'BOOKMARK',
        'WORKSPACE_INVITE_REQUEST',
        'USERGROUP',
        'LIST_ACCESS',
        'CANVAS_ACCESS',
        'EMOJI',
        'UNPIN_',
        'PROVISION',
        'TENANT',
        '_SSO',
        'SETTINGS_UPDATE',
        'CALENDAR_LIST_',
        'CALENDARS_UPDATE',
        'CALENDARS_DELETE',
        'INBOUND_WEBHOOK',
        'CUSTOM_FIELD_DEFINITION',
        'EVENTS_INSTANCES',
        'CURRENT_DATE_TIME',
        'VIEW_QUERY',
        'FILE_UPLOAD',
        'CODE_BLOCKS',
        'EPHEMERAL_MESSAGE',
        'ME_MESSAGE',
        'TYPE_AVAILABILITY',
    ];

    /** Leading English verbs -> clean French infinitives. */
    private const VERB_MAP = [
        'create' => 'Créer',
        'add' => 'Ajouter',
        'new' => 'Créer',
        'send' => 'Envoyer',
        'sends' => 'Envoyer',
        'post' => 'Publier',
        'publish' => 'Publier',
        'update' => 'Mettre à jour',
        'edit' => 'Modifier',
        'modify' => 'Modifier',
        'change' => 'Modifier',
        'set' => 'Définir',
        'find' => 'Rechercher',
        'search' => 'Rechercher',
        'lookup' => 'Rechercher',
        'query' => 'Rechercher dans',
        'list' => 'Lister',
        'get' => 'Consulter',
        'fetch' => 'Consulter',
        'retrieve' => 'Consulter',
        'read' => 'Consulter',
        'view' => 'Afficher',
        'show' => 'Afficher',
        'schedule' => 'Planifier',
        'book' => 'Réserver',
        'invite' => 'Inviter',
        'insert' => 'Ajouter',
        'append' => 'Ajouter à',
        'upload' => 'Téléverser',
        'share' => 'Partager',
        'reply' => 'Répondre à',
        'respond' => 'Répondre à',
        'comment' => 'Commenter',
        'assign' => 'Attribuer',
        'enroll' => 'Inscrire',
        'subscribe' => 'Inscrire',
        'register' => 'Inscrire',
        'check' => 'Vérifier',
        'verify' => 'Vérifier',
        'start' => 'Démarrer',
        'launch' => 'Lancer',
        'run' => 'Lancer',
        'trigger' => 'Déclencher',
        'log' => 'Enregistrer',
        'record' => 'Enregistrer',
        'save' => 'Enregistrer',
        'cancel' => 'Annuler',
        'mark' => 'Marquer',
        'join' => 'Rejoindre',
        'leave' => 'Quitter',
        'move' => 'Déplacer',
        'copy' => 'Dupliquer',
        'duplicate' => 'Dupliquer',
        'clone' => 'Dupliquer',
        'open' => 'Ouvrir',
        'close' => 'Fermer',
        'complete' => 'Terminer',
        'finish' => 'Terminer',
        'download' => 'Télécharger',
        'generate' => 'Générer',
        'link' => 'Lier',
        'tag' => 'Étiqueter',
        'pin' => 'Épingler',
        'notify' => 'Notifier',
        'upsert' => 'Créer ou mettre à jour',
        'quick' => 'Ajout rapide :',
    ];

    /** Multi-word English business phrases -> natural French phrases. */
    private const PHRASE_MAP = [
        'free slots' => 'les créneaux disponibles',
        'time slots' => 'les créneaux horaires',
        'time slot' => 'un créneau horaire',
        'scheduling link' => 'un lien de prise de rendez-vous',
        'event types' => 'les types de rendez-vous',
        'event type' => 'un type de rendez-vous',
        'event invitees' => 'les participants',
        'event invitee' => 'un participant',
        'scheduled events' => 'les événements planifiés',
        'scheduled event' => 'un événement planifié',
        'scheduled messages' => 'les messages programmés',
        'scheduled message' => 'un message programmé',
        'direct messages' => 'les messages privés',
        'direct message' => 'un message privé',
        'availability schedule' => 'les disponibilités',
        'row database' => 'une ligne dans une base',
        'database row' => 'une ligne dans une base',
        'database item' => 'une entrée dans une base',
        'database items' => 'les entrées d’une base',
        'page content' => 'le contenu d’une page',
        'list member' => 'un abonné d’une liste',
        'list members' => 'les abonnés d’une liste',
        'email draft' => 'un brouillon d’e-mail',
        'calendar event' => 'un événement d’agenda',
        'calendar events' => 'les événements d’agenda',
        'meeting link' => 'un lien de réunion',
        'phone call' => 'un appel téléphonique',
        'contact list' => 'une liste de contacts',
        'support ticket' => 'un ticket support',
        'sales pipeline' => 'un pipeline commercial',
        'payment link' => 'un lien de paiement',
        'new calendar' => 'un nouvel agenda',
        'by email' => 'par e-mail',
        'by name' => 'par nom',
        'by criteria' => 'selon des critères',
        'real-time search' => 'Recherche en temps réel',
        'real time search' => 'Recherche en temps réel',
        'company activities' => 'les activités d’une entreprise',
        'company meetings' => 'les rendez-vous d’une entreprise',
        'user profile' => 'un profil utilisateur',
        'team member' => 'un membre de l’équipe',
        'team members' => 'les membres de l’équipe',
        'slack list item' => 'un élément de liste',
        'slack list' => 'une liste',
        'slack canvas' => 'un document Canvas',
        'slack channel' => 'un canal',
        'google contact' => 'un contact',
    ];

    /** Single-word English nouns / prepositions -> French equivalents. */
    private const WORD_MAP = [
        'contact' => 'contact',
        'contacts' => 'contacts',
        'lead' => 'prospect',
        'leads' => 'prospects',
        'prospect' => 'prospect',
        'prospects' => 'prospects',
        'deal' => 'opportunité',
        'deals' => 'opportunités',
        'opportunity' => 'opportunité',
        'opportunities' => 'opportunités',
        'company' => 'entreprise',
        'companies' => 'entreprises',
        'organization' => 'organisation',
        'organizations' => 'organisations',
        'account' => 'compte',
        'accounts' => 'comptes',
        'meeting' => 'rendez-vous',
        'meetings' => 'rendez-vous',
        'appointment' => 'rendez-vous',
        'appointments' => 'rendez-vous',
        'event' => 'événement',
        'events' => 'événements',
        'message' => 'message',
        'messages' => 'messages',
        'channel' => 'canal',
        'channels' => 'canaux',
        'email' => 'e-mail',
        'emails' => 'e-mails',
        'mail' => 'e-mail',
        'draft' => 'brouillon',
        'drafts' => 'brouillons',
        'ticket' => 'ticket',
        'tickets' => 'tickets',
        'issue' => 'ticket',
        'issues' => 'tickets',
        'task' => 'tâche',
        'tasks' => 'tâches',
        'note' => 'note',
        'notes' => 'notes',
        'comment' => 'commentaire',
        'comments' => 'commentaires',
        'page' => 'page',
        'pages' => 'pages',
        'database' => 'base de données',
        'databases' => 'bases de données',
        'row' => 'ligne',
        'rows' => 'lignes',
        'record' => 'entrée',
        'records' => 'entrées',
        'spreadsheet' => 'feuille de calcul',
        'sheet' => 'feuille',
        'subscriber' => 'abonné',
        'subscribers' => 'abonnés',
        'member' => 'membre',
        'members' => 'membres',
        'campaign' => 'campagne',
        'campaigns' => 'campagnes',
        'audience' => 'audience',
        'list' => 'liste',
        'lists' => 'listes',
        'reminder' => 'rappel',
        'reminders' => 'rappels',
        'file' => 'fichier',
        'files' => 'fichiers',
        'document' => 'document',
        'documents' => 'documents',
        'folder' => 'dossier',
        'folders' => 'dossiers',
        'invoice' => 'facture',
        'invoices' => 'factures',
        'customer' => 'client',
        'customers' => 'clients',
        'client' => 'client',
        'clients' => 'clients',
        'order' => 'commande',
        'orders' => 'commandes',
        'product' => 'produit',
        'products' => 'produits',
        'project' => 'projet',
        'projects' => 'projets',
        'board' => 'tableau',
        'boards' => 'tableaux',
        'card' => 'carte',
        'cards' => 'cartes',
        'user' => 'utilisateur',
        'users' => 'utilisateurs',
        'person' => 'contact',
        'people' => 'contacts',
        'calendar' => 'agenda',
        'calendars' => 'agendas',
        'call' => 'appel',
        'calls' => 'appels',
        'activity' => 'activité',
        'activities' => 'activités',
        'quote' => 'devis',
        'quotes' => 'devis',
        'form' => 'formulaire',
        'forms' => 'formulaires',
        'survey' => 'sondage',
        'poll' => 'sondage',
        'course' => 'formation',
        'reaction' => 'réaction',
        'reply' => 'réponse',
        'replies' => 'réponses',
        'thread' => 'fil de discussion',
        'threads' => 'fils de discussion',
        'link' => 'lien',
        'links' => 'liens',
        'invitation' => 'invitation',
        'invitee' => 'participant',
        'invitees' => 'participants',
        'attendee' => 'participant',
        'attendees' => 'participants',
        'tag' => 'étiquette',
        'tags' => 'étiquettes',
        'label' => 'étiquette',
        'labels' => 'étiquettes',
        'booking' => 'réservation',
        'bookings' => 'réservations',
        'slot' => 'créneau',
        'slots' => 'créneaux',
        'profile' => 'profil',
        'team' => 'équipe',
        'teams' => 'équipes',
        'group' => 'groupe',
        'groups' => 'groupes',
        'item' => 'élément',
        'items' => 'éléments',
        'status' => 'statut',
        'conversation' => 'conversation',
        'conversations' => 'conversations',
        'workspace' => 'espace de travail',
        'owner' => 'responsable',
        'owners' => 'responsables',
        'pipeline' => 'pipeline',
        'pipelines' => 'pipelines',
        'stage' => 'étape',
        'stages' => 'étapes',
        'block' => 'bloc',
        'blocks' => 'blocs',
        'availability' => 'disponibilité',
        'schedule' => 'planning',
        'details' => 'détails',
        'info' => 'informations',
        'information' => 'informations',
        'content' => 'contenu',
        'view' => 'vue',
        'unread' => 'non lus',
        'date' => 'date',
        'time' => 'heure',
        'google' => '',
        'hubspot' => '',
        'slack' => '',
        'notion' => '',
        'calendly' => '',
        'all' => 'tous les',
        'new' => 'nouveau',
        'single' => '',
        'multiple' => 'plusieurs',
        'specific' => '',
        'existing' => '',
        'current' => 'actuel',
        'active' => 'actifs',
        'recent' => 'récents',
        'upcoming' => 'à venir',
        'my' => 'mes',
        'to' => 'dans',
        'in' => 'dans',
        'from' => 'depuis',
        'for' => 'pour',
        'with' => 'avec',
        'of' => 'de',
        'on' => 'sur',
        'by' => 'par',
        'and' => 'et',
        'or' => 'ou',
        'a' => 'un',
        'an' => 'un',
        'the' => 'le',
    ];

    /** Feminine French nouns so "un entreprise" -> "une entreprise", "le opportunité" -> "l'opportunité". */
    private const FEMININE_NOUNS = [
        'entreprise', 'opportunité', 'organisation', 'tâche', 'note', 'page', 'base', 'ligne',
        'entrée', 'feuille', 'campagne', 'audience', 'liste', 'facture', 'commande', 'carte',
        'activité', 'réaction', 'réponse', 'invitation', 'étiquette', 'réservation', 'équipe',
        'conversation', 'étape', 'disponibilité', 'formation', 'réunion',
    ];

    /**
     * Filters, ranks and localizes a list of raw Composio v3.1 tool records for one toolkit.
     *
     * @param list<array<string,mixed>> $rawItems
     * @return list<array{name:string,slug:string,label:string,toolkit:string,description:string,input_schema:array<string,mixed>,required_params:list<string>}>
     */
    public static function curate(array $rawItems, string $toolkitSlug, string $toolkitDisplayName = '', int $maxResults = 25): array
    {
        $strict = [];
        $fallback = [];
        $seenSlugs = [];

        foreach ($rawItems as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            $slug = is_string($tool['slug'] ?? null) && trim($tool['slug']) !== ''
                ? trim($tool['slug'])
                : (is_string($tool['name'] ?? null) ? trim($tool['name']) : '');
            if ($slug === '' || isset($seenSlugs[$slug])) {
                continue;
            }
            $seenSlugs[$slug] = true;

            if (self::isDeprecated($tool)) {
                continue;
            }

            $rawName = is_string($tool['name'] ?? null) && trim($tool['name']) !== '' ? trim($tool['name']) : $slug;
            $tk = is_string($tool['toolkit']['slug'] ?? null) ? strtolower(trim($tool['toolkit']['slug'])) : $toolkitSlug;
            $tkLabel = $toolkitDisplayName !== ''
                ? $toolkitDisplayName
                : (is_string($tool['toolkit']['name'] ?? null) && trim($tool['toolkit']['name']) !== '' ? trim($tool['toolkit']['name']) : ucfirst($tk));

            $schema = is_array($tool['input_parameters'] ?? null)
                ? $tool['input_parameters']
                : (is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object']);
            $required = is_array($schema['required'] ?? null)
                ? array_values(array_filter(array_map('strval', $schema['required'])))
                : [];

            $frLabel = self::frenchLabel($slug, $rawName, $tk);
            $entry = [
                'name' => $slug,
                'slug' => $slug,
                'label' => $frLabel,
                'toolkit' => $tk,
                'description' => "Action « {$frLabel} » sur {$tkLabel}.",
                'input_schema' => $schema,
                'required_params' => $required,
                '_score' => self::relevanceScore($slug, $tool),
            ];

            if (!self::isDestructive($slug, $tool)) {
                $fallback[] = $entry;
                if (self::isBusinessAction($slug, $rawName, $tool)) {
                    $strict[] = $entry;
                }
            }
        }

        $candidates = $strict !== [] ? $strict : $fallback;
        usort($candidates, static fn(array $a, array $b): int => ($b['_score'] <=> $a['_score']) ?: strcasecmp($a['label'], $b['label']));

        // Deduplicate identical French labels (keeps the highest-scoring canonical tool).
        $out = [];
        $seenLabels = [];
        foreach ($candidates as $item) {
            $normLabel = mb_strtolower($item['label']);
            if (isset($seenLabels[$normLabel])) {
                continue;
            }
            $seenLabels[$normLabel] = true;
            unset($item['_score']);
            $out[] = $item;
            if (count($out) >= $maxResults) {
                break;
            }
        }

        return $out;
    }

    /** Translates a Composio tool slug + English name into natural French. */
    public static function frenchLabel(string $slug, string $englishName = '', string $toolkitSlug = ''): string
    {
        $upperSlug = strtoupper(trim($slug));
        if (isset(self::EXACT_LABELS[$upperSlug])) {
            return self::EXACT_LABELS[$upperSlug];
        }

        $source = trim($englishName);
        if ($source === '' || $source === $slug) {
            // Strip toolkit prefix from slug (e.g. HUBSPOT_CREATE_CONTACT -> create contact).
            $prefix = strtoupper($toolkitSlug) . '_';
            $base = $toolkitSlug !== '' && str_starts_with($upperSlug, $prefix)
                ? substr($upperSlug, strlen($prefix))
                : $upperSlug;
            $source = str_replace('_', ' ', strtolower($base));
        }

        // Split camelCase (e.g. "ArchiveEmail email" -> "Archive Email email") and remove parenthetical tags.
        $source = (string) preg_replace('/\([^)]*\)/', '', $source);
        $source = (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $source);
        $source = strtolower(trim((string) preg_replace('/[\s_-]+/', ' ', $source)));

        // Strip redundant toolkit name from beginning/end (e.g. "hubspot", "google calendar", "slack").
        if ($toolkitSlug !== '') {
            $tkClean = strtolower(str_replace(['_', '-'], ' ', $toolkitSlug));
            $source = trim((string) preg_replace('/\b' . preg_quote($tkClean, '/') . '\b/u', '', $source));
            $source = trim((string) preg_replace('/\s+/', ' ', $source));
        }

        if ($source === '') {
            return ucfirst(strtolower(str_replace('_', ' ', $slug)));
        }

        // Collapse immediate consecutive duplicate words (e.g. "email email" -> "email").
        $words = preg_split('/\s+/', $source, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $deduped = [];
        foreach ($words as $w) {
            if ($deduped === [] || end($deduped) !== $w) {
                $deduped[] = $w;
            }
        }
        $source = implode(' ', $deduped);

        // Extract leading verb if recognized.
        $parts = explode(' ', $source, 2);
        $firstWord = $parts[0] ?? '';
        $rest = $parts[1] ?? '';
        $verbFr = self::VERB_MAP[$firstWord] ?? null;

        $body = $verbFr !== null ? $rest : $source;

        // Replace multi-word business phrases first.
        foreach (self::PHRASE_MAP as $enPhrase => $frPhrase) {
            $body = (string) preg_replace('/\b' . preg_quote($enPhrase, '/') . '\b/u', $frPhrase, $body);
        }

        // Translate remaining individual words.
        $bodyTokens = preg_split('/\s+/', trim($body), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $translated = [];
        foreach ($bodyTokens as $tok) {
            $translated[] = self::WORD_MAP[$tok] ?? $tok;
        }
        $translated = array_values(array_filter($translated, static fn(string $t): bool => $t !== ''));

        // Insert natural article after a French verb when the first noun lacks one (e.g. "Créer contact" -> "Créer un contact").
        if ($verbFr !== null && $translated !== []) {
            $firstHead = explode(' ', $translated[0])[0] ?? '';
            $hasArticle = in_array($firstHead, ['un', 'une', 'le', 'la', 'les', 'l’', 'des', 'du', 'de', 'mes', 'tous', 'plusieurs', 'dans', 'par', 'pour', 'à', 'sur', 'selon', 'en'], true)
                || str_starts_with($firstHead, 'l’')
                || str_starts_with($firstHead, 'd’');
            if (!$hasArticle) {
                $isPlural = str_ends_with($firstHead, 's') && !in_array($firstHead, ['rendez-vous', 'devis', 'accès', 'succès', 'temps'], true);
                if ($isPlural) {
                    array_unshift($translated, 'les');
                } elseif (in_array($firstHead, self::FEMININE_NOUNS, true)) {
                    array_unshift($translated, 'une');
                } else {
                    array_unshift($translated, 'un');
                }
            }
        }

        $result = trim(($verbFr !== null ? $verbFr . ' ' : '') . implode(' ', $translated));

        // French gender, elision & duplicate-article polish.
        $femGroup = implode('|', array_map(static fn(string $n): string => preg_quote($n, '/'), self::FEMININE_NOUNS));
        $result = (string) preg_replace('/\b(un|une|le|la|les) (un|une|le|la|les)\b/ui', '$2', $result);
        $result = (string) preg_replace('/\bun (' . $femGroup . ')\b/ui', 'une $1', $result);
        $result = (string) preg_replace('/\ble (' . $femGroup . ')\b/ui', 'la $1', $result);
        $result = (string) preg_replace('/\b(le|la) ([aeiouyhàâéèêëîïôùûüœ])/ui', 'l’$2', $result);
        $result = (string) preg_replace('/\bde ([aeiouyhàâéèêëîïôùûüœ])/ui', 'd’$1', $result);
        $result = (string) preg_replace('/\bà le\b/ui', 'au', $result);
        $result = (string) preg_replace('/\bà les\b/ui', 'aux', $result);
        $result = (string) preg_replace('/\bde les\b/ui', 'des', $result);
        $result = (string) preg_replace('/\btous les les\b/ui', 'tous les', $result);
        $result = trim((string) preg_replace('/\s+/', ' ', $result));

        if ($result === '') {
            return ucfirst(strtolower(str_replace('_', ' ', $slug)));
        }

        return mb_strtoupper(mb_substr($result, 0, 1)) . mb_substr($result, 1);
    }

    /** @param array<string,mixed> $tool */
    private static function isDeprecated(array $tool): bool
    {
        if (($tool['is_deprecated'] ?? false) === true) {
            return true;
        }
        $name = is_string($tool['name'] ?? null) ? $tool['name'] : '';

        return stripos($name, '(deprecated)') !== false || stripos($name, '[deprecated]') !== false;
    }

    /** @param array<string,mixed> $tool */
    private static function isDestructive(string $slug, array $tool): bool
    {
        $tags = array_map(static fn($t): string => strtolower(trim((string) $t)), is_array($tool['tags'] ?? null) ? $tool['tags'] : []);
        if (in_array('destructivehint', $tags, true) || in_array('deletehint', $tags, true)) {
            return true;
        }
        $upper = strtoupper($slug);

        return preg_match('/(?:ARCHIVE|DELETE|REMOVE|PURGE|DESTROY|REVOKE|UNINSTALL|WIPE|DROP_)/', $upper) === 1;
    }

    /** @param array<string,mixed> $tool */
    private static function isBusinessAction(string $slug, string $rawName, array $tool): bool
    {
        $upperSlug = strtoupper($slug);
        if (isset(self::EXACT_LABELS[$upperSlug])) {
            return true;
        }

        $tags = array_map(static fn($t): string => strtolower(trim((string) $t)), is_array($tool['tags'] ?? null) ? $tool['tags'] : []);
        foreach ($tags as $tag) {
            if (in_array($tag, self::BLOCKED_TAGS, true)) {
                return false;
            }
        }

        $haystack = $upperSlug . ' ' . strtoupper($rawName);
        foreach (self::TECHNICAL_PATTERNS as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $tool */
    private static function relevanceScore(string $slug, array $tool): int
    {
        $upper = strtoupper($slug);
        $score = 0;

        if (isset(self::EXACT_LABELS[$upper])) {
            $score += 120;
        }
        $tags = array_map(static fn($t): string => strtolower(trim((string) $t)), is_array($tool['tags'] ?? null) ? $tool['tags'] : []);
        if (in_array('important', $tags, true)) {
            $score += 15;
        }
        if (preg_match('/(?:^|_)(CREATE|SEND|POST|ADD|SCHEDULE|BOOK|INVITE|INSERT|APPEND)(?:_|$)/', $upper) === 1) {
            $score += 40;
        } elseif (preg_match('/(?:^|_)(UPDATE|SEARCH|FIND|LIST|GET|FETCH)(?:_|$)/', $upper) === 1) {
            $score += 20;
        }
        if (preg_match('/(?:CONTACT|LEAD|DEAL|OPPORTUNITY|COMPANY|MEETING|EVENT|SLOT|MESSAGE|EMAIL|MAIL|TICKET|TASK|NOTE|PAGE|ROW|RECORD|SUBSCRIBER|MEMBER|REMINDER|SCHEDULING|CUSTOMER|INVOICE|CARD)/', $upper) === 1) {
            $score += 25;
        }

        return $score;
    }
}
