<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets;

use App\Domains\Members\Models\Member;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Filament\Staff\Support\Dates;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Model;

/**
 * One of a member's measures over time on their page (ADR 0074), with an
 * open goal's target as a line. The page shows it only to staff who may
 * track the member.
 */
class MeasurementChart extends ChartWidget
{
    /** Shown on a member's page only: the dashboard takes every widget discovered. */
    protected static bool $isDiscovered = false;

    public ?Model $record = null;

    public ?string $filter = 'weight';

    protected ?string $maxHeight = '260px';

    protected int|string|array $columnSpan = 'full';

    public function getHeading(): string
    {
        return __('Progress over time');
    }

    protected function getType(): string
    {
        return 'line';
    }

    /**
     * @return array<string, string>
     */
    protected function getFilters(): array
    {
        $member = $this->member();
        $measured = $member === null ? [] : Measurement::latestOf($member);

        return collect(Measure::cases())
            ->filter(fn (Measure $measure): bool => isset($measured[$measure->value]))
            ->mapWithKeys(fn (Measure $measure): array => [$measure->value => __($measure->label())])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $member = $this->member();
        $measure = Measure::tryFrom((string) $this->filter) ?? Measure::Weight;

        if ($member === null) {
            return ['datasets' => [], 'labels' => []];
        }

        $entries = Measurement::query()->where('member_id', $member->id)->whereNotNull($measure->value)->orderBy('taken_on')->orderBy('id')->get();
        $goal = ProgressGoal::query()->where('member_id', $member->id)->where('measure', $measure->value)->open()->latest('id')->first();
        $values = $entries->map(fn (Measurement $entry): ?float => $entry->valueOf($measure))->values()->all();

        $datasets = [['label' => __($measure->label()).' ('.$measure->unit().')', 'data' => $values, 'borderColor' => '#6366f1', 'tension' => 0.3]];

        if ($goal !== null) {
            $datasets[] = ['label' => __('Goal'), 'data' => array_fill(0, count($values), $goal->target), 'borderColor' => '#10b981', 'borderDash' => [6, 4], 'pointRadius' => 0];
        }

        return [
            'datasets' => $datasets,
            'labels' => $entries->map(fn (Measurement $entry): string => Dates::short($entry->taken_on))->values()->all(),
        ];
    }

    private function member(): ?Member
    {
        return $this->record instanceof Member ? $this->record : null;
    }
}
