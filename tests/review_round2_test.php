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

/**
 * Tests for the second round of review fixes.
 *
 * @package    local_sis_notification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sis_notification;

use local_sis_notification\local\course_access;
use local_sis_notification\local\dispatch_service;
use local_sis_notification\local\rule_service;
use local_sis_notification\privacy\provider;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/rule_test_helper.php');

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Deferred lifecycle cleanup, group mode access, restore cleaning, events, lease expiry and privacy export.
 *
 * @coversNothing
 */
final class review_round2_test extends \core_privacy\tests\provider_testcase {
    use rule_test_helper;

    /**
     * Restore the static lock timeouts changed by the tests.
     */
    public function tearDown(): void {
        observer::$locktimeout = 30;
        parent::tearDown();
    }

    /**
     * Insert an enabled rule.
     *
     * @param int $courseid
     * @param array $overrides
     * @return \stdClass
     */
    private function rule(int $courseid, array $overrides = []): \stdClass {
        global $DB;
        $rule = (object) ($overrides + [
            'courseid' => $courseid, 'name' => 'Test', 'conditiontype' => 'inactivity', 'days' => 7, 'cmid' => 0,
            'subject' => 'Hello', 'body' => '<p>Return</p>', 'bodyformat' => FORMAT_HTML, 'repeatdays' => 0,
            'maxsends' => 1, 'enabled' => 1, 'activatedat' => 100, 'revision' => 3, 'createdby' => 2,
            'timecreated' => 100, 'timemodified' => 100, 'scanuserid' => 0,
        ]);
        $rule->id = $DB->insert_record('local_sis_notification_rule', $rule);
        return $rule;
    }

    /**
     * Hold the lock of a rule with a lock type that is not re-entrant inside one process.
     *
     * @param int $ruleid
     * @return \core\lock\lock
     */
    private function hold_rule_lock(int $ruleid): \core\lock\lock {
        global $CFG;
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        observer::$locktimeout = 1;
        $lock = dispatch_service::lock($ruleid, 5);
        $this->assertNotFalse($lock);
        return $lock;
    }

