<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Content\ContactRepository;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Email\EmailService;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * Super-admin Contact inbox API (`/admin/api/contacts/*`):
 * lists, filters, annotates, replies to (via Resend/SMTP), and archives public `/contact` messages.
 */
#[Route(path: '/contacts', method: RequestMethod::GET)]
#[Route(path: '/contacts/counts', method: RequestMethod::GET)]
#[Route(path: '/contacts/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/contacts/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/contacts/[uuid:id]', method: RequestMethod::DELETE)]
#[Route(path: '/contacts/[uuid:id]/reply', method: RequestMethod::POST)]
class ContactsApi extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private ContactRepository $contacts,
        private EmailService $email,
        private SecurityAuditTrail $audit,
        #[Inject('option.site.contact_email')]
        private mixed $contactEmail = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $id = $request->getAttribute('id');
        /** @var UserEntity $admin */
        $admin = $request->getAttribute(UserEntity::class);

        if ($method === RequestMethod::GET->value && str_ends_with($path, '/contacts/counts')) {
            return new JsonResponse(['counts' => $this->contacts->counts()], headers: ['Cache-Control' => 'no-store']);
        }

        if ($id === null && $method === RequestMethod::GET->value) {
            $q = $request->getQueryParams();
            $result = $this->contacts->list(
                is_string($q['status'] ?? null) && $q['status'] !== '' && $q['status'] !== 'all' ? $q['status'] : null,
                is_string($q['topic'] ?? null) && $q['topic'] !== '' && $q['topic'] !== 'all' ? $q['topic'] : null,
                is_string($q['q'] ?? null) ? $q['q'] : null,
            );

            return new JsonResponse($result, headers: ['Cache-Control' => 'no-store']);
        }

        $contactId = (string) $id;

        if ($method === RequestMethod::GET->value) {
            $contact = $this->contacts->findById($contactId);
            if ($contact === null) {
                throw new NotFoundException();
            }

            return new JsonResponse(['data' => $contact], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::PATCH->value) {
            $body = (array) $request->getParsedBody();
            $updated = $this->contacts->update($contactId, $body);
            if ($updated === null) {
                throw new NotFoundException();
            }
            $this->audit->recordBestEffort('contact.updated', 'success', 'admin', (string) $admin->getId(), 'contact_message', $contactId);

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/reply')) {
            $contact = $this->contacts->findById($contactId);
            if ($contact === null) {
                throw new NotFoundException();
            }
            $body = (array) $request->getParsedBody();
            $subject = mb_substr(trim((string) ($body['subject'] ?? '')), 0, 240);
            $message = mb_substr(trim((string) ($body['body'] ?? '')), 0, 20000);
            if ($subject === '' || $message === '') {
                throw new HttpException(message: 'L’objet et le message de réponse sont requis.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_contact_reply');
            }
            $replyTo = trim((string) ($this->contactEmail ?: env('ADMIN_EMAIL')));
            try {
                $this->email->sendTextOrFail([$contact['email']], $subject, $message, $replyTo !== '' ? $replyTo : null);
            } catch (Throwable) {
                throw new HttpException(
                    message: 'L’e-mail de réponse n’a pas pu être envoyé. Vérifiez Paramètres → E-mail / SMTP et votre domaine vérifié sur Resend.',
                    statusCode: StatusCode::SERVICE_UNAVAILABLE,
                    errorCode: 'contact_reply_failed',
                );
            }
            $updated = $this->contacts->recordReply($contactId, $subject, $message);
            $this->audit->recordBestEffort('contact.replied', 'success', 'admin', (string) $admin->getId(), 'contact_message', $contactId);

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::DELETE->value) {
            if (!$this->contacts->delete($contactId)) {
                throw new NotFoundException();
            }
            $this->audit->recordBestEffort('contact.deleted', 'success', 'admin', (string) $admin->getId(), 'contact_message', $contactId);

            return new JsonResponse(['ok' => true], headers: ['Cache-Control' => 'no-store']);
        }

        throw new NotFoundException();
    }
}
