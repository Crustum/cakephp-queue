<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Cake\Cache\Engine\ArrayEngine;
use LogicException;

/**
 * Array cache engine whose delete always fails, for
 * unique-entry free failure tests.
 */
class ThrowingDeleteCacheEngine extends ArrayEngine
{
    /**
     * @param string $key Cache key
     * @return bool
     * @throws \LogicException Always
     */
    public function delete(string $key): bool
    {
        throw new LogicException('delete down');
    }
}
