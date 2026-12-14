# SIS Notification

Course reminders for Moodle, developed by **Thiago Serrao**.

This local plugin adds **Course notifications** to course settings. It does not create an activity. Teachers can create independent rules for:

- No recorded access to the course for a number of days.
- A course remaining incomplete.
- A selected activity remaining incomplete.
- No first visit to the course (`never_accessed`).
- A failed quiz with another attempt available (`quiz_failed_attempts_remaining`).

Each rule has a subject, message, delay, optional repeat interval and a maximum number of notifications. New rules are enabled when created (the option can be unticked to save them paused). Days are periods of 24 hours, not calendar dates. Existing students are observed from activation, preventing an immediate backlog of reminders. Activity **completion** reminders start when the activity is first observed as available to that student.

## Choosing a condition

All initial delays start no earlier than the latest of effective enrolment, course start and rule activation. Pausing and resuming an existing rule preserves its cycle and original activation. Restarting the cycle is a separate, explicit operation.

| Condition | Audience and timing |
| --- | --- |
| `never_accessed` | Invite students with no recorded course access and no recorded course completion. A site login is not a course visit. A first visit stops invitations for this cycle. |
| `inactivity` | The delay also takes the last course visit into account. Includes students who never visited. Returning starts a fresh absence episode. |
| `course_incomplete` | Follow Moodle's course completion criteria. Pending aggregation and disabled tracking defer delivery. |
| `activity_incomplete` | Follow one activity's completion state, not its grade. Requires activity completion tracking. |
| `quiz_failed_attempts_remaining` | Select a quiz and set a valid **Grade to pass** in its main grade item. A real finished attempt, a failing final grade and permission to try again are required. Neither course nor activity completion is required. |

Example: a course has two modules with six videos and one quiz each. Only Module I determines course completion. Set a three-day first-visit invitation, a seven-day course completion reminder and a completion reminder for a particular video. For Module II select its quiz (highest grade, 7/10 to pass, two attempts). A learner who finished Module I but scored 5/10 on the first Module II attempt can still receive the retry reminder. A 7/10 or a second failure stops it. No certificate or completion changes are needed.

Rules do not deduplicate across different rule IDs. Avoid targeting the same quiz with both an incomplete-activity rule and a retry rule when passing is required for completion. Likewise, inactivity can overlap with a first-visit invitation. Different delays stagger messages but do not make audiences exclusive.

### Tracking and limits

- `user_lastaccess` is read by course and user, not from logs. Missing or zero access qualifies unless `course_completions.timecompleted` is set. Moodle can remove the access row on final unenrolment. After re-enrolment a new cycle may therefore invite a previous visitor if neither record remains. This is not an all-time access audit.
- The quiz uses the main gradebook final grade, including manual overrides and Moodle's grading method, rather than comparing a raw attempt score. The delay also respects submission, grade modification, effective opening and the enforced wait between attempts. A new failure restarts the initial delay, not the message allowance. A later grant after observed exhaustion starts its delay when eligibility is observed again: quiz overrides have no reliable grant timestamp.
- Moodle applies individual and group overrides through `quiz_update_effective_access`. The native attempt, date and delay rules run against those settings. The plugin checks view and attempt permissions and module availability as the recipient. Previews, unfinished attempts and relevant pending manual grades do not qualify. Grades hidden until closure leave no opportunity to send. Passwords, network checks, Safe Exam Browser and unknown active access rules prevent delivery: cron cannot verify them for the student. Removing an observed, undated restriction starts the delay at detection. Changes made entirely between scans cannot be dated retrospectively.
- The scanner and preview prefilter quiz candidates with real finished attempts, then use recipient-specific module access, grade and quiz checks. First-visit data is fetched once per page. The worker rereads current eligibility under the rule lock; resumed reservations reuse the same sequence. A course-view event also withdraws pending invitations when the access record is available. A message already accepted by Moodle cannot be recalled.
- For the two new conditions, preview counts the matching audience before scheduling, not the number due now. Counting is bounded and does not create state. No question responses, grades or quiz attempt records are copied into plugin tables. Existing privacy export, erasure, retention and course backup policies apply. Course copies restore configurations paused and remap quiz modules; copying an individual quiz does not create a course rule.

## Installation

Install the `sisnotification` directory under Moodle's `local/` directory and complete the normal administrator upgrade. In Moodle installations with a public directory, use `public/local/sisnotification`.

Configure cron normally. Discovery runs every five minutes and uses Moodle ad hoc tasks for delivery. A delayed cron does not send all missed repetitions at once. The batch size limits recipients examined and tasks queued globally per discovery run; a cursor rotates between rules.

