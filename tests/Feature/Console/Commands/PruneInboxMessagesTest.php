<?php

declare(strict_types=1);

use App\Domains\Notifications\Models\InboxMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('clears inbox messages 90 days after they were sent, and keeps newer ones', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00'));

    foreach ([91, 90, 5] as $daysAgo) {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'payment_succeeded',
            'notifiable_type' => 'member',
            'notifiable_id' => 1,
            'data' => json_encode(['details' => [], 'data' => []]),
            'created_at' => CarbonImmutable::now()->subDays($daysAgo)->subMinute(),
        ]);
    }

    $this->artisan('model:prune', ['--model' => [InboxMessage::class]])->assertSuccessful();

    expect(DB::table('notifications')->count())->toBe(1);
});
