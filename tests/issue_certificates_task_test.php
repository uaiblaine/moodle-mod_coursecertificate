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
use mod_coursecertificate\task\issue_certificates_task;
use tool_certificate\certificate;
use tool_certificate_generator;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Unit test for the task.
 *
 * @package     mod_coursecertificate
 * @category    test
 * @copyright   2020 Mikel Martín <mikel@moodle.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(task\issue_certificates_task::class)]
final class issue_certificates_task_test extends advanced_testcase {
    /**
     * Set up
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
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
     * Test issue_certificates_task with automaticsend setting enabled.
     */
    public function test_issue_certificates_task_automaticsend_enabled(): void {
        global $DB;

        // Create a course customfield.
        $catid = $this->getDataGenerator()->create_custom_field_category([])->get('id');
        $field = $this->getDataGenerator()->create_custom_field(['categoryid' => $catid, 'type' => 'text', 'shortname' => 'f1']);

        // Create course, certificate template and coursecertificate module.
        $course = $this->getDataGenerator()->create_course(['shortname' => 'C01', 'customfield_f1' => 'some text']);

        $certificate1 = $this->get_certificate_generator()->create_template((object)['name' => 'Certificate 1']);
        $expirydate = strtotime('+5 day');
        $record = [
            'course' => $course->id,
            'template' => $certificate1->get_id(),
            'expirydatetype' => certificate::DATE_EXPIRATION_ABSOLUTE,
            'expirydateoffset' => $expirydate,
        ];
        $mod = $this->getDataGenerator()->create_module('coursecertificate', $record);
        $this->assertTrue($DB->record_exists('coursecertificate', ['course' => $course->id, 'id' => $mod->id]));

        // Create user with 'student' role.
        $user1 = $this->getDataGenerator()->create_and_enrol($course);
        // Create user with 'editingteacher' role.
        $user2 = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $mod->automaticsend = 1;
        $DB->update_record('coursecertificate', $mod);

        $task = new issue_certificates_task();
        ob_start();
        $task->execute();
        ob_end_clean();

        $issues = $DB->get_records('tool_certificate_issues', ['templateid' => $certificate1->get_id(),
            'courseid' => $course->id, ]);

        // Check certificate issue was created for the user.
        $issue = reset($issues);
        $this->assertEquals($user1->id, $issue->userid);
        $this->assertEquals($expirydate, $issue->expires);
        $issuedata = @json_decode($issue->data, true);
        $this->assertEquals('C01', $issuedata['courseshortname']);
        $this->assertEquals('some text', $issuedata['coursecustomfield_' . $field->get('shortname')]);
        $this->assertEmpty($issuedata['coursegrade']);
        $this->assertEmpty($issuedata['coursecompletiondate']);

        // Check certificate issue was not created for the teacher.
        $adminissues = $DB->get_records('tool_certificate_issues', ['userid' => $user2->id]);
        $this->assertEmpty($adminissues);
    }

    /**
     * Test issue_certificates_task with automaticsend setting disabled.
     */
    public function test_issue_certificates_task_automaticsend_disabled(): void {
        global $DB;

        // Create course, certificate template and coursecertificate module.
        $course = $this->getDataGenerator()->create_course();
        $certificate1 = $this->get_certificate_generator()->create_template((object)['name' => 'Certificate 1']);
        $mod = $this->getDataGenerator()->create_module(
            'coursecertificate',
            ['course' => $course->id, 'template' => $certificate1->get_id()]
        );

        // Create user with 'student' role.
        $this->getDataGenerator()->create_and_enrol($course);

        // Sanity check.
        $this->assertTrue($DB->record_exists('coursecertificate', ['course' => $course->id, 'id' => $mod->id]));
        $this->assertEquals(0, $mod->automaticsend);

        // Run the task.
        $task = new \mod_coursecertificate\task\issue_certificates_task();
        ob_start();
        $task->execute();
        ob_end_clean();

        // Check no issues were created.
        $issues = $DB->get_records('tool_certificate_issues', ['templateid' => $certificate1->get_id(),
            'courseid' => $course->id, ]);
        $this->assertEmpty($issues);
    }

