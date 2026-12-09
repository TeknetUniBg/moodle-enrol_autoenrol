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

use enrol_autoenrol\local\profile_matcher;

/**
 * Evaluates autoenrol filter rules for one user with the profile loaded only once.
 *
 * During the login sync the core availability API evaluates every user profile
 * condition with its own database query (the user is not yet the current user),
 * and builds course modinfo for every instance. For rules made only of profile
 * conditions combined with and/or/not groups this class gives the same result
 * from data loaded once per user. Any other rule (other condition types, unknown
 * structure) is not handled here: evaluate() returns null and the caller falls
 * back to the core availability API, so the result never changes.
 *
 * @package enrol_autoenrol
 * @copyright 2026 Teknet
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rule_evaluator {
    /** @var int User id */
    protected $userid;

    /** @var \stdClass|null User record, loaded on first use */
    protected $user = null;

    /** @var array|null Custom profile field data of the user, by field id */
    protected $customdata = null;

    /**
     * Constructor.
     *
     * @param int $userid User id
     */
    public function __construct(int $userid) {
        $this->userid = $userid;
    }

    /**
     * Evaluates a filter rule.
     *
     * @param string|null $json Availability JSON of the instance (customtext2)
     * @return bool|null True or false when the rule could be evaluated here,
     *                   null when the caller must use the core availability API
     */
    public function evaluate(?string $json): ?bool {
        if ($json === null || $json === '') {
            return null;
        }
        if (isguestuser($this->userid) || !self::profile_condition_enabled()) {
            return null;
        }
        $structure = json_decode($json);
        if (!is_object($structure) || !property_exists($structure, 'c') || !self::valid_root($structure)) {
            return null;
        }
        try {
            return $this->evaluate_tree($structure, false);
        } catch (unsupported_rule_exception $e) {
            return null;
        }
    }

    /**
     * The core ignores the conditions of a disabled availability plugin: leave such rules to the core.
     *
     * @return bool
     */
    protected static function profile_condition_enabled(): bool {
        static $enabled = null;
        if ($enabled === null) {
            $plugins = \core_plugin_manager::instance()->get_enabled_plugins('availability');
            $enabled = is_array($plugins) && array_key_exists('profile', $plugins);
        }
        return $enabled;
    }

    /**
     * Show options of the root group, checked as \core_availability\tree does.
     *
     * An invalid root makes the core refuse the rule: such rules are left to the core.
     *
     * @param \stdClass $root Root structure
     * @return bool
     */
    protected static function valid_root(\stdClass $root): bool {
        if (!isset($root->op) || !isset($root->c) || !is_array($root->c)) {
            return false;
        }
        if ($root->op === '&' || $root->op === '!|') {
            if (!isset($root->showc) || !is_array($root->showc) || count($root->showc) != count($root->c)) {
                return false;
            }
            foreach ($root->showc as $value) {
                if (!is_bool($value)) {
                    return false;
                }
            }
        } else if ($root->op === '|' || $root->op === '!&') {
            if (!isset($root->show) || !is_bool($root->show)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Evaluates a group of conditions like \core_availability\tree::check_available().
     *
     * @param \stdClass $tree Group structure
     * @param bool $not True when the group is inside a negation
     * @return bool
     * @throws unsupported_rule_exception
     */
    protected function evaluate_tree(\stdClass $tree, bool $not): bool {
        if (!isset($tree->op) || !isset($tree->c) || !is_array($tree->c)) {
            throw new unsupported_rule_exception();
        }
        switch ($tree->op) {
            case '&':
                $negative = false;
                $andoperator = true;
                break;
            case '|':
                $negative = false;
                $andoperator = false;
                break;
            case '!&':
                $negative = true;
                $andoperator = true;
                break;
            case '!|':
                $negative = true;
                $andoperator = false;
                break;
            default:
                throw new unsupported_rule_exception();
        }
        $innernot = $negative ? !$not : $not;
        if ($innernot) {
            $andoperator = !$andoperator;
        }

        if (empty($tree->c)) {
            return true;
        }

        $allow = $andoperator;
        foreach ($tree->c as $child) {
            if (!is_object($child)) {
                throw new unsupported_rule_exception();
            }
            if (property_exists($child, 'c')) {
                $childyes = $this->evaluate_tree($child, $innernot);
            } else {
                $childyes = $this->evaluate_condition($child, $innernot);
            }
            if ($andoperator && !$childyes) {
                // The core keeps looping only to collect messages: the result is decided.
                return false;
            } else if (!$andoperator && $childyes) {
                return true;
            }
        }
        return $allow;
    }

    /**
     * Evaluates a single condition like \availability_profile\condition::is_available().
     *
     * @param \stdClass $condition Condition structure
     * @param bool $not True when the condition is negated
     * @return bool
     * @throws unsupported_rule_exception
     */
    protected function evaluate_condition(\stdClass $condition, bool $not): bool {
        if (!isset($condition->type) || $condition->type !== 'profile') {
            throw new unsupported_rule_exception();
        }

        $operators = ['contains', 'doesnotcontain', 'isequalto', 'startswith', 'endswith', 'isempty', 'isnotempty'];
        if (!isset($condition->op) || !in_array($condition->op, $operators, true)) {
            throw new unsupported_rule_exception();
        }
        $value = '';
        if ($condition->op === 'isempty' || $condition->op === 'isnotempty') {
            if (isset($condition->v)) {
                throw new unsupported_rule_exception();
            }
        } else {
            if (!isset($condition->v) || !is_string($condition->v)) {
                throw new unsupported_rule_exception();
            }
            $value = $condition->v;
        }

        $hassf = property_exists($condition, 'sf');
        $hascf = property_exists($condition, 'cf');
        if ($hassf === $hascf) {
            throw new unsupported_rule_exception();
        }
        if ($hassf) {
            if (!is_string($condition->sf)) {
                throw new unsupported_rule_exception();
            }
            $uservalue = $this->get_standard_field($condition->sf);
        } else {
            if (!is_string($condition->cf)) {
                throw new unsupported_rule_exception();
            }
            $uservalue = $this->get_custom_field($condition->cf);
        }

        $allow = profile_matcher::field_condition_met($condition->op, $uservalue, $value);
        return $not ? !$allow : $allow;
    }

    /**
     * Value of a standard user field, as the core condition reads it for another user.
     *
     * @param string $field Field name
     * @return string|false False when the field is not one the core condition accepts
     */
    protected function get_standard_field(string $field) {
        global $DB;

        if (!array_key_exists($field, profile_matcher::standard_fields())) {
            return false;
        }
        if ($this->user === null) {
            $this->user = $DB->get_record('user', ['id' => $this->userid], '*', MUST_EXIST);
        }
        return $this->user->{$field};
    }

    /**
     * Value of a custom profile field, as the core condition reads it for another user.
     *
     * @param string $shortname Field short name
     * @return string|false False when the field does not exist or cannot be tested
     */
    protected function get_custom_field(string $shortname) {
        global $DB;

        $fields = profile_matcher::custom_fields();
        if (!array_key_exists($shortname, $fields)) {
            return false;
        }
        if ($this->customdata === null) {
            $this->customdata = $DB->get_records_menu('user_info_data', ['userid' => $this->userid], '', 'fieldid, data');
        }
        $field = $fields[$shortname];
        if (array_key_exists($field->id, $this->customdata)) {
            return $this->customdata[$field->id];
        }
        return $field->defaultdata;
    }
}
