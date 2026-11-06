<?php

namespace Sunnysideup\DatabaseMigrations\Admin;

use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Security\DefaultAdminService;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use Sunnysideup\DatabaseMigrations\Api\AtomicMigrationApi;
use Sunnysideup\DatabaseMigrations\Model\AtomicMigrationModel;
use Sunnysideup\DatabaseMigrations\Model\AtomicMigrationModelAttempt;
use Throwable;

class AtomicMigrationAdmin extends ModelAdmin
{
    private static string $url_segment = 'database-migration-admin';

    private static string $menu_title = 'Database Migrations';

    private static string $menu_icon_class = 'font-icon-database';

    private static array $managed_models = [
        AtomicMigrationModel::class,
        AtomicMigrationModelAttempt::class,
    ];

    public function canView($member = null): bool
    {
        if (! $member) {
            $member = Security::getCurrentUser();
        }

        if (! $member instanceof Member) {
            return false;
        }

        return DefaultAdminService::isDefaultAdmin($member->Email);
    }

    /**
     * Migrations are never run automatically, so we make sure that
     * the list shows which ones are recommended to run right now.
     */
    public function getEditForm($id = null, $fields = null)
    {
        $recommended = [];
        $changed = [];
        try {
            $statuses = AtomicMigrationApi::inst()->syncStatuses();
            $recommended = $statuses['Recommended'];
            $changed = $statuses['Changed'];
        } catch (Throwable $e) {
            // the list itself is still useful without the up-to-date flags
        }

        $form = parent::getEditForm($id, $fields);

        if ($this->modelClass === AtomicMigrationModel::class) {
            $html = '';
            if ($recommended !== []) {
                $count = count($recommended);
                $command = AtomicMigrationApi::inst()->getRunAllCommand();
                $html .= '<div class="message warning" style="margin-bottom:15px;">'
                    . '<strong>NOTE: ' . $count . ' migration' . ($count === 1 ? ' is' : 's are') . ' recommended to run.</strong> '
                    . 'Migrations are never run automatically. '
                    . '<a href="/dev/tasks/' . AtomicMigrationApi::RUN_ALL_SEGMENT . '" target="_blank">Run all recommended migrations</a>'
                    . ' or on the command line: <code>' . $command . '</code>'
                    . '</div>';
            }
            if ($changed !== []) {
                $count = count($changed);
                $html .= '<div class="message info" style="margin-bottom:15px;">'
                    . $count . ' migration' . ($count === 1 ? ' has' : 's have') . ' changed since '
                    . ($count === 1 ? 'it was' : 'they were') . ' last run (see "Changed since last run"). '
                    . 'This is for your information only and is not a reason to run ' . ($count === 1 ? 'it' : 'them') . ' again.'
                    . '</div>';
            }
            if ($html !== '') {
                $form->Fields()->unshift(LiteralField::create('RecommendedMigrationsNote', $html));
            }
        }

        return $form;
    }
}
