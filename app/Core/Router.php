<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    private array $routes = [];

    public function get(string $pattern, string $handler): void  { $this->add('GET', $pattern, $handler); }
    public function post(string $pattern, string $handler): void { $this->add('POST', $pattern, $handler); }

    private function add(string $method, string $pattern, string $handler): void
    {
        $regex = preg_replace('~\{(\w+)\}~', '(?P<$1>[^/]+)', $pattern);
        $this->routes[$method][] = ['~^' . $regex . '$~', $handler];
    }

    public function dispatch(string $method, string $path): void
    {
        foreach ($this->routes[$method] ?? [] as [$regex, $handler]) {
            if (!preg_match($regex, $path, $matches)) continue;

            // Централизованная проверка CSRF для всех POST
            if ($method === 'POST' && !Session::verifyCsrf($_POST['_token'] ?? null)) {
                http_response_code(419);
                echo View::render('errors/error', [
                    'title' => '419', 'code' => 419,
                    'message' => 'Сессия формы устарела. Обновите страницу и попробуйте снова.',
                ]);
                return;
            }

            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            [$controller, $action] = explode('@', $handler);
            $class = 'App\\Controllers\\' . str_replace('/', '\\', $controller);
            (new $class())->{$action}(...$params);
            return;
        }

        http_response_code(404);
        echo View::render('errors/error', ['title' => '404', 'code' => 404, 'message' => 'Страница не найдена.']);
    }
}