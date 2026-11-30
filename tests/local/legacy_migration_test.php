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

#[\PHPUnit\Framework\Attributes\CoversClass(legacy_migration::class)]
/**
 * Tests for the migration from the plugin's former component name.
 *
 * @package    local_sisnotification
 * @author     Thiago Serrão
 * @copyright  2026 SIS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \local_sisnotification\local\legacy_migration
 */
final class legacy_migration_test extends \advanced_testcase {
    /**
     * Without the former component there is nothing to migrate.
     */
    public function test_run_without_legacy_component_does_nothing(): void {
        $this->resetAfterTest();
        $this->assertFalse(legacy_migration::run());
    }

    /**
     * A former version older than the current schema blocks the migration.
     */
    public function test_blocking_reason_checks_the_former_version(): void {
        $this->resetAfterTest();

        set_config('version', legacy_migration::MINVERSION - 1, legacy_migration::OLDCOMPONENT);
        $reason = legacy_migration::blocking_reason();
        $this->assertSame('legacymigrationoldversion', $reason[0]);
        $this->assertSame(legacy_migration::MINVERSION, $reason[1]->required);

        set_config('version', legacy_migration::MINVERSION, legacy_migration::OLDCOMPONENT);
        $this->assertNull(legacy_migration::blocking_reason());
    }

    /**
     * Tables, settings, permissions, tasks, message preferences and files move to the new component.
     */
    public function test_run_moves_legacy_data(): void {
        global $CFG, $DB;
        $this->resetAfterTest();

        $old = legacy_migration::OLDCOMPONENT;
        $new = legacy_migration::NEWCOMPONENT;
        $oldcap = 'local/' . substr($old, strlen('local_')) . ':';
        $newcap = 'local/' . substr($new, strlen('local_')) . ':';
        $dbman = $DB->get_manager();
        $syscontext = \context_system::instance();
        $user = $this->getDataGenerator()->create_user();

        set_config('version', max(legacy_migration::MINVERSION, 1), $old);
        set_config('legacysetting', 'kept', $old);

        // Former tables, built from the current schema, with one row each.
        $installxml = $CFG->dirroot . '/local/' . substr($new, strlen('local_')) . '/db/install.xml';
        $structure = null;
        if (file_exists($installxml)) {
            $xmldb = new \xmldb_file($installxml);
            $xmldb->loadXMLStructure();
            $structure = $xmldb->getStructure();
        }
        $ids = [];
        foreach (legacy_migration::TABLES as $newtable => $oldtables) {
            $table = $structure->getTable($newtable);
            $table->setName($oldtables[0]);
            $dbman->create_table($table);
            $ids[$newtable] = $DB->insert_record($oldtables[0], $this->row_for($table));
        }

        // Former capabilities, with a non-default permission.
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $caps = $DB->get_records('capabilities', ['component' => $new]);
        foreach ($caps as $cap) {
            $DB->delete_records('role_capabilities', ['capability' => $cap->name]);
            $DB->set_field('capabilities', 'name', str_replace($newcap, $oldcap, $cap->name), ['id' => $cap->id]);
            $DB->set_field('capabilities', 'component', $old, ['id' => $cap->id]);
            $DB->insert_record('role_capabilities', [
                'contextid' => $syscontext->id, 'roleid' => $roleid, 'permission' => CAP_PROHIBIT,
                'capability' => str_replace($newcap, $oldcap, $cap->name), 'timemodified' => time(), 'modifierid' => 0,
            ]);
        }

        // Former scheduled tasks, customised.
        $tasks = $DB->get_records('task_scheduled', ['component' => $new]);
        foreach ($tasks as $task) {
            $task->classname = str_replace($new . '\\', $old . '\\', $task->classname);
            $task->component = $old;
            $task->minute = '17';
            $task->customised = 1;
            $DB->update_record('task_scheduled', $task);
        }

        // Former message providers, site defaults and user preferences.
        $providers = $DB->get_records('message_providers', ['component' => $new]);
        foreach ($providers as $provider) {
            $DB->set_field('message_providers', 'component', $old, ['id' => $provider->id]);
            unset_config("email_provider_{$new}_{$provider->name}_locked", 'message');
            set_config("email_provider_{$old}_{$provider->name}_locked", 1, 'message');
            set_user_preference("message_provider_{$old}_{$provider->name}_enabled", 'email', $user);
        }

        // A former file.
        get_file_storage()->create_file_from_string([
            'contextid' => $syscontext->id, 'component' => $old, 'filearea' => 'legacy',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'kept.txt',
        ], 'kept');

        $this->assertTrue(legacy_migration::run());

        foreach (legacy_migration::TABLES as $newtable => $oldtables) {
            $this->assertFalse($dbman->table_exists($oldtables[0]));
            $this->assertTrue($DB->record_exists($newtable, ['id' => $ids[$newtable]]));
        }

        $this->assertSame('kept', get_config($new, 'legacysetting'));
        $this->assertEmpty($DB->get_records('config_plugins', ['plugin' => $old]));

        foreach ($caps as $cap) {
            $this->assertSame($new, $DB->get_field('capabilities', 'component', ['name' => $cap->name]));
            $this->assertEquals(CAP_PROHIBIT, $DB->get_field(
                'role_capabilities',
                'permission',
                ['roleid' => $roleid, 'contextid' => $syscontext->id, 'capability' => $cap->name]
            ));
        }
        $this->assertFalse($DB->record_exists('capabilities', ['component' => $old]));

        foreach ($tasks as $task) {
            $classname = str_replace($old . '\\', $new . '\\', $task->classname);
            $this->assertSame('17', $DB->get_field('task_scheduled', 'minute', ['classname' => $classname]));
        }
        $this->assertFalse($DB->record_exists('task_scheduled', ['component' => $old]));

        foreach ($providers as $provider) {
            $this->assertSame($new, $DB->get_field('message_providers', 'component', ['id' => $provider->id]));
            $this->assertEquals(1, get_config('message', "email_provider_{$new}_{$provider->name}_locked"));
            $this->assertFalse(get_config('message', "email_provider_{$old}_{$provider->name}_locked"));
            $this->assertSame('email', $DB->get_field(
                'user_preferences',
                'value',
                ['userid' => $user->id, 'name' => "message_provider_{$new}_{$provider->name}_enabled"]
            ));
        }

        $file = get_file_storage()->get_file($syscontext->id, $new, 'legacy', 0, '/', 'kept.txt');
        $this->assertNotFalse($file);
        $this->assertSame('kept', $file->get_content());
    }

    /**
     * Builds a row that satisfies the table's NOT NULL columns.
     *
     * @param \xmldb_table $table Table definition.
     * @return \stdClass
     */
    private function row_for(\xmldb_table $table): \stdClass {
        $row = new \stdClass();
        foreach ($table->getFields() as $field) {
            if ($field->getName() === 'id' || !$field->getNotNull()) {
                continue;
            }
            $numeric = in_array($field->getType(), [XMLDB_TYPE_INTEGER, XMLDB_TYPE_NUMBER, XMLDB_TYPE_FLOAT]);
            $row->{$field->getName()} = $numeric ? 1 : 'x';
        }
        return $row;
    }
}
