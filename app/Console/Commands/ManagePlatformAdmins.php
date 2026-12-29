<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Identity\Enums\PasswordLinkPurpose;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\PasswordLink;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Platform\PlatformAdmins;
use App\Domains\Shared\PhoneNumber\Exceptions\InvalidPhoneNumber;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Console\Command;

class ManagePlatformAdmins extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'platform:admins
        {action : add, remove, list or reset-2fa}
        {--phone= : The person\'s phone, which they sign in with}
        {--name= : Their name, for someone who has no account yet}
        {--role=full : full, or support for one who only sees and helps gyms}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Add, remove or list the platform admins, who open the admin panel at /admin, or reset the authenticator app of one who lost their phone';

    /**
     * Execute the console command. It makes the first platform admin, and is
     * there for emergencies; after that, full admins use the Admins page
     * (ADR 0083). What it does is logged as done on the server.
     */
    public function handle(): int
    {
        return match ($this->argument('action')) {
            'add' => $this->add(),
            'remove' => $this->remove(),
            'list' => $this->listAdmins(),
            'reset-2fa' => $this->resetTwoFactor(),
            default => $this->refuse('Choose add, remove, list or reset-2fa.'),
        };
    }

    private function add(): int
    {
        $role = PlatformRole::tryFrom((string) $this->option('role'));

        if ($role === null) {
            return $this->refuse('Choose full or support for --role.');
        }

        $phone = $this->phone();

        if ($phone === null) {
            return self::FAILURE;
        }

        $user = User::query()->where('phone', $phone->e164)->first();

        $name = $user === null ? ($this->option('name') ?? $this->ask('Their name')) : $user->name;

        if (! is_string($name) || trim($name) === '') {
            return $this->refuse('Give their name with --name.');
        }

        if ($user !== null && $user->is_platform_admin) {
            PlatformAdmins::changeRole($user, $role, null);
        } else {
            $user = PlatformAdmins::add($phone, $name, $role, null);
        }

        if ($user->password === null) {
            $token = PasswordLink::issue($user, PasswordLinkPurpose::Invite);
            $this->info("{$user->name} is now a platform admin. Send them this link to set their password, then they sign in at /admin:");
            $this->line(route('staff.password.edit', $token));

            return self::SUCCESS;
        }

        $this->info("{$user->name} is now a platform admin and signs in at /admin with the password they have.");

        return self::SUCCESS;
    }

    private function remove(): int
    {
        $phone = $this->phone();

        if ($phone === null) {
            return self::FAILURE;
        }

        $user = User::query()->where('phone', $phone->e164)->where('is_platform_admin', true)->first();

        if ($user === null) {
            return $this->refuse('No platform admin has this phone.');
        }

        PlatformAdmins::remove($user, null);
        $this->info("{$user->name} is no longer a platform admin.");

        return self::SUCCESS;
    }

    /**
     * Forget an admin's authenticator app and recovery codes, for a lost
     * phone: they set up a new app on their next sign-in (ADR 0048).
     */
    private function resetTwoFactor(): int
    {
        $phone = $this->phone();

        if ($phone === null) {
            return self::FAILURE;
        }

        $user = User::query()->where('phone', $phone->e164)->where('is_platform_admin', true)->first();

        if ($user === null) {
            return $this->refuse('No platform admin has this phone.');
        }

        PlatformAdmins::resetAuthenticator($user, null);
        $this->info("{$user->name} sets up a new authenticator app the next time they sign in at /admin.");

        return self::SUCCESS;
    }

    private function listAdmins(): int
    {
        $admins = User::query()->where('is_platform_admin', true)->orderBy('name')->get(['name', 'phone', 'email', 'platform_role']);

        if ($admins->isEmpty()) {
            $this->info('There are no platform admins yet. Add one with: php artisan platform:admins add --phone=… --name=…');

            return self::SUCCESS;
        }

        $this->table(['Name', 'Phone', 'Email', 'Kind'], $admins->map(fn (User $admin): array => [$admin->name, $admin->phone, $admin->email, $admin->platform_role?->label()])->all());

        return self::SUCCESS;
    }

    private function phone(): ?PhoneNumber
    {
        $typed = $this->option('phone') ?? $this->ask('Their phone');

        try {
            return PhoneNumber::of(is_string($typed) ? $typed : '');
        } catch (InvalidPhoneNumber) {
            $this->refuse('Give a phone number like 0911 234 567.');

            return null;
        }
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
