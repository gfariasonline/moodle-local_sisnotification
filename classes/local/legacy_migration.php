<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_sisnotification\local;

/**
 * Moves the data left by this plugin's former component name into the current component.
 *
 * Runs once, from db/install.php, right after install.xml created the (empty) tables and before
 * capabilities, scheduled tasks and message providers are registered. When the former component
 * is not installed it does nothing.
 *
 * @package    local_sisnotification
 * @author     Thiago Serrão
 * @copyright  2026 SIS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class legacy_migration {
    /** @var string Former component name. */
    public const OLDCOMPONENT = 'local_sis_notification';

    /** @var string Current component name. */
    public const NEWCOMPONENT = 'local_sisnotification';

    /** @var int Oldest former version whose database schema matches the current install.xml. */
    public const MINVERSION = 2026101600;

    /** @var array Current table name => former table names, the first one found is used. */
    public const TABLES = [
        'local_sisnotification_rule' => ['local_sis_notification_rule'],
        'local_sisnotification_state' => ['local_sis_notification_state'],
        'local_sisnotification_send' => ['local_sis_notification_send'],
    ];

    /**
     * Whether the former component is registered in this site.
     *
     * @return bool
     */
    public static function legacy_installed(): bool {
        return get_config(self::OLDCOMPONENT, 'version') !== false;
    }

    /**
     * Migrates everything from the former component, when it is installed.
     *
     * @return bool True when a migration happened.
     */
    public static function run(): bool {
        if (!self::legacy_installed()) {
            return false;
        }

        $reason = self::blocking_reason();
        if ($reason !== null) {
            self::abort($reason[0], $reason[1]);
        }

        self::migrate_tables();
        self::migrate_config();
        self::migrate_capabilities();
        self::migrate_tasks();
        self::migrate_messages();
        self::migrate_files();
        self::forget_legacy_plugin();

        \cache_helper::purge_all();
        return true;
    }

    /**
     * Why the former component cannot be migrated now, if it cannot.
     *
     * @return array|null [lang string identifier, placeholders], or null when the migration can run.
     */
    public static function blocking_reason(): ?array {
        global $DB;

        $oldversion = (int)get_config(self::OLDCOMPONENT, 'version');
        if ($oldversion < self::MINVERSION) {
            return ['legacymigrationoldversion', (object)[
                'component' => self::OLDCOMPONENT,
                'installed' => $oldversion,
                'required' => self::MINVERSION,
            ]];
        }
        if (\core_component::get_component_directory(self::OLDCOMPONENT)) {
            return ['legacymigrationcodepresent', (object)['component' => self::OLDCOMPONENT]];
        }
        return null;
    }

    /**
     * Undoes this component's half-finished installation and stops the upgrade with a message.
     *
     * Removing the version and the empty tables makes the next upgrade run the installation again.
     *
     * @param string $identifier Lang string identifier.
     * @param \stdClass $a Lang string placeholders.
     * @throws \moodle_exception Always.
     */
    private static function abort(string $identifier, \stdClass $a): void {
        global $CFG, $DB;

        $installxml = $CFG->dirroot . '/local/' . substr(self::NEWCOMPONENT, strlen('local_')) . '/db/install.xml';
        if (file_exists($installxml)) {
            $DB->get_manager()->delete_tables_from_xmldb_file($installxml);
        }
        unset_all_config_for_plugin(self::NEWCOMPONENT);

        throw new \moodle_exception($identifier, self::NEWCOMPONENT, '', $a);
    }

    /**
     * Replaces each empty table created by install.xml with the former table, keeping ids and sequences.
     */
    private static function migrate_tables(): void {
        global $DB;
        $dbman = $DB->get_manager();

        foreach (self::TABLES as $newname => $oldnames) {
            foreach ($oldnames as $oldname) {
                $oldtable = new \xmldb_table($oldname);
                if (!$dbman->table_exists($oldtable)) {
                    continue;
                }
                $newtable = new \xmldb_table($newname);
                if ($dbman->table_exists($newtable)) {
                    if ($DB->record_exists($newname, [])) {
                        throw new \coding_exception("Table {$newname} already has data, refusing to replace it.");
                    }
                    $dbman->drop_table($newtable);
                }
                $dbman->rename_table($oldtable, $newname);
                break;
            }
        }
    }

    /**
     * Copies the plugin settings, without touching the version this installation just stored.
     */
    private static function migrate_config(): void {
        $current = (array)get_config(self::NEWCOMPONENT);
        foreach ((array)get_config(self::OLDCOMPONENT) as $name => $value) {
            if ($name === 'version' || $name === 'installrunning') {
                continue;
            }
            if (!array_key_exists($name, $current)) {
                set_config($name, $value, self::NEWCOMPONENT);
            }
        }
    }

    /**
     * Renames the capabilities, so role permissions and overrides keep their current values.
     *
     * Because the capability rows already exist under the new names, update_capabilities() does
     * not apply the archetype defaults again.
     */
    private static function migrate_capabilities(): void {
        global $DB;

        $oldprefix = 'local/' . substr(self::OLDCOMPONENT, strlen('local_')) . ':';
        $newprefix = 'local/' . substr(self::NEWCOMPONENT, strlen('local_')) . ':';

        $capabilities = $DB->get_records('capabilities', ['component' => self::OLDCOMPONENT]);
        foreach ($capabilities as $capability) {
            if (strpos($capability->name, $oldprefix) !== 0) {
                continue;
            }
            $newname = $newprefix . substr($capability->name, strlen($oldprefix));
            if ($DB->record_exists('capabilities', ['name' => $newname])) {
                continue;
            }
            $DB->set_field('role_capabilities', 'capability', $newname, ['capability' => $capability->name]);
            $capability->name = $newname;
            $capability->component = self::NEWCOMPONENT;
            $DB->update_record('capabilities', $capability);
        }
    }

    /**
     * Moves scheduled task customisations and queued ad hoc tasks to the new class names.
     */
    private static function migrate_tasks(): void {
        global $DB;

        foreach (['task_scheduled', 'task_adhoc'] as $table) {
            $records = $DB->get_records($table, ['component' => self::OLDCOMPONENT]);
            foreach ($records as $record) {
                $classname = str_replace(self::OLDCOMPONENT . '\\', self::NEWCOMPONENT . '\\', $record->classname);
                if ($table === 'task_scheduled' && $DB->record_exists($table, ['classname' => $classname])) {
                    $DB->delete_records($table, ['id' => $record->id]);
                    continue;
                }
                $record->classname = $classname;
                $record->component = self::NEWCOMPONENT;
                $DB->update_record($table, $record);
            }
        }
    }

    /**
     * Moves message providers, their site defaults, user preferences and the notifications already sent.
     */
    private static function migrate_messages(): void {
        global $DB;

        if (!$DB->record_exists('message_providers', ['component' => self::NEWCOMPONENT])) {
            $DB->set_field('message_providers', 'component', self::NEWCOMPONENT, ['component' => self::OLDCOMPONENT]);
        }

        $oldpart = '_provider_' . self::OLDCOMPONENT . '_';
        $newpart = '_provider_' . self::NEWCOMPONENT . '_';

        // Site defaults of the message providers live in the message plugin configuration.
        $messageconfig = (array)get_config('message');
        foreach ($messageconfig as $name => $value) {
            if (strpos($name, $oldpart) === false) {
                continue;
            }
            $newname = str_replace($oldpart, $newpart, $name);
            if (!array_key_exists($newname, $messageconfig)) {
                set_config($newname, $value, 'message');
            }
            unset_config($name, 'message');
        }

        $like = $DB->sql_like('name', ':pattern');
        $pattern = '%' . $DB->sql_like_escape($oldpart) . '%';
        $records = $DB->get_recordset_select('user_preferences', $like, ['pattern' => $pattern]);
        foreach ($records as $record) {
            $newname = str_replace($oldpart, $newpart, $record->name);
            if ($DB->record_exists('user_preferences', ['userid' => $record->userid, 'name' => $newname])) {
                $DB->delete_records('user_preferences', ['id' => $record->id]);
            } else {
                $DB->set_field('user_preferences', 'name', $newname, ['id' => $record->id]);
            }
        }
        $records->close();

        $DB->set_field('notifications', 'component', self::NEWCOMPONENT, ['component' => self::OLDCOMPONENT]);
    }

    /**
     * Moves stored files to the new component, recomputing their path hash.
     */
    private static function migrate_files(): void {
        global $DB;

        $files = $DB->get_recordset('files', ['component' => self::OLDCOMPONENT]);
        foreach ($files as $file) {
            $DB->update_record('files', (object)[
                'id' => $file->id,
                'component' => self::NEWCOMPONENT,
                'pathnamehash' => \file_storage::get_pathname_hash(
                    $file->contextid,
                    self::NEWCOMPONENT,
                    $file->filearea,
                    $file->itemid,
                    $file->filepath,
                    $file->filename
                ),
            ]);
        }
        $files->close();
    }

    /**
     * Removes what is left of the former component, so it no longer shows as missing from disk.
     */
    private static function forget_legacy_plugin(): void {
        global $DB;

        $oldcapabilities = $DB->get_fieldset_select('capabilities', 'name', 'component = ?', [self::OLDCOMPONENT]);
        foreach ($oldcapabilities as $capability) {
            $DB->delete_records('role_capabilities', ['capability' => $capability]);
        }
        foreach (['capabilities', 'message_providers', 'task_scheduled', 'task_adhoc'] as $table) {
            $DB->delete_records($table, ['component' => self::OLDCOMPONENT]);
        }
        unset_all_config_for_plugin(self::OLDCOMPONENT);
    }
}
