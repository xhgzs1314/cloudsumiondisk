<?php
declare(strict_types=1);

namespace App\Http;

class HttpException extends \RuntimeException
{
    /** @var array<string,string> */
    private array $headers;

    /** @param array<string,string> $headers */
    public function __construct(private int $status, string $message = '', array $headers = [])
    {
        parent::__construct($message, $status);
        $this->headers = $headers;
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    /** @return array<string,string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
