<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Navigation;

use Application;

class Helper
{
    public function __construct(
        private Application $app
    ) {}

    public function applyDefaults(Registry $registry): void
    {
        $r = $registry;
        $app = $this->app;

        // App sections
        $r->section('app.primary');
        $r->section('app.build', p__('nav', 'Build'), true);
        $r->section('app.engagement', p__('nav', 'Engagement'), true);
        $r->section('app.apps', p__('nav', 'Apps'), true);

        // No Home item: the logo already links to /app, so a nav entry for it
        // was a second control for the same destination.
        $item = new Item('/app/library', p__('nav', 'Library'), 'library');
        $r->item('app.primary', $item);

        // Version 5's entry. Explorer is now the Community tab of the studios.
        $item = new Item('/app/models', p__('nav', 'Models'), 'cpu');
        $r->item('app.primary', $item);

        // if ($app->make('option.features.voiceover.is_enabled')) {
        //     $item = new Item('/app/voiceover/voices', p__('nav', 'Voices'), 'circles');
        //     $r->item('app.primary', $item);
        // }

        if (
            $app->make('option.features.chat.is_enabled')
            && $app->make('option.features.chat.custom_assistants.is_enabled')
        ) {
            $item = new Item('/app/sources', p__('nav', 'Sources'), 'file-stack');
            $r->item('app.build', $item);

            $item = new Item('/app/assistants', p__('nav', 'Assistants'), 'user-square-rounded');
            $r->item('app.build', $item);
        }

        $item = new Item('/app/work-folders', p__('nav', 'Work folders'), 'folder');
        $r->item('app.build', $item);

        // Trou n°8: the open tasks I must do, every folder.
        $item = new Item('/app/tasks', p__('nav', 'My tasks'), 'checkbox');
        $r->item('app.build', $item);

        // Trou n°13: the processes, drawn as blocks joined by arrows.
        $item = new Item('/app/processes', p__('nav', 'Processes'), 'sitemap');
        $r->item('app.build', $item);

        $item = new Item('/app/coach', p__('nav', 'Coach'), 'brand-codesandbox');
        $r->item('app.build', $item);

        // Settings sections. Rendered by the settings sidebar and by the
        // settings index page, so every item carries a description: the
        // sidebar shows only the label, the index cards show both.
        $r->section('app.settings_nav.account', p__('nav', 'Account'));
        $r->section('app.settings_nav.workspace', p__('nav', 'Workspace'));

        $item = new Item('/app/settings/general', p__('nav', 'General'), 'settings');
        $item->description = p__('nav', 'Appearance, language and chat instructions');
        $r->item('app.settings_nav.account', $item);

        $item = new Item('/app/settings/account', p__('nav', 'Account'), 'user-circle');
        $item->description = p__('nav', 'Your name and contact details');
        $r->item('app.settings_nav.account', $item);

        $item = new Item('/app/settings/security', p__('nav', 'Security'), 'lock');
        $item->description = p__('nav', 'Email, password and account removal');
        $r->item('app.settings_nav.account', $item);

        $item = new Item('/app/settings/capabilities', p__('nav', 'Capabilities'), 'bolt');
        $item->description = p__('nav', 'Tools the assistant may use');
        $r->item('app.settings_nav.account', $item);

        // Avatawork: Composio connections and account linking had their entry
        // on the removed account overview page.
        $item = new Item('/app/account/connections', p__('nav', 'Sign-in and sharing'), 'user-shield');
        $item->description = p__('nav', 'Sign-in methods and shared accounts');
        $r->item('app.settings_nav.account', $item);

        // Avatawork (k07): the page also carries the person's Composio apps.
        if ($app->make('option.features.tools.connectors.is_enabled', false) || $app->make(\Composio\Application\ComposioToolkits::class)->available() !== []) {
            $item = new Item('/app/settings/connectors', p__('nav', 'Connectors'), 'plug-connected');
            $item->description = p__('nav', 'Services the assistant can use for you');
            $r->item('app.settings_nav.account', $item);
        }

        $item = new Item('/app/settings/shortcuts', p__('nav', 'Shortcuts'), 'keyboard');
        $item->description = p__('nav', 'Keyboard shortcuts and which are active');
        $r->item('app.settings_nav.account', $item);

        // Either flavour of the REST API puts the key management page in the
        // nav; the sidebar hides it again for non-admins when only the admin
        // API is on, since role is not knowable here.
        if (
            $app->make('option.features.api.is_enabled', false)
            || $app->make('option.features.admin_api.is_enabled', false)
        ) {
            $item = new Item('/app/settings/api-keys', p__('nav', 'API Keys'), 'key');
            $item->description = p__('nav', 'Credentials for the REST API');
            $r->item('app.settings_nav.account', $item);
        }

        // The affiliate pages are a scope of their own rather than account
        // settings: an earnings overview and a payouts ledger. Giving them a
        // group keeps them out of the Account group, where they were the only
        // entries that configured nothing.
        if ($app->make('option.affiliates.is_enabled', false)) {
            $r->section('app.settings_nav.affiliate', p__('nav', 'Affiliate'));

            $item = new Item('/app/affiliates', p__('nav', 'Overview'), 'coins');
            $item->description = p__('nav', 'Your referral link and earnings');
            $r->item('app.settings_nav.affiliate', $item);

            $item = new Item('/app/payouts', p__('nav', 'Payouts'), 'credit-card-pay');
            $item->description = p__('nav', 'Withdrawals and their status');
            $r->item('app.settings_nav.affiliate', $item);
        }

        $item = new Item('/app/workspace', p__('nav', 'Overview'), 'building');
        $item->description = p__('nav', 'Workspace name, team and removal');
        $r->item('app.settings_nav.workspace', $item);

        $item = new Item('/app/billing', p__('nav', 'Billing'), 'credit-card');
        $item->description = p__('nav', 'Plan, credits and invoices');
        $r->item('app.settings_nav.workspace', $item);

        if ($app->make('option.billing.usage_mode', 'unpaced') !== 'session') {
            $item = new Item('/app/logs/usage', p__('nav', 'Usage logs'), 'mist');
            $item->description = p__('nav', 'What consumed your credits');
            $r->item('app.settings_nav.workspace', $item);
        }

        // Admin sections
        $r->section('admin.primary');
        $r->section('admin.ai', p__('nav', 'AI'), true);
        $r->section('admin.billing', p__('nav', 'Billing'), true);
        $r->section('admin.affiliates', p__('nav', 'Affiliates'), true);
        $r->section('admin.accounts', p__('nav', 'Accounts'), true);
        $r->section('admin.platform', p__('nav', 'Platform'), true);


        $item = new Item('/admin', p__('nav', 'Dashboard'), 'home');
        $r->item('admin.primary', $item);

        $item = new Item('/admin/analytics', p__('nav', 'Analytics'), 'graph');
        $r->item('admin.primary', $item);

        $item = new Item('/admin/feedback', p__('nav', 'Result feedback'), 'message-report');
        $r->item('admin.primary', $item);

        $item = new Item('/admin/categories', p__('nav', 'Categories'), 'category');
        $r->item('admin.primary', $item);


        $item = new Item('/admin/templates', p__('nav', 'Templates'), 'stack');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/assistants', p__('nav', 'Assistants'), 'message-bolt');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/agents', p__('nav', 'Agents'), 'robot');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/routine-templates', p__('nav', 'Routine templates'), 'clock-play');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/connectors', p__('nav', 'Connectors'), 'plug-connected');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/voices', p__('nav', 'Voices'), 'microphone');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/plans', p__('nav', 'Plans'), 'box');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/orders', p__('nav', 'Orders'), 'coins');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/subscriptions', p__('nav', 'Subscriptions'), 'refresh');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/coupons', p__('nav', 'Coupons'), 'rosette-discount');
        $r->item('admin.billing', $item);


        $item = new Item('/admin/affiliates', p__('nav', 'Accounts'), 'affiliate');
        $r->item('admin.affiliates', $item);

        $item = new Item('/admin/affiliates/payouts', p__('nav', 'Payouts'), 'credit-card-pay');
        $r->item('admin.affiliates', $item);


        $item = new Item('/admin/users', p__('nav', 'Users'), 'users');
        $r->item('admin.accounts', $item);

        $item = new Item('/admin/workspaces', p__('nav', 'Workspaces'), 'building');
        $r->item('admin.accounts', $item);


        $item = new Item('/admin/plugins', p__('nav', 'Plugins'), 'puzzle');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/themes', p__('nav', 'Themes'), 'palette');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/settings', p__('nav', 'Settings'), 'settings');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/status', p__('nav', 'Status'), 'broadcast');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/update', p__('nav', 'Update'), 'refresh');
        $r->item('admin.platform', $item);
    }
}
