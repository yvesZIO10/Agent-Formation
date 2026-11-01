<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

enum ByokProvider: string
{
    case OpenAI = 'openai';
    case Anthropic = 'anthropic';
}
