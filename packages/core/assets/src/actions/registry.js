// Action registry: ONE table of the per-item actions, and the surfaces that render them.
// Today only the desktop context menu ('menu') is driven from it; the mobile sheet, bottom
// bar, bulk toolbar and detail panel move over in later steps.
//
// An entry:
//   id       stable key (x-for :key)
//   label    i18n key, resolved with t() when the list is built
//   icon     inner SVG markup; vb is the viewBox edge (the icons are square, 24 or 12)
//   surfaces where it is offered
//   group    'main' | 'danger' (danger renders after the divider, red)
//   when     (vm, item) => bool   visibility. Reuses the existing gates (_hasPerm, proGate
//            getters, canXFile) and keeps their short-circuit order, because evaluating a
//            gate can kick a lazy fetch (proGate -> loadLicense).
//   disabled (vm, item) => bool   optional enablement
//   title    (vm, item) => string optional tooltip
//   run      (vm, item) => void   the handler; the caller closes the menu afterwards
//
// The table order IS the display order. It is a module constant: no per-instance state.

const isDir = (item) => item?.type === 'dir';
const hasUrl = (item) => item?.type !== 'dir' && item?.url;

export const ACTIONS = [
    {
        id: 'info', label: 'metadata.tab_info', surfaces: ['menu'], group: 'main', vb: 24,
        icon: '<g stroke="currentColor" stroke-width="1.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></g>',
        when: () => true,
        run(vm, item) { vm.selected = [item]; vm.detailFile = item; vm.activeTab = 'info'; },
    },
    {
        id: 'rename', label: 'common.rename', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<path d="M8.5 1.5l2 2-7 7H1.5V8.5z" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>',
        when: (vm) => vm._hasPerm('write'),
        run(vm, item) { vm.openRename(item); },
    },
    {
        id: 'versions', label: 'versions.title', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<circle cx="6" cy="6" r="4.5" stroke="currentColor" stroke-width="1.1"/><path d="M6 3.5V6l1.8 1.1" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>',
        when: (vm, item) => vm.versionGate === 'on' && !isDir(item),
        run(vm, item) { vm.openVersionHistory(item); },
    },
    {
        id: 'ai-vision', label: 'aivision.title', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<rect x="1.5" y="2" width="9" height="8" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M2.5 8.5L4.5 5.5l1.7 2 1.6-2.3L9.5 8" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><circle cx="4" cy="4.1" r="0.6" fill="currentColor"/>',
        when: (vm, item) => vm.canAiVisionFile(item),
        run(vm, item) { vm.openAiVision(item); },
    },
    {
        id: 'ocr', label: 'ocr.title', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<path d="M1.5 3.5V2a.5.5 0 01.5-.5h1.5M8.5 1.5H10a.5.5 0 01.5.5v1.5M10.5 8.5V10a.5.5 0 01-.5.5H8.5M3.5 10.5H2a.5.5 0 01-.5-.5V8.5" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/><path d="M3.5 4.5h5M3.5 6h5M3.5 7.5h3" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>',
        when: (vm, item) => vm.canOcrFile(item),
        run(vm, item) { vm.openOcr(item); },
    },
    {
        id: 'virus-scan', label: 'virus.scan_now', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<path d="M6 1.2l4 1.5v3c0 2.4-1.7 4.3-4 5.1-2.3-.8-4-2.7-4-5.1v-3l4-1.5z" stroke="currentColor" stroke-width="1.1" stroke-linejoin="round"/><path d="M4.3 6l1.2 1.2L7.8 4.8" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>',
        when: (vm, item) => vm.canVirusScanFile(item),
        run(vm, item) { vm.openVirusScan(item); },
    },
    {
        id: 'backup', label: 'backup.title', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<ellipse cx="6" cy="2.8" rx="4" ry="1.4" stroke="currentColor" stroke-width="1.1"/><path d="M2 2.8v6.4c0 .8 1.8 1.4 4 1.4s4-.6 4-1.4V2.8M2 6c0 .8 1.8 1.4 4 1.4s4-.6 4-1.4" stroke="currentColor" stroke-width="1.1"/>',
        when: (vm, item) => vm.canBackupFolder(item),
        run(vm, item) { vm.openBackup(item); },
    },
    {
        id: 'legal-hold', label: 'legal_hold.context_menu', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<rect x="2.5" y="5" width="7" height="5.5" rx="1" stroke="currentColor" stroke-width="1.1"/><path d="M4 5V3.5a2 2 0 014 0V5" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>',
        when: (vm, item) => vm.canLegalHoldFile(item),
        run(vm, item) { vm.openLegalHold(item); },
    },
    {
        id: 'copy-url', label: 'toolbar.copy_url', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<path d="M7.5 4.5a2.1 2.1 0 010 3l-1.5 1.5a2.1 2.1 0 01-3-3l.75-.75M4.5 7.5a2.1 2.1 0 010-3L6 3a2.1 2.1 0 013 3l-.75.75" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>',
        when: (vm, item) => hasUrl(item),
        run(vm, item) { vm.copyUrl(item); },
    },
    {
        id: 'download', label: 'common.download', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<path d="M6 2v6M3.5 6l2.5 2.5L8.5 6" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 10h8" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>',
        when: (vm, item) => hasUrl(item),
        run(vm, item) { vm.downloadFile(item); },
    },
    {
        id: 'move', label: 'common.move', surfaces: ['menu'], group: 'main', vb: 12,
        icon: '<path d="M1 3.5A1.5 1.5 0 012.5 2h2l1 1.5h4A1.5 1.5 0 0111 5v4A1.5 1.5 0 019.5 10.5h-7A1.5 1.5 0 011 9V3.5z" stroke="currentColor" stroke-width="1.1"/>',
        when: () => true,
        run(vm, item) { vm.selected = [item]; vm.openBulkMove(); },
    },
    {
        id: 'delete', label: 'common.delete', surfaces: ['menu'], group: 'danger', vb: 12,
        icon: '<path d="M2 3h8M5 3V2h2v1M4.5 3v6.5h3V3" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>',
        when: (vm) => vm._hasPerm('delete'),
        disabled: (vm, item) => item?.on_hold,
        title: (vm, item) => item?.on_hold ? vm.holdTooltip(item) : '',
        run(vm, item) { vm.selected = [item]; vm.confirmDelete(); },
    },
];

export function actions() {
    return {
        // The entries to render for one surface and item, in table order, as plain view
        // objects the template binds. Called from a render, so it only reads state.
        actionsFor(surface, item, group) {
            const out = [];
            for (const a of ACTIONS) {
                if (!a.surfaces.includes(surface) || a.group !== group || !a.when(this, item)) continue;
                out.push({
                    id: a.id,
                    label: this.t(a.label),
                    icon: a.icon,
                    vb: a.vb,
                    danger: a.group === 'danger',
                    disabled: a.disabled ? a.disabled(this, item) : undefined,
                    title: a.title ? a.title(this, item) : undefined,
                    run: () => a.run(this, item),
                });
            }
            return out;
        },
    };
}
