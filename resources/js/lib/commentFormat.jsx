import React, { useEffect, useRef, useState } from 'react';
import { Bold, Italic, Link2, RemoveFormatting, Underline } from 'lucide-react';

export const ADMIN_FORMAT_COLORS = [
    { label: 'Sarı', hex: '#f5c518' },
    { label: 'Kırmızı', hex: '#f87171' },
    { label: 'Yeşil', hex: '#4ade80' },
    { label: 'Mavi', hex: '#38bdf8' },
    { label: 'Mor', hex: '#c084fc' },
    { label: 'Beyaz', hex: '#f9f8ff' },
];

const TOKEN_RE = /(\[b\]|\[\/b\]|\[i\]|\[\/i\]|\[u\]|\[\/u\]|\[color=#[0-9a-fA-F]{3,6}\]|\[\/color\]|\[url=https?:\/\/[^\s\]"'<>]+\]|\[\/url\])/g;

function isSafeUrl(url) {
    if (!url) return false;
    try {
        const parsed = new URL(url.trim());
        return parsed.protocol === 'http:' || parsed.protocol === 'https:';
    } catch {
        return false;
    }
}

function normalizeUrl(raw) {
    const trimmed = String(raw || '').trim();
    if (!trimmed) return '';
    const candidate = /^https?:\/\//i.test(trimmed) ? trimmed : `https://${trimmed}`;
    return isSafeUrl(candidate) ? candidate : '';
}

export function stripFormatTags(text) {
    if (!text) return '';
    return String(text).replace(TOKEN_RE, '');
}

function escapeHtml(str) {
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function formatTagsToEditorHtml(text) {
    if (!text) return '';
    return String(text)
        .split(TOKEN_RE)
        .map((part) => {
            if (!part) return '';
            if (part === '[b]') return '<b>';
            if (part === '[/b]') return '</b>';
            if (part === '[i]') return '<i>';
            if (part === '[/i]') return '</i>';
            if (part === '[u]') return '<u>';
            if (part === '[/u]') return '</u>';
            if (part.startsWith('[color=#') && part.endsWith(']')) {
                return `<font color="${escapeHtml(part.slice(7, -1))}">`;
            }
            if (part === '[/color]') return '</font>';
            if (part.startsWith('[url=') && part.endsWith(']')) {
                const href = part.slice(5, -1);
                return isSafeUrl(href)
                    ? `<a href="${escapeHtml(href)}" target="_blank" rel="noopener noreferrer" class="text-[#f5c518] underline underline-offset-2">`
                    : '';
            }
            if (part === '[/url]') return '</a>';
            return escapeHtml(part).replace(/\r?\n/g, '<br>');
        })
        .join('');
}

function rgbToHex(color) {
    if (!color) return null;
    const trimmed = String(color).trim();
    if (/^#[0-9a-fA-F]{6}$/.test(trimmed)) return trimmed.toLowerCase();
    if (/^#[0-9a-fA-F]{3}$/.test(trimmed)) {
        const [, r, g, b] = trimmed;
        return `#${r}${r}${g}${g}${b}${b}`.toLowerCase();
    }
    const m = trimmed.match(/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i);
    if (!m) return null;
    const toHex = (n) => Math.max(0, Math.min(255, Number(n))).toString(16).padStart(2, '0');
    return `#${toHex(m[1])}${toHex(m[2])}${toHex(m[3])}`;
}

function serializeEditorNode(node) {
    if (node.nodeType === Node.TEXT_NODE) {
        return node.textContent || '';
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return '';
    }

    const tag = node.tagName.toLowerCase();
    if (tag === 'br') {
        return '\n';
    }

    let inner = '';
    for (const child of node.childNodes) {
        inner += serializeEditorNode(child);
    }

    if (!inner && tag !== 'div' && tag !== 'p') {
        return '';
    }

    if (tag === 'a') {
        const href = node.getAttribute('href') || '';
        return isSafeUrl(href) ? `[url=${href}]${inner}[/url]` : inner;
    }
    if (tag === 'b' || tag === 'strong') {
        return `[b]${inner}[/b]`;
    }
    if (tag === 'i' || tag === 'em') {
        return `[i]${inner}[/i]`;
    }
    if (tag === 'u') {
        return `[u]${inner}[/u]`;
    }

    if (tag === 'font' || tag === 'span') {
        const rawColor = tag === 'font' ? node.getAttribute('color') : node.style?.color;
        const hex = rgbToHex(rawColor);
        let out = inner;
        if (node.style?.fontWeight === 'bold' || Number(node.style?.fontWeight) >= 600) {
            out = `[b]${out}[/b]`;
        }
        if (node.style?.fontStyle === 'italic') {
            out = `[i]${out}[/i]`;
        }
        if ((node.style?.textDecoration || '').includes('underline')) {
            out = `[u]${out}[/u]`;
        }
        if (hex) {
            out = `[color=${hex}]${out}[/color]`;
        }
        return out;
    }

    if (tag === 'div' || tag === 'p') {
        return inner === '' ? '\n' : `\n${inner}`;
    }

    return inner;
}

function serializeEditorRoot(rootEl) {
    if (!rootEl) return '';
    let raw = '';
    for (const child of rootEl.childNodes) {
        raw += serializeEditorNode(child);
    }
    return raw.replace(/^\n/, '').replace(/\u00a0/g, ' ');
}

// Safely parse limited BBCode tags into React nodes without dangerouslySetInnerHTML.
export function renderCommentBody(text, isAdmin = false) {
    if (!text) return null;
    if (!isAdmin) return text;

    const parts = String(text).split(TOKEN_RE);
    const stack = [{ type: 'root', children: [] }];
    let key = 0;

    const pushNode = (node) => {
        stack[stack.length - 1].children.push(node);
    };

    const wrapFrame = (frame) => {
        const k = `fmt-${key++}`;
        if (frame.type === 'b') return <strong key={k} className="font-bold text-[#f9f8ff]">{frame.children}</strong>;
        if (frame.type === 'i') return <em key={k} className="italic">{frame.children}</em>;
        if (frame.type === 'u') return <u key={k} className="underline underline-offset-2">{frame.children}</u>;
        if (frame.type === 'color') return <span key={k} style={{ color: frame.color }}>{frame.children}</span>;
        if (frame.type === 'url' && isSafeUrl(frame.href)) {
            return (
                <a
                    key={k}
                    href={frame.href}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-[#f5c518] underline underline-offset-2 hover:brightness-110 break-all"
                >
                    {frame.children}
                </a>
            );
        }
        return frame.children;
    };

    for (const part of parts) {
        if (!part) continue;

        if (part === '[b]' || part === '[i]' || part === '[u]') {
            stack.push({ type: part.slice(1, -1), children: [] });
        } else if (part.startsWith('[color=#') && part.endsWith(']')) {
            stack.push({ type: 'color', color: part.slice(7, -1), children: [] });
        } else if (part.startsWith('[url=') && part.endsWith(']')) {
            stack.push({ type: 'url', href: part.slice(5, -1), children: [] });
        } else if (part === '[/b]' || part === '[/i]' || part === '[/u]' || part === '[/color]' || part === '[/url]') {
            const closeType = part.slice(2, -1);
            const idx = stack.map((s) => s.type).lastIndexOf(closeType);
            if (idx > 0) {
                while (stack.length > idx) {
                    const frame = stack.pop();
                    pushNode(wrapFrame(frame));
                }
            } else {
                pushNode(part);
            }
        } else {
            pushNode(part);
        }
    }

    while (stack.length > 1) {
        const frame = stack.pop();
        pushNode(wrapFrame(frame));
    }

    return stack[0].children;
}

export function AdminRichEditor({ value, onChange, placeholder, minHeight = 84, autoFocus = false }) {
    const editorRef = useRef(null);
    const savedRangeRef = useRef(null);
    const lastSyncedValueRef = useRef(null);
    const [active, setActive] = useState({ b: false, i: false, u: false });
    const [isEmpty, setIsEmpty] = useState(!stripFormatTags(value).trim());
    const [linkOpen, setLinkOpen] = useState(false);
    const [linkUrl, setLinkUrl] = useState('');
    const [linkLabel, setLinkLabel] = useState('');
    const [linkError, setLinkError] = useState('');

    useEffect(() => {
        if (autoFocus && editorRef.current) {
            editorRef.current.focus();
        }
    }, [autoFocus]);

    // Sync editor DOM when parent initializes or resets value (e.g. edit mode or post-submit reset).
    useEffect(() => {
        const el = editorRef.current;
        if (!el) return;
        const normalized = String(value || '');
        if (normalized === '') {
            if (el.innerHTML !== '') {
                el.innerHTML = '';
            }
            lastSyncedValueRef.current = '';
            setIsEmpty(true);
            setActive({ b: false, i: false, u: false });
            setLinkOpen(false);
            setLinkUrl('');
            setLinkLabel('');
            setLinkError('');
            return;
        }
        if (normalized !== lastSyncedValueRef.current && serializeEditorRoot(el) !== normalized) {
            el.innerHTML = formatTagsToEditorHtml(normalized);
            lastSyncedValueRef.current = normalized;
            setIsEmpty(!stripFormatTags(normalized).trim());
        }
    }, [value]);

    const syncActiveFormats = () => {
        try {
            setActive({
                b: document.queryCommandState('bold'),
                i: document.queryCommandState('italic'),
                u: document.queryCommandState('underline'),
            });
        } catch {
            // ignore
        }
    };

    const emitChange = () => {
        const el = editorRef.current;
        if (!el) return;
        const serialized = serializeEditorRoot(el);
        const plain = stripFormatTags(serialized);
        lastSyncedValueRef.current = serialized;
        setIsEmpty(plain.trim().length === 0);
        onChange(serialized);
    };

    const exec = (cmd, arg = null) => {
        const el = editorRef.current;
        if (!el) return;
        el.focus();
        document.execCommand('styleWithCSS', false, false);
        document.execCommand(cmd, false, arg);
        emitChange();
        syncActiveFormats();
    };

    const openLinkDialog = () => {
        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0 && editorRef.current?.contains(sel.anchorNode)) {
            savedRangeRef.current = sel.getRangeAt(0).cloneRange();
            setLinkLabel(sel.toString());
        } else {
            savedRangeRef.current = null;
            setLinkLabel('');
        }
        setLinkUrl('');
        setLinkError('');
        setLinkOpen((prev) => !prev);
    };

    const applyLink = () => {
        const url = normalizeUrl(linkUrl);
        if (!url) {
            setLinkError('Geçerli bir http:// veya https:// adresi girin.');
            return;
        }
        const el = editorRef.current;
        if (!el) return;
        el.focus();

        const sel = window.getSelection();
        if (savedRangeRef.current && sel) {
            sel.removeAllRanges();
            sel.addRange(savedRangeRef.current);
        }

        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.target = '_blank';
        anchor.rel = 'noopener noreferrer';
        anchor.className = 'text-[#f5c518] underline underline-offset-2';
        anchor.textContent = linkLabel.trim() || url;

        if (sel && sel.rangeCount > 0 && el.contains(sel.anchorNode)) {
            const range = sel.getRangeAt(0);
            range.deleteContents();
            range.insertNode(anchor);
            range.setStartAfter(anchor);
            range.collapse(true);
            sel.removeAllRanges();
            sel.addRange(range);
        } else {
            el.appendChild(anchor);
        }

        savedRangeRef.current = null;
        setLinkOpen(false);
        setLinkUrl('');
        setLinkLabel('');
        setLinkError('');
        emitChange();
    };

    const handlePaste = (e) => {
        e.preventDefault();
        const text = e.clipboardData?.getData('text/plain') || '';
        document.execCommand('insertText', false, text);
        emitChange();
    };

    const btnClass = (isActive) =>
        `p-1.5 rounded-[7px] cursor-pointer transition-colors ${
            isActive
                ? 'bg-[#f5c518] text-[#0e1518]'
                : 'bg-[#161e24] hover:bg-[#2a343c] text-[#d5dbe0] hover:text-[#f9f8ff]'
        }`;

    return (
        <div className="w-full rounded-[12px] border border-[#2a343c] focus-within:border-[#f5c518] bg-[#1f2830] overflow-hidden transition-colors">
            <div className="flex items-center gap-1.5 flex-wrap px-2.5 py-2 bg-[#1a2229] border-b border-[#2a343c]/80">
                <button
                    type="button"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => exec('bold')}
                    title="Kalın (Ctrl+B)"
                    aria-label="Kalın"
                    className={btnClass(active.b)}
                >
                    <Bold className="size-3.5" />
                </button>
                <button
                    type="button"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => exec('italic')}
                    title="İtalik (Ctrl+I)"
                    aria-label="İtalik"
                    className={btnClass(active.i)}
                >
                    <Italic className="size-3.5" />
                </button>
                <button
                    type="button"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => exec('underline')}
                    title="Altı çizili (Ctrl+U)"
                    aria-label="Altı çizili"
                    className={btnClass(active.u)}
                >
                    <Underline className="size-3.5" />
                </button>
                <button
                    type="button"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={openLinkDialog}
                    title="Bağlantı ekle"
                    aria-label="Bağlantı ekle"
                    className={btnClass(linkOpen)}
                >
                    <Link2 className="size-3.5" />
                </button>
                <span className="w-px h-4 bg-[#2a343c] mx-0.5" />
                {ADMIN_FORMAT_COLORS.map((c) => (
                    <button
                        key={c.hex}
                        type="button"
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => exec('foreColor', c.hex)}
                        title={c.label}
                        aria-label={`${c.label} renk`}
                        className="size-5 rounded-full border border-[#ffffff30] hover:scale-110 cursor-pointer transition-transform"
                        style={{ backgroundColor: c.hex }}
                    />
                ))}
                <span className="w-px h-4 bg-[#2a343c] mx-0.5" />
                <button
                    type="button"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => exec('removeFormat')}
                    title="Biçimi temizle"
                    aria-label="Biçimi temizle"
                    className={btnClass(false)}
                >
                    <RemoveFormatting className="size-3.5" />
                </button>
            </div>

            {linkOpen && (
                <div className="flex flex-col gap-2 px-3 py-2.5 bg-[#161e24] border-b border-[#2a343c]/80">
                    <div className="flex flex-col sm:flex-row gap-2">
                        <input
                            type="text"
                            value={linkUrl}
                            onChange={(e) => {
                                setLinkUrl(e.target.value);
                                setLinkError('');
                            }}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    applyLink();
                                }
                            }}
                            placeholder="https://ornek.com"
                            className="flex-1 bg-[#1f2830] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] placeholder-[#6b747d] outline-none focus:border-[#f5c518]"
                        />
                        <input
                            type="text"
                            value={linkLabel}
                            onChange={(e) => setLinkLabel(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    applyLink();
                                }
                            }}
                            placeholder="Görünen metin (opsiyonel)"
                            className="flex-1 bg-[#1f2830] border border-[#2a343c] rounded-[8px] px-2.5 py-1.5 text-[12px] text-[#f9f8ff] placeholder-[#6b747d] outline-none focus:border-[#f5c518]"
                        />
                        <div className="flex items-center gap-1.5 shrink-0">
                            <button
                                type="button"
                                onClick={applyLink}
                                className="px-3 py-1.5 rounded-[8px] bg-[#f5c518] text-[#0e1518] text-[11px] font-bold cursor-pointer hover:brightness-105"
                            >
                                Ekle
                            </button>
                            <button
                                type="button"
                                onClick={() => setLinkOpen(false)}
                                className="px-2.5 py-1.5 rounded-[8px] bg-[#2a343c]/60 text-[#959ca3] hover:text-[#f9f8ff] text-[11px] font-medium cursor-pointer"
                            >
                                İptal
                            </button>
                        </div>
                    </div>
                    {linkError && <span className="text-[11px] text-[#f87171]">{linkError}</span>}
                </div>
            )}

            <div className="relative">
                {isEmpty && (
                    <span className="pointer-events-none select-none absolute left-3.5 top-2.5 text-[13px] text-[#6b747d]">
                        {placeholder}
                    </span>
                )}
                <div
                    ref={editorRef}
                    contentEditable
                    suppressContentEditableWarning
                    onInput={emitChange}
                    onKeyUp={syncActiveFormats}
                    onMouseUp={syncActiveFormats}
                    onFocus={syncActiveFormats}
                    onPaste={handlePaste}
                    style={{ minHeight }}
                    className="w-full px-3.5 py-2.5 text-[13px] text-[#f9f8ff] outline-none whitespace-pre-wrap break-words [overflow-wrap:anywhere]"
                />
            </div>
        </div>
    );
}
