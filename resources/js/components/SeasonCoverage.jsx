import React from 'react';

export default function SeasonCoverage({ season, showMissingEpisodeCount = false }) {
    return (
        <div className="flex flex-col gap-1 text-[12px] text-[#959ca3]">
            <p className="text-[#f9f8ff] font-semibold">
                Sezon {season.season} · {season.ready_episodes.length}{season.expected_episodes ? '/' + season.expected_episodes : ''} bölüm hazır
            </p>
            {season.pending_episodes.length > 0 && <p>Hazırlanan bölümler: {season.pending_episodes.join(', ')}</p>}
            {season.missing_ranges.length > 0 && <p className="text-amber-300">Eksik bölümler: {season.missing_ranges.join(', ')}</p>}
            {showMissingEpisodeCount && !season.expected_episodes && <p>Sezonun toplam bölüm sayısı bilinmiyor.</p>}
        </div>
    );
}
