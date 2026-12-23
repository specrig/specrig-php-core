<?php

declare(strict_types=1);

namespace Specrig\Behat;

use Behat\Behat\EventDispatcher\Event\AfterScenarioTested;
use Behat\Behat\EventDispatcher\Event\BeforeStepTested;
use Behat\Behat\EventDispatcher\Event\ExampleTested;
use Behat\Behat\EventDispatcher\Event\ScenarioTested;
use Behat\Behat\EventDispatcher\Event\StepTested;
use Behat\Gherkin\Node\ExampleNode;
use Behat\Testwork\EventDispatcher\Event\ExerciseCompleted;
use Specrig\Features;
use Specrig\Rig;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class Listener implements EventSubscriberInterface
{
    private ?Coverage $coverage = null;

    public function __construct(private readonly Cases $cases, private readonly string $tests)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ExerciseCompleted::BEFORE => 'began',
            StepTested::BEFORE => 'step',
            ScenarioTested::AFTER => ['ended', -100],
            ExampleTested::AFTER => ['ended', -100],
            ExerciseCompleted::AFTER => ['completed', -1000],
        ];
    }

    public function began(): void
    {
        $this->coverage = Coverage::start(dirname($this->tests));
    }

    public function step(BeforeStepTested $event): void
    {
        $this->cases->running()?->trace->act(match ($event->getStep()->getKeywordType()) {
            'Given' => 'Context',
            'When' => 'Action',
            default => 'Outcome',
        });
    }

    public function ended(AfterScenarioTested $event): void
    {
        $scenario = $event->getScenario();
        $title = $scenario->getTitle();
        if ($scenario instanceof ExampleNode) {
            $row = $scenario->getTokens();
            $title = Features::filled((string) $scenario->getOutlineTitle(), array_keys($row), array_values($row));
        }
        $this->cases->ended((string) $event->getFeature()->getFile(), strtok((string) $title, "\n") ?: '');
    }

    public function completed(): void
    {
        try {
            $this->cases->write();
            $this->coverage?->write();
        } finally {
            Rig::endRun();
        }
    }
}
