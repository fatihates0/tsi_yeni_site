import React, { useState } from 'react';
import { AlertTriangle, Check, Copy, Info, Lightbulb, X, ZoomIn } from 'lucide-react';

function isSafeUrl(url) {
    if (!url || typeof url !== 'string') return false;
    const trimmed = url.trim();
    if (trimmed.startsWith('/')) return true;
    try {
        const parsed = new URL(trimmed);
        return parsed.protocol === 'http:' || parsed.protocol === 'https:';
    } catch {
        return false;
    }
}

function renderInline(text, keyPrefix = 'in') {
    if (!text) return null;
    const parts = [];
    const regex = /(\*\*[^*]+\*\*|\*[^*]+\*|`[^`]+`|\[[^\]]+\]\([^)]+\))/g;
    let lastIndex = 0;
    let match;
    let idx = 0;

    while ((match = regex.exec(text)) !== null) {
        if (match.index > lastIndex) {
            parts.push(text.slice(lastIndex, match.index));
        }

        const token = match[0];
        const key = `${keyPrefix}-${idx++}`;

        if (token.startsWith('**') && token.endsWith('**')) {
            parts.push(
                <strong key={key} className="font-semibold text-white">
                    {token.slice(2, -2)}
                </strong>,
            );
        } else if (token.startsWith('*') && token.endsWith('*')) {
            parts.push(
                <em key={key} className="italic text-zinc-200">
                    {token.slice(1, -1)}
                </em>,
            );
        } else if (token.startsWith('`') && token.endsWith('`')) {
            parts.push(
                <code
                    key={key}
                    className="rounded bg-zinc-800/90 px-1.5 py-0.5 font-mono text-[0.875em] text-amber-300 border border-zinc-700/70"
                >
                    {token.slice(1, -1)}
                </code>,
            );
        } else if (token.startsWith('[')) {
            const linkMatch = token.match(/^\[([^\]]+)\]\(([^)]+)\)$/);
            if (linkMatch && isSafeUrl(linkMatch[2])) {
                const isExternal = /^https?:\/\//i.test(linkMatch[2]);
                parts.push(
                    <a
                        key={key}
                        href={linkMatch[2]}
                        target={isExternal ? '_blank' : undefined}
                        rel={isExternal ? 'noopener noreferrer' : undefined}
                        className="text-amber-400 underline decoration-amber-400/40 underline-offset-4 hover:text-amber-300 transition-colors"
                    >
                        {linkMatch[1]}
                    </a>,
                );
            } else {
                parts.push(token);
            }
        }

        lastIndex = regex.lastIndex;
    }

    if (lastIndex < text.length) {
        parts.push(text.slice(lastIndex));
    }

    return parts;
}

function CodeBlock({ code, lang }) {
    const [copied, setCopied] = useState(false);

    const handleCopy = () => {
        navigator.clipboard?.writeText(code).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1800);
        });
    };

    return (
        <div className="my-4 overflow-hidden rounded-xl border border-zinc-800 bg-zinc-950/90">
            <div className="flex items-center justify-between border-b border-zinc-800/80 bg-zinc-900/70 px-3.5 py-1.5 text-xs text-zinc-400">
                <span className="font-mono uppercase tracking-wider">{lang || 'kod'}</span>
                <button
                    type="button"
                    onClick={handleCopy}
                    className="inline-flex items-center gap-1 rounded px-2 py-0.5 text-zinc-300 hover:bg-zinc-800 hover:text-white transition-colors"
                >
                    {copied ? <Check className="h-3.5 w-3.5 text-emerald-400" /> : <Copy className="h-3.5 w-3.5" />}
                    {copied ? 'Kopyalandı' : 'Kopyala'}
                </button>
            </div>
            <pre className="overflow-x-auto p-4 font-mono text-xs sm:text-sm leading-relaxed text-zinc-200">
                <code>{code}</code>
            </pre>
        </div>
    );
}

function parseBlocks(content) {
    const lines = String(content || '').replace(/\r\n/g, '\n').split('\n');
    const blocks = [];
    let i = 0;

    while (i < lines.length) {
        const line = lines[i];
        const trimmed = line.trim();

        if (!trimmed) {
            i++;
            continue;
        }

        // Fenced code block
        if (trimmed.startsWith('```')) {
            const lang = trimmed.slice(3).trim();
            const codeLines = [];
            i++;
            while (i < lines.length && !lines[i].trim().startsWith('```')) {
                codeLines.push(lines[i]);
                i++;
            }
            i++; // skip closing ```
            blocks.push({ type: 'code', lang, code: codeLines.join('\n') });
            continue;
        }

        // Video block: ::video[caption](url)
        const videoMatch = trimmed.match(/^::video\[([^\]]*)\]\(([^)]+)\)$/);
        if (videoMatch) {
            blocks.push({ type: 'video', caption: videoMatch[1], url: videoMatch[2].trim() });
            i++;
            continue;
        }

        // Image block: ![alt](url)
        const imgMatch = trimmed.match(/^!\[([^\]]*)\]\(([^)]+)\)$/);
        if (imgMatch) {
            blocks.push({ type: 'image', alt: imgMatch[1], url: imgMatch[2].trim() });
            i++;
            continue;
        }

        // Headings
        if (trimmed.startsWith('### ')) {
            blocks.push({ type: 'h3', text: trimmed.slice(4).trim() });
            i++;
            continue;
        }
        if (trimmed.startsWith('## ')) {
            blocks.push({ type: 'h2', text: trimmed.slice(3).trim() });
            i++;
            continue;
        }
        if (trimmed.startsWith('# ')) {
            blocks.push({ type: 'h2', text: trimmed.slice(2).trim() });
            i++;
            continue;
        }

        // Callout / blockquote
        if (trimmed.startsWith('>')) {
            const quoteLines = [];
            while (i < lines.length && lines[i].trim().startsWith('>')) {
                quoteLines.push(lines[i].trim().replace(/^>\s?/, ''));
                i++;
            }
            const first = quoteLines[0] || '';
            let variant = 'info';
            if (/^\[!(TIP|İPUCU)\]/i.test(first)) {
                variant = 'tip';
                quoteLines[0] = first.replace(/^\[!(TIP|İPUCU)\]\s*/i, '');
            } else if (/^\[!(WARNING|UYARI)\]/i.test(first)) {
                variant = 'warning';
                quoteLines[0] = first.replace(/^\[!(WARNING|UYARI)\]\s*/i, '');
            } else if (/^\[!(INFO|BİLGİ)\]/i.test(first)) {
                variant = 'info';
                quoteLines[0] = first.replace(/^\[!(INFO|BİLGİ)\]\s*/i, '');
            }
            blocks.push({ type: 'callout', variant, lines: quoteLines.filter(Boolean) });
            continue;
        }

        // Unordered list
        if (/^[-*]\s+/.test(trimmed)) {
            const items = [];
            while (i < lines.length && /^[-*]\s+/.test(lines[i].trim())) {
                items.push(lines[i].trim().replace(/^[-*]\s+/, ''));
                i++;
            }
            blocks.push({ type: 'ul', items });
            continue;
        }

        // Ordered list
        if (/^\d+\.\s+/.test(trimmed)) {
            const items = [];
            while (i < lines.length && /^\d+\.\s+/.test(lines[i].trim())) {
                items.push(lines[i].trim().replace(/^\d+\.\s+/, ''));
                i++;
            }
            blocks.push({ type: 'ol', items });
            continue;
        }

        // Paragraph
        const paraLines = [];
        while (
            i < lines.length &&
            lines[i].trim() !== '' &&
            !lines[i].trim().startsWith('#') &&
            !lines[i].trim().startsWith('```') &&
            !lines[i].trim().startsWith('>') &&
            !/^[-*]\s+/.test(lines[i].trim()) &&
            !/^\d+\.\s+/.test(lines[i].trim()) &&
            !/^!\[[^\]]*\]\([^)]+\)$/.test(lines[i].trim()) &&
            !/^::video\[[^\]]*\]\([^)]+\)$/.test(lines[i].trim())
        ) {
            paraLines.push(lines[i].trim());
            i++;
        }
        if (paraLines.length > 0) {
            blocks.push({ type: 'p', text: paraLines.join(' ') });
        } else {
            i++;
        }
    }

    return blocks;
}

