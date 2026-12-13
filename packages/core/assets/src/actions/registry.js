// Action registry: ONE set of tables for the actions the UI offers on an item or on the
// selection, and the surfaces that render them:
//   menu   desktop context menu (items)         sheet  mobile action sheet (items, same table)
//   bar    mobile bottom bar (selection)         bulk   toolbar contextual buttons (selection)
//   more   selection part of the mobile "more" menu
//   panel  action rows of the detail panel (Info tab; items, item = the open file)
//
// An entry:
//   id       stable key (x-for :key), unique within its surface
//   label    i18n key, resolved with t() when the list is built; or (vm, item) => string
//   icon     inner SVG markup (spread from ICON); vb is the viewBox edge. REQUIRED on every surface
//            except bulk, whose template skips the <svg> when there is none (move, copy to disk)
//   group    'main' | 'danger' (danger renders after the divider, red)
//   when     (vm, item) => bool   visibility. Reuses the existing gates (_hasPerm, proGate
//            getters, canXFile) and keeps their short-circuit order, because evaluating a
//            gate can kick a lazy fetch (proGate -> loadLicense). `item` is null for the
//            selection surfaces (bar, bulk, more): they read vm.selected.
//   disabled (vm, item) => bool   optional enablement
//   title    (vm, item) => string optional tooltip; tip: true makes it the label (panel rows)
//   cls      optional extra class on the button; suffix (vm) => string optional trailing text
//   run      (vm, item) => void   the handler; the template closes its own surface around it
//
// `{ slot: id }` reserves the place of a registered UI module action (FluxFilesUI.register,
// core/modules.js) in a per-item table.
//
// A table's order IS the display order. Tables are module constants: no per-instance state.
// To add an action: add an entry to the table(s) of the surface(s) that should show it (an
// icon goes in ICON once), then `bash scripts/build-ui.sh`; the templates need no change.
// action-registry.spec.ts pins every surface's entries, so extend its snapshot deliberately.

