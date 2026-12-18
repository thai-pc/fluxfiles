import { ref, watch, onMounted, onUnmounted, computed, type Ref } from 'vue';
import type { FluxFile, FluxEvent, FluxReadyPayload, FluxFilesConfig, FluxMessage, TokenRefreshHandler } from './types';

const SOURCE = 'fluxfiles';
const VERSION = 1;

function uid(): string {
  return 'ff-' + Math.random().toString(36).slice(2, 11) + Date.now().toString(36);
}

export interface UseFluxFilesOptions extends FluxFilesConfig {
  onSelect?: (file: FluxFile | FluxFile[]) => void;
  onClose?: () => void;
  onReady?: (ready: FluxReadyPayload) => void;
  onEvent?: (event: FluxEvent) => void;
  onTokenRefresh?: TokenRefreshHandler;
  /** Fired when the embedded UI toggles/resolves its theme at runtime, with the resolved
   *  'dark'/'light' (never 'auto'). Lets a host sync surrounding chrome. */
  onThemeChange?: (theme?: 'dark' | 'light') => void;
}

export function useFluxFiles(options: UseFluxFilesOptions | Ref<UseFluxFilesOptions>) {
  const iframeRef = ref<HTMLIFrameElement | null>(null);
  const ready = ref(false);

  const opts = computed(() => (options as any).value ?? options);

  const endpoint = computed(() => (opts.value.endpoint || '').replace(/\/+$/, ''));
  const iframeSrc = computed(() => endpoint.value + '/public/index.html');
  const expectedOrigin = computed(() => {
    try {
      return new URL(iframeSrc.value, window.location.href).origin;
    } catch {
      return window.location.origin;
    }
  });

  function post(type: string, payload: Record<string, unknown> = {}) {
    const el = iframeRef.value;
    if (!el?.contentWindow) return;
    el.contentWindow.postMessage(
      { source: SOURCE, type, v: VERSION, id: uid(), payload },
      expectedOrigin.value
    );
  }

  function sendConfig() {
    const o = opts.value;
    post('FM_CONFIG', {
      disk: o.disk || 'local',
      disks: o.disks || [o.disk || 'local'],
      token: o.token || '',
      path: o.path || '',
      mode: o.mode || 'picker',
      multiple: !!o.multiple,
      allowedTypes: o.allowedTypes || null,
      maxUploadMb: (typeof o.maxUploadMb === 'number')
        ? o.maxUploadMb
        : (typeof o.maxSize === 'number' ? Math.round(o.maxSize / (1024 * 1024)) : null),
      maxFiles: (typeof o.maxFiles === 'number') ? o.maxFiles : null,
      endpoint: o.endpoint || '',
      locale: o.locale || null,
      theme: o.theme || null,
    });
  }

  function onMessage(e: MessageEvent) {
    if (!iframeRef.value?.contentWindow || e.source !== iframeRef.value.contentWindow) return;
    if (expectedOrigin.value && e.origin !== expectedOrigin.value) return;
    const msg = e.data as FluxMessage;
    if (!msg || msg.source !== SOURCE) return;

    const o = opts.value;

    switch (msg.type) {
      case 'FM_READY':
        ready.value = true;
        sendConfig();
        o.onReady?.(msg.payload as FluxReadyPayload);
        break;
      case 'FM_SELECT':
        o.onSelect?.(msg.payload as unknown as FluxFile | FluxFile[]);
        break;
      case 'FM_EVENT':
        o.onEvent?.(msg.payload as unknown as FluxEvent);
        break;
      case 'FM_THEME':
        // Embedded UI toggled/resolved its theme at runtime — surface the resolved
        // 'dark'/'light' so a host can sync surrounding chrome (see FluxFilesModal).
        o.onThemeChange?.((msg.payload as { theme?: 'dark' | 'light' })?.theme);
        break;
      case 'FM_TOKEN_REFRESH':
        if (o.onTokenRefresh) {
          const payload = msg.payload as { reason: string; disk?: string; path?: string };
          Promise.resolve(o.onTokenRefresh(payload))
            .then((newToken) => {
              if (newToken) {
                post('FM_TOKEN_UPDATED', { token: newToken });
              } else {
                post('FM_TOKEN_FAILED', { reason: 'refresh_returned_null' });
              }
            })
            .catch((err) => {
              post('FM_TOKEN_FAILED', { reason: (err as Error).message || 'refresh_error' });
            });
        } else {
          post('FM_TOKEN_FAILED', { reason: 'no_handler' });
        }
        break;
      case 'FM_CLOSE':
        o.onClose?.();
        break;
    }
  }

  onMounted(() => {
    window.addEventListener('message', onMessage);
  });

  onUnmounted(() => {
    window.removeEventListener('message', onMessage);
  });

  watch(
    () => [opts.value.token, opts.value.disk, opts.value.mode, opts.value.multiple, opts.value.locale, opts.value.theme],
    () => {
      if (ready.value) sendConfig();
    }
  );

  function command(action: string, data: Record<string, unknown> = {}) {
    post('FM_COMMAND', { action, ...data });
  }

  const navigate   = (path: string) => command('navigate', { path });
  const setDisk    = (disk: string) => command('setDisk', { disk });
  const refresh    = ()             => command('refresh');
  const search     = (q: string)    => command('search', { q });
  const crossCopy  = (dstDisk: string, dstPath?: string) => command('crossCopy', { dst_disk: dstDisk, dst_path: dstPath || '' });
  const crossMove  = (dstDisk: string, dstPath?: string) => command('crossMove', { dst_disk: dstDisk, dst_path: dstPath || '' });
  const crop       = (x: number, y: number, width: number, height: number, savePath?: string) => command('crop', { x, y, width, height, save_path: savePath || '' });
  const aiTag      = () => command('aiTag');
  const setLocale  = (locale: string) => command('setLocale', { locale });
  const updateToken = (token: string) => post('FM_TOKEN_UPDATED', { token });

  return {
    iframeRef,
    iframeSrc,
    ready,
    command,
    navigate,
    setDisk,
    refresh,
    search,
    crossCopy,
    crossMove,
    crop,
    aiTag,
    setLocale,
    updateToken,
  };
}
