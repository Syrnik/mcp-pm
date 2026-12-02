<?php

/**
 * pm_log_time — record time actually spent on a task (Task PMCP-581).
 *
 * Goes through pmTask::addTimeEntry(), the same domain path as the "Log time"
 * form of the pm backend and pm's REST pm.task.timeentry.add: it checks
 * canAddTimeEntry(), stores one row in pm_task_times, recalculates
 * pm_task.spent_hours and writes `time_entry_added` to the task history. Time
 * accumulates — each call is a separate entry; the task's spent time is the
 * sum of them.
 *
 * The entry is dated today: pmTask::addTimeEntry() does not take a date.
 *
 * pm's canAddTimeEntry() admits co-assignees through
 * $task['participants']['assignees'], which loadTaskEntity() does not fill in;
 * the participants are attached here, as pm's own timeEntryAddAction does.
 */
class pmMcpLogTimeTool extends pmMcpToolBase
{
    /** pm_task_times.hours is decimal(6,2). */
    const MAX_HOURS = 9999.99;

    public function getName()        { return 'pm_log_time'; }
    public function getRight()       { return 'pm_log_time'; }
    public function getDescription() { return _wp('Log time actually spent on a task, with an optional note on what it was spent on. Each call adds a separate time entry dated today; the task\'s spent time is the sum of its entries. Allowed to whoever may edit the task and to its assignees. Returns the created entry and the task\'s new spent time.'); }

    public function getInputSchema()
    {
        return array(
            'type'       => 'object',
            'required'   => array('task_id', 'hours'),
            'properties' => array(
                'task_id'     => self::taskRefSchema('The task to log time on.'),
                'hours'       => array(
                    'type'        => array('number', 'string'),
                    'description' => 'Time spent. A number of hours (1.5), or a string: "1.5", "1,5", "1:30", "1h 30m", "90m", "2h". Rounded to 0.01 h; must be greater than 0 and at most 9999.99 h.',
                ),
                'description' => array('type' => 'string', 'description' => 'What the time was spent on. Optional.'),
            ),
        );
    }

    public function execute(array $arguments, waSystem $system)
    {
        return $this->safeExecute(function () use ($arguments) {
            $hours = self::parseHours($arguments['hours'] ?? null);
            if ($hours === null) {
                return $this->softFail('invalid_param', _wp('Cannot read the time spent. Pass a number of hours (1.5) or a string such as "1:30", "1h 30m" or "90m".'));
            }
            if ($hours <= 0) {
                return $this->softFail('invalid_param', _wp('The time spent must be greater than 0 (at least 0.01 h).'));
            }
            if ($hours > self::MAX_HOURS) {
                return $this->softFail('invalid_param', sprintf(_wp('The time spent cannot exceed %s h in one entry.'), self::MAX_HOURS));
            }

            $description = isset($arguments['description']) && is_scalar($arguments['description'])
                ? trim((string) $arguments['description'])
                : '';
            $description = $description === '' ? null : $description;

            $row = pmMcpTaskHelper::loadAccessibleTask($this->argRef($arguments, 'task_id'));
            $task_id = (int) $row['id'];
            $row['participants'] = (new pmTaskParticipantModel())->getByTask($task_id);
            $entity = new pmTask($row);

            if (!$entity->canAddTimeEntry($this->getUserId())) {
                return $this->softFail('access_denied', _wp('You cannot log time on this task: it takes the right to edit the task or being its assignee.'));
            }

            $entry_id = (int) $entity->addTimeEntry($hours, $description, $this->getUserId());

            $entry = (new pmTaskTimesModel())->getById($entry_id);
            $user = wa()->getUser();
            $spent = (float) (new pmTaskModel())->select('spent_hours')->where('id = ?', $task_id)->fetchField();

            return $this->ok(array(
                'entry' => array(
                    'id'              => $entry_id,
                    'task_id'         => $task_id,
                    'full_number'     => pmMcpTaskHelper::formatNumber($task_id, (int) $row['project_id']),
                    'contact_id'      => $this->getUserId(),
                    'contact_name'    => trim((string) $user->getName()),
                    'hours'           => (float) ($entry['hours'] ?? $hours),
                    'description'     => $entry['description'] ?? $description,
                    'create_datetime' => $entry['create_datetime'] ?? null,
                ),
                'task' => array(
                    'id'              => $task_id,
                    'spent_hours'     => $spent,
                    'estimated_hours' => $row['estimated_hours'] === null ? null : (float) $row['estimated_hours'],
                ),
            ));
        });
    }

    /**
     * Turn the client's time value into hours rounded to 0.01.
     *
     * Accepts a JSON number, or a string: a decimal ("1.5", "1,5"), "H:MM"
     * ("1:30"), or units ("1h 30m", "90m", "2h", "1.5h"; also "ч"/"м"/"мин").
     *
     * @param mixed $value
     * @return float|null  null when the value cannot be read as a duration.
     */
    public static function parseHours($value)
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? round((float) $value, 2) : null;
        }
        if (!is_string($value)) {
            return null;
        }

        $s = mb_strtolower(trim($value), 'UTF-8');
        if ($s === '') {
            return null;
        }
        $s = str_replace(',', '.', $s);

        if (preg_match('/^\d+(?:\.\d+)?$/', $s)) {
            return round((float) $s, 2);
        }
        if (preg_match('/^(\d+):([0-5]?\d)$/', $s, $m)) {
            return round((int) $m[1] + (int) $m[2] / 60, 2);
        }
        if (preg_match('/^(?:(\d+(?:\.\d+)?)\s*(?:h|hr|hrs|hours?|ч|час(?:а|ов)?)\.?)?\s*(?:(\d+(?:\.\d+)?)\s*(?:m|min|mins|minutes?|м|мин(?:ут[аы]?)?)\.?)?$/u', $s, $m)
            && (($m[1] ?? '') !== '' || ($m[2] ?? '') !== '')
        ) {
            $h = ($m[1] ?? '') !== '' ? (float) $m[1] : 0.0;
            $min = ($m[2] ?? '') !== '' ? (float) $m[2] : 0.0;
            return round($h + $min / 60, 2);
        }
        return null;
    }
}
