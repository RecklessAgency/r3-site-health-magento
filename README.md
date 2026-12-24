# R3 site health for Magento 2

Read-only application checks that the R3 server agent runs on demand (DT-383). The agent never gets database access: it runs this command, which uses Magento's own database connection, and reads the JSON it prints.

This is the Magento 2 version of `reckless/r3-site-health` (Laravel and Statamic) and prints the same shape. For Magento Open Source 2.4.4 and later, PHP 8.1 and later.

The module adds one console command and nothing else: no setup scripts, no tables, no admin screens, no storefront code, no cron jobs.

## Install

With Composer:

```bash
composer require reckless/module-site-health
bin/magento module:enable Reckless_SiteHealth
bin/magento setup:upgrade
bin/magento setup:di:compile   # production mode only
```

While the package is not on Packagist, add the repository to the project's `composer.json` first:

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/RecklessAgency/r3-site-health-magento" }]
```

Or copy the repository into `app/code/Reckless/SiteHealth` (so that `app/code/Reckless/SiteHealth/registration.php` exists) and run the same three `bin/magento` commands.

Either way the change belongs in the project's repository and goes out with a normal deploy. `module:enable` adds one line to `app/etc/config.php`; `setup:upgrade` only registers the module, because it has no schema or data to install.

## Use

```bash
bin/magento r3:health                                  # every check, last 24 hours
bin/magento r3:health --check=accounts-created --since=2h
bin/magento r3:health --check=refunds --check=coupon-redemptions --since=7d
bin/magento r3:health --list
```

`--since` takes minutes, hours or days (`30m`, `2h`, `7d`), between 5 minutes and 7 days. The default is `24h`.

Standard output is always exactly one line of JSON. Exit code 0 means the command ran; exit code 2 means a bad window or an unknown check, with `{"error": "invalid --since"}` or `{"error": "unknown check"}` in the JSON and the same words on standard error.

```json
{
  "schema": 1,
  "package": { "name": "reckless/module-site-health", "version": "0.1.0" },
  "generated_at": "2026-12-24T12:00:00+00:00",
  "since": "2026-12-23T12:00:00+00:00",
  "checks": {
    "accounts-created": {
      "count": 3,
      "snapshot": false,
      "ids": [2, 3, 4],
      "ids_truncated": false,
      "meta": { "busiest_hour": "2026-12-24 09:00", "busiest_hour_count": 2 }
    },
    "refunds": { "error": "PDOException" },
    "integrations": { "skipped": "integration tables not found" }
  }
}
```

Each check is one of three things:

| Shape | Meaning |
|---|---|
| `count`, `snapshot`, `ids`, `ids_truncated`, `meta` | The check ran. `count` is exact. `ids` holds at most 200 IDs, and `ids_truncated` says when there were more. |
| `error` | The check threw. The value is the exception's class name only, because messages can echo data. The other checks still run. |
| `skipped` | The check cannot run on this install, for example because its tables do not exist. The value is a fixed phrase from the code. |

`snapshot: true` means the check reports the current state and not what happened in the window. The agent compares a snapshot with the previous day's.

Every time in the output is UTC, which is how Magento stores them.

## What it never does

- **It never writes.** Each check runs inside its own `START TRANSACTION READ ONLY` on Magento's default connection, and that transaction is always rolled back. The database server itself refuses any insert, update, delete or schema change inside it, whatever a check tries. The shipped checks send select statements only, with every value bound.
- **It never returns personal data or stored text.** Output is counts, IDs, hashes and small numeric facts: no names, emails, addresses, password hashes, tokens, order contents, coupon codes, role names, cron job codes or configuration values.
- **It never changes the application.** No saves, no reindexing, no cron runs, no area emulation, no session. Table checks ask `information_schema`, so no table description is cached.

Two limits to know about:

- When something else already holds a transaction on the connection (an integration test, for example), a read-only transaction cannot be started inside it. The command then uses a savepoint that is always rolled back, which undoes any write but does not make the server refuse it.
- The guarantee covers Magento's default connection. A project check that opens another connection is outside it.

## Built-in checks

| Check | Kind | What it reports |
|---|---|---|
| `accounts-created` | window | Customer accounts created, and the busiest hour |
| `admin-users` | snapshot | Admin users, role assignments and two-factor coverage |
| `admin-created` | window | Admin users created |
| `integrations` | snapshot | Integrations and OAuth token counts, and admin tokens issued in the window |
| `orders-paid-unpaid` | window | Orders counted as paid without the money to show for it |
| `refunds` | window | Credit memos, their base currency total and the orders refunded |
| `coupon-redemptions` | window | Orders placed with a coupon, by cart price rule |
| `config-integrity` | snapshot | Hashes of security-sensitive configuration; rows and CMS content holding script or encoded code |
| `cron-integrity` | snapshot | Cron job codes scheduled in the last day, and cron jobs defined in stored configuration |

### accounts-created

`customer_entity` rows created in the window.

- `count`, `ids`: the customers.
- `meta.busiest_hour`, `meta.busiest_hour_count`: the hour with the most new accounts (`YYYY-MM-DD HH:00`), or `null` and `0`.

### admin-users

Every `admin_user` row.

- `count`, `ids`: all admin users.
- `meta.active`: how many can sign in.
- `meta.hash`: sha256 over the sorted `user:role` pairs from `authorization_role`. It changes when a user is added or removed, or moves to another role. A user with no role counts as role 0.
- `meta.role_counts`: users per role ID.
- `meta.roles`: how many roles exist.
- `meta.rules_hash`: sha256 over `authorization_rule`. It changes when what any role may do changes.
- `meta.created_in_window`, `meta.modified_in_window`: user IDs. `modified` moves on any change to the row, which includes each sign-in.
- `meta.two_factor.module_enabled`: whether `Magento_TwoFactorAuth` is enabled.
- `meta.two_factor.tables_present`: whether `tfa_user_config` exists.
- `meta.two_factor.without_config`, `meta.two_factor.without_config_ids`: active admin users with no stored second factor, or `null` when the table is missing. The configuration itself is never read.

### admin-created

`admin_user` rows created in the window: `count`, `ids`, and `meta.active` for how many of them can sign in.

### integrations

- `count`: all rows in `integration`. `ids`: the active ones.
- `meta.active`, and `meta.hash`: sha256 over the sorted `id:status` pairs.
- `meta.changed_in_window`: integrations created or updated in the window.
- `meta.oauth_tokens`, split into `oauth_tokens_admin`, `oauth_tokens_customer` and `oauth_tokens_integration`.
- `meta.admin_tokens_in_window`, `meta.admin_token_ids`: `oauth_token` rows issued to an admin user in the window. Token values are never read.

From Magento 2.4.4 the web API issues admin and customer tokens as JWTs, which are not stored, so on a default install the token counts cover integration tokens and anything still using stored tokens.

### orders-paid-unpaid

Magento keeps no time for a change of state, so "moved to processing or complete in the window" means the `sales_order` row was updated in the window and is in one of those states now. An older order that is edited in the window is looked at again.

An order is flagged when any of these is true:

| `meta` count | Rule |
|---|---|
| `zero_total` | `grand_total` is 0 or less |
| `no_payment` | No `sales_order_payment` row |
| `underpaid` | `total_paid` is less than `grand_total` minus 0.01 |
| `unexpected_method` | The method is `free` with a total above 0.01, or an offline method (`checkmo`) that is switched off for the order's store |

- `count`, `ids`: the flagged orders.
- `meta.examined`: orders looked at.
- `meta.underpaid_authorised`: the part of `underpaid` where the payment record holds an authorisation for the full total. That is normal for payment methods that capture on shipment, so a site using one will see these every day.
- `meta.flagged_with_coupon`: flagged orders that used a coupon.

A legitimate free order (a 100% coupon, a free sample) is flagged as `zero_total`. Which of these matter is a per-site rule for the agent's thresholds.

The offline methods are a constructor argument, so a project can extend the list in `di.xml`:

```xml
<type name="Reckless\SiteHealth\Model\Check\OrdersPaidUnpaid">
    <arguments>
        <argument name="offlineMethods" xsi:type="array">
            <item name="banktransfer" xsi:type="string">banktransfer</item>
        </argument>
    </arguments>
