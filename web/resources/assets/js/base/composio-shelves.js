'use strict';

import { p__ } from './translate.js';

/**
 * The shelves of the catalogue, like an app store's. Composio publishes no
 * usable list of categories (its own endpoint repeats one per toolkit), so
 * these are the ids checked against the live service on 25/09, each with
 * something in it. An empty id is the whole catalogue, most used first.
 */
export const SHELVES = [
    ['', () => p__('composio', 'Most used')],
    ['email', () => p__('composio', 'Email')],
    ['productivity', () => p__('composio', 'Productivity')],
    ['project-management', () => p__('composio', 'Project management')],
    ['documents', () => p__('composio', 'Documents')],
    ['crm', () => p__('composio', 'CRM')],
    ['communication', () => p__('composio', 'Communication')],
    ['scheduling-&-booking', () => p__('composio', 'Calendar and booking')],
    ['file-management-&-storage', () => p__('composio', 'Files and storage')],
    ['marketing', () => p__('composio', 'Marketing')],
    ['ecommerce', () => p__('composio', 'E-commerce')],
    ['payment-processing', () => p__('composio', 'Payments')],
    ['accounting', () => p__('composio', 'Accounting')],
    ['customer-support', () => p__('composio', 'Customer support')],
    ['human-resources', () => p__('composio', 'Human resources')],
    ['analytics', () => p__('composio', 'Data and analytics')],
    ['artificial-intelligence', () => p__('composio', 'Artificial intelligence')],
    ['video-&-audio', () => p__('composio', 'Video and audio')],
    ['forms-&-surveys', () => p__('composio', 'Forms and surveys')],
    ['education', () => p__('composio', 'Education')],
    ['developer-tools', () => p__('composio', 'Developer tools')],
];

/** How many rows a shelf shows before « See more », two per line. */
export const SHELF_SIZE = 6;

/** The shelf a stored category belongs to: « file management & storage » is file-management-&-storage. */
export function shelfId(category) {
    return String(category || '').trim().toLowerCase().replace(/\s+/g, '-');
}
