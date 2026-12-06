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
            new InputOption(
                AtomicMigrationApi::ACKNOWLEDGE_CHANGED_OPTION,
                null,
                InputOption::VALUE_NONE,
                'Mark migrations that changed since their last run as done (updates the stored hash). Runs nothing.'
            ),
            new InputOption(
                AtomicMigrationApi::MARK_DONE_FOREVER_OPTION,
                null,
                InputOption::VALUE_NONE,
                'Mark migrations that changed since their last run as done forever: changes are never noted again. Runs nothing.'
            ),
            new InputOption(
                AtomicMigrationApi::CLASS_OPTION,
                null,
                InputOption::VALUE_REQUIRED,
                'Limit --' . AtomicMigrationApi::ACKNOWLEDGE_CHANGED_OPTION . ' / --' . AtomicMigrationApi::MARK_DONE_FOREVER_OPTION . ' to one migration (class name).'
            ),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $api = AtomicMigrationApi::inst();
        $className = $input->getOption(AtomicMigrationApi::CLASS_OPTION);
        $className = is_string($className) ? $className : null;
        if ($input->getOption(AtomicMigrationApi::MARK_DONE_FOREVER_OPTION)) {
            $this->reportMarked(
                $api->markChangesDoneForever($className),
                'as done forever (changes will never be noted again, nothing was run)'
            );

            return Command::SUCCESS;
        }
        if ($input->getOption(AtomicMigrationApi::ACKNOWLEDGE_CHANGED_OPTION)) {
            $this->reportMarked(
                $api->acknowledgeChanges($className),
                'as done (hash updated, nothing was run)'
            );

            return Command::SUCCESS;
        }

        $dryRunOnly = $input->getOption('dryrunonly') || $this->config()->get('dry_run_only');
        DB::alteration_message('Running atomic migrations', 'created');
        AtomicMigrationApi::inst()->run((bool) $dryRunOnly, $input, $output);
        DB::alteration_message('Finished running atomic migrations', 'created');

        return Command::SUCCESS;
    }

    private function reportMarked(array $entries, string $what): void
    {
        DB::alteration_message(sprintf('Marked %d changed migration(s) %s.', count($entries), $what), 'created');
        foreach ($entries as $entry) {
            DB::alteration_message(' - ' . $entry['ClassName'], 'created');
        }
    }
}
