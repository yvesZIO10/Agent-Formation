'use strict';

import { copyTextToClipboard, inIframe } from "./helpers";
import { toast } from "./toast";

import { __ } from './translate';

export class Uuid extends HTMLElement {
    constructor() {
        super();
    }

    connectedCallback() {
        if (inIframe()) {
            return;
        }

        this.classList.add(
            'cursor-pointer',
            'select-none'
        );

        this.setAttribute('title', __("Click to copy"))
        this.dataset.tippyPlacement = 'right';

        this.addEventListener('click', async () => {
            const copied = await copyTextToClipboard(this.innerText);
            if (copied) {
                toast.show(
                    __('Resource UUID is copied to the clipboard.'),
                    'ti ti-copy'
                );
            }
        });
    }
}
