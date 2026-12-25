<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Conversation\Application\AppApiPolicy;
use Conversation\Application\Tools\CallAppApiTool;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LearningPathEntity;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AppApiToolTest extends TestCase
{
    private const WS = '01a19beb-28f7-7291-bddd-16ed40cbc009';
    private const OTHER_WS = '01a19beb-28f7-7291-bddd-16ed40cbc999';
    private const ID1 = '01a19beb-28f7-7291-bddd-16ed40cbc111';
    private const ID2 = '01a19beb-28f7-7291-bddd-16ed40cbc222';

    public function testNormalizeExpandsWorkspacePlaceholderAndSplitsInlineQuery(): void
    {
        $norm = AppApiPolicy::normalize('get', '/api/workspaces/{workspace}/teams?limit=10', self::WS, ['offset' => '5']);

        self::assertNull($norm['error']);
        self::assertSame('GET', $norm['method']);
        self::assertSame('/api/workspaces/' . self::WS . '/teams', $norm['path']);
        self::assertSame('10', $norm['query']['limit']);
        self::assertSame('5', $norm['query']['offset']);
    }

    public function testNormalizeRejectsTraversalExternalUrlsAndNonApiPaths(): void
    {
        foreach ([
            ['GET', 'https://evil.example/api/workspaces/' . self::WS . '/teams'],
            ['GET', '/api/workspaces/' . self::WS . '/../other'],
            ['GET', '/api/workspaces/' . self::WS . '/%2e%2e/other'],
            ['GET', '/api/workspaces//' . self::WS . '/teams'],
            ['GET', '/app/courses'],
            ['TRACE', '/api/workspaces/' . self::WS . '/teams'],
        ] as [$method, $path]) {
            $norm = AppApiPolicy::normalize($method, $path, self::WS);
            self::assertNotNull($norm['error'], "Expected rejection for {$method} {$path}");
        }
    }

    public function testHardBlockedSecurityRoutesAreAlwaysRefused(): void
    {
        $blocked = [
            // Criterion 14: Claude can NEVER self-confirm a pending confirmation card!
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/tool-calls/' . self::ID2],
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/messages'],
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/regenerate'],
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/pause'],
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/resume'],
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/seen'],
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/stop'],
            ['GET', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/events'],
            ['POST', '/api/workspaces/' . self::WS . '/conversations/' . self::ID1 . '/voice/session'],
            // Its own limits
            ['PUT', '/api/workspaces/' . self::WS . '/agent-settings'],
            ['POST', '/admin/api/agents/start'],
            // Its gestures in the Chrome of the creator are looked at first
            ['POST', '/api/workspaces/' . self::WS . '/chrome-agent/commands'],
            // Auth, credentials, permanent API keys
            ['POST', '/api/auth/basic'],
            ['PUT', '/api/account/password'],
            ['PUT', '/api/account/email'],
            ['POST', '/api/account/rest-api-keys'],
            ['POST', '/api/account/two-factor/setup'],
            ['POST', '/api/copilot/tokens'],
            ['POST', '/api/workspaces/' . self::WS . '/mcp-tokens'],
            ['POST', '/api/workspaces/' . self::WS . '/scim/tokens'],
            // An access given to an outside agent is given by a person
            ['POST', '/api/oauth/mcp/consent'],
            // Machine protocols
            ['GET', '/api/agent/requests/next'],
            ['POST', '/api/media-worker/jobs/next'],
            ['POST', '/api/film-studio/jobs/next'],
            ['POST', '/api/internal/webinar-relay/tools'],
            ['POST', '/api/copilot/ext/captures'],
            // HLS encryption keys & video segments
            ['GET', '/api/workspaces/' . self::WS . '/media/' . self::ID1 . '/key'],
            ['GET', '/api/workspaces/' . self::WS . '/media/' . self::ID1 . '/hls/index.m3u8'],
            // Cross-workspace isolation
            ['GET', '/api/workspaces/' . self::OTHER_WS . '/teams'],
        ];

        foreach ($blocked as [$method, $path]) {
            self::assertNotNull(
                AppApiPolicy::blockReason($method, $path, self::WS),
                "Expected hard block for {$method} {$path}"
            );
        }
    }

    /** Cut in the middle of a letter, it could not be written as JSON any more, and the call was told as failed. */
    public function testALongAnswerIsCutBetweenTwoLetters(): void
    {
        $tool = (new ReflectionClass(CallAppApiTool::class))->newInstanceWithoutConstructor();
        $read = new ReflectionMethod($tool, 'parseBody');
        foreach (['', 'a', 'aa'] as $shift) {
            foreach ([[json_encode([$shift . str_repeat('é€', 40_000)], JSON_UNESCAPED_UNICODE), 'application/json', 'preview'], [$shift . str_repeat('é€', 40_000), 'text/csv', 'text']] as [$raw, $type, $key]) {
                $cut = $read->invoke($tool, $raw, $type);
                self::assertTrue($cut['truncated']);
                self::assertTrue(mb_check_encoding($cut[$key], 'UTF-8'), $type);
                self::assertLessThan(strlen($raw), strlen($cut[$key]));
            }
        }
    }

    public function testReadOnlyGetRequestsNeverRequireConfirmation(): void
    {
        foreach ([
            '/api/workspaces/' . self::WS . '/teams',
            '/api/workspaces/' . self::WS . '/tracking',
            '/api/workspaces/' . self::WS . '/sales',
            '/api/billing/overview',
            '/admin/api/users',
        ] as $path) {
            self::assertNull(AppApiPolicy::blockReason('GET', $path, self::WS));
            self::assertFalse(AppApiPolicy::needsConfirmation('GET', $path));
        }
    }

    public function testIrreversibleAndOutboundActionsAlwaysRequireConfirmation(): void
    {
        $mustConfirm = [
            // Supprimer (all DELETE)
            ['DELETE', '/api/workspaces/' . self::WS . '/teams/' . self::ID1, []],
            ['DELETE', '/api/workspaces/' . self::WS . '/courses/' . self::ID1, []],
            ['DELETE', '/api/workspaces/' . self::WS . '/users/' . self::ID1, []],
            ['DELETE', '/api/workspaces/' . self::WS, []],
            ['DELETE', '/api/billing/subscription', []],
            ['DELETE', '/api/account', []],
            // Publier
            ['PATCH', '/api/workspaces/' . self::WS . '/courses/' . self::ID1, ['status' => 'published']],
            ['PATCH', '/api/workspaces/' . self::WS . '/courses/' . self::ID1, ['status' => 'archived']],
            ['PATCH', '/api/workspaces/' . self::WS . '/paths/' . self::ID1, ['status' => 'published']],
            // Mettre en vente
            ['PUT', '/api/workspaces/' . self::WS . '/courses/' . self::ID1 . '/listing', ['price' => 4900]],
            ['POST', '/api/workspaces/' . self::WS . '/courses/' . self::ID1 . '/listing/submit', []],
            ['POST', '/api/workspaces/' . self::WS . '/courses/' . self::ID1 . '/listing/coupons', ['code' => 'PROMO']],
            // Envoyer aux salariés
            ['POST', '/api/workspaces/' . self::WS . '/assignments', ['course_id' => self::ID1]],
            ['POST', '/api/workspaces/' . self::WS . '/courses/' . self::ID1 . '/announcements', ['title' => 'Info']],
            ['PUT', '/api/workspaces/' . self::WS . '/reminders', ['enabled' => true]],
            ['POST', '/api/workspaces/' . self::WS . '/certificates/' . self::ID1 . '/revoke', []],
            // Inviter & sécurité
            ['POST', '/api/workspaces/' . self::WS . '/invitations', ['email' => 'a@b.fr', 'role' => 'learner']],
            ['PATCH', '/api/workspaces/' . self::WS . '/users/' . self::ID1, ['role' => 'admin']],
            ['POST', '/api/workspaces/' . self::WS . '/workstations/pairing-codes', []],
            ['PUT', '/api/workspaces/' . self::WS . '/forbidden-actions/word', ['rules' => []]],
            // Payer & rembourser
            ['POST', '/api/billing/checkout', ['plan_id' => self::ID1]],
            ['POST', '/api/billing/topup', ['amount' => 100]],
            ['POST', '/api/billing/seats', ['seats' => 10]],
            ['POST', '/api/market/purchases', []],
            ['POST', '/api/market/purchases/refunds', ['purchase_id' => self::ID1]],
            ['PUT', '/api/workspaces/' . self::WS . '/payout-account', ['iban' => 'FR76...']],
            // Scenario validation / recording
            ['PATCH', '/api/workspaces/' . self::WS . '/training-requests/' . self::ID1, ['decision' => 'validated']],
            // Platform admin writes
            ['POST', '/admin/api/options', ['key' => 'val']],
            ['PATCH', '/admin/api/users/' . self::ID1, ['role' => 'admin']],
            // Fail-safe: unknown future write route defaults to confirmation required
            ['POST', '/api/workspaces/' . self::WS . '/future-outbound-action', ['x' => 1]],
        ];

        foreach ($mustConfirm as [$method, $path, $body]) {
            self::assertTrue(
                AppApiPolicy::needsConfirmation($method, $path, $body),
                "Expected confirmation REQUIRED for {$method} {$path}"
            );
        }
    }

    public function testReversibleInternalWritesRunWithoutConfirmation(): void
    {
        $draftCourse = $this->courseWithStatus(CourseEntity::DRAFT);
        $publishedCourse = $this->courseWithStatus(CourseEntity::PUBLISHED);
        $draftPath = $this->pathWithStatus(LearningPathEntity::DRAFT);
        $publishedPath = $this->pathWithStatus(LearningPathEntity::PUBLISHED);

        foreach ([
            ['POST', '/api/workspaces/' . self::WS . '/teams'],
            ['PATCH', '/api/workspaces/' . self::WS . '/teams/' . self::ID1],
            ['POST', '/api/workspaces/' . self::WS . '/teams/' . self::ID1 . '/members'],
            ['PUT', '/api/workspaces/' . self::WS . '/appearance'],
            ['PUT', '/api/workspaces/' . self::WS . '/guide-theme'],
            ['PUT', '/api/workspaces/' . self::WS . '/certificates/template'],
            ['PUT', '/api/workspaces/' . self::WS . '/assistant/settings'],
            ['POST', '/api/workspaces/' . self::WS . '/categories'],
            ['POST', '/api/workspaces/' . self::WS . '/conversation-folders'],
            ['POST', '/api/workspaces/' . self::WS . '/notifications/read'],
            ['POST', '/api/workspaces/' . self::WS . '/courses'],
            ['PUT', '/api/account'],
        ] as [$method, $path]) {
            self::assertFalse(
                AppApiPolicy::needsConfirmation($method, $path),
                "Expected NO confirmation for safe reversible {$method} {$path}"
            );
        }

        // Editing a DRAFT course without publishing is free; editing a PUBLISHED course or publishing requires click.
        $coursePath = '/api/workspaces/' . self::WS . '/courses/' . self::ID1;
        self::assertFalse(AppApiPolicy::needsConfirmation('PATCH', $coursePath, ['title' => 'Nouveau titre'], $draftCourse));
        self::assertTrue(AppApiPolicy::needsConfirmation('PATCH', $coursePath, ['status' => 'published'], $draftCourse));
        self::assertTrue(AppApiPolicy::needsConfirmation('PATCH', $coursePath, ['title' => 'Nouveau titre'], $publishedCourse));
        self::assertTrue(AppApiPolicy::needsConfirmation('PATCH', $coursePath, ['title' => 'Nouveau titre'], null));

        // Same for learning paths.
        $lpPath = '/api/workspaces/' . self::WS . '/paths/' . self::ID1;
        self::assertFalse(AppApiPolicy::needsConfirmation('PATCH', $lpPath, ['title' => 'Parcours'], null, $draftPath));
        self::assertTrue(AppApiPolicy::needsConfirmation('PATCH', $lpPath, ['status' => 'published'], null, $draftPath));
        self::assertTrue(AppApiPolicy::needsConfirmation('PATCH', $lpPath, ['title' => 'Parcours'], null, $publishedPath));
    }

    public function testDiscoveryFiltersAdminRoutesForNonAdminsAndHidesBlockedRoutes(): void
    {
        self::assertTrue(AppApiPolicy::isDiscoverableTemplate('GET', '/api/workspaces/[uuid:id]/teams', false));
        self::assertFalse(AppApiPolicy::isDiscoverableTemplate('GET', '/admin/api/users', false));
        self::assertTrue(AppApiPolicy::isDiscoverableTemplate('GET', '/admin/api/users', true));
        self::assertFalse(AppApiPolicy::isDiscoverableTemplate('POST', '/api/workspaces/[uuid:id]/conversations/[uuid:cid]/tool-calls/[uuid:call]', true));
        self::assertFalse(AppApiPolicy::isDiscoverableTemplate('PUT', '/api/account/password', true));
        self::assertFalse(AppApiPolicy::isDiscoverableTemplate('POST', '/api/auth/basic', true));
    }

    public function testDescribeFromInputProducesServerVerifiedCategory(): void
    {
        $ws = (new \ReflectionClass(WorkspaceEntity::class))->newInstanceWithoutConstructor();
        $wsIdProp = new ReflectionProperty(WorkspaceEntity::class, 'id');
        $wsIdProp->setValue($ws, new Id(self::WS));

        $conv = (new \ReflectionClass(ConversationEntity::class))->newInstanceWithoutConstructor();
        $convWsProp = new ReflectionProperty(ConversationEntity::class, 'workspace');
        $convWsProp->setValue($conv, $ws);

        $desc = AppApiPolicy::describeFromInput($conv, [
            'method' => 'DELETE',
            'path' => '/api/workspaces/{workspace}/teams/' . self::ID1,
            'summary' => 'Supprimer l\'équipe Logistique',
        ]);

        self::assertSame('DELETE', $desc['method']);
        self::assertSame('/api/workspaces/{workspace}/teams/' . self::ID1, $desc['path']);
        self::assertSame('suppression', $desc['category']);
        self::assertSame('Suppression · Équipe', $desc['label']);
        self::assertSame('Supprimer l\'équipe Logistique', $desc['summary']);

        // The label says what the path does, whatever the agent says of it.
        foreach ([
            ['DELETE', '/api/workspaces/{workspace}', 'Suppression de toute l\'entreprise'],
            ['DELETE', '/api/workspaces/{workspace}/courses/' . self::ID1 . '/announcements/' . self::ID2, 'Suppression · Annonce'],
            ['DELETE', '/api/workspaces/{workspace}/webinars/' . self::ID1 . '/registrations/' . self::ID2, 'Suppression · Inscription à un agent live'],
            ['DELETE', '/api/workspaces/{workspace}/unheard-of/' . self::ID1, 'Suppression irréversible'],
            ['DELETE', '/admin/api/users/' . self::ID1, 'Suppression sur toute la plateforme'],
            ['PATCH', '/api/workspaces/{workspace}/courses/' . self::ID1 . '/lessons/' . self::ID2, 'Modification · Leçon'],
            ['POST', '/api/workspaces/{workspace}/courses/' . self::ID1 . '/listing/take-back', 'Retrait de la marketplace'],
            ['PATCH', '/api/workspaces/{workspace}/users/' . self::ID1, 'Modification des droits d\'un membre'],
            ['POST', '/api/workspaces/{workspace}/unheard-of', 'Action sensible dans l\'application'],
        ] as [$method, $path, $label]) {
            self::assertSame($label, AppApiPolicy::describeFromInput($conv, ['method' => $method, 'path' => $path, 'summary' => 'Renommer une équipe'])['label'], "{$method} {$path}");
        }

        // What the address carries is shown too, wherever it was written.
        $asked = AppApiPolicy::describeFromInput($conv, ['method' => 'POST', 'path' => '/api/workspaces/{workspace}/replays?mode=live', 'query' => ['software_id' => self::ID1]]);
        self::assertEquals(['mode' => 'live', 'software_id' => self::ID1], $asked['query']);
    }

    private function courseWithStatus(string $status): CourseEntity
    {
        $course = (new \ReflectionClass(CourseEntity::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(CourseEntity::class, 'status'))->setValue($course, $status);

        return $course;
    }

    private function pathWithStatus(string $status): LearningPathEntity
    {
        $lp = (new \ReflectionClass(LearningPathEntity::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(LearningPathEntity::class, 'status'))->setValue($lp, $status);

        return $lp;
    }
}
