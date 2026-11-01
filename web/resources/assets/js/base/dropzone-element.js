'use strict';

import '../../css/dropzone.css';

export class DropzoneElement extends HTMLElement {
    constructor() {
        super();
    }

    connectedCallback() {
        this.dataset.state = 'hidden';

        this.onDragOver = (e) => {
            e.preventDefault();
            this.dataset.state = 'visible';
        };

        this.onDragLeave = (e) => {
            e.preventDefault();
            this.dataset.state = 'hidden';
        };

        this.onDrop = (e) => {
            e.preventDefault();

            this.dataset.state = 'hidden';

            const fileInput = this.querySelector('input[type="file"]');
            if (fileInput && e.dataTransfer.files.length > 0) {
                const acceptedTypes = fileInput.accept ? fileInput.accept.split(',') : null;
                const isMultiple = fileInput.hasAttribute('multiple');
                let selectedFiles = [];

                for (let file of e.dataTransfer.files) {
                    if (!acceptedTypes || acceptedTypes.some(type => {
                        if (type.startsWith('.')) {
                            return file.name.toLowerCase().endsWith(type.toLowerCase());
                        } else {
                            return file.type.match(new RegExp(type.replace('*', '.*')));
                        }
                    })) {
                        selectedFiles.push(file);
                        if (!isMultiple) break; // Only take the first if not multiple
                    }
                }

                if (selectedFiles.length > 0) {
                    const dataTransfer = new DataTransfer();
                    selectedFiles.forEach(file => dataTransfer.items.add(file));
                    fileInput.files = dataTransfer.files;
                    fileInput.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
        };
        document.body.addEventListener('dragover', this.onDragOver);
        document.body.addEventListener('dragleave', this.onDragLeave);
        document.body.addEventListener('drop', this.onDrop);
    }

    disconnectedCallback() {
        document.body.removeEventListener('dragover', this.onDragOver);
        document.body.removeEventListener('dragleave', this.onDragLeave);
        document.body.removeEventListener('drop', this.onDrop);
    }
}
