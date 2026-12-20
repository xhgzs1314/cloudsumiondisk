<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 运行配置（private/settings.php）读写与结构化落盘（P2 A-02/A-06）
 */
final class Settings
{
    /** @var array<string,mixed>|null */
    private static ?array $cache = null;

    public static function reload(): void
    {
        self::$cache = null;
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        if (self::$cache === null) {
            $file = self::file();
            $values = is_file($file) ? include $file : [];
            self::$cache = is_array($values) ? $values : [];
        }
        return self::$cache;
    }

    public static function file(): string
    {
        return CSD_PRIVATE_PATH . '/settings.php';
    }

    /**
     * @param string $section 顶级配置段
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $section, mixed $default = null): mixed
    {
        $all = self::all();
        return array_key_exists($section, $all) ? $all[$section] : $default;
    }

    /**
     * 结构化写入一个配置段（原子替换，var_export）。
     * @param string $section
     * @param array<string,mixed> $values
     */
    public static function update(string $section, array $values): bool
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $section)) {
            return false;
        }
        $all = self::all();
        $all[$section] = $values;
        $file = self::file();
        $content = "<?php\n/**\n * 站点运行配置（P2 A-02/A-06 结构化写入）\n */\nreturn "
            . var_export($all, true) . ";\n";
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        @chmod($file, 0600);
        self::$cache = $all;
        return true;
    }

    public static function value(string $section, string $key, mixed $default = null): mixed
    {
        $sectionValues = self::get($section, []);
        if (!is_array($sectionValues) || !array_key_exists($key, $sectionValues)) {
            return $default;
        }
        return $sectionValues[$key];
    }
}
