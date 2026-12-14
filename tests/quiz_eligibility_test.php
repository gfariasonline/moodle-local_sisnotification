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

use local_sisnotification\local\quiz_eligibility;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(quiz_eligibility::class)]
/**
 * Tests for the "quiz failed with attempts remaining" eligibility check.
 *
 * Every attempt is made through the real quiz API, so quiz_grades and the
 * gradebook hold the values Moodle itself computed.
 *
 * @package    local_sisnotification
 * @category   test
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \local_sisnotification\local\quiz_eligibility
 */
final class quiz_eligibility_test extends \advanced_testcase {
    /** @var int Pass grade (out of 100) used by every quiz. */
    private const PASS = 60;

    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /** @var int Course start date. */
    private int $startdate;

    /** @var int Evaluation time; every attempt finishes before it. */
    private int $now;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->startdate = time() - 30 * DAYSECS;
        $this->now = time() + 10 * DAYSECS;
        $this->course = $this->getDataGenerator()->create_course([
            'startdate' => $this->startdate, 'enablecompletion' => 1,
        ]);
        $this->student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'student');
    }

    /**
     * Create a quiz with two true/false questions worth one mark each.
     *
     * @param array $settings Quiz settings.
     * @param string $qtype Question type of every question.
     * @param int $questions Number of questions.
     * @return \stdClass Quiz record with cmid.
     */
    private function create_quiz(array $settings = [], string $qtype = 'truefalse', int $questions = 2): \stdClass {
        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance(array_merge([
            'course' => $this->course->id, 'grade' => 100, 'sumgrades' => $questions, 'questionsperpage' => 0,
            'preferredbehaviour' => 'deferredfeedback', 'attempts' => 3, 'grademethod' => QUIZ_GRADEHIGHEST,
        ], $settings));
        $qgen = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $qgen->create_question_category();
        for ($i = 0; $i < $questions; $i++) {
            $question = $qgen->create_question($qtype, null, ['category' => $category->id]);
            quiz_add_quiz_question($question->id, $quiz);
        }
        $item = $this->grade_item($quiz);
        $item->gradepass = self::PASS;
        $item->update();
        return $quiz;
    }

    /**
     * Fetch the quiz grade item.
     *
     * @param \stdClass $quiz Quiz.
     * @return \grade_item
     */
    private function grade_item(\stdClass $quiz): \grade_item {
        return \grade_item::fetch(['courseid' => $this->course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
            'iteminstance' => $quiz->id, 'itemnumber' => 0]);
    }

    /**
     * Make an attempt as the user, through the quiz API.
     *
     * @param \stdClass $quiz Quiz.
     * @param \stdClass $user User.
     * @param int $correct Number of questions answered correctly; -1 for an essay answer.
     * @param int|null $timefinish Finish time; null keeps the attempt in progress.
     * @return int Attempt id.
     */
    private function attempt(\stdClass $quiz, \stdClass $user, int $correct, ?int $timefinish = null): int {
        global $USER;
        $previous = $USER;
        $this->setUser($user);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $attempt = $generator->create_attempt($quiz->id, $user->id);
        $responses = [];
        $slots = (int)$quiz->sumgrades;
        for ($slot = 1; $slot <= $slots; $slot++) {
            if ($correct < 0) {
                $responses[$slot] = 'A fictitious essay answer.';
            } else {
                $responses[$slot] = $slot <= $correct ? 'True' : 'False';
            }
        }
        $generator->submit_responses($attempt->id, $responses, false, $timefinish !== null, $timefinish);
        $this->setUser($previous);
        return (int)$attempt->id;
    }

    /**
     * Evaluate the condition and return the result.
     *
     * @param \stdClass $quiz Quiz (or any record with cmid).
     * @param int|null $now Evaluation time.
     * @param array $state State fields.
     * @param \stdClass|null $user Recipient.
     * @return \stdClass
     */
    private function evaluate(\stdClass $quiz, ?int $now = null, array $state = [], ?\stdClass $user = null): \stdClass {
        $user = $user ?? $this->student;
        $rule = (object)['id' => 1, 'conditiontype' => 'quiz_failed_attempts_remaining', 'cmid' => $quiz->cmid,
            'activatedat' => $this->startdate + 10];
        $state = (object)array_merge(['userid' => $user->id, 'enrolat' => $this->startdate + 20,
            'baseat' => PHP_INT_MAX - 1, 'observedat' => 0, 'lastaccess' => 0], $state);
        // Pre-filled the way condition_evaluator does, with values that must be replaced.
        $result = (object)['allowed' => true, 'reason' => 'stale', 'temporary' => true,
            'baseat' => $state->baseat, 'lastaccess' => 0, 'attemptid' => -1];
        $course = get_course($this->course->id);
        quiz_eligibility::evaluate($rule, $state, $course, $now ?? $this->now, $result);
        return $result;
    }

    /**
     * Assert the outcome of an evaluation.
     *
     * @param \stdClass $result Result.
     * @param bool $allowed Expected allowed.
     * @param string $reason Expected reason.
     * @param bool $temporary Expected temporary flag.
     */
    private function assert_result(\stdClass $result, bool $allowed, string $reason, bool $temporary): void {
        $this->assertSame(
            [$allowed, $reason, $temporary],
            [$result->allowed, $result->reason, $result->temporary],
            'Unexpected result: ' . json_encode($result)
        );
    }

    /**
     * Grade methods and attempt sequences (percent per attempt).
     *
     * @return array
     */
    public static function grade_method_provider(): array {
        return [
            'highest: best 50 fails' => [QUIZ_GRADEHIGHEST, [0, 1], true, ''],
            'highest: best 100 passes' => [QUIZ_GRADEHIGHEST, [1, 2], false, 'quiz_passed'],
            'average: 50 fails' => [QUIZ_GRADEAVERAGE, [2, 0], true, ''],
            'average: 75 passes' => [QUIZ_GRADEAVERAGE, [2, 1], false, 'quiz_passed'],
            'first: first 100 passes' => [QUIZ_ATTEMPTFIRST, [2, 0], false, 'quiz_passed'],
            'first: first 0 fails' => [QUIZ_ATTEMPTFIRST, [0, 2], true, ''],
            'last: last 0 fails' => [QUIZ_ATTEMPTLAST, [2, 0], true, ''],
            'last: last 100 passes' => [QUIZ_ATTEMPTLAST, [0, 2], false, 'quiz_passed'],
        ];
    }

    /**
     * The gradebook grade follows the quiz grading method.
     *
     * @dataProvider grade_method_provider
     * @param string $method Grade method.
     * @param array $sequence Correct answers per attempt.
     * @param bool $allowed Expected allowed.
     * @param string $reason Expected reason.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('grade_method_provider')]
    public function test_grade_methods(string $method, array $sequence, bool $allowed, string $reason): void {
        $quiz = $this->create_quiz(['grademethod' => $method]);
        $finish = time();
        $lastid = 0;
        foreach ($sequence as $i => $correct) {
            $lastid = $this->attempt($quiz, $this->student, $correct, $finish + $i);
        }
        $result = $this->evaluate($quiz);
        $this->assert_result($result, $allowed, $reason, false);
        $this->assertSame($lastid, $result->attemptid);
    }

    public function test_failed_attempt_with_attempts_left_is_allowed_with_baseat(): void {
        $quiz = $this->create_quiz();
        $finish = time() + 5;
        $attemptid = $this->attempt($quiz, $this->student, 1, $finish);
        $grade = \grade_grade::fetch(['itemid' => $this->grade_item($quiz)->id, 'userid' => $this->student->id]);

        $result = $this->evaluate($quiz);

        $this->assert_result($result, true, '', false);
        $this->assertSame($attemptid, $result->attemptid);
        // The state baseat (PHP_INT_MAX - 1) is never used.
        $this->assertSame(max($finish, (int)$grade->timemodified, $this->startdate + 20), $result->baseat);
    }

    public function test_baseat_uses_enrolment_activation_and_course_start(): void {
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time() - DAYSECS);
        $late = time() + 2 * DAYSECS;
        $this->assertSame($late, $this->evaluate($quiz, null, ['enrolat' => $late])->baseat);
        global $DB;
        $DB->set_field('course', 'startdate', $late + 1, ['id' => $this->course->id]);
        $this->assertSame($late + 1, $this->evaluate($quiz, null, ['enrolat' => 0])->baseat);
    }

    public function test_no_attempt(): void {
        $quiz = $this->create_quiz();
        $result = $this->evaluate($quiz);
        $this->assert_result($result, false, 'quiz_no_attempt', true);
        $this->assertSame(0, $result->attemptid);
    }

    public function test_attempt_in_progress_is_pending(): void {
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $this->attempt($quiz, $this->student, 0, null);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
    }

    public function test_overdue_attempt_is_pending(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $id = $this->attempt($quiz, $this->student, 0, null);
        $DB->set_field('quiz_attempts', 'state', 'overdue', ['id' => $id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
    }

    public function test_submitted_attempt_waiting_for_grading_task_is_pending(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $id = $this->attempt($quiz, $this->student, 0, time() + 1);
        // State introduced in Moodle 5.0; written as a literal so it also runs on 4.5.
        $DB->update_record('quiz_attempts', (object)['id' => $id, 'state' => 'submitted', 'sumgrades' => null]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
    }

    public function test_not_started_precreated_attempt_is_ignored(): void {
        global $DB;
        $quiz = $this->create_quiz(['attempts' => 2]);
        $first = $this->attempt($quiz, $this->student, 0, time());
        $id = $this->attempt($quiz, $this->student, 0, null);
        $DB->set_field('quiz_attempts', 'state', 'notstarted', ['id' => $id]);
        $result = $this->evaluate($quiz);
        $this->assert_result($result, true, '', false);
        $this->assertSame($first, $result->attemptid);
    }

    public function test_preview_attempts_are_ignored(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $id = $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('quiz_attempts', 'preview', 1, ['id' => $id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_no_attempt', true);
    }

    public function test_only_abandoned_attempt_is_not_a_real_attempt(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $id = $this->attempt($quiz, $this->student, 0, null);
        $DB->update_record('quiz_attempts', (object)['id' => $id, 'state' => 'abandoned']);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_no_attempt', true);
    }

    public function test_abandoned_attempt_counts_against_the_limit(): void {
        global $DB;
        $quiz = $this->create_quiz(['attempts' => 2]);
        $this->attempt($quiz, $this->student, 0, time());
        $id = $this->attempt($quiz, $this->student, 0, null);
        $DB->set_field('quiz_attempts', 'state', 'abandoned', ['id' => $id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_exhausted', false);
    }

    public function test_manual_grading_pending(): void {
        $quiz = $this->create_quiz(['attempts' => 3], 'essay', 1);
        $this->attempt($quiz, $this->student, -1, time());
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
    }

    /**
     * Which ungraded attempt matters depends on the grading method.
     *
     * @return array
     */
    public static function ungraded_provider(): array {
        return [
            'first ignores a later ungraded attempt' => [QUIZ_ATTEMPTFIRST, true, ''],
            'last waits for the last attempt' => [QUIZ_ATTEMPTLAST, false, 'quiz_pending'],
            'highest waits for every attempt' => [QUIZ_GRADEHIGHEST, false, 'quiz_pending'],
            'average waits for every attempt' => [QUIZ_GRADEAVERAGE, false, 'quiz_pending'],
        ];
    }

    /**
     * Ungraded attempts only block the methods they can change.
     *
     * @dataProvider ungraded_provider
     * @param string $method Grade method.
     * @param bool $allowed Expected allowed.
     * @param string $reason Expected reason.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ungraded_provider')]
    public function test_ungraded_attempt_by_method(string $method, bool $allowed, string $reason): void {
        global $DB;
        $quiz = $this->create_quiz(['grademethod' => $method]);
        $this->attempt($quiz, $this->student, 0, time());
        $id = $this->attempt($quiz, $this->student, 0, time() + 1);
        $DB->set_field('quiz_attempts', 'sumgrades', null, ['id' => $id]);
        $result = $this->evaluate($quiz);
        $this->assertSame([$allowed, $reason], [$result->allowed, $result->reason], json_encode($result));
    }

    public function test_attempt_limit_reached(): void {
        $quiz = $this->create_quiz(['attempts' => 2]);
        $this->attempt($quiz, $this->student, 0, time());
        $this->attempt($quiz, $this->student, 1, time() + 1);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_exhausted', false);
    }

    public function test_unlimited_attempts(): void {
        $quiz = $this->create_quiz(['attempts' => 0]);
        for ($i = 0; $i < 4; $i++) {
            $this->attempt($quiz, $this->student, 0, time() + $i);
        }
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    public function test_passed_wins_over_exhausted(): void {
        $quiz = $this->create_quiz(['attempts' => 1]);
        $this->attempt($quiz, $this->student, 2, time());
        $this->assert_result($this->evaluate($quiz), false, 'quiz_passed', false);
    }

    public function test_user_override_adds_attempts(): void {
        $quiz = $this->create_quiz(['attempts' => 1]);
        $this->attempt($quiz, $this->student, 0, time());
        $this->assert_result($this->evaluate($quiz), false, 'quiz_exhausted', false);
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_override([
            'quiz' => $quiz->id, 'userid' => $this->student->id, 'attempts' => 2,
        ]);
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    public function test_most_lenient_group_override_applies(): void {
        $quiz = $this->create_quiz(['attempts' => 1]);
        $gen = $this->getDataGenerator();
        $g1 = $gen->create_group(['courseid' => $this->course->id]);
        $g2 = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $this->student->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $this->student->id]);
        $quizgen = $gen->get_plugin_generator('mod_quiz');
        $quizgen->create_override(['quiz' => $quiz->id, 'groupid' => $g1->id, 'attempts' => 1]);
        $quizgen->create_override(['quiz' => $quiz->id, 'groupid' => $g2->id, 'attempts' => 0]);
        for ($i = 0; $i < 3; $i++) {
            $this->attempt($quiz, $this->student, 0, time() + $i);
        }
        // Group 2 gives unlimited attempts, the most lenient value.
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    public function test_user_override_beats_group_override(): void {
        $quiz = $this->create_quiz(['attempts' => 1]);
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $quizgen = $gen->get_plugin_generator('mod_quiz');
        $quizgen->create_override(['quiz' => $quiz->id, 'groupid' => $group->id, 'attempts' => 5]);
        $this->attempt($quiz, $this->student, 0, time());
        $this->attempt($quiz, $this->student, 0, time() + 1);
        $this->assert_result($this->evaluate($quiz), true, '', false);
        $quizgen->create_override(['quiz' => $quiz->id, 'userid' => $this->student->id, 'attempts' => 2]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_exhausted', false);
    }

    public function test_override_of_another_user_is_ignored(): void {
        $quiz = $this->create_quiz(['attempts' => 1]);
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_override([
            'quiz' => $quiz->id, 'userid' => $other->id, 'attempts' => 0,
        ]);
        $this->attempt($quiz, $this->student, 0, time());
        $this->assert_result($this->evaluate($quiz), false, 'quiz_exhausted', false);
    }

    public function test_closed_quiz(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('quiz', 'timeclose', $this->now - 1, ['id' => $quiz->id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_closed', false);
        // At the close time itself Moodle still allows a new attempt.
        $this->assert_result($this->evaluate($quiz, $this->now - 1), true, '', false);
    }

    public function test_user_override_reopens_closed_quiz(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('quiz', 'timeclose', $this->now - 1, ['id' => $quiz->id]);
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_override([
            'quiz' => $quiz->id, 'userid' => $this->student->id, 'timeclose' => $this->now + DAYSECS,
        ]);
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    public function test_group_override_without_close_date_wins(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $gen = $this->getDataGenerator();
        $g1 = $gen->create_group(['courseid' => $this->course->id]);
        $g2 = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $this->student->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $this->student->id]);
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('quiz', 'timeclose', $this->now - 1, ['id' => $quiz->id]);
        $quizgen = $gen->get_plugin_generator('mod_quiz');
        $quizgen->create_override(['quiz' => $quiz->id, 'groupid' => $g1->id, 'timeclose' => $this->now - 5]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_closed', false);
        $quizgen->create_override(['quiz' => $quiz->id, 'groupid' => $g2->id, 'timeclose' => 0]);
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    public function test_quiz_not_open_yet(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('quiz', 'timeopen', $this->now + 100, ['id' => $quiz->id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_unavailable', true);
        // Once open, the opening time is part of baseat.
        $result = $this->evaluate($quiz, $this->now + 100);
        $this->assert_result($result, true, '', false);
        $this->assertSame($this->now + 100, $result->baseat);
    }

    public function test_user_override_opens_earlier(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('quiz', 'timeopen', $this->now + 100, ['id' => $quiz->id]);
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_override([
            'quiz' => $quiz->id, 'userid' => $this->student->id, 'timeopen' => $this->now - 100,
        ]);
        $result = $this->evaluate($quiz);
        $this->assert_result($result, true, '', false);
        $this->assertSame($this->now - 100, $result->baseat);
    }

    public function test_delay_between_attempts_matches_native_rule(): void {
        global $DB;
        $quiz = $this->create_quiz(['delay1' => HOURSECS, 'delay2' => 2 * HOURSECS]);
        $finish = $this->now - 10 * HOURSECS;
        $this->attempt($quiz, $this->student, 0, $finish);
        $release = $finish + HOURSECS;

        $this->assert_result($this->evaluate($quiz, $release - 1), false, 'quiz_unavailable', true);
        $result = $this->evaluate($quiz, $release);
        $this->assert_result($result, true, '', false);
        $this->assertSame($release, $result->baseat);

        // Cross-check the boundary with the native rule.
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $this->student->id);
        $last = $DB->get_record('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $this->student->id]);
        $this->assertNotFalse((new \quizaccess_delaybetweenattempts($quizobj, $release - 1))->prevent_new_attempt(1, $last));
        $this->assertFalse((new \quizaccess_delaybetweenattempts($quizobj, $release))->prevent_new_attempt(1, $last));

        // The second delay applies after the second attempt.
        $this->attempt($quiz, $this->student, 0, $release);
        $this->assert_result($this->evaluate($quiz, $release + 2 * HOURSECS - 1), false, 'quiz_unavailable', true);
        $this->assertSame($release + 2 * HOURSECS, $this->evaluate($quiz, $release + 2 * HOURSECS)->baseat);
    }

    public function test_delay_ending_after_close_is_closed(): void {
        global $DB;
        $quiz = $this->create_quiz(['delay1' => DAYSECS]);
        $finish = $this->now - HOURSECS;
        $this->attempt($quiz, $this->student, 0, $finish);
        $DB->set_field('quiz', 'timeclose', $this->now + HOURSECS, ['id' => $quiz->id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_closed', false);
    }

    public function test_gradebook_override_passes_failed_attempts(): void {
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $this->grade_item($quiz)->update_final_grade($this->student->id, 80, 'test');
        $this->assert_result($this->evaluate($quiz), false, 'quiz_passed', false);
    }

    public function test_gradebook_override_fails_passed_attempts(): void {
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 2, time());
        $this->assert_result($this->evaluate($quiz), false, 'quiz_passed', false);
        $this->grade_item($quiz)->update_final_grade($this->student->id, 40, 'test');
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    public function test_grade_exactly_at_pass_mark_passes(): void {
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $this->grade_item($quiz)->update_final_grade($this->student->id, self::PASS, 'test');
        $this->assert_result($this->evaluate($quiz), false, 'quiz_passed', false);
        $this->grade_item($quiz)->update_final_grade($this->student->id, self::PASS - 0.00001, 'test');
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    public function test_scale_grade_item(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $scale = $this->getDataGenerator()->create_scale(['scale' => 'Bad,Fair,Good,Great']);
        $item = $this->grade_item($quiz);
        $DB->update_record('grade_items', (object)['id' => $item->id, 'gradetype' => GRADE_TYPE_SCALE,
            'scaleid' => $scale->id, 'grademin' => 1, 'grademax' => 4, 'gradepass' => 3]);
        $gradeid = $DB->get_field('grade_grades', 'id', ['itemid' => $item->id, 'userid' => $this->student->id]);
        $DB->update_record('grade_grades', (object)['id' => $gradeid, 'finalgrade' => 2, 'rawgrade' => 2]);
        $this->assertTrue(quiz_eligibility::has_pass_grade($quiz->id));
        $this->assert_result($this->evaluate($quiz), true, '', false);
        $DB->set_field('grade_grades', 'finalgrade', 3, ['id' => $gradeid]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_passed', false);
    }

    public function test_gradebook_needing_update_is_pending(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('grade_items', 'needsupdate', 1, ['id' => $this->grade_item($quiz)->id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
    }

    public function test_missing_gradebook_grade_is_pending(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('grade_grades', 'finalgrade', null, ['itemid' => $this->grade_item($quiz)->id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
    }

    public function test_hidden_grade_is_pending_until_released(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $item = $this->grade_item($quiz);
        $DB->set_field('grade_items', 'hidden', $this->now + 100, ['id' => $item->id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
        $this->assert_result($this->evaluate($quiz, $this->now + 100), true, '', false);
        $DB->set_field('grade_items', 'hidden', 0, ['id' => $item->id]);
        $DB->set_field('grade_grades', 'hidden', 1, ['itemid' => $item->id]);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_pending', true);
    }

    /**
     * Invalid pass grade settings.
     *
     * @return array
     */
    public static function invalid_pass_grade_provider(): array {
        return [
            'no pass grade' => [['gradepass' => 0]],
            'pass grade above maximum' => [['gradepass' => 101]],
            'no grade type' => [['gradetype' => GRADE_TYPE_NONE]],
            'text grade type' => [['gradetype' => GRADE_TYPE_TEXT]],
        ];
    }

    /**
     * Without a valid pass grade nobody can fail, so the check fails closed.
     *
     * @dataProvider invalid_pass_grade_provider
     * @param array $fields Grade item fields.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_pass_grade_provider')]
    public function test_invalid_pass_grade(array $fields): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->update_record('grade_items', (object)(['id' => $this->grade_item($quiz)->id] + $fields));
        $this->assertFalse(quiz_eligibility::has_pass_grade($quiz->id));
        $this->assert_result($this->evaluate($quiz), false, 'quiz_unavailable', true);
    }

    public function test_has_pass_grade(): void {
        $quiz = $this->create_quiz();
        $this->assertTrue(quiz_eligibility::has_pass_grade($quiz->id));
        $this->assertFalse(quiz_eligibility::has_pass_grade(-5));
        $ungraded = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $this->course->id, 'grade' => 0,
        ]);
        $this->assertFalse(quiz_eligibility::has_pass_grade($ungraded->id));
    }

    public function test_hidden_activity_is_unavailable(): void {
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        set_coursemodule_visible($quiz->cmid, 0);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_unavailable', true);
    }

    public function test_availability_restriction_is_unavailable(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $tree = \core_availability\tree::get_root_json(
            [\availability_date\condition::get_json('>=', $this->now + DAYSECS)]
        );
        $DB->set_field('course_modules', 'availability', json_encode($tree), ['id' => $quiz->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_unavailable', true);
    }

    public function test_attempt_capability_removed(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/quiz:attempt', CAP_PROHIBIT, $roleid, \context_module::instance($quiz->cmid)->id);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_unavailable', true);
    }

    public function test_view_capability_removed(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/quiz:view', CAP_PROHIBIT, $roleid, \context_module::instance($quiz->cmid)->id);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_unavailable', true);
    }

    public function test_preview_user_is_unavailable(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/quiz:preview', CAP_ALLOW, $roleid, \context_module::instance($quiz->cmid)->id);
        $this->assert_result($this->evaluate($quiz), false, 'quiz_unavailable', true);
    }

    public function test_deleted_activity(): void {
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        // Moodle 5.2 deprecated course_delete_module() in favour of the course format actions.
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            (new \core_courseformat\local\cmactions($this->course))->delete($quiz->cmid);
        } else {
            course_delete_module($quiz->cmid);
        }
        $this->assert_result($this->evaluate($quiz), false, 'activity_deleted', false);
    }

    public function test_activity_being_deleted(): void {
        global $DB;
        $quiz = $this->create_quiz();
        $this->attempt($quiz, $this->student, 0, time());
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $quiz->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assert_result($this->evaluate($quiz), false, 'activity_deleted', false);
    }

    public function test_activity_that_is_not_a_quiz(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->assert_result($this->evaluate($page), false, 'activity_deleted', false);
    }

    public function test_completion_does_not_matter(): void {
        global $DB;
        $quiz = $this->create_quiz(['completion' => COMPLETION_TRACKING_MANUAL]);
        $this->attempt($quiz, $this->student, 0, time());
        $DB->insert_record('course_modules_completion', (object)['coursemoduleid' => $quiz->cmid,
            'userid' => $this->student->id, 'completionstate' => COMPLETION_COMPLETE, 'timemodified' => time()]);
        $this->assert_result($this->evaluate($quiz), true, '', false);
    }

    /**
     * The current user (cron, admin preview or another person) never changes the answer.
     */
    public function test_independent_of_current_user_and_read_only(): void {
        global $DB, $USER;
        $quiz = $this->create_quiz(['attempts' => 1]);
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $gen->get_plugin_generator('mod_quiz')->create_override(['quiz' => $quiz->id, 'groupid' => $group->id,
            'attempts' => 3]);
        $this->attempt($quiz, $this->student, 0, time());
        $other = $gen->create_user();
        $gen->enrol_user($other->id, $this->course->id, 'student');

        $tables = ['quiz_attempts', 'quiz_grades', 'grade_grades', 'grade_grades_history', 'course_modules_completion',
            'question_attempts', 'quiz_overrides', 'task_adhoc'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $DB->get_records($table);
        }
        $sink = $this->redirectEvents();
        $messages = $this->redirectMessages();

        $results = [];
        foreach (['none' => null, 'admin' => get_admin(), 'other' => $other, 'student' => $this->student] as $key => $user) {
            $this->setUser($user);
            $expected = $USER->id;
            $results[$key] = $this->evaluate($quiz);
            $this->assertSame($expected, $USER->id, "Session user changed when evaluating as $key");
        }

        foreach ($results as $key => $result) {
            $this->assertEquals($results['none'], $result, "Different result as $key");
        }
        $this->assert_result($results['none'], true, '', false);
        $this->assertSame(0, $sink->count());
        $this->assertSame(0, $messages->count());
        foreach ($tables as $table) {
            $this->assertEquals($before[$table], $DB->get_records($table), "Table $table changed");
        }
    }
}
