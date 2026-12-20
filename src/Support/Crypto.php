<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 兼容历史数据的对称加解密（RC4 变体，密钥 md5）
 * 保留旧算法以兼容历史加密 URL/配置；新功能不再依赖它做安全边界。
 */
final class Crypto
{
    public static function encrypt(string $string, string $operation, string $key = ''): string
    {
        if ($key === '') {
            $key = (string)Config::get('app_key', '');
        }
        $key = md5($key);
        $keyLength = strlen($key);
        $string = $operation === 'D'
            ? (string)base64_decode($string)
            : substr(md5($string . $key), 0, 8) . $string;
        $stringLength = strlen($string);
        $rndkey = [];
        $box = [];
        $result = '';
        for ($i = 0; $i <= 255; $i++) {
            $rndkey[$i] = ord($key[$i % $keyLength]);
            $box[$i] = $i;
        }
        for ($j = $i = 0; $i < 256; $i++) {
            $j = ($j + $box[$i] + $rndkey[$i]) % 256;
            $tmp = $box[$i];
            $box[$i] = $box[$j];
            $box[$j] = $tmp;
        }
        for ($a = $j = $i = 0; $i < $stringLength; $i++) {
            $a = ($a + 1) % 256;
            $j = ($j + $box[$a]) % 256;
            $tmp = $box[$a];
            $box[$a] = $box[$j];
            $box[$j] = $tmp;
            $result .= chr(ord($string[$i]) ^ ($box[($box[$a] + $box[$j]) % 256]));
        }
        if ($operation === 'D') {
            if (substr($result, 0, 8) === substr(md5(substr($result, 8) . $key), 0, 8)) {
                return substr($result, 8);
            }
            return '';
        }
        return str_replace('=', '', base64_encode($result));
    }

    public static function decryptWithKeyRing(string $cipher): string
    {
        $plain = self::encrypt($cipher, 'D', (string)Config::get('app_key', ''));
        if ($plain !== '') {
            return $plain;
        }
        $ring = Config::get('app_keys', []);
        if (is_array($ring)) {
            foreach ($ring as $oldKey) {
                if (!is_string($oldKey) || $oldKey === '') {
                    continue;
                }
                $value = self::encrypt($cipher, 'D', $oldKey);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return '';
    }

    public static function encodeId(string $id): string
    {
        return self::encrypt($id, 'E', (string)Config::get('app_key', ''));
    }

    public static function decodeId(string $cipher): string
    {
        return self::decryptWithKeyRing($cipher);
    }
}
