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
 * Evaluate course notification conditions without changing completion.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sisnotification\local;

/**
 * Pure timing decisions combined with Moodle completion and availability APIs.
 */
final class condition_evaluator {
    /**
     * Fetch access and completion once per page, never across scans or deliveries.
     * @param \stdClass $rule Rule being assessed.
     * @param int $courseid Course ID.
     * @param array $userids Candidate IDs.
     * @return array Facts indexed by user ID.
     */
    public static function invitation_facts(\stdClass $rule, int $courseid, array $userids): array {
        global $DB;
        if (!$userids || $rule->conditiontype !== rule_service::CONDITION_NEVER_ACCESSED) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids);
        return $DB->get_records_sql(
            "SELECT u.id, la.timeaccess, cc.timecompleted
               FROM {user} u
          LEFT JOIN {user_lastaccess} la ON la.userid = u.id AND la.courseid = ?
          LEFT JOIN {course_completions} cc ON cc.userid = u.id AND cc.course = ?
              WHERE u.id $insql",
            array_merge([$courseid, $courseid], $params)
        );
    }

    /**
     * Evaluate a condition for the current cycle.
     * @param \stdClass $rule Rule.
     * @param \stdClass $state Stored cycle.
     * @param \stdClass $course Course.
     * @param int $now Evaluation time.
     * @param \stdClass|null $facts Optional access data from the current page.
     * @return \stdClass Result with allowed, reason, temporary, baseat and lastaccess.
     */
    public static function evaluate(
        \stdClass $rule,
        \stdClass $state,
        \stdClass $course,
        int $now,
        ?\stdClass $facts = null
    ): \stdClass {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $result = (object)['allowed' => true, 'reason' => '', 'temporary' => false,
            'baseat' => $state->baseat, 'lastaccess' => $state->lastaccess];
        if (!$course->visible || $course->startdate > $now || ($course->enddate && $course->enddate <= $now)) {
            $result->allowed = false;
            $result->reason = 'course_unavailable';
            $result->temporary = !$course->enddate || $course->enddate > $now;
            return $result;
        }
        switch ($rule->conditiontype) {
            case rule_service::CONDITION_NEVER_ACCESSED:
                $facts ??= self::invitation_facts($rule, $course->id, [$state->userid])[$state->userid] ?? null;
                $result->baseat = max($state->enrolat, $rule->activatedat, $course->startdate);
                $result->lastaccess = max($state->lastaccess, (int)($facts->timeaccess ?? 0));
                if (!$facts || $result->lastaccess || $facts->timecompleted) {
                    $result->allowed = false;
                    $result->reason = !$facts ? 'user_deleted' : ($result->lastaccess ? 'new_access' : 'completed');
                }
                break;
            case rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING:
                quiz_eligibility::evaluate($rule, $state, $course, $now, $result);
                if ($result->allowed) {
                    $result->baseat = max($state->baseat, $result->baseat, $state->status === 'quiz_blocked' ? $now : 0);
                }
                break;
            case 'inactivity':
                $access = (int)$DB->get_field(
                    'user_lastaccess',
                    'timeaccess',
                    ['userid' => $state->userid, 'courseid' => $course->id]
                );
                $result->lastaccess = $access;
                $result->baseat = max($state->enrolat, $rule->activatedat, $course->startdate, $access);
                break;
            case 'course_incomplete':
                self::evaluate_course($state, $course, $result);
                break;
            case 'activity_incomplete':
                self::evaluate_activity($rule, $state, $course, $now, $result);
                break;
            default:
                $result->allowed = false;
                $result->reason = 'invalid_condition';
        }
        return $result;
    }

    /**
     * Evaluate course completion without running or modifying aggregation.
     * @param \stdClass $state Cycle.
     * @param \stdClass $course Course.
     * @param \stdClass $result Evaluation result.
     */
    private static function evaluate_course(\stdClass $state, \stdClass $course, \stdClass $result): void {
        global $DB;
        $completion = new \completion_info($course);
        if (!$completion->is_enabled() || !$completion->get_criteria()) {
            // Completion can be enabled again, so the cycle must not end.
            $result->allowed = false;
            $result->reason = 'completion_disabled';
            $result->temporary = true;
        } else if (
            $DB->get_field(
                'course_completions',
                'reaggregate',
                ['course' => $course->id, 'userid' => $state->userid]
            )
        ) {
            $result->allowed = false;
            $result->reason = 'completion_pending';
            $result->temporary = true;
        } else if ($completion->is_course_complete($state->userid)) {
            $result->allowed = false;
            $result->reason = 'completed';
        }
    }

    /**
     * Evaluate target visibility and completion for the recipient.
     * @param \stdClass $rule Rule.
     * @param \stdClass $state Cycle.
     * @param \stdClass $course Course.
     * @param int $now Timestamp.
     * @param \stdClass $result Evaluation result.
     */
    private static function evaluate_activity(
        \stdClass $rule,
        \stdClass $state,
        \stdClass $course,
        int $now,
        \stdClass $result
    ): void {
        $completion = new \completion_info($course);
        $modinfo = get_fast_modinfo($course, $state->userid);
        if (!isset($modinfo->cms[$rule->cmid])) {
            $result->allowed = false;
            $result->reason = 'activity_deleted';
            return;
        }
        $cm = $modinfo->get_cm($rule->cmid);
        if (!$completion->is_enabled($cm)) {
            $result->allowed = false;
            $result->reason = 'completion_disabled';
            $result->temporary = true;
        } else if (!$cm->uservisible) {
            $result->allowed = false;
            $result->reason = 'activity_unavailable';
            $result->temporary = true;
        } else {
            $data = $completion->get_data($cm, false, $state->userid);
            if ($data->completionstate != COMPLETION_INCOMPLETE) {
                $result->allowed = false;
                $result->reason = 'completed';
            }
            if (!$state->observedat) {
                $result->baseat = max($result->baseat, $now);
            }
        }
    }
}
