<?php

namespace App\Console\Commands;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Notifications\ClassSoon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reminds members of the classes they booked about two hours before (ADR
 * 0055), once each. Runs every quarter of an hour over the gyms that aren't
 * paused.
 */
class RemindClassBookings extends Command
{
    /** How long before a class its members are reminded. */
    public const HOURS_BEFORE = 2;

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
    protected $description = 'Remind members of the classes they booked, starting within two hours';

    public function handle(CurrentOrganization $currentOrganization): int
    {
        $now = CarbonImmutable::now();
        $reminded = 0;

        foreach (Organization::query()->active()->get() as $gym) {
            $reminded += $currentOrganization->run($gym, function () use ($now): int {
                $bookings = ClassBooking::query()
                    ->where('status', ClassBookingStatus::Booked)
                    ->whereNull('reminded_at')
                    ->whereHas('groupClass', fn ($classes) => $classes->whereNull('cancelled_at')
                        ->where('starts_at', '>', $now->utc())
                        ->where('starts_at', '<=', $now->addHours(self::HOURS_BEFORE)->utc()))
                    ->with(['member', 'groupClass'])
                    ->get();

                foreach ($bookings as $booking) {
                    $booking->member?->notify(ClassSoon::for($booking->groupClass()->firstOrFail()));
                    $booking->forceFill(['reminded_at' => $now->utc()])->save();
                }

                return $bookings->count();
            });
        }

        $this->info("Reminded {$reminded} class bookings.");

        return self::SUCCESS;
    }
}
