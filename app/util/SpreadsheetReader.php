<?php

/*
    reads the rows of a CSV or Excel (.xlsx) file (the reverse of util\SpreadsheetWriter): the data table import (with util\TableImport), the Spreadsheet file step's
    Read, util\OfficeText

    $r = new \util\SpreadsheetReader($path, 'xlsx');
    $sheets = $r->sheets();             //xlsx: the sheet names; CSV: []
    $rows = $r->rows($sheets[1], 1000); //lists of cells; at most 1000 rows

    CSV: UTF-8 (BOM removed), UTF-16 with BOM, else Windows-1250 (Romanian); the separator (, ; tab |) is the one giving the same count on the first lines; every cell text.
    .xlsx: ZipArchive + XMLReader (the sheet read as a stream); cells as numbers, true / false, text, dates as YYYY-MM-DD or YYYY-MM-DD HH:MM:SS (a cell with a date format);
    the old binary .xls is not read.
    \RuntimeException with a message for the user when the file cannot be read.
*/
namespace util;

class SpreadsheetReader {
    //the largest file the import and the Spreadsheet file step read (checked by them)
    const MAX_BYTES = 10 * 1024 * 1024;

    //the file types read: extension => label
    const TYPES = [ 'csv' => 'CSV', 'txt' => 'CSV', 'tsv' => 'CSV', 'xlsx' => 'Excel' ];

    //days between Excel's 1904 calendar and its 1900 one
    const DAYS_1904 = 1462;

    private $path;
    private $ext;

    public function __construct($path, $ext) {
	$this->path = $path;
	$this->ext = strtolower((string)$ext);
	if (!isset(self::TYPES[$this->ext]))
	    throw new \RuntimeException(".{$this->ext} files cannot be read: CSV or Excel (.xlsx) only");
    }

    //the sheet names (xlsx), [] for CSV
    public function sheets() {
	if ($this->ext !== 'xlsx')
	    return [];
	$zip = $this->openZip();
	$sheets = array_keys(self::xlsxSheets($zip));
	$zip->close();
	return $sheets;
    }

    //the rows of the file (sheet $sheet of an xlsx; default, or a name it does not have: the first): lists of cells, empty rows left out, without their trailing empty cells;
    //at most $max rows (null: all)
    public function rows($sheet = null, $max = null) {
	return $this->ext === 'xlsx' ? $this->xlsxRows($sheet, $max) : $this->csvRows($max);
    }

    public static function isBlank($v) {
	return $v === null || (is_string($v) && trim($v) === '');
    }

    //$row added to $rows without its trailing empty cells, unless it is empty; false when $rows has $max rows
    private static function add(array &$rows, array $row, $max) {
	while ($row && self::isBlank(end($row)))
	    array_pop($row);
	if ($row)
	    $rows[] = $row;
	return $max === null || count($rows) < $max;
    }

    // ------------------------------------------------------------------------------------
    //CSV

    private function csvRows($max) {
	$text = file_get_contents($this->path);
	if ($text === false)
	    throw new \RuntimeException('The file cannot be read');
	if (str_starts_with($text, "\xEF\xBB\xBF"))
	    $text = substr($text, 3);
	elseif (str_starts_with($text, "\xFF\xFE"))
	    $text = mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE');
	elseif (str_starts_with($text, "\xFE\xFF"))
	    $text = mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE');
	elseif (!mb_check_encoding($text, 'UTF-8'))
	    $text = (string)@iconv('Windows-1250', 'UTF-8//IGNORE', $text);
	if (str_contains($text, "\0"))
	    throw new \RuntimeException('This is not a text (CSV) file');

	$delimiter = self::csvDelimiter($text);
	$fh = fopen('php://temp', 'w+');
	fwrite($fh, $text);
	rewind($fh);
	$rows = [];
	while (($row = fgetcsv($fh, null, $delimiter, '"', '')) !== false) {
	    if ($row !== [ null ] && !self::add($rows, $row, $max))
		break;
	}
	fclose($fh);
	return $rows;
    }

    private static function csvDelimiter($text) {
	$lines = array_slice(array_filter(preg_split('/\r\n|\n|\r/', $text, 12), fn($l) => trim($l) !== ''), 0, 10);
	$best = ',';
	$bestScore = 0;
	foreach([ ',', ';', "\t", '|' ] as $d) {
	    $counts = array_map(fn($l) => count(str_getcsv($l, $d, '"', '')), $lines);
	    if (!$counts || min($counts) < 2)
		continue;
	    //the same number of fields on most lines, and more fields are better
	    $common = array_count_values($counts);
	    arsort($common);
	    $fields = array_key_first($common);
	    $score = reset($common) * 100 + $fields;
	    if ($score > $bestScore) {
		$best = $d;
		$bestScore = $score;
	    }
	}
	return $best;
    }

    // ------------------------------------------------------------------------------------
    //Excel (.xlsx)

    private function openZip() {
	$zip = new \ZipArchive();
	if ($zip->open($this->path, \ZipArchive::RDONLY) !== true || $zip->locateName('xl/workbook.xml') === false)
	    throw new \RuntimeException('This is not an Excel (.xlsx) file');
	return $zip;
    }

