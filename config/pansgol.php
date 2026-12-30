<?php

return [
    'user' => env('SMS_USERNAME'),
    'key' => env('SMS_APIKEY'),
    'inflight_timeout' => (int) env('SMS_INFLIGHT_TIMEOUT', 120),
    'patterns' => [
        'ورود' => env('SMS_IN'),
        'خروج' => env('SMS_OUT'),
        'کد' => env('SMS_OTP'),
        'عدم حضور' => env('SMS_ABSENT'),
        'دیر آمدن' => env('SMS_LATE'),
        'خلاصه‌ی هفتگی' => env('SMS_WEEKLY'),
        'یادآوری شهریه' => env('SMS_FEE_REMINDER'),
    ],
];
