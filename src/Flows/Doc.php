<?php

declare(strict_types=1);

namespace Specrig\Flows;

use Specrig\Flows;

final class Doc
{
    public string $specrig = Flows::FORMAT;

    /** @var list<Input> */
    public array $inputs = [];

    /** @var list<Output>|null */
    public ?array $outputs = null;

    public function __construct(public string $service = '')
    {
    }
}
