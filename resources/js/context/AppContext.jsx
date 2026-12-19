import React, { createContext, useContext, useEffect, useState, useCallback } from 'react';
import { api } from '../lib/api';

const AppContext = createContext(null);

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

    const notify = useCallback((message, type = 'success') => {
        const id = Date.now() + Math.random();
        setToasts((prev) => [...prev, { id, message, type }]);
        setTimeout(() => {
            setToasts((prev) => prev.filter((t) => t.id !== id));
        }, 3800);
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
        refreshRecentDownloads();
    }, [refreshUser, refreshRecentDownloads]);

    return (
        <AppContext.Provider
            value={{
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
            }}
        >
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
                            <span className="min-w-0 flex-1 break-words [overflow-wrap:anywhere]">{t.message}</span>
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
