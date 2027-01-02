<?php

/*
    CLD: 2027-01-02T15:00:00Z: a file that an execution keeps for itself, not one of its project's Files: an AI step's conversation waiting for approval (NodeAppAi::saveBlob).
    A variant of FileEntry of its own, so that it can have its account and project in the metadata (findOwned needs them) and still not be listed, read by a step, the API or
    the Files pages, counted in the account's files or stop the delete of its project: these look for File, or for FileEntry without it
*/

namespace models;

class RunFile extends File {

    //$options['metadata']: aid and project (the execution's) and what tells which file it is. No limit of the tier applies. aid and project are set together with the
    //variant, after the upload: until then it would be a file of the project => its id
    public static function createFromStream($filename, $stream, $options = []) {
	$meta = $options['metadata'] ?? [];
	if (empty($meta['aid']))
	    throw new \ErrorException('a file of an execution needs its account');
	$id = self::_bucket()->uploadFromStream($filename, $stream, [ 'metadata' => array_diff_key($meta, [ 'aid' => 1, 'project' => 1 ]) ]);
	\V::app()->om->updateOne('FileEntry', [ '_id' => $id ], [ '$set' => [ '__variant' => 'RunFile', 'metadata.aid' => $meta['aid'], 'metadata.project' => $meta['project'] ?? null ] ]);
	return $id;
    }
}
