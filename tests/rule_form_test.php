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
 * Regression tests for editing active notification rules.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sisnotification;

use local_sisnotification\form\rule_form;
use local_sisnotification\local\rule_service;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Exercise frozen form values before native Moodle validation.
 *
 * @coversNothing
 */
final class rule_form_test extends \advanced_testcase {
    /**
     * Editing the text of an active three-day rule preserves its actual cycle fields.
     */
    public function test_edit_active_rule_preserves_three_day_delay(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $data = (object)['name' => 'Three days', 'conditiontype' => 'inactivity', 'days' => 3,
            'cmid' => 0, 'subject' => 'Hello', 'body' => '<p>Return</p>', 'repeatdays' => 0, 'maxsends' => 1];
        $id = rule_service::save($data, $course->id);
        rule_service::set_enabled($id, $course->id, true);
        $rule = rule_service::get_rule($id, $course->id);
        rule_form::mock_submit(['id' => $id, 'courseid' => $course->id, 'name' => 'Three days',
            'subject' => 'Updated subject', 'body' => ['text' => '<p>Updated body</p>', 'format' => FORMAT_HTML],
            'repeatdays' => 0, 'maxsends' => 1]);
        $form = new rule_form(null, ['course' => $course, 'rule' => $rule]);
        $submitted = $form->get_data();
        $this->assertNotNull($submitted);
        $this->assertEquals(3, $submitted->days);
        $this->assertEquals('Updated subject', $submitted->subject);
    }

    /**
     * The quiz selector includes quizzes without activity completion and excludes pages and quizzes in other courses.
     */
    public function test_quiz_selector_only_lists_quizzes_of_the_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 0]);
        $othercourse = $generator->create_course();
        $quiz = $generator->create_module('quiz', ['course' => $course->id, 'completion' => 0]);
        $otherquiz = $generator->create_module('quiz', ['course' => $othercourse->id]);
        $page = $generator->create_module('page', ['course' => $course->id]);

        // The editor asks for the page URL while the form renders.
        global $PAGE;
        $PAGE->set_url(new \moodle_url('/local/sisnotification/edit.php', ['course' => $course->id]));
        $form = new rule_form(null, ['course' => $course]);
        $html = $form->render();
        $this->assertSame(1, preg_match('/<select[^>]+name="quizcmid"[^>]*>(.*?)<\/select>/s', $html, $matches));
        $this->assertStringContainsString('value="' . $quiz->cmid . '"', $matches[1]);
        $this->assertStringNotContainsString('value="' . $otherquiz->cmid . '"', $matches[1]);
        $this->assertStringNotContainsString('value="' . $page->cmid . '"', $matches[1]);
    }

    /**
     * A quiz selection is submitted as the rule's cmid independently of the completion activity selector.
     */
    public function test_quiz_submission_uses_quiz_selector(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $quiz = $generator->create_module('quiz', ['course' => $course->id, 'gradepass' => 5, 'completion' => 0]);
        $page = $generator->create_module('page', ['course' => $course->id, 'completion' => 1]);
        rule_form::mock_submit([
            'courseid' => $course->id, 'name' => 'Retry the quiz', 'days' => 3,
            'conditiontype' => rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING,
            'cmid' => $page->cmid, 'quizcmid' => $quiz->cmid, 'subject' => 'Retry {activityname}',
            'body' => ['text' => '<p>Open {activityurl}</p>', 'format' => FORMAT_HTML],
        ]);
        $form = new rule_form(null, ['course' => $course]);
        $submitted = $form->get_data();
        $this->assertNotNull($submitted);
        $this->assertEquals($quiz->cmid, $submitted->cmid);
    }

    /**
     * Editing a live quiz rule keeps the original quiz when the frozen selector is omitted from the submission.
     */
    public function test_edit_active_quiz_rule_preserves_quiz_selection(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $quiz = $generator->create_module('quiz', ['course' => $course->id, 'gradepass' => 5]);
        $id = rule_service::save((object) [
            'name' => 'Retry the quiz', 'conditiontype' => rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING,
            'cmid' => $quiz->cmid, 'subject' => 'Retry {activityname}', 'body' => '<p>Open {activityurl}</p>',
        ], $course->id);
        rule_service::set_enabled($id, $course->id, true);
        $rule = rule_service::get_rule($id, $course->id);
        rule_form::mock_submit([
            'id' => $id, 'courseid' => $course->id, 'name' => $rule->name, 'subject' => 'Updated subject',
            'body' => ['text' => '<p>Updated body</p>', 'format' => FORMAT_HTML], 'repeatdays' => 0, 'maxsends' => 1,
        ]);
        // The editor asks for the page URL while the form renders.
        global $PAGE;
        $PAGE->set_url(new \moodle_url('/local/sisnotification/edit.php', ['course' => $course->id]));
        $form = new rule_form(null, ['course' => $course, 'rule' => $rule]);
        $submitted = $form->get_data();
        $this->assertNotNull($submitted);
        $this->assertEquals($quiz->cmid, $submitted->cmid);
        $this->assertSame('Updated subject', $submitted->subject);
        $html = $form->render();
        $this->assertStringNotContainsString(get_string('conditionhint_never_accessed', 'local_sisnotification'), $html);
        $hint = get_string('conditionhint_quiz_failed_attempts_remaining', 'local_sisnotification');
        $this->assertStringContainsString($hint, $html);
    }
}
