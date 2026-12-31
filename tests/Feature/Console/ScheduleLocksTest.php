<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

it('never keeps a command from running for longer than an hour after a run was cut off', function () {
    app(Kernel::class)->bootstrap();
    $locked = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => $event->withoutOverlapping);

    expect($locked->count())->toBeGreaterThan(20)
        ->and($locked->reject(fn (Event $event): bool => $event->expiresAt < 60)->map(fn (Event $event): ?string => $event->command)->values()->all())->toBe([]);
});
