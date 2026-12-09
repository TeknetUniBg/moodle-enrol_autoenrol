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

namespace enrol_autoenrol\local;

/**
 * Gives access to the comparison logic of the core user profile availability condition.
 *
 * The class is never instantiated: it only exposes the protected static helpers of
 * \availability_profile\condition, so that the rule evaluator compares values exactly
 * as the core condition does.
 *
 * @package enrol_autoenrol
 * @copyright 2026 Teknet
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class profile_matcher extends \availability_profile\condition {
    /**
     * Same result as the core condition for a single comparison.
     *
     * @param string $operator Condition operator (isequalto, contains, ...)
     * @param string|false $uservalue Value of the user field, false when it does not exist
     * @param string $value Value of the condition
     * @return bool
     */
    public static function field_condition_met(string $operator, $uservalue, string $value): bool {
        return self::is_field_condition_met($operator, $uservalue, $value);
    }

    /**
     * Standard user fields accepted by the core condition.
     *
     * @return array Field names as keys
     */
    public static function standard_fields(): array {
        return self::get_standard_profile_fields();
    }

    /**
     * Custom profile fields the core condition can test, by short name (cached per request by the core).
     *
     * @return array
     */
    public static function custom_fields(): array {
        return self::get_custom_profile_fields();
    }
}
