## Fixed
- `DatabaseAdminExtension.php` (root) / `src/Extensions/DatabaseAdminExtension.php`: root copy held the SS6 version while the autoloaded src copy was the old one (with leftover REPLACEMENT marker); moved the SS6 version into `src/` (duplicate class removed).
- `_config/config.yml`: extension target `SilverStripe\Dev\DbBuild` -> `SilverStripe\Dev\Command\DbBuild`.
- `src/Tasks/RunAtomicMigrations.php`: converted to SS6 BuildTask API (`execute(InputInterface, PolyOutput)`, `$commandName`, static `$description`, `dryrunonly` option).
- `src/Api/AtomicMigrationApi.php`: tasks are run with `run(InputInterface, PolyOutput)`; CLI command is now `sake tasks:run-atomic-migrations`.
- `src/Model/AtomicMigrationModel.php`: URLSegment derived from `getNameWithoutNamespace()` instead of removed `segment` config.

## ⚠️ Upgrade work still to do
- Migration tasks in consuming projects must be SS6 BuildTasks (`execute(InputInterface, PolyOutput)`).
