# Breaking changes: 5 -> main

Compared: `5` (5d49190) -> `main` (e685644), generated 2026-12-07.

## Summary

The `main` branch targets Silverstripe framework 6 and admin 3. Migration tasks now use the new `BuildTask` API (`InputInterface`/`PolyOutput`), and the CLI command, config target and task options changed.

## Breaking changes

### PHP

- `AtomicMigrationApi::run()` has new optional parameters `?InputInterface $input`, `?PolyOutput $output`. It now calls `$task->run($input, $output)` instead of `$task->run(new HTTPRequest('GET', '/'))`. Migration tasks that implement `run(HTTPRequest $request)` will break. Migrate them to the framework 6 `BuildTask` API (`execute(InputInterface, PolyOutput): int`, `getOptions()`). Migrations must not rely on the request object any more.
- `RunAtomicMigrations`: `$segment` config and `run($request)` are removed. Use `protected static string $commandName` and `execute()` instead. `$title` and `$description` are now typed (`protected string $title`, `protected static string $description`). Subclasses or code calling `->run($request)` must be updated.
- `RunAtomicMigrations` URL query `?dryrunonly=1` still works through the framework, but options are now defined via `getOptions()` (`--dryrunonly`).
- `DatabaseAdminExtension::onAfterBuild()` signature changed from `(bool $quiet, bool $populate, bool $testMode)` to `(PolyOutput $output, bool $populate, bool $testMode)`. The extension now extends `DbBuild` and writes to `$output` instead of `echo`. Subclasses or callers must adapt.
- `AtomicMigrationModel::onBeforeWrite()` and `AtomicMigrationModelAttempt::onBeforeWrite()` are now `protected` (were `public`). Callers outside the class will fail.
- `AtomicMigrationApi::getRunAllCommand()` now returns `vendor/bin/sake tasks:run-atomic-migrations` (was `vendor/bin/sake dev/tasks/run-atomic-migrations`). Scripts relying on the old command string or the `dev/tasks/` CLI path need updating.
- `AtomicMigrationModel` `URLSegment` auto-populate now uses `$task::getNameWithoutNamespace()` instead of the task's `segment` config. Newly created records may get different URL segments (unconfirmed impact on existing data).
- `AtomicMigrationModel::getHasSignatureChanged()` returns `false` when the new `IgnoreChangesForever` flag is set.

### Database

- New field `IgnoreChangesForever` (Boolean) on `AtomicMigrationModel`. Run `dev/build`. Not data-losing.

### Configuration

- `_config/config.yml`: the extension is now applied to `SilverStripe\Dev\Command\DbBuild` instead of `SilverStripe\ORM\DatabaseAdmin`. Projects that referenced the old target for this extension must update it.

### Composer

- `silverstripe/framework` `^5.0` -> `^6.3.10`.
- `silverstripe/admin` `^2.0` -> `^3.0`.
- The module can no longer be installed on Silverstripe 5 projects (PHP requirements follow framework 6).
- `silverstripe/linkfield` is only suggested, and is needed for the new `AbstractLinkableToLinkFieldMigration`.
