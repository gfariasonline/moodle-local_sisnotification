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
 * Track enrolment continuity and reminder episodes.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sisnotification\local;

/**
 * Persistent enrolment and condition episodes, independent of message delivery.
 */
final class cycle_manager {
    /**
     * Observe a recipient and reserve at most one current notification.
     * @param \stdClass $rule Rule.
     * @param \stdClass $course Course.
     * @param int $userid Recipient ID.
     * @param int $now Evaluation time.
     * @param \stdClass|null $facts Access data for this page of candidates.
     */
    public static function observe(
        \stdClass $rule,
        \stdClass $course,
        int $userid,
        int $now,
        ?\stdClass $facts = null
    ): void {
        global $DB;
        $eligibility = recipient_selector::get_eligibility($course->id, $userid, $now);
        $state = $DB->get_record('local_sisnotification_state', ['ruleid' => $rule->id, 'userid' => $userid]);
        if (!$eligibility->eligible) {
            if ($state && !$eligibility->temporary) {
                $DB->set_field('local_sisnotification_state', 'status', 'ended', ['id' => $state->id]);
            }
            return;
        }
        $gap = $state && recipient_selector::has_gap($state, $eligibility);
        $restart = $state && ($state->ruleversion != $rule->revision || $state->status === 'ended' || $gap);
        if ($state && !$restart && self::uses_recipient_condition($rule) && $state->status === 'complete') {
            if ($state->enroluntil != $eligibility->until) {
                $DB->set_field('local_sisnotification_state', 'enroluntil', $eligibility->until, ['id' => $state->id]);
            }
            return;
        }
        $state = self::prepare_state((object)['rule' => $rule, 'course' => $course, 'userid' => $userid,
            'eligibility' => $eligibility, 'state' => $state, 'restart' => $restart, 'now' => $now]);
        $condition = condition_evaluator::evaluate($rule, $state, $course, $now, $facts);
        if (self::uses_recipient_condition($rule)) {
            self::reconcile($rule, $state, $condition, $now);
            if (!$condition->allowed || $state->nextdue > $now || $state->sentcount >= $rule->maxsends) {
                return;
            }
            self::reserve($rule, $state, $now);
            return;
        }
        if (!self::advance($rule, $state, $condition, $now)) {
            return;
        }
        self::reserve($rule, $state, $now);
    }

    /**
     * Conditions whose deadlines and outstanding reservations are reconciled at delivery too.
     * @param \stdClass $rule Notification rule.
     * @return bool
     */
    public static function uses_recipient_condition(\stdClass $rule): bool {
        return in_array($rule->conditiontype, [
            rule_service::CONDITION_NEVER_ACCESSED, rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING,
        ], true);
    }

    /**
     * Update an invitation or quiz deadline without starting a new message allowance.
     * Caller holds the rule lock. Only a pending reservation may be withdrawn.
     * @param \stdClass $rule Notification rule.
     * @param \stdClass $state Current cycle.
     * @param \stdClass $condition Fresh evaluation.
     * @param int $now Evaluation time.
     */
    public static function reconcile(\stdClass $rule, \stdClass $state, \stdClass $condition, int $now): void {
        global $DB;
        $previousdue = $state->nextdue;
        if ($condition->allowed) {
            $initialdue = $condition->baseat + $rule->days * DAYSECS;
            $newfailure = isset($condition->finishedat) && $condition->finishedat > $state->observedat;
            if (!$state->sentcount || $newfailure || $state->status === 'quiz_blocked') {
                $state->nextdue = $initialdue;
            } else if ($condition->baseat > $state->baseat) {
                $state->nextdue = max($initialdue, $state->nextdue);
            }
            $state->status = 'active';
            $state->baseat = $condition->baseat;
            $state->observedat = $condition->finishedat ?? ($state->observedat ?: $now);
        } else if ($rule->conditiontype === rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING) {
            $stopped = in_array($condition->reason, ['quiz_exhausted', 'quiz_closed', 'quiz_passed'], true);
            if ($stopped || !empty($condition->undatedblock)) {
                $state->status = 'quiz_blocked';
                $state->nextdue = 0;
            }
        } else if (!$condition->temporary) {
            $state->status = 'complete';
        }
        $state->lastaccess = $condition->lastaccess;
        $state->timemodified = $now;
        $DB->update_record('local_sisnotification_state', $state);
        if ($previousdue && $previousdue <= $now && (!$condition->allowed || $state->nextdue > $now)) {
            $DB->execute(
                'UPDATE {local_sisnotification_send} SET status = ?, reason = ?, timemodified = ?
                  WHERE ruleid = ? AND userid = ? AND cycle = ? AND seq = ? AND status = ?',
                ['suppressed', $condition->reason ?: 'deadline_changed', $now, $rule->id, $state->userid,
                    $state->cycle, $state->sentcount + 1, 'pending']
            );
        }
    }
    /**
     * Initialise a cycle or extend the known continuity window.
     * @param \stdClass $input Evaluation context.
     * @return \stdClass
     */
    private static function prepare_state(\stdClass $input): \stdClass {
        global $DB;
        $rule = $input->rule;
        $course = $input->course;
        $userid = $input->userid;
        $eligibility = $input->eligibility;
        $state = $input->state;
        $restart = $input->restart;
        $now = $input->now;
        if (!$state || $restart) {
            $previous = $state;
            $state = (object)[
                'ruleid' => $rule->id, 'userid' => $userid, 'cycle' => $previous ? $previous->cycle + 1 : 1,
                'enroluntil' => $eligibility->until, 'enrolat' => $eligibility->baseline,
                'baseat' => max($eligibility->baseline, $rule->activatedat, $course->startdate),
                'observedat' => 0, 'lastaccess' => 0, 'sentcount' => 0, 'nextdue' => 0,
                'ruleversion' => $rule->revision, 'status' => 'active', 'timecreated' => $now, 'timemodified' => $now,
            ];
            if ($previous) {
                $state->id = $previous->id;
                $DB->update_record('local_sisnotification_state', $state);
            } else {
                $state->id = $DB->insert_record('local_sisnotification_state', $state);
            }
        }
        $state->enroluntil = $eligibility->until;
        return $state;
    }

