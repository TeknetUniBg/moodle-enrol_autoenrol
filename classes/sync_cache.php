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

namespace enrol_autoenrol;

/**
 * Data of one user loaded once during sync_user_enrolments().
 *
 * Without it every autoenrol instance of the site costs some queries at each
 * login (existing enrolment, is_enrolled(), rule evaluation). The cache keeps
 * the same answers and is updated when the sync enrols the user.
 *
 * @package enrol_autoenrol
 * @copyright 2026 Teknet
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_cache {
    /** @var int User id */
    protected $userid;

    /** @var array Enrol instance ids the user has an enrolment in, as keys */
    protected $enrolids = [];

    /** @var array|null Course ids the user has any enrolment in, as keys; loaded on first use */
    protected $courseids = null;

    /** @var rule_evaluator|null */
    protected $evaluator = null;

    /**
     * Constructor.
     *
     * @param int $userid User id
     * @param array $userenrolments Records of user_enrolments of the user, already loaded by the caller
     */
    public function __construct(int $userid, array $userenrolments) {
        $this->userid = $userid;
        foreach ($userenrolments as $userenrolment) {
            $this->enrolids[$userenrolment->enrolid] = true;
        }
    }

    /**
     * Does the user have an enrolment in this enrol instance?
     *
     * @param int $enrolid Enrol instance id
     * @return bool
     */
    public function has_enrolment(int $enrolid): bool {
        return isset($this->enrolids[$enrolid]);
    }

    /**
     * Same answer as is_enrolled($coursecontext, $user) with the default arguments:
     * any enrolment in the course counts, even suspended or in a disabled instance.
     *
     * @param int $courseid Course id
     * @return bool
     */
    public function is_enrolled_in_course(int $courseid): bool {
        global $DB;

        if (empty($this->userid) || isguestuser($this->userid)) {
            return false;
        }
        if ($courseid == SITEID) {
            // Everybody participates on frontpage.
            return true;
        }
        if ($this->courseids === null) {
            $sql = "SELECT DISTINCT e.courseid
                      FROM {user_enrolments} ue
                      JOIN {enrol} e ON e.id = ue.enrolid
                      JOIN {user} u ON u.id = ue.userid
                     WHERE ue.userid = :userid AND u.deleted = 0";
            $this->courseids = array_fill_keys($DB->get_fieldset_sql($sql, ['userid' => $this->userid]), true);
        }
        return isset($this->courseids[$courseid]);
    }

    /**
     * Records an enrolment made during the sync, so the next instances see it.
     *
     * @param int $enrolid Enrol instance id
     * @param int $courseid Course id of the instance
     */
    public function add_enrolment(int $enrolid, int $courseid): void {
        $this->enrolids[$enrolid] = true;
        if ($this->courseids !== null) {
            $this->courseids[$courseid] = true;
        }
    }

    /**
     * Rule evaluator of the user, created on first use.
     *
     * @return rule_evaluator
     */
    public function get_rule_evaluator(): rule_evaluator {
        if ($this->evaluator === null) {
            $this->evaluator = new rule_evaluator($this->userid);
        }
        return $this->evaluator;
    }
}
