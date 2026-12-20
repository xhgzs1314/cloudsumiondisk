<?php
/**
 * 队列状态查询（P2 A-08）
 * 用法：php bin/queue-status.php [--id=<jobId>]
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Jobs\Queue;

$id = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--id=')) {
        $id = substr($arg, 5);
    }
}
$queue = new Queue();
if ($id !== null) {
    $job = $queue->status($id);
    echo json_encode($job ?? ['error' => 'job not found'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit($job === null ? 1 : 0);
}
echo json_encode($queue->stats(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
