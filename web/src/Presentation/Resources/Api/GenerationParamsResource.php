<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use stdClass;

/**
 * A generation's request params, minus anything that is not a setting.
 *
 * Params are free-form -- whatever the user submitted, and on older records
 * whatever the provider's own request body happened to contain. A handful of
 * xAi videos stored the input image there as a base64 data URI, so a single
 * row carried 2.5MB and a list of 25 shipped ten megabytes to the browser on
 * every request.
 *
 * Nothing that large is a setting a person picked, and nothing in the UI can
 * render it, so it is dropped on the way out. New records cannot grow this way
 * -- InputMediaStore::sanitizeParams keeps uploads out of the column, and
 * input media is held as file entities -- but the old rows are still there and
 * are still read.
 *
 * $withhold drops named keys outright. It carries the prompt and the pinned
 * params of a locked template past the point where the generation is shown to
 * somebody other than its owner -- otherwise publishing to the community feed
 * would hand out the very recipe that locking the template withheld.
 */
final class GenerationParamsResource implements JsonSerializable
{
    /** Generous for a setting, far below any inlined payload. */
    private const MAX_VALUE_BYTES = 8192;

    /**
     * @param string[] $withhold keys to omit regardless of size
     */
    public function __construct(
        private ?object $params,
        private array $withhold = []
    ) {}

    #[Override]
    public function jsonSerialize(): stdClass
    {
        $out = new stdClass();

        foreach ((array) ($this->params ?? new stdClass()) as $key => $value) {
            if (in_array($key, $this->withhold, true)) {
                continue;
            }

            $encoded = json_encode($value);

            // `false` means the value cannot be encoded at all -- invalid
            // UTF-8 in a filename, say. Dropping the one key beats failing the
            // whole response.
            if ($encoded === false || strlen($encoded) > self::MAX_VALUE_BYTES) {
                continue;
            }

            $out->{$key} = $value;
        }

        return $out;
    }
}