    /**
     * Add a cycle and a delivery of a user to a rule.
     *
     * @param int $ruleid
     * @param int $userid
     */
    private function add_student_data(int $ruleid, int $userid): void {
        global $DB;
        $DB->insert_record('local_sis_notification_state', (object) [
            'ruleid' => $ruleid, 'userid' => $userid, 'status' => 'active', 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->add_send($ruleid, $userid, 'pending');
    }

    /**
     * Ad hoc lifecycle tasks that are queued, by kind.
     *
     * @return \stdClass[] Custom data of the tasks.
     */
    private function queued_payloads(): array {
        return array_values(array_map(
            static fn($task) => $task->get_custom_data(),
            \core\task\manager::get_adhoc_tasks(task\lifecycle_cleanup::class)
        ));
    }

    /**
     * Run the queued lifecycle tasks.
     */
    private function run_queued_tasks(): void {
        foreach (\core\task\manager::get_adhoc_tasks(task\lifecycle_cleanup::class) as $task) {
            $task->execute();
        }
    }

    /**
     * A locked rule never aborts a course reset: it is postponed and the other rules are reset.
     */
    public function test_course_reset_defers_only_the_locked_rule(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $locked = $this->rule($course->id);
        $free = $this->rule($course->id);
        $this->add_student_data($locked->id, $user->id);
        $this->add_student_data($free->id, $user->id);
        $event = \core\event\course_reset_ended::create([
            'context' => \context_course::instance($course->id), 'other' => ['reset_options' => []],
        ]);

        $lock = $this->hold_rule_lock($locked->id);
        observer::course_reset($event);

        $this->assertEquals(0, $DB->get_field('local_sis_notification_rule', 'enabled', ['id' => $free->id]));
        $this->assertFalse($DB->record_exists('local_sis_notification_state', ['ruleid' => $free->id]));
        $this->assertEquals(1, $DB->get_field('local_sis_notification_rule', 'enabled', ['id' => $locked->id]));
        $this->assertTrue($DB->record_exists('local_sis_notification_state', ['ruleid' => $locked->id]));
        $payloads = $this->queued_payloads();
        $this->assertCount(1, $payloads);
        $this->assertEquals('course_reset', $payloads[0]->kind);
        $this->assertEquals($locked->id, $payloads[0]->ruleid);

        $lock->release();
        $this->run_queued_tasks();
        $this->assertEquals(0, $DB->get_field('local_sis_notification_rule', 'enabled', ['id' => $locked->id]));
        $this->assertFalse($DB->record_exists('local_sis_notification_state', ['ruleid' => $locked->id]));
        $this->assertFalse($DB->record_exists('local_sis_notification_send', ['ruleid' => $locked->id]));
    }

    /**
     * A postponed reset leaves alone a rule that was changed after the reset, such as one enabled again by a teacher.
     */
    public function test_postponed_reset_skips_a_rule_changed_after_the_reset(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $rule = $this->rule($course->id);
        $this->add_student_data($rule->id, $user->id);
        $DB->set_field('local_sis_notification_rule', 'timemodified', 1000, ['id' => $rule->id]);
        $event = \core\event\course_reset_ended::create([
            'context' => \context_course::instance($course->id), 'other' => ['reset_options' => []],
        ]);

        $lock = $this->hold_rule_lock($rule->id);
        observer::course_reset($event);
        $lock->release();
        $payloads = $this->queued_payloads();
        $this->assertCount(1, $payloads);
        $this->assertEquals($event->timecreated, $payloads[0]->resetat);

        // The teacher changes the rule after the reset, before the task runs.
        $DB->set_field('local_sis_notification_rule', 'timemodified', $event->timecreated + 60, ['id' => $rule->id]);
        $this->run_queued_tasks();

        $this->assertEquals(1, $DB->get_field('local_sis_notification_rule', 'enabled', ['id' => $rule->id]));
        $this->assertTrue($DB->record_exists('local_sis_notification_state', ['ruleid' => $rule->id]));
    }

    /**
     * The revision is increased from the stored value, under the lock, and the change time is recorded.
     */
    public function test_reset_increments_the_stored_revision_and_sets_the_time(): void {
        global $DB;
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        $course = $this->getDataGenerator()->create_course();
        $rule = $this->rule($course->id, ['revision' => 3]);
        // A change made after the rule was read by the event must not be lost.
        $DB->set_field('local_sis_notification_rule', 'revision', 9, ['id' => $rule->id]);

        observer::reset_rule($rule->id);

        $stored = $DB->get_record('local_sis_notification_rule', ['id' => $rule->id]);
        $this->assertEquals(10, $stored->revision);
        $this->assertEquals($clock->time(), $stored->timemodified);
        $this->assertEquals(0, $stored->enabled);
    }

    /**
     * A locked rule never aborts the deletion of a course; the leftovers are removed by a task.
     */
    public function test_course_deletion_defers_the_locked_rule(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $locked = $this->rule($course->id);
        $free = $this->rule($course->id);
        $this->add_student_data($locked->id, $user->id);
        $this->add_student_data($free->id, $user->id);

        $lock = $this->hold_rule_lock($locked->id);
        delete_course($course, false);

        $this->assertFalse($DB->record_exists('local_sis_notification_rule', ['id' => $free->id]));
        $this->assertFalse($DB->record_exists('local_sis_notification_state', ['ruleid' => $free->id]));
        $this->assertTrue($DB->record_exists('local_sis_notification_rule', ['id' => $locked->id]));
        $payloads = $this->queued_payloads();
        $this->assertCount(1, $payloads);
        $this->assertEquals('rule_deleted', $payloads[0]->kind);
        $this->assertEquals($locked->id, $payloads[0]->ruleid);

        $lock->release();
        $this->run_queued_tasks();
        $this->assertFalse($DB->record_exists('local_sis_notification_rule', ['id' => $locked->id]));
        $this->assertFalse($DB->record_exists('local_sis_notification_state', ['ruleid' => $locked->id]));
        $this->assertFalse($DB->record_exists('local_sis_notification_send', ['ruleid' => $locked->id]));
    }

    /**
     * The deletion of the course by the rule owner path still reports a busy rule.
     */
    public function test_direct_deletion_still_throws_when_the_rule_is_locked(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $rule = $this->rule($course->id);
        $lock = $this->hold_rule_lock($rule->id);
        try {
            observer::delete_rule($rule->id);
            $this->fail('A busy rule must not be deleted silently');
        } catch (\moodle_exception $e) {
            $this->assertEquals('rulelocked', $e->errorcode);
        } finally {
            $lock->release();
        }
    }

    /**
     * A locked rule never aborts the deletion of an activity; the rule is paused later by a task.
     */
    public function test_activity_deletion_defers_the_locked_rule(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'completion' => 1]);
        $user = $this->getDataGenerator()->create_user();
        $settings = ['conditiontype' => 'activity_incomplete', 'cmid' => $activity->cmid];
        $locked = $this->rule($course->id, $settings);
        $free = $this->rule($course->id, $settings);
        $this->add_student_data($locked->id, $user->id);
        $this->add_student_data($free->id, $user->id);

        $lock = $this->hold_rule_lock($locked->id);
        // Moodle 5.2 deprecated course_delete_module() in favour of the course format actions.
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            (new \core_courseformat\local\cmactions($course))->delete($activity->cmid);
        } else {
            course_delete_module($activity->cmid);
        }

