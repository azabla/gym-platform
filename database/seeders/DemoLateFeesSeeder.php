<?php

namespace Database\Seeders;

use App\Domains\Billing\Events\InvoiceRaised;
use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Billing\Models\MissedFee;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Fees for cancelling late and not coming at Demo Gym (ADR 0087), its second
 * branch with numbers of its own, and two members charged for the last Boxing
 * class: one cancelled an hour before, one didn't come. Places in the coming
 * classes have the fees too. Run it after DemoClassesSeeder, as `make demo`
 * does; it adds nothing the second time, and tells no member.
 */
class DemoLateFeesSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            $noShow = ClassBooking::query()->where('status', ClassBookingStatus::NoShow)->oldest('id')->first();

            if (MissedFee::query()->exists() || $noShow === null) {
                $this->command?->info('Demo Gym already charges fees, or has no classes yet.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            GymRules::of($gym)->set(['class_late_cancel_fee' => 10000, 'class_no_show_fee' => 15000, 'session_late_cancel_fee' => 15000, 'session_no_show_fee' => 25000], $owner);
            $second = $gym->branches()->where('code', '<>', 'MAIN')->orderBy('id')->first();

            if ($second !== null) {
                BranchRules::of($second)->set(['class_cancel_hours' => 1, 'class_late_cancel_fee' => 5000], $owner);
            }

            ClassBooking::query()->where('status', ClassBookingStatus::Booked)->get()->push($noShow)->each(function (ClassBooking $booking): void {
                $booking->keepFeesInForce();
                $booking->save();
            });

            $this->cancelledLate($noShow->groupClass()->firstOrFail());
            MissedFees::chargeNoShows($gym, CarbonImmutable::now());
            $this->command?->info('Demo Gym charges for cancelling late and not coming, and two members were charged for Boxing.');

            return true;
        }), [InvoiceRaised::class]);
    }

    /**
     * Someone else booked the class, and cancelled it in the app an hour
     * before.
     */
    private function cancelledLate(GroupClass $groupClass): void
    {
        $member = Member::query()->whereNull('erased_at')
            ->whereNotIn('id', $groupClass->bookings()->select('member_id'))
            ->orderBy('id')
            ->firstOrFail();

        $booking = new ClassBooking;
        $booking->forceFill([
            'organization_id' => $groupClass->organization_id,
            'group_class_id' => $groupClass->id,
            'member_id' => $member->id,
            'status' => ClassBookingStatus::Booked,
        ]);
        $booking->keepFeesInForce();
        $booking->save();

        MissedFees::cancelAsTheMember($booking, $booking->lateCancelFee(), $groupClass->starts_at->subHour());
    }
}
