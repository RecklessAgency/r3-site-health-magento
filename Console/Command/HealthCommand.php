<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Console\Command;

use Reckless\SiteHealth\Model\CheckPool;
use Reckless\SiteHealth\Model\Clock;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\PackageVersion;
use Reckless\SiteHealth\Model\ReadOnlyRunner;
use Reckless\SiteHealth\Model\Window;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * bin/magento r3:health: read-only checks for the R3 server agent. Standard
 * output is always exactly one line of JSON.
 */
class HealthCommand extends Command
{
    public const SCHEMA = 1;
    public const EXIT_OK = 0;
    public const EXIT_INVALID = 2;

    /** Check names the agent accepts. Anything else is never echoed back. */
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/D';

    private int $maxIds;

    /**
     * @param int $maxIds Most IDs any one check returns. The count is always exact.
     */
    public function __construct(
        private readonly CheckPool $checks,
        private readonly ReadOnlyRunner $runner,
        private readonly Clock $clock,
        private readonly PackageVersion $version,
        int $maxIds = 200,
        ?string $name = null,
    ) {
        $this->maxIds = max(1, min($maxIds, Db::ID_LIMIT));
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('r3:health')
            ->setDescription('Read-only health checks for the R3 server agent. Prints JSON: counts and IDs only.')
            ->addOption(
                'check',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Check name(s) to run; all checks when omitted'
            )
            ->addOption(
                'since',
                null,
                InputOption::VALUE_REQUIRED,
                'Window as minutes, hours or days, for example 30m, 2h, 7d',
                Window::DEFAULT
            )
            ->addOption('list', null, InputOption::VALUE_NONE, 'List the available checks');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $checks = $this->checks->all();

        if ($input->getOption('list')) {
            $list = [];
            foreach ($checks as $name => $check) {
                $list[$name] = $check->description();
            }

            return $this->emit($output, ['checks' => (object) $list]);
        }

        $minutes = Window::minutes((string) $input->getOption('since'));
        if ($minutes === null) {
            return $this->refuse($output, 'invalid --since');
        }

        $wanted = array_map('strval', (array) $input->getOption('check'));
        $unknown = array_values(array_diff($wanted, array_keys($checks)));
        if ($unknown !== []) {
            return $this->refuse($output, 'unknown check', [
                'unknown' => array_values(array_filter(
                    $unknown,
                    static fn (string $name): bool => preg_match(self::NAME_PATTERN, $name) === 1
                )),
            ]);
        }

        $now = $this->clock->now();
        $since = $now->modify("-{$minutes} minutes");
        $run = $wanted === [] ? $checks : array_intersect_key($checks, array_flip($wanted));
        $results = [];

        foreach ($run as $name => $check) {
            try {
                $results[$name] = $this->runner->run(fn (): array => $check->run($since)->toArray($this->maxIds));
            } catch (Throwable $e) {
                // Class name only: exception messages can echo data.
                $results[$name] = ['error' => $this->shortName($e)];
            }
        }

        return $this->emit($output, [
            'since' => $since->format(DATE_ATOM),
            'checks' => (object) $results,
        ]);
    }

    /**
     * The JSON error for the agent on standard output, the plain reason on standard error.
     */
    private function refuse(OutputInterface $output, string $reason, array $extra = []): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : null;
        $errors?->writeln($reason, OutputInterface::OUTPUT_RAW);

        return $this->emit($output, ['error' => $reason] + $extra, self::EXIT_INVALID);
    }

    private function emit(OutputInterface $output, array $payload, int $status = self::EXIT_OK): int
    {
        $output->writeln((string) json_encode([
            'schema' => self::SCHEMA,
            'package' => ['name' => PackageVersion::NAME, 'version' => $this->version->get()],
            'generated_at' => $this->clock->now()->format(DATE_ATOM),
        ] + $payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return $status;
    }

    private function shortName(Throwable $e): string
    {
        $class = get_class($e);
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));

        // An anonymous class name carries a file path.
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D', $short) === 1 ? $short : 'Throwable';
    }
}
