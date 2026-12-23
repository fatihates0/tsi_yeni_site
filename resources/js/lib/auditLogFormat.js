export function getActionBadgeClass(action) {
    const a = (action || '').toLowerCase();
    if (
        a.includes('denied') ||
        a.includes('delete') ||
        a.includes('suspend') ||
        a.includes('ban') ||
        a.includes('failed') ||
        a.includes('conflict')
    ) {
        return 'bg-red-500/15 text-red-400';
    }
    if (
        a.includes('create') ||
        a.includes('activate') ||
        a.includes('unban') ||
        a.includes('approve') ||
        a.includes('verified') ||
        a.includes('registered')
    ) {
        return 'bg-emerald-500/15 text-emerald-400';
    }
    if (
        a.includes('update') ||
        a.includes('sync') ||
        a.includes('override') ||
        a.includes('request') ||
        a.includes('resent') ||
        a.includes('reset')
    ) {
        return 'bg-[#f5c518]/15 text-[#f5c518]';
    }
    return 'bg-[#1f2830] text-[#959ca3]';
}

export function formatJson(val) {
    if (val === null || val === undefined) return '—';
    if (typeof val === 'string') {
        try {
            return JSON.stringify(JSON.parse(val), null, 2);
        } catch {
            return val;
        }
    }
    return JSON.stringify(val, null, 2);
}

export function summarizeAuditLog(log) {
    if (!log) return '';
    const oldV = log.old_values && typeof log.old_values === 'object' ? log.old_values : null;
    const newV = log.new_values && typeof log.new_values === 'object' ? log.new_values : null;
    const meta = log.metadata && typeof log.metadata === 'object' ? log.metadata : null;

    const parts = [];

    if (oldV?.email && newV?.pending_email) {
        parts.push(`Onay bekleyen e-posta: ${oldV.email} → ${newV.pending_email}`);
    } else if (oldV?.email && newV?.email && oldV.email !== newV.email) {
        parts.push(`E-posta: ${oldV.email} → ${newV.email}`);
    } else if (meta?.email) {
        parts.push(`E-posta: ${meta.email}`);
    }

    if (meta?.reason) {
        parts.push(`Sebep: ${meta.reason}`);
    }

    if (parts.length > 0) {
        return parts.join(' • ');
    }

    if (newV) {
        const keys = Object.keys(newV).slice(0, 3);
        if (keys.length > 0) {
            return keys
                .map((k) => {
                    const prev = oldV && k in oldV ? `${String(oldV[k])} → ` : '';
                    const nextVal = typeof newV[k] === 'object' ? JSON.stringify(newV[k]) : String(newV[k]);
                    return `${k}: ${prev}${nextVal}`;
                })
                .join(' • ');
        }
    }

    if (meta) {
        const keys = Object.keys(meta).slice(0, 3);
        if (keys.length > 0) {
            return keys
                .map((k) => `${k}: ${typeof meta[k] === 'object' ? JSON.stringify(meta[k]) : String(meta[k])}`)
                .join(' • ');
        }
    }

    return '';
}
