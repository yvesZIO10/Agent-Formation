import { __ } from './translate.js';

const ENHANCABLE_SELECTOR = 'select:not([multiple]):not([data-select-native])';
const SCAN_INTERVAL_MS = 250;
const SEARCH_THRESHOLD = 9;
const MENU_GAP = 6;
const VIEWPORT_GAP = 12;
const MENU_MIN_WIDTH = 220;
const MENU_MAX_HEIGHT = 320;

const instances = new Map();
let openInstance = null;
let mutationObserver = null;
let syncInterval = null;
let scrollQueued = false;

function normalizeBoolean(value) {
    if (typeof value !== 'string') {
        return null;
    }

    if (value === 'true') {
        return true;
    }

    if (value === 'false') {
        return false;
    }

    return null;
}

function isVisible(element) {
    if (!element || !element.isConnected) {
        return false;
    }

    if (element.hidden) {
        return false;
    }

    const style = window.getComputedStyle(element);

    if (style.display === 'none' || style.visibility === 'hidden') {
        return false;
    }

    const rect = element.getBoundingClientRect();
    return rect.width > 0 && rect.height > 0;
}

/**
 * An option hidden by the page — `hidden`, or `display: none` as Alpine's
 * `x-show` applies it — is not offered by a native select, so the enhanced menu
 * must not offer it either. Without this the menu lists choices the server
 * rejects: a role the resource does not support, for instance.
 *
 * `isVisible` above cannot answer this: a closed select gives its options no
 * layout box, so their measured size is always zero.
 */
function isSelectableOption(option) {
    if (option.hidden) {
        return false;
    }

    return window.getComputedStyle(option).display !== 'none';
}

function getVariant(select) {
    if (select.dataset.selectVariant) {
        return select.dataset.selectVariant;
    }

    if (
        select.classList.contains('input-sm')
        || select.classList.contains('input-xs')
        || !select.classList.contains('input')
    ) {
        return 'compact';
    }

    return 'default';
}

function shouldEnableSearch(select, options) {
    const explicit = normalizeBoolean(select.dataset.selectSearch);

    if (explicit !== null) {
        return explicit;
    }

    return options.length >= SEARCH_THRESHOLD;
}

function schedulePositionSync() {
    if (scrollQueued) {
        return;
    }

    scrollQueued = true;
    window.requestAnimationFrame(() => {
        scrollQueued = false;
        for (const instance of instances.values()) {
            instance.sync();
        }
    });
}

function closeOpenInstance(except = null) {
    if (openInstance && openInstance !== except) {
        openInstance.close();
    }
}

function ensureGlobalListeners() {
    if (mutationObserver) {
        return;
    }

    mutationObserver = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (mutation.type !== 'childList') {
                continue;
            }

            for (const node of mutation.addedNodes) {
                if (!(node instanceof HTMLElement)) {
                    continue;
                }

                if (node.matches?.(ENHANCABLE_SELECTOR)) {
                    enhanceSelect(node);
                }

                node.querySelectorAll?.(ENHANCABLE_SELECTOR).forEach(enhanceSelect);
            }
        }

        cleanupInstances();
        schedulePositionSync();
    });

    if (document.body) {
        mutationObserver.observe(document.body, { childList: true, subtree: true });
    }

    document.addEventListener('pointerdown', (event) => {
        if (!openInstance) {
            return;
        }

        if (openInstance.contains(event.target)) {
            return;
        }

        openInstance.close();
    });

    document.addEventListener('keydown', (event) => {
        if (!openInstance) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            openInstance.close({ restoreFocus: true });
        }
    });

    document.addEventListener('scroll', schedulePositionSync, true);
    window.addEventListener('resize', schedulePositionSync);

    syncInterval = window.setInterval(() => {
        cleanupInstances();

        for (const instance of instances.values()) {
            instance.poll();
        }
    }, SCAN_INTERVAL_MS);
}

function cleanupInstances() {
    for (const [select, instance] of instances.entries()) {
        if (!select.isConnected) {
            instance.destroy();
            instances.delete(select);
        }
    }
}

