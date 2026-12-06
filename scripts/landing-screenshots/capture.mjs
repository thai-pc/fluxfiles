#!/usr/bin/env node
/**
 * Landing-page product screenshots — repeatable capture.
 *
 * Boots the standalone UI against a THROWAWAY copy of packages/core (own storage
 * root, own secret, no .env — so the repo's real .env, uploads and rate-limit
 * state are never read or touched), seeds realistic demo content through the
 * real HTTP API, then drives Chromium with Playwright and writes 1280x820 PNGs
 * to ./out/ (optionally copying them into the landing repo).
 *
 * Paid modules are "installed" the way a customer install lays them out
 * (vendor/fluxfiles/<id>/ in the copy, symlinked to packages/<id>/ or a
 * --module-paths dir) and licensed with a licence signed by a THROWAWAY key that
 * only the copy's patched LicenseManager trusts (lib/license.php). The vendor
 * signing key is never needed or read.
 *
 * Usage:  node scripts/landing-screenshots/capture.mjs [--only=a,b] [--copy-to=DIR] [--keep] [--port=N]
 *           [--modules-root=DIR] [--module-paths=intake=DIR,share=DIR] [--smtp=HOST:PORT --mailpit=URL]
 * See README.md next to this file.
 */

import { spawn, execFileSync, spawnSync } from 'node:child_process';
import {
  cpSync, mkdirSync, mkdtempSync, writeFileSync, readFileSync, readdirSync, renameSync,
  rmSync, symlinkSync, existsSync, utimesSync, copyFileSync, constants as fsc,
} from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { randomBytes } from 'node:crypto';

const here = dirname(fileURLToPath(import.meta.url));
const repoRoot = resolve(here, '..', '..');
const coreSrc = join(repoRoot, 'packages', 'core');
const outDir = join(here, 'out');

// ── CLI ─────────────────────────────────────────────────────────────────────
const args = Object.fromEntries(process.argv.slice(2).map((a) => {
  const m = a.match(/^--([a-z0-9-]+)(?:=(.*))?$/);
  return m ? [m[1], m[2] ?? true] : [a, true];
}));
const PORT = Number(args.port || 8140);
const BASE = `http://127.0.0.1:${PORT}`;
const ONLY = typeof args.only === 'string' ? new Set(args.only.split(',')) : null;
const KEEP = !!args.keep;
const COPY_TO = typeof args['copy-to'] === 'string' ? resolve(args['copy-to']) : null;
// --set=wporg → the WordPress.org plugin-page screenshots of the FREE plugin:
// no paid module installed, no licence, pro_hints=false (no upsell teasers),
// 1280x800, written straight to .wordpress-org/screenshot-N.png.
const WPORG = args.set === 'wporg';
const VIEWPORT = WPORG ? { width: 1280, height: 800 } : { width: 1280, height: 820 };
const OUT = typeof args.out === 'string' ? resolve(args.out)
  : WPORG ? join(repoRoot, '.wordpress-org') : outDir;
// Optional REAL extra disks (so the disk switcher shows more than LOCAL):
//   --s3-endpoint=http://127.0.0.1:4566   an S3-compatible endpoint (e.g. LocalStack)
//   --sftp-port=2222                       an SFTP server on 127.0.0.1 (atmoz/sftp ff:ffpass:::upload)
const S3_ENDPOINT = typeof args['s3-endpoint'] === 'string' ? args['s3-endpoint'] : null;
const SFTP_PORT = args['sftp-port'] ? Number(args['sftp-port']) : null;
// --module-paths=intake=/path/to/checkout,share=/path → install that checkout of a
// module (e.g. a worktree at its release tag) instead of packages/<id>/.
const MODULE_PATHS = Object.fromEntries((typeof args['module-paths'] === 'string' ? args['module-paths'] : '')
  .split(',').filter(Boolean).map((kv) => { const i = kv.indexOf('='); return [kv.slice(0, i), resolve(kv.slice(i + 1))]; }));
// The notice e-mail shot: the server sends through a local SMTP catcher
// (--smtp=127.0.0.1:1025) and the shot is taken of Mailpit's web UI (--mailpit=URL).
const SMTP = typeof args.smtp === 'string' ? args.smtp : null;
const MAILPIT = typeof args.mailpit === 'string' ? args.mailpit.replace(/\/$/, '') : null;

// Playwright comes from the browser suite's install (packages/core/tests/browser),
// so this script needs no package.json of its own.
let chromium;
try {
  ({ chromium } = createRequire(join(coreSrc, 'tests', 'browser', 'package.json'))('@playwright/test'));
} catch {
  console.error('Playwright not found. Run `npm ci && npx playwright install chromium` in packages/core/tests/browser first.');
  process.exit(1);
}

const log = (...m) => console.log('·', ...m);
const which = (bin) => {
  const r = spawnSync('sh', ['-c', `command -v ${bin}`], { encoding: 'utf8' });
  return r.status === 0 ? r.stdout.trim() : null;
};

// ── 1. Throwaway core copy ───────────────────────────────────────────────────
// Lives two levels below its own temp dir so index.php's .env lookup (package
// root, then two levels up) can only ever find directories we created.
const work = mkdtempSync(join(tmpdir(), 'ff-landing-'));
const core = join(work, 'run', 'core');
mkdirSync(core, { recursive: true });
for (const entry of ['api', 'assets', 'public', 'config', 'lang', 'db', 'vendor',
  'autoload.php', 'modules-autoload.php', 'embed.php', 'router.php', 'composer.json']) {
  if (existsSync(join(coreSrc, entry))) {
    // Clone-on-write where the filesystem supports it (APFS) — vendor/ is ~60 MB.
    cpSync(join(coreSrc, entry), join(core, entry), { recursive: true, mode: fsc.COPYFILE_FICLONE });
  }
}
mkdirSync(join(core, 'storage', 'uploads'), { recursive: true });
mkdirSync(join(core, 'storage', 'archive'), { recursive: true });
const uploads = join(core, 'storage', 'uploads');

// A second local disk ("archive") for the Backup shot — demo-only config in the
// copy; the real config/disks.php is untouched.
renameSync(join(core, 'config', 'disks.php'), join(core, 'config', 'disks.base.php'));
writeFileSync(join(core, 'config', 'disks.php'), `<?php
// Generated by scripts/landing-screenshots/capture.mjs (throwaway copy only).
$disks = require __DIR__ . '/disks.base.php';
$disks['archive'] = ['driver' => 'local', 'root' => __DIR__ . '/../storage/archive', 'url' => '/storage/archive'];
${S3_ENDPOINT ? `$disks['s3'] = ['driver' => 's3', 'endpoint' => ${JSON.stringify(S3_ENDPOINT)}, 'region' => 'us-east-1',
  'bucket' => 'website-assets', 'key' => 'test', 'secret' => 'test', 'visibility' => 'private', 'url_ttl' => 3600];` : ''}
${SFTP_PORT ? `$disks['sftp'] = ['driver' => 'sftp', 'host' => '127.0.0.1', 'port' => ${SFTP_PORT},
  'username' => 'ff', 'password' => 'ffpass', 'root' => '/upload'];` : ''}
return $disks;
`);

// Paid modules, laid out like a real install (modules-autoload.php resolves
// vendor/fluxfiles/<id>/src/). Only modules present in this checkout.
const ALL_MODULES = ['share', 'intake', 'versioning', 'webhooks', 'ai', 'ocr', 'virus', 'backup',
  'c2pa', 'audit-export', 'sso', 'dlp', 'legal-hold'];
