<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ErasesPeople;
use App\Domains\Members\Models\Member;
use App\Domains\Members\Photos\MemberPhoto;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EraseDueMembers extends Command
{
    use ErasesPeople;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'members:erase-due';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Erase the details of members whose erasure an owner asked for 30 days ago';

    /**
     * Runs daily, over every gym, paused ones too: each member whose erase
     * day has come in their gym's today is forgotten (ADR 0049). Their
     * payments, memberships and visits stay, with no name; their member
     * account goes too if they belong to no other gym.
     */
    public function handle(CurrentOrganization $currentOrganization, MemberPhoto $photos): int
    {
        $erased = 0;
        $gymIds = Member::query()->acrossOrganizations()->withTrashed()
            ->whereNotNull('erase_requested_at')
            ->whereNull('erased_at')
            ->distinct()
            ->pluck('organization_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        foreach (Organization::query()->whereKey($gymIds)->orderBy('id')->get() as $gym) {
            $erased += (int) $currentOrganization->run($gym, fn (): int => $this->eraseDueAt($gym, $photos));
        }

        $this->info("Erased {$erased} ".Str::plural('member', $erased).'.');

        return self::SUCCESS;
    }

    private function eraseDueAt(Organization $gym, MemberPhoto $photos): int
    {
        $due = Member::query()->withTrashed()
            ->whereNotNull('erase_requested_at')
            ->whereNull('erased_at')
            ->where('erase_on', '<=', $gym->today()->toDateString())
            ->get();

        foreach ($due as $member) {
            $users = $this->usersBelongingNowhereElse((int) $gym->getKey(), [], [(string) $member->phone], wholeGym: false);
            $photos->remove($member);

            DB::transaction(function () use ($member, $users): void {
                $this->eraseMembers([(int) $member->getKey()]);
                $this->eraseUsers($users);
            });
        }

        return $due->count();
    }
}
