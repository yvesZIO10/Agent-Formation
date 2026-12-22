<?php

declare(strict_types=1);

namespace Learning\Application;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Internal bridge & stateless HMAC ticket signer for the 1-to-N `webinar-relay` service.
 *
 * Guarantees that every multi-attendee webinar runs ONE single OpenAI GPT-Live session
 * whose live audio, synchronized stage commands, and prioritized Raise-Hand mic floor
 * are shared by all connected attendees over WebSocket (`/live-webinar/ws/{roomKey}`).
 */
final class WebinarRelayClient
{
    private string $baseUrl;
    private string $secret;

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        ?string $baseUrl = null,
        ?string $secret = null,
    ) {
        $this->baseUrl = rtrim($baseUrl ?? (string) env('WEBINAR_RELAY_URL', 'http://webinar-relay:3200'), '/');
        $this->secret = trim($secret ?? (string) env('WEBINAR_RELAY_SECRET', (string) env('DEMO_BROWSER_SECRET', '')));
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->secret !== '';
    }

    public function verifySecret(string $provided): bool
    {
        $clean = trim($provided);
        if ($this->secret === '' || $clean === '') {
            return false;
        }

        return hash_equals($this->secret, $clean);
    }

    /**
     * Computes a deterministic, URL-safe shared room key for a webinar context.
     * - Rehearsal (`dry_run`) gets its own isolated rehearsal room.
     * - Fixed / recurring webinars share a room per scheduled occurrence.
     * - Evergreen webinars share one live room for all concurrent attendees.
     *
     * @param array<string,mixed> $ctx
     */
    public static function roomKeyFor(array $ctx): string
    {
        $webinar = $ctx['webinar'];
        $widHex = strtolower(str_replace('-', '', Uuid::fromBytes($webinar['id'])->toString()));
        if (!empty($ctx['is_dry_run'])) {
            return "wb_{$widHex}_rehearsal" . (isset($ctx['rehearsal_id']) ? '_' . $ctx['rehearsal_id'] : '');
        }
        $scheduleMode = (string) ($webinar['schedule_mode'] ?? Webinars::SCHEDULE_EVERGREEN);
        if ($scheduleMode === Webinars::SCHEDULE_FIXED) {
            $startsAt = WebinarSchedule::effectiveStartsAt($webinar);
            if ($startsAt !== null) {
                return "wb_{$widHex}_occ_{$startsAt}";
            }
        }

        return "wb_{$widHex}_live";
    }

    /**
     * Issues a stateless HMAC-SHA256 signed WebSocket join ticket for `webinar-relay`.
     *
     * @param array<string,mixed> $ctx
     * @return array{room_key:string,ws_path:string,ticket:string,role:string,expires_at:int}
     */
    public function issueJoinTicket(array $ctx, string $role = 'attendee', int $ttlSec = 14400): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Le relais audio webinaire n’est pas configuré sur cette plateforme.');
        }

        $webinar = $ctx['webinar'];
        $webinarId = Uuid::fromBytes($webinar['id'])->toString();
        $roomKey = self::roomKeyFor($ctx);
        $cleanRole = $role === 'host' ? 'host' : 'attendee';

        $participantId = null;
        if (!empty($ctx['registration']['id'])) {
            $participantId = Uuid::fromBytes($ctx['registration']['id'])->toString();
        } elseif (is_string($ctx['actor_user_id'] ?? null) && strlen($ctx['actor_user_id']) === 16) {
            $participantId = Uuid::fromBytes($ctx['actor_user_id'])->toString();
        } else {
            $participantId = Uuid::uuid7()->toString();
        }

        $fullName = trim((string) ($ctx['participant_name'] ?? 'Participant'));
        if ($fullName === '') {
            $fullName = 'Participant';
        }
        $firstName = preg_split('/\s+/u', $fullName)[0] ?: $fullName;
        $exp = time() + max(300, $ttlSec);

        $payload = [
            'room_key' => $roomKey,
            'webinar_id' => $webinarId,
            'participant_id' => $participantId,
            'name' => mb_substr($fullName, 0, 120),
            'first_name' => mb_substr($firstName, 0, 60),
            'role' => $cleanRole,
            'is_dry_run' => !empty($ctx['is_dry_run']),
            'exp' => $exp,
        ];

        $b64 = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $b64, $this->secret);
        $ticket = $b64 . '.' . $sig;

        return [
            'room_key' => $roomKey,
            'ws_path' => '/live-webinar/ws/' . rawurlencode($roomKey) . '?ticket=' . rawurlencode($ticket),
            'ticket' => $ticket,
            'role' => $cleanRole,
            'expires_at' => $exp,
        ];
    }

    /**
     * Injects an upvoted written Q&A question into the active single GPT-Live session
     * so the AI presenter answers it live in her real voice (respecting Raise-Hand priority).
     *
     * @return array{injected:bool,hand_raise_priority?:bool,error?:string,online_count?:int}
     */
    public function injectQaQuestion(
        string $roomKey,
        string $questionId,
        string $authorName,
        string $question,
        string $kbExcerpt = '',
        bool $force = false,
        string $answer = '',
    ): array {
        if (!$this->isConfigured()) {
            return ['injected' => false, 'error' => 'Relais audio non configuré.'];
        }

        $body = [
            'question_id' => $questionId,
            'author_name' => $authorName,
            'question' => $question,
            'kb_excerpt' => $kbExcerpt,
            'answer' => $answer,
            'force' => $force,
        ];

        $req = $this->requests->createRequest('POST', $this->baseUrl . '/internal/rooms/' . rawurlencode($roomKey) . '/inject-qa')
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Webinar-Relay-Secret', $this->secret)
            ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));

        try {
            $resp = $this->http->sendRequest($req);
        } catch (Throwable) {
            return ['injected' => false, 'error' => 'Relais audio injoignable.'];
        }

        $status = $resp->getStatusCode();
        $data = json_decode((string) $resp->getBody(), true);
        $arr = is_array($data) ? $data : [];
        if ($status === 409 && ($arr['code'] ?? '') === 'hand_raise_priority') {
            return [
                'injected' => false,
                'hand_raise_priority' => true,
                'error' => (string) ($arr['error'] ?? 'Une prise de parole orale (main levée) est prioritaire en ce moment.'),
            ];
        }
        if ($status >= 200 && $status < 300) {
            return [
                'injected' => !empty($arr['injected']),
                'online_count' => isset($arr['online_count']) ? (int) $arr['online_count'] : 0,
            ];
        }

        return [
            'injected' => false,
            'error' => is_string($arr['error'] ?? null) ? $arr['error'] : "Erreur relais (HTTP {$status}).",
        ];
    }
}