// --modules-root=DIR: where the other modules live (default packages/; a git
// worktree has none, the private module repos are gitignored).
const MODULES_ROOT = typeof args['modules-root'] === 'string' ? resolve(args['modules-root']) : join(repoRoot, 'packages');
const moduleDir = (m) => MODULE_PATHS[m] || join(MODULES_ROOT, m);
const installed = WPORG ? [] // the free plugin: nothing paid installed
  : ALL_MODULES.filter((m) => existsSync(join(moduleDir(m), 'src')));
// Start from an empty vendor/fluxfiles/ — whatever a dev checkout has there is not ours.
rmSync(join(core, 'vendor', 'fluxfiles'), { recursive: true, force: true });
mkdirSync(join(core, 'vendor', 'fluxfiles'), { recursive: true });
for (const m of installed) symlinkSync(moduleDir(m), join(core, 'vendor', 'fluxfiles', m));

// License every installed module, so unclaimed modules render "hidden" (not a
// Pro teaser) — the look of a fully licensed deployment.
const license = installed.length === 0 ? ''
  : execFileSync('php', [join(here, 'lib', 'license.php'), core, installed.join(',')]).toString().trim();
const licensed = license !== '';
log(`modules installed: ${installed.length}; licensed: ${licensed ? 'yes (throwaway key)' : 'NO (lib/license.php failed: needs PHP sodium)'}`);

// ── 2. Engines ───────────────────────────────────────────────────────────────
const engines = {
  tesseract: which('tesseract'), gs: which('gs'), ffmpeg: which('ffmpeg'), magick: which('magick'),
  clam: which('clamdscan') || which('clamscan'),
};
// No ClamAV here → a tiny clamdscan stand-in on the server's PATH that reports
// every file clean (exit 0). The virus module, route and UI run unmodified.
const stubBin = join(work, 'bin');
let virusEngine = engines.clam ? 'clamav' : 'stub';
if (!engines.clam) {
  mkdirSync(stubBin);
  writeFileSync(join(stubBin, 'clamdscan'),
    '#!/bin/sh\n# Demo stand-in for ClamAV (landing screenshots only): every file is clean.\n'
    + 'for f; do :; done\necho "$f: OK"\nexit 0\n', { mode: 0o755 });
}

// ── 3. Server ────────────────────────────────────────────────────────────────
const SECRET = 'landing-shots-' + randomBytes(24).toString('hex');
const env = Object.fromEntries(Object.entries(process.env).filter(([k]) => !k.startsWith('FLUXFILES_')));
Object.assign(env, {
  PATH: (engines.clam ? '' : stubBin + ':') + process.env.PATH,
  FLUXFILES_SECRET: SECRET,
  FLUXFILES_LOCALE: 'en',
  FLUXFILES_DEV_TOKEN_URL: '1', // lets the standalone UI boot from ?token= (dev-only)
  FLUXFILES_RATE_LIMIT_READ: '100000',
  FLUXFILES_RATE_LIMIT_WRITE: '100000',
  ...(licensed ? { FLUXFILES_LICENSE_KEY: license } : {}),
  ...(SMTP ? { FLUXFILES_MAIL_TRANSPORT: 'smtp', FLUXFILES_SMTP_HOST: SMTP.split(':')[0],
    FLUXFILES_SMTP_PORT: SMTP.split(':')[1] || '1025', FLUXFILES_SMTP_TLS: 'none',
    FLUXFILES_MAIL_FROM: 'files@northwind.example', FLUXFILES_MAIL_FROM_NAME: 'Northwind Studio' } : {}),
  // The demo S3/SFTP containers listen on loopback, which the SSRF guard
  // refuses unless the operator allow-lists them (documented in CONFIG.md).
  ...(S3_ENDPOINT || SFTP_PORT ? { FLUXFILES_SSRF_ALLOW_HOSTS: [
    ...(S3_ENDPOINT ? [new URL(S3_ENDPOINT).host] : []), ...(SFTP_PORT ? [`127.0.0.1:${SFTP_PORT}`] : [])].join(',') } : {}),
});
// variables_order=EGPCS: there is no .env in the copy, so $_ENV must come from
// the process environment.
const server = spawn('php', ['-d', 'variables_order=EGPCS', '-S', `127.0.0.1:${PORT}`, 'router.php'],
  { cwd: core, env, stdio: ['ignore', 'ignore', 'pipe'] });
let serverErr = '';
server.stderr.on('data', (d) => { serverErr = (serverErr + d).slice(-4000); });

let cleaned = false;
function cleanup() {
  if (cleaned) return;
  cleaned = true;
  try { server.kill(); } catch { /* gone */ }
  if (KEEP) console.log(`work dir kept: ${work}`);
  else rmSync(work, { recursive: true, force: true });
}
process.on('exit', cleanup);
process.on('SIGINT', () => { cleanup(); process.exit(130); });

async function waitForServer() {
  for (let i = 0; i < 100; i++) {
    try { if ((await fetch(`${BASE}/public/`)).ok) return; } catch { /* not up yet */ }
    await new Promise((r) => setTimeout(r, 150));
  }
  throw new Error(`server did not start on ${BASE}\n${serverErr}`);
}

// ── 4. API helpers ───────────────────────────────────────────────────────────
function mint(claims) {
  return execFileSync('php', [join(here, 'lib', 'mint.php'), JSON.stringify(claims)],
    { env: { ...process.env, FF_SHOT_SECRET: SECRET } }).toString().trim();
}
const BASE_CLAIMS = { perms: ['read', 'write', 'delete', 'audit'], disks: ['local'], prefix: '', max_upload: 10, media_posters: true,
  ...(WPORG ? { pro_hints: false } : {}) };
const tokenFor = (sub, extra = {}) => mint({ ...BASE_CLAIMS, sub, ...extra });

async function api(token, method, path, body) {
  const res = await fetch(BASE + path, {
    method,
    headers: { Authorization: `Bearer ${token}`, ...(body ? { 'Content-Type': 'application/json' } : {}) },
    body: body ? JSON.stringify(body) : undefined,
  });
  const j = await res.json().catch(() => ({}));
  if (!res.ok || j.error) throw new Error(`${method} ${path} → ${res.status} ${j.error_code || ''} ${j.error || ''}`);
  return j.data;
}
async function upload(token, key, bytes, mime) {
  const fd = new FormData();
  const dir = key.includes('/') ? key.slice(0, key.lastIndexOf('/')) : '';
  fd.set('disk', 'local');
  fd.set('path', dir);
  fd.set('file', new Blob([bytes], { type: mime }), key.slice(key.lastIndexOf('/') + 1));
  const res = await fetch(`${BASE}/api/fm/upload`, { method: 'POST', headers: { Authorization: `Bearer ${token}` }, body: fd });
  const j = await res.json().catch(() => ({}));
  if (!res.ok || j.error) throw new Error(`upload ${key} → ${res.status} ${j.error_code || ''} ${j.error || ''}`);
  return j.data;
}

// ── 5. Demo assets (generated, deterministic-ish) ────────────────────────────
const assets = join(work, 'assets');
mkdirSync(assets);
const FONT = ['/System/Library/Fonts/Supplemental/Arial.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
  '/usr/share/fonts/dejavu/DejaVuSans.ttf'].find(existsSync);
const FONT_BOLD = ['/System/Library/Fonts/Supplemental/Arial Bold.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
  '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf'].find(existsSync) || FONT;
const magick = (...a) => execFileSync(engines.magick, a, { stdio: ['ignore', 'ignore', 'pipe'] });
const read = (p) => readFileSync(p);

