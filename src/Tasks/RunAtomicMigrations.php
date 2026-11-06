<?php

namespace Sunnysideup\DatabaseMigrations\Tasks;

use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DB;
use Sunnysideup\DatabaseMigrations\Api\AtomicMigrationApi;

/**
 * Runs all migrations that are recommended to run.
 *
 * This task is never triggered automatically (e.g. by dev/build); it must be run on purpose.
 */
class RunAtomicMigrations extends BuildTask
{
    private static $segment = AtomicMigrationApi::RUN_ALL_SEGMENT;

    protected $title = 'Run Atomic Migrations';

    protected $description = 'Runs all atomic migrations that are recommended to run. Add ?dryrunonly=1 to only list them.';

    private static bool $dry_run_only = false;

    public function run($request)
    {
        $dryRunOnly = ($request && $request->getVar('dryrunonly')) || $this->config()->get('dry_run_only');
        DB::alteration_message('Running atomic migrations', 'created');
        AtomicMigrationApi::inst()->run((bool) $dryRunOnly);
        DB::alteration_message('Finished running atomic migrations', 'created');
    }
}