    /**
     * Test issue_certificates_task with automaticsend setting enabled.
     */
    public function test_issue_certificates_task_automaticsend_after_reset(): void {
        global $DB;

        // Create course, certificate template and coursecertificate module.
        $course = $this->getDataGenerator()->create_course(['shortname' => 'C01']);
        $certificate1 = $this->get_certificate_generator()->create_template((object)['name' => 'Certificate 1']);
        $record = [
            'course' => $course->id,
            'template' => $certificate1->get_id(),
            'automaticsend' => 1,
        ];
        $mod = $this->getDataGenerator()->create_module('coursecertificate', $record);

        // Create several users and enrol as students.
        $user1 = $this->getDataGenerator()->create_and_enrol($course);
        $user2 = $this->getDataGenerator()->create_and_enrol($course);
        $user3 = $this->getDataGenerator()->create_and_enrol($course);

        // One of the user has active certificate and second one has archived certificate.
        helper::issue_certificate($user1, $mod);
        $lastissueid = helper::issue_certificate($user2, $mod);
        $DB->update_record('tool_certificate_issues', ['id' => $lastissueid, 'archived' => 1]);

        // Run scheduled task.
        $task = new \mod_coursecertificate\task\issue_certificates_task();
        ob_start();
        $task->execute();
        ob_end_clean();

        // There should be two new issues.
        $newissues = $DB->get_records_select(
            'tool_certificate_issues',
            'templateid = :templateid and courseid = :courseid and id > :lastissueid',
            ['templateid' => $certificate1->get_id(), 'courseid' => $course->id, 'lastissueid' => $lastissueid]
        );
        $this->assertCount(2, $newissues);

        // Now each student has one active certificate and user2 has two certificates - one active and one archived.
        $sql = "SELECT id, userid, archived FROM {tool_certificate_issues}
                WHERE component = :component AND courseid = :courseid AND templateid = :templateid
                ORDER BY userid, archived";
        $params = [
            'component' => 'mod_coursecertificate',
            'courseid' => $course->id,
            'templateid' => $certificate1->get_id(),
        ];
        $res = [];
        foreach ($DB->get_records_sql($sql, $params) as $record) {
            $res[$record->userid] = array_merge($res[$record->userid] ?? [], [$record->archived]);
        }
        $this->assertEquals([$user1->id => [0], $user2->id => [0, 1], $user3->id => [0]], $res);
    }

    /**
     * Test issue_certificates_task with a non-existant template.
     */
    public function test_issue_certificates_task_invalid_template(): void {
        global $DB;

        // Create course, certificate template and coursecertificate module.
        $course = $this->getDataGenerator()->create_course(['shortname' => 'C01']);
        $certificate1 = $this->get_certificate_generator()->create_template((object)['name' => 'Certificate 1']);
        $record = [
            'course' => $course->id,
            'template' => $certificate1->get_id(),
            'automaticsend' => 1,
        ];
        $mod = $this->getDataGenerator()->create_module('coursecertificate', $record);

        // Create a user and enrol as student.
        $user1 = $this->getDataGenerator()->create_and_enrol($course);

        $issues = $DB->get_records('tool_certificate_issues', ['courseid' => $course->id]);
        $this->assertCount(0, $issues);

        // Issue the certificate to user1.
        helper::issue_certificate($user1, $mod);

        $task = new issue_certificates_task();

        $coursecertificates = $task->get_coursecertificates();

        $realrecord = array_shift($coursecertificates);

        // Create fake record from the real one.
        $fakerecord = clone $realrecord;
        $fakerecord->template = 0; // Non-existent template id.

        $issuecerificatetask = $this->getMockBuilder(issue_certificates_task::class)
            ->onlyMethods(['get_coursecertificates'])
            ->getMock();

        // Override get_coursecertificates as if there's 2 record in DB ( real & fake ) records.
        $issuecerificatetask->method('get_coursecertificates')->willReturn([$fakerecord, $realrecord]);

        ob_start();
        $issuecerificatetask->execute();
        ob_end_clean();

        // Check that only the certificate issue with the correct template id has been created.
        $issues = $DB->get_records('tool_certificate_issues', ['courseid' => $course->id]);
        $this->assertCount(1, $issues);
        $this->assertEquals($certificate1->get_id(), reset($issues)->templateid);
    }

