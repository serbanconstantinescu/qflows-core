<?php

/*
    the data table import (DatatableController::import / import_rows): the rows of a file (util\SpreadsheetReader) within the import's limits, and its columns guessed:
	whether the first row is a header (else the columns are named Column 1, 2, ...),
	each column's type from its values (number, date, datetime, checkbox, email, textarea, else text)
	and a key made from its name.

    normalize() turns a file value into what the column's Field casts:
	- numbers with the file's decimal mark,
	- dates in the file's day / month order -> ISO 8601,
	- yes / no -> booleans).

    $rows = TableImport::rows(new \util\SpreadsheetReader($path, 'xlsx'), $sheet);
    $header = TableImport::hasHeader($rows);
    $cols = TableImport::guess($rows, $header);
*/
namespace util;

class TableImport {
    //limits of an imported file (its size: util\SpreadsheetReader::MAX_BYTES)
    const MAX_ROWS = 20000;
    const MAX_COLS = 100;

    //rows looked at to decide whether the first row is a header
    const SAMPLE = 50;

    //values read as checkbox (lower case)
    const TRUE_WORDS = [ 'true', 'yes', 'da', 'y' ];
    const FALSE_WORDS = [ 'false', 'no', 'nu', 'n' ];

    //textarea: a value longer than this, or with a line break
    const LONG_TEXT = 200;

    //the keys a column cannot have (as util\Validator fieldKeyNotReserved)
    const RESERVED_KEYS = [ '_id', 'aid', 'created_at', 'updated_at' ];

    //date formats: day / month order is decided per column (dmy first, else mdy)
    const DATE_RE = [
	'ymd' => '/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/',
	'dmy' => '/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/',
    ];

    //the rows of sheet $sheet (default the first) read by $reader, every row as long as the longest; \RuntimeException with a message for the user when the file
    //cannot be read or has more rows / columns than an import takes
    public static function rows(SpreadsheetReader $reader, $sheet = null) {
	$rows = $reader->rows($sheet, self::MAX_ROWS + 2);
	if (count($rows) > self::MAX_ROWS + 1)
	    throw new \RuntimeException('The file has more than ' . self::MAX_ROWS . ' rows');
	$width = $rows ? max(array_map('count', $rows)) : 0;
	if ($width > self::MAX_COLS)
	    throw new \RuntimeException('The file has more than ' . self::MAX_COLS . ' columns');
	foreach($rows as &$row)
	    $row = array_pad($row, $width, '');
	return $rows;
    }

    // ------------------------------------------------------------------------------------
    //guessing

    //whether the first row looks like a header: every cell is a distinct, non-empty text that is not a number, date or yes / no, and below it either
    //some column holds another kind of values, or its names do not appear in their columns
    public static function hasHeader(array $rows) {
	if (count($rows) < 2)
	    return false;
	$first = $rows[0];
	$seen = [];
	foreach($first as $v) {
	    $text = mb_strtolower(trim((string)$v));
	    if ($text === '' || isset($seen[$text]) || !is_string($v) || self::kindOf($v) !== 'text')
		return false;
	    $seen[$text] = true;
	}

	$sample = array_slice($rows, 1, self::SAMPLE);
	foreach(array_keys($first) as $c) {
	    $column = array_column($sample, $c);
	    if (self::typeOf($column)['type'] !== 'text')
		return true;
	}
	foreach($first as $c => $name) {
	    foreach($sample as $row) {
		if (mb_strtolower(trim((string)$row[$c])) === mb_strtolower(trim($name)))
		    return false;
	    }
	}
	return true;
    }

    //the columns: [ [ label, key, type, format, samples ] ]; $header: the first row names them (and is not data)
    public static function guess(array $rows, $header) {
	$names = $header && $rows ? $rows[0] : [];
	$data = $header ? array_slice($rows, 1) : $rows;
	$width = $rows ? count($rows[0]) : 0;

	$columns = [];
	$keys = [];
	for ($c = 0; $c < $width; $c++) {
	    $label = trim((string)($names[$c] ?? ''));
	    if ($label === '')
		$label = 'Column ' . ($c + 1);
	    $values = array_column($data, $c);
	    $type = self::typeOf($values);
	    $key = self::keyFor($label, $c, $keys);
	    $keys[$key] = true;
	    $samples = [];
	    foreach($values as $v) {
		if (!SpreadsheetReader::isBlank($v))
		    $samples[] = mb_substr(self::text($v), 0, 40);
		if (count($samples) == 3)
		    break;
	    }
	    $columns[] = [ 'label' => mb_substr($label, 0, 100), 'key' => $key, 'type' => $type['type'], 'format' => $type['format'], 'samples' => $samples ];
	}
	return $columns;
    }