function createAvatar(option) {
    // A person (`data-avatar`, even empty): their picture, or their initials.
    if (typeof option?.avatar === 'string') {
        const avatar = document.createElement('x-avatar');
        avatar.className = 'select-enhanced-avatar avatar-sm';
        avatar.setAttribute('title', option.label || '');
        if (option.avatar) {
            avatar.setAttribute('src', option.avatar);
        }

        return avatar;
    }

    if (!option?.icon && !option?.color) {
        return null;
    }

    const avatar = document.createElement('x-avatar');
    avatar.className = 'select-enhanced-avatar avatar-sm';

    if (option.icon) {
        avatar.setAttribute('icon', option.icon);
    }

    if (option.label) {
        avatar.setAttribute('title', option.label);
    }

    if (option.color) {
        avatar.style.backgroundColor = option.color;
        avatar.style.color = '#fff';
    }

    return avatar;
}

function dispatchNativeChange(select) {
    select.dispatchEvent(new Event('input', { bubbles: true }));
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

class EnhancedSelect {
    constructor(select) {
        this.select = select;
        this.isOpen = false;
        this.invalid = false;
        this.query = '';
        this.cachedSignature = '';
        this.cachedValue = '';
        this.cachedDisabled = false;
        this.cachedRequired = false;
        this.originalTabIndex = select.getAttribute('tabindex');
        this.optionButtons = [];
        this.labelListeners = [];
        this.pointerToggleHandled = false;
        this.pointerToggleTimer = null;

        this.handleTriggerPointerDown = this.handleTriggerPointerDown.bind(this);
        this.handleTriggerClick = this.handleTriggerClick.bind(this);
        this.handleTriggerKeydown = this.handleTriggerKeydown.bind(this);
        this.handleSelectEvent = this.handleSelectEvent.bind(this);
        this.handleInvalid = this.handleInvalid.bind(this);
        this.handleSearchInput = this.handleSearchInput.bind(this);
        this.handleSearchKeydown = this.handleSearchKeydown.bind(this);
        this.handleMenuKeydown = this.handleMenuKeydown.bind(this);

        this.anchor = document.createElement('div');
        this.anchor.className = 'select-enhanced-anchor';
        this.select.insertAdjacentElement('beforebegin', this.anchor);
        this.anchor.appendChild(this.select);

        this.trigger = document.createElement('button');
        this.trigger.type = 'button';
        this.trigger.className = 'select-enhanced-trigger';
        this.trigger.addEventListener('pointerdown', this.handleTriggerPointerDown);
        this.trigger.addEventListener('click', this.handleTriggerClick);
        this.trigger.addEventListener('keydown', this.handleTriggerKeydown);

        this.anchor.appendChild(this.trigger);

        this.menu = document.createElement('div');
        this.menu.className = 'select-enhanced-menu';
        const panel = select.closest('modal-element[data-configuration-panel]');
        if (panel) this.menu.dataset.configurationPanel = panel.getAttribute('name');
        this.menu.hidden = true;
        this.menu.addEventListener('keydown', this.handleMenuKeydown);

        this.searchWrap = document.createElement('div');
        this.searchWrap.className = 'select-enhanced-search-wrap';

        this.searchInput = document.createElement('input');
        this.searchInput.type = 'search';
        this.searchInput.className = 'input select-enhanced-search';
        this.searchInput.placeholder = __('Search');
        this.searchInput.addEventListener('input', this.handleSearchInput);
        this.searchInput.addEventListener('keydown', this.handleSearchKeydown);

        this.searchWrap.appendChild(this.searchInput);

        this.list = document.createElement('div');
        this.list.className = 'select-enhanced-list';

        this.empty = document.createElement('div');
        this.empty.className = 'select-enhanced-empty';
        this.empty.textContent = __('No options');

        this.menu.append(this.searchWrap, this.list, this.empty);
        document.body.appendChild(this.menu);

        this.select.dataset.selectEnhance = this.select.dataset.selectEnhance || 'auto';
        this.select.classList.add('select-enhanced-native');
        this.select.setAttribute('tabindex', '-1');
        this.select.setAttribute('aria-hidden', 'true');

        this.select.addEventListener('change', this.handleSelectEvent);
        this.select.addEventListener('input', this.handleSelectEvent);
        this.select.addEventListener('invalid', this.handleInvalid);

        this.optionObserver = new MutationObserver(() => {
            this.refresh();
        });

        this.optionObserver.observe(this.select, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['disabled', 'label', 'selected', 'value', 'data-icon', 'data-color', 'data-avatar', 'data-description'],
        });

        this.bindLabels();
        this.refresh();
    }

    contains(target) {
        return this.trigger.contains(target) || this.menu.contains(target);
    }

    readOptions() {
        return Array.from(this.select.options).filter(isSelectableOption).map((option, index) => ({
            index,
            value: option.value,
            label: option.textContent?.trim() || '',
            disabled: option.disabled,
            selected: option.selected,
            icon: option.dataset.icon || '',
            color: option.dataset.color || '',
            // A second, dimmed line (a person's email) and a picture: share-panel.twig.
            avatar: option.hasAttribute('data-avatar') ? option.dataset.avatar : null,
            description: option.dataset.description || '',
            // The prompt (« Select a member »): the trigger reads it, the list leaves it out.
            placeholder: option.hasAttribute('data-placeholder'),
        }));
    }

    getSignature() {
        return [
            this.select.value,
            this.select.disabled ? '1' : '0',
            this.select.required ? '1' : '0',
            Array.from(this.select.options).map((option) => (
                [
                    option.value,
                    option.textContent?.trim() || '',
                    option.disabled ? '1' : '0',
                    option.selected ? '1' : '0',
                    // Visibility belongs in the signature: an option shown or
                    // hidden after the fact must redraw the menu, and nothing
                    // else about the option changes when that happens.
                    isSelectableOption(option) ? '1' : '0',
                    option.dataset.icon || '',
                    option.dataset.color || '',
                    option.dataset.avatar ?? '-',
                    option.dataset.description || '',
                ].join('::')
            )).join('|'),
        ].join('||');
    }

    getSelectedOption() {
        return this.options.find((option) => option.selected)
            || this.options[this.select.selectedIndex]
            || this.options[0]
            || null;
    }

    getFilteredOptions() {
        const needle = this.query.trim().toLocaleLowerCase();
        const choices = this.options.filter((option) => !option.placeholder);

        if (!needle) {
            return choices;
        }

        return choices.filter((option) => (
            option.label.toLocaleLowerCase().includes(needle)
            || option.description.toLocaleLowerCase().includes(needle)
        ));
    }

    isDisabled() {
        return this.select.disabled || this.select.hasAttribute('readonly');
    }

    refresh() {
        this.options = this.readOptions();
        this.variant = getVariant(this.select);
        this.searchEnabled = shouldEnableSearch(this.select, this.options);
        this.cachedSignature = this.getSignature();
        this.cachedValue = this.select.value;
        this.cachedDisabled = this.select.disabled;
        this.cachedRequired = this.select.required;

        this.renderTrigger();
        this.renderOptions();
        this.sync();
    }

    poll() {
        const nextSignature = this.getSignature();

        if (nextSignature !== this.cachedSignature) {
            this.refresh();
            return;
        }

        // Rien n'a changé : le bouton n'est pas reconstruit. Il l'était quatre fois
        // par seconde, et un clic tombé pendant la reconstruction se perdait (24/09).
        if (this.trigger.disabled !== this.isDisabled()) {
            this.renderTrigger();
        }
        this.updateTriggerPosition();

        if (this.isOpen) {
            this.updateMenuPosition();
        }
    }

    sync() {
        this.renderTrigger();
        this.updateTriggerPosition();

        if (this.isOpen) {
            this.updateMenuPosition();
        }
    }

    updateTriggerPosition() {
        if (!isVisible(this.select)) {
            this.trigger.hidden = true;
            if (this.isOpen) {
                this.close();
            }
            return;
        }

        this.trigger.hidden = false;
        this.trigger.dataset.variant = this.variant;
        this.trigger.dataset.disabled = this.isDisabled() ? 'true' : 'false';
        this.trigger.dataset.invalid = this.invalid ? 'true' : 'false';
        this.trigger.dataset.open = this.isOpen ? 'true' : 'false';

        // Whether anything is actually chosen. A caller that offers an empty
        // option as "leave it to the provider" needs to style that state as a
        // placeholder rather than as a value, and only the trigger knows.
        this.trigger.dataset.empty = String(this.select.value || '').length > 0
            ? 'false'
            : 'true';
    }

    updateMenuPosition() {
        if (!this.isOpen) {
            return;
        }

        const rect = this.trigger.getBoundingClientRect();
        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;

        if (rect.width <= 0 || rect.height <= 0) {
            this.close();
            return;
        }

        const width = Math.min(
            Math.max(Math.round(rect.width), MENU_MIN_WIDTH),
            viewportWidth - VIEWPORT_GAP * 2
        );

        this.menu.style.width = `${width}px`;
        this.menu.style.maxHeight = `${Math.min(MENU_MAX_HEIGHT, viewportHeight - VIEWPORT_GAP * 2)}px`;
        this.menu.style.visibility = 'hidden';
        this.menu.hidden = false;

        const menuRect = this.menu.getBoundingClientRect();
        const availableBelow = viewportHeight - rect.bottom - VIEWPORT_GAP;
        const availableAbove = rect.top - VIEWPORT_GAP;
        const openUpward = availableBelow < Math.min(menuRect.height, MENU_MAX_HEIGHT) && availableAbove > availableBelow;

        let left = rect.left;
        let top = openUpward
            ? rect.top - menuRect.height - MENU_GAP
            : rect.bottom + MENU_GAP;

        left = Math.max(VIEWPORT_GAP, Math.min(left, viewportWidth - width - VIEWPORT_GAP));
        top = Math.max(
            VIEWPORT_GAP,
            Math.min(top, viewportHeight - menuRect.height - VIEWPORT_GAP)
        );

        this.menu.dataset.placement = openUpward ? 'top' : 'bottom';
        this.menu.style.left = `${Math.round(left)}px`;
        this.menu.style.top = `${Math.round(top)}px`;
        this.menu.style.visibility = '';
    }

    renderTrigger() {
        const selected = this.getSelectedOption();
        const label = selected?.label || __('Choose');
        const hasValue = String(this.select.value || '').length > 0;

        this.trigger.innerHTML = '';
        this.trigger.disabled = this.isDisabled();
        this.trigger.setAttribute('aria-expanded', this.isOpen ? 'true' : 'false');
        this.trigger.setAttribute('aria-haspopup', 'listbox');

        const content = document.createElement('span');
        content.className = 'select-enhanced-trigger-content';

        const avatar = createAvatar(selected);
        if (avatar) {
            content.appendChild(avatar);
        } else if (!hasValue) {
            // « + » invite à choisir : devant une valeur déjà choisie (« Dossier
            // client », « Demander mon accord »), il se lisait « ajouter ».
            const addIcon = document.createElement('i');
            addIcon.className = 'ti ti-plus select-enhanced-trigger-add';
            content.appendChild(addIcon);
        }

        const textWrap = document.createElement('span');
        textWrap.className = 'select-enhanced-trigger-text';

        const title = document.createElement('span');
        title.className = 'select-enhanced-trigger-title';
        title.textContent = label;
        textWrap.appendChild(title);

        if (!hasValue && selected?.label) {
            const subtitle = document.createElement('span');
            subtitle.className = 'select-enhanced-trigger-subtitle';
            subtitle.textContent = selected.label;
            subtitle.hidden = true;
            textWrap.appendChild(subtitle);
        }

        content.appendChild(textWrap);
        this.trigger.appendChild(content);

        const chevron = document.createElement('i');
        chevron.className = 'ti ti-chevron-down select-enhanced-trigger-chevron';
        this.trigger.appendChild(chevron);
    }

    renderOptions() {
        const filteredOptions = this.getFilteredOptions();
        this.optionButtons = [];
        this.list.innerHTML = '';

        this.searchWrap.hidden = !this.searchEnabled;
        this.empty.hidden = filteredOptions.length > 0;

        if (filteredOptions.length === 0) {
            return;
        }

        filteredOptions.forEach((option) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'select-enhanced-option';
            button.dataset.selected = option.selected ? 'true' : 'false';
            button.disabled = option.disabled;
            button.value = option.value;

            button.addEventListener('click', () => {
                if (option.disabled) {
                    return;
                }

                this.invalid = false;
                if (this.select.value !== option.value) {
                    this.select.value = option.value;
                    dispatchNativeChange(this.select);
                }

                this.close({ restoreFocus: true });
                this.refresh();
            });

            button.addEventListener('keydown', (event) => {
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    this.focusRelativeOption(button, 1);
                }

                if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    this.focusRelativeOption(button, -1);
                }
            });

            const avatar = createAvatar(option);
            if (avatar) {
                button.appendChild(avatar);
            }

            const label = document.createElement('span');
            label.className = 'select-enhanced-option-label';
            label.textContent = option.label || __('Choose');

            if (option.description) {
                const text = document.createElement('span');
                text.className = 'select-enhanced-option-text';
                const description = document.createElement('span');
                description.className = 'select-enhanced-option-description';
                description.textContent = option.description;
                text.append(label, description);
                button.appendChild(text);
            } else {
                button.appendChild(label);
            }

            if (option.selected) {
                const icon = document.createElement('i');
                icon.className = 'ti ti-check select-enhanced-option-check';
                button.appendChild(icon);
            }

            this.list.appendChild(button);
            this.optionButtons.push(button);
        });
    }

    focusRelativeOption(currentButton, offset) {
        const currentIndex = this.optionButtons.indexOf(currentButton);

        if (currentIndex === -1) {
            return;
        }

        const nextIndex = currentIndex + offset;
        const nextButton = this.optionButtons[nextIndex];

        if (nextButton) {
            nextButton.focus();
        } else if (offset < 0 && this.searchEnabled) {
            this.searchInput.focus();
        }
    }

    focusInitialTarget() {
        if (this.searchEnabled) {
            this.searchInput.focus();
            this.searchInput.select();
            return;
        }

        const selectedButton = this.optionButtons.find((button) => button.dataset.selected === 'true' && !button.disabled);
        (selectedButton || this.optionButtons.find((button) => !button.disabled))?.focus();
    }

    open() {
        if (this.isOpen || this.isDisabled()) {
            return;
        }

        closeOpenInstance(this);
        this.isOpen = true;
        openInstance = this;
        this.query = '';
        this.searchInput.value = '';
        // Built before the catalogue loads (base bundle): its words are read again when it opens (o08, 06/10).
        this.searchInput.placeholder = __('Search');
        this.empty.textContent = __('No options');
        this.renderOptions();
        this.updateTriggerPosition();
        this.updateMenuPosition();

        window.requestAnimationFrame(() => {
            this.focusInitialTarget();
        });
    }

    close({ restoreFocus = false } = {}) {
        if (!this.isOpen) {
            return;
        }

        this.isOpen = false;
        this.menu.hidden = true;
        this.menu.style.visibility = '';
        this.query = '';
        this.searchInput.value = '';
        this.renderOptions();
        this.updateTriggerPosition();

        if (openInstance === this) {
            openInstance = null;
        }

        if (restoreFocus) {
            this.trigger.focus();
        }
    }

    toggle() {
        if (this.isOpen) {
            this.close();
            return;
        }

        this.open();
    }

    handleTriggerPointerDown(event) {
        if (event.button !== undefined && event.button !== 0) {
            return;
        }

        if (this.isDisabled()) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        this.pointerToggleHandled = true;
        window.clearTimeout(this.pointerToggleTimer);
        this.pointerToggleTimer = window.setTimeout(() => {
            this.pointerToggleHandled = false;
            this.pointerToggleTimer = null;
        }, 350);
        this.trigger.focus();
        this.toggle();
    }

    handleTriggerClick(event) {
        if (this.pointerToggleHandled) {
            event.preventDefault();
            this.pointerToggleHandled = false;
            window.clearTimeout(this.pointerToggleTimer);
            this.pointerToggleTimer = null;
            return;
        }

        this.toggle();
    }

    handleTriggerKeydown(event) {
        if (event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.open();
        }
    }

    handleSelectEvent() {
        this.invalid = false;
        this.refresh();
    }

    handleInvalid() {
        this.invalid = true;
        this.renderTrigger();
        this.sync();
        window.requestAnimationFrame(() => this.trigger.focus());
    }

    handleSearchInput(event) {
        this.query = event.target.value;
        this.renderOptions();
        this.updateMenuPosition();
    }

    handleSearchKeydown(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            this.optionButtons.find((button) => !button.disabled)?.focus();
        }
    }

    handleMenuKeydown(event) {
        if (event.key === 'Tab') {
            this.close();
        }
    }

    destroy() {
        this.close();
        this.optionObserver?.disconnect();
        window.clearTimeout(this.pointerToggleTimer);
        this.trigger.removeEventListener('pointerdown', this.handleTriggerPointerDown);
        this.trigger.removeEventListener('click', this.handleTriggerClick);
        this.trigger.removeEventListener('keydown', this.handleTriggerKeydown);
        this.searchInput.removeEventListener('input', this.handleSearchInput);
        this.searchInput.removeEventListener('keydown', this.handleSearchKeydown);
        this.menu.removeEventListener('keydown', this.handleMenuKeydown);
        this.select.removeEventListener('change', this.handleSelectEvent);
        this.select.removeEventListener('input', this.handleSelectEvent);
        this.select.removeEventListener('invalid', this.handleInvalid);
        this.labelListeners.forEach(({ element, listener }) => {
            element.removeEventListener('click', listener);
        });
        this.labelListeners = [];

        if (this.originalTabIndex === null) {
            this.select.removeAttribute('tabindex');
        } else {
            this.select.setAttribute('tabindex', this.originalTabIndex);
        }

        this.select.removeAttribute('aria-hidden');
        this.select.classList.remove('select-enhanced-native');
        this.anchor.insertAdjacentElement('beforebegin', this.select);
        this.anchor.remove();
        this.trigger.remove();
        this.menu.remove();
    }

    bindLabels() {
        if (!this.select.id || typeof CSS === 'undefined' || typeof CSS.escape !== 'function') {
            return;
        }

        const labels = document.querySelectorAll(`label[for="${CSS.escape(this.select.id)}"]`);

        labels.forEach((label) => {
            const listener = (event) => {
                if (this.isDisabled()) {
                    return;
                }

                event.preventDefault();
                this.trigger.focus();
            };

            label.addEventListener('click', listener);
            this.labelListeners.push({ element: label, listener });
        });
    }
}

function enhanceSelect(select) {
    if (!(select instanceof HTMLSelectElement) || select.multiple || select.size > 1) {
        return null;
    }

    if (instances.has(select)) {
        return instances.get(select);
    }

    const instance = new EnhancedSelect(select);
    instances.set(select, instance);
    return instance;
}

function discoverSelects(root = document) {
    root.querySelectorAll?.(ENHANCABLE_SELECTOR).forEach((select) => {
        if (!select.dataset.selectEnhance) {
            select.dataset.selectEnhance = 'auto';
        }

        enhanceSelect(select);
    });
}

export function initEnhancedSelects() {
    ensureGlobalListeners();
    discoverSelects(document);
    schedulePositionSync();
}

window.refreshEnhancedSelects = initEnhancedSelects;
