<?php
//file page - details, image preview (images only), download

$this->pageTitle = \V::t('File: {:name}', [ 'name' => $file->filename ]);

$name = \V::app()->html->escape($file->filename);
$contentUrl = \V::app()->createUrl('/file/content', [ 'id' => $file->_id ]);
$downloadUrl = \V::app()->createUrl('/file/content', [ 'id' => $file->_id, 'download' => 1 ]);

//CLD: 2026-11-27T10:00:00+02:00: Files, the folders the file is in (each opens it), the file
$crumbs = [ [ 'label' => \V::t('Home'), 'href' => '/site/index' ], [ 'label' => \V::t('Files'), 'href' => '/file/list' ] ];
foreach($file->folders() as $f)
    $crumbs[] = [ 'label' => \V::app()->html->escape((string)$f->filename), 'href' => \V::app()->createUrl('/file/list', [ 'folder' => $f->_id ]) ];
$crumbs[] = [ 'label' => $name ];

//the preview: image, viewer (its script below) or none
$extension = $file->extension();
$viewers = [ 'pdf' => 'PdfViewer', 'docx' => 'DocxViewer', 'xlsx' => 'XlsxViewer' ];
$preview = in_array($extension, [ 'png', 'jpg', 'jpeg', 'gif', 'webp' ], true) ? 'image' : (isset($viewers[$extension]) ? 'viewer' : 'none');

if ($preview === 'viewer')
    \V::app()->cs->addPageScript("new app.{$viewers[$extension]}('#preview', { url: '{$contentUrl}' });");
?>
<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => $crumbs ]))->render() ?>
    <div class="spacer"></div>
    <div>
	<!-- no-pjax: a download is not a page -->
	<?php //the text in .btn-label (only the icon on phones) ?>
	<a href="<?= $downloadUrl ?>" class="btn btn-sm btn-primary" no-pjax><i class="bi bi-download me-1"></i><span class="btn-label"><?= \V::t('Download') ?></span></a>
    </div>
</div>

<div class="main-body p-4">
    <div class="row">
	<div class="col-lg-9">
	    <?php if ($preview === 'image'): ?>
	    <div class="border rounded p-2 text-center bg-body-tertiary">
		<img src="<?= $contentUrl ?>" alt="<?= $name ?>" class="img-fluid" style="max-height: 75vh">
	    </div>
	    <?php elseif ($preview === 'viewer'): ?>
	    <div id="preview"></div>
	    <?php else: ?>
	    <div class="border rounded p-5 text-center text-muted">
		<i class="bi bi-file-earmark fs-1 d-block mb-2"></i>
		<?= \V::t('No preview for this file type.') ?>
	    </div>
	    <?php endif; ?>
	</div>

	<div class="col-lg-3">
	    <dl class="mb-0">
		<dt><?= \V::t('Name') ?></dt>
		<dd class="text-break"><?= $name ?></dd>
		<dt><?= \V::t('Size') ?></dt>
		<dd><?= $file->schema['length']->display() ?></dd>
		<dt><?= \V::t('Type') ?></dt>
		<dd><?= \V::app()->html->escape((string)$file->type) ?></dd>
		<dt><?= \V::t('Owner') ?></dt>
		<dd><?= $file->schema['owner']->display() ?></dd>
		<dt><?= \V::t('Uploaded') ?></dt>
		<dd class="mb-0"><?= $file->schema['created_at']->display() ?></dd>
	    </dl>
	</div>
    </div>
</div>
