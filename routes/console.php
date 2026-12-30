<?php

use App\Support\{Jalali, Sms, Store};
use Carbon\Carbon;
use Illuminate\Support\Facades\{Log, Schedule};

// --- Easy-to-adjust schedule settings (Asia/Tehran) ---
// Weekly summary: 0=Sun, 1=Mon, 2=Tue, 3=Wed, 4=Thu, 5=Fri, 6=Sat
$WEEKLY_DAY = 5;    // Friday
$WEEKLY_HOUR = 18;  // 18:00 Tehran time

// Monthly tuition reminder: 1st of each Jalali month at 10:00 AM Tehran time
$FEE_REMINDER_DAY = 1;
$FEE_REMINDER_HOUR = 10;

Schedule::call(function () use ($WEEKLY_DAY, $WEEKLY_HOUR, $FEE_REMINDER_DAY, $FEE_REMINDER_HOUR) {
    $n = now('Asia/Tehran');
    $date = $n->toDateString();
    $min = $n->hour * 60 + $n->minute;
    $parts = Jalali::nowParts($n);

    // 1) Daily absent SMS (existing logic, non-Friday)
    if (!$n->isFriday()) {
        Store::run(function (&$d) use ($date, $min) {
            $x = &$d['data'];
            $students = is_array($x['students'] ?? null) ? $x['students'] : [];

            foreach ($students as $s) {
                if (!is_array($s) || empty($s['sms']) || !empty($s['susp'])) {
                    continue;
                }

                $absAt = trim((string) ($s['absAt'] ?? ''));
                if (!preg_match('/^(\d{2}):(\d{2})$/', $absAt, $m)) {
                    Log::warning('pansgol: invalid absAt skipped', ['student_id' => $s['id'] ?? null, 'absAt' => $absAt]);
                    continue;
                }

                $h = (int) $m[1];
                $mi = (int) $m[2];
                if ($h < 0 || $h > 23 || $mi < 0 || $mi > 59) {
                    Log::warning('pansgol: out-of-range absAt skipped', ['student_id' => $s['id'] ?? null, 'absAt' => $absAt]);
                    continue;
                }

                $at = $h * 60 + $mi;
                $sid = $s['id'] ?? null;
                if ($sid === null) {
                    continue;
                }

                if (
                    $min < $at
                    || !empty($x['ov']["{$sid}-{$date}"])
                    || !empty($x['leave']["{$sid}:{$date}"])
                    || !empty($d['abs'][$date][$sid])
                ) {
                    continue;
                }

                $d['abs'] = [$date => ($d['abs'][$date] ?? []) + [$sid => 1]];
                if (!isset($x['sms']) || !is_array($x['sms'])) {
                    $x['sms'] = [];
                }
                array_unshift($x['sms'], [
                    'id' => uniqid('', true),
                    'name' => (string) ($s['name'] ?? ''),
                    'type' => 'عدم حضور',
                    'to' => implode('، ', array_values(array_unique(Store::phones($s)))),
                    'at' => $at,
                    'st' => Sms::QUEUED_STATUS,
                ]);
                $d['v']++;
            }
        });
    }

    // 2) Automated Weekly Summary SMS (default: Friday 18:00 Asia/Tehran)
    $weeklyPattern = config('pansgol.patterns')['خلاصه‌ی هفتگی'] ?? null;
    if ($weeklyPattern && (int) $n->dayOfWeek === $WEEKLY_DAY && $n->hour >= $WEEKLY_HOUR) {
        $weekStart = $n->copy()->startOfWeek(Carbon::SATURDAY);
        $weekKey = $weekStart->toDateString();

        Store::run(function (&$d) use ($weekStart, $n, $weekKey, $min, $parts) {
            if (($d['lastWeeklySummaryKey'] ?? '') === $weekKey) {
                return;
            }

            $x = &$d['data'];
            $students = is_array($x['students'] ?? null) ? $x['students'] : [];
            if (!isset($x['sms']) || !is_array($x['sms'])) {
                $x['sms'] = [];
            }

            // Collect all dates from Saturday of this week through today
            $weekDates = [];
            $cursor = $weekStart->copy();
            $endStr = $n->toDateString();
            while ($cursor->toDateString() <= $endStr) {
                $weekDates[] = $cursor->toDateString();
                $cursor->addDay();
            }

            foreach ($students as $s) {
                if (!is_array($s) || empty($s['sms']) || !empty($s['susp'])) {
                    continue;
                }
                $sid = $s['id'] ?? null;
                if ($sid === null) {
                    continue;
                }
                $phones = array_values(array_unique(Store::phones($s)));
                if (empty($phones)) {
                    continue;
                }

                $presentDays = 0;
                $totalMinutes = 0;
                foreach ($weekDates as $ds) {
                    $pairs = $x['ov']["{$sid}-{$ds}"] ?? [];
                    if (!is_array($pairs) || empty($pairs)) {
                        continue;
                    }
                    $presentDays++;
                    foreach ($pairs as $pair) {
                        if (!is_array($pair) || !isset($pair[0])) {
                            continue;
                        }
                        $inMin = (int) $pair[0];
                        $outMin = isset($pair[1]) && $pair[1] !== null ? (int) $pair[1] : ($ds === $endStr ? $min : $inMin);
                        if ($outMin > $inMin) {
                            $totalMinutes += ($outMin - $inMin);
                        }
                    }
                }

                $hours = (int) round($totalMinutes / 60);
                $name = (string) ($s['name'] ?? '');
                array_unshift($x['sms'], [
                    'id' => uniqid('', true),
                    'name' => $name,
                    'type' => 'خلاصه‌ی هفتگی',
                    'to' => implode('، ', $phones),
                    'at' => $min,
                    'st' => Sms::QUEUED_STATUS,
                    'args' => [$name, (string) $presentDays, (string) $hours],
                ]);
            }

            $d['lastWeeklySummaryKey'] = $weekKey;
            $x['weekly'] = $parts['full'];
            $d['v']++;
        });
    }

    // 3) Automated Monthly Tuition Reminder SMS (1st of Jalali month, 10:00 AM Asia/Tehran)
    // Safe no-op if SMS_FEE_REMINDER is not set in .env
    $feePattern = config('pansgol.patterns')['یادآوری شهریه'] ?? null;
    if ($feePattern && (int) $parts['jd'] === $FEE_REMINDER_DAY && $n->hour >= $FEE_REMINDER_HOUR) {
        $feeYm = sprintf('%04d-%02d', $parts['jy'], $parts['jm']);
        $monthParts = explode(' ', trim((string) $parts['month']));
        $monthName = $monthParts[1] ?? $parts['month'];

        Store::run(function (&$d) use ($feeYm, $monthName, $parts, $min) {
            if (($d['lastFeeReminderYm'] ?? '') === $feeYm) {
                return;
            }

            $x = &$d['data'];
            $students = is_array($x['students'] ?? null) ? $x['students'] : [];
            $pay = is_array($x['pay'] ?? null) ? $x['pay'] : [];
            if (!isset($x['sms']) || !is_array($x['sms'])) {
                $x['sms'] = [];
            }

            $sentPhones = [];
            foreach ($students as $s) {
                if (!is_array($s) || !empty($s['susp'])) {
                    continue;
                }
                $sid = $s['id'] ?? null;
                if ($sid === null) {
                    continue;
                }
                if (Jalali::isPaid($pay, (int) $sid, $parts)) {
                    continue;
                }

                $phones = array_values(array_unique(Store::phones($s)));
                $newPhones = [];
                foreach ($phones as $ph) {
                    if (!isset($sentPhones[$ph])) {
                        $sentPhones[$ph] = true;
                        $newPhones[] = $ph;
                    }
                }
                if (empty($newPhones)) {
                    continue;
                }

                array_unshift($x['sms'], [
                    'id' => uniqid('', true),
                    'name' => (string) ($s['name'] ?? ''),
                    'type' => 'یادآوری شهریه',
                    'to' => implode('، ', $newPhones),
                    'at' => $min,
                    'st' => Sms::QUEUED_STATUS,
                    'args' => [$monthName],
                ]);
            }

            $d['lastFeeReminderYm'] = $feeYm;
            $d['v']++;
        });
    }

    Sms::flush();
})->everyMinute()->name('pansgol')->withoutOverlapping();
