<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;

require dirname(__DIR__, 2) . '/bootstrap.php';

$args = $_SERVER['argv'] ?? [];
$service = (string)($args[1] ?? '');
$now = (string)($args[2] ?? '');
$resultPath = (string)($args[3] ?? '');

Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", [
    'threshold' => 50,
    'timeout' => 60,
    'min_requests' => 2,
    'window' => 60,
    'release' => 10,
    'cache_config' => 'test_redis',
    'counters_cache_config' => 'test_redis',
    'lock_config' => 'test_redis_lock',
]);
DateTime::setTestNow(new DateTime($now));

$breaker = new CircuitBreaker($service);
$breaker->isOpen();
$acquired = $breaker->getRecoveryStrategy()->allowsAttempt($breaker);
file_put_contents($resultPath, $acquired ? 'acquired' : 'denied');

if ($acquired) {
    sleep(1);
    $breaker->recordSuccess();
    file_put_contents($resultPath . '.done', 'closed');
}
