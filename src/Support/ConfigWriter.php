<?php
declare(strict_types=1);

namespace App\Support;

/**
 * PHP 配置数组的安全写入（结构化 var_export，杜绝把输入拼进源码）
 * 保留为配置迁移/工具脚本使用的通用工具；生产配置读写走 Settings::update。
 */
final class ConfigWriter
{
    /** @param array<string,mixed> $values */
    public static function updateArray(string $file, string $varName, array $values): bool
    {
        if (!is_file($file) || !is_writable($file)) {
            return false;
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $varName)) {
            return false;
        }
        $content = (string)file_get_contents($file);
        $export = var_export($values, true);
        $replacement = '$' . $varName . ' = ' . $export . ';';
        $pattern = '/\$' . preg_quote($varName, '/') . '\s*=\s*(?:array\s*\(|[\[]).*?\);/s';
        $updated = preg_replace($pattern, $replacement, $content, 1, $count);
        if ($updated === null || $count < 1) {
            return false;
        }
        return file_put_contents($file, $updated, LOCK_EX) !== false;
    }
}