/** An abstract "landscape" photo: sky gradient over ground gradient, soft horizon, optional sun. */
function photo(name, [sky1, sky2, ground1, ground2], sun = null) {
  const out = join(assets, name);
  magick('-size', '1200x470', `gradient:${sky1}-${sky2}`, '-size', '1200x330', `gradient:${ground1}-${ground2}`, '-append',
    ...(sun ? ['-fill', sun, '-draw', 'circle 820,330 820,262'] : []),
    '-blur', '0x7', '-quality', '86', out);
  return read(out);
}

/**
 * A one-page document PDF. `cover` → a full-bleed colour cover with a centred
 * title (reads well as a grid poster); otherwise a letter-style page with a
 * header band and body "text" bars.
 */
function docPdf(name, title, subtitle, accent, { lines = 14, footer = '', cover = false } = {}) {
  const png = join(assets, name.replace(/\.pdf$/, '') + '.png');
  if (cover) {
    magick('-size', '1240x1754', `gradient:${accent}-#111827`,
      '-font', FONT_BOLD, '-fill', 'white', '-pointsize', '104', '-gravity', 'center', '-annotate', '+0-60', title,
      '-font', FONT, '-pointsize', '44', '-annotate', '+0+60', subtitle,
      '-pointsize', '26', '-gravity', 'south', '-annotate', '+0+90', footer || 'Northwind Studio',
      png);
  } else {
    const draw = [];
    for (let i = 0; i < lines; i++) {
      const y = 620 + i * 58;
      const w = 760 + ((i * 137) % 220) - (i % 5 === 4 ? 360 : 0);
      draw.push('-draw', `rectangle 120,${y} ${120 + w},${y + 16}`);
    }
    magick('-size', '1240x1754', 'xc:white',
      '-fill', accent, '-draw', 'rectangle 0,0 1240,430',
      '-font', FONT_BOLD, '-fill', 'white', '-pointsize', '64', '-annotate', '+120+250', title,
      '-font', FONT, '-pointsize', '32', '-annotate', '+120+320', subtitle,
      '-fill', '#e5e7eb', ...draw,
      '-fill', '#9ca3af', '-pointsize', '22', '-annotate', '+120+1680', footer || 'Northwind Studio · Confidential',
      png);
  }
  const out = join(assets, name);
  magick(png, '-units', 'PixelsPerInch', '-density', '150', '-quality', '82', '-compress', 'jpeg', out);
  return read(out);
}

/** A short title-card clip (slow push-in) — needs ffmpeg. */
function clip(name, title, subtitle, c1, c2) {
  const card = join(assets, name.replace(/\.mp4$/, '') + '.png');
  magick('-size', '1280x720', `gradient:${c1}-${c2}`,
    '-font', FONT_BOLD, '-fill', 'white', '-pointsize', '68', '-gravity', 'center', '-annotate', '+0-30', title,
    '-font', FONT, '-pointsize', '30', '-annotate', '+0+50', subtitle, card);
  const out = join(assets, name);
  execFileSync(engines.ffmpeg, ['-y', '-loglevel', 'error', '-i', card, '-vf',
    "zoompan=z='min(zoom+0.0015,1.12)':d=75:s=1280x720:fps=25,format=yuv420p",
    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '30', '-movflags', '+faststart', out]);
  return read(out);
}

/** A scanned invoice with real, OCR-able text. */
function invoiceScan(name) {
  const out = join(assets, name);
  // Generous line spacing on purpose: packed tighter, tesseract's layout
  // analysis starts splitting the rows into columns.
  const rows = [
    ['NORTHWIND TRADING CO.', 44, FONT_BOLD],
    ['1200 Harbor Way, Seattle, WA 98101', 26, FONT],
    ['', 20, FONT],
    ['INVOICE  INV-2026-0418', 34, FONT_BOLD],
    ['Date: September 14, 2026', 26, FONT],
    ['Bill to: Acme Corp, 500 Market Street, San Francisco', 26, FONT],
    ['', 20, FONT],
    ['Brand photography (2 days)          $3,200.00', 28, FONT],
    ['Retouching and color grading        $1,440.00', 28, FONT],
    ['Usage license, 12 months              $900.00', 28, FONT],
    ['', 20, FONT],
    ['Subtotal                            $5,540.00', 28, FONT],
    ['Sales tax (10.25%)                    $567.85', 28, FONT],
    ['TOTAL DUE                           $6,107.85', 32, FONT_BOLD],
    ['', 20, FONT],
    ['Payment terms: Net 30. Thank you for your business!', 24, FONT],
  ];
  const draw = [];
  let y = 120;
  for (const [text, size, font] of rows) {
    y += size + 22;
    if (text) draw.push('-font', font, '-pointsize', String(size), '-annotate', `+90+${y}`, text);
  }
  magick('-size', '1100x1000', 'xc:#fbfaf6', '-fill', '#1f2937', ...draw,
    '-attenuate', '0.15', '+noise', 'Gaussian', '-colorspace', 'Gray', out);
  return read(out);
}

const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const csv = (rows) => Buffer.from(rows.map((r) => r.join(',')).join('\n') + '\n');

