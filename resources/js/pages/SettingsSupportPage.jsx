import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { X } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';

export default function SettingsSupportPage() {
    const { user, setUser, notify } = useApp();
    const [requests, setRequests] = useState([]);
    const [modalType, setModalType] = useState(null); // 'audio_request' | 'sync_issue' | 'guide' | null
    const [form, setForm] = useState({ title: '', description: '', fps_info: '23.976 FPS', timecode: '' });

    useEffect(() => {
        api.get('/support').then((res) => setRequests(res.data || []));
    }, []);

    const updatePref = async (field, value) => {
        try {
            const res = await api.put('/profile/preferences', { [field]: value });
            setUser(res.data);
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleSubmitRequest = async (e) => {
        e.preventDefault();
        try {
            const res = await api.post('/support', {
                type: modalType,
                ...form,
            });
            setRequests((prev) => [res.data, ...prev]);
            setModalType(null);
            setForm({ title: '', description: '', fps_info: '23.976 FPS', timecode: '' });
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <h1 className="font-bold text-[#f9f8ff] text-[26px]">Ayarlar & Ses İsteği</h1>

            {/* Account & Membership */}
            <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-wrap sm:flex-nowrap gap-[20px] items-center px-[24px] py-[22px] rounded-[20px] w-full">
                <img
                    src={user?.avatar_url || '/assets/figma/d504ae5316acbd04.png'}
                    alt={user?.name || 'Yuki R.'}
                    className="size-[64px] rounded-full object-cover shrink-0"
                />
                <div className="flex-1 min-w-0 flex flex-col gap-[4px]">
                    <h2 className="font-bold text-[#f9f8ff] text-[20px]">{user?.name || 'Yuki R.'}</h2>
                    <p className="text-[#959ca3] text-[13px]">
                        {user?.vip_plan || 'Premium'} Üye • Sınırsız yüksek hızlı Türkçe ses indirme
                    </p>
                </div>
                <Link
                    to="/vip"
                    className="bg-[#f5c518] hover:brightness-105 px-[18px] py-[10px] rounded-[12px] font-bold text-[#0e1518] text-[13px] whitespace-nowrap transition-all"
                >
                    Üyeliği Yönet
                </Link>
            </div>

            {/* Settings Columns */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-[24px] w-full">
                {/* Left: İndirme Tercihleri */}
                <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[14px] p-[24px] rounded-[20px]">
                    <h3 className="font-semibold text-[#f9f8ff] text-[18px]">İndirme Tercihleri</h3>

                    <div className="bg-[#1f2830] flex items-center justify-between px-[16px] py-[12px] rounded-[12px] text-[13px]">
                        <span className="font-medium text-[#f9f8ff]">Varsayılan Ses Formatı</span>
                        <select
                            value={user?.default_format || 'EAC3 5.1 / AC3'}
                            onChange={(e) => updatePref('default_format', e.target.value)}
                            className="bg-transparent font-semibold text-[#f5c518] outline-none cursor-pointer text-right"
                        >
                            <option className="bg-[#161e24]" value="EAC3 5.1 / AC3">EAC3 5.1 / AC3</option>
                            <option className="bg-[#161e24]" value="DTS-HD MA">DTS-HD MA</option>
                            <option className="bg-[#161e24]" value="AAC 2.0">AAC 2.0</option>
                        </select>
                    </div>

                    <div className="bg-[#1f2830] flex items-center justify-between px-[16px] py-[12px] rounded-[12px] text-[13px]">
                        <span className="font-medium text-[#f9f8ff]">Varsayılan FPS Senkronu</span>
                        <select
                            value={user?.default_fps || '23.976 FPS (BluRay)'}
                            onChange={(e) => updatePref('default_fps', e.target.value)}
                            className="bg-transparent font-semibold text-[#f5c518] outline-none cursor-pointer text-right"
                        >
                            <option className="bg-[#161e24]" value="23.976 FPS (BluRay)">23.976 FPS (BluRay)</option>
                            <option className="bg-[#161e24]" value="24.000 FPS (WEB-DL)">24.000 FPS (WEB-DL)</option>
                            <option className="bg-[#161e24]" value="25.000 FPS (PAL)">25.000 FPS (PAL)</option>
                        </select>
                    </div>

                    <button
                        onClick={() => updatePref('auto_extract', !user?.auto_extract)}
                        className="bg-[#1f2830] hover:bg-[#263038] flex items-center justify-between px-[16px] py-[12px] rounded-[12px] text-[13px] cursor-pointer transition-colors"
                    >
                        <span className="font-medium text-[#f9f8ff]">Otomatik ZIP / RAR Açma</span>
                        <span className={`font-semibold ${user?.auto_extract ? 'text-[#f5c518]' : 'text-[#959ca3]'}`}>
                            {user?.auto_extract ? 'Etkin' : 'Kapalı'}
                        </span>
                    </button>

                    <div className="bg-[#1f2830] flex items-center justify-between px-[16px] py-[12px] rounded-[12px] text-[13px]">
                        <span className="font-medium text-[#f9f8ff]">İndirme Sunucusu</span>
                        <select
                            value={user?.cdn_server || 'İstanbul / Avrupa CDN'}
                            onChange={(e) => updatePref('cdn_server', e.target.value)}
                            className="bg-transparent font-semibold text-[#959ca3] outline-none cursor-pointer text-right"
                        >
                            <option className="bg-[#161e24]" value="İstanbul / Avrupa CDN">İstanbul / Avrupa CDN</option>
                            <option className="bg-[#161e24]" value="Frankfurt CDN">Frankfurt CDN</option>
                            <option className="bg-[#161e24]" value="Amsterdam CDN">Amsterdam CDN</option>
                        </select>
                    </div>
                </div>

                {/* Right: Destek & Ses İsteği */}
                <div id="support" className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[14px] p-[24px] rounded-[20px]">
                    <h3 className="font-semibold text-[#f9f8ff] text-[18px]">Destek & Ses İsteği</h3>

                    <button
                        onClick={() => setModalType('audio_request')}
                        className="bg-[#1f2830] hover:bg-[#263038] border border-transparent hover:border-[#f5c518]/40 flex flex-col gap-[4px] items-start px-[16px] py-[14px] rounded-[12px] text-left cursor-pointer transition-all"
                    >
                        <span className="font-semibold text-[#f9f8ff] text-[14px]">Yeni Türkçe Ses İsteği Gönder</span>
                        <span className="text-[#959ca3] text-[12px]">
                            Arşivde olmayan film veya dizi için dublaj talebi oluşturun
                        </span>
                    </button>

                    <button
                        onClick={() => setModalType('sync_issue')}
                        className="bg-[#1f2830] hover:bg-[#263038] border border-transparent hover:border-[#f5c518]/40 flex flex-col gap-[4px] items-start px-[16px] py-[14px] rounded-[12px] text-left cursor-pointer transition-all"
                    >
                        <span className="font-semibold text-[#f9f8ff] text-[14px]">Senkron / FPS Sorunu Bildir</span>
                        <span className="text-[#959ca3] text-[12px]">
                            Ses kayması yaşayan dosyalar için zaman kodu paylaşın
                        </span>
                    </button>

                    <button
                        onClick={() => setModalType('guide')}
                        className="bg-[#1f2830] hover:bg-[#263038] border border-transparent hover:border-[#f5c518]/40 flex flex-col gap-[4px] items-start px-[16px] py-[14px] rounded-[12px] text-left cursor-pointer transition-all"
                    >
                        <span className="font-semibold text-[#f9f8ff] text-[14px]">MKVToolNix Birleştirme Rehberi</span>
                        <span className="text-[#959ca3] text-[12px]">
                            İndirdiğiniz Türkçe ses dosyasını videoya ekleme adımları
                        </span>
                    </button>
                </div>
            </div>

            {/* User's Recent Support Requests */}
            {requests.length > 0 && (
                <div className="bg-[#161e24] border border-[#2a343c]/50 p-[24px] rounded-[20px] flex flex-col gap-3">
                    <h3 className="font-semibold text-[#f9f8ff] text-[16px]">Taleplerim</h3>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                        {requests.map((req) => (
                            <div key={req.id} className="bg-[#1f2830] p-4 rounded-[14px] flex flex-col gap-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-[#f9f8ff] text-[13px] truncate">{req.title}</span>
                                    <span className="px-2.5 py-0.5 rounded-[8px] text-[11px] font-semibold bg-[#263038] text-[#f5c518] shrink-0">
                                        {req.status === 'pending'
                                            ? 'Beklemede'
                                            : req.status === 'in_progress'
                                            ? 'İşleniyor'
                                            : req.status === 'resolved'
                                            ? 'Tamamlandı'
                                            : 'Reddedildi'}
                                    </span>
                                </div>
                                <p className="text-[12px] text-[#959ca3]">{req.description}</p>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* Request / Guide Modal */}
            {modalType && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-lg flex flex-col gap-4">
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff]">
                                {modalType === 'audio_request'
                                    ? 'Yeni Türkçe Ses İsteği'
                                    : modalType === 'sync_issue'
                                    ? 'Senkron / FPS Sorunu Bildir'
                                    : 'MKVToolNix Birleştirme Rehberi'}
                            </h3>
                            <button
                                onClick={() => setModalType(null)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        {modalType === 'guide' ? (
                            <div className="flex flex-col gap-3 text-[13px] text-[#d1d5db]">
                                <div className="bg-[#1f2830] p-3.5 rounded-[12px]">
                                    <p className="font-semibold text-[#f5c518]">1. MKVToolNix GUI Açın</p>
                                    <p className="text-[#959ca3] mt-1">Orijinal .mkv veya .mp4 video dosyanızı "Kaynak dosyalar" alanına sürükleyin.</p>
                                </div>
                                <div className="bg-[#1f2830] p-3.5 rounded-[12px]">
                                    <p className="font-semibold text-[#f5c518]">2. TSI Türkçe Ses Dosyasını Ekleyin</p>
                                    <p className="text-[#959ca3] mt-1">İndirdiğiniz .eac3 veya .ac3 dosyasını aynı alana ekleyin, dilini "tur (Turkish)" seçin.</p>
                                </div>
                                <div className="bg-[#1f2830] p-3.5 rounded-[12px]">
                                    <p className="font-semibold text-[#f5c518]">3. Çoklamayı Başlatın</p>
                                    <p className="text-[#959ca3] mt-1">Varsa Forced .SRT altyazıyı da ekleyip "Çoklamayı başlat" butonuna tıklayın.</p>
                                </div>
                            </div>
                        ) : (
                            <form onSubmit={handleSubmitRequest} className="flex flex-col gap-3">
                                <input
                                    type="text"
                                    required
                                    value={form.title}
                                    onChange={(e) => setForm({ ...form, title: e.target.value })}
                                    placeholder={modalType === 'audio_request' ? 'Film / Dizi Adı ve Yılı' : 'Etkilenen Ses Paketi'}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-4 py-2.5 text-[14px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                                <textarea
                                    required
                                    rows={3}
                                    value={form.description}
                                    onChange={(e) => setForm({ ...form, description: e.target.value })}
                                    placeholder="Sürüm bilgisi, FPS ve detaylar..."
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-4 py-2.5 text-[14px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                                {modalType === 'sync_issue' && (
                                    <input
                                        type="text"
                                        value={form.timecode}
                                        onChange={(e) => setForm({ ...form, timecode: e.target.value })}
                                        placeholder="Örn: 00:45:12 (+350 ms)"
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-4 py-2.5 text-[14px] text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                    />
                                )}
                                <button
                                    type="submit"
                                    className="bg-[#f5c518] text-[#0e1518] font-bold text-[14px] py-3 rounded-[14px] hover:brightness-105 cursor-pointer"
                                >
                                    Talebi Gönder
                                </button>
                            </form>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
