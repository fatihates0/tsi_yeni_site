import React, { Suspense, lazy } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { AppProvider, useApp } from './context/AppContext';
import { DownloadListProvider } from './context/DownloadListContext';
import { MediaCacheProvider } from './context/MediaCacheContext';
import { TrackUploadProvider } from './context/TrackUploadContext';
import Layout from './components/Layout';
import HomePage from './pages/HomePage';
import PrivateLandingPage from './pages/PrivateLandingPage';
import CatalogPage from './pages/CatalogPage';
import FavoritesPage from './pages/FavoritesPage';
import ListsPage from './pages/ListsPage';
import ComingSoonPage from './pages/ComingSoonPage';
import StatisticsPage from './pages/StatisticsPage';
import KnowledgeBasePage from './pages/KnowledgeBasePage';
import KnowledgeBaseDetailPage from './pages/KnowledgeBaseDetailPage';
import RecentCommentsPage from './pages/RecentCommentsPage';
import SupportCenterPage from './pages/SupportCenterPage';
import LimitsPage from './pages/LimitsPage';
import DownloadListPage from './pages/DownloadListPage';
import MyTorrentsPage from './pages/MyTorrentsPage';
import InvitationsPage from './pages/InvitationsPage';
import NotificationsPage from './pages/NotificationsPage';
import AudioRequestsPage from './pages/AudioRequestsPage';
import MediaDetailPage from './pages/MediaDetailPage';
import ActorProfilePage from './pages/ActorProfilePage';
import ConverterPage from './pages/ConverterPage';
import SubtitleConverterPage from './pages/SubtitleConverterPage';
import VipPlansPage from './pages/VipPlansPage';
import SettingsSupportPage from './pages/SettingsSupportPage';
import LoginPage from './pages/LoginPage';
import RegisterPage from './pages/RegisterPage';
import ForgotPasswordPage from './pages/ForgotPasswordPage';
import ResetPasswordPage from './pages/ResetPasswordPage';
import NotFoundPage from './pages/NotFoundPage';
const AdminDashboardPage = lazy(() => import('./pages/admin/AdminDashboardPage'));
const AdminMediaPage = lazy(() => import('./pages/admin/AdminMediaPage'));
const AdminComingSoonPage = lazy(() => import('./pages/admin/AdminComingSoonPage'));
const AdminSourcesPage = lazy(() => import('./pages/admin/AdminSourcesPage'));
const AdminBulkRenamePage = lazy(() => import('./pages/admin/AdminBulkRenamePage'));
const AdminJobsPage = lazy(() => import('./pages/admin/AdminJobsPage'));
const AdminAnalysisQueuePage = lazy(() => import('./pages/admin/AdminAnalysisQueuePage'));
const AdminRequestsPage = lazy(() => import('./pages/admin/AdminRequestsPage'));
const AdminContactMessagesPage = lazy(() => import('./pages/admin/AdminContactMessagesPage'));
const AdminAudioRequestsPage = lazy(() => import('./pages/admin/AdminAudioRequestsPage'));
const AdminUsersPage = lazy(() => import('./pages/admin/AdminUsersPage'));
const AdminBulkMailPage = lazy(() => import('./pages/admin/AdminBulkMailPage'));
const AdminNoticesPage = lazy(() => import('./pages/admin/AdminNoticesPage'));
const AdminInvitationsPage = lazy(() => import('./pages/admin/AdminInvitationsPage'));
const AdminVipPage = lazy(() => import('./pages/admin/AdminVipPage'));
const AdminGatewaysPage = lazy(() => import('./pages/admin/AdminGatewaysPage'));
const AdminTrafficPage = lazy(() => import('./pages/admin/AdminTrafficPage'));
const AdminDownloadsPage = lazy(() => import('./pages/admin/AdminDownloadsPage'));
const AdminTorrentsPage = lazy(() => import('./pages/admin/AdminTorrentsPage'));
const AdminSettingsPage = lazy(() => import('./pages/admin/AdminSettingsPage'));
const AdminAdminsPage = lazy(() => import('./pages/admin/AdminAdminsPage'));
const AdminRolesPage = lazy(() => import('./pages/admin/AdminRolesPage'));
const AdminAuditLogsPage = lazy(() => import('./pages/admin/AdminAuditLogsPage'));
const AdminKnowledgeBasePage = lazy(() => import('./pages/admin/AdminKnowledgeBasePage'));
import ProtectedAdminRoute from './components/ProtectedAdminRoute';
import ActiveProbeWidget from './components/ActiveProbeWidget';
import SeoManager from './components/SeoManager';

