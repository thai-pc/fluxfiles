import { describe, it, expect, beforeEach, vi } from 'vitest';
import FluxFiles from '../fluxfiles.js';

const ORIGIN = 'http://localhost';

/** Dispatch an iframe→SDK message as if it came from the FluxFiles iframe. */
function fromIframe(type, payload = {}) {
  window.dispatchEvent(new MessageEvent('message', {
    origin: ORIGIN,
    source: document.getElementById('fluxfiles-iframe')?.contentWindow,
    data: { source: 'fluxfiles', type, v: 1, id: 'x', payload },
  }));
}

/** Grab the iframe the SDK created and capture its outgoing postMessages. */
function captureOutgoing() {
  const iframe = document.getElementById('fluxfiles-iframe');
  const sent = [];
  // contentWindow is a jsdom window; spy on postMessage to record SDK→iframe traffic.
  iframe.contentWindow.postMessage = (msg) => sent.push(msg);
  return sent;
}

const flush = () => new Promise((r) => setTimeout(r, 0));

describe('FluxFiles SDK postMessage protocol', () => {
  beforeEach(() => {
    FluxFiles.close();
    document.body.innerHTML = '';
  });

  it('ignores a sibling frame on the same origin', () => {
    const onSelect = vi.fn();
    FluxFiles.open({ endpoint: ORIGIN, token: 't', onSelect });
    const sibling = document.createElement('iframe');
    document.body.appendChild(sibling);
    window.dispatchEvent(new MessageEvent('message', {
      origin: ORIGIN, source: sibling.contentWindow,
      data: { source: 'fluxfiles', type: 'FM_SELECT', payload: { key: 'wrong.txt' } },
    }));
    expect(onSelect).not.toHaveBeenCalled();
    expect(document.getElementById('fluxfiles-iframe')).not.toBeNull();
    fromIframe('FM_SELECT', { key: 'right.txt' });
    expect(onSelect).toHaveBeenCalledWith({ key: 'right.txt' });
  });

  it('overlay mode: FM_SELECT closes the manager', () => {
    const onSelect = vi.fn();
    FluxFiles.open({ endpoint: ORIGIN, token: 't', onSelect });
    fromIframe('FM_SELECT', { key: 'a.txt' });
    expect(onSelect).toHaveBeenCalledWith({ key: 'a.txt' });
    expect(document.getElementById('fluxfiles-iframe')).toBeNull();
  });

  it('container mode: FM_SELECT keeps the embedded manager open and listening (#309)', () => {
    const host = document.createElement('div');
    host.id = 'fm';
    document.body.appendChild(host);
    const onSelect = vi.fn();
    FluxFiles.open({ endpoint: ORIGIN, token: 't', multiple: true, container: '#fm', onSelect });
    fromIframe('FM_SELECT', [{ key: 'a.txt' }]);
    expect(onSelect).toHaveBeenCalledTimes(1);
    const iframe = document.getElementById('fluxfiles-iframe');
    expect(iframe).not.toBeNull();
    expect(host.contains(iframe)).toBe(true);
    // still listening: a second selection reaches onSelect, commands still go out
    fromIframe('FM_SELECT', [{ key: 'b.txt' }]);
    expect(onSelect).toHaveBeenCalledTimes(2);
    const sent = captureOutgoing();
    fromIframe('FM_READY');
    FluxFiles.navigate('docs');
    expect(sent.some((m) => m.type === 'FM_COMMAND')).toBe(true);
  });

  it('FM_READY → replies with FM_CONFIG carrying the token + disk', () => {
    FluxFiles.open({ endpoint: ORIGIN, token: 'JWT123', disk: 's3', disks: ['local', 's3'] });
    const sent = captureOutgoing();
    fromIframe('FM_READY');
    const cfg = sent.find((m) => m.type === 'FM_CONFIG');
    expect(cfg).toBeTruthy();
    expect(cfg.payload.token).toBe('JWT123');
    expect(cfg.payload.disk).toBe('s3');
  });

  it('FM_CONFIG (it carries the token) is posted to the iframe origin, never "*"', () => {
    FluxFiles.open({ endpoint: ORIGIN, token: 'JWT123' });
    const iframe = document.getElementById('fluxfiles-iframe');
    const targets = [];
    iframe.contentWindow.postMessage = (msg, target) => targets.push([msg.type, target]);
    fromIframe('FM_READY');
    expect(targets.find(([t]) => t === 'FM_CONFIG')).toEqual(['FM_CONFIG', ORIGIN]);
    expect(targets.some(([, target]) => target === '*')).toBe(false);
  });

  it('disks defaults to the chosen disk (as React/Vue), not ["local"]', () => {
    FluxFiles.open({ endpoint: ORIGIN, token: 't', disk: 's3' });
    const sent = captureOutgoing();
    fromIframe('FM_READY');
    expect(sent.find((m) => m.type === 'FM_CONFIG').payload.disks).toEqual(['s3']);
  });

  it('FM_CONFIG carries maxUploadMb (MB) and maxFiles', () => {
    FluxFiles.open({ endpoint: ORIGIN, token: 't', maxUploadMb: 25, maxFiles: 3 });
    const sent = captureOutgoing();
    fromIframe('FM_READY');
    const cfg = sent.find((m) => m.type === 'FM_CONFIG');
    expect(cfg.payload.maxUploadMb).toBe(25);
    expect(cfg.payload.maxFiles).toBe(3);
  });

  it('deprecated maxSize (bytes) is converted to maxUploadMb (MB)', () => {
    FluxFiles.open({ endpoint: ORIGIN, token: 't', maxSize: 10 * 1024 * 1024 });
    const sent = captureOutgoing();
    fromIframe('FM_READY');
    const cfg = sent.find((m) => m.type === 'FM_CONFIG');
    expect(cfg.payload.maxUploadMb).toBe(10); // 10 MB
  });

  it('FM_SELECT → calls onSelect and closes the modal', () => {
    const onSelect = vi.fn();
    FluxFiles.open({ endpoint: ORIGIN, token: 't', onSelect });
    captureOutgoing();
    fromIframe('FM_SELECT', { url: 'https://cdn/x.png', key: 'x.png' });
    expect(onSelect).toHaveBeenCalledWith({ url: 'https://cdn/x.png', key: 'x.png' });
    expect(document.getElementById('fluxfiles-iframe')).toBeNull(); // closed
  });

  it('FM_TOKEN_REFRESH → onTokenRefresh resolves → FM_TOKEN_UPDATED', async () => {
    const onTokenRefresh = vi.fn().mockResolvedValue('NEW_JWT');
    FluxFiles.open({ endpoint: ORIGIN, token: 'OLD', onTokenRefresh });
    const sent = captureOutgoing();
    fromIframe('FM_TOKEN_REFRESH', { reason: '401' });
    await flush(); await flush();
    expect(onTokenRefresh).toHaveBeenCalledWith({ reason: '401' });
    const upd = sent.find((m) => m.type === 'FM_TOKEN_UPDATED');
    expect(upd).toBeTruthy();
    expect(upd.payload.token).toBe('NEW_JWT');
  });

  it('FM_TOKEN_REFRESH → onTokenRefresh resolves null → FM_TOKEN_FAILED', async () => {
    const onTokenRefresh = vi.fn().mockResolvedValue(null);
    FluxFiles.open({ endpoint: ORIGIN, token: 'OLD', onTokenRefresh });
    const sent = captureOutgoing();
    fromIframe('FM_TOKEN_REFRESH', {});
    await flush(); await flush();
    expect(sent.find((m) => m.type === 'FM_TOKEN_FAILED')).toBeTruthy();
    expect(sent.find((m) => m.type === 'FM_TOKEN_UPDATED')).toBeFalsy();
  });

  it('FM_TOKEN_REFRESH with no handler → FM_TOKEN_FAILED (no_handler)', async () => {
    FluxFiles.open({ endpoint: ORIGIN, token: 'OLD' });
    const sent = captureOutgoing();
    fromIframe('FM_TOKEN_REFRESH', {});
    await flush();
    const failed = sent.find((m) => m.type === 'FM_TOKEN_FAILED');
    expect(failed).toBeTruthy();
    expect(failed.payload.reason).toBe('no_handler');
  });

  it('concurrent FM_TOKEN_REFRESH is de-duped (handler called once)', async () => {
    let resolveFn;
    const onTokenRefresh = vi.fn().mockImplementation(() => new Promise((r) => { resolveFn = r; }));
    FluxFiles.open({ endpoint: ORIGIN, token: 'OLD', onTokenRefresh });
    captureOutgoing();
    fromIframe('FM_TOKEN_REFRESH', {});
    fromIframe('FM_TOKEN_REFRESH', {}); // second while first in-flight
    await flush();
    expect(onTokenRefresh).toHaveBeenCalledTimes(1);
    resolveFn('NEW');
    await flush();
  });

  it('FM_THEME → recolors the SDK modal chrome at runtime and notifies on("FM_THEME")', () => {
    FluxFiles.open({ endpoint: ORIGIN, token: 't', theme: 'light' });
    const onTheme = vi.fn();
    FluxFiles.on('FM_THEME', onTheme);
    const modal = document.getElementById('fluxfiles-modal');
    expect(modal).toBeTruthy();
    const header = modal.firstElementChild;
    const lightBg = modal.style.background; // #f5f5f7 from the light boot

    fromIframe('FM_THEME', { theme: 'dark' });
    expect(onTheme).toHaveBeenCalledWith({ theme: 'dark' });
    expect(modal.style.background).not.toBe(lightBg); // window recolored dark
    expect(header.style.background).toBe(modal.style.background); // header matches

    fromIframe('FM_THEME', { theme: 'light' });
    expect(modal.style.background).toBe(lightBg); // back to light
    FluxFiles.off('FM_THEME', onTheme);
  });

  it('ignores messages from a foreign origin', () => {
    const onSelect = vi.fn();
    FluxFiles.open({ endpoint: ORIGIN, token: 't', onSelect });
    captureOutgoing();
    window.dispatchEvent(new MessageEvent('message', {
      origin: 'https://evil.example.com',
      data: { source: 'fluxfiles', type: 'FM_SELECT', payload: { url: 'x' } },
    }));
    expect(onSelect).not.toHaveBeenCalled();
  });
});