    /**
     * Test issue_certificates_task with a non-existance course.
     */
    public function test_issue_certificates_task_invalid_course(): void {
        global $DB;

        // Create course, certificate template and coursecertificate module.
        $course = $this->getDataGenerator()->create_course(['shortname' => 'C01']);
        $certificate1 = $this->get_certificate_generator()->create_template((object)['name' => 'Certificate 1']);
        $record = [
            'course' => $course->id,
            'template' => $certificate1->get_id(),
            'automaticsend' => 1,
        ];
        $mod = $this->getDataGenerator()->create_module('coursecertificate', $record);

        // Create a user and enrol as student.
        $user1 = $this->getDataGenerator()->create_and_enrol($course);

        // Issue the certificate to user1.
        helper::issue_certificate($user1, $mod);

        $task = new issue_certificates_task();

        $coursecertificates = $task->get_coursecertificates();

        $realrecord = array_shift($coursecertificates);

        // Create fake record from the real one.
        $fakerecord = clone $realrecord;
        $fakerecord->id = 0; // Non-existent id.

        $issuecerificatetask = $this->getMockBuilder(issue_certificates_task::class)
            ->onlyMethods(['get_coursecertificates'])
            ->getMock();

        // Override get_coursecertificates as if there's 2 record in DB ( real & fake ) records.
        $issuecerificatetask->method('get_coursecertificates')->willReturn([$fakerecord, $realrecord]);

        ob_start();
        $issuecerificatetask->execute();
        ob_end_clean();

        // Check that only the certificate issue with the correct module id has been created.
        $issues = $DB->get_records('tool_certificate_issues', ['courseid' => $course->id]);
        $this->assertCount(1, $issues);
        $this->assertEquals($certificate1->get_id(), reset($issues)->templateid);
    }

    /**
     * Creates a course with an activity that issues automatically, and its students.
     *
     * @param int $students how many
     * @return array the activity and the students' ids
     */
    protected function create_automatic_activity(int $students): array {
        $course = $this->getDataGenerator()->create_course();
        $template = $this->get_certificate_generator()->create_template((object)['name' => 'Certificate']);
        $this->get_certificate_generator()->create_page($template);
        $activity = $this->getDataGenerator()->create_module('coursecertificate', [
            'course' => $course->id,
            'template' => $template->get_id(),
            'automaticsend' => 1,
        ]);
        $ids = [];
        for ($i = 0; $i < $students; $i++) {
            $ids[] = (int) $this->getDataGenerator()->create_and_enrol($course)->id;
        }
        return [$activity, $ids];
    }

    /**
     * Runs the task.
     *
     * @return array what the task threw, or null, and what it printed
     */
    protected function run_task(): array {
        $error = null;
        ob_start();
        try {
            (new issue_certificates_task())->execute();
        } catch (\Throwable $e) {
            $error = $e;
        } finally {
            $output = ob_get_clean();
        }
        return [$error, $output];
    }

    /**
     * Runs something while the first certificates it stores fail, as with a full disk.
     *
     * @param int $failures how many fail
     * @param callable $run
     * @return mixed what $run returns
     */
    protected function with_failing_certificates(int $failures, callable $run) {
        global $CFG;
        require_once(__DIR__ . '/fixtures/failing_file_system.php');

        $CFG->alternative_file_system_class = failing_file_system::class;
        get_file_storage(true);
        failing_file_system::$failures = $failures;
        try {
            return $run();
        } finally {
            failing_file_system::$failures = 0;
            unset($CFG->alternative_file_system_class);
            get_file_storage(true);
        }
    }

    /**
     * A certificate that fails stops neither the next user nor the next course, and the run is recorded as failed.
     */
    public function test_a_failure_does_not_stop_the_other_certificates(): void {
        global $DB;

        [$first, $students] = $this->create_automatic_activity(2);
        [, $others] = $this->create_automatic_activity(1);
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        [$error, $output] = $this->with_failing_certificates(1, fn() => $this->run_task());

        $issued = $DB->get_fieldset_select('tool_certificate_issues', 'userid', '1 = 1');
        $this->assertEqualsCanonicalizing(array_merge($students, $others), array_map('intval', $issued));
        $this->assertCount(2, $sink->get_messages(), 'Only the one that failed was not sent');
        $this->assertInstanceOf(\moodle_exception::class, $error);
        $this->assertSame('errorissuesfailed', $error->errorcode);
        $this->assertEquals(1, $error->a);
        $traced = preg_match_all("/failed coursecertificate {$first->id} for user (\d+) .*disk full/", $output, $matches);
        $this->assertSame(1, $traced);
        $this->assertContains((int) $matches[1][0], $students);

        // Control: a run with nothing that fails ends well.
        [, $more] = $this->create_automatic_activity(1);
        [$error] = $this->run_task();
        $this->assertNull($error);
        $this->assertTrue($DB->record_exists('tool_certificate_issues', ['userid' => $more[0]]));
    }

