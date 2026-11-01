<?php

declare(strict_types=1);

namespace User\Application\Privacy;

enum PrivacyErasureStatus: string
{
    case BLOCKED = 'blocked_governance';
    case HELD = 'legal_hold';
    case QUEUED = 'queued';
    case PROCESSING = 'processing';
    case FAILED = 'failed_retriable';
    case COMPLETED = 'completed';
}
