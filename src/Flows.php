<?php

declare(strict_types=1);

namespace Specrig;

use Specrig\Flows\Branch;
use Specrig\Flows\Doc;
use Specrig\Flows\Input;
use Specrig\Flows\Output;

final class Flows
{
    public const FORMAT = 'flows/2';

    private const HEADER = "# Generated from the component suite by specrig: every whole run rewrites it.\n";

    /** @param iterable<Run> $runs */
    public static function build(string $service, iterable $runs): Doc
    {
        $runs = [...$runs];
        usort($runs, fn (Run $a, Run $b) => strcmp($a->case, $b->case));
        $inputs = [];
        $branches = [];
        $fields = [];
        $outputs = [];
        $answers = [];
        $received = [];
        $sentFields = [];

        foreach ($runs as $run) {
            $records = $run->records;
            usort($records, fn (Record $a, Record $b) => $a->seq <=> $b->seq);
            $marked = array_filter($records, fn (Record $r) => $r->step !== '') !== [];
            $acting = fn (Record $r) => !$marked || $r->step === 'Action';
            $last = -1;
            $sent = [];
            $carried = [];
            foreach ($records as $i => $r) {
                $message = "{$r->kind} {$r->name}";
                if ($r->dir === 'in' && $acting($r)) {
                    $last = $i;
                    $sent[$i] = [];
                    $carried[$i] = [];
                    if (!isset($inputs[$message])) {
                        $inputs[$message] = new Input($message);
                        $branches[$message] = [];
                        $fields[$message] = [];
                    }
                    self::paths($r->request, $fields[$message]);
                } elseif ($r->dir === 'out') {
                    $outputs[$message] ??= [];
                    self::paths($r->request, $outputs[$message]);
                    $answers[$message] ??= [];
                    if (($answer = $r->error ?? $r->answered) !== null) {
                        $answers[$message][$answer] = true;
                    }
                    if ($last >= 0 && $acting($r)) {
                        $sent[$last][] = $message;
                        $carried[$last][$message] ??= [];
                        self::paths($r->request, $carried[$last][$message]);
                    }
                }
            }
            ksort($sent);
            foreach ($sent as $i => $sends) {
                $r = $records[$i];
                $message = "{$r->kind} {$r->name}";
                $passes = implode("\n", self::passes($sends));
                $key = $passes . "\0" . ($r->answered ?? '') . "\0" . ($r->error ?? '');
                if (!isset($branches[$message][$key])) {
                    $branch = new Branch(
                        $passes === '' ? null : explode("\n", $passes),
                        ($r->error ?? '') === '' ? null : $r->error,
                        ($r->answered ?? '') === '' ? null : $r->answered,
                    );
                    $branches[$message][$key] = $branch;
                    $received[spl_object_id($branch)] = ['every' => null, 'any' => []];
                    $sentFields[spl_object_id($branch)] = [];
                }
                $branch = $branches[$message][$key];
                $id = spl_object_id($branch);
                if (!in_array($run->case, $branch->cases, true)) {
                    $branch->cases[] = $run->case;
                }
                $got = [];
                self::paths($r->request, $got);
                $shape = &$received[$id];
                $shape['every'] = $shape['every'] === null ? $got : array_intersect_key($shape['every'], $got);
                $shape['any'] += $got;
                unset($shape);
                foreach ($carried[$i] as $to => $carriedFields) {
                    $sentFields[$id][$to] = ($sentFields[$id][$to] ?? []) + $carriedFields;
                }
            }
        }

        $doc = new Doc($service);
        foreach (Strings::byKey($inputs) as $message => $input) {
            $message = (string) $message;
            $input->fields = $fields[$message] === [] ? null : Strings::sorted($fields[$message]);
            $answered = array_values(array_filter($branches[$message], fn (Branch $b) => $b->refused === null));
            $input->needs = self::needs($received, $answered);
            foreach ($branches[$message] as $branch) {
                $branch->cases = Strings::sort($branch->cases);
                $carried = array_filter($sentFields[spl_object_id($branch)], fn (array $set) => $set !== []);
                $branch->sent = $carried === [] ? null : array_map(Strings::sorted(...), Strings::byKey($carried));
            }
            $input->branches = array_values($branches[$message]);
            usort($input->branches, fn (Branch $a, Branch $b) => strcmp($a->spelled(), $b->spelled()));
            $doc->inputs[] = $input;
        }
        if ($outputs !== []) {
            foreach (Strings::byKey($outputs) as $message => $set) {
                $doc->outputs[] = new Output(
                    (string) $message,
                    $set === [] ? null : Strings::sorted($set),
                    $answers[$message] === [] ? null : Strings::sorted($answers[$message]),
                );
            }
        }
        return $doc;
    }

