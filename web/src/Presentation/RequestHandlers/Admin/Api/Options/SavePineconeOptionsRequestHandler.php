<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Option\Application\Commands\SaveOptionCommand;
use Option\Application\OptionSubmissionSecretPreserver;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use RuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointSourceState;
use Workspace\Infrastructure\Security\KeyEncryptionKeyProviderInterface;

/**
 * Stores the two Pinecone secrets through Avatawork's encrypted option store.
 * This deliberately does not test a key remotely: saving a configuration must
 * remain reliable even while the external service is unavailable.
 */
#[Route(path: '/pinecone', method: RequestMethod::POST)]
final class SavePineconeOptionsRequestHandler extends OptionsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private OptionSubmissionSecretPreserver $secretPreserver,
        private KeyEncryptionKeyProviderInterface $keyProvider,
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private SharePointSourceScopeRepositoryInterface $sources,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @throws ValidationException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = $this->validateRequest($request);
        try {
            $this->keyProvider->assertReady();
        } catch (RuntimeException $exception) {
            throw new UnprocessableEntityException(
                'Secure storage is not ready. Contact the platform administrator.',
                'pinecone.api_key',
                $exception,
            );
        }
        $this->dispatcher->dispatch(new SaveOptionCommand(
            'pinecone',
            json_encode($payload['pinecone'], JSON_THROW_ON_ERROR),
        ));
        // A replacement key is allowed one fresh verification attempt. This
        // clears only the bounded failure/circuit state; it never enables a
        // disabled workspace or changes its security approval.
        foreach ($this->connections->listAll() as $connection) {
            $connection->requestVerification();
            if (!$connection->isEnabled()) {
                continue;
            }
            foreach ($this->sources->listForWorkspace($connection->getWorkspace()->getId()) as $source) {
                if (
                    in_array($source->getState(), [SharePointSourceState::ACTION_REQUIRED, SharePointSourceState::INTERRUPTED], true)
                    && in_array($source->getErrorCode(), [
                        'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED',
                        'SOURCE_SYNC_INTERRUPTED',
                        'AUTOMATIC_PROCESSING_UNAVAILABLE',
                    ], true)
                ) {
                    // Re-scan the selected scope. Existing jobs are idempotent;
                    // failed managed copies are requeued gradually under quota.
                    $source->resume();
                }
            }
        }
        $this->em->flush();

        return new EmptyResponse();
    }

    /**
     * @return array{pinecone:array{api_key:string,reference_key:string}}
     * @throws ValidationException
     */
    private function validateRequest(ServerRequestInterface $request): array
    {
        $submitted = json_decode(json_encode($request->getParsedBody()), true);
        if (!is_array($submitted)) {
            throw new UnprocessableEntityException('Invalid Pinecone configuration.', 'pinecone');
        }

        try {
            $payload = $this->secretPreserver->preserve($submitted);
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityException(
                'Invalid Pinecone secret update request.',
                previous: $exception,
            );
        }

        $this->validator->validate($payload, [
            'pinecone.api_key' => 'required|string',
        ]);

        $pinecone = is_array($payload['pinecone'] ?? null) ? $payload['pinecone'] : [];
        $apiKey = trim((string) ($pinecone['api_key'] ?? ''));
        if ($apiKey === '' || strlen($apiKey) < 20 || preg_match('/[\r\n]/', $apiKey) === 1) {
            throw new UnprocessableEntityException('Invalid Pinecone API key.', 'pinecone.api_key');
        }

        $referenceKey = trim((string) ($pinecone['reference_key'] ?? ''));
        if ($referenceKey === '') {
            $referenceKey = bin2hex(random_bytes(32));
        }
        if (strlen($referenceKey) < 32 || preg_match('/[\r\n]/', $referenceKey) === 1) {
            throw new UnprocessableEntityException(
                'Invalid internal protection key.',
                'pinecone.reference_key',
            );
        }

        return ['pinecone' => [
            'api_key' => $apiKey,
            'reference_key' => $referenceKey,
        ]];
    }
}
