'use strict';

import { uniqueNamesGenerator, adjectives, colors, animals } from 'unique-names-generator';

export const humanhash = (seed = null, length = 2, separator = ' ', style = 'capital') => {
    if (length < 1) {
        length = 1;
    }

    if (length > 3) {
        length = 3;
    }

    switch (style?.toLowerCase()) {
        case 'l':
        case 'lower':
        case 'lowercase':
            style = 'lowerCase';
            break;
        case 'u':
        case 'upper':
        case 'uppercase':
            style = 'upperCase';
            break;
        default:
            style = 'capital';
            break;
    }

    const config = {
        dictionaries: [adjectives, colors, animals],
        separator: separator,
        length: length,
        style: style,
    }

    if (seed) {
        config.seed = seed;
    }

    return uniqueNamesGenerator(config);
}

export class HumanHash extends HTMLElement {
    name;
    static observedAttributes = [
        'seed',
        'data-seed',

        'length',
        'data-length',

        'separator',
        'data-separator',

        'style',
        'data-style',
    ];

    constructor() {
        super();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        this.render();
    }

    connectedCallback() {
        this.render();
    }

    render() {
        let seed = this.getAttribute('seed') || this.dataset.seed || null;
        let length = parseInt(this.getAttribute('length') || this.dataset.length || 2, 10);
        let separator = this.getAttribute('separator') || this.dataset.separator || ' ';
        let style = this.getAttribute('style') || this.dataset.style;

        const name = humanhash(seed, length, separator, style);
        this.name = name;

        this.textContent = name;
    }
}