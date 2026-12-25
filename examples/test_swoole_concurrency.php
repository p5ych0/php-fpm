<?php
/**
 * Swoole concurrency test: the ways a Swoole app runs work concurrently, without ext-parallel.
 *
 *   1. Coroutines + WaitGroup, with runtime hooks (sleep)
 *   2. Coroutine hook for pdo_pgsql (needs --enable-swoole-pgsql and TEST_PG_DSN; else SKIP)
 *   3. Swoole\Thread: CPU work in threads, results in Swoole\Thread\Map (needs --enable-swoole-thread)
 *   4. Swoole\Thread\Queue: producer/consumer between threads
 *   5. Server task workers: taskWaitMulti(), the mechanism behind Laravel Octane::concurrently()
 *   6. Regression: ext-parallel Runtime and a coroutine in one process (swoole#6262 follow-up)
 *
 * Usage: php test_swoole_concurrency.php
 *        TEST_PG_DSN='pgsql:host=pg;dbname=test' TEST_PG_USER=u TEST_PG_PASS=p php test_swoole_concurrency.php
 * Exit code: 0 if no test fails (SKIP is not a failure), 1 otherwise.
 */

use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\Runtime;
use Swoole\Thread;

// Thread entry: Swoole\Thread runs a script file, so this file is also the thread body.
$args = class_exists(Thread::class) ? Thread::getArguments() : null;
if (is_array($args) && ($args[0] ?? null) === '__thread__') {
    [, $mode] = $args;
    if ($mode === 'cpu') {
        [, , $i, $map, $arrived, $total] = $args;
        // Rendezvous: wait until every thread is alive. Threads that ran one after another would time out.
        $arrived->add(1);
        $deadline = microtime(true) + 10;
        while ($arrived->get() < $total && microtime(true) < $deadline) {
            usleep(1000);
        }
        $map["met$i"] = $arrived->get() >= $total;
        $map[$i] = fib(27 + $i % 2);
    } elseif ($mode === 'consumer') {
        [, , $queue, $map] = $args;
        $sum = 0;
        while (($job = $queue->pop(-1)) !== 'STOP') {
            $sum += $job * $job;
        }
        $map['sum'] = $sum;
    }
    return;
}

function fib(int $n): int
{
    return $n < 2 ? $n : fib($n - 1) + fib($n - 2);
}

$failed = 0;
function result(string $name, ?bool $ok, string $detail): void
{
    global $failed;
    $label = $ok === null ? 'SKIP' : ($ok ? 'PASS' : 'FAIL');
    if ($ok === false) {
        $failed++;
    }
    printf("[%s] %s: %s\n", $label, $name, $detail);
}

echo "=== Swoole concurrency test (swoole " . phpversion('swoole') . ", PHP " . PHP_VERSION . ") ===\n";

// 1. Coroutines with the sleep hook: 5 x 100 ms must take about 100 ms, not 500 ms.
$t = microtime(true);
$done = 0;
Coroutine\run(function () use (&$done) {
    Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
    $wg = new WaitGroup();
    for ($i = 0; $i < 5; $i++) {
        $wg->add();
        go(function () use ($wg, &$done) {
            usleep(100000); // blocking call, made non-blocking by the hook
            $done++;
            $wg->done();
        });
    }
    $wg->wait();
});
Runtime::enableCoroutine(0);
$ms = (microtime(true) - $t) * 1000;
result('coroutines + sleep hook', $done === 5 && $ms < 300, sprintf('5 x usleep(100ms) in %.0f ms', $ms));

// 2. pdo_pgsql under the coroutine hook: 5 x pg_sleep(0.2) must overlap.
$pgHook = defined('SWOOLE_HOOK_PDO_PGSQL');
$dsn = getenv('TEST_PG_DSN');
if (!$pgHook) {
    result('coroutine pdo_pgsql', false, 'SWOOLE_HOOK_PDO_PGSQL missing: swoole built without --enable-swoole-pgsql');
} elseif (!$dsn) {
    result('coroutine pdo_pgsql', null, 'set TEST_PG_DSN (and TEST_PG_USER, TEST_PG_PASS) to run');
} else {
    $t = microtime(true);
    $rows = [];
    $error = null;
    Coroutine\run(function () use ($dsn, &$rows, &$error) {
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        $wg = new WaitGroup();
        for ($i = 0; $i < 5; $i++) {
            $wg->add();
            go(function () use ($i, $dsn, $wg, &$rows, &$error) {
                try {
                    $pdo = new PDO($dsn, getenv('TEST_PG_USER') ?: null, getenv('TEST_PG_PASS') ?: null, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    ]);
                    $pdo->query('SELECT pg_sleep(0.2)');
                    $rows[$i] = (int) $pdo->query("SELECT $i + 1")->fetchColumn();
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                } finally {
                    $wg->done();
                }
            });
        }
        $wg->wait();
    });
    Runtime::enableCoroutine(0);
    $ms = (microtime(true) - $t) * 1000;
    ksort($rows);
    result('coroutine pdo_pgsql', $error === null && $rows === [1, 2, 3, 4, 5] && $ms < 700,
        $error ?? sprintf('5 x pg_sleep(200ms) in %.0f ms, rows=%s', $ms, json_encode(array_values($rows))));
}

