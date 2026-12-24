<?php
// This file is part of the mod_coursecertificate plugin for Moodle - http://moodle.org/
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

namespace mod_coursecertificate;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filestorage/file_system.php');
require_once($CFG->libdir . '/filestorage/file_system_filedir.php');

/**
 * A file system that cannot store the first certificate handed to it, as a full disk could not.
 *
 * Use with $CFG->alternative_file_system_class and get_file_storage(true).
 *
 * @package    mod_coursecertificate
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class failing_file_system extends \file_system_filedir {
    /** @var int how many certificates are still to fail */
    public static int $failures = 0;

    #[\Override]
    public function add_file_from_string($content) {
        if (self::$failures > 0 && str_starts_with($content, '%PDF')) {
            self::$failures--;
            throw new \moodle_exception('storedfileproblem', 'error', '', 'disk full');
        }
        return parent::add_file_from_string($content);
    }
}
