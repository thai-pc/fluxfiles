# FluxFiles for Vue / Nuxt

[![npm](https://img.shields.io/npm/v/@fluxfiles/vue?color=42b883)](https://www.npmjs.com/package/@fluxfiles/vue)

Vue 3 components and composables for [FluxFiles](https://github.com/thai-pc/fluxfiles) — a standalone, embeddable file manager with multi-storage support (Local, AWS S3, Cloudflare R2, SFTP).

## Requirements

- Vue 3.3+
- A running **FluxFiles core service** — the backend that serves the file-manager UI and performs the storage operations (the PHP app in `packages/core`, e.g. via the Docker image). This package is a thin client; `endpoint` points at it.
- A user **token**, minted server-side. Your own backend can be anything: use [`@fluxfiles/node`](https://www.npmjs.com/package/@fluxfiles/node) to issue tokens from Node/Nuxt (**no PHP needed**), or the Laravel / WordPress adapters.

## Installation

```bash
npm install @fluxfiles/vue
# or
yarn add @fluxfiles/vue
```

## Before you embed: secret, origins, claims

- **Same secret.** The backend that mints tokens must use the **same** `FLUXFILES_SECRET` (>= 32 bytes) as the FluxFiles server. Share one `.env`: `echo "FLUXFILES_SECRET=$(openssl rand -hex 32)" >> .env`, then `docker run --env-file .env ...` for the server and `node --env-file=.env server.js` for your backend.
- **Allow your app's origin.** On the FluxFiles server set `FLUXFILES_ALLOWED_ORIGINS` (CORS) and `FLUXFILES_FRAME_ANCESTORS` (CSP `frame-ancestors`) to your app's exact origin(s), scheme + host + port, e.g. `http://localhost:5173`. If neither is set, **any website can frame the FluxFiles UI.** See [CONFIG.md](https://github.com/thai-pc/fluxfiles/blob/master/docs/reference/CONFIG.md#4-server-env-vars-server-wide).
- **Default claims are read-only.** A token minted without explicit claims is `read`-only on the `local` disk. Pass `perms` (e.g. `['read', 'write', 'delete']`) and `disks` when minting, e.g. `createToken({ userId, perms: [...], disks: [...] })` from `@fluxfiles/node`.

## Components

### FluxFilesModal

File picker as a modal overlay:

```vue
<script setup>
import { ref } from 'vue';
import { FluxFilesModal } from '@fluxfiles/vue';

const open = ref(false);

function onSelect(file) {
    // For saved content, prefer permanent_url (url is presigned/expiring on
    // private disks). file also has mime/width/height and created/modified.
    const src = file.permanent_url || file.url;
    console.log(src, file.path);
    open.value = false;
}
</script>

<template>
    <button @click="open = true">Pick file</button>

    <FluxFilesModal
        v-model:open="open"
        endpoint="https://your-fluxfiles-host"
        :token="token"
        disk="local"
        locale="en"
        @select="onSelect"
        @close="open = false"
    />
</template>
```

### FluxFiles

Embedded file manager (inline, no modal):

```vue
<script setup>
import { ref } from 'vue';
import { FluxFiles } from '@fluxfiles/vue';

const fm = ref();
</script>

<template>
    <FluxFiles
        ref="fm"
        endpoint="https://your-fluxfiles-host"
        :token="token"
        disk="local"
        width="100%"
        height="600px"
        @select="(file) => console.log(file)"
    />
</template>
```

Programmatic control via template ref:

```ts
fm.value?.navigate('/photos');
fm.value?.setDisk('s3');
fm.value?.refresh();
fm.value?.search('invoice');
```

## Composable

### useFluxFiles

Full control over the iframe communication:

```ts
import { useFluxFiles } from '@fluxfiles/vue';

const { iframeRef, iframeSrc, navigate, setDisk, refresh, search, aiTag } =
    useFluxFiles({
        endpoint: 'https://your-fluxfiles-host',
        token,
        onSelect: (file) => console.log(file),
        onEvent: (event) => console.log(event.action),
    });
```

```vue
<template>
    <button @click="navigate('/photos')">Photos</button>
    <button @click="setDisk('s3')">Switch to S3</button>
    <button @click="refresh()">Refresh</button>

    <iframe ref="iframeRef" :src="iframeSrc" style="width:100%;height:600px;border:none;" />
</template>
```

## Nuxt 3

Auto-import components globally — add the plugin to `nuxt.config.ts`:

```ts
export default defineNuxtConfig({
    plugins: ['@fluxfiles/vue/nuxt'],
});
```

`<FluxFiles>` and `<FluxFilesModal>` are then available in all pages and components without importing.

## Commands

`<FluxFiles>` (through a template ref) and the composable expose these methods; `FluxFilesModal` does not:

| Method | Description |
|--------|-------------|
| `navigate(path)` | Navigate to a directory |
| `setDisk(disk)` | Switch storage disk |
| `refresh()` | Reload current directory |
| `search(query)` | Search file names and metadata (title, alt, caption, tags) |
| `crossCopy(disk, path?)` | Copy selection to another disk |
| `crossMove(disk, path?)` | Move selection to another disk |
| `aiTag()` | AI auto-tag selected image |
| `crop(x, y, width, height, savePath?)` | Crop the open image |
| `setLocale(locale)` | Switch the UI language |
| `updateToken(token)` | Push a fresh JWT to the UI |

## Props

| Prop | Type | Required | Description |
|------|------|----------|-------------|
| `endpoint` | `string` | Yes | FluxFiles server URL |
| `token` | `string` | Yes | JWT token |
| `disk` | `string` | No | Initial storage disk (`local`) |
| `disks` | `string[]` | No | Disks shown in the disk switcher (default: just `disk`) |
| `path` | `string` | No | Folder to open |
| `theme` | `string` | No | `light`, `dark` or `auto` |
| `mode` | `string` | No | `picker` or `browser` |
| `multiple` | `boolean` | No | When true, `@select` receives an array of files |
| `allowedTypes` | `string[]` | No | Extensions (`.pdf`) or MIME patterns (`image/*`) the picker accepts (UI convenience; the `allowed_ext` claim is the server-side check) |
| `maxUploadMb` | `number` | No | Max size per uploaded file, in **MB** (deprecated alias: `maxSize` in bytes) |
| `maxFiles` | `number` | No | Max files per upload batch (0/omit = unlimited; server enforces the prefix total via `max_files`) |
| `locale` | `string` | No | UI language code |
| `width` | `string \| number` | No | Container width (`FluxFiles` only) |
| `height` | `string \| number` | No | Container height (`FluxFiles` only) |
| `onTokenRefresh` | `(ctx) => Promise<string \| null>` | No | Called on a 401; return a fresh JWT (`FluxFiles` and the composable only) |
| `open` | `boolean` | Yes (`FluxFilesModal`) | Modal visibility, use with `v-model:open` |

## Events

| Event | Payload | Description |
|-------|---------|-------------|
| `@select` | `FluxFile` (`FluxFile[]` with `multiple`) | File selected |
| `@event` | `FluxEvent` | Action event (upload, delete, move...) |
| `@close` | — | Modal closed |
| `@ready` | `FluxReadyPayload` (`locale`, `capabilities`, `caps`) | UI loaded |

## Storage disks & SFTP

This component just embeds whatever FluxFiles server its `endpoint` points at and
renders the token your backend mints — so the available disks and features
(Local / S3 / R2 / **SFTP**, `chmod`) come from that server +
token, not from this package. Point `endpoint` at a standalone FluxFiles server
(or Docker) with an SFTP disk and mint the token with the right claims (e.g. via
[`@fluxfiles/node`](https://www.npmjs.com/package/@fluxfiles/node)); see the
[guide](https://github.com/thai-pc/fluxfiles/blob/master/docs/guides/GUIDE.md#sftp-disk-vps--shared-hosting).

## TypeScript

All types are exported:

```ts
import type { FluxFile, FluxEvent, FluxFilesConfig, FluxFilesHandle } from '@fluxfiles/vue';
```

## License

MIT — see [LICENSE](LICENSE) for details.

## Links

- [FluxFiles](https://github.com/thai-pc/fluxfiles) — Main repository
- [Documentation](https://github.com/thai-pc/fluxfiles#framework-adapters) — Full docs
- [Issues](https://github.com/thai-pc/fluxfiles/issues) — Bug reports
