<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * KULLANICI BAZLI ekran kilidi (firma ayarı DEĞİLDİR).
 *
 * lock_pin yalnızca hash olarak tutulur; API cevabında asla görünmez.
 * Başarısız deneme sayacı ve geçici blokaj da kullanıcıya aittir: birinin
 * yanlış PIN denemesi diğerinin oturumunu etkilemez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'lock_pin')) {
                $table->string('lock_pin')->nullable()->after('password');
            }
            if (! Schema::hasColumn('users', 'lock_enabled')) {
                // Varsayılan açık; kullanıcı Ayarlar > Güvenlik'ten kapatabilir.
                $table->boolean('lock_enabled')->default(true)->after('lock_pin');
            }
            if (! Schema::hasColumn('users', 'lock_timeout_minutes')) {
                $table->integer('lock_timeout_minutes')->default(15)->after('lock_enabled');
            }
            if (! Schema::hasColumn('users', 'lock_failed_attempts')) {
                $table->integer('lock_failed_attempts')->default(0)->after('lock_timeout_minutes');
            }
            if (! Schema::hasColumn('users', 'lock_blocked_until')) {
                $table->timestamp('lock_blocked_until')->nullable()->after('lock_failed_attempts');
            }
        });

        // Mevcut kullanıcılara standart PIN'i hash olarak ver (düz metin yok).
        \Illuminate\Support\Facades\DB::table('users')
            ->whereNull('lock_pin')
            ->update(['lock_pin' => Hash::make(
                (string) config('integrations.screen_lock.default_pin', '123456')
            )]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $columns = array_filter([
                'lock_pin',
                'lock_enabled',
                'lock_timeout_minutes',
                'lock_failed_attempts',
                'lock_blocked_until',
            ], static fn (string $column): bool => Schema::hasColumn('users', $column));

            if ($columns) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
