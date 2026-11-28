<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\RegistersCompany;
use Tests\TestCase;

/**
 * KULLANICI BAZLI EKRAN KİLİDİ.
 *
 * Kilit açma hataları 422'dir (401 olsa SPA token'ı siler); PIN hash saklanır,
 * durum ucunda sır görünmez; 5 yanlış deneme 10 dakika bloklar; hesap şifresi
 * her zaman alternatiftir; ayarlar kullanıcıya aittir.
 */
class ScreenLockTest extends TestCase
{
    use RefreshDatabase;
    use RegistersCompany;

    /** @var array<string,mixed> */
    protected array $a = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->register('ekran@firma.test', 'Ekran Kilidi Firmasi');
    }

    protected function rawUser(?int $id = null): User
    {
        return User::findOrFail($id ?? $this->a['user_id']);
    }

    public function test_acilis_varsayilan_pini_hash_olarak_saklar(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('has_pin', true);

        $raw = $this->rawUser()->getRawOriginal('lock_pin');
        $this->assertIsString($raw);
        $this->assertNotSame('123456', $raw, 'PIN düz metin saklanamaz');
        $this->assertTrue(Hash::check('123456', $raw));
        $this->assertTrue((bool) $this->rawUser()->getRawOriginal('lock_enabled'));
        $this->assertSame(15, (int) $this->rawUser()->getRawOriginal('lock_timeout_minutes'));
    }

    public function test_durum_unucusu_pin_sirini_aciklamaz(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])->assertOk();

        $res = $this->apiGet('/api/v1/me/screen-lock', $this->a['headers'])->assertOk();

        $res->assertJsonPath('enabled', true)
            ->assertJsonPath('timeout_minutes', 15)
            ->assertJsonPath('has_pin', true)
            ->assertJsonPath('blocked_until', null);

        $body = json_encode($res->json());
        $this->assertStringNotContainsString('123456', $body);
        $this->assertStringNotContainsString((string) $this->rawUser()->getRawOriginal('lock_pin'), $body);
        $this->assertArrayNotHasKey('password', $res->json());
    }

    public function test_varsayilan_pin_ile_kilit_acilir_ve_sayac_sifirlanir(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])->assertOk();
        $this->rawUser()->forceFill(['lock_failed_attempts' => 3])->save();

        $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '123456'], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(0, (int) $this->rawUser()->getRawOriginal('lock_failed_attempts'));
        $this->assertNull($this->rawUser()->getRawOriginal('lock_blocked_until'));
    }

    public function test_yanlis_pin_422_doner_401_degil(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])->assertOk();

        $res = $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '000000'], $this->a['headers']);

        $res->assertStatus(422)->assertJsonPath('message', 'Kilit açılamadı.');
        $this->assertSame(1, (int) $this->rawUser()->getRawOriginal('lock_failed_attempts'));
        // Token hâlâ geçerli: kilit oturumu öldürmez.
        $this->apiGet('/api/v1/me', $this->a['headers'])->assertOk();
    }

    public function test_bes_yanlis_deneme_on_dakika_bloklar(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])->assertOk();

        for ($i = 0; $i < 5; $i++) {
            $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '000000'], $this->a['headers'])
                ->assertStatus(422);
        }

        $this->assertSame(5, (int) $this->rawUser()->getRawOriginal('lock_failed_attempts'));
        $this->assertNotNull($this->rawUser()->getRawOriginal('lock_blocked_until'));

        // Doğru PIN bile blokaj sırasında geçmez.
        $blocked = $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '123456'], $this->a['headers'])
            ->assertStatus(422);
        $this->assertNotNull($blocked->json('blocked_until'));

        // Süre dolunca doğru PIN açar ve blokaj kalkar.
        $this->travel(11)->minutes();
        $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '123456'], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertNull($this->rawUser()->getRawOriginal('lock_blocked_until'));
    }

    public function test_hesap_sifresiyle_kilit_acilir(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', [
            'enabled' => true,
            'pin' => '987654',
        ], $this->a['headers'])->assertOk()->assertJsonPath('has_pin', true);

        $this->assertTrue(Hash::check('987654', (string) $this->rawUser()->getRawOriginal('lock_pin')));

        $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '123456'], $this->a['headers'])
            ->assertStatus(422);

        $this->apiPost('/api/v1/me/screen-lock/unlock', ['password' => 'parola1234'], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_pin_degistirme_hesap_sifresi_onayi_ister(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])->assertOk();

        $this->apiPatch('/api/v1/me/screen-lock', [
            'pin' => '222222',
            'current_password' => 'yanlis-sifre',
        ], $this->a['headers'])->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertTrue(Hash::check('123456', (string) $this->rawUser()->getRawOriginal('lock_pin')));

        $this->apiPatch('/api/v1/me/screen-lock', [
            'pin' => '222222',
            'current_password' => 'parola1234',
        ], $this->a['headers'])->assertOk();
        $this->assertTrue(Hash::check('222222', (string) $this->rawUser()->getRawOriginal('lock_pin')));

        $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '222222'], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_sure_siniri_1_ile_240_arasi(): void
    {
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true, 'timeout_minutes' => 0], $this->a['headers'])
            ->assertStatus(422)->assertJsonValidationErrors('timeout_minutes');
        $this->apiPatch('/api/v1/me/screen-lock', ['timeout_minutes' => 241], $this->a['headers'])
            ->assertStatus(422)->assertJsonValidationErrors('timeout_minutes');
        $this->apiPatch('/api/v1/me/screen-lock', ['timeout_minutes' => 30], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('timeout_minutes', 30);
    }

    public function test_ayarlar_kullanicilara_ozeldir(): void
    {
        $b = $this->register('diger@firma.test', 'Diger Ekran Firmasi');

        $this->apiPatch('/api/v1/me/screen-lock', [
            'enabled' => true,
            'pin' => '654321',
        ], $this->a['headers'])->assertOk()->assertJsonPath('has_pin', true);

        // Varsayılan kilit açık ve standart PIN her kullanıcıya verilir.
        $this->apiGet('/api/v1/me/screen-lock', $b['headers'])->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('has_pin', true)
            ->assertJsonPath('timeout_minutes', 15);

        // B'nin kendi PIN'i A'dan farklıdır; A'nın PIN'i B'yi açmaz.
        $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '654321'], $b['headers'])
            ->assertStatus(422);

        // A'nın kilit durumu B'nin denemelerinden etkilenmedi.
        $this->apiGet('/api/v1/me/screen-lock', $this->a['headers'])->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('has_pin', true);
        $this->assertSame(0, (int) $this->rawUser()->getRawOriginal('lock_failed_attempts'));
        $this->assertNotNull($this->rawUser($b['user_id'])->getRawOriginal('lock_pin'));

        $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '654321'], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }
}
