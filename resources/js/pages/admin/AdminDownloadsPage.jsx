import React, { useCallback, useEffect, useState } from 'react';
import { Archive, Calendar, Download, FileAudio, RefreshCw, Search, Users, X } from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { usePageParam } from '../../hooks/usePageParam';

const PER_PAGE = 20;

export default function AdminDownloadsPage() {
    const [downloads, setDownloads] = useState([]);
    const [loading, setLoading] = useState(true);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 });
    const [summary, setSummary] = useState({
        total_downloads: 0,
        today_downloads: 0,
        zip_downloads: 0,
        unique_users: 0,
    });
    const [searchInput, setSearchInput] = useState('');
    const [searchQuery, setSearchQuery] = useState('');
    const [typeFilter, setTypeFilter] = useState('all');
    const [page, setPage] = usePageParam();

    useEffect(() => {
        const trimmed = searchInput.trim();
        const timer = setTimeout(() => {
            setSearchQuery((prev) => {
                if (prev === trimmed) return prev;
                if (page !== 1) setPage(1);
                return trimmed;
            });
        }, 300);
        return () => clearTimeout(timer);
    }, [searchInput, page, setPage]);

    const loadDownloads = useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams({
                page: String(page),
                per_page: String(PER_PAGE),
                type: typeFilter,
            });
            if (searchQuery) {
                params.set('search', searchQuery);
            }
            const res = await api.get(`/admin/downloads?${params.toString()}`);
            setDownloads(Array.isArray(res.data) ? res.data : []);
            if (res.meta) setMeta(res.meta);
            if (res.summary) setSummary(res.summary);
        } catch {
            setDownloads([]);
        } finally {
            setLoading(false);
        }
    }, [page, typeFilter, searchQuery]);

    useEffect(() => {
        loadDownloads();
    }, [loadDownloads]);

    return (
        <AdminLayout
            title="İndirmeler"
            subtitle="Üyelerin indirdiği tüm tekil ses dosyaları ve ZIP paketleri"
        >
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>Toplam İndirme</span>
                        <Download className="size-4 text-[#f5c518]" />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.total_downloads}
                    </strong>
                </div>
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>Bugünkü İndirmeler</span>
                        <Calendar className="size-4 text-emerald-400" />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.today_downloads}
                    </strong>
                </div>
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>ZIP Paketi İndirme</span>
                        <Archive className="size-4 text-amber-400" />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.zip_downloads}
                    </strong>
                </div>
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-1.5">
                    <div className="flex items-center justify-between text-[12px] text-[#959ca3]">
                        <span>İndirme Yapan Üye</span>
                        <Users className="size-4 text-sky-400" />
                    </div>
                    <strong className="text-[24px] font-extrabold text-[#f9f8ff] tabular-nums">
                        {summary.unique_users}
                    </strong>
                </div>
            </div>

            <section className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 sm:p-5 flex flex-col gap-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-1.5">
                        {[
                            { id: 'all', label: 'Tümü' },
                            { id: 'single', label: 'Tekil Dosyalar' },
                            { id: 'zip', label: 'ZIP Paketleri' },
                        ].map((tab) => (
                            <button
                                key={tab.id}
                                type="button"
                                onClick={() => {
                                    setTypeFilter(tab.id);
                                    if (page !== 1) setPage(1);
                                }}
                                className={`px-3 py-1.5 rounded-[10px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                    typeFilter === tab.id
                                        ? 'bg-[#f5c518] text-[#0e1518]'
                                        : 'bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff] border border-[#2a343c]'
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    <div className="flex items-center gap-2">
                        <div className="relative">
                            <Search className="size-3.5 text-[#959ca3] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                type="text"
                                value={searchInput}
                                onChange={(e) => setSearchInput(e.target.value)}
                                placeholder="Kullanıcı, içerik veya dosya ara..."
                                className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] pl-8 pr-8 py-1.5 text-[12px] text-[#f9f8ff] placeholder:text-[#6b7280] outline-none w-[240px] sm:w-[300px]"
                            />
                            {searchInput && (
                                <button
                                    type="button"
                                    onClick={() => setSearchInput('')}
                                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                                >
                                    <X className="size-3.5" />
                                </button>
                            )}
                        </div>
                        <button
                            type="button"
                            onClick={loadDownloads}
                            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold cursor-pointer"
                        >
                            <RefreshCw className={`size-3.5 ${loading ? 'animate-spin' : ''}`} />
                            <span>Yenile</span>
                        </button>
                    </div>
                </div>

                {loading && downloads.length === 0 ? (
                    <div className="py-12 text-center text-[13px] text-[#959ca3]">İndirmeler yükleniyor...</div>
                ) : downloads.length === 0 ? (
                    <div className="py-12 text-center text-[13px] text-[#959ca3]">Kayıtlı indirme bulunamadı.</div>
                ) : (
                    <div className="overflow-x-auto border border-[#243038] rounded-[14px] bg-[#0e1518]">
                        <table className="w-full text-left border-collapse text-[13px]">
                            <thead>
                                <tr className="border-b border-[#243038] text-[11px] uppercase tracking-wider text-[#959ca3] bg-[#11191d]">
                                    <th className="py-3 px-4 font-semibold">Üye</th>
                                    <th className="py-3 px-4 font-semibold">İçerik / Dosya</th>
                                    <th className="py-3 px-4 font-semibold">Format / Bilgi</th>
                                    <th className="py-3 px-4 font-semibold">Tür</th>
                                    <th className="py-3 px-4 font-semibold text-right">Tarih</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#243038]">
                                {downloads.map((dl) => {
                                    const isZip = String(dl.format_label || '').startsWith('ZIP') || String(dl.title || '').includes('ZIP');
                                    return (
                                        <tr key={dl.id} className="hover:bg-[#161e24]/60 transition-colors">
                                            <td className="py-3 px-4">
                                                {dl.user ? (
                                                    <div className="flex items-center gap-2.5 min-w-0">
                                                        <img
                                                            src={dl.user.avatar_url || '/assets/images/d504ae5316acbd04.png'}
                                                            alt=""
                                                            className="size-8 rounded-full object-cover border border-[#2a343c] shrink-0"
                                                        />
                                                        <div className="min-w-0">
                                                            <div className="font-semibold text-[#f9f8ff] truncate">{dl.user.name}</div>
                                                            <div className="text-[11px] text-[#959ca3] truncate">{dl.user.email}</div>
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <span className="text-[12px] text-[#959ca3]">Misafir / Silinmiş</span>
                                                )}
                                            </td>
                                            <td className="py-3 px-4">
                                                <div className="font-semibold text-[#f9f8ff]">{dl.title}</div>
                                                {dl.audio_track?.file_name && (
                                                    <div className="text-[11px] font-mono text-[#6c757d] truncate max-w-[360px]">
                                                        {dl.audio_track.file_name}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="py-3 px-4 text-[12px] text-[#d0d5dd]">
                                                {dl.format_label || '—'}
                                            </td>
                                            <td className="py-3 px-4">
                                                <span className={`inline-flex items-center gap-1 text-[11px] font-bold px-2.5 py-0.5 rounded-[8px] ${
                                                    isZip ? 'bg-amber-500/15 text-amber-300' : 'bg-sky-500/15 text-sky-300'
                                                }`}>
                                                    {isZip ? <Archive className="size-3" /> : <FileAudio className="size-3" />}
                                                    {isZip ? 'ZIP Paketi' : 'Tekil Dosya'}
                                                </span>
                                            </td>
                                            <td className="py-3 px-4 text-right text-[12px] text-[#959ca3] whitespace-nowrap">
                                                {dl.created_at ? new Date(dl.created_at).toLocaleString('tr-TR') : '—'}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}

                <Pagination
                    page={meta.current_page}
                    totalPages={meta.last_page}
                    onPageChange={setPage}
                    disabled={loading}
                    compact
                />
            </section>
        </AdminLayout>
    );
}
