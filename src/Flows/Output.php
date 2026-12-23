<?php

declare(strict_types=1);

namespace Specrig\Flows;

final class Output
{
    /**
     * @param list<string>|null $fields
     * @param list<string>|null $answers
     */
    public function __construct(public string $message, public ?array $fields = null, public ?array $answers = null)
    {
    }
}
