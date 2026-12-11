import React, { useEffect, useState } from 'react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

export default function AdminRequestsPage() {
    const { notify } = useApp();
    const [requests, setRequests] = useState([]);

    const load = () => {
        api.get('/admin/requests').then((res) => setRequests(res.data || []));
    };

    useEffect(() => {
        load();
    }, []);

    const updateStatus = async (id, status) => {
        try {
            const res = await api.put(`/admin/requests/${id}`, { status });
            setRequests((prev) => prev.map((r) => (r.id === id ? res.data : r)));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    return (
        <AdminLayout
            title="Destek & Ses İstekleri"
            subtitle="Kullanıcılardan gelen dublaj talepleri ve senkron / FPS bildirimleri"
        >
            <div className="flex flex-col gap-3">
                {requests.map((req) => (
                    <div
                        key={req.id}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-wrap md:flex-nowrap items-center justify-between gap-4"
                    >
                        <div className="flex flex-col gap-1 min-w-0 flex-1">
                            <div className="flex items-center gap-2 flex-wrap">
                                <span className="bg-[#263038] text-[#f5c518] text-[11px] font-bold px-2.5 py-0.5 rounded-[8px]">
                                    {req.type === 'audio_request' ? 'Ses İsteği' : 'Senkron Sorunu'}
                                </span>
                                <span className="font-semibold text-[15px] text-[#f9f8ff]">{req.title}</span>
                            </div>
                            <p className="text-[13px] text-[#959ca3]">{req.description}</p>
                            <p className="text-[11px] text-[#959ca3]">
                                Kullanıcı: <span className="text-[#f9f8ff]">{req.user?.name || 'Üye'}</span>
                                {req.timecode ? ` • Zaman Kodu: ${req.timecode}` : ''}
                            </p>
                        </div>

                        <select
                            value={req.status}
                            onChange={(e) => updateStatus(req.id, e.target.value)}
                            className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[13px] font-semibold text-[#f5c518] outline-none cursor-pointer"
                        >
                            <option value="pending">Beklemede</option>
                            <option value="in_progress">İşleniyor</option>
                            <option value="resolved">Tamamlandı</option>
                            <option value="rejected">Reddedildi</option>
                        </select>
                    </div>
                ))}
            </div>
        </AdminLayout>
    );
}