    //the type of a column from its values (empty values ignored): [ type, format ]; format: the decimal mark of numbers (dot / comma), the day order of
    //dates (ymd / dmy / mdy)
    public static function typeOf(array $values) {
	$values = array_values(array_filter($values, fn($v) => !SpreadsheetReader::isBlank($v)));
	if (!$values)
	    return [ 'type' => 'text', 'format' => null ];


	if (self::allAre($values, fn($v) => is_bool($v) || in_array(mb_strtolower(trim((string)$v)), array_merge(self::TRUE_WORDS, self::FALSE_WORDS), true)))
	    return [ 'type' => 'checkbox', 'format' => null ];

	foreach([ 'dot', 'comma' ] as $mark) {
	    if (self::allAre($values, fn($v) => self::number($v, $mark) !== null))
		return [ 'type' => 'number', 'format' => $mark ];
	}

	foreach([ 'ymd', 'dmy', 'mdy' ] as $order) {
	    if (self::allAre($values, fn($v) => self::date($v, $order) !== null)) {
		$withTime = !self::allAre($values, fn($v) => preg_match('/^\S+$/', trim((string)$v)) || preg_match('/ 00:00(:00)?$/', trim((string)$v)));
		return [ 'type' => $withTime ? 'datetime' : 'date', 'format' => $order ];
	    }
	}

	if (self::allAre($values, fn($v) => \util\Validator::rule('email', trim((string)$v))))
	    return [ 'type' => 'email', 'format' => null ];

	foreach($values as $v) {
	    $text = (string)$v;
	    if (mb_strlen($text) > self::LONG_TEXT || str_contains($text, "\n"))
		return [ 'type' => 'textarea', 'format' => null ];
	}
	return [ 'type' => 'text', 'format' => null ];
    }

    //whether every value of $values passes $test
    private static function allAre(array $values, callable $test) {
	foreach($values as $v) {
	    if (!$test($v))
		return false;
	}
	return true;
    }

    //the format of $type that reads the most of $values (a type chosen in the preview, not the guessed one): number dot / comma, date ymd / dmy / mdy
    public static function formatFor(array $values, $type) {
	$formats = [ 'number' => [ 'dot', 'comma' ], 'date' => [ 'ymd', 'dmy', 'mdy' ], 'datetime' => [ 'ymd', 'dmy', 'mdy' ] ][$type] ?? [ null ];
	$best = $formats[0];
	$bestCount = -1;
	foreach($formats as $f) {
	    $count = count(array_filter($values, fn($v) => !SpreadsheetReader::isBlank($v) && self::normalize($v, $type, $f) !== false));
	    if ($count > $bestCount) {
		$best = $f;
		$bestCount = $count;
	    }
	}
	return $best;
    }

    //a value as the column's Field casts it ($format from typeOf); null = empty; false (strict) = cannot be read as this type
    public static function normalize($value, $type, $format = null) {
	if (SpreadsheetReader::isBlank($value))
	    return null;
	switch($type) {
	    case 'number':
		$n = self::number($value, $format ?: 'dot');
		return $n === null ? false : $n;
	    case 'date':
	    case 'datetime':
		$d = self::date($value, $format ?: 'ymd');
		if ($d === null)
		    return false;
		return $type === 'date' ? substr($d, 0, 10) : $d;
	    case 'checkbox':
	    case 'switch':
		if (is_bool($value))
		    return $value;
		$word = mb_strtolower(trim((string)$value));
		if (in_array($word, array_merge(self::TRUE_WORDS, [ '1' ]), true))
		    return true;
		if (in_array($word, array_merge(self::FALSE_WORDS, [ '0' ]), true))
		    return false;
		return null;
	    case 'email':
		return trim((string)$value);
	}
	return self::text($value);
    }

