<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * English strings for local_quiz_tools.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Quiz Tools';

// Capabilities.
$string['quiz_tools:trackfocus'] = 'Report own focus-loss events during a quiz attempt';
$string['quiz_tools:viewfocus'] = 'View focus-loss counts in quiz reports';
$string['quiz_tools:useaigrader'] = 'Request AI grading suggestions for essay questions';

// Settings - focus tracking.
$string['settingsheadingfocus'] = 'Focus loss tracking (Change 2)';
$string['settingsheadingfocus_desc'] = 'Counts how many times a student leaves the quiz tab or window during an attempt.';
$string['settingenablefocus'] = 'Enable focus tracking';
$string['settingenablefocus_desc'] = 'Injects the tracker into mod/quiz/attempt.php for in-progress attempts.';
$string['settingshowbadge'] = 'Show counter to the student';
$string['settingshowbadge_desc'] = 'Displays a small live counter during the attempt. Recommended: transparency makes the measurement defensible.';
$string['settingthreshold'] = 'Alert threshold';
$string['settingthreshold_desc'] = 'Attempts with MORE than this number of focus losses are highlighted in red for the teacher. The brief asks for more than 3.';

// Settings - AI grading.
$string['settingsheadingai'] = 'AI grading assistant (Change 1)';
$string['settingsheadingai_desc'] = 'Suggests a mark and feedback for essay questions on the manual grading screen.';
$string['settingenableai'] = 'Enable AI grading';
$string['settingenableai_desc'] = 'Adds a suggestion panel to each essay question in the manual grading report.';
$string['settingautosuggest'] = 'Generate automatically';
$string['settingautosuggest_desc'] = 'Generates the suggestion as soon as the grading screen opens, with no click from the teacher. Requests are queued one at a time and only questions that actually come into view are requested. Turn it off if you prefer every call to be on demand.';
$string['settingapikey'] = 'Gemini API key';
$string['settingapikey_desc'] = 'Create one at <a href="https://aistudio.google.com/apikey" target="_blank" rel="noreferrer">aistudio.google.com/apikey</a>. Stored in the database, never in the repository.';
$string['settingmodel'] = 'Model';
$string['settingmodel_desc'] = 'Model identifier, for example gemini-3.6-flash.';
$string['settingendpoint'] = 'API endpoint';
$string['settingendpoint_desc'] = 'Interactions API endpoint. Change it only if you use a legacy or proxied endpoint.';

// Settings - result webhook (Change 3).
$string['settingsheadingwebhook'] = 'Result webhook (Change 3)';
$string['settingsheadingwebhook_desc'] = 'When a student submits an attempt, the result is POSTed as JSON to an external endpoint. The send happens in the background (adhoc task) so the student never waits for it, and every send is logged in the <code>local_quiz_tools_wh_logs</code> table.';
$string['settingwebhookurl'] = 'Webhook URL';
$string['settingwebhookurl_desc'] = 'Full URL of the receiver, for example <code>http://webhook-receiver:3000/webhook</code>. Leave it empty to disable the feature: with no URL no task is queued at all.';
$string['settingwebhooktimeout'] = 'Timeout (seconds)';
$string['settingwebhooktimeout_desc'] = 'Maximum time to wait for the receiver. A timeout counts as a transient failure and the task is retried on the next cron run. Allowed range: 2 to 120.';

// Scheduled tasks.
$string['taskwebhook'] = 'Send quiz result to the external webhook';

