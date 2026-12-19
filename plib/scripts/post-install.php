<?php

/**
 * After the installation and every update the only scheduled task: the synchronization every 5 minutes, with the lists of NSP.
 */
pm_Context::init('esapanel');

$scheduler = pm_Scheduler::getInstance();
$scheduler->removeAllTasks();

$task = new pm_Scheduler_Task();
// The minutes one by one: Plesk on Windows takes no steps, and makes of */5 a task of the Task Scheduler run every hour.
$task->setSchedule(['minute' => implode(',', range(0, 55, 5)), 'hour' => '*', 'dom' => '*', 'month' => '*', 'dow' => '*']);
$task->setCmd('sync.php');
$scheduler->putTask($task);

