<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Party;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Support\Audit;
use App\Support\PlanLimits;
use App\Support\ReportCache;
use App\Support\SpreadsheetIO;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Toplu ürün / cari ekleme (Excel veya CSV).
 *
 * Akış: önce örnek şablon indirilir (`GET imports/{products|parties}/template`),
 * doldurulan dosya yüklenir (`POST imports/{products|parties}`). Her satır
 * kendi transaction'ında işlenir; hatalı satır tüm içe aktarmayı düşürmez,
 * satır numarası + gerekçesiyle rapora girer. Üründe stok kodu, caride
 * kod/vergi no eşleşirse yeni kayıt yerine güncelleme yapılır (`updated`).
 * Şablondaki "Örnek ..." satırı sessizce atlanır.
 */
class BulkImportController extends Controller
{
    use ResolvesTenant;

    private const MAX_ROWS = 5000;

    /** @var array<string, array<int,string>> alan => kabul edilen başlıklar (normalize edilmiş) */
    private const PRODUCT_HEADERS = [
        'name' => ['urun adi', 'urunadi', 'urun', 'adi', 'ad', 'name', 'product name', 'urun adi tr', 'malzeme', 'hizmet adi', 'stok adi'],
        'name_en' => ['ingilizce adi', 'ingilizce ad', 'name en', 'urun adi en', 'adi en'],
        'sku' => ['stok kodu', 'stokkodu', 'sku', 'urun kodu', 'kod', 'code', 'product code', 'malzeme kodu'],
        'barcode' => ['barkod', 'barcode', 'ean', 'gtin'],
        'category' => ['kategori', 'kategori adi', 'category', 'category name'],
        'unit' => ['birim', 'birim adi', 'unit', 'olcu birimi', 'unit code'],
        'cost_price' => ['alis fiyati', 'alis', 'cost', 'cost price', 'maliyet', 'buying price', 'satin alma fiyati'],
        'sale_price' => ['satis fiyati', 'satis', 'sale price', 'selling price', 'fiyat', 'satis tutari'],
        'currency_code' => ['para birimi', 'currency', 'doviz', 'pb'],
        'tax_rate' => ['kdv', 'kdv orani', 'kdv oran', 'tax', 'tax rate', 'vat'],
        'track_inventory' => ['stok takibi', 'stoktakibi', 'track inventory', 'takip'],
        'min_stock' => ['min stok', 'minimum stok', 'minstock', 'kritik stok', 'min quantity'],
        'description' => ['aciklama', 'description', 'not', 'notlar'],
    ];

    /** @var array<string, array<int,string>> */
    private const PARTY_HEADERS = [
        'name' => ['cari adi', 'cariadi', 'ad', 'adi', 'unvan', 'name', 'musteri adi', 'musteri', 'tedarikci adi', 'firma', 'firma adi', 'customer'],
        'type' => ['tip', 'type', 'cari tipi', 'hesap tipi'],
        'code' => ['kod', 'cari kodu', 'code'],
        'tax_number' => ['vergi no', 'vergino', 'vergi kimlik no', 'tc no', 'tc', 'tckn', 'vkn', 'tax number', 'taxnumber'],
        'phone' => ['telefon', 'phone', 'tel', 'gsm', 'cep telefonu'],
        'email' => ['eposta', 'e posta', 'email', 'mail'],
        'city' => ['sehir', 'city', 'il'],
        'address' => ['adres', 'address'],
        'currency_code' => ['para birimi', 'currency', 'doviz', 'pb'],
        'opening_balance' => ['acilis bakiyesi', 'opening balance', 'bakiye'],
        'credit_limit' => ['kredi limiti', 'credit limit', 'limit'],
        'notes' => ['notlar', 'not', 'notes', 'aciklama'],
    ];

