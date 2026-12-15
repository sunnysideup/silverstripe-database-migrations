# Database Migrations for Silverstripe

[![Build Status](https://travis-ci.org/sunnysideup/silverstripe-database-migrations.svg?branch=master)](https://travis-ci.org/sunnysideup/silverstripe-database-migrations)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-database-migrations/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-database-migrations/?branch=master)
[![codecov.io](https://codecov.io/github/sunnysideup/silverstripe-database-migrations/coverage.svg?branch=master)](https://codecov.io/github/sunnysideup/silverstripe-database-migrations?branch=master)

[![Latest Stable Version](https://poser.pugx.org/sunnysideup/database-migrations/version)](https://packagist.org/packages/sunnysideup/database-migrations)
[![License](https://poser.pugx.org/sunnysideup/database-migrations/license)](https://packagist.org/packages/sunnysideup/database-migrations)
[![Monthly Downloads](https://poser.pugx.org/sunnysideup/database-migrations/d/monthly)](https://packagist.org/packages/sunnysideup/database-migrations)

## tl;dr

### Overview

This module tracks your migration BuildTasks across all environments and tells you which ones still need to be run.

**Problem it solves:** Remembering to run upgrade tasks on every server instance (dev, staging, production) is error-prone. This module tracks every migration and, at the end of `dev/build`, shows a very clear NOTE listing the migrations that are recommended to run.

**Nothing is ever run automatically.** `dev/build` only suggests; you run the migrations on purpose.

### Features

- **Suggest Only**: `dev/build` never runs a migration. It prints a clear NOTE at the end listing what is recommended to run
- **Recommended in the CMS**: the model admin lists migrations that are recommended to run (at the top, flagged "Recommended to run")
- **Run Once**: a migration that has run successfully is not recommended again
- **Tracking**: Records all migration attempts with success/failure status
- **Admin Interface**: View migration history in the CMS at `/admin/database-migration-admin`, but only when you are logged-in as default admin.
- **Signature Tracking**: Detects when the code of a migration has changed since it was run and notes this (it is never a reason to run it again)
- **Error Handling**: Captures and stores error messages for failed migrations

### Installation

```bash
composer require sunnysideup/database-migrations
```

Then run:
```bash
sake dev/build flush=1
```

At the end of the build you will see something like:

```
================================================================================
  NOTE: 1 DATABASE MIGRATION IS RECOMMENDED TO RUN - NOT RUN AUTOMATICALLY
================================================================================
      vendor/bin/sake dev/tasks/run-atomic-migrations
```

In a terminal this message is shown in red (white on red banner, bold red text).
Colour is switched off when output is piped or when the `NO_COLOR` environment variable is set.

Run that task to run all recommended migrations (and record them as done).
Add `dryrunonly=1` to only list them.

### Usage

There are two ways to register a BuildTask as an atomic migration:

#### Option 1: Implement the Interface (Recommended)

This is best for code you control. Implement `AtomicMigrationInterface` in your BuildTask:

```php
<?php

use SilverStripe\Dev\BuildTask;
use Sunnysideup\DatabaseMigrations\Interfaces\AtomicMigrationInterface;

class MyUpgradeTask extends BuildTask implements AtomicMigrationInterface
{
    private static $segment = 'my-upgrade-task';
    
    protected $title = 'My Upgrade Task';
    
    protected $description = 'Migrates old data to new format';

    /**
     * Lower numbers are done before higher numbers.
     * The default number is 0.
     */
    public function getSortAtomicMigrationSortNumber(): int
    {
        return -1000;
    }
    
    public function run($request)
    {
        // Your migration code here
        echo "Running migration...\n";
        
        // Example: Update all products
        $products = Product::get();
        foreach ($products as $product) {
            $product->NewField = $product->OldField;
            $product->write();
        }
        
        echo "Migration complete!\n";
    }
    
    /**
     * Return true if this task should run again after a failure
     * Return false if it should only run once (even if it failed)
     */
    public function canRunAgainOnFailure(): bool
    {
        // Return true if safe to retry on failure
        return true;
        
        // Return false if the task made partial changes
        // and re-running could cause data corruption
        // return false;
    }
}
```

#### Option 2: Add to Configuration (For Third-Party Tasks)

This is useful for registering BuildTasks from modules you don't control:

Create or edit `app/_config/database-migrations.yml`:

```yaml
---
Name: app-database-migrations
After: 
  - '#database-migrations'
---
Sunnysideup\DatabaseMigrations\Api\AtomicMigrationApi:
  also_run:
     Vendor\Module\Tasks\SomeThirdPartyTask: 10
     AnotherVendor\AnotherModule\Tasks\AnotherTask: 20
```

**Note:** Tasks added via configuration don't support the `canRunAgainOnFailure()` check, so they will always attempt to re-run if they failed.

### How It Works

1. During `dev/build`, the module finds all classes implementing `AtomicMigrationInterface` (including classes that only inherit it from a parent class, plus any configured in `also_run`)
2. For each task, it checks if it has ever been run successfully
3. If not, the migration is flagged as "recommended to run". **It is not run.**
4. At the very end of `dev/build` a NOTE lists all recommended migrations and how to run them
5. You run `vendor/bin/sake dev/tasks/run-atomic-migrations` (or use the link in the CMS)
6. Each run is recorded as an attempt (success / failure with error message)
7. Successful migrations are no longer recommended (even if their code changes later); failed migrations stay recommended only if `canRunAgainOnFailure()` returns `true`

#### Signature (File Hash) Tracking

The module calculates an MD5 hash (the "signature") of your migration task file and stores it with every attempt.
If you change the task code after it has been run:

- The signature no longer matches the one from the last run
- This is **noted** (at the end of `dev/build`, and in the CMS as "Changed since last run")
- It is **not** a reason to run the migration again: it is not recommended and never run automatically
- If you really do want to run it again, delete its attempt(s) in the database, or run the task directly
- To stop it showing as changed, mark it as done: `vendor/bin/sake tasks:run-atomic-migrations --acknowledgechanged`
  (or `dev/tasks/run-atomic-migrations?acknowledgechanged=1`). This stores the current hash on the latest attempt of
  every changed migration. Nothing is run. A later edit of the file is noted again.
- To never note changes to a migration again (even after future edits), mark it done forever:
  `vendor/bin/sake tasks:run-atomic-migrations --markdoneforever` (or `?markdoneforever=1`).
  This sets `IgnoreChangesForever` on the migration (new field: run dev/build). Nothing is run.
- Both options apply to all changed migrations; add `--class="Some\Task\Class"` (or `?class=...`) to only do one.

### Ready-made migrations

#### Linkable / gorriecoe links to silverstripe/linkfield

`Sunnysideup\DatabaseMigrations\Migrations\AbstractLinkableToLinkFieldMigration` moves links from the old
`Link` table (sheadawson/silverstripe-linkable, gorriecoe/silverstripe-link and forks) to `silverstripe/linkfield`
(install it first; it is only a suggestion of this module).
It is abstract so it is never recommended by itself: extend it in your project and list the relations.

1. In your code, change the relations and the form fields, then run `dev/build`:
   - `has_one` stays a `has_one`, but points at `SilverStripe\LinkField\Models\Link` and uses `SilverStripe\LinkField\Form\LinkField` (no third argument).
   - `many_many` becomes `has_many` on `Link::class . '.Owner'` and uses `SilverStripe\LinkField\Form\MultiLinkField`.
2. Add a task:

```php
class MigrateSidebarActionLinks extends AbstractLinkableToLinkFieldMigration
{
    protected static string $commandName = 'migrate-sidebar-action-links';

    protected string $title = 'Migrate sidebar action links to LinkField';

    private static array $relations = [
        MenuItem::class => ['SidebarAction'],
    ];

    private static array $many_many_relations = [
        Menu::class => ['Buttons' => []],
    ];
}
```

3. Try it: `vendor/bin/sake tasks:migrate-sidebar-action-links --dryrun`, then run it with `vendor/bin/sake tasks:run-atomic-migrations`.

What it does:

- **has_one:** every old link id found in the draft, live **and versions** table of an owner gets its own new link of the right type (URL, Email, Phone, File or Page) with the text, "open in new window" and, for pages, the anchor and query string. The new link is owned by that owner and every row that pointed at the old link is repointed at it (in one statement per table, because new ids can be the same numbers as old ids).
- **many_many:** every row of the join table becomes a new link owned by the owner (so a link that was shared is copied), in the order of the join table's `Sort` column. Settings per relation (all optional): `table`, `owner_column`, `link_column`, `sort_column`.
- New links are published when the owner row they come from is published (or when the owner is not versioned). Links that are only in older versions, or only in the draft, stay draft.
- Old links that do not exist (any more) are set to `0` on the owner rows. The new link table has its own ids, so an old id could otherwise show an unrelated link. Old links that are empty (nothing to link to) are treated the same.
- An old link of a type that is not in `link_types` is an **error** (nothing is dropped silently): add the type to `link_types` and run again.
- The old table (and the old join table) is never changed or deleted.
- Every owner is migrated in one transaction: it is either done or untouched. Any error fails the run (and is listed in the output); it is safe to run again, owners that are done are skipped.
- When it has finished it checks that every migrated row points at a link that is owned by that owner and fails the run if not.

Things to know:

- The new `ExternalUrl` is a `Varchar(255)`, the old `URL` was `Text`. If you have longer URLs the migration fails for that owner (it never cuts a URL). Widen the column in YAML and run `dev/build`:
  `SilverStripe\LinkField\Models\ExternalLink: { db: { ExternalUrl: 'Varchar(2000)' } }`
- A class that only had the `many_many` (no other fields) no longer has a table of its own after `dev/build`: the old tables are renamed `_obsolete_...` (data kept). The migration takes this into account.

Config (`private static`): `old_link_table` (default `Link`), `relations`, `many_many_relations`, `link_types` and `base_link_columns` (column mappings).

### Viewing Migration Status

Visit `/admin/database-migration-admin` in your CMS to view:

- **Migration Tasks**: All registered migrations and their status
  - Recommended to run (yes / no), listed first
  - Status: Recommended to run, Not yet run, Success, Success (changed since), or Failed
  - Changed since last run (signature changed; information only)
  - Number of attempts
  - Current file hash
  
- **Migration Attempts**: Detailed history of each run
  - Success/failure status
  - Error messages for failures
  - Whether the attempt used the current code version
  - Timestamp of each attempt

### Best Practices

#### 1. Make Migrations Idempotent

Write migrations that can safely run multiple times:

```php
// GOOD: Check before creating
public function run($request)
{
    $page = HomePage::get()->first();
    if (!$page) {
        $page = HomePage::create();
        $page->Title = 'Home';
        $page->write();
        $page->publishSingle();
    }
}

// BAD: Always creates, could cause duplicates
public function run($request)
{
    $page = HomePage::create();
    $page->Title = 'Home';
    $page->write();
}
```

#### 2. Use Descriptive Names

```php
// GOOD
class MigrateProductPricesToNewCurrencyFormat extends BuildTask

// BAD
class UpdateProducts extends BuildTask
```

#### 3. Handle Failures Gracefully

```php
public function run($request)
{
    $products = Product::get();
    $count = 0;
    $errors = 0;
    
    foreach ($products as $product) {
        try {
            // Migration logic
            $product->NewField = $this->transformData($product->OldField);
            $product->write();
            $count++;
        } catch (Exception $e) {
            $errors++;
            echo "Error migrating product {$product->ID}: {$e->getMessage()}\n";
        }
    }
    
    echo "Migrated {$count} products with {$errors} errors\n";
    
    // Throw exception if there were errors so the attempt is marked as failed
    if ($errors > 0) {
        throw new Exception("Migration completed with {$errors} errors");
    }
}
```

#### 4. Consider Retry Logic

```php
public function canRunAgainOnFailure(): bool
{
    // If migration is read-only (e.g., data export), safe to retry
    // return true;
    
    // If migration modifies data, might not be safe to retry
    // return false;
    
    // Middle ground: Check if migration is partially complete
    $complete = Product::get()->filter('NewField:not', null)->count();
    $total = Product::get()->count();
    
    // If less than 50% done, safe to retry
    return $complete < ($total * 0.5);
}
```

### Troubleshooting

#### Migration Not Running

Migrations never run during `dev/build`. Run `vendor/bin/sake dev/tasks/run-atomic-migrations`.

1. Check it implements `AtomicMigrationInterface` or is in the `also_run` config
2. Run `sake dev/build flush=1` to clear caches
3. Check the admin interface to see if it's been marked as successful already

#### Migration Keeps Showing as Changed

If the file hash keeps changing:

- Ensure you're not using dynamic code that changes on every execution
- Check your editor isn't modifying line endings or whitespace

#### Migration Failed

1. Visit `/admin/database-migration-admin`
2. Click on "Migration Attempts"
3. Find the failed attempt and view the error message
4. Fix the issue in your task code
5. If `canRunAgainOnFailure()` returns `true`, just run `run-atomic-migrations` again
6. If it returns `false`, you may need to manually delete the failed attempt record

### Advanced Configuration


#### Custom Admin Permissions

The admin interface is restricted to default admins by default. To customize:

```php
<?php

namespace App\Admin;

use Sunnysideup\DatabaseMigrations\Admin\AtomicMigrationAdmin as BaseAdmin;

class AtomicMigrationAdmin extends BaseAdmin
{
    public function canView($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }
}
```

### API Reference

#### AtomicMigrationInterface

```php
interface AtomicMigrationInterface
{
    /**
     * Return true if this task should run again after a previous failure
     * Return false if it should only run once (even if it failed)
     */
    public function canRunAgainOnFailure(): bool;
}
```

#### Helpful Methods

Available on `AtomicMigrationModel`:

```php
$model->getHasRun(): bool
$model->getHasRunSuccessfully(): bool  
$model->getHasRunWithCurrentClassConfiguration(): bool
$model->getHasRunSuccessfullyWithCurrentClassConfiguration(): bool
$model->getNumberOfAttempts(): int
$model->getLastAttempt(): ?AtomicMigrationModelAttempt
$model->getStatus(): string // 'Recommended to run', 'Not yet run', 'Success', 'Success (changed since)', or 'Failed'
$model->getShouldRun(): bool // recommended to run?
$model->getHasSignatureChanged(): bool // task changed since last run? (information only)
$model->getStatusMessage(): string // Human-readable status
$model->getCurrentHash(): string
```

### Support

For issues, please visit: https://github.com/sunnysideup/silverstripe-database-migrations/issues

### Outstanding issues (Silverstripe 6 review)

- README.md / docs/en/INDEX.md: usage examples still show the old `run($request)` BuildTask API and `dev/tasks/...` / `$segment`; consuming-project migration tasks must be converted to `execute(InputInterface, PolyOutput)` - minor.
- src/Api/AtomicMigrationApi.php: mixes `DB::alteration_message()`/`echo` with `PolyOutput`, so output may be duplicated or formatted differently; verify on staging - minor.

## Requirements

See [composer.json](composer.json) for details.

### Suggested modules

See [composer.json](composer.json) for details.

## Installation

```shell
composer require sunnysideup/database-migrations
```

### Configuration

In the `_config` folder you will find the `database-migrations.yml.example`
file that shows options for the configuration of this module.

We recommend that you:

1. copy these `database-migrations.yml.example` files into your
   `app/_config` folder (where available - otherwise search for `private static $` in the module to see what can be configured)
2. remove the .example extension,
3. delete the lines you do not care about, and
4. adjust the configurations that you would like to use.

## Contributing

We welcome any contributions.
See [CONTRIBUTING.md](CONTRIBUTING.md) for more details.

## Paid assistance

You can pay us to create an improved / adapted version of this module for your own projects.
Please contact us if you like to find out more: [www.sunnysideup.co.nz](https://www.sunnysideup.co.nz).
For example, we can write tests for this module.

## Author

Sunny Side Up Ltd.

## Looking for Silverstripe Modules?

To find other modules, please visit [ssmods.com](https://ssmods.com/).
