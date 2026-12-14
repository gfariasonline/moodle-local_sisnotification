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
 * Reconcile course, enrolment and user lifecycle changes.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sisnotification;

/**
 * Lifecycle callbacks never send notifications.
 */
final class observer {
    /** @var int Seconds to wait for a rule lock before the cleanup is left to an ad hoc task or fails. */
    public static int $locktimeout = 30;

    /**
     * Withdraw invitations on a recorded course visit. Busy rules still recheck before delivery.
     * @param \core\event\course_viewed $event Course visit.
     */
    public static function course_viewed(\core\event\course_viewed $event): void {
        global $DB;
        $visits = $DB->get_records_sql(
            'SELECT s.id, s.ruleid, s.cycle, la.timeaccess FROM {local_sisnotification_rule} r
               JOIN {local_sisnotification_state} s ON s.ruleid = r.id AND s.ruleversion = r.revision
               JOIN {user_lastaccess} la ON la.userid = s.userid AND la.courseid = r.courseid
              WHERE r.courseid = ? AND r.conditiontype = ? AND s.userid = ? AND s.status = ? AND la.timeaccess > 0',
            [$event->courseid, local\rule_service::CONDITION_NEVER_ACCESSED, $event->userid, 'active']
        );
        foreach ($visits as $visit) {
            $lock = local\dispatch_service::lock($visit->ruleid, 0);
            if (!$lock) {
                continue;
            }
            try {
                $DB->execute(
                    'UPDATE {local_sisnotification_state} SET status = ?, lastaccess = ?, timemodified = ?
                      WHERE id = ? AND cycle = ? AND status = ?',
                    ['complete', $visit->timeaccess, $event->timecreated, $visit->id, $visit->cycle, 'active']
                );
                $DB->execute(
                    'UPDATE {local_sisnotification_send} SET status = ?, reason = ?, timemodified = ?
                      WHERE ruleid = ? AND userid = ? AND cycle = ? AND status = ?',
                    ['suppressed', 'new_access', $event->timecreated, $visit->ruleid, $event->userid, $visit->cycle, 'pending']
                );
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Pause rules and erase student cycles after a course reset.
     *
     * A rule that stays locked does not stop the reset: its cleanup is left to an ad hoc task.
     *
     * @param \core\event\course_reset_ended $event Reset event.
     */
    public static function course_reset(\core\event\course_reset_ended $event): void {
        foreach (self::rule_ids('courseid', (int)$event->courseid) as $ruleid) {
            self::run_rule_or_defer('course_reset', $ruleid, 0, (int)$event->timecreated);
        }
    }

    /**
     * Pause a rule and erase its student cycles, as after a course reset.
     *
     * Safe to repeat. Does nothing when the rule no longer exists, or when it was changed after the reset, so a
     * postponed reset never undoes a rule that a teacher enabled or edited in the meantime.
     *
     * @param int $ruleid Rule ID.
     * @param int $resetat Time of the reset; zero resets the rule whatever its last change.
     */
    public static function reset_rule(int $ruleid, int $resetat = 0): void {
        global $DB;
        $lock = self::rule_lock($ruleid);
        try {
            $rule = $DB->get_record('local_sisnotification_rule', ['id' => $ruleid], 'id, timemodified');
            if (!$rule || ($resetat > 0 && (int)$rule->timemodified > $resetat)) {
                return;
            }
            $now = \core\di::get(\core\clock::class)->time();
            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->delete_records('local_sisnotification_send', ['ruleid' => $ruleid]);
                $DB->delete_records('local_sisnotification_state', ['ruleid' => $ruleid]);
                // The revision is increased in SQL so a change made while this event was waiting is not overwritten.
                $DB->execute(
                    'UPDATE {local_sisnotification_rule}
                        SET enabled = 0, activatedat = 0, scanuserid = 0, revision = revision + 1, timemodified = :now
                      WHERE id = :id',
                    ['now' => $now, 'id' => $ruleid]
                );
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Remove plugin records when their course no longer exists.
     *
     * A rule that stays locked does not stop the deletion of the course: its cleanup is left to an ad hoc task.
     *
     * @param \core\event\course_deleted $event Course event.
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        foreach (self::rule_ids('courseid', (int)$event->objectid) as $ruleid) {
            self::run_rule_or_defer('rule_deleted', $ruleid);
        }
    }

    /**
     * Delete a rule with its student data under the shared lock.
     *
     * Throws rulelocked when the rule stays busy. Does nothing when the rule is already gone.
     *
     * @param int $ruleid Rule ID.
     */
    public static function delete_rule(int $ruleid): void {
        global $DB;
        $lock = self::rule_lock($ruleid);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->delete_records('local_sisnotification_send', ['ruleid' => $ruleid]);
                $DB->delete_records('local_sisnotification_state', ['ruleid' => $ruleid]);
                $DB->delete_records('local_sisnotification_rule', ['id' => $ruleid]);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Disable rules whose target activity was deleted.
     *
     * A rule that stays locked does not stop the deletion of the activity: its cleanup is left to an ad hoc task.
     *
     * @param \core\event\course_module_deleted $event Activity event.
     */
    public static function activity_deleted(\core\event\course_module_deleted $event): void {
        foreach (self::rule_ids('cmid', (int)$event->objectid) as $ruleid) {
            self::run_rule_or_defer('activity_deleted', $ruleid, (int)$event->objectid);
        }
    }

    /**
     * Disable a rule whose target activity was deleted and suppress its pending deliveries.
     *
     * Safe to repeat. Does nothing when the rule no longer exists or no longer targets that activity.
     *
     * @param int $ruleid Rule ID.
     * @param int $cmid Course module ID of the deleted activity.
     */
    public static function disable_rule_for_deleted_activity(int $ruleid, int $cmid): void {
        global $DB;
        $lock = self::rule_lock($ruleid);
        try {
            if (!$DB->record_exists('local_sisnotification_rule', ['id' => $ruleid, 'cmid' => $cmid])) {
                return;
            }
            $now = \core\di::get(\core\clock::class)->time();
            $transaction = $DB->start_delegated_transaction();
            try {
                // The target is gone, so the cycle restarts like it does for any other change of the target.
                $DB->execute(
                    'UPDATE {local_sisnotification_rule}
                        SET enabled = 0, activatedat = 0, scanuserid = 0, revision = revision + 1, timemodified = :now
                      WHERE id = :id',
                    ['now' => $now, 'id' => $ruleid]
                );
                $DB->execute(
                    'UPDATE {local_sisnotification_send}
                        SET status = :newstatus, reason = :reason, timemodified = :now
                      WHERE ruleid = :ruleid AND status = :pending',
                    [
                        'newstatus' => 'suppressed', 'reason' => 'activity_deleted', 'now' => $now,
                        'ruleid' => $ruleid, 'pending' => 'pending',
                    ]
                );
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * A complete unenrolment ends the cycle; overlapping enrolments preserve it.
     * @param \core\event\user_enrolment_deleted $event Enrolment event.
     */
    public static function enrolment_deleted(\core\event\user_enrolment_deleted $event): void {
        self::run_or_defer('enrolment', (int)$event->relateduserid, (int)$event->courseid);
    }

    /**
     * Remove recipient state and anonymise authorship for a deleted account.
     * @param \core\event\user_deleted $event User event.
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        self::run_or_defer('user', (int)$event->objectid, 0);
    }

    /**
     * End the cycles of a user that is no longer enrolled in a course.
     *
     * Safe to repeat. Each rule is changed under its own lock, the one the scanner holds while it observes the rule.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     */
    public static function cleanup_enrolment(int $userid, int $courseid): void {
        global $DB;
        $now = \core\di::get(\core\clock::class)->time();
        if (
            $DB->record_exists_sql(
                'SELECT ue.id FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
                WHERE ue.userid = :userid AND e.courseid = :courseid
                AND ue.timestart <= :nowstart AND (ue.timeend = 0 OR ue.timeend > :nowend)',
                ['userid' => $userid, 'courseid' => $courseid, 'nowstart' => $now, 'nowend' => $now]
            )
        ) {
            return;
        }
        foreach ($DB->get_records('local_sisnotification_rule', ['courseid' => $courseid]) as $rule) {
            $lock = self::rule_lock($rule->id);
            try {
                $DB->set_field('local_sisnotification_state', 'status', 'ended', ['ruleid' => $rule->id, 'userid' => $userid]);
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Remove the recipient state of a deleted account and anonymise the rules it authored.
     *
     * Safe to repeat. Each rule is changed under its own lock, the one the scanner holds while it observes the rule.
     *
     * @param int $userid User ID.
     */
    public static function cleanup_user(int $userid): void {
        global $DB;
        $ruleids = array_unique(array_merge(
            $DB->get_fieldset_select('local_sisnotification_state', 'ruleid', 'userid = :userid', ['userid' => $userid]),
            $DB->get_fieldset_select('local_sisnotification_send', 'ruleid', 'userid = :userid', ['userid' => $userid]),
            $DB->get_fieldset_select('local_sisnotification_rule', 'id', 'createdby = :userid', ['userid' => $userid])
        ));
        foreach ($ruleids as $ruleid) {
            $lock = self::rule_lock((int)$ruleid);
            try {
                $transaction = $DB->start_delegated_transaction();
                try {
                    $DB->delete_records('local_sisnotification_send', ['ruleid' => $ruleid, 'userid' => $userid]);
                    $DB->delete_records('local_sisnotification_state', ['ruleid' => $ruleid, 'userid' => $userid]);
                    $DB->set_field('local_sisnotification_rule', 'createdby', 0, ['id' => $ruleid, 'createdby' => $userid]);
                    $transaction->allow_commit();
                } catch (\Throwable $e) {
                    $transaction->rollback($e);
                }
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Run a cleanup now, or leave it to an ad hoc task when a rule stays locked.
     *
     * Throwing from these events would abort the unenrolment or the deletion of the account, so a busy rule only
     * postpones the cleanup. The ad hoc task is retried by the task manager until it succeeds.
     *
     * @param string $kind Either enrolment or user.
     * @param int $userid User ID.
     * @param int $courseid Course ID, for enrolments.
     */
    private static function run_or_defer(string $kind, int $userid, int $courseid): void {
        try {
            if ($kind === 'user') {
                self::cleanup_user($userid);
            } else {
                self::cleanup_enrolment($userid, $courseid);
            }
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'rulelocked') {
                throw $e;
            }
            $task = new \local_sisnotification\task\lifecycle_cleanup();
            $task->set_custom_data(['kind' => $kind, 'userid' => $userid, 'courseid' => $courseid]);
            \core\task\manager::queue_adhoc_task($task, true);
        }
    }

    /**
     * Ids of the rules of a course or of an activity.
     *
     * @param string $field Either courseid or cmid.
     * @param int $value Course ID or course module ID.
     * @return int[] Rule IDs.
     */
    private static function rule_ids(string $field, int $value): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('local_sisnotification_rule', 'id', "$field = :value", [
            'value' => $value,
        ]));
    }

    /**
     * Change one rule now, or leave it to an ad hoc task when the rule stays locked.
     *
     * Other rules of the same event are not affected: each one is deferred on its own.
     *
     * @param string $kind One of course_reset, rule_deleted or activity_deleted.
     * @param int $ruleid Rule ID.
     * @param int $cmid Course module ID, for activity_deleted.
     * @param int $resetat Time of the reset, for course_reset.
     */
    private static function run_rule_or_defer(string $kind, int $ruleid, int $cmid = 0, int $resetat = 0): void {
        try {
            if ($kind === 'course_reset') {
                self::reset_rule($ruleid, $resetat);
            } else if ($kind === 'rule_deleted') {
                self::delete_rule($ruleid);
            } else {
                self::disable_rule_for_deleted_activity($ruleid, $cmid);
            }
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'rulelocked') {
                throw $e;
            }
            $data = ['kind' => $kind, 'ruleid' => $ruleid];
            if ($kind === 'activity_deleted') {
                $data['cmid'] = $cmid;
            } else if ($kind === 'course_reset') {
                $data['resetat'] = $resetat;
            }
            $task = new \local_sisnotification\task\lifecycle_cleanup();
            $task->set_custom_data($data);
            \core\task\manager::queue_adhoc_task($task, true);
        }
    }

    /**
     * Wait for any in-flight rule operation before lifecycle cleanup.
     * @param int $ruleid Rule ID.
     * @return \core\lock\lock
     */
    private static function rule_lock(int $ruleid): \core\lock\lock {
        $lock = \local_sisnotification\local\dispatch_service::lock($ruleid, self::$locktimeout);
        if (!$lock) {
            throw new \moodle_exception('rulelocked', 'local_sisnotification');
        }
        return $lock;
    }
}
