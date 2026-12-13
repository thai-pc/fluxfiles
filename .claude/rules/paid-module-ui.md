---
paths:
  - "packages/core/assets/src/**"
  - "packages/core/assets/src/main.js"
  - "packages/core/assets/src/core/*.js"
  - "packages/core/public/index.html"
---

**Operator UI for paid modules** (behaviour in `assets/src/main.js` + `assets/src/core/*.js`; the gates and Share/Intake panels are in `core/sharing.js`) — all behind the same `proGate('allow_x', '<module>')` three-state treatment (hidden / locked teaser / on): Share, Intake, Versioning, **AI Vision** (modal for bg_remove/upscale/smart_crop + detail-panel/context-menu/action-sheet entries; `canAiVisionFile()` mirrors `ImageOptimizer::isImage()`'s raster set, no SVG), **OCR** (language picker, copy, "save as caption"), **Virus** ("uploads are scanned" note, per-batch clean-scan toast, on-demand "Scan for viruses" → `POST /api/fm/virus/scan`), **Backup** (folder → another of the token's disks, copied/skipped/errors summary), **Audit export** (inside the Activity panel, plus "Integrity check" → `/fixity/check` and "Verify log" → `/audit/verify`), **Legal hold** (place/release, plus "Retention" → `/retention/run` when the token carries `retention_rules`). C2PA, Webhooks and DLP remain engine-only (API/config, no UI); SSO adds only the "Sign in with SSO" button.

**Registered UI modules** (experimental, not a stable contract yet: `docs/reference/INTEGRATION-CONTRACT.md` "UI modules"): OCR no longer lives in `core/*.js`. It is declared with `FluxFilesUI.register()` in `core/modules.js` (`lib/modules.js` validates: data only, `chunk` must be a stamped name) and implemented in `features/mod-ocr/` (`__define` with `open(item, disk)` / `close()`). `openModule(id, item)` captures the disk at click time, lets only the newest click open and is cancelled by `_leaveDisk()`; the panel binds to `ocrDisk` and drops late answers by `_ocrSeq`. A `{ slot: id }` entry in the action tables pins the menu position. Move the next module the same way; only the `on` gate state offers an action (a `locked` module adds no teaser of its own).
