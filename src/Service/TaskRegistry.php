<?php

namespace Kalakotra\WebCronjob\Service;

use ReflectionClass;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Dev\BuildTask;

/**
 * Finds the tasks that sake can run.
 *
 * TaskRunner::getTaskList() is not used because it depends on the permissions
 * of the current user, and the cron request has no user.
 */
class TaskRegistry
{
    use Injectable;

    /** @return array<string, string> Command name => label */
    public function getTasks(): array
    {
        $tasks = [];
        foreach (ClassInfo::subclassesFor(BuildTask::class, false) as $class) {
            if (
                (new ReflectionClass($class))->isAbstract()
                || !BuildTask::singleton($class)->isEnabled()
                || !$class::canRunInCli()
            ) {
                continue;
            }
            $tasks[$class::getName()] = BuildTask::singleton($class)->getTitle() . ' (' . $class::getName() . ')';
        }
        asort($tasks, SORT_NATURAL | SORT_FLAG_CASE);
        return $tasks;
    }

    public function getTitle(string $name): string
    {
        foreach (ClassInfo::subclassesFor(BuildTask::class, false) as $class) {
            if (!(new ReflectionClass($class))->isAbstract() && $class::getName() === $name) {
                return mb_substr(BuildTask::singleton($class)->getTitle(), 0, 255);
            }
        }
        return $name;
    }
}
