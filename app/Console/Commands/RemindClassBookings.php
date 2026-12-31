<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Organizations\Models\Organization;
use App\Notifications\ClassSoon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reminds members of the classes they booked, at the hours before the
 * gym chose (ADR 0055, 0082), once each. Runs every quarter of an hour over the gyms that aren't
 * paused.
 */
class RemindClassBookings extends Command
{
    use RunsForEachGym;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'classes:remind';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind members of the classes they booked, starting soon';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $reminded = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), function (Organization $gym) use ($now): int {
            $bookings = ClassBooking::remindersDue($gym, $now);

            foreach ($bookings as $booking) {
                $booking->member?->notify(ClassSoon::for($booking->groupClass()->firstOrFail()));
                $booking->forceFill(['reminded_at' => $now->utc()])->save();
            }

            return $bookings->count();
        });

        $this->info("Reminded {$reminded} class bookings.");

        return $this->outcome();
    }
}
