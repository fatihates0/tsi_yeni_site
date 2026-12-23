import React, { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import {
    ArrowLeft,
    BookOpen,
    Calendar,
    CheckCircle2,
    Download,
    Eye,
    FileDown,
    Loader2,
    Pin,
    ThumbsUp,
    User,
} from 'lucide-react';
import KbContentRenderer from '../components/KbContentRenderer';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { formatKbBytes, formatKbDate, getKbCategoryIcon } from '../lib/kbMeta';

export default function KnowledgeBaseDetailPage() {
    const { slug } = useParams();
    const { notify } = useApp();

    const [article, setArticle] = useState(null);
    const [related, setRelated] = useState([]);
    const [alreadyHelpful, setAlreadyHelpful] = useState(false);
    const [voting, setVoting] = useState(false);
    const [loading, setLoading] = useState(true);
    const [notFound, setNotFound] = useState(false);

    useEffect(() => {
        let active = true;
        setLoading(true);
        setNotFound(false);

        api.get(`/knowledge-base/${encodeURIComponent(slug)}`)
            .then((res) => {
                if (!active) return;
                setArticle(res.data || null);
                setRelated(Array.isArray(res.related) ? res.related : []);
                setAlreadyHelpful(Boolean(res.already_helpful));
            })
            .catch(() => {
                if (active) setNotFound(true);
            })
            .finally(() => {
                if (active) setLoading(false);
            });

        return () => {
            active = false;
        };
    }, [slug]);

    const handleHelpful = async () => {
        if (!article || alreadyHelpful || voting) return;
        setVoting(true);
        try {
            const res = await api.post(`/knowledge-base/${encodeURIComponent(article.slug)}/helpful`);
            setArticle((prev) => (prev ? { ...prev, helpful_count: res.helpful_count } : prev));
            setAlreadyHelpful(true);
            notify('Geri bildiriminiz için teşekkürler!', 'success');
        } catch (err) {
            notify(err.message || 'İşlem başarısız.', 'error');
        } finally {
            setVoting(false);
        }
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-28 text-[#959ca3] text-[13px]">
                <Loader2 className="h-5 w-5 animate-spin mr-2 text-[#f5c518]" />
                Rehber yükleniyor...
            </div>
        );
    }

    if (notFound || !article) {
        return (
            <div className="mx-auto max-w-3xl px-4 py-20 text-center space-y-4">
                <BookOpen className="mx-auto h-12 w-12 text-[#6c757d]" />
                <h1 className="text-[20px] font-bold text-[#f9f8ff]">Rehber bulunamadı</h1>
                <p className="text-[13px] text-[#959ca3]">
                    Aradığınız bilgi bankası konusu kaldırılmış veya yayından alınmış olabilir.
                </p>
                <Link
                    to="/knowledge-base"
                    className="inline-flex items-center gap-2 rounded-[12px] bg-[#f5c518] px-4 py-2.5 text-[13px] font-bold text-[#0e1518] hover:brightness-105"
                >
                    <ArrowLeft className="h-4 w-4" />
                    Bilgi Bankasına Dön
                </Link>
            </div>
        );
    }

    const CatIcon = getKbCategoryIcon(article.category?.icon);
    const attachments = Array.isArray(article.attachments) ? article.attachments : [];

    return (
        <div className="flex flex-col gap-[20px] w-full">
            {/* Breadcrumb */}
            <div className="flex flex-wrap items-center gap-2 text-[12px] text-[#959ca3]">
                <Link to="/knowledge-base" className="inline-flex items-center gap-1 hover:text-[#f5c518] transition-colors">
                    <ArrowLeft className="h-3.5 w-3.5" />
                    Bilgi Bankası
                </Link>
                {article.category && (
                    <>
                        <span>/</span>
                        <Link
                            to={`/knowledge-base?category=${encodeURIComponent(article.category.slug)}`}
                            className="hover:text-[#f5c518] transition-colors"
                        >
                            {article.category.name}
                        </Link>
                    </>
                )}
                <span>/</span>
                <span className="text-[#f9f8ff] truncate max-w-xs sm:max-w-md">{article.title}</span>
            </div>

            {/* Article Card */}
            <article className="rounded-[22px] border border-[#2a343c] bg-[#161e24] p-6 sm:p-9 space-y-6">
                <header className="space-y-4 border-b border-[#2a343c] pb-6">
                    <div className="flex flex-wrap items-center gap-2">
                        {article.category && (
                            <Link
                                to={`/knowledge-base?category=${encodeURIComponent(article.category.slug)}`}
                                className="inline-flex items-center gap-1.5 rounded-[10px] border border-[#f5c518]/30 bg-[#f5c518]/10 px-3 py-1 text-[12px] font-semibold text-[#f5c518]"
                            >
                                <CatIcon className="h-3.5 w-3.5" />
                                {article.category.name}
                            </Link>
                        )}
                        {article.is_pinned && (
                            <span className="inline-flex items-center gap-1 rounded-[10px] border border-[#2a343c] bg-[#1f2830] px-2.5 py-1 text-[12px] text-[#f9f8ff]">
                                <Pin className="h-3.5 w-3.5 text-[#f5c518]" />
                                Öne Çıkan Rehber
                            </span>
                        )}
                    </div>

                    <h1 className="text-[22px] sm:text-[30px] font-bold tracking-tight text-[#f9f8ff] leading-snug">
                        {article.title}
                    </h1>

                    {article.summary && (
                        <p className="text-[13px] sm:text-[15px] text-[#959ca3] leading-relaxed">
                            {article.summary}
                        </p>
                    )}

                    <div className="flex flex-wrap items-center gap-4 text-[12px] text-[#959ca3] pt-1">
                        {article.author?.name && (
                            <span className="inline-flex items-center gap-1.5">
                                <User className="h-3.5 w-3.5" />
                                {article.author.name}
                            </span>
                        )}
                        <span className="inline-flex items-center gap-1.5">
                            <Calendar className="h-3.5 w-3.5" />
                            {formatKbDate(article.published_at || article.created_at)}
                        </span>
                        <span className="inline-flex items-center gap-1.5">
                            <Eye className="h-3.5 w-3.5" />
                            {article.view_count || 0} görüntülenme
                        </span>
                    </div>
                </header>

                {/* Rich Body (Photos, Videos, Steps, Code, Callouts) */}
                <div className="py-2">
                    <KbContentRenderer content={article.content} />
                </div>

                {/* Downloadable Files */}
                {attachments.length > 0 && (
                    <section className="rounded-[16px] border border-[#2a343c] bg-[#0e1518] p-5 space-y-3">
                        <h2 className="text-[14px] font-bold text-[#f9f8ff] flex items-center gap-2">
                            <FileDown className="h-4 w-4 text-[#f5c518]" />
                            İndirilebilir Dosyalar ({attachments.length})
                        </h2>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            {attachments.map((att) => (
                                <a
                                    key={att.id}
                                    href={`/api/knowledge-base/attachments/${att.id}/download`}
                                    className="group flex items-center justify-between gap-3 rounded-[14px] border border-[#2a343c] bg-[#161e24] p-3.5 hover:border-[#f5c518]/45 hover:bg-[#1f2830] transition-colors"
                                >
                                    <div className="min-w-0">
                                        <div className="truncate text-[13px] font-semibold text-[#f9f8ff] group-hover:text-[#f5c518] transition-colors">
                                            {att.title}
                                        </div>
                                        <div className="mt-0.5 text-[12px] text-[#959ca3]">
                                            {formatKbBytes(att.size)} · {att.download_count || 0} indirme
                                        </div>
                                    </div>
                                    <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px] bg-[#f5c518]/15 border border-[#f5c518]/30 text-[#f5c518] group-hover:bg-[#f5c518] group-hover:text-[#0e1518] transition-colors">
                                        <Download className="h-4 w-4" />
                                    </span>
                                </a>
                            ))}
                        </div>
                    </section>
                )}

                {/* Helpful Footer */}
                <footer className="flex flex-wrap items-center justify-between gap-4 border-t border-[#2a343c] pt-6">
                    <div className="text-[13px] text-[#959ca3]">
                        Bu rehber sorununuzu çözmenize yardımcı oldu mu?
                    </div>
                    <button
                        type="button"
                        disabled={alreadyHelpful || voting}
                        onClick={handleHelpful}
                        className={`inline-flex items-center gap-2 rounded-[12px] border px-4 py-2 text-[12px] font-semibold transition-colors cursor-pointer ${
                            alreadyHelpful
                                ? 'border-emerald-500/40 bg-emerald-500/15 text-emerald-300'
                                : 'border-[#2a343c] bg-[#1f2830] text-[#f9f8ff] hover:border-[#f5c518]/45 hover:text-[#f5c518]'
                        }`}
                    >
                        {alreadyHelpful ? (
                            <CheckCircle2 className="h-4 w-4" />
                        ) : (
                            <ThumbsUp className="h-4 w-4" />
                        )}
                        {alreadyHelpful ? 'Faydalı Bulundu' : 'Evet, Faydalı Oldu'}
                        <span className="rounded-[6px] bg-[#0e1518] px-1.5 py-0.5 text-[11px] text-[#c7cdd3]">
                            {article.helpful_count || 0}
                        </span>
                    </button>
                </footer>
            </article>

            {/* Related Articles */}
            {related.length > 0 && (
                <section className="space-y-4">
                    <h2 className="text-[17px] font-bold text-[#f9f8ff]">İlgili Rehberler</h2>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        {related.map((item) => (
                            <Link
                                key={item.id}
                                to={`/knowledge-base/${item.slug}`}
                                className="rounded-[18px] border border-[#2a343c] bg-[#161e24] p-4 hover:border-[#f5c518]/45 hover:bg-[#1f2830]/60 transition-colors"
                            >
                                <div className="font-semibold text-[#f9f8ff] hover:text-[#f5c518]">{item.title}</div>
                                {item.summary && (
                                    <p className="mt-1 text-[12px] text-[#959ca3] line-clamp-2">{item.summary}</p>
                                )}
                            </Link>
                        ))}
                    </div>
                </section>
            )}
        </div>
    );
}
