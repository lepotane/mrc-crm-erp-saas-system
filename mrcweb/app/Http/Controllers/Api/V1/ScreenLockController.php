<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Kullanıcı bazlı ekran kilidi — firma ayarı DEĞİLDİR.
 *
 * PIN yalnızca hash tutulur (User::$casts 'hashed'); hiçbir cevapta düz metin
 * veya hash döndürülmez, loglanmaz. Kilit açma hatası bilinçli olarak 422'dir:
 * SPA istemcisi 401 alırsa token'ı silip /login'e yönlendirir (api/client.js),
 * oysa kilitli oturum hâlâ geçerlidir.
 *
 * Kaba kuvvet: kullanıcı başına sayaç, 5 yanlış denemede 10 dakika blokaj.
 * Hesap şifresi her zaman alternatiftir (use_password ayrı kolon tutmaz).
 */
class ScreenLockController extends Controller
{
    /** Varsayılan PIN: kullanıcı özel PIN seçmeden kilidi açtığında atanır. */
    private const DEFAULT_PIN = '123456';

    private const MAX_ATTEMPTS = 5;

    /**
     * Kilidin güncel durumu — sır ASLA dönmez.
     *
     * @response array{enabled: bool, timeout_minutes: int, has_pin: bool, blocked_until: string|null}
     */
    public function show(Request $request)
    {
        $user = $request->user();

        // Migration sonrası kaydolmuş kullanıcıların PIN'i yoksa standart PIN'i
        // ilk durum sorgusunda ata; aksi halde kilit açılamaz hale gelir.
        if ($user->lock_enabled && $user->lock_pin === null) {
            $user->forceFill([
                'lock_pin' => (string) config('integrations.screen_lock.default_pin', self::DEFAULT_PIN),
            ])->save();
            $user->refresh();
        }

        return response()->json([
            'enabled' => (bool) $user->lock_enabled,
            'timeout_minutes' => (int) $user->lock_timeout_minutes,
            'has_pin' => $user->lock_pin !== null,
            'blocked_until' => $user->lock_blocked_until?->toIso8601String(),
        ]);
    }

    /**
     * Kullanıcının kendi kilit tercihlerini güncelle.
     *
     * PIN verilmezse ve hiç PIN yoksa varsayılan PIN hash'lenir. PIN verilirse
     * 'hashed' cast ile saklanır; 'current_password' gönderilirse doğrulanır
     * (PIN değiştirme onayı). use_password kabul edilir ama ayrı saklanmaz:
     * hesap şifresi zaten her zaman geçerlidir.
     *
     * @response array{enabled: bool, timeout_minutes: int, has_pin: bool, blocked_until: string|null, message: string}
     */
    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'timeout_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:240'],
            'pin' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4,8}$/'],
            'current_password' => ['sometimes', 'nullable', 'string'],
            'use_password' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        if (! empty($data['pin']) && ! empty($data['current_password'])
            && ! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => [__('Şifre hatalı.')],
            ]);
        }

        $fill = [
            'lock_failed_attempts' => 0,
            'lock_blocked_until' => null,
        ];

        if (array_key_exists('enabled', $data)) {
            $fill['lock_enabled'] = (bool) $data['enabled'];
        }
        if (array_key_exists('timeout_minutes', $data)) {
            $fill['lock_timeout_minutes'] = $data['timeout_minutes'] ?? 15;
        }
        if (! empty($data['pin'])) {
            // Model cast'i hash'ler: düz PIN ne DB'ye ne cevaba yazılır.
            $fill['lock_pin'] = $data['pin'];
        } elseif (! empty($fill['lock_enabled']) && $user->lock_pin === null) {
            $fill['lock_pin'] = self::DEFAULT_PIN;
        }

        $user->forceFill($fill)->save();

        return response()->json([
            'enabled' => (bool) $user->lock_enabled,
            'timeout_minutes' => (int) $user->lock_timeout_minutes,
            'has_pin' => $user->lock_pin !== null,
            'blocked_until' => null,
            'message' => __('Ekran kilidi ayarları güncellendi.'),
        ]);
    }

    /**
     * PIN veya hesap şifresiyle kilidi aç.
     *
     * Başarısızlık her iki kimlik bilgisi için de AYNI genel mesajla 422 döner;
     * hangisinin yanlış olduğu sızdırılmaz. 5. yanlış deneme 10 dakika bloklar.
     *
     * @response array{ok: bool}
     */
    public function unlock(Request $request)
    {
        $data = $request->validate([
            'pin' => ['sometimes', 'nullable', 'string', 'max:255'],
            'password' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $blockedUntil = $user->lock_blocked_until;

        if ($blockedUntil !== null) {
            if ($blockedUntil->isFuture()) {
                return response()->json([
                    'message' => __('Çok fazla yanlış deneme. Lütfen bekleyip tekrar deneyin.'),
                    'errors' => ['credential' => [__('Kilit geçici olarak devre dışı.')]],
                    'blocked_until' => $blockedUntil->toIso8601String(),
                ], 422);
            }

            // Süre dolduysa sayaç sıfırlanır; kullanıcı tekrar deneyebilir.
            $user->forceFill([
                'lock_failed_attempts' => 0,
                'lock_blocked_until' => null,
            ])->save();
            $blockedUntil = null;
        }

        $pin = (string) ($data['pin'] ?? '');
        $password = (string) ($data['password'] ?? '');

        if ($pin === '' && $password === '') {
            return response()->json([
                'message' => __('PIN veya şifre gerekli.'),
                'errors' => ['credential' => [__('PIN veya hesap şifrenizi girin.')]],
            ], 422);
        }

        $passed = $pin !== '' && $user->lock_pin !== null
            && Hash::check($pin, $user->lock_pin);

        if (! $passed && $password !== '') {
            $passed = Hash::check($password, $user->password);
        }

        if (! $passed) {
            $attempts = (int) $user->lock_failed_attempts + 1;
            $fill = ['lock_failed_attempts' => $attempts];

            if ($attempts >= self::MAX_ATTEMPTS) {
                $until = now()->addMinutes(10);
                $fill['lock_blocked_until'] = $until;
                $user->forceFill($fill)->save();

                return response()->json([
                    'message' => __('Çok fazla yanlış deneme. Lütfen bekleyip tekrar deneyin.'),
                    'errors' => ['credential' => [__('Kilit geçici olarak devre dışı.')]],
                    'blocked_until' => $until->toIso8601String(),
                ], 422);
            }

            $user->forceFill($fill)->save();

            return response()->json([
                'message' => __('Kilit açılamadı.'),
                'errors' => ['credential' => [__('PIN veya şifre hatalı.')]],
            ], 422);
        }

        $user->forceFill([
            'lock_failed_attempts' => 0,
            'lock_blocked_until' => null,
        ])->save();

        return response()->json(['ok' => true]);
    }
}