export default function KbContentRenderer({ content }) {
    const [lightbox, setLightbox] = useState(null);
    const blocks = parseBlocks(content);

    if (!blocks.length) {
        return <p className="text-sm text-zinc-500 italic">İçerik henüz eklenmemiş.</p>;
    }

    return (
        <>
            <div className="space-y-4 text-zinc-300 leading-relaxed">
                {blocks.map((block, index) => {
                    if (block.type === 'h2') {
                        return (
                            <h2
                                key={index}
                                className="pt-4 pb-1 text-xl font-bold text-white border-b border-zinc-800/80"
                            >
                                {renderInline(block.text, `h2-${index}`)}
                            </h2>
                        );
                    }

                    if (block.type === 'h3') {
                        return (
                            <h3 key={index} className="pt-2 text-lg font-semibold text-zinc-100">
                                {renderInline(block.text, `h3-${index}`)}
                            </h3>
                        );
                    }

                    if (block.type === 'p') {
                        return (
                            <p key={index} className="text-[15px] leading-7 text-zinc-300">
                                {renderInline(block.text, `p-${index}`)}
                            </p>
                        );
                    }

                    if (block.type === 'ul') {
                        return (
                            <ul key={index} className="space-y-2 pl-5 list-disc marker:text-amber-400 text-[15px]">
                                {block.items.map((item, idx) => (
                                    <li key={idx} className="leading-relaxed text-zinc-300">
                                        {renderInline(item, `ul-${index}-${idx}`)}
                                    </li>
                                ))}
                            </ul>
                        );
                    }

                    if (block.type === 'ol') {
                        return (
                            <ol key={index} className="space-y-2.5 text-[15px]">
                                {block.items.map((item, idx) => (
                                    <li key={idx} className="flex items-start gap-3">
                                        <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-amber-500/15 border border-amber-500/30 text-xs font-bold text-amber-300">
                                            {idx + 1}
                                        </span>
                                        <span className="leading-relaxed text-zinc-300">
                                            {renderInline(item, `ol-${index}-${idx}`)}
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        );
                    }

                    if (block.type === 'callout') {
                        const styles = {
                            tip: {
                                box: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-100',
                                icon: <Lightbulb className="h-5 w-5 text-emerald-400 shrink-0 mt-0.5" />,
                            },
                            warning: {
                                box: 'border-amber-500/30 bg-amber-500/10 text-amber-100',
                                icon: <AlertTriangle className="h-5 w-5 text-amber-400 shrink-0 mt-0.5" />,
                            },
                            info: {
                                box: 'border-sky-500/30 bg-sky-500/10 text-sky-100',
                                icon: <Info className="h-5 w-5 text-sky-400 shrink-0 mt-0.5" />,
                            },
                        }[block.variant];

                        return (
                            <div
                                key={index}
                                className={`flex items-start gap-3 rounded-xl border p-4 text-sm leading-relaxed ${styles.box}`}
                            >
                                {styles.icon}
                                <div className="space-y-1">
                                    {block.lines.map((l, idx) => (
                                        <p key={idx}>{renderInline(l, `co-${index}-${idx}`)}</p>
                                    ))}
                                </div>
                            </div>
                        );
                    }

                    if (block.type === 'code') {
                        return <CodeBlock key={index} code={block.code} lang={block.lang} />;
                    }

                    if (block.type === 'image' && isSafeUrl(block.url)) {
                        return (
                            <figure
                                key={index}
                                className="my-5 overflow-hidden rounded-xl border border-zinc-800 bg-zinc-950/60"
                            >
                                <button
                                    type="button"
                                    onClick={() => setLightbox({ url: block.url, alt: block.alt })}
                                    className="group relative block w-full text-left focus:outline-none"
                                >
                                    <img
                                        src={block.url}
                                        alt={block.alt || 'Rehber görseli'}
                                        loading="lazy"
                                        className="max-h-[520px] w-full object-contain bg-black/40"
                                    />
                                    <span className="absolute right-3 top-3 inline-flex items-center gap-1 rounded-lg bg-black/70 px-2.5 py-1 text-xs text-zinc-200 opacity-0 backdrop-blur transition-opacity group-hover:opacity-100">
                                        <ZoomIn className="h-3.5 w-3.5" />
                                        Büyüt
                                    </span>
                                </button>
                                {block.alt && (
                                    <figcaption className="border-t border-zinc-800/80 px-3.5 py-2 text-xs text-zinc-400">
                                        {block.alt}
                                    </figcaption>
                                )}
                            </figure>
                        );
                    }

                    if (block.type === 'video' && isSafeUrl(block.url)) {
                        return (
                            <figure
                                key={index}
                                className="my-5 overflow-hidden rounded-xl border border-zinc-800 bg-zinc-950/80"
                            >
                                <video
                                    controls
                                    preload="metadata"
                                    playsInline
                                    src={block.url}
                                    className="max-h-[520px] w-full bg-black"
                                />
                                {block.caption && (
                                    <figcaption className="border-t border-zinc-800/80 px-3.5 py-2 text-xs text-zinc-400">
                                        {block.caption}
                                    </figcaption>
                                )}
                            </figure>
                        );
                    }

                    return null;
                })}
            </div>

            {lightbox && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/85 p-4 backdrop-blur-sm"
                    onClick={() => setLightbox(null)}
                >
                    <button
                        type="button"
                        onClick={() => setLightbox(null)}
                        className="absolute right-4 top-4 rounded-full bg-zinc-900/90 p-2 text-zinc-300 hover:text-white border border-zinc-700"
                    >
                        <X className="h-5 w-5" />
                    </button>
                    <div className="max-h-[90vh] max-w-5xl" onClick={(e) => e.stopPropagation()}>
                        <img
                            src={lightbox.url}
                            alt={lightbox.alt || 'Görsel önizleme'}
                            className="max-h-[84vh] w-auto rounded-xl border border-zinc-800 object-contain"
                        />
                        {lightbox.alt && (
                            <p className="mt-2 text-center text-sm text-zinc-300">{lightbox.alt}</p>
                        )}
                    </div>
                </div>
            )}
        </>
    );
}
