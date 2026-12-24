import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { PlusCircle, Search, CheckCircle2, AlertCircle, ExternalLink, Loader2, Users } from 'lucide-react';
import Pagination from '../components/Pagination';
import { api } from '../lib/api';
import { posterThumbUrl } from '../lib/posterUrl';
import { useApp } from '../context/AppContext';
import { usePageParam } from '../hooks/usePageParam';

const STATUS_META = {
    pending: { label: 'Yeni', cls: 'bg-[#f5c518]/15 text-[#f5c518]' },
    reviewing: { label: 'İnceleniyor', cls: 'bg-[#a855f7]/15 text-[#c084fc]' },
    in_progress: { label: 'Hazırlanıyor', cls: 'bg-[#38bdf8]/15 text-[#38bdf8]' },
    completed: { label: 'Eklendi', cls: 'bg-[#22c55e]/15 text-[#4ade80]' },
    rejected: { label: 'Reddedildi', cls: 'bg-[#ef4444]/15 text-[#f87171]' },
};

const KIND_META = {
    new_content: { label: 'Yeni İçerik Talebi', cls: 'bg-[#2a343c] text-[#d5dbe0]' },
    high_bitrate: { label: 'Ses İşleme Talebi', cls: 'bg-[#f59e0b]/15 text-[#fbbf24]' },
};

function getRemainingRequestLabel(summary) {
    if (!summary) return null;
    if (summary.status === 'admin') return { text: 'Sınırsız', exhausted: false };
    const req = summary.usage?.request || {};
    const candidates = [req.daily, req.weekly, req.monthly]
        .filter((m) => m && m.effective_limit !== null && m.effective_limit !== undefined);
    if (candidates.length === 0) return { text: 'Sınırsız', exhausted: false };

    const minRemaining = Math.min(...candidates.map((m) => Math.max(0, Number(m.remaining ?? 0))));
    const tightest = candidates.find((m) => Number(m.remaining ?? 0) === minRemaining) || candidates[0];
    const periodName = tightest === req.daily ? 'Bugün' : tightest === req.weekly ? 'Bu hafta' : 'Bu ay';
    return {
        text: `${periodName} Kalan: ${minRemaining} / ${tightest.effective_limit}`,
        exhausted: minRemaining <= 0,
    };
}

function RequestRow({ item, showJoin, joiningId, onJoin }) {
    const st = STATUS_META[item.status] || STATUS_META.pending;
    const kind = KIND_META[item.request_kind] || KIND_META.new_content;
    const canJoin =
        showJoin &&
        !item.user_requested &&
        (item.status === 'pending' || item.status === 'reviewing' || item.status === 'in_progress');

    return (
        <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] px-5 py-3.5 flex items-center justify-between gap-4">
            <div className="flex items-center gap-3.5 min-w-0">
                {item.poster_url ? (
                    <img
                        src={posterThumbUrl(item.poster_url)}
                        alt={item.title || item.imdb_id}
                        className="w-[38px] h-[54px] rounded-[6px] object-cover shrink-0 bg-[#0e1518]"
                    />
                ) : (
                    <div className="w-[38px] h-[54px] rounded-[6px] bg-[#1f2830] flex items-center justify-center text-[10px] font-mono text-[#959ca3] shrink-0">
                        IMDb
                    </div>
                )}
                <div className="min-w-0">
                    <p className="font-semibold text-[14px] text-[#f9f8ff] truncate">
                        {item.title || item.imdb_id}
                        {item.release_year ? ` (${item.release_year})` : ''}
                    </p>
                    <div className="flex items-center gap-2 text-[11px] text-[#959ca3] mt-0.5 flex-wrap">
                        <span className={`px-2 py-0.5 rounded-[6px] text-[10px] font-semibold ${kind.cls}`}>
                            {kind.label}
                        </span>
                        <span className="px-2 py-0.5 rounded-[6px] text-[10px] font-semibold bg-[#f5c518]/10 text-[#f5c518] flex items-center gap-1">
                            <Users className="size-3" />
                            {item.requester_count ?? 1} kişi istedi
                        </span>
                        <a
                            href={`https://www.imdb.com/title/${item.imdb_id}/`}
                            target="_blank"
                            rel="noreferrer"
                            className="font-mono text-[#f5c518] hover:underline"
                        >
                            {item.imdb_id}
                        </a>
                        <span>•</span>
                        <span>
                            {new Date(item.created_at).toLocaleDateString('tr-TR', {
                                day: '2-digit',
                                month: 'short',
                                year: 'numeric',
                            })}
                        </span>
                    </div>
                </div>
            </div>

            <div className="flex items-center gap-2 shrink-0">
                {item.status === 'completed' && item.media_item?.status === 'published' && (
                    <Link
                        to={(item.media_item.type === 'series' ? '/series/' : '/movie/') + encodeURIComponent(item.media_item.slug)}
                        className="text-[11px] font-semibold text-[#f5c518] hover:underline"
                    >
                        Yapımı aç
                    </Link>
                )}
                {canJoin && (
                    <button
                        type="button"
                        onClick={() => onJoin(item)}
                        disabled={joiningId === item.id}
                        title="Mevcut isteğe katıl (kotanızdan düşmez)"
                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#f5c518]/40 text-[#f5c518] text-[11px] font-semibold px-3 py-1.5 rounded-[10px] cursor-pointer disabled:opacity-50"
                    >
                        {joiningId === item.id ? 'Ekleniyor...' : 'Beni de Ekle'}
                    </button>
                )}
                <span className={`text-[11px] font-bold px-2.5 py-1 rounded-full shrink-0 ${st.cls}`}>
                    {st.label}
                </span>
            </div>
        </div>
    );
}

