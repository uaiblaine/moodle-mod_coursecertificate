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

use advanced_testcase;
use tool_certificate_generator;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_coursecertificate\output\mobile::class)]
/**
 * Tests for the Moodle App view of the course certificate activity.
 *
 * @package     mod_coursecertificate
 * @category    test
 * @covers      \mod_coursecertificate\output\mobile
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mobile_test extends advanced_testcase {
    /**
     * Set up
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Get certificate generator
     *
     * @return tool_certificate_generator
     */
    protected function get_certificate_generator(): tool_certificate_generator {
        return $this->getDataGenerator()->get_plugin_generator('tool_certificate');
    }

    /**
     * Creates a course with a certificate activity whose intro is HTML.
     *
     * @return array the course, the activity record, its course module and its template
     */
    protected function create_activity(): array {
        global $PAGE;
        $course = $this->getDataGenerator()->create_course();
        $template = $this->get_certificate_generator()->create_template((object) ['name' => 'Mobile template']);
        $coursecertificate = $this->getDataGenerator()->create_module('coursecertificate', [
            'course' => $course->id,
            'template' => $template->get_id(),
            'intro' => '<p>Mobile intro</p>',
            'introformat' => FORMAT_HTML,
        ]);
        $cm = get_fast_modinfo($course)->instances['coursecertificate'][$coursecertificate->id];
        // The view reads the theme before require_course_login() sets the course; a web service request
        // allows that (WS_SERVER), a test process does not, so the course module is set up front.
        $PAGE->set_cm($cm, $course);
        $PAGE->set_url(new \moodle_url('/mod/coursecertificate/view.php', ['id' => $cm->id]));
        return [$course, $coursecertificate, $cm, $template];
    }

    /**
     * The teacher view formats the intro and lists the issues of the activity's template.
     *
     * The intro goes through {@see \core_external\util::format_text()}: the legacy
     * external_format_text() it replaced throws a coding_exception on Moodle 5.3.
     */
    public function test_mobile_certificate_view_teacher(): void {
        [$course, , $cm, $template] = $this->create_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course);
        $template->issue_certificate($student->id, null, [], 'mod_coursecertificate', $course->id);
        $this->setUser($teacher);

        $result = mobile::mobile_certificate_view(['cmid' => $cm->id, 'courseid' => $course->id]);

        $html = $result['templates'][0]['html'];
        $this->assertStringContainsString('Mobile intro', json_decode($result['otherdata']['intro'])->text);
        $this->assertSame([fullname($student)], array_column(json_decode($result['otherdata']['issues'], true), 'fullname'));
        $this->assertSame(0, $result['otherdata']['group']);
    }

    /**
     * Under separate groups a teacher without access to all groups lists only their group's issues, whatever group
     * the app posts.
     */
    public function test_mobile_certificate_view_keeps_a_teacher_in_their_groups(): void {
        global $DB;
        [$course, $coursecertificate, $cm, $template] = $this->create_activity();
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);
        $cm = get_fast_modinfo($course)->get_cm($cm->id);
        $own = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $mate = $this->getDataGenerator()->create_and_enrol($course);
        $stranger = $this->getDataGenerator()->create_and_enrol($course);
        $this->getDataGenerator()->create_group_member(['groupid' => $own->id, 'userid' => $teacher->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $own->id, 'userid' => $mate->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $foreign->id, 'userid' => $stranger->id]);
        $template->issue_certificate($mate->id, null, [], 'mod_coursecertificate', $course->id);
        $template->issue_certificate($stranger->id, null, [], 'mod_coursecertificate', $course->id);
        $this->setUser($teacher);
        $context = \context_module::instance($cm->id);
        // The convenient fact: the teacher may read the activity's report, but not every group.
        $this->assertTrue(has_capability('tool/certificate:viewallcertificates', $context)
            || has_capability('mod/coursecertificate:viewreport', $context));
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $context));

        foreach ([0, (int) $foreign->id] as $posted) {
            $result = mobile::mobile_certificate_view(['cmid' => $cm->id, 'courseid' => $course->id, 'group' => $posted]);
            $names = implode('|', array_column(json_decode($result['otherdata']['issues'], true), 'fullname'));
            $this->assertStringNotContainsString(fullname($stranger), $names, 'Posted group ' . $posted);
            // Control in the same request: the teacher's own group is listed.
            $this->assertStringContainsString(fullname($mate), $names);
            $this->assertSame((int) $own->id, $result['otherdata']['group']);
        }
    }

    /**
     * A role with the activity's report capability alone is refused before any issue is listed, as on the web page.
     *
     * The app's view builds the web page first ({@see \mod_coursecertificate\output\view_page}), whose report asks the
     * certificate tool's right in the course: no guard of the app's own is needed for it.
     */
    public function test_mobile_certificate_view_needs_the_certificate_tool_right(): void {
        [$course, , $cm, $template] = $this->create_activity();
        $learner = $this->getDataGenerator()->create_and_enrol($course);
        $template->issue_certificate($learner->id, null, [], 'mod_coursecertificate', $course->id);
        $coursecontext = \context_course::instance($course->id);
        $roleid = create_role('Report reader', 'reportreader', '');
        assign_capability('mod/coursecertificate:view', CAP_ALLOW, $roleid, $coursecontext->id);
        assign_capability('mod/coursecertificate:viewreport', CAP_ALLOW, $roleid, $coursecontext->id);
        $reader = $this->getDataGenerator()->create_and_enrol($course, 'student');
        role_assign($roleid, $reader->id, $coursecontext->id);
        $this->setUser($reader);
        // The convenient fact: the reader holds the activity's report capability.
        $this->assertTrue(has_capability('mod/coursecertificate:viewreport', \context_module::instance($cm->id)));

        try {
            mobile::mobile_certificate_view(['cmid' => $cm->id, 'courseid' => $course->id]);
            $this->fail('The report was built for a reader without the certificate tool\'s right');
        } catch (\core_reportbuilder\exception\report_access_exception $e) {
            $this->assertInstanceOf(\core_reportbuilder\exception\report_access_exception::class, $e);
        }

        // Control: with the certificate tool's right in the course, the same request lists the issue.
        assign_capability('tool/certificate:viewallcertificates', CAP_ALLOW, $roleid, $coursecontext->id);
        accesslib_clear_all_caches_for_unit_testing();
        $otherdata = mobile::mobile_certificate_view(['cmid' => $cm->id, 'courseid' => $course->id])['otherdata'];
        $this->assertContains(fullname($learner), array_column(json_decode($otherdata['issues'], true), 'fullname'));
    }

    /**
     * The student view issues the certificate on first view and links its file.
     */
    public function test_mobile_certificate_view_student(): void {
        global $DB;
        [$course, $coursecertificate, $cm] = $this->create_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course);
        $this->setUser($student);
        // The precondition: nothing has been issued before the view.
        $this->assertFalse($DB->record_exists('tool_certificate_issues', ['userid' => $student->id]));

        $result = mobile::mobile_certificate_view(['cmid' => $cm->id, 'courseid' => $course->id]);

        $issue = $DB->get_record('tool_certificate_issues', [
            'userid' => $student->id,
            'templateid' => $coursecertificate->template,
            'courseid' => $course->id,
        ], '*', MUST_EXIST);
        $html = $result['templates'][0]['html'];
        $this->assertStringContainsString('Mobile intro', json_decode($result['otherdata']['intro'])->text);
        $this->assertStringContainsString($issue->code, $html);
    }

    /**
     * Text people write never enters the template source the app compiles as Angular: it travels in otherdata.
     *
     * The strings are an Angular interpolation, a quote that breaks out of a string inside an expression, and HTML.
     */
    public function test_view_and_details_keep_user_text_out_of_the_template_source(): void {
        global $DB;
        $group = '{{ 7*7 }} & <b>';
        $firstname = "O'Neil {{7*7}}";
        $intro = '<p>Intro {{7*7}}</p>';
        [$course, $coursecertificate, $cm, $template] = $this->create_activity();
        $DB->set_field('coursecertificate', 'intro', $intro, ['id' => $coursecertificate->id]);
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);
        $groupid = (int) $this->getDataGenerator()->create_group(['courseid' => $course->id, 'name' => $group])->id;
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => $firstname]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupid, 'userid' => $student->id]);
        $template->issue_certificate($student->id, null, [], 'mod_coursecertificate', $course->id);
        $issueid = (int) $DB->get_field('tool_certificate_issues', 'id', ['userid' => $student->id], MUST_EXIST);
        $this->setUser($teacher);

        $result = mobile::mobile_certificate_view(['cmid' => $cm->id, 'courseid' => $course->id]);
        $html = $result['templates'][0]['html'];
        $other = $result['otherdata'];

        foreach (['7*7', '7*7}}', 'O\'Neil', "O&#039;Neil", 'O&#39;Neil', '<b>', '&lt;b&gt;', 'Intro'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, $needle);
        }
        // The name travels as the plain text format_string() shows (tags stripped), escaped by Angular's interpolation.
        $this->assertSame('{{ 7*7 }} & ', json_decode($other['groups'], true)[$groupid]);
        $this->assertSame(fullname($student), json_decode($other['issues'], true)[$issueid]['fullname']);
        $this->assertStringContainsString('Intro {{7*7}}', json_decode($other['intro'])->text);
        // Control: the selector and the list still carry the ids.
        $this->assertStringContainsString("CONTENT_OTHERDATA.groups['$groupid']", $html);
        $this->assertStringContainsString("CONTENT_OTHERDATA.issues['$issueid']", $html);
        $this->assertStringContainsString("issueid: $issueid", $html);

        $details = mobile::mobile_issue_details([
            'cmid' => $cm->id,
            'courseid' => $course->id,
            'group' => 0,
            'issueid' => $issueid,
        ]);
        $detailshtml = $details['templates'][0]['html'];
        foreach (['7*7', 'O\'Neil', "O&#039;Neil", 'O&#39;Neil', $student->email] as $needle) {
            $this->assertStringNotContainsString($needle, $detailshtml, $needle);
        }
        $issue = json_decode($details['otherdata']['issue'], true);
        $this->assertSame(fullname($student), $issue['fullname']);
        $this->assertSame($student->email, $issue['email']);
        $this->assertStringContainsString('CONTENT_OTHERDATA.issue.fullname', $detailshtml);
    }

    /**
     * The details page reads the issue by its id under the list's rule: text posted by the app is not printed, and
     * an issue outside the reader's groups is not returned.
     */
    public function test_issue_details_refuses_an_issue_outside_the_readers_groups(): void {
        global $DB;
        [$course, , $cm, $template] = $this->create_activity();
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);
        $own = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $mate = $this->getDataGenerator()->create_and_enrol($course);
        $stranger = $this->getDataGenerator()->create_and_enrol($course);
        $this->getDataGenerator()->create_group_member(['groupid' => $own->id, 'userid' => $teacher->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $own->id, 'userid' => $mate->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $foreign->id, 'userid' => $stranger->id]);
        $template->issue_certificate($mate->id, null, [], 'mod_coursecertificate', $course->id);
        $template->issue_certificate($stranger->id, null, [], 'mod_coursecertificate', $course->id);
        $mateissue = (int) $DB->get_field('tool_certificate_issues', 'id', ['userid' => $mate->id], MUST_EXIST);
        $strangerissue = (int) $DB->get_field('tool_certificate_issues', 'id', ['userid' => $stranger->id], MUST_EXIST);
        $this->setUser($teacher);
        $base = ['cmid' => $cm->id, 'courseid' => $course->id];

        // Control: an issue of the teacher's group opens, and posted names are not read.
        $ok = mobile::mobile_issue_details($base + ['group' => (int) $own->id, 'issueid' => $mateissue, 'fullname' => 'Forged']);
        $this->assertSame(fullname($mate), json_decode($ok['otherdata']['issue'], true)['fullname']);

        foreach ([(int) $foreign->id, 0] as $posted) {
            try {
                mobile::mobile_issue_details($base + ['group' => $posted, 'issueid' => $strangerissue]);
                $this->fail('An issue outside the reader\'s groups was returned, group ' . $posted);
            } catch (\moodle_exception $e) {
                $this->assertSame('invalidparameter', $e->errorcode);
            }
        }
        // A learner reads no issue at all.
        $this->setUser($mate);
        $this->expectException(\moodle_exception::class);
        mobile::mobile_issue_details($base + ['group' => (int) $own->id, 'issueid' => $mateissue]);
    }
}
