 <?php
//  | Expiry is configurable, not hard-coded. Set SCRATCH_CARD_EXPIRY_DAYS in .env to change it
//  | (run `php artisan config:clear` after editing .env).
//  */
return [
    'expiry_days'   => (int) env('SCRATCH_CARD_EXPIRY_DAYS', 30),
    'reminder_days' => (int) env('SCRATCH_CARD_REMINDER_DAYS', 2), // used by the reminder job in Stage 3/8
];