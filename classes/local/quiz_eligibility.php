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
 * Decide whether a learner failed a quiz and may still attempt it again.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sisnotification\local;

/**
 * Read-only check for the "quiz failed with attempts remaining" condition.
 *
 * Every decision is made for the recipient passed in the state, never for the
 * session user, so the answer is the same in cron, in an admin preview and in
 * the recipient's own session. Nothing is written: no overdue processing, no
 * regrading, no completion update. Whenever the data cannot prove that the
 * recipient failed and may start a new attempt now, the result is "not allowed".
 */
final class quiz_eligibility {
    /** Attempt states, as literals because some constants only exist from Moodle 5.0. */
    private const STATE_NOT_STARTED = 'notstarted';
    /** Submitted, waiting for the grading task (Moodle 5.0+). */
    private const STATE_SUBMITTED = 'submitted';
    /** Finished and graded, or waiting for manual grading. */
    private const STATE_FINISHED = 'finished';
    /** Never submitted. */
    private const STATE_ABANDONED = 'abandoned';

    /**
     * Evaluate the condition for the recipient in $state.
     *
     * Sets on $result: allowed, reason, temporary, baseat and attemptid (id of
     * the recipient's last finished real attempt, 0 when there is none). baseat
     * is the latest of enrolment, rule activation, course start, finished
     * attempts, gradebook grade, quiz opening and delay release; the stored
     * $state->baseat is never used.
     *
     * Reasons: quiz_exhausted, quiz_passed and quiz_closed are final;
     * quiz_unavailable, quiz_pending and quiz_no_attempt are temporary;
     * activity_deleted is final.
     *
     * @param \stdClass $rule Rule with cmid and activatedat.
     * @param \stdClass $state Cycle with userid and enrolat.
     * @param \stdClass $course Course record.
     * @param int $now Evaluation time.
     * @param \stdClass $result Result to update.
     */
    public static function evaluate(
        \stdClass $rule,
        \stdClass $state,
        \stdClass $course,
        int $now,
        \stdClass $result
    ): void {
        global $DB;
        $result->attemptid = 0;
        $result->baseat = max((int)$state->enrolat, (int)$rule->activatedat, (int)$course->startdate);
        try {
            self::check($rule, (int)$state->userid, $course, $now, $result);
        } catch (\Throwable $e) {
            if ($DB->is_transaction_started()) {
                throw $e;
            }
            debugging('Quiz eligibility could not be verified: ' . get_class($e), DEBUG_DEVELOPER);
            self::deny($result, 'quiz_unavailable', true);
        }
    }

    /**
     * Whether the quiz has a grade to pass that a learner can fail.
     *
     * @param int $quizid Quiz id.
     * @return bool
     */
    public static function has_pass_grade(int $quizid): bool {
        global $DB;
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, course');
        return $quiz && self::pass_grade_item($quiz) !== null;
    }

    /**
     * Run the checks in order; final outcomes come before temporary blockers.
     *
     * @param \stdClass $rule Rule.
     * @param int $userid Recipient.
     * @param \stdClass $course Course.
     * @param int $now Evaluation time.
     * @param \stdClass $result Result to update.
     */
    private static function check(\stdClass $rule, int $userid, \stdClass $course, int $now, \stdClass $result): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/accessrule/numattempts/rule.php');
        require_once($CFG->dirroot . '/mod/quiz/accessrule/openclosedate/rule.php');
        require_once($CFG->dirroot . '/mod/quiz/accessrule/delaybetweenattempts/rule.php');
        require_once($CFG->libdir . '/gradelib.php');

        // The course module, as the recipient sees it.
        $cms = get_fast_modinfo($course, $userid)->get_cms();
        $cm = $cms[(int)$rule->cmid] ?? null;
        $quiz = null;
        if ($cm && $cm->modname === 'quiz' && !$cm->deletioninprogress) {
            $quiz = $DB->get_record('quiz', ['id' => $cm->instance, 'course' => $course->id], 'id, course, grademethod');
        }
        if (!$quiz) {
            self::deny($result, 'activity_deleted', false);
            return;
        }

        // Without a valid grade to pass nobody can fail.
        $item = self::pass_grade_item($quiz);
        if (!$item) {
            self::deny($result, 'quiz_unavailable', true);
            return;
        }

