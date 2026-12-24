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

/**
 * Issue certificates scheduled task.
 *
 * @package     mod_coursecertificate
 * @copyright   2020 Mikel Martín <mikel@moodle.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_coursecertificate\task;

use context_module;
use mod_coursecertificate\helper;
use tool_certificate\certificate;

/**
 * Issue certificates scheduled task class.
 *
 * @package     mod_coursecertificate
 * @copyright   2020 Mikel Martín <mikel@moodle.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class issue_certificates_task extends \core\task\scheduled_task {
    /**
     * Get a descriptive name for this task.
     *
     * @return string
     * @uses \tool_certificate\template
     */
    public function get_name() {
        return get_string('taskissuecertificates', 'coursecertificate');
    }

    /**
     * Execute.
     *
     * What fails is traced and the rest goes on: one certificate that cannot be drawn must not hold back the other
     * courses. The run then ends as failed, so that core records it. A certificate that failed before it was recorded is
     * issued by a later run; one that failed afterwards is finished by {@see finish_issue_task}.
     *
     * @throws \moodle_exception when something failed
     */
    public function execute() {
        $failed = 0;
        foreach ($this->get_coursecertificates() as $coursecertificate) {
            try {
                $failed += $this->issue_certificates($coursecertificate);
            } catch (\Throwable $e) {
                $failed++;
                mtrace("... failed coursecertificate $coursecertificate->id: " . $this->get_reason($e));
            }
        }
        if ($failed) {
            throw new \moodle_exception('errorissuesfailed', 'coursecertificate', '', $failed);
        }
    }

    /**
     * Issue the certificates one activity still has to issue.
     *
     * @param \stdClass $coursecertificate
     * @return int how many failed
     */
    protected function issue_certificates(\stdClass $coursecertificate): int {
        global $DB;

        $templaterecord = $DB->get_record(
            \tool_certificate\persistent\template::TABLE,
            ['id' => $coursecertificate->template]
        );
        if (!$templaterecord) {
            // Skip coursecertificate template not found anymore.
            return 0;
        }

        try {
            [$course, $cm] = get_course_and_cm_from_instance(
                $coursecertificate->id,
                'coursecertificate',
                $coursecertificate->course
            );
        } catch (\moodle_exception $e) {
            // Skip if $cm or $course not found anymore in DB.
            return 0;
        }

        if (!$cm->visible) {
            // Skip coursecertificate modules not visible.
            return 0;
        }

        $template = \tool_certificate\template::instance(0, $templaterecord);

        // Get all the users with requirements that had not been issued.
        $users = helper::get_users_to_issue($coursecertificate, $cm);

        // Issue the certificate.
        $failed = 0;
        foreach ($users as $user) {
            try {
                if (helper::issue_certificate($user, $coursecertificate, $course, $template)) {
                    mtrace("... issued coursecertificate $coursecertificate->id for user $user->id on course $course->id");
                }
            } catch (\Throwable $e) {
                $failed++;
                mtrace("... failed coursecertificate $coursecertificate->id for user $user->id on course $course->id: " .
                    $this->get_reason($e));
            }
        }
        return $failed;
    }

    /**
     * Why something failed, for the task log.
     *
     * @param \Throwable $e
     * @return string the message, with the debug information of a Moodle exception
     */
    protected function get_reason(\Throwable $e): string {
        return $e->getMessage() . (empty($e->debuginfo) ? '' : ' (' . $e->debuginfo . ')');
    }

    /**
     * Get all the coursecertificates with automatic send enabled.
     *
     * @return array
     */
    public function get_coursecertificates(): array {
        global $DB;
        $sql = "SELECT c.*
                FROM {coursecertificate} c
                JOIN {tool_certificate_templates} ct
                ON c.template = ct.id
                WHERE c.automaticsend = 1";
        return $DB->get_records_sql($sql);
    }
}
