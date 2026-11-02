import api from './api';
import { itemActions } from './item-actions';
import { imageOutputFiles } from './image-outputs';
import { copyGeneratedImage } from './copy-generated-image';
import { isSuccess } from './item-state';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

const MEDIA_STUDIOS = {
    images: 'imagine', videos: 'video', compositions: 'composer',
    speeches: 'voiceover', 'isolated-voices': 'voice-isolator',
};

/** The studios' V5 item actions, hosted by the library's paginated list. */
export function libraryMediaActions(basePath) {
    const type = String(basePath).replace(/^\//, '').replace(/^library\//, '');
    if (!MEDIA_STUDIOS[type] || !/^\/?library\//.test(basePath)) return {};
    const actions = itemActions();
    return {
        ...actions,
        config: { api_type: type, item_url: `app/${MEDIA_STUDIOS[type]}`, select: false },
        renameResource: null,
        isRenamingMedia: false,
        copyingMediaId: null,
        menuTrigger: null,

        currentItem() { return null; },

        syncTwin(item, patch) {
            const row = this.resources.find(row => row.id === item.id);
            if (row && row !== item) Object.assign(row, patch);
            const recent = this.$store?.recents?.find(item.id);
            if (recent && recent !== item) Object.assign(recent, patch);
        },

        mediaCan(item, capability) {
            if (!item?.id) return false;
            if (item.access?.capabilities) return item.access.capabilities[capability] === true;
            // Legacy responses do not all carry the access envelope yet.
            if (['read', 'download', 'use'].includes(capability)) return true;
            const owner = item.user?.id && item.user.id === this.$store?.user?.id;
            return Boolean(owner || (capability === 'edit' && item.visibility === 1));
        },

        updateMediaAccess(event) {
            const detail = event.detail;
            if (detail?.type !== 'library_item') return;
            const item = this.resources.find(item => String(item.id) === String(detail.id));
            if (!item) return;
            const patch = {
                access: detail.state?.access || item.access,
                is_community: detail.state?.community?.enabled ?? item.is_community,
            };
            Object.assign(item, patch);
            this.syncTwin(item, patch);
        },

        mediaReady(item) { return isSuccess(item?.state) && Boolean(item?.output_file?.url); },
        mediaFiles(item) { return imageOutputFiles(item); },

        mediaFilename(item, file = item?.output_file, index = null) {
            const fallback = { image: 'png', video: 'mp4' }[item?.object] || 'mp3';
            let extension = String(file?.extension || '').replace(/[^a-z0-9]/gi, '');
            if (!extension) {
                try { extension = new URL(file.url, window.location.href).pathname.match(/\.([a-z0-9]{2,5})$/i)?.[1] || ''; } catch { /* Use the media kind. */ }
            }
            const title = String(item?.title || item?.object || 'media').replace(/[<>:"/\\|?*\x00-\x1f]/g, '-').slice(0, 160);
            return `${title}${index === null ? '' : `-${index + 1}`}.${extension || fallback}`;
        },

        toggleMenu(item, event, align = 'end') {
            this.menuTrigger = event.currentTarget;
            actions.toggleMenu.call(this, item, event, align);
        },
        closeMenu(restoreFocus = false) {
            actions.closeMenu.call(this);
            if (restoreFocus) this.menuTrigger?.focus();
        },
        menuStyle() {
            const width = Math.min(320, window.innerWidth - 16);
            const desiredLeft = this.menuEnd ? window.innerWidth - this.menuX - width : this.menuX;
            const left = Math.max(8, Math.min(desiredLeft, window.innerWidth - width - 8));
            return `${actions.menuStyle.call(this)};left:${left}px;right:auto;width:${width}px;min-width:0;max-height:calc(100dvh - ${this.menuY + 16}px);overflow-y:auto`;
        },
        moveMediaMenuFocus(event) {
            const items = [...event.currentTarget.querySelectorAll('a[href], button, summary')]
                .filter(item => !item.disabled && item.getClientRects().length);
            const index = items.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1
                : (index + (event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length;
            items[next]?.focus();
        },

        startMediaRename(item) {
            if (!this.mediaCan(item, 'edit') || this.isRenamingMedia) return;
            this.startRename(item);
            this.renameResource = item;
            window.modal.open('library-media-rename');
        },
        async saveMediaRename() {
            const item = this.renameResource;
            const title = this.renameValue.trim();
            if (!item || !title || this.isRenamingMedia || !this.mediaCan(item, 'edit')) return;
            if (title === item.title) { window.modal.close(); return; }
            this.isRenamingMedia = true;
            try {
                const response = await api.post(`/library/${item.id}`, { title });
                const payload = response.data ?? await response.json();
                item.title = (payload.data ?? payload).title ?? title;
                this.syncTwin(item, { title: item.title });
                window.modal.close();
                this.cancelRename();
                this.renameResource = null;
            } catch {
                // Keep the entered title available for a retry.
            } finally {
                this.isRenamingMedia = false;
            }
        },
        confirmMediaRemove(item) {
            if (!this.mediaCan(item, 'trash')) return;
            this.closeMenu();
            this.currentResource = item;
            window.modal.open('delete-modal');
        },
        afterMediaDelete(item) {
            if (!this.resources.length && !this.hasMore) this.state = 'empty';
            if (this.total !== null) this.total = Math.max(0, this.total - 1);
            if (this.all !== null) this.all = Math.max(0, this.all - 1);
            this.$store?.recents?.remove(item.id);
            window.dispatchEvent(new CustomEvent('library-item-deleted', { detail: { id: item.id } }));
        },
        async copyMediaImage(item) {
            this.closeMenu();
            if (!this.mediaReady(item) || !this.mediaCan(item, 'download') || this.copyingMediaId) return;
            this.copyingMediaId = item.id;
            try { await copyGeneratedImage(item.output_file); }
            finally { this.copyingMediaId = null; }
        },
        shareMedia(item) {
            if (!this.mediaCan(item, 'share')) return;
            if (typeof window.openResourceAccessPanel !== 'function') {
                this.closeMenu();
                toast.error(__('The sharing panel is unavailable. Reload the page.'));
                return;
            }
            this.share(item);
        },
    };
}
