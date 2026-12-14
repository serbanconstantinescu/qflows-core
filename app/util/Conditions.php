<?php

/*
    conditions { key, operator, value }, all or any of them ($match).
    The operators are the fields' (sys\fields\Field::$ops['eval']:
	eq ne gt gte lt lte contains startsWith in empty notEmpty;
	a field type allows some of them, the base field all).
	One meaning everywhere:
	    operators($type) [ operator => label ] of field type $type (null: the base field, every operator)
	    holds($left, $operator, $right) one comparison: numbers when both sides are numeric, else text; contains / startsWith ignore case; a list on the left:
		contains = one of its items, in = one of its items in the values, empty = no items
	    test($conditions, $match, $values)        evaluates them against an object / a set of variables ($values: array, or a model: its data())
	    query($conditions, $match, $field, $strict, $render) the MongoDB query of them (see query)
*/
namespace util;

class Conditions {

    public static function operators($type = null) {
	$class = $type ? 'sys\\fields\\Field_' . $type : null;
	$field = $class && class_exists($class) ? \sys\fields\Field::create([ 'type' => $type ]) : new \sys\fields\Field([]);
	return (array)($field->ops['eval'] ?? []);
    }

    //a value that counts as empty: missing, '', false, no items, only whitespace
    private static function isEmpty($v) {
	if (is_array($v))
	    return count($v) == 0;
	return $v === null || $v === false || trim(\util\Expression::toText($v)) === '';
    }

    //the values of `in`: a list, or comma-separated text
    private static function values($v) {
	if (is_array($v))
	    return array_values(array_map([ \util\Expression::class, 'toText' ], $v));
	return array_values(array_filter(array_map('trim', explode(',', \util\Expression::toText($v))), fn($s) => $s !== ''));
    }

    public static function holds($left, $operator, $right) {
	if ($operator === 'empty' || $operator === 'notEmpty')
	    return ($operator === 'empty') === self::isEmpty($left);
	if ($operator === 'in') {
	    $in = self::values($right);
	    if (is_array($left))
		return (bool)array_intersect(array_map([ \util\Expression::class, 'toText' ], $left), $in);
	    return in_array(\util\Expression::toText($left), $in, true);
	}
	$right = \util\Expression::toText($right);
	if (is_array($left) && array_is_list($left)) {
	    if ($operator === 'contains')
		return in_array(mb_strtolower($right), array_map(fn($x) => mb_strtolower(\util\Expression::toText($x)), $left), true);
	}
	$left = \util\Expression::toText($left);
	$numeric = is_numeric($left) && is_numeric($right);
	$cmp = $numeric ? ((float)$left <=> (float)$right) : strcmp($left, $right);
	return match($operator) {
	    'eq' => $cmp == 0,
	    'ne' => $cmp != 0,
	    'gt' => $cmp > 0,
	    'gte' => $cmp >= 0,
	    'lt' => $cmp < 0,
	    'lte' => $cmp <= 0,
	    'contains' => $right !== '' && mb_stripos($left, $right) !== false,
	    'startsWith' => $right !== '' && mb_stripos($left, $right) === 0,
	    default => throw new \ErrorException("Conditions: unknown operator `{$operator}`"),
	};
    }

    public static function test(array $conditions, $match, $values) {
	if ($values instanceof \sys\BaseModel)
	    $values = $values->data();
	$any = $match === 'any';
	foreach($conditions as $c) {
	    $left = is_array($values) ? ($values[(string)($c['key'] ?? '')] ?? null) : null;
	    if (self::holds($left, (string)($c['operator'] ?? 'eq'), $c['value'] ?? '') === $any)
		return $any;
	}
	return !$any;
    }

    //CLD: 2026-12-04T10:00:00Z: the one MongoDB query of conditions, for the data grids' filter and search (controllers\DataTrait), the Data Table step
    //(models\node\NodeAppTable) and MCP query_table (util\mcp\ServerTools). A condition: { key (or column), operator (default eq), value }; one without a key is skipped.
    //$field($name) gives the sys\fields\Field of a name, null: unknown (or not allowed); the query is on the field's key (e.g. a data table's id: _id), its castItem (a list field's
    //items match one value: MongoDB compares a list's items), its operators. $strict: an unknown field or an operator the field does not have is an \ErrorException (a step's settings, an agent's call); else they and
    //the non-scalar values are skipped (a browser's request). $render: the values through it (expressions). `in` takes a list, or comma-separated text
    public static function query(array $conditions, $match, callable $field, $strict = true, ?\Closure $render = null) {
	$parts = [];
	foreach($conditions as $c) {
	    if (!is_array($c))
		continue;
	    $name = trim((string)($c['key'] ?? $c['column'] ?? ''));
	    if ($name === '')
		continue;
	    $op = (string)($c['operator'] ?? 'eq');
	    $value = $c['value'] ?? '';
	    $f = $field($name);
	    if (!$f) {
		if ($strict)
		    throw new \ErrorException("Conditions: unknown field `{$name}`");
		continue;
	    }
	    if (!isset($f->ops['eval'][$op])) {
		if ($strict)
		    throw new \ErrorException("Conditions: `{$op}` is not an operator of `{$name}`");
		continue;
	    }
	    if (!$strict && !is_scalar($value))
		continue;
	    if ($render)
		$value = $render($value);
	    $key = (string)$f->key;
	    $text = preg_quote(\util\Expression::toText($value));
	    //CLD: 2026-12-04T10:00:00Z: a value the field cannot hold (it casts to null: not one of a select's choices, not an id) is not "no value": eq finds no row,
	    //ne every row, `in` leaves it out (none left: no row)
	    $item = in_array($op, [ 'eq', 'ne' ], true) ? $f->castItem($value) : null;
	    $none = $item === null && !self::isEmpty($value);
	    //CLD: 2026-12-14T10:00:00+02:00: a switch / checkbox is off when false or not set (both shown Off / No, as `empty`): eq / ne off are "not true" / true
	    if (($f instanceof \sys\fields\Field_switch || $f instanceof \sys\fields\Field_checkbox) && in_array($op, [ 'eq', 'ne' ], true)) {
		$parts[] = ($item === true) === ($op === 'eq') ? [ $key => true ] : [ $key => [ '$ne' => true ] ];
		continue;
	    }
	    $parts[] = match($op) {
		'eq' => $none ? [ '_id' => null ] : [ $key => $item ],
		'ne' => $none ? [ '_id' => [ '$ne' => null ] ] : [ $key => [ '$ne' => $item ] ],
		'gt' => [ $key => [ '$gt' => $f->castItem($value) ] ],
		'gte' => [ $key => [ '$gte' => $f->castItem($value) ] ],
		'lt' => [ $key => [ '$lt' => $f->castItem($value) ] ],
		'lte' => [ $key => [ '$lte' => $f->castItem($value) ] ],
		'contains' => [ $key => new \MongoDB\BSON\Regex($text, 'i') ],
		'startsWith' => [ $key => new \MongoDB\BSON\Regex('^' . $text, 'i') ],
		'in' => [ $key => [ '$in' => array_values(array_filter(array_map([ $f, 'castItem' ], self::values($value)), fn($x) => $x !== null)) ] ],
		'empty' => [ $key => [ '$in' => [ null, '', [] ] ] ],
		'notEmpty' => [ $key => [ '$nin' => [ null, '', [] ] ] ],
	    };
	}
	if (!$parts)
	    return [];
	return [ $match === 'any' ? '$or' : '$and' => $parts ];
    }
}
