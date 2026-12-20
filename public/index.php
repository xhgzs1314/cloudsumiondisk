<?php
/**
 * 单一入口（P2 A-01）
 * Web 服务器根目录必须指向 public/；所有业务请求经显式路由表分发。
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$router = new \App\Http\Router(\App\Http\Routes::all());
$request = \App\Http\Request::fromGlobals();
$router->dispatch($request);