// ── 6. Seed ──────────────────────────────────────────────────────────────────
const HAVE_MEDIA = !!(engines.magick && FONT);
async function seed() {
  if (!HAVE_MEDIA) throw new Error('ImageMagick (`magick`) and a TTF font are required to generate the demo assets.');
  const maria = tokenFor('maria.chen', { allow_versioning: true, upload_collision: 'overwrite' });
  const david = tokenFor('david.park', { allow_versioning: true, upload_collision: 'overwrite' });
  const sofia = tokenFor('sofia.ruiz', { allow_versioning: true, upload_collision: 'overwrite' });
  const james = tokenFor('james.okafor', { allow_legal_hold: true });

  for (const d of ['Marketing', 'Photos', 'Contracts', 'Invoices', 'Exports', 'Shared']) {
    await api(maria, 'POST', '/api/fm/mkdir', { disk: 'local', path: d });
  }
  // Where the Intake portals drop a client's files (recipient-side shots).
  for (const d of ['Clients', 'Clients/Acme Corp', 'Clients/Acme Corp/Onboarding', 'Clients/Acme Corp/Drops']) {
    await api(maria, 'POST', '/api/fm/mkdir', { disk: 'local', path: d });
  }

  // Photos
  const teamOffsite = photo('team-offsite.jpg', ['#fde68a', '#f59e0b', '#65a30d', '#365314'], '#fff7ed');
  const photos = {
    'alpine-lake.jpg': photo('alpine-lake.jpg', ['#bfdbfe', '#60a5fa', '#1e3a8a', '#0f172a']),
    'city-skyline.jpg': photo('city-skyline.jpg', ['#fecaca', '#fb7185', '#334155', '#0f172a'], '#fff1f2'),
    'coastal-sunrise.jpg': photo('coastal-sunrise.jpg', ['#fef3c7', '#fb923c', '#0e7490', '#164e63'], '#fffbeb'),
    'autumn-forest.jpg': photo('autumn-forest.jpg', ['#fed7aa', '#ea580c', '#7c2d12', '#431407']),
    'team-offsite.jpg': teamOffsite,
  };
  for (const [n, b] of Object.entries(photos)) await upload(sofia, `Photos/${n}`, b, 'image/jpeg');

  // Marketing (PDF + video posters live here)
  const guidelines = docPdf('brand-guidelines-2026.pdf', 'Brand Guidelines', '2026 edition', '#7c3aed', { cover: true });
  await upload(maria, 'Marketing/brand-guidelines-2026.pdf', guidelines, 'application/pdf');
  await upload(maria, 'Marketing/q4-campaign-brief.pdf',
    docPdf('q4-campaign-brief.pdf', 'Q4 Campaign', 'Holiday launch brief', '#0d9488', { cover: true }), 'application/pdf');
  await upload(david, 'Marketing/media-kit-2026.pdf',
    docPdf('media-kit-2026.pdf', 'Media Kit', 'Press & partners · 2026', '#e11d48', { cover: true }), 'application/pdf');
  if (engines.ffmpeg) {
    await upload(david, 'Marketing/product-launch-teaser.mp4',
      clip('product-launch-teaser.mp4', 'Introducing Aurora', 'Spring launch · 2026', '#4f46e5', '#0ea5e9'), 'video/mp4');
    await upload(sofia, 'Marketing/customer-story-northwind.mp4',
      clip('customer-story-northwind.mp4', 'Northwind × Acme', 'A customer story', '#f97316', '#db2777'), 'video/mp4');
  }
  await upload(sofia, 'Marketing/hero-banner.jpg', photo('hero-banner.jpg', ['#ddd6fe', '#a78bfa', '#4c1d95', '#1e1b4b'], '#faf5ff'), 'image/jpeg');
  await upload(sofia, 'Marketing/social-cover.jpg', photo('social-cover.jpg', ['#ccfbf1', '#2dd4bf', '#115e59', '#042f2e']), 'image/jpeg');

  // Contracts — the MSA goes through four revisions (→ version history).
  const nda = docPdf('nda-acme-corp.pdf', 'Mutual NDA', 'Northwind Studio × Acme Corp', '#334155');
  await upload(james, 'Contracts/nda-acme-corp.pdf', nda, 'application/pdf');
  await upload(james, 'Contracts/supplier-agreement-northwind.pdf',
    docPdf('supplier-agreement-northwind.pdf', 'Supplier Agreement', 'Northwind Trading Co.', '#1e40af'), 'application/pdf');
  await upload(david, 'Contracts/statement-of-work-q4.pdf',
    docPdf('statement-of-work-q4.pdf', 'Statement of Work', 'Q4 2026 · brand refresh', '#047857'), 'application/pdf');
  const revs = [[maria, 9, 'Draft v1'], [david, 12, 'Draft v2 — legal comments'], [sofia, 15, 'Draft v3 — pricing schedule'],
    [maria, 17, 'Final — redlines resolved'], [david, 18, 'Executed copy']];
  for (const [tok, lines, sub] of revs) {
    await upload(tok, 'Contracts/master-services-agreement.pdf',
      docPdf('master-services-agreement.pdf', 'Master Services Agreement', sub, '#111827', { lines, footer: `Northwind Studio × Acme Corp · ${sub}` }),
      'application/pdf');
  }

  // Invoices — four from 2018/19 (past a 7-year retention) + recent ones.
  const old = { 'INV-2018-0112.pdf': '2018-01-15', 'INV-2018-0347.pdf': '2018-04-02',
    'INV-2018-0921.pdf': '2018-09-21', 'INV-2019-0204.pdf': '2019-02-04' };
  for (const n of Object.keys(old)) {
    await upload(james, `Invoices/${n}`, docPdf(n, n.replace('.pdf', ''), 'Northwind Trading Co. → Acme Corp', '#475569', { lines: 9 }), 'application/pdf');
  }
  await upload(james, 'Invoices/INV-2026-0418.pdf',
    docPdf('INV-2026-0418.pdf', 'INV-2026-0418', 'Northwind Trading Co. → Acme Corp', '#475569', { lines: 9 }), 'application/pdf');
  await upload(james, 'Invoices/northwind-invoice-scan.png', invoiceScan('northwind-invoice-scan.png'), 'image/png');

  // Exports — two stale CRM/analytics dumps (past a 90-day rule) + a fresh one.
  const exportsAge = { 'crm-contacts-2026-03.csv': 210, 'web-analytics-2026-04.csv': 168 };
  for (const n of [...Object.keys(exportsAge), 'crm-contacts-2026-10.csv']) {
    // Each export's own name in the header comment keeps the bytes distinct, so
    // they don't show up as accidental duplicates.
    await upload(david, `Exports/${n}`, Buffer.concat([Buffer.from(`# ${n}\n`), csv([['email', 'name', 'company', 'stage'],
      ['ana@acme.example', 'Ana Silva', 'Acme Corp', 'customer'], ['li@globex.example', 'Li Wei', 'Globex', 'lead'],
      ['sam@initech.example', 'Sam Lee', 'Initech', 'trial'], ['noor@umbrella.example', 'Noor Haddad', 'Umbrella', 'lead']])]), 'text/csv');
  }

  // Shared — accidental copies (→ duplicate finder).
  await upload(sofia, 'Shared/team-offsite-copy.jpg', teamOffsite, 'image/jpeg');
  await upload(james, 'Shared/nda-acme-corp.pdf', nda, 'application/pdf');
  await upload(maria, 'Shared/brand-guidelines-2026.pdf', guidelines, 'application/pdf');

  // A little everyday activity for the audit log.
  // (Spaced a second apart: the Activity log sorts by whole-second timestamps.)
  await upload(david, 'Exports/tmp-export.csv', csv([['id'], ['1']]), 'text/csv');
  await pause(1100);
  await api(david, 'POST', '/api/fm/trash', { disk: 'local', path: 'Exports/tmp-export.csv' });
  await pause(1100);
  await api(sofia, 'POST', '/api/fm/rename', { disk: 'local', path: 'Marketing/social-cover.jpg', name: 'social-cover-2026.jpg' });

  // A legal hold on one of the old invoices (the retention preview skips it).
  // Only with the legal-hold module installed (a --only run of other shots may not have it).
  if (installed.includes('legal-hold')) {
    await pause(1100);
    await api(james, 'POST', '/api/fm/hold', { disk: 'local', path: 'Invoices/INV-2018-0921.pdf',
      reason: 'FY2018 tax audit — retain until the review closes' });
  }

  // ── Filesystem touch-ups (storage-resident bookkeeping only) ──
  for (const [n, date] of Object.entries(old)) {
    const t = new Date(date + 'T10:00:00Z');
    utimesSync(join(uploads, 'Invoices', n), t, t);
  }
  for (const [n, days] of Object.entries(exportsAge)) {
    const t = new Date(Date.now() - days * 86400e3);
    utimesSync(join(uploads, 'Exports', n), t, t);
  }
  // Spread the MSA's versions over the past days (seeding made them seconds apart).
  const vdir = join(uploads, '_fluxfiles', 'versions');
  for (const d of existsSync(vdir) ? readdirSync(vdir) : []) {
    const mf = join(vdir, d, 'manifest.json');
    if (!existsSync(mf)) continue;
    const m = JSON.parse(readFileSync(mf, 'utf8'));
    const ago = [3 * 3600, 26 * 3600, 3 * 86400 + 5 * 3600, 8 * 86400 + 2 * 3600];
    const now = Math.floor(Date.now() / 1000);
    m.versions.forEach((v, i) => { v.ts = now - (ago[i] ?? (i + 6) * 86400); });
    writeFileSync(mf, JSON.stringify(m, null, 2));
  }
  // Two Marketing files already in the archive → the backup reports "skipped".
  mkdirSync(join(core, 'storage', 'archive', 'Marketing'), { recursive: true });
  for (const n of ['brand-guidelines-2026.pdf', 'hero-banner.jpg']) {
    copyFileSync(join(uploads, 'Marketing', n), join(core, 'storage', 'archive', 'Marketing', n));
  }
}

