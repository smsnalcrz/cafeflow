<?php
/**
 * CafeFlow POS — Native Pure-PHP OpenXML (.xlsx) Workbook Generator
 * -----------------------------------------------------------------
 * Generates styled, multi-sheet Microsoft Excel (.xlsx) workbooks using only
 * built-in PHP 8 ZipArchive + XMLWriter (zero Python or Composer dependencies).
 *
 * Aligns 100% with DK Cafe's current runtime models:
 *   - 0% Non-VAT pricing model with Senior/PWD (20%) & Promo discounts
 *   - Unified ledger including all recorded transactions seamlessly
 *   - Cup-size itemized sales (12oz Hot, 16oz Tall, 22oz Grande)
 *   - Centralized predictive calibration (core/predictive_engine.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/predictive_engine.php';
require_once __DIR__ . '/predictive_v2.php';
require_once __DIR__ . '/report_analytics.php';

final class XlsxWorkbookBuilder
{
    /** @var array<int, array<string, mixed>> */
    private array $sheets = [];

    public const STYLE_BODY        = 0;
    public const STYLE_TITLE       = 1;
    public const STYLE_SUBTITLE    = 2;
    public const STYLE_TH          = 3;
    public const STYLE_TH_CARAMEL  = 4;
    public const STYLE_CURRENCY    = 5;
    public const STYLE_INT         = 6;
    public const STYLE_DEC         = 7;
    public const STYLE_PCT         = 8;
    public const STYLE_ZEBRA       = 9;
    public const STYLE_ZEBRA_CURR  = 10;
    public const STYLE_ZEBRA_INT   = 11;
    public const STYLE_ZEBRA_DEC   = 12;
    public const STYLE_ZEBRA_PCT   = 13;
    public const STYLE_TOTAL       = 14;
    public const STYLE_TOTAL_CURR  = 15;
    public const STYLE_TOTAL_INT   = 16;
    public const STYLE_BADGE_GREEN = 17;
    public const STYLE_BADGE_AMBER = 18;
    public const STYLE_BADGE_RED   = 19;
    public const STYLE_CENTER      = 20;
    public const STYLE_ZEBRA_CTR   = 21;
    public const STYLE_BOLD        = 22;
    public const STYLE_TOTAL_PCT   = 23;

    /**
     * Appends a new worksheet and returns its 0-based index.
     */
    public function addSheet(string $title, string $tabColorHex = '2C1E16', int $freezeRow = 0, ?string $autoFilterRange = null): int
    {
        $cleanTitle = preg_replace('/[\\\\\/\?\*\[\]:]/', '-', trim($title)) ?: 'Sheet';
        $cleanTitle = mb_substr($cleanTitle, 0, 31);
        $this->sheets[] = [
            'title'      => $cleanTitle,
            'tabColor'   => strtoupper(ltrim($tabColorHex, '#')),
            'freezeRow'  => $freezeRow,
            'autoFilter' => $autoFilterRange,
            'rows'       => [],
            'merges'     => [],
            'colWidths'  => [],
            'rowHeights' => [],
        ];
        return count($this->sheets) - 1;
    }

    public function setAutoFilter(int $sheetIdx, string $range): void
    {
        $this->sheets[$sheetIdx]['autoFilter'] = $range;
    }

    public function setFreezeRow(int $sheetIdx, int $rowAfterHeader): void
    {
        $this->sheets[$sheetIdx]['freezeRow'] = $rowAfterHeader;
    }

    public function setRowHeight(int $sheetIdx, int $row1Based, float $height): void
    {
        $this->sheets[$sheetIdx]['rowHeights'][$row1Based] = $height;
    }

    public function setColWidths(int $sheetIdx, array $widthsByColNum): void
    {
        foreach ($widthsByColNum as $col1Based => $w) {
            $this->sheets[$sheetIdx]['colWidths'][(int) $col1Based] = (float) $w;
        }
    }

    public function addBanner(int $sheetIdx, int $maxCols, string $title, string $subtitle): void
    {
        $endCol = self::colLetter($maxCols);
        $this->setCell($sheetIdx, 1, 1, $title, self::STYLE_TITLE);
        for ($c = 2; $c <= $maxCols; $c++) {
            $this->setCell($sheetIdx, 1, $c, '', self::STYLE_TITLE);
        }
        $this->setCell($sheetIdx, 2, 1, $subtitle, self::STYLE_SUBTITLE);
        for ($c = 2; $c <= $maxCols; $c++) {
            $this->setCell($sheetIdx, 2, $c, '', self::STYLE_SUBTITLE);
        }
        $this->sheets[$sheetIdx]['merges'][] = "A1:{$endCol}1";
        $this->sheets[$sheetIdx]['merges'][] = "A2:{$endCol}2";
        $this->setRowHeight($sheetIdx, 1, 28);
        $this->setRowHeight($sheetIdx, 2, 19);
    }

    public function setCell(int $sheetIdx, int $row1Based, int $col1Based, mixed $value, int $style = self::STYLE_BODY): void
    {
        $this->sheets[$sheetIdx]['rows'][$row1Based][$col1Based] = [
            'v' => $value,
            's' => $style,
        ];
    }

    public function addRow(int $sheetIdx, int $row1Based, array $cells, ?array $styles = null): void
    {
        foreach (array_values($cells) as $idx => $val) {
            $style = $styles[$idx] ?? self::STYLE_BODY;
            $this->setCell($sheetIdx, $row1Based, $idx + 1, $val, $style);
        }
    }

    public function save(string $outputPath): void
    {
        $dir = dirname($outputPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $entries = [
            '[Content_Types].xml'        => $this->buildContentTypesXml(),
            '_rels/.rels'                => $this->buildRootRelsXml(),
            'xl/workbook.xml'            => $this->buildWorkbookXml(),
            'xl/_rels/workbook.xml.rels' => $this->buildWorkbookRelsXml(),
            'xl/styles.xml'              => $this->buildStylesXml(),
        ];
        foreach ($this->sheets as $idx => $sheet) {
            $entries['xl/worksheets/sheet' . ($idx + 1) . '.xml'] = $this->buildSheetXml($sheet);
        }

        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                foreach ($entries as $name => $content) {
                    $zip->addFromString($name, $content);
                }
                if ($zip->close()) {
                    return;
                }
            }
        }

        // Pure-PHP PKZIP fallback when ZipArchive extension is absent (e.g., local XAMPP PHP)
        $this->savePurePhpZip($outputPath, $entries);
    }

    /**
     * Builds a standards-compliant OOXML .xlsx ZIP container without PHP ZipArchive.
     *
     * @param array<string, string> $entries
     */
    private function savePurePhpZip(string $outputPath, array $entries): void
    {
        $canDeflate = function_exists('gzdeflate');
        $localData = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        // DOS timestamp (fixed valid timestamp in Manila local time)
        $dosTime = (12 << 11) | (0 << 5) | 0;
        $dosDate = ((2026 - 1980) << 9) | (1 << 5) | 1;

        foreach ($entries as $name => $raw) {
            $nameLen = strlen($name);
            $uncompLen = strlen($raw);
            $crc = crc32($raw) & 0xFFFFFFFF;
            $method = 0;
            $payload = $raw;

            if ($canDeflate) {
                $deflated = @gzdeflate($raw, 6);
                if (is_string($deflated)) {
                    $method = 8;
                    $payload = $deflated;
                }
            }

            $compLen = strlen($payload);
            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034B50, // Local file header signature
                20,         // Version needed to extract (2.0)
                0x0800,     // UTF-8 filename flag
                $method,    // Compression method (8 = Deflate, 0 = Store)
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0           // Extra field length
            );
            $localData .= $localHeader . $name . $payload;

            $centralHeader = pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50, // Central directory signature
                20,         // Version made by
                20,         // Version needed
                0x0800,     // UTF-8 filename flag
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0,          // Extra length
                0,          // Comment length
                0,          // Disk number start
                0,          // Internal file attrs
                0,          // External file attrs
                $offset     // Relative offset of local header
            );
            $centralDir .= $centralHeader . $name;
            $offset += strlen($localHeader) + $nameLen + $compLen;
            $count++;
        }

        $cdSize = strlen($centralDir);
        $eocd = pack(
            'VvvvvVVv',
            0x06054B50, // End of central directory signature
            0,          // Disk number
            0,          // Start disk
            $count,     // Entries on disk
            $count,     // Total entries
            $cdSize,    // Size of central directory
            $offset,    // Offset of central directory
            0           // Comment length
        );

        $written = @file_put_contents($outputPath, $localData . $centralDir . $eocd);
        if ($written === false || $written === 0) {
            throw new RuntimeException('Unable to write .xlsx workbook to temporary storage.');
        }
    }

    public static function colLetter(int $col1Based): string
    {
        $res = '';
        $n = max(1, $col1Based);
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $res = chr(65 + $rem) . $res;
            $n = intdiv($n - 1, 26);
        }
        return $res;
    }

    private static function cleanXmlText(string $text): string
    {
        // Strip invalid XML 1.0 control characters while preserving tabs/newlines
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
        // Guard against spreadsheet formula execution on user-controlled strings (including leading whitespace/tabs)
        if ($cleaned !== '' && preg_match('/^[\p{Z}\p{Cf}\x00-\x20]*[=+@\-\t\r\n]/u', $cleaned) && !is_numeric($cleaned)) {
            $cleaned = "'" . $cleaned;
        }
        return htmlspecialchars($cleaned, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function buildContentTypesXml(): string
    {
        $overrides = '';
        foreach ($this->sheets as $idx => $_) {
            $num = $idx + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $num . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $overrides
            . '</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(): string
    {
        $sheetsXml = '';
        foreach ($this->sheets as $idx => $s) {
            $num = $idx + 1;
            $name = htmlspecialchars($s['title'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $sheetsXml .= '<sheet name="' . $name . '" sheetId="' . $num . '" r:id="rId' . $num . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetsXml . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(): string
    {
        $rels = '';
        foreach ($this->sheets as $idx => $_) {
            $num = $idx + 1;
            $rels .= '<Relationship Id="rId' . $num . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $num . '.xml"/>';
        }
        $stylesRid = count($this->sheets) + 1;
        $rels .= '<Relationship Id="rId' . $stylesRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    private function buildStylesXml(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="4">
    <numFmt numFmtId="164" formatCode="&quot;₱&quot;#,##0.00"/>
    <numFmt numFmtId="165" formatCode="#,##0"/>
    <numFmt numFmtId="166" formatCode="#,##0.00"/>
    <numFmt numFmtId="167" formatCode="0.0%"/>
  </numFmts>
  <fonts count="8">
    <font><sz val="10"/><color rgb="FF1E1E1E"/><name val="Segoe UI"/></font>
    <font><b/><sz val="14"/><color rgb="FFFFFFFF"/><name val="Segoe UI"/></font>
    <font><i/><sz val="9.5"/><color rgb="FFEBE3D5"/><name val="Segoe UI"/></font>
    <font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Segoe UI"/></font>
    <font><b/><sz val="10"/><color rgb="FF2C1E16"/><name val="Segoe UI"/></font>
    <font><b/><sz val="9.5"/><color rgb="FF137333"/><name val="Segoe UI"/></font>
    <font><b/><sz val="9.5"/><color rgb="FFB06000"/><name val="Segoe UI"/></font>
    <font><b/><sz val="9.5"/><color rgb="FFC5221F"/><name val="Segoe UI"/></font>
  </fonts>
  <fills count="9">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF2C1E16"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFC87D4B"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFAF7F2"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF2ECE4"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFE6F4EA"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFEF7E0"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFCE8E6"/></patternFill></fill>
  </fills>
  <borders count="3">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border>
      <left style="thin"><color rgb="FFE4D9CC"/></left>
      <right style="thin"><color rgb="FFE4D9CC"/></right>
      <top style="thin"><color rgb="FFE4D9CC"/></top>
      <bottom style="thin"><color rgb="FFE4D9CC"/></bottom>
    </border>
    <border>
      <left style="thin"><color rgb="FF2C1E16"/></left>
      <right style="thin"><color rgb="FF2C1E16"/></right>
      <top style="medium"><color rgb="FF2C1E16"/></top>
      <bottom style="double"><color rgb="FF2C1E16"/></bottom>
    </border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="24">
    <!-- 0: Body left -->
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left"/></xf>
    <!-- 1: Title -->
    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 2: Subtitle -->
    <xf numFmtId="0" fontId="2" fillId="2" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 3: Table Header Espresso -->
    <xf numFmtId="0" fontId="3" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center" wrapText="1"/></xf>
    <!-- 4: Table Header Caramel -->
    <xf numFmtId="0" fontId="3" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center" wrapText="1"/></xf>
    <!-- 5: Currency -->
    <xf numFmtId="164" fontId="0" fillId="0" borderId="1" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 6: Integer -->
    <xf numFmtId="165" fontId="0" fillId="0" borderId="1" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 7: Decimal -->
    <xf numFmtId="166" fontId="0" fillId="0" borderId="1" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 8: Percent -->
    <xf numFmtId="167" fontId="0" fillId="0" borderId="1" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 9: Zebra left -->
    <xf numFmtId="0" fontId="0" fillId="4" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left"/></xf>
    <!-- 10: Zebra Currency -->
    <xf numFmtId="164" fontId="0" fillId="4" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 11: Zebra Integer -->
    <xf numFmtId="165" fontId="0" fillId="4" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 12: Zebra Decimal -->
    <xf numFmtId="166" fontId="0" fillId="4" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 13: Zebra Percent -->
    <xf numFmtId="167" fontId="0" fillId="4" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 14: Total label -->
    <xf numFmtId="0" fontId="4" fillId="5" borderId="2" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left"/></xf>
    <!-- 15: Total Currency -->
    <xf numFmtId="164" fontId="4" fillId="5" borderId="2" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 16: Total Integer -->
    <xf numFmtId="165" fontId="4" fillId="5" borderId="2" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 17: Green status -->
    <xf numFmtId="0" fontId="5" fillId="6" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 18: Amber status -->
    <xf numFmtId="0" fontId="6" fillId="7" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 19: Red status -->
    <xf numFmtId="0" fontId="7" fillId="8" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 20: Body center -->
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 21: Zebra center -->
    <xf numFmtId="0" fontId="0" fillId="4" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 22: Bold label -->
    <xf numFmtId="0" fontId="4" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left"/></xf>
    <!-- 23: Total Percent -->
    <xf numFmtId="167" fontId="4" fillId="5" borderId="2" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
  </cellXfs>
</styleSheet>
XML;
    }

    private function buildSheetXml(array $sheet): string
    {
        $rows = $sheet['rows'];
        ksort($rows);

        // Compute auto-fit column widths from header & body rows (>= row 3)
        $maxCol = 1;
        $computedWidths = [];
        foreach ($rows as $rNum => $cols) {
            foreach ($cols as $cNum => $cell) {
                $maxCol = max($maxCol, $cNum);
                if ($rNum >= 3) {
                    $txt = is_bool($cell['v']) ? ($cell['v'] ? 'TRUE' : 'FALSE') : (string) ($cell['v'] ?? '');
                    if (is_numeric($cell['v'])) {
                        $txt = number_format((float) $cell['v'], 2) . '  ';
                    }
                    $len = min(48, max(10, mb_strlen($txt) + 4));
                    $computedWidths[$cNum] = max($computedWidths[$cNum] ?? 12.0, (float) $len);
                }
            }
        }
        foreach ($sheet['colWidths'] as $cNum => $w) {
            $computedWidths[$cNum] = $w;
        }

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $xml .= '<sheetPr><tabColor rgb="FF' . $sheet['tabColor'] . '"/></sheetPr>';

        $xml .= '<sheetViews><sheetView workbookViewId="0">';
        if ($sheet['freezeRow'] > 0) {
            $topLeft = 'A' . ($sheet['freezeRow'] + 1);
            $xml .= '<pane ySplit="' . $sheet['freezeRow'] . '" topLeftCell="' . $topLeft . '" activePane="bottomLeft" state="frozen"/>';
        }
        $xml .= '</sheetView></sheetViews>';

        if (!empty($computedWidths)) {
            ksort($computedWidths);
            $xml .= '<cols>';
            foreach ($computedWidths as $cNum => $w) {
                $xml .= '<col min="' . $cNum . '" max="' . $cNum . '" width="' . round($w, 1) . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }

        $xml .= '<sheetData>';
        foreach ($rows as $rNum => $cols) {
            ksort($cols);
            $ht = $sheet['rowHeights'][$rNum] ?? 20;
            $xml .= '<row r="' . $rNum . '" ht="' . $ht . '" customHeight="1">';
            foreach ($cols as $cNum => $cell) {
                $ref = self::colLetter($cNum) . $rNum;
                $s = (int) $cell['s'];
                $v = $cell['v'];
                if ($v === null || $v === '') {
                    $xml .= '<c r="' . $ref . '" s="' . $s . '"/>';
                } elseif (is_int($v) || is_float($v)) {
                    $numVal = is_finite((float) $v) ? (string) $v : '0';
                    $xml .= '<c r="' . $ref . '" s="' . $s . '"><v>' . $numVal . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" t="inlineStr" s="' . $s . '"><is><t xml:space="preserve">' . self::cleanXmlText((string) $v) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';

        if (!empty($sheet['autoFilter'])) {
            $xml .= '<autoFilter ref="' . $sheet['autoFilter'] . '"/>';
        }

        if (!empty($sheet['merges'])) {
            $xml .= '<mergeCells count="' . count($sheet['merges']) . '">';
            foreach ($sheet['merges'] as $m) {
                $xml .= '<mergeCell ref="' . $m . '"/>';
            }
            $xml .= '</mergeCells>';
        }

        $xml .= '</worksheet>';
        return $xml;
    }
}

/**
 * Generates an aligned Multi-Sheet Sales Report Excel Workbook (.xlsx).
 */
function cafeflow_export_sales_xlsx(PDO $pdo, string $outputPath, array $opts): void
{
    $tz = new DateTimeZone('Asia/Manila');
    $nowStr = (new DateTimeImmutable('now', $tz))->format('M j, Y g:i A');

    $payFilter = strtolower(trim((string) ($opts['payment_method'] ?? 'all')));
    if (!in_array($payFilter, ['all', 'cash', 'gcash'], true)) {
        $payFilter = 'all';
    }
    $catFilter = strtolower(trim((string) ($opts['category'] ?? 'all')));
    if (!in_array($catFilter, ['all', 'drinks', 'snacks'], true)) {
        $catFilter = 'all';
    }

    $tTsCol = 't.' . db_qi($pdo, 'timestamp');

    if (!empty($opts['all'])) {
        $whereT = 'WHERE 1=1';
        $whereW = 'WHERE 1=1';
        $params = [];
        $periodLabel = 'All Available Transactions';
        $scanStartStr = '2000-01-01 00:00:00';
        $scanEndStr = '2100-01-01 00:00:00';
    } elseif (!empty($opts['start']) && !empty($opts['end'])) {
        $endExcl = (new DateTimeImmutable($opts['end'], $tz))->modify('+1 day')->format('Y-m-d 00:00:00');
        $whereT = "WHERE {$tTsCol} >= :start AND {$tTsCol} < :end";
        $whereW = 'WHERE wl.wasted_at >= :start AND wl.wasted_at < :end';
        $params = [':start' => $opts['start'] . ' 00:00:00', ':end' => $endExcl];
        $periodLabel = "{$opts['start']} to {$opts['end']}";
        $scanStartStr = $params[':start'];
        $scanEndStr = $params[':end'];
    } else {
        $d = $opts['date'] ?? (new DateTimeImmutable('today', $tz))->format('Y-m-d');
        $endExcl = (new DateTimeImmutable($d, $tz))->modify('+1 day')->format('Y-m-d 00:00:00');
        $whereT = "WHERE {$tTsCol} >= :start AND {$tTsCol} < :end";
        $whereW = 'WHERE wl.wasted_at >= :start AND wl.wasted_at < :end';
        $params = [':start' => $d . ' 00:00:00', ':end' => $endExcl];
        $periodLabel = $d;
        $scanStartStr = $params[':start'];
        $scanEndStr = $params[':end'];
    }

    $scopeBits = [];
    if ($payFilter !== 'all') {
        $scopeBits[] = 'Payment: ' . ($payFilter === 'cash' ? 'Cash' : 'GCash');
    }
    if ($catFilter !== 'all') {
        $scopeBits[] = 'Category: ' . ucfirst($catFilter);
    }
    $scopeSuffix = !empty($scopeBits) ? (' | ' . implode(' · ', $scopeBits)) : '';
    $periodSubtitle = $periodLabel . $scopeSuffix;

    // 1. Unified Scoped Metrics (aligned 100% with Sales Report KPIs & Analytics v2)
    $scan = cf_report_scan_window($pdo, $scanStartStr, $scanEndStr, 'daily', $payFilter, $catFilter, '');
    $sum = [
        'completed_orders' => (int) ($scan['orders'] ?? 0),
        'completed_sales'  => (float) ($scan['revenue'] ?? 0.0),
        'cash_sales'       => (float) ($scan['cash'] ?? 0.0),
        'gcash_sales'      => (float) ($scan['gcash'] ?? 0.0),
        'pending_orders'   => (int) ($scan['status_counts']['pending'] ?? 0),
        'cancelled_orders' => (int) ($scan['status_counts']['cancelled'] ?? 0),
        'voided_orders'    => (int) ($scan['status_counts']['voided'] ?? 0),
        'total_discounts'  => (float) ($scan['discount'] ?? 0.0),
    ];

    $lostParams = $params;
    $lostPaySql = $payFilter === 'cash' ? " AND t.payment_method = 'Cash'" : ($payFilter === 'gcash' ? " AND t.payment_method = 'GCash'" : '');
    $lostStmt = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN t.status IN ('Cancelled','Voided') THEN t.total_amount ELSE 0 END), 0) AS lost_order_rev
          FROM transactions t
          {$whereT}{$lostPaySql}
    ");
    $lostStmt->execute($lostParams);
    $sum['lost_order_rev'] = (float) ($lostStmt->fetchColumn() ?: 0.0);

    // Cancelled/voided counts by date for Sheet 2 alignment
    $txDateExpr = db_date_expr($pdo, $tTsCol);
    $cvStmt = $pdo->prepare("
        SELECT {$txDateExpr} AS tx_date,
               COUNT(CASE WHEN t.status IN ('Cancelled','Voided') THEN 1 END) AS cancelled_voided
          FROM transactions t
          {$whereT}{$lostPaySql}
         GROUP BY {$txDateExpr}
    ");
    $cvStmt->execute($lostParams);
    $cvByDay = [];
    foreach ($cvStmt->fetchAll(PDO::FETCH_ASSOC) as $cvRow) {
        $cvByDay[(string) $cvRow['tx_date']] = (int) $cvRow['cancelled_voided'];
    }

    $dailyRows = [];
    $allDayKeys = array_unique(array_merge(array_keys($scan['day_stats'] ?? []), array_keys($cvByDay)));
    sort($allDayKeys);
    foreach ($allDayKeys as $dKey) {
        $dStat = $scan['day_stats'][$dKey] ?? null;
        $dailyRows[] = [
            'tx_date'          => $dKey,
            'orders'           => $dStat ? (int) $dStat['orders'] : 0,
            'sales'            => $dStat ? round($dStat['net_cents'] / 100.0, 2) : 0.0,
            'cash_sales'       => $dStat ? round($dStat['cash_cents'] / 100.0, 2) : 0.0,
            'gcash_sales'      => $dStat ? round($dStat['gcash_cents'] / 100.0, 2) : 0.0,
            'cancelled_voided' => $cvByDay[$dKey] ?? 0,
        ];
    }

    $prodRows = [];
    foreach (($scan['products'] ?? []) as $pr) {
        $prodRows[] = [
            'product_name' => (string) $pr['name'],
            'category'     => (string) $pr['category'],
            'macro_type'   => ($pr['macro_category'] === 'drinks') ? 'Drinks' : 'Snacks',
            'units_sold'   => (int) $pr['units'],
            'gross_rev'    => (float) $pr['revenue'],
        ];
    }

    // Itemized ledger (filtered by active payment_method and category when selected)
    $ledgPaySql = $payFilter === 'cash' ? " AND t.payment_method = 'Cash'" : ($payFilter === 'gcash' ? " AND t.payment_method = 'GCash'" : '');
    $catSqlExpr = cf_analytics_macro_category_sql("COALESCE(mp.category, 'Other')");
    $ledgCatSql = '';
    if ($catFilter === 'drinks') {
        $ledgCatSql = " AND ({$catSqlExpr}) = 'drinks'";
    } elseif ($catFilter === 'snacks') {
        $ledgCatSql = " AND ({$catSqlExpr}) = 'snacks'";
    }

    $ledgStmt = $pdo->prepare("
        SELECT t.transaction_id, {$tTsCol} AS timestamp, t.status, t.payment_method, t.reference_number,
               t.discount_type, t.discount, t.tax, t.total_amount, t.is_mock,
               COALESCE(u.full_name, u.username, 'System') AS cashier_name,
               COALESCE(mp.name, ti.product_name, 'Item') AS product_name,
               COALESCE(ti.size_label, 'Regular') AS size_label,
               ti.quantity, ti.unit_price
          FROM transactions t
          JOIN transaction_items ti ON ti.transaction_id = t.transaction_id
          LEFT JOIN users u ON u.user_id = t.cashier_user_id
          LEFT JOIN menu_products mp ON mp.product_id = ti.product_id
          {$whereT}{$ledgPaySql}{$ledgCatSql}
         ORDER BY {$tTsCol} DESC, t.transaction_id DESC, ti.id ASC
    ");
    $ledgStmt->execute($params);
    $ledgerRows = $ledgStmt->fetchAll(PDO::FETCH_ASSOC);

    // Inventory snapshot
    $invRows = $pdo->query("
        SELECT item_id, name, current_stock, unit_measure, restock_threshold, is_active
          FROM inventory
         WHERE is_active = 1
         ORDER BY CASE WHEN current_stock <= 0 THEN 0 WHEN current_stock <= restock_threshold THEN 1 ELSE 2 END ASC, name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Waste rows
    $wasteStmt = $pdo->prepare("
        SELECT wl.waste_id, wl.wasted_at, wl.reason, wl.transaction_id,
               wl.item_name, wl.amount_wasted, wl.unit, wl.estimated_cost_php,
               t.total_amount AS order_total
          FROM waste_log wl
          LEFT JOIN transactions t ON t.transaction_id = wl.transaction_id
          $whereW
         ORDER BY wl.wasted_at DESC, wl.waste_id DESC
    ");
    $wasteStmt->execute($params);
    $wasteRows = $wasteStmt->fetchAll(PDO::FETCH_ASSOC);

    $wb = new XlsxWorkbookBuilder();

    // ---------------- SHEET 1: Executive Summary ----------------
    $s1 = $wb->addSheet('Executive Summary', '2C1E16', 4);
    $wb->addBanner($s1, 4, 'DK CAFE · EXECUTIVE SALES & OPERATIONS SUMMARY', "Period: {$periodSubtitle} | Exported: {$nowStr} | 0% Non-VAT");
    $wb->addRow($s1, 4, ['Metric / KPI', 'Value', 'Share / Detail', 'Operational Notes'], [
        XlsxWorkbookBuilder::STYLE_TH, XlsxWorkbookBuilder::STYLE_TH, XlsxWorkbookBuilder::STYLE_TH, XlsxWorkbookBuilder::STYLE_TH
    ]);
    $compSales = (float) ($sum['completed_sales'] ?? 0);
    $compOrders = (int) ($sum['completed_orders'] ?? 0);
    $aov = $compOrders > 0 ? round($compSales / $compOrders, 2) : 0.0;
    $cashSales = (float) ($sum['cash_sales'] ?? 0);
    $gcashSales = (float) ($sum['gcash_sales'] ?? 0);
    $wasteMatCost = (float) array_sum(array_column($wasteRows, 'estimated_cost_php'));

    $kpiTable = [
        ['Completed Gross Sales', $compSales, $compOrders . ' completed orders', '0% Non-VAT pricing model', XlsxWorkbookBuilder::STYLE_TOTAL_CURR],
        ['Average Order Value (AOV)', $aov, $compOrders > 0 ? 'Gross / Completed Orders' : 'No completed sales', 'Ticket size benchmark', XlsxWorkbookBuilder::STYLE_CURRENCY],
        ['Cash Payments', $cashSales, $compSales > 0 ? round($cashSales / $compSales, 4) : 0.0, 'Register drawer receipts', XlsxWorkbookBuilder::STYLE_CURRENCY],
        ['GCash Digital Payments', $gcashSales, $compSales > 0 ? round($gcashSales / $compSales, 4) : 0.0, 'Ref-verified digital tender', XlsxWorkbookBuilder::STYLE_CURRENCY],
        ['Total Discounts Applied', (float) ($sum['total_discounts'] ?? 0), 'Senior / PWD (20%) & Promo', 'Deducted from gross subtotal', XlsxWorkbookBuilder::STYLE_CURRENCY],
        ['Pending Queue Orders', (int) ($sum['pending_orders'] ?? 0), 'Open kitchen tickets', 'Awaiting barista completion', XlsxWorkbookBuilder::STYLE_INT],
        ['Cancelled / Voided Orders', (int) ($sum['cancelled_orders'] ?? 0) + (int) ($sum['voided_orders'] ?? 0), 'Cancelled: ' . (int) ($sum['cancelled_orders'] ?? 0) . ' · Voided: ' . (int) ($sum['voided_orders'] ?? 0), 'Lost order value: ₱' . number_format((float) ($sum['lost_order_rev'] ?? 0), 2), XlsxWorkbookBuilder::STYLE_INT],
        ['Logged Waste Material Cost', $wasteMatCost, count($wasteRows) . ' waste events', 'Spoilage & prepared void wastage', XlsxWorkbookBuilder::STYLE_CURRENCY],
    ];
    $r = 5;
    foreach ($kpiTable as $idx => [$lbl, $val, $det, $note, $valStyle]) {
        $z = ($idx % 2 === 1);
        $lblS = $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY;
        $detS = is_float($det) ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_PCT : XlsxWorkbookBuilder::STYLE_PCT) : $lblS;
        $wb->addRow($s1, $r++, [$lbl, $val, $det, $note], [$lblS, $valStyle, $detS, $lblS]);
    }

    $drinksUnits = 0; $drinksRev = 0.0; $snacksUnits = 0; $snacksRev = 0.0;
    foreach ($prodRows as $pr) {
        if ($pr['macro_type'] === 'Drinks') {
            $drinksUnits += (int) $pr['units_sold'];
            $drinksRev += (float) $pr['gross_rev'];
        } else {
            $snacksUnits += (int) $pr['units_sold'];
            $snacksRev += (float) $pr['gross_rev'];
        }
    }
    $totProdRev = $drinksRev + $snacksRev;
    $r += 1;
    $wb->addRow($s1, $r++, ['Category Mix', 'Units Sold', 'Gross Revenue', 'Share %'], [
        XlsxWorkbookBuilder::STYLE_TH_CARAMEL, XlsxWorkbookBuilder::STYLE_TH_CARAMEL, XlsxWorkbookBuilder::STYLE_TH_CARAMEL, XlsxWorkbookBuilder::STYLE_TH_CARAMEL
    ]);
    $wb->addRow($s1, $r++, ['Drinks (Coffee, Milk Tea, Fruit Tea, Milk Series)', $drinksUnits, $drinksRev, $totProdRev > 0 ? round($drinksRev / $totProdRev, 4) : 0.0], [
        XlsxWorkbookBuilder::STYLE_BODY, XlsxWorkbookBuilder::STYLE_INT, XlsxWorkbookBuilder::STYLE_CURRENCY, XlsxWorkbookBuilder::STYLE_PCT
    ]);
    $wb->addRow($s1, $r++, ['Snacks (Croffles, Sandwiches, Pastries)', $snacksUnits, $snacksRev, $totProdRev > 0 ? round($snacksRev / $totProdRev, 4) : 0.0], [
        XlsxWorkbookBuilder::STYLE_ZEBRA, XlsxWorkbookBuilder::STYLE_ZEBRA_INT, XlsxWorkbookBuilder::STYLE_ZEBRA_CURR, XlsxWorkbookBuilder::STYLE_ZEBRA_PCT
    ]);
    $wb->setColWidths($s1, [1 => 36, 2 => 20, 3 => 28, 4 => 34]);

    // ---------------- SHEET 2: Daily Sales Trend ----------------
    $s2 = $wb->addSheet('Daily Sales Trend', 'C87D4B', 4);
    $wb->addBanner($s2, 7, 'DK CAFE · DAILY SALES PROGRESSION', "Period: {$periodSubtitle}");
    $wb->addRow($s2, 4, ['Date', 'Completed Orders', 'Gross Sales (₱)', 'Cash (₱)', 'GCash (₱)', 'Avg Ticket (₱)', 'Cancelled / Voided'], array_fill(0, 7, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    $sumOrd = 0; $sumS = 0.0; $sumC = 0.0; $sumG = 0.0; $sumCV = 0;
    foreach ($dailyRows as $idx => $dr) {
        $z = ($idx % 2 === 1);
        $o = (int) $dr['orders'];
        $sv = (float) $dr['sales'];
        $cv = (float) $dr['cash_sales'];
        $gv = (float) $dr['gcash_sales'];
        $cvCnt = (int) $dr['cancelled_voided'];
        $dAov = $o > 0 ? round($sv / $o, 2) : 0.0;
        $sumOrd += $o; $sumS += $sv; $sumC += $cv; $sumG += $gv; $sumCV += $cvCnt;
        $wb->addRow($s2, $r++, [$dr['tx_date'], $o, $sv, $cv, $gv, $dAov, $cvCnt], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT,
        ]);
    }
    $wb->addRow($s2, $r, ['TOTAL', $sumOrd, round($sumS, 2), round($sumC, 2), round($sumG, 2), $sumOrd > 0 ? round($sumS / $sumOrd, 2) : 0.0, $sumCV], [
        XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL_INT, XlsxWorkbookBuilder::STYLE_TOTAL_CURR,
        XlsxWorkbookBuilder::STYLE_TOTAL_CURR, XlsxWorkbookBuilder::STYLE_TOTAL_CURR, XlsxWorkbookBuilder::STYLE_TOTAL_CURR, XlsxWorkbookBuilder::STYLE_TOTAL_INT
    ]);
    if ($r > 5) $wb->setAutoFilter($s2, 'A4:G' . ($r - 1));
    $wb->setColWidths($s2, [1 => 15, 2 => 18, 3 => 18, 4 => 16, 5 => 16, 6 => 16, 7 => 18]);

    // ---------------- SHEET 3: Product Performance ----------------
    $s3 = $wb->addSheet('Product Performance', '2E7D5B', 4);
    $wb->addBanner($s3, 8, 'DK CAFE · PRODUCT SALES & DEMAND PERFORMANCE', "Period: {$periodSubtitle}");
    $wb->addRow($s3, 4, ['Rank', 'Product Name', 'Category', 'Segment', 'Units Sold', 'Avg Unit Price (₱)', 'Gross Revenue (₱)', 'Revenue Share %'], array_fill(0, 8, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    $totU = 0; $totPR = 0.0;
    foreach ($prodRows as $idx => $pr) {
        $z = ($idx % 2 === 1);
        $u = (int) $pr['units_sold'];
        $rev = (float) $pr['gross_rev'];
        $totU += $u;
        $totPR += $rev;
        $avgU = $u > 0 ? round($rev / $u, 2) : 0.0;
        $shr = $totProdRev > 0 ? round($rev / $totProdRev, 4) : 0.0;
        $wb->addRow($s3, $r++, [$idx + 1, $pr['product_name'], $pr['category'], $pr['macro_type'], $u, $avgU, $rev, $shr], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_PCT : XlsxWorkbookBuilder::STYLE_PCT,
        ]);
    }
    $wb->addRow($s3, $r, ['', 'TOTAL MENU SALES', '', '', $totU, '', round($totPR, 2), $totPR > 0 ? 1.0 : 0.0], [
        XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL,
        XlsxWorkbookBuilder::STYLE_TOTAL_INT, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL_CURR, XlsxWorkbookBuilder::STYLE_TOTAL_PCT
    ]);
    if ($r > 5) $wb->setAutoFilter($s3, 'A4:H' . ($r - 1));
    $wb->setColWidths($s3, [1 => 8, 2 => 32, 3 => 22, 4 => 12, 5 => 14, 6 => 18, 7 => 18, 8 => 16]);

    // ---------------- SHEET 4: Itemized Sales Ledger ----------------
    $s4 = $wb->addSheet('Itemized Sales Ledger', '7B5EA7', 4);
    $wb->addBanner($s4, 15, 'DK CAFE · ITEMIZED POS TRANSACTION LEDGER', "Period: {$periodSubtitle} | " . count($ledgerRows) . ' Line Items');
    $wb->addRow($s4, 4, [
        'Receipt No', 'Timestamp', 'Status', 'Cashier', 'Payment', 'Reference No',
        'Product', 'Cup Size', 'Qty', 'Unit Price (₱)', 'Line Total (₱)',
        'Discount Type', 'Order Discount (₱)', 'Receipt Total (₱)', 'Source'
    ], array_fill(0, 15, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    foreach ($ledgerRows as $idx => $lr) {
        $z = ($idx % 2 === 1);
        $lineTotal = round((int) $lr['quantity'] * (float) $lr['unit_price'], 2);
        $st = (string) $lr['status'];
        $stStyle = $st === 'Completed' ? XlsxWorkbookBuilder::STYLE_BADGE_GREEN
            : ($st === 'Pending' ? XlsxWorkbookBuilder::STYLE_BADGE_AMBER : XlsxWorkbookBuilder::STYLE_BADGE_RED);
        $wb->addRow($s4, $r++, [
            sprintf('#%05d', (int) $lr['transaction_id']),
            $lr['timestamp'],
            $st,
            $lr['cashier_name'],
            $lr['payment_method'],
            $lr['reference_number'] ?: '—',
            $lr['product_name'],
            $lr['size_label'],
            (int) $lr['quantity'],
            (float) $lr['unit_price'],
            $lineTotal,
            $lr['discount_type'] ?: 'none',
            (float) ($lr['discount'] ?? 0),
            (float) $lr['total_amount'],
            'POS Order',
        ], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $stStyle,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
        ]);
    }
    if ($r > 5) $wb->setAutoFilter($s4, 'A4:O' . ($r - 1));
    $wb->setColWidths($s4, [1 => 12, 2 => 20, 3 => 13, 4 => 18, 5 => 10, 6 => 16, 7 => 26, 8 => 14, 9 => 8, 10 => 14, 11 => 14, 12 => 14, 13 => 16, 14 => 16, 15 => 14]);

    // ---------------- SHEET 5: Raw Inventory Stock ----------------
    $s5 = $wb->addSheet('Raw Inventory Stock', '2C1E16', 4);
    $wb->addBanner($s5, 6, 'DK CAFE · RAW SUPPLIES INVENTORY HEALTH', count($invRows) . " Active Supplies | Snapshot: {$nowStr}");
    $wb->addRow($s5, 4, ['ID', 'Supply Item', 'Current Stock', 'Unit', 'Alert Threshold', 'Stock Status'], array_fill(0, 6, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    foreach ($invRows as $idx => $inv) {
        $z = ($idx % 2 === 1);
        $stk = (float) $inv['current_stock'];
        $thr = (float) $inv['restock_threshold'];
        if ($stk <= 0) {
            $stLabel = 'OUT OF STOCK'; $stStyle = XlsxWorkbookBuilder::STYLE_BADGE_RED;
        } elseif ($stk <= $thr) {
            $stLabel = 'LOW STOCK'; $stStyle = XlsxWorkbookBuilder::STYLE_BADGE_AMBER;
        } else {
            $stLabel = 'HEALTHY'; $stStyle = XlsxWorkbookBuilder::STYLE_BADGE_GREEN;
        }
        $wb->addRow($s5, $r++, ['#' . $inv['item_id'], $inv['name'], $stk, $inv['unit_measure'], $thr, $stLabel], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $stStyle,
        ]);
    }
    if ($r > 5) $wb->setAutoFilter($s5, 'A4:F' . ($r - 1));
    $wb->setColWidths($s5, [1 => 10, 2 => 30, 3 => 16, 4 => 10, 5 => 16, 6 => 16]);

    // ---------------- SHEET 6: Waste & Loss Audit ----------------
    $s6 = $wb->addSheet('Waste & Loss Audit', 'C93B3B', 4);
    $wb->addBanner($s6, 8, 'DK CAFE · WASTE & SPOILAGE LOSS AUDIT', "Store-Wide Period: {$periodLabel} | " . count($wasteRows) . ' Recorded Events');
    $wb->addRow($s6, 4, ['Waste ID', 'Recorded At', 'Transaction Ref', 'Reason', 'Supply Item', 'Quantity Wasted', 'Unit', 'Est. Material Cost (₱)'], array_fill(0, 8, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    $totWC = 0.0;
    foreach ($wasteRows as $idx => $wr) {
        $z = ($idx % 2 === 1);
        $wc = (float) ($wr['estimated_cost_php'] ?? 0);
        $totWC += $wc;
        $wb->addRow($s6, $r++, [
            '#' . $wr['waste_id'],
            $wr['wasted_at'],
            !empty($wr['transaction_id']) ? sprintf('#%05d', (int) $wr['transaction_id']) : 'Manual',
            $wr['reason'],
            $wr['item_name'],
            (float) $wr['amount_wasted'],
            $wr['unit'],
            $wc,
        ], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
        ]);
    }
    $wb->addRow($s6, $r, ['TOTAL', '', '', '', count($wasteRows) . ' events', '', '', round($totWC, 2)], [
        XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL,
        XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL_CURR
    ]);
    if ($r > 5) $wb->setAutoFilter($s6, 'A4:H' . ($r - 1));
    $wb->setColWidths($s6, [1 => 11, 2 => 20, 3 => 15, 4 => 28, 5 => 24, 6 => 16, 7 => 10, 8 => 20]);

    $wb->save($outputPath);
}

/**
 * Generates an aligned Multi-Sheet Predictive Analytics Excel Workbook (.xlsx).
 */
function cafeflow_export_predictive_xlsx(PDO $pdo, string $outputPath, string $mode, array $params): void
{
    $report = predictive_generate_report($pdo, $mode, $params);
    $period = $report['period'] ?? [];
    $salesF = $report['sales_forecast'] ?? [];
    $eval   = $report['model_evaluation'] ?? [];
    $peak   = $report['peak_demand'] ?? [];
    $prods  = $report['products_sold'] ?? [];
    $mats   = $report['materials_consumed'] ?? [];
    $season = $report['season_info'] ?? [];

    $predCat = strtolower(trim((string) ($params['category'] ?? 'all')));
    if (!in_array($predCat, ['all', 'drinks', 'snacks'], true)) {
        $predCat = 'all';
    }
    if ($predCat !== 'all') {
        $scoped = predictive_v2_scope_products_and_materials($prods, $mats, $predCat);
        $prods = $scoped['products'];
        $mats  = $scoped['materials'];
    }
    $catScopeNote = $predCat !== 'all' ? (' | Scope: ' . ucfirst($predCat) . ' Only') : '';

    $wb = new XlsxWorkbookBuilder();

    // ---------------- SHEET 1: Forecast Summary ----------------
    $s1 = $wb->addSheet('Forecast Summary', '2C1E16', 4);
    $wb->addBanner($s1, 4, 'DK CAFE · PREDICTIVE DEMAND FORECAST SUMMARY', ($period['label'] ?? $mode) . ' | Generated: ' . ($report['generated_at'] ?? ''));
    $wb->addRow($s1, 4, ['Forecast Metric', 'Value', 'Comparison / Benchmark', 'Model Details'], array_fill(0, 4, XlsxWorkbookBuilder::STYLE_TH));

    $actSales = $salesF['actual_sales'] ?? null;
    $expToDate = $salesF['expected_to_date'] ?? null;
    $varAmt = $salesF['variance_amount'] ?? null;
    $varPct = $salesF['variance_pct'] ?? null;

    $summaryRows = [
        ['Forecasting Horizon', (string) ($period['label'] ?? $mode), ($period['start_date'] ?? '') . ' to ' . ($period['end_date'] ?? ''), ((int) ($period['days_count'] ?? 1)) . ' day(s)', XlsxWorkbookBuilder::STYLE_BODY],
        ['Algorithm & Calibration', (string) ($eval['algorithm'] ?? ''), ((int) ($eval['training_days'] ?? 0)) . ' operating days base', 'Grand Daily Mean: ₱' . number_format((float) ($eval['grand_daily_mean'] ?? 0), 2), XlsxWorkbookBuilder::STYLE_BODY],
        ['Hold-Out Validation Accuracy', ((float) ($eval['accuracy_pct'] ?? 0)) / 100.0, 'WAPE: ' . ($eval['wape_pct'] ?? 0) . '%', '30-day walk-forward MAE: ₱' . number_format((float) ($eval['mae'] ?? 0), 2), XlsxWorkbookBuilder::STYLE_PCT],
        ['Seasonality Drivers', '+' . ($eval['payday_lift_pct'] ?? 0) . '% Quincena Payday Lift', '+' . ($eval['weekend_surge_pct'] ?? 0) . '% Weekend Surge', ($season['name'] ?? '') . ' (' . ($season['tag'] ?? '') . ')', XlsxWorkbookBuilder::STYLE_BODY],
        ['Expected Sales Revenue', (float) ($salesF['expected_sales'] ?? 0), ($salesF['expected_orders'] ?? 0) . ' projected orders', 'Expected AOV: ₱' . number_format((float) ($salesF['expected_aov'] ?? 0), 2), XlsxWorkbookBuilder::STYLE_TOTAL_CURR],
        ['Expected Sales To Date', $expToDate !== null ? (float) $expToDate : 'Future / Unrecorded', 'Elapsed period expectation', 'Apples-to-apples variance baseline', $expToDate !== null ? XlsxWorkbookBuilder::STYLE_CURRENCY : XlsxWorkbookBuilder::STYLE_BODY],
        ['Actual Recorded Sales', $actSales !== null ? (float) $actSales : 'Pending Trading', ($salesF['actual_orders'] ?? '—') . ' completed orders', $varAmt !== null ? (($varAmt >= 0 ? '+' : '') . '₱' . number_format((float) $varAmt, 2) . " ({$varPct}%)") : 'Future horizon', $actSales !== null ? XlsxWorkbookBuilder::STYLE_CURRENCY : XlsxWorkbookBuilder::STYLE_BODY],
        ['Peak Rush Hour', (string) ($peak['peak_hour']['label'] ?? '—'), (float) ($peak['peak_hour']['expected_sales'] ?? 0), !empty($peak['peak_hour']['expected_orders']) ? '~' . $peak['peak_hour']['expected_orders'] . ' orders' : '', XlsxWorkbookBuilder::STYLE_BODY],
        ['Peak Operating Day', (string) ($peak['peak_day']['label'] ?? '—'), (float) ($peak['peak_day']['expected_sales'] ?? 0), isset($peak['peak_day']['actual_sales']) && $peak['peak_day']['actual_sales'] !== null ? 'Actual: ₱' . number_format((float) $peak['peak_day']['actual_sales'], 2) : 'Projected peak day', XlsxWorkbookBuilder::STYLE_BODY],
        ['Peak Seasonal Month', (string) ($peak['peak_month']['month_name'] ?? '—'), (float) ($peak['peak_month']['expected_sales'] ?? 0), isset($peak['peak_month']['actual_sales']) && $peak['peak_month']['actual_sales'] !== null ? 'Actual: ₱' . number_format((float) $peak['peak_month']['actual_sales'], 2) : 'Projected seasonal peak', XlsxWorkbookBuilder::STYLE_BODY],
    ];
    $r = 5;
    foreach ($summaryRows as $idx => [$mLbl, $mVal, $mCmp, $mDet, $mStyle]) {
        $z = ($idx % 2 === 1);
        $cmpS = is_float($mCmp) ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY);
        $txtS = $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY;
        $wb->addRow($s1, $r++, [$mLbl, $mVal, $mCmp, $mDet], [$txtS, $mStyle, $cmpS, $txtS]);
    }
    $matSum = $mats['summary'] ?? [];
    $r += 1;
    $wb->addRow($s1, $r++, ['Key Ingredient Totals', 'Projected Burn', 'Packaging & Alerts', 'Count / Value'], array_fill(0, 4, XlsxWorkbookBuilder::STYLE_TH_CARAMEL));
    $wb->addRow($s1, $r++, ['Espresso Beans (g)', (float) ($matSum['total_beans_g'] ?? 0), 'Paper Cups (pcs)', (int) ($matSum['total_cups_pcs'] ?? 0)], [XlsxWorkbookBuilder::STYLE_BODY, XlsxWorkbookBuilder::STYLE_DEC, XlsxWorkbookBuilder::STYLE_BODY, XlsxWorkbookBuilder::STYLE_INT]);
    $wb->addRow($s1, $r++, ['Milk & Dairy (ml)', (float) ($matSum['total_milk_ml'] ?? 0), 'Lids & Straws (pcs)', (int) ($matSum['total_lids_pcs'] ?? 0) + (int) ($matSum['total_straws_pcs'] ?? 0)], [XlsxWorkbookBuilder::STYLE_ZEBRA, XlsxWorkbookBuilder::STYLE_ZEBRA_DEC, XlsxWorkbookBuilder::STYLE_ZEBRA, XlsxWorkbookBuilder::STYLE_ZEBRA_INT]);
    $wb->addRow($s1, $r++, ['Critical Stock Items (<7d)', (int) ($matSum['critical_items_count'] ?? 0), 'Low Stock Items (7-14d)', (int) ($matSum['low_stock_count'] ?? 0)], [XlsxWorkbookBuilder::STYLE_BODY, XlsxWorkbookBuilder::STYLE_INT, XlsxWorkbookBuilder::STYLE_BODY, XlsxWorkbookBuilder::STYLE_INT]);
    $wb->setColWidths($s1, [1 => 30, 2 => 32, 3 => 28, 4 => 36]);

    // ---------------- SHEET 2: Period Trajectory ----------------
    $s2 = $wb->addSheet('Period Trajectory', 'C87D4B', 4);
    $wb->addBanner($s2, 7, 'DK CAFE · EXPECTED VS. ACTUAL DEMAND TRAJECTORY', ($period['label'] ?? $mode));
    $wb->addRow($s2, 4, ['Period Label', 'Expected Sales (₱)', 'Actual Sales (₱)', 'Variance (₱)', 'Expected Orders', 'Actual Orders', 'Trading Status'], array_fill(0, 7, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    foreach (($salesF['chart_points'] ?? []) as $idx => $pt) {
        $z = ($idx % 2 === 1);
        $expV = (float) ($pt['expected'] ?? 0);
        $actV = $pt['actual'] ?? null;
        $varV = ($actV !== null) ? round((float) $actV - $expV, 2) : null;
        $statusTxt = !empty($pt['is_closed']) ? 'Store Closed' : ($actV !== null ? 'Recorded' : 'Pending / Future');
        $stStyle = !empty($pt['is_closed']) ? XlsxWorkbookBuilder::STYLE_BADGE_AMBER
            : ($actV !== null ? XlsxWorkbookBuilder::STYLE_BADGE_GREEN : XlsxWorkbookBuilder::STYLE_ZEBRA_CTR);
        $wb->addRow($s2, $r++, [
            (string) ($pt['label'] ?? ''),
            $expV,
            $actV !== null ? (float) $actV : '—',
            $varV !== null ? $varV : '—',
            (int) ($pt['expected_orders'] ?? 0),
            isset($pt['actual_orders']) && $pt['actual_orders'] !== null ? (int) $pt['actual_orders'] : '—',
            $statusTxt,
        ], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $actV !== null ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER),
            $varV !== null ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER),
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT,
            isset($pt['actual_orders']) && $pt['actual_orders'] !== null ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER),
            $stStyle,
        ]);
    }
    if ($r > 5) $wb->setAutoFilter($s2, 'A4:G' . ($r - 1));
    $wb->setColWidths($s2, [1 => 20, 2 => 18, 3 => 18, 4 => 16, 5 => 16, 6 => 16, 7 => 18]);

    // ---------------- SHEET 3: Product Demand ----------------
    $s3 = $wb->addSheet('Product Demand', '2E7D5B', 4);
    $wb->addBanner($s3, 9, 'DK CAFE · PRODUCT DEMAND APPORTIONMENT & UNIT PROJECTIONS', ($period['label'] ?? $mode) . $catScopeNote . ' | Expected Units: ' . ($prods['total_expected_units'] ?? 0));
    $wb->addRow($s3, 4, ['Rank', 'Product Name', 'Category', 'Unit Price (₱)', 'Expected Units', 'Projected Revenue (₱)', 'Demand Share %', 'Actual Sold Units', 'Actual Revenue (₱)'], array_fill(0, 9, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    $sumExpU = 0; $sumExpR = 0.0; $sumActU = 0; $sumActR = 0.0; $hasActP = ($prods['total_actual_units'] !== null);
    foreach (($prods['items'] ?? []) as $idx => $p) {
        $z = ($idx % 2 === 1);
        $eu = (int) ($p['expected_units'] ?? 0);
        $er = (float) ($p['expected_revenue'] ?? 0);
        $au = $p['actual_units'] ?? null;
        $ar = $p['actual_revenue'] ?? null;
        $sumExpU += $eu; $sumExpR += $er;
        if ($au !== null) $sumActU += (int) $au;
        if ($ar !== null) $sumActR += (float) $ar;
        $wb->addRow($s3, $r++, [
            (int) ($p['rank'] ?? ($idx + 1)),
            (string) ($p['name'] ?? ''),
            (string) ($p['category'] ?? ''),
            (float) ($p['unit_price'] ?? 0),
            $eu,
            $er,
            ((float) ($p['share_pct'] ?? 0)) / 100.0,
            $au !== null ? (int) $au : '—',
            $ar !== null ? (float) $ar : '—',
        ], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_PCT : XlsxWorkbookBuilder::STYLE_PCT,
            $au !== null ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_INT : XlsxWorkbookBuilder::STYLE_INT) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER),
            $ar !== null ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER),
        ]);
    }
    $wb->addRow($s3, $r, ['', 'TOTAL', '', '', $sumExpU, round($sumExpR, 2), '', $hasActP ? $sumActU : '—', $hasActP ? round($sumActR, 2) : '—'], [
        XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL, XlsxWorkbookBuilder::STYLE_TOTAL,
        XlsxWorkbookBuilder::STYLE_TOTAL_INT, XlsxWorkbookBuilder::STYLE_TOTAL_CURR, XlsxWorkbookBuilder::STYLE_TOTAL,
        $hasActP ? XlsxWorkbookBuilder::STYLE_TOTAL_INT : XlsxWorkbookBuilder::STYLE_TOTAL,
        $hasActP ? XlsxWorkbookBuilder::STYLE_TOTAL_CURR : XlsxWorkbookBuilder::STYLE_TOTAL,
    ]);
    if ($r > 5) $wb->setAutoFilter($s3, 'A4:I' . ($r - 1));
    $wb->setColWidths($s3, [1 => 8, 2 => 32, 3 => 22, 4 => 14, 5 => 15, 6 => 19, 7 => 15, 8 => 17, 9 => 18]);

    // ---------------- SHEET 4: Materials & Reorder ----------------
    $s4 = $wb->addSheet('Materials & Reorder', '7B5EA7', 4);
    $wb->addBanner($s4, 9, 'DK CAFE · RECIPE-DRIVEN MATERIAL CONSUMPTION & STOCKOUT AUDIT', ($period['label'] ?? $mode) . $catScopeNote . ' | Cup-Size Recipe Burn');
    $wb->addRow($s4, 4, ['ID', 'Raw Ingredient', 'Unit', 'Expected Burn', 'Actual Used', 'Current In-Stock', 'Daily Burn Rate', 'Days Until Stockout', 'Stock Status'], array_fill(0, 9, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    foreach (($mats['items'] ?? []) as $idx => $m) {
        $z = ($idx % 2 === 1);
        $sc = (string) ($m['status_class'] ?? 'healthy');
        $stStyle = $sc === 'critical' ? XlsxWorkbookBuilder::STYLE_BADGE_RED
            : (($sc === 'warning' || $sc === 'monitor') ? XlsxWorkbookBuilder::STYLE_BADGE_AMBER : XlsxWorkbookBuilder::STYLE_BADGE_GREEN);
        $actA = $m['actual_amount'] ?? null;
        $daysOut = ($m['days_until_stockout'] !== null && $m['days_until_stockout'] !== '') ? (float) $m['days_until_stockout'] : 999.0;
        $wb->addRow($s4, $r++, [
            '#' . ($m['item_id'] ?? 0),
            (string) ($m['name'] ?? ''),
            (string) ($m['unit_measure'] ?? ''),
            (float) ($m['expected_amount'] ?? 0),
            $actA !== null ? (float) $actA : '—',
            (float) ($m['current_stock'] ?? 0),
            (float) ($m['daily_burn_rate'] ?? 0),
            $daysOut >= 90 ? '> 90 days' : round($daysOut, 1),
            (string) ($m['status'] ?? 'Healthy'),
        ], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $actA !== null ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER),
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $daysOut >= 90 ? ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER) : ($z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC),
            $stStyle,
        ]);
    }
    if ($r > 5) $wb->setAutoFilter($s4, 'A4:I' . ($r - 1));
    $wb->setColWidths($s4, [1 => 9, 2 => 30, 3 => 10, 4 => 16, 5 => 15, 6 => 16, 7 => 16, 8 => 18, 9 => 15]);

    $wb->save($outputPath);
}

/**
 * Generates an aligned Raw Inventory & Menu Recipe Workbook (.xlsx).
 */
function cafeflow_export_inventory_xlsx(PDO $pdo, string $outputPath): void
{
    $tz = new DateTimeZone('Asia/Manila');
    $nowStr = (new DateTimeImmutable('now', $tz))->format('M j, Y g:i A');

    $invRows = $pdo->query("
        SELECT item_id, name, current_stock, unit_measure, restock_threshold, is_active
          FROM inventory
         ORDER BY is_active DESC, (current_stock <= 0) DESC, (current_stock <= restock_threshold) DESC, name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $recipeRows = $pdo->query("
        SELECT pi.product_id, mp.name AS product_name, mp.category, mp.price,
               inv.name AS supply_name, pi.deduction_amount, inv.unit_measure
          FROM product_ingredients pi
          JOIN menu_products mp ON mp.product_id = pi.product_id
          JOIN inventory inv ON inv.item_id = pi.item_id
         ORDER BY mp.category ASC, mp.name ASC, inv.name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $wb = new XlsxWorkbookBuilder();

    $s1 = $wb->addSheet('Raw Supplies Inventory', '2C1E16', 4);
    $wb->addBanner($s1, 8, 'DK CAFE · RAW SUPPLIES INVENTORY & REORDER AUDIT', count($invRows) . " Registered Supplies | Generated: {$nowStr}");
    $wb->addRow($s1, 4, ['Item ID', 'Supply Name', 'Current Stock', 'Unit', 'Alert Threshold', 'Health Status', 'Operational State', 'Reorder Directive'], array_fill(0, 8, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    foreach ($invRows as $idx => $inv) {
        $z = ($idx % 2 === 1);
        $stk = (float) $inv['current_stock'];
        $thr = (float) $inv['restock_threshold'];
        $unit = (string) $inv['unit_measure'];
        if ($stk <= 0) {
            $stTxt = 'OUT OF STOCK'; $stStyle = XlsxWorkbookBuilder::STYLE_BADGE_RED;
            $dir = 'Replenish urgently (+' . number_format(max($thr, 1), 0) . " {$unit})";
        } elseif ($stk <= $thr) {
            $stTxt = 'LOW STOCK'; $stStyle = XlsxWorkbookBuilder::STYLE_BADGE_AMBER;
            $dir = 'Reorder soon (+' . number_format(max(0, ($thr * 2) - $stk), 0) . " {$unit})";
        } else {
            $stTxt = 'HEALTHY'; $stStyle = XlsxWorkbookBuilder::STYLE_BADGE_GREEN;
            $dir = 'Adequate';
        }
        $wb->addRow($s1, $r++, [
            '#' . $inv['item_id'],
            (string) $inv['name'],
            $stk,
            $unit,
            $thr,
            $stTxt,
            !empty($inv['is_active']) ? 'Active' : 'Inactive',
            $dir,
        ], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $stStyle,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
        ]);
    }
    if ($r > 5) $wb->setAutoFilter($s1, 'A4:H' . ($r - 1));
    $wb->setColWidths($s1, [1 => 10, 2 => 30, 3 => 15, 4 => 10, 5 => 16, 6 => 16, 7 => 16, 8 => 28]);

    $s2 = $wb->addSheet('Menu Recipe Mapping', 'C87D4B', 4);
    $wb->addBanner($s2, 7, 'DK CAFE · MENU PRODUCT RECIPE DEDUCTIONS', count($recipeRows) . ' Ingredient Bindings (16oz Baseline)');
    $wb->addRow($s2, 4, ['Product ID', 'Menu Product', 'Category', 'Base Price (₱)', 'Ingredient Supply', 'Base Deduction', 'Unit'], array_fill(0, 7, XlsxWorkbookBuilder::STYLE_TH));
    $r = 5;
    foreach ($recipeRows as $idx => $rr) {
        $z = ($idx % 2 === 1);
        $wb->addRow($s2, $r++, [
            '#' . $rr['product_id'],
            (string) $rr['product_name'],
            (string) $rr['category'],
            (float) $rr['price'],
            (string) $rr['supply_name'],
            (float) $rr['deduction_amount'],
            (string) $rr['unit_measure'],
        ], [
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CURR : XlsxWorkbookBuilder::STYLE_CURRENCY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA : XlsxWorkbookBuilder::STYLE_BODY,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_DEC : XlsxWorkbookBuilder::STYLE_DEC,
            $z ? XlsxWorkbookBuilder::STYLE_ZEBRA_CTR : XlsxWorkbookBuilder::STYLE_CENTER,
        ]);
    }
    if ($r > 5) $wb->setAutoFilter($s2, 'A4:G' . ($r - 1));
    $wb->setColWidths($s2, [1 => 12, 2 => 28, 3 => 20, 4 => 16, 5 => 28, 6 => 16, 7 => 12]);

    $wb->save($outputPath);
}
