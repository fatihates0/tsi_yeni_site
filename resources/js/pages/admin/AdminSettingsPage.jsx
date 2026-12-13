import React, { useEffect, useState } from 'react';
import { CheckCircle2, AlertTriangle, Download, Upload, Loader2, RefreshCw, Copy, Terminal, Archive, LayoutPanelTop } from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

const SOURCE_LABELS = {
    local: 'Proje İçi (storage/app/bin)',
    system: 'Sistem PATH',
    missing: 'Kurulu Değil',
};

export default function AdminSettingsPage() {
    const { notify } = useApp();
    const [status, setStatus] = useState(null);
    const [loading, setLoading] = useState(true);
    const [installing, setInstalling] = useState(false);
    const [importing, setImporting] = useState(false);
    const [importResult, setImportResult] = useState(null);
    const [carouselVersion, setCarouselVersion] = useState('v1');
    const [savingCarousel, setSavingCarousel] = useState(false);
    const [homeItemsLimit, setHomeItemsLimit] = useState('16');
    const [savingHomeLimit, setSavingHomeLimit] = useState(false);

    const loadStatus = () => {
        setLoading(true);
        api.get('/admin/system/status')
            .then((res) => setStatus(res.data))
            .catch((err) => notify(err.message, 'error'))
            .finally(() => setLoading(false));
    };

    useEffect(() => {
        loadStatus();
        api.get('/settings/site')
            .then((res) => {
                if (res.data?.carousel_version === 'v2' || res.data?.carousel_version === 'v1') {
                    setCarouselVersion(res.data.carousel_version);
                }
                if (Number.isInteger(res.data?.home_items_limit)) {
                    setHomeItemsLimit(String(res.data.home_items_limit));
                }
            })
            .catch(() => {});
    }, []);

    const handleCarouselChange = async (version) => {
        if (version === carouselVersion || savingCarousel) return;
        setSavingCarousel(true);
        try {
            const res = await api.put('/admin/system/site-settings', { carousel_version: version });
            setCarouselVersion(res.data?.carousel_version || version);
            notify(res.message || 'Carousel tasarımı güncellendi.');
        } catch (err) {
            notify(err.message || 'Ayar kaydedilemedi.', 'error');
        } finally {
            setSavingCarousel(false);
        }
    };

    const handleHomeLimitSave = async (e) => {
        e.preventDefault();
        const parsed = Number.parseInt(homeItemsLimit, 10);
        if (!Number.isFinite(parsed) || parsed < 1 || parsed > 100) {
            notify('Lütfen 1 ile 100 arasında bir sayı girin.', 'error');
            return;
        }
        setSavingHomeLimit(true);
        try {
            const res = await api.put('/admin/system/site-settings', { home_items_limit: parsed });
            setHomeItemsLimit(String(res.data?.home_items_limit ?? parsed));
            notify(res.message || 'Ana sayfa içerik sayısı güncellendi.');
        } catch (err) {
            notify(err.message || 'Ayar kaydedilemedi.', 'error');
        } finally {
            setSavingHomeLimit(false);
        }
    };

    const handleInstall = async () => {
        setInstalling(true);
        try {
            const res = await api.post('/admin/system/install-ffprobe');
            setStatus(res.status);
            notify(res.message || 'ffprobe ve ffmpeg kuruldu.');
        } catch (err) {
            notify(err.message, 'error');
            loadStatus();
        } finally {
            setInstalling(false);
        }
    };

    const handleImport = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file) return;
        setImporting(true);
        setImportResult(null);
        try {
            const fd = new FormData();
            fd.append('file', file);
            const res = await api.upload('/admin/system/import', fd);
            setImportResult(res.data || null);
            notify(res.message || 'Ayarlar içe aktarıldı.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setImporting(false);
        }
    };

    const copyCmd = (cmd) => {
        navigator.clipboard?.writeText(cmd);
        notify('Komut kopyalandı.');
    };

    const commands = [
        { label: 'Proje İçi Otomatik Kurulum (Önerilen, root gerekmez)', cmd: 'php artisan system:install-ffprobe' },
        { label: 'Ubuntu / Debian (apt)', cmd: 'sudo apt update && sudo apt install -y ffmpeg' },
        { label: 'AlmaLinux / Rocky / CentOS (dnf)', cmd: 'sudo dnf install -y epel-release && sudo dnf install -y ffmpeg' },
    ];

    return (
        <AdminLayout
            title="Sistem Ayarları"
            subtitle="ffprobe, ffmpeg, PHP eklentileri ve sıfır sunucu gereksinimlerini kontrol edin ve tek tıkla kurun"
        >
            <div className="flex items-center justify-between gap-3 flex-wrap">
                {status && (
                    <div
                        className={`flex items-center gap-2.5 px-4 py-2.5 rounded-[14px] text-[13px] font-semibold border ${
                            status.healthy
                                ? 'bg-[#22c55e]/10 border-[#22c55e]/30 text-[#4ade80]'
                                : 'bg-[#f59e0b]/10 border-[#f59e0b]/35 text-[#fbbf24]'
                        }`}
                    >
                        {status.healthy ? (
                            <>
                                <CheckCircle2 className="size-4" />
                                Sistem Sağlıklı — Tüm kritik bileşenler hazır
                            </>
                        ) : (
                            <>
                                <AlertTriangle className="size-4" />
                                Eksik bileşen tespit edildi — Aşağıdan otomatik kurulum yapabilirsiniz
                            </>
                        )}
                    </div>
                )}

                <button
                    onClick={loadStatus}
                    disabled={loading}
                    className="bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[13px] font-medium px-4 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer"
                >
                    <RefreshCw className={`size-4 ${loading ? 'animate-spin' : ''}`} />
                    Yeniden Kontrol Et
                </button>
            </div>

            {/* Home Carousel Design Selector */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-6 flex flex-col gap-4">
                <div>
                    <h2 className="font-bold text-[17px] text-[#f9f8ff] flex items-center gap-2">
                        <LayoutPanelTop className="size-4 text-[#f5c518]" />
                        Ana Sayfa Carousel Tasarımı
                    </h2>
                    <p className="text-[13px] text-[#959ca3] mt-1">
                        Ana sayfanın üst kısmındaki öne çıkan içerik vitrininin görünümünü seçin.
                    </p>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    {[
                        {
                            id: 'v1',
                            title: 'Carousel v1 (Klasik)',
                            desc: 'Geniş ana kart ve sağda tek dikey "Sıradaki" poster önizlemesi.',
                        },
                        {
                            id: 'v2',
                            title: 'Carousel v2 (Katmanlı)',
                            desc: 'Figma Home v2 tasarımı: üst üste binen 3 kart ve sağ üstte sayfa noktaları.',
                        },
                    ].map((opt) => {
                        const active = carouselVersion === opt.id;
                        return (
                            <button
                                key={opt.id}
                                type="button"
                                onClick={() => handleCarouselChange(opt.id)}
                                disabled={savingCarousel}
                                className={`text-left p-4 rounded-[14px] border cursor-pointer transition-all disabled:opacity-60 ${
                                    active
                                        ? 'bg-[#f5c518]/10 border-[#f5c518] text-[#f9f8ff]'
                                        : 'bg-[#1f2830] border-[#2a343c] text-[#d5dbe0] hover:border-[#3c4a55]'
                                }`}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-[14px]">{opt.title}</span>
                                    {active && (
                                        <span className="bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-2 py-0.5 rounded-full">
                                            Aktif
                                        </span>
                                    )}
                                </div>
                                <p className="text-[12px] text-[#959ca3] mt-1">{opt.desc}</p>
                            </button>
                        );
                    })}
                </div>

                <form
                    onSubmit={handleHomeLimitSave}
                    className="border-t border-[#2a343c] pt-4 flex flex-wrap items-center justify-between gap-3"
                >
                    <div>
                        <label htmlFor="home-items-limit" className="font-semibold text-[14px] text-[#f9f8ff] block">
                            Ana Sayfa İçerik Sayısı
                        </label>
                        <p className="text-[12px] text-[#959ca3] mt-0.5">
                            Ana sayfa listesinde gösterilecek maksimum içerik adedi (1–100). En büyük ekranda her satırda 8 poster yer alır.
                        </p>
                    </div>
                    <div className="flex items-center gap-2">
                        <input
                            id="home-items-limit"
                            type="number"
                            min={1}
                            max={100}
                            value={homeItemsLimit}
                            onChange={(e) => setHomeItemsLimit(e.target.value)}
                            className="w-24 bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/60 rounded-[12px] px-3 py-2 text-[14px] text-[#f9f8ff] outline-none"
                        />
                        <button
                            type="submit"
                            disabled={savingHomeLimit}
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2 rounded-[12px] cursor-pointer disabled:opacity-60"
                        >
                            {savingHomeLimit ? 'Kaydediliyor...' : 'Kaydet'}
                        </button>
                    </div>
                </form>
            </div>

            {/* Export / Import Settings Card */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-6 flex flex-col gap-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 className="font-bold text-[17px] text-[#f9f8ff] flex items-center gap-2">
                            <Archive className="size-4 text-[#f5c518]" />
                            Ayarları Dışa / İçe Aktar (ZIP)
                        </h2>
                        <p className="text-[12px] text-[#959ca3] mt-1 max-w-2xl">
                            Ses kaynakları (görselleriyle), FPS değerleri (görselleriyle), sürüm/kurgu etiketleri (görselleriyle), depolama sunucuları ve VIP planlarını
                            tek bir <code className="text-[#f5c518]">.zip</code> dosyası olarak yedekleyip başka bir sunucuya aktarabilirsiniz.
                            Yedek dosyası depolama sunucusu şifrelerini içerdiği için güvenli saklayın.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2.5 shrink-0">
                        <a
                            href="/api/admin/system/export"
                            download
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] flex items-center gap-2"
                        >
                            <Download className="size-4" />
                            Dışa Aktar (.zip)
                        </a>
                        <label
                            className={`bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-semibold text-[13px] px-4 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer ${
                                importing ? 'opacity-60 pointer-events-none' : ''
                            }`}
                        >
                            {importing ? (
                                <>
                                    <Loader2 className="size-4 animate-spin text-[#f5c518]" />
                                    İçe Aktarılıyor...
                                </>
                            ) : (
                                <>
                                    <Upload className="size-4 text-[#f5c518]" />
                                    İçe Aktar (.zip)
                                </>
                            )}
                            <input
                                type="file"
                                accept=".zip,application/zip"
                                onChange={handleImport}
                                className="hidden"
                            />
                        </label>
                    </div>
                </div>
                {importResult && (
                    <div className="bg-[#22c55e]/10 border border-[#22c55e]/30 rounded-[12px] px-4 py-2.5 text-[12px] text-[#4ade80]">
                        Son içe aktarım: {importResult.audio_sources} ses kaynağı, {importResult.fps_profiles} FPS değeri, {importResult.audio_editions ?? 0} sürüm,{' '}
                        {importResult.storage_servers} depolama sunucusu, {importResult.vip_plans} VIP plan,{' '}
                        {importResult.images} görsel geri yüklendi.
                    </div>
                )}
            </div>

            {status && (
                <>
                    {/* ffprobe / ffmpeg Installer Card */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-6 flex flex-col gap-5">
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h2 className="font-bold text-[17px] text-[#f9f8ff]">ffprobe & ffmpeg (Otomatik Kurulum)</h2>
                                <p className="text-[12px] text-[#959ca3] mt-1 max-w-xl">
                                    Sıfır sunucuda ffprobe kurulu değilse root/sudo gerekmeden statik derlemeyi doğrudan
                                    proje içindeki <code className="text-[#f5c518]">storage/app/bin/</code> klasörüne indirip etkinleştirir.
                                    ({status.os} • {status.arch})
                                </p>
                            </div>
                            <button
                                onClick={handleInstall}
                                disabled={installing || !status.can_auto_install}
                                className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer shrink-0"
                            >
                                {installing ? (
                                    <>
                                        <Loader2 className="size-4 animate-spin" />
                                        İndiriliyor ve Kuruluyor...
                                    </>
                                ) : (
                                    <>
                                        <Download className="size-4" />
                                        {status.ffprobe.installed ? 'ffprobe / ffmpeg Güncelle' : 'ffprobe & ffmpeg Otomatik Kur'}
                                    </>
                                )}
                            </button>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                            {[
                                { label: 'ffprobe', info: status.ffprobe },
                                { label: 'ffmpeg', info: status.ffmpeg },
                            ].map(({ label, info }) => (
                                <div key={label} className="bg-[#1f2830] border border-[#2a343c] rounded-[14px] p-4 flex flex-col gap-1.5 text-[12px]">
                                    <div className="flex items-center justify-between">
                                        <span className="font-bold text-[14px] text-[#f9f8ff]">{label}</span>
                                        <span
                                            className={`px-2 py-0.5 rounded-[6px] text-[11px] font-semibold ${
                                                info.installed
                                                    ? 'bg-[#22c55e]/15 text-[#4ade80]'
                                                    : 'bg-[#ef4444]/15 text-[#f87171]'
                                            }`}
                                        >
                                            {SOURCE_LABELS[info.source] || info.source}
                                        </span>
                                    </div>
                                    <p className="text-[#959ca3] truncate">{info.path || 'Bulunamadı'}</p>
                                    {info.version && <p className="text-[#d1d5db] text-[11px] truncate">{info.version}</p>}
                                </div>
                            ))}
                        </div>

                        {/* Copyable SSH fallback commands */}
                        <div className="border-t border-[#2a343c] pt-4 flex flex-col gap-2">
                            <span className="text-[12px] font-semibold text-[#959ca3] flex items-center gap-1.5">
                                <Terminal className="size-3.5 text-[#f5c518]" />
                                Alternatif SSH Komutları (sunucu dış indirmeyi engelliyorsa)
                            </span>
                            {commands.map((c) => (
                                <div key={c.cmd} className="bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-2 flex items-center justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="text-[10px] text-[#959ca3]">{c.label}</p>
                                        <code className="text-[12px] text-[#f5c518] break-all">{c.cmd}</code>
                                    </div>
                                    <button
                                        onClick={() => copyCmd(c.cmd)}
                                        title="Kopyala"
                                        className="text-[#959ca3] hover:text-[#f9f8ff] p-1.5 cursor-pointer shrink-0"
                                    >
                                        <Copy className="size-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    </div>

                    {/* System Checks */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3">
                            <h3 className="font-bold text-[15px] text-[#f9f8ff]">Sistem Kontrolleri</h3>
                            <div className="flex flex-col gap-2">
                                {status.checks.map((c) => (
                                    <div key={c.key} className="bg-[#1f2830] rounded-[10px] px-3.5 py-2.5 flex items-center justify-between gap-3 text-[12px]">
                                        <div className="min-w-0">
                                            <p className="font-medium text-[#f9f8ff]">{c.label}</p>
                                            <p className="text-[11px] text-[#959ca3] truncate">{c.value}</p>
                                        </div>
                                        {c.ok ? (
                                            <CheckCircle2 className="size-4 text-[#4ade80] shrink-0" />
                                        ) : (
                                            <AlertTriangle className={`size-4 shrink-0 ${c.critical ? 'text-[#f87171]' : 'text-[#fbbf24]'}`} />
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3">
                            <h3 className="font-bold text-[15px] text-[#f9f8ff]">PHP Eklentileri</h3>
                            <div className="grid grid-cols-2 gap-2">
                                {status.extensions.map((ext) => (
                                    <div key={ext.name} className="bg-[#1f2830] rounded-[10px] px-3.5 py-2.5 flex items-center justify-between text-[12px]">
                                        <code className="text-[#f9f8ff]">{ext.name}</code>
                                        {ext.ok ? (
                                            <CheckCircle2 className="size-4 text-[#4ade80]" />
                                        ) : (
                                            <AlertTriangle className="size-4 text-[#f87171]" />
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </>
            )}
        </AdminLayout>
    );
}
