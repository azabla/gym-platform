<?php

declare(strict_types=1);

use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\PlatformBilling\Models\PlatformDetails;
use App\Domains\PlatformBilling\Models\PlatformPlan;

/*
 * Architecture tests turn our conventions into rules the test suite enforces.
 * A convention that only lives in someone's head will eventually be broken.
 */

arch('all domain code declares strict types')
    ->expect('App\Domains')
    ->toUseStrictTypes();

arch('no debugging helpers are left in the codebase')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump'])
    ->not->toBeUsed();

arch('the Shared kernel is plain PHP with no framework dependency')
    ->expect('App\Domains\Shared')
    ->not->toUse('Illuminate');

arch('value objects are final and readonly')
    ->expect([
        'App\Domains\Shared\Money\Money',
        'App\Domains\Shared\Repeats\Repetition',
        'App\Domains\Shared\PhoneNumber\PhoneNumber',
        'App\Domains\Shared\Discount\Discount',
        'App\Domains\Billing\Balances\MembershipBalance',
        'App\Domains\Billing\Balances\AgreementStanding',
        'App\Domains\Billing\Balances\PartStanding',
        'App\Domains\Billing\Changes\PlanChange',
        'App\Domains\Billing\Chapa\ChapaTransaction',
        'App\Domains\Memberships\Pricing\UnusedPart',
        'App\Domains\Attendance\Access\AccessDecision',
        'App\Domains\Shifts\Standings\ShiftStanding',
        'App\Domains\Shifts\Standings\HoursWorked',
        'App\Domains\Shifts\Leave\LeaveBalance',
        'App\Domains\Shifts\Leave\LeaveFacts',
        'App\Domains\Organizations\Pay\PersonHours',
        'App\Domains\Payroll\Sheets\MonthFacts',
        'App\Domains\Payroll\Sheets\PaySheet',
        'App\Domains\Payroll\Sheets\SheetLine',
        'App\Domains\Payroll\Sheets\Suggestion',
        'App\Domains\Notifications\Push\PushMessage',
        'App\Domains\Attendance\Credentials\Gq1Payload',
        'App\Domains\Organizations\Hours\OpeningWindow',
        'App\Domains\Organizations\Trainers\BusyTime',
        'App\Domains\Shared\EthiopianCalendar\EthiopianDate',
        'App\Domains\Shared\EthiopianCalendar\Holiday',
        'App\Domains\PlatformBilling\GymCharge',
        'App\Domains\PlatformBilling\ExtraTerms',
    ])
    ->toBeFinal()
    ->toBeReadonly();

arch('organization-owned models are scoped to the current organization')
    ->expect([
        'App\Domains\Organizations\Models',
        'App\Domains\Members\Models',
        'App\Domains\Memberships\Models',
        'App\Domains\Billing\Models',
        'App\Domains\Attendance\Models',
        'App\Domains\Announcements\Models',
        'App\Domains\Imports\Models',
        'App\Domains\PlatformBilling\Models',
        'App\Domains\Activity\Models',
        'App\Domains\Training\Models',
        'App\Domains\Classes\Models',
        'App\Domains\Shifts\Models',
        'App\Domains\Payroll\Models',
    ])
    ->toUseTrait(BelongsToOrganization::class)
    ->ignoring([Organization::class, PlatformPlan::class, AnnouncedHoliday::class, PlatformActivity::class, PlatformDetails::class]);

arch('the Identity domain does not depend on Organizations, Members, Memberships, Billing or Attendance')
    ->expect('App\Domains\Identity')
    ->not->toUse(['App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance']);

arch('the Organizations domain does not depend on Members, Memberships, Billing or Attendance')
    ->expect('App\Domains\Organizations')
    ->not->toUse(['App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance']);

arch('the Members domain does not depend on Memberships or Billing')
    ->expect('App\Domains\Members')
    ->not->toUse(['App\Domains\Memberships', 'App\Domains\Billing']);

arch('the Memberships domain does not depend on Billing')
    ->expect('App\Domains\Memberships')
    ->not->toUse('App\Domains\Billing');

arch('Members, Memberships and Billing do not depend on Attendance')
    ->expect(['App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing'])
    ->not->toUse('App\Domains\Attendance');

