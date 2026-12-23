<?php

declare(strict_types=1);

namespace Specrig\Http;

use Specrig\Backend;
use Specrig\Json;
use Specrig\Trace;

final class Inbound
{
    /**
     * @param \Closure(Request): array{Response, ?string} $handle the answer, and the route it came from
     */
    public static function exchange(Trace $trace, Request $request, \Closure $handle): Response
    {
        $call = $trace->begin();
        $name = "{$request->method} {$request->path()}";
        $response = new Response(500);
        try {
            [$response, $route] = $handle($request);
            $name = $route === null ? $name : "{$request->method} {$route}";
            return $response;
        } finally {
            $trace->end($call, 'in', 'http', $name, self::received($request), ...$response->outcome());
        }
    }

    // As the Go record names a route: parameters without their constraints or
    // defaults, an optional one as any other, one that takes the rest of the path *.
    /** @param list<string> $catchAll */
    public static function route(string $path, array $catchAll = []): string
    {
        $route = preg_replace_callback(
            '/\{([^}<?!=:]+)[^}]*\}/',
            fn (array $m) => in_array($m[1], $catchAll, true) ? '*' : "{{$m[1]}}",
            $path,
        );
        return '/' . implode('/', array_filter(explode('/', $route), fn (string $s) => $s !== ''));
    }

    private static function received(Request $request): mixed
    {
        if ($request->body !== '') {
            return Json::decode($request->body);
        }
        $query = Backend::parse($request->search());
        return $query === [] ? null : (object) $query;
    }
}
