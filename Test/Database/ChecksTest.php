<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Database;

/**
 * What each shipped check counts. The clock is fixed at 2026-12-24 12:00 UTC,
 * so the default window starts at 2026-12-23 12:00.
 */
class ChecksTest extends DatabaseTestCase
{
    use Seeds;

    public function testAccountsCreatedCountsTheWindowAndFindsTheBusiestHour(): void
    {
        $this->customer(1, '2026-12-22 10:00:00');
        $this->customer(2, '2026-12-24 09:05:00');
        $this->customer(3, '2026-12-24 09:30:00');
        $this->customer(4, '2026-12-24 11:10:00');

        $check = $this->check('accounts-created');

        $this->assertFalse($check['snapshot']);
        $this->assertSame(3, $check['count']);
        $this->assertSame([2, 3, 4], $check['ids']);
        $this->assertFalse($check['ids_truncated']);
        $this->assertSame(['busiest_hour' => '2026-12-24 09:00', 'busiest_hour_count' => 2], $check['meta']);

        $this->assertSame([4], $this->check('accounts-created', '2h')['ids']);
        $this->assertSame(4, $this->check('accounts-created', '7d')['count']);
    }

    public function testAccountsCreatedWithNothingInTheWindow(): void
    {
        $this->customer(1, '2026-12-22 10:00:00');

        $check = $this->check('accounts-created');

        $this->assertSame(0, $check['count']);
        $this->assertSame([], $check['ids']);
        $this->assertSame(['busiest_hour' => null, 'busiest_hour_count' => 0], $check['meta']);
    }

    public function testAdminUsersSnapshot(): void
    {
        $this->role(1);
        $this->role(2);
        $this->admin(1, '2026-01-01 00:00:00');
        $this->admin(2, '2026-12-24 10:00:00');
        $this->admin(3, '2026-06-01 00:00:00', '2026-12-24 11:00:00', false);
        $this->admin(4, '2026-06-01 00:00:00');
        $this->assign(10, 1, 1);
        $this->assign(11, 2, 1);
        $this->assign(12, 3, 2);
        $this->rule(1, 'Magento_Backend::all');
        $this->twoFactor(1);
        $this->twoFactor(4, null);

        $check = $this->check('admin-users');

        $this->assertTrue($check['snapshot']);
        $this->assertSame(4, $check['count']);
        $this->assertSame([1, 2, 3, 4], $check['ids']);
        $this->assertSame(3, $check['meta']['active']);
        // Role 0 is "no role".
        $this->assertSame(['0' => 1, '1' => 2, '2' => 1], $check['meta']['role_counts']);
        $this->assertSame(2, $check['meta']['roles']);
        $this->assertSame(hash('sha256', '1:1,2:1,3:2,4:0'), $check['meta']['hash']);
        $this->assertSame(hash('sha256', "1\tMagento_Backend::all\tallow\n"), $check['meta']['rules_hash']);
        $this->assertSame([2], $check['meta']['created_in_window']);
        $this->assertSame([2, 3], $check['meta']['modified_in_window']);
        $this->assertSame([
            'module_enabled' => true,
            'tables_present' => true,
            // Active users only: 2 has no row, 4 has a row with no configuration. 3 is inactive.
            'without_config' => 2,
            'without_config_ids' => [2, 4],
        ], $check['meta']['two_factor']);
    }

    public function testAdminUsersHashChangesWithARoleOrARule(): void
    {
        $this->role(1);
        $this->role(2);
        $this->admin(1, '2026-01-01 00:00:00');
        $this->assign(10, 1, 1);
        $this->rule(1, 'Magento_Sales::sales');
        $before = $this->check('admin-users')['meta'];

        self::$admin->exec('UPDATE authorization_role SET parent_id = 2 WHERE role_id = 10');
        $moved = $this->check('admin-users')['meta'];
        $this->assertNotSame($before['hash'], $moved['hash']);
        $this->assertSame($before['rules_hash'], $moved['rules_hash']);

        $this->rule(2, 'Magento_Backend::all');
        $widened = $this->check('admin-users')['meta'];
        $this->assertSame($moved['hash'], $widened['hash']);
        $this->assertNotSame($moved['rules_hash'], $widened['rules_hash']);
    }

