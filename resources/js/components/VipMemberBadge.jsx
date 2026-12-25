import React from 'react';

export const DEFAULT_MEMBER_BADGE = {
    enabled: false,
    text: '',
    icon: '💎',
    text_color: '#38bdf8',
    bg_color: '#082f49',
    bg_opacity: 45,
    border_color: '#0ea5e9',
    border_width: 1,
    border_radius: 'full',
    glow: true,
    font_weight: 'semibold',
    padding_x: 10,
    padding_y: 2,
};

export const MEMBER_BADGE_PRESETS = [
    {
        id: 'diamond',
        label: 'Elmas Üye',
        config: {
            enabled: true,
            text: 'Elmas Üye',
            icon: '💎',
            text_color: '#38bdf8',
            bg_color: '#082f49',
            bg_opacity: 50,
            border_color: '#0ea5e9',
            border_width: 1,
            border_radius: 'full',
            glow: true,
            font_weight: 'semibold',
        },
    },
    {
        id: 'gold',
        label: 'Altın VIP',
        config: {
            enabled: true,
            text: 'Altın VIP',
            icon: '👑',
            text_color: '#f5c518',
            bg_color: '#422006',
            bg_opacity: 50,
            border_color: '#f5c518',
            border_width: 1,
            border_radius: 'full',
            glow: true,
            font_weight: 'bold',
        },
    },
    {
        id: 'ruby',
        label: 'Yakut Üye',
        config: {
            enabled: true,
            text: 'Yakut Üye',
            icon: '🔥',
            text_color: '#fb7185',
            bg_color: '#4c0519',
            bg_opacity: 55,
            border_color: '#f43f5e',
            border_width: 1,
            border_radius: 'full',
            glow: true,
            font_weight: 'semibold',
        },
    },
    {
        id: 'emerald',
        label: 'Zümrüt Üye',
        config: {
            enabled: true,
            text: 'Zümrüt Üye',
            icon: '⚡',
            text_color: '#34d399',
            bg_color: '#022c22',
            bg_opacity: 55,
            border_color: '#10b981',
            border_width: 1,
            border_radius: 'full',
            glow: true,
            font_weight: 'semibold',
        },
    },
    {
        id: 'violet',
        label: 'Platin Neon',
        config: {
            enabled: true,
            text: 'Platin Üye',
            icon: '✨',
            text_color: '#c084fc',
            bg_color: '#2e1065',
            bg_opacity: 55,
            border_color: '#a855f7',
            border_width: 1,
            border_radius: 'full',
            glow: true,
            font_weight: 'semibold',
        },
    },
];

function hexToRgba(hex, opacityPercent = 50) {
    const clean = String(hex || '#082f49').replace('#', '').trim();
    const fullHex = clean.length === 3
        ? clean.split('').map((c) => c + c).join('')
        : clean.padEnd(6, '0').slice(0, 6);
    const num = parseInt(fullHex, 16);
    if (Number.isNaN(num)) {
        return `rgba(8, 47, 73, ${(opacityPercent ?? 50) / 100})`;
    }
    const r = (num >> 16) & 255;
    const g = (num >> 8) & 255;
    const b = num & 255;
    const alpha = Math.max(0, Math.min(100, Number(opacityPercent ?? 50))) / 100;
    return `rgba(${r}, ${g}, ${b}, ${alpha})`;
}

export function normalizeMemberBadge(raw) {
    if (!raw || typeof raw !== 'object') {
        return { ...DEFAULT_MEMBER_BADGE };
    }
    return {
        ...DEFAULT_MEMBER_BADGE,
        ...raw,
        enabled: Boolean(raw.enabled),
        bg_opacity: raw.bg_opacity !== undefined && raw.bg_opacity !== null ? Number(raw.bg_opacity) : DEFAULT_MEMBER_BADGE.bg_opacity,
        border_width: raw.border_width !== undefined && raw.border_width !== null ? Number(raw.border_width) : DEFAULT_MEMBER_BADGE.border_width,
        glow: raw.glow !== undefined ? Boolean(raw.glow) : DEFAULT_MEMBER_BADGE.glow,
        padding_x: raw.padding_x !== undefined && raw.padding_x !== null ? Number(raw.padding_x) : DEFAULT_MEMBER_BADGE.padding_x,
        padding_y: raw.padding_y !== undefined && raw.padding_y !== null ? Number(raw.padding_y) : DEFAULT_MEMBER_BADGE.padding_y,
    };
}

export default function VipMemberBadge({ badge, fallbackText = '', size = 'md', className = '' }) {
    if (!badge || !badge.enabled) {
        return null;
    }

    const cfg = normalizeMemberBadge(badge);
    const label = (cfg.text || fallbackText || '').trim();
    if (!label && !cfg.icon) {
        return null;
    }

    const radiusMap = {
        full: '9999px',
        lg: '8px',
        md: '5px',
    };

    const weightMap = {
        medium: 500,
        semibold: 600,
        bold: 700,
    };

    const sizeClasses = size === 'sm'
        ? 'text-[10.5px] gap-1 leading-tight'
        : 'text-[11.5px] gap-1.5 leading-tight';

    const borderColor = cfg.border_color || '#0ea5e9';
    const borderWidth = Math.max(0, Math.min(4, Number(cfg.border_width ?? 1)));
    const paddingX = Math.max(0, Math.min(32, Number(cfg.padding_x ?? DEFAULT_MEMBER_BADGE.padding_x)));
    const paddingY = Math.max(0, Math.min(16, Number(cfg.padding_y ?? DEFAULT_MEMBER_BADGE.padding_y)));

    const style = {
        color: cfg.text_color || '#38bdf8',
        backgroundColor: hexToRgba(cfg.bg_color, cfg.bg_opacity),
        border: borderWidth > 0 ? `${borderWidth}px solid ${borderColor}` : 'none',
        borderRadius: radiusMap[cfg.border_radius] || '9999px',
        fontWeight: weightMap[cfg.font_weight] || 600,
        paddingLeft: `${paddingX}px`,
        paddingRight: `${paddingX}px`,
        paddingTop: `${paddingY}px`,
        paddingBottom: `${paddingY}px`,
        boxShadow: cfg.glow ? `0 0 10px ${hexToRgba(borderColor, 32)}` : undefined,
    };

    return (
        <span
            className={`inline-flex items-center w-fit select-none whitespace-nowrap ${sizeClasses} ${className}`}
            style={style}
        >
            {cfg.icon && <span className="leading-none shrink-0">{cfg.icon}</span>}
            {label && <span>{label}</span>}
        </span>
    );
}
