<?php
declare(strict_types=1);
// Rename to config.local.php INSIDE the private aram folder, outside public_html.
// Only edit the values below. Do not use demo credentials in production.
return [
    'APP_ENV' => 'production',
    'APP_URL' => 'https://your-domain.example',
    'DB_DSN' => 'mysql:host=localhost;dbname=CHANGE_ME_DATABASE;charset=utf8mb4',
    'DB_USER' => 'CHANGE_ME_DATABASE_USER',
    'DB_PASSWORD' => 'CHANGE_ME_RANDOM_DATABASE_PASSWORD',
    'ADMIN_EMAIL' => 'owner@your-domain.example',
    'ADMIN_PASSWORD' => 'CHANGE_ME_UNIQUE_ADMIN_PASSWORD_MINIMUM_12_CHARACTERS',
    'ZARINPAL_MERCHANT_ID' => '',
    // Generate: php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
    // Keep this key outside Git and back it up separately. Do not change after storing records.
    'APP_KEY' => '',
    'SMS_DRIVER' => 'disabled', // melipayamak on real hosting; sandbox only in demo/test
    'MELIPAYAMAK_USERNAME' => '',
    'MELIPAYAMAK_PASSWORD' => '', // panel password/APIKey permitted by your account
    'MELIPAYAMAK_OTP_BODY_ID' => '', // approved template: one parameter, OTP code
    'MELIPAYAMAK_BOOKING_BODY_ID' => '', // approved template: tracking code;15

];
