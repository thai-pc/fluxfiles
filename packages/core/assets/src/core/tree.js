// Sidebar folder tree: lazy expand/collapse and the flattened rows.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function tree() {
    return {
        // ── Sidebar folder tree (lazy expand/collapse) ──────────────────────
        // Fetch a directory's child folders once and cache them ('' = root).
        async loadDirChildren(key) {
            if (this.dirChildren[key] !== undefined || this.treeLoading[key]) return;
            this.treeLoading[key] = true;
            const gen = this._treeGen;
            try {
                const res = await this.api('GET',
                    '/api/fm/list?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(key) +
                    '&limit=' + encodeURIComponent(this.listLimit) + '&dirs_only=1');
                if (gen !== this._treeGen) return;
                const items = Array.isArray(res) ? res : (res?.items || []);
                this.dirChildren[key] = items
                    .filter(i => i.type === 'dir')
                    .map(d => ({ key: d.key, name: d.name }));
            } catch (e) {
                if (gen === this._treeGen) this.dirChildren[key] = []; // best-effort: one bad node shouldn't break the tree
            } finally {
                if (gen === this._treeGen) delete this.treeLoading[key];
            }
        },

        async toggleDir(key) {
            if (this.expandedDirs[key]) {
                delete this.expandedDirs[key];
            } else {
                this.expandedDirs[key] = true;
                await this.loadDirChildren(key);
            }
        },

        // Auto-expand the trail down to the current folder so the tree always
        // shows where you are (the breadcrumb's vertical twin) while still
        // letting you open sibling branches.
        async syncTreeToPath() {
            const gen = this._treeGen;
            await this.loadDirChildren('');
            const parts = this.currentPath.split('/').filter(Boolean);
            let cum = '';
            for (const p of parts) {
                if (gen !== this._treeGen) return;   // left the disk or account meanwhile
                cum = cum ? cum + '/' + p : p;
                this.expandedDirs[cum] = true;
                await this.loadDirChildren(cum);
            }
        },

        // Flatten the expanded tree into renderable rows (Alpine has no recursion).
        get flatTree() {
            const rows = [];
            const walk = (key, depth) => {
                for (const child of (this.dirChildren[key] || [])) {
                    const loaded = this.dirChildren[child.key];
                    rows.push({
                        key: child.key,
                        name: child.name,
                        depth,
                        expanded: !!this.expandedDirs[child.key],
                        loading: !!this.treeLoading[child.key],
                        // Unknown until loaded → show the chevron optimistically.
                        hasChildren: loaded === undefined ? true : loaded.length > 0,
                    });
                    if (this.expandedDirs[child.key]) walk(child.key, depth + 1);
                }
            };
            walk('', 0);
            return rows;
        },
    };
}