    /**
     * Everybody whose certificate failed gets it, with its message, once the cause is gone, and nobody gets it twice.
     */
    public function test_every_certificate_that_failed_is_sent_after_the_repair(): void {
        global $DB;

        [, $students] = $this->create_automatic_activity(4);
        [, $others] = $this->create_automatic_activity(1);
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $sent = fn(): array => array_map(fn(\stdClass $message): int => (int) $message->useridto, $sink->get_messages());
        $files = fn(): int => $DB->count_records_select(
            'files',
            "component = 'tool_certificate' AND filearea = 'issues' AND filename <> '.'"
        );

        // The disk stays full for the whole run.
        $this->with_failing_certificates(5, function (): void {
            [$error] = $this->run_task();
            $this->assertEquals(5, $error->a);
        });
        $this->assertSame([], $sent());
        $this->assertSame(0, $files());
        $this->assertCount(5, \core\task\manager::get_adhoc_tasks(task\finish_issue_task::class));

        // One was revoked meanwhile, a manager had another one drawn and sent, and one belongs to a suspended account.
        $DB->set_field('user', 'suspended', 1, ['id' => $students[3]]);
        $issues = $DB->get_records('tool_certificate_issues', null, '', 'userid, id, templateid');
        \tool_certificate\template::instance($issues[$students[0]]->templateid)->revoke_issue($issues[$students[0]]->id);
        \tool_certificate\template::instance($issues[$students[1]]->templateid)->create_issue_file(
            $DB->get_record('tool_certificate_issues', ['id' => $issues[$students[1]]->id]),
            true,
            true
        );
        $this->assertSame([$students[1]], $sent());

        // The next run issues only to the one who has no certificate any more; the retries finish the rest.
        [$error] = $this->run_task();
        $this->assertNull($error);
        $this->assertSame([$students[1], $students[0]], $sent());
        $sink->clear();
        $this->expectOutputRegex('/finished certificate issue/');
        $this->runAdhocTasks(task\finish_issue_task::class);
        $this->assertEqualsCanonicalizing([$students[2], $others[0]], $sent());
        $this->assertSame(4, $files());
        $unsent = $DB->get_fieldset_select('tool_certificate_issues', 'userid', 'emailed = 0');
        $this->assertSame([$students[3]], array_map('intval', $unsent));
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(task\finish_issue_task::class));
    }

    /**
     * A certificate that fails when the student opens the activity is finished later too, and one that does not is not.
     */
    public function test_a_certificate_that_failed_on_the_page_is_sent_after_the_repair(): void {
        global $DB;

        [$activity, $students] = $this->create_automatic_activity(2);
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $issue = fn(int $userid): int => helper::issue_certificate($DB->get_record('user', ['id' => $userid]), $activity);

        try {
            $this->with_failing_certificates(1, fn() => $issue($students[0]));
            $this->fail('The page is told that the certificate failed');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('disk full', $e->getMessage());
        }
        $issue($students[1]);
        $this->assertCount(1, $sink->get_messages());
        $sink->clear();

        // A retry that fails too ends as failed, which is what makes core try again.
        try {
            $this->with_failing_certificates(1, fn() => $this->runAdhocTasks(task\finish_issue_task::class));
            $this->fail('Core is told that the retry failed');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('disk full', $e->getMessage());
        }
        $this->assertSame([], $sink->get_messages());

        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(task\finish_issue_task::class));
        $this->expectOutputRegex('/finished certificate issue/');
        $this->runAdhocTasks(task\finish_issue_task::class);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($students[0], reset($messages)->useridto);
    }

    /**
     * An activity whose users cannot be worked out does not stop the ones after it.
     */
    public function test_an_activity_that_cannot_be_read_does_not_stop_the_others(): void {
        global $DB;

        [$broken, $students] = $this->create_automatic_activity(1);
        [, $others] = $this->create_automatic_activity(1);
        // An access restriction no version of Moodle writes: its tree has no list of conditions.
        $DB->set_field('course_modules', 'availability', '{"op":"&"}', ['id' => $broken->cmid]);
        rebuild_course_cache($broken->course, true);
        $sink = $this->redirectMessages();

        [$error, $output] = $this->run_task();

        $this->assertTrue($DB->record_exists('tool_certificate_issues', ['userid' => $others[0]]));
        $this->assertFalse($DB->record_exists('tool_certificate_issues', ['userid' => $students[0]]));
        $this->assertCount(1, $sink->get_messages());
        $this->assertSame('errorissuesfailed', $error->errorcode);
        $this->assertStringContainsString("failed coursecertificate {$broken->id}:", $output);
    }
}
