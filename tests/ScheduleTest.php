<?php

/**
 * The scheduler of Plesk, in memory: the tasks put.
 */
class pm_Scheduler
{
    /** @var list<pm_Scheduler_Task> */
    public static $tasks = [];

    public static function getInstance(): self
    {
        return new self();
    }

    public function removeAllTasks(): void
    {
        self::$tasks = [];
    }

    public function putTask(pm_Scheduler_Task $task): void
    {
        self::$tasks[] = $task;
    }
}

class pm_Scheduler_Task
{
    /** @var array<string, string> */
    public $schedule = [];

    /** @var string */
    public $cmd = '';

    /**
     * @param  array<string, string>  $schedule
     */
    public function setSchedule(array $schedule): void
    {
        $this->schedule = $schedule;
    }

    public function setCmd(string $cmd): void
    {
        $this->cmd = $cmd;
    }
}

class pm_Context
{
    public static function init(string $id): void {}
}

function test_the_synchronization_is_scheduled_every_5_minutes_without_steps(): void
{
    // As after an update: the task of before is replaced.
    pm_Scheduler::$tasks = [new pm_Scheduler_Task()];

    require __DIR__ . '/../plib/scripts/post-install.php';

    same(1, count(pm_Scheduler::$tasks));
    same('sync.php', pm_Scheduler::$tasks[0]->cmd);
    same(['minute' => '0,5,10,15,20,25,30,35,40,45,50,55', 'hour' => '*', 'dom' => '*', 'month' => '*', 'dow' => '*'], pm_Scheduler::$tasks[0]->schedule, 'Plesk on Windows makes of */5 a task run every hour');
}
