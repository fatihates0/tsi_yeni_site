import React, { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { api } from '../lib/api';
import { useApp } from './AppContext';

const DownloadListContext = createContext(null);

const EMPTY_SUMMARY = {
    total_items: 0,
    total_audio_files: 0,
    total_subtitle_files: 0,
    total_files: 0,
    total_bytes: 0,
    total_size_text: '0 B',
    required_quota: 0,
    remaining_quota: null,
    after_quota: null,
    has_sufficient_quota: true,
    max_items: null,
    can_zip_download: true,
    zip_denial_reason: null,
    zip_denial_message: null,
    zip_limit: null,
    zip_remaining_quota: null,
    zip_period_label: null,
    max_zip_size_mb: null,
    max_zip_file_count: null,
};

export function DownloadListProvider({ children }) {
    const { user, notify, refreshUser } = useApp();
    const [items, setItems] = useState([]);
    const [summary, setSummary] = useState(EMPTY_SUMMARY);
    const [loading, setLoading] = useState(false);

    const refreshList = useCallback(async () => {
        if (!user) {
            setItems([]);
            setSummary(EMPTY_SUMMARY);
            return;
        }
        setLoading(true);
        try {
            const res = await api.get('/download-list');
            setItems(Array.isArray(res.items) ? res.items : []);
            setSummary(res.summary || EMPTY_SUMMARY);
        } catch {
            // keep existing state on transient errors
        } finally {
            setLoading(false);
        }
    }, [user]);

    useEffect(() => {
        if (typeof window !== 'undefined' && window.location.pathname.startsWith('/admin')) {
            return;
        }
        refreshList();
    }, [refreshList]);

    const applyPayload = useCallback((res) => {
        if (Array.isArray(res.items)) {
            setItems(res.items);
        }
        if (res.summary) {
            setSummary(res.summary);
        }
    }, []);

    const addTrack = useCallback(
        async (audioTrackId) => {
            try {
                const res = await api.post('/download-list/items', {
                    item_type: 'track',
                    audio_track_id: audioTrackId,
                });
                applyPayload(res);
                notify(res.message || 'Ses dosyası indirme listesine eklendi.');
                return true;
            } catch (error) {
                notify(error.message || 'İndirme listesine eklenemedi.', 'error');
                return false;
            }
        },
        [applyPayload, notify]
    );

    const addSeason = useCallback(
        async (mediaItemId, seasonNumber, audioSource = '') => {
            try {
                const payload = {
                    item_type: 'season',
                    media_item_id: mediaItemId,
                    season_number: seasonNumber,
                };
                if (audioSource) {
                    payload.audio_source = audioSource;
                }
                const res = await api.post('/download-list/items', payload);
                applyPayload(res);
                notify(res.message || `Sezon ${seasonNumber} indirme listesine eklendi.`);
                return true;
            } catch (error) {
                notify(error.message || 'Sezon indirme listesine eklenemedi.', 'error');
                return false;
            }
        },
        [applyPayload, notify]
    );

    const removeItem = useCallback(
        async (itemId) => {
            try {
                const res = await api.delete(`/download-list/items/${itemId}`);
                applyPayload(res);
                notify(res.message || 'Öğe listeden kaldırıldı.');
                return true;
            } catch (error) {
                notify(error.message || 'Öğe kaldırılamadı.', 'error');
                return false;
            }
        },
        [applyPayload, notify]
    );

    const clearList = useCallback(async () => {
        try {
            const res = await api.delete('/download-list');
            applyPayload(res);
            notify(res.message || 'İndirme listesi temizlendi.');
            return true;
        } catch (error) {
            notify(error.message || 'Liste temizlenemedi.', 'error');
            return false;
        }
    }, [applyPayload, notify]);

    const checkout = useCallback(async () => {
        const res = await api.post('/download-list/checkout', { confirmed: true });
        await refreshList();
        await refreshUser();
        return res;
    }, [refreshList, refreshUser]);

    const isTrackInList = useCallback(
        (trackId) => items.some((item) => item.item_type === 'track' && Number(item.audio_track_id) === Number(trackId)),
        [items]
    );

    const isSeasonInList = useCallback(
        (mediaId, seasonNumber, audioSource = '') => {
            const targetSource = String(audioSource || '').trim().toLowerCase();
            return items.some(
                (item) =>
                    item.item_type === 'season' &&
                    Number(item.media_item_id) === Number(mediaId) &&
                    Number(item.season_number) === Number(seasonNumber) &&
                    String(item.audio_source || '').trim().toLowerCase() === targetSource
            );
        },
        [items]
    );

    const toggleTrack = useCallback(
        async (trackId) => {
            const existing = items.find(
                (item) => item.item_type === 'track' && Number(item.audio_track_id) === Number(trackId)
            );
            if (existing) {
                return removeItem(existing.id);
            }
            return addTrack(trackId);
        },
        [items, removeItem, addTrack]
    );

    const toggleSeason = useCallback(
        async (mediaId, seasonNumber, audioSource = '') => {
            const targetSource = String(audioSource || '').trim().toLowerCase();
            const existing = items.find(
                (item) =>
                    item.item_type === 'season' &&
                    Number(item.media_item_id) === Number(mediaId) &&
                    Number(item.season_number) === Number(seasonNumber) &&
                    String(item.audio_source || '').trim().toLowerCase() === targetSource
            );
            if (existing) {
                return removeItem(existing.id);
            }
            return addSeason(mediaId, seasonNumber, audioSource);
        },
        [items, removeItem, addSeason]
    );

    return (
        <DownloadListContext.Provider
            value={{
                items,
                summary,
                loading,
                refreshList,
                addTrack,
                addSeason,
                removeItem,
                clearList,
                checkout,
                isTrackInList,
                isSeasonInList,
                toggleTrack,
                toggleSeason,
            }}
        >
            {children}
        </DownloadListContext.Provider>
    );
}

export function useDownloadList() {
    return useContext(DownloadListContext);
}
