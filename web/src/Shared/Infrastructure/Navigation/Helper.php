<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Navigation;

use Application;

class Helper
{
    public function __construct(
        private Application $app
    ) {
    }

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

        $item = new Item('/app/account', p__('nav', 'Account'), 'user-circle');
        $item->description = p__('nav', 'Your name and contact details');
        $r->item('app.settings_nav.account', $item);

        $item = new Item('/app/company', p__('nav', 'Overview'), 'building');
        $item->description = p__('nav', 'Company name, owner and removal');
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

        $item = new Item('/admin/models', p__('nav', 'Models'), 'cpu');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/settings', p__('nav', 'Settings'), 'settings');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/status', p__('nav', 'Status'), 'broadcast');
        $r->item('admin.platform', $item);
    }
}
