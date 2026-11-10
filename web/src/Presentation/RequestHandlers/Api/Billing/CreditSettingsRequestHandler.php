<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\CreatorMinutes;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The owner turns the minutes in advance on or off, and caps what is spent of
 * them each month: for the company, and for each person, as the spend limits
 * of Claude Team. Null: no cap.
 */
#[Route(path: '/credits', method: RequestMethod::PUT)]
class CreditSettingsRequestHandler extends BillingApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private CreatorMinutes $minutes,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $ws = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, $request->getAttribute(WorkspaceEntity::class));
        $this->validator->validateRequest($request, [
            'enabled' => 'required|boolean',
            'limit_minutes' => 'integer|min:0|max:10000000|nullable',
            'members' => 'array',
            'members.*.id' => 'required|uuid',
            'members.*.limit_minutes' => 'integer|min:0|max:10000000|nullable',
        ]);
        $payload = (array) $request->getParsedBody();

        // Only the people of this company: an unknown one answers 404, nothing is set.
        $limits = [];
        foreach ((array) ($payload['members'] ?? []) as $member) {
            $member = (array) $member;
            $person = null;
            foreach ($ws->getUsers() as $candidate) {
                if ($candidate->getId()->equals(new Id((string) $member['id']))) {
                    $person = $candidate;
                }
            }
            $limits[] = [$person ?? $this->owner($ws, (string) $member['id']), self::seconds($member['limit_minutes'] ?? null)];
        }

        $this->minutes->configure($ws, (bool) $payload['enabled'], self::seconds($payload['limit_minutes'] ?? null));
        foreach ($limits as [$person, $seconds]) {
            $this->minutes->limitMember($ws, $person, $seconds);
        }

        return new EmptyResponse();
    }

    private function owner(WorkspaceEntity $ws, string $id): UserEntity
    {
        return $ws->getOwner()->getId()->equals(new Id($id)) ? $ws->getOwner() : throw new NotFoundException(param: 'members');
    }

    private static function seconds(mixed $minutes): ?int
    {
        return $minutes === null || $minutes === '' ? null : (int) $minutes * 60;
    }
}
