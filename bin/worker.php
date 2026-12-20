<?php
/**
 * 队列常驻 Worker（P2 A-08）
 * 用法：php bin/worker.php [--once] [--max=N] [--sleep=ms]
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Jobs\Worker;

$args = array_slice($argv, 1);
$once = in_array('--once', $args, true);
$max = 0;
$sleep = 500;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--max=')) {
        $max = max(0, (int)substr($arg, 6));
    } elseif (str_starts_with($arg, '--sleep=')) {
        $sleep = max(0, (int)substr($arg, 8));
    }
}
$worker = new Worker();
if ($once) {
    $result = $worker->runOnce(0);
    echo json_encode($result ?? ['status' => 'idle'], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}
echo "worker started\n";
$processed = $worker->run($max, $sleep);
echo json_encode(['processed' => count($processed)], JSON_UNESCAPED_UNICODE) . PHP_EOL;