// ── 7. Shots ─────────────────────────────────────────────────────────────────
const UI_USER = 'maria.chen';
const card = (page, name) => page.locator(`.file-card:has(.fname:text-is(${JSON.stringify(name)}))`);

async function openUi(page, extraClaims = {}) {
  const tok = tokenFor(UI_USER, extraClaims);
  await page.goto(`${BASE}/public/index.html?token=${tok}&disk=local`);
  await page.locator('.ff-app').waitFor({ state: 'visible', timeout: 15000 });
  await page.waitForLoadState('networkidle');
}
async function enter(page, folder) {
  await card(page, folder).dblclick();
  await page.locator('.ff-breadcrumb, .breadcrumb').getByText(folder, { exact: true }).first()
    .waitFor({ timeout: 10000 }).catch(() => {});
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(300);
}
async function contextMenu(page, name, item) {
  await card(page, name).click({ button: 'right' });
  const menu = page.locator('.ff-context-menu');
  await menu.waitFor({ state: 'visible' });
  await menu.getByText(item, { exact: true }).click();
}
async function settle(page) {
  await page.mouse.move(2, VIEWPORT.height - 2);
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(600); // x-transition + blur
}
async function assertClean(page, dialog) {
  const toastErr = page.locator('.ff-toast.ff-toast-error');
  if (await toastErr.isVisible().catch(() => false)) throw new Error('error toast visible: ' + await toastErr.innerText());
  if (dialog) {
    const errs = dialog.locator('.ff-new-folder-error:visible');
    if (await errs.count()) throw new Error('error in dialog: ' + await errs.first().innerText());
  }
}

const SHOTS = {
  versioning: { paid: ['versioning'], async run(page) {
    await openUi(page, { allow_versioning: true });
    await enter(page, 'Contracts');
    await contextMenu(page, 'master-services-agreement.pdf', 'Version history');
    const dialog = page.getByRole('dialog', { name: 'Version history' });
    await dialog.locator('tbody tr').nth(2).waitFor({ timeout: 10000 });
    return dialog;
  } },

  ocr: { paid: ['ocr'], needs: ['tesseract'], async run(page) {
    await openUi(page, { allow_ocr: true });
    await enter(page, 'Invoices');
    await contextMenu(page, 'northwind-invoice-scan.png', 'Extract text (OCR)');
    const dialog = page.getByRole('dialog', { name: 'Extract text (OCR)' });
    await dialog.getByRole('button', { name: 'Extract text' }).click();
    await dialog.locator('textarea').waitFor({ state: 'visible', timeout: 30000 });
    const text = await dialog.locator('textarea').inputValue();
    if (!/NORTHWIND/i.test(text)) throw new Error('OCR text looks wrong: ' + text.slice(0, 120));
    return dialog;
  } },

  'virus-scan': { paid: ['virus'], async run(page) {
    await openUi(page, { allow_virus_scan: true });
    await enter(page, 'Contracts');
    await contextMenu(page, 'supplier-agreement-northwind.pdf', 'Scan for viruses');
    const dialog = page.getByRole('dialog', { name: 'Virus scan' });
    await dialog.locator('.ff-scan-clean').waitFor({ state: 'visible', timeout: 30000 });
    return dialog;
  } },

  backup: { paid: ['backup'], async run(page) {
    await openUi(page, { allow_backup: true, disks: ['local', 'archive'] });
    await contextMenu(page, 'Marketing', 'Back up folder');
    const dialog = page.getByRole('dialog', { name: 'Back up folder' });
    await dialog.locator('select').selectOption('archive');
    await dialog.getByRole('button', { name: 'Start backup' }).click();
    await dialog.locator('.ff-scan-result').waitFor({ state: 'visible', timeout: 30000 });
    return dialog;
  } },

  'audit-export': { paid: ['audit-export'], async run(page) {
    await openUi(page, { allow_audit_export: true });
    await page.getByRole('button', { name: 'Activity' }).first().click();
    const dialog = page.getByRole('dialog', { name: 'Activity' });
    await dialog.locator('.ff-activity-table tbody tr').first().waitFor({ timeout: 10000 });
    await dialog.getByRole('button', { name: 'Integrity check' }).click();
    await dialog.locator('.ff-integrity .ff-scan-result').first().waitFor({ timeout: 30000 });
    await dialog.getByRole('button', { name: 'Verify log' }).click();
    await dialog.getByText(/Log intact — \d+ entries verified/).waitFor({ timeout: 30000 });
    return dialog;
  } },

  retention: { paid: ['legal-hold'], async run(page) {
    await openUi(page, { allow_legal_hold: true, retention_rules: [
      { path: 'Invoices', days: 2555, action: 'trash' }, { path: 'Exports', days: 90, action: 'delete' }] });
    await page.getByRole('button', { name: 'Activity' }).first().click();
    await page.getByRole('button', { name: 'Retention' }).click();
    const dialog = page.getByRole('dialog', { name: 'Retention' });
    await dialog.getByRole('button', { name: 'Preview' }).click();
    await dialog.getByText(/would be affected/).waitFor({ timeout: 30000 });
    // Retention opens on top of the Activity panel; drop the panel underneath so
    // the backdrop is the file grid (one dim layer, like the other shots).
    await page.evaluate(() => { window.Alpine.$data(document.querySelector('.ff-app')).showActivity = false; });
    return dialog;
  } },

  duplicates: { async run(page) {
    await openUi(page);
    await page.getByRole('button', { name: 'Storage usage' }).first().click();
    const modal = page.locator('.ff-usage-modal');
    await modal.getByRole('button', { name: 'Find duplicates' }).click();
    await modal.locator('.ff-dupe-group').nth(1).waitFor({ timeout: 30000 });
    await modal.locator('.ff-dupes').evaluate((el) => el.scrollIntoView({ block: 'end' }));
    return modal;
  } },

  posters: { needs: ['gs', 'ffmpeg'], async run(page) {
    await openUi(page);
    await enter(page, 'Marketing');
    const posters = page.locator('.ff-thumb-poster img');
    await posters.nth(4).waitFor({ timeout: 15000 });
    await page.waitForFunction(() => [...document.querySelectorAll('.file-card img')].every((i) => i.complete && i.naturalWidth > 0));
    return null;
  } },

  // ── Recipient side of Share / Intake (the public pages a client opens) ──
  'share-recipient': { paid: ['share'], async run(page) {
    await brandAssets(page);
    const share = await api(operatorToken(), 'POST', '/api/fm/share', { disk: 'local', path: 'Marketing/hero-banner.jpg',
      ttl: 14 * 86400, label: 'Final hero image for the Aurora launch, approved for web and print.' });
    await page.goto(share.url);
    await page.locator('#view:not(.hidden)').waitFor({ timeout: 15000 });
    await page.locator('#preview img').waitFor({ state: 'visible', timeout: 15000 });
    await page.waitForFunction(() => { const i = document.querySelector('#preview img'); return i && i.complete && i.naturalWidth > 0; });
    await page.locator('#brandView img').waitFor({ state: 'visible' });
    return page.locator('.card');
  } },

  'intake-portal': { paid: ['intake'], async run(page) {
    await brandAssets(page);
    const portal = await api(operatorToken(), 'POST', '/api/fm/intake', { disk: 'local', path: 'Clients/Acme Corp',
      ttl: 14 * 86400, label: 'Send files to Northwind Studio', max_files: 25, max_mb: 50,
      allowed_ext: ['pdf', 'jpg', 'png', 'zip'] });
    await dropIntoPortal(page, portal.url);
    return page.locator('.card');
  } },

  'intake-request': { paid: ['intake'], async run(page) {
    await brandAssets(page);
    const portal = await api(operatorToken(), 'POST', '/api/fm/intake', { disk: 'local', path: 'Clients/Acme Corp/Onboarding',
      ttl: 21 * 86400, label: 'Brand refresh: onboarding documents', max_mb: 50,
      request: {
        items: [
          { label: 'Signed statement of work', required: true, ext: ['pdf'] },
          { label: 'Logo files (vector)', required: true, ext: ['pdf', 'eps', 'zip'] },
          { label: 'Brand guidelines in use today', required: true, ext: ['pdf'] },
          { label: 'Product photos', required: false, ext: ['jpg', 'png', 'zip'] },
        ],
        due_at: Math.floor(Date.now() / 1000) + 9 * 86400,
        message: 'Hi Ana, to kick off the brand refresh we need a few things from your team. '
          + 'Upload each one below; the bar shows what we still need.',
      } });
    await page.goto(portal.url);
    await page.locator('.rq-item').nth(3).waitFor({ timeout: 15000 });
    const uploads = [[0, 'statement-of-work-signed.pdf', A.sow], [1, 'acme-logo-pack.zip', A.logoZip],
      [3, 'product-shoot-01.jpg', A.shoot1], [3, 'product-shoot-02.jpg', A.shoot2]];
    for (const [i, name, buffer] of uploads) {
      await page.locator('.rq-item').nth(i).locator('input[type=file]')
        .setInputFiles({ name, mimeType: mimeOf(name), buffer });
      await page.locator('.list .row', { hasText: name }).locator('.st-ok').waitFor({ timeout: 20000 });
    }
    await page.getByText('2 of 3 required documents received').waitFor({ timeout: 10000 });
    // The per-file progress rows under the checklist repeat what the ✓ counts
    // already say and push the card past the fold; the shot is the checklist.
    await page.locator('#list').evaluate((el) => { el.style.display = 'none'; });
    return page.locator('.card');
  } },

  // The owner's "files received" digest, sent for real through the portal page's
  // drop (one e-mail per drop) into a local SMTP catcher. The shot is a plain
  // mail-reader card filled VERBATIM from the caught message (From, To, Subject,
  // Date, text body via Mailpit's API): nothing in it is written by this script.
  'notice-email': { paid: ['intake'], needsMail: true, async run(page) {
    await fetch(`${MAILPIT}/api/v1/messages`, { method: 'DELETE' });
    await brandAssets(page);
    const portal = await api(operatorToken({ notify_to: ['hello@northwind.example'], notify_from_name: 'Northwind Studio',
      notify_locale: 'en' }), 'POST', '/api/fm/intake', { disk: 'local', path: 'Clients/Acme Corp/Drops',
      ttl: 14 * 86400, label: 'Send files to Northwind Studio', allowed_ext: ['pdf', 'jpg', 'png', 'zip'] });
    await dropIntoPortal(page, portal.url);
    let msg = null;
    for (let i = 0; i < 60 && !msg; i++) {
      const j = await (await fetch(`${MAILPIT}/api/v1/messages`)).json();
      msg = (j.messages || [])[0] || null;
      if (!msg) await pause(500);
    }
    if (!msg) throw new Error('no notice e-mail reached the SMTP catcher');
    const m = await (await fetch(`${MAILPIT}/api/v1/message/${msg.ID}`)).json();
    if (m.HTML) throw new Error('the notice has an HTML part now: shoot it as HTML instead');
    await page.unroute('https://northwind.example/**');
    await page.setContent(mailCard(m));
    return page.locator('.mail');
  } },
};

