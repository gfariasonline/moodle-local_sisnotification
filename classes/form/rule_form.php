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
 * Form to create and edit a notification rule.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_sisnotification\form;

use local_sisnotification\local\course_access;
use local_sisnotification\local\rule_service;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Rule form. The custom data has the course and, when editing, the stored rule.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rule_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $course = $this->_customdata['course'];
        $rule = $this->_customdata['rule'] ?? null;
        $context = \context_course::instance($course->id);
        $locked = $rule && $rule->enabled;

        $mform->addElement('hidden', 'courseid', $course->id);
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'id', $rule->id ?? 0);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('header', 'generalhdr', get_string('general', 'local_sisnotification'));
        $mform->addElement('text', 'name', get_string('name', 'local_sisnotification'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $mform->addElement('header', 'conditionhdr', get_string('condition', 'local_sisnotification'));
        if ($locked) {
            $mform->addElement('static', 'lockednote', '', get_string('cyclelockednote', 'local_sisnotification'));
        } else if ($rule) {
            $mform->addElement('static', 'changenote', '', get_string('cyclechangenote', 'local_sisnotification'));
        }

        $types = [];
        foreach (rule_service::get_condition_types() as $type) {
            $types[$type] = get_string('conditiontype_' . $type, 'local_sisnotification');
        }
        $mform->addElement('select', 'conditiontype', get_string('conditiontype', 'local_sisnotification'), $types);

        $quizcondition = rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING;
        foreach ([rule_service::CONDITION_NEVER_ACCESSED, $quizcondition] as $type) {
            if ($locked && $rule->conditiontype !== $type) {
                continue;
            }
            $field = $type . '_hint';
            $hint = get_string('conditionhint_' . $type, 'local_sisnotification');
            $mform->addElement('static', $field, '', s($hint));
            if (!$locked) {
                $mform->hideIf($field, 'conditiontype', 'neq', $type);
            }
        }

        $mform->addElement('text', 'days', get_string('days', 'local_sisnotification'), ['size' => 6, 'maxlength' => 4]);
        $mform->setType('days', PARAM_RAW_TRIMMED);
        $mform->setDefault('days', 7);
        $mform->addHelpButton('days', 'days', 'local_sisnotification');

        $this->add_activity_selectors($course, $locked ? $rule : null);

        if ($locked) {
            // Frozen elements export their defaults during POST validation.
            $mform->setDefault('conditiontype', $rule->conditiontype);
            $mform->setDefault('days', $rule->days);
            $mform->hardFreeze(['conditiontype', 'days']);
        }

        $this->add_message_fields($context, $rule === null);

        $mform->addElement('header', 'sendinghdr', get_string('sending', 'local_sisnotification'));
        $mform->addElement('text', 'repeatdays', get_string('repeatdays', 'local_sisnotification'), [
            'size' => 6, 'maxlength' => 4,
        ]);
        $mform->setType('repeatdays', PARAM_RAW_TRIMMED);
        $mform->setDefault('repeatdays', 0);
        $mform->addHelpButton('repeatdays', 'repeatdays', 'local_sisnotification');

        $maxsends = range(1, rule_service::MAXSENDS_MAX);
        $mform->addElement(
            'select',
            'maxsends',
            get_string('maxsends', 'local_sisnotification'),
            array_combine($maxsends, $maxsends)
        );
        $mform->setType('maxsends', PARAM_INT);
        $mform->setDefault('maxsends', 1);
        $mform->addHelpButton('maxsends', 'maxsends', 'local_sisnotification');
        $mform->hideIf('maxsends', 'repeatdays', 'eq', '0');

        if ($rule && !$locked) {
            $mform->addElement(
                'advcheckbox',
                'resetcycle',
                get_string('resetcycle', 'local_sisnotification'),
                get_string('resetcycle_check', 'local_sisnotification')
            );
            $mform->setType('resetcycle', PARAM_BOOL);
            $mform->addHelpButton('resetcycle', 'resetcycle', 'local_sisnotification');
        }

        if (!$rule) {
            $mform->addElement(
                'advcheckbox',
                'enableonsave',
                get_string('enableonsave', 'local_sisnotification'),
                get_string('enableonsave_check', 'local_sisnotification')
            );
            $mform->setType('enableonsave', PARAM_BOOL);
            $mform->setDefault('enableonsave', 1);
        }

        foreach (['generalhdr', 'conditionhdr', 'messagehdr', 'sendinghdr'] as $header) {
            $mform->setExpanded($header, true);
        }

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Add only the relevant selector for a locked rule.
     * @param \stdClass $course Course record.
     * @param \stdClass|null $locked Active rule, or null if the condition can change.
     */
    private function add_activity_selectors(\stdClass $course, ?\stdClass $locked): void {
        $mform = $this->_form;
        $fields = ['cmid' => rule_service::CONDITION_ACTIVITY_INCOMPLETE,
            'quizcmid' => rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING];
        foreach ($fields as $field => $type) {
            if ($locked && $locked->conditiontype !== $type) {
                continue;
            }
            $options = [0 => get_string('choosedots')];
            if ($field === 'cmid') {
                $options += course_access::get_activity_options($course);
            } else {
                foreach (get_fast_modinfo($course)->get_instances_of('quiz') as $cm) {
                    if (!$cm->deletioninprogress) {
                        $options[$cm->id] = format_string($cm->name, true, ['context' => $cm->context]);
                    }
                }
            }
            $mform->addElement('select', $field, get_string($field, 'local_sisnotification'), $options);
            $mform->setType($field, PARAM_INT);
            $mform->addHelpButton($field, $field, 'local_sisnotification');
            if ($locked) {
                $mform->setDefault($field, $locked->cmid);
                $mform->hardFreeze([$field]);
            } else {
                $mform->hideIf($field, 'conditiontype', 'neq', $type);
            }
        }
    }

    /**
     * Validation, shared with the rule service.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $course = $this->_customdata['course'];
        $rule = $this->_customdata['rule'] ?? null;

        $record = (object) $data;
        $record->id = $rule->id ?? 0;
        $this->map_quiz_selection($record);
        foreach (rule_service::validate($record, $course->id) as $field => $message) {
            if ($field === 'cmid' && $record->conditiontype === rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING) {
                $field = 'quizcmid';
            }
            $errors[$field] = $message;
        }
        return $errors;
    }

    /**
     * Return the submitted course-module id using the selector for the chosen condition.
     *
     * @return \stdClass|null Submitted rule.
     */
    public function get_data(): ?\stdClass {
        $data = parent::get_data();
        if ($data) {
            $this->map_quiz_selection($data);
        }
        return $data;
    }

    /**
     * Initial values for an existing rule.
     *
     * @param \stdClass $rule
     */
    public function set_rule(\stdClass $rule): void {
        $data = clone $rule;
        $data->body = ['text' => $rule->body, 'format' => FORMAT_HTML];
        if ($rule->conditiontype === rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING) {
            $data->quizcmid = $rule->cmid;
            $data->cmid = 0;
        }
        $this->set_data($data);
    }

    /**
     * Map the form-only quiz field to the stored activity id.
     *
     * @param \stdClass $data Submitted values.
     */
    private function map_quiz_selection(\stdClass $data): void {
        if (($data->conditiontype ?? '') === rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING) {
            $data->cmid = $data->quizcmid ?? 0;
        }
        unset($data->quizcmid);
    }

    /**
     * Add the message editor and supported template variable hints.
     * @param \context $context Course context.
     * @param bool $isnew Whether a new rule is being created, which pre-fills an example message.
     */
    private function add_message_fields(\context $context, bool $isnew): void {
        global $PAGE;
        $mform = $this->_form;
        $mform->addElement('header', 'messagehdr', get_string('message', 'local_sisnotification'));
        $mform->addElement('text', 'subject', get_string('subject', 'local_sisnotification'), [
            'size' => 60, 'maxlength' => rule_service::TEXT_MAXLENGTH,
        ]);
        $mform->setType('subject', PARAM_TEXT);
        $mform->addRule('subject', null, 'required', null, 'client');

        $mform->addElement('editor', 'body', get_string('body', 'local_sisnotification'), null, [
            'maxfiles' => 0,
            'subdirs' => 0,
            'context' => $context,
            'trusttext' => false,
            'noclean' => false,
            'enable_filemanagement' => false,
        ]);
        $mform->setType('body', PARAM_RAW);
        $mform->addRule('body', null, 'required', null, 'client');
        if ($isnew) {
            $default = [
                'subject' => get_string('defaultsubject', 'local_sisnotification'),
                'body' => clean_text(get_string('defaultbody', 'local_sisnotification'), FORMAT_HTML),
            ];
            $mform->setDefault('subject', $default['subject']);
            $mform->setDefault('body', [
                'text' => $default['body'],
                'format' => FORMAT_HTML,
            ]);
            $examples = [];
            foreach ([rule_service::CONDITION_NEVER_ACCESSED, rule_service::CONDITION_QUIZ_FAILED_ATTEMPTS_REMAINING] as $type) {
                $examples[$type] = [
                    'subject' => get_string('defaultsubject_' . $type, 'local_sisnotification'),
                    'body' => clean_text(get_string('defaultbody_' . $type, 'local_sisnotification'), FORMAT_HTML),
                ];
            }
            $mform->getElement('conditiontype')->updateAttributes([
                'data-sisnotification-templates' => json_encode([$default, $examples], JSON_HEX_QUOT | JSON_HEX_APOS),
            ]);
            $PAGE->requires->js_call_amd('local_sisnotification/rule_templates', 'init');
        }

        $common = rule_service::format_variables(rule_service::get_allowed_variables(rule_service::CONDITION_INACTIVITY));
        $activity = rule_service::format_variables(array_diff(
            rule_service::get_allowed_variables(rule_service::CONDITION_ACTIVITY_INCOMPLETE),
            rule_service::get_allowed_variables(rule_service::CONDITION_INACTIVITY)
        ));
        $mform->addElement(
            'static',
            'variableshelp',
            get_string('variables', 'local_sisnotification'),
            \html_writer::tag('p', s(get_string('variables_common', 'local_sisnotification', $common)), ['class' => 'mb-1']) .
            \html_writer::tag('p', s(get_string('variables_activity', 'local_sisnotification', $activity)), ['class' => 'mb-0'])
        );
    }
}
