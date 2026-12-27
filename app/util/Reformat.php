<?php

/*
    CLD: 2026-12-27T14:00:00+02:00: the conversions of the Format step (models\node\NodeAppFormat): Reformat::run($operation, $value, $options) gives $value converted; of a
    list, each of its items. Nothing but its arguments is read (and the time, for `now`).
	texts       text_case, text_clean, text_replace, text_split, text_extract, text_shorten, text_default
	numbers     number_parse (1.234,50 lei -> 1234.5), number_format (1234.5 -> 1.234,50 lei), number_round
	dates       date_format, date_add, date_diff
    An empty value (null, blank text) stays empty: '' for texts, null for numbers and dates; text_default replaces it.
    A value that cannot be converted: \RuntimeException, with what was expected.
    Dates: ISO 8601, seconds or milliseconds, now / today / tomorrow / yesterday, texts with the month's English name, and 31.12.2026 or 12/31/2026: which is the day is told by
    $options[dateOrder]; `auto` refuses one that could be both (03/04/2026) instead of guessing. A date without a zone is in $options[timezone], where all are shown.
*/

namespace util;

class Reformat {
    const OPERATIONS = [
	'text_case' => 'Text: change case',
	'text_clean' => 'Text: remove extra spaces',
	'text_replace' => 'Text: find and replace',
	'text_split' => 'Text: split',
	'text_extract' => 'Text: find an email, link or phone',
	'text_shorten' => 'Text: shorten',
	'text_default' => 'Text: value when empty',
	'number_parse' => 'Number: from a text',
	'number_format' => 'Number: write as text',
	'number_round' => 'Number: round',
	'date_format' => 'Date: change format',
	'date_add' => 'Date: add or subtract time',
	'date_diff' => 'Date: time between two dates',
    ];
    const CASES = [ 'upper' => 'UPPER CASE', 'lower' => 'lower case', 'title' => 'Each Word', 'sentence' => 'First letter only' ];
    const PIECES = [ 'all' => 'All, as a list', 'first' => 'The first', 'last' => 'The last', 'number' => 'By its number' ];
    const KINDS = [ 'email' => 'Email address', 'url' => 'Web address', 'phone' => 'Phone number' ];
    const FOUND = [ 'first' => 'The first', 'all' => 'All, as a list' ];
    const DECIMAL_SIGNS = [ 'dot' => 'Dot: 1,234.56', 'comma' => 'Comma: 1.234,56' ];
    //[ decimal sign, thousands separator ]
    const NUMBER_STYLES = [ 'comma_dot' => [ '.', ',' ], 'dot_comma' => [ ',', '.' ], 'space_comma' => [ ',', ' ' ], 'plain' => [ '.', '' ] ];
    const NUMBER_STYLE_LABELS = [ 'comma_dot' => '1,234.56', 'dot_comma' => '1.234,56', 'space_comma' => '1 234,56', 'plain' => '1234.56' ];
    const ROUNDINGS = [ 'nearest' => 'To the nearest', 'up' => 'Up', 'down' => 'Down' ];
    const DATE_ORDERS = [ 'auto' => 'Recognize it', 'day' => 'Day first: 31.12.2026', 'month' => 'Month first: 12/31/2026' ];
    const DATE_FORMATS = [
	'YYYY-MM-DD' => '2026-12-31',
	'DD.MM.YYYY' => '31.12.2026',
	'DD/MM/YYYY' => '31/12/2026',
	'MM/DD/YYYY' => '12/31/2026',
	'D MMMM YYYY' => '31 December 2026',
	'dddd, D MMMM YYYY' => 'Thursday, 31 December 2026',
	'DD.MM.YYYY HH:mm' => '31.12.2026 14:30',
	'YYYY-MM-DD HH:mm:ss' => '2026-12-31 14:30:00',
	'YYYY-MM-DDTHH:mm:ssZ' => '2026-12-31T14:30:00+02:00',
	'custom' => 'Custom',
    ];
    const LANGUAGES = [ 'en' => 'English', 'ro' => 'Română' ];
    const ADD_UNITS = [ 'minutes' => 'Minutes', 'hours' => 'Hours', 'days' => 'Days', 'workdays' => 'Working days (Monday to Friday)', 'weeks' => 'Weeks', 'months' => 'Months', 'years' => 'Years' ];
    const MAX_DECIMALS = 10;
    const MAX_ADD = 100000;

