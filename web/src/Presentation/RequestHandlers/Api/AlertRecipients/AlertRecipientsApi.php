<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\AlertRecipients;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

/** Who else a routine's or a watch's alerts go to (trou n°9). */
#[Path('/alert-recipients')]
abstract class AlertRecipientsApi extends Api
{
}
