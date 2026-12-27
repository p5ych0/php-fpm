<?php
/**
 * Swoole putenv() regression test (issue #3).
 *
 * The thread build of swoole replaces putenv(). Without patches/swoole-putenv.patch, a second putenv()
 * of the same variable frees a string that the C environment still points to, and PHP crashes later.
 * Each case runs in a child PHP, so a crash is a reported failure and not the end of this script.
 *
 * Usage: php test_swoole_putenv.php
 * Exit code: 0 if all cases pass, 1 otherwise.
 */

// Swoole\Thread runs a script file, so this file is also the thread body.
$args = class_exists(Swoole\Thread::class) ? Swoole\Thread::getArguments() : null;
if (is_array($args) && ($args[0] ?? null) === '__thread__') {
    for ($i = 0; $i < 300; $i++) {
        putenv('SHARED=' . str_repeat(chr(97 + $args[1]), 20 + ($i * 37) % 2000));
        getenv('SHARED');
        if ($i % 10 === 9) {
            putenv('SHARED');
        }
    }
    putenv("OWN{$args[1]}=done");
    return;
}

$cases = [
    // [code, expected output]
    'overwrite, long values' => [
        'putenv("A=" . str_repeat("a", 200000)); putenv("A=" . str_repeat("b", 200000));'
        . ' echo getenv("A") === str_repeat("b", 200000) ? "ok" : "wrong value";',
        'ok',
    ],
    // One round is one application boot that loads .env, as in a PHPUnit run of a Laravel application.
    'overwrite, 50 rounds of 30 variables' => [
        'for ($r = 0; $r < 50; $r++) for ($k = 0; $k < 30; $k++) putenv("KEY$k=" . str_repeat(chr(97 + $r % 26), 1 + ($r * 37 + $k * 11) % 300));'
        . ' $n = 0; foreach (getenv() as $k => $v) $n += str_starts_with($k, "KEY") && trim($v, "x") === "" ? 1 : 0; echo $n;'
        . ' echo "/", trim(shell_exec("env | grep -c ^KEY"));',
        '30/30',
    ],
    'unset after set' => [
        'putenv("A=" . str_repeat("a", 200000)); putenv("A"); putenv("B=short"); putenv("B");'
        . ' echo var_export(getenv("A"), true), var_export(getenv("B"), true), trim(shell_exec("env | grep -c ^[AB]="));',
        'falsefalse0',
    ],
];
if (class_exists(Swoole\Thread::class)) {
    $file = var_export(__FILE__, true);
    $cases['same variable from 8 threads'] = [
        "\$t = []; for (\$i = 0; \$i < 8; \$i++) \$t[] = new Swoole\\Thread($file, '__thread__', \$i);"
        . ' foreach ($t as $th) $th->join(); $n = 0; for ($i = 0; $i < 8; $i++) $n += getenv("OWN$i") === "done" ? 1 : 0; echo $n;',
        '8',
    ];
}

echo '=== Swoole putenv() test (swoole ' . phpversion('swoole') . ', PHP ' . PHP_VERSION . ") ===\n";
$failed = 0;
foreach ($cases as $name => [$code, $expected]) {
    $lines = [];
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $lines, $rc);
    $out = implode(' ', $lines);
    $ok = $rc === 0 && $out === $expected;
    $failed += $ok ? 0 : 1;
    printf("[%s] %s: exit=%d output=%s\n", $ok ? 'PASS' : 'FAIL', $name, $rc, substr($out, 0, 80));
}
echo $failed === 0 ? "=== ALL PASSED ===\n" : "=== $failed FAILED ===\n";
exit($failed === 0 ? 0 : 1);
