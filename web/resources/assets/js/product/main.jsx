import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { Toaster } from 'sonner';
import { __, loadLocaleCatalog } from '../base/translate';
import { boot } from './lib';
import { EmptyState } from './common';
import { AppShell } from './shell';
import { Button } from './ui/button';
import { Invitation, Login, Recovery, Reset, Signup } from './pages/auth';
import { Home } from './pages/home';
import { Account } from './pages/account';
import { Company } from './pages/company';
import { Invitations, Members } from './pages/members';
import { Teams } from './pages/teams';
import { Billing, Plans, Receipt } from './pages/billing';
import { Workstations } from './pages/workstations';
import { Training } from './pages/training';
import { Chat } from './pages/chat';
import { Inspiration } from './pages/inspiration';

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
                <Route path="/login" element={<Login />} />
                <Route path="/signup" element={<Signup />} />
                <Route path="/recovery" element={<Recovery />} />
                <Route path="/recovery/:id" element={<Reset />} />
                <Route path="/invitations/:token" element={<Invitation />} />
                <Route path="/app" element={<AppShell />}>
                    <Route index element={<Home />} />
                    <Route path="members" element={<Members />} />
                    <Route path="invitations" element={<Invitations />} />
                    <Route path="teams" element={<Teams />} />
                    <Route path="workstations" element={<Workstations />} />
                    <Route path="training" element={<Training />} />
                    <Route path="inspiration" element={<Inspiration />} />
                    <Route path="chat" element={<Chat />} />
                    <Route path="chat/:id" element={<Chat />} />
                    <Route path="company" element={<Company />} />
                    <Route path="billing" element={<Billing />} />
                    <Route path="billing/plans" element={<Plans />} />
                    <Route path="billing/orders/:id/receipt" element={<Receipt />} />
                    <Route path="billing/orders/:id" element={<Navigate to="receipt" replace />} />
                    <Route path="account/*" element={<Account />} />
                    <Route path="*" element={<NotFound />} />
                </Route>
                <Route path="*" element={<NotFound />} />
            </Routes>
            <Toaster position="bottom-center" theme={document.documentElement.dataset.mode} richColors closeButton />
        </BrowserRouter>
    );
}

loadLocaleCatalog(boot.locale).finally(() => {
    createRoot(document.getElementById('root')).render(<StrictMode><App /></StrictMode>);
});
