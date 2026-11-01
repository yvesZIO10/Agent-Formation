<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Notifications;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

/** The bell of the head bar (e21): the person's own lines, in the current workspace. */
#[Path('/notifications')]
abstract class NotificationsApi extends Api
{
}
