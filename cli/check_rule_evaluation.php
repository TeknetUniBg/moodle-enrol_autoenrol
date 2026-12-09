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
 * Read only check of the fast rule evaluation used by the login sync.
 *
 * 1. Equivalence: for the active instances with a rule and a sample of users,
 *    compares the core availability API with enrol_autoenrol\rule_evaluator.
 * 2. Cost: for one user, runs the checks of the login sync with the old and the
 *    new code path (no enrolment is made) and counts database queries and time.
 *
 * The output shows only ids and counts.
 *
 * @package    enrol_autoenrol
 * @copyright  2026 Teknet
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    [
        'help' => false,
        'users' => 50,
        'userid' => 0,
    ],
    [
        'h' => 'help',
    ]
);

if ($unrecognized) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognized)));
}

if ($options['help']) {
    echo "Read only check of the fast rule evaluation of enrol_autoenrol.

Options:
--users=N     Number of recently active users to compare (default 50, 0 = no comparison)
--userid=ID   User for the cost measure of the login sync checks (default: none)
-h, --help    Print out this help

Example:
\$ sudo -u www-data /usr/bin/php enrol/autoenrol/cli/check_rule_evaluation.php --users=100 --userid=1234
";
    exit(0);
}

$plugin = enrol_get_plugin('autoenrol');
$checkrule = new ReflectionMethod($plugin, 'check_rule');
$checkrule->setAccessible(true);

$instances = $DB->get_records('enrol', ['enrol' => 'autoenrol', 'status' => ENROL_INSTANCE_ENABLED], 'id');

// 1. Equivalence.
$withrule = array_filter($instances, function($instance) {
    return !empty($instance->customtext2);
});
// Note: a limit of 0 means "no limit" for the DML API, so --users=0 must skip the comparison.
$userids = [];
if ((int)$options['users'] > 0) {
    $userids = $DB->get_fieldset_sql(
        "SELECT id FROM {user} WHERE deleted = 0 AND suspended = 0 AND id > 2 ORDER BY lastaccess DESC",
        [], 0, (int)$options['users']);
}

$compared = 0;
$same = 0;
$fallback = [];
$differences = [];
foreach ($userids as $index => $userid) {
    if ($index % 10 == 0) {
        fwrite(STDERR, "Users compared: {$index}/" . count($userids) . "\n");
    }
    $evaluator = new \enrol_autoenrol\rule_evaluator((int)$userid);
    foreach ($withrule as $instance) {
        $fast = $evaluator->evaluate($instance->customtext2);
        if ($fast === null) {
            $fallback[$instance->id] = true;
            continue;
        }
        $info = new \enrol_autoenrol\filter_info($instance);
        $information = '';
        $core = $info->is_available($information, false, $userid);
        $compared++;
        if ($core === $fast) {
            $same++;
        } else {
            $differences[] = "instance {$instance->id} user {$userid}: core " . ($core ? 'yes' : 'no') .
                ', fast ' . ($fast ? 'yes' : 'no');
        }
    }
}

cli_heading('Equivalence');
echo 'Active instances with a rule: ' . count($withrule) . "\n";
echo 'Users compared: ' . count($userids) . "\n";
echo "Comparisons: {$compared}, same result: {$same}, different: " . count($differences) . "\n";
echo 'Instances left to the core API (other condition types): ' .
    (empty($fallback) ? 'none' : implode(', ', array_keys($fallback))) . "\n";
foreach ($differences as $line) {
    echo "  {$line}\n";
}

// 2. Cost for one user.
if (!empty($options['userid'])) {
    $user = $DB->get_record('user', ['id' => (int)$options['userid'], 'deleted' => 0], '*', MUST_EXIST);
    $userenrolments = $DB->get_records('user_enrolments', ['userid' => $user->id]);
    $loginenrol = $plugin->get_config('loginenrol');

    /**
     * Runs the checks of the login sync without enrolling anybody.
     *
     * @param bool $usecache New code path when true
     * @return array [queries, seconds, results]
     */
    $run = function(bool $usecache) use ($DB, $plugin, $checkrule, $instances, $user, $userenrolments, $loginenrol) {
        $cache = $usecache ? new \enrol_autoenrol\sync_cache($user->id, $userenrolments) : null;
        $enrolids = [];
        foreach ($userenrolments as $ue) {
            $enrolids[$ue->enrolid] = true;
        }
        $results = [];
        $queries = $DB->perf_get_reads() + $DB->perf_get_writes();
        $start = microtime(true);
        foreach ($instances as $instance) {
            $found = isset($enrolids[$instance->id]);
            if (!$found && $loginenrol && $instance->customint1 == 1) {
                $results[$instance->id] = $plugin->enrol_allowed($instance, $user, $cache);
            } else if ($found) {
                $results[$instance->id] = $checkrule->invoke($plugin, $instance, $user, $cache);
            }
        }
        $seconds = microtime(true) - $start;
        $queries = $DB->perf_get_reads() + $DB->perf_get_writes() - $queries;
        return [$queries, $seconds, $results];
    };

    // A first run fills the caches of the core (contexts, modinfo), then both paths are measured.
    $run(false);
    [$oldq, $olds, $oldr] = $run(false);
    [$newq, $news, $newr] = $run(true);

    cli_heading('Cost of the login sync checks for user ' . $user->id);
    echo 'Instances checked: ' . count($oldr) . "\n";
    printf("Old code: %d queries, %.3f s\n", $oldq, $olds);
    printf("New code: %d queries, %.3f s\n", $newq, $news);
    echo 'Same results: ' . ($oldr === $newr ? 'yes' : 'NO') . "\n";
    foreach ($oldr as $id => $result) {
        if ($newr[$id] !== $result) {
            echo "  instance {$id}: old " . ($result ? 'yes' : 'no') . ', new ' . ($newr[$id] ? 'yes' : 'no') . "\n";
        }
    }
}
