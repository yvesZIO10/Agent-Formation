<?php

declare(strict_types=1);

namespace Presentation\Validation;

use Presentation\Validation\Rules\UncommonPassword;
use Psr\Http\Message\ServerRequestInterface;
use Somnambulist\Components\Validation\Factory;

class Validator
{
    /** @var array<string,string> Default French validation messages for Somnambulist Validation rules. */
    private const FRENCH_MESSAGES = [
        'required' => 'Le champ :attribute est obligatoire.',
        'required_if' => 'Le champ :attribute est obligatoire.',
        'required_unless' => 'Le champ :attribute est obligatoire.',
        'required_with' => 'Le champ :attribute est obligatoire.',
        'required_without' => 'Le champ :attribute est obligatoire.',
        'in' => 'La valeur du champ :attribute doit faire partie de : :allowed_values.',
        'not_in' => 'La valeur du champ :attribute n’est pas autorisée.',
        'email' => 'Le champ :attribute doit être une adresse e-mail valide.',
        'url' => 'Le champ :attribute doit être une URL valide.',
        'uuid' => 'Le champ :attribute doit être un identifiant UUID valide.',
        'numeric' => 'Le champ :attribute doit être un nombre.',
        'integer' => 'Le champ :attribute doit être un entier.',
        'boolean' => 'Le champ :attribute doit être un booléen.',
        'array' => 'Le champ :attribute doit être une liste.',
        'min' => 'Le champ :attribute doit contenir au moins :min.',
        'max' => 'Le champ :attribute ne doit pas dépasser :max.',
        'between' => 'Le champ :attribute doit être compris entre :min et :max.',
        'date' => 'Le champ :attribute doit être une date valide.',
        'same' => 'Le champ :attribute doit correspondre à :field.',
        'different' => 'Le champ :attribute doit être différent de :field.',
        'regex' => 'Le format du champ :attribute est invalide.',
        'mimes' => 'Le format du fichier :attribute n’est pas accepté.',
        'uploaded_file' => 'Le fichier :attribute n’est pas valide.',
    ];

    /**
     * @param Factory $factory
     * @return void
     */
    public function __construct(
        private Factory $factory
    ) {
        // The shared password policy, usable as `uncommon_password` in any rule (C2-03).
        $this->factory->addRule('uncommon_password', new UncommonPassword());
        foreach (self::FRENCH_MESSAGES as $rule => $msg) {
            $this->factory->messages()->add('en', $rule, $msg);
        }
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
