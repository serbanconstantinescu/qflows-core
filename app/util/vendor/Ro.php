<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Romanian identifiers, shared by the plugins of Romanian services (ANAF, FGO; until 0.99.1039 RegionalRO's util\Anaf::cui):
    Ro::cui($v)   a CUI / CIF code (a company's tax code), its control digit checked: the digits (no RO), or null
*/

namespace util\vendor;

class Ro {
    //the weights of a CUI's control digit
    const CUI_KEY = '753217532';

    //a CUI / CIF code (spaces, an RO prefix allowed), its control digit checked: the digits, or null
    public static function cui($v) {
	$v = strtoupper(preg_replace('/\s+/', '', is_scalar($v) ? (string)$v : ''));
	if (str_starts_with($v, 'RO'))
	    $v = substr($v, 2);
	if (!preg_match('/^[1-9]\d{1,9}$/', $v))
	    return null;
	$body = str_pad(substr($v, 0, -1), 9, '0', STR_PAD_LEFT);
	$sum = 0;
	for ($i = 0; $i < 9; $i++)
	    $sum += (int)$body[$i] * (int)self::CUI_KEY[$i];
	$check = ($sum * 10) % 11;
	return ($check == 10 ? 0 : $check) === (int)substr($v, -1) ? $v : null;
    }
}
