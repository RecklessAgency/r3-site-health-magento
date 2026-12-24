<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Database;

use Reckless\SiteHealth\Model\PackageVersion;
use Reckless\SiteHealth\Test\Support\CommittingCheck;
use Reckless\SiteHealth\Test\Support\FailingCheck;
use Reckless\SiteHealth\Test\Support\FixedCheck;
use Reckless\SiteHealth\Test\Support\QuietlyWritingCheck;
use Reckless\SiteHealth\Test\Support\WritingCheck;

/**
 * The command's contract with the agent: arguments, output shape, exit codes
 * and the read-only and no-personal-data guarantees.
 */
class HealthCommandTest extends DatabaseTestCase
{
    use Seeds;

    private const SHIPPED = [
        'accounts-created',
        'admin-users',
        'admin-created',
        'integrations',
        'orders-paid-unpaid',
        'refunds',
        'coupon-redemptions',
        'config-integrity',
        'cron-integrity',
    ];

    public function testPrintsOneLineOfJsonWithTheEnvelope(): void
    {
        $run = $this->health();

        $this->assertSame(0, $run['exit']);
        $this->assertSame('', $run['stderr']);
        $this->assertSame(1, substr_count($run['stdout'], "\n"));
        $this->assertStringEndsWith("}\n", $run['stdout']);
        $this->assertSame(['schema', 'package', 'generated_at', 'since', 'checks'], array_keys($run['json']));
        $this->assertSame(1, $run['json']['schema']);
        $this->assertSame(['name', 'version'], array_keys($run['json']['package']));
        $this->assertSame(PackageVersion::NAME, $run['json']['package']['name']);
        $this->assertSame('2026-12-24T12:00:00+00:00', $run['json']['generated_at']);
        // The default window is 24 hours.
        $this->assertSame('2026-12-23T12:00:00+00:00', $run['json']['since']);
        $this->assertSame(self::SHIPPED, array_keys($run['json']['checks']));

        foreach ($run['json']['checks'] as $name => $check) {
            $this->assertSame(['count', 'snapshot', 'ids', 'ids_truncated', 'meta'], array_keys($check), $name);
        }
    }

    public function testSnapshotChecksSaySo(): void
    {
        $snapshots = array_keys(array_filter(
            $this->health()['json']['checks'],
            static fn (array $check): bool => $check['snapshot']
        ));

        $this->assertSame(['admin-users', 'integrations', 'config-integrity', 'cron-integrity'], $snapshots);
    }

    public function testSinceMovesTheWindow(): void
    {
        $this->assertSame('2026-12-24T10:00:00+00:00', $this->health(['--since' => '2h'])['json']['since']);
        $this->assertSame('2026-12-24T11:55:00+00:00', $this->health(['--since' => '5m'])['json']['since']);
        $this->assertSame('2026-12-17T12:00:00+00:00', $this->health(['--since' => '7d'])['json']['since']);
    }

    public function testListsChecksWithoutTouchingTheDatabase(): void
    {
        $run = null;
        $statements = $this->statementsDuring(function () use (&$run): void {
            $run = $this->health(['--list' => true]);
        });

        $this->assertSame(0, $run['exit']);
        $this->assertSame(['schema', 'package', 'generated_at', 'checks'], array_keys($run['json']));
        $this->assertSame(self::SHIPPED, array_keys($run['json']['checks']));
        foreach ($run['json']['checks'] as $description) {
            $this->assertIsString($description);
            $this->assertNotSame('', $description);
        }
        $this->assertSame([], $statements);
    }

    public function testListOfNoChecksIsStillAnObject(): void
    {
        $this->assertStringContainsString('"checks":{}', $this->health(['--list' => true], $this->command([]))['stdout']);
        $this->assertStringContainsString('"checks":{}', $this->health([], $this->command([]))['stdout']);
    }

    /**
     * @dataProvider badWindows
     */
    public function testRefusesABadWindow(string $since): void
    {
        $run = null;
        $statements = $this->statementsDuring(function () use (&$run, $since): void {
            $run = $this->health(['--since' => $since]);
        });

        $this->assertSame(2, $run['exit']);
        $this->assertSame("invalid --since\n", $run['stderr']);
        // Standard output is still one line of JSON, which is where the agent reads the reason.
        $this->assertSame(['schema', 'package', 'generated_at', 'error'], array_keys($run['json']));
        $this->assertSame('invalid --since', $run['json']['error']);
        $this->assertSame(1, substr_count($run['stdout'], "\n"));
        // Nothing ran, and the value is not echoed.
        $this->assertSame([], $statements);
        if (strlen($since) > 2) {
            $this->assertStringNotContainsString($since, $run['stdout'] . $run['stderr']);
        }
    }

