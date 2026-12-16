// Upload. Resumable (tus) and S3/R2 multipart transfer are the lazy chunk features/large-upload.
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

        _assertSession(session) {
            if (this._sessionScope() !== session) throw new Error('Session expired');
        },

        // Run one upload request, waiting out the server's per-minute write limit.
        // Only that request is repeated, so a multipart upload keeps its parts.
        // A rejected request is not counted by the limiter, so waiting is enough.
        async _retryRateLimited(request, signal) {
            const session = this._sessionScope();
            for (let attempt = 1; ; attempt++) {
                try {
                    return await request();
                } catch (err) {
                    if (!err || err.code !== 'rate_limited' || attempt > 5) throw err;
                    for (let left = Math.min(err.retryAfter || 60, 120); left > 0 && !(signal && signal.aborted); left--) {
                        this.uploadWait = left;
                        await new Promise((z) => setTimeout(z, 1000));
                    }
                    this.uploadWait = 0;
                    if (signal) signal.throwIfAborted();   // cancelled while waiting
                    // Another user or tenant signed in during the wait: do not send it as them.
                    this._assertSession(session);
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

            // Cancel: `batch.ctl` aborts the file being sent, `batch.stop` also drops the queue.
            // A browser leave prompt while this batch runs (not otherwise).
            const batch = { stop: false, ctl: null };
            (this._uploadBatches ||= new Set()).add(batch);
            const leaveGuard = (e) => { e.preventDefault(); e.returnValue = ''; };
            window.addEventListener('beforeunload', leaveGuard);
            this.postMessage('FM_EVENT', { event: 'upload:start', total });

            // Overall % = (fully-done files + current file's byte fraction) / total.
            const setOverall = (index, frac) => {
                this.uploadProgress = Math.min(100, Math.round(((index + frac) / total) * 100));
            };

            let succeeded = 0;
            let autoSavedBytes = 0; // bytes the server auto-optimized away on upload
            let scannedClean = 0;   // uploads the server virus-scanned and found clean
            let aiFailCode = '';    // first auto-tag failure code of this batch (one toast, not N)
            const cancelled = [];   // names of files cancelled by the user (not failures)
            try {
                for (let i = 0; i < total; i++) {
                    // Another user or tenant signed in: the files still queued are not theirs.
                    if (this._sessionScope() !== session) break;
                    if (batch.stop) { cancelled.push(...files.slice(i).map((f) => f.name)); break; }
                    const file = files[i];
                    const signal = (batch.ctl = new AbortController()).signal;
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

                        const multipart = file.size > 10 * 1024 * 1024 && disk !== 'local' && driver === 's3' && this.tokenAllows('allow_chunk_upload', true);
                        // The code for large files is a lazy chunk. A failed load fails this file.
                        if (multipart || file.size > 8 * 1024 * 1024) {
                            if (!await this.ensureFeature('large-upload', ['tusUpload', 'chunkUpload'])) throw new Error(this.t('error.feature_load_failed'));
                            if (this._sessionScope() !== session) break;
                        }

                        let res = null;
                        const plain = () => this._retryRateLimited(() => this.uploadOne(file, disk, path, onFrac, false, signal), signal);
                        if (multipart) {
                            res = await this.chunkUpload(file, disk, path, onFrac, session, signal);
                        } else if (file.size > 8 * 1024 * 1024) {
                            // Resumable (tus) for local/SFTP: no PHP post_max_size ceiling and a
                            // dropped connection resumes. null → this server has no tus endpoint
                            // (e.g. an older core, or a Laravel/WordPress proxy) → plain upload.
                            res = await this.tusUpload(file, disk, path, onFrac, session, signal);
                            if (res === null) {
                                this._assertSession(session);   // the answer may have crossed a user switch
                                res = await plain();
                            }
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
                        if (signal.aborted) {
                            // Cancelled by the user: shown as cancelled, never as a failure.
                            cancelled.push(file.name);
                            setOverall(i + 1, 0);
                            continue;
                        }
                        console.error('FluxFiles: Upload failed', file.name, err);
                        this.showToast((err && err.message) || this.t('error.generic'), 'error', 4000);
                        // Still advance the bar so it reflects items processed, not just succeeded.
                        setOverall(i + 1, 0);
                    }
                }
            } finally {
                // Always: the leave prompt off, the batch forgotten, the bar closed (a throw must not strand them).
                window.removeEventListener('beforeunload', leaveGuard);
                this._uploadBatches.delete(batch);
                // The focused Cancel button leaves with the bar: hand focus to the drop zone.
                const had = document.activeElement && document.activeElement.classList.contains('ff-upload-cancel');
                this.postMessage('FM_EVENT', { event: 'upload:end', cancelled: cancelled.length });
                this.uploading = this._uploadBatches.size > 0;
                if (had) this.$nextTick(() => this.$refs.dropzone && this.$refs.dropzone.focus());
            }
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
            if (cancelled.length) {
                this.showToast(cancelled.length === 1
                    ? this.t('upload.cancelled', { name: cancelled[0] })
                    : this.t('upload.cancelled_many', { count: cancelled.length }), 'info', 4000);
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

        // Single-file upload over XHR so we get real byte-level upload progress
        // (fetch() can't report upload progress). Mirrors api()'s 401 token-refresh
        // retry and i18n error-code mapping.
        uploadOne(file, disk, path, onProgress, _isRetry = false, signal = undefined) {
            const session = this._sessionScope();   // the account this file is sent as
            return new Promise((resolve, reject) => {
                if (signal) signal.throwIfAborted();
                const form = new FormData();
                form.append('disk', disk);
                form.append('path', path);
                form.append('file', file);

                const xhr = new XMLHttpRequest();
                xhr.open('POST', this.joinUrl('/api/fm/upload'));
                Object.entries(this._authHdr()).forEach(([k, v]) => xhr.setRequestHeader(k, v));

                xhr.upload.onprogress = (e) => {
                    if (e.lengthComputable && onProgress) onProgress(e.loaded / e.total);
                };
                // Whole body sent → hand off to the server (variant generation, etc.).
                xhr.upload.onload = () => { if (onProgress) onProgress(1); };

                if (signal) {
                    signal.addEventListener('abort', () => xhr.abort(), { once: true });
                    xhr.onabort = () => reject(signal.reason);
                }
                xhr.onerror = () => reject(new Error(this.t('error.generic') || 'Upload failed'));
                xhr.onload = async () => {
                    // 401 → coalesced token refresh + single retry, like api().
                    if (xhr.status === 401 && !_isRetry) {
                        const refreshed = this._sessionScope() === session && await this._handleTokenExpired();
                        if (refreshed) {
                            try { resolve(await this.uploadOne(file, disk, path, onProgress, true, signal)); }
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

        // Cancel button: this file (`all` false) or it and every file still queued. Once the whole
        // body is sent (phase 'processing') the server is finishing the file, so that one is let
        // through; the rest of the queue is still dropped.
        cancelUpload(all = false) {
            for (const b of this._uploadBatches || []) {
                if (all) b.stop = true;
                if (this.uploadPhase !== 'processing' && b.ctl) b.ctl.abort();
            }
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
    };
}
