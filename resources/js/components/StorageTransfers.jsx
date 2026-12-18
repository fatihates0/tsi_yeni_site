import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ArrowRight, X } from 'lucide-react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { usePolling } from '../lib/usePolling';
import Pagination from './Pagination';

const STATUS = {
    queued: 'Kuyrukta',
    inventory: 'İçerik dosyaları listeleniyor',
    copying: 'Aktarılıyor',
    retained: 'Kaynak kontrol ediliyor',
    cleaning: 'Kaynak temizleniyor',
    completed: 'Tamamlandı',
    failed: 'İşlem gerekiyor',
};
const FILE_STAGE = {
    reading: 'Kaynak dosya okunuyor',
    uploading: 'Hedefe yükleniyor',
    verifying: 'Hedef kopya doğrulanıyor',
    cleaning: 'Kaynak kopya temizleniyor',
};
const FILE_STATUS = {
    pending: 'Bekliyor',
    copied: 'Hedefe taşındı',
    cleaned: 'Tamamlandı',
    preserved: 'Taşındı, paylaşılan kaynak korundu',
    skipped: 'Atlandı',
    failed: 'Hata',
};

const ACTIVE = ['queued', 'inventory', 'copying', 'retained', 'cleaning'];
const fieldClass = 'min-w-0 rounded-[10px] border border-[#2a343c] bg-[#1f2830] px-3 py-2 text-[13px] text-[#f9f8ff]';
const buttonClass = 'rounded-[10px] bg-[#263038] px-3 py-2 text-[13px] font-semibold text-[#f9f8ff] cursor-pointer disabled:opacity-50';

function FileProgress({ file }) {
    const progress = Number(file.progress) || 0;
    const status = file.status === 'failed' ? FILE_STATUS.failed : FILE_STAGE[file.stage] || FILE_STATUS[file.status];

    return (
        <div className="flex flex-col gap-1.5 text-[12px]">
            <p className="break-all text-[#f9f8ff]">{file.source_path}</p>
            <div className="flex justify-between gap-3 text-[#959ca3]">
                <span className={file.status === 'failed' ? 'text-red-300' : undefined}>{status}</span>
                <span className="font-semibold tabular-nums text-[#f5c518]">%{progress}</span>
            </div>
            <progress
                aria-label={file.source_path + ' taşıma ilerlemesi'}
                value={progress}
                max={100}
                className="h-1.5 w-full overflow-hidden rounded-full accent-[#f5c518]"
            />
            {file.error && <p className="text-red-300">{file.error}</p>}
        </div>
    );
}

function TransferFiles({ transfer }) {
    const [page, setPage] = useState(1);
    const [result, setResult] = useState(null);
    const [failedPage, setFailedPage] = useState(null);
    const requestId = useRef(0);
    const active = ACTIVE.includes(transfer.status);
    const load = useCallback(async () => {
        const id = ++requestId.current;
        try {
            const response = await api.get('/admin/storage-transfers/' + transfer.id + '/files?page=' + page);
            if (id === requestId.current) {
                setResult(response);
                setFailedPage(null);
            }
        } catch {
            if (id === requestId.current) setFailedPage(page);
        }
    }, [transfer.id, page]);

    useEffect(() => {
        load();
        return () => { requestId.current++; };
    }, [load, transfer.status]);
    usePolling(load, 1000, active);

    if (result?.page !== page) {
        return <p className="text-[#959ca3]">{failedPage === page ? 'Dosya listesi yüklenemedi.' : 'Dosyalar yükleniyor…'}</p>;
    }

    return (
        <div className="flex flex-col gap-3 rounded-[10px] bg-[#1f2830] p-3">
            {result.data.length === 0 && <p className="text-[#959ca3]">Listelenecek içerik dosyası bulunamadı.</p>}
            <ul className="flex flex-col gap-3">
                {result.data.map((file) => <li key={file.id}><FileProgress file={file} /></li>)}
            </ul>
            <Pagination page={page} totalPages={result.last_page} onPageChange={setPage} />
        </div>
    );
}

