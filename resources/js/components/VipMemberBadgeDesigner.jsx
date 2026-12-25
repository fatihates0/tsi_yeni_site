import React, { useEffect, useState } from 'react';
import { Sparkles, Copy, Check, ClipboardPaste } from 'lucide-react';
import VipMemberBadge, { MEMBER_BADGE_PRESETS, normalizeMemberBadge } from './VipMemberBadge';

const COPIED_BADGE_STORAGE_KEY = 'tsi_copied_vip_member_badge';

const ICON_SUGGESTIONS = ['💎', '👑', '⭐', '🔥', '⚡', '✨', '🛡️', '🎬', '🎧', '🏆', '🚀', '💠'];

export default function VipMemberBadgeDesigner({ value, onChange, planName = '' }) {
    const cfg = normalizeMemberBadge(value);
    const [copiedNow, setCopiedNow] = useState(false);
    const [copiedBadge, setCopiedBadge] = useState(null);

    useEffect(() => {
        try {
            const raw = localStorage.getItem(COPIED_BADGE_STORAGE_KEY);
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed && typeof parsed === 'object') {
                    setCopiedBadge(normalizeMemberBadge({ ...parsed, enabled: true }));
                }
            }
        } catch {
            // ignore invalid storage
        }
    }, []);

    const update = (patch) => {
        onChange({ ...cfg, ...patch });
    };

    const handleCopyDesign = () => {
        const snapshot = normalizeMemberBadge({ ...cfg, enabled: true });
        try {
            localStorage.setItem(COPIED_BADGE_STORAGE_KEY, JSON.stringify(snapshot));
            setCopiedBadge(snapshot);
        } catch {
            // ignore storage errors
        }
        if (navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(JSON.stringify(snapshot)).catch(() => {});
        }
        setCopiedNow(true);
        setTimeout(() => setCopiedNow(false), 2000);
    };

    const handlePasteDesign = () => {
        if (!copiedBadge) return;
        onChange(normalizeMemberBadge({ ...copiedBadge, enabled: true }));
    };

    const previewBadge = {
        ...cfg,
        enabled: true,
        text: cfg.text || planName || 'Elmas Üye',
    };

    const inputCls =
        'w-full bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[13px] text-[#f9f8ff] focus:outline-none focus:border-[#f5c518]';

    return (
        <div className="space-y-4">
            <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                <div className="min-w-0">
                    <h3 className="font-bold text-[14px] text-[#f5c518] flex items-center gap-2">
                        <Sparkles className="size-4 shrink-0" />
                        <span>Üye Başlığı / Rozet Tasarımı</span>
                    </h3>
                    <p className="text-[11px] text-[#959ca3] mt-0.5">
                        Bu pakete sahip üyelerin üye listesinde ve sağ üst profil alanında kullanıcı adının altında görünecek özel başlığı tasarlayın.
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2 shrink-0 md:justify-end">
                    {cfg.enabled && (
                        <button
                            type="button"
                            onClick={handleCopyDesign}
                            className="inline-flex items-center gap-1.5 bg-[#0e1518] hover:bg-[#1f2830] border border-[#2a343c] hover:border-[#f5c518]/60 rounded-[10px] px-3 py-2 text-[12px] font-semibold text-[#f9f8ff] transition-colors cursor-pointer"
                        >
                            {copiedNow ? (
                                <>
                                    <Check className="size-3.5 text-emerald-400" />
                                    <span className="text-emerald-400">Kopyalandı</span>
                                </>
                            ) : (
                                <>
                                    <Copy className="size-3.5 text-[#959ca3]" />
                                    <span>Ayarları Kopyala</span>
                                </>
                            )}
                        </button>
                    )}
                    {copiedBadge && (
                        <button
                            type="button"
                            onClick={handlePasteDesign}
                            className="inline-flex items-center gap-1.5 bg-[#f5c518]/10 hover:bg-[#f5c518]/20 border border-[#f5c518]/40 rounded-[10px] px-3 py-2 text-[12px] font-semibold text-[#f5c518] transition-colors cursor-pointer"
                            title="Kopyalanan özel başlık tasarımını bu pakete uygula"
                        >
                            <ClipboardPaste className="size-3.5" />
                            <span>Kopyalananı Yapıştır</span>
                        </button>
                    )}
                    <label className="inline-flex items-center gap-2.5 cursor-pointer bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-2">
                        <input
                            type="checkbox"
                            checked={cfg.enabled}
                            onChange={(e) =>
                                update({
                                    enabled: e.target.checked,
                                    text: cfg.text || planName || '',
                                })
                            }
                            className="accent-[#f5c518] size-4"
                        />
                        <span className="text-[12px] font-semibold text-[#f9f8ff]">Özel Başlık Aktif</span>
                    </label>
                </div>
            </div>

            {cfg.enabled && (
                <div className="bg-[#0e1518] border border-[#2a343c] rounded-[14px] p-4 space-y-4">
                    {/* Presets */}
                    <div>
                        <div className="text-[11px] font-semibold text-[#959ca3] mb-2">Hazır Şablonlar</div>
                        <div className="flex flex-wrap gap-2">
                            {MEMBER_BADGE_PRESETS.map((preset) => (
                                <button
                                    key={preset.id}
                                    type="button"
                                    onClick={() =>
                                        onChange({
                                            ...preset.config,
                                            text: cfg.text?.trim() ? cfg.text : preset.config.text,
                                        })
                                    }
                                    className="bg-[#161e24] hover:bg-[#1f2830] border border-[#2a343c] hover:border-[#f5c518]/60 rounded-[10px] px-2.5 py-1.5 transition-colors cursor-pointer"
                                >
                                    <VipMemberBadge badge={preset.config} size="sm" />
                                </button>
                            ))}
                        </div>
                    </div>

                    {/* Text & Icon */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">
                                Başlık Metni
                            </label>
                            <input
                                type="text"
                                maxLength={60}
                                value={cfg.text}
                                onChange={(e) => update({ text: e.target.value })}
                                placeholder={planName || 'Örn: Elmas Üye'}
                                className={inputCls}
                            />
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">
                                İkon / Emoji (opsiyonel)
                            </label>
                            <div className="flex items-center gap-2">
                                <input
                                    type="text"
                                    maxLength={16}
                                    value={cfg.icon}
                                    onChange={(e) => update({ icon: e.target.value })}
                                    placeholder="💎"
                                    className="w-20 bg-[#0e1518] border border-[#2a343c] rounded-[10px] px-3 py-2 text-[14px] text-center text-[#f9f8ff] focus:outline-none focus:border-[#f5c518]"
                                />
                                <div className="flex flex-wrap gap-1">
                                    {ICON_SUGGESTIONS.map((emoji) => (
                                        <button
                                            key={emoji}
                                            type="button"
                                            onClick={() => update({ icon: emoji })}
                                            className={`size-8 rounded-[8px] border text-[14px] flex items-center justify-center cursor-pointer transition-colors ${
                                                cfg.icon === emoji
                                                    ? 'bg-[#f5c518]/15 border-[#f5c518]'
                                                    : 'bg-[#161e24] border-[#2a343c] hover:border-[#959ca3]'
                                            }`}
                                        >
                                            {emoji}
                                        </button>
                                    ))}
                                    {cfg.icon && (
                                        <button
                                            type="button"
                                            onClick={() => update({ icon: '' })}
                                            className="px-2 h-8 rounded-[8px] border border-[#2a343c] bg-[#161e24] text-[11px] text-[#959ca3] hover:text-red-400 cursor-pointer"
                                        >
                                            Kaldır
                                        </button>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Colors & Opacity */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">Yazı Rengi</label>
                            <div className="flex items-center gap-2">
                                <input
                                    type="color"
                                    value={cfg.text_color}
                                    onChange={(e) => update({ text_color: e.target.value })}
                                    className="size-9 rounded-[8px] bg-transparent border border-[#2a343c] cursor-pointer shrink-0"
                                />
                                <input
                                    type="text"
                                    value={cfg.text_color}
                                    onChange={(e) => update({ text_color: e.target.value })}
                                    className={inputCls}
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">Arka Plan Rengi</label>
                            <div className="flex items-center gap-2">
                                <input
                                    type="color"
                                    value={cfg.bg_color}
                                    onChange={(e) => update({ bg_color: e.target.value })}
                                    className="size-9 rounded-[8px] bg-transparent border border-[#2a343c] cursor-pointer shrink-0"
                                />
                                <input
                                    type="text"
                                    value={cfg.bg_color}
                                    onChange={(e) => update({ bg_color: e.target.value })}
                                    className={inputCls}
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">
                                Arka Plan Saydamlığı ({cfg.bg_opacity}%)
                            </label>
                            <input
                                type="range"
                                min="0"
                                max="100"
                                value={cfg.bg_opacity}
                                onChange={(e) => update({ bg_opacity: Number(e.target.value) })}
                                className="w-full accent-[#f5c518] mt-2 cursor-pointer"
                            />
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">Çerçeve Rengi</label>
                            <div className="flex items-center gap-2">
                                <input
                                    type="color"
                                    value={cfg.border_color}
                                    onChange={(e) => update({ border_color: e.target.value })}
                                    className="size-9 rounded-[8px] bg-transparent border border-[#2a343c] cursor-pointer shrink-0"
                                />
                                <input
                                    type="text"
                                    value={cfg.border_color}
                                    onChange={(e) => update({ border_color: e.target.value })}
                                    className={inputCls}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Shape & Effects */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">Çerçeve Kalınlığı</label>
                            <select
                                value={cfg.border_width}
                                onChange={(e) => update({ border_width: Number(e.target.value) })}
                                className={inputCls}
                            >
                                <option value={0}>Çerçevesiz (0px)</option>
                                <option value={1}>İnce (1px)</option>
                                <option value={2}>Orta (2px)</option>
                                <option value={3}>Kalın (3px)</option>
                            </select>
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">Köşe Yuvarlaklığı</label>
                            <select
                                value={cfg.border_radius}
                                onChange={(e) => update({ border_radius: e.target.value })}
                                className={inputCls}
                            >
                                <option value="full">Tam Oval (Pill)</option>
                                <option value="lg">Yumuşak (8px)</option>
                                <option value="md">Karemsi (5px)</option>
                            </select>
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">Yazı Kalınlığı</label>
                            <select
                                value={cfg.font_weight}
                                onChange={(e) => update({ font_weight: e.target.value })}
                                className={inputCls}
                            >
                                <option value="medium">Normal (Medium)</option>
                                <option value="semibold">Yarı Kalın (Semibold)</option>
                                <option value="bold">Kalın (Bold)</option>
                            </select>
                        </div>
                        <label className="inline-flex items-center gap-2 cursor-pointer bg-[#161e24] border border-[#2a343c] rounded-[10px] px-3 py-2 h-[38px]">
                            <input
                                type="checkbox"
                                checked={cfg.glow}
                                onChange={(e) => update({ glow: e.target.checked })}
                                className="accent-[#f5c518]"
                            />
                            <span className="text-[12px] font-semibold text-[#f9f8ff]">Işıltı (Glow) Efekti</span>
                        </label>
                    </div>

                    {/* Padding */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">
                                Sağ / Sol İç Boşluk ({cfg.padding_x}px)
                            </label>
                            <input
                                type="range"
                                min="0"
                                max="24"
                                value={cfg.padding_x}
                                onChange={(e) => update({ padding_x: Number(e.target.value) })}
                                className="w-full accent-[#f5c518] cursor-pointer"
                            />
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-[#959ca3] mb-1.5">
                                Üst / Alt İç Boşluk ({cfg.padding_y}px)
                            </label>
                            <input
                                type="range"
                                min="0"
                                max="12"
                                value={cfg.padding_y}
                                onChange={(e) => update({ padding_y: Number(e.target.value) })}
                                className="w-full accent-[#f5c518] cursor-pointer"
                            />
                        </div>
                    </div>

                    {/* Live Previews */}
                    <div className="border-t border-[#2a343c] pt-3">
                        <div className="text-[11px] font-semibold text-[#959ca3] mb-2.5">Canlı Önizleme</div>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            {/* Member List Preview */}
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[12px] p-3">
                                <div className="text-[10px] uppercase tracking-wider text-[#959ca3] mb-2">Üye Listesi Görünümü</div>
                                <div className="flex items-center gap-3">
                                    <div className="size-9 rounded-full bg-[#2a343c] flex items-center justify-center text-[13px] font-bold text-[#f9f8ff] shrink-0">
                                        N
                                    </div>
                                    <div className="flex flex-col gap-1">
                                        <span className="font-semibold text-[#f9f8ff] text-[13px] leading-tight">ÖrnekKullanıcı</span>
                                        <VipMemberBadge badge={previewBadge} fallbackText={planName} size="md" />
                                    </div>
                                </div>
                            </div>

                            {/* Navbar Profile Pill Preview */}
                            <div className="bg-[#161e24] border border-[#2a343c] rounded-[12px] p-3">
                                <div className="text-[10px] uppercase tracking-wider text-[#959ca3] mb-2">Sağ Üst Profil Alanı Görünümü</div>
                                <div className="inline-flex items-center gap-2.5 bg-[#1f2830] pl-2 pr-3.5 py-1.5 rounded-[24px]">
                                    <div className="size-[34px] rounded-full bg-[#2a343c] flex items-center justify-center text-[13px] font-bold text-[#f9f8ff] shrink-0">
                                        N
                                    </div>
                                    <div className="flex flex-col items-start gap-0.5">
                                        <span className="font-semibold text-[#f9f8ff] text-[13px] leading-tight">ÖrnekKullanıcı</span>
                                        <VipMemberBadge badge={previewBadge} fallbackText={planName} size="sm" />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