</type>
```

### refunds

`sales_creditmemo` rows created in the window.

- `count`: credit memos. `ids`: the orders refunded (an order can be refunded more than once).
- `meta.orders`, `meta.base_total`, `meta.largest_base_total`: in the base currency.

### coupon-redemptions

`sales_order` rows created in the window with a coupon.

- `count`, `ids`: the orders.
- `meta.rule_ids`, `meta.distinct_rules`: the cart price rules behind the coupons, found through `salesrule_coupon`.
- `meta.top_rule_id`, `meta.top_rule_count`: the most used rule.
- `meta.unmatched`: orders whose coupon no longer exists.

The coupon code is compared inside the database and never returned.

### config-integrity

Reads `core_config_data`. Values set in `env.php`, `config.php` or a module's XML defaults are files, which the server agent watches itself.

- `count`, `ids`: configuration rows whose value contains `<script`, `eval(` or `base64_decode`, which is where injected card skimmers live. Some are legitimate (an analytics snippet in `design/head/includes`), so the signal is a change from one day to the next.
- `meta.markers`: the count per marker.
- `meta.rows`, and `meta.changed_in_window`: IDs of rows updated in the window.
- `meta.hashes`: a sha256 of the value per path and scope (`default:0`, `websites:1`, `stores:2`) for `web/unsecure/base_url`, `web/secure/base_url`, `design/head/includes`, `design/footer/absolute_footer`, `admin/url/custom`, `admin/security/session_lifetime` and `dev/template/allow_symlink`. A stored null shows as `null`.
- `meta.copy_to_hashes`: the same for every `sales_email/*/copy_to`.
- `meta.payment_methods_active`: how many `payment/*/active` paths are stored as on. `meta.payment_methods_hash`: one sha256 over all of those rows.
- `meta.cms_blocks_with_script`, `meta.cms_pages_with_script`: `count` and `ids` of CMS rows changed in the window whose content contains `<script`.

### cron-integrity

- `count`: distinct job codes in `cron_schedule` scheduled in the last day (always one day, whatever the window). `meta.hash`: sha256 over the sorted codes, so a job nobody recognises shows as a changed hash.
- `meta.config_defined`, `meta.config_defined_hash`, `meta.config_defined_ids`: `core_config_data` rows under `crontab/*/jobs/*`. A cron job can be defined there with no file change, so this is normally short and stable.

Magento clears finished rows from `cron_schedule` after a while (successful ones after 60 minutes by default), so the set of codes seen depends on the time of day and the clean-up settings. Compare like with like: the same time each day.

## Project checks

Business rules that are particular to a site live in the project. Write a class that implements `Reckless\SiteHealth\Api\CheckInterface`:

```php
<?php

declare(strict_types=1);

namespace Acme\Health\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

class GiftCardsIssued implements CheckInterface
{
    public function __construct(private readonly Db $db)
    {
    }

    public function name(): string
    {
        return 'gift-cards-issued';
    }

    public function description(): string
    {
        return 'Gift cards issued in the window.';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTable('acme_giftcard')) {
            return Result::skipped('gift card tables not found');
        }

        $cards = $this->db->table('acme_giftcard');
        $from = Db::utc($since);
        [$ids, $more] = $this->db->ids("SELECT card_id FROM {$cards} WHERE created_at >= ? ORDER BY card_id", [$from]);

        return new Result(
            count: $this->db->int("SELECT COUNT(*) FROM {$cards} WHERE created_at >= ?", [$from]),
            ids: $ids,
            meta: ['base_total' => (float) $this->db->connection()->fetchOne(
                "SELECT COALESCE(SUM(base_amount), 0) FROM {$cards} WHERE created_at >= ?",
                [$from]
            )],
            idsIncomplete: $more,
        );
    }
}
```

Then add it to the check pool in the project module's `etc/di.xml`:

```xml
<type name="Reckless\SiteHealth\Model\CheckPool">
    <arguments>
        <argument name="checks" xsi:type="array">
            <item name="gift-cards-issued" xsi:type="object">Acme\Health\Model\Check\GiftCardsIssued</item>
        </argument>
    </arguments>
</type>
```

The project module should list `Reckless_SiteHealth` in the `<sequence>` of its `module.xml`. The same array switches a built-in check off (`<item name="cron-integrity" xsi:type="null"/>`) or replaces one (an item whose check returns the same name).

Rules for a check:

- read only, through `Reckless\SiteHealth\Model\Db` or the default connection: select statements with bound values
- return counts, IDs and small numeric or status facts, never names, emails, addresses or anything else a visitor or an administrator could have typed
- a name of lower-case letters, digits and hyphens
- pass a short fixed phrase to `Result::skipped()`, never data

The cap on IDs is the `maxIds` constructor argument of `Reckless\SiteHealth\Console\Command\HealthCommand` (200).

## Tests

The tests run the real command and checks through Magento's real MySQL adapter against a real MariaDB or MySQL server in Docker. The tables are created from `Test/fixtures/schema.sql`, which holds the column definitions of a Magento Open Source 2.4.7 install.

```bash
docker compose -f Test/docker-compose.yml run --rm php
docker compose -f Test/docker-compose.yml down -v
```

`PHP_VERSION=8.1` and `DB_IMAGE=mysql:8.0` in front of the first command pick other versions. Magento's framework comes from the public Mage-OS mirror, so no Adobe Commerce Marketplace keys are needed.