        $attempts = self::settled_attempts($quiz, $userid, $result);
        if (!$attempts) {
            return;
        }
        $grade = self::failed_grade($item, $userid, $result);
        if (!$grade) {
            return;
        }
        $settings = quiz_update_effective_access(\mod_quiz\access_manager::load_quiz_and_settings($quiz->id), $userid);
        $quizobj = new \mod_quiz\quiz_settings($settings, $cm, $course);
        self::check_next_attempt($quizobj, $userid, $now, $attempts, $result);
        if ($result->allowed) {
            self::check_grade_visibility($item, $grade, $userid, $now, $result);
        }
    }

    /**
     * Obtain attempts counted by Moodle, ignoring previews and pre-created slots.
     * @param \stdClass $quiz Quiz record.
     * @param int $userid Recipient.
     * @param \stdClass $result Evaluation so far.
     * @return array Attempts in attempt order, or an empty array on denial.
     */
    private static function settled_attempts(\stdClass $quiz, int $userid, \stdClass $result): array {
        $real = [];
        foreach (quiz_get_user_attempts($quiz->id, $userid, 'all', false) as $attempt) {
            if ($attempt->state === self::STATE_NOT_STARTED) {
                continue;
            }
            if (!in_array($attempt->state, [self::STATE_FINISHED, self::STATE_ABANDONED, self::STATE_SUBMITTED], true)) {
                self::deny($result, 'quiz_pending', true);
                return [];
            }
            $real[] = $attempt;
            $result->baseat = max($result->baseat, (int)$attempt->timefinish);
            if ($attempt->state === self::STATE_FINISHED) {
                $result->attemptid = (int)$attempt->id;
                $result->finishedat = (int)$attempt->timefinish;
            }
        }
        if (self::grade_can_change($quiz, $real)) {
            self::deny($result, 'quiz_pending', true);
            return [];
        }
        if (!$result->attemptid) {
            self::deny($result, 'quiz_no_attempt', true);
            return [];
        }
        return $real;
    }

    /**
     * The gradebook result when it is a confirmed failure, including grade overrides.
     * @param \grade_item $item Main quiz grade item.
     * @param int $userid Recipient.
     * @param \stdClass $result Evaluation so far.
     * @return \grade_grade|null Null when the failure is not confirmed.
     */
    private static function failed_grade(\grade_item $item, int $userid, \stdClass $result): ?\grade_grade {
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
        $passed = (!$item->needsupdate && $grade) ? $grade->is_passed($item) : null;
        if ($passed === null) {
            self::deny($result, 'quiz_pending', true);
            return null;
        }
        $result->baseat = max($result->baseat, (int)$grade->timemodified);
        if ($passed) {
            self::deny($result, 'quiz_passed', false);
            return null;
        }
        return $grade;
    }

    /**
     * Withhold the message while the recipient cannot see the grade.
     * @param \grade_item $item Main quiz grade item.
     * @param \grade_grade $grade Recipient's grade.
     * @param int $userid Recipient.
     * @param int $now Evaluation time.
     * @param \stdClass $result Evaluation so far.
     */
    private static function check_grade_visibility(
        \grade_item $item,
        \grade_grade $grade,
        int $userid,
        int $now,
        \stdClass $result
    ): void {
        foreach ([$item->hidden, $grade->hidden] as $hidden) {
            if (self::is_hidden($hidden, $now)) {
                if (!has_capability('moodle/grade:viewhidden', \context_course::instance($item->courseid), $userid)) {
                    $result->undatedblock = $item->hidden == 1 || $grade->hidden == 1;
                    self::deny($result, 'quiz_pending', true);
                    return;
                }
            } else if ($hidden > 1) {
                $result->baseat = max($result->baseat, (int)$hidden);
            }
        }
    }

    /**
     * Evaluate native access rules with the recipient's effective settings.
     * @param \mod_quiz\quiz_settings $quizobj Effective quiz.
     * @param int $userid Recipient.
     * @param int $now Evaluation time.
     * @param array $real Counted attempts.
     * @param \stdClass $result Evaluation so far.
     */
    private static function check_next_attempt(
        \mod_quiz\quiz_settings $quizobj,
        int $userid,
        int $now,
        array $real,
        \stdClass $result
    ): void {
        $numprev = count($real);
        $last = end($real);
        $limit = \quizaccess_numattempts::make($quizobj, $now, false);
        $dates = \quizaccess_openclosedate::make($quizobj, $now, false);
        $delay = self::delay_rule($quizobj, $now);
        if ($limit && $limit->is_finished($numprev, $last)) {
            self::deny($result, 'quiz_exhausted', false);
            return;
        }
        if ($dates->is_finished($numprev, $last) || ($delay && $delay->is_finished($numprev, $last))) {
            self::deny($result, 'quiz_closed', false);
            return;
        }

        if (!self::can_verify_access($quizobj, $userid, $now)) {
            $result->undatedblock = true;
            self::deny($result, 'quiz_unavailable', true);
            return;
        }
        if ($dates->prevent_access() !== false || ($delay && $delay->prevent_new_attempt($numprev, $last) !== false)) {
            self::deny($result, 'quiz_unavailable', true);
            return;
        }

        $result->allowed = true;
        $result->reason = '';
        $result->temporary = false;
        $result->baseat = max(
            $result->baseat,
            (int)$quizobj->get_quiz()->timeopen,
            $delay ? $delay->next_start($numprev, $last) : 0
        );
    }

    /**
     * Do not substitute the worker's network, browser, password or session for the recipient's.
     * @param \mod_quiz\quiz_settings $quizobj Effective settings for the recipient.
     * @param int $userid Recipient ID.
     * @param int $now Evaluation time.
     * @return bool Whether all active access rules can be checked without a learner session.
     */
    private static function can_verify_access(\mod_quiz\quiz_settings $quizobj, int $userid, int $now): bool {
        $context = $quizobj->get_context();
        $cm = $quizobj->get_cm();
        if (
            !$cm->uservisible || !$cm->available
            || !has_capability('mod/quiz:view', $context, $userid)
            || !has_capability('mod/quiz:attempt', $context, $userid)
            || has_capability('mod/quiz:preview', $context, $userid)
        ) {
            return false;
        }
        $ignorelimits = has_capability('mod/quiz:ignoretimelimits', $context, $userid, false);
        $manager = new \mod_quiz\access_manager($quizobj, $now, $ignorelimits);
        $supported = ['quizaccess_numattempts', 'quizaccess_openclosedate', 'quizaccess_delaybetweenattempts',
            'quizaccess_timelimit', 'quizaccess_securewindow', 'quizaccess_offlineattempts'];
        return !array_diff($manager->get_active_rule_names(), $supported);
    }

    /**
     * Whether an attempt that the grading method uses still has no grade.
     *
     * @param \stdClass $quiz Quiz.
     * @param array $attempts Real finished, abandoned or submitted attempts, in order.
     * @return bool
     */
    private static function grade_can_change(\stdClass $quiz, array $attempts): bool {
        if (!$attempts) {
            return false;
        }
        if ($quiz->grademethod == QUIZ_ATTEMPTFIRST) {
            $attempts = [reset($attempts)];
        } else if ($quiz->grademethod == QUIZ_ATTEMPTLAST) {
            $attempts = [end($attempts)];
        }
        foreach ($attempts as $attempt) {
            if (
                $attempt->state === self::STATE_SUBMITTED
                || ($attempt->state === self::STATE_FINISHED && $attempt->sumgrades === null)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The quiz grade item, if it has a pass grade that can be failed.
     *
     * @param \stdClass $quiz Quiz with id and course.
     * @return \grade_item|null
     */
    private static function pass_grade_item(\stdClass $quiz): ?\grade_item {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch(['courseid' => $quiz->course, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
            'iteminstance' => $quiz->id, 'itemnumber' => 0]);
        if (
            !$item
            || !in_array((int)$item->gradetype, [GRADE_TYPE_VALUE, GRADE_TYPE_SCALE], true)
            || $item->gradepass === null
            || (float)$item->gradepass <= (float)$item->grademin
            || (float)$item->gradepass > (float)$item->grademax
        ) {
            return null;
        }
        return $item;
    }

    /**
     * The native delay rule, exposing its own next start time.
     *
     * @param \mod_quiz\quiz_settings $quizobj Effective quiz settings.
     * @param int $now Evaluation time.
     * @return \quizaccess_delaybetweenattempts|null Null when the quiz has no delay.
     */
    private static function delay_rule(\mod_quiz\quiz_settings $quizobj, int $now): ?\quizaccess_delaybetweenattempts {
        if (!\quizaccess_delaybetweenattempts::make($quizobj, $now, false)) {
            return null;
        }
        return new class ($quizobj, $now) extends \quizaccess_delaybetweenattempts {
            /**
             * Time the next attempt may start.
             *
             * @param int $numprev Previous attempts.
             * @param \stdClass|false $last Last attempt.
             * @return int
             */
            public function next_start(int $numprev, $last): int {
                return (int)$this->compute_next_start_time($numprev, $last);
            }
        };
    }

    /**
     * Gradebook hidden flag (0, 1 or hidden-until timestamp) at a given time.
     *
     * @param mixed $hidden Flag.
     * @param int $now Evaluation time.
     * @return bool
     */
    private static function is_hidden($hidden, int $now): bool {
        return $hidden == 1 || ($hidden > 1 && $hidden > $now);
    }

    /**
     * Mark the result as not allowed.
     *
     * @param \stdClass $result Result.
     * @param string $reason Reason.
     * @param bool $temporary Whether the cycle stays open.
     */
    private static function deny(\stdClass $result, string $reason, bool $temporary): void {
        $result->allowed = false;
        $result->reason = $reason;
        $result->temporary = $temporary;
    }
}
