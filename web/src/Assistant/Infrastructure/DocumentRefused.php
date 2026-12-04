<?php

declare(strict_types=1);

namespace Assistant\Infrastructure;

use RuntimeException;

/** A document that cannot be taken over faithfully: `reason` is the code the screen reads, the message is for people. */
final class DocumentRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function scanned(): self
    {
        return new self('sop_import_scanned', "Ce document est un scan : son texte ne peut pas être repris fidèlement. Importez le fichier d'origine (PDF exporté ou Word).");
    }

    public static function protected(): self
    {
        return new self('sop_import_protected', 'Ce PDF est protégé par un mot de passe. Retirez la protection, puis importez-le de nouveau.');
    }

    public static function tooLarge(): self
    {
        return new self('sop_import_too_large', 'Ce fichier dépasse 25 Mo. Allégez-le, ou importez-le en plusieurs parties.');
    }

    public static function tooLong(): self
    {
        return new self('sop_import_too_long', 'Ce document est trop long pour un seul SOP. Importez-le en plusieurs parties.');
    }

    public static function format(): self
    {
        return new self('sop_import_format', "Ce format n'est pas pris en charge. Enregistrez le document en Word (.docx) ou en PDF, puis importez-le.");
    }

    public static function unreadable(): self
    {
        return new self('sop_import_unreadable', "Ce fichier n'a pas pu être lu : il est vide ou abîmé.");
    }
}