    public static function badWindows(): array
    {
        return array_map(static fn (string $value): array => [$value], [
            'shell separator' => '1h;id',
            'shell command' => '1h; touch /tmp/x',
            'too short' => '1m',
            'too long' => '8d',
            'weeks' => '2w',
            'empty' => '',
            'upper case' => '24H',
            'trailing newline' => "1h\n",
            'sql' => "1h' OR '1'='1",
            'five digits' => '10000m',
        ]);
    }

    public function testRefusesAnUnknownCheck(): void
    {
        $run = null;
        $statements = $this->statementsDuring(function () use (&$run): void {
            $run = $this->health(['--check' => ['accounts-created', 'nope', '<b>$(id)</b>']]);
        });

        $this->assertSame(2, $run['exit']);
        $this->assertSame("unknown check\n", $run['stderr']);
        $this->assertSame('unknown check', $run['json']['error']);
        // Only names shaped like a check name are echoed.
        $this->assertSame(['nope'], $run['json']['unknown']);
        $this->assertStringNotContainsString('$(id)', $run['stdout'] . $run['stderr']);
        $this->assertArrayNotHasKey('checks', $run['json']);
        $this->assertSame([], $statements);
    }

    public function testRunsOnlyTheChecksAskedFor(): void
    {
        $run = $this->health(['--check' => ['refunds', 'accounts-created']]);

        $this->assertSame(0, $run['exit']);
        $this->assertSame(['accounts-created', 'refunds'], array_keys($run['json']['checks']));
    }

    public function testAThrowingCheckReportsItsClassNameAndTheOthersStillRun(): void
    {
        $this->customer(1, '2026-12-24 11:00:00');

        $checks = ['failing' => new FailingCheck('failing')] + $this->shippedChecks() + ['fixed' => new FixedCheck('fixed')];
        $run = $this->health([], $this->command($checks));

        $this->assertSame(0, $run['exit']);
        $this->assertSame(['error' => 'RuntimeException'], $run['json']['checks']['failing']);
        $this->assertSame(1, $run['json']['checks']['accounts-created']['count']);
        $this->assertSame(3, $run['json']['checks']['fixed']['count']);
        $this->assertCount(11, $run['json']['checks']);
        // The message can echo data, so it goes nowhere.
        $this->assertStringNotContainsString('secret detail', $run['stdout'] . $run['stderr']);
    }

    public function testEveryStatementIsASelectInsideAReadOnlyTransaction(): void
    {
        $this->seedEverything();

        $run = null;
        $statements = $this->statementsDuring(function () use (&$run): void {
            $run = $this->health(['--since' => '7d']);
        });

        $this->assertSame(0, $run['exit']);
        foreach ($run['json']['checks'] as $name => $check) {
            $this->assertArrayHasKey('count', $check, $name . ' did not run: ' . json_encode($check));
        }

        $this->assertGreaterThan(50, count($statements));
        foreach ($statements as $statement) {
            $this->assertMatchesRegularExpression('/\A(SELECT\s|START TRANSACTION READ ONLY\z|ROLLBACK\z)/', $statement);
            // One statement each: no second statement after a semicolon.
            $this->assertStringNotContainsString(';', $statement);
        }

        // One transaction per check, each opened read-only and each rolled back.
        $this->assertSame('START TRANSACTION READ ONLY', $statements[0]);
        $this->assertSame('ROLLBACK', $statements[count($statements) - 1]);
        $this->assertCount(9, array_keys($statements, 'START TRANSACTION READ ONLY', true));
        $this->assertCount(9, array_keys($statements, 'ROLLBACK', true));
    }

    public function testEachCheckRunsInsideItsOwnTransaction(): void
    {
        $statements = $this->statementsDuring(function (): void {
            $this->health(['--check' => ['accounts-created', 'refunds']]);
        });

        $open = false;
        foreach ($statements as $statement) {
            if ($statement === 'START TRANSACTION READ ONLY') {
                $this->assertFalse($open, 'A transaction was opened inside another.');
                $open = true;
            } elseif ($statement === 'ROLLBACK') {
                $this->assertTrue($open, 'Rolled back with nothing open.');
                $open = false;
            } else {
                $this->assertTrue($open, 'Ran outside the read-only transaction: ' . $statement);
            }
        }
        $this->assertFalse($open);
    }

