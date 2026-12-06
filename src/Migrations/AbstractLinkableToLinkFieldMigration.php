<?php

declare(strict_types=1);

namespace Sunnysideup\DatabaseMigrations\Migrations;

use RuntimeException;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\DatabaseMigrations\Interfaces\AtomicMigrationInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * Migrates has_one links from the old Linkable-style `Link` table
 * (sheadawson/silverstripe-linkable, gorriecoe/silverstripe-link and forks of them)
 * to silverstripe/linkfield.
 *
 * Extend this class, give it a command name and list the has_one relations to migrate:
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
 * }
 * ```
 *
 * Before running, change the relation in your code from the old Link class to
 * SilverStripe\LinkField\Models\Link and run dev/build. The old data stays in the
 * old table (never deleted), and the `<Relation>ID` column of the owner is repointed
 * at a new LinkField link that is owned by (and published with) that owner.
 *
 * It is safe to run more than once: owners that already have a LinkField link
 * are skipped. Use --dryrun to see what would happen without changing anything.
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
                foreach ($this->migrateRelation((string) $ownerClass, (string) $relation, $oldTable, $dryRun, $output) as $status) {
                    $totals[$status]++;
                }
            }
        }

        $output->writeln(($dryRun ? 'DRY RUN, nothing changed. ' : '') . 'Result: ' . $this->describeTotals($totals));
        if ($totals['failed'] > 0) {
            // the atomic migration api only records a failure when an exception is thrown
            throw new RuntimeException(sprintf('%d link(s) could not be migrated, see the output.', $totals['failed']));
        }

        return Command::SUCCESS;
    }

    /**
     * @return array<string> one status per owner: migrated, already done, skipped or failed
     */
    private function migrateRelation(string $ownerClass, string $relation, string $oldTable, bool $dryRun, PolyOutput $output): array
    {
        $column = $relation . 'ID';
        $schema = DataObject::getSchema();
        $ownerTable = $schema->tableForField($ownerClass, $column);
        if (! $ownerTable) {
            $output->writeln(sprintf('ERROR: %s has no has_one "%s" (is dev/build done?)', $ownerClass, $relation));

            return ['failed'];
        }

        $statuses = [];
        foreach ($this->getOwnersWithLink($ownerClass, $column) as $owner) {
            $label = sprintf('%s #%d (%s)', $ownerClass, $owner->ID, $relation);
            $oldId = (int) $owner->getField($column);
            try {
                $statuses[] = $this->migrateOwner($owner, $relation, $oldId, $ownerTable, $oldTable, $dryRun, $label, $output);
            } catch (Throwable $e) {
                $output->writeln(sprintf('ERROR %s: %s', $label, $e->getMessage()));
                $statuses[] = 'failed';
            }
        }

        return $statuses;
    }

    private function getOwnersWithLink(string $ownerClass, string $column): iterable
    {
        $get = static fn () => DataObject::get($ownerClass)->filter([$column . ':GreaterThan' => 0]);

        return $this->isVersioned($ownerClass)
            ? Versioned::withVersionedMode(static function () use ($get) {
                Versioned::set_stage(Versioned::DRAFT);

                return $get()->toArray();
            })
            : $get();
    }

    private function migrateOwner(
        DataObject $owner,
        string $relation,
        int $oldId,
        string $ownerTable,
        string $oldTable,
        bool $dryRun,
        string $label,
        PolyOutput $output
    ): string {
        if ($this->hasNewLink($owner, $relation, $oldId)) {
            return 'already done';
        }

        $oldRow = SQLSelect::create('*', $oldTable, ['"ID" = ?' => $oldId])->execute()->record();
        if (! $oldRow) {
            $output->writeln(sprintf('SKIPPED %s: old link #%d does not exist, link removed', $label, $oldId));
            $this->repointOwner($owner, $relation . 'ID', $ownerTable, 0, $dryRun);

            return 'skipped';
        }

        $newLink = $this->buildNewLink($oldRow);
        if (! $newLink) {
            $output->writeln(sprintf('SKIPPED %s: old link #%d is empty or of an unknown type, link removed', $label, $oldId));
            $this->repointOwner($owner, $relation . 'ID', $ownerTable, 0, $dryRun);

            return 'skipped';
        }

        if ($dryRun) {
            $output->writeln(sprintf('WOULD MIGRATE %s: old link #%d to %s', $label, $oldId, $newLink::class));

            return 'migrated';
        }

        DB::get_conn()->transactionStart();
        try {
            $newLink->OwnerID = $owner->ID;
            $newLink->OwnerClass = $owner->ClassName;
            $newLink->OwnerRelation = $relation;
            $newLink->write();
            if ($this->isOwnerPublished($owner, $ownerTable)) {
                $newLink->publishSingle();
            }
            $this->repointOwner($owner, $relation . 'ID', $ownerTable, (int) $newLink->ID, false, $oldId);
            DB::get_conn()->transactionEnd();
        } catch (Throwable $e) {
            DB::get_conn()->transactionRollback();
            throw $e;
        }

        $output->writeln(sprintf('MIGRATED %s: old link #%d to %s #%d', $label, $oldId, $newLink::class, $newLink->ID));

        return 'migrated';
    }

    /**
     * Has this owner already been moved to LinkField?
     * The column then holds the id of a LinkField link that is owned by this owner and relation.
     */
    private function hasNewLink(DataObject $owner, string $relation, int $linkId): bool
    {
        $table = DataObject::getSchema()->tableName(Link::class);

        return SQLSelect::create('COUNT(*)', $table, [
            '"ID" = ?' => $linkId,
            '"OwnerID" = ?' => $owner->ID,
            '"OwnerRelation" = ?' => $relation,
        ])->execute()->value() > 0;
    }

    /**
     * Creates (does not write) the LinkField link for an old row, or null if there is nothing worth migrating.
     */
    private function buildNewLink(array $oldRow): ?Link
    {
        $types = (array) $this->config()->get('link_types');
        $type = $types[$oldRow['Type'] ?? ''] ?? null;
        if (! $type) {
            return null;
        }

        $mainColumn = (string) array_key_first($type['fields']);
        if (empty($oldRow[$mainColumn])) {
            return null;
        }

        $values = [];
        foreach ($type['fields'] + (array) $this->config()->get('base_link_columns') as $oldColumn => $newField) {
            $values[$newField] = $oldRow[$oldColumn] ?? null;
        }

        // the old module put the anchor behind the url, LinkField only has an anchor for pages
        if (($oldRow['Type'] ?? '') === 'URL' && ! empty($oldRow['Anchor']) && ! str_contains((string) $oldRow['URL'], '#')) {
            $values['ExternalUrl'] .= '#' . ltrim((string) $oldRow['Anchor'], '#');
        }

        /** @var Link $link */
        $link = Injector::inst()->create($type['class']);
        $link->update($values);

        return $link;
    }

    /**
     * Points the owner at the new link in the draft table and, if there are any, the live and versions tables.
     * It does not use write() so the owner is not changed in any other way (no new version, no modified date).
     */
    private function repointOwner(DataObject $owner, string $column, string $ownerTable, int $newId, bool $dryRun, ?int $oldId = null): void
    {
        if ($dryRun) {
            return;
        }

        $schema = DB::get_schema();
        $oldId ??= (int) $owner->getField($column);
        $targets = [
            $ownerTable => ['"ID" = ?' => $owner->ID],
            $ownerTable . '_Live' => ['"ID" = ?' => $owner->ID, "\"{$column}\" = ?" => $oldId],
            $ownerTable . '_Versions' => ['"RecordID" = ?' => $owner->ID, "\"{$column}\" = ?" => $oldId],
        ];
        foreach ($targets as $table => $where) {
            if ($schema->hasTable($table) && $schema->hasField($table, $column)) {
                SQLUpdate::create($table, [$column => $newId], $where)->execute();
            }
        }
    }

    private function isOwnerPublished(DataObject $owner, string $ownerTable): bool
    {
        if (! $this->isVersioned($owner::class)) {
            // not versioned: nothing else will ever publish the link
            return true;
        }

        return SQLSelect::create('COUNT(*)', $ownerTable . '_Live', ['"ID" = ?' => $owner->ID])->execute()->value() > 0;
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
