<?php

use App\Domains\Identity\Models\PasswordLink;
use App\Domains\Identity\Models\SignInCode;
use App\Domains\Imports\Models\MemberImportRow;
use App\Domains\Notifications\Models\InboxMessage;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A run cut off by a crash or a power cut leaves its lock behind, which would keep the command from
// running for a day. So a lock lasts this many minutes at most, longer than its runs take (ADR 0088).
$shortLock = 10;
$longLock = 50;

// Chapa's own call after a payment may not arrive, so open payment links are checked regularly (ADR 0009).
Schedule::command('billing:check-payment-links')->everyTenMinutes()->withoutOverlapping($longLock);

// Sign-in codes and password links are deleted a day after they expire (ADRs 0010 and 0019),
// the rows of member imports, with their names and phones, 30 days after they finish (ADR 0044),
// and inbox messages 90 days after they were sent (ADR 0049).
Schedule::command('model:prune', ['--model' => [SignInCode::class, PasswordLink::class, MemberImportRow::class, InboxMessage::class]])->daily();

// Failed jobs can hold a member's name or phone, so they are deleted 30 days after they failed (ADR 0084).
Schedule::command('queue:prune-failed', ['--hours' => 30 * 24])->dailyAt('00:10')->withoutOverlapping($longLock);

// Problems with the system itself, for platform admins to hear of (ADR 0084).
Schedule::command('health:check')->everyFiveMinutes()->withoutOverlapping($shortLock);

// Monthly expenses such as rent and salaries are recorded on their day, from 06:00 where each gym is (ADR 0047).
Schedule::command('expenses:record-repeating')->hourly()->withoutOverlapping($longLock);

// Phones' sign-ins unused for 30 days (staff app) or 90 (members app) are ended (ADR 0046).
Schedule::command('sign-ins:end-unused')->dailyAt('01:30')->withoutOverlapping($longLock);

// Closed gyms' owners are reminded a week before their data is erased, and it is erased on the day (ADR 0048).
Schedule::command('gyms:erase-closed')->dailyAt('02:30')->withoutOverlapping($longLock);

// Members whose erasure an owner asked for 30 days ago are erased (ADR 0049).
Schedule::command('members:erase-due')->dailyAt('02:45')->withoutOverlapping($longLock);

// Leads that never joined are erased 12 months after anything last happened to them (ADR 0075).
Schedule::command('leads:erase-stale')->dailyAt('03:00')->withoutOverlapping($longLock);

// Members hear before their membership ends, and the day after; each gym's go out from 09:00 its time (ADR 0012).
Schedule::command('notifications:send-membership-reminders')->hourly()->withoutOverlapping($longLock);

// Members hear when a training pack or class pass is running low, used up or ending, from 09:00 each gym's time (ADR 0059).
Schedule::command('notifications:send-pack-reminders')->hourly()->withoutOverlapping($longLock);

// Staff hear how many members to call, once a day from 08:00 each gym's time (ADR 0027).
Schedule::command('notifications:send-staff-morning-list')->hourly()->withoutOverlapping($longLock);

// Members hear of a closure the day before, from 09:00 where each gym is (ADR 0039).
Schedule::command('notifications:send-closure-reminders')->hourly()->withoutOverlapping($longLock);

// Yearly holidays come back on the same Ethiopian date once they end (ADR 0039).
Schedule::command('branch-closures:repeat-yearly')->hourly()->withoutOverlapping($longLock);

// The platform's invoices to gyms are issued a week before each period, paused gyms included (ADR 0045).
Schedule::command('platform-billing:run')->hourly()->withoutOverlapping($longLock);

// Scheduled announcements go out within a minute of their time (ADR 0015).
Schedule::command('announcements:send-due')->everyMinute()->withoutOverlapping($shortLock);

// Offers scheduled for later are given within a minute of their time (ADR 0064).
Schedule::command('offers:give-due')->everyMinute()->withoutOverlapping($shortLock);

// Runs of repeating offers and announcements are made a day ahead (ADR 0066).
Schedule::command('repeats:make-due')->everyFifteenMinutes()->withoutOverlapping($shortLock);
Schedule::command('invoices:raise-due')->hourly()->withoutOverlapping($longLock);

// Members marked a no-show an hour ago are charged the gym's fee, if it has one (ADR 0087).
Schedule::command('fees:charge-no-shows')->everyFifteenMinutes()->withoutOverlapping($shortLock);

// Cash handed to someone and not confirmed within a day is flagged (ADR 0070).
Schedule::command('cash-handovers:flag-unconfirmed')->hourly()->withoutOverlapping($longLock);

// Each weekly class is put on the timetable two weeks ahead (ADR 0055).
Schedule::command('classes:make-ahead')->dailyAt('00:30')->withoutOverlapping($longLock);

// Everyone's shifts are made four weeks ahead from their week (ADR 0079).
Schedule::command('shifts:make-ahead')->dailyAt('00:40')->withoutOverlapping($longLock);

// Tell owners and managers who hasn't come for their shift, and clock out who forgot to (ADR 0079).
Schedule::command('shifts:tell-who-is-late')->everyFiveMinutes()->withoutOverlapping($shortLock);
Schedule::command('shifts:close-forgotten')->everyFifteenMinutes()->withoutOverlapping($shortLock);

// Members hear of a class they booked about two hours before it (ADR 0055).
Schedule::command('classes:remind')->everyFifteenMinutes()->withoutOverlapping($shortLock);

// Members hear of a booked training session about two hours before it (ADR 0052).
Schedule::command('training:remind-sessions')->everyFifteenMinutes()->withoutOverlapping($shortLock);

// The database is dumped to the private backups bucket at 02:00 in Addis Ababa, on the deployed app only (ADR 0028).
Schedule::command('db:backup')->dailyAt('23:00')->environments('production')->withoutOverlapping($longLock);