This plugin is in beta. Moodle 4.5 is the minimum API target; support for a version requires testing on that version. See the validation record supplied with the release for environments actually tested.

## Eligibility and delivery

Both the account and course enrolment must be active immediately before sending. Deleted, suspended or unconfirmed accounts, suspended enrolments, expired/future enrolments and disabled enrolment instances cannot receive notifications. At least one active enrolment and the `local/sisnotification:receive` capability are required. Multiple enrolments never duplicate a recipient.

Course and activity completion is read through Moodle APIs; the plugin does not change completion, grades or enrolments. Pending course completion aggregation defers the notification, and so does disabled completion tracking: the rule resumes by itself when tracking is enabled again. Hidden or ended courses do not send reminders. An unavailable activity does not send reminders.

Notifications use Moodle's Message API. Web and email delivery depend on enabled processors and user preferences; mobile push also depends on the site's configured infrastructure. **Accepted by the Message API is not proof of email delivery or reading.** Offline mobile use is only visible after Moodle records it; this plugin does not implement a mobile administration interface.

Reservations, a unique key and locks prevent repeated workers from sending the same accepted notification. A crash after processor acceptance but before recording its result is ambiguous: the dispatch is marked uncertain and is not automatically resent. An error raised by the Message API is different: the dispatch is tried again up to three times, with a growing delay, before it is marked uncertain. Investigate uncertain dispatches before taking further action.

## Templates and permissions

Supported variables: `{firstname}`, `{fullname}`, `{coursename}`, `{courseurl}`, `{days}`. Activity rules also accept `{activityname}` and `{activityurl}`. HTML is filtered. Attachments and uploaded images are not supported.

- `local/sisnotification:manage`: manage rules in the course. Rules apply to the whole course, so in a course whose group mode is separate groups the user also needs `moodle/site:accessallgroups`; without it the rules cannot be created, edited, enabled, previewed or deleted. Viewing the history is not affected.
- `local/sisnotification:viewhistory`: view dispatch history, respecting separate groups.
- `local/sisnotification:receive`: eligibility to receive reminders (student archetype by default).

Changing a rule's condition, days or activity requires pausing it and explicitly restarting its cycle. Editing text preserves counters. Course backups contain configuration only; restored rules are disabled and activity IDs are remapped. Resetting a course pauses rules and clears student cycles. Deleting an activity used by a rule pauses it and restarts its cycle. Erasing the data of a whole course removes the personal state and pauses its rules to avoid immediately recreating erased data; erasing some users removes only their state and leaves the rules running. Unenrolling or deleting a user ends their cycles; when a rule is busy at that moment, an ad hoc task finishes the cleanup later. The same applies to a course reset, the deletion of a course and the deletion of an activity: a busy rule never aborts them, only that rule is postponed to an ad hoc task. Creating, changing, enabling, pausing and deleting a rule trigger events (`rule_created`, `rule_updated`, `rule_enabled`, `rule_disabled`, `rule_deleted`) that only carry ids, never the message.

History retention defaults to 180 days and applies to accepted and cancelled dispatches. Cycle counters are retained while the rule exists to prevent retention cleanup from repeating a completed reminder. Unknown outcomes, and dispatches that are still pending or processing, are never removed by the retention cleanup, so they remain available for investigation.

## Validation

Validated on 16 October 2026 with GitHub Actions (Moodle Plugin CI): Moodle 4.5 (PHP 8.2 / MariaDB and PHP 8.3 / PostgreSQL), Moodle 5.2 (PHP 8.3 / MariaDB) and Moodle 5.3 (PHP 8.3 / PostgreSQL). Each run covers PHP lint, coding standard, PHPDoc, plugin validation, upgrade savepoints, Grunt, PHPUnit and Behat. External SMTP/push delivery and representative production load have not been validated.

Version 0.1.1 was re-run locally on 19 October 2026: PHPUnit on Moodle 4.5 (PHP 8.1 / MariaDB) and Moodle 5.3 (PHP 8.3 / MariaDB), Behat on Moodle 4.5, and the Moodle coding standard on both.

Version 0.3.0 was validated locally on 14 December 2026 (PHP 8.3 / MariaDB 11.4): the plugin PHPUnit suite (202 tests) on Moodle 4.5, 5.1, 5.2 and 5.3; Behat (11 scenarios) and Grunt on Moodle 5.1; PHP lint and the Moodle coding standard. PostgreSQL, the updated CI matrix, Behat on the other versions, external delivery and large courses have not been validated for this version.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Licence

Licensed under GPL v3 or later.
