import React, { useCallback, useEffect, useState } from 'react';
import { Plus, Pencil, Trash2, X, PlugZap, Loader2, Server, ShieldCheck, ArrowRightLeft } from 'lucide-react';
import AdminLayout from './AdminLayout';
import StorageTransfers from '../../components/StorageTransfers';
import { api } from '../../lib/api';
import { Link } from 'react-router-dom';
import { usePolling } from '../../lib/usePolling';
import { useApp } from '../../context/AppContext';
import { usePermission } from '../../hooks/usePermission';

const DRIVER_META = {
    ftp: { label: 'FTP', defaultPort: 21, hostPlaceholder: 'ftp.ornek.com', userLabel: 'Kullanıcı Adı', passLabel: 'Şifre' },
    ftps: { label: 'FTPS', defaultPort: 21, hostPlaceholder: 'ftps.ornek.com', userLabel: 'Kullanıcı Adı', passLabel: 'Şifre' },
    webdav: { label: 'WebDAV', defaultPort: 443, hostPlaceholder: 'https://dav.ornek.com/remote.php/webdav', userLabel: 'Kullanıcı Adı', passLabel: 'Şifre' },
    s3: { label: 'S3 / RustFS', defaultPort: 9000, hostPlaceholder: 'https://rustfs.ornek.com:9000', userLabel: 'Access Key', passLabel: 'Secret Key' },
};

const EMPTY_FORM = {
    name: '',
    driver: 's3',
    host: '',
    port: '',
    username: '',
    password: '',
    bucket: '',
    region: 'us-east-1',
    base_path: '',
    public_url: '',
    use_path_style: true,
    verify_ssl: true,
    is_active: true,
};

const AUDIT_LABELS = { missing: 'Eksik dosya', unavailable: 'Depolamaya ulaşılamadı', unverified: 'Harici bağlantı doğrulanamadı' };
const AUDIT_STATUS = { running: 'Taranıyor', completed: 'Tamamlandı', failed: 'Tarama tamamlanamadı' };

