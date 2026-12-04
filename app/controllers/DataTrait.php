<?php

namespace controllers;

trait DataTrait {

    //the field `$key` of $o if it exists and the current user may read it, else null;
    //filtering/sorting/searching on unreadable fields (e.g. User password, tfa_secret) leaked their values through nRecords
    private function __readableField($o, $key) {
	if (!is_string($key) || !isset($o->schema[$key]))
	    return null;

	$f = $o->schema[$key];
	//an encrypted field's stored value is ciphertext: never searched, filtered or sorted on
	if (!empty($f->encrypt))
	    return null;
	return $f->checkAccess(\V::app()->user->_id, 'read') ? $f : null;
    }

    //the request's search, filter, sort and page as [ query, options ] for om->find on the objects of $o
    //CLD: 2026-11-27T10:00:00+02:00: $sortFirst: keys sorted on before the request's sort (e.g. the folders before the files: [ '__variant' => -1 ]), then by $sortFirst's own
    private function __listQuery($o, $sys_query = [], $sortFirst = []) {
	$req = \V::app()->request;

	$options = [];
	$skip = $req->query['__skip'] ?? null;
	if ($skip !== null)
	    $options['skip'] = intval($skip);
	$limit = $req->query['__limit'] ?? null;
	if ($limit !== null)
	    $options['limit'] = intval($limit);
	$sort = [ '_id' => 1];
	$sortField = $req->query['__sortField'] ?? null;
	$sortDir = $req->query['__sortDir'] ?? null;
	//sort only by _id or a readable field (sort order also reveals values)
	if ($sortField !== null && $sortDir !== null && ($sortField === '_id' || $this->__readableField($o, $sortField)))
	    $options['sort'] = [ $sortField => $sortDir == 'asc' ? 1 : -1 ];
	if ($sortFirst)
	    $options['sort'] = array_merge($sortFirst, $options['sort'] ?? []);

	$query = [];
	if (!$o->config('global'))
	    $query['aid'] = $this->account->_id;

	$search = $req->query['__search'] ?? '';
	//search only readable fields, as literal text
	if (is_string($search) && $search !== '') {
	    //`contains` conditions on the fields, any of them (util\Conditions); a field without `contains` is not searched
	    $sq = [];
	    foreach($o->schema as $f) {
		if (!in_array($f->type, [ 'text', 'textarea', 'email', 'select' ]) || !isset($f->ops['eval']['contains']))
		    continue;
		if (!$this->__readableField($o, $f->key))
		    continue;

		$sq[] = [ 'key' => $f->key, 'operator' => 'contains', 'value' => $search ];
	    }

	    //no searchable field: match nothing rather than everything
	    $query['$or'] = $sq ? \util\Conditions::query($sq, 'any', fn($k) => $o->schema[$k] ?? null)['$or'] : [ [ '_id' => null ] ];
	}

	//CLD: 2026-12-04T10:00:00Z: the filter: all of its conditions { key, operator, value } (util\Conditions::query, not strict: malformed rows, fields not readable
	//and operators a field does not have are skipped)
	$filter = $req->query['__filter'] ?? [];
	if (is_array($filter) && $filter)
	    $query = array_merge($query, \util\Conditions::query($filter, 'all', fn($k) => $this->__readableField($o, $k), false));

	//add system query
	$query = array_merge($query, $sys_query);

	return [ $query, $options ];
    }

    //CLD: 2026-11-27T10:00:00+02:00: $sortFirst as __listQuery's; $more($o): more keys of an object's record (e.g. the path of a file's folder)
    private function __data($objectName, $sys_query = [], $sortFirst = [], ?\Closure $more = null) {

	$response = [ 'nRecords' => 0, 'data' => [] ];

	$o = \V::app()->om->create($objectName, [ 'aid' => $this->account->_id ]);
	[ $query, $options ] = $this->__listQuery($o, $sys_query, $sortFirst);

	$response['nRecords'] = \V::app()->om->count($objectName, $query);
	$objs = \V::app()->om->find($objectName, $query, $options);

	foreach($objs as $o) {
	    $record = [];
	    //only the readable fields
	    foreach($o->schema as $key => $field) {
		if ($field->checkAccess(\V::app()->user->_id, 'read')) {
		    $record[$key] = $field->display();
		    //the dates also as ISO 8601 (_iso.<key>), for the browser to read (app.formatter.timeAgo): the shown text is in the account's format
		    if ($field instanceof \sys\fields\Field_datetime)
			$record['_iso'][$key] = \util\Format::datetime($o->$key, DATE_ATOM);
		}
	    }
	    $record['_id'] = (string)$o->_id;
	    if ($more)
		$record = $more($o) + $record;

	    $response['data'][] = $record;
	}

	return $response;
    }
}