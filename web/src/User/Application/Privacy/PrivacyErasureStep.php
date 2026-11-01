<?php

declare(strict_types=1);

namespace User\Application\Privacy;

enum PrivacyErasureStep: string
{
    case GOVERNANCE = 'governance';
    case CANCEL_SUBSCRIPTIONS = 'cancel_subscriptions';
    case DELETE_EMBEDDINGS = 'delete_embeddings';
    case DELETE_FILES = 'delete_files';
    case DELETE_PRIVATE_DATA = 'delete_private_data';
    case ANONYMIZE_SHARED_AND_SUBJECT = 'anonymize_shared_and_subject';
    case FINALIZE = 'finalize';

    /** @return list<self> */
    public static function ordered(): array
    {
        return [
            self::GOVERNANCE,
            self::CANCEL_SUBSCRIPTIONS,
            self::DELETE_EMBEDDINGS,
            self::DELETE_FILES,
            self::DELETE_PRIVATE_DATA,
            self::ANONYMIZE_SHARED_AND_SUBJECT,
            self::FINALIZE,
        ];
    }
}
