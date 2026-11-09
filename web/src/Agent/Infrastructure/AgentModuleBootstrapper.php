<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Override;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use User\Application\Privacy\ExternalPrivacyErasureAdapterInterface;

/** The erasure of a company's videos joins the other systems a person is erased from. */
class AgentModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(private ServiceCollectionInterface $services)
    {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->services->add(MediaPrivacyEraser::LOOKUP_KEY, MediaPrivacyEraser::class, ExternalPrivacyErasureAdapterInterface::class);
    }
}