// 3. Swoole\Thread: 4 threads of CPU work; results come back through Thread\Map.
if (!class_exists(Thread::class)) {
    result('Swoole\\Thread CPU work', false, 'Swoole\\Thread missing: swoole built without --enable-swoole-thread');
    result('Swoole\\Thread\\Queue', false, 'Swoole\\Thread missing');
} else {
    // The pass condition is the rendezvous in the thread body, not a speedup: on a loaded machine
    // thread start-up can cost more than this small amount of work.
    $expected = [];
    for ($i = 0; $i < 4; $i++) {
        $expected[$i] = fib(27 + $i % 2);
    }

    $arrived = new Thread\Atomic(0);
    $map = new Thread\Map();
    $t = microtime(true);
    $threads = [];
    for ($i = 0; $i < 4; $i++) {
        $threads[] = new Thread(__FILE__, '__thread__', 'cpu', $i, $map, $arrived, 4);
    }
    foreach ($threads as $th) {
        $th->join();
    }
    $thrMs = (microtime(true) - $t) * 1000;
    $got = [];
    $met = 0;
    for ($i = 0; $i < 4; $i++) {
        $got[$i] = $map[$i] ?? null;
        $met += ($map["met$i"] ?? false) ? 1 : 0;
    }
    result('Swoole\\Thread CPU work', $got === $expected && $met === 4,
        sprintf('%d of 4 threads alive at the same time, results %s, %.0f ms', $met, $got === $expected ? 'correct' : 'WRONG', $thrMs));

    // 4. Thread\Queue: one consumer thread sums squares sent by the main thread.
    $queue = new Thread\Queue();
    $out = new Thread\Map();
    $consumer = new Thread(__FILE__, '__thread__', 'consumer', $queue, $out);
    for ($i = 1; $i <= 100; $i++) {
        $queue->push($i, Thread\Queue::NOTIFY_ONE);
    }
    $queue->push('STOP', Thread\Queue::NOTIFY_ONE);
    $consumer->join();
    result('Swoole\\Thread\\Queue', ($out['sum'] ?? null) === 338350, 'sum of squares 1..100 = ' . var_export($out['sum'] ?? null, true));
}

// 5. Server task workers (what Octane::concurrently() uses): 4 x 200 ms tasks through taskWaitMulti().
$port = 19501;
$report = tempnam(sys_get_temp_dir(), 'swtask');
$server = new Swoole\Http\Server('127.0.0.1', $port, SWOOLE_BASE);
$server->set(['worker_num' => 1, 'task_worker_num' => 4, 'log_level' => SWOOLE_LOG_WARNING]);
$server->on('request', fn ($req, $res) => $res->end('ok'));
$server->on('task', function ($srv, $taskId, $srcWorker, $data) {
    usleep(200000);
    return ['n' => $data, 'pid' => getmypid()];
});
$server->on('workerStart', function ($srv, $workerId) use ($report) {
    if ($srv->taskworker) {
        return;
    }
    $t = microtime(true);
    $res = $srv->taskWaitMulti([1, 2, 3, 4], 5);
    file_put_contents($report, json_encode(['ms' => (microtime(true) - $t) * 1000, 'res' => $res]));
    $srv->shutdown();
});
$server->start();
$r = json_decode((string) file_get_contents($report), true);
@unlink($report);
$ns = array_column($r['res'] ?? [], 'n');
sort($ns);
$pids = count(array_unique(array_column($r['res'] ?? [], 'pid')));
result('server task workers (taskWaitMulti)', $ns === [1, 2, 3, 4] && $pids > 1 && ($r['ms'] ?? 1e9) < 600,
    sprintf('4 x 200 ms tasks in %.0f ms on %d task worker processes', $r['ms'] ?? -1, $pids));

// 6. Regression: a parallel\Runtime and a swoole coroutine in one process must not corrupt the heap.
// Runs in a child PHP so an abort is a reported failure, not a crash of this script.
if (!extension_loaded('parallel')) {
    result('parallel + coroutine in one process', null, 'ext-parallel not loaded');
} else {
    $code = '$r = new \parallel\Runtime(); echo $r->run(fn() => 1)->value();'
        . ' Swoole\Coroutine\run(function () { go(fn() => print("c")); });'
        . ' $r2 = new \parallel\Runtime(); echo $r2->run(fn() => 2)->value();';
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $lines, $rc);
    $out = implode(' ', $lines);
    result('parallel + coroutine in one process', $rc === 0 && $out === '1c2', "exit=$rc output=" . substr($out, 0, 80));
}

echo $failed === 0 ? "=== ALL PASSED ===\n" : "=== $failed FAILED ===\n";
exit($failed === 0 ? 0 : 1);
