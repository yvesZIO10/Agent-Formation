<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use User\Application\Privacy\ExternalPrivacyErasureAdapterInterface;

/**
 * The videos of the companies a person owns, when that person is erased: the
 * bucket keeps nothing of them. Run before the rows go, which are what says
 * which companies they were.
 */
final class MediaPrivacyEraser implements ExternalPrivacyErasureAdapterInterface
{
    public const LOOKUP_KEY = 'media';

    public function __construct(
        private MediaStore $store,
        private EntityManagerInterface $em,
    ) {
    }

    public function systemKey(): string
    {
        return self::LOOKUP_KEY;
    }

    public function isReady(): bool
    {
        return $this->store->isConfigured();
    }

    public function erase(string $subjectReference): void
    {
        /** @var Connection $db */
        $db = $this->em->getConnection();
        $workspaces = $db->fetchFirstColumn(
            'SELECT id FROM workspace WHERE owner_id = ?',
            [Uuid::fromString($subjectReference)->getBytes()],
            [ParameterType::BINARY],
        );
        foreach ($workspaces as $bytes) {
            $this->store->deletePrefix('media/' . Uuid::fromBytes((string) $bytes)->toString() . '/');
        }
    }
}