// Icons, once each; vb is the viewBox edge. Entries spread them in (`...ICON.move`).
const ICON = {
    info: { vb: 24, icon: '<g stroke="currentColor" stroke-width="1.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></g>' },
    rename: { vb: 12, icon: '<path d="M8.5 1.5l2 2-7 7H1.5V8.5z" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    versions: { vb: 12, icon: '<circle cx="6" cy="6" r="4.5" stroke="currentColor" stroke-width="1.1"/><path d="M6 3.5V6l1.8 1.1" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    aivision: { vb: 12, icon: '<rect x="1.5" y="2" width="9" height="8" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M2.5 8.5L4.5 5.5l1.7 2 1.6-2.3L9.5 8" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><circle cx="4" cy="4.1" r="0.6" fill="currentColor"/>' },
    ocr: { vb: 12, icon: '<path d="M1.5 3.5V2a.5.5 0 01.5-.5h1.5M8.5 1.5H10a.5.5 0 01.5.5v1.5M10.5 8.5V10a.5.5 0 01-.5.5H8.5M3.5 10.5H2a.5.5 0 01-.5-.5V8.5" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/><path d="M3.5 4.5h5M3.5 6h5M3.5 7.5h3" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    virus: { vb: 12, icon: '<path d="M6 1.2l4 1.5v3c0 2.4-1.7 4.3-4 5.1-2.3-.8-4-2.7-4-5.1v-3l4-1.5z" stroke="currentColor" stroke-width="1.1" stroke-linejoin="round"/><path d="M4.3 6l1.2 1.2L7.8 4.8" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    backup: { vb: 12, icon: '<ellipse cx="6" cy="2.8" rx="4" ry="1.4" stroke="currentColor" stroke-width="1.1"/><path d="M2 2.8v6.4c0 .8 1.8 1.4 4 1.4s4-.6 4-1.4V2.8M2 6c0 .8 1.8 1.4 4 1.4s4-.6 4-1.4" stroke="currentColor" stroke-width="1.1"/>' },
    hold: { vb: 12, icon: '<rect x="2.5" y="5" width="7" height="5.5" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M4 5V3.5a2 2 0 014 0V5" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    link: { vb: 12, icon: '<path d="M7.5 4.5a2.1 2.1 0 010 3l-1.5 1.5a2.1 2.1 0 01-3-3l.75-.75M4.5 7.5a2.1 2.1 0 010-3L6 3a2.1 2.1 0 013 3l-.75.75" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    download: { vb: 12, icon: '<path d="M6 2v6M3.5 6l2.5 2.5L8.5 6" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 10h8" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    move: { vb: 12, icon: '<path d="M1 3.5A1.5 1.5 0 012.5 2h2l1 1.5h4A1.5 1.5 0 0111 5v4A1.5 1.5 0 019.5 10.5h-7A1.5 1.5 0 011 9V3.5z" stroke="currentColor" stroke-width="1.1"/>' },
    trash: { vb: 12, icon: '<path d="M2 3h8M5 3V2h2v1M4.5 3v6.5h3V3" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    copy: { vb: 12, icon: '<rect x="2" y="4" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M5 4V3a1 1 0 011-1h3a1 1 0 011 1v3a1 1 0 01-1 1H8" stroke="currentColor" stroke-width="1.1"/>' },
    save: { vb: 12, icon: '<path d="M6 1.5v5M3.5 4.5L6 7l2.5-2.5M2.5 9.5h7" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    close: { vb: 24, icon: '<g stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></g>' },
    pick: { vb: 12, icon: '<path d="M4.5 7l2 2 3-3" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><circle cx="6" cy="6" r="5" stroke="currentColor" stroke-width="1.1"/>' },
    zip: { vb: 12, icon: '<rect x="2.5" y="1.5" width="7" height="9" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M5 2.5h1.2M5 4h1.2M5 5.5h1.2" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    linkSplit: { vb: 12, icon: '<path d="M7.5 4.5a2.1 2.1 0 010 3l-1.5 1.5a2.1 2.1 0 01-3-3l.75-.75" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/><path d="M4.5 7.5a2.1 2.1 0 010-3L6 3a2.1 2.1 0 013 3l-.75.75" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    edit: { vb: 12, icon: '<path d="M4 3L1.5 6 4 9M8 3l2.5 3L8 9" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    office: { vb: 12, icon: '<rect x="2" y="1.5" width="8" height="9" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M4 4h4M4 6h4M4 8h2.5" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    esign: { vb: 12, icon: '<path d="M1.5 9c1.5-.5 2-3 3-3s.5 2 1.5 2 2-4 3-4 1 3 1.5 3" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><path d="M1.5 10.5h9" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    share: { vb: 12, icon: '<circle cx="3" cy="6" r="1.4" stroke="currentColor" stroke-width="1.1"/><circle cx="9" cy="3" r="1.4" stroke="currentColor" stroke-width="1.1"/><circle cx="9" cy="9" r="1.4" stroke="currentColor" stroke-width="1.1"/><path d="M4.3 5.3l3.4-1.6M4.3 6.7l3.4 1.6" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    intake: { vb: 12, icon: '<path d="M6 8V2M4 4l2-2 2 2" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 8v1.5a1 1 0 001 1h6a1 1 0 001-1V8" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
    chmod: { vb: 12, icon: '<path d="M6 1.5a2 2 0 012 2V5H4V3.5a2 2 0 012-2z" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><rect x="2.5" y="5" width="7" height="5.5" rx="1" stroke="currentColor" stroke-width="1.1"/>' },
    extract: { vb: 12, icon: '<rect x="2" y="2.5" width="8" height="7" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M6 4v3.5M4.5 6L6 7.5 7.5 6" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>' },
    optimize: { vb: 12, icon: '<path d="M6 1.5v2M6 8.5v2M1.5 6h2M8.5 6h2M3 3l1.2 1.2M7.8 7.8L9 9M9 3L7.8 4.2M4.2 7.8L3 9" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>' },
};

const isDir = (item) => item?.type === 'dir';
const hasUrl = (item) => item?.type !== 'dir' && item?.url;
const one = (vm) => vm.selected.length === 1;
const anySel = (vm) => vm.selected.length > 0;
const holdTitle = (vm) => (vm.selectionHasHold ? vm.t('legal_hold.badge_tooltip_user') : '');

const ITEM_DELETE = { id: 'delete', label: 'common.delete', group: 'danger', ...ICON.trash,
      when: (vm) => vm._hasPerm('delete'),
      disabled: (vm, item) => item?.on_hold,
      title: (vm, item) => item?.on_hold ? vm.holdTooltip(item) : '',
      run(vm, item) { vm.selected = [item]; vm.confirmDelete(); } };

// Per-item actions: the desktop context menu and the mobile action sheet show the same list.
const ITEM_ACTIONS = [
    { id: 'info', label: 'metadata.tab_info', group: 'main', ...ICON.info,
      when: () => true,
      run(vm, item) { vm.selected = [item]; vm._showDetail(item); } },
    { id: 'rename', label: 'common.rename', group: 'main', ...ICON.rename,
      when: (vm) => vm._hasPerm('write'),
      run(vm, item) { vm.openRename(item); } },
    { id: 'versions', label: 'versions.title', group: 'main', ...ICON.versions,
      when: (vm, item) => vm.versionGate === 'on' && !isDir(item),
      run(vm, item) { vm.openVersionHistory(item); } },
    { id: 'ai-vision', label: 'aivision.title', group: 'main', ...ICON.aivision,
      when: (vm, item) => vm.canAiVisionFile(item),
      run(vm, item) { vm.openAiVision(item); } },
    { slot: 'ocr' },
    { id: 'virus-scan', label: 'virus.scan_now', group: 'main', ...ICON.virus,
      when: (vm, item) => vm.canVirusScanFile(item),
      run(vm, item) { vm.openVirusScan(item); } },
    { id: 'backup', label: 'backup.title', group: 'main', ...ICON.backup,
      when: (vm, item) => vm.canBackupFolder(item),
      run(vm, item) { vm.openBackup(item); } },
    { id: 'legal-hold', label: 'legal_hold.context_menu', group: 'main', ...ICON.hold,
      when: (vm, item) => vm.canLegalHoldFile(item),
      run(vm, item) { vm.openLegalHold(item); } },
    { id: 'copy-url', label: 'toolbar.copy_url', group: 'main', ...ICON.link,
      when: (vm, item) => hasUrl(item),
      run(vm, item) { vm.copyUrl(item); } },
    { id: 'download', label: 'common.download', group: 'main', ...ICON.download,
      when: (vm, item) => hasUrl(item),
      run(vm, item) { vm.downloadFile(item); } },
    { id: 'move', label: 'common.move', group: 'main', ...ICON.move,
      when: () => true,
      run(vm, item) { vm.selected = [item]; vm.openBulkMove(); } },
    ITEM_DELETE,
];

// Detail panel rows, for the file in vm.detailFile (the item). Own gates and labels: the panel
// offers more than the menu (edit, Office, e-sign, share, ...) with the gates its markup had.
// panelRow(id, label, icon, gate, run, more): a main-group row whose tooltip repeats its label (tip),
// unless `more` overrides. A string gate names a vm getter (read) or method (called with the item);
// a string run names a vm method called with the item. Functions are taken as they are.
const panelRow = (id, label, icon, gate, run, more) => ({
    id, label, group: 'main', tip: true, ...icon,
    when: typeof gate === 'string' ? (vm, item) => { const g = vm[gate]; return typeof g === 'function' ? g.call(vm, item) : g; } : gate,
    run: typeof run === 'string' ? (vm, item) => vm[run](item) : run,
    ...more,
});
const PANEL_ACTIONS = [
    panelRow('select', (vm, item) => vm.t(item?.type === 'dir' ? 'common.select_folder' : 'common.select_file'), ICON.pick, () => true,
        (vm, item) => { if (vm.config.multiple && vm.selected.length > 0) vm.selectMultiple(); else vm.selectFile(item); }, { tip: false }),
    panelRow('copy-url', 'toolbar.copy_url', ICON.linkSplit, (vm, item) => hasUrl(item), 'copyUrl', { tip: false }),
    panelRow('rename', 'common.rename', ICON.rename, (vm) => vm._hasPerm('write'), 'openRename', { tip: false }),
    panelRow('versions', 'versions.title', ICON.versions, 'canVersionFile', 'openVersionHistory'),
    panelRow('edit', 'editor.title', ICON.edit, 'canEditFile', 'openEditor'),
    panelRow('office', 'office.title', ICON.office, 'canOpenOffice', 'openOffice'),
    panelRow('esign', 'esign.title', ICON.esign, 'canEsign', 'openEsign'),
    panelRow('ai-vision', 'aivision.title', ICON.aivision, 'canAiVisionFile', 'openAiVision'),
    { slot: 'ocr' },
    panelRow('virus-scan', 'virus.scan_now', ICON.virus, 'canVirusScanFile', 'openVirusScan'),
    panelRow('backup', 'backup.title', ICON.backup, 'canBackupFolder', 'openBackup'),
    panelRow('legal-hold', 'legal_hold.title', ICON.hold, 'canLegalHoldFile', 'openLegalHold'),
    panelRow('optimize', 'optimize.title', ICON.optimize, 'canOptimizeFile', (vm, item) => vm.optimizeFiles([item.key]),
        { disabled: (vm) => vm.optimizeBusy }),
    panelRow('share', 'share.title', ICON.share, 'canShareFile', (vm) => vm.openLinkModal('share')),
    panelRow('intake', 'intake.title', ICON.intake, 'canPortalFolder', (vm) => vm.openLinkModal('intake')),
    panelRow('chmod', 'chmod.title', ICON.chmod, 'canChmod', 'openChmod'),
    panelRow('extract', 'zip.extract', ICON.extract, 'canExtractFile', 'extractZip', { disabled: (vm) => vm.zipBusy }),
    panelRow('zip', 'zip.download', ICON.zip, (vm, item) => item?.type === 'dir' && vm.canZip, (vm, item) => vm.downloadZip([item.key], item.name),
        { disabled: (vm) => vm.zipBusy }),
    panelRow('download', 'common.download', ICON.download, (vm, item) => hasUrl(item), 'downloadFile', { tip: false }),
    { ...ITEM_DELETE, title: (vm, item) => item?.on_hold ? vm.holdTooltip(item) : vm.t('common.delete') },
];

// Selection-wide entries shared by the toolbar and the "more" menu (same gates and handlers).
const SEL_RENAME = { id: 'rename', label: 'common.rename', group: 'main', ...ICON.rename,
    when: (vm) => vm._hasPerm('write') && one(vm),
    run(vm) { vm.openRename(vm.selected[0]); } };
const SEL_COPY_URL = { id: 'copy-url', label: 'toolbar.copy_url', group: 'main', ...ICON.link,
    when: (vm) => one(vm) && vm.detailFile && vm.detailFile.url,
    run(vm) { vm.copyUrl(vm.detailFile); } };
// group is set per surface (main in the bar and toolbar, danger in the more menu).
const SEL_DELETE = { id: 'delete', label: 'common.delete', group: 'main', ...ICON.trash,
    when: (vm) => vm._hasPerm('delete') && anySel(vm),
    disabled: (vm) => vm.selectionHasHold,
    title: holdTitle,
    run(vm) { vm.confirmDelete(); } };
const SEL_MOVE = { id: 'move', label: 'bulk.move', group: 'main',
    when: anySel, run(vm) { vm.openBulkMove(); } };
const SEL_COPY = { id: 'copy', label: 'bulk.copy_to_disk', group: 'main',
    when: anySel, run(vm) { vm.openCrossDisk('copy'); } };

const BAR_ACTIONS = [
    { ...SEL_DELETE, group: 'main', cls: 'ff-bar-danger', when: (vm) => vm._hasPerm('delete') },
    { id: 'move', label: 'common.move', group: 'main', ...ICON.move, when: () => true,
      run(vm) { vm.openBulkMove(); } },
    { id: 'copy', label: 'common.copy', group: 'main', ...ICON.copy, when: () => true,
      run(vm) { vm.openCrossDisk('copy'); } },
    { id: 'download', label: 'common.download', group: 'main', ...ICON.save, when: () => true,
      run(vm) { vm.bulkDownload(); } },
    { id: 'cancel', label: 'common.cancel', group: 'main', ...ICON.close, when: () => true,
      run(vm) { vm.selected = []; } },
];

const BULK_ACTIONS = [
    SEL_RENAME,
    { ...SEL_DELETE, group: 'main', cls: 'danger',
      suffix: (vm) => (vm.selected.length > 1 ? '(' + vm.selected.length + ')' : '') },
    SEL_COPY_URL,
    { id: 'select', label: (vm) => vm.tp('common.select_item', 'common.select_items', vm.selected.length),
      group: 'main', cls: 'primary', ...ICON.pick,
      when: (vm) => vm.config.multiple && anySel(vm),
      run(vm) { vm.selectMultiple(); } },
    SEL_MOVE,
    SEL_COPY,
    { id: 'download', label: 'common.download', group: 'main', ...ICON.save,
      when: (vm) => vm.showBulkDownload,
      run(vm) { vm.bulkDownload(); } },
    { id: 'zip', label: 'zip.download', group: 'main', ...ICON.zip,
      when: (vm) => vm.showBulkZip,
      disabled: (vm) => vm.zipBusy,
      run(vm) { vm.downloadZip(vm.selected.map((s) => s.key), vm.selected.length === 1 ? vm.selected[0].name : null); } },
    { id: 'optimize', label: 'optimize.title', group: 'main', ...ICON.optimize,
      when: (vm) => vm.showBulkOptimize,
      disabled: (vm) => vm.optimizeBusy,
      run(vm) { vm.optimizeFiles(vm.selected.map((s) => s.key)); } },
];

const MORE_ACTIONS = [
    SEL_RENAME,
    SEL_COPY_URL,
    { ...SEL_MOVE, ...ICON.move },
    { ...SEL_COPY, ...ICON.copy },
    { id: 'download', label: 'common.download', group: 'main', ...ICON.save,
      when: anySel, run(vm) { vm.bulkDownload(); } },
    { ...SEL_DELETE, group: 'danger' },
];

// Surface -> its table and the icon edge in px. The sheet's icons are larger (touch targets).
const SURFACES = Object.assign(Object.create(null), {
    menu: { size: 14, table: ITEM_ACTIONS, perItem: true },
    sheet: { size: 18, table: ITEM_ACTIONS, perItem: true },
    bar: { size: 16, table: BAR_ACTIONS },
    bulk: { size: 12, table: BULK_ACTIONS },
    more: { size: 14, table: MORE_ACTIONS },
    panel: { size: 11, table: PANEL_ACTIONS, perItem: true },
});

// Ids the tables above use: a registered module action may not take one (lib/modules.js).
export const CORE_ACTION_IDS = new Set(Object.values(SURFACES).flatMap((s) => s.table.map((a) => a.id).filter(Boolean)));

// A per-item table with the registered module actions filled in: each takes the `{ slot: id }` entry
// that carries its id (which pins its place among the built-in ones), any other goes to the end of
// the main group.
function withModules(table, registered, tip) {
    const entry = (m) => ({
        id: m.id, label: m.label, group: 'main', tip,
        ...(Object.prototype.hasOwnProperty.call(ICON, m.icon) ? ICON[m.icon] : ICON.info),
        when: (vm, item) => vm.moduleCan(m, item),
        run(vm, item) { vm.openModule(m.id, item); },
    });
    const out = [];
    const placed = new Set();
    for (const a of table) {
        if (!a.slot) { out.push(a); continue; }
        const m = registered.find((r) => r.id === a.slot);
        if (m) { out.push(entry(m)); placed.add(m.id); }
    }
    const end = out.findIndex((a) => a.group === 'danger');
    out.splice(end < 0 ? out.length : end, 0, ...registered.filter((m) => !placed.has(m.id)).map(entry));
    return out;
}

export function actions(modules) {
    return {
        // The entries to render for one surface, item and group, in table order, as plain view
        // objects the template binds. Called from a render, so it only reads state. `item` is
        // null for the selection surfaces.
        actionsFor(surface, item, group) {
            const s = SURFACES[surface];
            const out = [];
            if (!s) return out;
            const table = s.perItem ? withModules(s.table, modules.list(), surface === 'panel') : s.table;
            for (const a of table) {
                if (a.group !== group || !a.when(this, item)) continue;
                const label = typeof a.label === 'function' ? a.label(this, item) : this.t(a.label);
                out.push({
                    id: a.id,
                    label,
                    icon: a.icon,
                    vb: a.vb,
                    size: s.size,
                    cls: a.cls,
                    suffix: a.suffix ? a.suffix(this) : undefined,
                    // No function = enabled. A function's result goes through untouched: an item without
                    // an on_hold field yields undefined, and Alpine then disables the button.
                    disabled: a.disabled ? a.disabled(this, item) : false,
                    title: a.title ? a.title(this, item) : (a.tip ? label : undefined),
                    // A per-item surface (menu, sheet) can re-render with a null item while it closes (the
                    // sheet's buttons stay tappable for a moment): a second tap must not reach the handler.
                    run: () => { if (item == null && s.perItem) return; a.run(this, item); },
                });
            }
            return out;
        },
    };
}
