<script setup lang="ts">
import { computed } from 'vue';
import { useFluxFiles } from './useFluxFiles';
import { IFRAME_ALLOW } from './iframe';
import type { FluxFile, FluxEvent, FluxReadyPayload, TokenRefreshHandler } from './types';

const props = withDefaults(defineProps<{
  endpoint: string;
  token: string;
  disk?: string;
  disks?: string[];
  path?: string;
  theme?: 'light' | 'dark' | 'auto';
  mode?: 'picker' | 'browser';
  multiple?: boolean;
  allowedTypes?: string[] | null;
  maxUploadMb?: number | null;
  maxSize?: number | null;
  maxFiles?: number | null;
  locale?: string | null;
  onTokenRefresh?: TokenRefreshHandler;
  width?: string | number;
  height?: string | number;
}>(), {
  disk: 'local',
  mode: 'picker',
  multiple: false,
  width: '100%',
  height: '600px',
});

const emit = defineEmits<{
  select: [file: FluxFile | FluxFile[]];
  close: [];
  ready: [payload: FluxReadyPayload];
  event: [event: FluxEvent];
}>();

// A `computed` IS a Ref, so useFluxFiles' `(options as any).value ?? options`
// unwrap tracks every prop below — a plain object literal here would freeze
// useFluxFiles' internal computed/watch sources at their initial setup() values.
const options = computed(() => ({
  endpoint: props.endpoint,
  token: props.token,
  disk: props.disk,
  disks: props.disks,
  path: props.path,
  theme: props.theme,
  mode: props.mode,
  multiple: props.multiple,
  allowedTypes: props.allowedTypes,
  maxUploadMb: props.maxUploadMb,
  maxSize: props.maxSize,
  maxFiles: props.maxFiles,
  locale: props.locale,
  onTokenRefresh: props.onTokenRefresh,
  onSelect: (file: FluxFile | FluxFile[]) => emit('select', file),
  onClose: () => emit('close'),
  onReady: (payload) => emit('ready', payload),
  onEvent: (event: FluxEvent) => emit('event', event),
}));

const handle = useFluxFiles(options);

const containerStyle = computed(() => ({
  width: typeof props.width === 'number' ? `${props.width}px` : props.width,
  height: typeof props.height === 'number' ? `${props.height}px` : props.height,
}));

defineExpose({
  command: handle.command,
  navigate: handle.navigate,
  setDisk: handle.setDisk,
  refresh: handle.refresh,
  search: handle.search,
  crossCopy: handle.crossCopy,
  crossMove: handle.crossMove,
  crop: handle.crop,
  aiTag: handle.aiTag,
  setLocale: handle.setLocale,
  updateToken: handle.updateToken,
  ready: handle.ready,
});
</script>

<template>
  <div :style="containerStyle">
    <iframe
      :ref="(el) => { handle.iframeRef.value = el as HTMLIFrameElement | null }"
      :src="handle.iframeSrc.value"
      style="width: 100%; height: 100%; border: none"
      :allow="IFRAME_ALLOW"
      allowfullscreen
      title="FluxFiles File Manager"
    />
  </div>
</template>
