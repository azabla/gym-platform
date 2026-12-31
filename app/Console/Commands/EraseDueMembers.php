<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ErasesPeople;
use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Members\Models\Member;
use App\Domains\Members\Photos\MemberPhoto;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EraseDueMembers extends Command
{
    use ErasesPeople;
    use RunsForEachGym;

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
    public function handle(MemberPhoto $photos): int
    {
        $gymIds = Member::query()->acrossOrganizations()->withTrashed()
            ->whereNotNull('erase_requested_at')
            ->whereNull('erased_at')
            ->distinct()
            ->pluck('organization_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $erased = $this->forEachGym(Organization::query()->whereKey($gymIds)->orderBy('id')->get(), fn (Organization $gym): int => $this->eraseDueAt($gym, $photos));

        $this->info("Erased {$erased} ".Str::plural('member', $erased).'.');

        return $this->outcome();
    }

    private function eraseDueAt(Organization $gym, MemberPhoto $photos): int
    {
        $due = Member::query()->withTrashed()
            ->whereNotNull('erase_requested_at')
            ->whereNull('erased_at')
            ->where('erase_on', '<=', $gym->today()->toDateString())
            ->get();

        $erased = 0;

        // One member who can't be erased doesn't keep the others waiting.
        foreach ($due as $member) {
            $erased += $this->runAt($gym, function () use ($gym, $member, $photos): int {
                $users = $this->usersBelongingNowhereElse((int) $gym->getKey(), [], [(string) $member->phone], wholeGym: false);
                $photos->remove($member);

                DB::transaction(function () use ($member, $users): void {
                    $this->eraseMembers([(int) $member->getKey()]);
                    $this->eraseUsers($users);
                });

                return 1;
            });
        }

        return $erased;
    }
}
