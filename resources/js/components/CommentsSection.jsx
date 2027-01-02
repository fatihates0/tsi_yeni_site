import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { CornerDownRight, MessageSquare, Pencil, Pin, Send, Trash2 } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { usePermission } from '../hooks/usePermission';
import { api } from '../lib/api';
import { AdminRichEditor, renderCommentBody, stripFormatTags } from '../lib/commentFormat';
import Pagination from '../components/Pagination';

function formatCommentDate(iso) {
    if (!iso) return '';
    try {
        return new Date(iso).toLocaleString('tr-TR', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return '';
    }
}

// Group unlimited nested replies under their root comment so threads stay readable at any depth.
function buildCommentThreads(list) {
    const byId = new Map(list.map((c) => [c.id, c]));
    const byParent = new Map();
    const roots = [];

    for (const c of list) {
        if (c.parent_id && byId.has(c.parent_id)) {
            if (!byParent.has(c.parent_id)) byParent.set(c.parent_id, []);
            byParent.get(c.parent_id).push(c);
        } else {
            roots.push(c);
        }
    }

    const collectThreadReplies = (rootId) => {
        const result = [];
        const stack = [...(byParent.get(rootId) || [])];
        while (stack.length > 0) {
            const current = stack.shift();
            const parent = current.parent_id ? byId.get(current.parent_id) : null;
            result.push({
                comment: current,
                parentId: parent?.id || null,
                replyToName: parent?.user?.name || null,
                replyToBody: parent?.body || null,
            });
            const children = byParent.get(current.id);
            if (children && children.length > 0) {
                stack.push(...children);
            }
        }
        // Keep thread replies in chronological order (oldest first) for natural reading flow.
        result.sort((a, b) => new Date(a.comment.created_at) - new Date(b.comment.created_at));
        return result;
    };

    roots.sort((a, b) => {
        const pinDiff = Number(Boolean(b.is_pinned)) - Number(Boolean(a.is_pinned));
        if (pinDiff !== 0) return pinDiff;
        return new Date(b.created_at) - new Date(a.created_at);
    });

    return roots.map((root) => ({
        root,
        replies: collectThreadReplies(root.id),
    }));
}

function collectDescendantIds(list, rootId) {
    const remove = new Set([rootId]);
    let changed = true;
    while (changed) {
        changed = false;
        for (const c of list) {
            if (c.parent_id && remove.has(c.parent_id) && !remove.has(c.id)) {
                remove.add(c.id);
                changed = true;
            }
        }
    }
    return remove;
}

const COMMENT_DELETE_WINDOW_MS = 10 * 60 * 1000;
const COMMENT_EDIT_WINDOW_MS = 15 * 60 * 1000;

function CommentCard({
    comment,
    isRoot,
    parentId,
    replyToName,
    replyToBody,
    isHighlighted,
    onJumpToComment,
    user,
    replyingToId,
    setReplyingToId,
    replyBody,
    setReplyBody,
    replySubmitting,
    onSubmitReply,
    pinningId,
    onTogglePin,
    editingId,
    setEditingId,
    editBody,
    setEditBody,
    editSubmitting,
    onSubmitEdit,
    deletingId,
    onDelete,
}) {
    const { isAdmin, hasPermission } = usePermission();
    const author = comment.user;
    const createdAtMs = comment.created_at ? Date.parse(comment.created_at) : NaN;
    const withinDeleteWindow = Number.isFinite(createdAtMs) && (Date.now() - createdAtMs) <= COMMENT_DELETE_WINDOW_MS;
    const withinEditWindow = Number.isFinite(createdAtMs) && (Date.now() - createdAtMs) <= COMMENT_EDIT_WINDOW_MS;
    const canDelete = Boolean(
        user && (
            hasPermission('comments.delete')
            || (user.id === comment.user_id && (isAdmin || withinDeleteWindow))
        )
    );
    const canEdit = Boolean(
        user && (
            isAdmin
            || (user.id === comment.user_id && withinEditWindow)
        )
    );
    const canPin = isRoot && hasPermission('comments.pin');
    const isPinned = Boolean(comment.is_pinned);
    const initial = (author?.name || '?').charAt(0).toUpperCase();
    const isReplying = replyingToId === comment.id;
    const isEditing = editingId === comment.id;
    const plainQuote = stripFormatTags(replyToBody);
    const quoteSnippet = plainQuote
        ? plainQuote.length > 90
            ? `${plainQuote.slice(0, 90)}…`
            : plainQuote
        : null;

    return (
        <div id={`comment-${comment.id}`} className="flex flex-col gap-[8px] min-w-0 w-full">
            <div
                className={`bg-[#1f2830] rounded-[12px] px-4 py-3 flex items-start gap-3 min-w-0 w-full border transition-colors duration-300 ${
                    isHighlighted
                        ? 'border-[#f5c518]/80 bg-[#25303a]'
                        : isPinned
                            ? 'border-[#f5c518]/35'
                            : 'border-transparent'
                }`}
            >
                {author?.avatar_url ? (
                    <img
                        src={author.avatar_url}
                        alt={author.name}
                        className="size-8 rounded-full object-cover shrink-0 border border-[#2a343c]"
                    />
                ) : (
                    <div className="size-8 rounded-full bg-[#2a343c] text-[#f5c518] font-bold text-[12px] flex items-center justify-center shrink-0">
                        {initial}
                    </div>
                )}
                <div className="min-w-0 flex-1">
                    <div className="flex items-center justify-between gap-2">
                        <div className="flex items-center gap-2 min-w-0 flex-wrap">
                            <span className="font-semibold text-[#f9f8ff] text-[13px] truncate max-w-full">
                                {author?.name || 'Kullanıcı'}
                            </span>
                            {author?.role === 'admin' && (
                                <span className="bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold px-1.5 py-0.5 rounded shrink-0">
                                    Admin
                                </span>
                            )}
                            {isPinned && (
                                <span className="bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-semibold px-1.5 py-0.5 rounded flex items-center gap-1 shrink-0">
                                    <Pin className="size-2.5" />
                                    Sabitlendi
                                </span>
                            )}
                            <span className="text-[11px] text-[#6b747d] shrink-0">
                                {formatCommentDate(comment.created_at)}
                            </span>
                        </div>
                        <div className="flex items-center gap-1 shrink-0">
                            {canEdit && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (isEditing) {
                                            setEditingId(null);
                                            setEditBody('');
                                        } else {
                                            setEditingId(comment.id);
                                            setEditBody(comment.body || '');
                                        }
                                    }}
                                    title="Yorumu düzenle"
                                    aria-label="Yorumu düzenle"
                                    className={`p-1 rounded cursor-pointer transition-colors ${
                                        isEditing ? 'text-[#f5c518]' : 'text-[#6b747d] hover:text-[#f5c518]'
                                    }`}
                                >
                                    <Pencil className="size-3.5" />
                                </button>
                            )}
                            {canPin && (
                                <button
                                    type="button"
                                    onClick={() => onTogglePin(comment.id)}
                                    disabled={pinningId === comment.id}
                                    title={isPinned ? 'Sabitlemeyi kaldır' : 'En üste sabitle'}
                                    aria-label={isPinned ? 'Sabitlemeyi kaldır' : 'En üste sabitle'}
                                    className={`p-1 rounded cursor-pointer transition-colors disabled:opacity-50 ${
                                        isPinned ? 'text-[#f5c518] hover:text-[#f9f8ff]' : 'text-[#6b747d] hover:text-[#f5c518]'
                                    }`}
                                >
                                    <Pin className="size-3.5" />
                                </button>
                            )}
                            {canDelete && (
                                <button
                                    type="button"
                                    onClick={() => onDelete(comment.id)}
                                    disabled={deletingId === comment.id}
                                    aria-label="Yorumu sil"
                                    className="text-[#6b747d] hover:text-[#f87171] p-1 rounded cursor-pointer transition-colors disabled:opacity-50"
                                >
                                    <Trash2 className="size-3.5" />
                                </button>
                            )}
                        </div>
                    </div>
                    {replyToName && (
                        <button
                            type="button"
                            onClick={() => parentId && onJumpToComment(parentId)}
                            className="mt-1.5 w-full text-left flex items-center gap-1.5 px-2.5 py-1.5 rounded-[8px] bg-[#161e24]/80 hover:bg-[#161e24] border-l-2 border-[#f5c518]/60 text-[11px] min-w-0 cursor-pointer transition-colors"
                        >
                            <CornerDownRight className="size-3 text-[#f5c518] shrink-0" />
                            <span className="font-semibold text-[#f5c518] shrink-0">@{replyToName}</span>
                            {quoteSnippet && (
                                <span className="text-[#959ca3] truncate">{quoteSnippet}</span>
                            )}
                        </button>
                    )}
                    {isEditing ? (
                        <form
                            onSubmit={(e) => onSubmitEdit(e, comment.id)}
                            className="mt-2 flex flex-col gap-2 w-full min-w-0"
                        >
                            {isAdmin ? (
                                <AdminRichEditor
                                    value={editBody}
                                    onChange={setEditBody}
                                    placeholder="Yorumu düzenle..."
                                    minHeight={72}
                                />
                            ) : (
                                <textarea
                                    value={editBody}
                                    onChange={(e) => setEditBody(e.target.value)}
                                    maxLength={1000}
                                    rows={3}
                                    placeholder="Yorumu düzenle..."
                                    className="w-full bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] text-[#f9f8ff] placeholder-[#6b747d] outline-none focus:border-[#f5c518] resize-y"
                                />
                            )}
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-[11px] text-[#6b747d]">{stripFormatTags(editBody).length} / 1000</span>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        disabled={editSubmitting}
                                        onClick={() => {
                                            setEditingId(null);
                                            setEditBody('');
                                        }}
                                        className="bg-[#2a343c] hover:bg-[#34404a] px-3 py-1.5 rounded-[8px] font-medium text-[#f9f8ff] text-[11px] cursor-pointer disabled:opacity-50"
                                    >
                                        Vazgeç
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={editSubmitting || stripFormatTags(editBody).trim().length < 2}
                                        className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 px-3.5 py-1.5 rounded-[8px] font-bold text-[#0e1518] text-[11px] cursor-pointer"
                                    >
                                        {editSubmitting ? 'Kaydediliyor...' : 'Kaydet'}
                                    </button>
                                </div>
                            </div>
                        </form>
                    ) : (
                        <p className="text-[13px] text-[#d5dbe0] mt-1.5 whitespace-pre-wrap break-words [overflow-wrap:anywhere]">
                            {renderCommentBody(comment.body, author?.role === 'admin')}
                        </p>
                    )}
                    {user && !isPinned && (
                        <div className="mt-2 flex items-center">
                            <button
                                type="button"
                                onClick={() => {
                                    if (isReplying) {
                                        setReplyingToId(null);
                                        setReplyBody('');
                                    } else {
                                        setReplyingToId(comment.id);
                                        setReplyBody('');
                                    }
                                }}
                                className="text-[11px] font-medium text-[#959ca3] hover:text-[#f5c518] flex items-center gap-1 cursor-pointer transition-colors"
                            >
                                <CornerDownRight className="size-3" />
                                {isReplying ? 'İptal' : 'Cevapla'}
                            </button>
                        </div>
                    )}
                </div>
            </div>

            {isReplying && !isPinned && (
                <form
                    onSubmit={(e) => onSubmitReply(e, comment.id)}
                    className="pl-3 border-l-2 border-[#f5c518]/50 flex flex-col gap-2 w-full min-w-0"
                >
                    {isAdmin ? (
                        <AdminRichEditor
                            value={replyBody}
                            onChange={setReplyBody}
                            placeholder={`${author?.name || 'Kullanıcı'} yorumuna cevap yaz...`}
                            minHeight={64}
                            autoFocus
                        />
                    ) : (
                        <textarea
                            value={replyBody}
                            onChange={(e) => setReplyBody(e.target.value)}
                            maxLength={1000}
                            rows={2}
                            autoFocus
                            placeholder={`${author?.name || 'Kullanıcı'} yorumuna cevap yaz...`}
                            className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[12px] text-[#f9f8ff] placeholder-[#6b747d] outline-none focus:border-[#f5c518] resize-y"
                        />
                    )}
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-[11px] text-[#6b747d]">{stripFormatTags(replyBody).length} / 1000</span>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={() => {
                                    setReplyingToId(null);
                                    setReplyBody('');
                                }}
                                className="px-3 py-1.5 rounded-[8px] text-[11px] font-medium text-[#959ca3] hover:text-[#f9f8ff] bg-[#2a343c]/60 cursor-pointer transition-colors"
                            >
                                İptal
                            </button>
                            <button
                                type="submit"
                                disabled={replySubmitting || stripFormatTags(replyBody).trim().length < 2}
                                className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 disabled:cursor-not-allowed px-3 py-1.5 rounded-[8px] font-bold text-[#0e1518] text-[11px] flex items-center gap-1 cursor-pointer transition-all"
                            >
                                <Send className="size-3" />
                                {replySubmitting ? 'Gönderiliyor...' : 'Cevapla'}
                            </button>
                        </div>
                    </div>
                </form>
            )}
        </div>
    );
}

const COMMENTS_PER_PAGE = 10;

export default function CommentsSection({ mediaId }) {
    const { user, authLoading, notify } = useApp();
    const location = useLocation();
    const lastJumpedHashRef = useRef('');
    const [comments, setComments] = useState([]);
    const [loading, setLoading] = useState(true);
    const [body, setBody] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [replyingToId, setReplyingToId] = useState(null);
    const [replyBody, setReplyBody] = useState('');
    const [replySubmitting, setReplySubmitting] = useState(false);
    const [pinningId, setPinningId] = useState(null);
    const [editingId, setEditingId] = useState(null);
    const [editBody, setEditBody] = useState('');
    const [editSubmitting, setEditSubmitting] = useState(false);
    const [deletingId, setDeletingId] = useState(null);
    const [confirmDeleteId, setConfirmDeleteId] = useState(null);
    const [highlightedId, setHighlightedId] = useState(null);
    const [page, setPage] = useState(1);

    const handleJumpToComment = (targetId) => {
        const el = document.getElementById(`comment-${targetId}`);
        if (el) {
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        setHighlightedId(targetId);
        setTimeout(() => {
            setHighlightedId((prev) => (prev === targetId ? null : prev));
        }, 1600);
    };

    useEffect(() => {
        if (!mediaId || authLoading) return;
        if (!user) {
            setComments([]);
            setLoading(false);
            return;
        }
        let cancelled = false;
        setLoading(true);
        setPage(1);
        api.get(`/media/${mediaId}/comments`)
            .then((res) => {
                if (!cancelled) setComments(res.data || []);
            })
            .catch(() => {
                if (!cancelled) setComments([]);
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
    }, [mediaId, user, authLoading]);

    const threads = useMemo(() => buildCommentThreads(comments), [comments]);
    const totalPages = Math.max(1, Math.ceil(threads.length / COMMENTS_PER_PAGE));
    const currentPage = Math.min(page, totalPages);
    const visibleThreads = useMemo(
        () => threads.slice((currentPage - 1) * COMMENTS_PER_PAGE, currentPage * COMMENTS_PER_PAGE),
        [threads, currentPage],
    );

    useEffect(() => {
        if (loading || threads.length === 0) return;
        const match = /^#comment-(\d+)$/.exec(location.hash || '');
        if (!match) return;
        const hashKey = `${mediaId}:${location.hash}`;
        if (lastJumpedHashRef.current === hashKey) return;

        const targetId = Number(match[1]);
        const threadIdx = threads.findIndex(
            (t) => t.root.id === targetId || t.replies.some((r) => r.id === targetId),
        );
        if (threadIdx === -1) return;

        const targetPage = Math.floor(threadIdx / COMMENTS_PER_PAGE) + 1;
        if (page !== targetPage) {
            setPage(targetPage);
            return;
        }

        lastJumpedHashRef.current = hashKey;
        let attempts = 0;
        let timerId = null;

        const tryScroll = () => {
            const el = document.getElementById(`comment-${targetId}`);
            if (el) {
                handleJumpToComment(targetId);
                return;
            }
            if (attempts < 10) {
                attempts += 1;
                timerId = setTimeout(tryScroll, 100);
            }
        };

        timerId = setTimeout(tryScroll, 120);
        return () => {
            if (timerId) clearTimeout(timerId);
        };
    }, [loading, threads, location.hash, mediaId, page]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        const trimmed = body.trim();
        if (trimmed.length < 2) {
            notify('Yorum en az 2 karakter olmalıdır.', 'error');
            return;
        }
        setSubmitting(true);
        try {
            const res = await api.post(`/media/${mediaId}/comments`, { body: trimmed });
            setComments((prev) => [res.data, ...prev]);
            setBody('');
            setPage(1);
            notify(res.message || 'Yorumunuz eklendi.');
        } catch (err) {
            notify(err.message || 'Yorum eklenemedi.', 'error');
        } finally {
            setSubmitting(false);
        }
    };

    const handleSubmitReply = async (e, parentId) => {
        e.preventDefault();
        const trimmed = replyBody.trim();
        if (trimmed.length < 2) {
            notify('Cevap en az 2 karakter olmalıdır.', 'error');
            return;
        }
        setReplySubmitting(true);
        try {
            const res = await api.post(`/media/${mediaId}/comments`, {
                body: trimmed,
                parent_id: parentId,
            });
            setComments((prev) => [...prev, res.data]);
            setReplyingToId(null);
            setReplyBody('');
            notify(res.message || 'Cevabınız eklendi.');
        } catch (err) {
            notify(err.message || 'Cevap eklenemedi.', 'error');
        } finally {
            setReplySubmitting(false);
        }
    };

    const handleTogglePin = async (commentId) => {
        setPinningId(commentId);
        try {
            const res = await api.post(`/comments/${commentId}/pin`);
            setComments((prev) => prev.map((c) => (c.id === commentId ? res.data : c)));
            if (res.data?.is_pinned && replyingToId === commentId) {
                setReplyingToId(null);
                setReplyBody('');
            }
            notify(res.message);
        } catch (err) {
            notify(err.message || 'Sabitleme işlemi başarısız.', 'error');
        } finally {
            setPinningId(null);
        }
    };

    const handleSubmitEdit = async (e, commentId) => {
        e.preventDefault();
        const trimmed = editBody.trim();
        if (stripFormatTags(trimmed).trim().length < 2) {
            notify('Yorum en az 2 karakter olmalıdır.', 'error');
            return;
        }
        setEditSubmitting(true);
        try {
            const res = await api.put(`/comments/${commentId}`, { body: trimmed });
            setComments((prev) => prev.map((c) => (c.id === commentId ? res.data : c)));
            setEditingId(null);
            setEditBody('');
            notify(res.message || 'Yorum güncellendi.');
        } catch (err) {
            notify(err.message || 'Yorum güncellenemedi.', 'error');
        } finally {
            setEditSubmitting(false);
        }
    };

    const handleDelete = async (commentId) => {
        setDeletingId(commentId);
        try {
            const res = await api.delete(`/comments/${commentId}`);
            setComments((prev) => {
                const toRemove = collectDescendantIds(prev, commentId);
                return prev.filter((c) => !toRemove.has(c.id));
            });
            notify(res.message || 'Yorum silindi.');
            setConfirmDeleteId(null);
        } catch (err) {
            notify(err.message || 'Yorum silinemedi.', 'error');
        } finally {
            setDeletingId(null);
        }
    };

    return (
        <div className="bg-[#161e24] border border-[#2a343c]/50 flex flex-col gap-[16px] p-[20px] rounded-[18px] w-full overflow-hidden">
            <div className="flex items-center gap-2.5">
                <MessageSquare className="size-4 text-[#f5c518]" />
                <h3 className="font-semibold text-[#f9f8ff] text-[16px]">Yorumlar</h3>
                {user && (
                    <span className="bg-[#1f2830] text-[#959ca3] text-[11px] font-semibold px-2 py-0.5 rounded-full">
                        {comments.length}
                    </span>
                )}
            </div>

            {!user ? (
                <div className="bg-[#1f2830] border border-[#2a343c]/60 rounded-[12px] px-4 py-3 text-[13px] text-[#959ca3] flex items-center justify-between gap-3 flex-wrap">
                    <span>Yorumları görüntülemek ve yorum yapmak için giriş yapmalısınız.</span>
                    <div className="flex items-center gap-2">
                        <Link
                            to="/login"
                            className="bg-[#f5c518] hover:brightness-105 px-3.5 py-1.5 rounded-[9px] font-bold text-[#0e1518] text-[12px] transition-all"
                        >
                            Giriş Yap
                        </Link>
                        <Link
                            to="/register"
                            className="bg-[#2a343c] hover:bg-[#34404a] px-3.5 py-1.5 rounded-[9px] font-medium text-[#f9f8ff] text-[12px] transition-colors"
                        >
                            Kayıt Ol
                        </Link>
                    </div>
                </div>
            ) : (
                <>
                    <form onSubmit={handleSubmit} className="flex flex-col gap-2.5">
                    {user.role === 'admin' ? (
                        <AdminRichEditor
                            value={body}
                            onChange={setBody}
                            placeholder="Bu içerik hakkında yorumunu yaz..."
                            minHeight={84}
                        />
                    ) : (
                        <textarea
                            value={body}
                            onChange={(e) => setBody(e.target.value)}
                            maxLength={1000}
                            rows={3}
                            placeholder="Bu içerik hakkında yorumunu yaz..."
                            className="w-full bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder-[#6b747d] outline-none focus:border-[#f5c518] resize-y"
                        />
                    )}
                    <div className="flex items-center justify-between gap-3">
                        <span className="text-[11px] text-[#6b747d]">{stripFormatTags(body).length} / 1000</span>
                        <button
                            type="submit"
                            disabled={submitting || stripFormatTags(body).trim().length < 2}
                            className="bg-[#f5c518] hover:brightness-105 disabled:opacity-50 disabled:cursor-not-allowed px-4 py-2 rounded-[10px] font-bold text-[#0e1518] text-[12px] flex items-center gap-1.5 cursor-pointer transition-all"
                        >
                            <Send className="size-3.5" />
                            {submitting ? 'Gönderiliyor...' : 'Yorum Gönder'}
                        </button>
                    </div>
                </form>

            {loading ? (
                <p className="text-[13px] text-[#959ca3] py-2">Yorumlar yükleniyor...</p>
            ) : threads.length === 0 ? (
                <p className="text-[13px] text-[#6b747d] py-2">Henüz yorum yapılmamış. İlk yorumu sen yaz!</p>
            ) : (
                <div className="flex flex-col gap-[14px]">
                    {visibleThreads.map(({ root, replies }) => (
                        <div key={root.id} className="flex flex-col gap-[8px] min-w-0">
                            <CommentCard
                                comment={root}
                                isRoot
                                parentId={null}
                                replyToName={null}
                                replyToBody={null}
                                isHighlighted={highlightedId === root.id}
                                onJumpToComment={handleJumpToComment}
                                user={user}
                                replyingToId={replyingToId}
                                setReplyingToId={setReplyingToId}
                                replyBody={replyBody}
                                setReplyBody={setReplyBody}
                                replySubmitting={replySubmitting}
                                onSubmitReply={handleSubmitReply}
                                pinningId={pinningId}
                                onTogglePin={handleTogglePin}
                                editingId={editingId}
                                setEditingId={setEditingId}
                                editBody={editBody}
                                setEditBody={setEditBody}
                                editSubmitting={editSubmitting}
                                onSubmitEdit={handleSubmitEdit}
                                deletingId={deletingId}
                                onDelete={(id) => setConfirmDeleteId(id)}
                            />

                            {replies.length > 0 && (
                                <div className="ml-3 sm:ml-6 pl-3 border-l-2 border-[#2a343c] flex flex-col gap-[8px] min-w-0">
                                    {replies.map(({ comment, parentId, replyToName, replyToBody }) => (
                                        <CommentCard
                                            key={comment.id}
                                            comment={comment}
                                            isRoot={false}
                                            parentId={parentId}
                                            replyToName={replyToName}
                                            replyToBody={replyToBody}
                                            isHighlighted={highlightedId === comment.id}
                                            onJumpToComment={handleJumpToComment}
                                            user={user}
                                            replyingToId={replyingToId}
                                            setReplyingToId={setReplyingToId}
                                            replyBody={replyBody}
                                            setReplyBody={setReplyBody}
                                            replySubmitting={replySubmitting}
                                            onSubmitReply={handleSubmitReply}
                                            pinningId={pinningId}
                                            onTogglePin={handleTogglePin}
                                            editingId={editingId}
                                            setEditingId={setEditingId}
                                            editBody={editBody}
                                            setEditBody={setEditBody}
                                            editSubmitting={editSubmitting}
                                            onSubmitEdit={handleSubmitEdit}
                                            deletingId={deletingId}
                                            onDelete={(id) => setConfirmDeleteId(id)}
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                    ))}

                    <Pagination
                        page={currentPage}
                        totalPages={totalPages}
                        onPageChange={setPage}
                        scrollToTop={false}
                        compact
                        className="pt-2 border-t border-[#2a343c]/60"
                    />
                </div>
            )}
                </>
            )}

            {confirmDeleteId !== null && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-[2px] flex items-center justify-center p-4">
                    <div
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="delete-comment-modal-title"
                        className="bg-[#161e24] border border-[#2a343c] rounded-[16px] w-full max-w-sm p-5 shadow-2xl flex flex-col gap-4"
                    >
                        <div className="flex flex-col gap-1.5">
                            <h3 id="delete-comment-modal-title" className="font-bold text-[15px] text-[#f9f8ff]">
                                Yorumu Sil
                            </h3>
                            <p className="text-[13px] text-[#959ca3]">
                                Yorumunuz silinecektir, emin misiniz?
                            </p>
                        </div>
                        <div className="flex items-center justify-end gap-2">
                            <button
                                type="button"
                                disabled={deletingId === confirmDeleteId}
                                onClick={() => setConfirmDeleteId(null)}
                                className="bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[12px] font-semibold px-3.5 py-2 rounded-[10px] cursor-pointer disabled:opacity-50"
                            >
                                Vazgeç
                            </button>
                            <button
                                type="button"
                                disabled={deletingId === confirmDeleteId}
                                onClick={() => handleDelete(confirmDeleteId)}
                                className="bg-red-500 hover:bg-red-600 text-white text-[12px] font-bold px-4 py-2 rounded-[10px] cursor-pointer disabled:opacity-50"
                            >
                                {deletingId === confirmDeleteId ? 'Siliniyor...' : 'Evet, Sil'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
