<?php
/**
 * 一键全量回归（P2 A-10）
 * 用法：php tests/run-all.php
 * 内容：全量语法检查 → 静态安全门禁 → PHPUnit(单元+集成) → P0 定向 → 迁移升降级 →
 *      无头 E2E（p0-http / console-auth / ui-audit / p2-e2e / p3-e2e / p4-e2e / p4-dptl-e2e / p4-security-retest）
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$php = PHP_BINARY;
$summary = [];
$failed = 0;

function runCmd(string $name, array $cmd, string $cwd = '', bool $quiet = true): array
{
    global $root, $summary, $failed;
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes, $cwd !== '' ? $cwd : $root);
    if (!is_resource($proc)) {
        $failed++;
        $summary[] = "FAIL $name (proc_open)";
        echo "FAIL $name (proc_open)\n";
        return [1, '', 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code === 0) {
        $summary[] = "PASS $name";
        echo "PASS $name\n";
    } else {
        $failed++;
        $summary[] = "FAIL $name (exit=$code)";
        echo "FAIL $name (exit=$code)\n";
        echo "--- output ---\n" . substr((string)$out . (string)$err, -4000) . "\n--------------\n";
    }
    return [$code, (string)$out, (string)$err];
}

function printRunState(string $name, bool $ok, string $detail = ''): void
{
    global $summary, $failed;
    if ($ok) {
        $summary[] = "PASS $name" . ($detail !== '' ? " ($detail)" : '');
        echo "PASS $name" . ($detail !== '' ? " ($detail)" : '') . "\n";
    } else {
        $failed++;
        $summary[] = "FAIL $name" . ($detail !== '' ? " :: $detail" : '');
        echo "FAIL $name" . ($detail !== '' ? " :: $detail" : '') . "\n";
    }
}

// ---------- 1. 全量首方 PHP 语法检查 ----------
echo "== 1. php -l first-party ==\n";
$lintFiles = [];
foreach (['src', 'views', 'public', 'migrations', 'bin', 'tests'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $path = str_replace('\\', '/', $file->getPathname());
        if (str_contains($path, '/tests/tools/') || str_contains($path, '/vendor/')) {
            continue;
        }
        $lintFiles[] = $file->getPathname();
    }
}
$rootPhp = glob($root . '/*.php') ?: [];
$lintFiles = array_merge($lintFiles, $rootPhp);
$lintBad = [];
foreach ($lintFiles as $file) {
    [$code, $out, $err] = runCmdQuiet([PHP_BINARY, '-l', $file]);
    if ($code !== 0) {
        $lintBad[] = $file . ': ' . trim($out . $err);
    }
}
printRunState('php -l all first-party files', empty($lintBad), count($lintFiles) . ' files' . ($lintBad ? '; ' . implode(' | ', array_slice($lintBad, 0, 3)) : ''));

function runCmdQuiet(array $cmd): array
{
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [1, '', 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string)$out, (string)$err];
}

// ---------- 2. 静态门禁 ----------
echo "== 2. static gates ==\n";
function scanFiles(array $dirs, array $extensions): array
{
    global $root;
    $files = [];
    foreach ($dirs as $dir) {
        $path = $root . '/' . $dir;
        if (is_file($path)) {
            $files[] = $path;
            continue;
        }
        if (!is_dir($path)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }
    }
    return $files;
}

$appFiles = scanFiles(['src', 'views', 'public/index.php', 'public/ast/ui', 'migrations', 'bin', 'bootstrap.php'], ['php', 'js']);
$gate = static function (string $name, callable $matcher) use ($appFiles): void {
    $hits = [];
    foreach ($appFiles as $file) {
        $content = (string)file_get_contents($file);
        if ($matcher($content)) {
            $hits[] = str_replace('\\', '/', substr($file, strlen(dirname(__DIR__)) + 1));
        }
    }
    printRunState($name, empty($hits), empty($hits) ? '' : implode(', ', array_slice($hits, 0, 6)));
};
// 仅匹配 PHP eval 语言结构与 JS new Function；排除 phpredis 合法方法调用 $redis->eval( Lua )
$gate('no eval / new Function in first-party code', static fn (string $c): bool => (bool)preg_match('/(?<![>:\w])eval\s*\(|new\s+Function\s*\(/', $c));
$gate('no new mysqli in first-party code', static fn (string $c): bool => (bool)preg_match('/new\s+mysqli\b/', $c));
$gate('no require/include of request superglobals', static fn (string $c): bool => (bool)preg_match('/(require|include)(_once)?\s*\(\s*\$_(POST|GET|REQUEST|COOKIE)/i', $c));
$gate('no interpolated query() SQL strings', static fn (string $c): bool => (bool)preg_match('/->query\s*\(\s*["\'][^"\']*\$/', $c));
$gate('no hardcoded legacy keys in app code', static fn (string $c): bool => (bool)preg_match('/yhsdylpo9342|yhalpomxhys0183|xhpayencrypt|yhredis1/', $c));
$gate('no TLS verification disabled', static fn (string $c): bool => (bool)preg_match('/SSL_VERIFYPEER[^,\n]*,\s*false|[\'"]verify[\'"]\s*=>\s*false/i', $c));
$gate('no jsjiami/obfuscated inline login script', static fn (string $c): bool => str_contains($c, 'jsjiami.com'));

$viewFiles = scanFiles(['views'], ['php']);
$styleHits = [];
foreach ($viewFiles as $file) {
    if (str_contains((string)file_get_contents($file), '<style')) {
        $styleHits[] = basename($file);
    }
}
printRunState('no page-level <style> in views', empty($styleHits), implode(',', $styleHits));
$publicPhp = scanFiles(['public'], ['php']);
$publicPhp = array_values(array_filter($publicPhp, static fn ($f) => !str_contains(str_replace('\\', '/', $f), '/public/ast/') && !str_contains(str_replace('\\', '/', $f), '/public/yhxplus/')));
printRunState('public/ contains only index.php as PHP entry', count($publicPhp) === 1 && basename($publicPhp[0]) === 'index.php', 'count=' . count($publicPhp));

// ---------- 3. PHPUnit ----------
echo "== 3. PHPUnit ==\n";
runCmd('phpunit unit+integration', [$php, $root . '/tools/phpunit.phar', '--configuration', $root . '/phpunit.xml']);

// ---------- 4. P0 regressions ----------
echo "== 4. P0 regression ==\n";
runCmd('p0-verify', [$php, $root . '/tests/p0-verify.php']);
runCmd('p0-integration', [$php, $root . '/tests/p0-integration.php']);
runCmd('p0-token-bind', [$php, $root . '/tests/p0-token-bind.php']);

// ---------- 5. Migration up/down/up ----------
echo "== 5. migration up/down/up ==\n";
runCmd('migration framework up/down/up', [$php, $root . '/tests/integration/migration-test.php']);

// ---------- 6. HTTP server + E2E ----------
echo "== 6. seed + E2E (php -S -t public) ==\n";
runCmd('seed demo data', [$php, $root . '/tests/e2e/seed.php']);
$port = 8123;
$probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);
if (is_resource($probe)) {
    fclose($probe);
    printRunState('test port 8123 available', false, 'port already in use; stop old php -S first');
} else {
    $serverLog = $root . '/private/logs/test-server.log';
    $server = proc_open(
        [$php, '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/tests/e2e/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
        $serverPipes,
        $root
    );
    if (!is_resource($server)) {
        printRunState('start php -S server', false, 'proc_open failed');
    } else {
        @fclose($serverPipes[0]);
        $started = false;
        for ($i = 0; $i < 40; $i++) {
            $p = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($p)) {
                fclose($p);
                $started = true;
                break;
            }
            usleep(125000);
        }
        printRunState('start php -S server', $started, 'public/index.php single entry');
        if ($started) {
            runCmd('p0-http-verify.ps1', ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $root . '/tests/p0-http-verify.ps1']);
            runCmd('console-auth-e2e.cjs', ['node', $root . '/tests/e2e/console-auth-e2e.cjs']);
            runCmd('ui-audit.cjs', ['node', $root . '/tests/e2e/ui-audit.cjs']);
            runCmd('p2-e2e.cjs', ['node', $root . '/tests/e2e/p2-e2e.cjs']);
            runCmd('p3-e2e.cjs', ['node', $root . '/tests/e2e/p3-e2e.cjs']);
            runCmd('p4-e2e.cjs', ['node', $root . '/tests/e2e/p4-e2e.cjs']);
            runCmd('p4-dptl-e2e.cjs', ['node', $root . '/tests/e2e/p4-dptl-e2e.cjs']);
            runCmd('p4-security-retest.cjs', ['node', $root . '/tests/e2e/p4-security-retest.cjs']);
        }
        proc_terminate($server);
        proc_close($server);
    }
}

echo "\n================ SUMMARY ================\n";
foreach ($summary as $line) {
    echo $line . "\n";
}
echo "\nRESULT=" . ($failed === 0 ? 'ALL PASS' : ($failed . ' FAILED')) . ' (checks=' . count($summary) . ")\n";
exit($failed === 0 ? 0 : 1);
