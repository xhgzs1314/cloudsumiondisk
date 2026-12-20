<?php
declare(strict_types=1);

namespace App\Http;

use App\Support\Settings;

/**
 * 显式路由表分发器（P2 A-01）
 * 路由项：['methods'=>['GET'], 'path'=>'/console/upload.php' | '#^/share/([^/]+)$#', 'handler'=>callable, 'middleware'=>['console']]
 * 禁止动态 include 用户输入路径。
 */
final class Router
{
    /** @var array<int,array<string,mixed>> */
    private array $routes = [];

    /**
     * @param array<int,array<string,mixed>> $routes
     */
    public function __construct(array $routes = [])
    {
        foreach ($routes as $route) {
            $this->add($route);
        }
    }

    /** @param array<string,mixed> $route */
    public function add(array $route): void
    {
        $route['methods'] = array_map('strtoupper', (array)($route['methods'] ?? ['GET']));
        $route['middleware'] = (array)($route['middleware'] ?? []);
        $this->routes[] = $route;
    }

    /** @return array<int,array<string,mixed>> */
    public function routes(): array
    {
        return $this->routes;
    }

    public function dispatch(Request $request): void
    {
        $method = $request->method();
        $path = $this->normalizePath($request->path());
        $pathMatched = false;

        foreach ($this->routes as $route) {
            $pattern = (string)$route['path'];
            $params = [];
            if (str_starts_with($pattern, '#')) {
                if (!preg_match($pattern, $path, $m)) {
                    continue;
                }
                array_shift($m);
                $params = array_map('strval', $m);
            } else {
                if ($pattern !== $path) {
                    continue;
                }
            }
            $pathMatched = true;
            $allowed = $route['methods'];
            $matchMethod = in_array($method, $allowed, true)
                || ($method === 'HEAD' && in_array('GET', $allowed, true));
            if (!$matchMethod) {
                continue;
            }
            foreach ((array)$route['middleware'] as $middleware) {
                Middleware::apply((string)$middleware, $request);
            }
            $handler = $route['handler'];
            if (is_array($handler) && count($handler) === 2 && is_string($handler[0]) && class_exists($handler[0])) {
                $controller = new $handler[0]();
                $method = (string)$handler[1];
                if (!method_exists($controller, $method)) {
                    throw new \RuntimeException('route controller method missing: ' . $handler[0] . '::' . $method);
                }
                $controller->{$method}($request, ...$params);
                return;
            }
            if (!is_callable($handler)) {
                throw new \RuntimeException('route handler is not callable');
            }
            $handler($request, ...$params);
            return;
        }
        if ($pathMatched) {
            throw new HttpException(405, '请求方法不允许');
        }
        throw new HttpException(404, '卷宗未找到');
    }

    private function normalizePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if ($path !== '/' && str_ends_with($path, '/') && !str_starts_with($path, '/files/')) {
            // 保留 /share/xxx 等精确路径；仅规范化多余尾部斜杠（根除外）
            $path = rtrim($path, '/');
        }
        // 兼容后台路径改名设置
        $adminPath = (string)(Settings::get('website_array', [])['admin'] ?? 'admin');
        if ($adminPath !== '' && $adminPath !== 'admin' && $adminPath !== null) {
            if (str_starts_with($path, '/' . $adminPath . '/')) {
                $path = '/admin/' . substr($path, strlen($adminPath) + 2);
            } elseif ($path === '/' . $adminPath) {
                $path = '/admin/';
            }
        }
        if ($path === '') {
            $path = '/';
        }
        return $path;
    }
}