    public function testAdminUsersWithTwoFactorSwitchedOffOrNotInstalled(): void
    {
        $this->admin(1, '2026-01-01 00:00:00');
        $this->enabledModules = [];

        $this->assertFalse($this->check('admin-users')['meta']['two_factor']['module_enabled']);

        self::$admin->exec('RENAME TABLE tfa_user_config TO tfa_user_config_away');
        try {
            $this->assertSame([
                'module_enabled' => false,
                'tables_present' => false,
                'without_config' => null,
                'without_config_ids' => [],
            ], $this->check('admin-users')['meta']['two_factor']);
        } finally {
            self::$admin->exec('RENAME TABLE tfa_user_config_away TO tfa_user_config');
        }
    }

    public function testAdminCreatedInTheWindow(): void
    {
        $this->admin(1, '2026-01-01 00:00:00');
        $this->admin(2, '2026-12-24 10:00:00');
        $this->admin(3, '2026-12-23 13:00:00', null, false);

        $check = $this->check('admin-created');

        $this->assertFalse($check['snapshot']);
        $this->assertSame(2, $check['count']);
        $this->assertSame([2, 3], $check['ids']);
        $this->assertSame(['active' => 1], $check['meta']);
        $this->assertSame([], $this->check('admin-created', '1h')['ids']);
    }

    public function testIntegrationsSnapshot(): void
    {
        $this->integration(1, 1, '2026-01-01 00:00:00');
        $this->integration(2, 0, '2026-01-01 00:00:00');
        $this->integration(3, 1, '2026-12-24 11:00:00');
        $this->integration(4, 1, '2026-01-01 00:00:00', '2026-12-24 11:30:00');
        $this->token(1, '2026-01-01 00:00:00');
        $this->token(2, '2026-12-01 00:00:00', 1);
        $this->token(3, '2026-12-24 11:00:00', 1);
        $this->token(4, '2026-12-24 11:05:00', 2);
        $this->token(5, '2026-12-24 11:00:00', null, 9);

        $check = $this->check('integrations');

        $this->assertTrue($check['snapshot']);
        $this->assertSame(4, $check['count']);
        $this->assertSame([1, 3, 4], $check['ids']);
        $this->assertSame([
            'active' => 3,
            'hash' => hash('sha256', '1:1,2:0,3:1,4:1'),
            'changed_in_window' => [3, 4],
            'oauth_tokens' => 5,
            'oauth_tokens_admin' => 3,
            'oauth_tokens_customer' => 1,
            'oauth_tokens_integration' => 1,
            'admin_tokens_in_window' => 2,
            'admin_token_ids' => [3, 4],
        ], $check['meta']);
    }

