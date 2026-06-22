<?php
namespace Core;

class Router
{
    private array $routes = [];

    public function get(string $pattern, array $handler): void  { $this->add('GET',  $pattern, $handler); }
    public function post(string $pattern, array $handler): void { $this->add('POST', $pattern, $handler); }

    private function add(string $method, string $pattern, array $handler): void
    {
        $this->routes[] = [$method, $pattern, $handler];
    }

    public function dispatch(Request $request): void
    {
        $method = $request->method();
        $uri    = $request->uri();

        foreach ($this->routes as $route) {
            $routeMethod = $route[0];
            $pattern     = $route[1];
            $class       = $route[2][0];
            $action      = $route[2][1];
            $regex = '@^' . preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $pattern) . '$@';
            if ($routeMethod === $method && preg_match($regex, $uri, $matches)) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                $request->routeParams = $params;
                $ctrl   = new $class();
                $ctrl->$action($request, $params);
                return;
            }
        }

        http_response_code(404);
        echo TwigFactory::make()->render('errors/404.html.twig', []);
    }
}
