<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the base of the ANAF plugin's steps (not registered itself), on the core's models\node\NodeAppOperations (until 0.99.1039 RegionalRO's NodeAppRo):
	- the ANAF credential (capability `anaf`, for the operations of CREDENTIAL_OPS): its client util\Anaf in $anaf (connect())
	- the dates of Romania (TZ); cifOf(): the CIF of a setting, else the credential's; xmlOf(): an XML setting, as text or as a project file ({{ file }} of another step, or its id)
*/

namespace plugins\ANAF\models\node;

abstract class NodeAppAnaf extends \models\node\NodeAppOperations {
    public static $icon = 'bi-flag';
    public static $category = 'regional';
    const TZ = 'Europe/Bucharest';
    //the largest XML read from a setting or a file
    const MAX_XML = 20 * 1024 * 1024;

    public static $capability = 'anaf';
    public static $credentialLabel = 'ANAF credential';

    //the credential's client (util\Anaf)
    protected $anaf = null;

    protected function connect() {
	$this->anaf = new \plugins\ANAF\util\Anaf($this->cred, $this->timeout);
    }

    //the CIF of setting $key, else the credential's: its digits (util\vendor\Ro::cui)
    protected function cifOf(\Closure $text, $key = 'cif') {
	$raw = $text($key);
	if ($raw === '' && $this->cred)
	    $raw = trim((string)$this->cred->cif);
	if ($raw === '')
	    throw new \RuntimeException('CIF: none given, and the credential has none');
	$cif = \util\vendor\Ro::cui($raw);
	if ($cif === null)
	    throw new \RuntimeException('CIF: not a valid CUI / CIF: `' . mb_substr($raw, 0, 20) . '`');
	return $cif;
    }

    //an XML setting: the text, or a project file (an object { id, ... } of another step, or a file id): [ xml, name ]
    protected function xmlOf(\Closure $value, $key = 'xml', $label = 'XML') {
	$v = $value($key);
	$id = is_array($v) ? (string)($v['id'] ?? '') : trim(\util\Expression::toText($v));
	if ($id !== '' && \util\Validator::rule('oid', $id)) {
	    $file = \V::app()->om->findOne('File', [ '_id' => $id, 'metadata.aid' => $this->exec->aid, 'metadata.project' => $this->exec->project ]);
	    if (empty($file))
		throw new \RuntimeException("{$label}: no project file `{$id}`");
	    if ((int)$file->length > self::MAX_XML)
		throw new \RuntimeException("{$label}: `{$file->filename}` is larger than " . (self::MAX_XML >> 20) . ' MB');
	    $fh = fopen('php://temp', 'w+b');
	    \models\File::_bucket()->downloadToStream($file->_id, $fh);
	    rewind($fh);
	    $xml = (string)stream_get_contents($fh);
	    fclose($fh);
	    return [ $xml, (string)$file->filename ];
	}
	$xml = is_array($v) ? '' : trim(\util\Expression::toText($v));
	if ($xml === '')
	    throw new \RuntimeException("{$label}: none given");
	if (strlen($xml) > self::MAX_XML)
	    throw new \RuntimeException("{$label}: larger than " . (self::MAX_XML >> 20) . ' MB');
	if ($xml[0] !== '<')
	    throw new \RuntimeException("{$label}: not XML, nor a project file");
	return [ $xml, '' ];
    }
}
