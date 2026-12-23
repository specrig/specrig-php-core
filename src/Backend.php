<?php

declare(strict_types=1);

namespace Specrig;

use Specrig\Http\Origin;
use Specrig\Http\Request;
use Specrig\Http\Response;
use Specrig\Http\Unreachable;

final class Backend implements StandIn
{
    private readonly string $origin;

    private string $name = '';

    private Trace $trace;

    private ?Contract $checked = null;

    /** @var array<string, list<array{array<string, list<string>>, \Closure(Received): array{int, mixed}, array<string, string>}>> */
    private array $replies = [];

    /** @var array<string, list<array<string, list<string>>>> */
    private array $timeouts = [];

    /** @var list<Received> */
    private array $received = [];

    /** @var list<string> */
    private array $unanswered = [];

    /** @var list<string> */
    private array $violations = [];

    public function __construct(
        string $origin,
        private readonly ?string $setting = null,
        private readonly ?string $contract = null,
        private readonly ?string $failure = null,
    ) {
        $this->origin = Origin::of($origin);
        $this->trace = new Trace();
    }

    public function origin(): string
    {
        return $this->origin;
    }

    public function setting(): ?string
    {
        return $this->setting;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function attach(string $name, Trace $trace, string $root): void
    {
        $contract = match (true) {
            $this->contract === null => null,
            str_starts_with($this->contract, '/') => Contract::load($this->contract, $name, $this->failure),
            default => Contract::load("{$root}/{$this->contract}", $name, $this->failure),
        };
        $this->bind($name, $trace, $contract);
    }

    public function bind(string $name, Trace $trace, ?Contract $contract): void
    {
        $this->name = $name;
        $this->trace = $trace;
        $this->checked = $contract;
    }

    public function failures(): array
    {
        $failures = [];
        if ($this->unanswered !== []) {
            $failures[] = "{$this->name} was called where no step declared its answer: " . implode(', ', $this->unanswered);
        }
        if ($this->violations !== []) {
            $failures[] = "what {$this->name}'s contract, {$this->contract}, does not allow: " . implode('; ', $this->violations);
        }
        return $failures;
    }

    /** @param array<string, string> $headers */
    public function reply(string $method, string $path, int $status, mixed $body = null, array $headers = []): void
    {
        $this->replyTo($method, $path, [], $status, $body, $headers);
    }

    /**
     * @param array<string, string|list<string>> $query
     * @param array<string, string> $headers
     */
    public function replyTo(string $method, string $path, array $query, int $status, mixed $body = null, array $headers = []): void
    {
        $declared = Json::of($body);
        $this->declare($method, $path, self::listed($query), fn () => [$status, $declared], $headers);
    }

    /**
     * @param \Closure(Received): array{int, mixed} $answer
     * @param array<string, string> $headers
     */
    public function replyWith(string $method, string $path, \Closure $answer, array $headers = []): void
    {
        $this->declare($method, $path, [], function (Received $received) use ($answer): array {
            [$status, $body] = $answer($received);
            return [$status, Json::of($body)];
        }, $headers);
    }

    /**
     * @param array<string, list<string>> $query
     * @param \Closure(Received): array{int, mixed} $answer
     * @param array<string, string> $headers
     */
    private function declare(string $method, string $path, array $query, \Closure $answer, array $headers): void
    {
        $key = "{$method} {$path}";
        $this->replies[$key] = [
            ...array_values(array_filter($this->replies[$key] ?? [], fn (array $r) => !self::same($r[0], $query))),
            [$query, $answer, $headers],
        ];
    }

    /** @param array<string, string|list<string>> $query */
    public function timeOut(string $method, string $path, array $query = []): void
    {
        $key = "{$method} {$path}";
        $query = self::listed($query);
        $this->timeouts[$key] = [...array_values(array_filter($this->timeouts[$key] ?? [], fn (array $q) => !self::same($q, $query))), $query];
    }

    public function heal(): void
    {
        $this->timeouts = [];
    }

    /** @return list<Received> */
    public function requests(string $method, string $path): array
    {
        return array_values(array_filter($this->received, fn (Received $r) => $r->method === $method && self::takes($path, $r->path)));
    }

    /** @return list<string> */
    public function unanswered(): array
    {
        return $this->unanswered;
    }

    /** @return list<string> */
    public function violations(): array
    {
        return $this->violations;
    }

    public function answer(Request $request): Response
    {
        $method = strtoupper($request->method);
        $path = $request->path();
        $key = "{$method} {$path}";
        $query = self::parse($request->search());
        $body = Json::decode($request->body);
        $call = $this->trace->begin();
        $response = null;
        try {
            $received = new Received($method, $path, $query, $body);
            $this->received[] = $received;
            array_push($this->violations, ...$this->checked?->request($method, $path, $body) ?? []);
            if (self::pick(self::declared($this->timeouts, $method, $path), $query, fn (array $q) => $q) !== null) {
                throw new Unreachable("{$this->name} did not answer {$key} in time", timedOut: true);
            }
            return $response = $this->fulfil($received, $key . $request->search());
        } finally {
            $this->trace->end($call, 'out', 'http', $this->checked?->name($method, $path) ?? $key, $body, ...$response?->outcome() ?? ['no answer']);
        }
    }

    private function fulfil(Received $received, string $asked): Response
    {
        [$method, $path] = [$received->method, $received->path];
        $reply = self::pick(self::declared($this->replies, $method, $path), $received->query, fn (array $r) => $r[0]);
        if ($reply === null) {
            $this->unanswered[] = $asked;
            return self::respond(501, (object) ['code' => 'unanswered', 'message' => "{$method} {$path}"]);
        }
        [, $answer, $headers] = $reply;
        [$status, $body] = $answer($received);
        array_push($this->violations, ...$this->checked?->response($method, $path, $status, $body ?? new \stdClass()) ?? []);
        return self::respond($status, $status === 204 ? null : $body ?? new \stdClass(), $headers);
    }

    /** @param array<string, string> $headers */
    private static function respond(int $status, mixed $body, array $headers = []): Response
    {
        if ($body === null) {
            return new Response($status, $headers);
        }
        $typed = array_filter(array_keys($headers), fn ($name) => strcasecmp((string) $name, 'Content-Type') === 0) !== [];
        return new Response($status, ($typed ? [] : ['Content-Type' => 'application/json']) + $headers, Json::encode($body));
    }

    /**
     * @template T
     * @param array<string, list<T>> $declared
     * @return list<T>
     */
    private static function declared(array $declared, string $method, string $path): array
    {
        if (isset($declared["{$method} {$path}"])) {
            return $declared["{$method} {$path}"];
        }
        foreach ($declared as $key => $candidates) {
            if (str_starts_with($key, "{$method} ") && self::takes(substr($key, strlen($method) + 1), $path)) {
                return $candidates;
            }
        }
        return [];
    }

    private static function takes(string $template, string $path): bool
    {
        $wanted = explode('/', $path);
        $segments = explode('/', $template);
        if (count($segments) !== count($wanted)) {
            return false;
        }
        foreach ($segments as $i => $segment) {
            if (!str_starts_with($segment, '{') && $segment !== $wanted[$i]) {
                return false;
            }
        }
        return true;
    }

    /**
     * @template T
     * @param list<T> $candidates
     * @param array<string, list<string>> $query
     * @param \Closure(T): array<string, list<string>> $of
     * @return T|null
     */
    private static function pick(array $candidates, array $query, \Closure $of): mixed
    {
        $found = null;
        foreach ($candidates as $candidate) {
            if (self::matches($of($candidate), $query) && count($of($candidate)) >= ($found === null ? 0 : count($of($found)))) {
                $found = $candidate;
            }
        }
        return $found;
    }

    /**
     * @param array<string, list<string>> $wanted
     * @param array<string, list<string>> $got
     */
    private static function matches(array $wanted, array $got): bool
    {
        foreach ($wanted as $name => $values) {
            $have = $got[$name] ?? null;
            if ($have === null || (count($values) === 1 ? ($have[0] ?? null) !== $values[0] : $have !== $values)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, list<string>> $a
     * @param array<string, list<string>> $b
     */
    private static function same(array $a, array $b): bool
    {
        ksort($a);
        ksort($b);
        return $a === $b;
    }

    /**
     * @param array<string, string|list<string>> $query
     * @return array<string, list<string>>
     */
    private static function listed(array $query): array
    {
        return array_map(fn ($v) => array_map('strval', is_array($v) ? array_values($v) : [$v]), $query);
    }

    /** @return array<string, list<string>> */
    public static function parse(string $search): array
    {
        $values = [];
        foreach (explode('&', ltrim($search, '?')) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);
            $values[urldecode($name)][] = $value === null ? '' : urldecode($value);
        }
        return $values;
    }
}