/** A neutral mail-reader card for one caught message (all text escaped, verbatim). */
function mailCard(m) {
  const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
  const addr = (a) => (a.Name ? `${esc(a.Name)} <span class="a">&lt;${esc(a.Address)}&gt;</span>` : esc(a.Address));
  const from = m.From || {};
  const date = new Date(m.Date).toLocaleString('en-US', { dateStyle: 'medium', timeStyle: 'short' });
  return `<!doctype html><html><head><meta charset="utf-8"><style>
    body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; background:#f5f5f7;
           font-family: ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; color:#1b1b22; }
    .mail { width:760px; background:#fff; border:1px solid rgba(0,0,0,.1); border-radius:14px; box-shadow:0 10px 40px rgba(0,0,0,.10); overflow:hidden; }
    .hd { padding:24px 28px 18px; border-bottom:1px solid rgba(0,0,0,.08); }
    h1 { font-size:20px; margin:0 0 16px; line-height:1.35; }
    .row { display:flex; align-items:center; gap:12px; }
    .av { width:40px; height:40px; border-radius:50%; background:#0f766e; color:#fff; display:flex; align-items:center; justify-content:center;
          font-weight:700; font-size:17px; flex:none; }
    .who { flex:1; font-size:14px; line-height:1.5; }
    .who b { font-weight:600; } .a, .to, .dt { color:#6b7280; } .dt { font-size:13px; white-space:nowrap; }
    .bd { padding:22px 28px 28px; font-size:15px; line-height:1.6; white-space:pre-wrap; overflow-wrap:break-word; } .nw { white-space:nowrap; }
  </style></head><body><div class="mail">
    <div class="hd"><h1>${esc(m.Subject)}</h1>
      <div class="row"><div class="av">${esc((from.Name || from.Address || '?').trim()[0].toUpperCase())}</div>
        <div class="who"><b>${addr(from)}</b><div class="to">to ${(m.To || []).map(addr).join(', ')}</div></div>
        <div class="dt">${esc(date)}</div></div></div>
    <div class="bd">${esc(String(m.Text || '').replace(/\s+$/, ''))
    // Layout only: keep a timestamp on one line (the browser would break it at a hyphen).
    .replace(/\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})? UTC/g, (t) => `<span class="nw">${t}</span>`)}</div>
  </div></body></html>`;
}

/** An operator token that may create shares/portals, with Northwind Studio's branding. */
function operatorToken(extra = {}) {
  const brand = { name: 'Northwind Studio', logo_url: 'https://northwind.example/logo.png',
    color: '#0f766e', link_url: 'https://northwind.example/' };
  return tokenFor(UI_USER, { allow_share: true, allow_intake: true, perms: ['read', 'write', 'delete'],
    share_brand_name: brand.name, share_brand_logo_url: brand.logo_url, share_brand_color: brand.color, share_brand_link_url: brand.link_url,
    intake_brand_name: brand.name, intake_brand_logo_url: brand.logo_url, intake_brand_color: brand.color, intake_brand_link_url: brand.link_url,
    ...extra });
}

// The demo brand's logo, served to the browser for https://northwind.example/logo.png
// (a fictional host: the request never leaves Playwright).
let logoPng = null;
async function brandAssets(page) {
  if (!logoPng) {
    const out = join(assets, 'northwind-logo.png');
    magick('-size', '96x96', 'xc:none', '-fill', '#0f766e', '-draw', 'roundrectangle 0,0 95,95 20,20',
      '-font', FONT_BOLD, '-fill', 'white', '-pointsize', '60', '-gravity', 'center', '-annotate', '+0+2', 'N', out);
    logoPng = read(out);
  }
  await page.route('https://northwind.example/**', (route) => route.fulfill({ status: 200, contentType: 'image/png', body: logoPng }));
}

