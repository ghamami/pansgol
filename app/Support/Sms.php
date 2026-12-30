<?php

namespace App\Support;

use Illuminate\Support\Facades\{Http, Log};

class Sms
{
    public const INFLIGHT_STATUS = 'در حال ارسال';
    public const QUEUED_STATUS = 'در صف';
    public const SENT_STATUS = 'ارسال شد';
    public const FAILED_STATUS = 'ناموفق';

    public static function inflightTimeout(): int
    {
        return max(30, (int) config('pansgol.inflight_timeout', 120));
    }

    public static function pattern(string $type, string $to, array $args): bool
    {
        $bodyId = config('pansgol.patterns')[$type] ?? null;
        if (!$bodyId || !config('pansgol.user') || !config('pansgol.key')) {
            Log::warning("sms missing config for type={$type}");
            return false;
        }

        try {
            $r = Http::asForm()->timeout(15)->post('https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber', [
                'username' => config('pansgol.user'),
                'password' => config('pansgol.key'),
                'to' => $to,
                'bodyId' => $bodyId,
                'text' => implode(';', $args),
            ]);

            $ok = $r->json('RetStatus') == 1 && strlen((string) $r->json('Value')) > 10;
            if (!$ok) {
                Log::warning('sms failed: '.$r->body());
            }
            return $ok;
        } catch (\Throwable $e) {
            Log::warning('sms exception: '.$e->getMessage());
            return false;
        }
    }

    public static function isStaleInflight(array $m, ?int $now = null): bool
    {
        if (($m['st'] ?? '') !== self::INFLIGHT_STATUS) {
            return false;
        }

        $now ??= time();
        $startedAt = (int) ($m['startedAt'] ?? 0);
        return $startedAt === 0 || ($now - $startedAt) >= self::inflightTimeout();
    }

    public static function flush(): void
    {
        $now = time();
        $queue = Store::run(function (&$d) use ($now) {
            $q = [];
            if (!isset($d['data']['sms']) || !is_array($d['data']['sms'])) {
                $d['data']['sms'] = [];
                return $q;
            }

            foreach ($d['data']['sms'] as &$m) {
                $st = $m['st'] ?? '';
                if ($st === self::QUEUED_STATUS || self::isStaleInflight($m, $now)) {
                    $m['st'] = self::INFLIGHT_STATUS;
                    $m['startedAt'] = $now;
                    $q[] = $m;
                }
            }
            unset($m);

            return $q;
        });

        foreach ($queue as $m) {
            $at = (int) ($m['at'] ?? 0);
            $time = sprintf('%02d:%02d', intdiv($at, 60), $at % 60);
            $args = isset($m['args']) && is_array($m['args']) ? $m['args'] : [(string) ($m['name'] ?? ''), $time];
            $recipients = array_values(array_unique(array_filter(array_map('trim', explode('، ', (string) ($m['to'] ?? ''))))));
            $alreadySent = isset($m['sentTo']) && is_array($m['sentTo']) ? $m['sentTo'] : [];

            $ok = !empty($recipients);
            $sentTo = $alreadySent;

            foreach ($recipients as $to) {
                if (in_array($to, $alreadySent, true)) {
                    continue;
                }
                if (self::pattern((string) ($m['type'] ?? ''), $to, $args)) {
                    $sentTo[] = $to;
                } else {
                    $ok = false;
                }
            }

            $sentTo = array_values(array_unique($sentTo));

            Store::run(function (&$d) use ($m, $ok, $sentTo) {
                foreach ($d['data']['sms'] as &$x) {
                    if (($x['id'] ?? null) === ($m['id'] ?? null)) {
                        $x['st'] = $ok ? self::SENT_STATUS : self::FAILED_STATUS;
                        $x['sentTo'] = $sentTo;
                        unset($x['startedAt']);
                        break;
                    }
                }
                unset($x);
            });
        }
    }
}
