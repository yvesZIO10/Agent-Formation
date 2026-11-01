<?php

declare(strict_types=1);

namespace Tests\Support;

use Override;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/** Keeps what is sent, or fails on demand like an unreachable server. */
final class RecordingTransport extends AbstractTransport
{
    /** @var list<SentMessage> */
    public array $sent = [];

    public bool $failing = false;

    #[Override]
    protected function doSend(SentMessage $message): void
    {
        if ($this->failing) {
            throw new TransportException('Connection refused.');
        }

        $this->sent[] = $message;
    }

    #[Override]
    public function __toString(): string
    {
        return 'recording://';
    }
}
