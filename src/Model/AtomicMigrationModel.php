<?php

namespace Sunnysideup\DatabaseMigrations\Model;

use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use Sunnysideup\DatabaseMigrations\Api\AtomicMigrationApi;
use Sunnysideup\DatabaseMigrations\Interfaces\AtomicMigrationInterface;
use Sunnysideup\DatabaseMigrations\Traits\AtomicMigrationModelTrait;

class AtomicMigrationModel extends DataObject
{
    use AtomicMigrationModelTrait;

    private static string $table_name = 'AtomicMigrationModel';

    private static string $singular_name = 'Migration Task';

    private static string $plural_name = 'Migration Tasks';

    private static array $db = [
        'Title' => 'Varchar',
        'TaskClassName' => 'Varchar(255)',
        'Description' => 'Text',
        'URLSegment' => 'Varchar',
        'CurrentHash' => 'Varchar',
        'SortNumber' => 'Int',
        'RecommendedToRun' => 'Boolean',
        'SignatureChanged' => 'Boolean',
        'IgnoreChangesForever' => 'Boolean',
    ];

    private static string $default_sort = '"RecommendedToRun" DESC, "SortNumber" ASC, "ID" DESC';

    private static array $has_many = [
        'Attempts' => AtomicMigrationModelAttempt::class,
    ];

    private static array $casting = [
        'NumberOfAttempts' => 'Int',
        'HasRun' => 'Boolean',
        'HasRunSuccessfully' => 'Boolean',
        'HasRunWithCurrentClassConfiguration' => 'Boolean',
        'HasRunSuccessfullyWithCurrentClassConfiguration' => 'Boolean',
        'HasSignatureChanged' => 'Boolean',
        'StatusMessage' => 'Varchar',
        'Status' => 'Varchar',
        'RunCommand' => 'Varchar',
    ];

    private static array $indexes = [
        'URLSegment' => true,
        'TaskClassName' => true,
        'CurrentHash' => true,
    ];

    private static array $summary_fields = [
        'Title' => 'Title',
        'TaskClassName' => 'Task Class',
        'RecommendedToRun.Nice' => 'Recommended to run',
        'SignatureChanged.Nice' => 'Changed since last run',
        'Status' => 'Status',
        'NumberOfAttempts' => 'Attempts',
        'Created.Ago' => 'Created',
    ];

    private static array $field_labels = [
        'Title' => 'Name of migration',
        'TaskClassName' => 'Task Class',
        'Description' => 'Description',
        'URLSegment' => 'URL Segment',
        'CurrentHash' => 'Current Hash',
        'NumberOfAttempts' => 'Number of Attempts',
        'HasRun' => 'Has Run Already',
        'HasRunSuccessfully' => 'Has Run Successfully',
        'HasRunWithCurrentClassConfiguration' => 'Has Run With Current Class Configuration',
        'HasRunSuccessfullyWithCurrentClassConfiguration' => 'Has Run Successfully With Current Class Configuration',
        'StatusMessage' => 'Status Message',
        'Status' => 'Status',
        'SortNumber' => 'Run Order (lower runs first)',
        'RecommendedToRun' => 'Recommended to run',
        'SignatureChanged' => 'Changed since last run (signature)',
        'IgnoreChangesForever' => 'Never note changes (marked done forever)',
        'HasSignatureChanged' => 'Changed since last run (signature)',
        'RunCommand' => 'Command to run all recommended migrations',
    ];

    public static function find_or_create(string $className): self
    {
        $filter = ['TaskClassName' => $className];
        $model = self::get()->filter($filter)->first();
        $task = Injector::inst()->get($className);
        if (! $model) {
            $model = self::create($filter);
            $model->Title = $task?->getTitle() ?: $className;
            $model->Description = $task?->getDescription() ?: '';
            $model->write();

        }

        return $model;
    }

    /**
     * Migrations are NEVER run from here (i.e. during dev/build).
     * We only make sure the records exist and flag the ones that are recommended to run.
     * The NOTE for the developer is shown at the very end of dev/build, see DatabaseAdminExtension.
     */
    public function requireDefaultRecords(): void
    {
        parent::requireDefaultRecords();
        AtomicMigrationApi::inst()->syncRecommendations();
    }

