import React, { useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import { ArrowLeft, ExternalLink } from 'lucide-react';
import AudioPackCard from '../components/AudioPackCard';
import Pagination from '../components/Pagination';
import { usePageParam } from '../hooks/usePageParam';
import { api } from '../lib/api';

const PER_PAGE = 16;

export default function ActorProfilePage() {
    const { name } = useParams();
    const { state } = useLocation();
    const navigate = useNavigate();

    const [actor, setActor] = useState(
        state?.actor || { name: decodeURIComponent(name || ''), photo: null, imdb_person_id: null }
    );
    const [items, setItems] = useState([]);
    const [loading, setLoading] = useState(true);
    const [page, setPage] = usePageParam();
    const prevNameRef = useRef(name);

    useEffect(() => {
        if (prevNameRef.current !== name) {
            prevNameRef.current = name;
            setPage(1, { replace: true });
        }
    }, [name, setPage]);

    useEffect(() => {
        setLoading(true);
        api.get(`/actors/${encodeURIComponent(decodeURIComponent(name || ''))}`)
            .then((res) => {
                setActor((prev) => ({
                    name: res.actor?.name || prev.name,
                    photo: res.actor?.photo || prev.photo,
                    imdb_person_id: res.actor?.imdb_person_id || prev.imdb_person_id,
                }));
                setItems(res.items || []);
            })
            .finally(() => setLoading(false));
    }, [name]);

    const initials = (actor.name || '?')
        .split(' ')
        .map((w) => w[0])
        .slice(0, 2)
        .join('')
        .toUpperCase();

    return (
        <div className="flex flex-col gap-[24px] w-full">
            <button
                onClick={() => navigate(-1)}
                className="self-start inline-flex items-center gap-2 bg-[#1f2830] hover:bg-[#263038] text-[#f9f8ff] text-[13px] font-medium px-4 py-2 rounded-[12px] cursor-pointer transition-colors"
            >
                <ArrowLeft className="size-4 text-[#f5c518]" />
                Geri Dön
            </button>

            {/* Actor Header Card */}
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[22px] p-[24px] sm:p-[28px] flex flex-wrap sm:flex-nowrap items-center gap-[22px]">
                {actor.photo ? (
                    <img
                        src={actor.photo}
                        alt={actor.name}
                        className="size-[92px] rounded-full object-cover border-2 border-[#f5c518]/60 shrink-0"
                    />
                ) : (
                    <div className="size-[92px] rounded-full bg-[#263038] border-2 border-[#f5c518]/40 flex items-center justify-center text-[24px] font-bold text-[#f5c518] shrink-0">
                        {initials}
                    </div>
                )}

                <div className="flex-1 min-w-0 flex flex-col gap-2">
                    <div className="flex flex-wrap items-center gap-3">
                        <span className="bg-[#f5c518] text-[#0e1518] text-[11px] font-bold px-2.5 py-0.5 rounded-[8px]">
                            OYUNCU PROFİLİ
                        </span>
                        {actor.imdb_person_id && (
                            <a
                                href={`https://www.imdb.com/name/${actor.imdb_person_id}/`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1 bg-[#1f2830] hover:bg-[#263038] border border-[#2a343c] text-[#f5c518] text-[11px] font-semibold px-2.5 py-0.5 rounded-[8px]"
                            >
                                <span>IMDb Profili</span>
                                <ExternalLink className="size-3" />
                            </a>
                        )}
                    </div>
                    <h1 className="font-bold text-[#f9f8ff] text-[20px] sm:text-[26px] leading-tight">{actor.name}</h1>
                    <p className="text-[#959ca3] text-[13px]">
                        Sitede yer aldığı toplam içerik: <span className="text-[#f5c518] font-semibold">{items.length} yapım</span>
                    </p>
                </div>
            </div>

            <h2 className="font-semibold text-[#f9f8ff] text-[18px]">
                Yer Aldığı İçerikler ({items.length})
            </h2>

            {loading ? (
                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-3 sm:gap-[20px] w-full">
                    {Array.from({ length: 4 }).map((_, i) => (
                        <div key={i} className="aspect-[188/300] w-full rounded-[16px] bg-[#161e24] animate-pulse" />
                    ))}
                </div>
            ) : items.length === 0 ? (
                <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] p-10 text-center text-[#959ca3]">
                    Bu oyuncuya ait başka içerik henüz eklenmemiş.
                </div>
            ) : (
                <>
                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-3 sm:gap-[20px] w-full">
                        {items.slice((page - 1) * PER_PAGE, page * PER_PAGE).map((item) => (
                            <div key={item.id} className="flex flex-col gap-1.5 min-w-0 w-full">
                                <AudioPackCard item={item} />
                                {item.actor_character && (
                                    <span className="text-[11px] text-[#f5c518] font-medium truncate">
                                        Rol: {item.actor_character}
                                    </span>
                                )}
                            </div>
                        ))}
                    </div>
                    <Pagination
                        page={page}
                        totalPages={Math.max(1, Math.ceil(items.length / PER_PAGE))}
                        onPageChange={setPage}
                    />
                </>
            )}
        </div>
    );
}
