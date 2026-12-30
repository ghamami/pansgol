<?php

use App\Support\{Jalali, Store};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Hash, Route};

$ownerDefaultSite = fn () => [
    'brandTitle' => 'پانسیون هوشمند گلستان',
    'brandSubtitle' => 'فرزندتان با آرامش درس می‌خواند و شما از ورود تا خروج او باخبرید.',
    'footerTitle' => 'سالن مطالعاتی گلستان',
    'footerPhone' => '09188696757',
    'footerHours' => 'هر روز همراه درس فرزندتان؛ جمعه‌ها ۹ تا ۱۷',
    'footerAddress' => 'گلستان',
    'noticeBanner' => '',
];

$ensureOwner = function (array &$d): void {
    if (empty($d['owner']) || !is_array($d['owner']) || empty($d['owner']['username']) || empty($d['owner']['passwordHash'])) {
        $d['owner'] = [
            'username' => 'admin',
            'passwordHash' => Hash::make('Pansgol@Admin2026'),
        ];
    }
};

$requireOwner = fn () => abort_if(!session('owner'), 401, 'ابتدا وارد پنل مدیریت کل شوید.');

$safeSite = function (array $d) use ($ownerDefaultSite): array {
    $saved = is_array($d['site'] ?? null) ? $d['site'] : [];
    $defaults = $ownerDefaultSite();
    $out = [];
    foreach ($defaults as $k => $v) {
        $val = $saved[$k] ?? $v;
        $out[$k] = is_string($val) ? $val : $v;
    }
    return $out;
};

Route::get('/admin', function () {
    $path = resource_path('admin.html');
    abort_unless(is_file($path), 404);
    return response(file_get_contents($path));
});

Route::get('/api/site', function () use ($safeSite) {
    return Store::run(fn (&$d) => $safeSite($d));
});

Route::post('/api/owner/login', function (Request $r) use ($ensureOwner) {
    $data = $r->validate([
        'username' => 'required|string|max:50',
        'password' => 'required|string|max:200',
    ]);

    $owner = Store::run(function (&$d) use ($ensureOwner) {
        $ensureOwner($d);
        return $d['owner'];
    });

    $userOk = hash_equals((string) $owner['username'], trim($data['username']));
    $passOk = Hash::check($data['password'], (string) $owner['passwordHash']);
    abort_unless($userOk && $passOk, 422, 'نام کاربری یا رمز عبور اشتباه است.');

    $r->session()->regenerate();
    session([
        'owner' => true,
        'owner_user' => (string) $owner['username'],
    ]);

    return ['ok' => true, 'username' => (string) $owner['username']];
})->middleware('throttle:5,1');

Route::post('/api/owner/logout', function (Request $r) {
    $r->session()->forget(['owner', 'owner_user']);
    $r->session()->regenerateToken();
    return ['ok' => true];
});

Route::post('/api/owner/credentials', function (Request $r) use ($requireOwner, $ensureOwner) {
    $requireOwner();
    $data = $r->validate([
        'current_password' => 'required|string|max:200',
        'username' => 'required|string|min:3|max:50',
        'password' => 'nullable|string|min:8|max:200',
    ]);

    $newUser = trim($data['username']);
    $result = Store::run(function (&$d) use ($ensureOwner, $data, $newUser) {
        $ensureOwner($d);
        if (!Hash::check($data['current_password'], (string) $d['owner']['passwordHash'])) {
            return false;
        }
        $d['owner']['username'] = $newUser;
        if (!empty($data['password'])) {
            $d['owner']['passwordHash'] = Hash::make($data['password']);
        }
        return true;
    });

    abort_unless($result, 422, 'رمز عبور فعلی نادرست است.');
    session(['owner_user' => $newUser]);
    return ['ok' => true, 'username' => $newUser];
});

