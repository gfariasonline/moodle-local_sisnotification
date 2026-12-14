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

namespace local_sisnotification;

use local_sisnotification\local\rule_service;

#[\PHPUnit\Framework\Attributes\CoversClass(\backup_local_sisnotification_plugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_local_sisnotification_plugin::class)]
/**
 * Course backup and restore of notification rules.
 *
 * @package    local_sisnotification
 * @category   test
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_local_sisnotification_plugin
 * @covers     \restore_local_sisnotification_plugin
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * Restore retains the conditions and templates, remaps quiz ids and leaves all rules paused.
     */
    public function test_restore_new_conditions_and_remap_quiz(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $quiz = $generator->create_module('quiz', ['course' => $course->id, 'gradepass' => 5, 'idnumber' => 'retake']);
        $never = (object) [
            'name' => 'First visit', 'conditiontype' => rule_service::CONDITION_NEVER_ACCESSED,
            'subject' => 'Start {coursename}', 'body' => '<p>Visit {courseurl}</p>',
        ];
        $retry = (object) [
            'name' => 'Try again', 'conditiontype' => rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING,
            'cmid' => $quiz->cmid, 'subject' => 'Retry {activityname}', 'body' => '<p>Open {activityurl}</p>',
        ];
        $neverid = rule_service::save($never, $course->id);
        $retryid = rule_service::save($retry, $course->id);
        rule_service::set_enabled($neverid, $course->id, true);
        rule_service::set_enabled($retryid, $course->id, true);
        $missing = rule_service::get_rule($retryid, $course->id);
        unset($missing->id);
        $missing->name = 'Missing quiz';
        $missing->cmid = 987654;
        $DB->insert_record('local_sisnotification_rule', $missing);

        $newcourseid = $this->restore_to_new_course($course, $USER->id);
        $rules = array_column(rule_service::get_rules($newcourseid), null, 'name');
        $this->assertCount(3, $rules);
        $this->assertSame($never->conditiontype, $rules['First visit']->conditiontype);
        $this->assertEquals(0, $rules['First visit']->cmid);
        $this->assertSame($retry->conditiontype, $rules['Try again']->conditiontype);
        $restoredquiz = get_fast_modinfo($newcourseid)->get_cm($rules['Try again']->cmid);
        $this->assertSame('quiz', $restoredquiz->modname);
        $this->assertSame('retake', $restoredquiz->idnumber);
        $this->assertNotEquals($quiz->cmid, $restoredquiz->id);
        $this->assertSame($retry->subject, $rules['Try again']->subject);
        $this->assertSame($retry->body, $rules['Try again']->body);
        $this->assertSame($retry->conditiontype, $rules['Missing quiz']->conditiontype);
        $this->assertEquals(0, $rules['Missing quiz']->cmid);
        foreach ($rules as $rule) {
            $this->assertEquals(0, $rule->enabled);
            $this->assertEquals(0, $rule->activatedat);
        }
        rule_service::set_enabled($rules['Try again']->id, $newcourseid, true);
        $this->expectException(\invalid_parameter_exception::class);
        rule_service::set_enabled($rules['Missing quiz']->id, $newcourseid, true);
    }

    /**
     * Run Moodle's backup and restore plans against a fresh destination course.
     *
     * @param \stdClass $course Source course.
     * @param int $userid User running the operation.
     * @return int Destination course id.
     */
    private function restore_to_new_course(\stdClass $course, int $userid): int {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $backup = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $userid
        );
        $backup->execute_plan();
        $backupid = $backup->get_backupid();
        $backup->destroy();
        $newcourseid = \restore_dbops::create_new_course('Restored', 'restored', $course->category);
        $restore = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $userid,
            \backup::TARGET_NEW_COURSE
        );
        $restore->execute_precheck();
        $restore->execute_plan();
        $restore->destroy();
        return $newcourseid;
    }
}
