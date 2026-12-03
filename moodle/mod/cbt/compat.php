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
 * Cross-version compatibility shim for mod_cbt (Moodle 3.9.18+ through Moodle 5.x).
 *
 * Moodle 4.2+ introduced the core_external\* namespace. On Moodle 3.9 - 4.1, these classes
 * live in the global namespace via lib/externallib.php. This shim aliases the legacy global
 * classes to core_external\* only when native core_external\external_api is unavailable.
 *
 * @package    mod_cbt
 * @copyright  2026 Aksaventra
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if (!class_exists('\core_external\external_api')) {
    global $CFG;
    if (!class_exists('\external_api') && isset($CFG->libdir) && file_exists($CFG->libdir . '/externallib.php')) {
        require_once($CFG->libdir . '/externallib.php');
    }

    $modcbt_external_aliases = [
        'external_api'                 => 'core_external\\external_api',
        'external_function_parameters' => 'core_external\\external_function_parameters',
        'external_single_structure'    => 'core_external\\external_single_structure',
        'external_multiple_structure'  => 'core_external\\external_multiple_structure',
        'external_value'               => 'core_external\\external_value',
    ];

    foreach ($modcbt_external_aliases as $legacyclass => $modernclass) {
        if (!class_exists($modernclass) && class_exists($legacyclass)) {
            class_alias($legacyclass, $modernclass);
        }
    }
}
