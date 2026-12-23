import {
    BookOpen,
    Cpu,
    Download,
    FileText,
    HelpCircle,
    Layers,
    Shield,
    Sparkles,
    Video,
    Wrench,
} from 'lucide-react';

export const KB_CATEGORY_ICONS = [
    { key: 'BookOpen', label: 'Rehber', icon: BookOpen },
    { key: 'Wrench', label: 'Kurulum & Ayar', icon: Wrench },
    { key: 'Video', label: 'Video & Medya', icon: Video },
    { key: 'Download', label: 'İndirme & Paket', icon: Download },
    { key: 'Cpu', label: 'Araçlar & Dönüştürücü', icon: Cpu },
    { key: 'HelpCircle', label: 'Sık Sorulanlar', icon: HelpCircle },
    { key: 'FileText', label: 'Dokümantasyon', icon: FileText },
    { key: 'Shield', label: 'Güvenlik & Hesap', icon: Shield },
    { key: 'Layers', label: 'Genel', icon: Layers },
    { key: 'Sparkles', label: 'İpuçları', icon: Sparkles },
];

export function getKbCategoryIcon(key) {
    const found = KB_CATEGORY_ICONS.find((item) => item.key === key);
    return found ? found.icon : BookOpen;
}

export function formatKbBytes(bytes) {
    const value = Number(bytes || 0);
    if (!Number.isFinite(value) || value <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB'];
    const idx = Math.min(Math.floor(Math.log(value) / Math.log(1024)), units.length - 1);
    const num = value / (1024 ** idx);
    return `${num >= 10 || idx === 0 ? num.toFixed(0) : num.toFixed(1)} ${units[idx]}`;
}

export function formatKbDate(dateStr) {
    if (!dateStr) return '—';
    const d = new Date(dateStr);
    if (Number.isNaN(d.getTime())) return '—';
    return d.toLocaleDateString('tr-TR', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}
