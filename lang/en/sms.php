<?php

/*
| Texts about signing in and staff accounts (ADR 0010, ADR 0019). They name
| the app and the gym, nothing personal. Amharic goes in lang/am/sms.php,
| with the same keys and placeholders (ADR 0034).
*/

return [

    'sign_in_code' => 'Your :app sign-in code is :code. It expires in :minutes minutes. Don\'t share it with anyone.',

    'password_invite' => ':gym added you as staff on :app. Set your password within 7 days: :url',

    'password_reset' => 'Reset your :app staff password within 60 minutes: :url If you didn\'t ask for this, ignore it.',

    // For the platform's own admins (ADR 0083).
    'platform_admin_invite' => 'You were added as an admin of :app. Set your password within 7 days: :url',

    'platform_admin_added' => 'You were added as an admin of :app. Sign in at :url with your phone and password.',

    'staff_added' => ':gym added you as staff on :app. Sign in at :url with your phone and password.',

];