    public function testACheckCannotWrite(): void
    {
        $resource = $this->resource();
        $run = $this->health([], $this->command([
            'writing' => new WritingCheck('writing', $resource),
            'committing' => new CommittingCheck('committing', $resource),
            'quiet' => new QuietlyWritingCheck('quiet', $resource),
            'accounts-created' => $this->shippedChecks()['accounts-created'],
        ]));

        $this->assertSame(0, $run['exit']);
        // The server refuses the write, so the check fails and reports the class only.
        $this->assertArrayHasKey('error', $run['json']['checks']['writing']);
        $this->assertArrayHasKey('error', $run['json']['checks']['committing']);
        $this->assertSame(1, $run['json']['checks']['quiet']['count']);
        // The next check still works on the same connection.
        $this->assertSame(0, $run['json']['checks']['accounts-created']['count']);
        $this->assertSame(0, $this->countRows('customer_entity'));
        $this->assertSame(0, self::$adapter->getTransactionLevel());
    }

    public function testInsideACallersTransactionWritesAreStillRolledBack(): void
    {
        $resource = $this->resource();

        self::$adapter->beginTransaction();
        try {
            $statements = $this->statementsDuring(function () use ($resource, &$run): void {
                $run = $this->health([], $this->command([
                    'writing' => new WritingCheck('writing', $resource),
                    'accounts-created' => $this->shippedChecks()['accounts-created'],
                ]));
            });
            // The caller's transaction is untouched and sees no new row.
            $this->assertSame(1, self::$adapter->getTransactionLevel());
            $this->assertSame('0', (string) self::$adapter->fetchOne('SELECT COUNT(*) FROM customer_entity'));
        } finally {
            self::$adapter->rollBack();
        }

        $this->assertSame(1, $run['json']['checks']['writing']['count']);
        $this->assertSame(0, $run['json']['checks']['accounts-created']['count']);
        $this->assertContains('SAVEPOINT r3_site_health', $statements);
        $this->assertContains('ROLLBACK TO SAVEPOINT r3_site_health', $statements);
        $this->assertNotContains('START TRANSACTION READ ONLY', $statements);
        $this->assertSame(0, $this->countRows('customer_entity'));
    }

    public function testNoPersonalDataOrStoredTextReachesTheOutput(): void
    {
        $this->seedEverything();

        $all = $this->health(['--since' => '7d']);
        $output = $all['stdout'] . $all['stderr'] . $this->health(['--list' => true])['stdout'];
        foreach (self::SHIPPED as $name) {
            $one = $this->health(['--check' => [$name], '--since' => '2h']);
            $output .= $one['stdout'] . $one['stderr'];
        }

        // The seeded rows were really read.
        $this->assertSame(3, $all['json']['checks']['accounts-created']['count']);
        $this->assertSame(2, $all['json']['checks']['admin-users']['count']);
        $this->assertSame(1, $all['json']['checks']['coupon-redemptions']['count']);
        $this->assertSame(1, $all['json']['checks']['refunds']['count']);
        $this->assertSame(2, $all['json']['checks']['cron-integrity']['count']);
        $this->assertGreaterThan(0, $all['json']['checks']['config-integrity']['count']);
        $this->assertGreaterThan(0, $all['json']['checks']['orders-paid-unpaid']['count']);

        foreach (self::PERSONAL as $text) {
            $this->assertFalse(stripos($output, $text), "The output contains \"{$text}\".");
        }
        foreach (['@', 'invalid/', '$2y$', '<script', 'eval(', 'base64'] as $fragment) {
            $this->assertStringNotContainsString($fragment, str_replace('"base64_decode"', '', $output), $fragment);
        }
    }

    public function testIdsAreCappedAtTwoHundredButTheCountIsExact(): void
    {
        for ($id = 1; $id <= 205; $id++) {
            $this->customer($id, '2026-12-24 11:00:00');
        }

        $check = $this->check('accounts-created');
        $this->assertSame(205, $check['count']);
        $this->assertSame(range(1, 200), $check['ids']);
        $this->assertTrue($check['ids_truncated']);

        $capped = $this->health(['--check' => ['accounts-created']], $this->command(null, 2))['json']['checks']['accounts-created'];
        $this->assertSame(205, $capped['count']);
        $this->assertSame([1, 2], $capped['ids']);
        $this->assertTrue($capped['ids_truncated']);
    }