    private static function xml($zip, $name) {
	$text = $zip->getFromName($name);
	if ($text === false)
	    return null;
	$xml = @simplexml_load_string($text, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
	return $xml === false ? null : $xml;
    }

    //[ sheet name => path in the zip ]
    private static function xlsxSheets($zip) {
	$wb = self::xml($zip, 'xl/workbook.xml');
	$rels = self::xml($zip, 'xl/_rels/workbook.xml.rels');
	if (!$wb || !$rels)
	    throw new \RuntimeException('The Excel file cannot be read');
	$targets = [];
	foreach($rels->Relationship as $r)
	    $targets[(string)$r['Id']] = (string)$r['Target'];
	$sheets = [];
	foreach($wb->sheets->sheet as $s) {
	    $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
	    $target = $targets[$rid] ?? null;
	    if ($target === null)
		continue;
	    $sheets[(string)$s['name']] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
	}
	if (!$sheets)
	    throw new \RuntimeException('The Excel file has no sheets');
	return $sheets;
    }

    private function xlsxRows($sheet, $max) {
	$zip = $this->openZip();
	try {
	    $sheets = self::xlsxSheets($zip);
	    $path = ($sheet !== null && isset($sheets[$sheet])) ? $sheets[$sheet] : reset($sheets);
	    if ($zip->locateName($path) === false)
		throw new \RuntimeException('The Excel sheet cannot be read');

	    $wb = self::xml($zip, 'xl/workbook.xml');
	    $date1904 = in_array(strtolower((string)($wb->workbookPr['date1904'] ?? '')), [ '1', 'true' ], true);

	    $strings = [];
	    if ($sst = self::xml($zip, 'xl/sharedStrings.xml')) {
		foreach($sst->si as $si) {
		    if (isset($si->t)) {
			$strings[] = (string)$si->t;
		    } else {
			$text = '';
			foreach($si->r as $r)
			    $text .= (string)$r->t;
			$strings[] = $text;
		    }
		}
	    }
	    $dateStyles = self::xlsxDateStyles($zip);
	} finally {
	    $zip->close();
	}

	//the sheet's XML read as it is unpacked, not whole in memory
	$reader = new \XMLReader();
	if (!@$reader->open('zip://' . $this->path . '#' . $path, null, LIBXML_NONET | LIBXML_COMPACT))
	    throw new \RuntimeException('The Excel sheet cannot be read');
	$rows = [];
	while (@$reader->read()) {
	    if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== 'row')
		continue;
	    $rowXml = @simplexml_load_string($reader->readOuterXml());
	    if ($rowXml === false)
		continue;
	    $row = [];
	    foreach($rowXml->c as $cell) {
		$col = count($row);
		if (preg_match('/^([A-Z]+)/', (string)$cell['r'], $m))
		    $col = \util\SheetRows::columnIndex($m[1]);
		while (count($row) < $col)
		    $row[] = '';
		$row[$col] = self::xlsxValue($cell, $strings, $dateStyles, $date1904);
	    }
	    if (!self::add($rows, $row, $max))
		break;
	}
	$reader->close();
	return $rows;
    }

    //[ style index => true ] of the cell styles that show dates (built-in date formats, or custom formats with day / month / year / hour)
    private static function xlsxDateStyles($zip) {
	$styles = self::xml($zip, 'xl/styles.xml');
	if (!$styles)
	    return [];
	$custom = [];
	if (isset($styles->numFmts)) {
	    foreach($styles->numFmts->numFmt as $f) {
		$code = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', (string)$f['formatCode']);
		$custom[(int)$f['numFmtId']] = (bool)preg_match('/[dmyhs]/i', $code) && !preg_match('/^general$/i', $code);
	    }
	}
	$builtin = array_merge(range(14, 22), range(45, 47));
	$dates = [];
	$i = 0;
	foreach(($styles->cellXfs->xf ?? []) as $xf) {
	    $id = (int)$xf['numFmtId'];
	    if (in_array($id, $builtin, true) || !empty($custom[$id]))
		$dates[$i] = true;
	    $i++;
	}
	return $dates;
    }

    private static function xlsxValue($cell, array $strings, array $dateStyles, $date1904) {
	$t = (string)$cell['t'];
	switch($t) {
	    case 's':
		return $strings[(int)$cell->v] ?? '';
	    case 'inlineStr':
		if (isset($cell->is->t))
		    return (string)$cell->is->t;
		$text = '';
		foreach(($cell->is->r ?? []) as $r)
		    $text .= (string)$r->t;
		return $text;
	    case 'b':
		return (string)$cell->v === '1';
	    case 'str':
		return (string)$cell->v;
	    case 'e':
		return '';
	}
	if (!isset($cell->v) || (string)$cell->v === '')
	    return '';
	$v = (string)$cell->v;
	if (!is_numeric($v))
	    return $v;
	$n = $v + 0;
	if (isset($dateStyles[(int)$cell['s']]))
	    return self::excelDate((float)$n, $date1904);
	return is_float($n) ? (float)sprintf('%.15g', $n) : $n;
    }

    //an Excel serial date (days; util\SpreadsheetWriter writes them) as 'Y-m-d' (whole days) or 'Y-m-d H:i:s'
    private static function excelDate($serial, $date1904) {
	$seconds = (int)round(($serial - SpreadsheetWriter::EPOCH_DAYS + ($date1904 ? self::DAYS_1904 : 0)) * 86400);
	return gmdate(($seconds % 86400 === 0 ? 'Y-m-d' : 'Y-m-d H:i:s'), $seconds);
    }
}
