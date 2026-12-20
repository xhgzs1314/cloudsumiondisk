<?php
declare(strict_types=1);

namespace App\Http;

/**
 * 统一请求对象（P2 A-01）：只读访问请求行/头/体/参数，不直接散落读超全局。
 */
final class Request
{
    /** @var array<string,mixed> */
    private array $attributes = [];
    /** @var array<string,string> */
    private array $headers = [];
    private string $rawBody = '';
    private bool $bodyRead = false;
    /** @var array<string,mixed>|null */
    private ?array $jsonCache = null;

    /**
     * @param array<string,mixed> $server
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,mixed> $cookies
     * @param array<string,mixed> $files
     */
    public function __construct(
        private string $method,
        private string $path,
        private array $query,
        private array $post,
        private array $cookies,
        private array $files,
        private array $server,
        private string $rawQueryString = ''
    ) {
        foreach ($this->server as $key => $value) {
            if (str_starts_with((string)$key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr((string)$key, 5)));
                $this->headers[$name] = (string)$value;
            }
        }
        if (isset($this->server['CONTENT_TYPE'])) {
            $this->headers['content-type'] = (string)$this->server['CONTENT_TYPE'];
        }
        if (isset($this->server['CONTENT_LENGTH'])) {
            $this->headers['content-length'] = (string)$this->server['CONTENT_LENGTH'];
        }
    }

    public static function fromGlobals(): self
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        // 合并 path 重写场景下的 QUERY_STRING
        return new self(
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $_GET,
            $_POST,
            $_COOKIE,
            $_FILES,
            $_SERVER,
            (string)($_SERVER['QUERY_STRING'] ?? '')
        );
    }

    /** 构造测试请求 */
    public static function create(string $method, string $uri, array $post = [], array $headers = [], string $rawBody = ''): self
    {
        $parts = explode('?', $uri, 2);
        $path = $parts[0] === '' ? '/' : $parts[0];
        $query = [];
        $rawQuery = $parts[1] ?? '';
        if ($rawQuery !== '') {
            parse_str($rawQuery, $query);
        }
        $server = ['REQUEST_METHOD' => strtoupper($method), 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '127.0.0.1', 'QUERY_STRING' => $rawQuery];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $req = new self(strtoupper($method), $path, $query, $post, [], [], $server, $rawQuery);
        $req->rawBody = $rawBody;
        $req->bodyRead = true;
        return $req;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function path(): string
    {
        return $this->path;
    }

    public function rawQueryString(): string
    {
        return $this->rawQueryString;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->query) ? $this->query[$key] : $default;
    }

    /** @return array<string,mixed> */
    public function queryAll(): array
    {
        return $this->query;
    }

    public function post(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->post) ? $this->post[$key] : $default;
    }

    /** @return array<string,mixed> */
    public function allPost(): array
    {
        return $this->post;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post($key, $this->query($key, $default));
    }

    public function cookie(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->cookies) ? $this->cookies[$key] : $default;
    }

    public function file(string $key): ?array
    {
        return isset($this->files[$key]) && is_array($this->files[$key]) ? $this->files[$key] : null;
    }

    public function header(string $name, string $default = ''): string
    {
        $key = strtolower($name);
        return $this->headers[$key] ?? $default;
    }

    /** @return array<string,string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function server(string $key, mixed $default = null): mixed
    {
        return $this->server[$key] ?? $default;
    }

    public function ip(): string
    {
        return (string)($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function rawBody(): string
    {
        if (!$this->bodyRead) {
            $body = file_get_contents('php://input');
            $this->rawBody = is_string($body) ? $body : '';
            $this->bodyRead = true;
        }
        return $this->rawBody;
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        if ($this->jsonCache === null) {
            $decoded = json_decode($this->rawBody(), true);
            $this->jsonCache = is_array($decoded) ? $decoded : [];
        }
        return $this->jsonCache;
    }

    public function wantsJson(): bool
    {
        $accept = $this->header('accept');
        $ctype = $this->header('content-type');
        return str_contains($accept, 'application/json')
            || str_contains($ctype, 'application/json')
            || str_starts_with($this->path, '/apicommand/')
            || str_starts_with($this->path, '/upload/')
            || $this->header('x-requested-with') === 'XMLHttpRequest';
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }
}
