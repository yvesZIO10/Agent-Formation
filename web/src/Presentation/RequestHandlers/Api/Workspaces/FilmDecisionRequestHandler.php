<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\FilmColorExports;
use Agent\Application\FilmJobs;
use Agent\Application\MediaPlayback;
use Billing\Application\Services\Credits;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * What the creator decides about a film of the film studio, by a button of the canvas: `validate` its scenario, and
 * the studio makes the film (hours, and real money: a click, never a sentence); `scenario` saves the scenario they
 * rewrote by hand; or `cancel` it, whatever its stage.
 */
#[Route(path: '/[uuid:id]/media/[uuid:mid]/film/[validate|cancel|scenario|keep-style|drop-style|rgb:decision]', method: RequestMethod::POST)]
class FilmDecisionRequestHandler extends MediaApi implements RequestHandlerInterface
{
    public function __construct(
        private FilmColorExports $colors,
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private FilmJobs $films,
        private MediaPlayback $playback,
        private Credits $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->asset($this->ac, $this->em, $request, ready: false);
        $decision = (string) $request->getAttribute('decision');
        if ($decision === 'validate' && FilmJobs::stage($asset) === 'review') {
            $workspace = $asset->getWorkspace();
            if ($workspace->getEntitledSubscription() === null) {
                throw new HttpException(
                    message: 'This company has no active subscription.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'subscription_required',
                );
            }
            $user = $request->getAttribute(UserEntity::class);
            $this->credits->assertCanConsume($workspace, null, $user instanceof UserEntity ? $user->getId() : null);
        }
        try {
            match ($decision) {
                'rgb' => $this->colors->request($asset),
                'validate' => $this->films->validate($asset),
                'cancel' => $this->films->cancel($asset),
                // The scenario, rewritten by its creator in the canvas.
                'scenario' => $this->films->rewrite($asset, is_string($text = json_decode((string) json_encode($request->getParsedBody()), true)['text'] ?? null) ? $text : ''),
                // The style a finished film was the demo of: kept, the company has it in its gallery.
                'keep-style' => $this->films->keepStyle($asset, true),
                default => $this->films->keepStyle($asset, false),
            };
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::CONFLICT, errorCode: 'film_not_waiting');
        }

        return new JsonResponse(['data' => $this->playback->view($asset, $this->base($request)) + [
            'rgb_export' => $this->colors->view($asset, $this->base($request)),
        ]]);
    }
}
