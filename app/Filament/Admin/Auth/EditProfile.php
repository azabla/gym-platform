<?php

declare(strict_types=1);

namespace App\Filament\Admin\Auth;

use App\Filament\Admin\Support\AdminAccess;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's own page: their name and password, and their authenticator app
 * and recovery codes (ADR 0048), and whether they are texted when something is
 * wrong with the system (ADR 0084). Admins sign in with their phone, so there is
 * no email to change here.
 */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getNameFormComponent(),
            Toggle::make('gets_alert_texts')
                ->label('Text me when something is wrong')
                ->helperText('Failed jobs, a late backup or SMS that don\'t go out, between 07:00 and 21:00. It always shows in the panel.')
                ->visible(AdminAccess::isFull(...)),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (array_key_exists('gets_alert_texts', $data)) {
            $record->forceFill(['gets_alert_texts' => (bool) $data['gets_alert_texts']]);
            unset($data['gets_alert_texts']);
        }

        return parent::handleRecordUpdate($record, $data);
    }
}
