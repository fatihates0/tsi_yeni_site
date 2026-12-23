import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { MessageSquare, Trash2 } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { usePermission } from '../hooks/usePermission';
import { api } from '../lib/api';
import { posterThumbUrl } from '../lib/posterUrl';
import { renderCommentBody } from '../lib/commentFormat';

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

export default function RecentCommentsPage() {
    const { user, authLoading, notify } = useApp();
    const { hasPermission } = usePermission();
    const [comments, setComments] = useState([]);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [page, setPage] = useState(1);
    const [loading, setLoading] = useState(true);
    const [deletingId, setDeletingId] = useState(null);

    useEffect(() => {
        if (authLoading) return;
        if (!user) {
            setComments([]);
            setLoading(false);
            return;
        }
        let cancelled = false;
        setLoading(true);
        api.get(`/comments/recent?page=${page}`)
            .then((res) => {
                if (cancelled) return;
                setComments(res.data || []);
                setMeta(res.meta || { current_page: page, last_page: 1, total: (res.data || []).length });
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
    }, [page, user, authLoading]);

    if (!authLoading && !user) {
        return (
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-10 text-center flex flex-col items-center gap-4 max-w-lg mx-auto mt-8">
                <div className="size-12 rounded-[14px] bg-[#f5c518]/15 flex items-center justify-center">
                    <MessageSquare className="size-6 text-[#f5c518]" />
                </div>
                <h1 className="font-bold text-[22px] text-[#f9f8ff]">Son Yorumlar</h1>
                <p className="text-[13px] text-[#959ca3]">
                    Sitedeki yorumları görüntülemek için lütfen giriş yapın.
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

    const handleDelete = async (commentId) => {
        setDeletingId(commentId);
        try {
            const res = await api.delete(`/comments/${commentId}`);
            setComments((prev) => prev.filter((c) => c.id !== commentId));
            setMeta((prev) => ({ ...prev, total: Math.max(0, prev.total - 1) }));
            notify(res.message || 'Yorum silindi.');
        } catch (err) {
            notify(err.message || 'Yorum silinemedi.', 'error');
        } finally {
            setDeletingId(null);
        }
    };

    return (
        <div className="flex flex-col gap-[20px] w-full">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] leading-tight">Son Yorumlar</h1>
                    <p className="text-[#959ca3] text-[13px] mt-0.5">Kullanıcıların içeriklere yaptığı en güncel yorumlar</p>
                </div>
                {!loading && (
                    <span className="bg-[#161e24] border border-[#2a343c]/60 text-[#959ca3] text-[12px] font-semibold px-3 py-1 rounded-full shrink-0">
                        {meta.total} yorum
                    </span>
                )}
            </div>

            {loading ? (
                <div className="bg-[#161e24] border border-[#2a343c]/50 rounded-[18px] p-6 text-[13px] text-[#959ca3]">
                    Yorumlar yükleniyor...
                </div>
            ) : comments.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c]/50 rounded-[18px] p-8 text-center text-[13px] text-[#6b747d]">
                    Henüz yapılmış bir yorum bulunmuyor.
                </div>
            ) : (
                <div className="flex flex-col gap-[12px]">
                    {comments.map((comment) => {
                        const author = comment.user;
                        const media = comment.media_item;
                        const mediaUrl = media ? `/${media.type === 'series' ? 'series' : 'movie'}/${media.slug}` : null;
                        const canDelete = user && (user.id === comment.user_id || hasPermission('comments.delete'));
                        const initial = (author?.name || '?').charAt(0).toUpperCase();

                        return (
                            <div
                                key={comment.id}
                                className="bg-[#161e24] border border-[#2a343c]/50 rounded-[16px] p-4 flex items-start gap-4"
                            >
                                {media && (
                                    <Link to={mediaUrl} className="shrink-0 hidden sm:block">
                                        {media.poster_url ? (
                                            <img
                                                src={posterThumbUrl(media.poster_url)}
                                                alt={media.title}
                                                className="w-[52px] h-[76px] rounded-[10px] object-cover border border-[#2a343c] hover:border-[#f5c518]/60 transition-colors"
                                            />
                                        ) : (
                                            <div className="w-[52px] h-[76px] rounded-[10px] bg-[#1f2830] border border-[#2a343c]" />
                                        )}
                                    </Link>
                                )}

                                <div className="min-w-0 flex-1 flex flex-col gap-2">
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            {author?.avatar_url ? (
                                                <img
                                                    src={author.avatar_url}
                                                    alt={author.name}
                                                    className="size-8 rounded-full object-cover shrink-0 border border-[#2a343c]"
                                                />
                                            ) : (
                                                <div className="size-8 rounded-full bg-[#1f2830] text-[#f5c518] font-bold text-[12px] flex items-center justify-center shrink-0">
                                                    {initial}
                                                </div>
                                            )}
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <span className="font-semibold text-[#f9f8ff] text-[13px] truncate">
                                                        {author?.name || 'Kullanıcı'}
                                                    </span>
                                                    {author?.role === 'admin' && (
                                                        <span className="bg-[#f5c518]/15 text-[#f5c518] text-[10px] font-bold px-1.5 py-0.5 rounded">
                                                            Admin
                                                        </span>
                                                    )}
                                                    <span className="text-[11px] text-[#6b747d]">
                                                        {formatCommentDate(comment.created_at)}
                                                    </span>
                                                    {comment.parent?.user?.name && (
                                                        <span className="text-[11px] text-[#959ca3]">
                                                            • @{comment.parent.user.name} kullanıcısına cevap
                                                        </span>
                                                    )}
                                                </div>
                                                {media && (
                                                    <Link
                                                        to={mediaUrl}
                                                        className="text-[12px] font-medium text-[#f5c518] hover:underline truncate block"
                                                    >
                                                        {media.title}
                                                    </Link>
                                                )}
                                            </div>
                                        </div>

                                        {canDelete && (
                                            <button
                                                type="button"
                                                onClick={() => handleDelete(comment.id)}
                                                disabled={deletingId === comment.id}
                                                aria-label="Yorumu sil"
                                                className="text-[#6b747d] hover:text-[#f87171] p-1.5 rounded cursor-pointer transition-colors disabled:opacity-50 shrink-0"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        )}
                                    </div>

                                    <p className="text-[13px] text-[#d5dbe0] whitespace-pre-wrap break-words bg-[#1f2830]/70 rounded-[10px] px-3.5 py-2.5">
                                        {renderCommentBody(comment.body, author?.role === 'admin')}
                                    </p>
                                </div>
                            </div>
                        );
                    })}

                    {meta.last_page > 1 && (
                        <div className="flex items-center justify-between gap-3 pt-2">
                            <span className="text-[12px] text-[#959ca3]">
                                Sayfa {meta.current_page} / {meta.last_page}
                            </span>
                            <div className="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                                    disabled={meta.current_page <= 1}
                                    className="px-3 py-1.5 rounded-[8px] bg-[#161e24] border border-[#2a343c]/60 hover:bg-[#1f2830] disabled:opacity-40 disabled:cursor-not-allowed text-[12px] font-medium text-[#f9f8ff] cursor-pointer transition-colors"
                                >
                                    Önceki
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
                                    disabled={meta.current_page >= meta.last_page}
                                    className="px-3 py-1.5 rounded-[8px] bg-[#161e24] border border-[#2a343c]/60 hover:bg-[#1f2830] disabled:opacity-40 disabled:cursor-not-allowed text-[12px] font-medium text-[#f9f8ff] cursor-pointer transition-colors"
                                >
                                    Sonraki
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
