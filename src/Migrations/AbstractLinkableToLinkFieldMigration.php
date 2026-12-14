<?php

declare(strict_types=1);

namespace Sunnysideup\DatabaseMigrations\Migrations;

use RuntimeException;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\DatabaseMigrations\Interfaces\AtomicMigrationInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * Migrates links from the old Linkable-style `Link` table
 * (sheadawson/silverstripe-linkable, gorriecoe/silverstripe-link and forks of them)
 * to silverstripe/linkfield.
 *
 * Extend this class, give it a command name and list the relations to migrate:
 *
 * ```php
 * class MigrateSidebarActionLinks extends AbstractLinkableToLinkFieldMigration
 * {
 *     protected static string $commandName = 'migrate-sidebar-action-links';
 *
 *     protected string $title = 'Migrate sidebar action links to LinkField';
 *
 *     private static array $relations = [
 *         MenuItem::class => ['SidebarAction'],
 *     ];
 *
 *     private static array $many_many_relations = [
 *         Menu::class => ['Buttons' => []],
 *     ];
 * }
 * ```
 *
 * Before running, change the relation in your code (has_one stays a has_one, a many_many becomes a
 * has_many on `Link::class . '.Owner'`) and run dev/build. The old data stays in the old table
 * (never changed or deleted).
 *
 * has_one: every old link id found in the draft, live and versions table of the owner gets its own new
 * link (owned by that owner). All rows that pointed at the old link are repointed at the new one.
 * Rows that point at an old link that does not exist (any more) are set to 0, because the new link
 * table has its own ids and an old id could otherwise end up on an unrelated new link.
 *
 * many_many: every row of the old join table becomes a new link owned by the owner, in the same order.
 *
 * It is safe to run more than once. Every owner is migrated in one database transaction, so an owner is
 * either done or untouched. Use --dryrun to see what would happen without changing anything.
 * When it has finished it checks that every migrated row points at a link that is owned by that owner.
 */
abstract class AbstractLinkableToLinkFieldMigration extends BuildTask implements AtomicMigrationInterface
{
    /**
     * The table that holds the old links.
     */
    private static string $old_link_table = 'Link';

    /**
     * Owner class => names of its has_one relations that now point at a LinkField link
     * (e.g. `MenuItem::class => ['SidebarAction']`).
     *
     * @var array<class-string, array<string>>
     */
    private static array $relations = [];

    /**
     * Owner class => many_many relations that are now a has_many on `Link::class . '.Owner'`.
     * Every relation can have the (optional) settings:
     * - `table`: the join table (default `<OwnerTable>_<Relation>`)
     * - `owner_column`: the owner column of the join table (default `<OwnerTable>ID`)
     * - `link_column`: the link column of the join table (default `<old link table>ID`)
     * - `sort_column`: the sort column of the join table (default `Sort`)
     *
     * @var array<class-string, array<string, array<string, string>>>
     */
    private static array $many_many_relations = [];

    /**
     * Old `Type` => new link class, and old column => new field.
     * The first field of a type is the one that has to have a value for the link to be worth migrating.
     *
     * @var array<string, array{class: class-string, fields: array<string, string>}>
     */
    private static array $link_types = [
        'URL' => [
            'class' => 'SilverStripe\LinkField\Models\ExternalLink',
            'fields' => ['URL' => 'ExternalUrl'],
        ],
        'Email' => [
            'class' => 'SilverStripe\LinkField\Models\EmailLink',
            'fields' => ['Email' => 'Email'],
        ],
        'Phone' => [
            'class' => 'SilverStripe\LinkField\Models\PhoneLink',
            'fields' => ['Phone' => 'Phone'],
        ],
        'File' => [
            'class' => 'SilverStripe\LinkField\Models\FileLink',
            'fields' => ['FileID' => 'FileID'],
        ],
        'SiteTree' => [
            'class' => 'SilverStripe\LinkField\Models\SiteTreeLink',
            'fields' => ['SiteTreeID' => 'PageID', 'Anchor' => 'Anchor'],
        ],
    ];

