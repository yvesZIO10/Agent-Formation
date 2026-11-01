<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkFolderRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'name' => 'string',
            'summary' => 'string',
            'status' => 'string|in:active,archived',
            'website' => 'sometimes|nullable|string',
            'industry' => 'sometimes|nullable|string',
            'primary_need' => 'sometimes|nullable|string',
            'brand_kit' => 'sometimes|nullable|array',
            'monthly_budget' => 'sometimes|nullable|numeric|min:0',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_EDIT);
        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'name')) {
            $folder->setName($payload->name ?: $folder->getName());
        }

        if (property_exists($payload, 'summary')) {
            $folder->setSummary($payload->summary ?: null);
        }

        if (property_exists($payload, 'status') && $payload->status) {
            $folder->setStatus(WorkFolderStatus::from($payload->status));
        }

        if (property_exists($payload, 'website')) {
            $folder->setClientWebsite($payload->website ?: null);
        }

        if (property_exists($payload, 'industry')) {
            $folder->setClientIndustry($payload->industry ?: null);
        }

        if (property_exists($payload, 'primary_need')) {
            $folder->setClientPrimaryNeed($payload->primary_need ?: null);
        }

        // A client's brand kit (t13): colors, fonts, signature, legal lines, tone, files.
        if (property_exists($payload, 'brand_kit')) {
            $kit = json_decode(json_encode($payload->brand_kit ?? []), true) ?: [];
            // Trained models are the server's: the form may only drop some, never add or change one.
            $keep = array_flip(array_map('strval', array_column(is_array($kit['loras'] ?? null) ? $kit['loras'] : [], 'id')));
            $kit['loras'] = array_values(array_filter($folder->getBrandKit()['loras'], fn ($lora) => isset($keep[$lora['id']])));
            try { $folder->setBrandKit($kit); }
            catch (\InvalidArgumentException $error) { throw new \Presentation\Validation\ValidationException(\WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::explain($error), 'brand_kit'); }
        }

        // A client's monthly budget (t29): money, so the workspace's owner or an admin sets it.
        if (property_exists($payload, 'monthly_budget')) {
            $workspace = $request->getAttribute(\Workspace\Domain\Entities\WorkspaceEntity::class);
            $user = $request->getAttribute(\User\Domain\Entities\UserEntity::class);
            if (!\Presentation\Resources\Api\ConsumptionResource::seesMembers($workspace, $user)) {
                throw new \Presentation\Validation\ValidationException(__('Only the workspace owner can set a budget.'), 'monthly_budget');
            }
            $folder->setMonthlyCreditBudget($payload->monthly_budget === null || $payload->monthly_budget === '' ? null : (float) $payload->monthly_budget);
        }

        $this->folders->flush();

        return new JsonResponse(new WorkFolderResource($folder));
    }
}
