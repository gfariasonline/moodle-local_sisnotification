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

use local_sisnotification\local\dispatch_service;
use local_sisnotification\local\preview_service;
use local_sisnotification\local\rule_service;
use local_sisnotification\task\send_notifications;

/**
 * Integration tests for first access and quiz retry reminders.
 *
 * @package    local_sisnotification
 * @category   test
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class new_conditions_test extends \advanced_testcase {
    /** @var int Reference time for enrolments, submissions and scans. */
    private int $now;

    /** @var \phpunit_message_sink Captured Moodle notifications. */
    private \phpunit_message_sink $messages;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->now = time() + MINSECS;
        $this->mock_clock_with_frozen($this->now);
        $this->messages = $this->redirectMessages();
    }

    /**
     * Create a course with explicit dates and optional completion tracking.
     *
     * @param int|null $startdate Course start.
     * @param bool $completion Whether course completion is tracked.
     * @return \stdClass
     */
    private function make_course(?int $startdate = null, bool $completion = true): \stdClass {
        return $this->getDataGenerator()->create_course([
            'startdate' => $startdate ?? $this->now - 120 * DAYSECS,
            'enddate' => 0,
            'enablecompletion' => (int)$completion,
        ]);
    }

    /**
     * Enrol a student with an explicit start date and optional expiration.
     *
     * @param \stdClass $course Course.
     * @param int|null $start Effective enrolment start.
     * @param int $end Enrolment expiry, or zero for no expiry.
     * @param array $profile User record fields.
     * @return \stdClass
     */
    private function make_student(\stdClass $course, ?int $start = null, int $end = 0, array $profile = []): \stdClass {
        return $this->getDataGenerator()->create_and_enrol(
            $course,
            'student',
            $profile,
            'manual',
            $start ?? $this->now - 100 * DAYSECS,
            $end
        );
    }

    /**
     * Seed an already enabled rule without coupling historical dates to the rule form.
     *
     * @param \stdClass $course Course.
     * @param array $overrides Rule settings.
     * @return \stdClass
     */
    private function make_rule(\stdClass $course, array $overrides = []): \stdClass {
        global $DB;
        $rule = (object)($overrides + [
            'courseid' => $course->id,
            'name' => 'Integration reminder',
            'conditiontype' => 'never_accessed',
            'days' => 1,
            'cmid' => 0,
            'subject' => 'Reminder for {firstname}',
            'body' => '<p>Visit {coursename}</p>',
            'bodyformat' => FORMAT_HTML,
            'repeatdays' => 0,
            'maxsends' => 1,
            'enabled' => 1,
            'activatedat' => $this->now - 10 * DAYSECS,
            'revision' => 1,
            'createdby' => get_admin()->id,
            'timecreated' => $this->now - 10 * DAYSECS,
            'timemodified' => $this->now - 10 * DAYSECS,
            'scanuserid' => 0,
        ]);
        $rule->id = $DB->insert_record('local_sisnotification_rule', $rule);
        return $rule;
    }

    /**
     * Mark real Moodle course completion for a student.
     *
     * @param \stdClass $course Course.
     * @param \stdClass $user Student.
     */
    private function complete_course(\stdClass $course, \stdClass $user): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->dirroot . '/completion/criteria/completion_criteria.php');
        $DB->insert_record('course_completion_criteria', [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_SELF,
        ]);
        $completion = new \completion_completion(['course' => $course->id, 'userid' => $user->id]);
        $completion->mark_complete($this->now - 1);
        $this->assertTrue((new \completion_info($course))->is_course_complete($user->id));
    }

    /**
     * Read dispatches for a rule, in reservation order.
     *
     * @param \stdClass $rule Rule.
     * @return array
     */
    private function sends(\stdClass $rule): array {
        global $DB;
        return array_values($DB->get_records('local_sisnotification_send', ['ruleid' => $rule->id], 'id ASC'));
    }

    /**
     * Get the only pending dispatch, checking its scheduled delivery time.
     *
     * @param \stdClass $rule Rule.
     * @param int $due Time at which the scanner should reserve it.
     * @return \stdClass
     */
    private function pending_send(\stdClass $rule, int $due): \stdClass {
        global $DB;
        $pending = $DB->get_records('local_sisnotification_send', ['ruleid' => $rule->id, 'status' => 'pending']);
        $this->assertCount(1, $pending);
        $send = reset($pending);
        $this->assertSame($due, (int)$send->dueat);
        return $send;
    }

    /**
     * Get a recipient's persisted cycle.
     *
     * @param \stdClass $rule Rule.
     * @param \stdClass $user Student.
     * @return \stdClass
     */
    private function state(\stdClass $rule, \stdClass $user): \stdClass {
        global $DB;
        return $DB->get_record('local_sisnotification_state', ['ruleid' => $rule->id, 'userid' => $user->id], '*', MUST_EXIST);
    }

    /**
     * Read recipient IDs from captured notifications for this plugin.
     *
     * @return int[]
     */
    private function recipients(): array {
        $messages = $this->messages->get_messages_by_component('local_sisnotification');
        return array_values(array_map(static fn(\stdClass $message): int => (int)$message->useridto, $messages));
    }

    /**
     * Verify that course access and course completion exclude otherwise eligible students.
     */
    public function test_never_accessed_distinguishes_site_access_and_course_access(): void {
        $course = $this->make_course();
        $never = $this->make_student($course);
        $siteonly = $this->make_student($course, profile: ['lastaccess' => $this->now - 1]);
        $zero = $this->make_student($course);
        $once = $this->make_student($course);
        $old = $this->make_student($course);
        $completed = $this->make_student($course);
        $generator = $this->getDataGenerator();
        $generator->create_user_course_lastaccess($zero, $course, 0);
        $generator->create_user_course_lastaccess($once, $course, $this->now - 1);
        $generator->create_user_course_lastaccess($old, $course, $this->now - 90 * DAYSECS);
        $this->complete_course($course, $completed);
        $rule = $this->make_rule($course);

        dispatch_service::scan($this->now);
        $this->assertCount(3, $this->sends($rule));
        $this->runAdhocTasks(send_notifications::class);

        $this->assertEqualsCanonicalizing([(int)$never->id, (int)$siteonly->id, (int)$zero->id], $this->recipients());
        $this->assertSame(['accepted', 'accepted', 'accepted'], array_column($this->sends($rule), 'status'));
    }

    /**
     * Each possible first-access deadline baseline can be the most recent date.
     *
     * @return array
     */
    public static function first_access_baselines(): array {
        return [
            'enrolment is latest' => [1, 3, 2],
            'course is latest' => [3, 1, 2],
            'activation is latest' => [3, 2, 1],
        ];
    }

    /**
     * Verify the exact first due time and cap across repeated scans, including a late run.
     *
     * @param int $enrolmentdays Days since enrolment started.
     * @param int $coursedays Days since the course started.
     * @param int $activationdays Days since activation.
     * @dataProvider first_access_baselines
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('first_access_baselines')]
    public function test_never_accessed_uses_latest_baseline_and_honours_send_limit(
        int $enrolmentdays,
        int $coursedays,
        int $activationdays
    ): void {
        $course = $this->make_course($this->now - $coursedays * DAYSECS);
        $user = $this->make_student($course, $this->now - $enrolmentdays * DAYSECS);
        $rule = $this->make_rule($course, [
            'activatedat' => $this->now - $activationdays * DAYSECS,
            'repeatdays' => 2,
            'maxsends' => 2,
        ]);

        dispatch_service::scan($this->now - 1);
        $this->assertSame([], $this->sends($rule));
        dispatch_service::scan($this->now);
        dispatch_service::process($this->pending_send($rule, $this->now)->id, $this->now);

        dispatch_service::scan($this->now + 2 * DAYSECS - 1);
        $this->assertCount(1, $this->sends($rule));
        $late = $this->now + 20 * DAYSECS;
        dispatch_service::scan($late);
        dispatch_service::process($this->pending_send($rule, $late)->id, $late);
        dispatch_service::scan($late + 20 * DAYSECS);

        $this->assertSame([(int)$user->id, (int)$user->id], $this->recipients());
        $this->assertCount(2, $this->sends($rule));
        $this->assertSame(2, (int)$this->state($rule, $user)->sentcount);
    }

    /**
     * A pause suppresses queued work and reactivation resumes the existing cycle.
     */
    public function test_never_accessed_pause_and_reactivation_preserve_progress(): void {
        $this->setAdminUser();
        $course = $this->make_course();
        $user = $this->make_student($course);
        $rule = $this->make_rule($course, ['repeatdays' => 2, 'maxsends' => 2]);
        dispatch_service::scan($this->now);
        dispatch_service::process($this->pending_send($rule, $this->now)->id, $this->now);

        $repeat = $this->now + 2 * DAYSECS;
        dispatch_service::scan($repeat);
        $pending = $this->pending_send($rule, $repeat);
        $original = $this->state($rule, $user);
        rule_service::set_enabled($rule->id, $course->id, false);
        dispatch_service::process($pending->id, $repeat);
        dispatch_service::scan($repeat);
        $this->assertSame(['accepted', 'suppressed'], array_column($this->sends($rule), 'status'));
        $this->assertSame([(int)$user->id], $this->recipients());

        rule_service::set_enabled($rule->id, $course->id, true);
        dispatch_service::scan($repeat);
        $resumed = $this->pending_send($rule, $repeat);
        $this->assertEquals($pending->id, $resumed->id);
        $this->assertEquals($original->cycle, $this->state($rule, $user)->cycle);
        dispatch_service::process($resumed->id, $repeat);
        $this->assertSame([(int)$user->id, (int)$user->id], $this->recipients());
    }

    /**
     * Account and enrolment suspension each block delivery and allow recovery after reinstatement.
     */
    public function test_never_accessed_rechecks_suspensions_after_reservation(): void {
        global $DB;
        $course = $this->make_course();
        $user = $this->make_student($course);
        $rule = $this->make_rule($course);
        dispatch_service::scan($this->now);
        $send = $this->pending_send($rule, $this->now);

        $DB->set_field('user', 'suspended', 1, ['id' => $user->id]);
        dispatch_service::process($send->id, $this->now);
        dispatch_service::scan($this->now);
        $this->assertSame('suppressed', $this->sends($rule)[0]->status);
        $this->assertSame([], $this->recipients());
        $DB->set_field('user', 'suspended', 0, ['id' => $user->id]);
        dispatch_service::scan($this->now);
        $this->assertEquals($send->id, $this->pending_send($rule, $this->now)->id);

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $user->id]);
        dispatch_service::process($send->id, $this->now);
        dispatch_service::scan($this->now);
        $this->assertSame('suppressed', $this->sends($rule)[0]->status);
        $this->assertSame([], $this->recipients());
        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $user->id]);
        dispatch_service::scan($this->now);
        dispatch_service::process($this->pending_send($rule, $this->now)->id, $this->now);

        $this->assertSame([(int)$user->id], $this->recipients());
        $this->assertCount(1, $this->sends($rule));
    }

    /**
     * Known limitation: unenrolment erases the course access record, so a returning visitor is invited again.
     */
    public function test_never_accessed_unenrolment_and_reenrolment_forgets_the_visit(): void {
        global $DB;
        $course = $this->make_course();
        $user = $this->make_student($course);
        $this->getDataGenerator()->create_user_course_lastaccess($user, $course, $this->now - DAYSECS);
        $rule = $this->make_rule($course);
        dispatch_service::scan($this->now);
        $this->assertSame([], $this->sends($rule));

        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($instance, $user->id);
        $this->assertFalse($DB->record_exists('user_lastaccess', ['userid' => $user->id, 'courseid' => $course->id]));
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student', 'manual', $this->now);

        $due = $this->now + DAYSECS;
        dispatch_service::scan($this->now);
        dispatch_service::scan($due);
        $this->assertEquals($user->id, $this->pending_send($rule, $due)->userid);
    }

    /**
     * Expiry suppresses a reservation and renewal starts a new deadline for students with no prior access.
     */
    public function test_never_accessed_expiry_and_renewal(): void {
        global $DB;
        $course = $this->make_course();
        $expiry = $this->now + 1;
        $user = $this->make_student($course, end: $expiry);
        $returning = $this->make_student($course, end: $expiry);
        $this->getDataGenerator()->create_user_course_lastaccess($returning, $course, $this->now - 90 * DAYSECS);
        $rule = $this->make_rule($course);
        dispatch_service::scan($this->now);
        $old = $this->pending_send($rule, $this->now);
        $this->assertEquals($user->id, $old->userid);

        dispatch_service::process($old->id, $expiry);
        dispatch_service::scan($expiry);
        $this->assertSame('suppressed', $this->sends($rule)[0]->status);
        $this->assertSame([], $this->recipients());

        $renewal = $this->now + 3 * DAYSECS;
        foreach ([$user, $returning] as $student) {
            $enrolment = $DB->get_record('user_enrolments', ['userid' => $student->id], '*', MUST_EXIST);
            $enrolment->timestart = $renewal;
            $enrolment->timeend = 0;
            $DB->update_record('user_enrolments', $enrolment);
        }
        $due = $renewal + DAYSECS;
        dispatch_service::scan($renewal);
        dispatch_service::scan($due - 1);
        $this->assertCount(1, $this->sends($rule));
        dispatch_service::scan($due);
        $new = $this->pending_send($rule, $due);
        $this->assertEquals($user->id, $new->userid);
        $this->assertGreaterThan((int)$old->cycle, (int)$new->cycle);
        dispatch_service::process($new->id, $due);
        $this->assertSame([(int)$user->id], $this->recipients());
    }

    /**
     * First access or completion after queuing invalidates the dispatch without consuming a send.
     */
    public function test_never_accessed_cancels_queued_messages_after_access_or_completion(): void {
        $course = $this->make_course();
        $visited = $this->make_student($course);
        $completed = $this->make_student($course);
        $rule = $this->make_rule($course, ['repeatdays' => 2, 'maxsends' => 3]);
        dispatch_service::scan($this->now);
        $sends = $this->sends($rule);
        $this->assertCount(2, $sends);
        $this->assertSame(['pending', 'pending'], array_column($sends, 'status'));

        $this->getDataGenerator()->create_user_course_lastaccess($visited, $course, $this->now + 1);
        $this->complete_course($course, $completed);
        foreach ($sends as $send) {
            dispatch_service::process($send->id, $this->now + 1);
        }
        dispatch_service::scan($this->now + 91 * DAYSECS);

        $this->assertSame(['suppressed', 'suppressed'], array_column($this->sends($rule), 'status'));
        $this->assertSame(0, (int)$this->state($rule, $visited)->sentcount);
        $this->assertSame(0, (int)$this->state($rule, $completed)->sentcount);
        $this->assertSame([], $this->recipients());
    }

    /**
     * Exercise lock contention and replay through both public dispatch entry points.
     */
    public function test_never_accessed_discovers_and_delivers_once_under_contention(): void {
        global $CFG, $DB;
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $course = $this->make_course();
        $user = $this->make_student($course);
        $rule = $this->make_rule($course);

        $lock = dispatch_service::lock($rule->id, 0);
        $this->assertNotFalse($lock);
        try {
            dispatch_service::scan($this->now);
            $this->assertSame([], $this->sends($rule));
        } finally {
            $lock->release();
        }

        dispatch_service::scan($this->now);
        dispatch_service::scan($this->now);
        $send = $this->pending_send($rule, $this->now);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\' . send_notifications::class]));

        $lock = dispatch_service::lock($rule->id, 0);
        $this->assertNotFalse($lock);
        try {
            dispatch_service::process($send->id, $this->now);
            $this->assertSame('pending', $this->sends($rule)[0]->status);
            $this->assertSame([], $this->recipients());
        } finally {
            $lock->release();
        }

        dispatch_service::process($send->id, $this->now);
        $this->runAdhocTasks(send_notifications::class);
        dispatch_service::scan($this->now + DAYSECS);
        $this->assertSame([(int)$user->id], $this->recipients());
        $this->assertSame(['accepted'], array_column($this->sends($rule), 'status'));
        $this->assertSame(1, (int)$this->sends($rule)[0]->attempts);
    }

    /**
     * Create a graded quiz, one true/false question and a retry rule.
     *
     * @param \stdClass $course Course.
     * @param int $attempts Allowed attempts.
     * @param array $overrides Rule settings.
     * @return array
     */
    private function make_quiz_rule(\stdClass $course, int $attempts, array $overrides = []): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $quiz = $generator->create_module('quiz', [
            'course' => $course->id,
            'attempts' => $attempts,
            'grade' => 10,
            'gradepass' => 7,
            'grademethod' => QUIZ_GRADEHIGHEST,
            'sumgrades' => 1,
            'completion' => COMPLETION_TRACKING_NONE,
        ]);
        $questions = $generator->get_plugin_generator('core_question');
        $category = $questions->create_question_category();
        $question = $questions->create_question('truefalse', null, ['category' => $category->id, 'correctanswer' => 1]);
        quiz_add_quiz_question($question->id, $quiz, 0, 1);

        return [$quiz, $this->make_rule($course, $overrides + [
            'conditiontype' => 'quiz_failed_attempts_remaining',
            'cmid' => $quiz->cmid,
        ])];
    }

    /**
     * Finish a genuine Moodle quiz attempt and verify its effective gradebook result.
     *
     * @param \stdClass $quiz Quiz.
     * @param \stdClass $user Student.
     * @param int $finishedat Submission time.
     * @param bool $pass Whether to answer correctly.
     */
    private function finish_attempt(\stdClass $quiz, \stdClass $user, int $finishedat, bool $pass = false): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $this->setUser($user);
        try {
            $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
            $attempt = $generator->create_attempt($quiz->id, $user->id);
            $answer = get_string($pass ? 'true' : 'false', 'qtype_truefalse');
            $generator->submit_responses($attempt->id, [1 => $answer], false, true, $finishedat);
        } finally {
            $this->setAdminUser();
        }

        $attempt = $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
        $this->assertSame('finished', $attempt->state);
        $this->assertSame($finishedat, (int)$attempt->timefinish);
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'itemnumber' => 0]);
        $this->assertEquals(7, $item->gradepass);
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $user->id]);
        $this->assertNotFalse($grade);
        $this->assertNotNull($grade->finalgrade);
        $this->assertSame($pass ? 10.0 : 0.0, (float)$grade->finalgrade);
    }

    /**
     * A 7/10 threshold, two attempts and an independent second module after course completion.
     */
    public function test_corporate_quiz_grade_boundaries_and_new_access_restriction(): void {
        global $DB;
        $course = $this->make_course();
        [$quiz, $rule] = $this->make_quiz_rule($course, 2);
        foreach ([5, 7, 9] as $score) {
            $student = $this->make_student($course);
            $this->finish_attempt($quiz, $student, $this->now);
            $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'quiz',
                'iteminstance' => $quiz->id, 'itemnumber' => 0]);
            $item->update_final_grade($student->id, $score, 'test');
            if ($score === 5) {
                $this->complete_course($course, $student);
                $failedid = $student->id;
            }
        }
        $due = $this->now + DAYSECS;
        dispatch_service::scan($due);
        $send = $this->pending_send($rule, $due);
        $this->assertEquals($failedid, $send->userid);
        $DB->set_field('quiz', 'subnet', '192.0.2.0/24', ['id' => $quiz->id]);
        dispatch_service::process($send->id, $due);
        $this->assertSame([], $this->recipients());
        $this->assertSame('suppressed', $this->sends($rule)[0]->status);
    }

    /**
     * Preview uses quiz eligibility before the due date, even for a student who completed the course.
     */
    public function test_quiz_preview_counts_eligible_failures_before_the_deadline(): void {
        $course = $this->make_course();
        $failed = $this->make_student($course);
        $passed = $this->make_student($course);
        $this->make_student($course);
        [$quiz, $rule] = $this->make_quiz_rule($course, 3);
        $this->finish_attempt($quiz, $failed, $this->now);
        $this->finish_attempt($quiz, $passed, $this->now, true);
        $this->complete_course($course, $failed);

        $summary = preview_service::eligibility_summary($course->id, $rule);
        $this->assertEquals(2, $summary->examined);
        $this->assertEquals(1, $summary->eligible);
        $this->assertSame([], $this->sends($rule));
        $this->assertSame([], $this->recipients());

        $due = $this->now + DAYSECS;
        dispatch_service::scan($this->now);
        dispatch_service::scan($due - 1);
        $this->assertSame([], $this->sends($rule));
        dispatch_service::scan($due);
        dispatch_service::process($this->pending_send($rule, $due)->id, $due);
        $this->assertSame([(int)$failed->id], $this->recipients());
    }

    /**
     * A quiz works with completion disabled and passing after a failure cancels queued delivery.
     */
    public function test_quiz_pass_after_reservation_suppresses_delivery(): void {
        $course = $this->make_course(completion: false);
        $user = $this->make_student($course);
        [$quiz, $rule] = $this->make_quiz_rule($course, 3);
        $this->finish_attempt($quiz, $user, $this->now);
        dispatch_service::scan($this->now);
        $due = $this->now + DAYSECS;
        dispatch_service::scan($due);
        $send = $this->pending_send($rule, $due);

        $this->finish_attempt($quiz, $user, $due + 1, true);
        dispatch_service::process($send->id, $due + 1);
        dispatch_service::scan($due + 30 * DAYSECS);

        $this->assertSame([], $this->recipients());
        $this->assertSame(['suppressed'], array_column($this->sends($rule), 'status'));
        $this->assertSame(0, (int)$this->state($rule, $user)->sentcount);
    }

    /**
     * A fresh failure restarts the first-delay timer and retains the total send limit.
     */
    public function test_quiz_new_failure_restarts_deadline_without_resetting_limit(): void {
        $course = $this->make_course(completion: false);
        $user = $this->make_student($course);
        [$quiz, $rule] = $this->make_quiz_rule($course, 5, ['repeatdays' => 2, 'maxsends' => 2]);
        $this->finish_attempt($quiz, $user, $this->now);
        dispatch_service::scan($this->now);
        $firstdue = $this->now + DAYSECS;
        dispatch_service::scan($firstdue);
        $first = $this->pending_send($rule, $firstdue);
        dispatch_service::process($first->id, $firstdue);

        $secondfailure = $firstdue + 2 * DAYSECS;
        $this->finish_attempt($quiz, $user, $secondfailure);
        dispatch_service::scan($secondfailure);
        $seconddue = $secondfailure + DAYSECS;
        dispatch_service::scan($seconddue - 1);
        $this->assertCount(1, $this->sends($rule));
        $this->assertSame(1, (int)$this->state($rule, $user)->sentcount);
        dispatch_service::scan($seconddue);
        $second = $this->pending_send($rule, $seconddue);
        $this->assertEquals($first->cycle, $second->cycle);
        $this->assertSame(2, (int)$second->seq);
        dispatch_service::process($second->id, $seconddue);

        $this->finish_attempt($quiz, $user, $seconddue + 1);
        dispatch_service::scan($seconddue + 1);
        dispatch_service::scan($seconddue + 30 * DAYSECS);
        $this->assertSame(2, (int)$this->state($rule, $user)->sentcount);
        $this->assertSame(['accepted', 'accepted'], array_column($this->sends($rule), 'status'));
        $this->assertSame([(int)$user->id, (int)$user->id], $this->recipients());
    }

    /**
     * A failing grade edit must not shorten the configured repeat interval.
     */
    public function test_regrade_preserves_repeat_interval(): void {
        global $DB;
        $course = $this->make_course(completion: false);
        $user = $this->make_student($course);
        [$quiz, $rule] = $this->make_quiz_rule($course, 3, ['repeatdays' => 7, 'maxsends' => 2]);
        $this->finish_attempt($quiz, $user, $this->now);
        $due = $this->now + DAYSECS;
        dispatch_service::scan($due);
        dispatch_service::process($this->pending_send($rule, $due)->id, $due);
        $item = \grade_item::fetch(['itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'itemnumber' => 0]);
        $DB->set_field('grade_grades', 'timemodified', $due + 60, ['itemid' => $item->id, 'userid' => $user->id]);
        dispatch_service::scan($due + 2 * DAYSECS);
        $this->assertCount(1, $this->sends($rule));
        $this->assertEquals($due + 7 * DAYSECS, $this->state($rule, $user)->nextdue);
    }

    /**
     * Manual release has no timestamp: start from the first observation after the block.
     */
    public function test_quiz_manual_release_restarts_initial_delay(): void {
        $course = $this->make_course(completion: false);
        $user = $this->make_student($course);
        [$quiz, $rule] = $this->make_quiz_rule($course, 2);
        $this->finish_attempt($quiz, $user, $this->now);
        set_coursemodule_visible($quiz->cmid, 0);
        dispatch_service::scan($this->now + DAYSECS);
        set_coursemodule_visible($quiz->cmid, 1);
        $released = $this->now + 5 * DAYSECS;
        dispatch_service::scan($released);
        $this->assertSame([], $this->sends($rule));
        dispatch_service::scan($released + DAYSECS);
        $this->assertCount(1, $this->sends($rule));
    }

    /**
     * An exhausted quiz becomes eligible only after a new attempt is granted and detected.
     */
    public function test_quiz_later_grant_starts_deadline_at_detection(): void {
        $course = $this->make_course(completion: false);
        $user = $this->make_student($course);
        [$quiz, $rule] = $this->make_quiz_rule($course, 1);
        $this->finish_attempt($quiz, $user, $this->now);
        dispatch_service::scan($this->now);
        $beforegrant = $this->now + 10 * DAYSECS;
        dispatch_service::scan($beforegrant);
        $this->assertSame([], $this->sends($rule));

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $generator->create_override(['quiz' => $quiz->id, 'userid' => $user->id, 'attempts' => 2]);
        $detected = $beforegrant + DAYSECS;
        dispatch_service::scan($detected);
        $due = $detected + DAYSECS;
        dispatch_service::scan($due - 1);
        $this->assertSame([], $this->sends($rule));
        dispatch_service::scan($due);
        dispatch_service::scan($due);
        $send = $this->pending_send($rule, $due);
        dispatch_service::process($send->id, $due);
        dispatch_service::process($send->id, $due);
        dispatch_service::scan($due + 30 * DAYSECS);

        $this->assertSame([(int)$user->id], $this->recipients());
        $this->assertSame(['accepted'], array_column($this->sends($rule), 'status'));
    }
}