    const MONTHS = [
	'en' => [ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ],
	'ro' => [ 'ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie', 'decembrie' ],
    ];
    const MONTHS_SHORT = [
	'en' => [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ],
	'ro' => [ 'ian.', 'feb.', 'mar.', 'apr.', 'mai', 'iun.', 'iul.', 'aug.', 'sept.', 'oct.', 'nov.', 'dec.' ],
    ];
    //from Sunday
    const DAYS = [
	'en' => [ 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ],
	'ro' => [ 'duminică', 'luni', 'marți', 'miercuri', 'joi', 'vineri', 'sâmbătă' ],
    ];
    const DAYS_SHORT = [
	'en' => [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ],
	'ro' => [ 'dum.', 'lun.', 'mar.', 'mie.', 'joi', 'vin.', 'sâm.' ],
    ];

    public static function run($operation, $value, array $options = []) {
	if (!isset(self::OPERATIONS[$operation]))
	    throw new \RuntimeException("unknown operation `{$operation}`");
	if (is_array($value) && $value && array_is_list($value)) {
	    $list = [];
	    foreach($value as $i => $item) {
		try {
		    $list[] = self::one($operation, $item, $options);
		} catch (\RuntimeException $e) {
		    throw new \RuntimeException('item ' . ($i + 1) . ' of the list: ' . $e->getMessage());
		}
	    }
	    return $list;
	}
	return self::one($operation, $value, $options);
    }

    private static function one($operation, $value, array $o) {
	$empty = $value === null || $value === [] || (is_string($value) && trim($value) === '');
	if ($operation === 'text_default')
	    return $empty ? $o['fallback'] ?? '' : $value;
	[ $type, $what ] = explode('_', $operation);
	if ($type === 'text')
	    return self::text($what, \util\Expression::toText($value), $o);
	if ($empty)
	    return null;
	return $type === 'number' ? self::number($what, $value, $o) : self::date($what, $value, $o);
    }

    // ------------------------------------------------------------------------------------
    //texts

    private static function text($what, $text, array $o) {
	switch($what) {
	    case 'case':
		return match ($o['case'] ?? 'upper') {
		    'lower' => mb_strtolower($text),
		    'title' => mb_convert_case($text, MB_CASE_TITLE),
		    'sentence' => mb_strtoupper(mb_substr($text, 0, 1)) . mb_strtolower(mb_substr($text, 1)),
		    default => mb_strtoupper($text),
		};

	    case 'clean':
		//the lines kept, each without spaces around and with single ones inside; the no-break space too
		$lines = array_map(fn($l) => trim(preg_replace('/[^\S\n]+/u', ' ', $l)), explode("\n", str_replace([ "\r\n", "\r" ], "\n", mb_scrub($text))));
		return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));

	    case 'replace':
		$find = self::escapes($o['find'] ?? '');
		if ($find === '')
		    throw new \RuntimeException('Find: nothing to look for');
		$with = self::escapes($o['replaceWith'] ?? '');
		if (!empty($o['matchCase']))
		    return str_replace($find, $with, $text);
		return preg_replace_callback('/' . preg_quote($find, '/') . '/iu', fn() => $with, mb_scrub($text));

	    case 'split':
		$sep = self::escapes($o['separator'] ?? '');
		$parts = array_map('trim', $sep === '' ? preg_split('/\s+/u', trim(mb_scrub($text))) : explode($sep, $text));
		if ($parts === [ '' ])
		    $parts = [];
		$piece = $o['piece'] ?? 'all';
		if ($piece === 'all')
		    return $parts;
		$n = $piece === 'last' ? count($parts) : ($piece === 'number' ? self::whole($o['pieceNumber'] ?? '', 'Piece number', 1, 100000) : 1);
		return $parts[$n - 1] ?? '';

	    case 'extract':
		$text = mb_scrub($text);
		$found = match ($o['kind'] ?? 'email') {
		    'url' => preg_match_all('~https?://[^\s<>"\']+~iu', $text, $m) ? array_map(fn($u) => rtrim($u, '.,;:!?)]}'), $m[0]) : [],
		    'phone' => preg_match_all('~(?<![\w.+-])\+?\(?\d[\d ().\-/]{6,}\d(?!\w)~u', $text, $m)
			? array_filter($m[0], fn($p) => ($d = strlen(preg_replace('/\D/', '', $p))) >= 8 && $d <= 15 && !preg_match('~^(\d{4}-\d\d?-\d\d?|\d\d?[./-]\d\d?[./-]\d{4})\b~', $p)) : [],
		    default => preg_match_all('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+/u', $text, $m) ? $m[0] : [],
		};
		$found = array_values(array_unique($found));
		return ($o['found'] ?? 'first') === 'all' ? $found : $found[0] ?? '';

