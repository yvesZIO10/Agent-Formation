'use strict';

import Alpine from 'alpinejs';
import { pickerAttribute, placeFloatingMenu } from './datepicker-utils';
import { normalizeTimePickerValue } from './time-picker.js';
import { p__ } from './translate.js';

const HOURS = Array.from({ length: 24 }, (_, hour) => String(hour).padStart(2, '0'));
const MINUTES = Array.from({ length: 60 }, (_, minute) => String(minute).padStart(2, '0'));

/**
 * The app's clock picker (01/10): V5 has none, and the browser's own list did
 * not look like the app. Built as V5's <x-datepicker> is: the same read-only
 * .input, and a .menu of hours and minutes with the green check of the app's
 * select menus.
 */
Alpine.data('timepicker', () => ({
    options: { value: '', placeholder: null, disabled: false },
    open: false,
    hours: HOURS,
    minutes: MINUTES,

    init() {
        // Read at start, not from the markup: a value bound before Alpine ran is not lost.
        this.options = this.$root.parentElement.readOptions();
        this.$root.addEventListener('options-updated', (event) => {
            this.options = event.detail;
            if (this.options.disabled) this.close();
        });
    },

    get hour() {
        return this.options.value ? this.options.value.slice(0, 2) : null;
    },

    get minute() {
        return this.options.value ? this.options.value.slice(3, 5) : null;
    },

    toggle() {
        if (this.open) {
            this.close();
        } else if (!this.options.disabled) {
            this.open = true;
            this.$nextTick(() => {
                this.place();
                // The chosen hour and minute in the middle of their lists, as the browser's picker had them.
                this.$refs.menu.querySelectorAll('[aria-selected="true"]').forEach((item) => {
                    const list = item.closest('ul');
                    list.scrollTop = item.offsetTop - ((list.clientHeight - item.offsetHeight) / 2);
                });
            });
        }
    },

    place() {
        placeFloatingMenu(this.$refs.input, this.$refs.menu, 224, 1300);
    },

    close() {
        this.open = false;
        this.$refs.menu?.removeAttribute('style');
    },

    pointerDown(event) {
        if (this.open && !this.$root.contains(event.target)) this.close();
    },

    pick(hour, minute) {
        this.options.value = normalizeTimePickerValue(`${hour ?? this.hour ?? '09'}:${minute ?? this.minute ?? '00'}`);
        this.$root.parentElement.setValue(this.options.value);
    },
}));

export class TimePickerElement extends HTMLElement {
    static observedAttributes = ['value', 'data-value', 'placeholder', 'disabled'];

    value = '';

    setValue(value) {
        this.value = value;
        this.dispatchEvent(new Event('change'));
    }

    getValue() {
        return this.value || null;
    }

    readOptions() {
        const given = this.getAttribute('value') ?? this.getAttribute('data-value') ?? '';
        this.value = given === '' ? '' : normalizeTimePickerValue(given, '');

        return {
            value: this.value,
            placeholder: this.getAttribute('placeholder') || '--:--',
            disabled: this.hasAttribute('disabled'),
        };
    }

    connectedCallback() {
        if (!this.querySelector('[data-timepicker-root]')) this.render();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue) return;
        this.querySelector('[data-timepicker-root]')?.dispatchEvent(
            new CustomEvent('options-updated', { detail: this.readOptions() })
        );
    }

    render() {
        // The id goes to the field, so a <label for> opens the picker.
        const id = this.id;
        this.removeAttribute('id');
        const name = this.getAttribute('name');

        this.innerHTML = `
            <div class="relative" data-timepicker-root x-data="timepicker" @mousedown.window="pointerDown($event)" @keydown.escape="close()" @resize.window="open && place()" @scroll.window="open && place()">
                <input type="text" ${id ? `id="${pickerAttribute(id)}"` : ''} class="pe-11 cursor-pointer input" readonly x-ref="input" :value="options.value" :placeholder="options.placeholder" :disabled="options.disabled" @click="toggle()" @keydown.enter.prevent="toggle()" @keydown.space.prevent="toggle()" aria-haspopup="listbox" :aria-expanded="open">
                <i class="block absolute end-3 top-1/2 text-2xl -translate-y-1/2 pointer-events-none ti ti-clock text-content-dimmed"></i>
                ${name ? `<input type="hidden" name="${pickerAttribute(name)}" :value="options.value">` : ''}

                <template x-teleport="body">
                    <div class="p-1 w-56 menu" data-timepicker-menu :data-open="open" x-ref="menu" @mousedown.stop @keydown.escape="close()">
                        <div class="grid grid-cols-2 gap-1">
                            <ul class="relative max-h-56 overflow-y-auto scrollbar" role="listbox" aria-label="${pickerAttribute(p__('label', 'Hour'))}">
                                <template x-for="value in hours" :key="value">
                                    <li><button type="button" role="option" class="menu-item justify-between" :aria-selected="hour === value" @click="pick(value, null)"><span x-text="value"></span><i x-show="hour === value" class="ti ti-check text-base text-success"></i></button></li>
                                </template>
                            </ul>
                            <ul class="relative max-h-56 overflow-y-auto scrollbar" role="listbox" aria-label="${pickerAttribute(p__('label', 'Minute'))}">
                                <template x-for="value in minutes" :key="value">
                                    <li><button type="button" role="option" class="menu-item justify-between" :aria-selected="minute === value" @click="pick(null, value); close()"><span x-text="value"></span><i x-show="minute === value" class="ti ti-check text-base text-success"></i></button></li>
                                </template>
                            </ul>
                        </div>
                    </div>
                </template>
            </div>
        `;
    }
}

if (!customElements.get('x-timepicker')) {
    customElements.define('x-timepicker', TimePickerElement);
}
