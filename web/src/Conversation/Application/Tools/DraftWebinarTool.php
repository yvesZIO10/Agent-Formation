<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use Learning\Application\Webinars;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Creates or updates a complete interactive AI-hosted Webinar & Run-of-Show deck
 * directly from the Chat or Live Voice studio (Lot 10, PR 1).
 */
final class DraftWebinarTool implements ConversationTool
{
    public function __construct(private Webinars $webinars)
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
            'description' => "Prépare ou met à jour un webinaire live complet avec son conducteur (diapositives éditoriales, démos vidéo de la bibliothèque, sondages interactifs, carte CTA), "
                . "les notes de l'animateur IA GPT-Live, la planification et la page d'inscription publique (/w/slug). "
                . "Utilise cet outil dès que le créateur demande de préparer un webinaire, une démo produit live ou un webinar funnel.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'webinar_id' => ['type' => 'string', 'description' => 'UUID optionnel d’un webinaire existant à mettre à jour (sinon crée un nouveau brouillon).'],
                    'title' => ['type' => 'string', 'description' => 'Titre accrocheur du webinaire (max 160 caractères).'],
                    'subtitle' => ['type' => 'string', 'description' => 'Promesse en une phrase pour la page d’inscription.'],
                    'description' => ['type' => 'string', 'description' => 'Description complète affichée sur la page d’inscription.'],
                    'schedule_mode' => ['type' => 'string', 'enum' => Webinars::SCHEDULE_MODES, 'description' => 'fixed (heure fixe), evergreen (à la demande) ou both.'],
                    'starts_at' => ['type' => 'string', 'description' => 'Date/heure ISO-8601 optionnelle (ex. 2026-12-03T14:00:00+01:00).'],
                    'duration_min' => ['type' => 'integer', 'enum' => Webinars::DURATION_PRESETS, 'description' => 'Durée en minutes parmi les paliers supportés par la session live (10, 15, 20, 30, 45 ou 60, défaut 30).'],
                    'voice' => ['type' => 'string', 'enum' => ['brise', 'sillage', 'marin', 'cedar'], 'description' => 'Voix GPT-Live de l’animateur IA.'],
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

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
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

        return [
            'webinar' => $webinar,
            'studio_url' => '/app/webinars/' . $webinar['id'],
            'public_url' => $webinar['public_url'],
            'next' => "Le webinaire « {$webinar['title']} » est prêt dans le Studio Webinaire (/app/webinars/{$webinar['id']}). Le créateur peut ajuster le conducteur, planifier la date, brancher ses outils externes via Composio et répéter avec l'animateur IA.",
        ];
    }
}