    public function testOrdersPaidUnpaid(): void
    {
        $in = '2026-12-24 11:00:00';
        $this->scopeConfig->flags = ['payment/checkmo/active' => true, 'payment/checkmo/active@2' => false];

        // 1: paid in full by card. Fine.
        $this->order(1, 'processing', 50.0, 50.0, $in);
        $this->payment(1, 'cardgateway');
        // 2: nothing to pay, with a coupon.
        $this->order(2, 'processing', 0.0, 0.0, $in, ['coupon_code' => 'SECRETCOUPON50']);
        $this->payment(2, 'free');
        // 3: complete with no payment record at all.
        $this->order(3, 'complete', 40.0, 40.0, $in);
        // 4: complete with nothing paid and nothing authorised.
        $this->order(4, 'complete', 60.0, null, $in);
        $this->payment(4, 'cardgateway');
        // 5: processing, authorised in full and not yet captured.
        $this->order(5, 'processing', 70.0, null, $in);
        $this->payment(5, 'cardgateway', 70.0);
        // 6: a real total on the free method.
        $this->order(6, 'processing', 30.0, 30.0, $in, ['coupon_code' => 'SECRETCOUPON50']);
        $this->payment(6, 'free');
        // 7: cheque where cheques are switched on. Fine.
        $this->order(7, 'processing', 20.0, 20.0, $in);
        $this->payment(7, 'checkmo');
        // 8: cheque on a store where cheques are switched off.
        $this->order(8, 'processing', 20.0, 20.0, $in, ['store_id' => 2]);
        $this->payment(8, 'checkmo');
        // 9: a penny short is rounding. Fine.
        $this->order(9, 'complete', 10.0, 9.99, $in);
        $this->payment(9, 'cardgateway');
        // 10: still pending payment, so not looked at.
        $this->order(10, 'new', 0.0, null, $in);
        // 11: bad, but last touched before the window.
        $this->order(11, 'complete', 0.0, 0.0, '2026-12-22 10:00:00');
        // 12: two pence short.
        $this->order(12, 'complete', 10.0, 9.98, $in);
        $this->payment(12, 'cardgateway');

        $check = $this->check('orders-paid-unpaid');

        $this->assertFalse($check['snapshot']);
        $this->assertSame(7, $check['count']);
        $this->assertSame([2, 3, 4, 5, 6, 8, 12], $check['ids']);
        $this->assertSame([
            'examined' => 10,
            'zero_total' => 1,
            'no_payment' => 1,
            'underpaid' => 3,
            'underpaid_authorised' => 1,
            'unexpected_method' => 2,
            'flagged_with_coupon' => 2,
        ], $check['meta']);

        // A wider window brings order 11 in.
        $this->assertSame([2, 3, 4, 5, 6, 8, 11, 12], $this->check('orders-paid-unpaid', '7d')['ids']);
    }

    public function testOrdersOnAnOfflineMethodThatIsSwitchedOffEverywhere(): void
    {
        $this->order(1, 'processing', 20.0, 20.0, '2026-12-24 11:00:00');
        $this->payment(1, 'checkmo');
        $this->order(2, 'processing', 20.0, 20.0, '2026-12-24 11:00:00', ['store_id' => null]);
        $this->payment(2, 'checkmo');

        $check = $this->check('orders-paid-unpaid');

        $this->assertSame([1, 2], $check['ids']);
        $this->assertSame(2, $check['meta']['unexpected_method']);
    }

    public function testRefunds(): void
    {
        $this->creditMemo(1, 100, 25.5, '2026-12-24 10:00:00');
        $this->creditMemo(2, 100, 10.25, '2026-12-24 11:00:00');
        $this->creditMemo(3, 101, 99.99, '2026-12-23 13:00:00');
        $this->creditMemo(4, 102, 500.0, '2026-12-22 10:00:00');

        $check = $this->check('refunds');

        $this->assertFalse($check['snapshot']);
        $this->assertSame(3, $check['count']);
        $this->assertSame([100, 101], $check['ids']);
        $this->assertSame(['orders' => 2, 'base_total' => 135.74, 'largest_base_total' => 99.99], $check['meta']);

        $none = $this->check('refunds', '30m');
        $this->assertSame(0, $none['count']);
        $this->assertSame(['orders' => 0, 'base_total' => 0, 'largest_base_total' => 0], $none['meta']);
    }

