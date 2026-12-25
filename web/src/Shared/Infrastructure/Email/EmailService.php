<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Email;

use Easy\Container\Attributes\Inject;
use Option\Infrastructure\OptionResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Twig\Environment;
use Shared\Infrastructure\Email\Attachment;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;
use Twig\Loader\FilesystemLoader;

class EmailService
{
    /** Attempts to hand an e-mail to the transport before giving up (C2-37). */
    public const DELIVERY_ATTEMPTS = 3;

    public function __construct(
        private TransportInterface $transport,
        private FilesystemLoader $loader,
        private Environment $twig,
        private OptionResolver $optionResolver,
        #[Inject('config.dirs.root')]
        private string $rootDir,
        private ?LoggerInterface $logger = null,
        #[Inject('option.mail.from.address')]
        private ?string $fromAddress = null,
        #[Inject('option.mail.from.name')]
        private ?string $fromName = null,
        private ?LocaleTranslator $locales = null,
    ) {
    }

    public function sendTemplate(
        string|array $recipients,
        ?string $template = null,
        ?array $data = null,
        ?array $attachments = null
    ): void {
        try {
            $this->sendTemplateOrFail(
                $recipients,
                $template,
                $data,
                $attachments
            );
        } catch (Throwable) {
            // Already reported as a critical alert by sendTemplateOrFail(): a
            // best-effort message never fails the action that triggered it.
        }
    }

    /**
     * Sends a template while preserving transport failures for durable jobs.
     * Existing request/response callers should keep using sendTemplate().
     * A transport failure is retried, then reported (C2-37).
     *
     * @throws EmailDeliveryException
     */
    public function sendTemplateOrFail(
        string|array $recipients,
        ?string $template = null,
        ?array $data = null,
        ?array $attachments = null,
        ?string $messageId = null,
    ): void {
        if (is_null($data)) {
            $data = [];
        }

        // The recipient's language, when the caller knows it.
        $locale = is_string($data['locale'] ?? null) ? $data['locale'] : null;
        $data = array_merge(
            $data,
            $this->optionResolver->getOptionMap()
        );

        if (is_null($attachments)) {
            $attachments = [];
        }

        if (
            isset($data['locale'])
            && is_dir($this->rootDir . '/resources/emails/' . $data['locale'])
        ) {
            // Prepend the locale directory to the loader
            $this->loader->prependPath($this->rootDir . '/resources/emails/' . $data['locale'], "emails");
        }

        try {
            $email = $this->createEmail();
            $email->to(
                ...(is_array($recipients) ? $recipients : [$recipients])
            );
            if ($messageId !== null) {
                $email->getHeaders()->addIdHeader('Message-ID', $messageId);
            }

            if ($template) {
                // Render the template to get both subject and content
                $wrapper = $this->twig->load($template);
                $render = static fn (): array => [
                    // Twig escapes for a page, a subject is plain text: « l'agent », not « l&#039;agent ».
                    html_entity_decode(trim($wrapper->renderBlock('subject', $data)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    $wrapper->render($data),
                ];
                [$subject, $content] = $this->locales
                    ? $this->locales->within($locale, $render)
                    : $render();
                $email
                    ->subject($subject)
                    ->html($content);
            }

            /** @var Attachment $attachment */
            foreach ($attachments as $attachment) {
                $email->attach(
                    $attachment->content,
                    $attachment->name,
                    $attachment->contentType
                );
            }
        } catch (Throwable $error) {
            // A template or address error does not improve by retrying.
            $this->alert($template, 1, $error);
            throw new EmailDeliveryException($template, 1, $error);
        }

        $this->deliver($email, $template);
    }

    /**
     * Hands the message to the transport. A transport failure is retried; the
     * last one is never silent: it is logged as a critical
     * email_delivery_failed alert, then rethrown for the callers whose outcome
     * depends on it (audit C2-37).
     *
     * @throws EmailDeliveryException
     */
    private function deliver(Email $email, ?string $template): void
    {
        // The default transport accepts everything and delivers nothing.
        if ($this->transport instanceof NullTransport) {
            $error = new TransportException('No mail transport is configured.');
            $this->alert($template, 0, $error, count($email->getTo()));
            throw new EmailDeliveryException($template, 0, $error);
        }

        for ($attempt = 1; $attempt <= self::DELIVERY_ATTEMPTS; $attempt++) {
            try {
                $this->transport->send($email);
                return;
            } catch (TransportExceptionInterface $error) {
                if ($attempt === self::DELIVERY_ATTEMPTS) {
                    $this->alert($template, $attempt, $error, count($email->getTo()));
                    throw new EmailDeliveryException($template, $attempt, $error);
                }

                $this->logger?->warning('E-mail transport failed, retrying.', [
                    'event' => 'email_delivery_retry',
                    'template' => $template,
                    'attempt' => $attempt,
                    'exception' => $error,
                ]);
                $this->pauseBeforeRetry($attempt);
            } catch (Throwable $error) {
                $this->alert($template, $attempt, $error, count($email->getTo()));
                throw new EmailDeliveryException($template, $attempt, $error);
            }
        }
    }

    /** The alert the operators watch for: no address, no content. */
    private function alert(?string $template, int $attempts, Throwable $error, int $recipients = 0): void
    {
        $this->logger?->critical('E-mail delivery failed.', [
            'event' => 'email_delivery_failed',
            'template' => $template,
            'attempts' => $attempts,
            'recipients' => $recipients,
            'exception' => $error,
        ]);
    }

    protected function pauseBeforeRetry(int $attempt): void
    {
        usleep(250_000 * $attempt);
    }

    /** A plain-text message, for operations alerts and the contact form, that must not depend on a template. */
    public function sendTextOrFail(array $recipients, string $subject, string $text, ?string $replyTo = null): void
    {
        if ($this->transport instanceof NullTransport) {
            throw new TransportException('No mail transport is configured.');
        }
        $email = $this->createEmail()->to(...$recipients)->subject($subject)->text($text);
        if ($replyTo !== null) {
            $email->replyTo($replyTo);
        }
        $this->transport->send($email);
    }

    private function createEmail(): Email
    {
        $email = new Email();

        $from = $this->fromAddress ?: env('MAIL_FROM_ADDRESS');
        if ($from) {
            $email->from(new Address(
                $from,
                $this->fromName ?: ''
            ));
        }

        return $email;
    }
}
