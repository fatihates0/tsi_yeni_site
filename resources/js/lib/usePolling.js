import { useEffect, useRef } from 'react';

/**
 * Periodically invokes an async callback while enabled and the page is visible,
 * and triggers an immediate refresh when the tab becomes visible again.
 */
export function usePolling(callback, intervalMs, enabled = true) {
    const savedCallback = useRef(callback);
    const inFlightRef = useRef(false);

    useEffect(() => {
        savedCallback.current = callback;
    }, [callback]);

    useEffect(() => {
        if (!enabled) return undefined;

        const run = async () => {
            if (inFlightRef.current) return;
            if (typeof document !== 'undefined' && document.visibilityState !== 'visible') return;
            inFlightRef.current = true;
            try {
                await savedCallback.current();
            } finally {
                inFlightRef.current = false;
            }
        };

        const timer = setInterval(run, intervalMs);
        const onVisibilityChange = () => {
            if (document.visibilityState === 'visible') {
                run();
            }
        };
        document.addEventListener('visibilitychange', onVisibilityChange);

        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisibilityChange);
        };
    }, [intervalMs, enabled]);
}
