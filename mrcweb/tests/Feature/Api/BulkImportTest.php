<?php

namespace Tests\Feature\Api;

use App\Models\Party;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Support\SpreadsheetIO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class BulkImportTest extends TestCase
{
    use RefreshDatabase;

    protected function registerUser(array $overrides = []): array
    {
        $payload = array_merge([
            'name' => 'Sahip Kullanıcı',
            'email' => 'sahip@firma-a.test',
            'password' => 'parola1234',
            'company_name' => 'Firma A',
        ], $overrides);

        $response = $this->apiPost('/api/v1/auth/register', $payload);

        return ['response' => $response, 'headers' => ['Authorization' => 'Bearer '.$response->json('token')]];
    }

    private function csvFile(string $name, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /**
     * @param  array<int, array<int,string>>  $rows
     */
    private function xlsxFile(array $rows, string $name = 'sablon.xlsx'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bulk-test-').'.xlsx';
        file_put_contents($path, SpreadsheetIO::makeXlsx($rows[0], array_slice($rows, 1)));

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_sablonlar_xlsx_olarak_iner(): void
    {
        $headers = $this->registerUser()['headers'];

        foreach (['products', 'parties'] as $kind) {
            $res = $this->apiGet("/api/v1/imports/{$kind}/template", $headers)->assertOk();
            $this->assertStringContainsString(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                (string) $res->headers->get('Content-Type')
            );
            $this->assertStringStartsWith('PK', $res->getContent());
        }
    }

    public function test_toplu_urun_csv_ile_eklenir_hatali_satirlar_raporlanir(): void
    {
        $headers = $this->registerUser()['headers'];

        $csv = "Ürün Adı;Stok Kodu;Barkod;Kategori;Birim;Alış Fiyatı;Satış Fiyatı;Para Birimi;KDV (%);Stok Takibi;Min Stok;Açıklama\n"
            ."Örnek Ürün;ORN-1;;Genel;Adet;1;2;TRY;20;1;0;\n"
            ."Toplu Ürün A;TOP-A;869111;Yeni Kategori;Kutu;\"1.000,50\";\"1.250,75\";TRY;20;1;3;İlk ürün\n"
            ."Toplu Ürün B;TOP-B;;Yeni Kategori;Kutu;10;abc;TRY;20;1;0;\n"
            ."Toplu Ürün A Tekrar;TOP-A;;Yeni Kategori;Kutu;10;20;TRY;20;1;0;\n"
            ."Toplu Ürün C;;;Genel;Adet;5;9;TRY;;evet;;\n";

        $res = $this->apiUpload('/api/v1/imports/products', ['file' => $this->csvFile('urunler.csv', $csv)], $headers)
            ->assertOk()
            ->assertJsonPath('created', 2)
            ->assertJsonPath('updated', 0)
            ->assertJsonPath('failed', 2);

        $errorRows = array_column($res->json('errors'), 'row');
        $this->assertSame([4, 5], $errorRows);

        $this->assertSame(2, Product::count());
        $product = Product::where('sku', 'TOP-A')->firstOrFail();
        $this->assertSame(1250.75, (float) $product->sale_price);
        $this->assertSame(1000.5, (float) $product->cost_price);

        // Kategori ve birim adları yokken otomatik oluşturulur.
        $this->assertNotNull(ProductCategory::where('name', 'Yeni Kategori')->first());
        $this->assertNotNull(Unit::where('name', 'Kutu')->first());
    }

    public function test_toplu_urun_xlsx_ile_var_olan_stok_kodu_guncellenir(): void
    {
        $headers = $this->registerUser()['headers'];

        $this->apiPost('/api/v1/products', [
            'name' => 'Eski Ürün', 'sku' => 'VAR-1', 'sale_price' => 10,
        ], $headers)->assertCreated();

        $file = $this->xlsxFile([
            ['Ürün Adı', 'Stok Kodu', 'Satış Fiyatı'],
            ['Güncel Ürün', 'VAR-1', '99'],
            ['Yeni Ürün', 'YENI-1', '25'],
        ]);

        $this->apiUpload('/api/v1/imports/products', ['file' => $file], $headers)
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('failed', 0);

        $this->assertSame(2, Product::count());
        $this->assertSame(99.0, (float) Product::where('sku', 'VAR-1')->firstOrFail()->sale_price);
        $this->assertSame('Güncel Ürün', Product::where('sku', 'VAR-1')->firstOrFail()->name);
    }

    public function test_toplu_cari_xlsx_ile_eklenir_vergi_no_ile_guncellenir(): void
    {
        $headers = $this->registerUser()['headers'];

        $file = $this->xlsxFile([
            ['Cari Adı', 'Tip', 'Vergi No', 'Telefon', 'Şehir'],
            ['Örnek Müşteri', 'Müşteri', '', '', ''],
            ['Tedarikçi A', 'Tedarikçi', '5550001111', '0212 000 00 00', 'İstanbul'],
            ['Bozuk Tip', 'Bilmemne', '', '', ''],
            ['Müşteri B', 'Müşteri', '5550002222', '', 'Ankara'],
        ]);

        $this->apiUpload('/api/v1/imports/parties', ['file' => $file], $headers)
            ->assertOk()
            ->assertJsonPath('created', 2)
            ->assertJsonPath('updated', 0)
            ->assertJsonPath('failed', 1);

        $this->assertSame(2, Party::count());
        $tedarikci = Party::where('tax_number', '5550001111')->firstOrFail();
        $this->assertSame('supplier', $tedarikci->type);
        $this->assertNotSame('', $tedarikci->code);

        // Aynı vergi numarasıyla tekrar içe aktarma güncelleme sayılır.
        $file2 = $this->xlsxFile([
            ['Cari Adı', 'Vergi No', 'Şehir'],
            ['Tedarikçi A Güncel', '5550001111', 'İzmir'],
        ]);

        $this->apiUpload('/api/v1/imports/parties', ['file' => $file2], $headers)
            ->assertOk()
            ->assertJsonPath('created', 0)
            ->assertJsonPath('updated', 1);

        $this->assertSame(2, Party::count());
        $this->assertSame('İzmir', Party::where('tax_number', '5550001111')->firstOrFail()->city);
    }

    public function test_dosyasiz_ve_basliksiz_yukleme_422_doner(): void
    {
        $headers = $this->registerUser()['headers'];

        $this->apiUpload('/api/v1/imports/products', [], $headers)->assertStatus(422);

        $file = $this->csvFile('bos.csv', "Foo;Bar\n1;2\n");
        $this->apiUpload('/api/v1/imports/products', ['file' => $file], $headers)
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'Dosyada gerekli başlık bulunamadı (ör. Ürün Adı / Cari Adı). Lütfen örnek şablonu kullanın.');

        $this->assertSame(0, Product::count());
    }
}