    /**
     * Ürün toplu ekleme örnek Excel dosyası
     *
     * @response binary
     */
    public function productTemplate(Request $request)
    {
        $content = SpreadsheetIO::makeXlsx(
            ['Ürün Adı', 'Stok Kodu', 'Barkod', 'Kategori', 'Birim', 'Alış Fiyatı', 'Satış Fiyatı', 'Para Birimi', 'KDV (%)', 'Stok Takibi', 'Min Stok', 'Açıklama'],
            [['Örnek Ürün', 'ORN-001', '869000000001', 'Genel', 'Adet', '80', '120', 'TRY', '20', '1', '5', 'Örnek satırı silip kendi ürünlerinizi yazın']],
        );

        return $this->download($content, 'urun-toplu-ekleme-sablonu.xlsx');
    }

    /**
     * Cari toplu ekleme örnek Excel dosyası
     *
     * @response binary
     */
    public function partyTemplate(Request $request)
    {
        $content = SpreadsheetIO::makeXlsx(
            ['Cari Adı', 'Tip', 'Kod', 'Vergi No', 'Telefon', 'E-posta', 'Şehir', 'Adres', 'Para Birimi', 'Açılış Bakiyesi', 'Kredi Limiti', 'Notlar'],
            [['Örnek Müşteri', 'Müşteri', '', '1234567890', '0555 000 00 00', 'ornek@firma.com', 'İstanbul', 'Örnek Mah.', 'TRY', '0', '0', '']],
        );

        return $this->download($content, 'cari-toplu-ekleme-sablonu.xlsx');
    }

