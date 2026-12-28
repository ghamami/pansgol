<?php

namespace App\Support;

use Carbon\CarbonInterface;

class Jalali
{
    private const MONTHS = [
        1 => 'فروردین',
        2 => 'اردیبهشت',
        3 => 'خرداد',
        4 => 'تیر',
        5 => 'مرداد',
        6 => 'شهریور',
        7 => 'مهر',
        8 => 'آبان',
        9 => 'آذر',
        10 => 'دی',
        11 => 'بهمن',
        12 => 'اسفند',
    ];

    private const WEEKDAYS = [
        0 => 'یکشنبه',
        1 => 'دوشنبه',
        2 => 'سه‌شنبه',
        3 => 'چهارشنبه',
        4 => 'پنجشنبه',
        5 => 'جمعه',
        6 => 'شنبه',
    ];

    private const FA_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    public static function faDigits(string|int $value): string
    {
        return str_replace(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], self::FA_DIGITS, (string) $value);
    }

    public static function toJalali(int $gy, int $gm, int $gd): array
    {
        $gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = 355666 + (365 * $gy)
            + intdiv($gy2 + 3, 4)
            - intdiv($gy2 + 99, 100)
            + intdiv($gy2 + 399, 400)
            + $gd
            + $gdm[$gm - 1];

        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;

        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }

        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }

        return [$jy, $jm, $jd];
    }

    public static function nowParts(?CarbonInterface $now = null): array
    {
        $n = $now ? $now->copy()->setTimezone('Asia/Tehran') : now('Asia/Tehran');
        [$jy, $jm, $jd] = self::toJalali((int) $n->year, (int) $n->month, (int) $n->day);

        $jyFa = self::faDigits($jy);
        $jdFa = self::faDigits($jd);
        $monthName = self::MONTHS[$jm] ?? '';
        $weekday = self::WEEKDAYS[(int) $n->dayOfWeek] ?? '';
        $time = self::faDigits($n->format('H:i'));

        return [
            'date' => $n->toDateString(),
            'time' => $n->format('H:i'),
            'timeFa' => $time,
            'jy' => $jy,
            'jm' => $jm,
            'jd' => $jd,
            'month' => "{$jyFa} {$monthName}",
            'monthAlt' => "{$monthName} {$jyFa}",
            'full' => "{$weekday} {$jdFa} {$monthName}",
            'at' => "{$weekday} {$jdFa} {$monthName}، {$time}",
        ];
    }

    public static function isValidMonthLabel(string $label): bool
    {
        $trimmed = trim($label);
        $monthsPattern = implode('|', array_map(fn ($m) => preg_quote($m, '/'), self::MONTHS));
        $yearPattern = '[۰-۹0-9]{4}';

        return (bool) preg_match("/^(?:{$yearPattern}\s+(?:{$monthsPattern})|(?:{$monthsPattern})\s+{$yearPattern})$/u", $trimmed);
    }

    public static function isPaid(array $pay, int $studentId, array $parts): bool
    {
        $primary = $pay[$studentId.':'.$parts['month']] ?? null;
        if (is_array($primary) && !empty($primary['ok'])) {
            return true;
        }

        $alt = $pay[$studentId.':'.$parts['monthAlt']] ?? null;
        return is_array($alt) && !empty($alt['ok']);
    }

    public static function payDay(array $student): int
    {
        return max(1, min(29, (int) ($student['payDay'] ?? 5)));
    }

    public static function isLocked(array $student, array $pay, ?array $parts = null): bool
    {
        $parts ??= self::nowParts();
        if (self::isPaid($pay, (int) ($student['id'] ?? -1), $parts)) {
            return false;
        }

        return $parts['jd'] > self::payDay($student);
    }
}