function TransferSummary({ transfer, children }) {
    return (
        <article className="flex flex-col gap-2 text-[13px]">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="flex items-center gap-2 font-semibold text-[#f9f8ff]">
                    {transfer.source_name} <ArrowRight aria-hidden="true" className="size-4 text-[#959ca3]" /> {transfer.target_name}
                </p>
                <span className={transfer.status === 'failed' ? 'text-red-300' : 'text-[#f5c518]'}>{STATUS[transfer.status]}</span>
            </div>
            <p className="text-[#959ca3]">{transfer.message}</p>
            {(transfer.total_files > 0 || transfer.status === 'completed') && (
                <p className="text-[#959ca3]">
                    {transfer.moved_files}/{transfer.total_files} dosya aktarıldı · {transfer.cleaned_files} kaynak kopya silindi
                    {transfer.failed_files > 0 && ' · ' + transfer.failed_files + ' hata'}
                </p>
            )}
            {ACTIVE.includes(transfer.status) && transfer.current_file && (
                <div className="rounded-[10px] bg-[#1f2830] p-3">
                    <FileProgress file={transfer.current_file} />
                </div>
            )}
            {children}
        </article>
    );
}

export default function StorageTransfers({ servers, refreshServers, open, onClose }) {
    const { notify } = useApp();
    const dialog = useRef(null);
    const [transfers, setTransfers] = useState([]);
    const [source, setSource] = useState('');
    const [target, setTarget] = useState('');
    const [confirmed, setConfirmed] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [retrying, setRetrying] = useState(null);
    const [selectedTransfer, setSelectedTransfer] = useState(null);
    const activeTransfers = transfers.filter((transfer) => ACTIVE.includes(transfer.status));

    const reload = useCallback(async () => {
        try {
            const result = await api.get('/admin/storage-transfers');
            setTransfers(result.data || []);
        } catch {
            // Retain the most recent report until the next refresh.
        }
    }, []);

    useEffect(() => { reload(); }, [reload]);
    usePolling(reload, activeTransfers.length ? 1000 : 15000);

    useEffect(() => {
        if (open && dialog.current && !dialog.current.open) {
            dialog.current.showModal();
        } else if (!open && dialog.current?.open) {
            dialog.current.close();
        }
    }, [open]);

    const statusSignature = transfers.map((transfer) => transfer.id + ':' + transfer.status).join('|');
    useEffect(() => {
        if (statusSignature) refreshServers();
    }, [statusSignature, refreshServers]);

    const busy = new Set(activeTransfers.flatMap((transfer) => [transfer.source_server_id, transfer.target_server_id]).map(String));
    const canStart = source && target && source !== target && !busy.has(source) && !busy.has(target);

    const close = () => dialog.current?.close();

    const start = async (event) => {
        event.preventDefault();
        if (!canStart || !confirmed || submitting) return;

        setSubmitting(true);
        try {
            const result = await api.post('/admin/storage-transfers', {
                source_server_id: Number(source), target_server_id: Number(target),
            });
            if (result.data) {
                setTransfers((previous) => previous.some((transfer) => transfer.id === result.data.id)
                    ? previous
                    : [result.data, ...previous]);
            }
            setSource('');
            setTarget('');
            notify(result.message);
            close();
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
        <>
            {activeTransfers.length > 0 && (
                <section className="flex flex-col gap-4 rounded-[18px] border border-[#2a343c] bg-[#161e24] p-5">
                    <h2 className="font-semibold text-[#f9f8ff]">Devam eden depolama transferleri</h2>
                    {activeTransfers.map((transfer) => <TransferSummary key={transfer.id} transfer={transfer} />)}
                </section>
            )}

            <dialog
                ref={dialog}
                aria-labelledby="storage-transfer-title"
                onClose={() => { setConfirmed(false); onClose(); }}
                className="m-auto max-h-[85dvh] w-11/12 max-w-2xl overflow-y-auto rounded-[22px] border border-[#2a343c] bg-[#161e24] p-6 text-[#f9f8ff] backdrop:bg-black/75 backdrop:backdrop-blur-sm"
            >
                <div className="flex flex-col gap-5">
                    <div className="flex items-center justify-between gap-3">
                        <h2 id="storage-transfer-title" className="text-[18px] font-bold">Depolama sunucusu transferi</h2>
                        <button type="button" onClick={close} aria-label="Kapat" className="cursor-pointer text-[#959ca3] hover:text-[#f9f8ff]">
                            <X className="size-5" />
                        </button>
                    </div>
                    {servers.length < 2 ? (
                        <p className="text-[13px] text-[#959ca3]">Transfer için iki depolama sunucusu gerekiyor.</p>
                    ) : (
                        <form onSubmit={start} className="flex flex-col gap-3">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <label className="flex min-w-0 flex-col gap-1 text-[12px] text-[#959ca3]">
                                    Kaynak sunucu
                                    <select value={source} onChange={(event) => {
                                        setSource(event.target.value);
                                        setConfirmed(false);
                                        if (event.target.value === target) setTarget('');
                                    }} className={fieldClass} required>
                                        <option value="">Kaynak seçin</option>
                                        {servers.map((server) => (
                                            <option key={server.id} value={server.id} disabled={busy.has(String(server.id))}>{server.name}</option>
                                        ))}
                                    </select>
                                </label>
                                <label className="flex min-w-0 flex-col gap-1 text-[12px] text-[#959ca3]">
                                    Hedef sunucu
                                    <select value={target} onChange={(event) => {
                                        setTarget(event.target.value);
                                        setConfirmed(false);
                                    }} className={fieldClass} required>
                                        <option value="">Hedef seçin</option>
                                        {servers.filter((server) => String(server.id) !== source).map((server) => (
                                            <option key={server.id} value={server.id} disabled={busy.has(String(server.id))}>{server.name}</option>
                                        ))}
                                    </select>
                                </label>
                            </div>
                            <label className="flex items-start gap-2 text-[13px] text-[#d1d5db]">
                                <input type="checkbox" checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)}
                                    disabled={!canStart || submitting} className="mt-0.5 size-4 accent-[#f5c518]" />
                                Hedefte doğrulanan içerik seslerinin ve altyazılarının kaynak kopyalarının silinmesini onaylıyorum.
                            </label>
                            <button type="submit" disabled={!canStart || !confirmed || submitting}
                                className="self-end rounded-[10px] bg-[#f5c518] px-4 py-2 text-[13px] font-bold text-[#0e1518] cursor-pointer disabled:opacity-50">
                                {submitting ? 'Kuyruğa alınıyor…' : 'Transferi başlat'}
                            </button>
                        </form>
                    )}
                    {transfers.length > 0 && (
                        <div className="flex flex-col gap-4 border-t border-[#2a343c] pt-4">
                            <h3 className="text-[14px] font-semibold">Transferler</h3>
                            {transfers.map((transfer) => (
                                <TransferSummary key={transfer.id} transfer={transfer}>
                                    <div className="flex flex-wrap gap-2">
                                        <button type="button" onClick={() => setSelectedTransfer(selectedTransfer === transfer.id ? null : transfer.id)}
                                            aria-expanded={selectedTransfer === transfer.id} className={buttonClass}>
                                            {selectedTransfer === transfer.id ? 'Dosyaları gizle' : 'Dosyaları göster'}
                                        </button>
                                        {transfer.status === 'failed' && transfer.source_server_id && transfer.target_server_id && (
                                            <button type="button" onClick={() => retry(transfer.id)} disabled={retrying === transfer.id} className={buttonClass}>
                                                Yeniden dene
                                            </button>
                                        )}
                                    </div>
                                    {open && selectedTransfer === transfer.id && <TransferFiles key={transfer.id} transfer={transfer} />}
                                </TransferSummary>
                            ))}
                        </div>
                    )}
                </div>
            </dialog>
        </>
    );
}
