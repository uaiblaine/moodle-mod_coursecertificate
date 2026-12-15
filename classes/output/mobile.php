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

namespace mod_coursecertificate\output;

use cm_info;
use context_course;
use context_module;
use tool_certificate\certificate;
use tool_certificate\permission;
use tool_certificate\template;

/**
 * Mobile output class for coursecertificate module.
 *
 * @package     mod_coursecertificate
 * @copyright   2021 Mikel Martín <mikel@moodle.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mobile {
    /**
     * Returns the coursecertificate view for the mobile app.
     *
     * @param  array $args Arguments from tool_mobile_get_content WS
     * @return array       HTML, javascript and otherdata
     */
    public static function mobile_certificate_view(array $args): array {
        global $OUTPUT, $DB, $PAGE;

        $args = (object) $args;
        [$course, $cm] = get_course_and_cm_from_cmid((int) $args->cmid, 'coursecertificate');
        $context = context_module::instance($cm->id);
        $output = $PAGE->get_renderer('coursecertificate');

        // Capabilities check.
        require_course_login($args->courseid, false, $cm, true, true);

        // Get certificate information.
        $viewpage = new view_page($cm->instance, 0, 0, $course, $cm);
        $certificatedata = $viewpage->export_for_template($output);
        $certificate = $DB->get_record('coursecertificate', ['id' => $certificatedata['certificateid']], '*', MUST_EXIST);
        [$intro] = \core_external\util::format_text(
            $certificate->intro,
            $certificate->introformat,
            $context,
            'mod_coursecertificate',
            'intro'
        );

        // Handle groups and, for a reader of the report, the issues.
        $groupid = !empty($args->group) ? (int) $args->group : 0;
        $groups = [];
        $issues = [];
        if ($certificatedata['showreport']) {
            [$groupid, $groups, $issues] = self::get_report_data($cm, $context, $certificate, $groupid);
        } else if ($groupmode = groups_get_activity_groupmode($cm)) {
            [$groupid, $groups] = self::resolve_groups($cm, $context, $groupmode, $groupid);
        }

        // If 'studentview' (user can not manage but can receive issues), get the issue file.
        $fileurl = '';
        if ($certificatedata['studentview']) {
            $issue = template::get_issue_from_code($certificatedata['issuecode']);
            $template = $issue ? template::instance($issue->templateid) : null;
            $context = context_course::instance($issue->courseid, IGNORE_MISSING) ?: null;
            if ($template && permission::can_view_issue($template, $issue, $context)) {
                $fileurl = $template->get_issue_file_url($issue);
            }
        }

        // Text that users, teachers or administrators write (group names, the intro, the issued users' names) never
        // enters the template source, which the app compiles as an Angular template: it travels as data in otherdata.
        $groupnames = [];
        foreach ($groups as $group) {
            $groupnames[(int) $group->id] = format_string($group->name, true, ['context' => $context, 'escape' => false]);
        }
        $issuenames = [];
        $issuerows = [];
        foreach ($issues as $issue) {
            $issuenames[(int) $issue->issueid] = [
                'fullname' => $issue->fullname,
                'timecreated' => $issue->timecreated,
            ];
            $issuerows[] = (object) [
                'issueid' => (int) $issue->issueid,
                'status' => (int) $issue->status,
            ];
        }
        $data = [
            'cmid' => $cm->id,
            'courseid' => (int) $course->id,
            'showreport' => $certificatedata['showreport'],
            'showgroups' => !empty($groups),
            'groups' => array_map(static fn($group): \stdClass => (object) ['id' => (int) $group->id], $groups),
            'hasissues' => !empty($issues),
            'issues' => $issuerows,
            'showissue' => $certificatedata['studentview'],
            'fileurl' => $fileurl,
            'currenttimestamp' => \core\di::get(\core\clock::class)->time(),
        ];

        return [
            'templates' => [
                [
                    'id' => 'main',
                    'html' => $OUTPUT->render_from_template('mod_coursecertificate/mobileapp/mobile_view_page', $data),
                ],
            ],
            'javascript' => 'this.CoreCourseProvider.checkModuleCompletion(this.courseId, this.module.completiondata);',
            'otherdata' => [
                'group' => $groupid,
                // An object (not a string value starting with a quote) so the app parses it; keyed by id.
                'intro' => json_encode(['text' => $intro], JSON_INVALID_UTF8_SUBSTITUTE),
                'groups' => json_encode((object) $groupnames, JSON_FORCE_OBJECT | JSON_INVALID_UTF8_SUBSTITUTE),
                'issues' => json_encode((object) $issuenames, JSON_FORCE_OBJECT | JSON_INVALID_UTF8_SUBSTITUTE),
            ],
            'files' => '',
        ];
    }

    /**
     * Returns the certificate issue details for the mobile app.
     *
     * @param  array $args Arguments from tool_mobile_get_content WS
     * @return array       HTML, javascript and otherdata
     */
    public static function mobile_issue_details(array $args): array {
        global $OUTPUT, $DB;

        $args = (object) $args;
        [$course, $cm] = get_course_and_cm_from_cmid((int) $args->cmid, 'coursecertificate');
        require_course_login($course, false, $cm, true, true);
        $context = context_module::instance($cm->id);
        $certificate = $DB->get_record('coursecertificate', ['id' => $cm->instance], '*', MUST_EXIST);

        // The issue is read here by its id, under the rule of the list that leads to it: the posted text is never printed.
        $found = null;
        if (\mod_coursecertificate\permission::can_view_report($context)) {
            $groupid = !empty($args->group) ? (int) $args->group : 0;
            [, , $issues] = self::get_report_data($cm, $context, $certificate, $groupid);
            foreach ($issues as $issue) {
                if ((int) $issue->issueid === (int) ($args->issueid ?? 0)) {
                    $found = $issue;
                }
            }
        }
        if ($found === null) {
            // A missing issue and a refused one read alike.
            throw new \moodle_exception('invalidparameter');
        }

        $otherdata = [
            'issue' => json_encode([
                'fullname' => $found->fullname,
                'email' => $found->email ?? '',
                'statusstring' => $found->statusstring,
                'timecreated' => $found->timecreated,
                'expires' => $found->expires,
                'code' => $found->code,
            ], JSON_INVALID_UTF8_SUBSTITUTE),
        ];
        $data = [
            'previewurl' => $found->previewurl,
            'verifyurl' => $found->verifyurl,
        ];

        return [
            'templates' => [
                [
                    'id' => 'main',
                    'html' => $OUTPUT->render_from_template('mod_coursecertificate/mobileapp/mobile_issue_details', $data),
                ],
            ],
            'javascript' => '',
            'otherdata' => $otherdata,
            'files' => '',
        ];
    }

    /**
     * Resolves the group the reader may see and the selector's options.
     *
     * The app posts the group, and 0 reads every group: a reader limited to their own groups gets the web page's rule
     * ({@see \mod_coursecertificate\permission::can_view_issues()}), falling back to the first group they may see.
     *
     * @param cm_info $cm
     * @param context_module $context
     * @param int $groupmode
     * @param int $groupid the posted group
     * @return array the group to use, the selector's options, and whether the reader may see that group
     */
    private static function resolve_groups(cm_info $cm, context_module $context, int $groupmode, int $groupid): array {
        $groupallowed = true;
        if (!\mod_coursecertificate\permission::can_view_issues($context, $groupid)) {
            $allowed = array_keys(groups_get_activity_allowed_groups($cm));
            $groupid = (int) ($allowed[0] ?? 0);
            $groupallowed = $allowed && \mod_coursecertificate\permission::can_view_issues($context, $groupid);
        }
        return [$groupid, self::get_groups_options($cm, $groupmode, $groupid), $groupallowed];
    }

    /**
     * The groups of the selector and the issues the current reader of the report may see.
     *
     * The one rule of the list and of the details page behind it.
     *
     * @param cm_info $cm
     * @param context_module $context
     * @param \stdClass $certificate the activity record
     * @param int $postedgroup the group the app posted
     * @return array the group in use, the selector's options and the exported issues (each with its issueid)
     */
    private static function get_report_data(cm_info $cm, context_module $context, \stdClass $certificate, int $postedgroup): array {
        global $PAGE;

        $groupid = $postedgroup;
        $groups = [];
        $groupallowed = true;
        $groupmode = groups_get_activity_groupmode($cm);
        if ($groupmode) {
            [$groupid, $groups, $groupallowed] = self::resolve_groups($cm, $context, $groupmode, $postedgroup);
        }
        $issues = [];
        if ($groupallowed && $certificate->template) {
            $template = template::instance((int) $certificate->template);
            if (!$template->can_view_issues($context->get_course_context())) {
                throw new \core_reportbuilder\exception\report_access_exception();
            }
            $output = $PAGE->get_renderer('coursecertificate');
            $issuesrecords = certificate::get_issues_for_course(
                $certificate->template,
                $certificate->course,
                'mod_coursecertificate',
                $groupmode,
                $groupid,
                0,
                0
            );
            foreach ($issuesrecords as $issuerecord) {
                $issue = (object) (new issue($issuerecord))->export_for_template($output);
                $issue->issueid = (int) $issuerecord->issueid;
                $issue->previewurl = (string) $issue->previewurl;
                $issue->verifyurl = (string) $issue->verifyurl;
                $issues[] = $issue;
            }
        }
        return [$groupid, $groups, $issues];
    }

    /**
     * Returns allowed groups for the group selector.
     *
     * @param cm_info $cm
     * @param int $groupmode
     * @param int $selectedgroup
     * @return array
     */
    private static function get_groups_options(cm_info $cm, int $groupmode, int $selectedgroup): array {
        global $USER;

        $groups = [];
        $context = context_module::instance($cm->id);
        if ($groupmode == VISIBLEGROUPS || has_capability('moodle/site:accessallgroups', $context)) {
            // Add 'All participants' option.
            $allparticipants = (object) [
                'id' => 0,
                'name' => get_string('allparticipants'),
                'selected' => $selectedgroup == 0,
            ];
            $groups[] = $allparticipants;
        }
        foreach (groups_get_activity_allowed_groups($cm, $USER->id) as $groupid => $group) {
            $group->selected = $groupid == $selectedgroup;
            $groups[] = $group;
        }
        return $groups;
    }
}
