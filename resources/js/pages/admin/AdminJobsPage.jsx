import React, { useCallback, useEffect, useState } from 'react';
import { Loader2, Square, Trash2 } from 'lucide-react';
import AdminLayout from './AdminLayout';
import Pagination from '../../components/Pagination';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

const PER_PAGE = 10;

export default function AdminJobsPage() {
    const { notify } = useApp();
    const [jobs, setJobs] = useState([]);
    const [busyId, setBusyId] = useState(null);
    const [page, setPage] = useState(1);

    const loadJobs = useCallback(async () => {
        try {
            const res = await api.get('/admin/jobs');
            setJobs(res.data || []);
        } catch {
            // ignore transient polling errors
        }
    }, []);

    useEffect(() => {
        loadJobs();
    }, [loadJobs]);

    const hasActive = jobs.some((j) => j.status === 'queued' || j.status === 'processing');

    useEffect(() => {
        const intervalMs = hasActive ? 2000 : 5000;
        const timer = setInterval(loadJobs, intervalMs);
        return () => clearInterval(timer);
    }, [hasActive, loadJobs]);

    const handleStop = async (job) => {
        setBusyId(job.id);
        try {
            const res = await api.post(`/admin/jobs/${job.id}/stop`);
            setJobs((prev) => prev.map((j) => (j.id === job.id ? res.data : j)));
            notify(res.message || 'İşlem durduruldu.');
        } catch (err) {
            notify(err.message || 'İşlem durdurulamadı.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleDelete = async (job) => {
        if (!window.confirm(`"${job.output_file || job.source_file}" işini ve varsa dönüştürülmüş çıktısını silmek istiyor musunuz?`)) {
            return;
        }
        setBusyId(job.id);
        try {
            const res = await api.delete(`/admin/jobs/${job.id}`);
            setJobs((prev) => prev.filter((j) => j.id !== job.id));
            notify(res.message || 'İş silindi.');
        } catch (err) {
            notify(err.message || 'İş silinemedi.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const statusBadge = (job) => {
        if (job.status === 'completed') {
            return { text: 'Tamamlandı (%100)', cls: 'bg-emerald-500/20 text-emerald-400' };
        }
        if (job.status === 'failed') {
            return {
                text: job.stage === 'Durduruldu' ? 'Durduruldu' : 'Hata',
                cls: 'bg-red-500/20 text-red-400',
            };
        }
        if (job.status === 'queued') {
            return { text: 'Kuyrukta', cls: 'bg-[#2a343c] text-[#d1d5db]' };
        }
        return { text: `İşleniyor (%${job.progress})`, cls: 'bg-[#f5c518]/20 text-[#f5c518]' };
    };

    return (
        <AdminLayout
            title="FFmpeg Dönüştürme İşleri"
            subtitle="Sunucu taraflı ses formatı dönüştürme kuyruğu ve komut geçmişi"
        >
            <div className="flex flex-col gap-3">
                {jobs.length === 0 && (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-8 text-center text-[#959ca3] text-[13px]">
                        Kayıtlı dönüştürme işi bulunmuyor.
                    </div>
                )}
                {jobs
                    .slice(
                        (Math.min(page, Math.max(1, Math.ceil(jobs.length / PER_PAGE))) - 1) * PER_PAGE,
                        Math.min(page, Math.max(1, Math.ceil(jobs.length / PER_PAGE))) * PER_PAGE
                    )
                    .map((job) => {
                    const badge = statusBadge(job);
                    const isActive = job.status === 'queued' || job.status === 'processing';
                    const isBusy = busyId === job.id;

                    return (
                        <div
                            key={job.id}
                            className={`bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3 transition-opacity ${isBusy ? 'opacity-60' : ''}`}
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="font-semibold text-[15px] text-[#f9f8ff] flex items-center gap-2 flex-wrap">
                                        <span>
                                            {job.source_file} → {job.target_codec} {job.channels} ({job.bitrate})
                                        </span>
                                        {job.queue_name === 'admin_convert' && (
                                            <span className="text-[10px] font-bold px-2 py-0.5 rounded-[6px] bg-[#f5c518]/20 text-[#f5c518]">
                                                admin_convert
                                            </span>
                                        )}
                                    </p>
                                    <p className="text-[12px] text-[#959ca3]">
                                        İsteyen: {job.user?.name || 'Misafir'} • FPS: {job.fps_sync} • Çıktı: {job.output_file}
                                        {job.stage ? ` • ${job.stage}` : ''}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2 shrink-0">
                                    <span className={`px-3 py-1 rounded-[10px] text-[12px] font-bold ${badge.cls}`}>
                                        {badge.text}
                                    </span>
                                    {isActive && (
                                        <button
                                            type="button"
                                            disabled={isBusy}
                                            onClick={() => handleStop(job)}
                                            className="inline-flex items-center gap-1.5 bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/30 text-amber-300 px-3 py-1 rounded-[10px] text-[12px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                        >
                                            {isBusy ? <Loader2 className="size-3.5 animate-spin" /> : <Square className="size-3" />}
                                            <span>Durdur</span>
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        disabled={isBusy}
                                        onClick={() => handleDelete(job)}
                                        className="inline-flex items-center gap-1.5 bg-red-500/15 hover:bg-red-500/25 border border-red-500/30 text-red-300 px-3 py-1 rounded-[10px] text-[12px] font-semibold cursor-pointer disabled:opacity-50 transition-colors"
                                    >
                                        {isBusy ? <Loader2 className="size-3.5 animate-spin" /> : <Trash2 className="size-3.5" />}
                                        <span>Sil</span>
                                    </button>
                                </div>
                            </div>
                            {job.error_message && (
                                <p className="text-[12px] text-red-300/90">{job.error_message}</p>
                            )}
                            {job.ffmpeg_command && (
                                <code className="bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3.5 py-2 text-[12px] text-[#d1d5db] break-all">
                                    {job.ffmpeg_command}
                                </code>
                            )}
                            <div className="bg-[#263038] h-[6px] rounded-[3px] w-full overflow-hidden">
                                <div
                                    className={`h-full rounded-[3px] transition-all ${job.status === 'failed' ? 'bg-red-500/70' : 'bg-[#f5c518]'}`}
                                    style={{ width: `${job.progress}%` }}
                                />
                            </div>
                        </div>
                    );
                })}
            </div>
            <Pagination
                page={Math.min(page, Math.max(1, Math.ceil(jobs.length / PER_PAGE)))}
                totalPages={Math.max(1, Math.ceil(jobs.length / PER_PAGE))}
                onPageChange={setPage}
            />
        </AdminLayout>
    );
}
