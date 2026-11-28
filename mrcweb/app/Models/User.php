<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'current_company_id',
        'phone',
        'address',
        'user_class',
        'job_title',
        'avatar_color',
        // Ekran kilidi kullanıcıya aittir; PIN yalnızca 'hashed' cast ile yazılır.
        'lock_pin',
        'lock_enabled',
        'lock_timeout_minutes',
        'lock_failed_attempts',
        'lock_blocked_until',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // 2FA sırları API cevabında ASLA serileşmez (setup ucu açıkça döner, o kadar).
        'two_factor_secret',
        'two_factor_recovery_codes',
        // Ekran kilidi PIN'i hash bile olsa serileşmez.
        'lock_pin',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            // 2FA : sır ve yedek kodlar şifreli durur; veritabanı
            // sızıntısında telefon uygulaması taklit edilemez.
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'is_superadmin' => 'boolean',
            // PIN atandığı anda hash'lenir; düz metin ne DB'de ne API'de durur.
            'lock_pin' => 'hashed',
            'lock_enabled' => 'boolean',
            'lock_timeout_minutes' => 'integer',
            'lock_failed_attempts' => 'integer',
            'lock_blocked_until' => 'datetime',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_superadmin;
    }

    /**
     * İki faktör ETKİN mi: sır üretilmiş VE telefonla doğrulanmış olmalı.
     * Kurulumda üretilip onaylanmayan sır etkin sayılmaz (kilitlenme tuzağı).
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Kullanıcının üye olduğu firmalar (tenant'lar).
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'company_user')->withTimestamps();
    }

    /**
     * Aktif (seçili) firma.
     */
    public function currentCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'current_company_id');
    }
}
