<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Content\ContactRepository;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Throwable;

/**
 * The contact form of the public site (/contact): a company tells what it needs, the message goes by e-mail to the
 * contact address of Settings › General (ADMIN_EMAIL if it is empty), with the visitor as the address to answer.
 * Nothing is kept. Open to every visitor: 5 messages an hour from one connection; a robot that fills the hidden
 * « website » field is answered as if it had been sent.
 */
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/api/contact', method: RequestMethod::POST)]
class ContactRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public const PER_HOUR = 5;

    /** The topics the form offers, as the e-mail names them. */
    private const TOPICS = ['demo' => 'Une démo', 'quote' => 'Un devis', 'pilot' => 'Le programme pilote', 'other' => 'Autre chose'];

    public function __construct(
        private EmailService $email,
        private PersistentRateLimiter $limiter,
        #[Inject('option.site.contact_email')]
        private mixed $contactEmail = null,
        private ?ContactRepository $contacts = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $field = static fn (string $key, int $max): string => mb_substr(trim((string) (is_scalar($body[$key] ?? null) ? $body[$key] : '')), 0, $max);

        if ($field('website', 200) !== '') {
            return new EmptyResponse();
        }

        $ip = $request->getAttribute(ClientIpMiddleware::class);
        if (!$this->limiter->consume('contact', is_string($ip) && $ip !== '' ? $ip : 'unknown', self::PER_HOUR, 3600)->allowed) {
            throw new HttpException(message: 'Too many messages from this connection: try again in an hour.', statusCode: StatusCode::TOO_MANY_REQUESTS, errorCode: 'too_many_messages');
        }

        $name = $field('name', 120);
        $from = $field('email', 190);
        if ($name === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(message: 'A name and a valid e-mail address are needed.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_contact');
        }

        $company = $field('company', 160);
        $topicKey = $field('topic', 20);
        $topic = self::TOPICS[$topicKey] ?? self::TOPICS['other'];
        $phone = $field('phone', 40);
        $team = $field('team', 40);
        $software = $field('software', 160);
        $message = $field('message', 3000);

        $savedId = $this->contacts?->create([
            'topic' => array_key_exists($topicKey, self::TOPICS) ? $topicKey : 'other',
            'name' => $name,
            'company' => $company,
            'email' => $from,
            'phone' => $phone,
            'team' => $team,
            'software' => $software,
            'message' => $message,
        ]);

        $to = trim((string) ($this->contactEmail ?: env('ADMIN_EMAIL')));
        if ($to === '' && $savedId === null) {
            throw new HttpException(message: 'The contact form is not set up yet.', statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'contact_unavailable');
        }

        if ($to !== '') {
            $lines = [
                'Sujet : ' . $topic,
                'Nom : ' . $name,
                'Entreprise : ' . ($company ?: '—'),
                'E-mail : ' . $from,
                'Téléphone : ' . ($phone ?: '—'),
                "Taille de l'équipe : " . ($team ?: '—'),
                'Logiciel à former : ' . ($software ?: '—'),
                '',
                $message ?: '(pas de message)',
            ];

            try {
                $this->email->sendTextOrFail([$to], 'Contact du site · ' . $topic . ' · ' . $name . ($company ? ' (' . $company . ')' : ''), implode("\n", $lines), $from);
                if ($savedId !== null) {
                    $this->contacts?->markDelivered($savedId);
                }
            } catch (Throwable) {
                if ($savedId === null) {
                    throw new HttpException(message: 'The message could not be sent: try again in a moment.', statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'contact_not_sent');
                }
            }
        }

        return new EmptyResponse();
    }
}
