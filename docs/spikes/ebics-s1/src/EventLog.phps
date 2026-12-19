<?php

namespace Spike;

final class EventLog
{
    /** @var string[] */
    public array $events = [];

    public function add(string $event): void
    {
        $this->events[] = $event;
    }
}
