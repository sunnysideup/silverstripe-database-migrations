<?php

namespace Sunnysideup\DatabaseMigrations\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\Command\DbBuild;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Sunnysideup\DatabaseMigrations\Api\AtomicMigrationApi;
use Throwable;

/**
 * Prints a very clear NOTE at the very end of dev/build listing the
 * migrations that are recommended to run, plus (for information only)
 * the ones that have changed since they were last run.
 *
 * Nothing is ever run from here: we only suggest.
 *
 * @extends Extension<DbBuild>
 */
class DatabaseAdminExtension extends Extension
{
    /**
     * Extension point in @see DbBuild::doBuild()
     */
    public function onAfterBuild(PolyOutput $output, bool $populate, bool $testMode): void
    {
        if ($output->isQuiet() || $testMode) {
            return;
        }

        try {
            $api = AtomicMigrationApi::inst();
            $statuses = $api->syncStatuses();
            $isHtml = $output->getOutputFormat() === PolyOutput::FORMAT_HTML;
            $note = $api->getRecommendationNote($statuses['Recommended'], $statuses['Changed'], $isHtml);
            // HTML must be written raw, otherwise it is shown as text
            if ($isHtml) {
                $output->writeForHtml($note, true);
            } else {
                $output->writeForAnsi($note, true, OutputInterface::OUTPUT_RAW);
            }
        } catch (Throwable $throwable) {
            // never break dev/build because of this module
            $output->writeln(PHP_EOL . 'NOTE: could not check for recommended database migrations: ' . $throwable->getMessage() . PHP_EOL);
        }
    }
}