    /**
     * Doldurulmuş Excel/CSV ile toplu ürün ekle (stok kodu eşleşirse günceller)
     *
     * @response array{message: string, total_rows: int, created: int, updated: int, failed: int, errors: array<int,array{row:int,message:string}>}
     */
    public function importProducts(Request $request)
    {
        $this->requireAdmin($request);
        $companyId = $this->tenantId($request);
        $rows = $this->readUploadedRows($request, self::PRODUCT_HEADERS, 'name');

        $defaultUnitId = Unit::where('company_id', $companyId)
            ->where('is_default', true)->value('id');

        $categories = [];
        foreach (ProductCategory::where('company_id', $companyId)->get(['id', 'name']) as $category) {
            $categories[SpreadsheetIO::fold((string) $category->name)] = (int) $category->id;
        }
        $units = [];
        foreach (Unit::where('company_id', $companyId)->get(['id', 'name', 'code']) as $unit) {
            $units[SpreadsheetIO::fold((string) $unit->name)] = (int) $unit->id;
            $units[SpreadsheetIO::fold((string) $unit->code)] = (int) $unit->id;
        }

        $plan = PlanLimits::for($this->tenantCompany($request));
        $productLimit = $plan->limitFor('products');
        $productCount = Product::where('company_id', $companyId)->count();

        $result = $this->newResult();
        $seenSku = [];
        $seenBarcode = [];

        foreach ($rows as $line) {
            $result['total_rows']++;
            $row = $line['data'];
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || str_starts_with(SpreadsheetIO::fold($name), 'ornek')) {
                continue;
            }

            $sku = trim((string) ($row['sku'] ?? ''));
            $barcode = trim((string) ($row['barcode'] ?? ''));

            try {
                if ($sku !== '' && isset($seenSku[$sku])) {
                    throw new InvalidArgumentException(__('Dosya içinde aynı stok kodu birden çok kez kullanılmış.'));
                }
                if ($barcode !== '' && isset($seenBarcode[$barcode])) {
                    throw new InvalidArgumentException(__('Dosya içinde aynı barkod birden çok kez kullanılmış.'));
                }
                if ($sku !== '') {
                    $seenSku[$sku] = true;
                }
                if ($barcode !== '') {
                    $seenBarcode[$barcode] = true;
                }

                $existing = null;
                if ($sku !== '') {
                    $existing = Product::where('company_id', $companyId)->where('sku', $sku)->first();
                }
                if ($existing === null && $barcode !== '') {
                    $existing = Product::where('company_id', $companyId)->where('barcode', $barcode)->first();
                }
                if ($existing !== null && $barcode !== '' && $existing->barcode !== $barcode
                    && Product::where('company_id', $companyId)->where('barcode', $barcode)->exists()) {
                    throw new InvalidArgumentException(__('Barkod başka bir ürüne ait.'));
                }

                $data = ['company_id' => $companyId, 'name' => $name];

                foreach (['name_en', 'description'] as $field) {
                    $value = trim((string) ($row[$field] ?? ''));
                    if ($value !== '') {
                        $data[$field] = $value;
                    }
                }
                if ($sku !== '') {
                    $data['sku'] = $sku;
                }
                if ($barcode !== '') {
                    $data['barcode'] = $barcode;
                }

                $categoryName = trim((string) ($row['category'] ?? ''));
                if ($categoryName !== '') {
                    $key = SpreadsheetIO::fold($categoryName);
                    if (! isset($categories[$key])) {
                        $category = ProductCategory::create([
                            'company_id' => $companyId, 'name' => $categoryName, 'is_leaf' => true,
                        ]);
                        $categories[$key] = (int) $category->id;
                    }
                    $data['category_id'] = $categories[$key];
                }

                $unitName = trim((string) ($row['unit'] ?? ''));
                if ($unitName !== '') {
                    $key = SpreadsheetIO::fold($unitName);
                    if (! isset($units[$key])) {
                        $units[$key] = $this->createUnit($companyId, $unitName);
                    }
                    $data['unit_id'] = $units[$key];
                }

                foreach (['cost_price', 'sale_price', 'tax_rate', 'min_stock'] as $field) {
                    $raw = trim((string) ($row[$field] ?? ''));
                    if ($raw === '') {
                        continue;
                    }
                    $number = SpreadsheetIO::parseNumber($raw);
                    if ($number === null) {
                        throw new InvalidArgumentException(__('Sayısal alan çözümlenemedi: :field', ['field' => $field]));
                    }
                    $data[$field] = $number;
                }

                $currency = $this->normalizeCurrency(trim((string) ($row['currency_code'] ?? '')));
                if ($currency !== null) {
                    $data['currency_code'] = $currency;
                }

                $trackRaw = trim((string) ($row['track_inventory'] ?? ''));
                if ($trackRaw !== '') {
                    $track = SpreadsheetIO::parseBool($trackRaw);
                    if ($track === null) {
                        throw new InvalidArgumentException(__('Stok Takibi alanı 1/0 veya evet/hayır olmalı.'));
                    }
                    $data['track_inventory'] = $track;
                }

                $validator = Validator::make($data, [
                    'name' => ['required', 'string', 'max:190'],
                    'name_en' => ['nullable', 'string', 'max:190'],
                    'sku' => ['nullable', 'string', 'max:64'],
                    'barcode' => ['nullable', 'string', 'max:64'],
                    'description' => ['nullable', 'string', 'max:2000'],
                    'cost_price' => ['nullable', 'numeric', 'min:0'],
                    'sale_price' => ['nullable', 'numeric', 'min:0'],
                    'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
                    'min_stock' => ['nullable', 'numeric', 'min:0'],
                    'currency_code' => ['nullable', 'string', Rule::in(Currency::activeCodes())],
                ]);
                if ($validator->fails()) {
                    throw new InvalidArgumentException($validator->errors()->first());
                }

                DB::transaction(function () use ($existing, $data, &$productCount, $productLimit, $defaultUnitId, &$result, $companyId) {
                    if ($existing !== null) {
                        $existing->update($data);
                        $result['updated']++;

                        return;
                    }

                    if ($productLimit !== null && $productCount >= $productLimit) {
                        throw new InvalidArgumentException(__('Ürün limiti doldu; yeni ürün eklenemiyor.'));
                    }

                    $data += [
                        'cost_price' => 0, 'sale_price' => 0,
                        'currency_code' => $this->companyCurrencyFor($companyId),
                        'tax_rate' => $this->defaultTaxRateFor($companyId),
                        'track_inventory' => true, 'min_stock' => 0,
                    ];
                    if (($data['unit_id'] ?? null) === null && $defaultUnitId !== null) {
                        $data['unit_id'] = $defaultUnitId;
                    }

                    Product::create($data);
                    $productCount++;
                    $result['created']++;
                });
            } catch (Throwable $e) {
                $result['errors'][] = ['row' => $line['row'], 'message' => $e->getMessage()];
            }
        }

