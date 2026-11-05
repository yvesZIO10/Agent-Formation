<?php

declare(strict_types=1);

namespace Presentation\Validation;

use Presentation\Validation\Rules\UncommonPassword;
use Psr\Http\Message\ServerRequestInterface;
use Somnambulist\Components\Validation\Factory;

class Validator
{
    /**
     * @param Factory $factory
     * @return void
     */
    public function __construct(
        private Factory $factory
    ) {
        // The shared password policy, usable as `uncommon_password` in any rule (C2-03).
        $this->factory->addRule('uncommon_password', new UncommonPassword());
    }

    /**
     * @param ServerRequestInterface $req
     * @param array $rules
     * @return void
     * @throws ValidationException
     */
    public function validateRequest(
        ServerRequestInterface $req,
        array $rules
    ): void {
        $parsedBody = $req->getParsedBody();
        $inputs = match (true) {
            is_array($parsedBody) => $parsedBody,
            is_object($parsedBody) => json_decode(
                json_encode($parsedBody),
                true
            ) ?: [],
            default => [],
        };

        $inputs += $_FILES;
        $this->validate($inputs, $rules);
    }

    /**
     * @param array $inputs
     * @param array $rules
     * @return void
     * @throws ValidationException
     */
    public function validate(array $inputs, array $rules): void
    {
        $validation = $this->factory->validate($inputs, $rules);

        if ($validation->fails()) {
            ;
            $messages = $validation->errors()->firstOfAll();

            foreach ($messages as $field => $message) {
                // A rule on `list.*` reports its items under the list: the first item names the field.
                while (is_array($message)) {
                    $item = array_key_first($message);
                    $field .= ".$item";
                    $message = $message[$item];
                }

                // Throw exception for the first error
                throw new ValidationException($message, (string) $field);
            }
        }
    }
}
