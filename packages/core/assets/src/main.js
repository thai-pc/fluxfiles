// SOURCE of assets/fm.js and assets/fm.min.js. The page serves the generated,
// committed IIFE bundles, NOT this file. After editing run
// `bash scripts/build-ui.sh` and commit the result (CI's "UI assets are fresh" job
// fails otherwise). FLUXFILES_DEBUG=1 serves the readable (unminified) fm.js.

import { compose } from './lib/compose.js';
import { createEnv, FM_COLLATOR } from './core/env.js';
import { state } from './core/state.js';
import { i18n } from './core/i18n.js';
import { boot } from './core/boot.js';
import { api } from './core/api.js';
import { list } from './core/list.js';
import { tree } from './core/tree.js';
import { dnd } from './core/dnd.js';
import { nav } from './core/nav.js';
import { urls } from './core/urls.js';
import { picker } from './core/picker.js';
import { selection } from './core/selection.js';
import { menu } from './core/menu.js';
import { actions, CORE_ACTION_IDS } from './actions/registry.js';
import { moduleUi, registerBuiltinModules } from './core/modules.js';
import { createModules } from './lib/modules.js';
import { upload } from './core/upload.js';
import { fileops } from './core/fileops.js';
import { imageedit } from './core/imageedit.js';
import { hostCommands } from './core/host.js';
import { tokenGetters } from './core/token.js';
import { diagnostics } from './core/diagnostics.js';
import { trashImport } from './core/trash.js';
import { moduleDialogs } from './core/moddialogs.js';
import { listview } from './core/listview.js';
import { usageAdmin } from './core/usage.js';
import { sharing } from './core/sharing.js';
import { tools } from './core/tools.js';
import { tokenPayload } from './core/tokenpayload.js';
import { editorState, editor } from './core/editor.js';
import { lightbox, pdfViewer } from './core/lightbox.js';
import { zipOptimize } from './core/zip.js';
import { quota } from './core/quota.js';
import { features } from './core/features.js';
import { createLoader } from './lib/loader.js';

// Base URL of the assets/ directory this very file was served from. The lazy
// loader (lib/loader.js, chunks and the vendored CodeMirror) fetches vendored copies relative to it rather
// than hardcoding '../assets/vendor': under the Laravel and WordPress proxies
// fm.js is served from an absolute route, where a '../' relative to the *page*
// resolves somewhere else entirely. `document.currentScript` is evaluated while
// this file is being parsed, so it is still the <script> tag that loaded us.
const FM_SCRIPT_SRC = (document.currentScript && document.currentScript.src) || '';
const FM_ASSETS_BASE = (function () {
    try {
        const src = FM_SCRIPT_SRC;
        if (src) {
            // Strip the filename and any ?v= cache-buster.
            return new URL('.', src.split('?')[0]).href.replace(/\/$/, '');
        }
    } catch (e) { /* fall through */ }
    return '../assets';
})();

// Content hashes of the lazily loaded vendor trees (assets/vendor/<name>/). They are
// the ?v= of those files, so a vendor-only update changes the URL even when this
// file is unchanged (the long-lived `immutable` cache can't pin an old
// CodeMirror). Rewritten by scripts/build-ui.sh; tests/unit/test-vendor-ver.php
// fails when they no longer match the files.
const FM_VENDOR_VER = { codemirror: 'c85a77bda6' }; // vendor-ver

// Content hashes of the lazy UI chunks (assets/ui/<name>.min.js), the ?v= of their URL and
// the allow-list of chunk names. Rewritten by scripts/build-ui.sh (stamp-ver.mjs);
// tests/unit/test-vendor-ver.php fails when they no longer match the files.
const FM_CHUNK_VER = { 'about': 'ff0d1b5b51', 'audit': '383fbf87d0', 'chmod': 'f0429a752b', 'crop': 'f665437d22', 'doctor': '7af607f52b', 'editor': '8840bbd89f', 'embeds': '378ab87ad4', 'large-upload': '2862ecdfc0', 'legal-hold': '807de94dcc', 'link-create': 'e35893dc60', 'links': '32c6c8393f', 'mod-ai-vision': 'de219bb851', 'mod-backup': '3d7e1a761d', 'mod-ocr': '37359f2d17', 'mod-virus': '6eccb168a0', 'retention': '92beab6038', 'trash': '1feb690645', 'url-import': '321b8017e8', 'usage': '9696cc19b7', 'versions': '7064e47433', 'watermark': '6cc4ec8624', 'zip-optimize': '38f060421c' }; // chunk-ver
const FM_LOADER = createLoader({ scriptSrc: FM_SCRIPT_SRC, assetsBase: FM_ASSETS_BASE, ver: FM_CHUNK_VER, vendorVer: FM_VENDOR_VER });
// window.FluxFilesUI.register(), then FluxFiles' own module UIs through it.
const FM_MODULES = createModules(FM_CHUNK_VER, CORE_ACTION_IDS);
registerBuiltinModules();

// Decoded JWT payload, memoised per token string. Read by tokenAllows() and every
// *Gate getter during renders (26 call sites); kept outside the Alpine component so
// filling it never writes reactive state while a template is evaluating.
const _tokenPayloadCache = { token: null, payload: {} };

function fluxFilesApp() {
    const env = createEnv();

    // Parts keep the order the members had in the old single object literal. compose()
    // copies descriptors, so getters stay getters (see lib/compose.js).
    return compose({}, state(env), i18n(env), boot(env), api(env), list(env), tree(), dnd(), nav(), urls(), picker(), selection(env), menu(), actions(FM_MODULES), upload(), fileops(), imageedit(), hostCommands(), tokenPayload(_tokenPayloadCache), tokenGetters(), diagnostics(), trashImport(), moduleDialogs(), listview(env, FM_COLLATOR), usageAdmin(), sharing(), tools(), editorState(), lightbox(), pdfViewer(), zipOptimize(), editor(), quota(), features(FM_LOADER), moduleUi(env, FM_LOADER, FM_MODULES));
}

// The bundle is an IIFE, so expose the component factory that index.html
// references from x-data="fluxFilesApp()".
window.fluxFilesApp = fluxFilesApp;
