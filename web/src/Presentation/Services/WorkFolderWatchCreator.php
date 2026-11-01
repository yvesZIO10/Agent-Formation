<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\Validation\Validator;
use Presentation\Validation\WatchRequestBody;
use Presentation\Validation\WatchRequestValues;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use Watch\Application\CommandHandlers\CreateWatchCommandHandler;
use Watch\Application\Commands\CreateWatchCommand;
use Watch\Application\Commands\CreateWatchOptions;
use Watch\Domain\Entities\WatchEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final readonly class WorkFolderWatchCreator
{
    public function __construct(
        private Validator $validator,
        private CreateWatchCommandHandler $create,
        private WatchRequestValues $values,
        private WatchCommandExecutor $commands,
        private WatchRequestBody $requestBody,
    ) {
    }

    public function create(
        ServerRequestInterface $request,
        WorkFolderEntity $folder,
        UserEntity $user,
    ): WatchEntity {
        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:160',
            'mode' => 'required|string|in:url,topic,hybrid',
            'topic' => 'sometimes|nullable|string',
            'objective' => 'sometimes|nullable|string|max:600',
            'urls' => 'sometimes|array',
            'frequency_minutes' => 'sometimes|integer|min:15|max:43200',
            'timezone' => 'sometimes|string|max:64',
            'min_confidence' => 'sometimes|numeric|min:0.85|max:1',
            'min_novelty' => 'sometimes|numeric|min:0.70|max:1',
            'notify_urgent' => 'sometimes|boolean',
            'digest_enabled' => 'sometimes|boolean',
            'digest_time' => 'sometimes|string',
            'config' => 'sometimes|array',
        ]);

        $body = $this->requestBody->decode($request);
        $urls = array_values(array_filter(array_map(
            'strval',
            is_array($body['urls'] ?? null) ? $body['urls'] : [],
        )));

        return $this->commands->execute(
            fn (): WatchEntity => $this->create->handle(new CreateWatchCommand(
                $folder,
                $user,
                (string) $body['name'],
                $this->values->mode((string) $body['mode']),
                isset($body['topic']) ? (string) $body['topic'] : null,
                $urls,
                new CreateWatchOptions($body),
            )),
        );
    }
}
