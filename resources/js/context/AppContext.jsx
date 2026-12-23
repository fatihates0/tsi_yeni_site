import React, { createContext, useContext, useEffect, useState, useCallback, useMemo } from 'react';
import { api, getRecentApiError } from '../lib/api';

const AppContext = createContext(null);
const ERROR_LOG_STORAGE_KEY = 'tsi_admin_error_logs';
const MAX_ERROR_LOGS = 50;

function readStoredErrorLogs() {
    if (typeof window === 'undefined') return [];
    try {
        const raw = window.sessionStorage.getItem(ERROR_LOG_STORAGE_KEY);
        const parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed.slice(0, MAX_ERROR_LOGS) : [];
    } catch {
        return [];
    }
}

function writeStoredErrorLogs(logs) {
    if (typeof window === 'undefined') return;
    try {
        window.sessionStorage.setItem(ERROR_LOG_STORAGE_KEY, JSON.stringify(logs.slice(0, MAX_ERROR_LOGS)));
    } catch {
        // ignore storage quota errors
    }
}

function readInitialAuth() {
    if (typeof window === 'undefined') return { hasInitial: false, user: null };
    const payload = window.__INITIAL_AUTH__;
    if (payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'user')) {
        return { hasInitial: true, user: payload.user ?? null };
    }
    return { hasInitial: false, user: null };
}

export function AppProvider({ children }) {
    const initialAuth = readInitialAuth();
    const [user, setUser] = useState(initialAuth.user);
    const [authLoading, setAuthLoading] = useState(!initialAuth.hasInitial);
    const [recentDownloads, setRecentDownloads] = useState([]);
    const [categoryFilter, setCategoryFilter] = useState('all'); // 'all' | 'movie' | 'series'
    const [toasts, setToasts] = useState([]);
    const [errorLogs, setErrorLogs] = useState(readStoredErrorLogs);

    const dismissErrorLog = useCallback((id) => {
        setErrorLogs((prev) => {
            const next = prev.filter((item) => item.id !== id);
            writeStoredErrorLogs(next);
            return next;
        });
    }, []);

    const clearErrorLogs = useCallback(() => {
        setErrorLogs([]);
        writeStoredErrorLogs([]);
    }, []);

    const notify = useCallback((message, type = 'success', details = null) => {
        const id = Date.now() + Math.random();
        const text = typeof message === 'string' && message.trim() ? message : 'Beklenmeyen bir hata oluştu.';
        let mergedDetails = details && typeof details === 'object' ? { ...details } : null;

        if (type === 'error') {
            const recentApi = getRecentApiError();
            if (recentApi) {
                mergedDetails = {
                    ...recentApi,
                    ...(mergedDetails || {}),
                };
            }

            const entry = {
                id,
                message: text,
                timestamp: new Date().toISOString(),
                path: typeof window !== 'undefined' ? window.location.pathname : '',
                details: mergedDetails,
            };

            setErrorLogs((prev) => {
                const next = [entry, ...prev].slice(0, MAX_ERROR_LOGS);
                writeStoredErrorLogs(next);
                return next;
            });
        }

        setToasts((prev) => [...prev, { id, message: text, type, fileName: mergedDetails?.fileName || null }]);
        setTimeout(() => {
            setToasts((prev) => prev.filter((t) => t.id !== id));
        }, type === 'error' ? 5500 : 3800);
    }, []);

    const refreshUser = useCallback(async () => {
        try {
            const res = await api.get('/auth/me');
            setUser(res.user);
        } catch {
            setUser(null);
        } finally {
            setAuthLoading(false);
        }
    }, []);

    const logout = useCallback(async () => {
        try {
            await api.post('/auth/logout');
            setUser(null);
            notify('Oturum kapatıldı.');
        } catch {
            // ignore
        }
    }, [notify]);

    const refreshRecentDownloads = useCallback(async () => {
        try {
            const res = await api.get('/downloads/recent');
            setRecentDownloads(res.data || []);
        } catch {
            // ignore
        }
    }, []);

    useEffect(() => {
        refreshUser();
        if (typeof window === 'undefined' || !window.location.pathname.startsWith('/admin')) {
            refreshRecentDownloads();
        }
    }, [refreshUser, refreshRecentDownloads]);

    const contextValue = useMemo(
        () => ({
            user,
            setUser,
            authLoading,
            logout,
            refreshUser,
            recentDownloads,
            refreshRecentDownloads,
            categoryFilter,
            setCategoryFilter,
            notify,
            errorLogs,
            dismissErrorLog,
            clearErrorLogs,
        }),
        [
            user,
            authLoading,
            logout,
            refreshUser,
            recentDownloads,
            refreshRecentDownloads,
            categoryFilter,
            notify,
            errorLogs,
            dismissErrorLog,
            clearErrorLogs,
        ]
    );

    return (
        <AppContext.Provider value={contextValue}>
            {children}
            {/* Global Toast Stack */}
            <div className="fixed bottom-5 right-5 left-5 sm:left-auto z-50 flex flex-col items-end gap-2 pointer-events-none">
                {toasts.map((t) => (
                    <div
                        key={t.id}
                        className={`pointer-events-auto max-w-full sm:max-w-[420px] px-4 py-3 rounded-[14px] border text-[13px] leading-snug font-medium shadow-xl backdrop-blur-md transition-all overflow-hidden ${
                            t.type === 'error'
                                ? 'bg-[#2a161b]/95 border-[#ef4444]/40 text-[#fca5a5]'
                                : 'bg-[#161e24]/95 border-[#f5c518]/40 text-[#f9f8ff]'
                        }`}
                    >
                        <div className="flex items-start gap-2.5 min-w-0">
                            <span
                                className={`size-2 mt-[5px] rounded-full shrink-0 ${
                                    t.type === 'error' ? 'bg-[#ef4444]' : 'bg-[#f5c518]'
                                }`}
                            />
                            <div className="min-w-0 flex-1 break-words [overflow-wrap:anywhere]">
                                <div>{t.message}</div>
                                {t.type === 'error' && t.fileName && !t.message.includes(t.fileName) && (
                                    <div className="mt-1 text-[11px] text-[#fca5a5]/80 font-normal truncate">
                                        Dosya: {t.fileName}
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                ))}
            </div>
        </AppContext.Provider>
    );
}

export function useApp() {
    return useContext(AppContext);
}
