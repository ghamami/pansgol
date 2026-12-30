<?php

use App\Support\{Jalali, Sms, Store};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Hash, Route, Storage};

$mine = fn (array $students) => array_values(array_filter(
    $students,
    fn ($s) => is_array($s) && in_array(session('phone'), Store::phones($s), true)
));

$admin = fn () => abort_if(session('guard') === null, 403);

Route::get('/', fn () => response(file_get_contents(resource_path('app.html'))));

Route::post('/api/otp', function (Request $r) {
    $p = $r->validate(['phone' => ['required', 'regex:/^09\d{9}$/']])['phone'];
    $known = Store::run(function (&$d) use ($p) {
        foreach ($d['data']['students'] ?? [] as $s) {
            if (is_array($s) && in_array($p, Store::phones($s), true)) {
                return true;
            }
        }
        return false;
    });

    abort_unless($known, 422, 'این شماره در سالن ثبت نشده است.');
    $code = (string) random_int(10000, 99999);
    Cache::put("otp:$p", Hash::make($code), 300);
    abort_unless(Sms::pattern('کد', $p, [$code]), 500, 'ارسال پیامک ناموفق بود.');
})->middleware('throttle:3,10');

Route::post('/api/verify', function (Request $r) {
    $p = (string) $r->phone;
    $h = Cache::get("otp:$p");
    abort_unless($h && Hash::check((string) $r->code, $h), 422, 'کد درست نیست.');
    Cache::forget("otp:$p");
    $r->session()->regenerate();
    session()->forget('guard');
    session(['phone' => $p]);
})->middleware('throttle:5,10');

Route::post('/api/admin', function (Request $r) {
    $idx = (int) $r->me;
    $i = in_array($idx, [0, 1, 2], true) ? $idx : 0;
    $hash = Store::run(function (&$d) use ($i) {
        if (!isset($d['pws'][$i])) {
            $d['pws'][$i] = Hash::make('12345678');
        }
        return $d['pws'][$i];
    });
    abort_unless(Hash::check((string) $r->password, $hash), 422, 'رمز عبور درست نیست.');
    $r->session()->regenerate();
    session()->forget('phone');
    session(['guard' => $i]);
})->middleware('throttle:5,1');

Route::post('/api/logout', function (Request $r) {
    $r->session()->invalidate();
    $r->session()->regenerateToken();
});

Route::post('/api/password', function (Request $r) use ($admin) {
    $admin();
    $r->validate(['password' => 'required|string|min:8']);
    Store::run(function (&$d) use ($r) {
        $d['pws'][session('guard')] = Hash::make($r->password);
    });
});

Route::get('/api/state', function () use ($mine) {
    abort_if(session('guard') === null && !session('phone'), 401);

    $nowParts = Jalali::nowParts();
    $out = Store::run(fn (&$d) => ['v' => $d['v'], 'data' => $d['data']]);

    if (session('guard') !== null) {
        return $out + [
            'me' => session('guard'),
            'serverMonth' => $nowParts['month'],
            'serverDay' => $nowParts['jd'],
            'serverDate' => $nowParts['date'],
            'inflightTimeout' => Sms::inflightTimeout(),
        ];
    }

    $x = $out['data'];
    $payAll = $x['pay'] ?? [];
    $rawStudents = $mine($x['students'] ?? []);

    $students = [];
    $allIds = [];
    $unlockedIds = [];

    foreach ($rawStudents as $s) {
        $id = (int) $s['id'];
        $allIds[] = $id;
        $locked = Jalali::isLocked($s, $payAll, $nowParts);
        $payDay = Jalali::payDay($s);

        if ($locked) {
            // Strip non-essential data for locked students; keep only what is needed to render the lock & payment modal.
            $students[] = [
                'id' => $id,
                'name' => $s['name'] ?? '',
                'room' => $s['room'] ?? 'A',
                'payDay' => $payDay,
                'fee' => (int) ($s['fee'] ?? 0),
                'locked' => true,
            ];
        } else {
            $unlockedIds[] = $id;
            $students[] = $s + [
                'payDay' => $payDay,
                'fee' => (int) ($s['fee'] ?? 0),
                'locked' => false,
            ];
        }
    }

    $byIds = fn ($arr, array $ids) => (object) array_filter(
        is_array($arr) ? $arr : [],
        fn ($k) => in_array((int) $k, $ids, true),
        ARRAY_FILTER_USE_KEY
    );

    $from = now('Asia/Tehran')->subDays((int) ($x['set']['limit'] ?? 365))->toDateString();
    $ovUnlocked = array_filter(
        (array) $byIds($x['ov'] ?? [], $unlockedIds),
        function ($k) use ($from) {
            $datePart = strstr((string) $k, '-');
            return $datePart !== false && substr($datePart, 1) >= $from;
        },
        ARRAY_FILTER_USE_KEY
    );

    $news = !empty($unlockedIds)
        ? array_values(array_filter(
            $x['news'] ?? [],
            fn ($n) => empty($n['to']) || array_intersect(array_map('intval', $n['to']), $unlockedIds)
        ))
        : [];

    return [
        'v' => $out['v'],
        'serverMonth' => $nowParts['month'],
        'serverDay' => $nowParts['jd'],
        'serverDate' => $nowParts['date'],
        'data' => [
            'students' => $students,
            'ov' => (object) $ovUnlocked,
            'temp' => $byIds($x['temp'] ?? [], $unlockedIds),
            'leave' => $byIds($x['leave'] ?? [], $unlockedIds),
            'pay' => $byIds($payAll, $allIds),
            'news' => $news,
            'set' => $x['set'] ?? ['range' => 7, 'limit' => 365],
            'duty' => !empty($unlockedIds) ? ($x['duty'] ?? null) : null,
        ],
    ];
});

