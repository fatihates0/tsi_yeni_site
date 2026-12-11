import React, { useEffect, useState } from 'react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';

export default function AdminJobsPage() {
    const [jobs, setJobs] = useState([]);

    useEffect(() => {
        api.get('/admin/jobs').then((res) => setJobs(res.data || []));
    }, []);

    return (
        <AdminLayout
            title="FFmpeg Dönüştürme İşleri"
            subtitle="Sunucu taraflı ses formatı dönüştürme kuyruğu ve komut geçmişi"
        >
            <div className="flex flex-col gap-3">
                {jobs.map((job) => (
                    <div
                        key={job.id}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-3"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p className="font-semibold text-[15px] text-[#f9f8ff]">
                                    {job.source_file} → {job.target_codec} {job.channels} ({job.bitrate})
                                </p>
                                <p className="text-[12px] text-[#959ca3]">
                                    İsteyen: {job.user?.name || 'Misafir'} • FPS: {job.fps_sync} • Çıktı: {job.output_file}
                                </p>
                            </div>
                            <span
                                className={`px-3 py-1 rounded-[10px] text-[12px] font-bold ${
                                    job.status === 'completed'
                                        ? 'bg-emerald-500/20 text-emerald-400'
                                        : 'bg-[#f5c518]/20 text-[#f5c518]'
                                }`}
                            >
                                {job.status === 'completed' ? 'Tamamlandı (%100)' : `İşleniyor (%${job.progress})`}
                            </span>
                        </div>
                        <code className="bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3.5 py-2 text-[12px] text-[#d1d5db] break-all">
                            {job.ffmpeg_command}
                        </code>
                        <div className="bg-[#263038] h-[6px] rounded-[3px] w-full overflow-hidden">
                            <div
                                className="bg-[#f5c518] h-full rounded-[3px] transition-all"
                                style={{ width: `${job.progress}%` }}
                            />
                        </div>
                    </div>
                ))}
            </div>
        </AdminLayout>
    );
}
