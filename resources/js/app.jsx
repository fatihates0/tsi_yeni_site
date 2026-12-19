import React from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Route, Routes } from 'react-router-dom';
import { AppProvider } from './context/AppContext';
import { MediaCacheProvider } from './context/MediaCacheContext';
import { TrackUploadProvider } from './context/TrackUploadContext';
import Layout from './components/Layout';
import HomePage from './pages/HomePage';
import CatalogPage from './pages/CatalogPage';
import FavoritesPage from './pages/FavoritesPage';
import ComingSoonPage from './pages/ComingSoonPage';
import RecentCommentsPage from './pages/RecentCommentsPage';
import SupportCenterPage from './pages/SupportCenterPage';
import LimitsPage from './pages/LimitsPage';
import NotificationsPage from './pages/NotificationsPage';
import AudioRequestsPage from './pages/AudioRequestsPage';
import MediaDetailPage from './pages/MediaDetailPage';
import ActorProfilePage from './pages/ActorProfilePage';
import ConverterPage from './pages/ConverterPage';
import VipPlansPage from './pages/VipPlansPage';
import SettingsSupportPage from './pages/SettingsSupportPage';
import LoginPage from './pages/LoginPage';
import RegisterPage from './pages/RegisterPage';
import ForgotPasswordPage from './pages/ForgotPasswordPage';
import ResetPasswordPage from './pages/ResetPasswordPage';
import AdminDashboardPage from './pages/admin/AdminDashboardPage';
import AdminMediaPage from './pages/admin/AdminMediaPage';
import AdminComingSoonPage from './pages/admin/AdminComingSoonPage';
import AdminSourcesPage from './pages/admin/AdminSourcesPage';
import AdminJobsPage from './pages/admin/AdminJobsPage';
import AdminRequestsPage from './pages/admin/AdminRequestsPage';
import AdminAudioRequestsPage from './pages/admin/AdminAudioRequestsPage';
import AdminUsersPage from './pages/admin/AdminUsersPage';
import AdminVipPage from './pages/admin/AdminVipPage';
import AdminStoragePage from './pages/admin/AdminStoragePage';
import AdminSettingsPage from './pages/admin/AdminSettingsPage';
import ActiveProbeWidget from './components/ActiveProbeWidget';

function App() {
    return (
        <BrowserRouter>
            <AppProvider>
                <MediaCacheProvider>
                    <TrackUploadProvider>
                    <Routes>
                    {/* Auth Routes */}
                    <Route path="/login" element={<LoginPage />} />
                    <Route path="/register" element={<RegisterPage />} />
                    <Route path="/forgot-password" element={<ForgotPasswordPage />} />
                    <Route path="/reset-password" element={<ResetPasswordPage />} />

                    {/* Admin Routes */}
                    <Route path="/admin" element={<AdminDashboardPage />} />
                    <Route path="/admin/media" element={<AdminMediaPage />} />
                    <Route path="/admin/coming-soon" element={<AdminComingSoonPage />} />
                    <Route path="/admin/sources" element={<AdminSourcesPage />} />
                    <Route path="/admin/jobs" element={<AdminJobsPage />} />
                    <Route path="/admin/support" element={<AdminRequestsPage />} />
                    <Route path="/admin/support/:uuid" element={<AdminRequestsPage />} />
                    <Route path="/admin/audio-requests" element={<AdminAudioRequestsPage />} />
                    <Route path="/admin/users" element={<AdminUsersPage />} />
                    <Route path="/admin/vip" element={<AdminVipPage />} />
                    <Route path="/admin/storage" element={<AdminStoragePage />} />
                    <Route path="/admin/settings" element={<AdminSettingsPage />} />

                    {/* Public & User SPA Routes */}
                    <Route
                        path="/*"
                        element={
                            <Layout>
                                <Routes>
                                    <Route path="/" element={<HomePage />} />
                                    <Route path="/movies" element={<CatalogPage type="movie" />} />
                                    <Route path="/series" element={<CatalogPage type="series" />} />
                                    <Route path="/documentaries" element={<CatalogPage type="documentary" />} />
                                    <Route path="/favorites" element={<FavoritesPage />} />
                                    <Route path="/coming-soon" element={<ComingSoonPage />} />
                                    <Route path="/comments" element={<RecentCommentsPage />} />
                                    <Route path="/support" element={<SupportCenterPage />} />
                                    <Route path="/support/:uuid" element={<SupportCenterPage />} />
                                    <Route path="/limits" element={<LimitsPage />} />
                                    <Route path="/notifications" element={<NotificationsPage />} />
                                    <Route path="/audio-requests" element={<AudioRequestsPage />} />
                                    <Route path="/movie/:slug" element={<MediaDetailPage />} />
                                    <Route path="/series/:slug" element={<MediaDetailPage />} />
                                    <Route path="/actor/:name" element={<ActorProfilePage />} />
                                    <Route path="/converter" element={<ConverterPage />} />
                                    <Route path="/converter/:uuid" element={<ConverterPage />} />
                                    <Route path="/vip" element={<VipPlansPage />} />
                                    <Route path="/settings" element={<SettingsSupportPage />} />
                                </Routes>
                            </Layout>
                        }
                    />
                </Routes>
                <ActiveProbeWidget />
                    </TrackUploadProvider>
                </MediaCacheProvider>
            </AppProvider>
        </BrowserRouter>
    );
}

createRoot(document.getElementById('root')).render(<App />);
