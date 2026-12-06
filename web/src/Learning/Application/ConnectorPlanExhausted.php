<?php

declare(strict_types=1);

namespace Learning\Application;

use RuntimeException;

/** A call to a connected app that the plan of the one who pays no longer covers: refused before it leaves (05/12). */
final class ConnectorPlanExhausted extends RuntimeException
{
}
