import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import TrackIssueContext, { TRACK_ISSUES } from '../components/TrackIssueContext';
import {
    LifeBuoy,
    Plus,
    Search,
    Send,
    ArrowLeft,
    ShieldCheck,
    X,
    CheckCircle2,
    Lock,
    ChevronRight,
    ChevronLeft,
    BellRing,
    Paperclip,
} from 'lucide-react';
import { api } from '../lib/api';
import { usePolling } from '../lib/usePolling';
import { useApp } from '../context/AppContext';
import AttachmentPreviewModal from '../components/AttachmentPreviewModal';
import {
    ATTACHMENT_ACCEPT,
    MAX_ATTACHMENT_BYTES,
    formatFileSize,
    formatSupportDate,
    getAttachmentPreviewType,
    getStatusMeta,
} from '../lib/supportMeta';

const EMPTY_FORM = {
    title: '',
    description: '',
};

export default function SupportCenterPage() {
    const { user, authLoading, notify } = useApp();
    const { uuid: routeUuid } = useParams();
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();
    const trackId = searchParams.get('track');
    const [requests, setRequests] = useState([]);
    const [loading, setLoading] = useState(true);
    const [statusFilter, setStatusFilter] = useState('active');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });

    const [activeRequest, setActiveRequest] = useState(null);
    const [loadingDetail, setLoadingDetail] = useState(false);
    const [previewAttachment, setPreviewAttachment] = useState(null);

    const [replyBody, setReplyBody] = useState('');
    const [replyFile, setReplyFile] = useState(null);
    const [sendingReply, setSendingReply] = useState(false);
    const [closing, setClosing] = useState(false);

    const [createOpen, setCreateOpen] = useState(false);
    const [trackContext, setTrackContext] = useState(null);
    const [trackLoading, setTrackLoading] = useState(false);
    const [trackIssue, setTrackIssue] = useState('sync');
    const [form, setForm] = useState(EMPTY_FORM);
    const [createFile, setCreateFile] = useState(null);
    const [creating, setCreating] = useState(false);

    const messagesEndRef = useRef(null);
    const replyFileRef = useRef(null);
    const createFileRef = useRef(null);

    useEffect(() => {
        if (!user?.id || !trackId || routeUuid) {
            setTrackContext(null);
            setTrackLoading(false);
            return;
        }

        let active = true;
        setTrackContext(null);
        setTrackLoading(true);
        setTrackIssue('sync');
        setCreateOpen(true);
        api.get('/support/tracks/' + encodeURIComponent(trackId))
            .then((response) => { if (active) setTrackContext(response.data); })
            .catch((error) => { if (active) notify(error.message, 'error'); })
            .finally(() => { if (active) setTrackLoading(false); });

        return () => { active = false; };
    }, [user?.id, trackId, routeUuid, notify]);

    const closeCreate = () => {
        setCreateOpen(false);
        if (trackId) navigate('/support', { replace: true });
    };

    const pickFile = (file, setter, inputRef) => {
        if (!file) return;
        if (file.size > MAX_ATTACHMENT_BYTES) {
            notify('Ek dosya boyutu en fazla 2 MB olabilir.', 'error');
            if (inputRef?.current) inputRef.current.value = '';
            return;
        }
        setter(file);
    };

    const loadList = useCallback(async ({ silent = false } = {}) => {
        if (!user) {
            setLoading(false);
            return;
        }
        if (!silent) setLoading(true);
        try {
            const params = new URLSearchParams({ status: statusFilter, page: String(page) });
            if (search.trim()) params.set('search', search.trim());
            const res = await api.get(`/support?${params.toString()}`);
            setRequests(res.data || []);
            if (res.meta) setMeta(res.meta);
        } catch (err) {
            if (!silent) notify(err.message || 'Talepler yüklenemedi.', 'error');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [user, statusFilter, search, page, notify]);

    useEffect(() => {
        setPage(1);
    }, [statusFilter, search]);

    useEffect(() => {
        if (authLoading || routeUuid) return;
        const timer = setTimeout(loadList, search.trim() ? 250 : 0);
        return () => clearTimeout(timer);
    }, [authLoading, routeUuid, loadList, search]);

    useEffect(() => {
        if (authLoading || !user) return;
        if (!routeUuid) {
            setActiveRequest(null);
            return;
        }
        let active = true;
        setLoadingDetail(true);
        api.get(`/support/${routeUuid}`)
            .then((res) => {
                if (!active) return;
                setActiveRequest(res.data || null);
                setRequests((prev) => prev.map((r) => (r.uuid === routeUuid ? { ...r, unread_count: 0 } : r)));
            })
            .catch((err) => {
                if (!active) return;
                notify(err.message || 'Talep açılamadı.', 'error');
                navigate('/support', { replace: true });
            })
            .finally(() => {
                if (active) setLoadingDetail(false);
            });
        return () => {
            active = false;
        };
    }, [authLoading, user, routeUuid, notify, navigate]);

    const refreshActiveRequest = useCallback(async () => {
        if (!user || !routeUuid) return;
        try {
            const res = await api.get(`/support/${routeUuid}`);
            const next = res.data || null;
            setActiveRequest((prev) => {
                if (!prev || !next || prev.uuid !== next.uuid) return next;
                const prevMsgs = prev.public_messages || [];
                const nextMsgs = next.public_messages || [];
                const sameMessages =
                    prevMsgs.length === nextMsgs.length &&
                    prevMsgs[prevMsgs.length - 1]?.id === nextMsgs[nextMsgs.length - 1]?.id;
                if (sameMessages && prev.status === next.status && prev.closed_at === next.closed_at) {
                    return prev;
                }
                return next;
            });
            setRequests((prev) => prev.map((r) => (r.uuid === routeUuid ? { ...r, unread_count: 0 } : r)));
        } catch {
            // Keep polling quiet on transient network errors
        }
    }, [user, routeUuid]);

    usePolling(refreshActiveRequest, 3000, Boolean(!authLoading && user && routeUuid));
    usePolling(() => loadList({ silent: true }), 10000, Boolean(!authLoading && user && !routeUuid));

    useEffect(() => {
        messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [activeRequest?.public_messages?.length]);

    const openRequest = (uuid) => {
        navigate(`/support/${uuid}`);
    };

    const backToList = () => {
        setReplyBody('');
        setReplyFile(null);
        navigate('/support');
    };

    const handleCreate = async (e) => {
        e.preventDefault();
        if (form.title.trim().length < 3 || form.description.trim().length < 5) {
            notify('Lütfen konu ve mesajınızı eksiksiz yazın.', 'error');
            return;
        }
        setCreating(true);
        try {
            const fd = new FormData();
            fd.append('title', form.title.trim());
            fd.append('description', form.description.trim());
            if (trackId) {
                if (!trackContext) return;
                fd.append('audio_track_id', trackId);
                fd.append('audio_issue', trackIssue);
            }
            if (createFile) fd.append('attachment', createFile);
            const res = await api.upload('/support', fd);
            notify(res.message || 'Destek talebiniz oluşturuldu.');
            setForm(EMPTY_FORM);
            setCreateFile(null);
            setCreateOpen(false);
            navigate(`/support/${res.data.uuid}`);
        } catch (err) {
            notify(err.message || 'Talep oluşturulamadı.', 'error');
        } finally {
            setCreating(false);
        }
    };

    const handleReply = async (e) => {
        e.preventDefault();
        if (!activeRequest || (!replyBody.trim() && !replyFile)) return;
        setSendingReply(true);
        try {
            const fd = new FormData();
            if (replyBody.trim()) fd.append('body', replyBody.trim());
            if (replyFile) fd.append('attachment', replyFile);
            const res = await api.upload(`/support/${activeRequest.uuid}/reply`, fd);
            setReplyBody('');
            setReplyFile(null);
            if (replyFileRef.current) replyFileRef.current.value = '';
            setActiveRequest((prev) =>
                prev
                    ? {
                        ...prev,
                        status: res.request?.status || prev.status,
                        last_reply_at: res.request?.last_reply_at || prev.last_reply_at,
                        public_messages: [...(prev.public_messages || []), res.data],
                    }
                    : prev
            );
        } catch (err) {
            notify(err.message || 'Mesaj gönderilemedi.', 'error');
            if (err?.status === 404) {
                setActiveRequest(null);
                loadRequests(true);
                navigate('/support', { replace: true });
            }
        } finally {
            setSendingReply(false);
        }
    };

    const handleClose = async () => {
        if (!activeRequest || closing) return;
        setClosing(true);
        try {
            const res = await api.post(`/support/${activeRequest.uuid}/close`);
            setActiveRequest((prev) => (prev ? { ...prev, status: 'rejected', closed_at: res.data?.closed_at } : prev));
            notify(res.message || 'Talep kapatıldı.');
        } catch (err) {
            notify(err.message || 'Talep kapatılamadı.', 'error');
            if (err?.status === 404) {
                setActiveRequest(null);
                loadRequests(true);
                navigate('/support', { replace: true });
            }
        } finally {
            setClosing(false);
        }
    };

    if (!authLoading && !user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-10 text-center flex flex-col items-center gap-4 max-w-lg mx-auto mt-8">
                <div className="size-12 rounded-[14px] bg-[#f5c518]/15 flex items-center justify-center">
                    <LifeBuoy className="size-6 text-[#f5c518]" />
                </div>
                <h1 className="font-bold text-[22px] text-[#f9f8ff]">Destek Merkezi</h1>
                <p className="text-[13px] text-[#959ca3]">
                    Destek taleplerinizi görüntülemek ve mesajlaşmak için lütfen giriş yapın.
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

    // Conversation View
    if (activeRequest) {
        const st = getStatusMeta(activeRequest.status);
        const messages = activeRequest.public_messages || [];

        return (
            <div className="flex flex-col gap-4 w-full">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <button
                        type="button"
                        onClick={backToList}
                        className="flex items-center gap-2 text-[13px] font-semibold text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer transition-colors"
                    >
                        <ArrowLeft className="size-4" />
                        Taleplere Dön
                    </button>

                    {activeRequest.status !== 'rejected' && (
                        <button
                            type="button"
                            onClick={handleClose}
                            disabled={closing}
                            className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold px-3.5 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                        >
                            <CheckCircle2 className="size-3.5 text-[#4ade80]" />
                            {closing ? 'Kapatılıyor...' : 'Talebi Kapat'}
                        </button>
                    )}
                </div>

                <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] flex flex-col overflow-hidden">
                    <div className="px-6 py-4 border-b border-[#2a343c] flex flex-wrap items-center justify-between gap-3">
                        <div className="min-w-0">
                            <div className="flex items-center gap-2">
                                <span className="text-[11px] font-mono text-[#f5c518] bg-[#f5c518]/10 px-2 py-0.5 rounded-[6px]">
                                    {activeRequest.request_no}
                                </span>
                                <span className={`text-[11px] font-bold px-2.5 py-0.5 rounded-full ${st.cls}`}>
                                    {st.label}
                                </span>
                            </div>
                            <h1 className="font-bold text-[20px] sm:text-[26px] text-[#f9f8ff] mt-2 break-words">
                                {activeRequest.title}
                            </h1>
                        </div>
                    </div>

                    <div className="p-6 flex flex-col gap-4 max-h-[540px] min-h-[300px] overflow-y-auto">
                        <TrackIssueContext context={activeRequest.audio_track_context} />
                        {messages.map((msg) => {
                            const staff = msg.is_staff;
                            return (
                                <div
                                    key={msg.id}
                                    className={`flex flex-col max-w-[85%] ${staff ? 'self-start' : 'self-end items-end'}`}
                                >
                                    <div className="flex items-center gap-1.5 mb-1 text-[11px] text-[#959ca3]">
                                        {staff && <ShieldCheck className="size-3.5 text-[#f5c518]" />}
                                        <span className={staff ? 'text-[#f5c518] font-semibold' : 'font-medium text-[#d5dbe0]'}>
                                            {staff ? 'Destek Ekibi' : 'Siz'}
                                        </span>
                                        <span>•</span>
                                        <span>{formatSupportDate(msg.created_at)}</span>
                                    </div>
                                    <div
                                        className={`px-4 py-3 rounded-[16px] text-[14px] leading-relaxed whitespace-pre-wrap break-words ${staff
                                                ? 'bg-[#1a2329] border border-[#f5c518]/35 text-[#f9f8ff]'
                                                : 'bg-[#263038] border border-[#2a343c] text-[#f9f8ff]'
                                            }`}
                                    >
                                        {msg.body && <div>{msg.body}</div>}
                                        {msg.attachment_path && (
                                            getAttachmentPreviewType(msg) ? (
                                                <button
                                                    type="button"
                                                    onClick={() => setPreviewAttachment(msg)}
                                                    className={`${msg.body ? 'mt-2' : ''} inline-flex items-center gap-1.5 bg-[#0e1518]/60 hover:bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] text-[#f5c518] font-medium cursor-pointer`}
                                                >
                                                    <Paperclip className="size-3.5 shrink-0" />
                                                    <span className="truncate max-w-[240px]">{msg.attachment_name || 'Ek Dosya'}</span>
                                                    {msg.attachment_size ? (
                                                        <span className="text-[#959ca3] text-[11px]">
                                                            ({formatFileSize(msg.attachment_size)})
                                                        </span>
                                                    ) : null}
                                                </button>
                                            ) : (
                                                <a
                                                    href={`/api/support/messages/${msg.id}/attachment`}
                                                    download={msg.attachment_name || undefined}
                                                    className={`${msg.body ? 'mt-2' : ''} inline-flex items-center gap-1.5 bg-[#0e1518]/60 hover:bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] text-[#f5c518] font-medium`}
                                                >
                                                    <Paperclip className="size-3.5 shrink-0" />
                                                    <span className="truncate max-w-[240px]">{msg.attachment_name || 'Ek Dosya'}</span>
                                                    {msg.attachment_size ? (
                                                        <span className="text-[#959ca3] text-[11px]">
                                                            ({formatFileSize(msg.attachment_size)})
                                                        </span>
                                                    ) : null}
                                                </a>
                                            )
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                        <div ref={messagesEndRef} />
                    </div>

                    <div className="p-4 border-t border-[#2a343c] bg-[#12191e]">
                        {activeRequest.status === 'rejected' ? (
                            <div className="flex items-center justify-center gap-2 py-2 text-[13px] text-[#959ca3]">
                                <Lock className="size-4" />
                                Bu talep kapatıldığı için yeni mesaj gönderilemez.
                            </div>
                        ) : (
                            <form onSubmit={handleReply} className="flex flex-col gap-2">
                                {replyFile && (
                                    <div className="flex items-center gap-2 bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] text-[#f9f8ff] w-fit max-w-full">
                                        <Paperclip className="size-3.5 text-[#f5c518] shrink-0" />
                                        <span className="truncate">{replyFile.name}</span>
                                        <span className="text-[#959ca3] shrink-0">({formatFileSize(replyFile.size)})</span>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setReplyFile(null);
                                                if (replyFileRef.current) replyFileRef.current.value = '';
                                            }}
                                            className="text-[#959ca3] hover:text-[#f87171] cursor-pointer"
                                        >
                                            <X className="size-3.5" />
                                        </button>
                                    </div>
                                )}
                                <div className="flex gap-2.5 items-end">
                                    <input
                                        ref={replyFileRef}
                                        type="file"
                                        accept={ATTACHMENT_ACCEPT}
                                        className="hidden"
                                        onChange={(e) => pickFile(e.target.files?.[0], setReplyFile, replyFileRef)}
                                    />
                                    <button
                                        type="button"
                                        title="Dosya ekle (maks. 2 MB)"
                                        onClick={() => replyFileRef.current?.click()}
                                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] p-3 rounded-[14px] cursor-pointer shrink-0"
                                    >
                                        <Paperclip className="size-4 text-[#f5c518]" />
                                    </button>
                                    <textarea
                                        rows={2}
                                        value={replyBody}
                                        onChange={(e) => setReplyBody(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter' && !e.shiftKey) {
                                                e.preventDefault();
                                                handleReply(e);
                                            }
                                        }}
                                        placeholder="Mesajınızı yazın... (Göndermek için Enter)"
                                        className="flex-1 bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/50 rounded-[14px] px-4 py-2.5 text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none resize-none"
                                    />
                                    <button
                                        type="submit"
                                        disabled={sendingReply || (!replyBody.trim() && !replyFile)}
                                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-3 rounded-[14px] flex items-center gap-2 cursor-pointer disabled:opacity-50 shrink-0"
                                    >
                                        <Send className="size-4" />
                                        Gönder
                                    </button>
                                </div>
                            </form>
                        )}
                    </div>
                </div>

                {previewAttachment && (
                    <AttachmentPreviewModal
                        message={previewAttachment}
                        onClose={() => setPreviewAttachment(null)}
                    />
                )}
            </div>
        );
    }

    // List View (no messages shown before opening!)
    return (
        <div className="flex flex-col gap-[20px] w-full">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] flex items-center gap-2.5">
                        Destek Merkezi
                    </h1>
                    <p className="text-[13px] text-[#959ca3] mt-0.5">
                        Taleplerinizi oluşturun ve destek ekibimizle doğrudan mesajlaşın.
                    </p>
                </div>
                <button
                    onClick={() => setCreateOpen(true)}
                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-4 py-2.5 rounded-[12px] flex items-center gap-2 cursor-pointer"
                >
                    <Plus className="size-4" />
                    Yeni Talep
                </button>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-2">
                    {[
                        { value: 'active', label: 'Aktif' },
                        { value: 'rejected', label: 'Kapatılanlar' },
                    ].map((tab) => (
                        <button
                            key={tab.value}
                            onClick={() => setStatusFilter(tab.value)}
                            className={`px-4 py-2 rounded-[14px] text-[13px] cursor-pointer transition-colors ${statusFilter === tab.value
                                    ? 'bg-[#f9f8ff] text-[#0e1518] font-semibold'
                                    : 'bg-[#1f2830] text-[#f9f8ff] hover:bg-[#263038]'
                                }`}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
                <div className="bg-[#1f2830] border border-transparent focus-within:border-[#f5c518]/40 rounded-[12px] px-3 py-2 flex items-center gap-2 w-full sm:w-64">
                    <Search className="size-4 text-[#959ca3] shrink-0" />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Talep no veya konu ara..."
                        className="bg-transparent text-[13px] text-[#f9f8ff] placeholder-[#959ca3] outline-none w-full"
                    />
                </div>
            </div>

            {loading || loadingDetail ? (
                <div className="flex flex-col gap-2.5">
                    {Array.from({ length: 3 }).map((_, i) => (
                        <div key={i} className="h-[72px] rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : requests.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center">
                    <p className="text-[15px] font-semibold text-[#f9f8ff]">
                        {statusFilter === 'rejected' ? 'Kapatılmış talep bulunmuyor.' : 'Aktif destek talebiniz yok.'}
                    </p>
                    {statusFilter !== 'rejected' && (
                        <button
                            onClick={() => setCreateOpen(true)}
                            className="mt-4 bg-[#f5c518] text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer"
                        >
                            İlk Talebinizi Oluşturun
                        </button>
                    )}
                </div>
            ) : (
                <div className="flex flex-col gap-2.5">
                    {requests.map((req) => {
                        const st = getStatusMeta(req.status);
                        const unread = Number(req.unread_count || 0);
                        return (
                            <button
                                key={req.id}
                                type="button"
                                onClick={() => openRequest(req.uuid)}
                                className={`text-left w-full px-5 py-4 rounded-[16px] border flex items-center justify-between gap-4 cursor-pointer transition-colors ${unread > 0
                                        ? 'bg-[#1a2329] border-[#f5c518]/60 hover:border-[#f5c518]'
                                        : 'bg-[#161e24] border-[#2a343c] hover:border-[#3c4a55]'
                                    }`}
                            >
                                <div className="min-w-0 flex-1 flex flex-col gap-1">
                                    <div className="flex items-center gap-2 flex-wrap">
                                        <span className="text-[11px] font-mono text-[#959ca3]">
                                            {req.request_no || `DM-${String(req.id).padStart(5, '0')}`}
                                        </span>
                                        <span className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${st.cls}`}>
                                            {st.label}
                                        </span>
                                        {unread > 0 && (
                                            <span className="bg-[#f5c518] text-[#0e1518] text-[10px] font-bold px-2 py-0.5 rounded-full flex items-center gap-1">
                                                <BellRing className="size-3" />
                                                {unread} yeni mesaj
                                            </span>
                                        )}
                                    </div>
                                    <p className="font-semibold text-[15px] text-[#f9f8ff] truncate">{req.title}</p>
                                </div>
                                <div className="flex items-center gap-3 shrink-0">
                                    <span className="hidden sm:inline text-[12px] text-[#959ca3]">
                                        {formatSupportDate(req.last_reply_at || req.created_at)}
                                    </span>
                                    <ChevronRight className="size-4 text-[#959ca3]" />
                                </div>
                            </button>
                        );
                    })}

                    {meta.last_page > 1 && (
                        <div className="flex items-center justify-center gap-2 pt-3 flex-wrap">
                            <button
                                type="button"
                                onClick={() => setPage((p) => Math.max(1, p - 1))}
                                disabled={page <= 1}
                                className="flex items-center gap-1 bg-[#1f2830] hover:bg-[#263038] disabled:opacity-40 disabled:pointer-events-none text-[#f9f8ff] text-[13px] font-medium px-3.5 py-2 rounded-[12px] cursor-pointer transition-colors"
                            >
                                <ChevronLeft className="size-4" />
                                Önceki
                            </button>
                            <span className="text-[13px] text-[#959ca3] px-2">
                                {meta.current_page} / {meta.last_page}
                            </span>
                            <button
                                type="button"
                                onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
                                disabled={page >= meta.last_page}
                                className="flex items-center gap-1 bg-[#1f2830] hover:bg-[#263038] disabled:opacity-40 disabled:pointer-events-none text-[#f9f8ff] text-[13px] font-medium px-3.5 py-2 rounded-[12px] cursor-pointer transition-colors"
                            >
                                Sonraki
                                <ChevronRight className="size-4" />
                            </button>
                        </div>
                    )}
                </div>
            )}

            {/* Create Request Modal */}
            {createOpen && (
                <div className="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] w-full max-w-lg p-6 flex flex-col gap-4">
                        <div className="flex items-center justify-between">
                            <h2 className="font-bold text-[18px] text-[#f9f8ff]">Yeni Destek Talebi</h2>
                            <button
                                onClick={closeCreate}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <form onSubmit={handleCreate} className="flex flex-col gap-3.5">
                            {trackLoading && <p className="text-[13px] text-[#959ca3]">Ses parçası yükleniyor…</p>}
                            {trackId && !trackLoading && !trackContext && <p role="alert" className="text-[13px] text-red-300">Ses parçası bulunamadı.</p>}
                            {trackContext && (
                                <>
                                    <TrackIssueContext context={trackContext} />
                                    <label className="flex flex-col gap-1 text-[12px] text-[#959ca3]">
                                        Sorun türü
                                        <select value={trackIssue} onChange={(event) => setTrackIssue(event.target.value)}
                                            className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff]">
                                            {Object.entries(TRACK_ISSUES).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                                        </select>
                                    </label>
                                </>
                            )}
                            <div>
                                <label className="text-[12px] text-[#959ca3] font-medium block mb-1">Konu</label>
                                <input
                                    type="text"
                                    required
                                    value={form.title}
                                    onChange={(e) => setForm((f) => ({ ...f, title: e.target.value }))}
                                    placeholder="Kısaca konuyu yazın..."
                                    className="w-full bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/50 rounded-[12px] px-3.5 py-2.5 text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none"
                                />
                            </div>
                            <div>
                                <label className="text-[12px] text-[#959ca3] font-medium block mb-1">Mesajınız</label>
                                <textarea
                                    rows={4}
                                    required
                                    value={form.description}
                                    onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                                    placeholder="Detayları yazın..."
                                    className="w-full bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518]/50 rounded-[12px] px-3.5 py-2.5 text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none resize-y"
                                />
                            </div>
                            <div>
                                <label className="text-[12px] text-[#959ca3] font-medium block mb-1">
                                    Ek Dosya (İsteğe bağlı, maks. 2 MB)
                                </label>
                                <input
                                    ref={createFileRef}
                                    type="file"
                                    accept={ATTACHMENT_ACCEPT}
                                    className="hidden"
                                    onChange={(e) => pickFile(e.target.files?.[0], setCreateFile, createFileRef)}
                                />
                                <div className="flex items-center gap-2 flex-wrap">
                                    <button
                                        type="button"
                                        onClick={() => createFileRef.current?.click()}
                                        className="bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f9f8ff] text-[12px] font-medium px-3.5 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer"
                                    >
                                        <Paperclip className="size-3.5 text-[#f5c518]" />
                                        Dosya Seç
                                    </button>
                                    {createFile && (
                                        <div className="flex items-center gap-1.5 bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff]">
                                            <span className="truncate max-w-[220px]">{createFile.name}</span>
                                            <span className="text-[#959ca3]">({formatFileSize(createFile.size)})</span>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setCreateFile(null);
                                                    if (createFileRef.current) createFileRef.current.value = '';
                                                }}
                                                className="text-[#959ca3] hover:text-[#f87171] cursor-pointer"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            </div>
                            <div className="flex justify-end gap-2 pt-1">
                                <button
                                    type="button"
                                    onClick={closeCreate}
                                    className="bg-[#1f2830] text-[#f9f8ff] text-[13px] font-medium px-4 py-2.5 rounded-[12px] cursor-pointer"
                                >
                                    Vazgeç
                                </button>
                                <button
                                    type="submit"
                                    disabled={creating || Boolean(trackId && !trackContext)}
                                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[12px] cursor-pointer disabled:opacity-60"
                                >
                                    {creating ? 'Gönderiliyor...' : 'Talep Oluştur'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
