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
 * Restore course rules inactive and remap activity targets.
 *
 * @package    local_sis_notification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restored rules cannot send until explicitly activated.
 */
class restore_local_sis_notification_plugin extends restore_local_plugin {
    /**
     * Define course configuration paths.
     * @return array
     */
    protected function define_course_plugin_structure(): array {
        return [new restore_path_element(
            'sis_notification_rule',
            $this->get_pathfor('/rules/rule')
        )];
    }

    /**
     * Import one configuration, never its user data or active state.
     *
     * A backup file is not trusted: the record is built field by field, the message is cleaned like a submitted one
     * and the other values are brought back into the ranges the rule editor accepts. The rule is fully validated when
     * it is enabled, after the activity has been mapped.
     *
     * @param array $data Backed up fields.
     */
    public function process_sis_notification_rule(array $data): void {
        global $DB, $USER;
        $data = (object)$data;
        $oldid = $data->id;
        $now = \core\di::get(\core\clock::class)->time();
        $clean = \local_sis_notification\local\rule_validator::normalise($data, null);
        $service = \local_sis_notification\local\rule_service::class;
        $repeatdays = $this->clamp($clean->repeatdays, 0, $service::DAYS_MAX, 0);
        $record = (object)[
            'courseid' => $this->task->get_courseid(),
            'name' => $this->clean_text($clean->name),
            'conditiontype' => $this->clean_condition($clean->conditiontype),
            'days' => $this->clamp($clean->days, $service::DAYS_MIN, $service::DAYS_MAX, 7),
            'cmid' => 0,
            'subject' => $this->clean_text($clean->subject, true),
            'body' => $clean->body,
            'bodyformat' => FORMAT_HTML,
            'repeatdays' => $repeatdays,
            'maxsends' => $repeatdays ? $this->clamp($clean->maxsends, 1, $service::MAXSENDS_MAX, 1) : 1,
            'enabled' => 0,
            'activatedat' => 0,
            'revision' => 1,
            'createdby' => (int)$USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
            'scanuserid' => 0,
        ];
        if ($record->conditiontype === $service::CONDITION_ACTIVITY_INCOMPLETE) {
            // Still the id in the backup: it is mapped once the whole course has been restored.
            $record->cmid = $this->clamp($clean->cmid, 0, 2147483647, 0);
        }
        $id = $DB->insert_record('local_sis_notification_rule', $record);
        $this->set_mapping('local_sis_notification_rule', $oldid, $id);
    }

    /**
     * Single line plain text, at most as long as the rule editor accepts.
     *
     * @param mixed $value
     * @param bool $singleline Whether control characters are removed.
     * @return string
     */
    private function clean_text($value, bool $singleline = false): string {
        $text = clean_param((string)$value, PARAM_TEXT);
        if ($singleline) {
            $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        }
        return \core_text::substr(trim($text), 0, \local_sis_notification\local\rule_service::TEXT_MAXLENGTH);
    }

    /**
     * A known condition type; a rule with an unknown one stays paused and inactivity is only a safe default.
     *
     * @param mixed $value
     * @return string
     */
    private function clean_condition($value): string {
        $types = \local_sis_notification\local\rule_service::get_condition_types();
        return in_array($value, $types, true) ? $value : \local_sis_notification\local\rule_service::CONDITION_INACTIVITY;
    }

    /**
     * Whole number inside a range.
     *
     * @param mixed $value
     * @param int $min Smallest accepted value.
     * @param int $max Largest accepted value.
     * @param int $default Value used when the input is not a whole number.
     * @return int
     */
    private function clamp($value, int $min, int $max, int $default): int {
        if (is_int($value) || (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value))) {
            return min($max, max($min, (int)$value));
        }
        return $default;
    }

    /**
     * Activity mappings exist only after the complete course has been restored.
     */
    protected function after_restore_course(): void {
        global $DB;
        // Iterate imported mappings so existing rules in a destination course are untouched.
        $mappings = $DB->get_records('backup_ids_temp', ['backupid' => $this->get_restoreid(),
            'itemname' => 'local_sis_notification_rule']);
        foreach ($mappings as $mapping) {
            $rule = $DB->get_record('local_sis_notification_rule', ['id' => $mapping->newitemid]);
            if ($rule && $rule->cmid) {
                $DB->set_field(
                    'local_sis_notification_rule',
                    'cmid',
                    (int)$this->get_mappingid('course_module', $rule->cmid, 0),
                    ['id' => $rule->id]
                );
            }
        }
    }
}
