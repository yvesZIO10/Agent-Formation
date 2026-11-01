<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use AgentWork\Application\MissionTriggers;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * « Appeler via l'API », comme chez Claude : un programme lance une routine en
 * présentant son jeton, avec un texte propre à l'appel. Aucune session : le
 * jeton de la routine est la seule preuve, et il ne sert qu'à elle.
 *
 *     POST /api/routines/{id}/fire
 *     Authorization: Bearer awr_…
 *     {"text": "Le client a répondu, reprends la note."}
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/api/routines/[uuid:routineId]/fire', method: RequestMethod::POST)]
final class RoutineFireRequestHandler implements RequestHandlerInterface
{
    public function __construct(private MissionTriggers $triggers) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $token = preg_match('/\ABearer[ \t]+(\S+)\z/Di', $request->getHeaderLine('Authorization'), $match) === 1 ? $match[1] : '';
        // Un corps illisible (JSON invalide, texte hors UTF-8) est refusé : ignoré, l'exécution
        // partait sans le texte et l'appelant n'en savait rien (24/09, curl sous Windows).
        $raw = trim((string) $request->getBody());
        $body = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($body) || (isset($body['text']) && !is_string($body['text']))) {
            return new JsonResponse(['code' => 'invalid_json_body'], StatusCode::UNPROCESSABLE_ENTITY, ['Cache-Control' => 'no-store']);
        }
        $text = $body['text'] ?? '';
        $key = trim($request->getHeaderLine('Idempotency-Key'));
        if ($key !== '' && !preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) {
            return new JsonResponse(['code' => 'invalid_idempotency_key'], StatusCode::UNPROCESSABLE_ENTITY);
        }

        try {
            $run = $this->triggers->fire((string) $request->getAttribute('routineId'), $token, $text, $key);
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason], StatusCode::from($error->httpStatus), ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['run_id' => $run['id'], 'status' => 'started', 'conversation_id' => $run['payload']['conversation_id'] ?? null],
            StatusCode::ACCEPTED, ['Cache-Control' => 'no-store']);
    }
}