Route::get('/api/owner/overview', function () use ($requireOwner, $safeSite, $ensureOwner) {
    $requireOwner();
    $now = now('Asia/Tehran');
    $nowParts = Jalali::nowParts($now);
    $todayIso = $nowParts['date'];
    $nowMin = $now->hour * 60 + $now->minute;
    $isFriday = $now->isFriday();

    return Store::run(function (&$d) use ($nowParts, $todayIso, $nowMin, $isFriday, $safeSite, $ensureOwner) {
        $ensureOwner($d);
        $x = $d['data'] ?? [];
        $studentsRaw = is_array($x['students'] ?? null) ? $x['students'] : [];
        $ov = is_array($x['ov'] ?? null) ? $x['ov'] : [];
        $pay = is_array($x['pay'] ?? null) ? $x['pay'] : [];
        $leave = is_array($x['leave'] ?? null) ? $x['leave'] : [];
        $sms = is_array($x['sms'] ?? null) ? $x['sms'] : [];
        $shiftLog = is_array($x['shiftLog'] ?? null) ? $x['shiftLog'] : [];

        $parseMin = function (string $t): ?int {
            if (!preg_match('/^(\d{2}):(\d{2})$/', trim($t), $m)) {
                return null;
            }
            $h = (int) $m[1];
            $mi = (int) $m[2];
            if ($h > 23 || $mi > 59) {
                return null;
            }
            return $h * 60 + $mi;
        };

        $studentRows = [];
        $presentToday = 0;
        $lateToday = 0;
        $absentToday = 0;
        $paidCount = 0;
        $unpaidCount = 0;
        $lockedCount = 0;
        $pendingReceipts = 0;
        $expectedFee = 0;
        $collectedFee = 0;

        // Collect all attendance entries indexed by student ID
        $ovByStudent = [];
        foreach ($ov as $key => $sessions) {
            $pos = strpos((string) $key, '-');
            if ($pos === false || !is_array($sessions)) {
                continue;
            }
            $sid = (int) substr((string) $key, 0, $pos);
            $dateStr = substr((string) $key, $pos + 1);
            $ovByStudent[$sid][$dateStr] = $sessions;
        }

        foreach ($studentsRaw as $s) {
            if (!is_array($s) || !isset($s['id'])) {
                continue;
            }
            $sid = (int) $s['id'];
            $fee = max(0, (int) ($s['fee'] ?? 0));
            $payDay = Jalali::payDay($s);
            $isPaid = Jalali::isPaid($pay, $sid, $nowParts);
            $isLocked = Jalali::isLocked($s, $pay, $nowParts);

            $primaryKey = $sid.':'.$nowParts['month'];
            $altKey = $sid.':'.$nowParts['monthAlt'];
            $receipt = is_array($pay[$primaryKey] ?? null)
                ? $pay[$primaryKey]
                : (is_array($pay[$altKey] ?? null) ? $pay[$altKey] : null);

            if ($receipt && empty($receipt['ok']) && !empty($receipt['img'])) {
                $pendingReceipts++;
            }

            $expectedFee += $fee;
            if ($isPaid) {
                $paidCount++;
                $collectedFee += $fee;
            } else {
                $unpaidCount++;
            }
            if ($isLocked) {
                $lockedCount++;
            }

            $studentOv = $ovByStudent[$sid] ?? [];
            $attendanceDays = 0;
            $totalMinutes = 0;
            $lateCount = 0;
            $dueMin = $parseMin((string) ($s['due'] ?? '08:15'));
            $absMin = $parseMin((string) ($s['absAt'] ?? '10:30'));

            foreach ($studentOv as $dateStr => $sessions) {
                if (empty($sessions)) {
                    continue;
                }
                $attendanceDays++;
                $firstIn = null;
                foreach ($sessions as $pair) {
                    if (!is_array($pair) || !isset($pair[0])) {
                        continue;
                    }
                    $a = (int) $pair[0];
                    $b = $pair[1] ?? ($dateStr === $todayIso ? $nowMin : $a);
                    $bInt = (int) $b;
                    if ($bInt > $a) {
                        $totalMinutes += ($bInt - $a);
                    }
                    if ($firstIn === null || $a < $firstIn) {
                        $firstIn = $a;
                    }
                }
                if ($dueMin !== null && $firstIn !== null && $firstIn > $dueMin) {
                    $lateCount++;
                }
            }

            $todaySessions = $studentOv[$todayIso] ?? [];
            $lastToday = !empty($todaySessions) ? end($todaySessions) : null;
            $presentNow = is_array($lastToday) && array_key_exists(1, $lastToday) && $lastToday[1] === null;
            if ($presentNow) {
                $presentToday++;
            }

            $isSusp = !empty($s['susp']);
            $onLeaveToday = !empty($leave["{$sid}:{$todayIso}"]);
            if (!$isFriday && !$isSusp && !$onLeaveToday && empty($todaySessions) && $absMin !== null && $nowMin >= $absMin) {
                $absentToday++;
            }

            $firstInToday = null;
            if (!empty($todaySessions) && is_array($todaySessions[0]) && isset($todaySessions[0][0])) {
                $firstInToday = (int) $todaySessions[0][0];
            }
            if (!$isFriday && !$isSusp && $dueMin !== null && $firstInToday !== null && $firstInToday > $dueMin) {
                $lateToday++;
            }

            // Count SMS-logged absences mentioning student name
            $absentCount = 0;
            $sName = (string) ($s['name'] ?? '');
            foreach ($sms as $m) {
                if (is_array($m) && ($m['type'] ?? '') === 'عدم حضور' && ($m['name'] ?? '') === $sName) {
                    $absentCount++;
                }
            }

            $studentRows[] = [
                'id' => $sid,
                'name' => $sName,
                'room' => (string) ($s['room'] ?? 'A'),
                'phone' => (string) ($s['phone'] ?? ''),
                'more' => is_array($s['more'] ?? null) ? array_values($s['more']) : [],
                'payDay' => $payDay,
                'fee' => $fee,
                'paid' => $isPaid,
                'locked' => $isLocked,
                'susp' => $isSusp,
                'presentNow' => $presentNow,
                'onLeaveToday' => $onLeaveToday,
                'attendanceDays' => $attendanceDays,
                'totalHours' => round($totalMinutes / 60, 1),
                'lateCount' => $lateCount,
                'absentCount' => $absentCount,
                'receipt' => $receipt ? [
                    'img' => $receipt['img'] ?? null,
                    'ok' => !empty($receipt['ok']),
                    'at' => (string) ($receipt['at'] ?? ''),
                ] : null,
            ];
        }

        $smsStats = ['sent' => 0, 'failed' => 0, 'queued' => 0, 'inflight' => 0];
        foreach ($sms as $m) {
            if (!is_array($m)) {
                continue;
            }
            $st = (string) ($m['st'] ?? '');
            if ($st === 'ارسال شد') {
                $smsStats['sent']++;
            } elseif ($st === 'ناموفق') {
                $smsStats['failed']++;
            } elseif ($st === 'در حال ارسال') {
                $smsStats['inflight']++;
            } elseif ($st === 'در صف') {
                $smsStats['queued']++;
            }
        }

        $supervisors = [
            ['id' => 0, 'name' => 'رضا قره‌تپه', 'phone' => '09397791191', 'minutes' => 0, 'shifts' => 0, 'active' => ($x['duty'] ?? null) === 0],
            ['id' => 1, 'name' => 'باربد عربی', 'phone' => '09923367500', 'minutes' => 0, 'shifts' => 0, 'active' => ($x['duty'] ?? null) === 1],
            ['id' => 2, 'name' => 'آقای بشیری', 'phone' => '', 'minutes' => 0, 'shifts' => 0, 'active' => ($x['duty'] ?? null) === 2],
        ];
        foreach ($shiftLog as $sh) {
            if (!is_array($sh)) {
                continue;
            }
            $who = (int) ($sh['who'] ?? -1);
            if (!isset($supervisors[$who])) {
                continue;
            }
            $a = (int) ($sh['a'] ?? 0);
            $b = $sh['b'] === null ? $nowMin : (int) $sh['b'];
            if ($b > $a) {
                $supervisors[$who]['minutes'] += ($b - $a);
            }
            $supervisors[$who]['shifts']++;
        }
        foreach ($supervisors as &$supRow) {
            $supRow['hours'] = round($supRow['minutes'] / 60, 1);
        }
        unset($supRow);

        return [
            'ownerUsername' => (string) ($d['owner']['username'] ?? 'admin'),
            'serverMonth' => $nowParts['month'],
            'serverDay' => $nowParts['jd'],
            'serverFull' => $nowParts['full'],
            'serverTime' => $nowParts['timeFa'],
            'kpis' => [
                'totalStudents' => count($studentRows),
                'presentToday' => $presentToday,
                'lateToday' => $lateToday,
                'absentToday' => $absentToday,
                'paidCount' => $paidCount,
                'unpaidCount' => $unpaidCount,
                'lockedCount' => $lockedCount,
                'pendingReceipts' => $pendingReceipts,
                'expectedFee' => $expectedFee,
                'collectedFee' => $collectedFee,
                'remainingFee' => max(0, $expectedFee - $collectedFee),
                'sms' => $smsStats,
            ],
            'students' => $studentRows,
            'supervisors' => $supervisors,
            'site' => $safeSite($d),
        ];
    });
});

