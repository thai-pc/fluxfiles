// Stamp the content hashes of the lazily loaded files into src/main.js. Run by
// scripts/build-ui.sh, after the chunks are built and before fm.js is.
//   FM_VENDOR_VER  the vendor trees (the ?v= of the CodeMirror files)
//   FM_CHUNK_VER   assets/ui/<name>.min.js, first 10 hex of the file's md5 (the ?v= of
//                  the chunk URL, and the allow-list of chunk names the loader accepts)
// Hash = first 10 hex of md5 over, per file sorted by relative path:
//   <relpath> NUL <bytes> NUL
// tests/unit/test-vendor-ver.php recomputes the same values and fails when stale.
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync, writeFileSync, statSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// An optional argv[2] points at another assets dir (tests/unit/test-ui-chunks.php stamps a synthetic one).
const assets = process.argv[2] || join(dirname(fileURLToPath(import.meta.url)), '..', 'packages', 'core', 'assets');

function files(dir, rel = '') {
    let out = [];
    for (const name of readdirSync(join(dir, rel))) {
        const r = rel ? rel + '/' + name : name;
        if (statSync(join(dir, r)).isDirectory()) out = out.concat(files(dir, r));
        else out.push(r);
    }
    return out;
}

function treeHash(name) {
    const dir = join(assets, 'vendor', name);
    const h = createHash('md5');
    for (const r of files(dir).sort()) {
        h.update(r + '\0').update(readFileSync(join(dir, r))).update('\0');
    }
    return h.digest('hex').slice(0, 10);
}

function chunkVers() {
    const dir = join(assets, 'ui');
    const out = [];
    for (const f of existsSync(dir) ? readdirSync(dir).sort() : []) {
        const m = /^([a-z0-9-]+)\.min\.js$/.exec(f);
        if (m) out.push(`'${m[1]}': '${createHash('md5').update(readFileSync(join(dir, f))).digest('hex').slice(0, 10)}'`);
    }
    return out;
}

const p = join(assets, 'src', 'main.js');
let src = readFileSync(p, 'utf8');
function stamp(re, line) {
    const out = src.replace(re, line);
    if (out === src && !src.includes(line)) {
        console.error('marker not found in src/main.js: ' + re);
        process.exit(1);
    }
    src = out;
    console.log('==> ' + line);
}
stamp(/^const FM_VENDOR_VER = .*\/\/ vendor-ver$/m, `const FM_VENDOR_VER = { codemirror: '${treeHash('codemirror')}' }; // vendor-ver`);
stamp(/^const FM_CHUNK_VER = .*\/\/ chunk-ver$/m, `const FM_CHUNK_VER = { ${chunkVers().join(', ')} }; // chunk-ver`);
writeFileSync(p, src);
