<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets;

use App\Domains\Attendance\Models\AccessCredential;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\Members\MemberResource;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The desk's search box at the top of the dashboard (ADR 0050): a name or
 * phone shows matches as it is typed, and Enter opens the first; a code
 * from a QR scanner, which types like a keyboard, opens its member after
 * the door's checks, without letting them in. Members at the staff
 * member's branches come first.
 */
class DeskSearch extends Widget
{
    /** How many matches show. */
    private const MATCHES = 6;

    protected string $view = 'staff-panel.widgets.desk-search';

    protected static ?int $sort = -1;

    protected int|string|array $columnSpan = 'full';

    public string $search = '';

    public static function canView(): bool
    {
        return Gate::allows('viewAny', Member::class);
    }

    /**
     * @return Collection<int, Member>
     */
    public function matches(): Collection
    {
        $search = trim($this->search);

        if (mb_strlen($search) < 2 || self::looksLikeACode($search)) {
            return new Collection;
        }

        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return Member::query()
            ->search($search)
            ->with('homeBranch')
            ->when($branchIds !== null, fn ($query) => $query->orderByRaw('CASE WHEN home_branch_id IN ('.implode(',', array_map('intval', $branchIds)).') THEN 0 ELSE 1 END'))
            ->orderBy('full_name')
            ->limit(self::MATCHES)
            ->get();
    }

    /**
     * Enter: the scanned code's member, or the first match.
     */
    public function open(): void
    {
        $search = trim($this->search);
        $member = self::looksLikeACode($search) ? AccessCredential::memberForCode($search) : $this->matches()->first();

        if ($member === null) {
            Notification::make()->warning()
                ->title(self::looksLikeACode($search) ? __('This code isn\'t a member\'s current QR code. Ask them to open it again in the app.') : __('No member found.'))
                ->send();

            return;
        }

        $this->redirect(MemberResource::getUrl('view', ['record' => $member]));
    }

    public function urlOf(Member $member): string
    {
        return MemberResource::getUrl('view', ['record' => $member]);
    }

    private static function looksLikeACode(string $search): bool
    {
        return str_starts_with(strtoupper($search), 'GQ1');
    }
}
