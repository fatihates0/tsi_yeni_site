import { useCallback } from 'react';
import { useSearchParams } from 'react-router-dom';

export function usePageParam(paramName = 'page') {
    const [searchParams, setSearchParams] = useSearchParams();
    const raw = Number.parseInt(searchParams.get(paramName) || '1', 10);
    const page = Number.isFinite(raw) && raw >= 1 ? raw : 1;

    const setPage = useCallback(
        (nextOrUpdater, options = { replace: false }) => {
            setSearchParams(
                (prev) => {
                    const currentRaw = Number.parseInt(prev.get(paramName) || '1', 10);
                    const current = Number.isFinite(currentRaw) && currentRaw >= 1 ? currentRaw : 1;
                    const nextVal = typeof nextOrUpdater === 'function' ? nextOrUpdater(current) : nextOrUpdater;
                    const clamped =
                        Number.isFinite(Number(nextVal)) && Number(nextVal) >= 1 ? Math.floor(Number(nextVal)) : 1;

                    const nextParams = new URLSearchParams(prev);
                    if (clamped <= 1) {
                        nextParams.delete(paramName);
                    } else {
                        nextParams.set(paramName, String(clamped));
                    }
                    return nextParams;
                },
                options
            );
        },
        [paramName, setSearchParams]
    );

    return [page, setPage];
}
