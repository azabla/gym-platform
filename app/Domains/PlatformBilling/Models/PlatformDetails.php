<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Models;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Who bills the gyms (ADR 0083): the platform's name, TIN, address and phone
 * on its invoices, and the accounts gyms pay into. One row for the platform;
 * until a full admin saves it, config/platform.php is used. Invoices keep
 * what they were issued with, except the accounts, which are always today's.
 *
 * @property string $name
 * @property string|null $tin
 * @property string|null $address
 * @property string|null $phone
 * @property list<string> $pay_to
 */
class PlatformDetails extends Model
{
    public $incrementing = false;

    protected $table = 'platform_details';

    public static function current(): self
    {
        return self::query()->first() ?? self::fromTheServer();
    }

    /**
     * Whether an admin has saved them, rather than the server's settings.
     */
    public function isSaved(): bool
    {
        return $this->exists;
    }

    /**
     * @param  list<string>  $payTo  each as "Bank or wallet: account number (name)"
     */
    public static function set(string $name, ?string $tin, ?string $address, ?string $phone, array $payTo, User $by): void
    {
        DB::transaction(function () use ($name, $tin, $address, $phone, $payTo, $by): void {
            $details = self::query()->lockForUpdate()->first() ?? self::fromTheServer();
            $before = $details->forTheLog();
            $details->forceFill([
                'name' => trim($name),
                'tin' => self::orNull($tin),
                'address' => self::orNull($address),
                'phone' => self::orNull($phone),
                'pay_to' => array_values(array_filter(array_map(trim(...), $payTo), fn (string $account): bool => $account !== '')),
            ])->save();
            $changes = PlatformLog::changes($before, $details->forTheLog());

            if ($changes !== []) {
                PlatformLog::record(PlatformAction::PlatformDetailsChanged, $by, details: $changes);
            }
        });
    }

    private static function fromTheServer(): self
    {
        $payTo = config('platform.pay_to');

        return (new self)->forceFill([
            'id' => 1,
            'name' => (string) config('platform.name'),
            'tin' => self::orNull(config('platform.tin')),
            'address' => self::orNull(config('platform.address')),
            'phone' => self::orNull(config('platform.phone')),
            'pay_to' => is_array($payTo) ? array_values(array_filter($payTo, is_string(...))) : [],
        ]);
    }

    private static function orNull(mixed $text): ?string
    {
        return is_scalar($text) && trim((string) $text) !== '' ? trim((string) $text) : null;
    }

    /**
     * @return array<string, string|null>
     */
    private function forTheLog(): array
    {
        return [
            'name' => $this->name,
            'tin' => $this->tin,
            'address' => $this->address,
            'phone' => $this->phone,
            'pay_to' => $this->pay_to === [] ? null : implode(', ', $this->pay_to),
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['pay_to' => 'array'];
    }
}
