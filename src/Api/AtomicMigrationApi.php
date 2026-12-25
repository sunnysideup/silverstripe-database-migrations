<?php

namespace Sunnysideup\DatabaseMigrations\Api;

use ReflectionClass;
use SilverStripe\Control\Director;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\ClassLoader;
use SilverStripe\ORM\DB;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Sunnysideup\DatabaseMigrations\Admin\AtomicMigrationAdmin;
use Sunnysideup\DatabaseMigrations\Interfaces\AtomicMigrationInterface;
use Sunnysideup\DatabaseMigrations\Model\AtomicMigrationModel;
use Sunnysideup\DatabaseMigrations\Model\AtomicMigrationModelAttempt;
use Throwable;

class AtomicMigrationApi
{
    use Injectable;
    use Configurable;
    use Extensible;

    /**
     * The segment of the task that runs all recommended migrations.
     */
    public const RUN_ALL_SEGMENT = 'run-atomic-migrations';

    /**
     * The task option that marks changed migrations as seen (updates their stored hash).
     */
    public const ACKNOWLEDGE_CHANGED_OPTION = 'acknowledgechanged';

    /**
     * The task option that makes changed migrations never be noted as changed again.
     */
    public const MARK_DONE_FOREVER_OPTION = 'markdoneforever';

    /**
     * The task option that limits the options above to one migration (by class name).
     */
    public const CLASS_OPTION = 'class';

    private static array $also_run = [];

    public function getListOfMigrationTasks(): array
    {
        // keyed by class name so a task that is both an implementor and in also_run is only listed once
        $array = [];

        // Implementors have no explicit sort key → fall back to the task's own number.
        foreach ($this->getImplementors() as $className) {
            if (! $this->isRunnableClass($className)) {
                continue;
            }
            $array[$className] = $this->buildMigrationTaskEntry($className, null);
        }

        // also_run: the keys ARE the sort numbers, so iterate it directly (no array_merge).
        foreach ($this->config()->get('also_run') ?? [] as $className => $sort) {
            if (! class_exists($className) && class_exists((string) $sort)) {
                $sortNew = $className;
                $className = $sort;
                $sort = $sortNew;
                unset($sortNew);
            }
            if (! $this->isRunnableClass((string) $className)) {
                continue;
            }
            // an explicit sort number in the config wins
            $array[$className] = $this->buildMigrationTaskEntry($className, (int) $sort);
        }

        $array = array_values($array);
        array_multisort(
            array_column($array, 'SortNumber'),
            SORT_ASC,
            $array
        );

        return $array;
    }

    /**
     * The classes that implement the interface, including the ones that only inherit it from an
     * (abstract) parent: the class manifest only lists classes that declare the interface themselves.
     *
     * @return array<string>
     */
    private function getImplementors(): array
    {
        $classNames = [];
        foreach (ClassInfo::implementorsOf(AtomicMigrationInterface::class) as $className) {
            foreach (ClassInfo::subclassesFor($className, true) as $subClassName) {
                $classNames[$subClassName] = $subClassName;
            }
        }

        return array_values($classNames);
    }

    private function isRunnableClass(string $className): bool
    {
        return class_exists($className) && new ReflectionClass($className)->isInstantiable();
    }

    private function buildMigrationTaskEntry(string $className, ?int $sort): array
    {
        $task = Injector::inst()->get($className);
        $model = AtomicMigrationModel::find_or_create($className);

        $sortNumber = $sort
            ?? (method_exists($task, 'getSortAtomicMigrationSortNumber')
                ? $task->getSortAtomicMigrationSortNumber()
                : 0);

        return [
            'ClassName' => $className,
            'Model' => $model,
            'Task' => $task,
            'SortNumber' => (int) $sortNumber,
        ];
    }

    public static function inst(): self
    {
        return Injector::inst()->get(static::class);
    }

    /**
     * Makes sure there is a record for every known migration and that
     * the stored "recommended to run" and "signature changed" flags are up to date.
     *
     * This NEVER runs a migration.
     *
     * @return array the list entries (see getListOfMigrationTasks) that are recommended to run
     */
    public function syncRecommendations(): array
    {
        return $this->syncStatuses()['Recommended'];
    }

