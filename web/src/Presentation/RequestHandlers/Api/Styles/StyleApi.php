<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Styles;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

/**
 * Les styles du Studio : un preset de type `style`, dont l'invite est un
 * complément de rendu et l'image une vignette. Même modèle de propriété que
 * PromptKit (Avatawork / à moi / partagé avec l'équipe), même contrôle d'accès.
 */
#[Path('/styles')]
abstract class StyleApi extends Api
{
}
