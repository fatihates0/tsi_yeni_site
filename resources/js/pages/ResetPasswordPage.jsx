import React, { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { ArrowLeft } from 'lucide-react';
import { api } from '../lib/api';
import { useApp } from '../context/AppContext';

export default function ResetPasswordPage() {
    const [searchParams] = useSearchParams();
    const navigate = useNavigate();
    const { notify } = useApp();

    const token = searchParams.get('token') || '';
    const initialEmail = searchParams.get('email') || '';
    const [email, setEmail] = useState(initialEmail);
    const emailLocked = Boolean(initialEmail);
    const [password, setPassword] = useState('');
    const [passwordConfirmation, setPasswordConfirmation] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');

    const handleSubmit = async (e) => {
        e.preventDefault();
        setError('');
        if (!token) {
            setError('Geçersiz veya eksik sıfırlama anahtarı.');
            return;
        }
        setSubmitting(true);
        try {
            const res = await api.post('/auth/reset-password', {
                token,
                email,
                password,
                password_confirmation: passwordConfirmation,
            });
            notify(res.message || 'Şifreniz güncellendi.');
            navigate('/login');
        } catch (err) {
            setError(err.message || 'Şifre güncellenemedi.');
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="min-h-screen bg-[#0e1518] text-[#f9f8ff] flex items-center justify-center p-6">
            <form
                onSubmit={handleSubmit}
                className="bg-[#161e24] border border-[#2a343c] rounded-[24px] p-[28px] sm:p-[36px] w-full max-w-[460px] flex flex-col gap-[18px]"
            >
                <Link to="/login" className="inline-flex items-center gap-2 text-[13px] font-medium text-[#959ca3] hover:text-[#f9f8ff] w-fit">
                    <ArrowLeft className="size-4" />
                    Giriş sayfasına dön
                </Link>

                <div className="flex flex-col gap-[6px]">
                    <h1 className="font-bold text-[#f9f8ff] text-[24px]">Yeni Şifre Belirle</h1>
                    <p className="text-[#959ca3] text-[13px]">Hesabınız için yeni ve güvenli bir şifre girin.</p>
                </div>

                {error && (
                    <div className="bg-[#ef4444]/15 border border-[#ef4444]/40 text-[#fca5a5] text-[13px] px-4 py-2.5 rounded-[12px]">
                        {error}
                    </div>
                )}

                <div className="flex flex-col gap-[6px]">
                    <label className="font-medium text-[#f9f8ff] text-[12px]">E-posta Adresi</label>
                    <input
                        type="email"
                        required
                        readOnly={emailLocked}
                        value={email}
                        onChange={(e) => {
                            if (!emailLocked) setEmail(e.target.value);
                        }}
                        className={`bg-[#1f2830] border border-[#2a343c] rounded-[12px] px-[16px] py-[13px] text-[13px] outline-none ${
                            emailLocked
                                ? 'text-[#959ca3] cursor-not-allowed opacity-80'
                                : 'text-[#f9f8ff] focus:border-[#f5c518]'
                        }`}
                    />
                </div>

                <div className="flex flex-col gap-[6px]">
                    <label className="font-medium text-[#f9f8ff] text-[12px]">Yeni Şifre</label>
                    <input
                        type="password"
                        required
                        minLength={6}
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        placeholder="En az 6 karakter"
                        className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[16px] py-[13px] text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none"
                    />
                </div>

                <div className="flex flex-col gap-[6px]">
                    <label className="font-medium text-[#f9f8ff] text-[12px]">Yeni Şifre (Tekrar)</label>
                    <input
                        type="password"
                        required
                        minLength={6}
                        value={passwordConfirmation}
                        onChange={(e) => setPasswordConfirmation(e.target.value)}
                        placeholder="Şifrenizi tekrar girin"
                        className="bg-[#1f2830] border border-[#2a343c] focus:border-[#f5c518] rounded-[12px] px-[16px] py-[13px] text-[#f9f8ff] placeholder-[#959ca3] text-[13px] outline-none"
                    />
                </div>

                <button
                    type="submit"
                    disabled={submitting}
                    className="bg-[#f5c518] hover:brightness-105 disabled:opacity-60 py-[14px] rounded-[14px] font-bold text-[#0e1518] text-[14px] w-full cursor-pointer transition-all"
                >
                    {submitting ? 'Güncelleniyor...' : 'Şifreyi Güncelle'}
                </button>
            </form>
        </div>
    );
}
