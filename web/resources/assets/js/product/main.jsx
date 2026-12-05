import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { Toaster } from 'sonner';
import { __, loadLocaleCatalog } from '../base/translate';
import { boot } from './lib';
import { EmptyState } from './common';
import { AppShell } from './shell';
import { Button } from './ui/button';
import { TooltipHost } from './ui/tooltip';
import { Invitation, Login, Recovery, Reset, Signup } from './pages/auth';
import { ConfigurationLayout } from './pages/configuration';
import { Home } from './pages/home';
import { Account } from './pages/account';
import { Company, Integrations } from './pages/company';
import { PeopleHub } from './pages/members';
import { Billing, Plans, Receipt } from './pages/billing';
import { Workstations } from './pages/workstations';
import { Library } from './pages/library';
import { KnowledgeBase } from './pages/knowledge';
import { BrandKitPage } from './pages/brand-kit';
import { LearnerSopsPage, SopStudioPage } from './pages/sop-studio';
import { Courses } from './pages/courses';
import { Webinars, WebinarStudio } from './pages/webinars';
import { PublicWebinarPage } from './pages/webinar-public';
import { WebinarLiveRoom } from './pages/webinar-live';
import { LearnPath, PathBuilder, Paths } from './pages/paths';
import { FollowHub } from './pages/follow';
import { MarketAdmin } from './admin/market';
import { Assistant } from './pages/assistant';
import { PlatformModeration } from './admin/moderation';
import { AuditJournal, SupportScreen } from './admin/support';
import { MarketCourse, MarketHome } from './pages/market';
import { BoughtCourse, BuyerSignup, MyPurchases } from './pages/purchases';
import { BasketPage } from './pages/basket';
import { Policy } from './pages/policy';
import { Welcome } from './pages/welcome';
import { ModulePage } from './pages/modules/ModulePage';
import { Sales } from './pages/sales';
import { MyCertificates } from './pages/certificates';
import { Course } from './pages/course';
import { CoursePreview } from './pages/course-preview';
import { Catalogue, LearnCourse } from './pages/catalogue';
import { MyCourses } from './pages/learning';
import { Chat } from './pages/chat';
import { FolderPage } from './pages/folder';
import { Inspiration } from './pages/inspiration';
import { AdminShell } from './admin/shell';
import { Dashboard } from './admin/dashboard';
import {
    CouponsList, OrdersList, PlansList, SubscriptionsList, UsersList, WorkspacesList,
} from './admin/lists';
import { Models } from './admin/models';
import { AdminWorkstations } from './admin/workstations';
import {
    CouponScreen, OrderScreen, PlanScreen, SnapshotScreen, SubscriptionScreen, UserScreen, WorkspaceScreen,
} from './admin/records';
import { SettingsIndex, SettingsScreen, StatusScreen } from './admin/settings';

const NotFound = () => (
    <div className="mx-auto max-w-lg p-6">
        <EmptyState
            title={__('Page not found')}
            action={<Button asChild><a href="/app">{__('Back to home')}</a></Button>}
        >
            {__('The page you are looking for does not exist.')}
        </EmptyState>
    </div>
);