	    case 'shorten':
		$max = self::whole($o['length'] ?? 100, 'At most (characters)', 1, 1000000);
		if (mb_strlen($text) <= $max)
		    return $text;
		return empty($o['ellipsis']) ? mb_substr($text, 0, $max) : rtrim(mb_substr($text, 0, $max - 1)) . '…';
	}
    }

    //\n, \t and \s (a space: the settings are saved without those around them) written in a setting of one line
    private static function escapes($text) {
	return strtr((string)$text, [ '\\n' => "\n", '\\t' => "\t", '\\s' => ' ' ]);
    }

    // ------------------------------------------------------------------------------------
    //numbers

    private static function number($what, $value, array $o) {
	if ($what === 'parse') {
	    if (is_int($value) || is_float($value))
		return $value;
	    $text = \util\Expression::toText($value);
	    $comma = ($o['decimalSign'] ?? 'dot') === 'comma';
	    //the first number of the text, with its separators
	    if (!preg_match("/([-−]\\s*)?(\\d(?:[\\d.,'’\\s]*\\d)?)/u", mb_scrub($text), $m))
		throw new \RuntimeException('no number in `' . mb_substr($text, 0, 60) . '`');
	    $n = preg_replace($comma ? "/[.'’\\s]/u" : "/[,'’\\s]/u", '', $m[2]);
	    if ($comma)
		$n = str_replace(',', '.', $n);
	    if (!preg_match('/^\d+(\.\d+)?$/', $n))
		throw new \RuntimeException('`' . mb_substr($text, 0, 60) . '` is not a number with a decimal ' . ($comma ? 'comma' : 'dot'));
	    return (trim($m[1]) !== '' ? -1 : 1) * ($n + 0);
	}

	if (!is_int($value) && !is_float($value)) {
	    $text = trim(\util\Expression::toText($value));
	    if (!is_numeric($text))
		throw new \RuntimeException('`' . mb_substr($text, 0, 60) . '` is not a number (Number: from a text reads one written with separators or a currency)');
	    $value = $text + 0;
	}
	if (is_float($value) && !is_finite($value))
	    throw new \RuntimeException('not a finite number');
	$decimals = self::whole($o['decimals'] ?? 2, 'Decimals', 0, self::MAX_DECIMALS);
	if ($what === 'round') {
	    $by = 10 ** $decimals;
	    //1.1 * 100 is 110.00000000000001: not to be rounded up to 111
	    $rounded = match ($o['rounding'] ?? 'nearest') {
		'up' => ceil(round($value * $by, 6)) / $by,
		'down' => floor(round($value * $by, 6)) / $by,
		default => round($value, $decimals),
	    };
	    return $decimals === 0 && abs($rounded) < PHP_INT_MAX ? (int)$rounded : (float)$rounded;
	}
	[ $point, $thousands ] = self::NUMBER_STYLES[$o['numberStyle'] ?? 'comma_dot'] ?? self::NUMBER_STYLES['comma_dot'];
	//a word gets a space (EUR 5, 5 kg), a sign does not (€5, 5%)
	$before = \util\Expression::toText($o['before'] ?? '');
	$after = \util\Expression::toText($o['after'] ?? '');
	return $before . (preg_match('/[\p{L}.]$/u', $before) ? ' ' : '') . number_format((float)$value, $decimals, $point, $thousands) . (preg_match('/^\p{L}/u', $after) ? ' ' : '') . $after;
    }

    //a whole number of a setting
    private static function whole($value, $label, $min, $max) {
	$text = trim(\util\Expression::toText($value));
	if (!preg_match('/^-?\d{1,9}(\.0+)?$/', $text) || (int)$text < $min || (int)$text > $max)
	    throw new \RuntimeException("{$label}: a whole number from {$min} to {$max}");
	return (int)$text;
    }

    // ------------------------------------------------------------------------------------
    //dates

    private static function date($what, $value, array $o) {
	$tz = self::zone($o['timezone'] ?? '');
	$order = (string)($o['dateOrder'] ?? 'auto');
	[ $date, $timed ] = self::parseDate($value, $order, $tz);
	switch($what) {
	    case 'format':
		$format = (string)($o['dateFormat'] ?? 'YYYY-MM-DD');
		if ($format === 'custom')
		    $format = (string)($o['customFormat'] ?? '');
		if (trim($format) === '')
		    throw new \RuntimeException('Custom format: empty');
		return self::formatDate($date, $format, (string)($o['language'] ?? 'en'));

	    case 'add':
		$n = self::whole($o['amount'] ?? '', 'Amount', -self::MAX_ADD, self::MAX_ADD);
		$unit = (string)($o['unit'] ?? 'days');
		$date = self::add($date, $n, $unit);
		//a day stays a day (2026-12-31), with a time or hours added: date and time
		return $timed || in_array($unit, [ 'minutes', 'hours' ], true) ? $date->format('c') : $date->format('Y-m-d');

	    case 'diff':
		$until = $o['until'] ?? null;
		if ($until === null || trim(\util\Expression::toText($until)) === '')
		    return null;
		return self::between($date, self::parseDate($until, $order, $tz)[0], (string)($o['unit'] ?? 'days'));
	}
    }

    private static function zone($name) {
	$name = trim((string)$name);
	if ($name === '')
	    return new \DateTimeZone(date_default_timezone_get());
	try {
	    return new \DateTimeZone($name);
	} catch (\Exception $e) {
	    throw new \RuntimeException('Time zone: `' . mb_substr($name, 0, 60) . '` is not one, such as Europe/Bucharest');
	}
    }

    //[ the date in $tz, whether it has a time ]
    private static function parseDate($value, $order, \DateTimeZone $tz) {
	if ($value instanceof \MongoDB\BSON\UTCDateTime || $value instanceof \DateTimeInterface)
	    return [ \util\Format::toDateTime($value)->setTimezone($tz), true ];
	$text = trim(\util\Expression::toText($value));
	$bad = fn($why = '') => new \RuntimeException('`' . mb_substr($text, 0, 60) . '` is not a date' . ($why !== '' ? ": {$why}" : ''));
	//seconds or milliseconds; 20261231 is a day
	if (is_numeric($text) && !preg_match('/^(19|20)\d{6}$/', $text)) {
	    if ((float)$text < 1e8 || (float)$text > 1e14)
		throw $bad();
	    return [ \util\Format::toDateTime($text)->setTimezone($tz), true ];
	}

	if (preg_match('~^(\d{1,2})[./-](\d{1,2})[./-](\d{4}|\d{2})(?:[\sT,]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?)?$~i', $text, $m)) {
	    [ $day, $month ] = $order === 'month' ? [ (int)$m[2], (int)$m[1] ] : [ (int)$m[1], (int)$m[2] ];
	    if ($order === 'auto') {
		if ($month > 12)
		    [ $day, $month ] = [ $month, $day ];
		elseif ($day <= 12 && $day !== $month && !str_contains($text, '.'))
		    throw $bad('the day or the month may be first; choose which in "The date is written"');
	    }
	    $year = (int)$m[3] + (strlen($m[3]) === 2 ? 2000 : 0);
	    $hour = (int)($m[4] ?? 0);
	    if (!empty($m[7])) {
		if ($hour < 1 || $hour > 12)
		    throw $bad();
		$hour = $hour % 12 + (strtolower($m[7]) === 'pm' ? 12 : 0);
	    }
	    if (!checkdate($month, $day, $year) || $hour > 23 || (int)($m[5] ?? 0) > 59 || (int)($m[6] ?? 0) > 59)
		throw $bad();
	    return [ (new \DateTimeImmutable('now', $tz))->setDate($year, $month, $day)->setTime($hour, (int)($m[5] ?? 0), (int)($m[6] ?? 0)), isset($m[4]) ];
	}

	//the words of DateTime that need no digit; not its single letters, which are time zones
	if (!preg_match('/^(now|today|tomorrow|yesterday)$/i', $text) && !preg_match('~^\d{4}[-/]\d|^\d{8}$|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\b.*\d{4}|\d{4}.*\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)~i', $text))
	    throw $bad();
	try {
	    $date = new \DateTimeImmutable($text, $tz);
	} catch (\Exception $e) {
	    throw $bad();
	}
	//2026-02-31: a warning, and the 3rd of March
	if (!empty(\DateTimeImmutable::getLastErrors()['warning_count']))
	    throw $bad();
	return [ $date->setTimezone($tz), strtolower($text) === 'now' || (bool)preg_match('/\d:\d/', $text) ];
    }

    private static function formatDate(\DateTimeImmutable $d, $format, $language) {
	$l = isset(self::MONTHS[$language]) ? $language : 'en';
	return preg_replace_callback('/\[([^\]]*)\]|YYYY|YY|MMMM|MMM|MM|M|DD|D|dddd|ddd|HH|H|hh|h|mm|ss|A|Z/', fn($m) => match ($m[0]) {
	    'YYYY' => $d->format('Y'),
	    'YY' => $d->format('y'),
	    'MMMM' => self::MONTHS[$l][(int)$d->format('n') - 1],
	    'MMM' => self::MONTHS_SHORT[$l][(int)$d->format('n') - 1],
	    'MM' => $d->format('m'),
	    'M' => $d->format('n'),
	    'DD' => $d->format('d'),
	    'D' => $d->format('j'),
	    'dddd' => self::DAYS[$l][(int)$d->format('w')],
	    'ddd' => self::DAYS_SHORT[$l][(int)$d->format('w')],
	    'HH' => $d->format('H'),
	    'H' => $d->format('G'),
	    'hh' => $d->format('h'),
	    'h' => $d->format('g'),
	    'mm' => $d->format('i'),
	    'ss' => $d->format('s'),
	    'A' => $d->format('A'),
	    'Z' => $d->format('P'),
	    default => $m[1],
	}, $format);
    }

    private static function add(\DateTimeImmutable $d, $n, $unit) {
	switch($unit) {
	    case 'minutes':
	    case 'hours':
		return $d->setTimestamp($d->getTimestamp() + $n * ($unit === 'hours' ? 3600 : 60));
	    case 'weeks':
		return $d->modify(sprintf('%+d days', $n * 7));
	    case 'months':
	    case 'years':
		//the last day of a shorter month: 31 January + 1 month is 28 February, not 3 March
		$first = $d->modify('first day of this month')->modify(sprintf('%+d months', $unit === 'years' ? $n * 12 : $n));
		return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), min((int)$d->format('j'), (int)$first->format('t')));
	    case 'workdays':
		$d = $d->modify(sprintf('%+d days', intdiv($n, 5) * 7));
		$step = $n < 0 ? '-1 day' : '+1 day';
		//whole weeks from a Saturday or Sunday end on one: back to the working day before (after, when subtracting)
		if ($n !== 0 && $n % 5 === 0) {
		    while ((int)$d->format('N') > 5)
			$d = $d->modify($n < 0 ? '+1 day' : '-1 day');
		}
		for ($left = abs($n % 5); $left > 0; ) {
		    $d = $d->modify($step);
		    if ((int)$d->format('N') < 6)
			$left--;
		}
		return $d;
	    default:
		return $d->modify(sprintf('%+d days', $n));
	}
    }

    //from $a until $b, negative when $b is before: minutes and hours exact (2 decimals), months and years complete ones, days, weeks and working days by the calendar's days
    private static function between(\DateTimeImmutable $a, \DateTimeImmutable $b, $unit) {
	if ($unit === 'minutes' || $unit === 'hours') {
	    $n = round(($b->getTimestamp() - $a->getTimestamp()) / ($unit === 'hours' ? 3600 : 60), 2);
	    return $n == (int)$n ? (int)$n : $n;
	}
	$sign = $b < $a ? -1 : 1;
	if ($sign < 0)
	    [ $a, $b ] = [ $b, $a ];
	if ($unit === 'months' || $unit === 'years') {
	    $months = ((int)$b->format('Y') - (int)$a->format('Y')) * 12 + (int)$b->format('n') - (int)$a->format('n');
	    if ($months > 0 && self::add($a, $months, 'months') > $b)
		$months--;
	    return $sign * ($unit === 'years' ? intdiv($months, 12) : $months);
	}
	$utc = new \DateTimeZone('UTC');
	$first = new \DateTimeImmutable($a->format('Y-m-d'), $utc);
	$days = intdiv((new \DateTimeImmutable($b->format('Y-m-d'), $utc))->getTimestamp() - $first->getTimestamp(), 86400);
	if ($unit === 'weeks')
	    return $sign * intdiv($days, 7);
	if ($unit === 'workdays') {
	    //those after the first date, up to the last
	    $n = intdiv($days, 7) * 5;
	    for ($i = 1; $i <= $days % 7; $i++)
		$n += ((int)$first->format('N') + $i - 1) % 7 < 5 ? 1 : 0;
	    return $sign * $n;
	}
	return $sign * $days;
    }
}
