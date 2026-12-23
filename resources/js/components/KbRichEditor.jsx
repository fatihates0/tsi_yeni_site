import React, { useRef, useState } from 'react';
import {
    Bold,
    Code,
    Columns,
    Eye,
    Film,
    Heading2,
    Heading3,
    Image as ImageIcon,
    Info,
    Italic,
    Lightbulb,
    List,
    ListOrdered,
    Loader2,
    PenLine,
} from 'lucide-react';
import { api } from '../lib/api';
import KbContentRenderer from './KbContentRenderer';

export default function KbRichEditor({ value, onChange, notify }) {
    const [mode, setMode] = useState('edit'); // 'edit' | 'preview' | 'split'
    const [uploadingMedia, setUploadingMedia] = useState(false);
    const [dragActive, setDragActive] = useState(false);

    const textareaRef = useRef(null);
    const imageInputRef = useRef(null);
    const videoInputRef = useRef(null);

    const insertAtCursor = (before, after = '', placeholder = '') => {
        const el = textareaRef.current;
        const current = value || '';
        if (!el) {
            onChange(`${current}\n${before}${placeholder}${after}`);
            return;
        }
        const start = el.selectionStart ?? current.length;
        const end = el.selectionEnd ?? current.length;
        const selected = current.slice(start, end) || placeholder;
        const next = current.slice(0, start) + before + selected + after + current.slice(end);
        onChange(next);

        requestAnimationFrame(() => {
            el.focus();
            const cursorPos = start + before.length + selected.length;
            el.setSelectionRange(cursorPos, cursorPos);
        });
    };

    const uploadMediaFiles = async (files) => {
        const list = Array.from(files || []);
        if (!list.length) return;

        setUploadingMedia(true);
        try {
            const snippets = [];
            for (const file of list) {
                const formData = new FormData();
                formData.append('file', file);
                const res = await api.post('/admin/knowledge-base/media', formData);
                const cleanName = (res.name || 'medya').replace(/[[\]()]/g, '');
                if (res.type === 'video') {
                    snippets.push(`::video[${cleanName}](${res.url})`);
                } else {
                    snippets.push(`![${cleanName}](${res.url})`);
                }
            }

            if (snippets.length > 0) {
                insertAtCursor(`\n${snippets.join('\n\n')}\n`, '', '');
                notify?.(`${snippets.length} medya içeriğe eklendi.`, 'success');
            }
        } catch (err) {
            notify?.(err.message || 'Medya yüklenemedi.', 'error');
        } finally {
            setUploadingMedia(false);
        }
    };

    const handleDrop = (e) => {
        e.preventDefault();
        setDragActive(false);
        if (e.dataTransfer?.files?.length) {
            uploadMediaFiles(e.dataTransfer.files);
        }
    };

    const handlePaste = (e) => {
        const files = e.clipboardData?.files;
        if (files && files.length > 0) {
            e.preventDefault();
            uploadMediaFiles(files);
        }
    };

    return (
        <div className="rounded-[14px] border border-[#2a343c] bg-[#0e1518] overflow-hidden">
            {/* Toolbar */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[#2a343c] bg-[#161e24] px-3 py-2">
                <div className="flex flex-wrap items-center gap-1">
                    <button
                        type="button"
                        onClick={() => insertAtCursor('\n## ', '\n', 'Bölüm Başlığı')}
                        title="Başlık (H2)"
                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-[#f9f8ff] transition-colors cursor-pointer"
                    >
                        <Heading2 className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('\n### ', '\n', 'Alt Başlık')}
                        title="Alt Başlık (H3)"
                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-[#f9f8ff] transition-colors cursor-pointer"
                    >
                        <Heading3 className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('**', '**', 'kalın metin')}
                        title="Kalın"
                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-[#f9f8ff] transition-colors cursor-pointer"
                    >
                        <Bold className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('*', '*', 'italik metin')}
                        title="İtalik"
                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-[#f9f8ff] transition-colors cursor-pointer"
                    >
                        <Italic className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('\n- ', '\n', 'Madde')}
                        title="Madde Listesi"
                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-[#f9f8ff] transition-colors cursor-pointer"
                    >
                        <List className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('\n1. ', '\n', 'Birinci adım')}
                        title="Adım Listesi (Numaralı)"
                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-[#f9f8ff] transition-colors cursor-pointer"
                    >
                        <ListOrdered className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('\n```\n', '\n```\n', 'komut veya kod')}
                        title="Kod Bloğu"
                        className="rounded-[8px] p-1.5 text-[#959ca3] hover:bg-[#1f2830] hover:text-[#f9f8ff] transition-colors cursor-pointer"
                    >
                        <Code className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('\n> [!TIP] ', '\n', 'Faydalı ipucu metni')}
                        title="İpucu Kutusu"
                        className="rounded-[8px] p-1.5 text-emerald-400/80 hover:bg-[#1f2830] hover:text-emerald-300 transition-colors cursor-pointer"
                    >
                        <Lightbulb className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => insertAtCursor('\n> [!INFO] ', '\n', 'Bilgilendirme metni')}
                        title="Bilgi Kutusu"
                        className="rounded-[8px] p-1.5 text-sky-400/80 hover:bg-[#1f2830] hover:text-sky-300 transition-colors cursor-pointer"
                    >
                        <Info className="h-4 w-4" />
                    </button>

                    <span className="mx-1 h-5 w-px bg-[#2a343c]" />

                    <button
                        type="button"
                        disabled={uploadingMedia}
                        onClick={() => imageInputRef.current?.click()}
                        className="inline-flex items-center gap-1.5 rounded-[8px] bg-[#f5c518]/15 border border-[#f5c518]/35 px-2.5 py-1 text-[12px] font-semibold text-[#f5c518] hover:bg-[#f5c518]/25 disabled:opacity-50 transition-colors cursor-pointer"
                    >
                        {uploadingMedia ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <ImageIcon className="h-3.5 w-3.5" />}
                        Fotoğraf Ekle
                    </button>
                    <button
                        type="button"
                        disabled={uploadingMedia}
                        onClick={() => videoInputRef.current?.click()}
                        className="inline-flex items-center gap-1.5 rounded-[8px] bg-indigo-500/15 border border-indigo-500/30 px-2.5 py-1 text-[12px] font-semibold text-indigo-300 hover:bg-indigo-500/25 disabled:opacity-50 transition-colors cursor-pointer"
                    >
                        {uploadingMedia ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Film className="h-3.5 w-3.5" />}
                        Video Ekle
                    </button>

                    <input
                        ref={imageInputRef}
                        type="file"
                        multiple
                        accept="image/jpeg,image/png,image/webp,image/gif"
                        className="hidden"
                        onChange={(e) => {
                            uploadMediaFiles(e.target.files);
                            e.target.value = '';
                        }}
                    />
                    <input
                        ref={videoInputRef}
                        type="file"
                        accept="video/mp4,video/webm,video/quicktime,video/ogg"
                        className="hidden"
                        onChange={(e) => {
                            uploadMediaFiles(e.target.files);
                            e.target.value = '';
                        }}
                    />
                </div>

                {/* View Mode */}
                <div className="flex items-center rounded-[10px] border border-[#2a343c] bg-[#0e1518] p-0.5 text-[12px]">
                    <button
                        type="button"
                        onClick={() => setMode('edit')}
                        className={`inline-flex items-center gap-1 rounded-[8px] px-2.5 py-1 transition-colors cursor-pointer ${
                            mode === 'edit' ? 'bg-[#1f2830] text-[#f9f8ff]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <PenLine className="h-3.5 w-3.5" />
                        Düzenle
                    </button>
                    <button
                        type="button"
                        onClick={() => setMode('split')}
                        className={`hidden md:inline-flex items-center gap-1 rounded-[8px] px-2.5 py-1 transition-colors cursor-pointer ${
                            mode === 'split' ? 'bg-[#1f2830] text-[#f9f8ff]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <Columns className="h-3.5 w-3.5" />
                        Bölünmüş
                    </button>
                    <button
                        type="button"
                        onClick={() => setMode('preview')}
                        className={`inline-flex items-center gap-1 rounded-[8px] px-2.5 py-1 transition-colors cursor-pointer ${
                            mode === 'preview' ? 'bg-[#1f2830] text-[#f9f8ff]' : 'text-[#959ca3] hover:text-[#f9f8ff]'
                        }`}
                    >
                        <Eye className="h-3.5 w-3.5" />
                        Önizle
                    </button>
                </div>
            </div>

            {/* Body */}
            <div className={mode === 'split' ? 'grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-[#2a343c]' : ''}>
                {mode !== 'preview' && (
                    <div
                        className={`relative ${dragActive ? 'ring-2 ring-inset ring-[#f5c518]/60 bg-[#f5c518]/5' : ''}`}
                        onDragOver={(e) => {
                            e.preventDefault();
                            setDragActive(true);
                        }}
                        onDragLeave={() => setDragActive(false)}
                        onDrop={handleDrop}
                    >
                        <textarea
                            ref={textareaRef}
                            value={value}
                            onChange={(e) => onChange(e.target.value)}
                            onPaste={handlePaste}
                            rows={16}
                            placeholder="Adım adım anlatımınızı yazın... Fotoğraf veya videoları sürükleyip bırakabilir, yapıştırabilir ya da yukarıdaki butonlardan ekleyebilirsiniz."
                            className="w-full resize-y bg-transparent p-4 text-sm leading-relaxed text-zinc-100 placeholder:text-zinc-500 focus:outline-none font-mono"
                        />
                        {uploadingMedia && (
                            <div className="absolute inset-x-0 bottom-0 flex items-center gap-2 bg-zinc-900/90 px-4 py-2 text-xs text-amber-300 border-t border-zinc-800">
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                Medya yükleniyor, lütfen bekleyin...
                            </div>
                        )}
                    </div>
                )}

                {mode !== 'edit' && (
                    <div className="max-h-[480px] overflow-y-auto p-5 bg-zinc-900/30">
                        <KbContentRenderer content={value} />
                    </div>
                )}
            </div>
        </div>
    );
}
