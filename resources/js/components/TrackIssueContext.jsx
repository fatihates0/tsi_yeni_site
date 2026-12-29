import React from 'react';
import { Link } from 'react-router-dom';

export const TRACK_ISSUES = {
    sync: 'Senkron kayıyor',
    wrong_episode: 'Yanlış bölüm',
    file_error: 'Dosya açılmıyor',
    other: 'Diğer ses sorunu',
    general: 'İçerik genelinde sorun',
};

export default function TrackIssueContext({ context, trackId }) {
    if (!context) return null;

    return (
        <div className="bg-[#1f2830] border border-[#2a343c] rounded-[12px] p-3 text-[13px]">
            <p className="font-semibold text-[#f9f8ff]">{TRACK_ISSUES[context.issue] || 'İlgili ses parçası'} · {context.media_title}</p>
            <p className="break-all text-[#959ca3]">
                {[context.file_name, context.episode, context.codec, context.fps].filter(Boolean).join(' · ')}
            </p>
            {trackId && context.media_id && (
                <Link to={'/admin/media?tracks=' + context.media_id + '&track=' + trackId} className="text-[#f5c518] hover:underline">Ses parçasını aç</Link>
            )}
        </div>
    );
}
