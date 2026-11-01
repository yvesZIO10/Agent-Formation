<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

/**
 * Why a template file could not be read.
 *
 * Each case is something the person who uploaded the file can act on, which is
 * the only reason to tell them apart: "unreadable" leaves them guessing, "this
 * is an .xls, save it as .xlsx" does not.
 */
enum UnreadableOutputTemplateReason: string
{
    case EMPTY_FILE = 'empty_file';

    /** .doc, .xls, .ppt — the OLE2 container Office used before 2007. */
    case LEGACY_OFFICE_FORMAT = 'legacy_office_format';

    case PASSWORD_PROTECTED = 'password_protected';

    /** A valid Office file, of another kind than its extension claims. */
    case WRONG_OFFICE_FORMAT = 'wrong_office_format';

    /** A PDF, an image, anything that is not an Office document. */
    case NOT_AN_OFFICE_FILE = 'not_an_office_file';

    /** The right kind of file, but damaged. */
    case DAMAGED = 'damaged';

    case UNSUPPORTED_FORMAT = 'unsupported_format';

    /** A block opened and never closed, or closed out of order. */
    case UNBALANCED_BLOCK = 'unbalanced_block';

    /** A block inside another. One level is supported, on purpose. */
    case NESTED_BLOCK = 'nested_block';

    /** The format cannot repeat a region, so it may not contain one. */
    case BLOCKS_NOT_SUPPORTED = 'blocks_not_supported';
}
