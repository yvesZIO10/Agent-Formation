import { Component, lazy, StrictMode, Suspense, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import './ui/unsaved-guard'; // Before the router: it holds the Back button.
import { BrowserRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { Toaster } from 'sonner';
import { isLocaleScopeLoaded, loadLocaleCatalog } from '../base/locale-catalog';
import { __ } from '../base/translate';
import { boot, prefetchAccount } from './lib';
import { prefetchPricing } from './pages/welcome/pricing-data';
import { EmptyState, Loading } from './common';
import { Button } from './ui/button';
import { TooltipHost } from './ui/tooltip';
import { ConsentBanner } from './ui/consent-banner';

const RELOAD_GUARD_KEY = 'demobox:mod-reload';
const RELOAD_WINDOW_MS = 30000;

function extractModuleUrl(err) {
    const msg = String(err?.message || err || '');
    const m = msg.match(/(?:https?:\/\/[^\s'"]+|\/assets\/[^\s'"]+)\.js(?:\?[^\s'"]*)?/);
    return m ? m[0] : null;
}

function isModuleLoadError(err) {
    const msg = String(err?.message || err || '');
    return /dynamically imported module|Importing a module script failed|Loading chunk|Failed to fetch|Load failed/i.test(msg);
}

/**
 * Wraps dynamic route imports so a transient network drop or post-deploy chunk mismatch:
 * 1. Re-fetches the failing module bypassing HTTP cache and retries the import once.
 * 2. If still failing, performs at most one clean page reload per 30s window.
 * 3. If it fails again, delegates to ChunkErrorBoundary ("Recharger") instead of a blank screen.
 */
function importWithRetry(load) {
    return load().catch(async (err) => {
        if (!isModuleLoadError(err)) {
            throw err;
        }
        const url = extractModuleUrl(err);
        if (url) {
            await fetch(url, { cache: 'reload', credentials: 'same-origin' }).catch(() => {});
        }
        try {
            return await load();
        } catch (retryErr) {
            const now = Date.now();
            let prev = 0;
            try { prev = Number(sessionStorage.getItem(RELOAD_GUARD_KEY) || 0); } catch {}
            if (!prev || now - prev > RELOAD_WINDOW_MS) {
                try { sessionStorage.setItem(RELOAD_GUARD_KEY, String(now)); } catch {}
                window.location.reload();
                return new Promise(() => {});
            }
            throw retryErr;
        }
    });
}

class ChunkErrorBoundary extends Component {
    constructor(props) {
        super(props);
        this.state = { error: null };
    }
    static getDerivedStateFromError(error) {
        return { error };
    }
    render() {
        if (!this.state.error) {
            return this.props.children;
        }
        const handleReload = () => {
            try { sessionStorage.removeItem(RELOAD_GUARD_KEY); } catch {}
            window.location.reload();
        };
        return (
            <div className="flex min-h-[70vh] items-center justify-center p-6">
                <div className="w-full max-w-sm rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-7 text-center shadow-[var(--ds-shadow-popover)]">
                    <p className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Page loading interrupted')}</p>
                    <p className="mt-2 text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                        {__('A module could not be loaded. Check your connection and try again.')}
                    </p>
                    <Button type="button" className="mt-5" onClick={handleReload}>
                        {__('Reload')}
                    </Button>
                </div>
            </div>
        );
    }
}

const isAppPath = (p) => p === '/app' || p.startsWith('/app/') || p === '/admin' || p.startsWith('/admin/');

/**
 * Ensures entering `/app` or `/admin` via SPA navigation from a public page upgrades
 * the locale catalog from `public` to the full `app` dictionary before rendering.
 */
function LocaleScopeGate({ children }) {
    const { pathname } = useLocation();
    const wanted = isAppPath(pathname) ? 'app' : 'public';
    const [ready, setReady] = useState(() => isLocaleScopeLoaded(boot.locale, wanted));

    useEffect(() => {
        if (isLocaleScopeLoaded(boot.locale, wanted)) {
            setReady(true);
            return;
        }
        let cancelled = false;
        setReady(false);
        loadLocaleCatalog(boot.locale, wanted).finally(() => {
            if (!cancelled) setReady(true);
        });
        return () => { cancelled = true; };
    }, [wanted]);

    if (!ready) {
        return <div className="flex min-h-[60vh] items-center justify-center p-6"><Loading /></div>;
    }
    return children;
}

/**
 * Every screen is loaded when it is first opened (and prefetched in parallel with locale at boot),
 * so `/app` and `/admin` do not download the marketing showcase and `/` does not download the app.
 */
const page = (load, name) => lazy(() => importWithRetry(load).then((m) => ({ default: m[name] })));
const Welcome = page(() => import('./pages/welcome'), 'Welcome');
const AppShell = page(() => import('./shell'), 'AppShell');
const PlanFeatureGate = page(() => import('./ui/plan-gate'), 'PlanFeatureGate');
const Invitation = page(() => import('./pages/auth'), 'Invitation');
const Login = page(() => import('./pages/auth'), 'Login');
const Recovery = page(() => import('./pages/auth'), 'Recovery');
const Reset = page(() => import('./pages/auth'), 'Reset');
const Signup = page(() => import('./pages/auth'), 'Signup');
const ConfigurationLayout = page(() => import('./pages/configuration'), 'ConfigurationLayout');
const Home = page(() => import('./pages/home'), 'Home');
const Account = page(() => import('./pages/account'), 'Account');
const McpOAuthConsent = page(() => import('./pages/mcp-oauth-consent'), 'McpOAuthConsent');
const Company = page(() => import('./pages/company'), 'Company');
const Integrations = page(() => import('./pages/company'), 'Integrations');
const PeopleHub = page(() => import('./pages/members'), 'PeopleHub');
const Billing = page(() => import('./pages/billing'), 'Billing');
const Plans = page(() => import('./pages/billing'), 'Plans');
const Receipt = page(() => import('./pages/billing'), 'Receipt');
const Workstations = page(() => import('./pages/workstations'), 'Workstations');
const Work = page(() => import('./pages/work'), 'Work');
const Library = page(() => import('./pages/library'), 'Library');
const KnowledgeBase = page(() => import('./pages/knowledge'), 'KnowledgeBase');
const BrandKitPage = page(() => import('./pages/brand-kit'), 'BrandKitPage');
const LearnerLiveAgentsPage = page(() => import('./pages/learner-agents'), 'LearnerLiveAgentsPage');
const SopStudioPage = page(() => import('./pages/sop-studio'), 'SopStudioPage');
const Courses = page(() => import('./pages/courses'), 'Courses');
const Webinars = page(() => import('./pages/webinars'), 'Webinars');
const WebinarStudio = page(() => import('./pages/webinars'), 'WebinarStudio');
const PublicWebinarPage = page(() => import('./pages/webinar-public'), 'PublicWebinarPage');
const WebinarLiveRoom = page(() => import('./pages/webinar-live'), 'WebinarLiveRoom');
const LearnPath = page(() => import('./pages/paths'), 'LearnPath');
const PathBuilder = page(() => import('./pages/paths'), 'PathBuilder');
const Paths = page(() => import('./pages/paths'), 'Paths');
const FollowHub = page(() => import('./pages/follow'), 'FollowHub');
const MarketAdmin = page(() => import('./admin/market'), 'MarketAdmin');
const Assistant = page(() => import('./pages/assistant'), 'Assistant');
const PlatformModeration = page(() => import('./admin/moderation'), 'PlatformModeration');
const AuditJournal = page(() => import('./admin/support'), 'AuditJournal');
const SupportScreen = page(() => import('./admin/support'), 'SupportScreen');
const MarketCourse = page(() => import('./pages/market'), 'MarketCourse');
const MarketHome = page(() => import('./pages/market'), 'MarketHome');
const BoughtCourse = page(() => import('./pages/purchases'), 'BoughtCourse');
const BuyerSignup = page(() => import('./pages/purchases'), 'BuyerSignup');
const MyPurchases = page(() => import('./pages/purchases'), 'MyPurchases');
const BasketPage = page(() => import('./pages/basket'), 'BasketPage');
const Policy = page(() => import('./pages/policy'), 'Policy');
const ContactPage = page(() => import('./pages/contact'), 'ContactPage');
const TarifsPage = page(() => import('./pages/tarifs'), 'TarifsPage');
const SecuritePage = page(() => import('./pages/securite'), 'SecuritePage');
const ModulePage = page(() => import('./pages/modules/ModulePage'), 'ModulePage');
const SolutionPage = page(() => import('./pages/solutions/SolutionPage'), 'SolutionPage');
const ResourcesPage = page(() => import('./pages/resources'), 'ResourcesPage');
const Sales = page(() => import('./pages/sales'), 'Sales');
const MyCertificates = page(() => import('./pages/certificates'), 'MyCertificates');
const Course = page(() => import('./pages/course'), 'Course');
const CoursePreview = page(() => import('./pages/course-preview'), 'CoursePreview');
const Catalogue = page(() => import('./pages/catalogue'), 'Catalogue');
const LearnCourse = page(() => import('./pages/catalogue'), 'LearnCourse');
const MyCourses = page(() => import('./pages/learning'), 'MyCourses');
const Chat = page(() => import('./pages/chat'), 'Chat');
const FolderPage = page(() => import('./pages/folder'), 'FolderPage');
const Inspiration = page(() => import('./pages/inspiration'), 'Inspiration');
const AdminShell = page(() => import('./admin/shell'), 'AdminShell');
const Dashboard = page(() => import('./admin/dashboard'), 'Dashboard');
const CouponsList = page(() => import('./admin/lists'), 'CouponsList');
const OrdersList = page(() => import('./admin/lists'), 'OrdersList');
const PlansList = page(() => import('./admin/lists'), 'PlansList');
const SubscriptionsList = page(() => import('./admin/lists'), 'SubscriptionsList');
const UsersList = page(() => import('./admin/lists'), 'UsersList');
const WorkspacesList = page(() => import('./admin/lists'), 'WorkspacesList');
const Models = page(() => import('./admin/models'), 'Models');
const AdminWorkstations = page(() => import('./admin/workstations'), 'AdminWorkstations');
const CouponScreen = page(() => import('./admin/records'), 'CouponScreen');
const OrderScreen = page(() => import('./admin/records'), 'OrderScreen');
const PlanScreen = page(() => import('./admin/records'), 'PlanScreen');
const SnapshotScreen = page(() => import('./admin/records'), 'SnapshotScreen');
const SubscriptionScreen = page(() => import('./admin/records'), 'SubscriptionScreen');
const UserScreen = page(() => import('./admin/records'), 'UserScreen');
const WorkspaceScreen = page(() => import('./admin/records'), 'WorkspaceScreen');
const SettingsIndex = page(() => import('./admin/settings'), 'SettingsIndex');
const SettingsScreen = page(() => import('./admin/settings'), 'SettingsScreen');
const StatusScreen = page(() => import('./admin/settings'), 'StatusScreen');
const CmsList = page(() => import('./admin/cms'), 'CmsList');
const CmsEditor = page(() => import('./admin/cms'), 'CmsEditor');
const ContactsInbox = page(() => import('./admin/contacts'), 'ContactsInbox');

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

/**
 * A page opened in another language (/en-US/…): the router reads the address without that prefix, and the language is
 * kept for the next pages, which the server reads from the same cookie as the account setting.
 */
const prefix = window.location.pathname.match(/^\/([a-z]{2}-[A-Z]{2})(?=\/|$)/);
const basename = prefix ? `/${prefix[1]}` : undefined;
if (prefix) document.cookie = `locale=${prefix[1]}; path=/; max-age=31536000; samesite=lax`;

function ScrollToTop() {
    const { pathname, hash } = useLocation();
    useEffect(() => {
        if (hash) {
            const target = document.getElementById(hash.slice(1));
            if (target) {
                target.scrollIntoView();
                return;
            }
        }
        window.scrollTo(0, 0);
    }, [pathname, hash]);
    return null;
}

function useDocumentTheme() {
    const read = () => {
        const t = document.documentElement.dataset.theme || document.documentElement.dataset.mode;
        return t === 'dark' ? 'dark' : 'light';
    };
    const [theme, setTheme] = useState(read);
    useEffect(() => {
        const observer = new MutationObserver(() => setTheme(read()));
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme', 'data-mode'] });
        return () => observer.disconnect();
    }, []);
    return theme;
}

function App() {
    const theme = useDocumentTheme();
    return (
        <BrowserRouter basename={basename}>
            <ScrollToTop />
            <ChunkErrorBoundary>
            <LocaleScopeGate>
            <Suspense fallback={<div className="flex min-h-[60vh] items-center justify-center p-6"><Loading /></div>}>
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
                <Route path="/contact" element={<ContactPage />} />
                <Route path="/tarifs" element={<TarifsPage />} />
                <Route path="/securite" element={<SecuritePage />} />
                <Route path="/produit/:slug" element={<ModulePage notFound={<NotFound />} />} />
                <Route path="/solutions/:slug" element={<SolutionPage notFound={<NotFound />} />} />
                {['/aide', '/aide/:slug', '/guides', '/guides/:slug', '/nouveautes', '/webinaires'].map((path) => <Route key={path} path={path} element={<ResourcesPage />} />)}
                <Route path="/w/:slug" element={<PublicWebinarPage />} />
                <Route path="/w/:slug/live" element={<WebinarLiveRoom />} />
                <Route path="/app" element={<AppShell />}>
                    <Route index element={<Home />} />
                    <Route path="training" element={<Navigate to="/app/chat" replace />} />
                    <Route path="knowledge" element={<PlanFeatureGate feature="knowledge_base" title={__('Knowledge Base & SOPs')} description={__('Organize documents, SOP processes, presentations and RAG context for your teams.')}><KnowledgeBase /></PlanFeatureGate>} />
                    <Route path="brand-kit" element={<PlanFeatureGate feature="brand_kit" title={__('Brand Kit')} description={__('Apply your company colors, typography and logo automatically to slides and visuals.')}><BrandKitPage /></PlanFeatureGate>} />
                    <Route path="knowledge/sop/:id" element={<PlanFeatureGate feature="knowledge_base" title={__('Knowledge Base & SOPs')}><SopStudioPage /></PlanFeatureGate>} />
                    <Route path="sops" element={<Navigate to="/app/knowledge" replace />} />
                    <Route path="sops/:id" element={<PlanFeatureGate feature="knowledge_base" title={__('Knowledge Base & SOPs')}><SopStudioPage /></PlanFeatureGate>} />
                    <Route path="live-agents" element={<PlanFeatureGate feature="live_agents" title={__('Live agents & webinars')} description={__('Launch real-time AI demo agents and interactive webinars for your teams.')}><LearnerLiveAgentsPage /></PlanFeatureGate>} />
                    <Route path="work" element={<Work />} />
                    <Route path="work/journal" element={<Work />} />
                    <Route path="library" element={<Library />} />
                    <Route path="courses" element={<PlanFeatureGate feature="courses" title={__('Courses & quizzes')} description={__('Build structured courses, quizzes, certificates and learner tracking.')}><Courses /></PlanFeatureGate>} />
                    <Route path="courses/:id" element={<PlanFeatureGate feature="courses" title={__('Courses & quizzes')}><Course /></PlanFeatureGate>} />
                    <Route path="courses/:id/preview" element={<PlanFeatureGate feature="courses" title={__('Courses & quizzes')}><CoursePreview /></PlanFeatureGate>} />
                    <Route path="webinars" element={<PlanFeatureGate feature="live_agents" title={__('Live agents & webinars')} description={__('Create interactive AI live agents, automated demos and public webinars.')}><Webinars /></PlanFeatureGate>} />
                    <Route path="webinars/:id" element={<PlanFeatureGate feature="live_agents" title={__('Live agents & webinars')}><WebinarStudio /></PlanFeatureGate>} />
                    <Route path="webinars/:id/rehearsal" element={<PlanFeatureGate feature="live_agents" title={__('Live agents & webinars')}><WebinarLiveRoom dryRun /></PlanFeatureGate>} />
                    <Route path="demos" element={<PlanFeatureGate feature="live_agents" title={__('Live agents & webinars')}><Webinars /></PlanFeatureGate>} />
                    <Route path="demos/:id" element={<PlanFeatureGate feature="live_agents" title={__('Live agents & webinars')}><WebinarStudio /></PlanFeatureGate>} />
                    <Route path="demos/:id/rehearsal" element={<PlanFeatureGate feature="live_agents" title={__('Live agents & webinars')}><WebinarLiveRoom dryRun /></PlanFeatureGate>} />
                    <Route path="paths" element={<PlanFeatureGate feature="paths" title={__('Learning paths')} description={__('Assemble courses into guided onboarding and certification paths.')}><Paths /></PlanFeatureGate>} />
                    <Route path="paths/:id" element={<PlanFeatureGate feature="paths" title={__('Learning paths')}><PathBuilder /></PlanFeatureGate>} />
                    <Route path="catalogue" element={<Catalogue />} />
                    <Route path="learn/paths/:id" element={<PlanFeatureGate feature="paths" title={__('Learning paths')}><LearnPath /></PlanFeatureGate>} />
                    <Route path="learn/:id" element={<LearnCourse />} />
                    <Route path="my-courses" element={<MyCourses />} />
                    <Route path="assistant" element={<PlanFeatureGate feature="learner_assistant" title={__('Learner AI assistant')} description={__('Let employees ask instant questions grounded in your courses and procedures.')}><Assistant /></PlanFeatureGate>} />
                    <Route path="certificates" element={<MyCertificates />} />
                    <Route path="inspiration" element={<Inspiration />} />
                    <Route path="chat" element={<Chat />} />
                    <Route path="chat/folders/:folderId" element={<FolderPage />} />
                    <Route path="chat/:id" element={<Chat />} />
                    <Route path="oauth/mcp/authorize" element={<McpOAuthConsent />} />
                    {/* Configuration (the founder, 03/12): one page, a tab for each of these. */}
                    <Route element={<ConfigurationLayout />}>
                        <Route path="members" element={<PeopleHub activeTab="members" />} />
                        <Route path="invitations" element={<PeopleHub activeTab="invitations" />} />
                        <Route path="teams" element={<PeopleHub activeTab="teams" />} />
                        <Route path="roles" element={<PeopleHub activeTab="roles" />} />
                        <Route path="workstations" element={<PlanFeatureGate anyOf={['workstations', 'cloud_capture']} title={__('Workstations & Cloud capture')} description={__('Pair Windows workstations or connect isolated cloud browser sessions to record tutorials.')}><Workstations /></PlanFeatureGate>} />
                        <Route path="assignments" element={<FollowHub activeTab="assignments" />} />
                        <Route path="tracking" element={<FollowHub activeTab="tracking" />} />
                        <Route path="questions" element={<FollowHub activeTab="questions" />} />
                        <Route path="moderation" element={<FollowHub activeTab="moderation" />} />
                        <Route path="certificates/company" element={<FollowHub activeTab="certificates" />} />
                        <Route path="value" element={<FollowHub activeTab="value" />} />
                        <Route path="copilot" element={<FollowHub activeTab="copilot" />} />
                        <Route path="roleplay-reviews" element={<FollowHub activeTab="roleplays" />} />
                        <Route path="sales" element={<PlanFeatureGate feature="marketplace_sales" title={__('Marketplace sales')} description={__('Publish paid courses to the marketplace and track payouts.')}><Sales /></PlanFeatureGate>} />
                        <Route path="company" element={<Company />} />
                        <Route path="integrations" element={<PlanFeatureGate feature="composio_integrations" title={__('External integrations')} description={__('Connect your CRM, calendar, Slack or Notion tools directly to DemoBox.')}><Integrations /></PlanFeatureGate>} />
                        <Route path="billing" element={<Billing />} />
                        <Route path="billing/plans" element={<Plans />} />
                        <Route path="billing/orders/:id/receipt" element={<Receipt />} />
                        <Route path="billing/orders/:id" element={<Navigate to="receipt" replace />} />
                        <Route path="account/*" element={<Account />} />
                    </Route>
                    <Route path="usage" element={<Navigate to="/app/account?tab=usage" replace />} />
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
                    <Route path="cms" element={<CmsList />} />
                    <Route path="cms/:id" element={<CmsEditor />} />
                    <Route path="contacts" element={<ContactsInbox />} />
                    <Route path="models" element={<Models />} />
                    <Route path="credits" element={<Navigate to="/admin/models?tab=credits" replace />} />
                    <Route path="workstations" element={<AdminWorkstations />} />
                    <Route path="settings" element={<SettingsIndex />} />
                    <Route path="settings/*" element={<SettingsScreen />} />
                    <Route path="status" element={<StatusScreen />} />
                    <Route path="*" element={<NotFound />} />
                </Route>
                <Route path="*" element={<NotFound />} />
            </Routes>
            </Suspense>
            </LocaleScopeGate>
            </ChunkErrorBoundary>
            <ConsentBanner />
            <TooltipHost />
            <Toaster
                position="bottom-center"
                // Above the composer of the page, when there is one: the message to send again stays in sight.
                offset={{ bottom: 'calc(var(--composer-h, 0px) + 20px)' }}
                mobileOffset={{ bottom: 'calc(var(--composer-h, 0px) + 12px)' }}
                className="ds-toaster"
                theme={theme}
                closeButton
                containerAriaLabel={__('Notifications')}
                toastOptions={{
                    closeButtonAriaLabel: __('Close'),
                    style: {
                        background: 'var(--ds-surface-popover)',
                        color: 'var(--ds-text-primary)',
                        border: 'none',
                        borderRadius: 'var(--ds-radius-menu)',
                        boxShadow: 'var(--ds-shadow-popover)',
                        fontFamily: 'var(--ds-font-ui)',
                        fontSize: '13.5px',
                    },
                }}
            />
        </BrowserRouter>
    );
}

// Kick off shell, page chunk, editor canvas and initial API calls in parallel with the locale catalog so boot never waterfalls.
const bootPath = basename ? window.location.pathname.slice(basename.length) || '/' : window.location.pathname;
if (bootPath.startsWith('/app')) {
    import('./shell').catch(() => {});
    if (boot.signed_in) prefetchAccount().catch(() => {});
    if (bootPath.startsWith('/app/webinars') || bootPath.startsWith('/app/demos')) import('./pages/webinars').catch(() => {});
    else if (bootPath.startsWith('/app/courses')) import('./pages/courses').catch(() => {});
    else if (bootPath.startsWith('/app/chat')) import('./pages/chat').catch(() => {});
    else if (bootPath.startsWith('/app/sops/') || bootPath.startsWith('/app/knowledge/sop/')) {
        import('./pages/sop-studio').catch(() => {});
        import('./canvas/Canvas.jsx').catch(() => {});
    }
    else if (bootPath.startsWith('/app/billing')) import('./pages/billing').catch(() => {});
    else if (bootPath.startsWith('/app/account')) import('./pages/account').catch(() => {});
    else if (bootPath === '/app' || bootPath === '/app/') import('./pages/home').catch(() => {});
} else if (bootPath.startsWith('/admin')) {
    import('./admin/shell').catch(() => {});
    if (boot.signed_in) prefetchAccount().catch(() => {});
    if (bootPath.startsWith('/admin/settings') || bootPath.startsWith('/admin/status')) import('./admin/settings').catch(() => {});
    else if (bootPath.startsWith('/admin/cms/')) {
        import('./admin/cms').catch(() => {});
        import('./canvas/Canvas.jsx').catch(() => {});
    }
    else if (bootPath.startsWith('/admin/cms')) import('./admin/cms').catch(() => {});
    else if (bootPath.startsWith('/admin/contacts')) import('./admin/contacts').catch(() => {});
    else if (bootPath.startsWith('/admin/models') || bootPath.startsWith('/admin/credits')) import('./admin/models').catch(() => {});
    else if (bootPath.startsWith('/admin/plans')) import('./admin/lists').catch(() => {});
    else if (bootPath === '/admin' || bootPath === '/admin/') import('./admin/dashboard').catch(() => {});
} else if (bootPath === '/') {
    import('./pages/welcome').catch(() => {});
    prefetchPricing().catch(() => {});
} else if (bootPath === '/tarifs') {
    import('./pages/tarifs').catch(() => {});
    prefetchPricing().catch(() => {});
} else if (/^\/(guides|aide|nouveautes|webinaires)(\/|$)/.test(bootPath)) {
    import('./pages/resources').catch(() => {});
} else if (bootPath === '/contact') {
    import('./pages/contact').catch(() => {});
} else if (bootPath === '/securite') {
    import('./pages/securite').catch(() => {});
} else if (bootPath.startsWith('/produit/')) {
    import('./pages/modules/ModulePage').catch(() => {});
} else if (bootPath.startsWith('/solutions/')) {
    import('./pages/solutions/SolutionPage').catch(() => {});
} else if (bootPath === '/login' || bootPath === '/signup' || bootPath.startsWith('/recovery')) {
    import('./pages/auth').catch(() => {});
}

const initialLocaleScope = isAppPath(bootPath) ? 'app' : 'public';
loadLocaleCatalog(boot.locale, initialLocaleScope).finally(() => {
    window.__demoboxMounted = true;
    createRoot(document.getElementById('root')).render(<StrictMode><App /></StrictMode>);
});