    public function testCouponRedemptions(): void
    {
        $in = '2026-12-24 11:00:00';
        $this->coupon(1, 7, 'SECRETCOUPON50');
        $this->coupon(2, 7, 'SECRETCOUPON50-B');
        $this->coupon(3, 3, 'WELCOME');
        foreach ([1 => 'SECRETCOUPON50', 2 => 'SECRETCOUPON50-B', 3 => 'secretcoupon50', 4 => 'WELCOME', 5 => 'DELETED-SINCE', 6 => null, 7 => ''] as $id => $code) {
            $this->order($id, 'new', 20.0, null, $in, ['coupon_code' => $code]);
        }
        $this->order(8, 'complete', 20.0, 20.0, '2026-12-22 10:00:00', ['coupon_code' => 'WELCOME']);

        $check = $this->check('coupon-redemptions');

        $this->assertFalse($check['snapshot']);
        $this->assertSame(5, $check['count']);
        $this->assertSame([1, 2, 3, 4, 5], $check['ids']);
        $this->assertSame([
            'distinct_rules' => 2,
            'rule_ids' => [3, 7],
            'top_rule_id' => 7,
            'top_rule_count' => 3,
            'unmatched' => 1,
        ], $check['meta']);

        $none = $this->check('coupon-redemptions', '5m');
        $this->assertSame(0, $none['count']);
        $this->assertSame(
            ['distinct_rules' => 0, 'rule_ids' => [], 'top_rule_id' => null, 'top_rule_count' => 0, 'unmatched' => 0],
            $none['meta']
        );
    }

    public function testConfigIntegrity(): void
    {
        $url = 'https://shop.example-store.invalid/';
        $this->config(1, 'web/secure/base_url', $url);
        $this->config(2, 'web/secure/base_url', 'https://second.example-store.invalid/', 'stores', 2);
        $this->config(3, 'web/unsecure/base_url', $url);
        $this->config(4, 'design/head/includes', '<SCRIPT src="https://evil-skimmer.invalid/a.js"></script>', 'default', 0, '2026-12-24 11:00:00');
        $this->config(5, 'admin/url/custom', null);
        $this->config(6, 'dev/template/allow_symlink', '1');
        $this->config(7, 'sales_email/order/copy_to', 'accounts-copy@owner-mail.invalid');
        $this->config(8, 'sales_email/invoice/copy_to', 'accounts-copy@owner-mail.invalid', 'websites', 1);
        $this->config(9, 'payment/checkmo/active', '1');
        $this->config(10, 'payment/checkmo/active', '0', 'stores', 2);
        $this->config(11, 'payment/banktransfer/active', '1');
        $this->config(12, 'payment/free/active', '0');
        $this->config(13, 'general/store_information/name', 'x = eval(atob("ZXZpbA=="))');
        $this->config(14, 'some/module/template', '<?php echo base64_decode($_POST["z"]); ?>', 'default', 0, '2026-12-24 11:30:00');
        $this->config(15, 'catalog/seo/title_separator', '-');
        $this->cmsBlock(1, '<script>document.write(1)</script>', '2026-12-24 11:00:00');
        $this->cmsBlock(2, '<script>old()</script>', '2026-12-01 00:00:00');
        $this->cmsBlock(3, '<p>No script here</p>', '2026-12-24 11:00:00');
        $this->cmsPage(5, '<p>Hello</p><ScRiPt src="//evil-skimmer.invalid/c.js"></script>', '2026-12-24 11:00:00');

        $check = $this->check('config-integrity');

        $this->assertTrue($check['snapshot']);
        $this->assertSame(3, $check['count']);
        $this->assertSame([4, 13, 14], $check['ids']);
        $this->assertSame(['script' => 1, 'eval' => 1, 'base64_decode' => 1], $check['meta']['markers']);
        $this->assertSame(15, $check['meta']['rows']);
        $this->assertSame([4, 14], $check['meta']['changed_in_window']);
        $this->assertSame([
            'admin/url/custom' => ['default:0' => 'null'],
            'design/head/includes' => ['default:0' => hash('sha256', '<SCRIPT src="https://evil-skimmer.invalid/a.js"></script>')],
            'dev/template/allow_symlink' => ['default:0' => hash('sha256', '1')],
            'web/secure/base_url' => [
                'default:0' => hash('sha256', $url),
                'stores:2' => hash('sha256', 'https://second.example-store.invalid/'),
            ],
            'web/unsecure/base_url' => ['default:0' => hash('sha256', $url)],
        ], $check['meta']['hashes']);
        $this->assertSame([
            'sales_email/invoice/copy_to' => ['websites:1' => hash('sha256', 'accounts-copy@owner-mail.invalid')],
            'sales_email/order/copy_to' => ['default:0' => hash('sha256', 'accounts-copy@owner-mail.invalid')],
        ], $check['meta']['copy_to_hashes']);
        $this->assertSame(2, $check['meta']['payment_methods_active']);
        $this->assertSame(64, strlen($check['meta']['payment_methods_hash']));
        $this->assertSame(['count' => 1, 'ids' => [1]], $check['meta']['cms_blocks_with_script']);
        $this->assertSame(['count' => 1, 'ids' => [5]], $check['meta']['cms_pages_with_script']);

        // Switching a payment method on changes the hash and the count.
        self::$admin->exec("UPDATE core_config_data SET value = '1' WHERE config_id = 12");
        $after = $this->check('config-integrity')['meta'];
        $this->assertSame(3, $after['payment_methods_active']);
        $this->assertNotSame($check['meta']['payment_methods_hash'], $after['payment_methods_hash']);

        // A changed base URL changes only its own hash.
        self::$admin->exec("UPDATE core_config_data SET value = 'https://evil-skimmer.invalid/' WHERE config_id = 1");
        $changed = $this->check('config-integrity')['meta']['hashes'];
        $this->assertNotSame($check['meta']['hashes']['web/secure/base_url']['default:0'], $changed['web/secure/base_url']['default:0']);
        $this->assertSame($check['meta']['hashes']['web/secure/base_url']['stores:2'], $changed['web/secure/base_url']['stores:2']);
    }

