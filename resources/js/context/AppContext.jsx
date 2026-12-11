import React, { createContext, useContext, useEffect, useState, useCallback } from 'react';
import { api } from '../lib/api';

const AppContext = createContext(null);

export function AppProvider({ children }) {
    const [user, setUser] = useState(null);
    const [authLoading, setAuthLoading] = useState(true);
    const [recentDownloads, setRecentDownloads] = useState([]);
    const [searchQuery, setSearchQuery] = useState('');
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
                searchQuery,
                setSearchQuery,
                categoryFilter,
                setCategoryFilter,
                notify,
            }}
        >
            {children}
            {/* Global Toast Stack */}
            <div className="fixed bottom-5 right-5 z-50 flex flex-col gap-2 max-w-sm">
                {toasts.map((t) => (
                    <div
                        key={t.id}
                        className={`px-4 py-3 rounded-[14px] border text-[13px] font-medium shadow-xl backdrop-blur-md transition-all ${
                            t.type === 'error'
                                ? 'bg-[#2a161b]/95 border-[#ef4444]/40 text-[#fca5a5]'
                                : 'bg-[#161e24]/95 border-[#f5c518]/40 text-[#f9f8ff]'
                        }`}
                    >
                        <div className="flex items-center gap-2">
                            <span
                                className={`size-2 rounded-full shrink-0 ${
                                    t.type === 'error' ? 'bg-[#ef4444]' : 'bg-[#f5c518]'
                                }`}
                            />
                            <span>{t.message}</span>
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