    public function testChecksAreSkippedWhereTheirTablesDoNotExist(): void
    {
        // An install whose tables carry a prefix this database does not have.
        $run = $this->health([], $this->command($this->shippedChecks('missing_')));

        $this->assertSame(0, $run['exit']);
        $this->assertSame(self::SHIPPED, array_keys($run['json']['checks']));
        foreach ($run['json']['checks'] as $name => $check) {
            $this->assertSame(['skipped'], array_keys($check), $name);
            $this->assertMatchesRegularExpression('/^[a-z ]+ not found$/', $check['skipped']);
        }
    }

    public function testUsesTheInstallsTablePrefix(): void
    {
        self::$admin->exec('DROP TABLE IF EXISTS `shop1_customer_entity`');
        self::$admin->exec('CREATE TABLE `shop1_customer_entity` LIKE `customer_entity`');
        try {
            self::$admin->exec(
                "INSERT INTO `shop1_customer_entity` (entity_id, email, created_at) VALUES (41, 'p@customer-mail.invalid', '2026-12-24 11:00:00')"
            );
            $this->customer(1, '2026-12-24 11:00:00');

            $run = $this->health(['--check' => ['accounts-created']], $this->command($this->shippedChecks('shop1_')));

            $this->assertSame([41], $run['json']['checks']['accounts-created']['ids']);
        } finally {
            self::$admin->exec('DROP TABLE `shop1_customer_entity`');
        }
    }

    /**
     * A row or more for every check, each carrying text from Seeds::PERSONAL.
     */
    private function seedEverything(): void
    {
        $this->customer(1, '2026-12-24 11:30:00');
        $this->customer(2, '2026-12-24 11:40:00');
        $this->customer(3, '2026-12-20 09:00:00');

        $this->role(1);
        $this->admin(1, '2026-01-01 00:00:00');
        $this->admin(2, '2026-12-24 11:00:00');
        $this->assign(10, 1, 1);
        $this->assign(11, 2, 1);
        $this->rule(1, 'Magento_Backend::all');
        $this->twoFactor(1);

        $this->integration(1, 1, '2026-12-24 11:00:00');
        $this->token(1, '2026-12-24 11:00:00', 2);
        $this->token(2, '2026-12-24 11:00:00', null, 1);
        $this->token(3, '2026-12-24 11:00:00');

        $this->order(1, 'processing', 0.0, 0.0, '2026-12-24 11:00:00', ['coupon_code' => 'SECRETCOUPON50']);
        $this->payment(1, 'free');
        $this->order(2, 'complete', 80.0, 80.0, '2026-12-24 11:00:00');
        $this->payment(2, 'checkmo');
        $this->coupon(1, 7, 'SECRETCOUPON50');
        $this->creditMemo(1, 2, 80.0, '2026-12-24 11:10:00');

        $this->config(1, 'web/secure/base_url', 'https://shop.example-store.invalid/', 'default', 0, '2026-12-24 11:00:00');
        $this->config(2, 'web/unsecure/base_url', 'https://shop.example-store.invalid/');
        $this->config(3, 'design/head/includes', '<script src="https://evil-skimmer.invalid/a.js"></script>');
        $this->config(4, 'sales_email/order/copy_to', 'accounts-copy@owner-mail.invalid', 'stores', 1);
        $this->config(5, 'payment/checkmo/active', '1');
        $this->config(6, 'design/footer/absolute_footer', '<?php eval(base64_decode("ZXZpbC1za2ltbWVyLmludmFsaWQ=")); ?>');
        $this->config(7, 'crontab/default/jobs/attacker_job_code/run/model', 'Backdoor\\Cron\\Runner::execute');
        $this->config(8, 'sales_email/Zebedee Quillfeather/copy_to', 'accounts-copy@owner-mail.invalid');
        $this->cmsBlock(1, '<script src="https://evil-skimmer.invalid/b.js"></script>', '2026-12-24 11:00:00');
        $this->cmsPage(1, '<p>Quillfeather</p><SCRIPT>fetch("https://evil-skimmer.invalid")</SCRIPT>', '2026-12-24 11:00:00');

        $this->cron('attacker_job_code', '2026-12-24 11:00:00', 'error');
        $this->cron('indexer_reindex_all_invalid', '2026-12-24 11:00:00');
    }
}
