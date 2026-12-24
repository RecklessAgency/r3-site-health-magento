<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Database;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Logger\Quiet;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Setup\Declaration\Schema\Dto\Factories\Table as TableFactory;
use Magento\Framework\Stdlib\DateTime;
use Magento\Framework\Stdlib\StringUtils;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Reckless\SiteHealth\Console\Command\HealthCommand;
use Reckless\SiteHealth\Model\Check\AccountsCreated;
use Reckless\SiteHealth\Model\Check\AdminCreated;
use Reckless\SiteHealth\Model\Check\AdminUsers;
use Reckless\SiteHealth\Model\Check\ConfigIntegrity;
use Reckless\SiteHealth\Model\Check\CouponRedemptions;
use Reckless\SiteHealth\Model\Check\CronIntegrity;
use Reckless\SiteHealth\Model\Check\Integrations;
use Reckless\SiteHealth\Model\Check\OrdersPaidUnpaid;
use Reckless\SiteHealth\Model\Check\Refunds;
use Reckless\SiteHealth\Model\CheckPool;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\PackageVersion;
use Reckless\SiteHealth\Model\ReadOnlyRunner;
use Reckless\SiteHealth\Test\Support\FakeModuleList;
use Reckless\SiteHealth\Test\Support\FakeScopeConfig;
use Reckless\SiteHealth\Test\Support\FixedClock;
use Reckless\SiteHealth\Test\Support\TestResource;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Runs the real command and checks through Magento's real MySQL adapter
 * against a real MySQL or MariaDB server. The tables are created from
 * Test/fixtures/schema.sql, which holds Magento's own column definitions.
 *
 * Rows are seeded over a second connection, so the adapter under test only
 * ever sends what the module itself asks for.
 */
abstract class DatabaseTestCase extends TestCase
{
    /** The moment every test runs at (UTC). */
    protected const NOW = '2026-12-24 12:00:00';

    protected static ?Mysql $adapter = null;
    protected static ?PDO $admin = null;

    /** @var array<int, string> */
    private static array $tables = [];

    /** @var array<string, true> Tables that hold rows from the test before. */
    private static array $dirty = [];

    protected FakeScopeConfig $scopeConfig;

    /** @var array<int, string> */
    protected array $enabledModules = ['Magento_TwoFactorAuth'];

    public static function setUpBeforeClass(): void
    {
        if (self::$adapter !== null) {
            return;
        }

        $host = getenv('R3_TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('Set R3_TEST_DB_HOST (see Test/docker-compose.yml) to run the database tests.');
        }
        $port = (int) (getenv('R3_TEST_DB_PORT') ?: 3306);
        $name = getenv('R3_TEST_DB_NAME') ?: 'r3_health_test';
        $user = getenv('R3_TEST_DB_USER') ?: 'root';
        $password = getenv('R3_TEST_DB_PASSWORD') ?: '';

        // The database container may still be starting.
        for ($attempt = 1; self::$admin === null; $attempt++) {
            try {
                self::$admin = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
            } catch (PDOException $e) {
                if ($attempt >= 90) {
                    throw $e;
                }
                sleep(1);
            }
        }

        self::$admin->exec("SET time_zone = '+00:00'");
        self::$admin->exec("SET GLOBAL log_output = 'TABLE'");

        $schema = (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(__DIR__ . '/../fixtures/schema.sql'));
        foreach (array_filter(array_map('trim', explode(";\n", $schema))) as $statement) {
            if (preg_match('/^CREATE TABLE `([a-z_]+)`/', $statement, $m)) {
                self::$admin->exec("DROP TABLE IF EXISTS `{$m[1]}`");
                self::$tables[] = $m[1];
                self::$dirty[$m[1]] = true;
            }
            self::$admin->exec($statement);
        }

        self::$adapter = new Mysql(
            new StringUtils(),
            new DateTime(),
            new Quiet(),
            new SelectFactory(new SelectRenderer([])),
            ['host' => "{$host}:{$port}", 'dbname' => $name, 'username' => $user, 'password' => $password, 'active' => '1'],
            new Json(),
            // Only used when the adapter builds tables, which nothing here does. Without it the
            // adapter reaches for Magento's object manager, which does not exist in these tests.
            (new ReflectionClass(TableFactory::class))->newInstanceWithoutConstructor()
        );
    }

