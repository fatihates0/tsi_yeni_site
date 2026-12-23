import React, { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import {
    ArrowRight,
    BookOpen,
    Eye,
    Loader2,
    Paperclip,
    Pin,
    Search,
    Sparkles,
    X,
} from 'lucide-react';
import { api } from '../lib/api';
import { formatKbDate, getKbCategoryIcon } from '../lib/kbMeta';

export default function KnowledgeBasePage() {
    const [searchParams, setSearchParams] = useSearchParams();
    const activeCategory = searchParams.get('category') || '';
    const [searchInput, setSearchInput] = useState(searchParams.get('search') || '');
    const [searchQuery, setSearchQuery] = useState(searchParams.get('search') || '');
    const [page, setPage] = useState(1);

    const [categories, setCategories] = useState([]);
    const [articles, setArticles] = useState([]);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
    const [loading, setLoading] = useState(true);

    const fetchArticles = useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            params.set('page', String(page));
            if (activeCategory) params.set('category', activeCategory);
            if (searchQuery.trim()) params.set('search', searchQuery.trim());

            const res = await api.get(`/knowledge-base?${params.toString()}`);
            setCategories(Array.isArray(res.categories) ? res.categories : []);
            setArticles(Array.isArray(res.data) ? res.data : []);
            if (res.meta) setMeta(res.meta);
        } catch {
            setArticles([]);
        } finally {
            setLoading(false);
        }
    }, [page, activeCategory, searchQuery]);

    useEffect(() => {
        fetchArticles();
    }, [fetchArticles]);

    const selectCategory = (slug) => {
        setPage(1);
        const next = new URLSearchParams(searchParams);
        if (slug) {
            next.set('category', slug);
        } else {
            next.delete('category');
        }
        setSearchParams(next);
    };

    const handleSearchSubmit = (e) => {
        e.preventDefault();
        setPage(1);
        setSearchQuery(searchInput);
        const next = new URLSearchParams(searchParams);
        if (searchInput.trim()) {
            next.set('search', searchInput.trim());
        } else {
            next.delete('search');
        }
        setSearchParams(next);
    };

    const clearFilters = () => {
        setSearchInput('');
        setSearchQuery('');
        setPage(1);
        setSearchParams({});
    };

    return (
        <div className="flex flex-col gap-[24px] w-full">
            {/* Page Header */}
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] flex items-center gap-2.5">
                        Bilgi Bankası
                    </h1>
                    <p className="text-[13px] text-[#959ca3] mt-0.5">
                        Ses dosyalarını nasıl kullanacağınız, dönüştürme işlemleri, senkronizasyon ipuçları ve adım adım görselli/videolu rehberler burada.
                    </p>
                </div>

                <div className="inline-flex items-center gap-2 rounded-[12px] border border-[#2a343c] bg-[#1f2830] px-3.5 py-2 text-[12px] font-semibold text-[#f5c518]">
                    <Sparkles className="h-4 w-4" />
                    <span>Nasıl Yapılır &amp; Rehberler</span>
                </div>
            </div>

            {/* Search Bar Card */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[20px] p-5 sm:p-6">
                <form onSubmit={handleSearchSubmit} className="flex flex-col sm:flex-row gap-3">
                    <div className="flex-1 bg-[#1f2830] border border-[#2a343c] focus-within:border-[#f5c518]/50 rounded-[14px] px-4 py-3 flex items-center gap-2.5">
                        <Search className="h-4 w-4 text-[#959ca3] shrink-0" />
                        <input
                            type="text"
                            value={searchInput}
                            onChange={(e) => setSearchInput(e.target.value)}
                            placeholder="Rehberlerde ara... (Örn: MKV, senkron, dönüştürücü, indirme)"
                            className="bg-transparent text-[14px] text-[#f9f8ff] placeholder-[#959ca3] outline-none w-full"
                        />
                        {searchInput && (
                            <button
                                type="button"
                                onClick={clearFilters}
                                className="rounded-[8px] p-1 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer shrink-0"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        )}
                    </div>
                    <button
                        type="submit"
                        className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-6 py-3 rounded-[14px] flex items-center justify-center gap-2 cursor-pointer shrink-0 transition-all"
                    >
                        <Search className="h-4 w-4" />
                        <span>Ara</span>
                    </button>
                </form>
            </div>

            {/* Categories */}
            {categories.length > 0 && (
                <div className="flex flex-wrap items-center gap-2.5">
                    <button
                        type="button"
                        onClick={() => selectCategory('')}
                        className={`inline-flex items-center gap-2 rounded-[12px] border px-3.5 py-2 text-[13px] font-medium transition-colors cursor-pointer ${
                            !activeCategory
                                ? 'border-[#f5c518]/50 bg-[#f5c518]/15 text-[#f5c518]'
                                : 'border-[#2a343c] bg-[#161e24] text-[#c7cdd3] hover:border-[#3a4650] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <BookOpen className="h-4 w-4" />
                        Tümü
                    </button>
                    {categories.map((cat) => {
                        const Icon = getKbCategoryIcon(cat.icon);
                        const active = activeCategory === cat.slug;
                        return (
                            <button
                                key={cat.id}
                                type="button"
                                onClick={() => selectCategory(cat.slug)}
                                className={`inline-flex items-center gap-2 rounded-[12px] border px-3.5 py-2 text-[13px] font-medium transition-colors cursor-pointer ${
                                    active
                                        ? 'border-[#f5c518]/50 bg-[#f5c518]/15 text-[#f5c518]'
                                        : 'border-[#2a343c] bg-[#161e24] text-[#c7cdd3] hover:border-[#3a4650] hover:text-[#f9f8ff]'
                                }`}
                            >
                                <Icon className="h-4 w-4" />
                                <span>{cat.name}</span>
                                <span className="rounded-[6px] bg-[#1f2830] px-1.5 py-0.5 text-[11px] text-[#959ca3]">
                                    {cat.published_articles_count || 0}
                                </span>
                            </button>
                        );
                    })}
                </div>
            )}

            {/* Articles Grid */}
            {loading ? (
                <div className="flex items-center justify-center py-20 text-[#959ca3] text-[13px]">
                    <Loader2 className="h-5 w-5 animate-spin mr-2 text-[#f5c518]" />
                    Rehberler yükleniyor...
                </div>
            ) : articles.length === 0 ? (
                <div className="rounded-[18px] border border-[#2a343c] bg-[#161e24] py-16 text-center">
                    <BookOpen className="mx-auto h-10 w-10 text-[#6c757d] mb-3" />
                    <p className="text-[13px] text-[#959ca3]">
                        {searchQuery || activeCategory
                            ? 'Aramanızla eşleşen bir rehber bulunamadı.'
                            : 'Henüz yayınlanmış bir bilgi bankası konusu yok.'}
                    </p>
                    {(searchQuery || activeCategory) && (
                        <button
                            type="button"
                            onClick={clearFilters}
                            className="mt-3 rounded-[10px] border border-[#2a343c] bg-[#1f2830] px-4 py-1.5 text-[12px] text-[#c7cdd3] hover:bg-[#2a343c] cursor-pointer"
                        >
                            Filtreleri Temizle
                        </button>
                    )}
                </div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {articles.map((article) => {
                        const CatIcon = getKbCategoryIcon(article.category?.icon);
                        return (
                            <Link
                                key={article.id}
                                to={`/knowledge-base/${article.slug}`}
                                className="group flex flex-col justify-between rounded-[18px] border border-[#2a343c] bg-[#161e24] p-5 hover:border-[#f5c518]/45 hover:bg-[#1f2830]/60 transition-all"
                            >
                                <div>
                                    <div className="flex items-center justify-between gap-2 mb-3">
                                        {article.category ? (
                                            <span className="inline-flex items-center gap-1.5 rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2.5 py-1 text-[11px] font-medium text-[#c7cdd3]">
                                                <CatIcon className="h-3.5 w-3.5 text-[#f5c518]" />
                                                {article.category.name}
                                            </span>
                                        ) : (
                                            <span className="inline-flex items-center gap-1.5 rounded-[8px] border border-[#2a343c] bg-[#0e1518] px-2.5 py-1 text-[11px] font-medium text-[#959ca3]">
                                                <BookOpen className="h-3.5 w-3.5 text-[#6c757d]" />
                                                Rehber
                                            </span>
                                        )}
                                        {article.is_pinned && (
                                            <span className="inline-flex items-center gap-1 rounded-full bg-[#f5c518]/15 border border-[#f5c518]/30 px-2 py-0.5 text-[11px] font-semibold text-[#f5c518]">
                                                <Pin className="h-3 w-3" />
                                                Öne Çıkan
                                            </span>
                                        )}
                                    </div>

                                    <h2 className="text-[16px] font-bold text-[#f9f8ff] group-hover:text-[#f5c518] transition-colors line-clamp-2">
                                        {article.title}
                                    </h2>

                                    {article.summary && (
                                        <p className="mt-2 text-[13px] text-[#959ca3] line-clamp-3 leading-relaxed">
                                            {article.summary}
                                        </p>
                                    )}
                                </div>

                                <div className="mt-5 flex items-center justify-between border-t border-[#2a343c] pt-3 text-[12px] text-[#959ca3]">
                                    <div className="flex items-center gap-3">
                                        <span className="inline-flex items-center gap-1">
                                            <Eye className="h-3.5 w-3.5" />
                                            {article.view_count || 0}
                                        </span>
                                        {(article.attachments_count || 0) > 0 && (
                                            <span className="inline-flex items-center gap-1 text-[#f5c518]">
                                                <Paperclip className="h-3.5 w-3.5" />
                                                {article.attachments_count} Dosya
                                            </span>
                                        )}
                                        <span>{formatKbDate(article.published_at || article.created_at)}</span>
                                    </div>
                                    <ArrowRight className="h-4 w-4 text-[#959ca3] group-hover:translate-x-0.5 group-hover:text-[#f5c518] transition-all" />
                                </div>
                            </Link>
                        );
                    })}
                </div>
            )}

            {/* Pagination */}
            {meta.last_page > 1 && (
                <div className="flex items-center justify-center gap-2 text-[12px] text-[#959ca3]">
                    <button
                        type="button"
                        disabled={page <= 1}
                        onClick={() => setPage((p) => Math.max(1, p - 1))}
                        className="rounded-[10px] border border-[#2a343c] bg-[#161e24] px-3.5 py-2 hover:bg-[#1f2830] disabled:opacity-40 cursor-pointer"
                    >
                        Önceki
                    </button>
                    <span>
                        Sayfa {meta.current_page} / {meta.last_page}
                    </span>
                    <button
                        type="button"
                        disabled={page >= meta.last_page}
                        onClick={() => setPage((p) => p + 1)}
                        className="rounded-[10px] border border-[#2a343c] bg-[#161e24] px-3.5 py-2 hover:bg-[#1f2830] disabled:opacity-40 cursor-pointer"
                    >
                        Sonraki
                    </button>
                </div>
            )}
        </div>
    );
}