        $this->assertEquals(0, $DB->get_field('local_sis_notification_rule', 'enabled', ['id' => $free->id]));
        $this->assertEquals('suppressed', $DB->get_field('local_sis_notification_send', 'status', ['ruleid' => $free->id]));
        $this->assertEquals(1, $DB->get_field('local_sis_notification_rule', 'enabled', ['id' => $locked->id]));
        $this->assertEquals('pending', $DB->get_field('local_sis_notification_send', 'status', ['ruleid' => $locked->id]));
        $payloads = $this->queued_payloads();
        $this->assertCount(1, $payloads);
        $this->assertEquals('activity_deleted', $payloads[0]->kind);
        $this->assertEquals($locked->id, $payloads[0]->ruleid);
        $this->assertEquals($activity->cmid, $payloads[0]->cmid);

        $lock->release();
        $this->run_queued_tasks();
        $stored = $DB->get_record('local_sis_notification_rule', ['id' => $locked->id]);
        $this->assertEquals(0, $stored->enabled);
        $this->assertEquals(4, $stored->revision);
        $this->assertEquals('suppressed', $DB->get_field('local_sis_notification_send', 'status', ['ruleid' => $locked->id]));
        $this->assertEquals('activity_deleted', $DB->get_field('local_sis_notification_send', 'reason', ['ruleid' => $locked->id]));
    }

    /**
     * A task that runs late does nothing when the rule is gone or no longer targets the activity.
     */
    public function test_replaying_a_cleanup_is_safe(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $rule = $this->rule($course->id, ['conditiontype' => 'activity_incomplete', 'cmid' => 55]);

        // The rule now targets another activity: the old deletion does not apply.
        observer::disable_rule_for_deleted_activity($rule->id, 77);
        $stored = $DB->get_record('local_sis_notification_rule', ['id' => $rule->id]);
        $this->assertEquals(1, $stored->enabled);
        $this->assertEquals(3, $stored->revision);

        // Gone rules are ignored.
        $DB->delete_records('local_sis_notification_rule', ['id' => $rule->id]);
        observer::disable_rule_for_deleted_activity($rule->id, 55);
        observer::reset_rule($rule->id);
        observer::delete_rule($rule->id);

        $task = new task\lifecycle_cleanup();
        $task->set_custom_data(['kind' => 'rule_deleted', 'ruleid' => $rule->id]);
        $task->execute();
        $task->set_custom_data(['kind' => 'unknown']);
        $task->execute();
        $this->assertFalse($DB->record_exists('local_sis_notification_rule', ['id' => $rule->id]));
    }

    /**
     * Separate groups need the permission to access all groups to manage the rules.
     */
    public function test_managing_rules_needs_access_all_groups_in_separate_groups_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $separate = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $visible = $this->getDataGenerator()->create_course(['groupmode' => VISIBLEGROUPS, 'groupmodeforce' => 1]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $separate->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $visible->id, 'editingteacher');
        $editingteacher = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);

        $context = \context_course::instance($separate->id);
        $this->setUser($teacher);
        $this->assertTrue(course_access::can_manage($separate, $context));

        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $editingteacher->id, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->setUser($teacher);
        $this->assertFalse(course_access::can_manage($separate, $context));
        try {
            course_access::require_manage($separate, $context);
            $this->fail('Managing must be refused');
        } catch (\required_capability_exception $e) {
            $this->assertEquals('error_manageallgroups', $e->errorcode);
        }
        // Courses without separate groups are not affected, and viewing the history is not either.
        $this->assertTrue(course_access::can_manage($visible, \context_course::instance($visible->id)));
        $this->assertTrue(has_capability('local/sis_notification:viewhistory', $context));
    }

    /**
     * Run a backup and a restore of a course into a new course.
     *
     * @param \stdClass $course
     * @return int New course id.
     */
    private function backup_and_restore(\stdClass $course): int {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $backup = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            2
        );
        $backup->execute_plan();
        $backupid = $backup->get_backupid();
        $backup->destroy();
        $newcourse = \restore_dbops::create_new_course('Restored', 'restored', $course->category);
        $restore = new \restore_controller(
            $backupid,
            $newcourse,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            2,
            \backup::TARGET_NEW_COURSE
        );
        $restore->execute_precheck();
        $restore->execute_plan();
        $restore->destroy();
        return $newcourse;
    }

    /**
     * A restored rule is cleaned and limited like a submitted one, and is never enabled.
     */
    public function test_restore_cleans_untrusted_backup_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->rule($course->id, [
            'name' => '<b>Name</b><script>alert(1)</script>',
            'conditiontype' => 'bogus',
            'days' => 99999,
            'subject' => "Line one\r\nBcc: x@example.com",
            'body' => '<p>Hi</p><script>alert(1)</script><img src="x.png" onerror="alert(2)"><a href="javascript:alert(3)">x</a>',
            'repeatdays' => 5,
            'maxsends' => 99,
            'revision' => 8,
            'enabled' => 1,
            'activatedat' => 500,
            'scanuserid' => 44,
        ]);

        $copy = $DB->get_record('local_sis_notification_rule', ['courseid' => $this->backup_and_restore($course)]);

        $this->assertNotFalse($copy);
        $this->assertStringNotContainsStringIgnoringCase('<script', $copy->body);
        $this->assertStringNotContainsStringIgnoringCase('onerror', $copy->body);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $copy->body);
        $this->assertStringContainsString('Hi', $copy->body);
        $this->assertStringNotContainsString('<', $copy->name);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $copy->subject);
        $this->assertEquals('inactivity', $copy->conditiontype);
        $this->assertEquals(rule_service::DAYS_MAX, $copy->days);
        $this->assertEquals(5, $copy->repeatdays);
        $this->assertEquals(rule_service::MAXSENDS_MAX, $copy->maxsends);
        $this->assertEquals(FORMAT_HTML, $copy->bodyformat);
        $this->assertEquals(0, $copy->enabled);
        $this->assertEquals(0, $copy->activatedat);
        $this->assertEquals(0, $copy->scanuserid);
        $this->assertEquals(1, $copy->revision);
        $this->assertEquals(0, $copy->cmid);
    }

    /**
     * A restored activity rule whose activity is not in the backup has no activity and cannot be enabled.
     */
    public function test_restored_rule_without_activity_is_validated_when_enabled(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->rule($course->id, ['conditiontype' => 'activity_incomplete', 'cmid' => 987654]);

        $newcourseid = $this->backup_and_restore($course);
        $copy = $DB->get_record('local_sis_notification_rule', ['courseid' => $newcourseid]);

        $this->assertEquals('activity_incomplete', $copy->conditiontype);
        $this->assertEquals(0, $copy->cmid);
        $this->expectException(\invalid_parameter_exception::class);
        rule_service::set_enabled($copy->id, $newcourseid, true);
    }

    /**
     * Creating, changing, pausing, enabling and deleting a rule triggers events with ids only.
     */
    public function test_rule_events_are_triggered(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course();
        $context = \context_course::instance($course->id);
        $sink = $this->redirectEvents();

        $id = rule_service::save($this->rule_data(), $course->id);
        rule_service::save($this->rule_data(['id' => $id, 'subject' => 'Another {firstname}']), $course->id);
        rule_service::set_enabled($id, $course->id, true);
        rule_service::set_enabled($id, $course->id, true);
        rule_service::set_enabled($id, $course->id, false);
        rule_service::delete($id, $course->id);
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame([
            event\rule_created::class, event\rule_updated::class, event\rule_enabled::class,
            event\rule_disabled::class, event\rule_deleted::class,
        ], array_map('get_class', $events));
        foreach ($events as $event) {
            $this->assertEquals($id, $event->objectid);
            $this->assertEquals('local_sis_notification_rule', $event->objecttable);
            $this->assertEquals($context->id, $event->contextid);
            $this->assertEquals($course->id, $event->courseid);
            $this->assertEquals(\core\event\base::LEVEL_TEACHING, $event->edulevel);
            $this->assertStringContainsString("'$id'", $event->get_description());
            $this->assertNotEmpty($event::get_name());
            $this->assertStringNotContainsString('Hi {fullname}', json_encode($event->other ?? []));
        }
        $this->assertFalse($events[1]->other['cyclerestarted']);
        $this->assertEquals('c', $events[0]->crud);
        $this->assertEquals('d', $events[4]->crud);
        $this->assertEquals(
            ['db' => 'local_sis_notification_rule', 'restore' => 'local_sis_notification_rule'],
            event\rule_created::get_objectid_mapping()
        );
    }

    /**
     * The update event says when the change restarted the cycle.
     */
    public function test_update_event_flags_a_restarted_cycle(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course();
        $id = rule_service::save($this->rule_data(), $course->id);
        $sink = $this->redirectEvents();
        rule_service::save($this->rule_data(['id' => $id, 'days' => 14, 'resetcycle' => 1]), $course->id);
        $events = $sink->get_events();
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertTrue($events[0]->other['cyclerestarted']);
    }

    /**
     * Deleting the course does not trigger events for the rules, whose context is going away.
     */
    public function test_course_deletion_triggers_no_rule_event(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->rule($course->id);
        $sink = $this->redirectEvents();
        delete_course($course, false);
        $classes = array_map('get_class', $sink->get_events());
        $sink->close();
        $this->assertNotContains(event\rule_deleted::class, $classes);
    }

    /**
     * A processing delivery whose lease expired becomes uncertain with a reason and a change time.
     */
    public function test_scanner_marks_expired_leases_with_a_reason(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $rule = $this->rule($course->id);
        $expired = $this->add_send($rule->id, $user->id, 'processing', 1);
        $alive = $this->add_send($rule->id, $user->id, 'processing', 2);
        $now = time();
        $DB->set_field('local_sis_notification_send', 'leaseuntil', $now - 10, ['id' => $expired]);
        $DB->set_field('local_sis_notification_send', 'leaseuntil', $now + 600, ['id' => $alive]);

        dispatch_service::scan($now);

        $row = $DB->get_record('local_sis_notification_send', ['id' => $expired]);
        $this->assertEquals('uncertain', $row->status);
        $this->assertEquals('lease_expired', $row->reason);
        $this->assertEquals($now, $row->timemodified);
        $this->assertEquals('processing', $DB->get_field('local_sis_notification_send', 'status', ['id' => $alive]));
        $this->assertTrue(get_string_manager()->string_exists('reason_lease_expired', 'local_sis_notification'));
    }

    /**
     * The privacy export lists explicit fields and no internal bookkeeping.
     */
    public function test_privacy_export_uses_explicit_fields(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $rule = $this->rule($course->id, ['createdby' => $user->id]);
        $this->add_student_data($rule->id, $user->id);
        $context = \context_course::instance($course->id);

        provider::export_user_data(new \core_privacy\local\request\approved_contextlist(
            $user,
            'local_sis_notification',
            [$context->id]
        ));
        $data = \core_privacy\local\request\writer::with_context($context)
            ->get_data([get_string('pluginname', 'local_sis_notification')]);

        $this->assertCount(1, $data->authoredrules);
        $this->assertObjectNotHasProperty('scanuserid', $data->authoredrules[0]);
        $this->assertObjectNotHasProperty('revision', $data->authoredrules[0]);
        $this->assertEquals('Test', $data->authoredrules[0]->name);
        $this->assertCount(1, $data->cycles);
        $this->assertObjectNotHasProperty('ruleversion', $data->cycles[0]);
        $this->assertObjectNotHasProperty('userid', $data->cycles[0]);
        $this->assertEquals('active', $data->cycles[0]->status);
        $this->assertCount(1, $data->dispatches);
        $this->assertObjectNotHasProperty('leaseuntil', $data->dispatches[0]);
        $this->assertObjectNotHasProperty('ruleversion', $data->dispatches[0]);
        $this->assertEquals('pending', $data->dispatches[0]->status);
    }
}
