<?php

use App\Support\{Sms, Store};
use Illuminate\Support\Facades\{Log, Schedule};

Schedule::call(function () {
    $n = now('Asia/Tehran');
    $date = $n->toDateString();
    $min = $n->hour * 60 + $n->minute;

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
                    'to' => implode('، ', Store::phones($s)),
                    'at' => $at,
                    'st' => Sms::QUEUED_STATUS,
                ]);
                $d['v']++;
            }
        });
    }

    Sms::flush();
})->everyMinute()->name('pansgol')->withoutOverlapping();
