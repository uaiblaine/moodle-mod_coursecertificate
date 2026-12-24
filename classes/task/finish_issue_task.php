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
 * Task that finishes one certificate whose issue failed half way.
 *
 * @package     mod_coursecertificate
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_coursecertificate\task;

/**
 * Draws a certificate that was recorded but not drawn or not sent, and sends it to its owner.
 *
 * The template records an issue before it draws and sends it, and nothing issues again to somebody who has a record.
 * {@see \mod_coursecertificate\helper::issue_certificate()} queues this task for each failure it sees: a record that was
 * never sent does not say so by itself, because imported and restored certificates look the same. Core repeats a
 * failed task, later each time, until its attempts run out.
 *
 * @package     mod_coursecertificate
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finish_issue_task extends \core\task\adhoc_task {
    /**
     * Queue the task for one issue.
     *
     * @param int $issueid
     */
    public static function queue(int $issueid): void {
        $task = new self();
        $task->set_custom_data(['issueid' => $issueid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Get a descriptive name for this task.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskfinishissue', 'coursecertificate');
    }

    /**
     * Execute.
     */
    public function execute() {
        global $DB;

        $issue = $DB->get_record('tool_certificate_issues', [
            'id' => (int) $this->get_custom_data()->issueid,
            'component' => 'mod_coursecertificate',
            'archived' => 0,
            'emailed' => 0,
        ]);
        if (!$issue) {
            // Revoked, archived or sent by somebody else since.
            return;
        }
        $user = \core_user::get_user($issue->userid);
        if (!$user || $user->deleted || $user->suspended) {
            return;
        }
        // A file the student caused to be drawn by opening the certificate is drawn again: only that sends it.
        \tool_certificate\template::instance((int) $issue->templateid)->create_issue_file($issue, true, true);
        mtrace("... finished certificate issue $issue->id for user $issue->userid on course $issue->courseid");
    }
}