    /**
     * Same as syncRecommendations() but also returns the migrations
     * that have changed (signature / file hash) since they were last run.
     * A changed signature is only ever a note, never a reason to run a migration again.
     *
     * @return array{Recommended: array, Changed: array} lists of list entries
     */
    public function syncStatuses(): array
    {
        $recommended = [];
        $changed = [];
        $seenIds = [];
        foreach ($this->getListOfMigrationTasks() as $entry) {
            /** @var AtomicMigrationModel $model */
            $model = $entry['Model'];
            $seenIds[] = $model->ID;
            $shouldRun = $model->getShouldRun();
            $hasChanged = $model->getHasSignatureChanged();
            if (
                (bool) $model->RecommendedToRun !== $shouldRun
                || (bool) $model->SignatureChanged !== $hasChanged
                || (int) $model->SortNumber !== $entry['SortNumber']
            ) {
                $model->RecommendedToRun = $shouldRun;
                $model->SignatureChanged = $hasChanged;
                $model->SortNumber = $entry['SortNumber'];
                $model->write();
            }
            if ($shouldRun) {
                $recommended[] = $entry;
            }
            if ($hasChanged && ! $shouldRun) {
                $changed[] = $entry;
            }
        }

        // tasks that no longer exist can never be recommended
        $stale = AtomicMigrationModel::get()->filterAny(['RecommendedToRun' => true, 'SignatureChanged' => true]);
        if ($seenIds !== []) {
            $stale = $stale->exclude(['ID' => $seenIds]);
        }
        foreach ($stale as $model) {
            $model->RecommendedToRun = false;
            $model->SignatureChanged = false;
            $model->write();
        }

        return ['Recommended' => $recommended, 'Changed' => $changed];
    }

    public function getRunAllCommand(): string
    {
        return 'vendor/bin/sake tasks:' . self::RUN_ALL_SEGMENT;
    }

    public function getAcknowledgeChangedCommand(): string
    {
        return $this->getRunAllCommand() . ' --' . self::ACKNOWLEDGE_CHANGED_OPTION;
    }

    public function getMarkDoneForeverCommand(): string
    {
        return $this->getRunAllCommand() . ' --' . self::MARK_DONE_FOREVER_OPTION;
    }

    /**
     * Marks migrations that changed since their last run as "seen" by
     * storing the current file hash on their latest attempt.
     * A later edit of the file will be noted again.
     * This NEVER runs a migration.
     *
     * @param string|null $className only this migration (null = all changed migrations)
     *
     * @return array the list entries that were acknowledged
     */
    public function acknowledgeChanges(?string $className = null): array
    {
        $acknowledged = [];
        foreach ($this->getChangedEntries($className) as $entry) {
            /** @var AtomicMigrationModel $model */
            $model = $entry['Model'];
            $attempt = $model->getLastAttempt();
            if (! $attempt) {
                continue;
            }
            $attempt->FileHash = $model->getCurrentHash();
            $attempt->write();
            $acknowledged[] = $entry;
        }

        // refresh the flags now that the hashes match
        $this->syncStatuses();

        return $acknowledged;
    }

    /**
     * Marks migrations that changed since their last run as done forever:
     * their changes are never noted again, not even after future edits.
     * This NEVER runs a migration.
     *
     * @param string|null $className only this migration (null = all changed migrations)
     *
     * @return array the list entries that were marked
     */
    public function markChangesDoneForever(?string $className = null): array
    {
        $marked = [];
        foreach ($this->getChangedEntries($className) as $entry) {
            /** @var AtomicMigrationModel $model */
            $model = $entry['Model'];
            $model->IgnoreChangesForever = true;
            $model->write();
            $marked[] = $entry;
        }

        $this->syncStatuses();

        return $marked;
    }

    private function getChangedEntries(?string $className): array
    {
        $changed = $this->syncStatuses()['Changed'];
        $className = $className === null ? '' : ltrim(trim($className), '\\');
        if ($className === '') {
            return $changed;
        }

        return array_values(array_filter(
            $changed,
            fn (array $entry) => strcasecmp(ltrim($entry['ClassName'], '\\'), $className) === 0
        ));
    }

    /**
     * ANSI escape code, only when writing to a terminal that wants colour
     * (not when piped to a file or when NO_COLOR is set).
     */
    private function cliColour(string $code): string
    {
        if (getenv('NO_COLOR') !== false || ! defined('STDOUT') || ! stream_isatty(STDOUT)) {
            return '';
        }

        return "\033[" . $code . 'm';
    }

    public function getAdminLink(): string
    {
        try {
            return Director::absoluteURL(AtomicMigrationAdmin::singleton()->Link());
        } catch (Throwable) {
            return '/admin/' . AtomicMigrationAdmin::config()->get('url_segment');
        }
    }

