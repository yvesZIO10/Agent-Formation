import { __ } from '../base/translate';

/**
 * Requests ready to use, by software: one click writes the request in a new
 * conversation, the creator adapts it before sending.
 *
 * ponytail: a fixed list in the code. A table and a page to edit them when
 * companies want their own templates.
 */
export const templates = () => [
    { software: 'Word', icon: 'FileText', title: __('Mail merge'), prompt: __('Make a tutorial in Word: create a mail merge from an Excel list of customers, with the name and address in the letter.') },
    { software: 'Word', icon: 'FileText', title: __('Table of contents'), prompt: __('Make a tutorial in Word: apply heading styles to a report, then insert an automatic table of contents.') },
    { software: 'Excel', icon: 'Sheet', title: __('Pivot table'), prompt: __('Make a tutorial in Excel: build a pivot table of sales by month and by salesperson from a sales list.') },
    { software: 'Excel', icon: 'Sheet', title: __('Conditional formatting'), prompt: __('Make a tutorial in Excel: highlight in red the invoices overdue by more than 30 days with conditional formatting.') },
    { software: 'PowerPoint', icon: 'Presentation', title: __('Slide master'), prompt: __('Make a tutorial in PowerPoint: put the company logo and colours in the slide master so every slide uses them.') },
    { software: 'Access', icon: 'Database', title: __('Simple query'), prompt: __('Make a tutorial in Access: create a query that lists the customers of one city, sorted by name.') },
    { software: __('A website'), icon: 'Globe', title: __('Enter a supplier invoice'), prompt: __('Make a tutorial on our accounting website: enter a supplier invoice, with its date, amount and VAT, then save it.') },
    { software: __('A website'), icon: 'Globe', title: __('Create a user'), prompt: __('Make a tutorial on our website: create a new user account and give it the right role.') },
];

/**
 * What the product knows how to do, for a new customer.
 *
 * ponytail: descriptions only. Real example videos when the montage (lot 5) makes them.
 */
export const examples = () => [
    { title: __('Onboarding of a new accountant'), text: __('Five short tutorials on the accounting software: sign in, enter an invoice, find a supplier, export the ledger, close the month.') },
    { title: __('A new version of the ERP'), text: __('The agent replays the tutorials on the new version, shows the screens that changed, and records again only those steps.') },
    { title: __('A procedure for the help desk'), text: __('A step-by-step guide with its screenshots, to send to an employee who asks how to reset a password.') },
];
