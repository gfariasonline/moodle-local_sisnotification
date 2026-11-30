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
 * Create or edit a notification rule.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_sisnotification\form\rule_form;
use local_sisnotification\local\course_access;
use local_sisnotification\local\rule_service;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$id = optional_param('id', 0, PARAM_INT);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
course_access::require_manage($course, $context);

$returnurl = new moodle_url('/local/sisnotification/index.php', ['courseid' => $course->id]);
$pageurl = new moodle_url('/local/sisnotification/edit.php', ['courseid' => $course->id, 'id' => $id]);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_heading($course->fullname);
$PAGE->navbar->add(get_string('rules', 'local_sisnotification'), $returnurl);

$rule = $id ? rule_service::get_rule($id, $course->id) : null;
$title = get_string($rule ? 'editrulepage' : 'addrulepage', 'local_sisnotification');
$PAGE->set_title($title);
$PAGE->navbar->add($title);

$form = new rule_form($pageurl, ['course' => $course, 'rule' => $rule]);

if ($form->is_cancelled()) {
    redirect($returnurl);
}

if ($data = $form->get_data()) {
    if ($rule && $rule->enabled) {
        // These fields are frozen while the rule is enabled; the stored values are the only valid ones.
        $data->conditiontype = $rule->conditiontype;
        $data->days = $rule->days;
        $data->cmid = $rule->cmid;
    }
    $data->id = $rule->id ?? 0;
    try {
        $savedid = rule_service::save($data, $course->id);
        $name = format_string($data->name, true, ['context' => $context]);
        $enable = !$rule && !empty($data->enableonsave);
        if ($enable) {
            try {
                rule_service::set_enabled($savedid, $course->id, true);
            } catch (moodle_exception $e) {
                // The rule exists, paused: send the user to the list instead of back to a form that would create it again.
                $details = $e instanceof invalid_parameter_exception ? s($e->debuginfo) : $e->getMessage();
                redirect(
                    $returnurl,
                    get_string('ruleenablefailed', 'local_sisnotification', (object) ['name' => $name, 'errors' => $details]),
                    null,
                    \core\output\notification::NOTIFY_ERROR
                );
            }
        }
        $messagekey = $rule ? 'ruleupdated' : ($enable ? 'rulecreatedenabled' : 'rulecreated');
        redirect(
            $returnurl,
            get_string($messagekey, 'local_sisnotification', $name),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } catch (moodle_exception $e) {
        redirect($pageurl, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
}

if ($rule && !$form->is_submitted()) {
    $form->set_rule($rule);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
$form->display();
echo $OUTPUT->footer();
