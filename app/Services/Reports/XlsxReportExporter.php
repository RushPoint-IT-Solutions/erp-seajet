<?php

namespace App\Services\Reports;

use RuntimeException;
use ZipArchive;

class XlsxReportExporter
{
    public function create(array $sheets)
    {
        if (empty($sheets)) {
            throw new RuntimeException('At least one worksheet is required.');
        }

        $path = tempnam(sys_get_temp_dir(), 'seajet-report-');
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The Excel workbook could not be created.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes(count($sheets)));
        $zip->addFromString('_rels/.rels', $this->packageRelationships());
        $zip->addFromString('docProps/app.xml', $this->appProperties(count($sheets)));
        $zip->addFromString('docProps/core.xml', $this->coreProperties());
        $zip->addFromString('xl/workbook.xml', $this->workbook($sheets));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelationships(count($sheets)));
        $zip->addFromString('xl/styles.xml', $this->styles());

        foreach (array_values($sheets) as $index => $sheet) {
            $zip->addFromString('xl/worksheets/sheet'.($index + 1).'.xml', $this->worksheet($sheet));
        }

        if (!$zip->close()) {
            @unlink($path);
            throw new RuntimeException('The Excel workbook could not be finalized.');
        }

        return $path;
    }

    private function worksheet(array $sheet)
    {
        if (($sheet['layout'] ?? null) === 'quickbooks') {
            return $this->quickbooksWorksheet($sheet);
        }
        $columns = array_values($sheet['columns'] ?? []);
        $rows = array_values($sheet['rows'] ?? []);
        $isTrialBalance = ($sheet['layout'] ?? '') === 'trial-balance';
        $lastColumn = $this->columnName(max(1, count($columns)));
        $xml = $this->xmlHeader().'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $xml .= '<sheetViews><sheetView workbookViewId="0"'.($isTrialBalance ? ' showGridLines="0"' : '').'><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        $xml .= '<sheetFormatPr defaultRowHeight="15"/>';
        $xml .= '<cols>';
        foreach ($columns as $index => $column) {
            $width = strlen((string) $column);
            foreach (array_slice($rows, 0, 100) as $row) {
                $width = max($width, strlen((string) ($row[$column] ?? '')));
            }
            $width = min(45, max(12, $width + 2));
            if ($isTrialBalance) {
                $width = $index === 0 ? 58 : 23;
            }
            $xml .= '<col min="'.($index + 1).'" max="'.($index + 1).'" width="'.$width.'" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>';
        $xml .= $this->rowXml(1, [['value' => $sheet['company'] ?? '', 'style' => 1]], 24);
        $xml .= $this->rowXml(2, [['value' => $sheet['title'] ?? '', 'style' => 2]], 22);
        $xml .= $this->rowXml(3, [['value' => $sheet['period'] ?? '', 'style' => 3]], 20);
        $headerCells = [];
        foreach ($columns as $column) {
            $headerCells[] = ['value' => $column, 'style' => $isTrialBalance ? 17 : 4];
        }
        $xml .= $this->rowXml(5, $headerCells, 30);

        foreach ($rows as $rowIndex => $row) {
            $cells = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? '';
                if (in_array($column, ['CHECK#', 'BILL #'], true)) {
                    $value = (string) $value;
                }
                $cells[] = [
                    'value' => $value,
                    'style' => $isTrialBalance
                        ? (is_numeric($value) ? (!empty($row['_subtotal']) ? 19 : 16) : (!empty($row['_subtotal']) ? 18 : 15))
                        : ($column === 'DATE' && $this->isIsoDate($value) ? 6 : (!in_array($column, ['CHECK#', 'BILL #'], true) && is_numeric($value) ? 5 : 0)),
                    'date' => $column === 'DATE' && $this->isIsoDate($value),
                ];
            }
            $xml .= $this->rowXml($rowIndex + 6, $cells);
        }

        $xml .= '</sheetData>';
        // SpreadsheetML requires autoFilter before mergeCells in CT_Worksheet.
        if (!$isTrialBalance) {
            $xml .= '<autoFilter ref="A5:'.$lastColumn.max(5, count($rows) + 5).'"/>';
        }
        if (count($columns) > 1) {
            $xml .= '<mergeCells count="3"><mergeCell ref="A1:'.$lastColumn.'1"/><mergeCell ref="A2:'.$lastColumn.'2"/><mergeCell ref="A3:'.$lastColumn.'3"/></mergeCells>';
        }
        $xml .= '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>';
        $xml .= '<pageSetup orientation="'.($isTrialBalance ? 'portrait' : 'landscape').'" paperSize="9" fitToWidth="1" fitToHeight="0"/>';
        $xml .= '</worksheet>';

        return $xml;
    }

    private function quickbooksWorksheet(array $sheet)
    {
        $columns = array_values(array_diff($sheet['columns'] ?? [], ['ACCOUNT']));
        $rows = array_values($sheet['rows'] ?? []);
        $lastColumn = $this->columnName(count($columns) + 2);
        $xml = $this->xmlHeader().'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $xml .= '<sheetViews><sheetView showGridLines="0" workbookViewId="0"><pane xSplit="2" ySplit="1" topLeftCell="C2" activePane="bottomRight" state="frozen"/></sheetView></sheetViews>';
        $xml .= '<sheetFormatPr defaultRowHeight="15"/><cols><col min="1" max="1" width="3" customWidth="1"/>';
        $widths = ['ACCOUNT' => 36, 'TYPE' => 18, 'DATE' => 12, 'NUM' => 16, 'BILL #' => 18,
            'AP BANK' => 16, 'CV#' => 18, 'CV BANK' => 16, 'NAME' => 32, 'MEMO' => 55, 'CLASS' => 14, 'CLR' => 7,
            'SPLIT' => 32, 'DEBIT' => 16, 'CREDIT' => 16, 'AMOUNT' => 16, 'BALANCE' => 16, 'WARNING' => 62];
        foreach (array_merge(['ACCOUNT'], $columns) as $index => $column) {
            $xml .= '<col min="'.($index + 2).'" max="'.($index + 2).'" width="'.($widths[$column] ?? 16).'" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>';
        $headers = [['value' => '', 'style' => 7], ['value' => '', 'style' => 8]];
        foreach ($columns as $column) { $headers[] = ['value' => $column, 'style' => 8]; }
        $xml .= $this->rowXml(1, $headers, 20);
        foreach ($rows as $index => $row) {
            $group = !empty($row['_group']);
            $subtotal = !empty($row['_subtotal']);
            $warning = !empty($row['_warning_reason']);
            $cells = [['value' => '', 'style' => 7], [
                'value' => ($group || $subtotal) ? ($row['ACCOUNT'] ?? '') : '',
                'style' => $warning ? 12 : ($group ? 9 : ($subtotal ? 8 : 7)),
            ]];
            foreach ($columns as $column) {
                $value = ($group || $subtotal) && !in_array($column, ['DEBIT', 'CREDIT', 'AMOUNT', 'BALANCE', 'WARNING'], true)
                    ? '' : ($row[$column] ?? '');
                $numeric = in_array($column, ['DEBIT', 'CREDIT', 'AMOUNT', 'BALANCE'], true) && is_numeric($value);
                $date = $column === 'DATE' && $this->isIsoDate($value);
                $cells[] = ['value' => $numeric ? (float) $value : (string) $value,
                    'style' => $warning ? ($date ? 14 : ($numeric ? 13 : 12)) : ($date ? 11 : ($numeric ? 10 : 7)),
                    'date' => $date];
            }
            $xml .= $this->rowXml($index + 2, $cells);
        }
        $xml .= '</sheetData><autoFilter ref="C1:'.$lastColumn.max(1, count($rows) + 1).'"/>';
        $xml .= '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>';
        return $xml.'</worksheet>';
    }

    private function rowXml($number, array $cells, $height = null)
    {
        $xml = '<row r="'.$number.'"'.($height ? ' ht="'.$height.'" customHeight="1"' : '').'>';
        foreach ($cells as $index => $cell) {
            $reference = $this->columnName($index + 1).$number;
            $style = (int) ($cell['style'] ?? 0);
            $value = $cell['value'] ?? '';
            if (!empty($cell['date'])) {
                $value = $this->excelDate($value);
                $xml .= '<c r="'.$reference.'" s="'.$style.'"><v>'.$value.'</v></c>';
            } elseif (is_numeric($value) && !is_string($value)) {
                $xml .= '<c r="'.$reference.'" s="'.$style.'"><v>'.(0 + $value).'</v></c>';
            } else {
                $xml .= '<c r="'.$reference.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$this->escape($value).'</t></is></c>';
            }
        }
        return $xml.'</row>';
    }

    private function styles()
    {
        return $this->xmlHeader().'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00;(#,##0.00);&quot;&quot;"/></numFmts>'
            .'<fonts count="8">'
            .'<font><sz val="10"/><name val="Arial"/></font>'
            .'<font><b/><sz val="12"/><name val="Arial"/></font>'
            .'<font><b/><sz val="14"/><name val="Arial"/></font>'
            .'<font><b/><color rgb="FFFFFFFF"/><sz val="10"/><name val="Arial"/></font>'
            .'<font><sz val="8"/><name val="Arial"/></font><font><b/><sz val="8"/><name val="Arial"/></font>'
            .'<font><b/><color rgb="FF991B1B"/><sz val="8"/><name val="Arial"/></font>'
            .'<font><b/><sz val="10"/><name val="Arial"/></font>'
            .'</fonts><fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1D4ED8"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFFF00"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFE4E6"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="4"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFD8DDE6"/></left><right style="thin"><color rgb="FFD8DDE6"/></right><top style="thin"><color rgb="FFD8DDE6"/></top><bottom style="thin"><color rgb="FFD8DDE6"/></bottom><diagonal/></border><border><left/><right/><top style="medium"/><bottom style="medium"/><diagonal/></border><border><left/><right/><top style="medium"/><bottom style="double"/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="20">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
            .'<xf numFmtId="14" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
            .'<xf numFmtId="49" fontId="4" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            .'<xf numFmtId="49" fontId="5" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
            .'<xf numFmtId="49" fontId="5" fillId="3" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"/>'
            .'<xf numFmtId="39" fontId="4" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            .'<xf numFmtId="14" fontId="4" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="6" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            .'<xf numFmtId="4" fontId="6" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
            .'<xf numFmtId="14" fontId="6" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
            .'<xf numFmtId="0" fontId="7" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="7" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="7" fillId="0" borderId="3" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="164" fontId="7" fillId="0" borderId="3" xfId="0" applyFont="1" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            .'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private function workbook(array $sheets)
    {
        $xml = $this->xmlHeader().'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        foreach (array_values($sheets) as $index => $sheet) {
            $xml .= '<sheet name="'.$this->escape($this->sheetName($sheet['name'] ?? 'Report', $index)).'" sheetId="'.($index + 1).'" r:id="rId'.($index + 1).'"/>';
        }
        return $xml.'</sheets></workbook>';
    }

    private function workbookRelationships($sheetCount)
    {
        $xml = $this->xmlHeader().'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($index = 1; $index <= $sheetCount; $index++) {
            $xml .= '<Relationship Id="rId'.$index.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$index.'.xml"/>';
        }
        $xml .= '<Relationship Id="rId'.($sheetCount + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return $xml.'</Relationships>';
    }

    private function contentTypes($sheetCount)
    {
        $xml = $this->xmlHeader().'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
        for ($index = 1; $index <= $sheetCount; $index++) {
            $xml .= '<Override PartName="/xl/worksheets/sheet'.$index.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $xml.'</Types>';
    }

    private function packageRelationships()
    {
        return $this->xmlHeader().'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>';
    }

    private function appProperties($sheetCount)
    {
        return $this->xmlHeader().'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>SEA-JET ERP</Application><DocSecurity>0</DocSecurity><ScaleCrop>false</ScaleCrop><HeadingPairs><vt:vector size="2" baseType="variant"><vt:variant><vt:lpstr>Worksheets</vt:lpstr></vt:variant><vt:variant><vt:i4>'.$sheetCount.'</vt:i4></vt:variant></vt:vector></HeadingPairs></Properties>';
    }

    private function coreProperties()
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        return $this->xmlHeader().'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:creator>SEA-JET ERP</dc:creator><cp:lastModifiedBy>SEA-JET ERP</cp:lastModifiedBy><dcterms:created xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:modified></cp:coreProperties>';
    }

    private function sheetName($name, $index)
    {
        $name = str_replace(['\\', '/', '?', '*', '[', ']', ':'], '-', (string) $name);
        $name = trim($name, " '\t\n\r\0\x0B");
        return substr($name !== '' ? $name : 'Report '.($index + 1), 0, 31);
    }

    private function columnName($number)
    {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(65 + ($number % 26)).$name;
            $number = intdiv($number, 26);
        }
        return $name;
    }

    private function isIsoDate($value)
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
    }

    private function excelDate($date)
    {
        return (int) floor(strtotime($date.' UTC') / 86400) + 25569;
    }

    private function escape($value)
    {
        $value = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $value);
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function xmlHeader()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    }
}
