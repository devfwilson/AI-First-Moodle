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
 * English strings for quizaccess_gracepenalty.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Grace period penalty';

// Quiz settings form.
$string['gracepenalty_enabled'] = 'Penalised extension after the time limit';
$string['gracepenalty_enabled_help'] = 'If enabled, the attempt is **not** closed when the time limit runs out. The student gets an extra window in which they can **carry on answering**, and whatever they submit in that window is graded with a percentage deducted.

If the extension also runs out, the attempt is **submitted automatically** with the penalty applied — it is never abandoned.

This replaces Moodle\'s native grace period, which only lets the student press *Submit* and abandons the attempt if they do not.

Requires a time limit, and **How to handle overdue attempts** set to *Attempts must be submitted before time expires* (`autosubmit`).';
$string['gracepenalty_graceperiod'] = 'Penalised extension';
$string['gracepenalty_graceperiod_help'] = 'How long the student may keep working after the time limit runs out. During this window they can still answer questions; anything submitted in it is penalised. When it expires, the attempt is submitted automatically.

This is the plugin\'s own setting. It is not Moodle\'s native "Grace period", which behaves differently.';
$string['gracepenalty_penaltypercent'] = 'Penalty (%)';
$string['gracepenalty_penaltypercent_help'] = 'Percentage deducted from the grade of the attempt.

In *Fixed* mode it is deducted once, whatever the delay. In *Progressive* mode it is deducted for every started minute of delay, up to the maximum penalty.';
$string['gracepenalty_penaltymode'] = 'Penalty mode';
$string['gracepenalty_penaltymode_help'] = '* **Fixed**: the same deduction whether the student runs 5 seconds or 5 minutes over.
* **Progressive**: the penalty accumulates for every started minute over the limit, capped by the maximum penalty.';
$string['gracepenalty_maxpenalty'] = 'Maximum penalty (%)';
$string['gracepenalty_maxpenalty_help'] = 'Upper limit of the accumulated deduction in progressive mode. 100 means the attempt can drop to zero.';

$string['modefixed'] = 'Fixed: deduct once';
$string['modeprogressive'] = 'Progressive: deduct per started minute over the limit';

// Form validation.
$string['errornotimelimit'] = 'There is nothing to extend: set a time limit for this quiz first.';
$string['errorneedsautosubmit'] = 'Set "How to handle overdue attempts" to "Attempts must be submitted before time expires, or they are not counted". That is the only mode in which Moodle closes an expired attempt by submitting it, which is what makes the late attempt still count. The native grace period would add a second window on top of this one.';
$string['errorgraceperiodzero'] = 'The extension is zero, so it would never apply. Set a duration or turn the penalty off.';
$string['errorpercentrange'] = 'Enter a number between 0 and 100.';

// Description shown on the quiz view page, before starting.
$string['descriptionfixed'] = 'When your time runs out you may carry on answering for a further {$a->graceperiod}, but <strong>{$a->penalty}% will be deducted</strong> from the grade of the attempt. When that extension ends, the attempt is submitted automatically with the penalty applied.';
$string['descriptionprogressive'] = 'When your time runs out you may carry on answering for a further {$a->graceperiod}, but <strong>{$a->penalty}% is deducted for every started minute over the limit</strong>, up to {$a->maxpenalty}%. When the extension ends, the attempt is submitted automatically with the penalty applied.';
$string['descriptionmisconfigured'] = 'The penalised extension is enabled on this quiz, but "How to handle overdue attempts" is not set to automatic submission, so the attempt will not be submitted when the extension ends. Only teachers see this message.';
$string['preflightnotice'] = 'When the time limit runs out you will still be able to answer for a further {$a->graceperiod}, with a {$a->penalty}% deduction on the grade of this attempt.';

// Notice while the attempt is still open, inside the extension.
$string['ingracewarning'] = 'Your time limit ran out {$a->late} ago. You can carry on answering for another {$a->left}, but <strong>{$a->penalty}% will be deducted</strong> from the grade of this attempt. When that time is up, the attempt is submitted automatically.';
$string['ingracewarningprogressive'] = 'Your time limit ran out {$a->late} ago. You can carry on answering for another {$a->left}, but <strong>{$a->penalty}% is deducted for every started minute over the limit</strong>. When that time is up, the attempt is submitted automatically.';

// Notice during the attempt, BEFORE the extension starts. A penalty has to be
// announced before it can be charged, not only once it is already running.
$string['beforegracenotice'] = 'You have <strong>{$a->left}</strong> of normal time left. When it runs out you can carry on answering for another {$a->graceperiod}, but with a <strong>{$a->penalty}% deduction</strong> from the grade of this attempt.';
$string['beforegracenoticeprogressive'] = 'You have <strong>{$a->left}</strong> of normal time left. When it runs out you can carry on answering for another {$a->graceperiod}, but <strong>{$a->penalty}% is deducted for every started minute</strong> over the limit.';

