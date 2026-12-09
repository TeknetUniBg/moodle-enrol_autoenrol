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
 * Fast rule evaluation gives the same result as the core availability API.
 *
 * @package    enrol_autoenrol
 * @copyright  2026 Teknet
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace enrol_autoenrol;

/**
 * Tests of rule_evaluator and of the login sync that uses it.
 *
 * @covers \enrol_autoenrol\rule_evaluator
 * @covers \enrol_autoenrol\sync_cache
 * @covers \enrol_autoenrol_plugin::sync_user_enrolments
 */
final class rule_evaluator_test extends \advanced_testcase {
    /** @var \stdClass Course */
    private $course;

    /** @var \stdClass[] Users by label */
    private $users = [];

    public function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        set_config('enrol_plugins_enabled', 'autoenrol');
        set_config('loginenrol', 1, 'enrol_autoenrol');

        $generator = $this->getDataGenerator();
        $generator->create_custom_profile_field([
            'shortname' => 'corsolaurea', 'name' => 'Degree', 'datatype' => 'text',
        ]);
        $generator->create_custom_profile_field([
            'shortname' => 'corsoanno', 'name' => 'Year', 'datatype' => 'text', 'defaultdata' => '1',
        ]);
        \availability_profile\condition::wipe_static_cache();

