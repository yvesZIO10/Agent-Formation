<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library\Memories;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

/**
 * Endpoints propres aux souvenirs.
 *
 * Ils ne peuvent pas vivre sous LibraryApi : son chemin porte le type en
 * parametre (`/library/[...:type]?`), si bien que `POST /library/memories`
 * tomberait sur le handler de televersement d'images, deja titulaire de
 * `POST /`. Un prefixe litteral leve l'ambiguite sans toucher a l'existant.
 */
#[Path('/library/memories')]
abstract class MemoriesApi extends Api
{
}