    public function testConfigIntegrityNeverUsesStoredTextAsAKey(): void
    {
        $this->config(1, 'sales_email/Zebedee Quillfeather/copy_to', 'accounts-copy@owner-mail.invalid');
        $this->config(2, 'web/secure/base_url', 'https://shop.example-store.invalid/', 'Zebedee', 3);

        $meta = $this->check('config-integrity')['meta'];

        $this->assertSame(['other'], array_keys($meta['copy_to_hashes']));
        $this->assertSame(['other:3'], array_keys($meta['hashes']['web/secure/base_url']));
    }

    public function testCronIntegrity(): void
    {
        $this->cron('indexer_reindex_all_invalid', '2026-12-24 11:00:00');
        $this->cron('indexer_reindex_all_invalid', '2026-12-24 11:01:00');
        $this->cron('sales_clean_orders', '2026-12-24 00:00:00', 'error');
        $this->cron('yesterdays_job', '2026-12-23 11:59:00');
        $this->cron('pending_job', '2026-12-24 12:10:00', 'pending');
        $this->config(1, 'crontab/default/jobs/attacker_job_code/run/model', 'Backdoor\\Cron\\Runner::execute');
        $this->config(2, 'crontab/default/jobs/attacker_job_code/schedule/cron_expr', '* * * * *');
        $this->config(3, 'web/secure/base_url', 'https://shop.example-store.invalid/');

        // The look-back is always one day, whatever the window.
        foreach (['24h', '5m', '7d'] as $since) {
            $check = $this->check('cron-integrity', $since);

            $this->assertTrue($check['snapshot']);
            $this->assertSame(3, $check['count']);
            $this->assertSame([], $check['ids']);
            $this->assertSame(hash('sha256', "indexer_reindex_all_invalid\npending_job\nsales_clean_orders"), $check['meta']['hash']);
            $this->assertSame(2, $check['meta']['config_defined']);
            $this->assertSame([1, 2], $check['meta']['config_defined_ids']);
            $this->assertSame(64, strlen($check['meta']['config_defined_hash']));
        }

        $this->cron('attacker_job_code', '2026-12-24 11:59:00');
        $after = $this->check('cron-integrity');
        $this->assertSame(4, $after['count']);
        $this->assertNotSame($check['meta']['hash'], $after['meta']['hash']);
        $this->assertSame($check['meta']['config_defined_hash'], $after['meta']['config_defined_hash']);
    }
}
