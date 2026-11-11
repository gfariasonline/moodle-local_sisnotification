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
 * Event: a notification rule was updated.
 *
 * @package    local_sis_notification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sis_notification\event;

/**
 * A notification rule was updated. Only ids are recorded, never the subject or the body of the message.
 */
class rule_updated extends \core\event\base {
    /**
     * Event for a rule.
     *
     * @param \stdClass $rule Rule record.
     * @param bool $cyclerestarted Whether the change restarted the cycle of the rule.
     * @return self
     */
    public static function create_from_rule(\stdClass $rule, bool $cyclerestarted = false): self {
        return self::create([
            'objectid' => $rule->id,
            'courseid' => $rule->courseid,
            'context' => \context_course::instance($rule->courseid),
            'other' => ['cyclerestarted' => $cyclerestarted],
        ]);
    }

    /**
     * Initialise the event.
     */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'local_sis_notification_rule';
    }

    /**
     * Event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('eventruleupdated', 'local_sis_notification');
    }

    /**
     * Event description.
     *
     * @return string
     */
    public function get_description(): string {
        return "The user with id '$this->userid' updated the notification rule with id '$this->objectid' in the course with id "
            . "'$this->courseid'.";
    }

    /**
     * Page where the rules of the course are managed.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/local/sis_notification/index.php', ['courseid' => $this->courseid]);
    }

    /**
     * Restore mapping of the object id.
     *
     * @return array
     */
    public static function get_objectid_mapping(): array {
        return ['db' => 'local_sis_notification_rule', 'restore' => 'local_sis_notification_rule'];
    }

    /**
     * There is no other value to map.
     *
     * @return bool
     */
    public static function get_other_mapping(): bool {
        return false;
    }
}
