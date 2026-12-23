<?php

declare(strict_types=1);

namespace Specrig\Http;

use Specrig\Json;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    public function json(): mixed
    {
        return $this->body === '' ? null : json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }

    // A framework's own problem types are links to the RFC, which name no refusal.
    /** @return array{?string, ?string} the error and the answer a record names it by */
    public function outcome(): array
    {
        $named = "HTTP {$this->status}";
        if ($this->status < 400) {
            return [null, $named];
        }
        $answer = Json::decode($this->body);
        $type = $answer instanceof \stdClass ? $answer->type ?? null : null;
        return [is_string($type) && $type !== '' && !preg_match('/^[a-z][a-z0-9+.-]*:/i', $type) ? "{$named} {$type}" : $named, null];
    }
}
