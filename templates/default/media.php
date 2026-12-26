<?php
/**
 * templates/default/media.php
 *
 * Mediahanterare: vid /images/<namespace> visas (och kan laddas upp till) det
 * namespacet; vid /images (utan namespace i URL:en) visas en global
 * översikt över ALLA namespaces med media på en gång, grupperat med en
 * rubrik per namespace. Bilder visas som miniatyrer i ett rutnät; övriga
 * filtyper som ikonkort. Uppladdningsformuläret visas bara om $canUpload
 * är true (Wiki::canEditNamespace() — kräver inloggning OCH rätt grupp
 * när auth_enabled = true, se config/acl.php).
 *
 * Bildväljaren i editorn (edit.php:s "Bläddra i media"-knapp) är en egen
 * inbäddad modal där, byggd direkt från $allMedia — den återanvänder INTE
 * den här sidan.
 *
 * $groupedFiles kommer från Wiki::handleMediaList():
 *   [namespace => [{id, mediaId (MediaId), isImage (bool), size (bytes)}, ...], ...]
 * (rotnivåns filer ligger under nyckeln '').
 *
 * $uploadMessage: sätts av Wiki::handleMediaUpload(), som
 * renderar DEN HÄR mallen direkt i samma svar efter ett uppladdnings-
 * försök (ingen redirect).
 *
 * $canEditByNamespace: [namespace => bool] — redigeringsrätt per
 * namespace i $groupedFiles (kan skilja sig mellan namespaces i den
 * globala översikten när ACL/grupper är i bruk, se config/acl.php).
 * Styr borttagningsknappen per rad; $canUpload (en enda bool, alltid för
 * $namespace/roten) styr bara uppladdningsformuläret högst upp.
 */