Route::post('/api/owner/student/{id}/fee', function (Request $r, int $id) use ($requireOwner) {
    $requireOwner();
    $data = $r->validate([
        'fee' => 'required|integer|min:0|max:500000000',
    ]);

    $found = Store::run(function (&$d) use ($id, $data) {
        if (!is_array($d['data']['students'] ?? null)) {
            return false;
        }
        foreach ($d['data']['students'] as &$s) {
            if (is_array($s) && (int) ($s['id'] ?? -1) === $id) {
                $s['fee'] = (int) $data['fee'];
                $d['v'] = ((int) ($d['v'] ?? 0)) + 1;
                return true;
            }
        }
        unset($s);
        return false;
    });

    abort_unless($found, 404, 'دانش‌آموز پیدا نشد.');
    return ['ok' => true, 'id' => $id, 'fee' => (int) $data['fee']];
});

Route::post('/api/owner/student/{id}/payment', function (Request $r, int $id) use ($requireOwner) {
    $requireOwner();
    $data = $r->validate([
        'action' => 'required|string|in:approve,reject,mark_paid,mark_unpaid',
        'month' => 'nullable|string|max:30',
    ]);

    $nowParts = Jalali::nowParts();
    $month = !empty($data['month']) ? trim($data['month']) : $nowParts['month'];
    abort_unless(Jalali::isValidMonthLabel($month), 422, 'ماه انتخاب‌شده معتبر نیست.');

    $result = Store::run(function (&$d) use ($id, $data, $month, $nowParts) {
        $exists = false;
        foreach ($d['data']['students'] ?? [] as $s) {
            if (is_array($s) && (int) ($s['id'] ?? -1) === $id) {
                $exists = true;
                break;
            }
        }
        if (!$exists) {
            return false;
        }

        if (!isset($d['data']['pay']) || !is_array($d['data']['pay'])) {
            $d['data']['pay'] = [];
        }

        $primaryKey = $id.':'.$month;
        $altKey = ($month === $nowParts['month']) ? ($id.':'.$nowParts['monthAlt']) : null;
        $existing = is_array($d['data']['pay'][$primaryKey] ?? null)
            ? $d['data']['pay'][$primaryKey]
            : ($altKey && is_array($d['data']['pay'][$altKey] ?? null) ? $d['data']['pay'][$altKey] : []);

        $action = $data['action'];
        if ($action === 'approve' || $action === 'mark_paid') {
            $entry = [
                'ok' => true,
                'at' => "{$nowParts['at']}، مدیریت کل",
            ];
            if (!empty($existing['img'])) {
                $entry['img'] = $existing['img'];
            }
            $d['data']['pay'][$primaryKey] = $entry;
            if ($altKey && isset($d['data']['pay'][$altKey])) {
                $d['data']['pay'][$altKey] = $entry;
            }
        } elseif ($action === 'reject') {
            unset($d['data']['pay'][$primaryKey]);
            if ($altKey) {
                unset($d['data']['pay'][$altKey]);
            }
        } else {
            // mark_unpaid
            if (!empty($existing['img'])) {
                $d['data']['pay'][$primaryKey] = [
                    'img' => $existing['img'],
                    'ok' => false,
                    'at' => (string) ($existing['at'] ?? $nowParts['at']),
                ];
            } else {
                unset($d['data']['pay'][$primaryKey]);
            }
            if ($altKey) {
                unset($d['data']['pay'][$altKey]);
            }
        }

        $d['v'] = ((int) ($d['v'] ?? 0)) + 1;
        return true;
    });

    abort_unless($result, 404, 'دانش‌آموز پیدا نشد.');
    return ['ok' => true, 'id' => $id, 'action' => $data['action'], 'month' => $month];
});