        $this->course = $generator->create_course();
        $this->users['student'] = $generator->create_user([
            'email' => 'student1@studenti.example.org', 'department' => 'ING',
            'profile_field_corsolaurea' => '61-270', 'profile_field_corsoanno' => '2',
        ]);
        $this->users['staff'] = $generator->create_user([
            'email' => 'teacher1@example.org', 'department' => '',
        ]);
        // No data for corsoanno: the default value is used.
        $this->users['nodata'] = $generator->create_user([
            'email' => 'student2@studenti.example.org', 'profile_field_corsolaurea' => '37-270',
        ]);
        $DB->delete_records('user_info_data', [
            'userid' => $this->users['nodata']->id,
            'fieldid' => $DB->get_field('user_info_field', 'id', ['shortname' => 'corsoanno']),
        ]);
    }

    /**
     * Rules to compare with the core.
     *
     * @return array
     */
    public static function rule_provider(): array {
        $cf = function(string $field, string $op, ?string $value = null): array {
            $c = ['type' => 'profile', 'cf' => $field, 'op' => $op];
            if ($value !== null) {
                $c['v'] = $value;
            }
            return $c;
        };
        $sf = function(string $field, string $op, ?string $value = null): array {
            $c = ['type' => 'profile', 'sf' => $field, 'op' => $op];
            if ($value !== null) {
                $c['v'] = $value;
            }
            return $c;
        };
        // Root groups need showc (and, not or) or show (or, not and), as the editor saves them.
        $tree = function(string $op, array $children): array {
            if ($op === '|' || $op === '!&') {
                return ['op' => $op, 'c' => $children, 'show' => true];
            }
            return ['op' => $op, 'c' => $children, 'showc' => array_fill(0, count($children), true)];
        };
        $rules = [
            'equal' => $tree('&', [$cf('corsolaurea', 'isequalto', '61-270')]),
            'and' => $tree('&', [$cf('corsolaurea', 'isequalto', '61-270'), $cf('corsoanno', 'isequalto', '2')]),
            'or' => $tree('|', [$cf('corsolaurea', 'isequalto', '61-270'), $cf('corsolaurea', 'isequalto', '37-270')]),
            'not and' => $tree('!&', [$cf('corsolaurea', 'isequalto', '61-270'), $sf('department', 'isequalto', 'ING')]),
            'not or' => $tree('!|', [$sf('email', 'endswith', '@example.org'), $cf('corsoanno', 'isequalto', '1')]),
            'default value' => $tree('&', [$cf('corsoanno', 'isequalto', '1')]),
            'email domain' => $tree('&', [$sf('email', 'endswith', '@studenti.example.org')]),
            'contains' => $tree('&', [$sf('email', 'contains', 'student')]),
            'does not contain' => $tree('&', [$sf('email', 'doesnotcontain', 'student')]),
            'starts with' => $tree('&', [$cf('corsolaurea', 'startswith', '61')]),
            'empty' => $tree('&', [$sf('department', 'isempty')]),
            'not empty' => $tree('&', [$cf('corsolaurea', 'isnotempty')]),
            'unknown field' => $tree('&', [$cf('missingfield', 'isequalto', 'x')]),
            'nested' => $tree('|', [
                $tree('&', [$cf('corsolaurea', 'isequalto', '61-270'), $cf('corsoanno', 'isequalto', '2')]),
                $tree('!&', [$sf('email', 'endswith', '@studenti.example.org')]),
            ]),
            'empty group' => $tree('&', []),
        ];
        $cases = [];
        foreach ($rules as $name => $rule) {
            $cases[$name] = [json_encode($rule)];
        }
        return $cases;
    }

    /**
     * The fast evaluation gives the same result as the core for every user.
     *
     * @dataProvider rule_provider
     * @param string $json Rule
     */
    public function test_same_result_as_core(string $json): void {
        $instance = $this->add_instance($json);
        foreach ($this->users as $label => $user) {
            $info = new filter_info($instance);
            $information = '';
            $core = $info->is_available($information, false, $user->id);
            $fast = (new rule_evaluator($user->id))->evaluate($json);
            $this->assertSame($core, $fast, "User {$label}");
        }
    }

    /**
     * Rules with other condition types are left to the core.
     */
    public function test_other_condition_types_fall_back(): void {
        $json = json_encode(['op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => time()]], 'showc' => [true]]);
        $this->assertNull((new rule_evaluator($this->users['student']->id))->evaluate($json));
        $this->assertNull((new rule_evaluator($this->users['student']->id))->evaluate('not json'));
        // Invalid root (an "or" group needs show, not showc): the core refuses it.
        $invalid = json_encode(['op' => '|', 'c' => [
            ['type' => 'profile', 'cf' => 'corsolaurea', 'op' => 'isequalto', 'v' => '61-270'],
        ], 'showc' => [true]]);
        $this->assertNull((new rule_evaluator($this->users['student']->id))->evaluate($invalid));
    }

    /**
     * The login sync enrols in every matching instance of the same course and skips the others.
     */
    public function test_login_sync_enrols_like_before(): void {
        global $DB;

        $match = $this->add_instance(json_encode(['op' => '&', 'c' => [
            ['type' => 'profile', 'cf' => 'corsolaurea', 'op' => 'isequalto', 'v' => '61-270'],
        ], 'showc' => [true]]));
        $nomatch = $this->add_instance(json_encode(['op' => '&', 'c' => [
            ['type' => 'profile', 'cf' => 'corsolaurea', 'op' => 'isequalto', 'v' => '00-000'],
        ], 'showc' => [true]]));

        $student = $this->users['student'];
        enrol_get_plugin('autoenrol')->sync_user_enrolments($student);

        $this->assertTrue($DB->record_exists('user_enrolments', ['enrolid' => $match->id, 'userid' => $student->id]));
        $this->assertFalse($DB->record_exists('user_enrolments', ['enrolid' => $nomatch->id, 'userid' => $student->id]));
        $this->assertTrue(is_enrolled(\context_course::instance($this->course->id), $student));
    }

    /**
     * With "Always enrol" off, a second instance of the same course does not enrol again.
     */
    public function test_login_sync_does_not_enrol_twice_in_course(): void {
        global $DB;

        $rule = json_encode(['op' => '&', 'c' => [
            ['type' => 'profile', 'sf' => 'email', 'op' => 'endswith', 'v' => '@studenti.example.org'],
        ], 'showc' => [true]]);
        $first = $this->add_instance($rule);
        $second = $this->add_instance($rule);

        $student = $this->users['student'];
        enrol_get_plugin('autoenrol')->sync_user_enrolments($student);

        $count = $DB->count_records_select('user_enrolments', 'userid = ? AND enrolid IN (?, ?)',
            [$student->id, $first->id, $second->id]);
        $this->assertEquals(1, $count);
    }

    /**
     * Adds a login instance with the given rule.
     *
     * @param string $json Rule
     * @return \stdClass Instance record
     */
    private function add_instance(string $json): \stdClass {
        global $DB;

        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        $id = enrol_get_plugin('autoenrol')->add_instance($this->course, [
            'status' => ENROL_INSTANCE_ENABLED,
            'roleid' => $studentrole->id,
            'customint1' => 1,
            'customint4' => 1,
            'customint8' => 0,
            'customtext2' => $json,
        ]);
        return $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
    }
}
