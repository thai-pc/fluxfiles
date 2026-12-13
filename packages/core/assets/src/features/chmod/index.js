// Chunk "chmod": the file-permissions dialog (template.html), SFTP disks only. Loaded the
// first time it opens (core/tools.js openChmod()). Built by scripts/build-ui.sh into
// assets/ui/chmod.min.js; core keeps showChmod, the canChmod gate and the stub.
import template from './template.html';

window.FluxFilesUI.__define('chmod', {
    state: {
        chmodFile: null,
        chmodDisk: '',   // the disk the file was opened on; Apply goes back to it
        chmodBits: 0,          // 0-511 (octal 000-777)
        chmodLoading: false,
        chmodError: '',
        chmodReady: false,     // the shown file's mode has been read: no form and no Apply before
        _chmodSeq: 0,          // bumped on open and close: a late answer for another file is dropped
        chmodText: '644',      // the editable octal field (typed value, may be mid-edit)
        // Common modes for one-click setting (file 6xx, dir/exec 7xx).
        chmodPresets: ['600', '640', '644', '700', '750', '755'],
    },
    methods: {
        async _openChmod(file, disk) {
            const seq = ++this._chmodSeq;
            this.chmodReady = false;
            this.chmodFile = file;
            this.chmodDisk = disk;
            this.showChmod = true;
            this.chmodError = '';
            this.chmodLoading = true;
            try {
                const data = await this.api('GET',
                    '/api/fm/chmod?disk=' + encodeURIComponent(disk) +
                    '&path=' + encodeURIComponent(file.key));
                if (seq !== this._chmodSeq) return;
                this.chmodBits = parseInt(data.mode, 8) || 0;
                this.chmodText = this.chmodOctal;
                this.chmodReady = true;
            } catch (e) {
                if (seq !== this._chmodSeq) return;
                this.chmodError = e.message || 'Failed to read permissions';
            } finally {
                if (seq === this._chmodSeq) this.chmodLoading = false;
            }
        },
        closeChmod() { this._chmodSeq++; this.chmodReady = false; this.showChmod = false; this.chmodFile = null; },

        // Toggle one rwx bit. who: 0=owner,1=group,2=world; perm: 4=r,2=w,1=x.
        chmodToggle(who, perm) {
            const mask = perm << ((2 - who) * 3);
            this.chmodBits ^= mask;
            this.chmodText = this.chmodOctal; // keep the typed field in sync
        },
        chmodHas(who, perm) {
            const mask = perm << ((2 - who) * 3);
            return (this.chmodBits & mask) !== 0;
        },
        // Set bits from an octal string ("755", "0644"); ignores junk so the
        // editable field can be typed into freely without throwing or jumping.
        chmodSetOctal(oct) {
            const m = String(oct).trim().match(/^0?([0-7]{1,3})$/);
            if (!m) return;
            this.chmodBits = parseInt(m[1].padStart(3, '0'), 8) & 0o777;
        },
        // A preset click sets both the bits and the visible field.
        chmodPreset(oct) { this.chmodSetOctal(oct); this.chmodText = this.chmodOctal; },
        chmodIsPreset(oct) { return this.chmodOctal === oct; },

        async applyChmod() {
            if (!this.chmodFile || !this.chmodReady || this.chmodLoading) return;
            const seq = this._chmodSeq;
            this.chmodLoading = true;
            this.chmodError = '';
            try {
                await this.api('POST', '/api/fm/chmod', {
                    disk: this.chmodDisk, path: this.chmodFile.key, mode: this.chmodOctal,
                });
                this.showToast(this.t('chmod.applied') || 'Permissions updated');
                if (seq === this._chmodSeq) this.closeChmod();
            } catch (e) {
                const message = e.message || 'Failed to set permissions';
                if (seq === this._chmodSeq) this.chmodError = message;
                else this.showToast(message, 'error', 4000);
            } finally {
                if (seq === this._chmodSeq) this.chmodLoading = false;
            }
        },
    },
    getters: {
        get chmodOctal() {
            return ((this.chmodBits >> 6) & 7).toString() + ((this.chmodBits >> 3) & 7).toString() + (this.chmodBits & 7).toString();
        },
        // Symbolic rwx string (e.g. "rwxr-xr-x") — universal, needs no translation.
        get chmodSymbolic() {
            let s = '';
            for (let who = 0; who < 3; who++) {
                const b = (this.chmodBits >> ((2 - who) * 3)) & 7;
                s += (b & 4 ? 'r' : '-') + (b & 2 ? 'w' : '-') + (b & 1 ? 'x' : '-');
            }
            return s;
        },
    },
    template,
});