function AppRoutes() {
    const { user, authLoading, siteVisibilityMode } = useApp();
    const isPrivateGuest = !authLoading && !user && siteVisibilityMode === 'private';
    const isHomeOnlyGuest = !authLoading && !user && siteVisibilityMode === 'home_only';
    const requiresTwoFactorSetup = !authLoading && Boolean(user?.two_factor_setup_required);

    return (
        <Suspense
            fallback={
                <div className="min-h-screen bg-[#0e1518] flex items-center justify-center text-[#959ca3] text-[14px]">
                    Sayfa yükleniyor...
                </div>
            }
        >
        <Routes>
        {/* Auth Routes */}
        <Route path="/login" element={<LoginPage />} />
        <Route path="/register" element={<RegisterPage />} />
        <Route path="/forgot-password" element={<ForgotPasswordPage />} />
        <Route path="/reset-password" element={<ResetPasswordPage />} />

        {requiresTwoFactorSetup ? (
            <>
                <Route
                    path="/profil"
                    element={
                        <Layout>
                            <SettingsSupportPage />
                        </Layout>
                    }
                />
                <Route path="*" element={<Navigate to="/profil" replace />} />
            </>
        ) : (
            <>
        {/* Admin Routes */}
        <Route path="/admin" element={<ProtectedAdminRoute permission="dashboard.view"><AdminDashboardPage /></ProtectedAdminRoute>} />
        <Route path="/admin/media" element={<ProtectedAdminRoute permission="media.view"><AdminMediaPage /></ProtectedAdminRoute>} />
        <Route path="/admin/coming-soon" element={<ProtectedAdminRoute permission="coming_soon.view"><AdminComingSoonPage /></ProtectedAdminRoute>} />
        <Route path="/admin/sources" element={<ProtectedAdminRoute permission="sources.view"><AdminSourcesPage /></ProtectedAdminRoute>} />
        <Route path="/admin/bulk-rename" element={<ProtectedAdminRoute permission="media.tracks.manage|sources.edit"><AdminBulkRenamePage /></ProtectedAdminRoute>} />
        <Route path="/admin/jobs" element={<ProtectedAdminRoute permission="jobs.view"><AdminJobsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/analysis-queue" element={<ProtectedAdminRoute permission="jobs.view"><AdminAnalysisQueuePage /></ProtectedAdminRoute>} />
        <Route path="/admin/support" element={<ProtectedAdminRoute permission="support.view"><AdminRequestsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/support/:uuid" element={<ProtectedAdminRoute permission="support.view"><AdminRequestsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/contact-messages" element={<ProtectedAdminRoute permission="contact_messages.view"><AdminContactMessagesPage /></ProtectedAdminRoute>} />
        <Route path="/admin/knowledge-base" element={<ProtectedAdminRoute permission="knowledge_base.view"><AdminKnowledgeBasePage /></ProtectedAdminRoute>} />
        <Route path="/admin/audio-requests" element={<ProtectedAdminRoute permission="audio_requests.view"><AdminAudioRequestsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/users" element={<ProtectedAdminRoute permission="users.view"><AdminUsersPage /></ProtectedAdminRoute>} />
        <Route path="/admin/bulk-mail" element={<ProtectedAdminRoute permission="mail.view"><AdminBulkMailPage /></ProtectedAdminRoute>} />
        <Route path="/admin/notices" element={<ProtectedAdminRoute permission="notices.view"><AdminNoticesPage /></ProtectedAdminRoute>} />
        <Route path="/admin/invitations" element={<ProtectedAdminRoute permission="invitations.view"><AdminInvitationsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/vip" element={<ProtectedAdminRoute permission="vip.view"><AdminVipPage /></ProtectedAdminRoute>} />
        <Route path="/admin/gateways" element={<ProtectedAdminRoute permission="gateways.view"><AdminGatewaysPage /></ProtectedAdminRoute>} />
        <Route path="/admin/traffic" element={<ProtectedAdminRoute permission="gateways.traffic.view"><AdminTrafficPage /></ProtectedAdminRoute>} />
        <Route path="/admin/downloads" element={<ProtectedAdminRoute permission="users.view"><AdminDownloadsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/torrents" element={<ProtectedAdminRoute permission="users.view"><AdminTorrentsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/settings" element={<ProtectedAdminRoute permission="settings.view"><AdminSettingsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/admins" element={<ProtectedAdminRoute permission="rbac.admins.view"><AdminAdminsPage /></ProtectedAdminRoute>} />
        <Route path="/admin/roles" element={<ProtectedAdminRoute permission="rbac.roles.view"><AdminRolesPage /></ProtectedAdminRoute>} />
        <Route path="/admin/audit-logs" element={<ProtectedAdminRoute permission="audit_logs.view"><AdminAuditLogsPage /></ProtectedAdminRoute>} />

        {/* Public & User SPA Routes */}
        {isPrivateGuest ? (
            <>
                <Route path="/" element={<PrivateLandingPage />} />
                <Route path="*" element={<Navigate to="/" replace />} />
            </>
        ) : isHomeOnlyGuest ? (
            <>
                <Route
                    path="/"
                    element={
                        <Layout>
                            <HomePage />
                        </Layout>
                    }
                />
                <Route path="*" element={<Navigate to="/login" replace />} />
            </>
        ) : (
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
                            <Route path="/lists" element={<ListsPage />} />
                            <Route path="/coming-soon" element={<ComingSoonPage />} />
                            <Route path="/statistics" element={<StatisticsPage />} />
                            <Route path="/istatistikler" element={<Navigate to="/statistics" replace />} />
                            <Route path="/knowledge-base" element={<KnowledgeBasePage />} />
                            <Route path="/knowledge-base/:slug" element={<KnowledgeBaseDetailPage />} />
                            <Route path="/comments" element={<RecentCommentsPage />} />
                            <Route path="/support" element={<SupportCenterPage />} />
                            <Route path="/support/:uuid" element={<SupportCenterPage />} />
                            <Route path="/limits" element={<LimitsPage />} />
                            <Route path="/download-list" element={<DownloadListPage />} />
                            <Route path="/my-torrents" element={<MyTorrentsPage />} />
                            <Route path="/invitations" element={<InvitationsPage />} />
                            <Route path="/notifications" element={<NotificationsPage />} />
                            <Route path="/audio-requests" element={<AudioRequestsPage />} />
                            <Route path="/movie/:slug" element={<MediaDetailPage />} />
                            <Route path="/series/:slug" element={<MediaDetailPage />} />
                            <Route path="/actor/:name" element={<ActorProfilePage />} />
                            <Route path="/converter" element={<ConverterPage />} />
                            <Route path="/converter/:uuid" element={<ConverterPage />} />
                            <Route path="/subtitle-converter" element={<SubtitleConverterPage />} />
                            <Route path="/subtitle-converter/:uuid" element={<SubtitleConverterPage />} />
                            <Route path="/vip" element={<VipPlansPage />} />
                            <Route path="/profil" element={<SettingsSupportPage />} />
                            <Route path="*" element={<NotFoundPage />} />
                        </Routes>
                    </Layout>
                }
            />
        )}
            </>
        )}
    </Routes>
        </Suspense>
    );
}

function App() {
    return (
        <BrowserRouter>
            <AppProvider>
                <SeoManager />
                <DownloadListProvider>
                <MediaCacheProvider>
                    <TrackUploadProvider>
                    <AppRoutes />
                <ActiveProbeWidget />
                    </TrackUploadProvider>
                </MediaCacheProvider>
                </DownloadListProvider>
            </AppProvider>
        </BrowserRouter>
    );
}

createRoot(document.getElementById('root')).render(<App />);
