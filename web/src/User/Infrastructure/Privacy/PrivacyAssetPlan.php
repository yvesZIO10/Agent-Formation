<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

final readonly class PrivacyAssetPlan
{
    /**
     * @param list<array{id:string,storage:string,object_key:string}> $files
     * @param list<string> $embeddings
     */
    public function __construct(
        public array $files,
        public array $embeddings,
        public int $sharedFilesRetained,
    ) {
    }
}
