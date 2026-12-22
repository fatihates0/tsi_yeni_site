import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import {
    Search,
    Send,
    ShieldCheck,
    Lock,
    ArrowLeft,
    Trash2,
    ChevronRight,
    ChevronLeft,
    BellRing,
    Paperclip,
    X,
    Crown,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import TrackIssueContext from '../../components/TrackIssueContext';
import UserVipModal from '../../components/UserVipModal';
import { usePolling } from '../../lib/usePolling';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import AttachmentPreviewModal from '../../components/AttachmentPreviewModal';
import {
    ATTACHMENT_ACCEPT,
    MAX_ATTACHMENT_BYTES,
    SUPPORT_STATUSES,
    formatFileSize,
    formatSupportDate,
    getAttachmentPreviewType,
    getStatusMeta,
} from '../../lib/supportMeta';

const extractVipRequestContext = (req) => {
    if (!req) return null;
    if (req.vip_request_context && typeof req.vip_request_context === 'object') {
        return req.vip_request_context;
    }
    const title = req.title || '';
    if (!title.startsWith('VIP Üyelik Talebi:')) {
        return null;
    }
    const body = req.description || req.messages?.[0]?.body || '';
    const planMatch = body.match(/Paket:\s*(.+)/i);
    const titlePlanMatch = title.match(/VIP Üyelik Talebi:\s*([^(]+)/i);
    const planName = (planMatch?.[1] || titlePlanMatch?.[1] || '').trim();
    if (!planName) return null;

    const cycleMatch = body.match(/Dönem:\s*(.+)/i);
    const cycleText = (cycleMatch?.[1] || '').trim().toLowerCase();
    let billingCycle = null;
    if (cycleText.includes('lifetime') || cycleText.includes('süresiz')) {
        billingCycle = 'lifetime';
    } else {
        const numMatch = cycleText.match(/(\d+)/);
        if (numMatch && ['1', '3', '6', '12'].includes(numMatch[1])) {
            billingCycle = numMatch[1];
        }
    }

    const instMatch = body.match(/Ödeme Şekli:\s*Taksitli\s*\(Aylık\s*₺([\d.]+)\s*×\s*(\d+)\s*Taksit/i);
    return {
        plan_id: null,
        plan_name: planName,
        billing_cycle: billingCycle,
        payment_type: instMatch ? 'installment' : 'cash',
        monthly_amount: instMatch ? Number(instMatch[1]) : null,
        installment_count: instMatch ? Number(instMatch[2]) : null,
    };
};

export default function AdminRequestsPage() {
    const { notify } = useApp();
    const { hasPermission, hasAnyPermission } = usePermission();
    const canManageVip = hasAnyPermission(['vip.users.assign', 'vip.users.overrides', 'vip.installments.manage']);
    const { uuid: routeUuid } = useParams();
    const navigate = useNavigate();
    const [requests, setRequests] = useState([]);
    const [counts, setCounts] = useState({ active: 0, pending: 0, in_progress: 0, resolved: 0, rejected: 0, unread: 0 });
    const [loading, setLoading] = useState(true);

    const [statusFilter, setStatusFilter] = useState('active');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });

    const [activeRequest, setActiveRequest] = useState(null);
    const [loadingDetail, setLoadingDetail] = useState(false);
    const [previewAttachment, setPreviewAttachment] = useState(null);
    const [vipModalState, setVipModalState] = useState(null);

    const [replyBody, setReplyBody] = useState('');
    const [replyFile, setReplyFile] = useState(null);
    const [isInternal, setIsInternal] = useState(false);
    const [sending, setSending] = useState(false);
    const [deletingUuid, setDeletingUuid] = useState(null);

    const messagesEndRef = useRef(null);
    const replyFileRef = useRef(null);

    const loadList = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const params = new URLSearchParams({ status: statusFilter, page: String(page) });
            if (search.trim()) params.set('search', search.trim());
            const res = await api.get(`/admin/requests?${params.toString()}`);
            setRequests(res.data || []);
            if (res.counts) setCounts(res.counts);
            if (res.meta) setMeta(res.meta);
        } catch (err) {
            if (!silent) notify(err.message || 'Talepler yüklenemedi.', 'error');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [statusFilter, search, page, notify]);

    useEffect(() => {
        setPage(1);
    }, [statusFilter, search]);

    useEffect(() => {
        if (routeUuid) return;
        const timer = setTimeout(loadList, search.trim() ? 250 : 0);
        return () => clearTimeout(timer);
    }, [routeUuid, loadList, search]);

    useEffect(() => {
        if (!routeUuid) {
            setActiveRequest(null);
            return;
        }
        let active = true;
        setLoadingDetail(true);
        api.get(`/admin/requests/${routeUuid}`)
            .then((res) => {
                if (!active) return;
                setActiveRequest(res.data || null);
                setRequests((prev) => prev.map((r) => (r.uuid === routeUuid ? { ...r, unread_count: 0 } : r)));
            })
            .catch((err) => {
                if (!active) return;
                notify(err.message || 'Talep açılamadı.', 'error');
                navigate('/admin/support', { replace: true });
            })
            .finally(() => {
                if (active) setLoadingDetail(false);
            });
        return () => {
            active = false;
        };
    }, [routeUuid, notify, navigate]);

    const refreshActiveRequest = useCallback(async () => {
        if (!routeUuid) return;
        try {
            const res = await api.get(`/admin/requests/${routeUuid}`);
            const next = res.data || null;
            setActiveRequest((prev) => {
                if (!prev || !next || prev.uuid !== next.uuid) return next;
                const prevMsgs = prev.messages || [];
                const nextMsgs = next.messages || [];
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
    }, [routeUuid]);

    usePolling(refreshActiveRequest, 3000, Boolean(routeUuid));
    usePolling(() => loadList({ silent: true }), 10000, !routeUuid);

    useEffect(() => {
        messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [activeRequest?.messages?.length]);

    const openRequest = (uuid) => {
        navigate(`/admin/support/${uuid}`);
    };

    const backToList = () => {
        setReplyBody('');
        setReplyFile(null);
        setIsInternal(false);
        navigate('/admin/support');
    };

    const updateStatus = async (uuid, status) => {
        try {
            const res = await api.put(`/admin/requests/${uuid}`, { status });
            setActiveRequest((prev) => (prev && prev.uuid === uuid ? { ...prev, status: res.data.status } : prev));
            setRequests((prev) => prev.map((r) => (r.uuid === uuid ? { ...r, status: res.data.status } : r)));
            notify(res.message || 'Durum güncellendi.');
        } catch (err) {
            notify(err.message || 'Güncellenemedi.', 'error');
        }
    };

    const handleDelete = async (e, uuid, requestNo) => {
        e?.stopPropagation();
        if (!window.confirm(`${requestNo || 'Bu talep'} ve tüm mesajları kalıcı olarak silinsin mi?`)) return;
        setDeletingUuid(uuid);
        try {
            const res = await api.delete(`/admin/requests/${uuid}`);
            notify(res.message || 'Talep silindi.');
            if (activeRequest?.uuid === uuid) {
                navigate('/admin/support');
                return;
            }
            setRequests((prev) => prev.filter((r) => r.uuid !== uuid));
            loadList();
        } catch (err) {
            notify(err.message || 'Silinemedi.', 'error');
        } finally {
            setDeletingUuid(null);
        }
    };

    const handleReply = async (e) => {
        e.preventDefault();
        if (!activeRequest || (!replyBody.trim() && !replyFile)) return;
        setSending(true);
        try {
            const fd = new FormData();
            if (replyBody.trim()) fd.append('body', replyBody.trim());
            fd.append('is_internal', isInternal ? '1' : '0');
            if (replyFile) fd.append('attachment', replyFile);
            const res = await api.upload(`/admin/requests/${activeRequest.uuid}/reply`, fd);
            setReplyBody('');
            setReplyFile(null);
            if (replyFileRef.current) replyFileRef.current.value = '';
            setIsInternal(false);
            setActiveRequest((prev) =>
                prev
                    ? {
                          ...prev,
                          status: res.request?.status || prev.status,
                          messages: [...(prev.messages || []), res.data],
                      }
                    : prev
            );
        } catch (err) {
            notify(err.message || 'Gönderilemedi.', 'error');
        } finally {
            setSending(false);
        }
    };

    // Conversation View
    if (activeRequest) {
        const vipRequestContext = extractVipRequestContext(activeRequest);
        return (
            <AdminLayout title="Destek Merkezi" subtitle={activeRequest.request_no}>
                <div className="flex flex-col gap-4 w-full">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <button
                            type="button"
                            onClick={backToList}
                            className="flex items-center gap-2 text-[13px] font-semibold text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                        >
                            <ArrowLeft className="size-4" />
                            Taleplere Dön
                        </button>

                        <div className="flex items-center gap-2 flex-wrap">
                            {canManageVip && activeRequest.user && vipRequestContext && (
                                <button
                                    type="button"
                                    onClick={() => setVipModalState({ user: activeRequest.user, preset: vipRequestContext })}
                                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] text-[12px] font-bold px-3.5 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer"
                                >
                                    <Crown className="size-3.5" />
                                    VIP Paketi Ata
                                </button>
                            )}
                            <select
                                value={activeRequest.status}
                                disabled={!hasPermission('support.edit')}
                                onChange={(e) => updateStatus(activeRequest.uuid, e.target.value)}
                                className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] font-semibold text-[#f5c518] outline-none cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed"
                            >
                                {SUPPORT_STATUSES.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </select>
                            {hasPermission('support.delete') && (
                                <button
                                    type="button"
                                    onClick={(e) => handleDelete(e, activeRequest.uuid, activeRequest.request_no)}
                                    disabled={deletingUuid === activeRequest.uuid}
                                    className="bg-[#ef4444]/15 hover:bg-[#ef4444]/25 border border-[#ef4444]/30 text-[#f87171] text-[12px] font-semibold px-3 py-2 rounded-[10px] flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                                >
                                    <Trash2 className="size-3.5" />
                                    Talebi Sil
                                </button>
                            )}
                        </div>
                    </div>

                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] flex flex-col overflow-hidden">
                        <div className="px-6 py-4 border-b border-[#2a343c]">
                            <div className="flex items-center gap-2 flex-wrap text-[12px] text-[#959ca3]">
                                <span className="font-mono text-[#f5c518] bg-[#f5c518]/10 px-2 py-0.5 rounded-[6px] text-[11px]">
                                    {activeRequest.request_no}
                                </span>
                                <span>•</span>
                                <span className="text-[#f9f8ff] font-medium">{activeRequest.user?.name || 'Üye'}</span>
                                {activeRequest.user?.email && <span>({activeRequest.user.email})</span>}
                            </div>
                            <h2 className="font-bold text-[19px] text-[#f9f8ff] mt-2 break-words">
                                {activeRequest.title}
                            </h2>
                        </div>

                        <div className="p-6 flex flex-col gap-4 max-h-[540px] min-h-[300px] overflow-y-auto">
                            <TrackIssueContext context={activeRequest.audio_track_context} trackId={activeRequest.audio_track_id} />
                            {(activeRequest.messages || []).map((msg) => {
                                const internal = msg.is_internal;
                                const staff = msg.is_staff;
                                return (
                                    <div
                                        key={msg.id}
                                        className={`flex flex-col ${
                                            internal
                                                ? 'self-stretch'
                                                : staff
                                                ? 'self-end items-end max-w-[85%]'
                                                : 'self-start max-w-[85%]'
                                        }`}
                                    >
                                        <div className="flex items-center gap-1.5 mb-1 text-[11px] text-[#959ca3]">
                                            {internal ? (
                                                <Lock className="size-3 text-[#fbbf24]" />
                                            ) : staff ? (
                                                <ShieldCheck className="size-3.5 text-[#f5c518]" />
                                            ) : null}
                                            <span
                                                className={
                                                    internal
                                                        ? 'text-[#fbbf24] font-semibold'
                                                        : staff
                                                        ? 'text-[#f5c518] font-semibold'
                                                        : 'text-[#d5dbe0] font-medium'
                                                }
                                            >
                                                {internal
                                                    ? `Dahili Not • ${msg.user?.name || 'Yönetici'}`
                                                    : staff
                                                    ? msg.user?.name || 'Destek Ekibi'
                                                    : msg.user?.name || 'Üye'}
                                            </span>
                                            <span>•</span>
                                            <span>{formatSupportDate(msg.created_at)}</span>
                                        </div>
                                        <div
                                            className={`px-4 py-3 rounded-[16px] text-[14px] leading-relaxed whitespace-pre-wrap break-words ${
                                                internal
                                                    ? 'bg-[#f59e0b]/10 border border-[#f59e0b]/35 text-[#fde68a]'
                                                    : staff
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

                        {hasPermission('support.reply') && (
                            <form onSubmit={handleReply} className="p-4 border-t border-[#2a343c] bg-[#12191e] flex flex-col gap-2">
                            <label className="flex items-center gap-2 text-[12px] text-[#959ca3] cursor-pointer w-fit">
                                <input
                                    type="checkbox"
                                    checked={isInternal}
                                    onChange={(e) => setIsInternal(e.target.checked)}
                                    className="accent-[#f5c518] size-3.5"
                                />
                                Dahili not olarak ekle (kullanıcı görmez)
                            </label>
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
                                    onChange={(e) => {
                                        const file = e.target.files?.[0];
                                        if (!file) return;
                                        if (file.size > MAX_ATTACHMENT_BYTES) {
                                            notify('Ek dosya boyutu en fazla 2 MB olabilir.', 'error');
                                            e.target.value = '';
                                            return;
                                        }
                                        setReplyFile(file);
                                    }}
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
                                    placeholder={isInternal ? 'Yöneticilere özel not yazın...' : 'Kullanıcıya mesaj yazın... (Enter ile gönder)'}
                                    className={`flex-1 bg-[#1f2830] border rounded-[14px] px-4 py-2.5 text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none resize-none ${
                                        isInternal
                                            ? 'border-[#f59e0b]/50 focus:border-[#f59e0b]'
                                            : 'border-[#2a343c] focus:border-[#f5c518]/50'
                                    }`}
                                />
                                <button
                                    type="submit"
                                    disabled={sending || (!replyBody.trim() && !replyFile)}
                                    className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-3 rounded-[14px] flex items-center gap-2 cursor-pointer disabled:opacity-50 shrink-0"
                                >
                                    <Send className="size-4" />
                                    {isInternal ? 'Not Ekle' : 'Gönder'}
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

                <UserVipModal
                    user={vipModalState?.user || null}
                    presetVipRequest={vipModalState?.preset || null}
                    onClose={() => setVipModalState(null)}
                />
            </AdminLayout>
        );
    }

    // List View (no messages shown before opening!)
    return (
        <AdminLayout
            title="Destek Merkezi"
            subtitle="Kapatılan talepler varsayılan listede gizlenir; üstteki filtreden görüntüleyebilirsiniz"
        >
            <div className="flex flex-col gap-4 w-full">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-2 flex-wrap">
                        {[
                            { value: 'active', label: `Aktif (${counts.active})` },
                            { value: 'pending', label: `Açık (${counts.pending})` },
                            { value: 'in_progress', label: `İnceleniyor (${counts.in_progress})` },
                            { value: 'resolved', label: `Çözüldü (${counts.resolved})` },
                            { value: 'rejected', label: `Kapatılanlar (${counts.rejected})` },
                        ].map((tab) => (
                            <button
                                key={tab.value}
                                onClick={() => setStatusFilter(tab.value)}
                                className={`px-3.5 py-2 rounded-[12px] text-[12px] font-semibold cursor-pointer transition-colors ${
                                    statusFilter === tab.value
                                        ? 'bg-[#f5c518] text-[#0e1518]'
                                        : 'bg-[#1f2830] text-[#f9f8ff] hover:bg-[#263038]'
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    <div className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3 py-2 flex items-center gap-2 w-full sm:w-64">
                        <Search className="size-4 text-[#959ca3] shrink-0" />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Talep no, konu veya üye ara..."
                            className="bg-transparent text-[13px] text-[#f9f8ff] placeholder-[#959ca3] outline-none w-full"
                        />
                    </div>
                </div>

                {counts.unread > 0 && statusFilter !== 'rejected' && (
                    <div className="bg-[#f5c518]/10 border border-[#f5c518]/40 rounded-[14px] px-4 py-2.5 flex items-center gap-2 text-[13px] font-semibold text-[#f5c518]">
                        <BellRing className="size-4 shrink-0" />
                        <span>{counts.unread} adet okunmamış kullanıcı mesajı var.</span>
                    </div>
                )}

                {loading || loadingDetail ? (
                    <div className="flex flex-col gap-2.5">
                        {Array.from({ length: 4 }).map((_, i) => (
                            <div key={i} className="h-[74px] rounded-[16px] bg-[#161e24] animate-pulse" />
                        ))}
                    </div>
                ) : requests.length === 0 ? (
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[14px] text-[#959ca3]">
                        Bu filtrede destek talebi bulunmuyor.
                    </div>
                ) : (
                    <div className="flex flex-col gap-2.5">
                        {requests.map((req) => {
                            const st = getStatusMeta(req.status);
                            const unread = Number(req.unread_count || 0);
                            return (
                                <div
                                    key={req.id}
                                    onClick={() => openRequest(req.uuid)}
                                    className={`px-5 py-4 rounded-[16px] border flex items-center justify-between gap-4 cursor-pointer transition-colors ${
                                        unread > 0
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
                                            <span className="text-[11px] text-[#959ca3]">
                                                {req.user?.name || 'Üye'}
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
                                    <div className="flex items-center gap-2.5 shrink-0">
                                        <span className="hidden sm:inline text-[12px] text-[#959ca3]">
                                            {formatSupportDate(req.last_reply_at || req.created_at)}
                                        </span>
                                        {hasPermission('support.delete') && (
                                            <button
                                                type="button"
                                                title="Talebi Sil"
                                                onClick={(e) => handleDelete(e, req.uuid, req.request_no)}
                                                disabled={deletingUuid === req.uuid}
                                                className="p-2 rounded-[10px] text-[#959ca3] hover:text-[#f87171] hover:bg-[#ef4444]/10 cursor-pointer transition-colors disabled:opacity-40"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        )}
                                        <ChevronRight className="size-4 text-[#959ca3]" />
                                    </div>
                                </div>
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
            </div>
        </AdminLayout>
    );
}