    /**
     * Apply access/completion changes and decide whether the cycle is due.
     * @param \stdClass $rule Rule.
     * @param \stdClass $state Cycle, updated in place.
     * @param \stdClass $condition Evaluation.
     * @param int $now Timestamp.
     * @return bool
     */
    private static function advance(\stdClass $rule, \stdClass $state, \stdClass $condition, int $now): bool {
        global $DB;
        self::observe_access($rule, $state, $condition);
        $state->baseat = $condition->baseat;
        $state->lastaccess = $condition->lastaccess;
        $state->timemodified = $now;
        if (!$condition->allowed) {
            if (!$condition->temporary) {
                $state->status = 'complete';
            }
            $DB->update_record('local_sisnotification_state', $state);
            return false;
        }
        if (!$state->observedat) {
            $state->observedat = $now;
        }
        if (!$state->nextdue || !$state->sentcount) {
            $state->nextdue = $state->baseat + $rule->days * DAYSECS;
        }
        $DB->update_record('local_sisnotification_state', $state);
        if ($state->status !== 'active' || $state->nextdue > $now || $state->sentcount >= $rule->maxsends) {
            return false;
        }
        return true;
    }

    /**
     * Reserve one sequence or reopen a temporarily suppressed reservation.
     * @param \stdClass $rule Rule.
     * @param \stdClass $state Cycle.
     * @param int $now Timestamp.
     */
    private static function reserve(\stdClass $rule, \stdClass $state, int $now): void {
        global $DB;
        $key = ['ruleid' => $rule->id, 'userid' => $state->userid, 'cycle' => $state->cycle, 'seq' => $state->sentcount + 1];
        $existing = $DB->get_record('local_sisnotification_send', $key);
        if ($existing) {
            if (
                $existing->status === 'suppressed' && (self::uses_recipient_condition($rule) || in_array(
                    $existing->reason,
                    ['rule_paused', 'user_inactive', 'enrolment_inactive', 'course_unavailable', 'activity_unavailable',
                    'no_receive_capability',
                    'completion_pending', 'completion_disabled'],
                    true
                ))
            ) {
                $DB->update_record('local_sisnotification_send', (object)['id' => $existing->id, 'status' => 'pending',
                    'reason' => '', 'dueat' => $now, 'timemodified' => $now]);
            }
            return;
        }
        $DB->insert_record('local_sisnotification_send', (object)($key + [
            'ruleversion' => $rule->revision, 'dueat' => $now, 'status' => 'pending',
            'leaseuntil' => 0, 'attempts' => 0, 'reason' => '', 'messageid' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]));
    }

    /**
     * A recorded return starts a fresh absence episode.
     * @param \stdClass $rule Rule.
     * @param \stdClass $state Cycle.
     * @param \stdClass $condition Evaluation.
     */
    private static function observe_access(\stdClass $rule, \stdClass $state, \stdClass $condition): void {
        global $DB;
        if ($rule->conditiontype === 'inactivity' && $condition->lastaccess > $state->lastaccess) {
            if (
                $state->sentcount || $DB->record_exists(
                    'local_sisnotification_send',
                    ['ruleid' => $rule->id, 'userid' => $state->userid, 'cycle' => $state->cycle]
                )
            ) {
                $state->cycle++;
                $state->sentcount = 0;
                $state->nextdue = 0;
            }
            $state->status = 'active';
        }
    }
}
