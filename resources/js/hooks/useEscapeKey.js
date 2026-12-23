import { useEffect, useRef } from 'react';

const escapeStack = [];
let listening = false;

function handleGlobalKeyDown(e) {
    if (e.key !== 'Escape' || escapeStack.length === 0) return;
    const top = escapeStack[escapeStack.length - 1];
    top.onCloseRef.current?.();
}

/**
 * Invokes `onClose` when Escape is pressed while `active` is true.
 * Uses a stack so nested/stacked modals close top-most first.
 */
export function useEscapeKey(active, onClose) {
    const onCloseRef = useRef(onClose);
    onCloseRef.current = onClose;

    useEffect(() => {
        if (!active) return;
        const entry = { onCloseRef };
        escapeStack.push(entry);
        if (!listening) {
            window.addEventListener('keydown', handleGlobalKeyDown);
            listening = true;
        }
        return () => {
            const idx = escapeStack.indexOf(entry);
            if (idx !== -1) escapeStack.splice(idx, 1);
            if (escapeStack.length === 0 && listening) {
                window.removeEventListener('keydown', handleGlobalKeyDown);
                listening = false;
            }
        };
    }, [active]);
}
