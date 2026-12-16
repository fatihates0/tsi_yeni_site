import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowLeft, MailCheck } from 'lucide-react';
import { api } from '../lib/api';

export default function ForgotPasswordPage() {
    const [email, setEmail] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [sentMessage, setSentMessage] = useState('');
    const [error, setError] = useState('');

    const handleSubmit = async (e) => {
        e.preventDefault();
        setError('');
        setSentMessage('');
        setSubmitting(true);
        try {
            const res = await api.post('/auth/forgot-password', { email });
            setSentMessage(res.message || 'Şifre sıfırlama bağlantısı gönderildi.');
        } catch (err) {
            setError(err.message || 'İstek gönderilemedi.');
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex items-center justify-center p-6">
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-[28px] sm:p-[36px] w-full max-w-[460px] flex flex-col gap-[20px]">
                <Link to="/login" className="inline-flex items-center gap-2 text-[13px] font-medium text-[#959ca3] hover:text-[#f9f8ff] w-fit">
                    <ArrowLeft className="size-4" />
                    Giriş sayfasına dön
                </Link>

                <div className="flex flex-col gap-[6px]">
                    <h1 className="font-bold text-[#f9f8ff] text-[24px]">Şifremi Unuttum</h1>
                    <p className="text-[#959ca3] text-[13px]">
                        Kayıtlı e-posta adresinizi girin, şifre sıfırlama bağlantısını gönderelim.
                    </p>
                </div>

                {error && (
                    <div className="bg-[#ef4444]/15 border border-[#ef4444]/40 text-[#fca5a5] text-[13px] px-4 py-2.5 rounded-[12px]">
                        {error}
                    </div>
                )}

                {sentMessage ? (
                    <div className="bg-emerald-500/15 border border-emerald-500/35 text-emerald-300 text-[13px] px-4 py-3.5 rounded-[14px] flex items-start gap-2.5">
                        <MailCheck className="size-5 shrink-0 mt-0.5" />
                        <span>{sentMessage}</span>
                    </div>
                ) : (
                    <form onSubmit={handleSubmit} className="flex flex-col gap-[16px]">
                        <div className="flex flex-col gap-[6px]">
                            <label className="font-medium text-[#f9f8ff] text-[12px]">E-posta Adresi</label>
                            <input
                                type="email"
                                required
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                placeholder="ornek@turkcesesindir.com"
                                className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[16px] py-[13px] text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none transition-colors"
                            />
                        </div>

                        <button
                            type="submit"
                            disabled={submitting}
                            className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 py-[14px] rounded-[14px] font-bold text-[#0e1518] text-[14px] w-full cursor-pointer transition-all"
                        >
                            {submitting ? 'Gönderiliyor...' : 'Sıfırlama Bağlantısı Gönder'}
                        </button>
                    </form>
                )}
            </div>
        </div>
    );
}
