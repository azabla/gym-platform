<?php

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;

it('goes on to the next gym when one gym fails, reports it and ends as a failure', function () {
    Exceptions::fake();
    $broken = Organization::factory()->create();
    $well = Organization::factory()->create();
    Staff::factory()->for($broken)->create();
    Staff::factory()->for($well)->create();
    $seen = [];
    Staff::retrieved(function (Staff $staff) use ($broken, &$seen): void {
        $seen[] = $staff->organization_id;

        throw_if($staff->organization_id === $broken->id, new RuntimeException('Something is wrong at this gym'));
    });

    $this->artisan('shifts:make-ahead')->assertFailed();

    expect($seen)->toContain($broken->id, $well->id)
        ->and(app(CurrentOrganization::class)->has())->toBeFalse();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Something is wrong at this gym');
});

it('erases the other members due when one cannot be erased', function () {
    Exceptions::fake();
    $gym = Organization::factory()->create();
    actingAsOrganization($gym);
    $branch = Branch::factory()->for($gym)->create();
    [$stuck, $other] = Member::factory()->count(2)->for($gym)->for($branch, 'homeBranch')->create();
    DB::table('members')->whereIn('id', [$stuck->id, $other->id])->update(['erase_requested_at' => CarbonImmutable::now()->subDays(31), 'erase_on' => $gym->today()->subDay()->toDateString()]);
    DB::listen(function ($query) use ($stuck): void {
        throw_if(str_starts_with($query->sql, 'update "members"') && in_array($stuck->id, $query->bindings, true), new RuntimeException('This member cannot be erased'));
    });

    $this->artisan('members:erase-due')->expectsOutputToContain('Erased 1 member.')->assertFailed();

    expect(DB::table('members')->where('id', $stuck->id)->value('erased_at'))->toBeNull()
        ->and(DB::table('members')->where('id', $other->id)->value('erased_at'))->not->toBeNull();
});

it('has every command that works gym by gym do it through RunsForEachGym', function () {
    $onTheirOwn = collect(File::files(app_path('Console/Commands')))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/->run\(\$|Organization::query\(\)[^;{]*->each\(|foreach \(Organization::query/', (string) file_get_contents($file->getPathname())) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getBasename('.php'))
        ->values()
        ->all();

    expect($onTheirOwn)->toBe([]);
});
