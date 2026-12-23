import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    BookOpen,
    Download,
    Edit3,
    ExternalLink,
    Eye,
    FileDown,
    FolderPlus,
    Loader2,
    Paperclip,
    Pin,
    Plus,
    Search,
    Trash2,
    Upload,
    X,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import KbRichEditor from '../../components/KbRichEditor';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';
import { api } from '../../lib/api';
import { KB_CATEGORY_ICONS, formatKbBytes, formatKbDate, getKbCategoryIcon } from '../../lib/kbMeta';

const EMPTY_ARTICLE_FORM = {
    title: '',
    slug: '',
    kb_category_id: '',
    summary: '',
    content: '',
    is_published: true,
    is_pinned: false,
    sort_order: 0,
};

const EMPTY_CATEGORY_FORM = {
    name: '',
    description: '',
    icon: 'BookOpen',
    sort_order: 0,
    is_active: true,
};

export default function AdminKnowledgeBasePage() {
    const { notify } = useApp();
    const { hasPermission } = usePermission();
    const canCreate = hasPermission('knowledge_base.create');
    const canEdit = hasPermission('knowledge_base.edit');
    const canDelete = hasPermission('knowledge_base.delete');

    const [activeTab, setActiveTab] = useState('articles'); // 'articles' | 'categories'
    const [loading, setLoading] = useState(true);
    const [articles, setArticles] = useState([]);
    const [categories, setCategories] = useState([]);
    const [stats, setStats] = useState({
        total_articles: 0,
        published_articles: 0,
        draft_articles: 0,
        total_views: 0,
        total_downloads: 0,
    });
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });

    const [search, setSearch] = useState('');
    const [categoryFilter, setCategoryFilter] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [page, setPage] = useState(1);

    // Article editor modal state
    const [editorOpen, setEditorOpen] = useState(false);
    const [editingArticle, setEditingArticle] = useState(null);
    const [articleForm, setArticleForm] = useState(EMPTY_ARTICLE_FORM);
    const [attachments, setAttachments] = useState([]);
    const [pendingFiles, setPendingFiles] = useState([]); // { file, title }
    const [savingArticle, setSavingArticle] = useState(false);
    const [uploadingAttachment, setUploadingAttachment] = useState(false);
    const attachmentInputRef = useRef(null);

    // Category modal state
    const [categoryModalOpen, setCategoryModalOpen] = useState(false);
    const [editingCategory, setEditingCategory] = useState(null);
    const [categoryForm, setCategoryForm] = useState(EMPTY_CATEGORY_FORM);
    const [savingCategory, setSavingCategory] = useState(false);

    const fetchData = useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            params.set('page', String(page));
            if (search.trim()) params.set('search', search.trim());
            if (categoryFilter) params.set('category_id', categoryFilter);
            if (statusFilter) params.set('status', statusFilter);

            const res = await api.get(`/admin/knowledge-base?${params.toString()}`);
            setArticles(Array.isArray(res.data) ? res.data : []);
            setCategories(Array.isArray(res.categories) ? res.categories : []);
            if (res.stats) setStats(res.stats);
            if (res.meta) setMeta(res.meta);
        } catch (err) {
            notify(err.message || 'Bilgi bankası verileri yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [page, search, categoryFilter, statusFilter, notify]);

    useEffect(() => {
        fetchData();
    }, [fetchData]);

    const openCreateArticle = () => {
        setEditingArticle(null);
        setArticleForm({
            ...EMPTY_ARTICLE_FORM,
            kb_category_id: categories[0]?.id ? String(categories[0].id) : '',
        });
        setAttachments([]);
        setPendingFiles([]);
        setEditorOpen(true);
    };

    const openEditArticle = async (article) => {
        try {
            const res = await api.get(`/admin/knowledge-base/articles/${article.id}`);
            const item = res.data;
            setEditingArticle(item);
            setArticleForm({
                title: item.title || '',
                slug: item.slug || '',
                kb_category_id: item.kb_category_id ? String(item.kb_category_id) : '',
                summary: item.summary || '',
                content: item.content || '',
                is_published: Boolean(item.is_published),
                is_pinned: Boolean(item.is_pinned),
                sort_order: Number(item.sort_order || 0),
            });
            setAttachments(Array.isArray(item.attachments) ? item.attachments : []);
            setPendingFiles([]);
            setEditorOpen(true);
        } catch (err) {
            notify(err.message || 'Konu detayı yüklenemedi.', 'error');
        }
    };

    const handleSaveArticle = async (e) => {
        e.preventDefault();
        if (!articleForm.title.trim()) {
            notify('Lütfen konu başlığı girin.', 'error');
            return;
        }
        if (!articleForm.content.trim()) {
            notify('Lütfen konu açıklamasını girin.', 'error');
            return;
        }

        setSavingArticle(true);
        try {
            const payload = {
                title: articleForm.title.trim(),
                slug: articleForm.slug.trim() || null,
                kb_category_id: articleForm.kb_category_id ? Number(articleForm.kb_category_id) : null,
                summary: articleForm.summary.trim() || null,
                content: articleForm.content,
                is_published: Boolean(articleForm.is_published),
                is_pinned: Boolean(articleForm.is_pinned),
                sort_order: Number(articleForm.sort_order || 0),
            };

            let saved;
            if (editingArticle) {
                const res = await api.put(`/admin/knowledge-base/articles/${editingArticle.id}`, payload);
                saved = res.data;
            } else {
                const res = await api.post('/admin/knowledge-base/articles', payload);
                saved = res.data;
            }

            // Upload any queued downloadable files
            if (pendingFiles.length > 0 && saved?.id) {
                for (const pf of pendingFiles) {
                    const fd = new FormData();
                    fd.append('file', pf.file);
                    if (pf.title?.trim()) fd.append('title', pf.title.trim());
                    await api.post(`/admin/knowledge-base/articles/${saved.id}/attachments`, fd);
                }
            }

            notify(editingArticle ? 'Konu güncellendi.' : 'Yeni konu oluşturuldu.', 'success');
            setEditorOpen(false);
            fetchData();
        } catch (err) {
            notify(err.message || 'Konu kaydedilemedi.', 'error');
        } finally {
            setSavingArticle(false);
        }
    };

    const handleDeleteArticle = async (article) => {
        if (!window.confirm(`"${article.title}" konusunu ve tüm ekli dosyalarını silmek istiyor musunuz?`)) {
            return;
        }
        try {
            await api.delete(`/admin/knowledge-base/articles/${article.id}`);
            notify('Konu silindi.', 'success');
            fetchData();
        } catch (err) {
            notify(err.message || 'Konu silinemedi.', 'error');
        }
    };

    const handleAttachmentFilesSelected = async (filesList) => {
        const files = Array.from(filesList || []);
        if (!files.length) return;

        if (!editingArticle) {
            setPendingFiles((prev) => [
                ...prev,
                ...files.map((file) => ({ file, title: file.name })),
            ]);
            return;
        }

        setUploadingAttachment(true);
        try {
            for (const file of files) {
                const fd = new FormData();
                fd.append('file', file);
                fd.append('title', file.name);
                const res = await api.post(`/admin/knowledge-base/articles/${editingArticle.id}/attachments`, fd);
                if (res.data) {
                    setAttachments((prev) => [...prev, res.data]);
                }
            }
            notify(`${files.length} dosya eklendi.`, 'success');
            fetchData();
        } catch (err) {
            notify(err.message || 'Dosya yüklenemedi.', 'error');
        } finally {
            setUploadingAttachment(false);
        }
    };

    const handleDeleteAttachment = async (attachmentId) => {
        try {
            await api.delete(`/admin/knowledge-base/attachments/${attachmentId}`);
            setAttachments((prev) => prev.filter((item) => item.id !== attachmentId));
            notify('Dosya silindi.', 'success');
            fetchData();
        } catch (err) {
            notify(err.message || 'Dosya silinemedi.', 'error');
        }
    };

    // Category handlers
    const openCreateCategory = () => {
        setEditingCategory(null);
        setCategoryForm(EMPTY_CATEGORY_FORM);
        setCategoryModalOpen(true);
    };

    const openEditCategory = (cat) => {
        setEditingCategory(cat);
        setCategoryForm({
            name: cat.name || '',
            description: cat.description || '',
            icon: cat.icon || 'BookOpen',
            sort_order: Number(cat.sort_order || 0),
            is_active: Boolean(cat.is_active),
        });
        setCategoryModalOpen(true);
    };

    const handleSaveCategory = async (e) => {
        e.preventDefault();
        if (!categoryForm.name.trim()) {
            notify('Lütfen kategori adı girin.', 'error');
            return;
        }
        setSavingCategory(true);
        try {
            const payload = {
                name: categoryForm.name.trim(),
                description: categoryForm.description.trim() || null,
                icon: categoryForm.icon || 'BookOpen',
                sort_order: Number(categoryForm.sort_order || 0),
                is_active: Boolean(categoryForm.is_active),
            };
            if (editingCategory) {
                await api.put(`/admin/knowledge-base/categories/${editingCategory.id}`, payload);
                notify('Kategori güncellendi.', 'success');
            } else {
                await api.post('/admin/knowledge-base/categories', payload);
                notify('Kategori oluşturuldu.', 'success');
            }
            setCategoryModalOpen(false);
            fetchData();
        } catch (err) {
            notify(err.message || 'Kategori kaydedilemedi.', 'error');
        } finally {
            setSavingCategory(false);
        }
    };

    const handleDeleteCategory = async (cat) => {
        if (!window.confirm(`"${cat.name}" kategorisini silmek istiyor musunuz? (İçindeki konular silinmez, kategorisiz kalır.)`)) {
            return;
        }
        try {
            await api.delete(`/admin/knowledge-base/categories/${cat.id}`);
            notify('Kategori silindi.', 'success');
            fetchData();
        } catch (err) {
            notify(err.message || 'Kategori silinemedi.', 'error');
        }
    };

    return (
        <AdminLayout
            title="Bilgi Bankası"
            subtitle="Kullanıcılar için rehberler, görsel/videolu anlatımlar ve indirilebilir dosyalar yönetin."
        >
            {/* Stats */}
            <div className="grid grid-cols-2 sm:grid-cols-5 gap-3 mb-5">
                <div className="rounded-[16px] border border-[#2a343c] bg-[#161e24] p-4">
                    <div className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]">Toplam Konu</div>
                    <div className="mt-1 text-[24px] font-bold text-[#f9f8ff]">{stats.total_articles}</div>
                </div>
                <div className="rounded-[16px] border border-[#2a343c] bg-[#161e24] p-4">
                    <div className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]">Yayında</div>
                    <div className="mt-1 text-[24px] font-bold text-emerald-400">{stats.published_articles}</div>
                </div>
                <div className="rounded-[16px] border border-[#2a343c] bg-[#161e24] p-4">
                    <div className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]">Taslak</div>
                    <div className="mt-1 text-[24px] font-bold text-[#f5c518]">{stats.draft_articles}</div>
                </div>
                <div className="rounded-[16px] border border-[#2a343c] bg-[#161e24] p-4">
                    <div className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]">Okunma</div>
                    <div className="mt-1 text-[24px] font-bold text-sky-400">{stats.total_views}</div>
                </div>
                <div className="rounded-[16px] border border-[#2a343c] bg-[#161e24] p-4 col-span-2 sm:col-span-1">
                    <div className="text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]">Dosya İndirme</div>
                    <div className="mt-1 text-[24px] font-bold text-indigo-400">{stats.total_downloads}</div>
                </div>
            </div>

            {/* Tabs & Actions */}
            <div className="flex flex-wrap items-center justify-between gap-3 mb-5">
                <div className="inline-flex rounded-[14px] border border-[#2a343c] bg-[#161e24] p-1">
                    <button
                        type="button"
                        onClick={() => setActiveTab('articles')}
                        className={`rounded-[10px] px-4 py-1.5 text-[13px] font-semibold transition-colors cursor-pointer ${
                            activeTab === 'articles' ? 'bg-[#f5c518] text-[#0e1518]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        Konular ({stats.total_articles})
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('categories')}
                        className={`rounded-[10px] px-4 py-1.5 text-[13px] font-semibold transition-colors cursor-pointer ${
                            activeTab === 'categories' ? 'bg-[#f5c518] text-[#0e1518]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        Kategoriler ({categories.length})
                    </button>
                </div>

                <div className="flex items-center gap-2">
                    {canCreate && (
                        <button
                            type="button"
                            onClick={openCreateCategory}
                            className="inline-flex items-center gap-1.5 rounded-[12px] border border-[#2a343c] bg-[#1f2830] px-3.5 py-2.5 text-[13px] font-medium text-[#f9f8ff] hover:bg-[#2a343c] transition-colors cursor-pointer"
                        >
                            <FolderPlus className="h-4 w-4 text-[#f5c518]" />
                            Kategori Ekle
                        </button>
                    )}
                    {canCreate && (
                        <button
                            type="button"
                            onClick={openCreateArticle}
                            className="inline-flex items-center gap-1.5 rounded-[12px] bg-[#f5c518] px-4 py-2.5 text-[13px] font-bold text-[#0e1518] hover:brightness-105 transition-all cursor-pointer"
                        >
                            <Plus className="h-4 w-4" />
                            Yeni Konu Aç
                        </button>
                    )}
                </div>
            </div>

            {activeTab === 'articles' ? (
                <>
                    {/* Filters */}
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 mb-5 grid grid-cols-1 sm:grid-cols-4 gap-3">
                        <div className="relative sm:col-span-2">
                            <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-[#6c757d]" />
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => {
                                    setPage(1);
                                    setSearch(e.target.value);
                                }}
                                placeholder="Konu başlığı veya özet ara..."
                                className="w-full rounded-[12px] border border-[#2a343c] bg-[#0e1518] pl-10 pr-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder:text-[#6c757d] focus:border-[#f5c518] focus:outline-none transition-colors"
                            />
                        </div>
                        <select
                            value={categoryFilter}
                            onChange={(e) => {
                                setPage(1);
                                setCategoryFilter(e.target.value);
                            }}
                            className="rounded-[12px] border border-[#2a343c] bg-[#0e1518] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] focus:border-[#f5c518] focus:outline-none transition-colors"
                        >
                            <option value="">Tüm Kategoriler</option>
                            {categories.map((cat) => (
                                <option key={cat.id} value={cat.id}>
                                    {cat.name}
                                </option>
                            ))}
                            <option value="uncategorized">Kategorisiz</option>
                        </select>
                        <select
                            value={statusFilter}
                            onChange={(e) => {
                                setPage(1);
                                setStatusFilter(e.target.value);
                            }}
                            className="rounded-[12px] border border-[#2a343c] bg-[#0e1518] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] focus:border-[#f5c518] focus:outline-none transition-colors"
                        >
                            <option value="">Tüm Durumlar</option>
                            <option value="published">Yayında</option>
                            <option value="draft">Taslak</option>
                        </select>
                    </div>

                    {/* Articles Table */}
                    <div className="overflow-hidden rounded-[18px] border border-[#2a343c] bg-[#161e24]">
                        {loading ? (
                            <div className="flex items-center justify-center py-16 text-[#959ca3] text-[13px]">
                                <Loader2 className="h-5 w-5 animate-spin mr-2 text-[#f5c518]" />
                                Yükleniyor...
                            </div>
                        ) : articles.length === 0 ? (
                            <div className="py-16 text-center">
                                <BookOpen className="mx-auto h-10 w-10 text-[#6c757d] mb-3" />
                                <div className="text-[15px] font-semibold text-[#f9f8ff]">Henüz bilgi bankası konusu bulunmuyor</div>
                                <p className="text-[13px] text-[#959ca3] mt-1">
                                    Kullanıcılarınız için rehberler oluşturmak üzere &quot;Yeni Konu Aç&quot; butonunu kullanabilirsiniz.
                                </p>
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-[13px]">
                                    <thead className="border-b border-[#2a343c] bg-[#0e1518]/60 text-[11px] font-semibold uppercase tracking-wider text-[#959ca3]">
                                        <tr>
                                            <th className="px-4 py-3">Konu</th>
                                            <th className="px-4 py-3">Kategori</th>
                                            <th className="px-4 py-3">Durum</th>
                                            <th className="px-4 py-3">Dosya</th>
                                            <th className="px-4 py-3">Okunma</th>
                                            <th className="px-4 py-3">Tarih</th>
                                            <th className="px-4 py-3 text-right">İşlem</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-[#2a343c]/60">
                                        {articles.map((article) => (
                                            <tr key={article.id} className="hover:bg-[#1f2830]/50 transition-colors">
                                                <td className="px-4 py-3.5">
                                                    <div className="flex items-center gap-2 font-semibold text-[#f9f8ff]">
                                                        {article.is_pinned && (
                                                            <Pin className="h-3.5 w-3.5 text-[#f5c518] shrink-0" />
                                                        )}
                                                        <span>{article.title}</span>
                                                    </div>
                                                    {article.summary && (
                                                        <p className="mt-0.5 text-[12px] text-[#959ca3] line-clamp-1">
                                                            {article.summary}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5">
                                                    {article.category ? (
                                                        <span className="inline-flex items-center rounded-[8px] border border-[#2a343c] bg-[#1f2830] px-2.5 py-0.5 text-[11px] font-medium text-[#f9f8ff]">
                                                            {article.category.name}
                                                        </span>
                                                    ) : (
                                                        <span className="text-[12px] text-[#6c757d]">Kategorisiz</span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5">
                                                    {article.is_published ? (
                                                        <span className="inline-flex items-center rounded-full bg-emerald-500/15 border border-emerald-500/30 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300">
                                                            Yayında
                                                        </span>
                                                    ) : (
                                                        <span className="inline-flex items-center rounded-full bg-[#f5c518]/15 border border-[#f5c518]/30 px-2.5 py-0.5 text-[11px] font-semibold text-[#f5c518]">
                                                            Taslak
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 text-[#c7cdd3]">
                                                    <span className="inline-flex items-center gap-1 text-[12px]">
                                                        <Paperclip className="h-3.5 w-3.5 text-[#959ca3]" />
                                                        {article.attachments_count || 0}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3.5 text-[#c7cdd3]">
                                                    <span className="inline-flex items-center gap-1 text-[12px]">
                                                        <Eye className="h-3.5 w-3.5 text-[#959ca3]" />
                                                        {article.view_count || 0}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3.5 text-[12px] text-[#959ca3]">
                                                    {formatKbDate(article.published_at || article.created_at)}
                                                </td>
                                                <td className="px-4 py-3.5 text-right">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        {article.is_published && (
                                                            <a
                                                                href={`/knowledge-base/${article.slug}`}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                title="Kullanıcı Gözüyle Gör"
                                                                className="rounded-[10px] bg-[#1f2830] p-2 text-[#c7cdd3] hover:bg-[#2a343c] hover:text-[#f9f8ff] transition-colors"
                                                            >
                                                                <ExternalLink className="h-4 w-4" />
                                                            </a>
                                                        )}
                                                        {canEdit && (
                                                            <button
                                                                type="button"
                                                                onClick={() => openEditArticle(article)}
                                                                title="Düzenle"
                                                                className="rounded-[10px] bg-[#1f2830] p-2 text-[#f5c518] hover:bg-[#2a343c] transition-colors cursor-pointer"
                                                            >
                                                                <Edit3 className="h-4 w-4" />
                                                            </button>
                                                        )}
                                                        {canDelete && (
                                                            <button
                                                                type="button"
                                                                onClick={() => handleDeleteArticle(article)}
                                                                title="Sil"
                                                                className="rounded-[10px] bg-rose-500/10 p-2 text-rose-400 hover:bg-rose-500/20 transition-colors cursor-pointer"
                                                            >
                                                                <Trash2 className="h-4 w-4" />
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>

                    {meta.last_page > 1 && (
                        <div className="mt-4 flex items-center justify-end gap-2 text-[12px] text-[#959ca3]">
                            <button
                                type="button"
                                disabled={page <= 1}
                                onClick={() => setPage((p) => Math.max(1, p - 1))}
                                className="rounded-[10px] border border-[#2a343c] bg-[#161e24] px-3 py-1.5 hover:bg-[#1f2830] disabled:opacity-40 cursor-pointer"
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
                                className="rounded-[10px] border border-[#2a343c] bg-[#161e24] px-3 py-1.5 hover:bg-[#1f2830] disabled:opacity-40 cursor-pointer"
                            >
                                Sonraki
                            </button>
                        </div>
                    )}
                </>
            ) : (
                /* Categories Tab */
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {categories.map((cat) => {
                        const Icon = getKbCategoryIcon(cat.icon);
                        return (
                            <div
                                key={cat.id}
                                className="rounded-[18px] border border-[#2a343c] bg-[#161e24] p-4 flex flex-col justify-between gap-3"
                            >
                                <div className="flex items-start justify-between gap-3">
                                    <div className="flex items-center gap-3">
                                        <div className="flex h-10 w-10 items-center justify-center rounded-[12px] bg-[#f5c518]/15 border border-[#f5c518]/30 text-[#f5c518]">
                                            <Icon className="h-5 w-5" />
                                        </div>
                                        <div>
                                            <div className="font-semibold text-[#f9f8ff]">{cat.name}</div>
                                            <div className="text-[12px] text-[#959ca3]">
                                                {cat.articles_count || 0} konu · Sıra: {cat.sort_order}
                                            </div>
                                        </div>
                                    </div>
                                    <span
                                        className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                                            cat.is_active
                                                ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30'
                                                : 'bg-[#1f2830] text-[#959ca3] border border-[#2a343c]'
                                        }`}
                                    >
                                        {cat.is_active ? 'Aktif' : 'Pasif'}
                                    </span>
                                </div>
                                {cat.description && (
                                    <p className="text-[12px] text-[#959ca3] leading-relaxed">{cat.description}</p>
                                )}
                                <div className="flex items-center justify-end gap-1.5 border-t border-[#2a343c] pt-2.5">
                                    {canEdit && (
                                        <button
                                            type="button"
                                            onClick={() => openEditCategory(cat)}
                                            className="rounded-[10px] bg-[#1f2830] px-3 py-1.5 text-[12px] font-medium text-[#f5c518] hover:bg-[#2a343c] cursor-pointer"
                                        >
                                            Düzenle
                                        </button>
                                    )}
                                    {canDelete && (
                                        <button
                                            type="button"
                                            onClick={() => handleDeleteCategory(cat)}
                                            className="rounded-[10px] bg-rose-500/10 px-3 py-1.5 text-[12px] font-medium text-rose-400 hover:bg-rose-500/20 cursor-pointer"
                                        >
                                            Sil
                                        </button>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                    {categories.length === 0 && (
                        <div className="col-span-full rounded-[18px] border border-dashed border-[#2a343c] bg-[#161e24]/50 py-12 text-center text-[13px] text-[#959ca3]">
                            Henüz kategori yok. &quot;Kategori Ekle&quot; butonuyla başlayabilirsiniz.
                        </div>
                    )}
                </div>
            )}

            {/* Article Create/Edit Modal */}
            {editorOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-3 sm:p-6 backdrop-blur-sm">
                    <div className="flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-[22px] border border-[#2a343c] bg-[#161e24] shadow-2xl">
                        <div className="flex items-center justify-between border-b border-[#2a343c] px-6 py-4">
                            <div>
                                <h2 className="text-[16px] font-bold text-[#f9f8ff]">
                                    {editingArticle ? 'Konuyu Düzenle' : 'Yeni Bilgi Bankası Konusu'}
                                </h2>
                                <p className="text-[12px] text-[#959ca3]">
                                    Açıklamaya fotoğraf ve video yükleyebilir, alt bölümden indirilebilir dosya ekleyebilirsiniz.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setEditorOpen(false)}
                                className="size-8 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#c7cdd3] flex items-center justify-center cursor-pointer"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>

                        <form onSubmit={handleSaveArticle} className="flex-1 overflow-y-auto p-6 space-y-5">
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                <div className="md:col-span-2">
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Konu Başlığı *
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        value={articleForm.title}
                                        onChange={(e) => setArticleForm((f) => ({ ...f, title: e.target.value }))}
                                        placeholder="Örn: Ses Dosyası MKV İçine Nasıl Eklenir?"
                                        className="w-full rounded-[12px] border border-[#2a343c] bg-[#0e1518] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder:text-[#6c757d] focus:border-[#f5c518] focus:outline-none transition-colors"
                                    />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                        Kategori
                                    </label>
                                    <select
                                        value={articleForm.kb_category_id}
                                        onChange={(e) => setArticleForm((f) => ({ ...f, kb_category_id: e.target.value }))}
                                        className="w-full rounded-[12px] border border-[#2a343c] bg-[#0e1518] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] focus:border-[#f5c518] focus:outline-none transition-colors"
                                    >
                                        <option value="">Kategorisiz</option>
                                        {categories.map((cat) => (
                                            <option key={cat.id} value={cat.id}>
                                                {cat.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            <div>
                                <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                    Kısa Özet (Listede görünür)
                                </label>
                                <input
                                    type="text"
                                    value={articleForm.summary}
                                    onChange={(e) => setArticleForm((f) => ({ ...f, summary: e.target.value }))}
                                    placeholder="Bu rehberde adım adım ne anlatıldığını 1-2 cümleyle özetleyin..."
                                    className="w-full rounded-[12px] border border-[#2a343c] bg-[#0e1518] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] placeholder:text-[#6c757d] focus:border-[#f5c518] focus:outline-none transition-colors"
                                />
                            </div>

                            <div>
                                <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">
                                    Konu Açıklaması (Fotoğraf & Video Destekli) *
                                </label>
                                <KbRichEditor
                                    value={articleForm.content}
                                    onChange={(content) => setArticleForm((f) => ({ ...f, content }))}
                                    notify={notify}
                                />
                            </div>

                            {/* Downloadable Attachments */}
                            <div className="rounded-[16px] border border-[#2a343c] bg-[#0e1518] p-4 space-y-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h3 className="text-[13px] font-semibold text-[#f9f8ff] flex items-center gap-2">
                                            <FileDown className="h-4 w-4 text-[#f5c518]" />
                                            İndirilebilir Dosyalar
                                        </h3>
                                        <p className="text-[12px] text-[#959ca3]">
                                            Kullanıcıların konunun altından indirebileceği araçlar, belgeler veya paketler ekleyin (Maks. 100 MB).
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        disabled={uploadingAttachment}
                                        onClick={() => attachmentInputRef.current?.click()}
                                        className="inline-flex items-center gap-1.5 rounded-[10px] border border-[#f5c518]/35 bg-[#f5c518]/15 px-3 py-1.5 text-[12px] font-semibold text-[#f5c518] hover:bg-[#f5c518]/25 disabled:opacity-50 cursor-pointer"
                                    >
                                        {uploadingAttachment ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Upload className="h-3.5 w-3.5" />
                                        )}
                                        Dosya Ekle
                                    </button>
                                    <input
                                        ref={attachmentInputRef}
                                        type="file"
                                        multiple
                                        className="hidden"
                                        onChange={(e) => {
                                            handleAttachmentFilesSelected(e.target.files);
                                            e.target.value = '';
                                        }}
                                    />
                                </div>

                                {(attachments.length > 0 || pendingFiles.length > 0) ? (
                                    <div className="space-y-2">
                                        {attachments.map((att) => (
                                            <div
                                                key={att.id}
                                                className="flex items-center justify-between gap-3 rounded-[12px] border border-[#2a343c] bg-[#161e24] px-3 py-2 text-[12px]"
                                            >
                                                <div className="flex items-center gap-2.5 min-w-0">
                                                    <Download className="h-4 w-4 text-[#f5c518] shrink-0" />
                                                    <div className="min-w-0">
                                                        <div className="truncate font-medium text-[#f9f8ff]">{att.title}</div>
                                                        <div className="text-[#959ca3]">
                                                            {att.original_name} · {formatKbBytes(att.size)} · {att.download_count || 0} indirme
                                                        </div>
                                                    </div>
                                                </div>
                                                {canDelete && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleDeleteAttachment(att.id)}
                                                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-rose-400 cursor-pointer"
                                                    >
                                                        <Trash2 className="h-4 w-4" />
                                                    </button>
                                                )}
                                            </div>
                                        ))}
                                        {pendingFiles.map((pf, idx) => (
                                            <div
                                                key={idx}
                                                className="flex items-center justify-between gap-3 rounded-[12px] border border-[#f5c518]/30 bg-[#f5c518]/5 px-3 py-2 text-[12px]"
                                            >
                                                <div className="flex items-center gap-2.5 min-w-0 flex-1">
                                                    <Paperclip className="h-4 w-4 text-[#f5c518] shrink-0" />
                                                    <input
                                                        type="text"
                                                        value={pf.title}
                                                        onChange={(e) =>
                                                            setPendingFiles((prev) =>
                                                                prev.map((item, i) =>
                                                                    i === idx ? { ...item, title: e.target.value } : item,
                                                                ),
                                                            )
                                                        }
                                                        className="w-full rounded-[8px] bg-[#161e24] px-2.5 py-1 text-[#f9f8ff] border border-[#2a343c] focus:outline-none"
                                                    />
                                                    <span className="shrink-0 text-[#959ca3]">{formatKbBytes(pf.file.size)}</span>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setPendingFiles((prev) => prev.filter((_, i) => i !== idx))
                                                    }
                                                    className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-rose-400 cursor-pointer"
                                                >
                                                    <X className="h-4 w-4" />
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <div className="rounded-[12px] border border-dashed border-[#2a343c] py-4 text-center text-[12px] text-[#6c757d]">
                                        Henüz indirilebilir dosya eklenmedi.
                                    </div>
                                )}
                            </div>

                            {/* Options */}
                            <div className="flex flex-wrap items-center gap-6 rounded-[14px] border border-[#2a343c] bg-[#0e1518] px-4 py-3 text-[13px]">
                                <label className="inline-flex items-center gap-2 cursor-pointer text-[#f9f8ff]">
                                    <input
                                        type="checkbox"
                                        checked={articleForm.is_published}
                                        onChange={(e) =>
                                            setArticleForm((f) => ({ ...f, is_published: e.target.checked }))
                                        }
                                        className="accent-[#f5c518] size-4"
                                    />
                                    Yayında (Kullanıcılar görebilsin)
                                </label>
                                <label className="inline-flex items-center gap-2 cursor-pointer text-[#f9f8ff]">
                                    <input
                                        type="checkbox"
                                        checked={articleForm.is_pinned}
                                        onChange={(e) =>
                                            setArticleForm((f) => ({ ...f, is_pinned: e.target.checked }))
                                        }
                                        className="accent-[#f5c518] size-4"
                                    />
                                    Sabitlenmiş Rehber (Üstte göster)
                                </label>
                                <div className="flex items-center gap-2 ml-auto">
                                    <span className="text-[12px] text-[#959ca3]">Sıra:</span>
                                    <input
                                        type="number"
                                        min="0"
                                        value={articleForm.sort_order}
                                        onChange={(e) =>
                                            setArticleForm((f) => ({ ...f, sort_order: Number(e.target.value) || 0 }))
                                        }
                                        className="w-20 rounded-[10px] border border-[#2a343c] bg-[#161e24] px-2.5 py-1 text-[12px] text-[#f9f8ff] focus:outline-none"
                                    />
                                </div>
                            </div>

                            <div className="flex items-center justify-end gap-2.5 border-t border-[#2a343c] pt-4">
                                <button
                                    type="button"
                                    onClick={() => setEditorOpen(false)}
                                    className="rounded-[12px] bg-[#1f2830] hover:bg-[#2a343c] px-4 py-2.5 text-[13px] font-medium text-[#c7cdd3] cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingArticle}
                                    className="inline-flex items-center gap-2 rounded-[12px] bg-[#f5c518] px-5 py-2.5 text-[13px] font-bold text-[#0e1518] hover:brightness-105 disabled:opacity-50 cursor-pointer"
                                >
                                    {savingArticle && <Loader2 className="h-4 w-4 animate-spin" />}
                                    {editingArticle ? 'Değişiklikleri Kaydet' : 'Konuyu Yayınla'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Category Modal */}
            {categoryModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4 backdrop-blur-sm">
                    <div className="w-full max-w-lg rounded-[22px] border border-[#2a343c] bg-[#161e24] shadow-2xl overflow-hidden">
                        <div className="flex items-center justify-between border-b border-[#2a343c] px-6 py-4">
                            <h2 className="text-[16px] font-bold text-[#f9f8ff]">
                                {editingCategory ? 'Kategoriyi Düzenle' : 'Yeni Kategori'}
                            </h2>
                            <button
                                type="button"
                                onClick={() => setCategoryModalOpen(false)}
                                className="size-8 rounded-[10px] bg-[#1f2830] hover:bg-[#2a343c] text-[#c7cdd3] flex items-center justify-center cursor-pointer"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>
                        <form onSubmit={handleSaveCategory} className="p-6 space-y-4">
                            <div>
                                <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">Kategori Adı *</label>
                                <input
                                    type="text"
                                    required
                                    value={categoryForm.name}
                                    onChange={(e) => setCategoryForm((f) => ({ ...f, name: e.target.value }))}
                                    placeholder="Örn: Ses Senkronizasyonu"
                                    className="w-full rounded-[12px] border border-[#2a343c] bg-[#0e1518] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] focus:border-[#f5c518] focus:outline-none"
                                />
                            </div>
                            <div>
                                <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">Açıklama</label>
                                <textarea
                                    rows={2}
                                    value={categoryForm.description}
                                    onChange={(e) => setCategoryForm((f) => ({ ...f, description: e.target.value }))}
                                    placeholder="Bu kategoride hangi rehberlerin yer aldığını kısaca açıklayın..."
                                    className="w-full rounded-[12px] border border-[#2a343c] bg-[#0e1518] px-3.5 py-2.5 text-[13px] text-[#f9f8ff] focus:border-[#f5c518] focus:outline-none"
                                />
                            </div>
                            <div>
                                <label className="block text-[12px] font-semibold text-[#c7cdd3] mb-1.5">İkon</label>
                                <div className="grid grid-cols-5 gap-2">
                                    {KB_CATEGORY_ICONS.map((item) => {
                                        const Icon = item.icon;
                                        const selected = categoryForm.icon === item.key;
                                        return (
                                            <button
                                                key={item.key}
                                                type="button"
                                                onClick={() => setCategoryForm((f) => ({ ...f, icon: item.key }))}
                                                title={item.label}
                                                className={`flex flex-col items-center gap-1 rounded-[12px] border p-2 text-[10px] transition-colors cursor-pointer ${
                                                    selected
                                                        ? 'border-[#f5c518] bg-[#f5c518]/15 text-[#f5c518]'
                                                        : 'border-[#2a343c] bg-[#0e1518] text-[#959ca3] hover:text-[#f9f8ff]'
                                                }`}
                                            >
                                                <Icon className="h-4 w-4" />
                                                <span className="truncate w-full text-center">{item.label.split(' ')[0]}</span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="flex items-center justify-between gap-4 pt-1">
                                <label className="inline-flex items-center gap-2 text-[13px] text-[#f9f8ff] cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={categoryForm.is_active}
                                        onChange={(e) =>
                                            setCategoryForm((f) => ({ ...f, is_active: e.target.checked }))
                                        }
                                        className="accent-[#f5c518] size-4"
                                    />
                                    Aktif
                                </label>
                                <div className="flex items-center gap-2">
                                    <span className="text-[12px] text-[#959ca3]">Sıra:</span>
                                    <input
                                        type="number"
                                        min="0"
                                        value={categoryForm.sort_order}
                                        onChange={(e) =>
                                            setCategoryForm((f) => ({ ...f, sort_order: Number(e.target.value) || 0 }))
                                        }
                                        className="w-20 rounded-[10px] border border-[#2a343c] bg-[#0e1518] px-2.5 py-1 text-[12px] text-[#f9f8ff]"
                                    />
                                </div>
                            </div>
                            <div className="flex justify-end gap-2.5 border-t border-[#2a343c] pt-4">
                                <button
                                    type="button"
                                    onClick={() => setCategoryModalOpen(false)}
                                    className="rounded-[12px] bg-[#1f2830] hover:bg-[#2a343c] px-4 py-2.5 text-[13px] font-medium text-[#c7cdd3] cursor-pointer"
                                >
                                    İptal
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingCategory}
                                    className="inline-flex items-center gap-2 rounded-[12px] bg-[#f5c518] px-4 py-2.5 text-[13px] font-bold text-[#0e1518] hover:brightness-105 disabled:opacity-50 cursor-pointer"
                                >
                                    {savingCategory && <Loader2 className="h-4 w-4 animate-spin" />}
                                    Kaydet
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
