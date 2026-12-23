import React from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Route, Routes } from 'react-router-dom';
import { AppProvider } from './context/AppContext';
import { DownloadListProvider } from './context/DownloadListContext';
import { MediaCacheProvider } from './context/MediaCacheContext';
import { TrackUploadProvider } from './context/TrackUploadContext';
import Layout from './components/Layout';
import HomePage from './pages/HomePage';
import CatalogPage from './pages/CatalogPage';
import FavoritesPage from './pages/FavoritesPage';
import ListsPage from './pages/ListsPage';
import ComingSoonPage from './pages/ComingSoonPage';
import KnowledgeBasePage from './pages/KnowledgeBasePage';
import KnowledgeBaseDetailPage from './pages/KnowledgeBaseDetailPage';
import RecentCommentsPage from './pages/RecentCommentsPage';
import SupportCenterPage from './pages/SupportCenterPage';
import LimitsPage from './pages/LimitsPage';
import DownloadListPage from './pages/DownloadListPage';
import InvitationsPage from './pages/InvitationsPage';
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
import NotFoundPage from './pages/NotFoundPage';
import AdminDashboardPage from './pages/admin/AdminDashboardPage';
import AdminMediaPage from './pages/admin/AdminMediaPage';
import AdminComingSoonPage from './pages/admin/AdminComingSoonPage';
import AdminSourcesPage from './pages/admin/AdminSourcesPage';
import AdminJobsPage from './pages/admin/AdminJobsPage';
import AdminRequestsPage from './pages/admin/AdminRequestsPage';
import AdminAudioRequestsPage from './pages/admin/AdminAudioRequestsPage';
import AdminUsersPage from './pages/admin/AdminUsersPage';
import AdminBulkMailPage from './pages/admin/AdminBulkMailPage';
import AdminNoticesPage from './pages/admin/AdminNoticesPage';
import AdminInvitationsPage from './pages/admin/AdminInvitationsPage';
import AdminVipPage from './pages/admin/AdminVipPage';
import AdminGatewaysPage from './pages/admin/AdminGatewaysPage';
import AdminTrafficPage from './pages/admin/AdminTrafficPage';
import AdminSettingsPage from './pages/admin/AdminSettingsPage';
import AdminAdminsPage from './pages/admin/AdminAdminsPage';
import AdminRolesPage from './pages/admin/AdminRolesPage';
import AdminAuditLogsPage from './pages/admin/AdminAuditLogsPage';
import AdminKnowledgeBasePage from './pages/admin/AdminKnowledgeBasePage';
import ProtectedAdminRoute from './components/ProtectedAdminRoute';
import ActiveProbeWidget from './components/ActiveProbeWidget';
import SeoManager from './components/SeoManager';

function App() {
    return (
        <BrowserRouter>
            <SeoManager />
            <AppProvider>
                <DownloadListProvider>
                <MediaCacheProvider>
                    <TrackUploadProvider>
                    <Routes>
                    {/* Auth Routes */}
                    <Route path="/login" element={<LoginPage />} />
                    <Route path="/register" element={<RegisterPage />} />
                    <Route path="/forgot-password" element={<ForgotPasswordPage />} />
                    <Route path="/reset-password" element={<ResetPasswordPage />} />

                    {/* Admin Routes */}
                    <Route path="/admin" element={<ProtectedAdminRoute permission="dashboard.view"><AdminDashboardPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/media" element={<ProtectedAdminRoute permission="media.view"><AdminMediaPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/coming-soon" element={<ProtectedAdminRoute permission="coming_soon.view"><AdminComingSoonPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/sources" element={<ProtectedAdminRoute permission="sources.view"><AdminSourcesPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/jobs" element={<ProtectedAdminRoute permission="jobs.view"><AdminJobsPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/support" element={<ProtectedAdminRoute permission="support.view"><AdminRequestsPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/support/:uuid" element={<ProtectedAdminRoute permission="support.view"><AdminRequestsPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/knowledge-base" element={<ProtectedAdminRoute permission="knowledge_base.view"><AdminKnowledgeBasePage /></ProtectedAdminRoute>} />
                    <Route path="/admin/audio-requests" element={<ProtectedAdminRoute permission="audio_requests.view"><AdminAudioRequestsPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/users" element={<ProtectedAdminRoute permission="users.view"><AdminUsersPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/bulk-mail" element={<ProtectedAdminRoute permission="mail.view"><AdminBulkMailPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/notices" element={<ProtectedAdminRoute permission="notices.view"><AdminNoticesPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/invitations" element={<ProtectedAdminRoute permission="invitations.view"><AdminInvitationsPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/vip" element={<ProtectedAdminRoute permission="vip.view"><AdminVipPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/gateways" element={<ProtectedAdminRoute permission="gateways.view"><AdminGatewaysPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/traffic" element={<ProtectedAdminRoute permission="gateways.traffic.view"><AdminTrafficPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/settings" element={<ProtectedAdminRoute permission="settings.view"><AdminSettingsPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/admins" element={<ProtectedAdminRoute permission="rbac.admins.view"><AdminAdminsPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/roles" element={<ProtectedAdminRoute permission="rbac.roles.view"><AdminRolesPage /></ProtectedAdminRoute>} />
                    <Route path="/admin/audit-logs" element={<ProtectedAdminRoute permission="audit_logs.view"><AdminAuditLogsPage /></ProtectedAdminRoute>} />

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
                                    <Route path="/lists" element={<ListsPage />} />
                                    <Route path="/coming-soon" element={<ComingSoonPage />} />
                                    <Route path="/knowledge-base" element={<KnowledgeBasePage />} />
                                    <Route path="/knowledge-base/:slug" element={<KnowledgeBaseDetailPage />} />
                                    <Route path="/comments" element={<RecentCommentsPage />} />
                                    <Route path="/support" element={<SupportCenterPage />} />
                                    <Route path="/support/:uuid" element={<SupportCenterPage />} />
                                    <Route path="/limits" element={<LimitsPage />} />
                                    <Route path="/download-list" element={<DownloadListPage />} />
                                    <Route path="/invitations" element={<InvitationsPage />} />
                                    <Route path="/notifications" element={<NotificationsPage />} />
                                    <Route path="/audio-requests" element={<AudioRequestsPage />} />
                                    <Route path="/movie/:slug" element={<MediaDetailPage />} />
                                    <Route path="/series/:slug" element={<MediaDetailPage />} />
                                    <Route path="/actor/:name" element={<ActorProfilePage />} />
                                    <Route path="/converter" element={<ConverterPage />} />
                                    <Route path="/converter/:uuid" element={<ConverterPage />} />
                                    <Route path="/vip" element={<VipPlansPage />} />
                                    <Route path="/profil" element={<SettingsSupportPage />} />
                                    <Route path="*" element={<NotFoundPage />} />
                                </Routes>
                            </Layout>
                        }
                    />
                </Routes>
                <ActiveProbeWidget />
                    </TrackUploadProvider>
                </MediaCacheProvider>
                </DownloadListProvider>
            </AppProvider>
        </BrowserRouter>
    );
}

createRoot(document.getElementById('root')).render(<App />);
