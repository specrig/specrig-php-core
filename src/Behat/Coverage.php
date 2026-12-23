<?php

declare(strict_types=1);

namespace Specrig\Behat;

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;
use Specrig\Tool\Service;

final class Coverage
{
    private function __construct(private readonly CodeCoverage $coverage, private readonly string $root, private readonly string $file)
    {
    }

    public static function start(string $root): ?self
    {
        $file = (string) getenv('SPECRIG_COVERAGE');
        if ($file === '') {
            return null;
        }
        if (!class_exists(CodeCoverage::class)) {
            throw new \RuntimeException('SPECRIG_COVERAGE needs phpunit/php-code-coverage, which comes with PHPUnit');
        }
        // Left to itself pcov reads src, lib or app alone, and the rest would look like code no case ran.
        if (extension_loaded('pcov') && (string) ini_get('pcov.directory') === '') {
            throw new \RuntimeException('SPECRIG_COVERAGE needs php -d pcov.directory=.');
        }
        $service = new Service($root);
        $filter = new Filter();
        $filter->includeFiles($service->sources());
        $coverage = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
        $coverage->start('cases');
        return new self($coverage, $service->root, $file);
    }

    // The library's own Cobertura leaves out code of no class or function: a route's closure.
    public function write(): void
    {
        $this->coverage->stop();
        $out = new \XMLWriter();
        $out->openMemory();
        $out->setIndent(true);
        $out->startDocument('1.0', 'UTF-8');
        $out->startElement('coverage');
        $out->startElement('sources');
        $out->writeElement('source', $this->root);
        $out->endElement();
        $out->startElement('packages');
        $out->startElement('package');
        $out->writeAttribute('name', basename($this->root));
        $out->startElement('classes');
        foreach ($this->coverage->getData()->lineCoverage() as $file => $lines) {
            $name = substr($file, strlen($this->root) + 1);
            $out->startElement('class');
            $out->writeAttribute('name', $name);
            $out->writeAttribute('filename', $name);
            $out->startElement('lines');
            foreach (array_filter($lines, is_array(...)) as $line => $cases) {
                $out->startElement('line');
                $out->writeAttribute('number', (string) $line);
                $out->writeAttribute('hits', (string) count($cases));
                $out->endElement();
            }
            $out->endElement();
            $out->endElement();
        }
        $out->endDocument();
        if (file_put_contents($this->file, $out->outputMemory()) === false) {
            throw new \RuntimeException("SPECRIG_COVERAGE: {$this->file} was not written");
        }
    }
}
