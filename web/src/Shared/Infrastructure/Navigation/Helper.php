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

        $r->section('app.primary');

        // Settings sections. Rendered by the settings sidebar and by the
        // settings index page, so every item carries a description: the
        // sidebar shows only the label, the index cards show both.
        $r->section('app.settings_nav.account', p__('nav', 'Account'));
        $r->section('app.settings_nav.workspace', p__('nav', 'Workspace'));

        $item = new Item('/app/settings/account', p__('nav', 'Account'), 'user-circle');
        $item->description = p__('nav', 'Your name and contact details');
        $r->item('app.settings_nav.account', $item);

        $item = new Item('/app/settings/security', p__('nav', 'Security'), 'lock');
        $item->description = p__('nav', 'Email, password and account removal');
        $r->item('app.settings_nav.account', $item);

        $item = new Item('/app/account', p__('nav', 'Sign-in methods'), 'user-shield');
        $item->description = p__('nav', 'Sign-in methods linked to your account');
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

        $item = new Item('/app/workspace', p__('nav', 'Overview'), 'building');
        $item->description = p__('nav', 'Workspace name, team and removal');
        $r->item('app.settings_nav.workspace', $item);

        $item = new Item('/app/billing', p__('nav', 'Billing'), 'credit-card');
        $item->description = p__('nav', 'Plan and invoices');
        $r->item('app.settings_nav.workspace', $item);

        // Admin sections
        $r->section('admin.primary');
        $r->section('admin.billing', p__('nav', 'Billing'), true);
        $r->section('admin.accounts', p__('nav', 'Accounts'), true);
        $r->section('admin.platform', p__('nav', 'Platform'), true);

        $item = new Item('/admin', p__('nav', 'Dashboard'), 'home');
        $r->item('admin.primary', $item);

        $item = new Item('/admin/plans', p__('nav', 'Plans'), 'box');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/orders', p__('nav', 'Orders'), 'coins');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/subscriptions', p__('nav', 'Subscriptions'), 'refresh');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/coupons', p__('nav', 'Coupons'), 'rosette-discount');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/users', p__('nav', 'Users'), 'users');
        $r->item('admin.accounts', $item);

        $item = new Item('/admin/workspaces', p__('nav', 'Workspaces'), 'building');
        $r->item('admin.accounts', $item);

        $item = new Item('/admin/settings', p__('nav', 'Settings'), 'settings');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/status', p__('nav', 'Status'), 'broadcast');
        $r->item('admin.platform', $item);
    }
}
