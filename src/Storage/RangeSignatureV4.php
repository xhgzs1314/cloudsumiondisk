<?php
declare(strict_types=1);

namespace App\Storage;

use Aws\Signature\S3SignatureV4;

/**
 * 第五轮：带 Range 约束的 S3 SigV4 预签名（Range-Bound Presigned URL）
 *
 * AWS SDK 默认在预签名时把 Range 列入签名黑名单，生成的 URL 可被客户端任意扩大 Range
 * 从而绕过按令牌桶发放的分片租约。此签名器把 Range 纳入 X-Amz-SignedHeaders，
 * 实测 RainYun S3 / Ceph 仅对完全匹配的 Range 头返回 206，省略或扩大均为 403。
 */
final class RangeSignatureV4 extends S3SignatureV4
{
    /**
     * @return array<string,bool>
     */
    protected function getHeaderBlacklist()
    {
        $blacklist = parent::getHeaderBlacklist();
        unset($blacklist['range']);
        return $blacklist;
    }
}
