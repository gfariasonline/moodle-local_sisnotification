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
 * English strings.
 *
 * @package    local_sisnotification
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['addrule'] = 'Add a rule';
$string['addrulepage'] = 'Add rule';
$string['allrules'] = 'All rules';
$string['allstatuses'] = 'All statuses';
$string['attempts'] = 'Attempts';
$string['backtorules'] = 'Back to the rules';
$string['batchsize'] = 'Batch size';
$string['batchsize_desc'] = 'Maximum number of users processed per run of the notification task.';
$string['body'] = 'Message';
$string['cmid'] = 'Activity';
$string['cmid_help'] = 'Only activities of this course with activity completion enabled can be chosen.';
$string['condition'] = 'Condition';
$string['conditionhint_never_accessed'] = 'Only students without recorded course access or completion receive invitations. Reminders stop on the first course visit.';
$string['conditionhint_quiz_failed_attempts_remaining'] = 'Students must have a failing final grade and be able to try again. Reminders stop when they pass or run out of attempts.';
$string['conditiontype'] = 'Notify students';
$string['conditiontype_activity_incomplete'] = 'who have not completed an activity';
$string['conditiontype_course_incomplete'] = 'who have not completed the course';
$string['conditiontype_inactivity'] = 'who have not accessed the course';
$string['conditiontype_never_accessed'] = 'who have never accessed the course';
$string['conditiontype_quiz_failed_attempts_remaining'] = 'who failed and still have attempts remaining';
$string['confirmdelete'] = 'Delete the rule "{$a}"? Its delivery history is deleted too and this cannot be undone. To stop sending without losing the history, pause the rule instead.';
$string['countnoengine'] = 'The count of eligible students is not available yet.';
$string['countrecipients'] = 'Count eligible students';
$string['countrecipients_help'] = 'Counts the students who could receive a message from this course right now. It may take a few seconds in large courses.';
$string['countresult'] = '{$a->eligible} eligible students out of {$a->examined} examined; {$a->temporary} are temporarily not eligible. Counted at {$a->time}.';
$string['counttruncated'] = 'The count is partial: only the first {$a->examined} students were examined. Counted at {$a->time}.';
$string['cyclechangenote'] = 'Changing the condition, days or activity restarts the cycle of this rule.';
$string['cyclelockednote'] = 'The condition, days and activity cannot be changed while the rule is enabled. Pause the rule first.';
$string['days'] = 'Days';
$string['days_help'] = 'Initial delay of 1 to 3650 days. For first visits and incomplete courses, count from the latest of enrolment, course start and rule activation or restart. Other conditions also respect those dates. Inactivity also considers the last course visit. Activity completion uses the first observed availability. Quiz reminders also consider submission, grade release and the next attempt becoming available. A new failure restarts the delay, not the message allowance.';
$string['defaultbody'] = '<p>Hi {fullname},</p><p>We noticed that you have not accessed {coursename} for {days} days. Come back and continue from where you stopped: {courseurl}</p>';
$string['defaultbody_never_accessed'] = '<p>Hello, {firstname}!</p><p>You are already enrolled in {coursename}, but you have not accessed it yet.</p><p>Explore the course content and get started with your studies.</p><p>Open the course: {courseurl}</p>';
$string['defaultbody_quiz_failed_attempts_remaining'] = '<p>Hello, {firstname}!</p><p>You have not yet reached the passing grade for {activityname}, and you have another attempt available.</p><p>Review the course content and try again.</p><p>Open the quiz: {activityurl}</p>';
$string['defaultsubject'] = 'We miss you, {firstname}';
$string['defaultsubject_never_accessed'] = 'Your course {coursename} is waiting for you';
$string['defaultsubject_quiz_failed_attempts_remaining'] = 'You still have a chance to pass {activityname}';
$string['deleterule'] = 'Delete';
$string['editrule'] = 'Edit';
$string['editrulepage'] = 'Edit rule';
$string['enableonsave'] = 'Enable the rule';
$string['enableonsave_check'] = 'Enable this rule as soon as it is saved';
$string['enablerule'] = 'Enable';
$string['error_cmid'] = 'Choose an activity of this course that has activity completion enabled.';
$string['error_completioncriteria'] = 'This course has no completion criteria.';
$string['error_completiondisabled'] = 'Course completion is not enabled for this course.';
$string['error_conditiontype'] = 'Choose one of the available conditions.';
$string['error_cycleactive'] = 'This cannot be changed while the rule is enabled. Pause the rule first.';
$string['error_cyclereset'] = 'Check this box to confirm that the rule starts over.';
$string['error_manageallgroups'] = 'Rules apply to the whole course. In a course with separate groups you also need the permission to access all groups.';
$string['error_maxlength'] = 'Use at most {$a} characters.';
$string['error_quizcmid'] = 'Choose a quiz from this course.';
$string['error_quizgradepass'] = 'Set a passing grade for this quiz before using it in the rule.';
$string['error_range'] = 'Enter a whole number from {$a->min} to {$a->max}.';
$string['error_repeatdays'] = 'Enter 0 to send once, or a whole number from 1 to {$a}.';
$string['error_subjectcontrol'] = 'The subject must be a single line of text.';
$string['error_variables'] = 'Unknown variable: {$a->unknown}. Allowed variables: {$a->allowed}.';
$string['eventrulecreated'] = 'Notification rule created';
$string['eventruledeleted'] = 'Notification rule deleted';
$string['eventruledisabled'] = 'Notification rule paused';
$string['eventruleenabled'] = 'Notification rule enabled';
$string['eventruleupdated'] = 'Notification rule updated';
$string['filter'] = 'Filter';
$string['filterrule'] = 'Rule';
$string['filterstatus'] = 'Status';
$string['general'] = 'Rule';
$string['history'] = 'Notification history';
$string['historyempty'] = 'There are no deliveries to show.';
$string['historyintro'] = 'Deliveries to students of this course. Message contents are not shown.';
$string['lastchange'] = 'Last change';
$string['legacymigrationcodepresent'] = 'The former plugin {$a->component} is still in the Moodle code. Remove its folder and run the upgrade again: its data will be moved to this plugin automatically.';
$string['legacymigrationoldversion'] = 'The former plugin {$a->component} is installed at version {$a->installed}, too old to be migrated automatically. Upgrade it to version {$a->required} or later first, then replace it with this plugin and run the upgrade again.';
$string['maxsends'] = 'Maximum messages per student';
$string['maxsends_help'] = 'The total number of messages (1 to 10) a student can receive in one cycle, including the first one. It only matters when repeating.';
$string['message'] = 'Message';
$string['messageprovider:course_notification'] = 'Course notifications sent by rules';
$string['name'] = 'Rule name';
$string['navigationlabel'] = 'Notifications';
$string['norepeatsummary'] = 'Sent once';
$string['norules'] = 'There are no notification rules in this course yet.';
$string['pauserule'] = 'Pause';
$string['pluginname'] = 'Course notifications';
$string['previewalert'] = 'The variables were filled in with your own data.';
$string['previewintro'] = 'This is how the message looks for you. Nothing is sent.';
$string['previewmessage'] = 'Message';
$string['previewpage'] = 'Preview: {$a}';
$string['previewrule'] = 'Preview';
$string['previewsubject'] = 'Subject';
$string['previewusing'] = 'Preview generated with the course "{$a->course}" and the user "{$a->user}".';
$string['privacy:metadata'] = 'The course notifications plugin stores which notifications were sent to each user, with their status and dates.';
$string['privacy:metadata:core_message'] = 'Notifications are passed to the Moodle messaging subsystem.';
$string['privacy:metadata:count'] = 'Reminder cycle and processing counters.';
$string['privacy:metadata:createdby'] = 'The author of a notification rule.';
$string['privacy:metadata:messageid'] = 'Identifier returned by the Moodle Message API.';
$string['privacy:metadata:rule'] = 'Course notification configuration and authorship.';
$string['privacy:metadata:send'] = 'Notification reservations and processing outcomes.';
$string['privacy:metadata:state'] = 'Recipient enrolment and reminder cycle state.';
$string['privacy:metadata:status'] = 'Processing status and reason codes.';
$string['privacy:metadata:time'] = 'Timestamps used to evaluate and schedule reminders.';
$string['privacy:metadata:userid'] = 'The recipient user identifier.';
$string['quizcmid'] = 'Quiz';
$string['quizcmid_help'] = 'Choose a quiz with a grade to pass. Activity completion is optional. No reminder is sent while the grade is hidden or access depends on a password, a specific network, Safe Exam Browser or another rule that cron cannot verify.';
$string['reason'] = 'Reason';
$string['reason_activity_deleted'] = 'Target activity deleted';
$string['reason_activity_unavailable'] = 'Activity unavailable to this student';
$string['reason_api_exception'] = 'Messaging processor returned an unknown outcome';
$string['reason_api_result_unknown'] = 'Messaging API did not confirm acceptance';
$string['reason_completed'] = 'Course or activity already completed';
$string['reason_completion_disabled'] = 'Completion tracking or course criteria unavailable';
$string['reason_completion_pending'] = 'Waiting for course completion aggregation';
$string['reason_course_deleted'] = 'Course deleted';
$string['reason_course_unavailable'] = 'Course hidden, not started or ended';
$string['reason_cycle_finished'] = 'Cycle has reached its notification limit';
$string['reason_deadline_changed'] = 'The notification deadline was recalculated';
$string['reason_enrolment_inactive'] = 'Enrolment suspended or enrolment method disabled';
$string['reason_invalid_condition'] = 'Invalid condition';
$string['reason_lease_expired'] = 'Processing stopped with an unknown outcome';
$string['reason_new_access'] = 'The student returned before the notification was sent';
$string['reason_no_receive_capability'] = 'Recipient does not have permission to receive reminders';
$string['reason_obsolete'] = 'Reservation belongs to a previous cycle';
$string['reason_quiz_closed'] = 'The quiz is closed for this student';
$string['reason_quiz_exhausted'] = 'The student has used all available quiz attempts';
$string['reason_quiz_no_attempt'] = 'No valid finished attempt';
$string['reason_quiz_passed'] = 'The student has reached the passing grade';
$string['reason_quiz_pending'] = 'Attempt in progress or result not yet available';
$string['reason_quiz_unavailable'] = 'Availability of a new attempt could not be confirmed';
$string['reason_rule_paused'] = 'Rule paused';
$string['reason_rule_revised'] = 'Rule restarted';
$string['reason_unenrolled'] = 'No active enrolment within its validity period';
$string['reason_user_deleted'] = 'Account deleted or unavailable';
$string['reason_user_inactive'] = 'Account suspended or not confirmed';
$string['repeatdays'] = 'Repeat every (days)';
$string['repeatdays_help'] = 'Use 0 to send the message only once. Otherwise the message is sent again after this many days (1 to 3650) while the student still meets the condition.';
$string['repeatsummary'] = 'Repeats every {$a->repeatdays} days, up to {$a->maxsends} messages';
$string['resetcycle'] = 'Restart the cycle';
$string['resetcycle_check'] = 'I understand that the rule will start over';
$string['resetcycle_help'] = 'Changing the condition, the number of days or the activity makes the rule start over: counters are restarted and messages still waiting are cancelled. Check this box to confirm. The rule must be paused to do this.';
$string['retentiondays'] = 'History retention (days)';
$string['retentiondays_desc'] = 'How long delivery records are kept before they are removed.';
$string['ruleactions'] = 'Actions';
$string['ruleactivatedat'] = 'Active since {$a}';
$string['rulecreated'] = 'The rule "{$a}" was created. It is paused: enable it when you are ready.';
$string['rulecreatedenabled'] = 'The rule "{$a}" was created and is enabled.';
$string['ruledeleted'] = 'The rule "{$a}" and its delivery history were deleted.';
$string['ruleenabled'] = 'Enabled';
$string['ruleenabledmessage'] = 'The rule "{$a}" is now enabled.';
$string['ruleenablefailed'] = 'The rule "{$a->name}" cannot be enabled: {$a->errors}';
$string['rulelocked'] = 'The rule is being processed right now. Try again in a moment.';
$string['rulename'] = 'Rule name';
$string['rulenotfound'] = 'The rule no longer exists.';
$string['rulepaused'] = 'Paused';
$string['rulepausedmessage'] = 'The rule "{$a}" was paused. Messages that were still waiting to be sent were cancelled.';
$string['rules'] = 'Notification rules';
$string['rulesintro'] = 'Rules send a message to students of this course. A new rule is enabled when created, but you can untick the option while creating it or pause it later.';
$string['rulestatus'] = 'Status';
$string['rulesummary'] = 'Condition';
$string['rulesummary_activity_incomplete'] = '"{$a->activity}" not completed {$a->days} days after it becomes available';
$string['rulesummary_activity_missing'] = 'an activity that no longer exists';
$string['rulesummary_course_incomplete'] = 'Course not completed for {$a->days} days';
$string['rulesummary_inactivity'] = 'No access to the course for {$a->days} days';
$string['rulesummary_never_accessed'] = 'No first access to the course after {$a->days} days';
$string['rulesummary_quiz_failed_attempts_remaining'] = 'Failed "{$a->activity}" and still has attempts remaining after {$a->days} days';
$string['ruleupdated'] = 'The rule "{$a}" was saved.';
$string['scheduledfor'] = 'Scheduled for';
$string['sending'] = 'Sending';
$string['sequence'] = 'Message';
$string['sequencevalue'] = '#{$a->seq} (cycle {$a->cycle})';
$string['sisnotification:manage'] = 'Manage course notification rules';
$string['sisnotification:receive'] = 'Receive course notifications';
$string['sisnotification:viewhistory'] = 'View the course notification history';
$string['status_accepted'] = 'Accepted';
$string['status_accepted_help'] = 'Accepted by the messaging system. This is not a confirmation that the student received or read the message.';
$string['status_pending'] = 'Waiting';
$string['status_processing'] = 'Processing';
$string['status_suppressed'] = 'Cancelled';
$string['status_uncertain'] = 'Uncertain';
$string['statusnote'] = '"Accepted" means the message was accepted by the messaging system; it does not confirm delivery to the student.';
$string['student'] = 'Student';
$string['subject'] = 'Subject';
$string['taskcleanup'] = 'Clean up notification history';
$string['tasklifecycle'] = 'Finish postponed notification cleanup';
$string['taskscan'] = 'Discover course notifications';
$string['variables'] = 'Variables you can use';
$string['variables_activity'] = 'Available for activity completion and quiz rules: {$a}.';
$string['variables_common'] = 'Use these variables in the subject and in the message: {$a}.';
$string['viewhistory'] = 'View history';