export default function AdminStoragePage() {
    const { notify } = useApp();
    const { hasPermission, hasAnyPermission } = usePermission();
    const canManageStorage = hasPermission('storage.manage');
    const canTestStorage = hasPermission('storage.test');
    const canTransfer = hasAnyPermission(['storage.transfers.view', 'storage.transfers.manage']);
    const canAuditStorage = hasPermission('jobs.storage_audit');
    const [servers, setServers] = useState([]);
    const [audit, setAudit] = useState(null);
    const [auditStarting, setAuditStarting] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const [transferOpen, setTransferOpen] = useState(false);
    const [editingId, setEditingId] = useState(null);
    const [editingHasPassword, setEditingHasPassword] = useState(false);
    const [form, setForm] = useState(EMPTY_FORM);
    const [testingId, setTestingId] = useState(null);
    const [corsLoadingId, setCorsLoadingId] = useState(null);

    const loadServers = useCallback(() => {
        api.get('/admin/storage-servers').then((res) => setServers(res.data || [])).catch(() => {});
    }, []);

    const loadAudit = async () => {
        try {
            const res = await api.get('/admin/storage-audit');
            setAudit(res.data);
        } catch {
            // Keep the last report during transient errors.
        }
    };

    useEffect(() => {
        loadServers();
        loadAudit();
    }, []);

    usePolling(loadAudit, audit?.status === 'running' ? 3000 : 15000);

    const startAudit = async () => {
        setAuditStarting(true);
        try {
            const res = await api.post('/admin/storage-audit');
            setAudit(res.data);
        } catch (error) {
            notify(error.message, 'error');
        } finally {
            setAuditStarting(false);
        }
    };

    const openCreate = () => {
        setEditingId(null);
        setEditingHasPassword(false);
        setForm(EMPTY_FORM);
        setModalOpen(true);
    };

    const openEdit = (server) => {
        setEditingId(server.id);
        setEditingHasPassword(Boolean(server.has_password));
        setForm({
            name: server.name || '',
            driver: server.driver || 's3',
            host: server.host || '',
            port: server.port || '',
            username: server.username || '',
            password: '',
            bucket: server.bucket || '',
            region: server.region || 'us-east-1',
            base_path: server.base_path || '',
            public_url: server.public_url || '',
            use_path_style: Boolean(server.use_path_style),
            verify_ssl: Boolean(server.verify_ssl),
            is_active: Boolean(server.is_active),
        });
        setModalOpen(true);
    };

    const handleSave = async (e) => {
        e.preventDefault();
        try {
            const payload = {
                ...form,
                port: form.port ? Number(form.port) : null,
            };
            if (editingId) {
                await api.put(`/admin/storage-servers/${editingId}`, payload);
                notify('Depolama sunucusu güncellendi.');
            } else {
                const res = await api.post('/admin/storage-servers', payload);
                notify(res.message || 'Depolama sunucusu eklendi.', res.cors?.ok === false ? 'error' : 'success');
            }
            setModalOpen(false);
            loadServers();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleToggleActive = async (server) => {
        try {
            await api.put(`/admin/storage-servers/${server.id}`, { is_active: !server.is_active });
            notify(`Sunucu ${!server.is_active ? 'aktif edildi' : 'pasife alındı'}.`);
            loadServers();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const handleTest = async (server) => {
        setTestingId(server.id);
        try {
            const res = await api.post(`/admin/storage-servers/${server.id}/test`);
            notify(res.message || 'Bağlantı başarılı.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setTestingId(null);
        }
    };

    const handleConfigureCors = async (server) => {
        setCorsLoadingId(server.id);
        try {
            const res = await api.post(`/admin/storage-servers/${server.id}/cors`);
            notify(res.message || 'CORS yapılandırması uygulandı.');
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            setCorsLoadingId(null);
        }
    };

    const handleDelete = async (server) => {
        if (!confirm(`'${server.name}' sunucusunu silmek istediğinize emin misiniz?`)) return;
        try {
            await api.delete(`/admin/storage-servers/${server.id}`);
            notify('Depolama sunucusu silindi.');
            loadServers();
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    const meta = DRIVER_META[form.driver] || DRIVER_META.s3;
    const activeCount = servers.filter((s) => s.is_active).length;

    return (
        <AdminLayout
            title="Depolama Sunucuları"
            subtitle="FTP, FTPS, WebDAV ve S3 (RustFS destekli) harici sunucularını yönetin; yüklemeler aktif sunuculara rastgele dağıtılır"
        >
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div className="text-[13px] text-[#959ca3]">
                    Toplam <span className="text-[#f9f8ff] font-semibold">{servers.length}</span> sunucu •{' '}
                    <span className="text-[#f5c518] font-semibold">{activeCount}</span> aktif
                    {activeCount === 0 && (
                        <span className="ml-2 text-[12px] text-[#f59e0b]">
                            (Aktif harici sunucu yoksa dosyalar yerel diske kaydedilir.)
                        </span>
                    )}
                </div>
                <div className="flex flex-wrap gap-2">
                    {canTransfer && (
                        <button
                            type="button"
                            onClick={() => setTransferOpen(true)}
                            className="flex items-center gap-2 rounded-[14px] bg-[#263038] px-4 py-2.5 text-[13px] font-semibold text-[#f9f8ff] hover:bg-[#35424c] cursor-pointer"
                        >
                            <ArrowRightLeft className="size-4" />
                            Depolama Transferi
                        </button>
                    )}
                    {canManageStorage && (
                        <button
                            type="button"
                            onClick={openCreate}
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[13px] px-5 py-2.5 rounded-[14px] flex items-center gap-2 cursor-pointer"
                        >
                            <Plus className="size-4" />
                            Yeni Sunucu Ekle
                        </button>
                    )}
                </div>
            </div>

            {canTransfer && (
                <StorageTransfers servers={servers} refreshServers={loadServers} open={transferOpen} onClose={() => setTransferOpen(false)} />
            )}

            <section className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5">
                <div className="flex flex-wrap justify-between items-center gap-3">
                    <h2 className="font-semibold text-[#f9f8ff]">Dosya doğrulama raporu</h2>
                    {canAuditStorage && (
                        <button type="button" onClick={startAudit} disabled={auditStarting || audit?.status === 'running'}
                            className="bg-[#263038] text-[#f9f8ff] rounded-[10px] px-3 py-2 text-[13px] disabled:opacity-50 cursor-pointer">
                            Depolamayı tara
                        </button>
                    )}
                </div>
                {!audit && <p className="mt-2 text-[13px] text-[#959ca3]">Henüz tarama sonucu yok.</p>}
                {audit && (
                    <>
                        <p className="mt-2 text-[13px] text-[#959ca3]">
                            {AUDIT_STATUS[audit.status]} • {audit.checked} dosya kontrol edildi • {audit.missing} eksik • {audit.unavailable} bağlantı hatası • {audit.unverified} doğrulanamayan bağlantı
                            {audit.updated_at && ' • ' + new Date(audit.updated_at * 1000).toLocaleString('tr-TR')}
                        </p>
                        {audit.issues.length < audit.missing + audit.unavailable + audit.unverified && (
                            <p className="text-[12px] text-[#959ca3]">İlk {audit.issues.length} kayıt gösteriliyor.</p>
                        )}
                        <ul className="max-h-80 overflow-y-auto mt-2">
                            {audit.issues.map((issue, index) => (
                                <li key={index} className="border-t border-[#2a343c] py-2 text-[13px] break-all">
                                    <span className="text-[#f9f8ff]">{issue.file_name}</span>
                                    <span className="text-[#959ca3]"> • {issue.kind === 'subtitle' ? 'Altyazı' : 'Ses'} • {issue.server || 'Yerel disk'} • {AUDIT_LABELS[issue.problem]}</span>
                                    {issue.media_id && <Link to={'/admin/media?tracks=' + issue.media_id} className="ml-2 text-[#f5c518] hover:underline">{issue.title || 'İçeriği aç'}</Link>}
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </section>
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                {servers.length === 0 ? (
                    <div className="p-10 flex flex-col items-center gap-3 text-center text-[#959ca3]">
                        <Server className="size-8 text-[#f5c518]/70" />
                        <p className="text-[14px] font-medium text-[#f9f8ff]">Henüz harici depolama sunucusu eklenmemiş</p>
                        <p className="text-[12px] max-w-md">
                            FTP, FTPS, WebDAV veya S3 / RustFS sunucularınızı eklediğinizde yüklenen ses dosyaları ara katman olmadan rastgele aktif bir sunucuya aktarılır.
                        </p>
                    </div>
                ) : (
                    <table className="w-full text-left border-collapse">
                        <thead>
                            <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                                <th className="py-3.5 px-4 font-semibold">Sunucu</th>
                                <th className="py-3.5 px-4 font-semibold">Protokol</th>
                                <th className="py-3.5 px-4 font-semibold">Adres / Bucket</th>
                                <th className="py-3.5 px-4 font-semibold">Dosya</th>
                                <th className="py-3.5 px-4 font-semibold">Durum</th>
                                <th className="py-3.5 px-4 font-semibold text-right">İşlemler</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                            {servers.map((s) => (
                                <tr key={s.id} className="hover:bg-[#1f2830]/50 transition-colors">
                                    <td className="py-3 px-4">
                                        <p className="font-semibold text-[#f9f8ff]">{s.name}</p>
                                        {s.base_path && (
                                            <p className="text-[11px] text-[#959ca3]">/{s.base_path.replace(/^\/+|\/+$/g, '')}</p>
                                        )}
                                    </td>
                                    <td className="py-3 px-4">
                                        <span className="px-2.5 py-1 rounded-[8px] text-[11px] font-bold bg-[#f5c518]/15 text-[#f5c518]">
                                            {DRIVER_META[s.driver]?.label || s.driver.toUpperCase()}
                                        </span>
                                    </td>
                                    <td className="py-3 px-4 text-[#d1d5db]">
                                        <span className="block truncate max-w-[260px]">{s.host}</span>
                                        <span className="text-[11px] text-[#959ca3]">
                                            {s.driver === 's3' && s.bucket ? `Bucket: ${s.bucket} • ` : ''}
                                            {s.port ? `Port: ${s.port}` : ''}
                                        </span>
                                    </td>
                                    <td className="py-3 px-4 font-semibold text-[#f9f8ff]">
                                        {s.audio_tracks_count ?? 0}
                                    </td>
                                    <td className="py-3 px-4">
                                        <button
                                            type="button"
                                            disabled={!canManageStorage}
                                            onClick={() => canManageStorage && handleToggleActive(s)}
                                            className={`px-2.5 py-1 rounded-[8px] text-[11px] font-semibold ${canManageStorage ? 'cursor-pointer' : 'cursor-not-allowed opacity-75'} ${
                                                s.is_active
                                                    ? 'bg-[#22c55e]/15 text-[#4ade80]'
                                                    : 'bg-[#263038] text-[#959ca3]'
                                            }`}
                                        >
                                            {s.is_active ? 'Aktif' : 'Pasif'}
                                        </button>
                                    </td>
                                    <td className="py-3 px-4">
                                        <div className="flex items-center justify-end gap-2">
                                            {s.driver === 's3' && canManageStorage && (
                                                <button
                                                    onClick={() => handleConfigureCors(s)}
                                                    disabled={corsLoadingId === s.id}
                                                    title="Bucket CORS Yapılandırmasını Uygula"
                                                    className="bg-[#1f2830] hover:bg-[#263038] disabled:opacity-60 px-3 py-2 rounded-[10px] text-[#4ade80] text-[11px] font-semibold flex items-center gap-1.5 cursor-pointer"
                                                >
                                                    {corsLoadingId === s.id ? (
                                                        <Loader2 className="size-3.5 animate-spin" />
                                                    ) : (
                                                        <ShieldCheck className="size-3.5" />
                                                    )}
                                                    CORS
                                                </button>
                                            )}
                                            {canTestStorage && (
                                                <button
                                                    onClick={() => handleTest(s)}
                                                    disabled={testingId === s.id}
                                                    title="Bağlantıyı Test Et"
                                                    className="bg-[#1f2830] hover:bg-[#263038] disabled:opacity-60 px-3 py-2 rounded-[10px] text-[#f5c518] text-[11px] font-semibold flex items-center gap-1.5 cursor-pointer"
                                                >
                                                    {testingId === s.id ? (
                                                        <Loader2 className="size-3.5 animate-spin" />
                                                    ) : (
                                                        <PlugZap className="size-3.5" />
                                                    )}
                                                    Test
                                                </button>
                                            )}
                                            {canManageStorage && (
                                                <>
                                                    <button
                                                        onClick={() => openEdit(s)}
                                                        title="Düzenle"
                                                        className="bg-[#1f2830] hover:bg-[#263038] p-2 rounded-[10px] text-[#f9f8ff] cursor-pointer"
                                                    >
                                                        <Pencil className="size-4" />
                                                    </button>
                                                    <button
                                                        onClick={() => handleDelete(s)}
                                                        title="Sil"
                                                        className="bg-[#1f2830] hover:bg-[#ef4444]/20 p-2 rounded-[10px] text-[#ef4444] cursor-pointer"
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </button>
                                                </>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>

            {modalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
                    <form
                        onSubmit={handleSave}
                        className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-6 w-full max-w-2xl max-h-[90vh] overflow-y-auto flex flex-col gap-4"
                    >
                        <div className="flex items-center justify-between">
                            <h3 className="font-bold text-[18px] text-[#f9f8ff]">
                                {editingId ? 'Depolama Sunucusunu Düzenle' : 'Yeni Depolama Sunucusu Ekle'}
                            </h3>
                            <button type="button" onClick={() => setModalOpen(false)} className="text-[#959ca3] hover:text-[#f9f8ff]">
                                <X className="size-5" />
                            </button>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Sunucu Adı *</span>
                                <input
                                    required
                                    value={form.name}
                                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                                    placeholder="Örn: RustFS Ana Depo"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Protokol *</span>
                                <select
                                    value={form.driver}
                                    onChange={(e) => setForm({ ...form, driver: e.target.value })}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                >
                                    <option value="s3">S3 (RustFS / MinIO / AWS / R2)</option>
                                    <option value="webdav">WebDAV</option>
                                    <option value="ftps">FTPS (TLS)</option>
                                    <option value="ftp">FTP</option>
                                </select>
                            </label>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1 sm:col-span-2">
                                <span className="text-[11px] font-medium text-[#959ca3]">
                                    {form.driver === 's3' ? 'Endpoint URL *' : form.driver === 'webdav' ? 'WebDAV URL *' : 'Host *'}
                                </span>
                                <input
                                    required
                                    value={form.host}
                                    onChange={(e) => setForm({ ...form, host: e.target.value })}
                                    placeholder={meta.hostPlaceholder}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Port (Opsiyonel)</span>
                                <input
                                    type="number"
                                    min="1"
                                    max="65535"
                                    value={form.port}
                                    onChange={(e) => setForm({ ...form, port: e.target.value })}
                                    placeholder={`Oto (${meta.defaultPort})`}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">{meta.userLabel}</span>
                                <input
                                    value={form.username}
                                    onChange={(e) => setForm({ ...form, username: e.target.value })}
                                    placeholder={meta.userLabel}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">
                                    {meta.passLabel} {editingId && editingHasPassword ? '(değiştirmek için doldurun)' : ''}
                                </span>
                                <input
                                    type="password"
                                    value={form.password}
                                    onChange={(e) => setForm({ ...form, password: e.target.value })}
                                    placeholder={editingId && editingHasPassword ? '••••••••' : meta.passLabel}
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                        </div>

                        {form.driver === 's3' && (
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] font-medium text-[#959ca3]">Bucket Adı *</span>
                                    <input
                                        required
                                        value={form.bucket}
                                        onChange={(e) => setForm({ ...form, bucket: e.target.value })}
                                        placeholder="Örn: tsi-audio"
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                    />
                                </label>
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] font-medium text-[#959ca3]">Region</span>
                                    <input
                                        value={form.region}
                                        onChange={(e) => setForm({ ...form, region: e.target.value })}
                                        placeholder="us-east-1"
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                    />
                                </label>
                            </div>
                        )}

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[13px]">
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Alt Klasör / Prefix (Opsiyonel)</span>
                                <input
                                    value={form.base_path}
                                    onChange={(e) => setForm({ ...form, base_path: e.target.value })}
                                    placeholder="Örn: sesler"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[11px] font-medium text-[#959ca3]">Genel İndirme URL'si (Opsiyonel)</span>
                                <input
                                    value={form.public_url}
                                    onChange={(e) => setForm({ ...form, public_url: e.target.value })}
                                    placeholder="Örn: https://cdn.ornek.com"
                                    className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-3.5 py-2 text-[#f9f8ff] outline-none focus:border-[#f5c518]"
                                />
                            </label>
                        </div>

                        <div className="flex flex-wrap gap-5 pt-2 border-t border-[#2a343c] text-[13px]">
                            <label className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={form.is_active}
                                    onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                    className="accent-[#f5c518]"
                                />
                                Aktif (rastgele dağıtımda kullanılsın)
                            </label>
                            {form.driver === 's3' && (
                                <label className="flex items-center gap-2 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={form.use_path_style}
                                        onChange={(e) => setForm({ ...form, use_path_style: e.target.checked })}
                                        className="accent-[#f5c518]"
                                    />
                                    Path-Style Endpoint (RustFS / MinIO için açık)
                                </label>
                            )}
                            {form.driver !== 'ftp' && (
                                <label className="flex items-center gap-2 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={form.verify_ssl}
                                        onChange={(e) => setForm({ ...form, verify_ssl: e.target.checked })}
                                        className="accent-[#f5c518]"
                                    />
                                    SSL Doğrula
                                </label>
                            )}
                        </div>

                        <button
                            type="submit"
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[14px] py-3 rounded-[14px] cursor-pointer"
                        >
                            {editingId ? 'Değişiklikleri Kaydet' : 'Sunucuyu Kaydet'}
                        </button>
                    </form>
                </div>
            )}
        </AdminLayout>
    );
}