$isGlobalView = $namespace === '';
// Match directory URLs directly so a DirectorySlash redirect cannot discard the POST body.
$uploadTarget = '/images/' . ($namespace !== '' ? str_replace(':', '/', $namespace) . '/' : '');
$hasAnyFiles  = false;
foreach ($groupedFiles as $groupItems) {
    if (!empty($groupItems)) {
        $hasAnyFiles = true;
        break;
    }
}
?>
<div class="wiki-media">
    <header class="gbg-media-header">
        <div>
            <h1>Mediahanterare</h1>
            <p><?= $isGlobalView ? 'Alla mappar' : 'Mapp: ' . Helpers::e($namespace) ?> · <?= array_sum(array_map('count', $groupedFiles)) ?> filer</p>
        </div>
        <?php if ($canUpload ?? false): ?>
            <button type="button" class="gbg-btn gbg-btn-outline" data-svg-new="<?= Helpers::e($namespace) ?>">Skapa SVG</button>
        <?php endif; ?>
    </header>

    <?php if ($canUpload ?? false): ?>
    <section class="gbg-media-upload" aria-labelledby="media-upload-title">
    <h2 id="media-upload-title">Ladda upp bild</h2>
    <p>Filen sparas i <?= $isGlobalView ? 'rotmappen' : Helpers::e($namespace) ?>.</p>
    <form class="gbg-form gbg-media-upload-form" method="post" action="<?= Helpers::e($uploadTarget) ?>?do=upload" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input aria-label="Välj bild att ladda upp" aria-describedby="media-upload-formats" type="file" name="upload" accept="<?= Helpers::e(!empty($formats) ? '.' . implode(',.', $formats) : 'image/*') ?>" required>
        <button type="submit" class="gbg-btn gbg-btn-primary">Ladda upp<?= $isGlobalView ? ' (till roten)' : '' ?></button>
    </form>
    <p id="media-upload-formats" class="gbg-hint"><?= Helpers::e(strtoupper(implode(', ', $formats ?? []))) ?></p>
    </section>
    <?php else: ?>
        <p class="gbg-admin-lead">
            <a href="/?do=login&redirect_to=<?= urlencode($uploadTarget) ?>">Logga in</a> för att kunna ladda upp filer.
        </p>
    <?php endif; ?>

    <?php if (!empty($uploadMessage)): ?>
        <?php $uploadOk = !str_starts_with($uploadMessage, 'Fel:') && !str_starts_with($uploadMessage, 'AVBRUTEN'); ?>
        <div class="gbg-alert <?= $uploadOk ? 'gbg-alert-success' : 'gbg-alert-danger' ?>"><?= Helpers::e($uploadMessage) ?></div>
    <?php endif; ?>

    <?php if (!$hasAnyFiles): ?>
        <p class="gbg-media-empty"><?= $isGlobalView ? 'Inga filer uppladdade någonstans ännu.' : 'Inga filer uppladdade i det här namespacet ännu.' ?></p>
    <?php else: ?>
        <?php foreach ($groupedFiles as $ns => $files): ?>
            <?php if (empty($files)): continue; endif; ?>
            <?php if ($isGlobalView): ?>
                <h2 class="gbg-media-ns-heading">
                    <a href="/images/<?= Helpers::e(str_replace(':', '/', $ns)) ?>"><?= $ns !== '' ? Helpers::e($ns) : '(rot)' ?></a>
                    <span class="gbg-admin-flag"><?= count($files) ?></span>
                </h2>
            <?php endif; ?>
            <div class="gbg-media-grid">
                <?php foreach ($files as $f): ?>
                    <?php $mediaId = $f['mediaId']; ?>
                    <div class="gbg-media-item">
                        <a class="gbg-media-thumb" href="<?= Helpers::e($mediaId->url()) ?>" target="_blank" rel="noopener" title="Öppna <?= Helpers::e($mediaId->filename()) ?> i ny flik">
                            <?php if ($f['isImage']): ?>
                                <img class="gbg-lightbox-img" src="<?= Helpers::e($mediaId->url()) ?>" alt="<?= Helpers::e($mediaId->filename()) ?>" loading="lazy">
                            <?php else: ?>
                                <span class="gbg-media-icon" aria-hidden="true">📄</span>
                            <?php endif; ?>
                        </a>
                        <div class="gbg-media-meta">
                            <span class="gbg-media-name" title="<?= Helpers::e($mediaId->filename()) ?>"><?= Helpers::e($mediaId->filename()) ?></span>
                            <span class="gbg-media-size"><?= Helpers::e(Helpers::formatBytes($f['size'])) ?></span>
                        </div>
                        <code class="gbg-media-embed" title="Klistra in i sidans Markdown för att bädda in filen">{{<?= Helpers::e($f['id']) ?>}}</code>
                        <?php if ($canEditByNamespace[$ns] ?? ($canUpload ?? false)): ?>
                            <div class="gbg-media-item-actions">
                            <?php if (str_ends_with(strtolower($mediaId->filename()), '.svg')): ?>
                            <button type="button" class="gbg-btn gbg-btn-outline" data-svg-open="<?= Helpers::e($f['id']) ?>">Redigera SVG</button>
                            <?php endif; ?>
                            <?php $usageCount = count($f['references']) + count($f['siteUses']); ?>
                            <form class="gbg-media-delete" method="post" action="<?= Helpers::e($uploadTarget) ?>?do=delete"
                                  data-filename="<?= Helpers::e($mediaId->filename()) ?>"
                                  data-usage="<?= $usageCount ?>"
                                  onsubmit="return confirm('Ta bort ' + this.dataset.filename + '? Bilden har ' + this.dataset.usage + ' referenser. Den tas bort permanent och försvinner där den används.');">
                                <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
                                <input type="hidden" name="media_id" value="<?= Helpers::e($f['id']) ?>">
                                <button type="submit" class="gbg-btn gbg-btn-outline" aria-label="Ta bort <?= Helpers::e($mediaId->filename()) ?>">Ta bort</button>
                            </form>
                            </div>
                        <?php endif; ?>
                        <details class="gbg-media-references">
                            <summary>Används på <?= count($f['references']) ?> sidor<?= $f['siteUses'] ? ' · webbplatsikon/logotyp' : '' ?></summary>
                            <?php if (!$f['references'] && !$f['siteUses']): ?><p>Inga referenser hittades.</p><?php endif; ?>
                            <ul>
                                <?php foreach ($f['references'] as $source): ?>
                                    <li><a href="<?= Helpers::e($source['url']) ?>" title="<?= Helpers::e($source['id']) ?>"><?= Helpers::e($source['title']) ?></a></li>
                                <?php endforeach; ?>
                                <?php foreach ($f['siteUses'] as $label): ?><li><?= Helpers::e($label) ?></li><?php endforeach; ?>
                            </ul>
                        </details>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php $svgNamespace = $namespace; include __DIR__ . '/svg-editor.php'; ?>
