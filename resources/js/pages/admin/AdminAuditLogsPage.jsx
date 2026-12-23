import React, { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import {
    Search,
    X,
    Eye,
    ChevronLeft,
    ChevronRight,
    RotateCcw,
    FileDiff,
    Clock,
    Globe,
    User,
} from 'lucide-react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';
import { formatJson, getActionBadgeClass, summarizeAuditLog } from '../../lib/auditLogFormat';
import { useEscapeKey } from '../../hooks/useEscapeKey';

export default function AdminAuditLogsPage() {
    const { notify } = useApp();
    const [searchParams, setSearchParams] = useSearchParams();
    const userIdFilter = searchParams.get('user_id') || '';

    const [logs, setLogs] = useState([]);
    const [loading, setLoading] = useState(true);
    const [page, setPage] = useState(1);
    const [pagination, setPagination] = useState({
        current_page: 1,
        last_page: 1,
        total: 0,
        from: 0,
        to: 0,
    });

    const [filterOptions, setFilterOptions] = useState({
        actors: [],
        modules: [],
        actions: [],
    });

    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [actorId, setActorId] = useState('');
    const [moduleFilter, setModuleFilter] = useState('');
    const [actionFilter, setActionFilter] = useState('');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');

    const [selectedLog, setSelectedLog] = useState(null);
    useEscapeKey(Boolean(selectedLog), () => setSelectedLog(null));

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(search);
            setPage(1);
        }, 300);
        return () => clearTimeout(timer);
    }, [search]);

    useEffect(() => {
        let mounted = true;
        api.get('/admin/audit-logs/filters')
            .then((res) => {
                if (!mounted) return;
                setFilterOptions({
                    actors: Array.isArray(res?.actors) ? res.actors : [],
                    modules: Array.isArray(res?.modules) ? res.modules : [],
                    actions: Array.isArray(res?.actions) ? res.actions : [],
                });
            })
            .catch(() => {
                // ignore filter metadata errors
            });
        return () => {
            mounted = false;
        };
    }, []);

    const loadLogs = useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            params.set('page', String(page));
            if (userIdFilter) params.set('user_id', userIdFilter);
            if (debouncedSearch.trim()) params.set('search', debouncedSearch.trim());
            if (actorId) params.set('actor_id', actorId);
            if (moduleFilter) params.set('module', moduleFilter);
            if (actionFilter) params.set('action', actionFilter);
            if (dateFrom) params.set('date_from', dateFrom);
            if (dateTo) params.set('date_to', dateTo);

            const res = await api.get(`/admin/audit-logs?${params.toString()}`);
            const paginated = res?.logs && typeof res.logs === 'object' && !Array.isArray(res.logs) ? res.logs : res;
            const list = Array.isArray(paginated?.data) ? paginated.data : Array.isArray(res?.data) ? res.data : [];

            setLogs(list);
            setPagination({
                current_page: Number(paginated?.current_page ?? 1),
                last_page: Number(paginated?.last_page ?? 1),
                total: Number(paginated?.total ?? list.length),
                from: Number(paginated?.from ?? (list.length ? 1 : 0)),
                to: Number(paginated?.to ?? list.length),
            });
        } catch (err) {
            notify(err.message || 'Denetim kayıtları yüklenemedi.', 'error');
        } finally {
            setLoading(false);
        }
    }, [page, userIdFilter, debouncedSearch, actorId, moduleFilter, actionFilter, dateFrom, dateTo, notify]);

    useEffect(() => {
        loadLogs();
    }, [loadLogs]);

    const clearUserIdFilter = () => {
        const next = new URLSearchParams(searchParams);
        next.delete('user_id');
        setSearchParams(next);
        setPage(1);
    };

    const resetFilters = () => {
        setSearch('');
        setDebouncedSearch('');
        setActorId('');
        setModuleFilter('');
        setActionFilter('');
        setDateFrom('');
        setDateTo('');
        if (userIdFilter) {
            const next = new URLSearchParams(searchParams);
            next.delete('user_id');
            setSearchParams(next);
        }
        setPage(1);
    };

    const hasActiveFilters = Boolean(
        userIdFilter || search || actorId || moduleFilter || actionFilter || dateFrom || dateTo
    );

    return (
        <AdminLayout
            title="Denetim Kayıtları"
            subtitle="Kullanıcı ve yönetici işlemlerini, şifre/e-posta değişikliklerini, yetki ve erişim kayıtlarını inceleyin"
        >
            {/* Filters */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-4 flex flex-col gap-3">
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3">
                    <div className="relative lg:col-span-2">
                        <Search className="size-4 text-[#959ca3] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="İşlem, e-posta, hedef ID, IP veya içerik ara..."
                            className="w-full bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] pl-10 pr-9 py-2 text-[13px] text-[#f9f8ff] placeholder-[#6c757d] outline-none"
                        />
                        {search && (
                            <button
                                type="button"
                                onClick={() => setSearch('')}
                                className="absolute right-3 top-1/2 -translate-y-1/2 text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-4" />
                            </button>
                        )}
                    </div>

                    <select
                        value={actorId}
                        onChange={(e) => {
                            setActorId(e.target.value);
                            setPage(1);
                        }}
                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none cursor-pointer"
                    >
                        <option value="">Tüm Aktörler (Üye & Yönetici)</option>
                        {filterOptions.actors.map((a) => (
                            <option key={a.id ?? a.actor_id} value={a.id ?? a.actor_id}>
                                {a.name ?? a.actor_name}
                            </option>
                        ))}
                    </select>

                    <select
                        value={moduleFilter}
                        onChange={(e) => {
                            setModuleFilter(e.target.value);
                            setPage(1);
                        }}
                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none cursor-pointer"
                    >
                        <option value="">Tüm Modüller</option>
                        {filterOptions.modules.map((m) => (
                            <option key={m} value={m}>
                                {m}
                            </option>
                        ))}
                    </select>

                    <select
                        value={actionFilter}
                        onChange={(e) => {
                            setActionFilter(e.target.value);
                            setPage(1);
                        }}
                        className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-3 py-2 text-[13px] text-[#f9f8ff] outline-none cursor-pointer"
                    >
                        <option value="">Tüm İşlemler</option>
                        {filterOptions.actions.map((act) => (
                            <option key={act} value={act}>
                                {act}
                            </option>
                        ))}
                    </select>

                    <div className="flex items-center gap-2">
                        {hasActiveFilters && (
                            <button
                                type="button"
                                onClick={resetFilters}
                                className="w-full inline-flex items-center justify-center gap-1.5 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] text-[12px] font-semibold px-3 py-2 rounded-[12px] cursor-pointer"
                            >
                                <RotateCcw className="size-3.5" /> Temizle
                            </button>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <div className="flex flex-wrap items-center gap-2 text-[12px]">
                        <span className="text-[#959ca3]">Tarih Aralığı:</span>
                        <input
                            type="date"
                            value={dateFrom}
                            onChange={(e) => {
                                setDateFrom(e.target.value);
                                setPage(1);
                            }}
                            className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] outline-none"
                        />
                        <span className="text-[#6c757d]">—</span>
                        <input
                            type="date"
                            value={dateTo}
                            onChange={(e) => {
                                setDateTo(e.target.value);
                                setPage(1);
                            }}
                            className="bg-[#0e1518] border border-[#2a343c] focus:border-[#f5c518] rounded-[10px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] outline-none"
                        />
                        {userIdFilter && (
                            <span className="inline-flex items-center gap-1.5 bg-[#f5c518]/15 text-[#f5c518] border border-[#f5c518]/30 rounded-[8px] px-2.5 py-1 text-[11px] font-semibold">
                                Kullanıcı Filtresi: #{userIdFilter}
                                <button
                                    type="button"
                                    onClick={clearUserIdFilter}
                                    className="hover:text-white cursor-pointer"
                                    aria-label="Kullanıcı filtresini kaldır"
                                >
                                    <X className="size-3" />
                                </button>
                            </span>
                        )}
                    </div>

                    <span className="text-[12px] text-[#959ca3]">
                        Toplam <strong className="text-[#f9f8ff]">{pagination.total}</strong> kayıt
                    </span>
                </div>
            </div>

            {/* Table */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                <table className="w-full text-left border-collapse">
                    <thead>
                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                            <th className="py-3.5 px-4 font-semibold">Tarih</th>
                            <th className="py-3.5 px-4 font-semibold">Aktör</th>
                            <th className="py-3.5 px-4 font-semibold">Modül</th>
                            <th className="py-3.5 px-4 font-semibold">İşlem</th>
                            <th className="py-3.5 px-4 font-semibold">Hedef</th>
                            <th className="py-3.5 px-4 font-semibold">IP Adresi</th>
                            <th className="py-3.5 px-4 font-semibold text-right">Detay</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                        {loading ? (
                            <tr>
                                <td colSpan={7} className="py-10 text-center text-[#959ca3]">
                                    Denetim kayıtları yükleniyor...
                                </td>
                            </tr>
                        ) : logs.length === 0 ? (
                            <tr>
                                <td colSpan={7} className="py-10 text-center text-[#959ca3]">
                                    Kriterlere uygun denetim kaydı bulunamadı.
                                </td>
                            </tr>
                        ) : (
                            logs.map((log) => (
                                <tr key={log.id} className="hover:bg-[#1f2830]/50">
                                    <td className="py-3 px-4 text-[12px] text-[#959ca3] whitespace-nowrap">
                                        {log.created_at
                                            ? new Date(log.created_at).toLocaleString('tr-TR')
                                            : '—'}
                                    </td>
                                    <td className="py-3 px-4">
                                        <div className="flex flex-col">
                                            <span className="font-semibold text-[#f9f8ff]">
                                                {log.actor_name || log.actor?.name || 'Sistem'}
                                            </span>
                                            {log.actor_id && (
                                                <span className="text-[11px] text-[#6c757d]">ID: #{log.actor_id}</span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="py-3 px-4">
                                        <span className="bg-[#1f2830] text-[#f9f8ff] text-[11px] font-mono px-2 py-0.5 rounded-[6px]">
                                            {log.module || '—'}
                                        </span>
                                    </td>
                                    <td className="py-3 px-4">
                                        <div className="flex flex-col gap-1">
                                            <span
                                                className={`self-start text-[11px] font-bold px-2.5 py-0.5 rounded-[6px] font-mono ${getActionBadgeClass(
                                                    log.action
                                                )}`}
                                            >
                                                {log.action}
                                            </span>
                                            {summarizeAuditLog(log) && (
                                                <span className="text-[11px] text-[#959ca3] max-w-xs truncate" title={summarizeAuditLog(log)}>
                                                    {summarizeAuditLog(log)}
                                                </span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="py-3 px-4 text-[12px] text-[#959ca3]">
                                        {log.target_type || log.target_id ? (
                                            <span className="font-mono">
                                                {log.target_type ? log.target_type.split('\\').pop() : ''}
                                                {log.target_id ? ` #${log.target_id}` : ''}
                                            </span>
                                        ) : (
                                            '—'
                                        )}
                                    </td>
                                    <td className="py-3 px-4 text-[12px] font-mono text-[#959ca3]">
                                        {log.ip_address || '—'}
                                    </td>
                                    <td className="py-3 px-4 text-right">
                                        <button
                                            type="button"
                                            onClick={() => setSelectedLog(log)}
                                            className="inline-flex items-center gap-1 bg-[#1f2830] hover:bg-[#2a343c] text-[#f9f8ff] font-semibold text-[12px] px-3 py-1.5 rounded-[10px] cursor-pointer"
                                        >
                                            <Eye className="size-3.5 text-[#f5c518]" /> İncele
                                        </button>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>

            {/* Pagination */}
            {pagination.last_page > 1 && (
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-[12px] text-[#959ca3]">
                    <span>
                        {pagination.from || 0}–{pagination.to || 0} / {pagination.total} kayıt gösteriliyor
                    </span>
                    <div className="flex items-center gap-1.5">
                        <button
                            type="button"
                            disabled={pagination.current_page <= 1 || loading}
                            onClick={() => setPage((p) => Math.max(1, p - 1))}
                            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[#f9f8ff] disabled:opacity-40 disabled:cursor-not-allowed hover:border-[#f5c518] cursor-pointer"
                        >
                            <ChevronLeft className="size-3.5" /> Önceki
                        </button>
                        {Array.from({ length: pagination.last_page }, (_, idx) => idx + 1)
                            .filter(
                                (p) =>
                                    p === 1 ||
                                    p === pagination.last_page ||
                                    Math.abs(p - pagination.current_page) <= 1
                            )
                            .reduce((acc, p, i, arr) => {
                                if (i > 0 && p - arr[i - 1] > 1) acc.push(`gap-${p}`);
                                acc.push(p);
                                return acc;
                            }, [])
                            .map((item) =>
                                typeof item === 'string' ? (
                                    <span key={item} className="px-1.5 text-[#6c757d]">
                                        …
                                    </span>
                                ) : (
                                    <button
                                        key={item}
                                        type="button"
                                        disabled={loading}
                                        onClick={() => setPage(item)}
                                        className={`min-w-[34px] h-[34px] px-2 rounded-[10px] border text-[12px] font-semibold cursor-pointer ${
                                            item === pagination.current_page
                                                ? 'bg-[#f5c518] border-[#f5c518] text-[#0e1518]'
                                                : 'bg-[#161e24] border-[#2a343c] text-[#f9f8ff] hover:border-[#f5c518]'
                                        }`}
                                    >
                                        {item}
                                    </button>
                                )
                            )}
                        <button
                            type="button"
                            disabled={pagination.current_page >= pagination.last_page || loading}
                            onClick={() => setPage((p) => Math.min(pagination.last_page, p + 1))}
                            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-[10px] bg-[#161e24] border border-[#2a343c] text-[#f9f8ff] disabled:opacity-40 disabled:cursor-not-allowed hover:border-[#f5c518] cursor-pointer"
                        >
                            Sonraki <ChevronRight className="size-3.5" />
                        </button>
                    </div>
                </div>
            )}

            {/* Detail / JSON Diff Modal */}
            {selectedLog && (
                <div className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
                    <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] max-w-4xl w-full max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-[#2a343c]">
                            <div className="flex items-center gap-2.5">
                                <FileDiff className="size-5 text-[#f5c518]" />
                                <div>
                                    <h3 className="font-bold text-[16px] text-[#f9f8ff]">
                                        Denetim Kaydı #{selectedLog.id}
                                    </h3>
                                    <span className="text-[12px] font-mono text-[#959ca3]">
                                        {selectedLog.module} • {selectedLog.action}
                                    </span>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => setSelectedLog(null)}
                                className="text-[#959ca3] hover:text-[#f9f8ff] cursor-pointer"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="p-6 overflow-y-auto flex flex-col gap-5">
                            {/* Summary Meta */}
                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3 flex items-center gap-2.5">
                                    <User className="size-4 text-[#f5c518] shrink-0" />
                                    <div className="flex flex-col min-w-0">
                                        <span className="text-[11px] text-[#959ca3]">Aktör</span>
                                        <span className="text-[13px] font-semibold text-[#f9f8ff] truncate">
                                            {selectedLog.actor_name || selectedLog.actor?.name || 'Sistem'}
                                        </span>
                                    </div>
                                </div>

                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3 flex items-center gap-2.5">
                                    <Globe className="size-4 text-[#f5c518] shrink-0" />
                                    <div className="flex flex-col min-w-0">
                                        <span className="text-[11px] text-[#959ca3]">IP Adresi</span>
                                        <span className="text-[13px] font-mono text-[#f9f8ff] truncate">
                                            {selectedLog.ip_address || '—'}
                                        </span>
                                    </div>
                                </div>

                                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[12px] p-3 flex items-center gap-2.5">
                                    <Clock className="size-4 text-[#f5c518] shrink-0" />
                                    <div className="flex flex-col min-w-0">
                                        <span className="text-[11px] text-[#959ca3]">Zaman</span>
                                        <span className="text-[13px] text-[#f9f8ff] truncate">
                                            {selectedLog.created_at
                                                ? new Date(selectedLog.created_at).toLocaleString('tr-TR')
                                                : '—'}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            {/* Old vs New Values */}
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div className="flex flex-col gap-1.5">
                                    <span className="text-[12px] font-bold text-red-400">
                                        Eski Değerler (old_values)
                                    </span>
                                    <pre className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-4 text-[12px] font-mono text-[#f9f8ff] overflow-x-auto max-h-72">
                                        {formatJson(selectedLog.old_values)}
                                    </pre>
                                </div>
                                <div className="flex flex-col gap-1.5">
                                    <span className="text-[12px] font-bold text-emerald-400">
                                        Yeni Değerler (new_values)
                                    </span>
                                    <pre className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-4 text-[12px] font-mono text-[#f9f8ff] overflow-x-auto max-h-72">
                                        {formatJson(selectedLog.new_values)}
                                    </pre>
                                </div>
                            </div>

                            {/* Metadata & User Agent */}
                            {(selectedLog.metadata || selectedLog.user_agent) && (
                                <div className="flex flex-col gap-3 pt-2 border-t border-[#2a343c]">
                                    {selectedLog.metadata && (
                                        <div className="flex flex-col gap-1.5">
                                            <span className="text-[12px] font-bold text-[#959ca3]">
                                                Ek Meta Veriler (metadata)
                                            </span>
                                            <pre className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-4 text-[12px] font-mono text-[#959ca3] overflow-x-auto max-h-48">
                                                {formatJson(selectedLog.metadata)}
                                            </pre>
                                        </div>
                                    )}
                                    {selectedLog.user_agent && (
                                        <div className="flex flex-col gap-1">
                                            <span className="text-[11px] font-semibold text-[#959ca3]">User-Agent</span>
                                            <span className="text-[11px] font-mono text-[#6c757d] break-all">
                                                {selectedLog.user_agent}
                                            </span>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>

                        <div className="px-6 py-4 border-t border-[#2a343c] flex justify-end">
                            <button
                                type="button"
                                onClick={() => setSelectedLog(null)}
                                className="bg-[#1f2830] text-[#f9f8ff] font-medium text-[13px] px-4 py-2 rounded-[12px] cursor-pointer"
                            >
                                Kapat
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