Route::put('/api/state', function (Request $r) use ($admin) {
    $admin();
    $new = json_decode($r->getContent(), true);
    abort_unless(
        is_array($new)
        && isset($new['v'], $new['data']['students'], $new['data']['sms'])
        && is_int($new['v'])
        && is_array($new['data']['students'])
        && is_array($new['data']['sms']),
        422
    );

    $out = Store::run(function (&$d) use ($new) {
        if ($new['v'] !== $d['v']) {
            return null;
        }

        $old = array_column($d['data']['sms'] ?? [], null, 'id');
        $now = time();
        $sms = [];
        $recentKeys = [];
        foreach ($d['data']['sms'] ?? [] as $om) {
            if (!is_array($om)) {
                continue;
            }
            $ost = $om['st'] ?? '';
            $isRecent = $ost === Sms::QUEUED_STATUS
                || $ost === Sms::INFLIGHT_STATUS
                || (isset($om['createdAt']) && ($now - (int) $om['createdAt']) < 180);
            if ($isRecent) {
                $rk = ($om['name'] ?? '') . '|' . ($om['type'] ?? '') . '|' . ($om['to'] ?? '') . '|' . ($om['at'] ?? '');
                $recentKeys[$rk] = true;
            }
        }

        foreach ($new['data']['sms'] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $prev = isset($m['id']) ? ($old[$m['id']] ?? null) : null;
            if (!$prev) {
                $dk = ($m['name'] ?? '') . '|' . ($m['type'] ?? '') . '|' . ($m['to'] ?? '') . '|' . ($m['at'] ?? '');
                if (isset($recentKeys[$dk])) {
                    continue;
                }
                $recentKeys[$dk] = true;
                $m['id'] ??= uniqid('', true);
                $m['st'] = Sms::QUEUED_STATUS;
                $m['createdAt'] = $now;
                unset($m['startedAt']);
            } else {
                $wantsRetry = ($m['st'] ?? '') === Sms::QUEUED_STATUS;
                $canRetry = ($prev['st'] ?? '') === Sms::FAILED_STATUS || Sms::isStaleInflight($prev, $now);
                if ($wantsRetry && $canRetry) {
                    $m['st'] = Sms::QUEUED_STATUS;
                    $m['sentTo'] = $prev['sentTo'] ?? [];
                    unset($m['startedAt']);
                } else {
                    $m['st'] = $prev['st'];
                    if (isset($prev['startedAt'])) {
                        $m['startedAt'] = $prev['startedAt'];
                    }
                    if (isset($prev['sentTo'])) {
                        $m['sentTo'] = $prev['sentTo'];
                    }
                    if (isset($prev['createdAt'])) {
                        $m['createdAt'] = $prev['createdAt'];
                    }
                }
            }
            $sms[] = $m;
        }

        $new['data']['sms'] = array_slice($sms, 0, 500);
        $d['data'] = $new['data'];
        $d['v']++;

        return ['v' => $d['v'], 'sms' => $d['data']['sms']];
    });

    abort_unless($out, 409);
    dispatch(fn () => Sms::flush())->afterResponse();

    return $out;
});

Route::post('/api/receipt', function (Request $r) use ($mine) {
    abort_if(!session('phone'), 401);

    $validated = $r->validate([
        'image' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
        'month' => 'required|string|max:30',
        'student' => 'required|integer',
    ]);

    $month = trim($validated['month']);
    abort_unless(Jalali::isValidMonthLabel($month), 422, 'ماه انتخاب‌شده معتبر نیست.');

    $studentId = (int) $validated['student'];
    $serverAt = Jalali::nowParts()['at'];

    Store::run(function (&$d) use ($r, $mine, $month, $studentId, $serverAt) {
        $ownedIds = array_column($mine($d['data']['students'] ?? []), 'id');
        abort_unless(in_array($studentId, array_map('intval', $ownedIds), true), 403);

        $key = $studentId.':'.$month;
        abort_if($d['data']['pay'][$key]['ok'] ?? false, 422, 'این ماه تأیید شده است.');

        $name = basename($r->file('image')->store('receipts', 'local'));
        $d['data']['pay'][$key] = [
            'img' => "api/receipt/$name",
            'ok' => false,
            'at' => $serverAt,
        ];
        $d['v']++;
    });
});

Route::get('/api/receipt/{name}', function (string $name) use ($mine) {
    // Reject unauthenticated requests before acquiring the exclusive JSON store lock.
    abort_if(session('guard') === null && !session('phone') && !session('owner'), 401);

    $safeName = basename($name);

    if (session('guard') === null && !session('owner')) {
        $ok = Store::run(function (&$d) use ($safeName, $mine) {
            foreach ($mine($d['data']['students'] ?? []) as $s) {
                $sid = (int) $s['id'];
                foreach ($d['data']['pay'] ?? [] as $k => $p) {
                    if ((int) $k === $sid && ($p['img'] ?? '') === "api/receipt/{$safeName}") {
                        return true;
                    }
                }
            }
            return false;
        });
        abort_unless($ok, 403);
    }

    $path = Storage::disk('local')->path('receipts/'.$safeName);
    abort_unless(is_file($path), 404);

    return response()->file($path);
});

require __DIR__.'/owner.php';
