<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Admins;

use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Organizations\Exceptions\PlatformAdminRefused;
use App\Domains\Organizations\Platform\PlatformAdmins;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Admin\AdminUser;
use App\Filament\Admin\Resources\Admins\Pages\ListAdmins;
use App\Filament\Admin\Support\AdminAccess;
use App\Filament\Admin\Support\ChecksTheKindOfAdmin;
use App\Filament\Admin\Support\OwnCode;
use App\Filament\Staff\Support\Tables;
use App\Rules\ValidPhoneNumber;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The platform's admins (ADR 0083), for full admins: adding one by phone,
 * changing their kind, resetting a lost authenticator app and removing them.
 * Each asks for the admin's own code, and nobody changes themselves.
 */
class AdminResource extends Resource
{
    use ChecksTheKindOfAdmin;

    protected static ?string $model = AdminUser::class;

    protected static ?string $modelLabel = 'admin';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'admins';

    /**
     * @return Builder<AdminUser>
     */
    public static function getEloquentQuery(): Builder
    {
        return AdminUser::query()->where('is_platform_admin', true);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedShieldCheck, 'No admins like this', 'Try another filter.')
            ->defaultSort('name')
            ->searchPlaceholder('Name or phone')
            ->columns([
                TextColumn::make('name')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (AdminUser $record): ?string => self::isYou($record) ? 'You' : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')->placeholder('—')->searchable(),
                TextColumn::make('platform_role')
                    ->label('Kind')
                    ->formatStateUsing(fn (PlatformRole $state): string => $state->label())
                    ->badge()
                    ->color(fn (PlatformRole $state): string => $state === PlatformRole::Full ? 'primary' : 'info')
                    ->placeholder('Support admin'),
                IconColumn::make('password_set')
                    ->label('Password set')
                    ->state(fn (AdminUser $record): bool => $record->password !== null)
                    ->boolean(),
                IconColumn::make('authenticator')
                    ->label('Authenticator app')
                    ->state(fn (AdminUser $record): bool => filled($record->app_authentication_secret))
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('platform_role')
                    ->label('Kind')
                    ->native(false)
                    ->options(self::roles()),
            ])
            ->recordActions([
                self::changeRoleAction(),
                self::resetAuthenticatorAction(),
                self::removeAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdmins::route('/'),
        ];
    }

    public static function addAction(): Action
    {
        return Action::make('add')
            ->label('Add admin')
            ->icon(Heroicon::OutlinedUserPlus)
            ->authorize(AdminAccess::isFull(...))
            ->modalIcon(Heroicon::OutlinedUserPlus)
            ->modalHeading('Add an admin')
            ->modalDescription('They get an SMS to set a password, or to sign in with the one they have, and set up an authenticator app the first time.')
            ->modalSubmitActionLabel('Add admin')
            ->schema([
                TextInput::make('phone')
                    ->placeholder('0911 22 33 44')
                    ->tel()
                    ->rules([new ValidPhoneNumber])
                    ->required()
                    ->helperText('They sign in with it.'),
                TextInput::make('name')
                    ->placeholder('Selam Tadesse')
                    ->required()
                    ->maxLength(255)
                    ->helperText('Someone who already has an account keeps the name on it.'),
                self::roleField()->default(PlatformRole::Support->value),
                OwnCode::field(),
            ])
            ->action(function (array $data, Action $action): void {
                OwnCode::check($data, $action);

                self::orRefuse($action, fn () => PlatformAdmins::add(
                    PhoneNumber::of((string) $data['phone']),
                    (string) $data['name'],
                    PlatformRole::from((string) $data['role']),
                    AdminAccess::admin(),
                ));

                Notification::make()->success()->title('Admin added. They have an SMS to sign in.')->send();
            });
    }

