import React, { useEffect, useState } from 'react';
import { Download, X } from 'lucide-react';
import { formatFileSize, getAttachmentPreviewType } from '../lib/supportMeta';

export default function AttachmentPreviewModal({ message, onClose }) {
    const [textContent, setTextContent] = useState(null);
    const [loadingText, setLoadingText] = useState(false);

    const previewType = getAttachmentPreviewType(message);
    const downloadUrl = `/api/support/messages/${message.id}/attachment`;
    const inlineUrl = `${downloadUrl}?inline=1`;

    useEffect(() => {
        const onKey = (e) => {
            if (e.key === 'Escape') onClose();
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    useEffect(() => {
        if (previewType !== 'text') return;
        let active = true;
        setLoadingText(true);
        fetch(inlineUrl, { credentials: 'include' })
            .then((r) => r.text())
            .then((txt) => {
                if (active) setTextContent(txt);
            })
            .catch(() => {
                if (active) setTextContent('Dosya içeriği okunamadı.');
            })
            .finally(() => {
                if (active) setLoadingText(false);
            });
        return () => {
            active = false;
        };
    }, [previewType, inlineUrl]);

    return (
        <div
            className="fixed inset-0 z-50 bg-black/80 backdrop-blur-sm flex items-center justify-center p-4"
            onClick={onClose}
        >
            <div
                className="bg-[#161e24] border border-[#2a343c] rounded-[20px] w-full max-w-4xl max-h-[90vh] flex flex-col overflow-hidden shadow-2xl"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="px-5 py-3.5 border-b border-[#2a343c] flex items-center justify-between gap-3">
                    <div className="min-w-0 flex items-center gap-2">
                        <span className="font-semibold text-[14px] text-[#f9f8ff] truncate">
                            {message.attachment_name || 'Ek Dosya'}
                        </span>
                        {message.attachment_size ? (
                            <span className="text-[11px] text-[#959ca3] shrink-0">
                                ({formatFileSize(message.attachment_size)})
                            </span>
                        ) : null}
                    </div>
                    <div className="flex items-center gap-2 shrink-0">
                        <a
                            href={downloadUrl}
                            download={message.attachment_name || undefined}
                            className="bg-[#f5c518] hover:brightness-105 text-[#0e1518] font-bold text-[12px] px-3 py-1.5 rounded-[10px] flex items-center gap-1.5"
                        >
                            <Download className="size-3.5" />
                            İndir
                        </a>
                        <button
                            type="button"
                            onClick={onClose}
                            className="p-1.5 rounded-[10px] text-[#959ca3] hover:text-[#f9f8ff] hover:bg-[#1f2830] cursor-pointer"
                        >
                            <X className="size-5" />
                        </button>
                    </div>
                </div>

                <div className="flex-1 overflow-auto p-4 flex items-center justify-center bg-[#0e1518]">
                    {previewType === 'image' && (
                        <img
                            src={inlineUrl}
                            alt={message.attachment_name || 'Ek görsel'}
                            className="max-h-[75vh] max-w-full rounded-[10px] object-contain"
                        />
                    )}
                    {previewType === 'pdf' && (
                        <iframe
                            src={inlineUrl}
                            title={message.attachment_name || 'PDF önizleme'}
                            className="w-full h-[75vh] rounded-[10px] bg-white"
                        />
                    )}
                    {previewType === 'text' && (
                        <pre className="w-full max-h-[75vh] overflow-auto bg-[#161e24] border border-[#2a343c] rounded-[10px] p-4 text-[12px] text-[#f9f8ff] whitespace-pre-wrap break-words font-mono">
                            {loadingText ? 'Yükleniyor...' : textContent}
                        </pre>
                    )}
                </div>
            </div>
        </div>
    );
}