Route::post('/api/owner/site', function (Request $r) use ($requireOwner, $ownerDefaultSite) {
    $requireOwner();
    $validated = $r->validate([
        'brandTitle' => 'required|string|max:80',
        'brandSubtitle' => 'required|string|max:240',
        'footerTitle' => 'required|string|max:80',
        'footerPhone' => 'required|string|max:30',
        'footerHours' => 'required|string|max:120',
        'footerAddress' => 'required|string|max:240',
        'noticeBanner' => 'nullable|string|max:240',
    ]);

    $defaults = $ownerDefaultSite();
    $clean = [];
    foreach ($defaults as $k => $v) {
        $clean[$k] = trim((string) ($validated[$k] ?? ''));
    }

    Store::run(function (&$d) use ($clean) {
        $d['site'] = $clean;
        $d['v'] = ((int) ($d['v'] ?? 0)) + 1;
    });

    return ['ok' => true, 'site' => $clean];
});
$attendanceReportHandler = function (Request $r) {
    $guard = session('guard');
    $isStaff = (bool) session('owner') || (is_int($guard) && $guard >= 0 && $guard <= 2);
    abort_unless($isStaff, 401, 'دسترسی به گزارش تردد فقط برای مدیریت و مراقب مجاز است.');

    $range = (string) $r->query('range', 'day');
    if (!in_array($range, ['day', 'week', 'month'], true)) {
        $range = 'day';
    }

    $studentFilter = $r->query('studentId', '');
    $hasStudentFilter = $studentFilter !== '' && $studentFilter !== null;
    $studentIdFilter = $hasStudentFilter ? (int) $studentFilter : null;

    $roomFilter = strtoupper(trim((string) $r->query('room', '')));
    if (!in_array($roomFilter, ['A', 'B', 'C', 'D'], true)) {
        $roomFilter = '';
    }

    $now = now('Asia/Tehran');
    $todayIso = $now->toDateString();
    $nowMin = $now->hour * 60 + $now->minute;

    $dateParam = trim((string) $r->query('date', $todayIso));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam)) {
        try {
            $endDate = \Carbon\Carbon::createFromFormat('Y-m-d', $dateParam, 'Asia/Tehran')->startOfDay();
        } catch (\Throwable $e) {
            $endDate = $now->copy()->startOfDay();
        }
    } else {
        $endDate = $now->copy()->startOfDay();
    }

    $windowDays = $range === 'day' ? 1 : ($range === 'week' ? 7 : 30);
    $startDate = $endDate->copy()->subDays($windowDays - 1);

    $dates = [];
    for ($i = 0; $i < $windowDays; $i++) {
        $dObj = $endDate->copy()->subDays($i);
        $parts = Jalali::nowParts($dObj);
        $dates[] = [
            'iso' => $dObj->toDateString(),
            'jalali' => $parts['full'],
            'jalaliFull' => "{$parts['full']}، {$parts['month']}",
            'isFriday' => $dObj->isFriday(),
        ];
    }

    $fmtTime = fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    $fmtDur = function (int $m): string {
        if ($m <= 0) {
            return '-';
        }
        $h = intdiv($m, 60);
        $mi = $m % 60;
        if ($h > 0 && $mi > 0) {
            return Jalali::faDigits($h).' ساعت و '.Jalali::faDigits($mi).' دقیقه';
        }
        if ($h > 0) {
            return Jalali::faDigits($h).' ساعت';
        }
        return Jalali::faDigits($mi).' دقیقه';
    };
    $parseMin = function (string $t): ?int {
        if (!preg_match('/^(\d{2}):(\d{2})$/', trim($t), $m)) {
            return null;
        }
        $h = (int) $m[1];
        $mi = (int) $m[2];
        if ($h > 23 || $mi > 59) {
            return null;
        }
        return $h * 60 + $mi;
    };

    $startParts = Jalali::nowParts($startDate);
    $endParts = Jalali::nowParts($endDate);
    $rangeLabel = $windowDays === 1
        ? "{$endParts['full']} ({$endParts['month']})"
        : "از {$startParts['full']} تا {$endParts['full']} ({$endParts['month']})";

    return Store::run(function (&$d) use (
        $range, $rangeLabel, $dates, $todayIso, $nowMin,
        $hasStudentFilter, $studentIdFilter, $roomFilter,
        $fmtTime, $fmtDur, $parseMin
    ) {
        $x = $d['data'] ?? [];
        $studentsRaw = is_array($x['students'] ?? null) ? $x['students'] : [];
        $ov = is_array($x['ov'] ?? null) ? $x['ov'] : [];
        $leave = is_array($x['leave'] ?? null) ? $x['leave'] : [];
        $absLog = is_array($d['abs'] ?? null) ? $d['abs'] : [];

        $rows = [];
        $presentCount = 0;
        $lateCount = 0;
        $leaveCount = 0;
        $absentCount = 0;
        $inHallCount = 0;
        $totalMinutes = 0;

        foreach ($dates as $dt) {
            $iso = $dt['iso'];
            $isFuture = $iso > $todayIso;

            foreach ($studentsRaw as $s) {
                if (!is_array($s) || !isset($s['id'])) {
                    continue;
                }
                $sid = (int) $s['id'];
                $room = strtoupper((string) ($s['room'] ?? 'A'));

                if ($hasStudentFilter && $sid !== $studentIdFilter) {
                    continue;
                }
                if ($roomFilter !== '' && $room !== $roomFilter) {
                    continue;
                }
                if ($isFuture) {
                    continue;
                }

                $sessions = is_array($ov["{$sid}-{$iso}"] ?? null) ? $ov["{$sid}-{$iso}"] : [];
                $onLeave = !empty($leave["{$sid}:{$iso}"]);
                $dueMin = $parseMin((string) ($s['due'] ?? '08:15'));
                $absMin = $parseMin((string) ($s['absAt'] ?? '10:30'));
                $absLogged = !empty($absLog[$iso][$sid]);

                $inStr = '-';
                $outStr = '-';
                $durMin = 0;
                $status = 'غایب';

                if (!empty($sessions)) {
                    $firstIn = null;
                    $lastOut = null;
                    $openNow = false;

                    foreach ($sessions as $pair) {
                        if (!is_array($pair) || !isset($pair[0])) {
                            continue;
                        }
                        $a = (int) $pair[0];
                        $bRaw = $pair[1] ?? null;
                        if ($firstIn === null || $a < $firstIn) {
                            $firstIn = $a;
                        }
                        if ($bRaw === null) {
                            $openNow = true;
                            if ($iso === $todayIso && $nowMin > $a) {
                                $durMin += ($nowMin - $a);
                            }
                        } else {
                            $b = (int) $bRaw;
                            $lastOut = $b;
                            if ($b > $a) {
                                $durMin += ($b - $a);
                            }
                        }
                    }

                    if ($firstIn !== null) {
                        $inStr = $fmtTime($firstIn);
                    }
                    $outStr = $openNow ? 'در سالن' : ($lastOut !== null ? $fmtTime($lastOut) : '-');

                    $isLate = ($dueMin !== null && $firstIn !== null && $firstIn > $dueMin);
                    if ($openNow && $iso === $todayIso) {
                        $status = $isLate ? 'تأخیر' : 'در سالن';
                        $inHallCount++;
                        if ($isLate) {
                            $lateCount++;
                        } else {
                            $presentCount++;
                        }
                    } elseif ($isLate) {
                        $status = 'تأخیر';
                        $lateCount++;
                    } else {
                        $status = 'حاضر';
                        $presentCount++;
                    }
                    $totalMinutes += $durMin;
                } elseif ($onLeave) {
                    $status = 'مرخصی';
                    $leaveCount++;
                } elseif ($dt['isFriday']) {
                    continue;
                } elseif (!$absLogged && $iso === $todayIso && $absMin !== null && $nowMin < $absMin) {
                    continue;
                } else {
                    $status = 'غایب';
                    $absentCount++;
                }

                $rows[] = [
                    'date' => $iso,
                    'jalaliDate' => $dt['jalali'],
                    'studentId' => $sid,
                    'name' => (string) ($s['name'] ?? ''),
                    'room' => $room,
                    'in' => $inStr,
                    'out' => $outStr,
                    'durationMin' => $durMin,
                    'durationLabel' => $fmtDur($durMin),
                    'status' => $status,
                ];
            }
        }

        return [
            'range' => $range,
            'rangeLabel' => $rangeLabel,
            'endDate' => !empty($dates) ? $dates[0]['iso'] : $todayIso,
            'summary' => [
                'totalRows' => count($rows),
                'presentCount' => $presentCount,
                'inHallCount' => $inHallCount,
                'lateCount' => $lateCount,
                'leaveCount' => $leaveCount,
                'absentCount' => $absentCount,
                'totalHours' => round($totalMinutes / 60, 1),
            ],
            'rows' => $rows,
        ];
    });
};

Route::get('/api/owner/attendance-report', $attendanceReportHandler);
Route::get('/api/attendance-report', $attendanceReportHandler);
