<?php

namespace App\Support;

use InvalidArgumentException;
use ZipArchive;

/**
 * Bağımlılıksız XLSX/CSV okuma + XLSX şablon üretimi.
 *
 * Sunucu zip'i vendor içermediği için PhpSpreadsheet eklemek yayın dışı
 * kalırdı; XLSX zaten bir zip olduğundan ZipArchive + XML ile ilk sayfa
 * okunur ve minimal bir çalışma kitabı yazılır. CSV'de ayraç ( ; , \t )
 * ilk satırdan sezilir; Windows-1254 (Türkçe Excel) UTF-8'e çevrilir.
 */
final class SpreadsheetIO
{
    /**
     * Dosyayı satır dizilerine çevirir (her satır 0-indeksli hücre dizisi).
     *
     * @return array<int, array<int, string>>
     */
    public static function read(string $path, string $extension): array
    {
        return match (strtolower($extension)) {
            'xlsx' => self::readXlsx($path),
            'csv', 'txt', 'tsv' => self::readCsv($path),
            default => throw new InvalidArgumentException(__('Desteklenmeyen dosya biçimi. Yalnızca .xlsx veya .csv yükleyin.')),
        };
    }

    /**
     * Türk usulü sayıları çözer: "1.250,75" -> 1250.75, "%20" -> 20, "1 250" -> 1250.
     */
    public static function parseNumber(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        $text = trim((string) $value);
        $text = str_replace(['₺', '$', '€', '%', ' '], '', $text);
        if ($text === '' || $text === '-' || $text === '.') {
            return null;
        }
        if (str_contains($text, ',') && str_contains($text, '.')) {
            $text = str_replace('.', '', $text);
            $text = str_replace(',', '.', $text);
        } elseif (str_contains($text, ',')) {
            $text = str_replace(',', '.', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    /**
     * "evet/1/aktif/true" gibi değerleri booleana çözer; boşsa null.
     */
    public static function parseBool(mixed $value): ?bool
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $v = self::fold((string) $value);

        return match (true) {
            in_array($v, ['1', 'true', 'evet', 'aktif', 'yes', 'y', 'x'], true) => true,
            in_array($v, ['0', 'false', 'hayir', 'pasif', 'no', 'n'], true) => false,
            default => null,
        };
    }

    /**
     * Başlık normalizasyonu: küçük harf, Türkçe katlama, yalnız harf/rakam/boşluk.
     * "Ürün Adı*" -> "urun adi", "Alış Fiyatı" -> "alis fiyati".
     */
    public static function normalizeHeader(string $header): string
    {
        $text = self::fold($header);
        $text = preg_replace('/[^a-z0-9 ]+/', ' ', $text) ?? $text;

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Küçük harf + Türkçe karakter katlama (mbstring yokken de çalışır).
     */
    public static function fold(string $text): string
    {
        $text = strtr(trim($text), [
            'İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's',
            'Ğ' => 'g', 'ğ' => 'g', 'Ü' => 'u', 'ü' => 'u',
            'Ö' => 'o', 'ö' => 'o', 'Ç' => 'c', 'ç' => 'c',
            'Â' => 'a', 'â' => 'a', 'Î' => 'i', 'î' => 'i', 'Û' => 'u', 'û' => 'u',
        ]);

        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    /**
     * Minimal XLSX içeriği üretir (tek sayfa, inlineStr hücreler).
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, string>>  $rows
     */
    public static function makeXlsx(array $headers, array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mrc-tpl-').'.xlsx';
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new InvalidArgumentException(__('Şablon dosyası oluşturulamadı.'));
        }

        $sheetRows = '';
        $allRows = array_merge([$headers], $rows);
        foreach ($allRows as $index => $cells) {
            $rowNumber = $index + 1;
            $sheetRows .= '<row r="'.$rowNumber.'">';
            foreach ($cells as $colIndex => $value) {
                $value = (string) $value;
                if ($value === '') {
                    continue;
                }
                $ref = self::columnLetter($colIndex).$rowNumber;
                $sheetRows .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'
                    .htmlspecialchars($value, ENT_XML1, 'UTF-8').'</t></is></c>';
            }
            $sheetRows .= '</row>';
        }

        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Veriler" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .$sheetRows.'</sheetData></worksheet>');
        $zip->close();

        $content = (string) file_get_contents($path);
        @unlink($path);

        return $content;
    }

    private static function columnLetter(int $index): string
    {
        $letter = '';
        $n = $index + 1;
        while ($n > 0) {
            $letter = chr(65 + (($n - 1) % 26)).$letter;
            $n = intdiv($n - 1, 26);
        }

        return $letter;
    }

    private static function columnIndex(string $reference): ?int
    {
        if (! preg_match('/^([A-Z]+)/', $reference, $m)) {
            return null;
        }
        $index = 0;
        foreach (str_split($m[1]) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function readCsv(string $path): array
    {
        $content = (string) file_get_contents($path);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (! mb_check_encoding($content, 'UTF-8') && function_exists('mb_convert_encoding')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1254');
        }

        $firstLine = (string) strtok($content, "\r\n");
        $delimiter = ',';
        $best = 0;
        foreach ([';', ',', "\t"] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $best) {
                $best = $count;
                $delimiter = $candidate;
            }
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        while (($cells = fgetcsv($stream, 0, $delimiter)) !== false) {
            $rows[] = array_map(static fn ($cell): string => trim((string) $cell), $cells);
        }
        fclose($stream);

        return $rows;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function readXlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException(__('Excel dosyası açılamadı. Dosya bozuk olabilir.'));
        }

        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($sharedXml) && $sharedXml !== '') {
            $xml = simplexml_load_string($sharedXml);
            if ($xml !== false) {
                foreach ($xml->si as $si) {
                    $text = '';
                    foreach ($si->xpath('.//*[local-name()="t"]') ?: [] as $t) {
                        $text .= (string) $t;
                    }
                    $shared[] = $text;
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if (! is_string($sheetXml) || $sheetXml === '') {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_contains($name, 'worksheets/sheet')) {
                    $sheetXml = $zip->getFromName($name);
                    break;
                }
            }
        }
        $zip->close();

        if (! is_string($sheetXml) || $sheetXml === '') {
            throw new InvalidArgumentException(__('Excel dosyasında veri sayfası bulunamadı.'));
        }

        $xml = simplexml_load_string($sheetXml);
        if ($xml === false) {
            throw new InvalidArgumentException(__('Excel dosyası okunamadı.'));
        }

        $rows = [];
        foreach ($xml->xpath('.//*[local-name()="row"]') ?: [] as $row) {
            $cells = [];
            foreach ($row->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                $attributes = $cell->attributes();
                $reference = (string) ($attributes['r'] ?? '');
                $type = (string) ($attributes['t'] ?? '');
                $index = self::columnIndex($reference);
                if ($index === null) {
                    continue;
                }

                if ($type === 'inlineStr') {
                    $value = '';
                    foreach ($cell->xpath('.//*[local-name()="t"]') ?: [] as $t) {
                        $value .= (string) $t;
                    }
                } else {
                    $value = (string) $cell->v;
                    if ($type === 's') {
                        $value = $shared[(int) $value] ?? '';
                    } elseif ($type === 'b') {
                        $value = $value === '1' ? '1' : '0';
                    }
                }

                $cells[$index] = trim($value);
            }
            if ($cells !== []) {
                $max = max(array_keys($cells));
                $line = [];
                for ($i = 0; $i <= $max; $i++) {
                    $line[] = $cells[$i] ?? '';
                }
                $rows[] = $line;
            }
        }

        return $rows;
    }
}
