'use strict';

/**
 * The variables an output template asks for, offered as fields to drop into
 * the prompt — the merge tags of an email tool. Shared by the create and edit
 * pages, whose components mix in `promptVariables`.
 *
 * A variable is what the prompt must ask for so the export can fill the file:
 * a plain field, or a table when the file repeats a row. The fields every
 * export fills on its own (title, content, date…) are left out.
 */

/** Turns `client_name` into "Client name", for a label the user can edit. */
function labelOf(name) {
    const words = String(name).replace(/_+/g, ' ').trim();
    return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * @param {Array<{inventory?: object}>} templates
 * @param {string[]} systemFields
 * @return {{name: string, columns: string[]|null}[]}
 */
export function variablesOf(templates, systemFields = []) {
    const found = new Map();

    const field = (name) => {
        if (!systemFields.includes(name) && !found.has(name)) {
            found.set(name, { name, columns: null });
        }
    };

    const table = (name, columns = []) => {
        const known = found.get(name)?.columns || [];
        found.set(name, { name, columns: [...new Set([...known, ...columns])] });
    };

    for (const template of templates || []) {
        const inventory = template?.inventory;

        if (!inventory) {
            continue;
        }

        (inventory.fields || []).forEach(field);

        Object.entries(inventory.collections || {})
            .forEach(([name, columns]) => table(name, columns || []));

        // A repeated section is fed by a table; a conditional one by a field.
        (inventory.blocks || []).forEach((block) => block.directive === 'each'
            ? table(block.name)
            : field(block.name));
    }

    return [...found.values()];
}

/** The PromptKit field that asks for a variable. */
export function placeholderFor(variable) {
    if (variable.columns) {
        const columns = variable.columns
            .map((column) => `${column}=${labelOf(column)}`)
            .join(';');

        return `{ ${variable.name} | type:table | label:${labelOf(variable.name)}`
            + (columns ? ` | columns:${columns}` : '')
            + ' }';
    }

    return `{ ${variable.name} | label:${labelOf(variable.name)} }`;
}

/** The field names a prompt already asks for, in either accolade style. */
export function namesIn(prompt) {
    return new Set(
        [...String(prompt || '').matchAll(/\{\{?\s*([A-Za-z_]\w*)/g)].map((m) => m[1])
    );
}

export const promptVariables = {
    /**
     * Inserts the variable where the cursor is. Goes through the textarea and
     * an input event rather than the model, so it works whatever the page
     * binds the prompt to.
     */
    insertVariable(variable) {
        const field = this.$refs.template;

        if (!field) {
            return;
        }

        const start = field.selectionStart ?? field.value.length;
        const end = field.selectionEnd ?? start;
        const before = field.value.slice(0, start);
        const space = before && !/\s$/.test(before) ? ' ' : '';
        const text = space + placeholderFor(variable);

        field.value = before + text + field.value.slice(end);
        field.dispatchEvent(new Event('input', { bubbles: true }));

        const caret = before.length + text.length;
        field.focus();
        field.setSelectionRange(caret, caret);
    },

    isVariableUsed(variable, prompt) {
        return namesIn(prompt).has(variable.name);
    },

    /** What the AI assistant is told the prompt must ask for. */
    variablesContext() {
        return { template_variables: this.templateVariables };
    },
};
