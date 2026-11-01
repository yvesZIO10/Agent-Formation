// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import Alpine from 'alpinejs';
import { normalizeTimePickerValue } from '../../resources/assets/js/base/time-picker.js';
import '../../resources/assets/js/base/timepicker-element.js';

// The send time is the app's clock picker (01/10): the browser's own list did
// not look like the app, so it is built as V5's calendar is, a .input and a .menu.
describe('send time field', () => {
  it('normalizes persisted values', () => {
    expect(normalizeTimePickerValue('25:90')).toBe('23:59');
    expect(normalizeTimePickerValue('8:5')).toBe('08:05');
    expect(normalizeTimePickerValue('', '08:00')).toBe('08:00');
  });

  it('is the app clock picker, not the browser one', () => {
    const snippet = readFileSync('resources/views/snippets/time-picker.twig', 'utf8');

    expect(snippet).toContain('<x-timepicker');
    expect(snippet).not.toContain('type="time"');
  });

  it('picks an hour then a minute from its menu, and a form posts them', async () => {
    document.body.innerHTML = '<form><label for="at">Time</label><x-timepicker id="at" name="at" value="9:5"></x-timepicker></form>';
    window.Alpine = Alpine;
    Alpine.start();
    await Alpine.nextTick();

    const picker = document.querySelector('x-timepicker');
    const field = picker.querySelector('input[readonly]');
    const changes = [];
    picker.addEventListener('change', () => changes.push(picker.getValue()));
    expect([field.id, field.value]).toEqual(['at', '09:05']);

    field.click();
    await Alpine.nextTick();
    const menu = document.querySelector('[data-timepicker-menu]');
    expect(menu.hasAttribute('data-open')).toBe(true);

    const [hours, minutes] = menu.querySelectorAll('ul');
    const option = (list, text) => [...list.querySelectorAll('button')].find((button) => button.textContent.trim() === text);
    option(hours, '14').click();
    option(minutes, '30').click();
    await Alpine.nextTick();

    expect(changes).toEqual(['14:05', '14:30']);
    expect(menu.hasAttribute('data-open')).toBe(false);
    expect(new FormData(document.querySelector('form')).get('at')).toBe('14:30');

    // Alpine tidies up while the page still exists.
    document.body.innerHTML = '';
    await Alpine.nextTick();
  });
});
