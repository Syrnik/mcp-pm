<?php
/**
 * pm_log_time (Task PMCP-581): parsing of the time value, the write through
 * pmTask::addTimeEntry() — entries accumulate into spent_hours and show up in
 * pm_get_task — and who may log time (task.edit or an assignee, co-assignees
 * included).
 *
 * @author Serge Rodovnichenko <serge@syrnik.com>
 * @copyright Serge Rodovnichenko, 2026
 */

declare(strict_types=1);

class pmMcpLogTimeToolTest extends pmMcpIntegrationTestCase
{
    private function makeTask(string $subject = 'ZZ Timed'): array
    {
        $r = $this->callTool(new pmMcpCreateTaskTool(), array(
            'project_id' => $this->project_id,
            'subject'    => $subject,
            'type_slug'  => $this->defaultTypeSlug(),
        ));
        $this->assertTrue($r['ok'], json_encode($r));
        return $r;
    }

    /**
     * A second contact that is neither the pm admin nor the task's editor by
     * default; skips the test when the install has none.
     */
    private function plainContact(): int
    {
        $other = $this->otherContactId();
        if ($other === null) {
            $this->markTestSkipped('install has no second contact');
        }
        wa()->setUser(new waUser($other));
        $is_admin = wa()->getUser()->isAdmin('pm');
        wa()->setUser(new waUser(1));
        if ($is_admin) {
            $this->markTestSkipped('the second contact is a pm admin');
        }
        return $other;
    }

    private function logAs(int $contact_id, array $args): array
    {
        wa()->setUser(new waUser($contact_id));
        try {
            return $this->callTool(new pmMcpLogTimeTool(), $args);
        } finally {
            wa()->setUser(new waUser(1));
        }
    }

    public function testParseHours(): void
    {
        $cases = array(
            array(1.5, 1.5),
            array(2, 2.0),
            array('1.5', 1.5),
            array('1,5', 1.5),
            array(' 3 ', 3.0),
            array('1:30', 1.5),
            array('0:45', 0.75),
            array('1h 30m', 1.5),
            array('1h30m', 1.5),
            array('2h', 2.0),
            array('1.5h', 1.5),
            array('90m', 1.5),
            array('20 min', 0.33),
            array('1 ч 15 мин', 1.25),
            array('0.004', 0.0),
        );
        foreach ($cases as $c) {
            $this->assertSame($c[1], pmMcpLogTimeTool::parseHours($c[0]), var_export($c[0], true));
        }
        foreach (array('', 'abc', '1:75', 'h', '1x', null, true, array(1)) as $bad) {
            $this->assertNull(pmMcpLogTimeTool::parseHours($bad), var_export($bad, true));
        }
    }

    public function testLogTimeAccumulatesAndShowsOnTheCard(): void
    {
        $created = $this->makeTask();
        $full = $created['task']['full_number'];

        $r1 = $this->callTool(new pmMcpLogTimeTool(), array(
            'task_id'     => $full,
            'hours'       => '1:30',
            'description' => '  Code review  ',
        ));
        $this->assertTrue($r1['ok'], json_encode($r1));
        $this->assertSame(1.5, $r1['entry']['hours']);
        $this->assertSame('Code review', $r1['entry']['description']);
        $this->assertSame((int) $created['task_id'], $r1['entry']['task_id']);
        $this->assertSame($full, $r1['entry']['full_number']);
        $this->assertSame(1, $r1['entry']['contact_id']);
        $this->assertSame(1.5, $r1['task']['spent_hours']);

        $r2 = $this->callTool(new pmMcpLogTimeTool(), array('task_id' => $created['task_id'], 'hours' => 0.25));
        $this->assertTrue($r2['ok'], json_encode($r2));
        $this->assertNull($r2['entry']['description'], 'no description is stored as null');
        $this->assertSame(1.75, $r2['task']['spent_hours'], 'entries accumulate');

        $card = $this->callTool(new pmMcpGetTaskTool(), array('task_id' => $created['task_id']));
        $this->assertTrue($card['ok'], json_encode($card));
        $this->assertSame(1.75, $card['task']['spent_hours']);
        $this->assertSame(1.75, $card['task']['logged_hours']);
        $this->assertEqualsCanonicalizing(
            array((int) $r1['entry']['id'], (int) $r2['entry']['id']),
            array_column($card['task']['time_entries'], 'id')
        );

        $log = (new pmActivityLogModel())->select('COUNT(*)')
            ->where('task_id = ? AND action = ?', (int) $created['task_id'], 'time_entry_added')
            ->fetchField();
        $this->assertSame(2, (int) $log, 'each entry is written to the task history');
    }

    public function testRejectsBadHours(): void
    {
        $created = $this->makeTask();
        foreach (array('abc', 0, '0:00', -1, 10000) as $bad) {
            $r = $this->callTool(new pmMcpLogTimeTool(), array('task_id' => $created['task_id'], 'hours' => $bad));
            $this->assertFalse($r['ok'], var_export($bad, true));
            $this->assertSame('invalid_param', $r['error_code']);
        }
        $this->assertSame(array(), (new pmTaskTimesModel())->getByTask((int) $created['task_id']), 'nothing written');
    }

    public function testUnknownTask(): void
    {
        $r = $this->callTool(new pmMcpLogTimeTool(), array('task_id' => '999999999', 'hours' => 1));
        $this->assertFalse($r['ok']);
        $this->assertSame('not_found', $r['error_code']);
    }

    public function testViewerCannotLogTimeButCoAssigneeCan(): void
    {
        $other = $this->plainContact();
        (new pmProjectUserModel())->add($this->project_id, $other, 'viewer');
        $created = $this->makeTask();
        $task_id = (int) $created['task_id'];

        $denied = $this->logAs($other, array('task_id' => $task_id, 'hours' => 1));
        $this->assertFalse($denied['ok'], json_encode($denied));
        $this->assertSame('access_denied', $denied['error_code']);

        // A co-assignee (task participant, not the main assignee) may log time,
        // as in pm's own form.
        (new pmTaskParticipantModel())->add($task_id, $other, 'assignee', 1);
        $allowed = $this->logAs($other, array('task_id' => $task_id, 'hours' => 1));
        $this->assertTrue($allowed['ok'], json_encode($allowed));
        $this->assertSame($other, $allowed['entry']['contact_id']);
        $this->assertSame(1.0, $allowed['task']['spent_hours']);
    }
}