// Privacy API - webhook.
$string['privacy:metadata:local_quiz_tools_wh_logs'] = 'Log of each attempt to deliver a quiz result to the external webhook, kept so administrators can audit deliveries.';
$string['privacy:metadata:local_quiz_tools_wh_logs:attemptid'] = 'The quiz attempt whose result was sent.';
$string['privacy:metadata:local_quiz_tools_wh_logs:payload'] = 'The JSON body that was sent, which includes the student name, email, quiz name and grades.';
$string['privacy:metadata:local_quiz_tools_wh_logs:status'] = 'Whether the delivery succeeded or failed.';
$string['privacy:metadata:local_quiz_tools_wh_logs:http_code'] = 'HTTP status code returned by the receiver.';
$string['privacy:metadata:local_quiz_tools_wh_logs:response'] = 'Response body or transport error returned by the receiver.';
$string['privacy:metadata:local_quiz_tools_wh_logs:timecreated'] = 'When the delivery was attempted.';
$string['privacy:metadata:resultwebhook'] = 'The result of each submitted attempt is sent to the external endpoint configured by the administrator.';
$string['privacy:metadata:resultwebhook:fullname'] = 'The full name of the student who submitted the attempt.';
$string['privacy:metadata:resultwebhook:email'] = 'The email address of the student.';
$string['privacy:metadata:resultwebhook:quizname'] = 'The name of the quiz that was submitted.';
$string['privacy:metadata:resultwebhook:grade'] = 'The attempt grade and the final quiz grade.';
$string['privacy:metadata:resultwebhook:timestamp'] = 'The time the attempt was submitted.';
$string['privacy:path:webhook'] = 'Result webhook deliveries';

// Focus report UI (teacher side).
$string['focuscolumn'] = 'Tab changes';
$string['focuscolumnhelp'] = 'Times the student left the quiz tab or window during the attempt. Does not affect the mark.';
$string['focusflagged'] = 'Review';

// Focus tracker UI.
$string['focusbadge'] = 'Tab changes: {count}';
$string['focuswarning'] = 'Leaving this tab during the exam is recorded and visible to your teacher.';

// AI grader UI.
$string['aisuggest'] = 'Suggest mark with AI';
$string['ailoading'] = 'Asking the model...';
$string['aisuggested'] = 'Suggested mark:';
$string['aiapplymark'] = 'Apply mark';
$string['aiapplyfeedback'] = 'Insert feedback';
$string['aidisclaimer'] = 'AI suggestion. The final mark is always the teacher\'s decision.';
$string['aierror'] = 'The suggestion could not be obtained.';
$string['airegenerate'] = 'Regenerate';
$string['aicached'] = 'cached';

// Errors.
$string['errornoapikey'] = 'No Gemini API key is configured for local_quiz_tools.';
$string['errorapitransport'] = 'Could not reach the AI provider: {$a}';
$string['errorapistatus'] = 'The AI provider returned HTTP {$a->status}: {$a->message}';
$string['errorapicalls'] = 'No AI API variant responded successfully. Detail: {$a}';
$string['errorbadaiformat'] = 'The AI response could not be parsed: {$a}';
$string['errorunknownaction'] = 'Unknown action: {$a}';
$string['errorfeaturedisabled'] = 'This feature is disabled in the plugin settings.';
$string['errornotyourattempt'] = 'You can only report events for your own attempt.';
$string['errorattemptfinished'] = 'This attempt is already finished.';
$string['errorpreviewattempt'] = 'Preview attempts are not tracked.';
$string['errornotessay'] = 'AI grading is only available for essay questions.';
$string['erroremptyresponse'] = 'The student did not write an answer for this question.';
$string['errorwebhookfailed'] = 'Webhook delivery failed for attempt {$a->attemptid} (HTTP {$a->code}): {$a->error}. The task will be retried on the next cron run.';
$string['errorwebhooknotgraded'] = 'Attempt {$a->attemptid} is still in state "{$a->state}", so its grades are not final yet. Since Moodle 5.0 the submit and the grading of an attempt happen in two separate transactions. The task will be retried on the next cron run.';

// Privacy API.
$string['privacy:metadata:local_quiz_tools_focus'] = 'Number of times a student left the quiz tab during an attempt.';
$string['privacy:metadata:local_quiz_tools_focus:attemptid'] = 'The quiz attempt the events belong to.';
$string['privacy:metadata:local_quiz_tools_focus:focus_losses'] = 'How many focus-loss events were recorded.';
$string['privacy:metadata:local_quiz_tools_focus:timecreated'] = 'When the first focus-loss event was recorded.';
$string['privacy:metadata:geminiapi'] = 'Essay question text and student answers are sent to the Google Gemini API to obtain a grading suggestion.';
$string['privacy:metadata:geminiapi:questiontext'] = 'The text of the essay question being graded.';
$string['privacy:metadata:geminiapi:responsetext'] = 'The answer written by the student.';
$string['privacy:path:focus'] = 'Focus loss tracking';
