<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Domains\PlatformBilling\Models\PlatformDetails;
use App\Filament\Admin\Support\AdminAccess;
use App\Filament\Admin\Support\ForFullAdmins;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * The platform as gyms see it on their bills (ADR 0083): its name, TIN,
 * address, phone and the accounts they pay into, for full admins.
 */
class PlatformDetailsPage extends Page
{
    use ForFullAdmins;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Platform details';

    protected static ?string $slug = 'platform';

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('change')
                ->label('Change details')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->authorize(AdminAccess::isFull(...))
                ->modalIcon(Heroicon::OutlinedIdentification)
                ->modalHeading('Change platform details')
                ->modalDescription('New invoices carry these from now on. Invoices already issued keep the name, TIN, address and phone they have, and show the new accounts.')
                ->modalSubmitActionLabel('Save')
                ->fillForm(function (): array {
                    $details = PlatformDetails::current();

                    return [
                        'name' => $details->name,
                        'tin' => $details->tin,
                        'address' => $details->address,
                        'phone' => $details->phone,
                        'pay_to' => $details->pay_to,
                    ];
                })
                ->schema([
                    TextInput::make('name')
                        ->placeholder('Gym Platform PLC')
                        ->helperText('As registered: it is printed on invoices.')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('tin')
                        ->label('TIN')
                        ->placeholder('0012345678')
                        ->regex('/^\d{10}$/')
                        ->validationMessages(['regex' => 'A TIN is 10 digits.']),
                    TextInput::make('address')
                        ->placeholder('Bole, Addis Ababa')
                        ->maxLength(255),
                    TextInput::make('phone')
                        ->placeholder('0911 22 33 44')
                        ->tel()
                        ->maxLength(30),
                    Repeater::make('pay_to')
                        ->label('Accounts gyms pay into')
                        ->helperText('Shown on every unpaid invoice and on the owner\'s bill page. Check the numbers: gyms send money here.')
                        ->simple(
                            TextInput::make('account')
                                ->placeholder('CBE: 1000123456789 (Gym Platform PLC)')
                                ->required()
                                ->maxLength(150),
                        )
                        ->addActionLabel('Add an account')
                        ->defaultItems(0)
                        ->maxItems(10),
                ])
                ->action(function (array $data): void {
                    PlatformDetails::set(
                        (string) $data['name'],
                        isset($data['tin']) ? (string) $data['tin'] : null,
                        isset($data['address']) ? (string) $data['address'] : null,
                        isset($data['phone']) ? (string) $data['phone'] : null,
                        array_values(array_map(fn (mixed $account): string => (string) $account, (array) ($data['pay_to'] ?? []))),
                        AdminAccess::admin(),
                    );

                    Notification::make()->success()->title('Platform details saved.')->send();
                })
                // The page was put together before the change, so it is opened again.
                ->successRedirectUrl(fn (): string => self::getUrl()),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $details = PlatformDetails::current();

        return $schema->components([
            Section::make('On invoices to gyms')
                ->description($details->isSaved()
                    ? 'Each invoice keeps what it was issued with.'
                    : 'From the server\'s settings, until you change them here.')
                ->icon(Heroicon::OutlinedDocumentText)
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextEntry::make('name')->state($details->name)->weight('bold'),
                    TextEntry::make('tin')->label('TIN')->state($details->tin)->placeholder('Not given'),
                    TextEntry::make('address')->state($details->address)->placeholder('Not given'),
                    TextEntry::make('phone')->state($details->phone)->placeholder('Not given'),
                ]),
            Section::make('Accounts gyms pay into')
                ->description('Shown on every unpaid invoice, whenever it was issued, and on the owner\'s bill page.')
                ->icon(Heroicon::OutlinedBanknotes)
                ->schema([
                    TextEntry::make('pay_to')
                        ->hiddenLabel()
                        ->state($details->pay_to)
                        ->listWithLineBreaks()
                        ->placeholder('None: gyms aren\'t told where to pay.'),
                ]),
        ]);
    }
}
