import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { usePermission } from '../../hooks/usePermission';

export default function AdminDashboardPage() {
    const { hasPermission } = usePermission();
    const [data, setData] = useState(null);

    useEffect(() => {
        api.get('/admin/dashboard').then(setData);
    }, []);

    const stats = data?.stats;

    const kpis = stats
        ? [
              { label: 'Toplam İçerik', value: stats.total_media, sub: `${stats.published_media} yayında • ${stats.coming_soon_media} yakında` },
              { label: 'Toplam İndirme', value: stats.total_downloads.toLocaleString('tr-TR'), sub: `${stats.total_tracks} ses sürümü / bölüm` },
              { label: 'FFmpeg İşlemleri', value: stats.total_ffmpeg_jobs, sub: `${stats.active_ffmpeg_jobs} aktif işlem` },
              { label: 'Bekleyen Talepler', value: stats.pending_requests, sub: `${stats.vip_users} VIP / ${stats.total_users} toplam üye` },
          ]
        : [];

    return (
        <AdminLayout
            title="Yönetim Paneli — Genel Bakış"
            subtitle="TSI (TürkçeSesİndir.com) arşiv, FFmpeg ve kullanıcı istatistikleri"
        >
            {/* KPI Cards */}
            <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-[18px]">
                {kpis.map((kpi) => (
                    <div
                        key={kpi.label}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-[20px] flex flex-col gap-2"
                    >
                        <span className="text-[12px] font-medium text-[#959ca3]">{kpi.label}</span>
                        <span className="text-[28px] font-bold text-[#f5c518] leading-tight">{kpi.value}</span>
                        <span className="text-[11px] text-[#959ca3]">{kpi.sub}</span>
                    </div>
                ))}
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-[20px]">
                {/* Top Downloaded Media */}
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-[20px] flex flex-col gap-3">
                    <div className="flex items-center justify-between">
                        <h3 className="font-semibold text-[16px] text-[#f9f8ff]">En Çok İndirilen İçerikler</h3>
                        {hasPermission('media.view') && (
                            <Link to="/admin/media" className="text-[12px] font-semibold text-[#f5c518] hover:underline">
                                Tümünü Yönet →
                            </Link>
                        )}
                    </div>
                    <div className="flex flex-col gap-2">
                        {(data?.top_media || []).map((item) => (
                            <div
                                key={item.id}
                                className="bg-[#1f2830] px-4 py-3 rounded-[12px] flex items-center justify-between gap-3"
                            >
                                <div className="flex items-center gap-3 min-w-0">
                                    <img
                                        src={item.poster_url}
                                        alt=""
                                        className="size-10 rounded-[8px] object-cover shrink-0"
                                    />
                                    <div className="min-w-0">
                                        <p className="font-semibold text-[13px] text-[#f9f8ff] truncate">{item.title}</p>
                                        <p className="text-[11px] text-[#959ca3]">
                                            {item.primary_format} • {item.fps}
                                        </p>
                                    </div>
                                </div>
                                <span className="font-bold text-[13px] text-[#f5c518] shrink-0">
                                    {item.download_count.toLocaleString('tr-TR')}
                                </span>
                            </div>
                        ))}
                    </div>
                </div>

                {/* Recent Support Requests */}
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-[20px] flex flex-col gap-3">
                    <div className="flex items-center justify-between">
                        <h3 className="font-semibold text-[16px] text-[#f9f8ff]">Son Destek & Ses Talepleri</h3>
                        {hasPermission('support.view') && (
                            <Link to="/admin/support" className="text-[12px] font-semibold text-[#f5c518] hover:underline">
                                Taleplere Git →
                            </Link>
                        )}
                    </div>
                    <div className="flex flex-col gap-2">
                        {(data?.recent_requests || []).map((req) => (
                            <div key={req.id} className="bg-[#1f2830] px-4 py-3 rounded-[12px] flex items-center justify-between gap-3">
                                <div className="min-w-0">
                                    <p className="font-semibold text-[13px] text-[#f9f8ff] truncate">{req.title}</p>
                                    <p className="text-[11px] text-[#959ca3] truncate">
                                        {req.user?.name || 'Üye'} • {req.type === 'audio_request' ? 'Ses İsteği' : 'Senkron Sorunu'}
                                    </p>
                                </div>
                                <span className="px-2.5 py-1 rounded-[8px] text-[11px] font-semibold bg-[#263038] text-[#f5c518] shrink-0">
                                    {req.status}
                                </span>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </AdminLayout>
    );
}
