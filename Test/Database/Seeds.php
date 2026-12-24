<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Database;

/**
 * Rows for the tests. Every free-text column is filled with something
 * distinctive from PERSONAL so a test can prove none of it reaches the output.
 */
trait Seeds
{
    /** Text that must never appear in any output. */
    protected const PERSONAL = [
        'Zebedee',
        'Quillfeather',
        'zebedee.quillfeather@customer-mail.invalid',
        'wilhelmina.admin@staff-mail.invalid',
        'wilhelmina',
        'Thistlewood',
        '$2y$10$abcdefghijklmnopqrstuuJ3xQ7Yb1dT0aV9kZ8mW2nE4rC6sO5pG',
        'SECRETCOUPON50',
        'https://shop.example-store.invalid/',
        'accounts-copy@owner-mail.invalid',
        'tok3nvalue0123456789abcdefghijk',
        's3cretvalue0123456789abcdefghijk',
        'Warehouse Sync Integration',
        'evil-skimmer.invalid',
        'Senior Buyers',
        'attacker_job_code',
        'Backdoor\\Cron\\Runner',
        'dG90cHNlY3JldA',
    ];

    protected function customer(int $id, string $createdAt): void
    {
        $this->seed('customer_entity', [
            'entity_id' => $id,
            'website_id' => 1,
            'email' => $id === 1 ? 'zebedee.quillfeather@customer-mail.invalid' : "zebedee.quillfeather+{$id}@customer-mail.invalid",
            'group_id' => 1,
            'store_id' => 1,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
            'firstname' => 'Zebedee',
            'lastname' => 'Quillfeather',
            'password_hash' => '$2y$10$abcdefghijklmnopqrstuuJ3xQ7Yb1dT0aV9kZ8mW2nE4rC6sO5pG',
        ]);
    }

    protected function admin(int $id, string $created, ?string $modified = null, bool $active = true): void
    {
        $this->seed('admin_user', [
            'user_id' => $id,
            'firstname' => 'Wilhelmina',
            'lastname' => 'Thistlewood',
            'email' => $id === 1 ? 'wilhelmina.admin@staff-mail.invalid' : "wilhelmina.admin+{$id}@staff-mail.invalid",
            'username' => "wilhelmina{$id}",
            'password' => '$2y$10$abcdefghijklmnopqrstuuJ3xQ7Yb1dT0aV9kZ8mW2nE4rC6sO5pG',
            'created' => $created,
            'modified' => $modified ?? $created,
            'is_active' => $active ? 1 : 0,
        ]);
    }

    /** A role (group) that admin users can be given. */
    protected function role(int $roleId): void
    {
        $this->seed('authorization_role', [
            'role_id' => $roleId,
            'parent_id' => 0,
            'tree_level' => 1,
            'role_type' => 'G',
            'user_id' => 0,
            'user_type' => '2',
            'role_name' => 'Senior Buyers',
        ]);
    }

    /** Give an admin user a role: Magento stores this as a child row of the role. */
    protected function assign(int $rowId, int $userId, int $roleId): void
    {
        $this->seed('authorization_role', [
            'role_id' => $rowId,
            'parent_id' => $roleId,
            'tree_level' => 2,
            'role_type' => 'U',
            'user_id' => $userId,
            'user_type' => '2',
            'role_name' => 'wilhelmina',
        ]);
    }

    protected function rule(int $roleId, string $resource, string $permission = 'allow'): void
    {
        $this->seed('authorization_rule', ['role_id' => $roleId, 'resource_id' => $resource, 'permission' => $permission]);
    }

    protected function twoFactor(int $userId, ?string $config = '{"google":{"secret":"dG90cHNlY3JldA"}}'): void
    {
        $this->seed('tfa_user_config', [
            'user_id' => $userId,
            'encoded_providers' => '["google"]',
            'encoded_config' => $config,
            'default_provider' => 'google',
        ]);
    }