    /**
     * Old column => new field, for every type of link.
     *
     * @var array<string, string>
     */
    private static array $base_link_columns = [
        'Title' => 'LinkText',
        'OpenInNewWindow' => 'OpenInNew',
    ];

    public function getOptions(): array
    {
        return [
            new InputOption('dryrun', null, InputOption::VALUE_NONE, 'Only report what would be migrated, change nothing'),
        ];
    }

    /**
     * A failed run only leaves the owners that were not reached yet, so it is safe to try again.
     */
    public function canRunAgainOnFailure(): bool
    {
        return true;
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if (! class_exists(Link::class)) {
            throw new RuntimeException('silverstripe/linkfield is not installed.');
        }

        // the atomic migration api passes an input without our options
        $dryRun = $input->hasOption('dryrun') && (bool) $input->getOption('dryrun');
        $oldTable = (string) $this->config()->get('old_link_table');

        if (! DB::get_schema()->hasTable($oldTable)) {
            $output->writeln(sprintf('Nothing to do: there is no "%s" table.', $oldTable));

            return Command::SUCCESS;
        }

        $totals = ['migrated' => 0, 'already done' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ((array) $this->config()->get('relations') as $ownerClass => $relations) {
            foreach ((array) $relations as $relation) {
                foreach ($this->migrateHasOneRelation((string) $ownerClass, (string) $relation, $oldTable, $dryRun, $output) as $status) {
                    $totals[$status]++;
                }
            }
        }

        foreach ((array) $this->config()->get('many_many_relations') as $ownerClass => $relations) {
            foreach ((array) $relations as $relation => $spec) {
                foreach ($this->migrateManyManyRelation((string) $ownerClass, (string) $relation, (array) $spec, $oldTable, $dryRun, $output) as $status) {
                    $totals[$status]++;
                }
            }
        }

        $output->writeln(($dryRun ? 'DRY RUN, nothing changed. ' : '') . 'Result: ' . $this->describeTotals($totals));
        if ($totals['failed'] > 0) {
            // the atomic migration api only records a failure when an exception is thrown
            throw new RuntimeException(sprintf('%d link(s) or owner(s) could not be migrated, see the output.', $totals['failed']));
        }

        if (! $dryRun) {
            $this->verify($output);
        }

        return Command::SUCCESS;
    }

    // ######################
    // ## has_one
    // ######################

    /**
     * @return array<string> one status per old link: migrated, already done, skipped or failed
     */
    private function migrateHasOneRelation(string $ownerClass, string $relation, string $oldTable, bool $dryRun, PolyOutput $output): array
    {
        $column = $relation . 'ID';
        $ownerTable = DataObject::getSchema()->tableForField($ownerClass, $column);
        if (! $ownerTable) {
            $output->writeln(sprintf('ERROR: %s has no has_one "%s" (is dev/build done?)', $ownerClass, $relation));

            return ['failed'];
        }

        $statuses = [];
        foreach ($this->getOldLinkIdsByRecord($ownerTable, $column) as $recordId => $oldIds) {
            $label = sprintf('%s #%d (%s)', $ownerClass, $recordId, $relation);
            DB::get_conn()->transactionStart();
            try {
                $recordStatuses = $this->migrateHasOneRecord($ownerClass, $relation, $ownerTable, $recordId, $oldIds, $oldTable, $dryRun, $label, $output);
                DB::get_conn()->transactionEnd();
                array_push($statuses, ...$recordStatuses);
            } catch (Throwable $e) {
                DB::get_conn()->transactionRollback();
                $output->writeln(sprintf('ERROR %s: %s', $label, $e->getMessage()));
                $statuses[] = 'failed';
            }
        }

        return $statuses;
    }

    /**
     * All the link ids that the draft, live and versions rows of a record point at.
     *
     * @return array<int, array<int>> record id => old link ids
     */
    private function getOldLinkIdsByRecord(string $ownerTable, string $column): array
    {
        $found = [];
        foreach ($this->getTablesWithColumn($ownerTable, $column) as $table => $recordColumn) {
            $query = DB::query(sprintf(
                'SELECT DISTINCT "%s" AS "RecordID", "%s" AS "LinkID" FROM "%s" WHERE "%s" > 0',
                $recordColumn,
                $column,
                $table,
                $column
            ));
            foreach ($query as $row) {
                $found[(int) $row['RecordID']][(int) $row['LinkID']] = true;
            }
        }

        ksort($found);

        return array_map(static function (array $ids): array {
            ksort($ids);

            return array_keys($ids);
        }, $found);
    }

    /**
     * The draft, live and versions table of an owner (the ones that exist) with the column that holds the record id.
     *
     * @return array<string, string>
     */
    private function getTablesWithColumn(string $ownerTable, string $column): array
    {
        $schema = DB::get_schema();
        $tables = [];
        foreach ([$ownerTable => 'ID', $ownerTable . '_Live' => 'ID', $ownerTable . '_Versions' => 'RecordID'] as $table => $recordColumn) {
            if ($schema->hasTable($table) && $schema->hasField($table, $column)) {
                $tables[$table] = $recordColumn;
            }
        }

        return $tables;
    }

    /**
     * @param array<int> $oldIds
     *
     * @return array<string>
     */
    private function migrateHasOneRecord(
        string $ownerClass,
        string $relation,
        string $ownerTable,
        int $recordId,
        array $oldIds,
        string $oldTable,
        bool $dryRun,
        string $label,
        PolyOutput $output
    ): array {
        // decide what is already done before creating anything: new ids can be the same numbers as old ids
        $pending = [];
        $statuses = [];
        foreach ($oldIds as $oldId) {
            if ($this->hasNewLink($recordId, $relation, $oldId)) {
                $statuses[] = 'already done';
            } else {
                $pending[] = $oldId;
            }
        }

        $map = [];
        $livePending = $this->getLiveLinkIds($ownerClass, $ownerTable, $relation . 'ID', $recordId);
        foreach ($pending as $oldId) {
            [$status, $newId] = $this->migrateOldLink(
                $ownerClass,
                $relation,
                $recordId,
                $oldId,
                $oldTable,
                $livePending === null || in_array($oldId, $livePending, true),
                0,
                $dryRun,
                $label,
                $output
            );
            $statuses[] = $status;
            $map[$oldId] = $newId;
        }

        if (! $dryRun && $map !== []) {
            $this->repointOwner($ownerTable, $relation . 'ID', $recordId, $map);
        }

        return $statuses;
    }

    /**
     * The link ids the live row of the record points at (empty if it is not published),
     * or null if the owner is not versioned (everything is "live").
     *
     * @return array<int>|null
     */
    private function getLiveLinkIds(string $ownerClass, string $ownerTable, string $column, int $recordId): ?array
    {
        if (! $this->isVersioned($ownerClass)) {
            return null;
        }

        $live = $ownerTable . '_Live';
        if (! DB::get_schema()->hasTable($live)) {
            return [];
        }

        return array_map('intval', SQLSelect::create('"' . $column . '"', $live, ['"ID" = ?' => $recordId])->execute()->column());
    }

    /**
     * Has this link already been moved to LinkField?
     * The id then is the id of a LinkField link that is owned by this owner and relation.
     */
    private function hasNewLink(int $recordId, string $relation, int $linkId): bool
    {
        return SQLSelect::create('COUNT(*)', $this->newLinkTable(), [
            '"ID" = ?' => $linkId,
            '"OwnerID" = ?' => $recordId,
            '"OwnerRelation" = ?' => $relation,
        ])->execute()->value() > 0;
    }

    /**
     * Points the rows of one record in the draft, live and versions table at the new links, in one go
     * (a new id can be the same number as another old id so it can not be done link by link).
     * It does not use write() so the owner is not changed in any other way (no new version, no modified date).
     *
     * @param array<int, int> $map old link id => new link id (0 = no link)
     */
    private function repointOwner(string $ownerTable, string $column, int $recordId, array $map): void
    {
        $cases = '';
        $params = [];
        foreach ($map as $oldId => $newId) {
            $cases .= ' WHEN ? THEN ?';
            array_push($params, $oldId, $newId);
        }

        foreach ($this->getTablesWithColumn($ownerTable, $column) as $table => $recordColumn) {
            $in = DB::placeholders($map);
            DB::prepared_query(
                sprintf(
                    'UPDATE "%1$s" SET "%2$s" = CASE "%2$s"%3$s END WHERE "%4$s" = ? AND "%2$s" IN (%5$s)',
                    $table,
                    $column,
                    $cases,
                    $recordColumn,
                    $in
                ),
                [...$params, $recordId, ...array_keys($map)]
            );
        }
    }

    // ######################
    // ## many_many
    // ######################

    /**
     * @param array<string, string> $spec
     *
     * @return array<string>
     */
    private function migrateManyManyRelation(string $ownerClass, string $relation, array $spec, string $oldTable, bool $dryRun, PolyOutput $output): array
    {
        $schema = DataObject::getSchema();
        $ownerTable = $schema->tableName($ownerClass);
        $joinTable = $spec['table'] ?? $ownerTable . '_' . $relation;
        $ownerColumn = $spec['owner_column'] ?? $ownerTable . 'ID';
        $linkColumn = $spec['link_column'] ?? $oldTable . 'ID';
        $sortColumn = $spec['sort_column'] ?? 'Sort';

        if (! DB::get_schema()->hasTable($joinTable)) {
            $output->writeln(sprintf('Nothing to do for %s (%s): there is no "%s" table.', $ownerClass, $relation, $joinTable));

            return [];
        }

        $order = DB::get_schema()->hasField($joinTable, $sortColumn) ? '"' . $sortColumn . '", "ID"' : '"ID"';
        $rowsByOwner = [];
        foreach (DB::query(sprintf('SELECT "%s" AS "OwnerID", "%s" AS "LinkID" FROM "%s" WHERE "%s" > 0 ORDER BY %s', $ownerColumn, $linkColumn, $joinTable, $ownerColumn, $order)) as $row) {
            $rowsByOwner[(int) $row['OwnerID']][] = (int) $row['LinkID'];
        }

        $statuses = [];
        foreach ($rowsByOwner as $recordId => $oldIds) {
            $label = sprintf('%s #%d (%s)', $ownerClass, $recordId, $relation);
            if (! $this->ownerExists($ownerClass, $recordId)) {
                $output->writeln(sprintf('SKIPPED %s: the owner does not exist, %d link(s) not migrated', $label, count($oldIds)));
                array_push($statuses, ...array_fill(0, count($oldIds), 'skipped'));

                continue;
            }

            if ($this->ownerHasNewLinks($recordId, $relation)) {
                array_push($statuses, ...array_fill(0, count($oldIds), 'already done'));

                continue;
            }

            DB::get_conn()->transactionStart();
            try {
                // the table of the class itself is gone when it only has a many_many, so ask the base table
                $isLive = $this->getLiveLinkIds($ownerClass, $schema->baseDataTable($ownerClass), 'ID', $recordId) !== [];
                $recordStatuses = [];
                $sort = 0;
                foreach ($oldIds as $oldId) {
                    [$status, $newId] = $this->migrateOldLink($ownerClass, $relation, $recordId, $oldId, $oldTable, $isLive, $sort + 1, $dryRun, $label, $output);
                    $recordStatuses[] = $status;
                    if ($newId > 0) {
                        $sort++;
                    }
                }

                DB::get_conn()->transactionEnd();
                array_push($statuses, ...$recordStatuses);
            } catch (Throwable $e) {
                DB::get_conn()->transactionRollback();
                $output->writeln(sprintf('ERROR %s: %s', $label, $e->getMessage()));
                $statuses[] = 'failed';
            }
        }

        return $statuses;
    }

    private function ownerExists(string $ownerClass, int $recordId): bool
    {
        return SQLSelect::create('COUNT(*)', DataObject::getSchema()->baseDataTable($ownerClass), ['"ID" = ?' => $recordId])->execute()->value() > 0;
    }

    private function ownerHasNewLinks(int $recordId, string $relation): bool
    {
        return SQLSelect::create('COUNT(*)', $this->newLinkTable(), [
            '"OwnerID" = ?' => $recordId,
            '"OwnerRelation" = ?' => $relation,
        ])->execute()->value() > 0;
    }

    // ######################
    // ## one old link
    // ######################

    /**
     * Creates the new link for one old link and returns [status, new link id].
     * The new id is 0 if the old link is gone or empty, so there is nothing to point at.
     *
     * @return array{0: string, 1: int}
     */
    private function migrateOldLink(
        string $ownerClass,
        string $relation,
        int $recordId,
        int $oldId,
        string $oldTable,
        bool $publish,
        int $sort,
        bool $dryRun,
        string $label,
        PolyOutput $output
    ): array {
        $oldRow = SQLSelect::create('*', $oldTable, ['"ID" = ?' => $oldId])->execute()->record();
        if (! $oldRow) {
            $output->writeln(sprintf('SKIPPED %s: old link #%d does not exist, link removed', $label, $oldId));

            return ['skipped', 0];
        }

        $newLink = $this->buildNewLink($oldRow);
        if (! $newLink) {
            $output->writeln(sprintf('SKIPPED %s: old link #%d is empty, link removed', $label, $oldId));

            return ['skipped', 0];
        }

        if ($dryRun) {
            $output->writeln(sprintf('WOULD MIGRATE %s: old link #%d to %s', $label, $oldId, $newLink::class));

            return ['migrated', -1];
        }

        $newLink->OwnerID = $recordId;
        $newLink->OwnerClass = $this->getOwnerClassName($ownerClass, $recordId);
        $newLink->OwnerRelation = $relation;
        if ($sort > 0) {
            $newLink->Sort = $sort;
        }

        Versioned::withVersionedMode(static function () use ($newLink, $publish): void {
            Versioned::set_stage(Versioned::DRAFT);
            $newLink->write();
            if ($publish && $newLink->hasExtension(Versioned::class)) {
                $newLink->publishSingle();
            }
        });

        $output->writeln(sprintf('MIGRATED %s: old link #%d to %s #%d%s', $label, $oldId, $newLink::class, $newLink->ID, $publish ? '' : ' (draft)'));

        return ['migrated', (int) $newLink->ID];
    }

    /**
     * The class the owner record really is (it can be a subclass of the class that has the relation).
     */
    private function getOwnerClassName(string $ownerClass, int $recordId): string
    {
        $base = DataObject::getSchema()->baseDataTable($ownerClass);
        $name = SQLSelect::create('"ClassName"', $base, ['"ID" = ?' => $recordId])->execute()->value();
        if (! $name && DB::get_schema()->hasTable($base . '_Versions')) {
            $name = SQLSelect::create('"ClassName"', $base . '_Versions', ['"RecordID" = ?' => $recordId], ['"Version"' => 'DESC'], [], [], 1)->execute()->value();
        }

        return $name && class_exists((string) $name) ? (string) $name : $ownerClass;
    }

    /**
     * Creates (does not write) the LinkField link for an old row, or null if there is nothing worth migrating.
     * An old link of a type we do not know about is an error: it is never dropped silently.
     */
    private function buildNewLink(array $oldRow): ?Link
    {
        $oldType = (string) ($oldRow['Type'] ?? '');
        if ($oldType === '') {
            return null;
        }

        $type = ((array) $this->config()->get('link_types'))[$oldType] ?? null;
        if (! $type) {
            throw new RuntimeException(sprintf('old link #%d has the type "%s" that is not in link_types', $oldRow['ID'], $oldType));
        }

        $mainColumn = (string) array_key_first($type['fields']);
        if (empty($oldRow[$mainColumn])) {
            return null;
        }

        $values = [];
        foreach ($type['fields'] + (array) $this->config()->get('base_link_columns') as $oldColumn => $newField) {
            $values[$newField] = $oldRow[$oldColumn] ?? null;
        }

        /** @var Link $link */
        $link = Injector::inst()->create($type['class']);
        $anchor = (string) ($values['Anchor'] ?? '');
        if ($anchor !== '' && $link->hasField('QueryString')) {
            [$values['Anchor'], $values['QueryString']] = $this->splitAnchor($anchor);
        }

        // the old module put the anchor behind the url, LinkField only has an anchor for pages
        if ($oldType === 'URL' && ! empty($oldRow['Anchor']) && ! str_contains((string) $oldRow['URL'], '#')) {
            $values['ExternalUrl'] .= '#' . ltrim((string) $oldRow['Anchor'], '#');
        }

        $link->update($values);

        return $link;
    }

    /**
     * The old anchor could be "#anchor", "anchor", "?a=b" or "#anchor?a=b".
     *
     * @return array{0: string, 1: string} anchor, query string
     */
    private function splitAnchor(string $old): array
    {
        if (str_starts_with($old, '?')) {
            $parts = explode('#', $old, 2);

            return [ltrim($parts[1] ?? '', '#'), ltrim($parts[0], '?')];
        }

        if (str_starts_with($old, '#')) {
            $parts = explode('?', $old, 2);

            return [ltrim($parts[0], '#'), ltrim($parts[1] ?? '', '?')];
        }

        return [$old, ''];
    }

    // ######################
    // ## check
    // ######################

    /**
     * Every has_one row (draft, live and versions) has to be 0 or point at a link of this owner and relation.
     */
    private function verify(PolyOutput $output): void
    {
        $linkTable = $this->newLinkTable();
        $problems = [];
        foreach ((array) $this->config()->get('relations') as $ownerClass => $relations) {
            foreach ((array) $relations as $relation) {
                $column = $relation . 'ID';
                $ownerTable = DataObject::getSchema()->tableForField((string) $ownerClass, $column);
                foreach ($this->getTablesWithColumn((string) $ownerTable, $column) as $table => $recordColumn) {
                    $bad = DB::query(sprintf(
                        'SELECT COUNT(*) FROM "%1$s" t LEFT JOIN "%2$s" l ON l."ID" = t."%3$s" AND l."OwnerID" = t."%4$s" AND l."OwnerRelation" = \'%5$s\' WHERE t."%3$s" > 0 AND l."ID" IS NULL',
                        $table,
                        $linkTable,
                        $column,
                        $recordColumn,
                        Convert::raw2sql($relation)
                    ))->value();
                    if ((int) $bad > 0) {
                        $problems[] = sprintf('%s.%s: %d row(s) point at a link that is not an owned LinkField link', $table, $column, $bad);
                    }
                }
            }
        }

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $output->writeln('CHECK FAILED ' . $problem);
            }

            throw new RuntimeException('The check after migrating failed: ' . implode('; ', $problems));
        }

        $output->writeln('Check passed: every migrated row points at a link that is owned by that owner.');
    }

    // ######################
    // ## helpers
    // ######################

    private function newLinkTable(): string
    {
        return DataObject::getSchema()->baseDataTable(Link::class);
    }

    private function isVersioned(string $class): bool
    {
        return (bool) DataObject::singleton($class)->hasExtension(Versioned::class);
    }

    private function describeTotals(array $totals): string
    {
        $parts = [];
        foreach ($totals as $label => $count) {
            $parts[] = $count . ' ' . $label;
        }

        return implode(', ', $parts);
    }
}
