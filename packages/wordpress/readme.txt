=== FluxFiles ===
Contributors: thaipc
Tags: media library, media folders, amazon s3, cloudflare r2, offload media
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1.0
Stable tag: 2.0.12
License: MIT
License URI: https://opensource.org/licenses/MIT

Folder-based media & document library with cloud storage (Amazon S3, Cloudflare R2). Sandboxed: no access to WordPress files, no code uploads.

== Description ==

FluxFiles is a folder-based media and document library for WordPress with a modern browser UI. Keep your files in folders on your local disk, Amazon S3, Cloudflare R2 or your own SFTP server, and insert them into posts: what you pick is registered as a real WordPress attachment whose URL points at your storage, so it is served from your bucket or CDN instead of your web server.

**Features**

* Multi-storage: local disk, Amazon S3, Cloudflare R2 and your own SFTP server, all set up under Settings > FluxFiles
* A full-page file manager under **Media > FluxFiles**, for anyone who can upload files
* Folders, drag and drop and chunked uploads, rename, move, copy, a restorable Trash, and a built-in crop editor
* Image optimization with WebP variants (thumb, medium, large)
* Optional AI tagging and alt text with the provider of your choice (see External services)
* Full-text search across file names and metadata
* Duplicate finder, usage dashboard and quota
* 16 languages with right-to-left support, dark mode with auto-detection
* Shortcode `[fluxfiles]`, a "FluxFiles Image" block and a classic editor media button
* WordPress attachment bridge: files picked in FluxFiles appear in the media library, and their URLs (with a responsive `srcset` for images) are served from your storage
* Media offload: `wp fluxfiles migrate` moves existing Media Library attachments to a public S3/R2 bucket; deleting an attachment can optionally delete the stored file too
* WP-CLI: `wp fluxfiles seed` indexes files that already exist on a disk

**What FluxFiles can and cannot access**

FluxFiles manages the files in its **own storage area**. It is not a tool for browsing or editing your WordPress installation.

* **Its own sandbox only.** The local disk is a dedicated folder, `wp-content/uploads/fluxfiles/` (or `wp-content/fluxfiles/` on older installs). It is chosen automatically and cannot be changed from the admin screens. Only a site developer can move it, in code (the `FLUXFILES_STORAGE_DIR` constant or the `fluxfiles_storage_base` filter). FluxFiles cannot open, list or modify WordPress core, plugin or theme files, or `wp-config.php`. Every path is resolved inside the storage root: `..` segments are dropped, and an archive entry containing `..` is rejected.
* **No server-side code can be uploaded.** PHP and every other server-executed type (`php`, `phtml`, `phar`, `php3`, `php4`, `php5`, `php7`, `php8`, `pht`, `cgi`, `pl`, `py`, `rb`, `sh`, `asp`, `aspx`, `jsp`, and more), plus the files `.htaccess`, `.htpasswd`, `.user.ini` and `web.config`, are always refused, including as a middle extension such as `shell.php.jpg`. This built-in list applies to uploads, renames, moves, copies and archive extraction, and no setting can turn it off.
* **Archives are checked entry by entry.** Extracting a ZIP applies the same list, and the upload extension rules, to every file inside it before anything is written. An archive that contains a refused file is rejected as a whole, and hidden dot-files are skipped.
* **No active content for untrusted roles.** A user without the `unfiltered_html` capability can never upload HTML, SVG, XML, XSL, JavaScript or Flash files, the same rule WordPress applies to its own Media Library. On Apache, the plugin also writes a `.htaccess` into the storage folder that turns the PHP engine off there and serves stored HTML, SVG and XML as plain downloads. On nginx, the settings page shows the equivalent rules to add.
* **There is no terminal or shell access.**
* **There is no code or file-content editor in the WordPress plugin; stored files can be previewed and downloaded, never edited in place or executed.** Changing file permissions (`chmod`) is also disabled.
* **Nothing it stores is ever executed.** FluxFiles never includes, requires or evaluates a file from its storage area, and it contains no `eval`.
* **No code is downloaded.** The plugin never downloads or installs plugins, themes or executable code, and it has no updater of its own. Updates come from WordPress.org.
* **Permissions follow WordPress roles.** Read, upload, delete and admin actions are derived from the user's WordPress capabilities (Administrators and Editors manage all files, Authors only their own). Each multisite sub-site gets its own separate storage root.
* **External services are opt-in.** Amazon S3, Cloudflare R2, SFTP and AI tagging are contacted only when an administrator configures them (see External services).