    protected function setUp(): void
    {
        foreach (array_keys(self::$dirty) as $table) {
            self::$admin->exec("TRUNCATE TABLE `{$table}`");
        }
        self::$dirty = [];
        $this->scopeConfig = new FakeScopeConfig();
    }

    /**
     * Insert one row over the seeding connection.
     *
     * @param array<string, mixed> $row
     */
    protected function seed(string $table, array $row): void
    {
        $columns = implode(', ', array_map(static fn (string $c): string => "`{$c}`", array_keys($row)));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        self::$dirty[$table] = true;
        self::$admin->prepare("INSERT INTO `{$table}` ({$columns}) VALUES ({$marks})")->execute(array_values($row));
    }

    protected function countRows(string $table): int
    {
        return (int) self::$admin->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    }

    protected function resource(string $prefix = ''): TestResource
    {
        return new TestResource(self::$adapter, $prefix);
    }

    /**
     * The nine shipped checks, built the way di.xml builds them.
     *
     * @return array<string, object>
     */
    protected function shippedChecks(string $prefix = ''): array
    {
        $db = new Db($this->resource($prefix));

        return [
            'accounts-created' => new AccountsCreated($db),
            'admin-users' => new AdminUsers($db, new FakeModuleList($this->enabledModules)),
            'admin-created' => new AdminCreated($db),
            'integrations' => new Integrations($db),
            'orders-paid-unpaid' => new OrdersPaidUnpaid($db, $this->scopeConfig),
            'refunds' => new Refunds($db),
            'coupon-redemptions' => new CouponRedemptions($db),
            'config-integrity' => new ConfigIntegrity($db),
            'cron-integrity' => new CronIntegrity($db, new FixedClock(self::NOW)),
        ];
    }

    /**
     * @param array<string, object>|null $checks The shipped checks when null.
     */
    protected function command(?array $checks = null, int $maxIds = 200): HealthCommand
    {
        return new HealthCommand(
            new CheckPool($checks ?? $this->shippedChecks()),
            new ReadOnlyRunner($this->resource()),
            new FixedClock(self::NOW),
            new PackageVersion(),
            $maxIds
        );
    }

    /**
     * Run r3:health.
     *
     * @return array{exit: int, stdout: string, stderr: string, json: array<string, mixed>|null}
     */
    protected function health(array $arguments = [], ?HealthCommand $command = null): array
    {
        $tester = new CommandTester($command ?? $this->command());
        $exit = $tester->execute($arguments, ['capture_stderr_separately' => true]);
        $stdout = $tester->getDisplay();

        return [
            'exit' => $exit,
            'stdout' => $stdout,
            'stderr' => $tester->getErrorOutput(),
            'json' => json_decode($stdout, true),
        ];
    }

    /**
     * One shipped check's part of the output.
     *
     * @return array<string, mixed>
     */
    protected function check(string $name, string $since = '24h'): array
    {
        $run = $this->health(['--check' => [$name], '--since' => $since]);
        $this->assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
        $this->assertSame([$name], array_keys($run['json']['checks']));

        return $run['json']['checks'][$name];
    }

    /**
     * Every statement the server received from the adapter under test while
     * the callback ran, taken from the server's own general query log.
     *
     * @return array<int, string>
     */
    protected function statementsDuring(callable $callback): array
    {
        $thread = (int) self::$adapter->fetchOne('SELECT CONNECTION_ID()');

        self::$admin->exec('SET GLOBAL general_log = 1');
        self::$admin->exec('TRUNCATE TABLE mysql.general_log');
        try {
            $callback();
        } finally {
            self::$admin->exec('SET GLOBAL general_log = 0');
        }

        $log = self::$admin->prepare(
            'SELECT CONVERT(argument USING utf8mb4) FROM mysql.general_log'
            . " WHERE thread_id = ? AND command_type IN ('Query', 'Prepare', 'Execute') ORDER BY event_time"
        );
        $log->execute([$thread]);

        return array_map('trim', $log->fetchAll(PDO::FETCH_COLUMN));
    }
}
