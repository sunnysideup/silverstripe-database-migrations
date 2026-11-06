<?php

namespace Sunnysideup\DatabaseMigrations\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\ORM\DatabaseAdmin;
use Sunnysideup\DatabaseMigrations\Api\AtomicMigrationApi;
use Throwable;

/**
 * Prints a very clear NOTE at the very end of dev/build listing the
 * migrations that are recommended to run, plus (for information only)
 * the ones that have changed since they were last run.
 *
 * Nothing is ever run from here: we only suggest.
 *
 * @extends Extension<DatabaseAdmin>
 */
class DatabaseAdminExtension extends Extension
{
    /**
     * Extension point in @see DatabaseAdmin::doBuild()
     */
    public function onAfterBuild(bool $quiet, bool $populate, bool $testMode): void
    {
        if ($quiet || $testMode) {
            return;
        }

        try {
            $api = AtomicMigrationApi::inst();
            $statuses = $api->syncStatuses();
            echo $api->getRecommendationNote($statuses['Recommended'], $statuses['Changed']);
        } catch (Throwable $e) {
            // never break dev/build because of this module
            echo PHP_EOL . 'NOTE: could not check for recommended database migrations: ' . $e->getMessage() . PHP_EOL;
        }
    }
}
