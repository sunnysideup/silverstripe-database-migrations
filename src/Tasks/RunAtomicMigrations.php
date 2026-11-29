<?php

declare(strict_types=1);

namespace Sunnysideup\DatabaseMigrations\Tasks;

use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DB;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Sunnysideup\DatabaseMigrations\Api\AtomicMigrationApi;

/**
 * Runs all migrations that are recommended to run.
 *
 * This task is never triggered automatically (e.g. by dev/build); it must be run on purpose.
 */
class RunAtomicMigrations extends BuildTask
{
    protected static string $commandName = AtomicMigrationApi::RUN_ALL_SEGMENT;

    protected string $title = 'Run Atomic Migrations';

    protected static string $description = 'Runs all atomic migrations that are recommended to run. Add ?dryrunonly=1 (or --dryrunonly) to only list them.';

    private static bool $dry_run_only = false;

    public function getOptions(): array
    {
        return [
            new InputOption('dryrunonly', null, InputOption::VALUE_NONE, 'Only list the recommended migrations'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $dryRunOnly = $input->getOption('dryrunonly') || $this->config()->get('dry_run_only');
        DB::alteration_message('Running atomic migrations', 'created');
        AtomicMigrationApi::inst()->run((bool) $dryRunOnly, $input, $output);
        DB::alteration_message('Finished running atomic migrations', 'created');

        return Command::SUCCESS;
    }
}
