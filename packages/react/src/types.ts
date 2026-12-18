/** A file or directory entry returned by FluxFiles. */
export interface FluxFile {
  path: string;
  basename: string;
  /** Same as `path` / `basename` — the storage key and file name. */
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
  /** Stored metadata: title, alt_text, caption, tags, uploaded_by, mime, width, height. */
  meta?: Record<string, unknown> | null;
  variants?: Record<string, { url: string; key: string }> | null;
  /** Set when a specific variant was selected via the variant picker. */
  variant?: 'original' | 'thumb' | 'medium' | 'large';
}

/** Event payload dispatched by the file manager iframe. */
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

/** Configuration for the FluxFiles component. */
export interface FluxFilesConfig {
  /** Base URL of the FluxFiles API. */
  endpoint: string;
  /** JWT token for authentication. */
  token: string;
  /** Storage disk to use. */
  disk?: string;
  /** Disks to expose in the in-app disk switcher (defaults to just the active disk). */
  disks?: string[];
  /** Initial folder path to open. */
  path?: string;
  /** Color theme passed to the embedded UI: 'light' | 'dark' | 'auto'. */
  theme?: 'light' | 'dark' | 'auto';
  /** Display mode: "picker" selects a file, "browser" is free-browse. */
  mode?: 'picker' | 'browser';
  /** When true, onSelect receives array of FluxFile. */
  multiple?: boolean;
  /** Filter displayed file types (e.g. ["image/*", ".pdf"]). */
  /** Extensions (`.pdf`) or MIME types / patterns (`image/*`) the picker accepts (picker mode only). UI convenience, NOT a security boundary: the server enforces the token's `allowed_ext` claim. */
  allowedTypes?: string[] | null;
  /** Max size per uploaded file, in **megabytes (MB)**. Preferred over `maxSize`. */
  maxUploadMb?: number | null;
  /** @deprecated Use `maxUploadMb` (MB). Bytes; converted when `maxUploadMb` is unset. */
  maxSize?: number | null;
  /** Max number of files per upload batch (0/undefined = unlimited). Server enforces the prefix total via the `max_files` claim. */
  maxFiles?: number | null;
  /** Locale code (e.g. "en", "vi", "ar"). */
  locale?: string | null;
}

/**
 * Callback for automatic token refresh.
 * Called when the iframe receives a 401 and needs a new JWT.
 * Return the new token string, or null/throw to signal failure.
 */
export type TokenRefreshHandler = (context: { reason: string; disk?: string; path?: string }) => Promise<string | null>;

/** Props for the <FluxFiles /> embedded component. */
export interface FluxFilesProps extends FluxFilesConfig {
  /** Container width. */
  width?: string | number;
  /** Container height. */
  height?: string | number;
  /** CSS class for the wrapper div. */
  className?: string;
  /** Inline styles for the wrapper div. */
  style?: React.CSSProperties;
  /** Fired when a file is selected (picker mode). Receives array when multiple=true. */
  onSelect?: (file: FluxFile | FluxFile[]) => void;
  /** Fired when the file manager signals a close. */
  onClose?: () => void;
  /** Fired when the iframe is ready. */
  onReady?: (ready: FluxReadyPayload) => void;
  /** Fired on file operations (upload, delete, move, etc.). */
  onEvent?: (event: FluxEvent) => void;
  /** Called when the iframe needs a fresh JWT (401 received). Return new token or null. */
  onTokenRefresh?: TokenRefreshHandler;
}

/** Props for the <FluxFilesModal /> component. */
export interface FluxFilesModalProps extends FluxFilesConfig {
  /** Whether the modal is open. */
  open: boolean;
  /** Fired when a file is selected. Receives array when multiple=true. */
  onSelect?: (file: FluxFile | FluxFile[]) => void;
  /** Fired when the modal should close (overlay click, escape, or FM_CLOSE). */
  onClose?: () => void;
  /** Fired when the iframe is ready. */
  onReady?: (ready: FluxReadyPayload) => void;
  /** Fired on file operations. */
  onEvent?: (event: FluxEvent) => void;
  /** Called when the iframe needs a fresh JWT (401 received). Return new token or null. */
  onTokenRefresh?: TokenRefreshHandler;
  /** CSS class for the overlay. */
  overlayClassName?: string;
  /** CSS class for the modal content. */
  modalClassName?: string;
}

/** Commands that can be sent to the file manager. */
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

/** Return type of useFluxFiles hook. */
export interface FluxFilesHandle {
  /** Send a command to the iframe. */
  command: (action: string, data?: Record<string, unknown>) => void;
  /** Navigate to a path. */
  navigate: (path: string) => void;
  /** Switch disk. */
  setDisk: (disk: string) => void;
  /** Refresh the file list. */
  refresh: () => void;
  /** Search files. */
  search: (q: string) => void;
  /** Copy selected files to another disk. */
  crossCopy: (dstDisk: string, dstPath?: string) => void;
  /** Move selected files to another disk. */
  crossMove: (dstDisk: string, dstPath?: string) => void;
  /** Crop the currently selected image. */
  crop: (x: number, y: number, width: number, height: number, savePath?: string) => void;
  /** Trigger AI tagging on the currently selected image. */
  aiTag: () => void;
  /** Switch locale/language at runtime. */
  setLocale: (locale: string) => void;
  /** Push a new token to the iframe (e.g. after background refresh). */
  updateToken: (token: string) => void;
  /** Whether the iframe has reported ready. */
  ready: boolean;
}

/** Internal postMessage protocol types. */
export interface FluxMessage {
  source: 'fluxfiles';
  type: 'FM_READY' | 'FM_SELECT' | 'FM_EVENT' | 'FM_CLOSE' | 'FM_CONFIG' | 'FM_COMMAND' | 'FM_TOKEN_REFRESH' | 'FM_THEME';
  v: number;
  id: string;
  payload: Record<string, unknown>;
}