const mimeOf = (n) => ({ pdf: 'application/pdf', jpg: 'image/jpeg', png: 'image/png', zip: 'application/zip' })[n.split('.').pop()];

/** Client-side files for the portal shots, generated once. */
const A = {
  get sow() { return this._sow ??= docPdf('statement-of-work-signed.pdf', 'Statement of Work', 'Signed · Acme Corp', '#047857'); },
  get brief() { return this._brief ??= docPdf('acme-brand-brief.pdf', 'Brand Brief', 'Acme Corp · 2027 refresh', '#b45309', { cover: true }); },
  get shoot1() { return this._s1 ??= photo('product-shoot-01.jpg', ['#e0f2fe', '#38bdf8', '#0c4a6e', '#082f49'], '#f0f9ff'); },
  get shoot2() { return this._s2 ??= photo('product-shoot-02.jpg', ['#fce7f3', '#f472b6', '#831843', '#500724']); },
  get logoZip() {
    if (!this._zip) {
      // A real (stored, uncompressed) zip with one file, so the extension check
      // and any content sniffing see a genuine archive.
      const name = Buffer.from('acme-logo.eps');
      const data = Buffer.from('%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 100 100\n%%EOF\n');
      const crc = crc32(data);
      const lh = Buffer.alloc(30); lh.writeUInt32LE(0x04034b50, 0); lh.writeUInt16LE(20, 4); lh.writeUInt32LE(crc, 14);
      lh.writeUInt32LE(data.length, 18); lh.writeUInt32LE(data.length, 22); lh.writeUInt16LE(name.length, 26);
      const ch = Buffer.alloc(46); ch.writeUInt32LE(0x02014b50, 0); ch.writeUInt16LE(20, 4); ch.writeUInt16LE(20, 6);
      ch.writeUInt32LE(crc, 16); ch.writeUInt32LE(data.length, 20); ch.writeUInt32LE(data.length, 24); ch.writeUInt16LE(name.length, 28);
      const cdOff = lh.length + name.length + data.length;
      const eo = Buffer.alloc(22); eo.writeUInt32LE(0x06054b50, 0); eo.writeUInt16LE(1, 8); eo.writeUInt16LE(1, 10);
      eo.writeUInt32LE(ch.length + name.length, 12); eo.writeUInt32LE(cdOff, 16);
      this._zip = Buffer.concat([lh, name, data, ch, name, eo]);
    }
    return this._zip;
  },
};
function crc32(buf) {
  let c, crc = 0xffffffff;
  for (const b of buf) { c = (crc ^ b) & 0xff; for (let k = 0; k < 8; k++) c = c & 1 ? (c >>> 1) ^ 0xedb88320 : c >>> 1; crc = (crc >>> 8) ^ c; }
  return (crc ^ 0xffffffff) >>> 0;
}

/** Open a portal and drop three files into it through the page, as a client would. */
async function dropIntoPortal(page, url) {
  await page.goto(url);
  await page.locator('#form:not(.hidden)').waitFor({ timeout: 15000 });
  await page.locator('#file:not([disabled])').waitFor({ state: 'attached', timeout: 10000 });
  const files = [['acme-brand-brief.pdf', A.brief], ['product-shoot-01.jpg', A.shoot1], ['product-shoot-02.jpg', A.shoot2]];
  await page.locator('#file').setInputFiles(files.map(([name, buffer]) => ({ name, mimeType: mimeOf(name), buffer })));
  for (const [name] of files) {
    await page.locator('.list .row', { hasText: name }).locator('.st-ok').waitFor({ timeout: 20000 });
  }
  await page.waitForLoadState('networkidle');
}

// ── 7b. WordPress.org plugin-page shots (--set=wporg) ───────────────────────
// Free features only: the server has no paid module and no licence, and every
// token carries pro_hints=false, so no "Pro" affordance can render.
const EXTRA_DISKS = [...(S3_ENDPOINT ? ['s3'] : []), ...(SFTP_PORT ? ['sftp'] : [])];
const WP_USER = 'maria.chen';

async function seedWporg() {
  if (!HAVE_MEDIA) throw new Error('ImageMagick (`magick`) and a TTF font are required to generate the demo assets.');
  const tok = tokenFor(WP_USER, { upload_collision: 'overwrite' });
  for (const d of ['Blog', 'Products', 'Downloads', 'Team', 'Videos']) {
    await api(tok, 'POST', '/api/fm/mkdir', { disk: 'local', path: d });
  }
  // Root: a few site-wide assets next to the folders.
  await upload(tok, 'homepage-hero.jpg', photo('homepage-hero.jpg', ['#ddd6fe', '#a78bfa', '#4c1d95', '#1e1b4b'], '#faf5ff'), 'image/jpeg');
  await upload(tok, 'coastal-sunrise.jpg', photo('coastal-sunrise.jpg', ['#fef3c7', '#fb923c', '#0e7490', '#164e63'], '#fffbeb'), 'image/jpeg');
  await upload(tok, 'alpine-lake.jpg', photo('alpine-lake.jpg', ['#bfdbfe', '#60a5fa', '#1e3a8a', '#0f172a']), 'image/jpeg');
  await upload(tok, 'about-us-banner.jpg', photo('about-us-banner.jpg', ['#ccfbf1', '#2dd4bf', '#115e59', '#042f2e']), 'image/jpeg');
  await upload(tok, 'price-list-2026.pdf',
    docPdf('price-list-2026.pdf', 'Price List', '2026 · all products', '#0d9488', { cover: true }), 'application/pdf');
  if (engines.ffmpeg) {
    await upload(tok, 'product-tour.mp4',
      clip('product-tour.mp4', 'Product Tour', 'Two minutes, start to finish', '#4f46e5', '#0ea5e9'), 'video/mp4');
  }
  // Blog: post images.
  const blog = {
    'autumn-forest.jpg': ['#fed7aa', '#ea580c', '#7c2d12', '#431407'],
    'city-skyline.jpg': ['#fecaca', '#fb7185', '#334155', '#0f172a', '#fff1f2'],
    'desert-dunes.jpg': ['#fde68a', '#f59e0b', '#b45309', '#78350f', '#fffbeb'],
    'northern-lights.jpg': ['#a7f3d0', '#059669', '#1e293b', '#020617'],
    'spring-meadow.jpg': ['#e0f2fe', '#7dd3fc', '#65a30d', '#365314', '#fefce8'],
    'harbor-at-dusk.jpg': ['#fbcfe8', '#c084fc', '#1e3a8a', '#0f172a', '#fdf4ff'],
    'mountain-trail.jpg': ['#e2e8f0', '#94a3b8', '#3f6212', '#1a2e05'],
    'lavender-field.jpg': ['#fae8ff', '#e879f9', '#6b21a8', '#3b0764', '#fdf4ff'],
  };
  for (const [n, c] of Object.entries(blog)) {
    await upload(tok, `Blog/${n}`, photo(n, c.slice(0, 4), c[4] || null), 'image/jpeg');
  }
  await upload(tok, 'Blog/coastal-sunrise.jpg', photo('coastal-sunrise.jpg', ['#fef3c7', '#fb923c', '#0e7490', '#164e63'], '#fffbeb'), 'image/jpeg');
  // Products + Downloads.
  for (const [n, c] of Object.entries({ 'aurora-desk-lamp.jpg': ['#f1f5f9', '#cbd5e1', '#475569', '#1e293b', '#fef9c3'],
    'nimbus-chair.jpg': ['#ecfccb', '#84cc16', '#3f6212', '#1a2e05'] })) {
    await upload(tok, `Products/${n}`, photo(n, c.slice(0, 4), c[4] || null), 'image/jpeg');
  }
  await upload(tok, 'Downloads/user-manual.pdf',
    docPdf('user-manual.pdf', 'User Manual', 'Aurora desk lamp', '#1e40af'), 'application/pdf');
  await upload(tok, 'Downloads/press-kit-2026.pdf',
    docPdf('press-kit-2026.pdf', 'Press Kit', '2026 edition', '#e11d48', { cover: true }), 'application/pdf');
  // The extra disks must really work: one folder on each, through the API.
  for (const d of EXTRA_DISKS) {
    // (a re-run against the same containers finds it already there — fine)
    await api(tokenFor(WP_USER, { disks: ['local', ...EXTRA_DISKS] }), 'POST', '/api/fm/mkdir', { disk: d, path: 'Backups' })
      .catch((e) => { if (!/folder_exists/.test(e.message)) throw e; });
  }
}

