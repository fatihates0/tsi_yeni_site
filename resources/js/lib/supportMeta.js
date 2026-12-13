export const SUPPORT_STATUSES = [
    { value: 'pending', label: 'Açık', cls: 'bg-[#f5c518]/15 text-[#f5c518]' },
    { value: 'in_progress', label: 'İnceleniyor', cls: 'bg-[#38bdf8]/15 text-[#38bdf8]' },
    { value: 'resolved', label: 'Çözüldü', cls: 'bg-[#22c55e]/15 text-[#4ade80]' },
    { value: 'rejected', label: 'Kapatıldı', cls: 'bg-[#2a343c] text-[#959ca3]' },
];

export function getStatusMeta(val) {
    return SUPPORT_STATUSES.find((s) => s.value === val) || SUPPORT_STATUSES[0];
}

export const MAX_ATTACHMENT_BYTES = 2 * 1024 * 1024;
export const ATTACHMENT_ACCEPT = '.jpg,.jpeg,.png,.webp,.gif,.pdf,.txt,.log,.zip,.rar,.7z,.srt,.ass,.sub';

export function getAttachmentPreviewType(msg) {
    const mime = String(msg?.attachment_mime || '').toLowerCase();
    const name = String(msg?.attachment_name || '').toLowerCase();
    if (mime.startsWith('image/') || /\.(jpg|jpeg|png|webp|gif)$/.test(name)) return 'image';
    if (mime === 'application/pdf' || name.endsWith('.pdf')) return 'pdf';
    if (mime.startsWith('text/') || /\.(txt|log|srt|ass|sub)$/.test(name)) return 'text';
    return null;
}

export function formatFileSize(bytes) {
    if (!bytes) return '';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

export function formatSupportDate(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleString('tr-TR', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}
