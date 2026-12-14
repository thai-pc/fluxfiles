// The deferred translation namespaces each lazy chunk needs before its template is rendered.
// The page carries only the boot keys of these (I18n::LAZY_NAMESPACES in api/I18n.php);
// tests/unit/test-i18n-split.php fails when a chunk uses one that is not listed here.
// A chunk without an entry needs none.
export const CHUNK_NS = {
    'audit': ['audit', 'compliance', 'retention'],
    'doctor': ['ai_test', 'doctor'],
    'editor': ['editor'],
    'legal-hold': ['legal_hold'],
    'link-create': ['intake', 'links', 'notify', 'share'],
    'links': ['intake', 'links', 'notify', 'share'],
    'mod-ai-vision': ['aivision'],
    'mod-backup': ['backup'],
    'mod-ocr': ['ocr'],
    'mod-virus': ['virus'],
    'retention': ['retention'],
    'trash': ['trash'],
    'url-import': ['import'],
    'usage': ['license', 'usage'],
    'versions': ['versions'],
    'watermark': ['watermark'],
};
