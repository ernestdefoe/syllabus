<?php

namespace ErnestDefoe\Syllabus\Listener;

use Illuminate\Contracts\Events\Dispatcher;

/**
 * Syllabus's namespace was Ernestdefoe\Syllabus\ before 1.6.2, and listener names match an event's class letter for
 * letter. Code written for that spelling still hears each event, once: it is dispatched again under the
 * old name, with the same object, while something listens to that name.
 */
class OldEventNames
{
    public function __construct(private readonly Dispatcher $events)
    {
    }

    public function __invoke(object $event): void
    {
        $old = 'Ernestdefoe\\Syllabus\\'.substr($event::class, 21); // standards-ok: the spelling before 1.6.2
        $listened = method_exists($this->events, 'getRawListeners')
            ? isset($this->events->getRawListeners()[$old])
            : $this->events->hasListeners($old);

        if ($listened) {
            $this->events->dispatch($old, [$event]);
        }
    }
}
