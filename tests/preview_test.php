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

use advanced_testcase;
use mod_coursecertificate\output\view_page;
use tool_certificate_generator;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_coursecertificate\helper::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_coursecertificate\permission::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_coursecertificate\output\view_page::class)]
/**
 * Tests for the certificate preview of the course certificate activity.
 *
 * @package     mod_coursecertificate
 * @category    test
 * @covers      \mod_coursecertificate\helper
 * @covers      \mod_coursecertificate\permission
 * @covers      \mod_coursecertificate\output\view_page
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class preview_test extends advanced_testcase {
    /** @var int|null the course custom field category of the test, once created */
    protected ?int $coursefieldcategoryid = null;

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
     * Creates a course with a certificate activity.
     *
     * @param bool $withtemplate false for an activity whose template was never selected
     * @return array the course, its course module and its template (null without one)
     */
    protected function create_activity(bool $withtemplate = true): array {
        global $DB, $PAGE;
        $course = $this->getDataGenerator()->create_course();
        $template = $this->get_certificate_generator()->create_template((object) ['name' => 'Preview template']);
        // A template without a page renders nothing.
        $this->get_certificate_generator()->create_page($template);
        $coursecertificate = $this->getDataGenerator()->create_module('coursecertificate', [
            'course' => $course->id,
            'template' => $template->get_id(),
        ]);
        if (!$withtemplate) {
            // The generator always picks a template, so the unselected state is written directly.
            $DB->set_field('coursecertificate', 'template', 0, ['id' => $coursecertificate->id]);
            $template = null;
        }
        $cm = get_fast_modinfo($course)->instances['coursecertificate'][$coursecertificate->id];
        // The view page reads the page URL for its group selector.
        $PAGE->set_cm($cm, $course);
        $PAGE->set_url(new \moodle_url('/mod/coursecertificate/view.php', ['id' => $cm->id]));
        return [$course, $cm, $template];
    }

    /**
     * Exports the view page of an activity for the current user.
     *
     * @param \stdClass $course
     * @param \cm_info $cm
     * @return array the template context
     */
    protected function export_view_page(\stdClass $course, \cm_info $cm): array {
        global $PAGE;
        $page = new view_page((int) $cm->id, 0, 10, $course, $cm);
        return $page->export_for_template($PAGE->get_renderer('coursecertificate'));
    }

    /**
     * A teacher, who holds no capability on the template itself, gets the activity's template as a PDF.
     */
    public function test_teacher_previews_the_template(): void {
        [$course, $cm, $template] = $this->create_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);

        $this->assertFalse($template->can_manage());
        $this->assertTrue(permission::can_preview(\context_module::instance($cm->id)));

        $previewed = helper::get_preview_template($cm);
        $this->assertSame((int) $template->get_id(), (int) $previewed->get_id());
        $this->assertStringStartsWith('%PDF', $previewed->generate_pdf(true, null, true));
    }

    /**
     * A student cannot preview: the same activity serves a teacher, so the refusal is the capability.
     */
    public function test_student_cannot_preview(): void {
        [$course, $cm] = $this->create_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $this->assertFalse(permission::can_preview(\context_module::instance($cm->id)));
        $this->expectException(\required_capability_exception::class);
        helper::get_preview_template($cm);
    }

    /**
     * The report capability alone is not enough: the activity shows such a user no report either.
     */
    public function test_report_capability_alone_cannot_preview(): void {
        [$course, $cm] = $this->create_activity();
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'reportonly']);
        assign_capability('mod/coursecertificate:view', CAP_ALLOW, $roleid, \context_system::instance());
        assign_capability('mod/coursecertificate:viewreport', CAP_ALLOW, $roleid, \context_system::instance());
        $user = $this->getDataGenerator()->create_and_enrol($course, 'reportonly');
        $this->setUser($user);

        $context = \context_module::instance($cm->id);
        $this->assertTrue(permission::can_view_report($context));
        $this->assertFalse(permission::can_preview($context));
        $this->expectException(\required_capability_exception::class);
        helper::get_preview_template($cm);
    }

    /**
     * The report capability is read at the activity: a teacher prohibited there cannot preview.
     */
    public function test_prohibited_in_the_activity_cannot_preview(): void {
        global $DB;
        [$course, $cm] = $this->create_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);
        $context = \context_module::instance($cm->id);
        $this->assertTrue(permission::can_preview($context));

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('mod/coursecertificate:viewreport', CAP_PROHIBIT, $roleid, $context, true);

        $this->assertTrue(has_capability('mod/coursecertificate:viewreport', $context->get_course_context()));
        $this->assertFalse(permission::can_preview($context));
        $this->expectException(\required_capability_exception::class);
        helper::get_preview_template($cm);
    }

    /**
     * An activity without a template has nothing to preview.
     */
    public function test_no_template_selected(): void {
        [$course, $cm] = $this->create_activity(false);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('notemplateselected', 'coursecertificate'));
        helper::get_preview_template($cm);
    }

    /**
     * An activity whose template was deleted has nothing to preview.
     */
    public function test_template_deleted(): void {
        global $DB;
        [$course, $cm, $template] = $this->create_activity();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $DB->delete_records('tool_certificate_templates', ['id' => $template->get_id()]);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('notemplateselected', 'coursecertificate'));
        helper::get_preview_template($cm);
    }

    /**
     * The view page offers the preview to a teacher, and to nobody in the student view.
     */
    public function test_view_page_offers_the_preview(): void {
        [$course, $cm] = $this->create_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $this->setUser($teacher);
        $data = $this->export_view_page($course, $cm);
        $expected = new \moodle_url('/mod/coursecertificate/preview.php', ['id' => $cm->id]);
        $this->assertSame($expected->out(false), $data['previewurl']);

        $this->setUser($student);
        $data = $this->export_view_page($course, $cm);
        $this->assertTrue($data['studentview']);
        $this->assertArrayNotHasKey('previewurl', $data);
    }

    /**
     * The view page offers no preview while the activity has no template.
     */
    public function test_view_page_without_template(): void {
        [$course, $cm] = $this->create_activity(false);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $data = $this->export_view_page($course, $cm);
        $this->assertTrue($data['notemplateselected']);
        $this->assertArrayNotHasKey('previewurl', $data);
    }

    /**
     * Creates a course custom field.
     *
     * @param string $shortname
     * @param int $visibility one of the course handler's VISIBLETO constants
     */
    protected function create_course_field(string $shortname, int $visibility): void {
        /** @var \core_customfield_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_customfield');
        if (!$this->coursefieldcategoryid) {
            $category = $generator->create_category(['component' => 'core_course', 'area' => 'course']);
            $this->coursefieldcategoryid = (int) $category->get('id');
        }
        $generator->create_field([
            'categoryid' => $this->coursefieldcategoryid,
            'type' => 'text',
            'shortname' => $shortname,
            'configdata' => ['visibility' => $visibility, 'locked' => 0],
        ]);
    }

    /**
     * The preview carries the course's names, URL and custom fields, and the viewer's own completion date and grade.
     */
    public function test_preview_issue_carries_the_course_and_the_viewer(): void {
        global $DB;
        $this->create_course_field('area', \core_course\customfield\course_handler::VISIBLETOALL);
        $course = $this->getDataGenerator()->create_course([
            'fullname' => 'Ethics & law',
            'shortname' => 'ETH',
            'customfield_area' => 'Law',
        ]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $other = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $timecompleted = make_timestamp(2026, 12, 1);
        $DB->insert_record('course_completions', [
            'course' => $course->id,
            'userid' => $teacher->id,
            'timeenrolled' => 0,
            'timestarted' => 0,
            'timecompleted' => $timecompleted,
        ]);

        $this->setUser($teacher);
        $issue = helper::get_preview_issue($course);
        $data = json_decode($issue->data, true);
        $this->assertSame(0, $issue->id);
        $this->assertSame((int) $teacher->id, (int) $issue->userid);
        $this->assertSame((int) $course->id, (int) $issue->courseid);
        $this->assertSame('Ethics & law', $data['coursefullname']);
        $this->assertSame('ETH', $data['courseshortname']);
        $this->assertSame(course_get_url($course)->out(), $data['courseurl']);
        $this->assertSame('Law', $data['coursecustomfield_area']);
        $this->assertSame(userdate($timecompleted, get_string('strftimedatefullshort')), $data['coursecompletiondate']);
        $this->assertSame('', $data['coursegrade']);

        // Control: the learner data is the viewer's, so another teacher who never completed gets none.
        $this->setUser($other);
        $data = json_decode(helper::get_preview_issue($course)->data, true);
        $this->assertSame('', $data['coursecompletiondate']);
        $this->assertSame('Ethics & law', $data['coursefullname']);

        // The program element of a template prints the course's value in the preview, not the field's name.
        \tool_certificate\customfield\issue_handler::reset_caches();
        \tool_certificate\customfield\issue_handler::create()->create_custom_fields_if_not_exist();
        $template = $this->get_certificate_generator()->create_template((object) ['name' => 'Preview template']);
        $pageid = $this->get_certificate_generator()->create_page($template)->get_id();
        $issue = helper::get_preview_issue($course);
        foreach (['coursefullname' => 'Ethics &amp; law', 'coursecustomfield_area' => 'Law'] as $display => $expected) {
            $element = $this->get_certificate_generator()->new_element(
                $pageid,
                'program',
                (object) ['data' => json_encode(['display' => $display])]
            );
            $this->assertSame($expected, $element->format_preview_data($issue));
            $this->assertNotSame($expected, $element->format_preview_data());
        }
    }

    /**
     * A course custom field reaches the preview only when core would show it to the viewer.
     */
    public function test_preview_issue_follows_custom_field_visibility(): void {
        $this->create_course_field('forall', \core_course\customfield\course_handler::VISIBLETOALL);
        $this->create_course_field('forteachers', \core_course\customfield\course_handler::VISIBLETOTEACHERS);
        $this->create_course_field('fornobody', \core_course\customfield\course_handler::NOTVISIBLE);
        $course = $this->getDataGenerator()->create_course([
            'customfield_forall' => 'All',
            'customfield_forteachers' => 'Teachers',
            'customfield_fornobody' => 'Nobody',
        ]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $editor = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        // A non-editing teacher previews, but core shows them only the field visible to all.
        $this->setUser($teacher);
        $this->assertTrue(permission::can_preview(\context_module::instance(
            $this->getDataGenerator()->create_module('coursecertificate', ['course' => $course->id])->cmid
        )));
        $data = json_decode(helper::get_preview_issue($course)->data, true);
        $this->assertSame('All', $data['coursecustomfield_forall']);
        $this->assertArrayNotHasKey('coursecustomfield_forteachers', $data);
        $this->assertArrayNotHasKey('coursecustomfield_fornobody', $data);

        // Control: an editing teacher sees the teachers' field, and the hidden one in the course's edit form.
        $this->setUser($editor);
        $data = json_decode(helper::get_preview_issue($course)->data, true);
        $this->assertSame('All', $data['coursecustomfield_forall']);
        $this->assertSame('Teachers', $data['coursecustomfield_forteachers']);
        $this->assertSame('Nobody', $data['coursecustomfield_fornobody']);
    }
}
