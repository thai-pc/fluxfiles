# Integration contract

What an integration (your backend, your front end, a plugin, an agent) can rely on
across FluxFiles releases, and what may change without notice. The details live in
the documents linked from each row; this page says which of them are a promise.

FluxFiles packages are versioned on their own (`core-v…`, `laravel-v…`,
`wordpress-v…`, `react-v…`, `node-v…`, `python-v…`, `mcp-v…`) and follow
[Semantic Versioning](https://semver.org/) for everything in the **Stable** table.

## Stable

A breaking change to anything below happens only in a **major** release of the
package that owns it, after a deprecation (see [Changing the contract](#changing-the-contract)).
Minor releases only **add**: a new claim (off or inert by default), route, event,
error code, optional field, hook, command or tool.

| Surface | What is covered | Reference |
|---|---|---|
| JWT claims | Every claim's name, type, default and meaning. A claim that is off keeps its feature off. | [CONFIG.md §2](CONFIG.md#2-jwt-claims) |
| Server env vars | Every `FLUXFILES_*` variable, its default and meaning. | [CONFIG.md §4](CONFIG.md#4-server-env-vars-server-wide) |
| REST API | Each route's method and path, its parameters, the response envelope `{data, error, error_code, error_params}`, and the HTTP status of each documented error. | [API.md](../guides/API.md) |
| Error codes | The `error_code` strings and their `error_params` names. Every code core throws has a translated `error.<code>` message in all 16 locales (CI-guarded). Clients may branch on a code; the English `error` text may change. | [`lang/en.json`](../../packages/core/lang/en.json) (`error` section) |
| iframe ↔ host messages | The message types `FM_READY`, `FM_CONFIG`, `FM_SELECT`, `FM_EVENT`, `FM_COMMAND`, `FM_CLOSE`, `FM_THEME`, `FM_TOKEN_REFRESH`, `FM_TOKEN_UPDATED`, `FM_TOKEN_FAILED`; the documented payload fields; the `FM_EVENT` event names (`upload:done`, `trash:done`, `move:done`, `auth:expired`, …). Every message carries `source: 'fluxfiles'` and `v: 1`; `v` is the version of the message contract and only a breaking change to a message raises it. The `FM_READY` payload is `{ locale, capabilities, caps }`: `capabilities` names the file operations, `caps` the host messages this UI understands (`config`, `command`, `theme`, `token`), so a host can tell whether e.g. `FM_TOKEN_UPDATED` will be heard (`caps` is absent before core 1.17). | [GUIDE.md: SDK events and commands](../guides/GUIDE.md#sdk-events) |
| JS SDK and wrappers | `FluxFiles.open/close/on/navigate/setDisk/refresh/search/crossCopy/crossMove/aiTag/setLocale/updateToken` and their options; the documented props and events of `@fluxfiles/react`, `@fluxfiles/vue` and the editor plugins (CKEditor 4/5, TinyMCE, Summernote). | [GUIDE.md: Embed](../guides/GUIDE.md), each package README |
| Token helpers | The one-options-array form of `fluxfiles_token()` (PHP), the Laravel manager, `@fluxfiles/node` and `fluxfiles-token` (Python): option names, the `claims` escape hatch, role presets. | [CONFIG.md §1](CONFIG.md#1-how-to-set-claims--one-options-object) |
| WordPress | The actions and filters `fluxfiles_api_boot`, `fluxfiles_loaded`, `fluxfiles_rest_routes`, `fluxfiles_token_overrides`, `fluxfiles_required_capability`, `fluxfiles_license`, `fluxfiles_module_paths`, `fluxfiles_storage_base`, `fluxfiles_frame_ancestors`, `fluxfiles_replace_picker`, `fluxfiles_enable_offload`, `fluxfiles_delete_storage`, `fluxfiles_mail_transport`, `fluxfiles_edition_presets`, `fluxfiles_admin_sections`, `fluxfiles_import_rate_limit`, `fluxfiles_rate_limit_{read,write,stream,img,thumb}`, `fluxfiles_activation_max_sites`, `fluxfiles_activation_budget_seconds`, `fluxfiles_nginx_probe`, `fluxfiles_nginx_storage_notice`; the REST namespace `fluxfiles/v1`; the `wp fluxfiles` CLI commands. | [WordPress README](../../packages/wordpress/README.md) |
| Laravel | The `config/fluxfiles.php` keys, the `ClaimsResolver` interface, the route names and middleware, and the Artisan commands `fluxfiles:doctor`, `fluxfiles:seed`, `fluxfiles:migrate-json-to-db`, `fluxfiles:notify-run`. | [Laravel README](../../packages/laravel/README.md) |
| Core CLI | `fluxfiles serve`, `about`, `doctor`, `license status/refresh`, `update`, `install`, `activate`, `index`, `notify:run` and their documented flags and exit codes. | [ACTIVATE.md](../guides/ACTIVATE.md), [GUIDE.md](../guides/GUIDE.md) |
| MCP server | The tool names `list_files`, `search_files`, `get_file_info`, `get_download_link`, `read_text_file`, `write_text_file`, `create_folder`, `move_to_trash`, `storage_usage` and their input fields. | [MCP README](../../packages/mcp/README.md) |
| Storage layout | Where user files go, and that metadata, trash and the audit log travel with them under `_fluxfiles/` (JSON backend) or in your own database (`db` backend, through its migrations). | [METADATA-STORAGE-DESIGN.md](METADATA-STORAGE-DESIGN.md) |

## Not covered (internal)

These may change in any release. Do not build on them.

- PHP classes and their methods (`FileManager`, `DiskManager`, the metadata
  handlers, …), except the entry points named above. A paid module uses the versioned module API (`ModuleHost` and the capability interfaces, level 2 since core 2.0; see [MODULE-CONTRACT-DESIGN.md](../design/MODULE-CONTRACT-DESIGN.md)), which is for module authors and is not part of the contract above.
- The UI's markup, CSS class names, the Alpine.js component and its state, and the
  layout of `fm.js`. Theme through the documented claims (`accent_color`,
  `brand_name`, `brand_logo_url`, `about`) and `FM_THEME`.
- The byte format of the files under `_fluxfiles/` (indexes, trash manifest, audit
  log) and the `db` backend's table layout. Use the API, the CLI or the migrations,
  never the files or tables directly.
- Exact English error and log messages (branch on `error_code`), timings, rate-limit
  bucket keys, and the order of entries a list returns unless the route documents a sort.
- Anything marked *experimental* or *internal* where it is documented.

## UI modules

**Experimental.** Not part of the stable contract: the definition fields, the
rules below and the return value may change in any release until FluxFiles' other
module UIs use `register()` too.

`window.FluxFilesUI.register(def)` declares per-file actions whose panel is loaded
the first time it is used. It lives in the manager page itself (the iframe), not in
the host page: it is not the `FluxFiles` SDK and no `postMessage` reaches it.
FluxFiles registers its own module UIs through it (AI Vision, OCR, virus scan, backup).

```js
FluxFilesUI.register({
  id: 'ocr',            // unique
  module: 'ocr',        // server module id
  claim: 'allow_ocr',   // the token claim that turns it on
  chunk: 'mod-ocr',     // a UI chunk this FluxFiles build ships
  actions: [{
    id: 'ocr',          // unique; built-in action ids ('delete', 'rename', ...) are taken
    label: 'ocr.title', // translation key, shown as plain text; must be a boot key (see below)
    icon: 'ocr',        // optional
    perm: 'write',      // 'read' | 'write' | 'delete', or a list: all are required
    extensions: ['png', 'jpg'],   // optional, lowercase; omitted = any file
    target: 'file',     // optional: 'file' (default) or 'dir'; no `extensions` with 'dir'
    needsOtherDisk: false,        // optional: only when the token has a second disk
  }],
});
```

- An action is offered on **files**, or on folders with `target: 'dir'` (context menu,
  phone action sheet, detail panel), when the gate is on, the token holds `perm`, the
  extension matches and, with `needsOtherDisk`, there is another disk. The gate is
  on when the token carries `claim` and the server can serve `module`. Otherwise
  nothing is shown for it and the chunk is never requested. The server enforces its
  own checks in every case; this only decides what the UI offers.
- `label` is shown before the chunk loads, so it has to be one of the strings the
  page carries: any key outside `I18n::LAZY_NAMESPACES`, or one listed there for its
  namespace. The rest of such a namespace arrives with the chunk. `register()` still
  accepts a definition with another key, and logs a console warning that names it.
- Ids and `module` are lowercase letters, digits and `-`; `claim` is an `allow_*`
  claim. A definition that breaks any rule, or that has a field not listed above
  (in the definition or in an action), is refused as a whole: `register()` returns
  `false` and logs a console warning. It returns `true` otherwise and never throws.
- Register while the manager page is loading, before the manager starts. A later
  registration is accepted, but a menu or detail panel already on screen is not
  repainted for it.
- `chunk` is a **name**, checked against the list of chunks built into this version.
  `register()` reads no URL, markup or function, so it cannot load anything from
  elsewhere or add HTML to the page, and it needs no change to your CSP.

**Not supported yet:** UI shipped by a third party or by a module package.

The shipped chunk names, the icon names (an unknown one gets a generic icon), where
an action sits among the built-in ones, how a chunk is written
(`FluxFilesUI.__define`) and every other `FluxFilesUI` member are internal.

## Changing the contract

1. **Deprecate in a minor release.** The `Deprecated` section of
   [CHANGELOG.md](../../CHANGELOG.md) names the item and its replacement. Where the
   code can tell, it also logs a one-time warning (PHP `Log::warn`, the browser
   console, or the CLI's stderr).
2. **Keep it working** for at least one further minor release.
3. **Remove it only in the next major**, listed in that release's upgrade notes
   (`UPGRADE-<major>.md`).

**Security exception.** A security fix may tighten behaviour in a patch release
(for example, clamping an unbounded parameter or refusing an unsafe value) when
keeping the old behaviour would leave users exposed. Such a change is listed under
`Security` in the changelog with what an integration may notice.

**Adapters follow core.** The Laravel and WordPress adapters declare the core
version they need (`fluxfiles/fluxfiles` in their `composer.json`). CI runs each one
against that floor, so an adapter never relies on a core API newer than it declares.
