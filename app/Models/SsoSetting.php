<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SingletonSetting;

class SsoSetting extends Model
{
    use HasFactory;
    use SingletonSetting;

    protected $fillable = [
        'is_active',
        'provider_name',
        'client_id',
        'client_secret',
        'authorization_url',
        'token_url',
        'userinfo_url',
        'scopes',
        'button_label',
        'auto_register',
        'default_role',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'auto_register' => 'boolean',
    ];

    /**
     * Apakah SSO aktif dan konfigurasi minimal (Client ID & Authorization URL) lengkap.
     * Dipakai bersama oleh backend SsoController dan halaman /login agar status selalu konsisten.
     */
    public function isReady(): bool
    {
        return (bool) $this->is_active
            && trim((string) $this->authorization_url) !== ''
            && trim((string) $this->client_id) !== '';
    }

    /**
     * Singleton instance helper for SSO configuration.
     */
    public static function getSettings(): self
    {
        return static::resolveSingleton([
            'is_active' => false,
            'provider_name' => 'SSO ASN Instansi Daerah',
            'client_id' => '',
            'client_secret' => '',
            'authorization_url' => '',
            'token_url' => '',
            'userinfo_url' => '',
            'scopes' => 'openid profile email nip nik',
            'button_label' => 'Masuk dengan Akun SSO',
            'auto_register' => true,
            'default_role' => 'student',
        ]);
    }
}
