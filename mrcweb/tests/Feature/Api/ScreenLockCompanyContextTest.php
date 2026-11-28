<?php

namespace Tests\Feature\Api;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RegistersCompany;
use Tests\TestCase;

/**
 * Ekran kilidi kullanıcıya aittir: firma onayı/askıya alma/abonelik kapısı
 * kilitli oturumun okunmasını veya açılmasını engellememelidir. Aksi halde
 *SPA ilk açılışta kilitlenir, ayarları alamaz ve kilidi açamaz.
 */
class ScreenLockCompanyContextTest extends TestCase
{
    use RefreshDatabase;
    use RegistersCompany;

    /** @var array<string,mixed> */
    protected array $a = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->register('screen-lock-context@firma.test', 'Ekran Kilidi Baglam Firmasi');
    }

    private function setCompanyState(string $approvalStatus, bool $expired = false): void
    {
        Company::whereKey($this->a['company_id'])->update([
            'approval_status' => $approvalStatus,
            'subscription_ends_at' => $expired ? now()->subDay() : null,
        ]);
    }

    /** Kontrol: aynı oturumda firma kapısına tabi bir uç hâlâ kapanır. */
    private function assertCompanyGateClosed(): void
    {
        $this->apiGet('/api/v1/warehouses', $this->a['headers'])->assertForbidden();
    }

    public function test_pending_firmada_ekran_kilidi_durumu_okunur_ve_ayarlanir(): void
    {
        $this->setCompanyState('pending');
        $this->assertCompanyGateClosed();

        $this->apiGet('/api/v1/me/screen-lock', $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('timeout_minutes', 15)
            ->assertJsonPath('blocked_until', null);

        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('enabled', true);
    }

    public function test_askiya_alinan_firmada_kilit_acilabilir(): void
    {
        $this->setCompanyState('suspended');
        $this->apiPatch('/api/v1/me/screen-lock', ['enabled' => true], $this->a['headers'])->assertOk();
        $this->assertCompanyGateClosed();

        $this->apiPost('/api/v1/me/screen-lock/unlock', ['pin' => '123456'], $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_suresi_dolan_abonelikte_ekran_kilidi_durumu_okunur(): void
    {
        $this->setCompanyState('active', true);
        $this->assertCompanyGateClosed();

        $this->apiGet('/api/v1/me/screen-lock', $this->a['headers'])
            ->assertOk()
            ->assertJsonPath('enabled', true);
    }
}