    //a column key from its name: letters (diacritics removed), digits, underscore; unique in $used; not reserved
    public static function keyFor($label, $index, array $used) {
	$text = strtr($label, [ 'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't', 'Ă' => 'A', 'Â' => 'A', 'Î' => 'I', 'Ș' => 'S', 'Ş' => 'S', 'Ț' => 'T', 'Ţ' => 'T' ]);
	$ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
	$key = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $ascii !== false ? $ascii : $text), '_'));
	if ($key === '')
	    $key = 'column_' . ($index + 1);
	if (ctype_digit($key[0]))
	    $key = 'c_' . $key;
	$key = substr($key, 0, 50);
	$base = $key;
	for ($n = 2; isset($used[$key]) || in_array($key, self::RESERVED_KEYS, true); $n++)
	    $key = $base . '_' . $n;
	return $key;
    }

    // ------------------------------------------------------------------------------------
    //values

    //a value as text (numbers without float noise)
    public static function text($v) {
	if (is_bool($v))
	    return $v ? 'TRUE' : 'FALSE';
	if (is_float($v))
	    return rtrim(rtrim(sprintf('%.15F', (float)sprintf('%.15g', $v)), '0'), '.');
	return (string)$v;
    }

    //what kind a single value looks like: number, date, bool, text (header detection)
    private static function kindOf($v) {
	if (is_bool($v) || in_array(mb_strtolower(trim((string)$v)), array_merge(self::TRUE_WORDS, self::FALSE_WORDS), true))
	    return 'bool';
	if (self::number($v, 'dot') !== null || self::number($v, 'comma') !== null)
	    return 'number';
	if (self::date($v, 'ymd') !== null || self::date($v, 'dmy') !== null || self::date($v, 'mdy') !== null)
	    return 'date';
	return 'text';
    }

    //a number from $v with decimal mark $mark (dot: 1,234.5; comma: 1.234,5), null when it is not one; numbers with leading zeros (codes) are not
    public static function number($v, $mark) {
	if (is_int($v) || is_float($v))
	    return $v;
	$s = str_replace([ ' ', "\u{00A0}" ], '', trim((string)$v));
	[ $dec, $thou ] = $mark === 'comma' ? [ ',', '.' ] : [ '.', ',' ];
	$re = '/^[+-]?(\d{1,3}(' . preg_quote($thou, '/') . '\d{3})+|\d+)(' . preg_quote($dec, '/') . '\d+)?$/';
	if (!preg_match($re, $s))
	    return null;
	$digits = ltrim($s, '+-');
	if (strlen($digits) > 1 && $digits[0] === '0' && $digits[1] !== $dec)
	    return null;
	$s = str_replace([ $thou, $dec ], [ '', '.' ], $s);
	return str_contains($s, '.') ? (float)$s : (abs((float)$s) < PHP_INT_MAX ? (int)$s : (float)$s);
    }

    //a date / date and time from $v in day order $order: 'Y-m-d' or 'Y-m-d H:i:s'; null when it is not one
    public static function date($v, $order) {
	if (!is_string($v))
	    return null;
	$s = trim($v);
	$re = $order === 'ymd' ? self::DATE_RE['ymd'] : self::DATE_RE['dmy'];
	if (!preg_match($re, $s, $m))
	    return null;
	switch($order) {
	    case 'ymd': [ $y, $mo, $d ] = [ $m[1], $m[2], $m[3] ]; break;
	    case 'dmy': [ $d, $mo, $y ] = [ $m[1], $m[2], $m[3] ]; break;
	    default:    [ $mo, $d, $y ] = [ $m[1], $m[2], $m[3] ]; break;
	}
	if (!checkdate((int)$mo, (int)$d, (int)$y))
	    return null;
	$out = sprintf('%04d-%02d-%02d', $y, $mo, $d);
	if (isset($m[4]) && $m[4] !== '') {
	    if ((int)$m[4] > 23 || (int)$m[5] > 59 || (int)($m[6] ?? 0) > 59)
		return null;
	    $out .= sprintf(' %02d:%02d:%02d', $m[4], $m[5], (int)($m[6] ?? 0));
	}
	return $out;
    }
}
