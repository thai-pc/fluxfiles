// Token payload decoding (memoised) and disk resolution.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function tokenPayload(_tokenPayloadCache) {
    return {
        // Utility
        // Pick the disk(s) to open from what the host asked for AND what the token allows.
        // Hosts and adapters (SDK, React, Vue) send disk 'local' / disks ['local'] when the
        // integrator passes nothing, and `?token=` alone implied 'local' too, so a token
        // scoped to e.g. ['r2'] opened on 'local' and got "Access denied to this storage
        // disk". A requested disk the token does not grant would be refused by the server
        // anyway, so fall back to the token's first disk. An opaque/claim-less token keeps
        // the request as is (the server's default is ['local']).
        _resolveDisks(requestedDisk, requestedList) {
            const own = this._tokenPayload().disks;
            const asked = Array.isArray(requestedList) ? requestedList.filter(Boolean) : [];
            if (!Array.isArray(own) || !own.length) {
                const list = asked.length ? asked : ['local'];
                return { disk: requestedDisk || list[0], disks: list };
            }
            let list = asked.filter(d => own.includes(d));
            if (!list.length) list = own.slice();
            const disk = (requestedDisk && own.includes(requestedDisk)) ? requestedDisk : list[0];
            if (!list.includes(disk)) list.unshift(disk);
            return { disk, disks: list };
        },
        _tokenPayload() {
            if (_tokenPayloadCache.token === this.token) return _tokenPayloadCache.payload;
            const payload = Object.freeze(this._decodeTokenPayload());
            _tokenPayloadCache.token = this.token;
            _tokenPayloadCache.payload = payload;
            return payload;
        },

        _decodeTokenPayload() {
            try {
                const seg = (this.token || '').split('.')[1] || '';
                const b64 = seg.replace(/-/g, '+').replace(/_/g, '/');
                const pad = b64.length % 4 ? '='.repeat(4 - (b64.length % 4)) : '';
                // atob() yields one char per byte; decode as UTF-8 (Node/jose emit raw UTF-8).
                const bin = atob(b64 + pad);
                const bytes = Uint8Array.from(bin, (c) => c.charCodeAt(0));
                return JSON.parse(new TextDecoder().decode(bytes)) || {};
            } catch (_) {
                return {};
            }
        },
    };
}
