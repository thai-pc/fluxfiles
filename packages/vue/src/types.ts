import type { CSSProperties } from 'vue';

export interface FluxFile {
  path: string;
  basename: string;
  key?: string;
  name?: string;
  type: 'file' | 'dir';
  is_dir?: boolean;
  disk?: string;
  size?: number;
  mime?: string;
  /** Image dimensions (present for images uploaded through FluxFiles). */
  width?: number;
  height?: number;
  /** Unix seconds. `created` is a stable upload/mkdir time; `modified` is the
   *  storage mtime (may be absent for S3/R2 dir prefixes). UI sorts by
   *  `created || modified`. Present on both file and folder entries. */
  created?: number;
  modified?: number;
  url?: string;
  /** Stable, non-expiring URL for embedding (public disk / public_url). */
  permanent_url?: string;
  /** Base URL for the on-demand WebP endpoint (images only; append `&width=`). */
  img_base?: string;
  /** Ready-to-use responsive `srcset` (images only; built from `img_base` + the token's width ladder). */
  img_srcset?: string;
  /** `sizes` attribute to pair with `img_srcset` (only when the token sets `srcset_sizes`). */
  img_sizes?: string;
  title?: string;
  alt_text?: string;
  caption?: string;
  hash?: string;
  meta?: Record<string, unknown> | null;
  variants?: Record<string, { url: string; key: string }> | null;
  variant?: 'original' | 'thumb' | 'medium' | 'large';
}

/** The payload of FM_READY. `caps` lists the host messages the embedded UI understands
 *  (`config`, `command`, `theme`, `token`); an older UI omits it. */
export interface FluxReadyPayload {
  locale?: string;
  capabilities?: string[];
  caps?: string[];
}

export interface FluxEvent {
  action: string;
  disk?: string;
  path?: string;
  file?: FluxFile;
  [key: string]: unknown;
}

export interface FluxFilesConfig {
  endpoint: string;
  token: string;
  disk?: string;
  /** Disks to expose in the in-app disk switcher (defaults to just the active disk). */
  disks?: string[];
  /** Initial folder path to open. */
  path?: string;
  /** Color theme passed to the embedded UI: 'light' | 'dark' | 'auto'. */
  theme?: 'light' | 'dark' | 'auto';
  mode?: 'picker' | 'browser';
  /** When true, onSelect receives array of FluxFile */
  multiple?: boolean;
  /** Extensions (`.pdf`) or MIME types / patterns (`image/*`) the picker accepts (picker mode only). UI convenience, NOT a security boundary: the server enforces the token's `allowed_ext` claim. */
  allowedTypes?: string[] | null;
  /** Max size per uploaded file, in **megabytes (MB)**. Preferred over `maxSize`. */
  maxUploadMb?: number | null;
  /** @deprecated Use `maxUploadMb` (MB). Bytes; converted when `maxUploadMb` is unset. */
  maxSize?: number | null;
  /** Max number of files per upload batch (0/undefined = unlimited). Server enforces the prefix total via the `max_files` claim. */
  maxFiles?: number | null;
  locale?: string | null;
}

export interface FluxFilesProps extends FluxFilesConfig {
  width?: string | number;
  height?: string | number;
}

export interface FluxFilesModalProps extends FluxFilesConfig {
  open: boolean;
  overlayClass?: string;
  modalClass?: string;
}

export type FluxCommand =
  | { action: 'navigate'; path: string }
  | { action: 'setDisk'; disk: string }
  | { action: 'refresh' }
  | { action: 'search'; q: string }
  | { action: 'crossCopy'; dst_disk: string; dst_path?: string }
  | { action: 'crossMove'; dst_disk: string; dst_path?: string }
  | { action: 'crop'; x: number; y: number; width: number; height: number; save_path?: string }
  | { action: 'aiTag' }
  | { action: 'setLocale'; locale: string };

export interface FluxFilesHandle {
  command: (action: string, data?: Record<string, unknown>) => void;
  navigate: (path: string) => void;
  setDisk: (disk: string) => void;
  refresh: () => void;
  search: (q: string) => void;
  crossCopy: (dstDisk: string, dstPath?: string) => void;
  crossMove: (dstDisk: string, dstPath?: string) => void;
  crop: (x: number, y: number, width: number, height: number, savePath?: string) => void;
  aiTag: () => void;
  setLocale: (locale: string) => void;
  updateToken: (token: string) => void;
  ready: boolean;
}

export type TokenRefreshHandler = (context: { reason: string; disk?: string; path?: string }) => Promise<string | null>;

export interface FluxMessage {
  source: 'fluxfiles';
  type: 'FM_READY' | 'FM_SELECT' | 'FM_EVENT' | 'FM_CLOSE' | 'FM_CONFIG' | 'FM_COMMAND' | 'FM_TOKEN_REFRESH' | 'FM_THEME';
  v: number;
  id: string;
  payload: Record<string, unknown>;
}
