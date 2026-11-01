'use strict';

import { noop__ } from './translate';

/**
 * Messages the server writes and the browser translates.
 *
 * When an API call fails, `api.js` hands the response's `message` straight to
 * `toast.error()`, which runs it through `__()`. The string never appears as a
 * literal in any JavaScript file, so no scanner can find it — this module
 * lists those messages so `app:locale:extract` picks them up and they end up
 * in the browser catalog like any other.
 *
 * Add a line here whenever the API starts returning a new message that the
 * interface shows as-is. Nothing imports the values: `noop__()` marks the
 * string for extraction and returns it unchanged.
 */
export const serverMessages = [
    noop__('Insufficient credits to perform this operation.'),
    noop__('Usage limit reached for this period.'),
    noop__('Account deletion is not allowed.'),
    // Shown in English to French accounts (r23).
    noop__('The uploaded file is empty.'),
    noop__('This file type is not allowed.'),
    noop__('The uploaded file is too large.'),
    noop__('This page could not be retrieved.'),
    noop__('This page refuses automated access.'),
    noop__('The avatar must be a valid JPEG, PNG or WebP image.'),
    noop__('Custom assistant limit reached for the workspace.'),
    noop__('Only an administrator can publish an assistant to the community.'),
    noop__('Insufficient credits'),
    noop__('Selected model is not available for this workspace.'),
    noop__('This item cannot be shared with the community.'),
    noop__('Temporary items cannot be shared. Save the item first.'),
    noop__('Community sharing is not available for this item.'),
    noop__('Source image does not have an editable output file.'),
    noop__('A selected library image is empty or too large.'),
    noop__('Between one and sixteen library image references are allowed.'),
];