    private static function changeRoleAction(): Action
    {
        return Action::make('changeRole')
            ->label('Change kind')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->authorize(AdminAccess::isFull(...))
            ->hidden(fn (AdminUser $record): bool => self::isYou($record))
            ->modalIcon(Heroicon::OutlinedArrowsRightLeft)
            ->modalHeading(fn (AdminUser $record): string => 'What '.$record->name.' may do')
            ->modalDescription('It applies at once, also where they are signed in now.')
            ->modalSubmitActionLabel('Change kind')
            ->fillForm(fn (AdminUser $record): array => ['role' => ($record->platform_role ?? PlatformRole::Support)->value])
            ->schema([
                self::roleField(),
                OwnCode::field(),
            ])
            ->action(function (AdminUser $record, array $data, Action $action): void {
                OwnCode::check($data, $action);
                self::orRefuse($action, fn () => PlatformAdmins::changeRole($record, PlatformRole::from((string) $data['role']), AdminAccess::admin()));

                Notification::make()->success()->title('Kind of admin changed.')->send();
            });
    }

    private static function resetAuthenticatorAction(): Action
    {
        return Action::make('resetAuthenticator')
            ->label('Reset authenticator')
            ->icon(Heroicon::OutlinedDevicePhoneMobile)
            ->color('gray')
            ->authorize(AdminAccess::isFull(...))
            ->hidden(fn (AdminUser $record): bool => self::isYou($record) || blank($record->app_authentication_secret))
            ->modalIcon(Heroicon::OutlinedDevicePhoneMobile)
            ->modalHeading(fn (AdminUser $record): string => 'Reset '.$record->name.'\'s authenticator app?')
            ->modalDescription('For a lost phone. Call them first to be sure it is them: until they set up a new app, their password alone signs them in.')
            ->modalSubmitActionLabel('Reset authenticator')
            ->schema([OwnCode::field()])
            ->action(function (AdminUser $record, array $data, Action $action): void {
                OwnCode::check($data, $action);
                self::orRefuse($action, fn () => PlatformAdmins::resetAuthenticator($record, AdminAccess::admin()));

                Notification::make()->success()->title('They set up a new authenticator app the next time they sign in.')->send();
            });
    }

    private static function removeAction(): Action
    {
        return Action::make('remove')
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->authorize(AdminAccess::isFull(...))
            ->hidden(fn (AdminUser $record): bool => self::isYou($record))
            ->modalIcon(Heroicon::OutlinedUserMinus)
            ->modalHeading(fn (AdminUser $record): string => 'Remove '.$record->name.' as an admin?')
            ->modalDescription('They can no longer open the admin panel or visit gyms, from now on. If they work at a gym, that stays as it is, and so does what they did in the Admin log.')
            ->modalSubmitActionLabel('Remove admin')
            ->schema([OwnCode::field()])
            ->action(function (AdminUser $record, array $data, Action $action): void {
                OwnCode::check($data, $action);
                self::orRefuse($action, fn () => PlatformAdmins::remove($record, AdminAccess::admin()));

                Notification::make()->success()->title('Admin removed.')->send();
            });
    }

    private static function roleField(): Radio
    {
        return Radio::make('role')
            ->label('What they may do')
            ->options(self::roles())
            ->descriptions(collect(PlatformRole::cases())->mapWithKeys(fn (PlatformRole $role): array => [$role->value => $role->description()])->all())
            ->required();
    }

    /**
     * @return array<string, string>
     */
    private static function roles(): array
    {
        return collect(PlatformRole::cases())->mapWithKeys(fn (PlatformRole $role): array => [$role->value => $role->label()])->all();
    }

    private static function isYou(AdminUser $admin): bool
    {
        return $admin->getKey() === AdminAccess::admin()->getKey();
    }

    /**
     * @param  callable(): mixed  $change
     */
    private static function orRefuse(Action $action, callable $change): void
    {
        try {
            $change();
        } catch (PlatformAdminRefused $refused) {
            Notification::make()->danger()->title($refused->getMessage())->send();
            $action->halt();
        }
    }
}