arch('no other domain depends on Announcements')
    ->expect(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Notifications'])
    ->not->toUse('App\Domains\Announcements');

arch('no other domain depends on Imports, which brings a gym\'s members, memberships and payments in together (ADR 0044)')
    ->expect(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Notifications', 'App\Domains\Announcements'])
    ->not->toUse('App\Domains\Imports');

arch('Imports does not depend on Attendance or Announcements')
    ->expect('App\Domains\Imports')
    ->not->toUse(['App\Domains\Attendance', 'App\Domains\Announcements']);

arch('no other domain depends on PlatformBilling, how the platform charges gyms (ADR 0045)')
    ->expect(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Notifications', 'App\Domains\Announcements', 'App\Domains\Imports'])
    ->not->toUse('App\Domains\PlatformBilling');

arch('PlatformBilling knows gyms and their branches, never their members, memberships, payments or visits')
    ->expect('App\Domains\PlatformBilling')
    ->not->toUse(['App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Announcements', 'App\Domains\Imports']);

arch('Training, personal training (ADR 0052), knows members, gyms and staff, never memberships, payments, visits or the platform\'s bills')
    ->expect('App\Domains\Training')
    ->not->toUse(['App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling']);

arch('Classes, group classes (ADR 0055), knows members, memberships and gyms, never payments, visits, training or the platform\'s bills')
    ->expect('App\Domains\Classes')
    ->not->toUse(['App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Training', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling']);

arch('no domain but Billing depends on Classes, which takes payments for class passes (ADR 0057)')
    ->expect(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Attendance', 'App\Domains\Notifications', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling', 'App\Domains\Activity', 'App\Domains\Training'])
    ->not->toUse('App\Domains\Classes');

arch('no domain but Billing depends on Training, which takes payments for packs')
    ->expect(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Attendance', 'App\Domains\Notifications', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling', 'App\Domains\Activity'])
    ->not->toUse('App\Domains\Training');

arch('Shifts, the rota (ADR 0079), knows gyms, branches and staff only, and is told of trainers\' hours')
    ->expect('App\Domains\Shifts')
    ->not->toUse(['App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling', 'App\Domains\Training', 'App\Domains\Classes']);

arch('no domain depends on Shifts')
    ->expect(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Notifications', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling', 'App\Domains\Activity', 'App\Domains\Training', 'App\Domains\Classes'])
    ->not->toUse('App\Domains\Shifts');

arch('Payroll, what staff are paid (ADR 0080), knows gyms, staff and Billing, which keeps the expense, and is told of hours and session earnings')
    ->expect('App\Domains\Payroll')
    ->not->toUse(['App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Attendance', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling', 'App\Domains\Training', 'App\Domains\Classes', 'App\Domains\Shifts']);

arch('no domain depends on Payroll')
    ->expect(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Notifications', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling', 'App\Domains\Activity', 'App\Domains\Training', 'App\Domains\Classes', 'App\Domains\Shifts'])
    ->not->toUse('App\Domains\Payroll');

arch('Activity, the money log every domain writes to, depends on no domain but Organizations, Identity and Shared (ADR 0046)')
    ->expect('App\Domains\Activity')
    ->not->toUse(['App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance', 'App\Domains\Announcements', 'App\Domains\Imports', 'App\Domains\PlatformBilling', 'App\Domains\Notifications']);

arch('the Notifications domain depends on no other domain but Shared')
    ->expect('App\Domains\Notifications')
    ->not->toUse(['App\Domains\Identity', 'App\Domains\Organizations', 'App\Domains\Members', 'App\Domains\Memberships', 'App\Domains\Billing', 'App\Domains\Attendance']);

arch('domains announce events and never send messages to members themselves')
    ->expect('App\Domains')
    ->not->toUse(['App\Notifications', 'App\Listeners']);

arch('domains do not depend on the HTTP layer')
    ->expect('App\Domains')
    ->not->toUse('App\Http');

arch('domains do not depend on the staff panel')
    ->expect('App\Domains')
    ->not->toUse('App\Filament');

arch('dashboards serve the API and the staff panel alike, depending on neither')
    ->expect('App\Dashboards')
    ->not->toUse(['App\Http', 'App\Filament']);

arch('reports serve the API and the staff panel alike, depending on neither')
    ->expect('App\Reports')
    ->not->toUse(['App\Http', 'App\Filament']);

arch('audiences serve the API, the staff panel and jobs alike, depending on neither (ADR 0065)')
    ->expect('App\Audiences')
    ->not->toUse(['App\Http', 'App\Filament']);
