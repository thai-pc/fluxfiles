// Upload, resumable (tus) and chunked transfer.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function upload() {
    return {
        // Upload

        // Effective per-file upload cap shown in the drop zone: the boot/URL maxUploadMb,
        // else the token's max_upload claim (what the server enforces), else the 10 MB default.
        get uploadMaxLabel() {
            const c = this.config && this.config.maxUploadMb;
            const t = parseInt(this._tokenPayload().max_upload, 10);
            return ((c > 0 ? c : (t > 0 ? t : 10))) + 'MB';
        },

        get uploadsAreScanned() { return this.tokenAllows('allow_virus_scan', false); },

        // Run one upload request, waiting out the server's per-minute write limit.
        // Only that request is repeated, so a multipart upload keeps its parts.
        // A rejected request is not counted by the limiter, so waiting is enough.
        async _retryRateLimited(request) {
            const session = this._sessionScope();
            for (let attempt = 1; ; attempt++) {
                try {
                    return await request();
                } catch (err) {
                    if (!err || err.code !== 'rate_limited' || attempt > 5) throw err;
                    for (let left = Math.min(err.retryAfter || 60, 120); left > 0; left--) {
                        this.uploadWait = left;
                        await new Promise((z) => setTimeout(z, 1000));
                    }
                    this.uploadWait = 0;
                    // Another user or tenant signed in during the wait: do not send it as them.
                    if (this._sessionScope() !== session) throw new Error('Session expired');
                }
            }
        },

        async uploadFiles(fileList) {
            if (!fileList || fileList.length === 0) return;
            let files = Array.from(fileList);

            // allowedTypes in picker mode (UI convenience; dropped files bypass the input's accept).
            const typeBad = files.filter(f => !this._typeAllowed({ name: f.name, mime: f.type, type: 'file' }));
            if (typeBad.length) {
                this._refuseTypes(typeBad);
                files = files.filter(f => !typeBad.includes(f));
                if (files.length === 0) return;
            }

            // Client-side size guard (MB). The server also enforces max_upload, but
            // checking here avoids uploading bytes that will be rejected with 413.
            const maxMb = (this.config && typeof this.config.maxUploadMb === 'number')
                ? this.config.maxUploadMb : 0;
            if (maxMb > 0) {
                const tooBig = files.filter(f => f.size > maxMb * 1024 * 1024);
                if (tooBig.length) {
                    this.showToast(this.t('error.upload_too_large', { max: maxMb + 'MB' }), 'error', 4000);
                    files = files.filter(f => f.size <= maxMb * 1024 * 1024);
                }
                if (files.length === 0) return;
            }

            // Client-side file-count guard. The server enforces the true total under
            // the prefix; this catches an oversized batch early. Cap the batch to
            // maxFiles so a single drop of too many files is rejected up front.
            const maxFiles = (this.config && typeof this.config.maxFiles === 'number')
                ? this.config.maxFiles : 0;
            if (maxFiles > 0 && files.length > maxFiles) {
                this.showToast(this.t('error.too_many_files', { max: maxFiles }), 'error', 4000);
                files = files.slice(0, maxFiles);
            }

            const total = files.length;
            // The destination is fixed for the whole batch: it can run for minutes
            // (rate-limit waits) while the user browses to another folder.
            const disk = this.currentDisk;
            const path = this.currentPath;
            const driver = this.diskDriver;
            const session = this._sessionScope();

            this.uploading = true;
            this.uploadProgress = 0;
            this.uploadTotal = total;

            // Overall % = (fully-done files + current file's byte fraction) / total.
            const setOverall = (index, frac) => {
                this.uploadProgress = Math.min(100, Math.round(((index + frac) / total) * 100));
            };

            let succeeded = 0;
            let autoSavedBytes = 0; // bytes the server auto-optimized away on upload
            let scannedClean = 0;   // uploads the server virus-scanned and found clean
            let aiFailCode = '';    // first auto-tag failure code of this batch (one toast, not N)
            for (let i = 0; i < total; i++) {
                // Another user or tenant signed in: the files still queued are not theirs.
                if (this._sessionScope() !== session) break;
                const file = files[i];
                this.uploadCurrentIndex = i + 1;
                this.uploadCurrentName = file.name;
                this.uploadPhase = 'uploading';
                setOverall(i, 0);

                try {
                    const onFrac = (frac) => {
                        // Bytes done but awaiting the response → server is processing
                        // (e.g. generating WebP variants for images).
                        this.uploadPhase = frac >= 1 ? 'processing' : 'uploading';
                        setOverall(i, Math.max(0, Math.min(1, frac)));
                    };

                    let res = null;
                    const plain = () => this._retryRateLimited(() => this.uploadOne(file, disk, path, onFrac));
                    if (file.size > 10 * 1024 * 1024 && disk !== 'local' && driver === 's3' && this.tokenAllows('allow_chunk_upload', true)) {
                        res = await this.chunkUpload(file, disk, path, onFrac);
                    } else if (file.size > 8 * 1024 * 1024) {
                        // Resumable (tus) for local/SFTP: no PHP post_max_size ceiling and a
                        // dropped connection resumes. null → this server has no tus endpoint
                        // (e.g. an older core, or a Laravel/WordPress proxy) → plain upload.
                        res = await this.tusUpload(file, disk, path, onFrac);
                        if (res === null) res = await plain();
                    } else {
                        res = await plain();
                    }
                    // Server auto-optimized the image on upload (paid module) → tally savings.
                    if (res && res.optimized && res.saved_bytes > 0) autoSavedBytes += res.saved_bytes;
                    if (res && res.virus_scanned) scannedClean++;
                    if (res && res.ai_error && !aiFailCode) aiFailCode = String(res.ai_error);

                    succeeded++;
                    setOverall(i + 1, 0); // snap to the file boundary
                    this.postMessage('FM_EVENT', { event: 'upload:done', name: file.name });
                } catch (err) {
                    console.error('FluxFiles: Upload failed', file.name, err);
                    this.showToast((err && err.message) || this.t('error.generic'), 'error', 4000);
                    // Still advance the bar so it reflects items processed, not just succeeded.
                    setOverall(i + 1, 0);
                }
            }

            this.uploading = false;
            this.uploadProgress = 0;
            this.uploadCurrentName = '';
            this.uploadCurrentIndex = 0;
            this.uploadTotal = 0;
            this.uploadPhase = 'uploading';
            if (scannedClean > 0 && autoSavedBytes === 0) {
                this.showToast(this.t('virus.uploads_clean', { count: scannedClean }), 'success');
            }
            if (autoSavedBytes > 0) {
                this.showToast(
                    this.t('optimize.auto_saved', { size: this.formatSize(autoSavedBytes) })
                        || ('Optimized — saved ' + this.formatSize(autoSavedBytes)),
                    'success'
                );
            }
            // Last, so it is not overwritten by the success toasts above (single toast slot).
            if (aiFailCode) {
                const k = 'error.' + aiFailCode;
                const m = this.t(k);
                this.showToast(this.t('ai_test.upload_failed', { message: m === k ? aiFailCode : m }), 'info', 5000);
            }
            this.loadFiles();
            this.scheduleQuotaRefresh();    // uploads go through XHR, not api()
        },

        // ── Resumable upload (tus 1.0 core + creation/termination) ─────────────
        // Sequential PATCH chunks; on a network error, 409 (offset drift) or 5xx it
        // asks the server where it got to (HEAD) and resumes; a 413 from a proxy's
        // body-size limit halves the chunk. Returns the finished file (from the
        // X-FluxFiles-Result header), or null when the server has no tus endpoint.
        async tusUpload(file, disk, path, onFrac, _isRetry = false) {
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
            });
            if (created.status === 404 || created.status === 405 || created.status === 501) return null;
            if (created.status === 401 && !_isRetry && await this._handleTokenExpired()) {
                return this.tusUpload(file, disk, path, onFrac, true);
            }
            if (created.status !== 201) throw await fail(created);
            const url = this.joinUrl(created.headers.get('Location'));

            let offset = 0;
            let chunk = 5 * 1024 * 1024;
            let retries = 0;
            while (offset < file.size) {
                let r = null;
                try {
                    r = await fetch(url, {
                        method: 'PATCH',
                        headers: hdrs({ 'Content-Type': 'application/offset+octet-stream', 'Upload-Offset': String(offset) }),
                        body: file.slice(offset, offset + chunk),
                    });
                } catch (_) {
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
                const head = await fetch(url, { method: 'HEAD', headers: hdrs() }).catch(() => null);
                if (head && head.status === 200) offset = parseInt(head.headers.get('Upload-Offset') || '0', 10);
            }
            return {};
        },

        // Single-file upload over XHR so we get real byte-level upload progress
        // (fetch() can't report upload progress). Mirrors api()'s 401 token-refresh
        // retry and i18n error-code mapping.
        uploadOne(file, disk, path, onProgress, _isRetry = false) {
            return new Promise((resolve, reject) => {
                const form = new FormData();
                form.append('disk', disk);
                form.append('path', path);
                form.append('file', file);

                const xhr = new XMLHttpRequest();
                xhr.open('POST', this.joinUrl('/api/fm/upload'));
                xhr.setRequestHeader('Authorization', 'Bearer ' + this.token);

                xhr.upload.onprogress = (e) => {
                    if (e.lengthComputable && onProgress) onProgress(e.loaded / e.total);
                };
                // Whole body sent → hand off to the server (variant generation, etc.).
                xhr.upload.onload = () => { if (onProgress) onProgress(1); };

                xhr.onerror = () => reject(new Error(this.t('error.generic') || 'Upload failed'));
                xhr.onload = async () => {
                    // 401 → coalesced token refresh + single retry, like api().
                    if (xhr.status === 401 && !_isRetry) {
                        const refreshed = await this._handleTokenExpired();
                        if (refreshed) {
                            try { resolve(await this.uploadOne(file, disk, path, onProgress, true)); }
                            catch (e) { reject(e); }
                        } else {
                            reject(new Error('Session expired'));
                        }
                        return;
                    }

                    let json = null;
                    try { json = JSON.parse(xhr.responseText); } catch (_) {}

                    if (xhr.status >= 200 && xhr.status < 300 && json && !json.error) {
                        this._refreshAttempts = 0;
                        resolve(json.data);
                        return;
                    }

                    // Prefer i18n error code, fall back to raw message.
                    let msg = null;
                    if (json && json.error_code) {
                        msg = this.t('error.' + json.error_code, json.error_params || {});
                        if (msg === 'error.' + json.error_code) msg = null;
                    }
                    const err = new Error(msg || (json && json.error) || ('HTTP ' + xhr.status));
                    if (xhr.status === 429) {
                        err.code = (json && json.error_code) || null;
                        err.retryAfter = parseInt(xhr.getResponseHeader('Retry-After') || '0', 10);
                    }
                    reject(err);
                };

                xhr.send(form);
            });
        },

        handleDrop(event) {
            event.preventDefault();
            this.dragActive = false;
            const files = event.dataTransfer?.files;
            if (files) this.uploadFiles(files);
        },

        triggerUpload() {
            this.$refs.fileInput?.click();
        },

        handleFileInput(event) {
            this.uploadFiles(event.target.files);
            event.target.value = '';
        },

        // Chunk upload for large files (>10MB) on S3/R2
        async chunkUpload(file, disk, path, onProgress) {
            const CHUNK_SIZE = 5 * 1024 * 1024; // 5MB
            const MAX_CONCURRENT = 3;
            let key = (path ? path + '/' : '') + file.name;

            // Initiate multipart upload
            const initData = await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/init', { disk, path: key, size: file.size }));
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
                const presignData = await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/presign', {
                    disk, key, upload_id: uploadId, part_number: partNumber, size: file.size
                }));

                // Upload chunk directly to S3/R2 — retry a couple of times on a
                // transient failure before giving up. Without checking res.ok, a
                // failed PUT (e.g. a 403 from an expired presigned URL, or a proxy
                // error page) still had its null ETag pushed into `parts`, and
                // chunk/complete would report the upload as done with a missing or
                // corrupt part.
                let res, lastErr;
                for (let attempt = 1; attempt <= 3; attempt++) {
                    try {
                        res = await fetch(presignData.url, { method: 'PUT', body: chunk });
                        if (res.ok) { lastErr = null; break; }
                        lastErr = new Error(`Part ${partNumber} upload failed (HTTP ${res.status})`);
                    } catch (err) {
                        res = null;
                        lastErr = err;
                    }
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
                await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/complete', {
                    disk, key, upload_id: uploadId, parts
                }));

                return true;
            } catch (err) {
                // Abort on failure
                try {
                    await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/abort', { disk, key, upload_id: uploadId }));
                } catch (_) {}
                throw err;
            }
        },
    };
}
