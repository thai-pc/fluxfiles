// Chunk "large-upload": resumable (tus) and S3/R2 multipart uploads. Loaded on the first large
// file (core/upload.js uploadFiles). Built by scripts/build-ui.sh into assets/ui/large-upload.min.js.
// A failed load fails that file: it is never sent as a plain upload instead.
window.FluxFilesUI.__define('large-upload', {
    methods: {
        // ── Resumable upload (tus 1.0 core + creation/termination) ─────────────
        // Sequential PATCH chunks; on a network error, 409 (offset drift) or 5xx it
        // asks the server where it got to (HEAD) and resumes; a 413 from a proxy's
        // body-size limit halves the chunk. Returns the finished file (from the
        // X-FluxFiles-Result header), or null when the server has no tus endpoint.
        // `session` is the batch's _sessionScope(): nothing is sent or resumed once it changed.
        // `signal` is the user's cancel: it aborts the request in flight and the upload is
        // terminated on the server (tus DELETE), so no partial file is left staged.
        async tusUpload(file, disk, path, onFrac, session, signal, _isRetry = false) {
            const alive = () => { signal.throwIfAborted(); this._assertSession(session); };
            const b64 = (str) => btoa(unescape(encodeURIComponent(str)));
            const hdrs = (extra = {}) => ({ 'Authorization': 'Bearer ' + this.token, 'Tus-Resumable': '1.0.0', ...extra });
            const fail = async (r) => {
                let json = null;
                try { json = await r.json(); } catch (_) { /* tus statuses carry no body */ }
                let msg = json && json.error_code ? this.t('error.' + json.error_code, json.error_params || {}) : null;
                if (json && msg === 'error.' + json.error_code) msg = null;
                const err = new Error(msg || (json && json.error) || ('HTTP ' + r.status));
                err.code = json && json.error_code;
                return err;
            };

            // Only creation counts against the write limit (PATCH has its own bucket).
            // A 429 without Retry-After (too many unfinished uploads) is not waited out.
            const created = await this._retryRateLimited(async () => {
                alive();
                // Not aborted in flight: a cancel lets creation finish, then terminates it below
                // (no half-created upload left staged).
                const r = await fetch(this.joinUrl('/api/fm/tus'), {
                    method: 'POST',
                    headers: hdrs({
                        'Upload-Length': String(file.size),
                        'Upload-Metadata': 'filename ' + b64(file.name) + ',path ' + b64(path || '') + ',disk ' + b64(disk),
                    }),
                });
                if (r.status === 429) {
                    const err = await fail(r);
                    err.retryAfter = parseInt(r.headers.get('Retry-After') || '0', 10);
                    if (!err.retryAfter) err.code = null;
                    throw err;
                }
                return r;
            }, signal);
            if (created.status === 404 || created.status === 405 || created.status === 501) return null;
            if (created.status === 401 && !_isRetry && await this._handleTokenExpired()) {
                return this.tusUpload(file, disk, path, onFrac, session, signal, true);
            }
            if (created.status !== 201) throw await fail(created);
            const url = this.joinUrl(created.headers.get('Location'));
            const st = { last: false };   // the final chunk is out: the server may be finishing the file
            try {
                return await this._tusSend(url, file, onFrac, signal, alive, hdrs, fail, st);
            } catch (err) {
                if (!signal.aborted) throw err;
                // Cancelled: terminate the upload. 423 (finalizing) or 404 (already finalized) after the
                // final chunk went out means the server finished the file anyway: report it as uploaded.
                const del = await fetch(url, { method: 'DELETE', headers: hdrs() }).catch(() => null);
                if (st.last && del && (del.status === 423 || del.status === 404)) return {};
                throw err;
            }
        },

        async _tusSend(url, file, onFrac, signal, alive, hdrs, fail, st) {
            let offset = 0;
            let chunk = 5 * 1024 * 1024;
            let retries = 0;
            while (offset < file.size) {
                alive();
                let r = null;
                // The final chunk: from here the server finishes the file, so it can no longer be cancelled.
                if (offset + chunk >= file.size) { st.last = true; onFrac(1); }
                try {
                    r = await fetch(url, {
                        method: 'PATCH',
                        headers: hdrs({ 'Content-Type': 'application/offset+octet-stream', 'Upload-Offset': String(offset) }),
                        body: file.slice(offset, offset + chunk),
                        signal,
                    });
                } catch (_) {
                    alive();
                    r = null; // network drop — resync below
                }
                if (r && r.status === 204) {
                    offset = parseInt(r.headers.get('Upload-Offset') || '0', 10);
                    onFrac(file.size ? offset / file.size : 1);
                    retries = 0;
                    if (offset >= file.size) {
                        const done = r.headers.get('X-FluxFiles-Result');
                        return done ? JSON.parse(decodeURIComponent(escape(atob(done)))) : {};
                    }
                    continue;
                }
                if (r && r.status === 413 && chunk > 256 * 1024) { chunk = Math.floor(chunk / 2); continue; }
                if (r && r.status === 401 && await this._handleTokenExpired()) continue;
                if (r && r.status >= 400 && r.status < 500 && ![409, 423].includes(r.status)) throw await fail(r);
                if (++retries > 5) throw (r ? await fail(r) : new Error(this.t('error.generic')));
                await new Promise((z) => setTimeout(z, 500 * retries));
                alive();
                const head = await fetch(url, { method: 'HEAD', headers: hdrs(), signal }).catch(() => null);
                if (head && head.status === 200) offset = parseInt(head.headers.get('Upload-Offset') || '0', 10);
            }
            return {};
        },

        // Chunk upload for large files (>10MB) on S3/R2
        async chunkUpload(file, disk, path, onProgress, session, signal) {
            const CHUNK_SIZE = 5 * 1024 * 1024; // 5MB
            const MAX_CONCURRENT = 3;
            let key = (path ? path + '/' : '') + file.name;
            // Every API call checks that the account that started the batch is still signed in.
            // A cancel (signal) stops them all except the abort call that cleans up after it.
            // `sig` interrupts a rate-limit wait; `req` aborts the request itself (the init call is not
            // aborted in flight, so no upload id is lost before it can be aborted).
            const send = (url, body, sig = signal, req = sig) => this._retryRateLimited(() => {
                this._assertSession(session);
                return this.api('POST', url, body, false, req);
            }, sig);

            // Initiate multipart upload
            const initData = await send('/api/fm/chunk/init', { disk, path: key, size: file.size }, signal, null);
            const uploadId = initData.upload_id;
            key = initData.key || key;
            const totalParts = Math.ceil(file.size / CHUNK_SIZE);

            const parts = [];
            let completedParts = 0;

            // Upload chunks with concurrency limit
            const uploadPart = async (partNumber) => {
                const start = (partNumber - 1) * CHUNK_SIZE;
                const end = Math.min(start + CHUNK_SIZE, file.size);
                const chunk = file.slice(start, end);

                // Get presigned URL for this part
                const presignData = await send('/api/fm/chunk/presign', {
                    disk, key, upload_id: uploadId, part_number: partNumber, size: file.size
                });

                // Upload chunk directly to S3/R2 — retry a couple of times on a
                // transient failure before giving up. Without checking res.ok, a
                // failed PUT (e.g. a 403 from an expired presigned URL, or a proxy
                // error page) still had its null ETag pushed into `parts`, and
                // chunk/complete would report the upload as done with a missing or
                // corrupt part.
                let res, lastErr;
                for (let attempt = 1; attempt <= 3; attempt++) {
                    this._assertSession(session);
                    signal.throwIfAborted();
                    try {
                        res = await fetch(presignData.url, { method: 'PUT', body: chunk, signal });
                        if (res.ok) { lastErr = null; break; }
                        lastErr = new Error(`Part ${partNumber} upload failed (HTTP ${res.status})`);
                    } catch (err) {
                        res = null;
                        lastErr = err;
                    }
                    if (signal.aborted) throw lastErr;
                    if (attempt < 3) await new Promise(r => setTimeout(r, 500 * attempt));
                }
                if (lastErr) throw lastErr;

                completedParts++;
                if (onProgress) onProgress(completedParts / totalParts);

                return {
                    PartNumber: partNumber,
                    ETag: res.headers.get('ETag')
                };
            };

            try {
                signal.throwIfAborted();   // cancelled while the init call was out: abort it below
                // Process in batches of MAX_CONCURRENT
                for (let i = 0; i < totalParts; i += MAX_CONCURRENT) {
                    const batch = [];
                    for (let j = i; j < Math.min(i + MAX_CONCURRENT, totalParts); j++) {
                        batch.push(uploadPart(j + 1));
                    }
                    const results = await Promise.all(batch);
                    parts.push(...results);
                }

                // Complete the multipart upload
                await send('/api/fm/chunk/complete', {
                    disk, key, upload_id: uploadId, parts
                });

                return true;
            } catch (err) {
                // Abort on failure
                try {
                    // Skipped after an account switch (send() refuses): the parts are left to the bucket's lifecycle rule.
                    await send('/api/fm/chunk/abort', { disk, key, upload_id: uploadId }, null);
                } catch (_) {}
                throw err;
            }
        },
    },
});