function App() {
    return (
        <BrowserRouter>
            <Routes>
                <Route path="/" element={<Welcome />} />
                <Route path="/login" element={<Login />} />
                <Route path="/signup" element={<Signup />} />
                <Route path="/recovery" element={<Recovery />} />
                <Route path="/recovery/:id" element={<Reset />} />
                <Route path="/invitations/:token" element={<Invitation />} />
                <Route path="/policies/:policy" element={<Policy />} />
                <Route path="/formations" element={<MarketHome />} />
                <Route path="/formations/:id" element={<MarketCourse />} />
                <Route path="/formations/inscription" element={<BuyerSignup />} />
                <Route path="/formations/panier" element={<BasketPage />} />
                <Route path="/formations/mes-achats" element={<MyPurchases />} />
                <Route path="/formations/mes-achats/:workspace/:id" element={<BoughtCourse />} />
                <Route path="/produit/:slug" element={<ModulePage notFound={<NotFound />} />} />
                <Route path="/w/:slug" element={<PublicWebinarPage />} />
                <Route path="/w/:slug/live" element={<WebinarLiveRoom />} />
                <Route path="/app" element={<AppShell />}>
                    <Route index element={<Home />} />
                    <Route path="training" element={<Navigate to="/app/chat" replace />} />
                    <Route path="knowledge" element={<KnowledgeBase />} />
                    <Route path="brand-kit" element={<BrandKitPage />} />
                    <Route path="knowledge/sop/:id" element={<SopStudioPage />} />
                    <Route path="sops" element={<LearnerSopsPage />} />
                    <Route path="sops/:id" element={<SopStudioPage />} />
                    <Route path="library" element={<Library />} />
                    <Route path="courses" element={<Courses />} />
                    <Route path="courses/:id" element={<Course />} />
                    <Route path="courses/:id/preview" element={<CoursePreview />} />
                    <Route path="webinars" element={<Webinars />} />
                    <Route path="webinars/:id" element={<WebinarStudio />} />
                    <Route path="webinars/:id/rehearsal" element={<WebinarLiveRoom dryRun />} />
                    <Route path="demos" element={<Webinars />} />
                    <Route path="demos/:id" element={<WebinarStudio />} />
                    <Route path="demos/:id/rehearsal" element={<WebinarLiveRoom dryRun />} />
                    <Route path="paths" element={<Paths />} />
                    <Route path="paths/:id" element={<PathBuilder />} />
                    <Route path="catalogue" element={<Catalogue />} />
                    <Route path="learn/paths/:id" element={<LearnPath />} />
                    <Route path="learn/:id" element={<LearnCourse />} />
                    <Route path="my-courses" element={<MyCourses />} />
                    <Route path="assistant" element={<Assistant />} />
                    <Route path="certificates" element={<MyCertificates />} />
                    <Route path="inspiration" element={<Inspiration />} />
                    <Route path="chat" element={<Chat />} />
                    <Route path="chat/folders/:folderId" element={<FolderPage />} />
                    <Route path="chat/:id" element={<Chat />} />
                    {/* Configuration (the founder, 03/12): one page, a tab for each of these. */}
                    <Route element={<ConfigurationLayout />}>
                        <Route path="members" element={<PeopleHub activeTab="members" />} />
                        <Route path="invitations" element={<PeopleHub activeTab="invitations" />} />
                        <Route path="teams" element={<PeopleHub activeTab="teams" />} />
                        <Route path="roles" element={<PeopleHub activeTab="roles" />} />
                        <Route path="workstations" element={<Workstations />} />
                        <Route path="assignments" element={<FollowHub activeTab="assignments" />} />
                        <Route path="tracking" element={<FollowHub activeTab="tracking" />} />
                        <Route path="questions" element={<FollowHub activeTab="questions" />} />
                        <Route path="moderation" element={<FollowHub activeTab="moderation" />} />
                        <Route path="certificates/company" element={<FollowHub activeTab="certificates" />} />
                        <Route path="sales" element={<Sales />} />
                        <Route path="company" element={<Company />} />
                        <Route path="integrations" element={<Integrations />} />
                        <Route path="billing" element={<Billing />} />
                        <Route path="billing/plans" element={<Plans />} />
                        <Route path="billing/orders/:id/receipt" element={<Receipt />} />
                        <Route path="billing/orders/:id" element={<Navigate to="receipt" replace />} />
                        <Route path="account/*" element={<Account />} />
                    </Route>
                    <Route path="*" element={<NotFound />} />
                </Route>
                <Route path="/admin" element={<AdminShell />}>
                    <Route index element={<Dashboard />} />
                    <Route path="dashboard" element={<Navigate to="/admin" replace />} />
                    <Route path="users" element={<UsersList />} />
                    <Route path="users/new" element={<UserScreen />} />
                    <Route path="users/:id" element={<UserScreen />} />
                    <Route path="workspaces" element={<WorkspacesList />} />
                    <Route path="workspaces/:id" element={<WorkspaceScreen />} />
                    <Route path="workspaces/:id/support" element={<SupportScreen />} />
                    <Route path="plans" element={<PlansList />} />
                    <Route path="plans/new" element={<PlanScreen />} />
                    <Route path="plans/:id" element={<PlanScreen />} />
                    <Route path="plans/duplicate/:id" element={<PlanScreen duplicate />} />
                    <Route path="plan-snapshots/:id" element={<SnapshotScreen />} />
                    <Route path="subscriptions" element={<SubscriptionsList />} />
                    <Route path="subscriptions/:id" element={<SubscriptionScreen />} />
                    <Route path="orders" element={<OrdersList />} />
                    <Route path="orders/:id" element={<OrderScreen />} />
                    <Route path="coupons" element={<CouponsList />} />
                    <Route path="coupons/new" element={<CouponScreen />} />
                    <Route path="coupons/:id" element={<CouponScreen />} />
                    <Route path="market" element={<MarketAdmin />} />
                    <Route path="moderation" element={<PlatformModeration />} />
                    <Route path="audit" element={<AuditJournal />} />
                    <Route path="models" element={<Models />} />
                    <Route path="workstations" element={<AdminWorkstations />} />
                    <Route path="settings" element={<SettingsIndex />} />
                    <Route path="settings/*" element={<SettingsScreen />} />
                    <Route path="status" element={<StatusScreen />} />
                    <Route path="*" element={<NotFound />} />
                </Route>
                <Route path="*" element={<NotFound />} />
            </Routes>
            <TooltipHost />
            <Toaster
                position="bottom-right"
                theme={document.documentElement.dataset.mode}
                richColors
                closeButton
                containerAriaLabel={__('Notifications')}
                toastOptions={{ closeButtonAriaLabel: __('Close') }}
            />
        </BrowserRouter>
    );
}

loadLocaleCatalog(boot.locale).finally(() => {
    createRoot(document.getElementById('root')).render(<StrictMode><App /></StrictMode>);
});
