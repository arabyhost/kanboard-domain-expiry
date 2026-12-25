<?php

namespace Kanboard\Plugin\DomainExpiry\Action;

use Kanboard\Action\Base;
use Kanboard\Model\TaskModel;

/**
 * A rule of a project: the due date of a task is the day the domain in its title expires, or some days before it.
 */
class DomainDueDate extends Base
{
    public function getDescription()
    {
        return t('Set the due date to the day the domain name in the title expires');
    }

    public function getCompatibleEvents()
    {
        return [
            TaskModel::EVENT_DAILY_CRONJOB,
            TaskModel::EVENT_CREATE,
            TaskModel::EVENT_UPDATE,
        ];
    }

    public function getActionRequiredParameters()
    {
        return ['duration' => t('Days before the domain expires (0 for the day itself)')];
    }

    public function getEventRequiredParameters()
    {
        return [];
    }

    public function hasRequiredCondition(array $data)
    {
        return ! empty($data['tasks']) || ! empty($data['task']);
    }

    /**
     * @param  array $data the daily job sends all open tasks of the project, the other events send one
     * @return bool
     */
    public function doAction(array $data)
    {
        $changed = false;
        $before = max(0, (int) $this->getParam('duration')) * 86400;

        foreach ($data['tasks'] ?? [$data['task']] as $task) {
            $domain = $this->domainExpiryModel->read($task);

            if (empty($domain['expires']) || (int) $task['date_due'] === $domain['expires'] - $before) {
                continue;
            }

            $changed = $this->taskModificationModel->update([
                'id' => $task['id'],
                'date_due' => $domain['expires'] - $before,
            ]) || $changed;
        }

        return $changed;
    }
}
