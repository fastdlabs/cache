<?php

declare(strict_types=1);

namespace FastD\Cache\Listener;

use FastD\Event\BootedEvent;
use FastD\Event\EventListener;

class BootedEventListener extends EventListener
{
    public function process(object $event): void
    {
        if (container()->getRuntime() == 'swoole') {
            // Swoole cache connections are acquired lazily per coroutine and
            // returned through Coroutine::defer(); preconnecting here would
            // create a process-wide connection shared by every request.
            return;
        }
    }

    public function listen(): iterable
    {
        return [
            BootedEvent::class,
        ];
    }
}