async function openWp(page, extraClaims = {}) {
  const disks = ['local', ...EXTRA_DISKS];
  const tok = tokenFor(WP_USER, { disks, ...extraClaims });
  // Dev-only ?token= boot; the app strips it from the URL on load, and the
  // screenshot is of the page only (no browser chrome / URL bar). `disks` is
  // the standalone page's disk-switcher list (an embed passes it via the SDK).
  await page.goto(`${BASE}/public/index.html?token=${tok}&disk=local&disks=${disks.join(',')}`);
  await page.locator('.ff-app').waitFor({ state: 'visible', timeout: 15000 });
  await page.waitForLoadState('networkidle');
}
async function imagesLoaded(page) {
  await page.waitForFunction(() => [...document.querySelectorAll('.file-card img')]
    .every((i) => i.complete && i.naturalWidth > 0), null, { timeout: 20000 });
}

const WPORG_SHOTS = {
  // 1 — the grid: folders, photo thumbnails, PDF + video posters.
  'screenshot-1': { needs: ['gs'], async run(page) {
    await openWp(page);
    await page.locator('.ff-thumb-poster img').first().waitFor({ timeout: 15000 });
    await imagesLoaded(page);
    return null;
  } },

  // 2 — an image open in the details panel's built-in crop editor.
  'screenshot-2': { async run(page) {
    await openWp(page);
    await enter(page, 'Blog');
    await imagesLoaded(page);
    await card(page, 'coastal-sunrise.jpg').click();
    const detail = page.locator('.ff-detail.open');
    await detail.waitFor({ timeout: 10000 });
    await detail.getByRole('button', { name: process.env.FF_WPORG_TAB || 'Crop', exact: true }).click();
    await page.waitForTimeout(800);
    return null;
  } },

  // 3 — several files uploading (throttled so the bar is mid-way), with the
  // disk switcher showing every configured disk.
  'screenshot-3': { async capture(page, path) {
    await openWp(page);
    await enter(page, 'Blog');
    await imagesLoaded(page);
    const files = ['spring-collection.jpg', 'studio-backdrop.jpg', 'team-photo-2026.jpg', 'workshop-banner.jpg'].map((n, i) => ({
      name: n, mimeType: 'image/jpeg',
      buffer: photo(n, [['#fee2e2', '#f87171', '#7f1d1d', '#450a0a'], ['#e0e7ff', '#818cf8', '#312e81', '#1e1b4b'],
        ['#dcfce7', '#4ade80', '#14532d', '#052e16'], ['#ffedd5', '#fb923c', '#7c2d12', '#431407']][i]),
    }));
    await page.mouse.move(2, VIEWPORT.height - 2); // no card hover in the shot
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('Network.enable');
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 40, downloadThroughput: -1, uploadThroughput: 40 * 1024 });
    await page.locator('.ff-dropzone input[type=file]').setInputFiles(files);
    await page.waitForFunction(() => {
      const a = window.Alpine.$data(document.querySelector('.ff-app'));
      return a.uploading && a.uploadCurrentIndex === 2 && a.uploadProgress >= 35;
    }, null, { timeout: 60000, polling: 50 });
    await page.waitForTimeout(500); // let the bar's CSS width transition catch up with the % label
    await page.screenshot({ path });
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
  } },

  // 4 is the block-editor shot (wporg-editor.mjs, needs wp-env). This dark-mode
  // alternative only runs when asked for: --only=dark (→ dark.png).
  dark: { theme: 'dark', optional: true, async run(page) {
    await openWp(page);
    await enter(page, 'Blog');
    await imagesLoaded(page);
    return null;
  } },
};

// ── main ─────────────────────────────────────────────────────────────────────
const results = [];
try {
  await waitForServer();
  log(`server up on ${BASE} (core copy: ${core})`);
  await (WPORG ? seedWporg() : seed());
  log('demo content seeded');

  mkdirSync(outDir, { recursive: true }); // FAILED-*.png always land here
  mkdirSync(OUT, { recursive: true });
  const browser = await chromium.launch();
  for (const [id, shot] of Object.entries(WPORG ? WPORG_SHOTS : SHOTS)) {
    if (ONLY && !ONLY.has(id)) continue;
    const file = WPORG ? `${id}.png` : `fluxfiles-demo-${id}.png`;
    if (shot.optional && !ONLY) continue;
    const missing = (shot.needs || []).filter((b) => !engines[b]);
    if (missing.length) { results.push([file, `skipped — missing ${missing.join(', ')}`]); continue; }
    if (shot.paid && !(licensed && shot.paid.every((m) => installed.includes(m)))) {
      results.push([file, 'skipped — paid module not installed/licensed here']); continue;
    }
    if (shot.needsMail && !(SMTP && MAILPIT)) {
      results.push([file, 'skipped — needs --smtp and --mailpit (see README)']); continue;
    }
    const ctx = await browser.newContext({ viewport: VIEWPORT, deviceScaleFactor: 1,
      locale: 'en-US', colorScheme: shot.theme || 'light' });
    await ctx.addInitScript((theme) => { try { localStorage.setItem('fluxfiles_theme', theme); } catch { /* opaque origin */ } }, shot.theme || 'light');
    const page = await ctx.newPage();
    try {
      if (shot.capture) {
        await shot.capture(page, join(OUT, file)); // shots that must not wait for networkidle
      } else {
        const dialog = await shot.run(page);
        await settle(page);
        await assertClean(page, dialog);
        await page.screenshot({ path: join(OUT, file) });
      }
      results.push([file, 'ok']);
      if (COPY_TO) copyFileSync(join(OUT, file), join(COPY_TO, file));
    } catch (e) {
      await page.screenshot({ path: join(outDir, `FAILED-${file}`) }).catch(() => {});
      results.push([file, `FAILED — ${e.message.split('\n')[0]}`]);
    } finally {
      await ctx.close();
    }
  }
  await browser.close();
} finally {
  cleanup();
}

console.log(`\nvirus engine: ${virusEngine === 'stub' ? 'demo clamdscan stand-in (no ClamAV on this machine)' : 'ClamAV'}`);
for (const [f, s] of results) console.log(`${s === 'ok' ? '✔' : '✘'} ${f}  ${s}`);
console.log(`\noutput: ${OUT}${COPY_TO ? `\ncopied to: ${COPY_TO}` : ''}`);
process.exitCode = results.some(([, s]) => s.startsWith('FAILED')) ? 1 : 0;