export default function AudioRequestsPage() {
    const { user, authLoading, notify } = useApp();
    const [myItems, setMyItems] = useState([]);
    const [myMeta, setMyMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [myPage, setMyPage] = usePageParam('my_page');
    const [myLoading, setMyLoading] = useState(true);

    const [otherItems, setOtherItems] = useState([]);
    const [otherMeta, setOtherMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [otherPage, setOtherPage] = usePageParam('other_page');
    const [otherLoading, setOtherLoading] = useState(true);

    const [summary, setSummary] = useState(null);
    const [imdbInput, setImdbInput] = useState('');
    const [checking, setChecking] = useState(false);
    const [checkResult, setCheckResult] = useState(null);
    const [submitting, setSubmitting] = useState(false);
    const [joiningId, setJoiningId] = useState(null);

    const loadMine = useCallback(async () => {
        if (!user) {
            setMyLoading(false);
            return;
        }
        setMyLoading(true);
        try {
            const res = await api.get(`/audio-requests?scope=mine&page=${myPage}`);
            setMyItems(res.data || []);
            if (res.meta) setMyMeta(res.meta);
            if (res.vip_summary) setSummary(res.vip_summary);
        } catch (err) {
            notify(err.message || 'İstekleriniz yüklenemedi.', 'error');
        } finally {
            setMyLoading(false);
        }
    }, [user, myPage, notify]);

    const loadOthers = useCallback(async () => {
        if (!user) {
            setOtherLoading(false);
            return;
        }
        setOtherLoading(true);
        try {
            const res = await api.get(`/audio-requests?scope=others&page=${otherPage}`);
            setOtherItems(res.data || []);
            if (res.meta) setOtherMeta(res.meta);
        } catch (err) {
            notify(err.message || 'Diğer istekler yüklenemedi.', 'error');
        } finally {
            setOtherLoading(false);
        }
    }, [user, otherPage, notify]);

    useEffect(() => {
        if (authLoading) return;
        loadMine();
    }, [authLoading, loadMine]);

    useEffect(() => {
        if (authLoading) return;
        loadOthers();
    }, [authLoading, loadOthers]);

    const handleCheck = async (e) => {
        e?.preventDefault();
        const raw = imdbInput.trim();
        if (!raw) return;
        setChecking(true);
        setCheckResult(null);
        try {
            const res = await api.get(`/audio-requests/check?imdb_id=${encodeURIComponent(raw)}`);
            setCheckResult(res);
        } catch (err) {
            notify(err.message || 'Kontrol edilemedi.', 'error');
        } finally {
            setChecking(false);
        }
    };

    const handleSubmit = async () => {
        const raw = imdbInput.trim();
        if (!raw) return;
        setSubmitting(true);
        try {
            const res = await api.post('/audio-requests', { imdb_id: raw });
            notify(res.message || 'Ses isteğiniz oluşturuldu.');
            setImdbInput('');
            setCheckResult(null);
            if (res.vip_summary) setSummary(res.vip_summary);
            setMyPage(1);
            loadMine();
            loadOthers();
        } catch (err) {
            notify(err.message || 'İstek gönderilemedi.', 'error');
        } finally {
            setSubmitting(false);
        }
    };

    const handleJoin = async (item) => {
        setJoiningId(item.id);
        try {
            const res = await api.post('/audio-requests', { imdb_id: item.imdb_id });
            notify(res.message || 'Talebiniz mevcut isteğe eklendi.');
            if (res.vip_summary) setSummary(res.vip_summary);
            loadMine();
            loadOthers();
        } catch (err) {
            notify(err.message || 'İşlem başarısız.', 'error');
        } finally {
            setJoiningId(null);
        }
    };

    if (!authLoading && !user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-10 text-center flex flex-col items-center gap-4 max-w-lg mx-auto mt-8">
                <div className="size-12 rounded-[14px] bg-[#f5c518]/15 flex items-center justify-center">
                    <PlusCircle className="size-6 text-[#f5c518]" />
                </div>
                <h1 className="font-bold text-[22px] text-[#f9f8ff]">Ses İstek</h1>
                <p className="text-[13px] text-[#959ca3]">
                    Sistemde olmayan bir film veya dizi için IMDb ID ile istekte bulunmak için lütfen giriş yapın.
                </p>
                <div className="flex gap-3 pt-1">
                    <Link to="/login" className="bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px]">
                        Giriş Yap
                    </Link>
                    <Link to="/register" className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-5 py-2.5 rounded-[12px]">
                        Kayıt Ol
                    </Link>
                </div>
            </div>
        );
    }

    const quota = getRemainingRequestLabel(summary);

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] flex items-center gap-2.5">
                        Ses İstek
                    </h1>
                    <p className="text-[13px] text-[#959ca3] mt-0.5">
                        İstek yapmak istediğiniz içeriğin IMDb ID'sini girin. Sistemde yoksa isteğinizi hemen oluşturabilirsiniz.
                    </p>
                </div>

                {quota && (
                    <div
                        className={`bg-[#1f2830] border px-3.5 py-2 rounded-[12px] text-[13px] font-semibold ${quota.exhausted
                            ? 'border-[#ef4444]/40 text-[#f87171]'
                            : 'border-[#2a343c] text-[#f5c518]'
                            }`}
                    >
                        {quota.text}
                    </div>
                )}
            </div>

            {/* Request Form */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-6 flex flex-col gap-4">
                <form onSubmit={handleCheck} className="flex flex-col sm:flex-row gap-3">
                    <div className="flex-1 bg-[#1f2830] border border-[#2a343c] focus-within:border-[#f5c518]/50 rounded-[14px] px-4 py-3 flex items-center gap-2.5">
                        <Search className="size-4 text-[#959ca3] shrink-0" />
                        <input
                            type="text"
                            value={imdbInput}
                            onChange={(e) => {
                                setImdbInput(e.target.value);
                                setCheckResult(null);
                            }}
                            placeholder="IMDb ID girin (ör. tt15239678 veya IMDb linki)"
                            className="bg-transparent text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none w-full"
                        />
                    </div>
                    <button
                        type="submit"
                        disabled={checking || !imdbInput.trim()}
                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] font-semibold text-[13px] px-5 py-3 rounded-[14px] flex items-center justify-center gap-2 cursor-pointer disabled:opacity-50 shrink-0"
                    >
                        {checking && <Loader2 className="size-4 animate-spin text-[#f5c518]" />}
                        Sistemde Kontrol Et
                    </button>
                </form>

                {checkResult && !checkResult.can_request && checkResult.media && (
                    <div className="bg-[#ef4444]/10 border border-[#ef4444]/35 rounded-[16px] p-4 flex flex-wrap items-center justify-between gap-4">
                        <div className="flex items-center gap-3 min-w-0">
                            {checkResult.media.poster_url && (
                                <img
                                    src={posterThumbUrl(checkResult.media.poster_url)}
                                    alt={checkResult.media.title}
                                    className="w-[44px] h-[64px] rounded-[8px] object-cover shrink-0"
                                />
                            )}
                            <div className="min-w-0">
                                <p className="text-[13px] font-bold text-[#f87171] flex items-center gap-1.5">
                                    <AlertCircle className="size-4 shrink-0" />
                                    {checkResult.message}
                                </p>
                                <p className="text-[14px] font-semibold text-[#f9f8ff] truncate mt-0.5">
                                    {checkResult.media.title}
                                    {checkResult.media.release_year ? ` (${checkResult.media.release_year})` : ''}
                                </p>
                            </div>
                        </div>
                        {checkResult.media.status !== 'coming_soon' && (
                            <Link
                                to={`/${checkResult.media.type === 'series' ? 'series' : 'movie'}/${checkResult.media.slug}`}
                                className="bg-[#1f2830] hover:bg-[#263038] text-[#f5c518] text-[12px] font-semibold px-4 py-2 rounded-[10px] flex items-center gap-1.5 shrink-0"
                            >
                                İçeriğe Git
                                <ExternalLink className="size-3.5" />
                            </Link>
                        )}
                    </div>
                )}

                {checkResult && checkResult.can_request && (
                    <div
                        className={`border rounded-[16px] p-4 flex flex-wrap items-center justify-between gap-4 ${checkResult.request_kind === 'high_bitrate'
                            ? 'bg-[#f59e0b]/10 border-[#f59e0b]/35'
                            : 'bg-[#22c55e]/10 border-[#22c55e]/35'
                            }`}
                    >
                        <div className="flex items-center gap-3 min-w-0">
                            {checkResult.media?.poster_url ? (
                                <img
                                    src={posterThumbUrl(checkResult.media.poster_url)}
                                    alt={checkResult.media.title}
                                    className="w-[44px] h-[64px] rounded-[8px] object-cover shrink-0"
                                />
                            ) : (
                                <CheckCircle2 className="size-5 text-[#4ade80] shrink-0" />
                            )}
                            <div className="min-w-0">
                                <p
                                    className={`text-[13px] font-semibold ${checkResult.request_kind === 'high_bitrate' ? 'text-[#fbbf24]' : 'text-[#4ade80]'
                                        }`}
                                >
                                    {checkResult.message}
                                </p>
                                <p className="text-[12px] text-[#959ca3] mt-0.5 truncate">
                                    {checkResult.media?.title ? `${checkResult.media.title} • ` : ''}
                                    <span className="font-mono">{checkResult.imdb_id}</span>
                                </p>
                            </div>
                        </div>
                        <div className="flex items-center gap-2 shrink-0 flex-wrap">
                            {checkResult.media && checkResult.media.status !== 'coming_soon' && (
                                <Link
                                    to={`/${checkResult.media.type === 'series' ? 'series' : 'movie'}/${checkResult.media.slug}`}
                                    className="bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[12px] font-semibold px-3.5 py-2.5 rounded-[12px] flex items-center gap-1.5"
                                >
                                    İçeriğe Git
                                    <ExternalLink className="size-3.5" />
                                </Link>
                            )}
                            <button
                                type="button"
                                onClick={handleSubmit}
                                disabled={submitting || (checkResult.costs_quota !== false && quota?.exhausted)}
                                className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer disabled:opacity-50"
                            >
                                {submitting && <Loader2 className="size-4 animate-spin" />}
                                {checkResult.costs_quota === false
                                    ? 'İsteğe Katıl (Kotadan Düşmez)'
                                    : quota?.exhausted
                                        ? 'Limitiniz Doldu'
                                        : checkResult.request_kind === 'high_bitrate'
                                            ? 'Ses İşleme Talebi Gönder'
                                            : 'İçerik Ekleme İsteği Gönder'}
                            </button>
                        </div>
                    </div>
                )}
            </div>

            {/* Section 1: My Requests */}
            <section className="flex flex-col gap-3">
                <div className="flex items-center justify-between gap-3">
                    <h2 className="font-bold text-[17px] text-[#f9f8ff]">İsteklerim</h2>
                    <span className="text-[12px] text-[#959ca3]">{myMeta.total} istek</span>
                </div>

                {myLoading ? (
                    <div className="flex flex-col gap-2.5">
                        {Array.from({ length: 2 }).map((_, i) => (
                            <div key={i} className="h-[74px] rounded-[16px] bg-[#161e24] animate-pulse" />
                        ))}
                    </div>
                ) : myItems.length === 0 ? (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-8 text-center text-[13px] text-[#959ca3]">
                        Henüz ses isteğiniz bulunmuyor.
                    </div>
                ) : (
                    <>
                        <div className="flex flex-col gap-2.5">
                            {myItems.map((item) => (
                                <RequestRow key={item.id} item={item} showJoin={false} />
                            ))}
                        </div>
                        <Pagination page={myPage} totalPages={myMeta.last_page} onPageChange={setMyPage} />
                    </>
                )}
            </section>

            {/* Section 2: Other Users' Requests */}
            <section className="flex flex-col gap-3">
                <div className="flex items-center justify-between gap-3">
                    <h2 className="font-bold text-[17px] text-[#f9f8ff]">Diğer İstekler</h2>
                    <span className="text-[12px] text-[#959ca3]">{otherMeta.total} istek</span>
                </div>

                {otherLoading ? (
                    <div className="flex flex-col gap-2.5">
                        {Array.from({ length: 2 }).map((_, i) => (
                            <div key={i} className="h-[74px] rounded-[16px] bg-[#161e24] animate-pulse" />
                        ))}
                    </div>
                ) : otherItems.length === 0 ? (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[16px] p-8 text-center text-[13px] text-[#959ca3]">
                        Diğer kullanıcılardan başka istek bulunmuyor.
                    </div>
                ) : (
                    <>
                        <div className="flex flex-col gap-2.5">
                            {otherItems.map((item) => (
                                <RequestRow
                                    key={item.id}
                                    item={item}
                                    showJoin
                                    joiningId={joiningId}
                                    onJoin={handleJoin}
                                />
                            ))}
                        </div>
                        <Pagination page={otherPage} totalPages={otherMeta.last_page} onPageChange={setOtherPage} />
                    </>
                )}
            </section>
        </div>
    );
}
