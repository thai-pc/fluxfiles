// Item URLs, srcsets and the allowed-type filter.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function urls() {
    return {
        // Make a URL absolute the way the browser would for this document
        // (document.baseURI), so root-relative '/storage/...' resolves against the
        // origin serving this iframe: core, or the Laravel/WordPress app that
        // proxies it and serves the same storage. Unresolved, it would resolve
        // against the HOST page and 404. Absolute http(s) URLs (S3/R2/CDN) are
        // kept; anything that is not http(s) (javascript:, data:, ...; leading
        // whitespace/control chars included) is dropped to ''. Non-strings pass through.
        _absUrl(u) {
            if (typeof u !== 'string') return u;
            const t = u.replace(/^[\u0000-\u0020]+/, '');
            if (t === '') return '';
            try {
                const r = new URL(t, document.baseURI);
                return (r.protocol === 'http:' || r.protocol === 'https:') ? r.href : '';
            } catch (e) { return ''; }
        },
        // A listing asked with compact_srcset carries img_widths + img_base instead of the
        // srcset string; build the same "base&width=320 320w, …" here, once per use.
        _srcsetOf(file) {
            if (!file) return '';
            if (file.img_srcset) return file.img_srcset;
            if (!file.img_base || !Array.isArray(file.img_widths)) return '';
            return file.img_widths.map(w => file.img_base + '&width=' + w + ' ' + w + 'w').join(', ');
        },
        // img_srcset is "url 320w, url 640w": absolutize each candidate URL.
        _absSrcset(v) {
            if (typeof v !== 'string' || v === '') return v;
            return v.split(',').map(c => {
                const t = c.trim();
                const i = t.search(/\s/);
                const u = this._absUrl(i < 0 ? t : t.slice(0, i));
                return u ? (i < 0 ? u : u + t.slice(i)) : '';
            }).filter(Boolean).join(', ');
        },
        // Listing items come from the server (or, for a BYOB disk, from a bucket the
        // operator does not fully control): run every field later bound to an href/src/
        // window.open through _absUrl() once (poster is left alone: a data: image URI by design, only ever an <img src>), so a javascript:/data: value never
        // reaches the DOM. Mutates in place and returns the item.
        _cleanItem(it) {
            if (!it || typeof it !== 'object') return it;
            for (const k of ['url', 'permanent_url', 'img_base']) {
                if (typeof it[k] === 'string') it[k] = this._absUrl(it[k]);
            }
            if (it.variants && typeof it.variants === 'object') it.variants = this._absVariants(it.variants);
            return it;
        },
        _absVariants(vs) {
            if (!vs || typeof vs !== 'object') return vs || null;
            const out = {};
            for (const k of Object.keys(vs)) {
                const v = vs[k];
                out[k] = (v && typeof v === 'object') ? Object.assign({}, v, { url: this._absUrl(v.url) }) : v;
            }
            return out;
        },

        // allowedTypes (SDK option): UI convenience only, NOT a security boundary —
        // the server enforces the JWT allowed_ext claim. Entries are extensions
        // ('.pdf', 'pdf') or MIME types / patterns ('image/*', 'application/pdf').
        _allowedTypeList() {
            const a = this.config && this.config.allowedTypes;
            if (!Array.isArray(a)) return [];
            return a.map(x => String(x || '').trim().toLowerCase()).filter(Boolean);
        },
        _typeExt(name) {
            const n = String(name || '');
            const i = n.lastIndexOf('.');
            return i >= 0 ? n.slice(i + 1).toLowerCase() : '';
        },
        // MIME candidates for a file: the stored one AND the extension's. A stored
        // type can be generic (application/octet-stream) or wrong for the extension
        // (libmagic says text/plain for an SVG), so a pattern matches on either.
        _fileMimes(file) {
            const out = [];
            const m = file && (file.mime || (file.meta && file.meta.mime));
            if (typeof m === 'string' && m.indexOf('/') > 0) out.push(m.toLowerCase());
            const map = {
                jpg: 'image/jpeg', jpeg: 'image/jpeg', jfif: 'image/jpeg', png: 'image/png', gif: 'image/gif',
                webp: 'image/webp', avif: 'image/avif', svg: 'image/svg+xml', bmp: 'image/bmp', ico: 'image/x-icon',
                heic: 'image/heic', heif: 'image/heif', tif: 'image/tiff', tiff: 'image/tiff',
                mp4: 'video/mp4', m4v: 'video/x-m4v', webm: 'video/webm', mov: 'video/quicktime',
                mkv: 'video/x-matroska', avi: 'video/x-msvideo', ogv: 'video/ogg',
                mp3: 'audio/mpeg', m4a: 'audio/mp4', wav: 'audio/wav', ogg: 'audio/ogg', oga: 'audio/ogg',
                flac: 'audio/flac', aac: 'audio/aac', opus: 'audio/opus',
                pdf: 'application/pdf', zip: 'application/zip', json: 'application/json', xml: 'application/xml',
                doc: 'application/msword',
                docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                xls: 'application/vnd.ms-excel',
                xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ppt: 'application/vnd.ms-powerpoint',
                pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                odt: 'application/vnd.oasis.opendocument.text',
                ods: 'application/vnd.oasis.opendocument.spreadsheet',
                odp: 'application/vnd.oasis.opendocument.presentation',
                rtf: 'application/rtf', gz: 'application/gzip', tar: 'application/x-tar', '7z': 'application/x-7z-compressed',
                txt: 'text/plain', csv: 'text/csv', html: 'text/html', htm: 'text/html', md: 'text/markdown', css: 'text/css'
            };
            const em = map[this._typeExt(file && file.name)];
            if (em && out.indexOf(em) < 0) out.push(em);
            return out;
        },
        // allowedTypes narrows SELECTION in picker mode only; browser mode is never
        // restricted. Folders always pass (navigation); files must match one entry.
        _typeAllowed(file) {
            const list = this._allowedTypeList();
            if (!list.length || !file || file.type === 'dir') return true;
            if (!this.config || this.config.mode !== 'picker') return true;
            const ext = this._typeExt(file.name);
            const mimes = this._fileMimes(file);
            return list.some(t => {
                if (t.indexOf('/') >= 0) {
                    return mimes.some(m => t.slice(-2) === '/*' ? m.indexOf(t.slice(0, -1)) === 0 : m === t);
                }
                return ext !== '' && ext === t.replace(/^\*?\./, '');
            });
        },
        // Value for <input type=file accept>.
        get uploadAccept() {
            if (!this.config || this.config.mode !== 'picker') return '';
            return this._allowedTypeList().map(t => t.indexOf('/') >= 0 || t.charAt(0) === '.' ? t : '.' + t.replace(/^\*\./, '')).join(',');
        },
        _refuseType(file) {
            this.showToast(this.t('error.type_not_allowed', { name: (file && file.name) || '' }), 'error', 4000);
        },
        // Several skipped files: name the first few.
        _refuseTypes(files) {
            const names = files.map(f => f.name || '').filter(Boolean);
            const shown = names.slice(0, 3).join(', ') + (names.length > 3 ? ', …' : '');
            this.showToast(this.t('error.type_not_allowed_many', { names: shown }), 'error', 5000);
        },
    };
}