The plugin is free and open source (MIT). Everything in this plugin works without a licence. Optional paid modules (share links, upload portals, compliance tools) are available for the self-hosted FluxFiles server; see [fluxfiles.thai-pc.com](https://fluxfiles.thai-pc.com).

== Installation ==

1. In WordPress go to **Plugins > Add New**, search for FluxFiles, then install and activate it. Or upload the ZIP under **Plugins > Add New > Upload Plugin**, or unzip it into `wp-content/plugins/fluxfiles/`.
2. Go to **Settings > FluxFiles** to choose your storage options and review the defaults.
3. Add the shortcode `[fluxfiles]` to a page or post, or use the "FluxFiles Image" block.

== External services ==

FluxFiles has no telemetry, and it makes no calls to any FluxFiles or vendor server (no update checks, no licence checks, no analytics). It contacts an outside service only when an administrator or developer configures one, as listed here.

= Amazon S3 =
When an administrator configures an S3 disk, FluxFiles sends the files you upload, their object keys and metadata tags to the S3 endpoint you set (and reads them back). The Bucket Doctor tool, run from the UI, sends small probe objects, a CORS check and a presign test to the same bucket. Amazon Web Services: [Service Terms](https://aws.amazon.com/service-terms/), [Privacy Notice](https://aws.amazon.com/privacy/).

= Cloudflare R2 =
When an administrator configures an R2 disk, the same data as for S3 goes to the R2 endpoint you set. Cloudflare: [Terms](https://www.cloudflare.com/terms/), [Privacy Policy](https://www.cloudflare.com/privacypolicy/).

= S3-compatible storage (MinIO, DigitalOcean Spaces, Wasabi, Backblaze B2 and similar) =
When an administrator sets a custom endpoint on the S3 disk, the same data as for Amazon S3 goes to that endpoint. The provider you chose is under its own terms and privacy policy.

= Your SFTP server =
Only when an administrator saves an SFTP host under Settings > FluxFiles > Cloud, or a developer mints a BYOB token for an SFTP server. File bytes and paths go to that server, which you operate. Pin the server's host key fingerprint in the same screen so the connection cannot be impersonated.

= AI tagging providers =
Only when an administrator selects a provider and enters its API key under Settings > FluxFiles > AI, and an image is then tagged: by hand, or for every upload if the administrator also switches on "Tag on upload" (off by default). FluxFiles sends a downscaled copy of the image (at most 1024 px), the prompt and your API key to the provider, and receives tags and alt text back. Supported providers, each under its own terms:

* Anthropic: [Commercial Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy Policy](https://www.anthropic.com/legal/privacy)
* OpenAI: [Terms](https://openai.com/policies/terms-of-use/), [Privacy Policy](https://openai.com/policies/privacy-policy/)
* Google Gemini: [API Terms](https://ai.google.dev/gemini-api/terms), [Privacy Policy](https://policies.google.com/privacy)
* OpenRouter: [Terms](https://openrouter.ai/terms), [Privacy Policy](https://openrouter.ai/privacy)
* Groq: [Terms](https://groq.com/terms-of-use/), [Privacy Policy](https://groq.com/privacy-policy/)
* Mistral AI: [Terms](https://mistral.ai/terms), [Privacy Policy](https://mistral.ai/terms#privacy-policy)
* xAI: [Terms](https://x.ai/legal/terms-of-service), [Privacy Policy](https://x.ai/legal/privacy-policy)
* A compatible or local endpoint that you run: your own terms.

= Connection tests and Site Health =
Only when an administrator uses them. The "Test connection" buttons under Settings > FluxFiles, and the two FluxFiles tests on Tools > Site Health, contact the services that administrator has configured: the S3, R2 or SFTP server (the test lists one item and writes nothing, or writes and deletes one small probe object for "Test connection") and the AI provider (the Site Health test only looks up the configured model and sends your API key; "Test connection" sends one tiny test image with your saved settings). The Site Health tests run only while an administrator has the Site Health screen open. They are not part of WordPress's scheduled (cron) Site Health check, so nothing is contacted in the background. The same terms and privacy policies as above apply.

= Your own site (protection check) =
When an administrator opens Settings > FluxFiles, the plugin sends a few HTTP GET requests to this site's own storage folder URL to check that the web server denies access to internal folders. They go to your own site only and carry no data. TLS verification follows WordPress's `https_local_ssl_verify` filter, as for WordPress's own loopback requests.

= URL import =
Only when the token allows it: FluxFiles makes an HTTP GET to the URL a user asks it to import. Requests to private and reserved addresses are refused.

= E-mail delivery providers =
E-mail notices (an upload-portal drop, a share-link download, a test e-mail) go through WordPress's own `wp_mail()` by default, so whatever mail setup the site already has delivers them and FluxFiles contacts no one itself. Only when a site owner sets `FLUXFILES_MAIL_TRANSPORT` (in `wp-config.php` or the environment) to one of the providers below does FluxFiles send each notice directly to that provider's API: the recipient addresses, the sender and reply-to addresses, the subject, the plain-text body (which can name the uploaded or downloaded files and the portal or share label) and your API key or AWS signature. Each provider is under its own terms:

* Resend: [Terms](https://resend.com/legal/terms-of-service), [Privacy Policy](https://resend.com/legal/privacy-policy)
* Postmark: [Terms](https://postmarkapp.com/terms-of-service), [Privacy Policy](https://postmarkapp.com/privacy-policy)
* Mailgun: [Terms](https://www.mailgun.com/legal/terms/), [Privacy Policy](https://www.mailgun.com/legal/privacy-policy/)
* Amazon SES: [Service Terms](https://aws.amazon.com/service-terms/), [Privacy Notice](https://aws.amazon.com/privacy/). FluxFiles signs the request with the standard AWS credential chain (the `AWS_*` environment variables, the shared credentials file, or, on AWS hosts, the instance or container role from the AWS metadata endpoint), so on such a host it may also contact that local metadata endpoint.

= Operator-run embeds =
Only when a developer sets `pdf_tools_url`, `office_url` or `esign_url`: the UI loads your own instance (Stirling-PDF, Collabora/OnlyOffice, DocuSeal) in an iframe. `office_url` and `esign_url` may receive the selected file's URL.

== Source & build ==

* Source code and issue tracker: https://github.com/thai-pc/fluxfiles (this plugin is `packages/wordpress`, the bundled file manager is `packages/core`, the browser SDK is `packages/sdk`).
* Build the plugin ZIP from a checkout with `bash scripts/build-wordpress.sh`. It needs PHP 8.1+, Composer, rsync and zip.
* `assets/fm.js` and `assets/fm.css` are the readable sources of `assets/fm.min.js` and `assets/fm.min.css`, which are produced by `bash scripts/build-ui.sh` (esbuild, minify only).
* `templates/ui-index.php` is generated from `packages/core/public/index.html` in the repository above: HTML comments and indentation are removed, and the script and style tags become WordPress `wp_print_*` calls.
* [Alpine.js](https://github.com/alpinejs/alpine) 3.15.12 ships unmodified as `assets/vendor/alpine/alpine.min.js`.
* PHP dependencies in `vendor/` are installed from `packages/core/composer.lock`; their licences ship in their folders. See `docs/THIRD-PARTY-NOTICES.md`.

== Using an existing upload directory ==

If you already have files in the local storage folder (`wp-content/uploads/fluxfiles/uploads/` on new installs, `wp-content/fluxfiles/uploads/` on older ones, or the path set with the `FLUXFILES_STORAGE_DIR` constant) from before the plugin was installed, listing and preview work out of the box. **Search** however relies on the FluxFiles metadata index (`_fluxfiles/index.json`) and the directory index (`_fluxfiles/dirs.json`), which are only written when content is created through the API.

To make pre-existing files and folders searchable, use the bundled WP-CLI command:

`# Dry run first — report what would be indexed, no writes
wp fluxfiles seed --disk=local --dry-run

# Apply
wp fluxfiles seed --disk=local

# Only a sub-tree
wp fluxfiles seed --disk=local --path=user_1

# Force re-index (overwrite any existing metadata)
wp fluxfiles seed --disk=local --overwrite`

The command walks the disk recursively (skipping the internal `_fluxfiles/` and `_variants/` folders). For each file it creates a metadata record with `title` derived from the filename. For each folder it updates `_fluxfiles/dirs.json` so folder search works. For S3/R2 disks with an existing bucket, pass `--disk=s3` or `--disk=r2`.

If you cannot use WP-CLI, trigger the same indexing by re-uploading files through the FluxFiles UI — new uploads register metadata automatically.

== Frequently Asked Questions ==

= Is this a file manager for my WordPress installation? =

No. FluxFiles only manages the files in its own storage folder, or in the S3/R2 bucket you connect. It cannot see or edit WordPress, plugin or theme files, it has no code or file-content editor, and it refuses PHP and other executable uploads. Think of it as a folder-based media and document library with cloud storage, not as a server file browser.

= Can I put two [fluxfiles] shortcodes on one page? =
No: the file manager runs in a single frame per page, so only the first one loads and later ones show a notice.

= How is this different from WP Offload Media? =
Both can serve your media from S3 or Cloudflare R2. WP Offload Media hooks into the normal Media Library upload and copies each upload to the bucket for you. FluxFiles works the other way round: you manage files in its own folder-based file manager, and the files you pick are registered as WordPress attachments that point at your storage. Offload needs a public bucket or CDN URL; private buckets and SFTP are not supported for it. `wp fluxfiles migrate` moves existing Media Library attachments to a bucket, and the plugin itself has no per-file limits or fees. If you want every Media Library upload mirrored automatically, check that this workflow fits before switching.

= How is this different from FileBird? =
FileBird adds folders to the native Media Library grid. FluxFiles does not change that grid: it has its own file manager (the `[fluxfiles]` shortcode, the "FluxFiles Image" block and an editor button) with folders, search, trash, a crop editor and multiple storage disks. Files you pick there show up in the Media Library as attachments, but you organise them in the FluxFiles screen, not by dragging items around the Media Library. If folders inside the Media Library grid are what you need, FileBird is built for that.

= What storage backends are supported? =

Local disk, AWS S3, Cloudflare R2 and SFTP, configured in Settings. You can configure multiple disks and allow users to switch between them. A developer can also mint a BYOB token that carries per-user SFTP server details.

= Does it require an external server? =

No. The plugin bundles the full FluxFiles backend. Everything runs within your WordPress installation.

= What PHP version is required? =

PHP **8.1 or higher** (Intervention Image v3 and the rest of `fluxfiles/fluxfiles`). Anything below 8.1 is not supported on the current release line.

= Can I use FluxFiles for my WordPress media library? =

Yes. Files picked through the FluxFiles UI register as real WordPress attachments — the media
library, `wp_get_attachment_url()`, and the Gutenberg block all see them, even though the bytes
live on S3/R2 or in FluxFiles' own local storage folder, not in WordPress's dated `uploads/YYYY/MM/` folders.

= Where does FluxFiles store my files? =
New installs use the "fluxfiles" folder inside your WordPress uploads folder (usually wp-content/uploads/fluxfiles/), which most hosts back up and keep across deployments. Sites that already had wp-content/fluxfiles/ keep it; nothing is moved when you update. You can choose another location with the FLUXFILES_STORAGE_DIR constant in wp-config.php or the fluxfiles_storage_base filter. Because FluxFiles stores the location, not a full path, a moved or cloned site follows its own folders. Some media-cleaner plugins may list the files under uploads/fluxfiles as unused media; exclude that folder from them.

= Can I move an older wp-content/fluxfiles folder into uploads? =
Yes, by hand; FluxFiles never moves it for you, and Tools > Site Health shows these steps on sites that still use it. Back up the folder and turn on maintenance mode, then from the site root run `[ -e wp-content/uploads/fluxfiles ] || mv wp-content/fluxfiles wp-content/uploads/fluxfiles` and `wp eval 'update_site_option("fluxfiles_storage_base", "uploads");'`. The public URLs of files already inserted into content change from /wp-content/fluxfiles/ to /wp-content/uploads/fluxfiles/, so rewrite them with `wp search-replace '/wp-content/fluxfiles/' '/wp-content/uploads/fluxfiles/' --all-tables --dry-run` and the same with the JSON-escaped form `\/wp-content\/fluxfiles\/` (then without --dry-run; add --skip-tables for the plugin's own tables) and update any custom nginx rule. The plugin README has the full steps and how to go back.

= What happens to my data when I delete the plugin? =
By default deleting FluxFiles removes only its settings and rate-limit counters. Your files, their metadata, trash, audit log and legal-hold tables, and the secret key (it signs the audit log) are kept, so reinstalling picks everything up again. To remove everything, tick "Delete all FluxFiles data when the plugin is deleted" in Settings > FluxFiles before deleting the plugin. Then the database tables, the secret, the trash, the generated variants and the other FluxFiles bookkeeping in its storage folder (the `_fluxfiles/` and `_variants/` directories) are permanently removed. The files in the storage folder are never deleted, whoever put them there; remove the folder by hand if you no longer need them. At a custom location set with FLUXFILES_STORAGE_DIR or the fluxfiles_storage_base filter only the rate-limit counters are deleted, and files on S3, R2 or SFTP are never touched.

= Where are warnings logged? =

Operational warnings are written to the PHP error log only when `WP_DEBUG` / `WP_DEBUG_LOG` are enabled; with them off the plugin stays silent.

= My site runs on nginx. Is the uploads folder protected? =

Not automatically: the plugin writes `.htaccess` rules, which nginx ignores. The storage folder is `/wp-content/uploads/fluxfiles/` on new installs and `/wp-content/fluxfiles/` on older ones. While the local disk is public, the Plugins screen and Settings → FluxFiles show the nginx rules to add (no PHP execution, HTML/SVG/XML served inert, `_fluxfiles/` denied) — or turn on private local storage (Settings > FluxFiles) and deny the folder; the notice then shows the one-line rule. Independently of the server, users without the `unfiltered_html` capability can never upload HTML, SVG, XML, JavaScript or PHP files through FluxFiles.

== Screenshots ==

1. The file manager: folders, image thumbnails and PDF/video previews, with one-click switching between storage disks (local, S3-compatible, SFTP).
2. Image details panel with the built-in crop editor: free or fixed aspect ratios, then replace the original or save a copy.
3. Upload several files at once by drag and drop or the Upload button, with overall progress per batch.
4. Insert images from FluxFiles straight into the block editor with the "FluxFiles Image" block.

== Changelog ==

= 2.0.12 =
* Fix: two files with the same name uploaded at the same moment are now both kept; one could silently replace the other. Bundles FluxFiles core 2.0.12.

= 2.0.9 =
* Fix: the Watermark tab showed an empty logo box before a logo was chosen; in right-to-left languages the crop size read backwards. Bundles FluxFiles core 2.0.9.

= 2.0.8 =
* Hardening: a user-supplied (BYOB) storage with a public URL that is not http(s) is refused. Bundles FluxFiles core 2.0.8.

= 2.0.7 =
* Security: URL import and webhooks refuse a host name written in a form the server would rewrite before connecting (for example with %xx), which could reach an internal address. Bundles FluxFiles core 2.0.7.

= 2.0.6 =
* Fix: folders that only held large (multipart) uploads could be missing from folder search. Bundles FluxFiles core 2.0.6.

= 2.0.5 =
* Security: updated bundled libraries (phpseclib, Guzzle, jmespath) that had published advisories.
* Fix: on S3 or Cloudflare R2, a file uploaded into a folder while it was being renamed or moved could be deleted, and an interrupted folder move could not be repeated. Bundles FluxFiles core 2.0.5.

= 2.0.4 =
* Fix: in right-to-left languages file sizes read backwards and long file names lost their beginning; the selection count was not translated; on phones the selection bar could run off the screen. Bundles FluxFiles core 2.0.4.

= 2.0.3 =
* Fix: renaming or moving a large folder on S3 or Cloudflare R2 storage could stop halfway and leave the folder split between the old and the new name. Folders are now copied completely before the old files are removed, several files at a time (1100 files took 41 seconds on R2 instead of timing out). Bundles FluxFiles core 2.0.3.

= 2.0.2 =
* Fix: on Cloudflare R2, captions and titles written by older FluxFiles versions that mix plain words with accented ones (for example "Report Tiếng Việt final") were shown as raw encoded text. They now read correctly. Bundles FluxFiles core 2.0.2.

= 2.0.1 =
* Fix: downloading several files (or a folder) as a zip from SFTP or S3 storage could, after a brief storage hiccup, produce a cut-off archive with a success status. The first files are now opened before the download starts and a failed read is retried once. Bundles FluxFiles core 2.0.1.

= 2.0.0 =
* Major release: bundles FluxFiles core 2.0.0. Paid modules must be the level-2 builds the update server offers (run `fluxfiles update --all`); the removed module API level 1 and the `agency` edition name are the only breaking changes. See docs/guides/UPGRADE-2.0.md.

= 1.3.20 =
* Security: chunked-upload part signing is now written to the activity log, like the other chunk steps.
* Fix: on a tablet the open detail panel floats over the file list instead of squeezing it, and the licence panel points at the key field. Bundles FluxFiles core 1.24.0.

= 1.3.19 =
* Security: URL import refuses Unicode host names (their DNS pin was skipped), and the public placeholder secret from .env.example is refused. The audit list no longer loads the whole audit table for a scoped token, and parallel uploads into a new folder no longer fail on the DB backend.
* Fix: `?lang[]=` on the public UI route no longer throws, the shortcode `mode` is limited to picker or browser, and the block no longer reads an unset disk. Bundles FluxFiles core 1.22.0.

= 1.3.18 =
* Internal: tokens are now built by the bundled core's shared token builder, so a setting reaches the file manager the same way in every FluxFiles plugin. No change in behaviour. Bundles FluxFiles core 1.17.0.

= 1.3.17 =
* Fix: the file manager works again on sites with plain permalinks on Apache hosts that do not pass the Authorization header to PHP (CGI/FastCGI); every request used to answer 401.
* New: uploads can be cancelled (Cancel and Cancel all), and the browser asks before the page is left while an upload is running.
* New: the crop selection and the watermark follow a finger or pen as well as the mouse.
* Fix: a line break or another control character in a title, alt text, caption or tag no longer makes saving the details fail on S3 and R2.
* Fix: the UI's links to its own files are right with plain permalinks. Bundles FluxFiles core 1.16.0.

= 1.3.16 =
* New: Tools > Site Health tells sites that still keep their files in the older wp-content/fluxfiles folder how to move them to the uploads folder by hand. Nothing is moved automatically.
* Updates the bundled dotenv library to 5.8.1. Bundles FluxFiles core 1.15.0.

= 1.3.15 =
* Security: reserved file and folder names, and blocked file types, are matched more strictly.
* Security: legal holds apply to the file or folder itself and are matched more strictly.
* Fix: on S3 and R2, non-English titles, alt text, captions and tags are no longer read back as encoded text, long metadata no longer makes the save fail, and captions with line breaks can be saved. Do not edit metadata with an older version of the plugin after this update: long text could be cut.
* Fix: after switching account or disk, dialogs, uploads and late answers from the previous one are dropped.
* Improvement: the file manager loads less on first open; panels, editors and translations are fetched when used.
* Updates the bundled FluxFiles core to 1.15.0.

= 1.3.14 =
* Fix (data loss): saving a title, alt text or caption no longer erases the file's tags or the other fields that were not edited.
* Fix (data loss): the code editor and the permissions dialog can no longer write one file's content or mode into another, and switching files, disks or accounts while something is loading or saving no longer applies it to the wrong one.
* Fix (data loss): "Delete forever" and "Empty trash" now ask for confirmation.
* Fix: on S3 and R2, a failed metadata lookup is no longer treated as "no metadata", so an edit, copy or move cannot drop a file's owner and text. Long non-English titles are no longer cut in the middle of a character.
* Improvement: the file manager loads faster and stays responsive in large folders; less used panels are loaded when first opened.
* Security: updates the bundled phpseclib (used for SFTP) to 3.0.59 and Guzzle to 8.7.0, which fix published advisories.
* Updates the bundled FluxFiles core to 1.14.0.

= 1.3.13 =
* Fix: with database storage, a failed database statement is now reported instead of being silently lost, and a folder rename that fails halfway is rolled back instead of half-committed.
* Fix: with database storage, search and folder search leave out the names hidden by FLUXFILES_HIDDEN_NAMES, sizes and dimensions come back as numbers, and imported folders and audit entries are kept exactly as exported.
* Fix: the folder index treats every spelling of the internal `_fluxfiles` folder as internal, also on database storage.
* Improvement: the plugin now runs the same database code as the FluxFiles core, so its behaviour matches the standalone and Laravel versions.
* Fix: saving a title, caption or tags in a non-text form is now refused with a clear message instead of breaking search later.
* Updates the bundled FluxFiles core to 1.13.0.

= 1.3.12 =
* Security: with the database storage option, two cloud buckets given the same disk name no longer share file details, search results, trash, legal holds or the activity log. Each bucket's records are kept apart by its location. Records written for such a bucket before this update are not shown again; re-index the bucket if you need them.
* Security: request limits are counted per site and folder scope, so two tenants that both have a user with the same ID no longer share one budget. The default limits can now be set with FLUXFILES_RATE_LIMIT_READ / FLUXFILES_RATE_LIMIT_WRITE or the fluxfiles_rate_limit_read / fluxfiles_rate_limit_write filters.
* Security: a fluxfiles_token_overrides filter can no longer remove the check that ends a deleted or demoted user's session at once.
* Fix: unexpected errors are returned as the usual error message instead of a PHP error page, and an upload without a file shows a translated message.
* Fix: downloading a zip after the session expired now renews the session; a server error page is shown as a readable message.
* Updates the bundled FluxFiles core to 1.9.7.

= 1.3.11 =
* Improvement: the file manager hides the Share and Upload portal buttons when the paid module behind them is not installed or not licensed on this site, instead of showing a licence error to the person who clicks them.
* Improvement: when a licence is valid but its plan does not include a module, the error now says so (module_not_in_plan) instead of the generic "requires a valid license".
* Updates the bundled FluxFiles core to 1.9.1.

= 1.3.10 =
* Security: on a multisite network, only a super admin can change the FluxFiles secret. A site administrator could otherwise choose the secret, sign their own token, and upload an SVG or HTML file containing script under the main site's address. On a network where site administrators could have changed it before, a super admin should save a new secret on each site after updating (Settings > FluxFiles > Generate).
* Security: the block on uploading active content (HTML, SVG, XML, JavaScript) for users without the "unfiltered_html" capability is now checked on every request, not only when the token is issued. A token issued before a user was demoted, or signed outside the plugin, can no longer upload these types.
* Security: Editors no longer receive the "Audit" permission (activity log with IP addresses, legal holds, retention). As the settings page says, it is given to administrators only.
* Security: the uploads folder's .htaccess also forces file names with more than one extension (such as file.html.txt), .xht and .xsl files to download, and stops SVG files rendering as documents when the server lacks mod_headers. It is updated automatically.
* Security: with "Only own files" on, the plugin's database tables now compare user and storage names exactly (letter case included), so one user's records can no longer match another user whose name differs only in case. Existing tables are converted once on update.
* Security: chunked uploads to cloud storage are bounded by the declared file size; extra parts are refused and the unfinished upload is cleaned up.
* Security: files uploaded to cloud storage are stored with the type that matches their extension, and types that could run script are stored as downloads.
* Security: the uploads folder's protection files can no longer be deleted, renamed or replaced through the file manager.
* Security: a FluxFiles token stops working as soon as its WordPress user is deleted or loses the capability that issued it, instead of at its expiry.
* Security: the "send test notice" action is limited to 5 per minute.
* Updates the bundled FluxFiles core to 1.8.7.

= 1.3.9 =
* Security: a token that cannot see hidden files (names starting with a dot) can no longer read their metadata or legal-hold status, delete, trash or create them, remove a watermark from them, see them in the trash list, or see hidden folder names in the storage usage breakdown.
* Fix: the storage usage cache now tells apart different bring-your-own storage buckets that use the same disk name, so one bucket's figures are never shown for another.
* Lock files for cloud storage, image conversion and URL imports are now kept in the plugin's protected folder in uploads, not in the plugin folder or the temporary directory. A repeated-warning throttle now uses a transient instead of a file.
* The nginx protection notice no longer guesses the storage URL from the WordPress install path. It is shown only when the storage URL is known.
* Updates the bundled FluxFiles core to 1.8.5.

= 1.3.8 =
* Fix: activation works on every MySQL and MariaDB version WordPress supports. The tables no longer use JSON columns, and their indexes fit older servers. If a table cannot be created, an admin notice explains why and the plugin tries again later.
* Rate limits are kept in the plugin's own database table instead of files. Counter files left by earlier versions are removed on update.
* New installs keep their files under the uploads folder only. Sites that already used wp-content/fluxfiles keep it.
* The plugin no longer runs external programs. PDF compression and video/PDF thumbnails therefore stay off in the WordPress plugin.
* The plugin checks for 64-bit PHP and the PHP extensions it needs (GD, OpenSSL, mbstring, fileinfo, JSON). If any is missing, it shows a notice and does not load, so the site does not stop with an error.
* Site Health connection tests to your storage and AI provider run only while an administrator has the Site Health screen open, never in the background.
* Security hardening: settings, REST and database code paths follow the WordPress coding standards.
* Updates the bundled FluxFiles core to 1.8.4.

= 1.3.7 =
* Fix: on a phone, the Links list (share links and upload portals) shows each link as a card, so the label, dates and the Revoke button are all visible. Before, the table was wider than the screen and its columns were cut off.
* Updates the bundled FluxFiles core to 1.7.4.

= 1.3.6 =
* Fix: on a phone, search results are shown. The full-screen search box covered them, so a search never seemed to find anything.
* Fix: on a phone, the Trash (to restore a deleted file), Storage usage and the other tools from the top bar are in the "More" (⋮) menu. Before, they could not be opened at that screen width.
* Updates the bundled FluxFiles core to 1.7.3.

= 1.3.5 =
* Fix: the file manager uses the language you chose in your profile. It used the site language, so an admin who picked English on a site in another language got the file manager in the site language.
* Import from URL (when turned on): the limit on how many imports one user can run at once (3 by default) is now enforced.
* Updates the bundled FluxFiles core to 1.7.2.

= 1.3.4 =
* Faster browsing: large images without a stored thumbnail are shown as small resized images in the grid instead of full originals, and selecting an image no longer downloads the original in the background.
* Faster cloud folders: listing files on S3 or R2 that FluxFiles has not indexed yet takes less time, and thumbnails already loaded are reused when you open a folder again.
* Opening a PDF full screen no longer downloads the file twice at once.
* AVIF images are smaller. Thumbnails have their own, higher rate limit, so opening a large folder twice no longer leaves broken thumbnails.
* Fix: files in the trash count toward the storage limit, also in the storage meter.
* Fix: the bookkeeping on S3, R2 and SFTP storage is written under a lock, so simultaneous changes are not lost.
* Corrects two statements in this readme (SFTP setup and the 1.1.0 notes).
* Updates the bundled FluxFiles core to 1.7.1.

= 1.3.3 =
* Security: a user limited to their own folder can no longer rename that folder itself (doing so used to move all their files into a neighbouring folder).
* Security: a folder setting that contains ".." (for example "users/..") is refused instead of opening a higher folder.
* Security: the watermark logo is size-checked, so a tiny crafted image can no longer use up the server's memory.
* Security: for a user's own SFTP storage, the private key must be the key text itself, never a path to a file on the server.
* The file picker script bundled with the plugin is brought up to date with the FluxFiles SDK. It now only accepts messages from its own file manager window.
* Updates the bundled FluxFiles core to 1.6.6.

= 1.3.2 =
* Optimisation plugins that rewrite script or style tags (removing version query strings, forcing async, rewriting the tag) no longer affect the file manager page.

= 1.3.1 =
* The file manager page now loads its scripts and styles through WordPress (wp_register_script / wp_print_scripts) instead of hard-coded tags.
* Right-to-left languages (Arabic and others) now get the correct text direction and language in the file manager.
* Storage "Test connection" no longer waits for minutes on an unreachable endpoint: every check is time-limited.
* Smaller download: development files from bundled libraries are no longer included.

= 1.3.0 =
* New: "Test connection" on the AI settings tab. It sends one tiny test image with your saved settings and tells you exactly what is wrong (wrong API key, model retired or not found, model cannot read images, quota or rate limit, unreachable address) with a hint on how to fix it.
* New: the Cloud storage "Test connection" now runs a full checklist (read, write and delete a small test file, browser upload/CORS, upload links) and works before you enable the disk.
* New: two checks under Tools > Site Health, so WordPress warns you when a storage disk stops answering or your AI model is retired. The AI check only looks the model up and never sends an image, so it costs nothing.
* AI tagging errors now say what went wrong instead of a generic "AI service returned an error".
* Security: an AI base URL and a custom S3 endpoint are checked against private and local addresses when saved and again at call time; the R2 account ID must be a 32-character ID.

= 1.2.1 =
* Fix: AI tagging with Anthropic (Claude) failed when the Model field was left empty, because the default model had been retired by Anthropic. The default is now a current model. The OpenRouter default also moves to an alias that follows Google's latest Flash model.

= 1.2.0 =
* New Media > FluxFiles page: the full file manager inside wp-admin, without placing a shortcode on a page.
* SFTP settings: connect your own SFTP server as a disk (host, port, user, password or private key, root folder, host fingerprint pinning). The host is checked against private and local addresses unless you allow it in wp-config.php.
* AI tagging settings: choose a provider, enter your own API key, optional model and base URL, and optionally tag images on upload. Off until you configure it.
* Password, private key and API key fields are write-only: they are never shown again and are kept when left empty.
* The file manager's status bar and storage label are translated (16 languages), as is the client upload page of upload portals (with FluxFiles Pro).
* Notice e-mails show times in your site's time zone instead of UTC, and link to the new file manager page.
* Bundles FluxFiles core 1.5.0.

= 1.1.10 =
* Bundles FluxFiles core 1.4.2 and phpseclib 3.0.58 (security fix for encrypted SFTP keys).
* WordPress.org review fixes: the admin notices' and secret-field scripts are now enqueued files instead of inline `<script>` tags, and the settings use named sanitize callbacks.
* The nginx-storage and "no secret key" notices show only to administrators, only on the Plugins screen and the FluxFiles settings page, and can be dismissed (remembered per user).
* Request data is read through sanitizing helpers, and the HTTP calls go through WordPress's own HTTP API where possible.
* "External services" lists S3-compatible endpoints and states that the plugin calls no FluxFiles server.

= 1.1.9 =
* Bundles FluxFiles core 1.4.1.
* E-mail notices (FluxFiles Pro) read "1 file" or "3 files" instead of "file(s)", and a drop that arrives within one minute shows a single time instead of "between 16:36 and 16:36".

= 1.1.8 =
* Bundles FluxFiles core 1.4.0.
* Operator screen: an "E-mail me" switch and recipient picker when you create a share link or upload portal, a bell to mute or resume e-mails per link, and a "Send test e-mail" button (e-mail notices need FluxFiles Pro).
* Document requests (FluxFiles Pro): list the documents you need, set a due date and e-mail the portal link to your client. The checklist page, reminders and "all received" notes come from Pro.

= 1.1.7 =
* Bundles FluxFiles core 1.3.0.
* E-mail notices for upload portals and share links (FluxFiles Pro) are delivered through WordPress's own wp_mail(), so your SMTP plugin sends them. No mail settings are needed in FluxFiles. Developers can swap or disable the transport with the new `fluxfiles_mail_transport` filter, or name a provider with `FLUXFILES_MAIL_TRANSPORT` in wp-config.php.
* "External services" now lists the e-mail providers that are used only when you configure one.

= 1.1.6 =
* Bundles FluxFiles core 1.2.4.
* Internal classes renamed with the plugin's FluxFiles prefix (WordPress.org Plugin Check). No behaviour change.

= 1.1.5 =
* Bundles FluxFiles core 1.2.4.
* Fix: deleting, trashing, renaming or moving an image now also removes the resized copies FluxFiles had cached for it.
* Settings screen code cleanup (escaping, and the theme code sample now uses wp_enqueue_script).

= 1.1.4 =
* Bundles FluxFiles core 1.2.3.
* Fix: "From FluxFiles" in the WordPress media picker. The Image block no longer stays under a blank window, the classic editor's "Add Media" inserts the picked images (it inserted nothing), Gallery and "Add Media" take several files, and the button works in the Customizer.
* Fix: images picked from FluxFiles now behave as images everywhere in WordPress (featured images in themes, classic inserts, Customizer crops).
* Fix: Amazon S3 and Cloudflare R2 enabled in Settings can now be chosen in the file manager (only Local was offered).
* Fix: image previews and private-storage links work on sites that use plain permalinks.
* Fix: people who may not delete or rename files no longer see those buttons.
* New settings screen: tabs, a status summary, a storage connection test, show/hide and generate for secrets, and validation that stops a 0 or negative TTL, upload size or quota. The nginx notice now checks your server and disappears once the rules are in place.
* New setting: "Pick several files" for the FluxFiles button in the classic editor.

= 1.1.3 =
* Bundles FluxFiles core 1.2.1.
* The file-content editor, chmod and the terminal embed are disabled in the WordPress plugin; clarified what the plugin can and cannot access.

= 1.1.2 =
* Bundles FluxFiles core 1.2.0.
* Security: stricter handling of storage paths in the bundled development router.
* Internal groundwork for licence key renewal. No change in behaviour for the free plugin.

= 1.1.1 =
* Project links and the description now point at fluxfiles.thai-pc.com; the readme no longer mentions a separate WordPress add-on.
* Bundles FluxFiles core 1.1.8.

= 1.1.0 =
* Fix: on a multisite network, activating FluxFiles network-wide set up only the main site; every other site failed with "Unable to generate token". Network activation now initialises every existing site, new sites are set up when they are created, and a site that was missed is set up on its first request. Deleting the plugin cleans every site.
* Fix: "Delete all FluxFiles data" no longer deletes your files. It removes FluxFiles' own bookkeeping (trash, audit log, index, generated variants, protection files) and never the files in the storage folder, including files that were there before FluxFiles.
* Fix: on private local storage the block and the classic editor button no longer save a link that stops working after an hour. They explain that private files have no permanent link and insert nothing.
* New: Settings has a "Private local storage" switch. On Apache the folder is then denied; on nginx a notice shows the rule to add.
* The JWT secret and the S3/R2 secret keys are no longer written into the Settings page; leave the field empty to keep the stored value.
* Fix: two `[fluxfiles]` shortcodes on one page no longer silently replace each other; the second shows a notice (one file manager per page).
* Fix: file rate-limit counters are removed on uninstall; the block uses block API version 3 and no longer logs a React key warning; Contributors get a message that fits their role instead of "not configured"; Settings and shortcode messages are translatable.
* The plugin no longer checks for updates itself (a WordPress.org guideline).
* The paid modules (Share, Intake, versioning, webhooks, compliance tools) are no longer part of this plugin. It keeps every free feature and provides hooks for add-ons.
* Share and Intake links now use the site's REST URL (the old `public-link.php` entry point is gone).
* The code editor uses the CodeMirror bundled with WordPress instead of shipping its own copy.
* The ZIP is smaller: standalone-only files (entry point, licence and SSO code, tus server) and the AWS SDK services FluxFiles does not use are no longer included.
* Admin messages are translatable (text domain `fluxfiles`).

= 1.0.4 =
* Fix: on a multisite network, a Share or Intake link created while another site was active (inside `switch_to_blog()`) opened the wrong site and failed. Links now carry the creating site's id and always open that site.
* Fix: Share and Intake links now work on sites that use plain permalinks.

= 1.0.3 =
* Security: on a multisite network every site now has its own storage root, `wp-content/fluxfiles/sites/<blog_id>/`. Before, all sites shared one root with an empty token prefix, so a sub-site administrator or author could reach the other sites' files, index, audit log and trash. Single-site installs are unchanged.
* Security: `chmod` on an SFTP disk now respects `owner_only` for folders and refuses the root folder; `owner_only` tokens no longer get `allow_chmod` by default.
* Security: BYOB image URLs are no longer cacheable by shared caches; the SSRF guard also refuses documentation, benchmarking, multicast and reserved address ranges.
* Security: the bundled UI pages in `public/` can no longer be opened directly (deny `.htaccess` + 403 `index.php`; on nginx add a `deny all` location for that folder).
* `extract` returns the normalised destination folder instead of echoing the raw input.
* Multisite upgrade, in order (details in the plugin README, "Upgrading to 1.0.3 on multisite"): (1) pick the blog id that owned the files, usually 1; (2) enable maintenance mode and back up `wp-content/fluxfiles/`; (3) delete the freshly generated `fluxfiles/sites/<id>/uploads/_fluxfiles` so the legacy index and audit log win; (4) run `rsync -a fluxfiles/uploads/ fluxfiles/sites/<id>/uploads/`, check that `rsync -ain --checksum fluxfiles/uploads/ fluxfiles/sites/<id>/uploads/` prints nothing, then `rm -rf fluxfiles/uploads`; (5) per site, run `wp search-replace '/wp-content/fluxfiles/uploads/' '/wp-content/fluxfiles/sites/<id>/uploads/' --url=<site-url>` with `--dry-run` first (no `--network`); (6) run `wp fluxfiles seed --url=<site-url>` and leave maintenance mode. Do not `mv` the whole folder: the new one already exists.

= 1.0.2 =
* The `onSelect` payload now includes `created` and `modified` (unix seconds), as documented.

= 1.0.1 =
* Downloads and previews now work on BYOB SFTP disks. Their per-file links carry the disk config encrypted and last at most 30 minutes.
* Search, folder search, quota, usage and attachments now work on BYOB disks.
* `FLUXFILES_SSRF_ALLOW_HOSTS` now applies to the plugin, as a real env var or a `wp-config.php` constant, so an SFTP or S3 server on a private network can be reached.
* An image transform that hits a storage error now returns a plain 502.

= 1.0.0 =
* `/stream` and `/img` now run on core's shared media endpoint: the preview watermark overlay (`watermark_enabled`) works, X-Accel paths are encoded, and the rate limits default to core's (stream 300/min, img 120/min).
* In database storage mode the rate limiter now lives in the database too (new `fluxfiles_rate_limits` table, created on update).
* Audit entries for refused writes and 403s, the FileManager hook wiring and the database metadata handler now share code with core.

= 0.2.2 =
Bundles FluxFiles core **0.2.5**:
* **Trash / Restore** — deleting a file or folder now moves it (folders move the whole subtree) to a restorable trash instead of destroying it. A new **Trash** panel lets you restore, delete forever, or empty the trash. Permanent delete is still available via the API.

= 0.2.1 =
Bundles FluxFiles core **0.2.4**:
* **Bucket Doctor** — diagnose an S3/R2 disk (credentials, read/write/delete, presign, CORS, multipart) with IAM/CORS remediation; an in-app "Bucket health" panel for tokens that can write.
* **Activity log** with prefix-scoped audit and filters (requires the `audit` permission).
* A file's extension is now immutable across rename/move/copy (security), no flash of untranslated keys on load, and internal folders are excluded from search.

= 0.2.0 =
First public release. WordPress adapter for the FluxFiles file manager:
* Settings page, `[fluxfiles]` shortcode, and editor media button with iframe picker.
* REST proxy at `/wp-json/fluxfiles/v1/` with JWT bridged from the WordPress user.
* `wp fluxfiles seed` WP-CLI command — index pre-existing files/folders under `wp-content/fluxfiles/uploads/` (or any configured S3/R2 disk) so they appear in search.
* Local, AWS S3, and Cloudflare R2 storage; cursor-based pagination; 16 languages with RTL.
* Requires PHP 8.1+ (8.1–8.5 tested; keeping PHP patched is the host's job). Prefer installing from a ZIP that bundles `vendor/`.

== Upgrade Notice ==

= 2.0.12 =
Fixes same-named uploads made at the same moment overwriting each other. Bundles core 2.0.12.

= 2.0.9 =
Small interface fixes (watermark, crop). Bundles core 2.0.9.

= 2.0.8 =
Small hardening for user-supplied storage. Bundles core 2.0.8.

= 2.0.7 =
Security fix for URL import and webhooks. Update recommended.

= 2.0.6 =
Folder search now finds folders filled by large uploads. Includes the 2.0.5 security update.

= 2.0.5 =
Security update of bundled libraries, and a data-loss fix for folder moves on S3 and R2.

= 2.0.4 =
Fixes for right-to-left languages and for phones. Bundles core 2.0.4.

= 2.0.3 =
Large folder rename/move on S3 and R2 no longer risks a half-moved folder. Bundles core 2.0.3.

= 2.0.2 =
Fixes garbled old titles and captions on Cloudflare R2 storage. Bundles core 2.0.2.

= 2.0.1 =
More reliable zip downloads from SFTP/S3 storage. Bundles core 2.0.1.

= 2.0.0 =
Major release (core 2.0.0). If you use paid modules, update them first (they must be the level-2 builds); otherwise nothing changes.

= 1.3.20 =
Small hardening and tablet layout fixes. Bundles core 1.24.0.

= 1.3.19 =
Security hardening from our latest audit (URL import, the public placeholder secret) plus three small fixes. Bundles core 1.22.0.

= 1.3.18 =
Internal clean-up of how access tokens are built; no change in behaviour. Bundles core 1.17.0.

= 1.3.17 =
Fixes 401 errors on sites with plain permalinks on Apache (CGI/FastCGI), and adds upload cancel, touch drag in the image editors and a fix for control characters in S3/R2 metadata. Bundles core 1.16.0.

= 1.3.16 =
Adds a Site Health note for sites still using the older wp-content/fluxfiles folder and updates the bundled dotenv library. Bundles core 1.15.0.

= 1.3.15 =
Security update: stricter matching of reserved names and legal holds. Fixes non-English file details on S3/R2 (do not edit them with an older version afterwards). Bundles core 1.15.0.

= 1.3.14 =
Fixes data loss: metadata saves erasing tags, editor and permissions writes landing on the wrong file, and unconfirmed permanent delete. Security updates for phpseclib and Guzzle. Bundles core 1.14.0.

= 1.3.13 =
Database storage reports failed statements and rolls back a half-finished folder rename, and its search hides the configured hidden names. Bundles FluxFiles core 1.13.0.

= 1.3.12 =
Security update: database storage keeps each cloud bucket's records apart, request limits are counted per tenant, and a token filter can no longer remove the deleted-user check. Bundles FluxFiles core 1.9.7.

= 1.3.11 =
Paid-module buttons are hidden when the module is not available on this site, and licence errors are clearer. Bundles FluxFiles core 1.9.1.

= 1.3.10 =
Security update: on multisite only a super admin can change the secret, active-content upload limits are checked on every request, Editors no longer get the Audit permission, and database owner checks are case-exact. Multisite: generate a new secret on each site after updating.

= 1.3.9 =
Hidden files stay hidden on every route, and lock files move into the plugin's uploads folder. No change to your files or settings.

= 1.3.8 =
Database tables now work on older MySQL/MariaDB versions, and rate limits move from files to the database. No change to your files or settings.

= 1.3.7 =
The Links list is readable on phones. No change to your files or settings.

= 1.3.6 =
Fixes search and the Trash on phones. No change to your files or settings.

= 1.3.5 =
The file manager follows the language in your user profile. No change to your files or settings.

= 1.3.4 =
Faster image and cloud browsing. Trashed files now count toward a storage limit, so a user close to the limit may need to empty the trash. No change to your files or settings.

= 1.3.3 =
Security update: fixes four issues found in a security audit (folder rename, folder settings, watermark logo size, SFTP keys). Recommended for all sites. No change to your files or settings.

= 1.3.2 =
Keeps the file manager working next to optimisation plugins that rewrite script tags. No change to your files or settings.

= 1.3.1 =
Fixes right-to-left languages in the file manager and makes the storage test time-limited. No change to your files or settings.

= 1.3.0 =
Adds connection tests and Site Health checks. If your AI base URL or S3 endpoint points at a local or private address (for example Ollama or MinIO on the same server), add that host to FLUXFILES_SSRF_ALLOW_HOSTS in wp-config.php.

= 1.2.1 =
Fixes AI tagging with Claude when no model is set (the old default model was retired). No change to your files or settings.

= 1.2.0 =
Adds a Media > FluxFiles page and SFTP and AI tagging settings. Existing settings and files are unchanged.

= 1.1.10 =
Review fixes: scripts are enqueued, admin notices are dismissible and limited to relevant screens. No change to your files or settings.

= 1.1.9 =
Bundles core 1.4.1: clearer wording in the FluxFiles Pro notice e-mails. No change for sites without Pro.

= 1.1.8 =
Bundles core 1.4.0: e-mail notice controls on the file manager screen and document requests for FluxFiles Pro. No change for sites without Pro.

= 1.1.7 =
Bundles core 1.3.0. E-mail notices for FluxFiles Pro go through your site's own mail (wp_mail). No change for sites without Pro.

= 1.1.6 =
Code-naming cleanup requested by the WordPress.org Plugin Check. No behaviour change.

= 1.1.5 =
Removes resized copies of images you delete or trash, and tidies the settings screen code. Recommended for everyone on 1.1.4.

= 1.1.4 =
Fixes inserting files through the WordPress media picker, lets S3 and R2 be chosen in the file manager, and brings a clearer settings screen. Recommended for everyone.

= 1.1.3 =
Disables the file-content editor, chmod and the terminal embed, and documents what the plugin can and cannot access. Files can still be previewed and downloaded.

= 1.1.2 =
Updates the bundled FluxFiles core to 1.2.0, with storage path hardening. No change in behaviour for the free plugin.

= 1.1.1 =
Updated project links; no functional change from 1.1.0.

= 1.1.0 =
Share, Intake and the compliance tools are no longer part of this plugin. The free file manager is unchanged. Multisite network activation now sets up every site, and deleting data leaves your files alone.

= 1.0.4 =
Share and Intake links now open the site that created them on multisite, and work with plain permalinks. No action needed.

= 1.0.3 =
Security release. Multisite: files now live in wp-content/fluxfiles/sites/<blog_id>/uploads/ and existing ones must be moved. Follow "Upgrading to 1.0.3 on multisite" in the plugin README (and the 1.0.3 changelog entry). Single sites: no action.

= 1.0.2 =
Adds `created`/`modified` to the file-select payload.

= 1.0.1 =
Fixes BYOB SFTP downloads and previews, BYOB search and quota, and the private-network allow-list.

= 1.0.0 =
Preview watermarks now work through the plugin. Database-mode sites get a new rate-limit table on update.

= 0.2.2 =
Bundles FluxFiles core 0.2.5 — deletes now go to a restorable Trash (files and folders). Install from the release ZIP that includes `vendor/`.

= 0.2.1 =
Bundles FluxFiles core 0.2.4 (Bucket Doctor, activity log, extension immutability). Install from the release ZIP that includes `vendor/`, or rebuild with `composer install --no-dev`.

= 0.2.0 =
Requires **PHP 8.1+** and a build that includes `vendor/` (release ZIP or run `composer install --no-dev` before deploying). Review settings after activation.
