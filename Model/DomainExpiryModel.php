<?php

namespace Kanboard\Plugin\DomainExpiry\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\DomainExpiry\Lookup\Name;
use Kanboard\Plugin\DomainExpiry\Lookup\Registry;

/**
 * What is known about the domain of a task. It is kept with the task, so that a registry is asked rarely.
 */
class DomainExpiryModel extends Base
{
    private const KEY = 'domain_expiry';

    /** Seconds that one page may spend on registries. What is left waits for the daily job, which has no such limit. */
    private const PATIENCE = 8;

    private $registry;
    private $spent = 0.0;

    /**
     * @return array|null null for a task without a domain name, or with one that could not be read yet. Otherwise:
     *     name (as written in the task), domain (as registered), expires (a time or null), registrar, trouble ("hold",
     *     "redemption", "delete" or empty), note (why there is no date: "unknown", "unpublished", "unreachable" or empty)
     */
    public function read(array $task)
    {
        $names = Name::all($task['reference'] ?? '') ?: Name::all($task['title'] ?? '');
        $kept = $this->kept($task['id']);

        if ($names === [] && $kept === null) {
            return null;
        }

        if ($kept !== null && in_array($kept['name'], $names, true) && $kept['again'] > time()) {
            return $kept;
        }

        if (PHP_SAPI !== 'cli' && $this->spent > self::PATIENCE) {
            return null;
        }

        $started = microtime(true);
        $found = null;

        foreach ($names as $name) {
            // "Update index.php" has no domain name in it: there is no ending .php.
            if ($found = $this->registry()->read($name)) {
                $found['name'] = $name;
                break;
            }
        }

        $this->spent += microtime(true) - $started;

        if ($found === null) {
            $this->taskMetadataModel->remove($task['id'], self::KEY);
            return null;
        }

        $rest = $this->rest($found);

        if ($found['note'] === 'unreachable' && $kept !== null && $kept['name'] === $found['name']) {
            $found = $kept;
        }

        $found['again'] = time() + $rest;
        $this->taskMetadataModel->save($task['id'], [self::KEY => json_encode($found)]);

        return $found;
    }

    /** What the page of a task shows. It never asks a registry. */
    public function kept($taskId)
    {
        $kept = json_decode((string) $this->taskMetadataModel->get($taskId, self::KEY), true);

        return is_array($kept) && isset($kept['name'], $kept['again']) ? $kept : null;
    }

    /**
     * Seconds until a registry is asked again: a week when the date is far away, a day when it is near or unknown. A little
     * less, as the daily job does not start to the second.
     */
    private function rest(array $found)
    {
        if ($found['note'] === 'unreachable') {
            return 3600;
        }

        return $found['expires'] > time() + 90 * 86400 ? 6 * 86400 + 72000 : 72000;
    }

    private function registry()
    {
        return $this->registry ?? $this->registry = new Registry($this->httpClient);
    }
}
