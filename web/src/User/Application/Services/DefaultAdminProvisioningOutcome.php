<?php

declare(strict_types=1);

namespace User\Application\Services;

enum DefaultAdminProvisioningOutcome: string
{
    /** ADMIN_EMAIL is empty: nothing to provision. */
    case SKIPPED = 'skipped';

    /** The account already exists and was left untouched. */
    case ALREADY_EXISTS = 'already_exists';

    /** A new administrator account was created. */
    case CREATED = 'created';
}