    /**
     * A very visible message (CLI or HTML) listing the recommended migrations
     * and, separately, the migrations that have changed since they were last run.
     *
     * @param array $recommended entries recommended to run (see syncStatuses())
     * @param array $changed     entries that changed since they were last run: for information only
     * @param bool|null $asHtml  true = HTML, false = plain text, null = work it out (plain text on the command line)
     */
    public function getRecommendationNote(array $recommended, array $changed = [], ?bool $asHtml = null): string
    {
        $asHtml ??= ! Director::is_cli();
        $recommendedItems = $this->entriesToItems($recommended);
        // a migration that is recommended is not interesting as "changed" as well
        $recommendedClasses = array_column($recommended, 'ClassName');
        $changedItems = $this->entriesToItems(
            array_filter($changed, fn (array $entry) => ! in_array($entry['ClassName'], $recommendedClasses, true))
        );
        if ($recommendedItems === [] && $changedItems === []) {
            return '';
        }

        $count = count($recommendedItems);
        $headline = $count > 0
            ? sprintf(
                'NOTE: %d DATABASE MIGRATION%s RECOMMENDED TO RUN - NOT RUN AUTOMATICALLY',
                $count,
                $count === 1 ? ' IS' : 'S ARE'
            )
            : 'NOTE: NO DATABASE MIGRATIONS ARE RECOMMENDED TO RUN (SOME TASKS HAVE CHANGED)';
        $runAll = $this->getRunAllCommand();
        $adminLink = $this->getAdminLink();
        $changedIntro = 'These migrations have run before but their code has changed since. '
            . 'This is for your information only: it is NOT a reason to run them again.';

        if (! $asHtml) {
            $line = str_repeat('=', max(strlen($headline) + 4, 80));
            // white on red for the banner, bold red for the rest: hard to miss in a long dev/build log
            $bannerStart = $this->cliColour('1;97;41');
            $bodyStart = $this->cliColour('1;31');
            $reset = $this->cliColour('0');
            $out = PHP_EOL . $bannerStart . $line . $reset . PHP_EOL
                . $bannerStart . '  ' . $headline . $reset . PHP_EOL
                . $bannerStart . $line . $reset . PHP_EOL
                . $bodyStart;
            if ($recommendedItems !== []) {
                $out .= '  These migrations were NOT run during dev/build.' . PHP_EOL
                    . '  Please run them now (this also records them as done):' . PHP_EOL . PHP_EOL
                    . '      ' . $runAll . PHP_EOL . PHP_EOL
                    . '  Recommended to run:' . PHP_EOL;
                $out .= $this->itemsToText($recommendedItems);
            }
            if ($changedItems !== []) {
                $out .= PHP_EOL . '  Changed since last run (note only):' . PHP_EOL
                    . '  ' . $changedIntro . PHP_EOL;
                $out .= $this->itemsToText($changedItems);
                $out .= PHP_EOL . '  To mark these as done (updates the stored hash, runs nothing):' . PHP_EOL . PHP_EOL
                    . '      ' . $this->getAcknowledgeChangedCommand() . PHP_EOL . PHP_EOL
                    . '  To never note changes to these again, even after future edits:' . PHP_EOL . PHP_EOL
                    . '      ' . $this->getMarkDoneForeverCommand() . PHP_EOL . PHP_EOL
                    . '  Add --' . self::CLASS_OPTION . '="Some\\Task\\Class" to only do one of them.' . PHP_EOL;
            }
            $out .= PHP_EOL . '  Review in the CMS: ' . $adminLink . PHP_EOL
                . $reset
                . $bannerStart . $line . $reset . PHP_EOL . PHP_EOL;

            return $out;
        }

        $html = '<div style="margin:20px 0;padding:15px 20px;border:4px solid #b00;background:#fff3f3;color:#600;font-size:16px;">'
            . '<h2 style="margin:0 0 10px;color:#b00;">' . htmlspecialchars($headline) . '</h2>';
        if ($recommendedItems !== []) {
            $html .= '<p>These migrations were <strong>NOT</strong> run during dev/build. '
                . 'Please run them now (this also records them as done): '
                . '<a href="' . htmlspecialchars(Director::absoluteURL('dev/tasks/' . self::RUN_ALL_SEGMENT)) . '"><strong>run all recommended migrations</strong></a>'
                . ' or on the command line: <code>' . htmlspecialchars($runAll) . '</code></p>'
                . '<h3>Recommended to run</h3>'
                . $this->itemsToHtml($recommendedItems);
        }
        if ($changedItems !== []) {
            $html .= '<h3>Changed since last run (note only)</h3><p>' . htmlspecialchars($changedIntro) . '</p>'
                . $this->itemsToHtml($changedItems)
                . '<p><a href="' . htmlspecialchars(Director::absoluteURL('dev/tasks/' . self::RUN_ALL_SEGMENT . '?' . self::ACKNOWLEDGE_CHANGED_OPTION . '=1')) . '">'
                . '<strong>mark these as done</strong></a> (updates the stored hash, runs nothing) '
                . 'or on the command line: <code>' . htmlspecialchars($this->getAcknowledgeChangedCommand()) . '</code></p>'
                . '<p><a href="' . htmlspecialchars(Director::absoluteURL('dev/tasks/' . self::RUN_ALL_SEGMENT . '?' . self::MARK_DONE_FOREVER_OPTION . '=1')) . '">'
                . '<strong>mark these as done forever</strong></a> (never note changes to these again, even after future edits) '
                . 'or on the command line: <code>' . htmlspecialchars($this->getMarkDoneForeverCommand()) . '</code>. '
                . 'Add <code>' . self::CLASS_OPTION . '=Some\\Task\\Class</code> to only do one of them.</p>';
        }
        $html .= '<p>Review in the CMS: <a href="' . htmlspecialchars($adminLink) . '">' . htmlspecialchars($adminLink) . '</a></p></div>';

        return $html;
    }

