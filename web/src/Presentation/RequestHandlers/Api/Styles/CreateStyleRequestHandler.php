<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Styles;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\StyleResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Commands\CreatePresetCommand;
use Preset\Application\Services\StylePlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Créer un style à partir d'une image : la vignette est l'image envoyée,
 * la consigne décrit le rendu. Multipart, comme les références du Studio.
 */
#[Route(path: '/', method: RequestMethod::POST)]
class CreateStyleRequestHandler extends StyleApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private StylePlanService $plans,
        private CdnInterface $cdn,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'required|string|max:40',
            'template' => 'required|string|max:2000',
            'scope' => 'nullable|string|in:user,workspace',
            'file' => 'required|uploaded_file|mimes:jpg,jpeg,png,webp',
        ]);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$this->plans->isEnabled($workspace)) {
            throw new HttpException('Styles aren’t included in this plan.', StatusCode::FORBIDDEN);
        }

        if (!$this->plans->canCreateStyle($workspace, $user)) {
            throw new HttpException('You’ve reached your plan’s limit of personal styles.', StatusCode::UNPROCESSABLE_ENTITY);
        }

        $payload = (object) $request->getParsedBody();
        $scope = Scope::from($payload->scope ?? Scope::USER->value);

        if ($scope === Scope::WORKSPACE && !$this->plans->allowsWorkspaceStyles($workspace)) {
            throw new HttpException('Sharing styles with the team isn’t included in this plan.', StatusCode::FORBIDDEN, param: 'scope');
        }

        /** @var UploadedFileInterface $upload */
        $upload = $request->getUploadedFiles()['file'];
        $url = $this->storeThumbnail($upload, $workspace, $user);

        $cmd = new CreatePresetCommand(Type::STYLE->value, self::normalizeTitle((string) $payload->title));
        $cmd->workspace = $workspace;
        $cmd->user = $user;
        $cmd->setScope($scope);
        $cmd->setStatus(1);
        $cmd->setTemplate(trim((string) $payload->template));
        $cmd->setImage($url);

        /** @var PresetEntity $preset */
        $preset = $this->dispatcher->dispatch($cmd);

        return new JsonResponse(new StyleResource($preset), StatusCode::CREATED);
    }

    /** Un nom court, à la manière d'un mot-clé : `#akwa`, `#lagune`. */
    public static function normalizeTitle(string $title): string
    {
        $title = trim(mb_strtolower($title));
        $title = ltrim($title, '#');
        $title = preg_replace('/\s+/u', '-', $title) ?? $title;
        $title = preg_replace('/[^\p{L}\p{N}_-]/u', '', $title) ?? $title;

        if ($title === '') {
            throw new UnprocessableEntityException('The style name is empty.');
        }

        return $title;
    }

    private function storeThumbnail(
        UploadedFileInterface $upload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): string {
        $stream = $upload->getStream();
        $stream->rewind();
        $contents = (string) $stream->getContents();

        // GD avertit au lieu de lever : on tait l'avertissement le temps de
        // l'appel, sans l'opérateur @ que l'analyse statique refuse.
        set_error_handler(static fn (): bool => true);
        try {
            $image = imagecreatefromstring($contents);
        } finally {
            restore_error_handler();
        }

        if ($image === false) {
            throw new UnprocessableEntityException('The uploaded file isn’t an image.');
        }

        // Une vignette carrée, pas l'original : 512 px suffisent pour une
        // tuile, et l'image ne repart jamais vers un modèle.
        $width = imagesx($image);
        $height = imagesy($image);
        $crop = min($width, $height);
        $side = min($crop, 512);
        $thumb = imagecreatetruecolor($side, $side);
        imagecopyresampled(
            $thumb,
            $image,
            0,
            0,
            intdiv($width - $crop, 2),
            intdiv($height - $crop, 2),
            $side,
            $side,
            $crop,
            $crop
        );
        imagedestroy($image);

        ob_start();
        imagejpeg($thumb, null, 85);
        $jpeg = (string) ob_get_clean();
        imagedestroy($thumb);

        // ponytail: la vignette reste sur le CDN après suppression du style,
        // comme les fichiers de PromptKit ; un balayage si le volume gêne.
        $key = $this->cdn->generatePath('jpg', $workspace, $user);
        $this->cdn->write($key, $jpeg);

        return (string) $this->cdn->getUrl($key);
    }
}
