<?php

declare(strict_types=1);

namespace App\Domains\Identity\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\SignIns;
use App\Domains\Shared\Language\Language;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Someone who can sign in: staff with their phone (or, for older accounts,
 * email) and a password (ADR 0019), members of a gym with a code sent to
 * their phone (ADR 0010). Every user has an email or a phone number.
 *
 * @property bool $is_platform_admin
 * @property PlatformRole|null $platform_role
 * @property bool $gets_alert_texts whether a full platform admin is texted when something is wrong with the system (ADR 0084)
 */
#[Fillable(['name', 'email', 'phone', 'password', 'message_language'])]
#[Hidden(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'])]
#[UseFactory(UserFactory::class)]
class User extends Authenticatable
{
    /**
     * @use HasApiTokens<PersonalAccessToken>
     * @use HasFactory<UserFactory>
     */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The same default as the database column.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'message_language' => 'en',
        'is_platform_admin' => false,
        'platform_role' => null,
        'gets_alert_texts' => true,
    ];

    /**
     * Make the user a platform admin of a kind, or stop them being one.
     * Platform admins open the admin panel, across every gym (ADR 0042);
     * only PlatformAdmins calls this, which logs it (ADR 0083).
     */
    public function makePlatformAdmin(bool $isAdmin = true, PlatformRole $role = PlatformRole::Full): void
    {
        $this->forceFill(['is_platform_admin' => $isAdmin, 'platform_role' => $isAdmin ? $role : null])->save();
    }

    /**
     * Whether they do everything in the admin panel, not only support.
     */
    public function isFullPlatformAdmin(): bool
    {
        return $this->is_platform_admin && $this->platform_role === PlatformRole::Full;
    }

    /**
     * Forget their authenticator app and recovery codes.
     */
    public function forgetAuthenticator(): void
    {
        $this->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();
    }

    /**
     * Forget who the user is, when the gym they belonged to is erased and
     * they belong nowhere else (ADR 0048): every sign-in ends, and their name,
     * phone, email and password are gone. The row stays, as records point at it.
     */
    public function erase(): void
    {
        DB::transaction(function (): void {
            foreach (SignIns::of($this) as $token) {
                SignIns::end($token);
            }

            $this->forceFill([
                'name' => 'Erased',
                'email' => "erased-{$this->getKey()}@erased.invalid",
                'email_verified_at' => null,
                'phone' => null,
                'password' => null,
                'remember_token' => null,
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
            ])->save();
        });
    }

    /**
     * The user who signs in with the phone number, created the first time,
     * named after the person. A phone number reaches a user only through a
     * sign-in code sent to it, so it is always the user's own.
     */
    public static function forPhone(PhoneNumber $phone, string $name): self
    {
        return static::query()->firstOrCreate(['phone' => $phone->e164], ['name' => $name]);
    }

    /**
     * The language of the user's own messages as staff: their inbox and their
     * SMS, and the staff panel. See ADR 0034 and ADR 0041.
     */
    public function messageLanguage(): Language
    {
        return $this->message_language;
    }

    /**
     * Where SMS messages to the user go: their phone, if they have one.
     */
    public function routeNotificationForSms(): ?string
    {
        return $this->phone;
    }

    /**
     * Stored in E.164 form (+251911234567), however it was typed, and read as
     * stored.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function phone(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?string => $value,
            set: fn (?string $value): ?string => $value === null ? null : PhoneNumber::of($value)->e164,
        );
    }

    /**
     * Emails are stored in lowercase, so signing in works however they are typed.
     *
     * @return Attribute<never, string|null>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => $value === null ? null : Str::lower($value));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'message_language' => Language::class,
            'is_platform_admin' => 'boolean',
            'platform_role' => PlatformRole::class,
            'gets_alert_texts' => 'boolean',
        ];
    }
}
