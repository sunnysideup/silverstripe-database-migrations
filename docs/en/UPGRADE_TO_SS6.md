# Upgrading database-migrations to Silverstripe CMS 6

## 1. Requirements

- ⚠️ BREAKING CHANGE: `silverstripe/framework` is now `^6.0` and `silverstripe/admin` is now `^3.0`. The module no longer installs on SS5.

## 2. Migration tasks in your project (must be rewritten)

⚠️ BREAKING CHANGE: Every migration task in your project must be converted to the SS6 `BuildTask` API. The module now calls `$task->run(InputInterface $input, PolyOutput $output)` instead of `$task->run(HTTPRequest)`.

- Replace `public function run($request)` with `protected function execute(InputInterface $input, PolyOutput $output): int` and return `Command::SUCCESS` (or `Command::FAILURE`).
- Replace `private static $segment` with `protected static string $commandName`.
- Replace `protected $title` / `$description` with `protected string $title` and `protected static string $description`.
- Replace `$request->getVar('x')` with `getOptions()` returning `InputOption` objects, and read them with `$input->getOption('x')`.

**🚨 CRITICAL REVIEW REQUIRED: Existing migration tasks in consuming projects are not updated by this module. Until you convert them they will fail when run.**

## 3. Running migrations

⚠️ BREAKING CHANGE: The run-all entry point changed.

- CLI: `vendor/bin/sake dev/tasks/<segment>` becomes `vendor/bin/sake tasks:<segment>` (now `sake tasks:run-atomic-migrations`). Update any scripts, deploy hooks, cron jobs and docs that use the old command.
- `RunAtomicMigrations`: the `segment` config is replaced by `$commandName`. The dry-run flag is now the `--dryrunonly` CLI option (`?dryrunonly=1` is still mentioned for web use). The `dry_run_only` config still works.

## 4. Config and extension changes

- ⚠️ BREAKING CHANGE: The extension target in `_config/config.yml` changed from `SilverStripe\ORM\DatabaseAdmin` to `SilverStripe\Dev\Command\DbBuild`. If you apply your own config or extensions to `DatabaseAdmin` for this module, move them to `DbBuild`.
- ⚠️ BREAKING CHANGE: `DatabaseAdminExtension::onAfterBuild()` now has the signature `onAfterBuild(PolyOutput $output, bool $populate, bool $testMode)`. The old `bool $quiet` argument is gone, so check `$output->isQuiet()` instead. It writes via `$output->writeln()` instead of `echo`. Update any subclass of this extension.

## 5. API changes

- ⚠️ BREAKING CHANGE: `AtomicMigrationApi::run()` is now `run(?bool $dryRunOnly = false, ?InputInterface $input = null, ?PolyOutput $output = null)`. When you omit the input and output, it falls back to an empty `ArrayInput` and a `PolyOutput` (ANSI on CLI, HTML otherwise). Code that calls it with the old signature still works. Code that overrides it must be updated.
- `AtomicMigrationApi::getRunAllCommand()` now returns the `sake tasks:...` form.

## 6. Data and behaviour changes

- `AtomicMigrationModel::URLSegment` is now auto-populated from `$task::getNameWithoutNamespace()`, because the `segment` config no longer exists. It still falls back to the class name with `\` replaced by `-`.

**🚨 CRITICAL REVIEW REQUIRED: Migration records created on SS5 keep their old `URLSegment`. New records may get a different value for the same task. Check any code, links or lookups that depend on `URLSegment`, and confirm existing records are not duplicated.**

## 7. Items to verify manually

**🚨 CRITICAL REVIEW REQUIRED: Run `sake db:build` on a staging copy. Confirm the "recommended migrations" note is printed, and that nothing breaks when the migrations table is missing. This hook relies on the `DbBuild::onAfterBuild` extension point and its new argument order.**

**🚨 CRITICAL REVIEW REQUIRED: Run `sake tasks:run-atomic-migrations --dryrunonly`, then a real run, on a staging copy. Both `RunAtomicMigrations` and the API still use `DB::alteration_message()` alongside `PolyOutput`, so output may be duplicated, formatted differently or missing. Passing the default empty `ArrayInput` to child tasks that declare their own options has not been exercised.**