// Live notice strings (grace_notice AMD module). The {$a->left} token is
// replaced by JavaScript on every tick, without re-fetching the string.
$string['livenormal'] = 'Normal time left: <strong>{$a->left}</strong>. After that the {$a->graceperiod} extension starts, with a {$a->penalty}% deduction.';
$string['livenormalprogressive'] = 'Normal time left: <strong>{$a->left}</strong>. After that the {$a->graceperiod} extension starts, deducting {$a->penalty}% for every started minute.';
$string['livegrace'] = 'PENALISED EXTENSION. You can carry on answering for another <strong>{$a->left}</strong>, but this attempt will now lose <strong>{$a->penalty}%</strong> of its grade. At zero it is submitted automatically.';
$string['livegraceprogressive'] = 'PENALISED EXTENSION. You can carry on answering for another <strong>{$a->left}</strong>; the deduction grows by <strong>{$a->penalty}% for every started minute</strong>. At zero it is submitted automatically.';
$string['livesubmitting'] = 'The extension is over. The attempt is being submitted automatically with the penalty applied.';
$string['livetimerflag'] = 'Extension -{$a->penalty}%';

// Notice on the review page (after submitting).
$string['reviewnotice'] = 'This attempt ran {$a->late} over its time limit, inside the penalised extension. A penalty of <strong>{$a->penalty}%</strong> was applied to its grade.';
$string['reviewnoticewithgrades'] = 'This attempt ran {$a->late} over its time limit, inside the penalised extension. Grade before the penalty: <strong>{$a->rawgrade}</strong> out of {$a->maxgrade}. Penalty applied: <strong>{$a->penalty}%</strong>. Final grade: <strong>{$a->finalgrade}</strong> out of {$a->maxgrade}. This is the grade recorded in the gradebook.';

// Submitted late, but the quiz is awaiting manual grading: there is no grade
// to deduct from yet. Staying silent until the teacher marks it would leave
// the student unaware that the submission is already going to cost them.
$string['reviewnoticepending'] = 'This attempt ran {$a->late} over its time limit, inside the penalised extension. A <strong>{$a->penalty}%</strong> penalty will be applied as soon as the questions that need manual grading (essays, for example) have been marked.';

// Site settings.
$string['settingdefaultenabled'] = 'Enabled by default';
$string['settingdefaultenabled_desc'] = 'Value the penalty takes when a teacher creates a new quiz. It is only a default: the teacher can always change it. Off by default, because a plugin that lowers grades should never switch itself on.';
$string['settingdefaultgraceperiod'] = 'Default extension';
$string['settingdefaultgraceperiod_desc'] = 'How long students may keep answering after the time limit, suggested in new quizzes.';
$string['settingdefaultpenalty'] = 'Default penalty (%)';
$string['settingdefaultpenalty_desc'] = 'Percentage suggested in new quizzes. The brief asks for 10%.';
$string['settingdefaultmode'] = 'Default mode';
$string['settingdefaultmode_desc'] = 'Whether the deduction is applied once or accumulates per minute over the limit.';
$string['settingdefaultmaxpenalty'] = 'Default maximum penalty (%)';
$string['settingdefaultmaxpenalty_desc'] = 'Cap for the accumulated deduction in progressive mode.';
$string['settingtolerance'] = 'Tolerance (seconds)';
$string['settingtolerance_desc'] = 'A submission that lands within this many seconds of the time limit counts as on time. It absorbs the real latency between the timer firing and PHP writing the finish time; without it, a student could be penalised for one second of network delay.';
$string['settingshownotice'] = 'Show the breakdown to the student';
$string['settingshownotice_desc'] = 'Displays the warning while the attempt is inside the extension and the raw grade / penalty / final grade breakdown on the review page. Recommended: because the penalty is applied to the attempt grade, the sum of the individual question marks no longer matches the total, and without the breakdown the difference is unexplained.';

// Events.
$string['eventpenaltyapplied'] = 'Grace period penalty applied';

// Privacy.
$string['privacy:metadata:quizaccess_gracepenalty_att'] = 'Record of the penalty applied to a quiz attempt submitted during the grace period.';
$string['privacy:metadata:quizaccess_gracepenalty_att:attemptid'] = 'The quiz attempt the penalty was applied to.';
$string['privacy:metadata:quizaccess_gracepenalty_att:becameoverdue'] = 'The time at which the attempt ran out of time and entered the grace period.';
$string['privacy:metadata:quizaccess_gracepenalty_att:secondslate'] = 'How many seconds after its deadline the attempt was submitted.';
$string['privacy:metadata:quizaccess_gracepenalty_att:penaltypercent'] = 'The percentage deducted from the grade of the attempt.';
$string['privacy:metadata:quizaccess_gracepenalty_att:rawsumgrades'] = 'The grade of the attempt before the penalty.';
$string['privacy:metadata:quizaccess_gracepenalty_att:penalizedsumgrades'] = 'The grade of the attempt after the penalty.';
$string['privacy:metadata:quizaccess_gracepenalty_att:timeapplied'] = 'The time at which the penalty was last applied.';
$string['privacy:metadata:quizaccess_gracepenalty_att:userid'] = 'The user whose attempt was penalised.';