    protected function integration(int $id, int $status, string $createdAt, ?string $updatedAt = null): void
    {
        $this->seed('integration', [
            'integration_id' => $id,
            'name' => 'Warehouse Sync Integration ' . $id,
            'email' => 'accounts-copy@owner-mail.invalid',
            'endpoint' => 'https://evil-skimmer.invalid/hook',
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt ?? $createdAt,
        ]);
    }

    protected function token(int $id, string $createdAt, ?int $adminId = null, ?int $customerId = null): void
    {
        $this->seed('oauth_token', [
            'entity_id' => $id,
            'admin_id' => $adminId,
            'customer_id' => $customerId,
            'type' => 'access',
            'token' => 'tok3nvalue0123456789abcdefghijk' . $id,
            'secret' => 's3cretvalue0123456789abcdefghijk' . $id,
            'callback_url' => 'https://evil-skimmer.invalid/cb',
            'user_type' => $adminId !== null ? 2 : ($customerId !== null ? 3 : 1),
            'created_at' => $createdAt,
        ]);
    }

    /**
     * @param array<string, mixed> $with Any other sales_order columns.
     */
    protected function order(int $id, string $state, float $grandTotal, ?float $totalPaid, string $updatedAt, array $with = []): void
    {
        $this->seed('sales_order', $with + [
            'entity_id' => $id,
            'state' => $state,
            'status' => $state,
            'store_id' => 1,
            'grand_total' => $grandTotal,
            'base_grand_total' => $grandTotal,
            'total_paid' => $totalPaid,
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
            'customer_email' => 'zebedee.quillfeather@customer-mail.invalid',
            'customer_firstname' => 'Zebedee',
            'customer_lastname' => 'Quillfeather',
        ]);
    }

    protected function payment(int $orderId, string $method, ?float $authorised = null): void
    {
        $this->seed('sales_order_payment', [
            'parent_id' => $orderId,
            'method' => $method,
            'amount_authorized' => $authorised,
            'cc_owner' => 'Zebedee Quillfeather',
        ]);
    }

    protected function creditMemo(int $id, int $orderId, float $baseTotal, string $createdAt): void
    {
        $this->seed('sales_creditmemo', [
            'entity_id' => $id,
            'order_id' => $orderId,
            'store_id' => 1,
            'base_grand_total' => $baseTotal,
            'grand_total' => $baseTotal,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
            'customer_note' => 'Refund for Zebedee Quillfeather',
        ]);
    }

    protected function coupon(int $couponId, int $ruleId, string $code): void
    {
        $this->seed('salesrule_coupon', ['coupon_id' => $couponId, 'rule_id' => $ruleId, 'code' => $code]);
    }

    protected function config(int $id, string $path, ?string $value, string $scope = 'default', int $scopeId = 0, string $updatedAt = '2026-01-01 00:00:00'): void
    {
        $this->seed('core_config_data', [
            'config_id' => $id,
            'scope' => $scope,
            'scope_id' => $scopeId,
            'path' => $path,
            'value' => $value,
            'updated_at' => $updatedAt,
        ]);
    }

    protected function cmsBlock(int $id, string $content, string $updatedAt): void
    {
        $this->seed('cms_block', [
            'block_id' => $id,
            'title' => 'Footer for Quillfeather',
            'identifier' => "block-{$id}",
            'content' => $content,
            'creation_time' => '2026-01-01 00:00:00',
            'update_time' => $updatedAt,
        ]);
    }

    protected function cmsPage(int $id, string $content, string $updatedAt): void
    {
        $this->seed('cms_page', [
            'page_id' => $id,
            'title' => 'About Quillfeather',
            'identifier' => "page-{$id}",
            'content' => $content,
            'creation_time' => '2026-01-01 00:00:00',
            'update_time' => $updatedAt,
        ]);
    }

    protected function cron(string $jobCode, string $scheduledAt, string $status = 'success'): void
    {
        $this->seed('cron_schedule', [
            'job_code' => $jobCode,
            'status' => $status,
            'messages' => $status === 'error' ? 'Failed for Zebedee Quillfeather' : null,
            'created_at' => $scheduledAt,
            'scheduled_at' => $scheduledAt,
        ]);
    }
}
