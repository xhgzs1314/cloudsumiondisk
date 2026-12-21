<?php
declare(strict_types=1);

namespace App\Storage;

interface StorageInterface
{
    public function driver(): string;

    public function putRange(string $key, int $start, string $data): int;

    public function move(string $fromKey, string $toKey): void;

    public function delete(string $key): void;

    public function exists(string $key): bool;

    public function size(string $key): ?int;

    /**
     * 将对象流式输出到当前响应。
     * @param callable(int,int):void|null $throttle 参数：本次读取字节数、累计字节数
     */
    public function streamToOutput(string $key, int $chunkSize, ?callable $throttle = null): void;

    public function beginMultipart(string $key): string;

    /** @return array{PartNumber:int,ETag:string} */
    public function uploadPart(string $key, string $uploadId, int $partNumber, string $data): array;

    /** @param array<int,array{PartNumber:int,ETag:string}> $parts */
    public function completeMultipart(string $key, string $uploadId, array $parts): void;

    public function abortMultipart(string $key, string $uploadId): void;

    public function presignedUrl(string $key, int $ttl = 3600): string;

    /** 生成仅允许指定字节区间的预签名下载 URL（非 S3 适配器返回空串） */
    public function presignedRangeUrl(string $key, int $start, int $end, int $ttl = 300): string;

    /** 生成 S3 分片上传预签名 URL（非 S3 适配器返回空串） */
    public function presignedUploadPartUrl(string $key, string $uploadId, int $partNumber, int $ttl = 3600): string;

    /** 列出未完成分片上传已收到的分片（非 S3 适配器返回空数组） */
    public function listParts(string $key, string $uploadId): array;
}