        return $this->finishImport($request, $result, 'import.products', $companyId,
            __('Toplu ürün ekleme tamamlandı: :created yeni, :updated güncellenen, :failed hatalı.', [
                'created' => $result['created'], 'updated' => $result['updated'], 'failed' => count($result['errors']),
            ]));
    }

    /**
     * Doldurulmuş Excel/CSV ile toplu cari ekle (kod/vergi no eşleşirse günceller)
     *
     * @response array{message: string, total_rows: int, created: int, updated: int, failed: int, errors: array<int,array{row:int,message:string}>}
     */
    public function importParties(Request $request)
    {
        $this->requireAdmin($request);
        $companyId = $this->tenantId($request);
        $rows = $this->readUploadedRows($request, self::PARTY_HEADERS, 'name');

        $result = $this->newResult();
        $seenCode = [];
        $seenTax = [];

        foreach ($rows as $line) {
            $result['total_rows']++;
            $row = $line['data'];
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || str_starts_with(SpreadsheetIO::fold($name), 'ornek')) {
                continue;
            }

            $code = trim((string) ($row['code'] ?? ''));
            $tax = trim((string) ($row['tax_number'] ?? ''));

            try {
                if ($code !== '' && isset($seenCode[$code])) {
                    throw new InvalidArgumentException(__('Dosya içinde aynı cari kodu birden çok kez kullanılmış.'));
                }
                if ($tax !== '' && isset($seenTax[$tax])) {
                    throw new InvalidArgumentException(__('Dosya içinde aynı vergi numarası birden çok kez kullanılmış.'));
                }
                if ($code !== '') {
                    $seenCode[$code] = true;
                }
                if ($tax !== '') {
                    $seenTax[$tax] = true;
                }

                $existing = null;
                if ($code !== '') {
                    $existing = Party::where('company_id', $companyId)->where('code', $code)->first();
                }
                if ($existing === null && $tax !== '') {
                    $existing = Party::where('company_id', $companyId)->where('tax_number', $tax)->first();
                }

                $data = ['company_id' => $companyId, 'name' => $name];

                $typeRaw = trim((string) ($row['type'] ?? ''));
                if ($typeRaw !== '') {
                    $data['type'] = $this->normalizePartyType($typeRaw);
                }

                foreach (['tax_number', 'phone', 'city', 'address', 'notes'] as $field) {
                    $value = trim((string) ($row[$field] ?? ''));
                    if ($value !== '') {
                        $data[$field] = $value;
                    }
                }

                $email = trim((string) ($row['email'] ?? ''));
                if ($email !== '') {
                    $data['email'] = $email;
                }

                $currency = $this->normalizeCurrency(trim((string) ($row['currency_code'] ?? '')));
                if ($currency !== null) {
                    $data['currency_code'] = $currency;
                }

                foreach (['opening_balance', 'credit_limit'] as $field) {
                    $raw = trim((string) ($row[$field] ?? ''));
                    if ($raw === '') {
                        continue;
                    }
                    $number = SpreadsheetIO::parseNumber($raw);
                    if ($number === null) {
                        throw new InvalidArgumentException(__('Sayısal alan çözümlenemedi: :field', ['field' => $field]));
                    }
                    $data[$field] = $number;
                }

                $validator = Validator::make($data, [
                    'name' => ['required', 'string', 'max:190'],
                    'type' => ['nullable', 'string', 'in:customer,supplier,both'],
                    'tax_number' => ['nullable', 'string', 'max:20'],
                    'phone' => ['nullable', 'string', 'max:30'],
                    'email' => ['nullable', 'email', 'max:255'],
                    'address' => ['nullable', 'string', 'max:255'],
                    'city' => ['nullable', 'string', 'max:60'],
                    'currency_code' => ['nullable', 'string', Rule::in(Currency::activeCodes())],
                    'opening_balance' => ['nullable', 'numeric'],
                    'credit_limit' => ['nullable', 'numeric', 'min:0'],
                    'notes' => ['nullable', 'string', 'max:2000'],
                ]);
                if ($validator->fails()) {
                    throw new InvalidArgumentException($validator->errors()->first());
                }

                DB::transaction(function () use ($existing, $data, &$result, $companyId, $code) {
                    if ($existing !== null) {
                        $existing->update($data);
                        $result['updated']++;

                        return;
                    }

                    $data += [
                        'type' => 'customer',
                        'currency_code' => $this->companyCurrencyFor($companyId),
                        'opening_balance' => 0,
                        'is_active' => true,
                    ];
                    $data['code'] = $code !== '' ? $code : Party::nextCode($companyId);

                    Party::create($data);
                    $result['created']++;
                });
            } catch (Throwable $e) {
                $result['errors'][] = ['row' => $line['row'], 'message' => $e->getMessage()];
            }
        }

        return $this->finishImport($request, $result, 'import.parties', $companyId,
            __('Toplu cari ekleme tamamlandı: :created yeni, :updated güncellenen, :failed hatalı.', [
                'created' => $result['created'], 'updated' => $result['updated'], 'failed' => count($result['errors']),
            ]));
    }

    private function finishImport(Request $request, array $result, string $action, int $companyId, string $message)
    {
        if ($result['created'] + $result['updated'] > 0) {
            ReportCache::bump($companyId);
            Audit::fromRequest($request, $action, $companyId, null, [
                'created' => $result['created'], 'updated' => $result['updated'],
                'failed' => count($result['errors']), 'total_rows' => $result['total_rows'],
            ]);
        }

        return response()->json([
            'message' => $message,
            'total_rows' => $result['total_rows'],
            'created' => $result['created'],
            'updated' => $result['updated'],
            'failed' => count($result['errors']),
            'errors' => $result['errors'],
        ]);
    }

    /**
     * @return array{total_rows:int, created:int, updated:int, errors:array<int,array{row:int,message:string}>}
     */
    private function newResult(): array
    {
        return ['total_rows' => 0, 'created' => 0, 'updated' => 0, 'errors' => []];
    }

    private function requireAdmin(Request $request): void
    {
        if (! $request->user()?->hasRole('Admin')) {
            abort(403, __('Toplu ekleme için yönetici yetkisi gereklidir.'));
        }
    }

    private function download(string $content, string $filename)
    {
        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Yüklenen dosyayı okur, başlık eşlemesini yapar ve satır listesi döner.
     *
     * @param  array<string, array<int,string>>  $headerMapTablosu
     * @return array<int, array{row:int, data:array<string,string>}>
     */
    private function readUploadedRows(Request $request, array $headerMapTablosu, string $requiredField): array
    {
        $request->validate([
            'file' => ['required', 'file', 'max:5120'],
        ]);

        $file = $request->file('file');
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: ''));
        if (! in_array($extension, ['xlsx', 'csv', 'tsv', 'txt'], true)) {
            throw ValidationException::withMessages([
                'file' => [__('Yalnızca .xlsx veya .csv dosyası yüklenebilir.')],
            ]);
        }

        try {
            $rows = SpreadsheetIO::read((string) $file->getRealPath(), $extension);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => [$e->getMessage()]]);
        }

        // Baştaki boş satırları atla; ilk dolu satır başlıktır.
        while ($rows !== [] && $this->rowIsEmpty($rows[0])) {
            array_shift($rows);
        }
        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => [__('Dosyada satır bulunamadı. Örnek şablonu indirip doldurun.')],
            ]);
        }

        $aliasToField = [];
        foreach ($headerMapTablosu as $field => $aliases) {
            foreach ($aliases as $alias) {
                $aliasToField[SpreadsheetIO::normalizeHeader($alias)] = $field;
            }
        }

        $columnMap = []; // index => field
        foreach (($rows[0] ?? []) as $index => $header) {
            $normalized = SpreadsheetIO::normalizeHeader((string) $header);
            if ($normalized !== '' && isset($aliasToField[$normalized])) {
                $columnMap[$index] = $aliasToField[$normalized];
            }
        }

        if (! in_array($requiredField, $columnMap, true)) {
            throw ValidationException::withMessages([
                'file' => [__('Dosyada gerekli başlık bulunamadı (ör. Ürün Adı / Cari Adı). Lütfen örnek şablonu kullanın.')],
            ]);
        }

        $dataRows = [];
        $count = count($rows) - 1;
        if ($count > self::MAX_ROWS) {
            throw ValidationException::withMessages([
                'file' => [__('Dosyada en fazla :max satır içe aktarılabilir.', ['max' => self::MAX_ROWS])],
            ]);
        }

        foreach ($rows as $index => $cells) {
            if ($index === 0) {
                continue;
            }
            $data = [];
            foreach ($columnMap as $colIndex => $field) {
                $data[$field] = trim((string) ($cells[$colIndex] ?? ''));
            }
            $dataRows[] = ['row' => $index + 1, 'data' => $data];
        }

        return $dataRows;
    }

    /**
     * @param  array<int,string>  $row
     */
    private function rowIsEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function normalizeCurrency(string $value): ?string
    {
        $value = strtoupper(trim($value));
        if ($value === '') {
            return null;
        }
        $mapped = match ($value) {
            'TL', '₺', 'TRL' => 'TRY',
            '$', 'DOLAR' => 'USD',
            '€', 'EURO' => 'EUR',
            default => $value,
        };

        if (! in_array($mapped, Currency::activeCodes(), true)) {
            throw new InvalidArgumentException(__('Geçersiz para birimi: :value', ['value' => $value]));
        }

        return $mapped;
    }

    private function normalizePartyType(string $value): string
    {
        $folded = SpreadsheetIO::fold($value);

        return match (true) {
            in_array($folded, ['supplier', 'tedarikci', 'sastici', 'satici', 'saglayici'], true) => 'supplier',
            in_array($folded, ['both', 'her ikisi', 'ikisi', 'musteri tedarikci', 'tedarikci musteri'], true) => 'both',
            in_array($folded, ['customer', 'musteri', 'alici', 'cari'], true) => 'customer',
            default => throw new InvalidArgumentException(__('Geçersiz cari tipi: :value (Müşteri / Tedarikçi / Her İkisi yazın)', ['value' => $value])),
        };
    }

    private function createUnit(int $companyId, string $name): int
    {
        $baseCode = Str::upper(Str::slug($name)) ?: 'BR';
        $baseCode = substr(str_replace('-', '', $baseCode), 0, 10) ?: 'BR';
        $code = $baseCode;
        $suffix = 1;
        while (Unit::where('company_id', $companyId)->where('code', $code)->exists()) {
            $suffix++;
            $code = substr($baseCode, 0, 8).$suffix;
        }

        $unit = Unit::create([
            'company_id' => $companyId, 'name' => $name, 'code' => $code, 'is_default' => false,
        ]);

        return (int) $unit->id;
    }

    private function companyCurrencyFor(int $companyId): string
    {
        return (string) (DB::table('companies')->where('id', $companyId)->value('currency_code') ?: 'TRY');
    }

    private function defaultTaxRateFor(int $companyId): float
    {
        $value = DB::table('settings')->where('company_id', $companyId)
            ->where('key', 'default_tax_rate')->value('value');

        return $value === null ? 20.0 : (float) $value;
    }
}
