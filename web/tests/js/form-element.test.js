// @vitest-environment jsdom

import { describe, expect, it } from 'vitest';

import { FormElement } from '../../resources/assets/js/base/form-element.js';

customElements.define('x-form', FormElement);

describe('x-form', () => {
    it('enables the submit button on the keystroke that makes the form valid', () => {
        document.body.innerHTML = `
            <x-form><form>
                <input name="name" required>
                <button type="submit">Create</button>
            </form></x-form>`;
        const input = document.querySelector('input');
        const button = document.querySelector('button');
        document.querySelector('x-form').checkSubmitable();
        expect(button.disabled).toBe(true);

        // Enter or a click right after typing must find the button enabled.
        input.value = 'Shoot';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        expect(button.disabled).toBe(false);
    });
});