    // A need splits the answered branches exactly, or fixtures naming a unit in most
    // cases would make the unit a need of the promo redeemed in some of them.
    /**
     * @param array<int, array{every: ?array<array-key, true>, any: array<array-key, true>}> $received
     * @param list<Branch> $answered
     * @return array<string, list<string>>|null
     */
    private static function needs(array $received, array $answered): ?array
    {
        $needs = [];
        $messages = array_unique(array_merge(...array_map(fn (Branch $b) => $b->sends ?? [], $answered)));
        foreach ($messages as $message) {
            $with = array_values(array_filter($answered, fn (Branch $b) => in_array($message, $b->sends ?? [], true)));
            $without = array_values(array_filter($answered, fn (Branch $b) => !in_array($b, $with, true)));
            if ($without === []) {
                continue;
            }
            $split = $received[spl_object_id($with[0])]['every'] ?? [];
            foreach (array_slice($with, 1) as $b) {
                $split = array_intersect_key($split, $received[spl_object_id($b)]['every'] ?? []);
            }
            foreach ($without as $b) {
                $split = array_diff_key($split, $received[spl_object_id($b)]['any']);
            }
            if ($split !== []) {
                $needs[$message] = Strings::sorted($split);
            }
        }
        return $needs === [] ? null : Strings::byKey($needs);
    }

    /**
     * @param list<string> $sends
     * @return list<string>
     */
    private static function passes(array $sends): array
    {
        $passes = $sends;
        for ($folded = true; $folded;) {
            $folded = false;
            for ($size = 1; $size <= intdiv(count($passes), 2) && !$folded; $size++) {
                for ($i = 0; $i + 2 * $size <= count($passes); $i++) {
                    if (array_slice($passes, $i, $size) === array_slice($passes, $i + $size, $size)) {
                        array_splice($passes, $i + $size, $size);
                        $folded = true;
                        break;
                    }
                }
            }
        }
        return $passes;
    }

    /** @param array<array-key, true> $into */
    private static function paths(mixed $body, array &$into, string $prefix = ''): void
    {
        if ($body instanceof \stdClass || is_array($body) && !array_is_list($body)) {
            foreach ((array) $body as $key => $child) {
                self::paths($child, $into, $prefix === '' ? (string) $key : "{$prefix}.{$key}");
            }
        } elseif (is_array($body)) {
            foreach ($body as $child) {
                self::paths($child, $into, "{$prefix}[]");
            }
        } elseif ($body !== null && $prefix !== '') {
            $into[$prefix] = true;
        }
    }

    public static function encode(Doc $doc): string
    {
        return self::HEADER . Yaml::emit([
            'specrig' => $doc->specrig,
            'service' => $doc->service,
            'inputs' => array_map(fn (Input $input) => [
                'message' => $input->message,
                'fields' => $input->fields,
                'needs' => $input->needs,
                'branches' => array_map(fn (Branch $branch) => [
                    'sends' => $branch->sends,
                    'sent' => $branch->sent,
                    'answered' => $branch->answered,
                    'refused' => $branch->refused,
                    'cases' => $branch->cases,
                ], $input->branches),
            ], $doc->inputs),
            'outputs' => array_map(fn (Output $output) => [
                'message' => $output->message,
                'fields' => $output->fields,
                'answers' => $output->answers,
            ], $doc->outputs ?? []),
        ]);
    }

    /** @param iterable<Run> $runs */
    public static function write(string $file, string $service, iterable $runs): void
    {
        $doc = self::build($service, $runs);
        if ($doc->inputs === [] && !is_file($file)) {
            return;
        }
        $body = self::encode($doc);
        if (!is_file($file) || file_get_contents($file) !== $body) {
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, $body);
        }
    }
}
