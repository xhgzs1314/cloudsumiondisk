<?php
/**
 * Q-08 回归基线归档工具
 *
 * 用法：php tests/tools/archive-baseline.php [--label=round6-2026-12-21]
 * 产物：
 *   docs/qa/baseline/<label>/screenshots/*.png        最新 UI 审计截图基线副本
 *   docs/qa/baseline/<label>/ui-audit.json            UI 审计逐用例结果
 *   docs/qa/baseline/<label>/security-retest.json     安全复测逐项结果
 *   docs/qa/baseline/<label>/*.md                     报告副本（若存在）
 *   docs/qa/baseline/<label>/manifest.json            文件清单与 sha256、用例文件哈希、环境信息
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

$label = 'round6-' . date('Y-m-d');
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--label=')) {
        $label = preg_replace('/[^A-Za-z0-9_.-]/', '', substr($arg, 8)) ?: $label;
    }
}
$root = dirname(__DIR__, 2);
$qa = $root . '/docs/qa';
$dest = $qa . '/baseline/' . $label;
$destShots = $dest . '/screenshots';
if (!is_dir($destShots)) {
    @mkdir($destShots, 0777, true);
}
// 清理目标截图目录旧文件，保持归档快照与本次一致
foreach (glob($destShots . '/*.png') ?: [] as $old) {
    if (is_file($old)) {
        @unlink($old);
    }
}

$copied = [];
$copyIfExists = static function (string $src, string $dst) use (&$copied): void {
    if (is_file($src)) {
        copy($src, $dst);
        $copied[] = $dst;
    }
};

$screenshots = [];
$srcShots = $qa . '/screenshots';
if (is_dir($srcShots)) {
    foreach (glob($srcShots . '/*.png') ?: [] as $shot) {
        $name = basename($shot);
        copy($shot, $destShots . '/' . $name);
        $screenshots[] = [
            'name' => $name,
            'bytes' => filesize($destShots . '/' . $name),
            'sha256' => hash_file('sha256', $destShots . '/' . $name),
        ];
    }
}
usort($screenshots, static fn ($a, $b) => strcmp($a['name'], $b['name']));
$copyIfExists($qa . '/ui-audit.json', $dest . '/ui-audit.json');
$copyIfExists($qa . '/security-retest.json', $dest . '/security-retest.json');
$copyIfExists($qa . '/SECURITY-RETEST.md', $dest . '/SECURITY-RETEST.md');
$copyIfExists($qa . '/REGRESSION-BASELINE.md', $dest . '/REGRESSION-BASELINE.md');

// UI 审计统计（文件为结果数组）
$uiAuditSummary = null;
if (is_file($dest . '/ui-audit.json')) {
    $rows = json_decode((string)file_get_contents($dest . '/ui-audit.json'), true);
    if (is_array($rows)) {
        $ok = 0;
        $bad = 0;
        foreach ($rows as $row) {
            if (($row['status'] ?? '') === 'ok') {
                $ok++;
            } else {
                $bad++;
            }
        }
        $uiAuditSummary = ['total' => count($rows), 'ok' => $ok, 'failed' => $bad];
    }
}
$securitySummary = null;
if (is_file($dest . '/security-retest.json')) {
    $sec = json_decode((string)file_get_contents($dest . '/security-retest.json'), true);
    if (is_array($sec)) {
        $securitySummary = [
            'generated_at' => $sec['generated_at'] ?? '',
            'total' => $sec['total'] ?? null,
            'passed' => $sec['passed'] ?? null,
            'failed' => $sec['failed'] ?? null,
            'categories' => $sec['categories'] ?? [],
        ];
    }
}

// 用例文件哈希（E2E / 集成 / 单元 / 工具）
$caseFiles = [];
foreach (['tests/e2e', 'tests/integration', 'tests/unit', 'tests/tools'] as $dir) {
    foreach (glob($root . '/' . $dir . '/*') ?: [] as $file) {
        if (is_file($file)) {
            $caseFiles[] = [
                'path' => $dir . '/' . basename($file),
                'bytes' => filesize($file),
                'sha256' => hash_file('sha256', $file),
            ];
        }
    }
}
usort($caseFiles, static fn ($a, $b) => strcmp($a['path'], $b['path']));

$manifest = [
    'label' => $label,
    'generated_at' => date('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'os' => PHP_OS_FAMILY,
        'composer_lock_sha256' => is_file($root . '/composer.lock') ? hash_file('sha256', $root . '/composer.lock') : null,
    ],
    'ui_audit' => $uiAuditSummary,
    'security_retest' => $securitySummary,
    'screenshots' => $screenshots,
    'test_files' => $caseFiles,
    'copied_reports' => array_map(static fn ($p) => str_replace($root . '/', '', str_replace('\\', '/', $p)), $copied),
];
file_put_contents($dest . '/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");

echo json_encode([
    'label' => $label,
    'dest' => str_replace('\\', '/', $dest),
    'screenshots' => count($screenshots),
    'ui_audit' => $uiAuditSummary,
    'security_retest' => $securitySummary,
    'test_files' => count($caseFiles),
    'manifest' => str_replace('\\', '/', $dest . '/manifest.json'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
