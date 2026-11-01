<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Presentation\Validation\WatchRequestBody;
use Presentation\Validation\WatchRequestValues;
use Psr\Http\Message\ServerRequestInterface;
use Watch\Application\CommandHandlers\UpdateWatchCommandHandler;
use Watch\Application\Commands\UpdateWatchCommand;
use Watch\Application\Commands\UpdateWatchOptions;
use Watch\Domain\Entities\WatchEntity;

final readonly class WatchItemUpdater
{
    public function __construct(
        private Validator $validator,
        private UpdateWatchCommandHandler $update,
        private WatchRequestValues $values,
        private WatchCommandExecutor $commands,
        private WatchRequestBody $requestBody,
        private AlertRecipients $recipients,
    ) {
    }

    public function update(
        ServerRequestInterface $request,
        WatchEntity $watch,
    ): WatchEntity {
        $this->validator->validateRequest($request, [
            'name' => 'sometimes|string|max:160',
            'mode' => 'sometimes|string|in:url,topic,hybrid',
            'topic' => 'sometimes|nullable|string',
            'objective' => 'sometimes|nullable|string|max:600',
            'frequency_minutes' => 'sometimes|integer|min:15|max:43200',
            'timezone' => 'sometimes|string|max:64',
            'min_confidence' => 'sometimes|numeric|min:0.85|max:1',
            'min_novelty' => 'sometimes|numeric|min:0.70|max:1',
            'notify_urgent' => 'sometimes|boolean',
            'digest_enabled' => 'sometimes|boolean',
            'digest_time' => 'sometimes|string',
            'status' => 'sometimes|string|in:active,paused,archived',
            'config' => 'sometimes|array',
            'alert_recipients' => 'sometimes|array',
            'every_change' => 'sometimes|boolean',
        ]);
        $body = $this->requestBody->decode($request);
        if (array_key_exists('alert_recipients', $body)) {
            $body['alert_recipients'] = $this->recipients->entries($body['alert_recipients'])
                ?? throw new ValidationException('Invalid alert recipients.', 'alert_recipients');
        }

        return $this->commands->execute(
            fn (): WatchEntity => $this->update->handle(new UpdateWatchCommand(
                $watch,
                new UpdateWatchOptions([
                    ...$body,
                    'mode' => isset($body['mode'])
                        ? $this->values->mode((string) $body['mode'])
                        : null,
                ]),
            )),
        );
    }
}
