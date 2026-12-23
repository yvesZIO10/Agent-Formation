<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use Learning\Application\WebinarDeckService;
use Learning\Application\Webinars;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Creates or updates a complete interactive AI-hosted Webinar & Run-of-Show deck
 * directly from Creator Chat, Live Voice, or SOP Studio (Lot 10 + Chantier 4).
 */
final class DraftWebinarTool implements ConversationTool, AgentToolInterface
{
    public function __construct(private Webinars $webinars, private WebinarDeckService $decks)
    {
    }

    public function name(): string
    {
        return 'draft_webinar';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Prépare ou met à jour un Agent Live complet dans l'un des 3 modes unifiés : "
                . "(1) `sales` : agent de démo commerciale produit en direct 24/7 ; "
                . "(2) `onboarding` : instructeur produit IA pour l'onboarding employés E-learning ou SaaS (étapes guidées avec passage de relais, validation automatique de leçon, zéro pitch commercial) ; "
                . "(3) `webinar` : webinaire automatisé sur support PDF / lien web / hybride avec programmation fixe ou récurrente et Q&A live. "
                . "Utilise cet outil dès que le créateur demande de préparer une démo live, un agent d'onboarding guidé ou un webinaire.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'webinar_id' => ['type' => 'string', 'description' => 'UUID optionnel d’un agent existant à mettre à jour (sinon crée un nouveau brouillon).'],
                    'agent_mode' => ['type' => 'string', 'enum' => Webinars::AGENT_MODES, 'description' => 'Mode de l’agent Live : sales (démo commerciale), onboarding (instructeur E-learning/SaaS) ou webinar (webinaire deck/lien).'],
                    'stage_type' => ['type' => 'string', 'enum' => Webinars::STAGE_TYPES, 'description' => 'Scène affichée : live_app (logiciel/lien web), pdf_deck (document PDF) ou hybrid (PDF + logiciel).'],
                    'visibility' => ['type' => 'string', 'enum' => Webinars::VISIBILITIES, 'description' => 'public (lien ouvert), workspace (E-learning interne uniquement, défaut pour onboarding) ou both (E-learning + lien SaaS externe).'],
                    'deck_item_id' => ['type' => 'string', 'description' => 'UUID d’une présentation publiée ou d’un PDF de la base de connaissances : ses diapositives deviennent la scène (mode webinar), et les notes de l’orateur ce que dit l’agent.'],
                    'title' => ['type' => 'string', 'description' => 'Titre accrocheur de la session (max 160 caractères).'],
                    'subtitle' => ['type' => 'string', 'description' => 'Promesse en une phrase pour la page d’accueil.'],
                    'description' => ['type' => 'string', 'description' => 'Description complète affichée sur la page d’inscription.'],
                    'product_url' => ['type' => 'string', 'description' => 'URL HTTPS de l’application ou du support web à piloter en direct (optionnelle pour un webinaire PDF).'],
                    'agent_name' => ['type' => 'string', 'description' => 'Prénom de l’agent IA (ex. Aria en commercial, Alex en onboarding, Clara en webinaire).'],
                    'language' => ['type' => 'string', 'description' => 'Langue principale (fr, en, es, de, it, pt, nl).'],
                    'schedule_mode' => ['type' => 'string', 'enum' => Webinars::SCHEDULE_MODES, 'description' => 'fixed (date unique ou récurrente), evergreen (à la demande) ou both.'],
                    'starts_at' => ['type' => 'string', 'description' => 'Date/heure ISO-8601 optionnelle (ex. 2026-12-03T14:00:00+01:00).'],
                    'duration_min' => ['type' => 'integer', 'enum' => Webinars::DURATION_PRESETS, 'description' => 'Durée en minutes (10, 15, 20, 30, 45 ou 60).'],
                    'voice' => ['type' => 'string', 'enum' => ['brise', 'sillage', 'marin', 'cedar'], 'description' => 'Voix GPT-Live de l’agent IA.'],
                    'demo_plan' => ['type' => 'string', 'description' => 'Plan oral synthétique suivi par l’agent.'],
                    'live_demo_config' => [
                        'type' => 'object',
                        'description' => 'Configuration du pilotage live / étapes d’onboarding (`guide_steps` avec `actor`: `agent` ou `user`, `forbidden_actions`, `auto_complete_lesson`, `show_in_catalogue`).',
                    ],
                    'webinar_config' => [
                        'type' => 'object',
                        'description' => 'Configuration webinaire (`qa_duration_min`, `recurrence`: `{type: none|weekly, days: [1..7], time: HH:MM, skip_holidays: bool}`).',
                    ],
                    'presenter_instructions' => ['type' => 'string', 'description' => 'Consignes de ton, public cible et règles de réponse aux interruptions pendant le direct.'],
                    'cta' => [
                        'type' => 'object',
                        'description' => 'Appel à l’action final (RDV, formation, lien).',
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'url' => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                            'course_id' => ['type' => 'string'],
                        ],
                    ],
                    'slides' => [
                        'type' => 'array',
                        'description' => 'Conducteur ordonné de la présentation (slides éditoriales, démos vidéo, sondages, CTA).',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'kind' => ['type' => 'string', 'enum' => Webinars::SLIDE_KINDS],
                                'title' => ['type' => 'string'],
                                'duration_sec' => ['type' => 'integer'],
                                'speaker_notes' => ['type' => 'string'],
                                'media_asset_id' => ['type' => 'string'],
                                'content' => ['type' => 'object'],
                            ],
                            'required' => ['title'],
                        ],
                    ],
                ],
                'required' => ['title'],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || !$context->isCreator()) {
            throw new RuntimeException('Seul un créateur peut préparer un Agent Live ou webinaire.');
        }

        return $this->draft($context->workspace, $context->user, $input);
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->draft($conversation->getWorkspace(), $user, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function draft(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $webinarId = is_string($input['webinar_id'] ?? null) ? trim($input['webinar_id']) : '';

        try {
            if ($webinarId !== '') {
                $updated = $this->webinars->update($workspace, $user, $webinarId, $input);
                if ($updated === null) {
                    throw new RuntimeException('Webinaire introuvable dans cette entreprise.');
                }
                if (isset($input['slides']) && is_array($input['slides'])) {
                    $updated = $this->webinars->replaceSlides($workspace, $user, $webinarId, $input['slides']) ?? $updated;
                }
                $webinar = $updated;
            } else {
                $webinar = $this->webinars->create($workspace, $user, $input);
            }
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        $refused = '';
        $deckItemId = is_string($input['deck_item_id'] ?? null) ? trim($input['deck_item_id']) : '';
        if ($deckItemId !== '') {
            try {
                $this->decks->prepareDeckFromKbItem($workspace, $user, (string) $webinar['id'], $deckItemId);
                $webinar = $this->webinars->find($workspace, (string) $webinar['id']) ?? $webinar;
            } catch (InvalidArgumentException | RuntimeException $e) {
                // The session exists: the creator is told, and nothing is created twice.
                $refused = " Son support n'a pas pu être attaché, dis-le au créateur : {$e->getMessage()}";
            }
        }

        return [
            'webinar' => $webinar,
            'studio_url' => '/app/webinars/' . $webinar['id'],
            'public_url' => $webinar['public_url'],
            'next' => "Le webinaire « {$webinar['title']} » est prêt dans le Studio Webinaire (/app/webinars/{$webinar['id']}). Le créateur peut ajuster le conducteur, planifier la date, brancher ses outils externes via Composio et répéter avec l'animateur IA." . $refused,
        ];
    }
}
