<?php

declare(strict_types=1);

namespace App\Filament\Admin\Auth;

use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Schemas\Schema;

/**
 * An admin's own page: their name and password, and their authenticator app
 * and recovery codes (ADR 0048). Admins sign in with their phone, so there is
 * no email to change here.
 */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getNameFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }
}
