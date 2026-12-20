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
}