    /**
     * Should we recommend running this migration?
     *
     * Only when it has not been run successfully yet (with any version of the code),
     * or when it failed and is allowed to run again.
     *
     * A changed signature (file hash) is NEVER a reason to run a migration again,
     * see getHasSignatureChanged() - that is only noted.
     */
    public function getShouldRun(): bool
    {
        // Skip if already run successfully (whatever the signature was at the time)
        if ($this->getHasRunSuccessfully()) {
            return false;
        }

        if (! class_exists($this->TaskClassName)) {
            return false;
        }

        // Skip if task has failed before and cannot run again
        $task = Injector::inst()->get($this->TaskClassName);
        if ($task instanceof AtomicMigrationInterface) {
            if ($this->getHasRun() && ! $task->canRunAgainOnFailure()) {
                return false;
            }
        }

        return (bool) $task->isEnabled() === true;
    }

    /**
     * Has the signature (file hash) of the task changed since it was last run?
     * This is for information only: it is not a reason to run the task again.
     * Always false when the migration has been marked as done forever.
     */
    public function getHasSignatureChanged(): bool
    {
        if ($this->IgnoreChangesForever) {
            return false;
        }
        $currentHash = $this->getCurrentHash();
        if ($currentHash === '' || ! $this->getHasRun()) {
            return false;
        }

        return ! $this->Attempts()->filter(['FileHash' => $currentHash])->exists();
    }

    /**
    * Get a nice status message for display
    */

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();
        $this->CurrentHash = $this->getCurrentHash();

        // Auto-populate Title from class name if not set
        $task = $this->TaskClassName && class_exists($this->TaskClassName)
            ? Injector::inst()->get($this->TaskClassName)
            : null;
        if (! $this->Title && $this->TaskClassName) {
            if ($task) {
                $this->Title = $task->getTitle();
            }
        }
        if (! $this->Description && $this->TaskClassName) {
            if ($task) {
                $this->Description = $task->getDescription();
            }
        }

        // Auto-populate URLSegment if not set
        if (! $this->URLSegment && $this->TaskClassName) {
            $this->URLSegment = $task ? $task::getNameWithoutNamespace() : null;
            if (! $this->URLSegment) {
                $this->URLSegment = str_replace('\\', '-', $this->TaskClassName);
            }
        }
    }

    public function getTitle(): string
    {
        return $this->getField('Title') ?: $this->TaskClassName;
    }

    public function getNumberOfAttempts(): int
    {
        return $this->Attempts()->count();
    }

    public function getHasRun(): bool
    {
        return $this->Attempts()->exists();
    }

    public function getHasRunSuccessfully(): bool
    {
        return $this->Attempts()->filter(['Successful' => true])->exists();
    }

    public function getHasRunWithCurrentClassConfiguration(): bool
    {
        return $this->Attempts()->filter(['FileHash' => $this->getCurrentHash()])->exists();
    }

    public function getHasRunSuccessfullyWithCurrentClassConfiguration(): bool
    {
        return $this->Attempts()->filter(['FileHash' => $this->getCurrentHash(), 'Successful' => true])->exists();
    }

    public function getCurrentHash(): string
    {
        if (! $this->TaskClassName) {
            return '';
        }
        $file = AtomicMigrationApi::inst()->classNameToPath($this->TaskClassName);
        if (! $file || ! file_exists($file)) {
            return '';
        }

        $hash = md5_file($file);

        return $hash !== false ? $hash : '';
    }

    /**
     * Get the last attempt for this migration
     */
    public function getLastAttempt(): ?AtomicMigrationModelAttempt
    {
        return $this->Attempts()->sort('Created DESC')->first();
    }

    /**
     * Get a nice status message for display
     */
    public function getStatusMessage(): string
    {
        if ($this->getShouldRun()) {
            return $this->getHasRun()
                ? 'Recommended to run (failed before, allowed to run again)'
                : 'Recommended to run (not yet run)';
        }

        if (! $this->getHasRun()) {
            return 'Not yet run';
        }

        if ($this->getHasRunSuccessfully()) {
            return $this->getHasSignatureChanged()
                ? 'Successfully run (task has changed since - this is a note only, no need to run again)'
                : 'Successfully run (current version)';
        }

        return $this->getHasSignatureChanged()
            ? 'Failed (task has changed since; not recommended to run again)'
            : 'Failed';
    }

    /**
     * Get nice status for gridfield/display
     */
    public function getStatus(): string
    {
        if ($this->getShouldRun()) {
            return 'Recommended to run';
        }

        if (! $this->getHasRun()) {
            return 'Not yet run';
        }

        if ($this->getHasRunSuccessfully()) {
            return $this->getHasSignatureChanged() ? 'Success (changed since)' : 'Success';
        }

        return 'Failed';
    }

    public function getRunCommand(): string
    {
        return AtomicMigrationApi::inst()->getRunAllCommand();
    }
}
