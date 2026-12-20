<?php
declare(strict_types=1);

namespace App\Jobs;

interface JobInterface
{
    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function handle(array $payload): array;
}
