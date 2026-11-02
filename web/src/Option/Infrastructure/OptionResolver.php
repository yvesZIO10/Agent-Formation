<?php

declare(strict_types=1);

namespace Option\Infrastructure;

use Adbar\Dot;
use ArrayIterator;
use Easy\Container\ResolverInterface;
use Option\Application\Commands\ListOptionsCommand;
use Option\Domain\Entities\OptionEntity;
use Override;
use Option\Infrastructure\Security\OptionStorageCodec;
use Option\Infrastructure\Security\OptionStorageException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Throwable;
use Traversable;

class OptionResolver implements ResolverInterface
{
    /** @var Traversable<OptionEntity> */
    private Traversable $options;
    private bool $isRetrieved = false;
    private Dot $map;

    public function __construct(
        private Dispatcher $dispatcher,
        private OptionStorageCodec $storageCodec,
        private string $prefix = 'option.'
    ) {
        $this->map = new Dot();
    }

    /**
     * @throws NoHandlerFoundException
     */
    #[Override]
    public function canResolve(string $id): bool
    {
        if (!str_starts_with($id, $this->prefix)) {
            return false;
        }

        $this->retrieveOptions();
        return $this->map->has($id);
    }

    /** @throws NoHandlerFoundException */
    #[Override]
    public function resolve(string $id): mixed
    {
        if (!str_starts_with($id, $this->prefix)) {
            return null;
        }

        $this->retrieveOptions();
        $value = $this->map->get($id, null);

        if (is_null($value)) {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return $value;
        }

        // Check if input can be converted to integer
        if (filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }

        // Check if input can be converted to float
        if (filter_var($value, FILTER_VALIDATE_FLOAT) !== false) {
            return (float) $value;
        }

        // Check if input can be converted to boolean
        if (strtolower($value) === "true" || strtolower($value) === "false") {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        // Return original input if no conversion is possible
        return $value;
    }

    /**
     * @return array<string,string|array>
     * @throws NoHandlerFoundException
     */
    public function getOptionMap(): array
    {
        $this->retrieveOptions();
        return $this->map->all();
    }

    /**
     * @return Traversable<OptionEntity>
     * @throws NoHandlerFoundException
     */
    public function getOptions(): Traversable
    {
        $this->retrieveOptions();
        return $this->options;
    }

    /**
     * Performs a fresh, uncached and fail-closed authentication pass over all
     * persisted option values. Production boot uses this path so repository,
     * iteration and cryptographic failures can never be mistaken for an empty
     * installation.
     */
    public function verifyStorage(): void
    {
        $options = $this->dispatcher->dispatch(new ListOptionsCommand());
        if (!$options instanceof Traversable) {
            throw new OptionStorageException(
                'The option storage result is invalid.',
            );
        }

        $map = new Dot();

        foreach ($options as $option) {
            if (!$option instanceof OptionEntity) {
                throw new OptionStorageException(
                    'The option storage record is invalid.',
                );
            }
            $plainValue = $this->storageCodec->decode(
                $option->getKey(),
                $option->getValue(),
            )->value;
            $value = json_decode((string) $plainValue, true);

            $map->set(
                $this->prefix . $option->getKey()->value,
                is_array($value) ? $value : $plainValue
            );
        }

        // This pass already read and decrypted every option; throwing the
        // result away made the next resolver call repeat the whole query and
        // decryption, on every production request. Publishing happens only
        // here, once the loop has completed, so a partial or failed pass still
        // leaves the resolver untouched and the boot still fails closed.
        $this->options = $options;
        $this->map = $map;
        $this->isRetrieved = true;
    }

    /**
     * @throws NoHandlerFoundException
     */
    private function retrieveOptions(): void
    {
        if ($this->isRetrieved) {
            return;
        }

        try {
            $cmd = new ListOptionsCommand();
            $options = $this->dispatcher->dispatch($cmd);
            if (!$options instanceof Traversable) {
                throw new OptionStorageException(
                    'The option storage result is invalid.',
                );
            }
            $this->options = $options;

            foreach ($this->options as $option) {
                if (!$option instanceof OptionEntity) {
                    throw new OptionStorageException(
                        'The option storage record is invalid.',
                    );
                }
                $plainValue = $this->storageCodec->decode(
                    $option->getKey(),
                    $option->getValue(),
                )->value;
                $value = json_decode((string) $plainValue, true);

                $this->map->set(
                    $this->prefix . $option->getKey()->value,
                    is_array($value) ? $value : $plainValue
                );
            }
        } catch (OptionStorageException $exception) {
            throw $exception;
        } catch (Throwable $th) {
            // Option repository is not resolvable. Probably Database is not
            // configured yet.
            $this->isRetrieved = true;
            $this->options = new ArrayIterator([]);
            return;
        }


        $this->isRetrieved = true;
    }
}
