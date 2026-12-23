# Changelog

## 0.3.2

- Declare the supported Moodle range (4.5 to 5.3) and add Moodle 5.0 to CI.
- Add the CAMP registry listing and release workflow. No functional changes.

## 0.3.1

- The legacy migration now uses the Moodle configuration API (`get_config()`, `set_config()`, `unset_config()`) instead of reading and writing `config_plugins` directly. No functional change.

## 0.3.0 beta (unreleased)

- Add first-visit invitations and failed-quiz reminders, translated examples, audience previews and pending-delivery checks.
- Add Moodle 5.1 to CI. No schema migration, rule conversions, counter resets or automatic activation on upgrade from 0.2.1.

## 0.2.1

- Maturity raised from alpha to beta. No functional changes.
- Added the plugin icon.

## 0.2.0

- The component is renamed from `local_sis_notification` to `local_sisnotification` (folder `local/sisnotification`). Tables, capabilities, strings, classes and message providers use the new name.
- Installing this version on a site that has `local_sis_notification` moves its data automatically.

## 0.1.2

- Course reset, course deletion and activity deletion no longer fail when a rule stays locked: each busy rule is postponed to the `lifecycle_cleanup` ad hoc task (repeatable and safe to replay) and the other rules are processed normally. The rule UI still reports a busy rule.
- The course reset no longer overwrites the revision of a rule that was changed while the event was waiting for the lock.
- In courses that use separate groups, managing rules (create, edit, enable, pause, preview, delete) requires `moodle/site:accessallgroups` in addition to `local/sisnotification:manage`.
- Restoring a backup cleans the rules like the editor does: the message HTML is filtered, unknown conditions fall back to a paused inactivity rule, and numbers and texts are limited to the accepted ranges. The record is built field by field.
- Dispatches whose processing lease expired are marked uncertain with the reason `lease_expired` and a new modification time.
- The privacy export lists explicit fields instead of whole rows.
- New events for auditing: rule created, updated, enabled, paused and deleted (ids only).
- Removed unused language strings.

## 0.1.1

- Lifecycle cleanup (course reset, rule or course deletion, deleted activity, erasure) waits longer for the rule lock and rolls back on failure. Unenrolling or deleting a user no longer fails when a rule is busy: an ad hoc task finishes the cleanup.
- Erasing some users no longer pauses the rules of the whole course.
- Deleting the activity of a rule pauses it, restarts its cycle and records the reason in the history.
- An error from the Message API is retried up to three times before the dispatch is marked uncertain; a busy rule no longer makes the delivery task fail.
- Disabled completion tracking no longer ends the cycle of the students.
- The retention cleanup also removes old cancelled dispatches.
- Course and activity names containing `&` are no longer escaped twice in the message.
- Creating a rule that cannot be enabled no longer sends the teacher back to a form that would create it again.
- The unused failed status was removed.

## 0.1.0

- Initial alpha release.
