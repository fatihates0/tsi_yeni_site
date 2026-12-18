import React, { useCallback, useEffect, useState } from 'react';
import { ArrowRight } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { usePolling } from '../lib/usePolling';

const STATUS = {
    queued: 'Kuyrukta',
    inventory: 'Dosyalar listeleniyor',
    copying: 'Aktarılıyor',
    retained: 'Temizlik bekleniyor',
    cleaning: 'Kaynak temizleniyor',
    completed: 'Tamamlandı',
    failed: 'İşlem gerekiyor',
};

const ACTIVE = ['queued', 'inventory', 'copying', 'retained', 'cleaning'];
const fieldClass = 'min-w-0 rounded-[10px] border border-[#2a343c] bg-[#1f2830] px-3 py-2 text-[13px] text-[#f9f8ff]';
const buttonClass = 'rounded-[10px] bg-[#263038] px-3 py-2 text-[13px] font-semibold text-[#f9f8ff] cursor-pointer disabled:opacity-50';

export default function StorageTransfers({ servers, refreshServers }) {
    const { notify } = useApp();
    const [transfers, setTransfers] = useState([]);
    const [source, setSource] = useState('');
    const [target, setTarget] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [retrying, setRetrying] = useState(null);
    const active = transfers.some((transfer) => ACTIVE.includes(transfer.status));

    const reload = useCallback(async () => {
        try {
            const result = await api.get('/admin/storage-transfers');
            setTransfers(result.data || []);
        } catch {
            // Retain the most recent report until the next refresh.
        }
    }, []);

    useEffect(() => { reload(); }, [reload]);
    usePolling(reload, active ? 3000 : 15000);

    const statusSignature = transfers.map((transfer) => transfer.id + ':' + transfer.status).join('|');
    useEffect(() => {
        if (statusSignature) refreshServers();
    }, [statusSignature, refreshServers]);

    const busy = new Set(transfers.filter((transfer) => ACTIVE.includes(transfer.status))
        .flatMap((transfer) => [transfer.source_server_id, transfer.target_server_id]).map(String));
    const selectedSource = servers.find((server) => String(server.id) === source);
    const selectedTarget = servers.find((server) => String(server.id) === target);

    const start = async (event) => {
        event.preventDefault();
        if (!selectedSource || !selectedTarget || source === target || busy.has(source) || busy.has(target)) return;
        if (!window.confirm(
            selectedSource.name + ' → ' + selectedTarget.name +
            '\nKaynak konumdaki dosyalar hedefe taşınacak. Doğrulanan kaynak kopyalar 24 saatlik bekleme süresinden sonra silinecek. Devam edilsin mi?'
        )) return;

        setSubmitting(true);
        try {
            const result = await api.post('/admin/storage-transfers', {
                source_server_id: Number(source), target_server_id: Number(target),
            });
            notify(result.message);
            setSource('');
            setTarget('');
            await reload();
        } catch (error) {
            notify(error.message, 'error');
        } finally {
            setSubmitting(false);
        }
    };

    const retry = async (id) => {
        setRetrying(id);
        try {
            const result = await api.post('/admin/storage-transfers/' + id + '/retry');
            notify(result.message);
            await reload();
        } catch (error) {
            notify(error.message, 'error');
        } finally {
            setRetrying(null);
        }
    };

    return (
        <section className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-5 flex flex-col gap-4">
            <h2 className="font-semibold text-[#f9f8ff]">Depolama sunucusu transferi</h2>
            {servers.length < 2 ? (
                <p className="text-[13px] text-[#959ca3]">Transfer için kaynak ve hedef depolama sunucusu seçmeniz gerekiyor.</p>
            ) : (
                <form onSubmit={start} className="flex flex-wrap items-end gap-3">
                    <label className="flex grow min-w-48 flex-col gap-1 text-[12px] text-[#959ca3]">
                        Kaynak sunucu
                        <select value={source} onChange={(event) => {
                            setSource(event.target.value);
                            if (event.target.value === target) setTarget('');
                        }} className={fieldClass} required>
                            <option value="">Kaynak seçin</option>
                            {servers.map((server) => (
                                <option key={server.id} value={server.id} disabled={busy.has(String(server.id))}>
                                    {server.name} · {server.base_path || 'Kök dizin'}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="flex grow min-w-48 flex-col gap-1 text-[12px] text-[#959ca3]">
                        Hedef sunucu
                        <select value={target} onChange={(event) => setTarget(event.target.value)} className={fieldClass} required>
                            <option value="">Hedef seçin</option>
                            {servers.filter((server) => String(server.id) !== source).map((server) => (
                                <option key={server.id} value={server.id} disabled={busy.has(String(server.id))}>
                                    {server.name} · {server.base_path || 'Kök dizin'}
                                </option>
                            ))}
                        </select>
                    </label>
                    <button type="submit" disabled={submitting || !source || !target || busy.has(source) || busy.has(target)} className={buttonClass}>
                        {submitting ? 'Kuyruğa alınıyor…' : 'Transferi başlat'}
                    </button>
                </form>
            )}
            {transfers.map((transfer) => (
                <article key={transfer.id} className="border-t border-[#2a343c] pt-3 flex flex-col gap-1.5 text-[13px]">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="flex items-center gap-2 font-semibold text-[#f9f8ff]">
                            {transfer.source_name} <ArrowRight className="size-4 text-[#959ca3]" /> {transfer.target_name}
                        </p>
                        <span className={transfer.status === 'failed' ? 'text-red-300' : 'text-[#f5c518]'}>{STATUS[transfer.status]}</span>
                    </div>
                    <p className="text-[#959ca3]">{transfer.message}</p>
                    {(transfer.total_files > 0 || transfer.status === 'completed') && (
                        <p className="text-[#959ca3]">
                            {transfer.moved_files}/{transfer.total_files} dosya aktarıldı · {transfer.cleaned_files} kaynak kopya temizlendi
                            {transfer.failed_files > 0 && ' · ' + transfer.failed_files + ' hata'}
                        </p>
                    )}
                    {transfer.status === 'retained' && transfer.cleanup_at && (
                        <p className="text-[#959ca3]">Kaynak temizliği {new Date(transfer.cleanup_at).toLocaleString('tr-TR')} sonrasında başlayacak.</p>
                    )}
                    {transfer.current_path && ACTIVE.includes(transfer.status) && (
                        <p className="break-all text-[#959ca3]">{transfer.current_path}</p>
                    )}
                    {transfer.errors.length > 0 && (
                        <ul className="space-y-1 text-red-300">
                            {transfer.errors.map((error) => <li key={error.source_path} className="break-all">{error.source_path} · {error.error}</li>)}
                        </ul>
                    )}
                    {transfer.status === 'failed' && transfer.source_server_id && transfer.target_server_id && (
                        <button type="button" onClick={() => retry(transfer.id)} disabled={retrying === transfer.id}
                            className={buttonClass + ' self-start'}>
                            Yeniden dene
                        </button>
                    )}
                </article>
            ))}
        </section>
    );
}
