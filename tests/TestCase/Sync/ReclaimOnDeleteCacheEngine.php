<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Cake\Cache\Engine\ArrayEngine;

/**
 * Array cache engine reproducing the unique-claim release race: on the
 * first `delete()`, a successor token is written and then deleted, as
 * if a successor reclaimed the identity between the release read and
 * the delete in `SyncJobRunner::releaseUniqueClaim()`.
 */
class ReclaimOnDeleteCacheEngine extends ArrayEngine
{
    /**
     * @var string|null Successor token written on first delete; null disables the reclaim
     */
    public static ?string $successorToken = null;

    /**
     * @var bool
     */
    protected bool $reclaimed = false;

    /**
     * @param string $key Cache key
     * @return bool
     */
    public function delete(string $key): bool
    {
        if (!$this->reclaimed && static::$successorToken !== null) {
            $this->reclaimed = true;
            $this->set($key, static::$successorToken);
        }

        return parent::delete($key);
    }
}
