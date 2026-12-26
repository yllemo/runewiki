<?php
if (empty($isAdmin) || !isset($adminSettings)) return;
$pluginConfig = Helpers::loadConfig($root . '/config/plugins.php');
$installed = $adminSettings->installed('plugins', 'plugin.php');
$mediaSettings = Helpers::loadConfig($root . '/config/media.php');
foreach (['grund', 'tema', 'plugins', 'bilder'] as $section):
?>
<div class="gbg-admin-panel" data-panel="<?= $section ?>" <?= $activeTab === $section ? '' : 'hidden' ?>>
    <h2><?= Helpers::e($tabLabels[$section]) ?></h2>
    <?php if ($activeTab === $section && ($_GET['saved'] ?? '') === '1'): ?>
        <p role="status" class="gbg-admin-success">Inställningarna har sparats.</p>
    <?php endif; ?>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="<?= $section ?>">
        <input type="hidden" name="action" value="save_admin_settings">
        <fieldset class="gbg-settings-fields">
        <?php if ($section === 'grund'): ?>
            <label>Startsida (sid-ID)
                <input type="text" name="start_page" required value="<?= Helpers::e($config['start_page'] ?? 'start') ?>">
            </label>
            <p>Ange en befintlig sida, till exempel <code>start</code> eller <code>hjalp:syntax</code>. Sidans läsbehörigheter gäller även på startsidan.</p>
            <label>Dokumentets språkkod
                <input type="text" name="language" required value="<?= Helpers::e($lang) ?>">
            </label>
            <p>Språkkoden används i HTML. Du ändrar gränssnittets texter under Texter.</p>
            <label>Tidszon
                <input type="text" list="admin-zones" required name="timezone" value="<?= Helpers::e($config['timezone'] ?? date_default_timezone_get()) ?>">
            </label>
            <datalist id="admin-zones">
                <?php foreach (DateTimeZone::listIdentifiers() as $zone): ?>
                    <option value="<?= Helpers::e($zone) ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <label>Antal tidigare versioner per sida
                <input type="number" min="1" required name="history_max_versions" value="<?= (int)($config['history_max_versions'] ?? 10) ?>">
            </label>
            <p>När historik är aktiverad under Webbplats rensas äldre versioner nästa gång sidan sparas.</p>
            <label><input type="checkbox" name="search_enabled" <?= ($config['search_enabled'] ?? true) ? 'checked' : '' ?>> Aktivera wikisökning och sökförslag</label>
            <label><input type="checkbox" name="cache_enabled" <?= ($config['cache_enabled'] ?? true) ? 'checked' : '' ?>> Cachelagra renderade sidor</label>
        <?php elseif ($section === 'tema'): ?>
            <p>Aktivt tema är <strong><?= Helpers::e($templates->activeTheme()) ?></strong>. Lägg nya teman i <code>/templates</code>.</p>
            <?php foreach ($adminSettings->themes() as $dir => $name): ?>
                <label><input type="radio" name="theme" required value="<?= Helpers::e((string)$dir) ?>" <?= $templates->activeTheme() === (string)$dir ? 'checked' : '' ?>>
                    <?= Helpers::e($name) ?> <?= $name !== (string)$dir ? '(' . Helpers::e((string)$dir) . ')' : '' ?>
                </label>
            <?php endforeach; ?>
        <?php elseif ($section === 'plugins'): ?>
            <p>Markera de plugins som ska vara aktiva. Nya plugins hämtas från <code>/plugins/&lt;namn&gt;/plugin.php</code>. Aktivera bara kod du litar på.</p>
            <?php foreach ($installed as $plugin): ?>
                <label><input type="checkbox" name="plugins[]" value="<?= Helpers::e($plugin) ?>" <?= !empty($pluginConfig[$plugin]['enabled']) ? 'checked' : '' ?>>
                    <?= Helpers::e($plugin) ?>
                </label>
            <?php endforeach; ?>
            <?php if (!$installed): ?><p>Inga plugins är installerade.</p><?php endif; ?>
            <?php foreach (array_diff(array_keys($pluginConfig), $installed) as $missing): ?>
                <p><?= Helpers::e((string)$missing) ?> saknas på servern. Inställningarna finns kvar.</p>
            <?php endforeach; ?>
        <?php else: ?>
            <label>Maximal bildstorlek i MB
                <input type="number" name="max_upload_size_mb" min="1" required value="<?= (int)($mediaSettings['max_upload_size_mb'] ?? 10) ?>">
            </label>
            <p>Serverns uppladdningsgräns gäller också.</p>
            <fieldset class="gbg-admin-fieldset">
                <legend>Tillåtna bildformat</legend>
                <?php foreach (AdminSettings::IMAGE_FORMATS as $format): ?>
                    <label><input type="checkbox" name="allowed_extensions[]" value="<?= $format ?>"
                        <?= in_array($format, $mediaSettings['allowed_extensions'] ?? AdminSettings::IMAGE_FORMATS, true) ? 'checked' : '' ?>> <?= strtoupper($format) ?></label>
                <?php endforeach; ?>
            </fieldset>
            <label><input type="checkbox" name="require_auth_to_upload" <?= !empty($mediaSettings['require_auth_to_upload']) ? 'checked' : '' ?>> Kräv inloggning för att ladda upp eller ta bort bilder även när wikin är öppen för redigering</label>
        <?php endif; ?>
        </fieldset>
        <button type="submit" class="gbg-btn gbg-btn-primary">Spara inställningar</button>
    </form>
</div>
<?php endforeach; ?>
