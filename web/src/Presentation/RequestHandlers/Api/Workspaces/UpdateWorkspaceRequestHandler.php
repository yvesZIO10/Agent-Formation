<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\OwnedWorkspaceCapException;
use Workspace\Application\Commands\UpdateWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkspaceRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var object{name?:string,owner_id?:string} */
        $payload = $request->getParsedBody();

        $id = $request->getAttribute('id');
        $cmd = new UpdateWorkspaceCommand($id);

        if (property_exists($payload, 'name')) {
            $cmd->setName($payload->name);
        }

        if (property_exists($payload, 'address')) {
            $cmd->setAddress(json_decode(json_encode($payload->address), true));
        }

        if (property_exists($payload, 'owner_id')) {
            $cmd->setOwnerId($payload->owner_id);
        }

        $this->applyTeamLabels($cmd, $payload, $request);
        $this->applyOpenAiKeyChange($cmd, $payload);
        $this->applyAnthropicKeyChange($cmd, $payload);

        try {
            /** @var WorkspaceEntity */
            $ws = $this->dispatcher->dispatch($cmd);
        } catch (WorkspaceNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        } catch (OwnedWorkspaceCapException $th) {
            throw new HttpException(
                message: 'The owned workspace limit has been reached.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'owned_workspace_cap',
            );
        }

        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        foreach (['openai', 'anthropic'] as $provider) {
            $property = $provider . '_api_key_action';
            if (!property_exists($payload, $property)) {
                continue;
            }

            $this->audit?->recordBestEffort(
                'workspace.byok_change',
                'success',
                'user',
                (string) $actor->getId()->getValue(),
                'workspace',
                (string) $ws->getId()->getValue(),
                (string) $ws->getId()->getValue(),
                [
                    'provider' => $provider,
                    'action' => (string) $payload->{$property},
                ],
            );
        }

        if (property_exists($payload, 'owner_id')) {
            $this->audit?->recordBestEffort(
                'workspace.owner_change',
                'success',
                'user',
                (string) $actor->getId()->getValue(),
                'workspace',
                (string) $ws->getId()->getValue(),
                (string) $ws->getId()->getValue(),
            );
        }

        return new JsonResponse(new WorkspaceResource(
            $ws,
            ['private', 'user', 'invitations']
        ));
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'name' => 'string|max:50',
            'owner_id' => 'sometimes|uuid',
            'address' => 'sometimes|array',
            'team_label_singular' => 'sometimes|nullable|string|max:40',
            'team_label_plural' => 'sometimes|nullable|string|max:40',
            'openai_api_key_action' => 'sometimes|string|in:replace,delete',
            'openai_api_key' => 'sometimes|string|max:1024',
            'anthropic_api_key_action' => 'sometimes|string|in:replace,delete',
            'anthropic_api_key' => 'sometimes|string|max:1024',
        ]);

        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::WORKSPACE_MANAGE,
            $user,
            $req->getAttribute("id")
        );
    }

    /** What the workspace calls its teams (« BU »…): the owner alone names them (trou n°7, 23/10). */
    private function applyTeamLabels(
        UpdateWorkspaceCommand $command,
        object $payload,
        ServerRequestInterface $request,
    ): void {
        if (!property_exists($payload, 'team_label_singular') && !property_exists($payload, 'team_label_plural')) {
            return;
        }

        $this->ac->denyUnlessGranted(
            Permission::WORKSPACE_OWNER,
            $request->getAttribute(UserEntity::class),
            $request->getAttribute('id')
        );
        $command->setTeamLabels($payload->team_label_singular ?? null, $payload->team_label_plural ?? null);
    }

    private function applyOpenAiKeyChange(
        UpdateWorkspaceCommand $command,
        object $payload,
    ): void {
        $this->applyKeyChange(
            $payload,
            'openai_api_key_action',
            'openai_api_key',
            $command->replaceOpenaiApiKey(...),
            $command->deleteOpenaiApiKey(...),
        );
    }

    private function applyAnthropicKeyChange(
        UpdateWorkspaceCommand $command,
        object $payload,
    ): void {
        $this->applyKeyChange(
            $payload,
            'anthropic_api_key_action',
            'anthropic_api_key',
            $command->replaceAnthropicApiKey(...),
            $command->deleteAnthropicApiKey(...),
        );
    }

    private function applyKeyChange(
        object $payload,
        string $actionProperty,
        string $keyProperty,
        callable $replace,
        callable $delete,
    ): void {
        $hasAction = property_exists($payload, $actionProperty);
        $hasKey = property_exists($payload, $keyProperty);

        if (!$hasAction && !$hasKey) {
            return;
        }

        if (!$hasAction || !is_string($payload->{$actionProperty})) {
            throw new HttpException(
                'An explicit replace or delete action is required.',
            );
        }

        if ($payload->{$actionProperty} === 'delete') {
            if (
                $hasKey
                && (!is_string($payload->{$keyProperty})
                    || trim($payload->{$keyProperty}) !== '')
            ) {
                throw new HttpException('Delete actions cannot include a key.');
            }
            $delete();
            return;
        }

        if (
            $payload->{$actionProperty} !== 'replace'
            || !$hasKey
            || !is_string($payload->{$keyProperty})
            || trim($payload->{$keyProperty}) === ''
        ) {
            throw new HttpException('A replacement key is required.');
        }

        $replace($payload->{$keyProperty});
    }
}
