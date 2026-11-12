<?php

declare(strict_types=1);

namespace Learning\Application;

use RuntimeException;

/** A file the company has no room for: its storage is full. */
final class CourseFileRefused extends RuntimeException
{
}