    private function entriesToItems(array $entries): array
    {
        $items = [];
        foreach ($entries as $entry) {
            $task = $entry['Task'];
            $items[] = [
                sprintf('#%d: %s', $entry['SortNumber'], $task->getTitle() ?: $entry['ClassName']),
                (string) $task->getDescription(),
                $entry['ClassName'],
            ];
        }

        return $items;
    }

    private function itemsToText(array $items): string
    {
        $out = '';
        foreach ($items as [$title, $description, $className]) {
            $out .= '   - ' . $title . PHP_EOL;
            if ($description !== '') {
                $out .= '       ' . $description . PHP_EOL;
            }
            $out .= '       (' . $className . ')' . PHP_EOL;
        }

        return $out;
    }

    private function itemsToHtml(array $items): string
    {
        $html = '<ul>';
        foreach ($items as [$title, $description, $className]) {
            $html .= '<li><strong>' . htmlspecialchars($title) . '</strong>'
                . ($description !== '' ? ' - ' . htmlspecialchars($description) : '')
                . ' <small>(' . htmlspecialchars($className) . ')</small></li>';
        }

        return $html . '</ul>';
    }

    /**
     * Runs all migrations that are recommended to run.
     *
     * This is only ever called explicitly (RunAtomicMigrations task) - never from dev/build.
     * With $dryRunOnly = true, nothing is run and only the suggestions are shown.
     */
    public function run(?bool $dryRunOnly = false, ?InputInterface $input = null, ?PolyOutput $output = null): void
    {
        $input ??= new ArrayInput([]);
        $output ??= PolyOutput::create(Director::is_cli() ? PolyOutput::FORMAT_ANSI : PolyOutput::FORMAT_HTML);
        $statuses = $this->syncStatuses();
        $recommended = $statuses['Recommended'];

        if ($dryRunOnly || $recommended === []) {
            if ($recommended === []) {
                DB::alteration_message('No migrations are recommended to run.', 'created');
            }
            echo $this->getRecommendationNote($recommended, $statuses['Changed']);

            return;
        }

        foreach ($recommended as $entry) {
            $task = $entry['Task'];
            $model = $entry['Model'];
            // an earlier migration may have changed the situation, so check again
            if (! $model->getShouldRun()) {
                continue;
            }
            DB::alteration_message('Running: ' . ($task->getTitle() ?: $entry['ClassName']), 'created');
            $attempt = AtomicMigrationModelAttempt::start_new_attempt($model);
            try {
                $task->run($input, $output);
                $attempt->Successful = true;
                $attempt->Completed = true;
            } catch (Throwable $e) {
                $attempt->ErrorMessage = $e->getMessage();
                $attempt->Completed = true;
                DB::alteration_message(
                    'ERROR in "' . ($task->getTitle() ?: $entry['ClassName']) . '": ' . $e->getMessage(),
                    'deleted'
                );
            }
            $attempt->write();
        }

        // refresh the flags now that we have new attempts
        $this->syncStatuses();
    }

    public function classNameToPath(string $className): ?string
    {
        $path = ClassLoader::inst()->getManifest()->getItemPath($className);
        if (! $path && class_exists($className)) {
            // not in the manifest (yet): ask PHP itself so we never end up with an empty hash
            $path = new ReflectionClass($className)->getFileName();
        }

        return $path ?: null;
    }
}
