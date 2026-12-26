<?php
/**
 * admin/index.php
 *
 * Enkel adminpanel — egen front controller (som chat/index.php), men
 * återanvänder wikins vanliga sid-layout eftersom det bara är en vanlig,
 * skrollande innehållssida. Organiserad i flikar (klient-JS växlar dem
 * utan sidladdning; servern minns senast aktiva flik över ett POST-svar
 * via ett dolt 'active_tab'-fält, se $activeTab nedan) så varje flik
 * håller sig kort istället för en enda lång sida:
 *
 *   - Mitt lösenord   — byt eget lösenord (sparas alltid som bcrypt-hash)
 *   - Användare       — skapa/ta bort inloggningsanvändare, sätt vilka
 *                        grupper (config/acl.php) varje konto tillhör —
 *                        styr läs-/redigeringsrätt per namespace, se
 *                        core/Acl.php/Wiki::canEditNamespace()
 *   - Texter          — alla UI-texter (Helpers::defaultStrings()), skriver
 *                        config/strings.php
 *   - Webbplats       — sitenamn, header-/footer-logotyp (uppladdning),
 *                        auth_enabled, inloggningens livslängd, export av
 *                        /content — skriver config/config.php
 *
 * Endast gruppen admin har full åtkomst. Övriga inloggade får hantera
 * sitt lösenord och sin MCP-nyckel, även när wikin är öppen för redigering.
 */

$root = dirname(__DIR__);

spl_autoload_register(function (string $class) use ($root) {
    $path = $root . '/core/' . $class . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

$config    = require $root . '/config/config.php';
if (isset($config['timezone'])) date_default_timezone_set($config['timezone']);
$siteName  = $config['site_name'] ?? 'RuneWiki';
$lang      = $config['language'] ?? 'sv';
$theme     = $config['theme'] ?? 'default';
$templates = new TemplateEngine($root . '/templates', $theme);
$assetUrl  = fn (string $p) => $templates->assetUrl($p);
$auth      = new Auth($root . '/data/users/users.php', (bool) ($config['auth_enabled'] ?? false), (int) ($config['session_lifetime_days'] ?? 30));
$strings   = Helpers::resolveStrings($root, $siteName);

// Gate: måste vara inloggad. Kollar currentUser() direkt (inte canEdit()),
// så adminpanelen alltid kräver session — även om auth_enabled skulle
// vara false, ska inte VEM SOM HELST kunna styra konton/inställningar.
if (!$auth->currentUser()) {
    header('Location: /?do=login&redirect_to=' . rawurlencode('/admin/'));
    exit;
}
$currentUser = $auth->currentUser();
if (!$auth->userExists($currentUser)) {
    $auth->logout();
    header('Location: /?do=login');
    exit;
}
header('Cache-Control: no-store');
$mcpKeys = new McpKeys($root . '/data/users/mcp', $auth);
$newMcpKey = null;
$isAdmin = in_array('admin', $auth->groupsFor($currentUser), true);
$accountTabs = ['konto' => 'Lösenord', 'mcp' => 'MCP-nyckel'];
// Kontrollera före alla specialvägar, inklusive export via GET och fil-API:er.
// En angiven flik ger aldrig i sig behörighet att utföra en åtgärd.
if (!$isAdmin) {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $personalActions = ['change_password', 'create_mcp_key', 'revoke_mcp_key'];
    if (isset($_GET['do']) || isset($_GET['new_okr'])
        || !in_array($_GET['tab'] ?? 'konto', array_keys($accountTabs), true)
        || !in_array($_POST['active_tab'] ?? 'konto', array_keys($accountTabs), true)
        || !in_array($method, ['GET', 'HEAD', 'POST'], true)
        || ($method === 'POST' && !in_array($_POST['action'] ?? '', $personalActions, true))) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Gruppen admin krävs för den här åtgärden.');
    }
}
// A manual sync takes the exclusive files lock itself. Editing APIs still need the shared lock.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (isset($_GET['do']) || !in_array($_POST['action'] ?? '', ['git_test', 'git_sync'], true))) {
    GitStorage::writer($root);
}

if (($_GET['do'] ?? '') === 'content_files') require __DIR__ . '/content-files-api.php';

if (($_GET['do'] ?? '') === 'import_api') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); throw new RuntimeException('Import kräver POST.'); }
        if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            throw new RuntimeException(empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
                ? 'Servern nekade uppladdningsdelen. Kontrollera post_max_size, upload_max_filesize och proxygränsen.'
                : 'Sessionen har gått ut eller CSRF-token saknas. Ladda om adminpanelen.');
        }
        $result = ImportUpload::handle($root, $currentUser, (string) ($_POST['action'] ?? ''), $_POST, $_FILES);
        echo json_encode(['ok' => true, 'job' => $result]);
    } catch (Throwable $e) {
        if (http_response_code() < 400) http_response_code(422);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

/**
 * ?do=export_content — packar hela /content (alla .md-sidor, oavsett
 * namespace) i en .zip och skickar den som nedladdning. Ren läsning, så
 * en GET räcker (som Wiki::handleDownload för enskilda sidor) — sidan
 * kräver ändå inloggning via auth-gaten ovan.
 */
function exportContentZip(string $contentDir, string $siteName): void
{
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        echo 'PHP-tillägget "zip" saknas på servern, kan inte skapa zip-filen.';
        return;
    }

    $tmpFile = tempnam(sys_get_temp_dir(), 'runewiki_export_');
    $zip = new ZipArchive();
    if ($tmpFile === false || $zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        echo 'Kunde inte skapa zip-filen.';
        return;
    }

    if (is_dir($contentDir)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($files as $file) {
            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($contentDir))), '/');
            $localPath = 'content/' . $relative;
            if ($file->isDir()) {
                $zip->addEmptyDir($localPath);
            } else {
                $zip->addFile($file->getPathname(), $localPath);
            }
        }
    }
    $zip->close();

    $exportName = trim(preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '-', $siteName) ?? '', " .\t\n\r\0\x0B");
    $filename = ($exportName !== '' ? $exportName : 'RuneWiki') . '-' . date('Y-m-d') . '.zip';
    $asciiFilename = preg_replace('/[^\x20-\x7E]/', '_', $filename);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $asciiFilename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . filesize($tmpFile));
    readfile($tmpFile);
    unlink($tmpFile);
}

if (($_GET['do'] ?? '') === 'export_content') {
    exportContentZip($root . '/content', $siteName);
    exit;
}

/**
 * Riktad textersättning av en enkel 'nyckel' => värde,-rad i config.php.
 * Bevarar alla kommentarer/formatering i övrigt — till skillnad från att
 * skriva om hela filen med var_export(), vilket skulle radera dem.
 * $phpLiteral ska vara redan PHP-formaterad (t.ex. via var_export()
 * eller bokstavligen "true"/"false").
 */
function patchConfigValue(string $configPath, string $key, string $phpLiteral): bool
{
    $src = file_get_contents($configPath);
    if ($src === false) {
        return false;
    }
    $pattern = "/'" . preg_quote($key, '/') . "'(\s*)=>(\s*)[^,]+,/";
    if (!preg_match($pattern, $src)) {
        // Existing installations do not yet have the optional favicon setting.
        if (in_array($key, ['colab_feedback_require_login', 'colab_require_login', 'favicon', 'external_links_new_tab', 'distinct_link_colors', 'internal_link_color', 'external_link_color', 'session_lifetime_days'], true) && preg_match('/\breturn\s*\[/', $src, $match, PREG_OFFSET_CAPTURE)) {
            $start = $match[0][1] + strlen($match[0][0]);
            $patched = substr($src, 0, $start) . "\n    '" . $key . "' => " . $phpLiteral . ',' . substr($src, $start);
            return file_put_contents($configPath, $patched, LOCK_EX) !== false;
        }
        return false; // nyckeln hittades inte i filen — rör den inte
    }
    $replacement = "'{$key}'\$1=>\$2" . addcslashes($phpLiteral, '\\$') . ',';
    $patched = preg_replace($pattern, $replacement, $src, 1);
    return $patched !== null && file_put_contents($configPath, $patched, LOCK_EX) !== false;
}

/**
 * Skriver om config/strings.php helt (till skillnad från patchConfigValue,
 * som bevarar en handskriven fil) — bara de nycklar som skiljer sig från
 * Helpers::defaultStrings() sparas, så filen förblir minimal och framtida
 * ändringar av standardvärden fortfarande slår igenom för orörda nycklar.
 * Samma generera-om-helt-mönster som Auth::saveUsers() för users.php.
 */
function saveStringOverrides(string $path, array $overrides): bool
{
    $php = "<?php\n/**\n * config/strings.php\n *\n"
        . " * Genererad av adminpanelen (/admin/, fliken \"Texter\") — bara de\n"
        . " * nycklar som skiljer sig från standardvärdena sparas här. Se\n"
        . " * Helpers::defaultStrings() i core/Helpers.php för alla möjliga\n"
        . " * nycklar. Kan även redigeras för hand.\n"
        . " */\nreturn " . var_export($overrides, true) . ";\n";
    return file_put_contents($path, $php, LOCK_EX) !== false;
}

/** Grupperar Helpers::defaultStrings()-nycklar för flikens fieldsets. Nycklar som inte listas hamnar automatiskt under "Övrigt". */
function stringGroups(): array
{
    return [
        'Header & sidfot' => ['tagline', 'footer_brand_text', 'footer_tools_heading', 'copyright_text', 'powered_by_text', 'powered_by_name', 'powered_by_url', 'breadcrumb_home'],
        'Navigering & sök' => ['nav_search', 'nav_media', 'nav_start', 'search_placeholder', 'search_button', 'menu_label', 'nav_toggle_label', 'theme_toggle_label'],
        'Sidverktyg' => ['page_edit_button', 'page_search_similar', 'page_download_button', 'edit_link'],
        'AI Chat' => ['chat_link', 'chat_tooltip_page', 'chat_tooltip_generic'],
        'Sidindex' => ['sidebar_index_label', 'sidebar_show_more', 'root_group_label'],
        'Inloggning' => ['login_link', 'logout_link', 'logged_in_as', 'login_title', 'login_username_label', 'login_password_label', 'login_submit', 'login_error_credentials', 'login_error_csrf', 'login_required_notice'],
        'Mitt konto (lösenordsbyte)' => ['account_link', 'account_title', 'account_current_password_label', 'account_new_password_label', 'account_confirm_password_label', 'account_submit', 'account_success', 'account_error_wrong_current', 'account_error_mismatch', 'account_error_too_short', 'account_plaintext_warning'],
    ];
}

/**
 * De tre logotyp-slotsen: 'header'/'header-dark' växlar live med ljust/
 * mörkt läge (headerns bakgrund byter färg med temat, se assets/js/
 * theme.js), 'footer' är ensam eftersom sidfoten alltid är mörk oavsett
 * tema. 'default' är vad ett reset-klick sätter — tomt för header-dark
 * betyder "ingen egen mörk logga, visa header_logo i båda lägena".
 */
function logoTypeConfig(): array
{
    return [
        'header'      => ['configKey' => 'header_logo',      'default' => 'img/logo.svg', 'label' => 'Header (ljust läge)'],
        'header-dark' => ['configKey' => 'header_logo_dark', 'default' => '',             'label' => 'Header (mörkt läge)'],
        'footer'      => ['configKey' => 'footer_logo',      'default' => 'img/logo.svg', 'label' => 'Footer'],
        'favicon'     => ['configKey' => 'favicon',          'default' => 'img/favicon.svg', 'label' => 'Favicon'],
    ];
}

/** Skriv-till-fil-namn för en logotyp av given typ ('header'/'header-dark'/'footer'), utan filändelse. */
function logoBaseName(string $type): string
{
    return $type === 'favicon' ? 'favicon' : 'custom-' . $type . '-logo';
}

/** Tar bort ev. tidigare uppladdad logotyp (oavsett .svg/.png) av given typ, så det aldrig ligger kvar en föråldrad fil. */
function removeExistingLogo(string $imgDir, string $type, ?string $keepExtension = null): void
{
    foreach ($type === 'favicon' ? ['svg', 'png', 'ico'] : ['svg', 'png'] as $ext) {
        if ($ext === $keepExtension) continue;
        $path = $imgDir . '/' . logoBaseName($type) . '.' . $ext;
        if (is_file($path)) {
            unlink($path);
        }
    }
}

$errors  = [];
$success = null;

$adminMenu = ['Mitt konto' => $accountTabs];
if ($isAdmin) {
    $adminSettings = new AdminSettings($root);
    $adminMenu += [
        'Innehåll' => ['filer' => 'Content-filer', 'metadata' => 'Metadata', 'bilder' => 'Bilder'],
        'Verktyg' => ['skills' => 'Skills', 'okr' => 'OKR'],
        'Åtkomst' => ['anvandare' => 'Användare', 'auth' => 'Inloggning'],
        'Inställningar' => ['grund' => 'Allmänt', 'webbplats' => 'Webbplats', 'lagring' => 'Lagring'],
        'Anpassning' => ['tema' => 'Tema', 'plugins' => 'Plugins', 'texter' => 'Texter'],
    ];
}
$tabLabels = array_merge(...array_values($adminMenu));
$requestedTab = $_POST['active_tab'] ?? $_GET['tab'] ?? '';
$activeTab = is_string($requestedTab) && isset($tabLabels[$requestedTab]) ? $requestedTab : 'konto';
if ($activeTab === 'okr' && isset($_GET['new_okr']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $newId = is_string($_GET['new_okr']) ? trim($_GET['new_okr']) : '';
    $target = new PageId($newId);
    if ($newId === $target->id() && strlen($newId) <= 256 && !str_starts_with(implode('.', $target->nameParts()), '_')
        && !in_array(explode(':', $newId)[0], ['admin', 'api', 'chat', 'images', 'mcp', 'core', 'config', 'bin', 'content', 'data', 'plugins', 'skills'], true)) {
        header('Location: ' . $target->editUrl() . '&template=okr');
        exit;
    }
    $errors[] = 'Ange ett giltigt sid-ID, exempelvis mal:introduktion.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = $strings['login_error_csrf'];
    } elseif ($action === 'save_admin_settings') {
        try {
            if (!$isAdmin) throw new RuntimeException('Gruppen admin krävs för serverinställningar.');
            $adminSettings->save($activeTab, $_POST);
            header('Location: /admin/?tab=' . $activeTab . '&saved=1', true, 303);
            exit;
        } catch (RuntimeException | InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'server_skill') {
        $activeTab = 'skills';
        try {
            if (!in_array('admin', $auth->groupsFor($currentUser), true)) throw new RuntimeException('Gruppen admin krävs för serverskills.');
            ServerSkill::save($root,$_POST);
            header('Location: /admin/?tab=skills', true, 303);
            exit;
        } catch (RuntimeException | InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'git_test' || $action === 'git_sync') {
        $activeTab = 'lagring';
        try {
            if (!$isAdmin) throw new RuntimeException('Gruppen admin krävs för Git.');
            if (isset($_GET['do'])) throw new RuntimeException('Öppna Admin → Lagring.');
            $storage = new GitStorage($root);
            $success = $action === 'git_test' ? $storage->testConnection() : $storage->run(manual: true);
        } catch (Throwable $e) {
            $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Oväntat Git-fel. Kontrollera PHP-loggen.';
        }
    } elseif ($action === 'save_storage') {
        try {
            if (!$isAdmin || !$auth->verifyPassword($currentUser, (string) ($_POST['storage_password'] ?? ''))) {
                throw new RuntimeException('Gruppen admin och ditt lokala wikilösenord krävs.');
            }
            $enabled = ($_POST['storage'] ?? '') === 'git';
            (new GitStorage($root))->configure($enabled, trim($_POST['git_url'] ?? ''), trim($_POST['git_branch'] ?? ''));
            $success = $enabled ? 'Git-inställningarna är sparade. Testa anslutningen eller välj Synka nu.' : 'Mapplagring är vald. Lokala filer finns kvar.';
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'save_external_auth') {
        try {
            if (!$auth->verifyPassword($currentUser, (string) ($_POST['auth_password'] ?? ''))) throw new RuntimeException('Ange ditt lokala wikilösenord för att ändra inloggningsinställningar.');
            $settings = ExternalAuth::settings($root);
            foreach (['oidc', 'ad'] as $provider) {
                $settings[$provider]['enabled'] = isset($_POST[$provider . '_enabled']);
                $fields = $provider === 'oidc' ? ['label', 'issuer', 'client_id', 'redirect_uri', 'token_auth'] : ['label', 'url', 'domain', 'base_dn', 'ca_file'];
                foreach ($fields as $field) $settings[$provider][$field] = trim((string) ($_POST[$provider . '_' . $field] ?? ''));
                $mapping = json_decode((string) ($_POST[$provider . '_users'] ?? '{}'), false, 16, JSON_THROW_ON_ERROR);
                if (!$mapping instanceof stdClass) throw new RuntimeException('Kontokopplingar ska vara ett JSON-objekt.');
                $settings[$provider]['users'] = (array) $mapping;
            }
            if (isset($_POST['oidc_clear_secret'])) $settings['oidc']['client_secret'] = '';
            elseif (($_POST['oidc_client_secret'] ?? '') !== '') $settings['oidc']['client_secret'] = (string) $_POST['oidc_client_secret'];
            ExternalAuth::validate($settings, $auth);
            $path = $root . '/config/auth.php';
            $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
            $php = "<?php\n// External login settings. Protect this file and backups.\nreturn " . var_export($settings, true) . ";\n";
            if (file_put_contents($temporary, $php, LOCK_EX) !== strlen($php) || !rename($temporary, $path)) {
                if (is_file($temporary)) unlink($temporary);
                throw new RuntimeException('Kunde inte spara config/auth.php.');
            }
            if (function_exists('opcache_invalidate')) opcache_invalidate($path, true);
            $success = 'Inloggningsinställningarna är sparade. Lokal inloggning finns kvar som reserv.';
        } catch (Throwable $e) { $errors[] = $e instanceof JsonException ? 'Kontokopplingarna innehåller ogiltig JSON.' : $e->getMessage(); }
    } elseif ($action === 'import_content') {
        try {
            $upload = $_FILES['content_zip'] ?? [];
            if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'] ?? '')) {
                throw new RuntimeException('Välj en ZIP-fil. Om uppladdningen misslyckas, kontrollera serverns upload_max_filesize och post_max_size.');
            }
            $limits = ContentImport::limits($root);
            if (($upload['size'] ?? 0) > $limits['max_zip_mb'] * 1024 * 1024) throw new RuntimeException('ZIP-filen överskrider gränsen i config/import.php.');
            $result = ContentImport::run($upload['tmp_name'], $root . '/content', 0, PHP_INT_MAX, $limits);
            $success = 'Import klar: ' . $result['imported'] . ' filer importerades, ' . $result['skipped'] . ' befintliga filer hoppades över.';
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        } finally {
            (new Cache($root . '/data/cache'))->clear();
        }
    } elseif ($action === 'save_mcp_logging') {
        $mcpPath = $root . '/config/mcp.php';
        $mcpOptions = Helpers::loadConfig($mcpPath);
        $mcpOptions['log_requests'] = isset($_POST['mcp_log_requests']);
        $temporary = $mcpPath . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $php = "<?php\nreturn " . var_export($mcpOptions, true) . ";\n";
        if (file_put_contents($temporary, $php, LOCK_EX) !== strlen($php) || !rename($temporary, $mcpPath)) {
            if (is_file($temporary)) unlink($temporary);
            $errors[] = 'Kunde inte spara MCP-inställningarna.';
        } else {
            if (function_exists('opcache_invalidate')) opcache_invalidate($mcpPath, true);
            $success = 'MCP-loggningens inställning sparades.';
        }
    } elseif ($action === 'save_restricted_namespaces') {
        try {
            $path = $root . '/config/namespaces.php';
            $options = Helpers::loadConfig($path);
            $input = $_POST['restricted_namespaces'] ?? '';
            if (!is_string($input) || strlen($input) > 10000) throw new RuntimeException('Ogiltig namespace-lista.');
            $selected = [];
            foreach (preg_split('/\R/', $input) as $line) {
                $ns = trim($line); if ($ns === '') continue;
                if ($ns === '*') { $selected[''] = true; continue; }
                if (str_contains($ns, ':') || str_contains($ns, '/') || (new PageId($ns))->id() !== $ns) throw new RuntimeException('Ange ett namespace per rad, exempelvis internt eller projekt.');
                $selected[$ns] = true;
            }
            foreach ($options as &$entry) unset($entry['require_login']);
            unset($entry);
            foreach ($selected as $ns => $_) $options[$ns]['require_login'] = true;
            $temp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
            $php = "<?php\nreturn " . var_export($options, true) . ";\n";
            if (file_put_contents($temp, $php, LOCK_EX) !== strlen($php) || !rename($temp, $path)) {
                if (is_file($temp)) unlink($temp);
                throw new RuntimeException('Kunde inte spara namespace-inställningarna.');
            }
            if (function_exists('opcache_invalidate')) opcache_invalidate($path, true);
            (new Cache($root . '/data/cache'))->clear();
            $success = 'Skyddade namespaces sparade.';
        } catch (Throwable $e) { $errors[] = $e->getMessage(); }
    } elseif ($action === 'save_metadata') {
        $knownFields = array_keys(Metadata::fields());
        $selection = static fn (string $name) => array_values(array_intersect($knownFields, array_filter((array) ($_POST[$name] ?? []), 'is_string')));
        $metadataConfig = ['auto_timestamp' => isset($_POST['auto_timestamp']), 'show_on_page' => isset($_POST['show_on_page']),
            'show_custom_fields' => isset($_POST['show_custom_fields']), 'visible_fields' => $selection('visible_fields'), 'editor_fields' => $selection('editor_fields')];
        $metadataPath = $root . '/config/metadata.php';
        $metadataTemporary = $metadataPath . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $metadataPhp = "<?php\n// Display/editor preferences, not access control.\nreturn " . var_export($metadataConfig, true) . ";\n";
        if (file_put_contents($metadataTemporary, $metadataPhp, LOCK_EX) !== strlen($metadataPhp) || !rename($metadataTemporary, $metadataPath)) {
            if (is_file($metadataTemporary)) unlink($metadataTemporary);
            $errors[] = 'Kunde inte spara metadata-inställningarna i config/metadata.php.';
        } else {
            if (function_exists('opcache_invalidate')) opcache_invalidate($metadataPath, true);
            $success = 'Metadata-inställningarna är sparade. Befintliga fält och taggar finns kvar i artiklarna.';
        }
    } elseif ($action === 'create_mcp_key' || $action === 'revoke_mcp_key') {
        // Owner comes only from the authenticated session, never a posted username.
        if (!$auth->verifyPassword($currentUser, (string) ($_POST['mcp_password'] ?? ''))) {
            $errors[] = 'Ange ditt nuvarande lösenord för att ändra din MCP-nyckel.';
        } else {
            try {
                if ($action === 'revoke_mcp_key') {
                    $mcpKeys->revoke($currentUser);
                    $success = 'Din MCP-nyckel är återkallad.';
                } else {
                    $days = (int) ($_POST['mcp_days'] ?? 90);
                    if (!in_array($days, [30, 90, 365], true)) throw new InvalidArgumentException('Ogiltig giltighetstid.');
                    $newMcpKey = $mcpKeys->issue($currentUser, ($_POST['mcp_ifauth'] ?? '') === '1', $days);
                    $success = 'Ny MCP-nyckel skapad. Den tidigare nyckeln fungerar inte längre. Kopiera den nya nu – den visas bara i detta svar.';
                }
            } catch (Throwable $e) {
                $errors[] = 'Kunde inte ändra MCP-nyckeln. Kontrollera giltighetstid och skrivrättigheter till data/users/mcp/.';
            }
        }
    } elseif ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new1    = (string) ($_POST['new_password'] ?? '');
        $new2    = (string) ($_POST['new_password_confirm'] ?? '');
        if (mb_strlen($new1) < 8) {
            $errors[] = $strings['account_error_too_short'];
        } elseif ($new1 !== $new2) {
            $errors[] = $strings['account_error_mismatch'];
        } elseif (!$auth->changeOwnPassword($currentUser, $current, $new1)) {
            $errors[] = $strings['account_error_wrong_current'];
        } else {
            $success = $strings['account_success'];
        }
    } elseif ($action === 'create_user') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm  = (string) ($_POST['password_confirm'] ?? '');
        if ($username === '' || !preg_match('/^[a-zA-Z0-9_.-]+$/', $username)) {
            $errors[] = 'Ogiltigt användarnamn — tillåtna tecken: a-z A-Z 0-9 _ . -';
        } elseif (mb_strlen($password) < 8) {
            $errors[] = 'Lösenordet måste vara minst 8 tecken.';
        } elseif ($password !== $confirm) {
            $errors[] = 'Lösenorden matchar inte.';
        } elseif (!$auth->setPassword($username, $password)) {
            $errors[] = 'Kunde inte spara användaren (skrivrättigheter till data/users/?).';
        } else {
            $success = 'Sparade användaren "' . $username . '" (lösenord sparat som hash).';
        }
    } elseif ($action === 'save_user_groups') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $groups   = array_values(array_filter(array_map('strval', (array) ($_POST['groups'] ?? []))));
        if ($username === '') {
            $errors[] = 'Inget användarnamn angivet.';
        } elseif (!$auth->setUserGroups($username, $groups)) {
            $errors[] = 'Kunde inte spara grupper för "' . $username . '" (kontot finns inte, eller skrivrättigheter saknas).';
        } else {
            $success = 'Grupper sparade för "' . $username . '".';
        }
    } elseif ($action === 'delete_user') {
        $username = trim((string) ($_POST['username'] ?? ''));
        if ($username === $currentUser) {
            $errors[] = 'Du kan inte ta bort ditt eget konto medan du är inloggad med det.';
        } elseif (!$auth->deleteUser($username)) {
            $errors[] = 'Ingen användare med det namnet hittades.';
        } else {
            $success = 'Tog bort användaren "' . $username . '".';
        }
    } elseif ($action === 'save_strings') {
        $defaults  = Helpers::defaultStrings();
        $overrides = [];
        foreach ($defaults as $key => $default) {
            $posted = $_POST['str_' . $key] ?? null;
            if ($posted === null) {
                continue;
            }
            $posted = (string) $posted;
            if ($posted !== '' && $posted !== $default) {
                $overrides[$key] = $posted;
            }
        }
        if (saveStringOverrides($root . '/config/strings.php', $overrides)) {
            $success = 'Texterna sparades.';
        } else {
            $errors[] = 'Kunde inte skriva till config/strings.php (skrivrättigheter?).';
        }
    } elseif ($action === 'reset_strings') {
        if (saveStringOverrides($root . '/config/strings.php', [])) {
            $success = 'Alla texter återställda till standardvärden.';
        } else {
            $errors[] = 'Kunde inte skriva till config/strings.php (skrivrättigheter?).';
        }
    } elseif ($action === 'save_links') {
        $settings = [
            'external_links_new_tab' => isset($_POST['external_links_new_tab']),
            'distinct_link_colors' => isset($_POST['distinct_link_colors']),
            'internal_link_color' => (string) ($_POST['internal_link_color'] ?? '#0077bc'),
            'external_link_color' => (string) ($_POST['external_link_color'] ?? '#00446b'),
        ];
        if (!preg_match('/^#[0-9a-f]{6}$/i', $settings['internal_link_color']) || !preg_match('/^#[0-9a-f]{6}$/i', $settings['external_link_color'])) {
            $errors[] = 'Välj giltiga färger för länkarna.';
        } else {
            $ok = true;
            foreach ($settings as $key => $value) {
                if (patchConfigValue($root . '/config/config.php', $key, var_export($value, true))) $config[$key] = $value;
                else $ok = false;
            }
            if ($ok) $success = 'Länkinställningarna sparades.';
            else $errors[] = 'Kunde inte spara alla länkinställningar till config/config.php.';
        }
    } elseif ($action === 'save_settings') {
        $newSiteName    = trim((string) ($_POST['site_name'] ?? $siteName));
        $newAuthEnabled = isset($_POST['auth_enabled']);
        $newColabRequireLogin = isset($_POST['colab_require_login']);
        $newColabFeedbackRequireLogin = isset($_POST['colab_feedback_require_login']);
        $newHistoryEnabled = isset($_POST['history_enabled']);
        $newSessionDays = (int) ($_POST['session_lifetime_days'] ?? ($config['session_lifetime_days'] ?? 30));
        $newSessionDays = max(1, min(365, $newSessionDays));
        $configPath     = $root . '/config/config.php';

        $ok = true;
        if ($newColabFeedbackRequireLogin !== (bool) ($config['colab_feedback_require_login'] ?? false)) {
            $ok = $ok && patchConfigValue($configPath, 'colab_feedback_require_login', $newColabFeedbackRequireLogin ? 'true' : 'false');
        }
        if ($newColabRequireLogin !== (bool) ($config['colab_require_login'] ?? false)) {
            $ok = $ok && patchConfigValue($configPath, 'colab_require_login', $newColabRequireLogin ? 'true' : 'false');
        }
        if ($newSiteName !== '' && $newSiteName !== $siteName) {
            $ok = $ok && patchConfigValue($configPath, 'site_name', var_export($newSiteName, true));
        }
        if ($newAuthEnabled !== (bool) ($config['auth_enabled'] ?? false)) {
            $ok = $ok && patchConfigValue($configPath, 'auth_enabled', $newAuthEnabled ? 'true' : 'false');
        }
        if ($newHistoryEnabled !== (bool) ($config['history_enabled'] ?? true)) {
            $ok = $ok && patchConfigValue($configPath, 'history_enabled', $newHistoryEnabled ? 'true' : 'false');
        }
        if ($newSessionDays !== (int) ($config['session_lifetime_days'] ?? 30)) {
            $ok = $ok && patchConfigValue($configPath, 'session_lifetime_days', var_export($newSessionDays, true));
        }

        if ($ok) {
            $config['site_name']    = $newSiteName;
            $config['auth_enabled'] = $newAuthEnabled;
            $config['colab_require_login'] = $newColabRequireLogin;
            $config['colab_feedback_require_login'] = $newColabFeedbackRequireLogin;
            $config['history_enabled'] = $newHistoryEnabled;
            $config['session_lifetime_days'] = $newSessionDays;
            $siteName               = $newSiteName;
            $auth                   = new Auth($root . '/data/users/users.php', $newAuthEnabled, $newSessionDays);
            $success                = 'Inställningarna sparades.';
        } else {
            $errors[] = 'Kunde inte spara till config/config.php (skrivrättigheter?). Ändra värdet för hand där istället.';
        }
    } elseif ($action === 'upload_logo' || $action === 'reset_logo') {
        $type = (string) ($_POST['logo_type'] ?? '');
        $logoTypes = logoTypeConfig();
        if (!isset($logoTypes[$type])) {
            $errors[] = 'Ogiltig logotyp.';
        } else {
            $configKey = $logoTypes[$type]['configKey'];
            $default   = $logoTypes[$type]['default'];
            $label     = $logoTypes[$type]['label'];
            $imgDir    = $root . '/images/logos';

            if ($action === 'reset_logo') {
                if (patchConfigValue($root . '/config/config.php', $configKey, var_export($default, true))) {
                    removeExistingLogo($imgDir, $type);
                    $config[$configKey] = $default;
                    $success = $label . ': återställd till ' . ($default === '' ? 'ingen egen logga (använder header_logo)' : 'standardlogotypen') . '.';
                } else {
                    $errors[] = 'Kunde inte spara till config/config.php (skrivrättigheter?).';
                }
            } else {
                $file = $_FILES['logo_file'] ?? null;
                if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    $errors[] = 'Ingen fil vald.';
                } elseif ($file['error'] !== UPLOAD_ERR_OK) {
                    $errors[] = 'Uppladdningen misslyckades (felkod ' . $file['error'] . ').';
                } elseif ($file['size'] > 2 * 1024 * 1024) {
                    $errors[] = 'Filen är för stor (max 2 MB).';
                } else {
                    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
                    $allowedExtensions = $type === 'favicon' ? ['svg', 'png', 'ico'] : ['svg', 'png'];
                    if (!in_array($ext, $allowedExtensions, true)) {
                        $errors[] = 'Tillåtna format: ' . implode(', ', $allowedExtensions) . '.';
                    } elseif (!is_dir($imgDir) && !mkdir($imgDir, 0775, true) && !is_dir($imgDir)) {
                        $errors[] = 'Kunde inte skapa ' . $imgDir . '.';
                    } else {
                        $target = $imgDir . '/' . logoBaseName($type) . '.' . $ext;
                        if (!is_uploaded_file($file['tmp_name']) || !move_uploaded_file($file['tmp_name'], $target)) {
                            $errors[] = 'Kunde inte spara filen på servern.';
                        } else {
                            $relPath = '/images/logos/' . logoBaseName($type) . '.' . $ext;
                            if ($type === 'favicon') $relPath .= '?v=' . bin2hex(random_bytes(6));
                            if (patchConfigValue($root . '/config/config.php', $configKey, var_export($relPath, true))) {
                                $config[$configKey] = $relPath;
                                removeExistingLogo($imgDir, $type, $ext);
                                $success = $label . ' uppdaterades.';
                            } else {
                                $errors[] = 'Filen sparades men kunde inte skrivas till config/config.php (skrivrättigheter?).';
                            }
                        }
                    }
                }
            }
        }
    }
}

if ($isAdmin) {
    $users = $auth->listUsernames();
    sort($users);
    $aclGroups = array_keys(Helpers::loadConfig($root . '/config/acl.php')['groups'] ?? []);
    $defaultStrings = Helpers::defaultStrings();
    $rawStrings = Helpers::loadConfig($root . '/config/strings.php', $defaultStrings);
    $groups = stringGroups();
    $grouped = array_merge(...array_values($groups));
    $other = array_diff(array_keys($defaultStrings), $grouped);
    if ($other) $groups['Övrigt'] = array_values($other);
}

$namespaces = new NamespaceResolver(Helpers::loadConfig($root . '/config/namespaces.php'));
$menu       = Helpers::loadTopbarMenu($root . '/content')
    ?? ($namespaces->settingsFor('')['menu'] ?? Helpers::loadConfig($root . '/config/menu.php'));

$headerLogoPath     = $config['header_logo'] ?? 'img/logo.svg';
$headerLogoDarkPath = $config['header_logo_dark'] ?? '';
$footerLogoPath     = $config['footer_logo'] ?? 'img/logo.svg';

ob_start();
?>
<nav class="gbg-admin-nav" aria-label="<?= $isAdmin ? 'Adminmeny' : 'Kontomeny' ?>">
    <h1><?= $isAdmin ? 'Adminpanel' : 'Mitt konto' ?></h1>
    <button type="button" class="gbg-admin-toggle" aria-expanded="false" aria-controls="admin-menu">
        <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M2 5h16M2 10h16M2 15h16"/></svg>
        <span class="gbg-sr-only"><?= $isAdmin ? 'Adminmeny' : 'Kontomeny' ?></span>
        <span class="gbg-admin-section"></span>
        <strong><?= Helpers::e($tabLabels[$activeTab]) ?></strong>
    </button>
    <span class="gbg-admin-user"><?= Helpers::e($currentUser) ?></span>
    <div class="gbg-admin-tabs" id="admin-menu">
        <?php foreach ($adminMenu as $section => $items): ?>
            <div class="gbg-admin-group">
                <h2><?= Helpers::e($section) ?></h2>
                <?php foreach ($items as $tabKey => $tabLabel): ?>
                    <button type="button" class="gbg-admin-tab" data-tab="<?= Helpers::e($tabKey) ?>"
                            <?= $tabKey === $activeTab ? 'aria-current="true"' : '' ?>><?= Helpers::e($tabLabel) ?></button>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
</nav>

<?php foreach ($errors as $e): ?>
    <p class="gbg-login-error"><?= Helpers::e($e) ?></p>
<?php endforeach; ?>
<?php if ($success): ?>
    <p class="gbg-admin-success"><?= Helpers::e($success) ?></p>
<?php endif; ?>

<?php if ($isAdmin): ?>
<?php require __DIR__ . '/settings.php'; ?>

<div class="gbg-admin-panel" data-panel="skills" <?= $activeTab === 'skills' ? '' : 'hidden' ?>>
    <?php if ($activeTab === 'skills') require __DIR__.'/skills.php'; ?>
</div>
<div class="gbg-admin-panel" data-panel="okr" <?= $activeTab === 'okr' ? '' : 'hidden' ?>>
<?php if ($activeTab === 'okr'):
    $okrFilters = [];
    $okrFilters['groupBy'] = in_array($_GET['groupBy'] ?? null, Okr::GROUPS, true) ? $_GET['groupBy'] : 'team';
    foreach (Okr::FILTERS as $field => $label) {
        $value = $_GET[$field] ?? '';
        if (is_string($value) && trim($value) !== '') $okrFilters[$field] = trim($value);
    }
    $okrReader = new McpContent($root . '/content', $auth, $namespaces,
        new Acl(Helpers::loadConfig($root . '/config/acl.php')['groups'] ?? []));
    $okrIdentity = ['user' => $currentUser, 'ifAuth' => true];
?>
    <h2>Mål och nyckelresultat</h2>
    <?php if (($_GET['archive'] ?? '') === '1'): ?>
    <a href="/admin/?tab=okr">Tillbaka till OKR-översikten</a>
    <h3>Avslutade mål</h3>
    <p>Avslutade mål ingår inte i beräkningarna. Öppna artikeln för att återaktivera målet eller ta bort OKR.</p>
    <?php $closedGoals = $okrReader->closedOkrs($okrIdentity); ?>
    <?php if (!$closedGoals): ?><p>Inga avslutade mål.</p><?php endif; ?>
    <ul>
        <?php foreach ($closedGoals as $goal): ?>
        <li><a href="<?= Helpers::e((new PageId($goal['id']))->url()) ?>"><?= Helpers::e($goal['title']) ?></a> · <?= Helpers::e($goal['id']) ?></li>
        <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <a href="/admin/?tab=okr&amp;archive=1">Visa avslutade mål</a>
    <form method="get" action="/admin/" class="okr-filters">
        <input type="hidden" name="tab" value="okr">
        <label>Sid-ID för nytt mål<input name="new_okr" type="text" placeholder="mal:introduktion" maxlength="256" required></label>
        <button class="gbg-btn gbg-btn-primary" type="submit">Öppna mål i editorn</button>
    </form>
    <details>
        <summary>Inställningar och beräkning</summary>
        <p>Välj <strong>OKR – nytt mål</strong> i editorn på en tom sida. Ange period, team, ansvarig och status i sidans YAML. Första # rubriken är målets titel. Under <a href="/admin/?tab=metadata">Metadata</a> kan du styra visning och redigeringsförslag för fältet okr.</p>
        <p>Tryck Ctrl+Space på en tom rad för att lägga till ett mätetal, exempelvis <code>- [12/20] Intervjuer</code> (60 %), eller ett ja/nej-resultat. Under <code>## KR: Namn</code> räknas kryssrutorna som delsteg. Varje nyckelresultat väger lika. Målen utan resultat visas men ingår inte i snittet.</p>
        <p>Visa översikten på en wikisida med <code>{{okr}}</code> eller <code>{{okr|period=2027-Q1|team=Produkt}}</code>. Endast mål du får läsa visas.</p>
        <p>Visa bara sammanfattningen med <code>{{okr|view=summary}}</code> eller de fem målen med lägst måluppfyllelse med <code>{{okr|view=compact|sort=progress|limit=5}}</code>. Snittet gäller hela urvalet.</p>
    </details>
    <form method="get" action="/admin/" class="okr-filters">
        <input type="hidden" name="tab" value="okr">
        <label>Gruppera efter
            <select name="groupBy">
            <?php foreach (Okr::GROUPS as $field): ?>
                <option value="<?= $field ?>" <?= $okrFilters['groupBy'] === $field ? 'selected' : '' ?>><?= Okr::FILTERS[$field] ?></option>
            <?php endforeach; ?>
            </select>
        </label>
        <?php foreach (Okr::FILTERS as $field => $label): ?>
            <label><?= $label ?><input type="text" name="<?= $field ?>" value="<?= Helpers::e($okrFilters[$field] ?? '') ?>"></label>
        <?php endforeach; ?>
        <button class="gbg-btn gbg-btn-primary" type="submit">Visa urval</button>
        <a href="/admin/?tab=okr">Visa alla</a>
    </form>
    <?= OkrView::render($okrReader->okrs($okrIdentity, $okrFilters)) ?>
    <?php endif; ?>
<?php endif; ?>
</div>

<div class="gbg-admin-panel" data-panel="lagring" <?= $activeTab === 'lagring' ? '' : 'hidden' ?>>
    <h2>Lagring av Markdown och media</h2>
    <?php
        $storage = new GitStorage($root);
        $gitSettings = $storage->read();
        $gitStatus = $storage->status();
        $gitState = match (true) {
            !empty($gitStatus['running']) => 'Synk pågår',
            !empty($gitStatus['error']) => 'Synken misslyckades',
            isset($gitStatus['success']) => 'Synken lyckades',
            default => 'Ingen synk körd ännu',
        };
    ?>
    <p>Git använder lokala filer för snabba sidvisningar. Schemalägg <code>php bin/git-sync.php</code> varje minut på servern med Git-åtkomst för läsning och skrivning.</p>
    <?php if ($gitSettings): ?>
        <fieldset class="gbg-admin-fieldset">
        <legend>Synkstatus</legend>
        <p><strong><?= $gitState ?></strong>
            · <a href="/admin/?tab=lagring">Uppdatera status</a></p>
        <?php if (isset($gitStatus['attempt'])): ?>
            <p>Senaste försök (<?= !empty($gitStatus['manual']) ? 'manuellt' : 'CLI' ?>) <?= gmdate('Y-m-d H:i:s', $gitStatus['attempt']) ?> UTC</p>
        <?php endif; ?>
        <?php if (isset($gitStatus['success'])): ?>
            <p>Senaste lyckade synk <?= gmdate('Y-m-d H:i:s', $gitStatus['success']) ?> UTC
                <code><?= Helpers::e(substr($gitStatus['commit'] ?? '', 0, 12)) ?></code></p>
        <?php endif; ?>
        <?php if (!empty($gitStatus['error'])): ?>
            <p role="alert" class="gbg-login-error"><?= Helpers::e($gitStatus['error']) ?></p>
        <?php endif; ?>
        <p>Åtgärderna använder sparade inställningar för <code><?= Helpers::e($gitSettings['url']) ?></code>
            på grenen <code><?= Helpers::e($gitSettings['branch']) ?></code>.</p>
        <p>Testet kontrollerar läsåtkomst. Synk för över ändringar och raderingar åt båda håll.</p>
        <form method="post" action="/admin/" id="git-actions">
            <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
            <input type="hidden" name="active_tab" value="lagring">
            <button type="submit" class="gbg-btn gbg-btn-outline" name="action" value="git_test">Testa anslutning</button>
            <button type="submit" class="gbg-btn gbg-btn-primary" name="action" value="git_sync">Synka nu</button>
            <span role="status"></span>
        </form>
        </fieldset>
    <?php endif; ?>
    <form method="post" class="gbg-admin-form">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="lagring">
        <input type="hidden" name="action" value="save_storage">
        <label>Lagringssätt
            <select name="storage">
                <option value="folder">Lokal mapp (standard)</option>
                <option value="git" <?= $gitSettings ? 'selected' : '' ?>>Git (GitHub eller GitLab)</option>
            </select>
        </label>
        <p>Använd ett privat, betrott repo. Första synken skickar även befintliga och åtkomstskyddade sidor samt bilder. Ändringar och raderingar synkas åt båda håll.</p>
        <label>SSH- eller HTTPS-adress utan lösenord eller token
            <input type="text" name="git_url" placeholder="git@github.com:organisation/wiki.git" value="<?= Helpers::e($gitSettings['url'] ?? '') ?>">
        </label>
        <label>Gren <input type="text" name="git_branch" value="<?= Helpers::e($gitSettings['branch'] ?? 'main') ?>"></label>
        <label>Ditt lokala wikilösenord <input type="password" name="storage_password" autocomplete="current-password" required></label>
        <button class="gbg-btn gbg-btn-primary" type="submit">Spara lagring</button>
    </form>
</div>

<div class="gbg-admin-panel" data-panel="filer" <?= $activeTab === 'filer' ? '' : 'hidden' ?>>
    <h2>Content-filer</h2>
    <div id="content-files" data-csrf="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <div class="content-files-toolbar">
            <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="create">Ny fil</button>
            <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="mkdir">Ny mapp</button>
            <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="delete_folder" title="Tar bort aktuell mapp och alla dess Markdown-filer" disabled>Ta bort namespace</button>
            <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="upload">Ladda upp</button>
            <input type="file" accept=".md" multiple data-file-upload hidden>
            <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="refresh" aria-label="Uppdatera fillistan">↻</button>
        </div>
        <nav data-file-breadcrumb class="content-files-breadcrumb" aria-label="Aktuell mapp"></nav>
        <div class="content-files-columns">
            <aside class="content-files-browser">
                <input type="search" data-file-filter placeholder="Sök i mappen…" aria-label="Sök filer och mappar">
                <div data-file-list class="content-files-list"></div>
                <p class="content-files-drop-hint">Släpp .md-filer här för att ladda upp</p>
            </aside>
            <div class="content-files-editor">
                <div class="content-files-editor-toolbar">
                    <span data-file-name>Välj en fil</span>
                    <button type="button" class="gbg-btn gbg-btn-primary" data-file-action="save" disabled>Spara</button>
                    <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="rename" disabled>Döp om</button>
                    <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="move" disabled>Flytta</button>
                    <button type="button" class="gbg-btn gbg-btn-outline" data-file-action="delete" disabled>Ta bort</button>
                </div>
                <textarea data-file-raw aria-label="Rå Markdown" spellcheck="false" disabled placeholder="Öppna eller skapa en Markdown-fil"></textarea>
            </div>
        </div>
        <p data-file-status role="status" aria-live="polite"></p>
    </div>
    <script src="<?= Helpers::e($assetUrl('js/content-files.js')) ?>"></script>
</div>

<?php endif; ?>
<div class="gbg-admin-panel" data-panel="konto" <?= $activeTab === 'konto' ? '' : 'hidden' ?>>
    <h2>Mitt lösenord</h2>
    <?php if ($auth->hasPlaintextPassword($currentUser)): ?>
        <p class="gbg-login-error">⚠️ <?= Helpers::e($strings['account_plaintext_warning']) ?></p>
    <?php endif; ?>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="konto">
        <input type="hidden" name="action" value="change_password">
        <label>
            <span><?= Helpers::e($strings['account_current_password_label']) ?></span>
            <input type="password" name="current_password" autocomplete="current-password" required>
        </label>
        <label>
            <span><?= Helpers::e($strings['account_new_password_label']) ?></span>
            <input type="password" name="new_password" autocomplete="new-password" required>
        </label>
        <label>
            <span><?= Helpers::e($strings['account_confirm_password_label']) ?></span>
            <input type="password" name="new_password_confirm" autocomplete="new-password" required>
        </label>
        <button type="submit" class="gbg-btn gbg-btn-primary"><?= Helpers::e($strings['account_submit']) ?></button>
    </form>
</div>

<?php if ($isAdmin): ?>
<div class="gbg-admin-panel" data-panel="auth" <?= $activeTab === 'auth' ? '' : 'hidden' ?>>
    <h2>Skyddade namespaces</h2>
    <form method="post" class="gbg-form">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="auth">
        <input type="hidden" name="action" value="save_restricted_namespaces">
        <?php $restricted = []; foreach (Helpers::loadConfig($root . '/config/namespaces.php') as $ns => $settings) if (!empty($settings['require_login'])) $restricted[] = $ns === '' ? '*' : $ns; ?>
        <label>Namespaces som kräver inloggning
            <textarea name="restricted_namespaces" rows="5" placeholder="internt&#10;projekt"><?= Helpers::e(implode("\n", $restricted)) ?></textarea>
        </label>
        <p class="gbg-hint">Ett namespace (första mappen under content) per rad. Underliggande sidor omfattas. * skyddar hela wikin. Gäller även sökning, chatt, nedladdning och MCP. MCP-nyckeln måste tillåta inloggat innehåll (ifAuth).</p>
        <button class="gbg-btn gbg-btn-primary" type="submit">Spara namespaces</button>
    </form>
    <?php $authOptions = ExternalAuth::settings($root); ?>
    <h2>Alternativa inloggningsmetoder</h2>
    <p>Inställningarna sparas i <code>config/auth.php</code> och kan också ändras direkt i filen. Lokal inloggning finns alltid kvar. Aktivera webbplatsens inloggningskrav under Webbplats om wikin ska kräva autentisering för redigering.</p>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="auth">
        <input type="hidden" name="action" value="save_external_auth">
        <?php foreach (['oidc' => 'OAuth 2.0 / OpenID Connect', 'ad' => 'Lokalt Active Directory'] as $provider => $label): ?>
        <fieldset class="gbg-admin-fieldset">
            <legend><?= Helpers::e($label) ?></legend>
            <label><input type="checkbox" name="<?= $provider ?>_enabled" <?= $authOptions[$provider]['enabled'] ? 'checked' : '' ?>> Aktivera <?= Helpers::e($label) ?></label>
            <?php $fields = $provider === 'oidc'
                ? ['label' => 'Knapptext', 'issuer' => 'Issuer (HTTPS, exakt värde från leverantören)', 'client_id' => 'Klient-ID', 'redirect_uri' => 'Callback-URL (https://din-wiki/?do=login&provider=oidc&callback=1)']
                : ['label' => 'Rubrik', 'url' => 'Server (ldaps://dc.example.local:636 eller ldap://dc.example.local:389)', 'domain' => 'UPN-domän (example.local)', 'base_dn' => 'Base DN (DC=example,DC=local)', 'ca_file' => 'CA-certifikat på servern (valfritt, absolut PEM-sökväg)']; ?>
            <?php foreach ($fields as $field => $fieldLabel): ?>
            <label><span><?= Helpers::e($fieldLabel) ?></span><input type="text" name="<?= $provider ?>_<?= $field ?>" value="<?= Helpers::e($authOptions[$provider][$field]) ?>" autocomplete="off"></label>
            <?php endforeach; ?>
            <?php if ($provider === 'oidc'): ?>
            <label><span>Klienthemlighet (tomt behåller befintlig)</span><input type="password" name="oidc_client_secret" autocomplete="new-password"></label>
            <label><input type="checkbox" name="oidc_clear_secret"> Radera sparad klienthemlighet</label>
            <label><span>Autentisering vid tokenutbyte</span><select name="oidc_token_auth"><?php foreach (['client_secret_basic', 'client_secret_post', 'none'] as $mode): ?><option value="<?= $mode ?>" <?= $authOptions['oidc']['token_auth'] === $mode ? 'selected' : '' ?>><?= $mode ?></option><?php endforeach; ?></select></label>
            <p>Kräver PHP curl och openssl. Authorization Code med PKCE och RS256. Registrera exakt callback-URL hos leverantören. Klienthemligheter visas aldrig i formuläret.</p>
            <?php else: ?>
            <p>Kräver PHP ldap. LDAP använder obligatorisk StartTLS; LDAPS använder TLS direkt. Servercertifikatet verifieras. Användaren anger samAccountName utan domän.</p>
            <?php endif; ?>
            <label><span>Kontokopplingar: <?= $provider === 'oidc' ? 'OIDC sub' : 'samAccountName (gemener)' ?> → wikikonto (JSON)</span><textarea name="<?= $provider ?>_users" rows="5" spellcheck="false" style="width:100%;font-family:monospace"><?= Helpers::e(json_encode((object) $authOptions[$provider]['users'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea></label>
            <p>Exempel: <code>{"extern-identitet": "anna"}</code>. Skapa wikikontot under Användare först och tilldela grupper där. Ingen automatisk kontoskapning eller koppling via e-post sker.</p>
        </fieldset>
        <?php endforeach; ?>
        <label><span>Ditt lokala wikilösenord för att spara</span><input type="password" name="auth_password" autocomplete="current-password" required></label>
        <button type="submit" class="gbg-btn gbg-btn-primary">Spara inloggningsinställningar</button>
    </form>
</div>

<div class="gbg-admin-panel" data-panel="metadata" <?= $activeTab === 'metadata' ? '' : 'hidden' ?>>
    <?php $metadataOptions = Metadata::settings($root); ?>
    <h2>Metadata och OKF</h2>
    <p>Välj vilka fält som visas i artikelns metadatavy och föreslås med Ctrl+Space. Befintliga värden raderas inte. Tagglänkar och sidnamn fungerar som tidigare.</p>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="metadata">
        <input type="hidden" name="action" value="save_metadata">
        <fieldset class="gbg-admin-fieldset">
        <legend>Automatik och visning</legend>
        <label><input type="checkbox" name="auto_timestamp" value="1" <?= $metadataOptions['auto_timestamp'] ? 'checked' : '' ?>> Sätt automatiskt OKF generated.by och generated.at vid ändringar</label>
        <p>Sparning sätter inte verified. Äldre datumfält behålls. Artiklar utan type får Reference. Menyfiler, index.md och log.md undantas.</p>
        <label><input type="checkbox" name="show_on_page" value="1" <?= $metadataOptions['show_on_page'] ? 'checked' : '' ?>> Visa metadata på artikeln från början</label>
        <label><input type="checkbox" name="show_custom_fields" value="1" <?= $metadataOptions['show_custom_fields'] ? 'checked' : '' ?>> Visa även egna metadatafält</label>
        </fieldset>
        <h3>Metadatafält</h3>
        <div class="md-table-scroll gbg-admin-metadata-table"><table>
            <thead><tr><th>Fält</th><th>Visa i metadatavy</th><th>Föreslå i Ctrl+Space</th></tr></thead>
            <tbody><?php foreach (Metadata::fields() as $field => $definition): ?><tr>
                <td><code><?= Helpers::e($field) ?></code><br><?= Helpers::e($definition['label']) ?></td>
                <td><input type="checkbox" name="visible_fields[]" value="<?= Helpers::e($field) ?>" aria-label="Visa <?= Helpers::e($field) ?>" <?= in_array($field, $metadataOptions['visible_fields'], true) ? 'checked' : '' ?>></td>
                <td><input type="checkbox" name="editor_fields[]" value="<?= Helpers::e($field) ?>" aria-label="Föreslå <?= Helpers::e($field) ?>" <?= in_array($field, $metadataOptions['editor_fields'], true) ? 'checked' : '' ?>></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
        <p>Inställningarna sparas i <code>config/metadata.php</code>. Döljning är en visningsinställning, inte ett åtkomstskydd.</p>
        <button type="submit" class="gbg-btn gbg-btn-primary">Spara metadata-inställningar</button>
    </form>
</div>

<?php endif; ?>
<div class="gbg-admin-panel" data-panel="mcp" <?= $activeTab === 'mcp' ? '' : 'hidden' ?>>
    <?php if ($isAdmin): ?>
    <h2>MCP-inställningar</h2>
    <form method="post" class="gbg-admin-form">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="mcp">
        <input type="hidden" name="action" value="save_mcp_logging">
        <label><input type="checkbox" name="mcp_log_requests" value="1" <?= !empty(Helpers::loadConfig($root . '/config/mcp.php')['log_requests']) ? 'checked' : '' ?>> Logga MCP-anrop (felsökning)</label>
        <p>Av som standard. Skriver tid, metod, verktyg, HTTP-status och om en autentiseringsheader kom fram i <code>/mcp/log.txt</code>. Nycklar, argument och sidinnehåll loggas inte. Läs filen på servern; direkt webbläsaråtkomst är blockerad.</p>
        <button type="submit" class="gbg-btn gbg-btn-primary">Spara MCP-inställningar</button>
    </form>
    <?php endif; ?>
    <h2>Min MCP-nyckel</h2>
    <p>Anslut en MCP-klient till <code>/mcp/</code> på wikins HTTPS-adress med <code>Authorization: Bearer DIN_NYCKEL</code>.</p>
    <p>Nyckeln ger läsåtkomst enligt dina aktuella namespace-behörigheter. Du hanterar bara din egen nyckel här. Lösenordsbyte gör nyckeln ogiltig.</p>
    <?php $mcpStatus = $mcpKeys->status($currentUser); ?>
    <?php if ($mcpStatus): ?>
        <p><strong><?= $mcpStatus['active'] ? 'Aktiv nyckel' : 'Utgången eller ogiltig nyckel' ?></strong>.
            Giltig till <?= Helpers::e(date('Y-m-d H:i', $mcpStatus['expires'])) ?>.
            <code>ifAuth</code>: <?= $mcpStatus['ifAuth'] ? 'tillåtet' : 'dolt' ?>.</p>
    <?php else: ?>
        <p>Du har ingen MCP-nyckel.</p>
    <?php endif; ?>
    <?php if ($newMcpKey !== null): ?>
        <label class="gbg-form"><span>Din nya nyckel – kopiera och spara den säkert</span>
            <input type="text" readonly autocomplete="off" spellcheck="false" value="<?= Helpers::e($newMcpKey) ?>" onclick="this.select()">
        </label>
    <?php endif; ?>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="mcp">
        <label><span>Nuvarande lösenord</span><input type="password" name="mcp_password" autocomplete="current-password" required></label>
        <label><span>Giltighetstid för ny nyckel</span><select name="mcp_days"><option value="30">30 dagar</option><option value="90" selected>90 dagar</option><option value="365">365 dagar</option></select></label>
        <label><input type="checkbox" name="mcp_ifauth" value="1"> Tillåt att nyckeln läser innehåll inuti <code>&lt;ifAuth&gt;</code> på sidor jag har läsrätt till.</label>
        <button type="submit" name="action" value="create_mcp_key" class="gbg-btn gbg-btn-primary">Skapa / ersätt min nyckel</button>
        <?php if ($mcpStatus): ?><button type="submit" name="action" value="revoke_mcp_key" class="gbg-btn">Återkalla min nyckel</button><?php endif; ?>
    </form>
</div>

<?php if ($isAdmin): ?>
<div class="gbg-admin-panel" data-panel="anvandare" <?= $activeTab === 'anvandare' ? '' : 'hidden' ?>>
    <?php if (empty($users)): ?>
        <p class="gbg-admin-lead">Inga användare ännu.</p>
    <?php else: ?>
    <?php if (empty($aclGroups)): ?>
        <p class="gbg-login-error">Inga grupper definierade i config/acl.php — lägg till minst en grupp där för att kunna sätta behörighet per namespace.</p>
    <?php endif; ?>
    <ul class="gbg-admin-user-list">
        <?php foreach ($users as $u): ?>
            <li class="gbg-admin-user-row">
                <div class="gbg-admin-user-head">
                    <span><?= Helpers::e($u) ?></span>
                    <?php if ($auth->hasPlaintextPassword($u)): ?>
                        <span class="gbg-admin-flag" title="Lösenordet ligger i klartext, inte hashat">klartext</span>
                    <?php endif; ?>
                    <?php if ($u !== $currentUser): ?>
                        <form method="post" action="/admin/" onsubmit="return confirm('Ta bort användaren &quot;<?= Helpers::e($u) ?>&quot;?');">
                            <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
                            <input type="hidden" name="active_tab" value="anvandare">
                            <input type="hidden" name="action" value="delete_user">
                            <input type="hidden" name="username" value="<?= Helpers::e($u) ?>">
                            <button type="submit" class="btn btn-danger" style="padding:.3rem .7rem; font-size:.78rem">Ta bort</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if (!empty($aclGroups)): ?>
                <?php $userGroups = $auth->groupsFor($u); ?>
                <form method="post" action="/admin/" class="gbg-admin-user-groups">
                    <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
                    <input type="hidden" name="active_tab" value="anvandare">
                    <input type="hidden" name="action" value="save_user_groups">
                    <input type="hidden" name="username" value="<?= Helpers::e($u) ?>">
                    <?php foreach ($aclGroups as $g): ?>
                        <label class="gbg-checkbox-label">
                            <input type="checkbox" name="groups[]" value="<?= Helpers::e($g) ?>" <?= in_array($g, $userGroups, true) ? 'checked' : '' ?>>
                            <span><?= Helpers::e($g) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <button type="submit" class="gbg-btn gbg-btn-outline" style="padding:.3rem .7rem; font-size:.78rem">Spara grupper</button>
                </form>
                <?php if (empty($userGroups)): ?>
                    <p class="gbg-admin-flag" style="margin:0">Inga grupper — kan varken läsa "login"/"private"-namespaces eller redigera något.</p>
                <?php endif; ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <p class="gbg-admin-lead">
        Grupper avgör vilka namespaces ett konto får läsa/redigera
        (<code>config/acl.php</code>, kombinerat med <code>'acl'</code>-läget
        per namespace i <code>config/namespaces.php</code>). Nya konton och
        äldre konton som aldrig fått egna grupper visas här som
        <strong>editor</strong> (kan redigera överallt, samma som innan
        grupper fanns) — bocka i/ur och spara för att ändra. Sparar du utan
        någon ibockad grupp alls tappar kontot ALL läs-/redigeringsrätt
        till namespaces med striktare ACL.
    </p>
    <?php endif; ?>

    <h3>Ny användare</h3>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="anvandare">
        <input type="hidden" name="action" value="create_user">
        <label>
            <span>Användarnamn</span>
            <input type="text" name="username" autocomplete="off" required>
        </label>
        <label>
            <span>Lösenord</span>
            <input type="password" name="password" autocomplete="new-password" required>
        </label>
        <label>
            <span>Bekräfta lösenord</span>
            <input type="password" name="password_confirm" autocomplete="new-password" required>
        </label>
        <button type="submit" class="gbg-btn gbg-btn-primary">Skapa användare</button>
    </form>
</div>

<div class="gbg-admin-panel" data-panel="texter" <?= $activeTab === 'texter' ? '' : 'hidden' ?>>
    <p class="gbg-admin-lead">
        Skriver <code>config/strings.php</code> — bara ändrade värden sparas
        dit, resten fortsätter följa standardtexterna. Töm ett fält och spara
        för att återställa just den texten.
    </p>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="texter">
        <input type="hidden" name="action" value="save_strings">

        <?php foreach ($groups as $groupLabel => $keys): ?>
        <fieldset class="gbg-admin-fieldset">
            <legend><?= Helpers::e($groupLabel) ?></legend>
            <?php foreach ($keys as $key): ?>
                <label>
                    <span><?= Helpers::e($key) ?></span>
                    <input type="text" name="str_<?= Helpers::e($key) ?>"
                           value="<?= Helpers::e($rawStrings[$key] ?? $defaultStrings[$key] ?? '') ?>"
                           placeholder="<?= Helpers::e($defaultStrings[$key] ?? '') ?>">
                </label>
            <?php endforeach; ?>
        </fieldset>
        <?php endforeach; ?>

        <button type="submit" class="gbg-btn gbg-btn-primary">Spara texter</button>
    </form>
    <form method="post" action="/admin/" style="margin-top:.75rem" onsubmit="return confirm('Återställ ALLA texter till standardvärden?');">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="texter">
        <input type="hidden" name="action" value="reset_strings">
        <button type="submit" class="btn btn-danger">Återställ alla texter</button>
    </form>
</div>

<div class="gbg-admin-panel" data-panel="webbplats" <?= $activeTab === 'webbplats' ? '' : 'hidden' ?>>
    <form class="gbg-form" method="post" action="/admin/">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <input type="hidden" name="active_tab" value="webbplats">
        <input type="hidden" name="action" value="save_settings">
        <label>
            <span>Sitenamn</span>
            <input type="text" name="site_name" value="<?= Helpers::e($siteName) ?>" required>
        </label>
        <label class="gbg-checkbox-label">
            <input type="checkbox" name="auth_enabled" <?= !empty($config['auth_enabled']) ? 'checked' : '' ?>>
            <span>Kräv inloggning för att redigera (läsning är öppet, om inte ett namespace har striktare ACL — se fliken "Användare" och config/namespaces.php)</span>
        </label>
        <label><input type="checkbox" name="history_enabled" <?= ($config['history_enabled'] ?? true) ? 'checked' : '' ?>> Spara versionshistorik separat i data/history/</label>
        <label><input type="checkbox" name="colab_require_login" <?= !empty($config['colab_require_login']) ? 'checked' : '' ?>> Kräv inloggning för att se Samarbeta och kommentera (inklusive export)</label>
        <label><input type="checkbox" name="colab_feedback_require_login" <?= !empty($config['colab_feedback_require_login']) ? 'checked' : '' ?>> Kräv inloggning för att ge feedback (nya kommentarer och svar)</label>
        <p class="gbg-admin-lead">Avmarkerat betyder öppet för alla som får läsa artikeln. Du kan låta alla se kommentarer men kräva inloggning för att ge feedback. Om visningen kräver inloggning gäller det även feedback.</p>
        <label>
            <span>Håll mig inloggad (dagar)</span>
            <input type="number" name="session_lifetime_days" min="1" max="365" value="<?= Helpers::e((string) ($config['session_lifetime_days'] ?? 30)) ?>" style="max-width:8rem">
        </label>
        <p class="gbg-admin-lead">Hur länge en inloggning håller sig utan ny inloggning — glidande fönster, förnyas vid varje besök. Gäller nya inloggningar (redan inloggade sessioner uppdateras vid nästa sidladdning).</p>
        <button type="submit" class="gbg-btn gbg-btn-primary">Spara inställningar</button>
    </form>

    <fieldset class="gbg-admin-fieldset" style="margin-top:1.5rem">
        <legend>Länkar</legend>
        <form class="gbg-form" method="post" action="/admin/">
            <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
            <input type="hidden" name="active_tab" value="webbplats">
            <input type="hidden" name="action" value="save_links">
            <label><input type="checkbox" name="external_links_new_tab" <?= ($config['external_links_new_tab'] ?? true) ? 'checked' : '' ?>> Öppna externa webblänkar i ny flik</label>
            <p>Interna länkar öppnas i samma flik. En extern länk leder till en annan webbplats.</p>
            <label><input type="checkbox" name="distinct_link_colors" <?= ($config['distinct_link_colors'] ?? true) ? 'checked' : '' ?>> Använd separata färger för interna och externa innehållslänkar</label>
            <label>Intern länkfärg <input type="color" name="internal_link_color" value="<?= Helpers::e($config['internal_link_color'] ?? '#0077bc') ?>"></label>
            <label>Extern länkfärg <input type="color" name="external_link_color" value="<?= Helpers::e($config['external_link_color'] ?? '#00446b') ?>"></label>
            <p>Utan separata färger används temats färger. Länkar till sidor som saknas behåller sin varningsfärg.</p>
            <button type="submit" class="gbg-btn gbg-btn-primary">Spara länkinställningar</button>
        </form>
    </fieldset>

    <fieldset class="gbg-admin-fieldset" style="margin-top:1.5rem">
        <legend>Logotyper och favicon</legend>
        <p class="gbg-admin-lead">
            Headern byter bakgrund med ljust/mörkt läge (vit / nästan
            svart) och har därför två egna loggor som växlar live med
            temat — låt inte ljust läge visa en logga som drunknar mot
            en vit bakgrund. Sidfoten är alltid mörk oavsett tema och har
            bara en egen logga. Favicon visas i webbläsarfliken och kan vara
            SVG, PNG eller ICO (max 2 MB).
        </p>
        <?php
        $logoCurrentPaths = ['header' => $headerLogoPath, 'header-dark' => $headerLogoDarkPath, 'footer' => $footerLogoPath, 'favicon' => $config['favicon'] ?? 'img/favicon.svg'];
        foreach (logoTypeConfig() as $logoType => $logoMeta):
            $currentPath = $logoCurrentPaths[$logoType];
            // header-dark utan egen uppladdning visar header_logo som förhandsvisning (det den faktiskt faller tillbaka på).
            $previewPath = $currentPath !== '' ? $currentPath : $headerLogoPath;
        ?>
        <div class="gbg-admin-logo-row">
            <div class="gbg-admin-logo-preview">
                <img src="<?= Helpers::e($assetUrl($previewPath)) ?>" alt="<?= Helpers::e($logoMeta['label']) ?>">
                <span><?= Helpers::e($logoMeta['label']) ?></span>
            </div>
            <form class="gbg-form gbg-admin-logo-form" method="post" action="/admin/" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
                <input type="hidden" name="active_tab" value="webbplats">
                <input type="hidden" name="action" value="upload_logo">
                <input type="hidden" name="logo_type" value="<?= Helpers::e($logoType) ?>">
                <input type="file" name="logo_file" accept="<?= $logoType === 'favicon' ? '.svg,.png,.ico' : '.svg,.png' ?>" required>
                <div class="gbg-admin-logo-actions">
                    <button type="submit" class="gbg-btn gbg-btn-primary">Ladda upp</button>
                    <?php if ($currentPath !== $logoMeta['default']): ?>
                        <button type="submit" formaction="/admin/" name="action" value="reset_logo" class="btn btn-danger" onclick="this.form.logo_file.removeAttribute('required')">Återställ</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <?php endforeach; ?>
        <p class="gbg-admin-lead">Logotyper: SVG eller PNG. Favicon: SVG, PNG eller ICO. Max 2 MB per fil.</p>
    </fieldset>

    <fieldset class="gbg-admin-fieldset" style="margin-top:1.5rem">
        <legend>Exportera och importera innehåll</legend>
        <p class="gbg-admin-lead">
            Ladda ner hela <code>/content</code> (alla sidors .md-filer, i
            alla namespace) som en zip-fil — t.ex. för backup eller för att
            flytta innehållet till en annan installation.
        </p>
        <a class="gbg-btn gbg-btn-primary" href="/admin/?do=export_content">Ladda ner .zip</a>
        <h3>Importera en wikiexport</h3>
        <p>Välj en tidigare exporterad ZIP. Filerna återställs under <code>content/</code> med samma mappar och filnamn. Befintliga filer hoppas över. Exporten omfattar inte bilder, användare eller inställningar.</p>
        <form class="gbg-form" method="post" action="/admin/" enctype="multipart/form-data" id="content-import-form">
            <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
            <input type="hidden" name="active_tab" value="webbplats">
            <input type="hidden" name="action" value="import_content">
            <label><span>Exporterad ZIP-fil</span><input type="file" name="content_zip" accept=".zip,application/zip" required></label>
            <?php $importLimits = ContentImport::limits($root); ?>
            <p>Filen laddas upp i små delar och importeras i omgångar. Max <?= $importLimits['max_zip_mb'] ?> MB ZIP, <?= $importLimits['max_unpacked_mb'] ?> MB uppackat och <?= $importLimits['max_file_mb'] ?> MB per fil. Gränserna ändras i <code>config/import.php</code>.</p>
            <p>PHP-gränser per anrop: upload_max_filesize = <?= Helpers::e(ini_get('upload_max_filesize')) ?>, post_max_size = <?= Helpers::e(ini_get('post_max_size')) ?>. Behåll sidan öppen tills importen är klar.</p>
            <progress id="import-progress" max="100" value="0" hidden style="width:100%" aria-label="Importförlopp"></progress>
            <p id="import-status" role="status" aria-live="polite"></p>
            <button type="submit" class="gbg-btn gbg-btn-primary">Importera .zip</button>
            <button type="button" id="import-pause" class="gbg-btn" hidden>Pausa</button>
        </form>
    </fieldset>

    <fieldset class="gbg-admin-fieldset" style="margin-top:1.5rem">
        <legend>Meny &amp; sidopanel</legend>
        <p class="gbg-admin-lead">
            Toppmenyn och sidopanelen styrs (om filerna finns) av två
            särskilda sidor i innehållsroten. De är avsiktligt dolda från
            sökningen och sidträdet (liksom alla filnamn som börjar med
            "_") eftersom de inte är vanligt innehåll — redigera dem här
            istället.
        </p>
        <p><a href="/_topbar?do=edit">Redigera _topbar.md</a> — punktlista som styr toppmenyns länkar.</p>
        <p><a href="/_sidebar?do=edit">Redigera _sidebar.md</a> — innehållet i sidopanelen (rotens, används där ett namespace saknar en egen).</p>
    </fieldset>
</div>

<script>
// Upload in small chunks, then process bounded batches. Offsets make retries idempotent.
(function () {
    const form=document.getElementById('content-import-form');
    if(!form) return;
    const input=form.querySelector('[name="content_zip"]'), submit=form.querySelector('[type="submit"]');
    const progress=document.getElementById('import-progress'), status=document.getElementById('import-status'), pause=document.getElementById('import-pause');
    let job=null, busy=false, paused=false;
    input.addEventListener('change', ()=>{job=null; submit.textContent='Importera .zip';});
    pause.onclick=()=>{paused=true; pause.disabled=true; status.textContent='Pausar efter pågående omgång…';};
    async function call(action, fields={}, chunk=null) {
        const body=new FormData();
        body.set('csrf_token', form.querySelector('[name="csrf_token"]').value);
        body.set('action',action);
        for(const [key,value] of Object.entries(fields)) body.set(key,String(value));
        if(chunk) body.set('chunk',chunk,'part.bin');
        const response=await fetch('/admin/?do=import_api',{method:'POST',body,credentials:'same-origin',headers:{Accept:'application/json'}});
        let data;
        try {data=await response.json();} catch(e) {throw new Error('Servern svarade inte med importdata (HTTP '+response.status+'). Kontrollera inloggning och webbserverns uppladdningsgräns.');}
        if(!response.ok || !data.ok) throw new Error(data.error || 'Importen misslyckades.');
        return data.job;
    }
    form.addEventListener('submit',async event=>{
        event.preventDefault(); if(busy || !input.files[0]) return;
        const file=input.files[0]; busy=true; paused=false;
        submit.disabled=true; input.disabled=true; pause.hidden=false; pause.disabled=false; progress.hidden=false;
        try {
            if(!job) job=await call('import_begin',{size:file.size});
            while(job.received<file.size && !paused) {
                status.textContent='Laddar upp ZIP: '+Math.floor(job.received/file.size*100)+' %';
                progress.value=job.received/file.size*50;
                job=await call('import_chunk',{id:job.id,offset:job.received},file.slice(job.received,job.received+job.chunk_size));
            }
            while(job.received===file.size && !job.done && !paused) {
                status.textContent=job.total ? 'Importerar: '+job.next+' / '+job.total+' filer' : 'Validerar ZIP och förbereder import…';
                progress.value=50+(job.total?job.next/job.total*50:0);
                job=await call('import_step',{id:job.id,offset:job.next});
            }
            if(job.done) {progress.value=100; status.textContent='Import klar: '+job.imported+' importerade, '+job.skipped+' befintliga filer hoppades över.'; job=null; input.value='';}
            else status.textContent='Pausad. Klicka Fortsätt import för att fortsätta.';
        } catch(error) {status.textContent=error.message+' Du kan försöka fortsätta, eller välja filen igen för att börja om. Befintliga filer bevaras.';}
        finally {busy=false; submit.disabled=false; input.disabled=false; pause.hidden=true; submit.textContent=job?'Fortsätt import':'Importera .zip';}
    });
})();
</script>
<?php endif; ?>
<script>
(function () {
    var tabs = document.querySelectorAll('.gbg-admin-tab');
    var panels = document.querySelectorAll('.gbg-admin-panel');
    var toggle = document.querySelector('.gbg-admin-toggle');
    var nav = toggle.closest('nav');
    function closeMenu() {
        toggle.setAttribute('aria-expanded', 'false');
    }
    toggle.addEventListener('click', function () {
        toggle.setAttribute('aria-expanded', toggle.getAttribute('aria-expanded') !== 'true');
    });
    nav.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
            closeMenu();
            toggle.focus();
        }
    });
    function closeOutside(event) {
        if (!nav.contains(event.target)) closeMenu();
    }
    document.addEventListener('click', closeOutside);
    document.addEventListener('focusin', closeOutside);
    function activate(name) {
        tabs.forEach(function (t) {
            if (t.dataset.tab === name) {
                t.setAttribute('aria-current', 'true');
                toggle.querySelector('.gbg-admin-section').textContent = t.closest('.gbg-admin-group').querySelector('h2').textContent;
                toggle.querySelector('strong').textContent = t.textContent;
            } else {
                t.removeAttribute('aria-current');
            }
        });
        panels.forEach(function (p) { p.hidden = p.dataset.panel !== name; });
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () {
        if (t.dataset.tab === 'skills' && !document.getElementById('skillAdmin')) {
            window.location.assign('/admin/?tab=skills');
            return;
        }
        if (t.dataset.tab === 'okr' && !document.querySelector('[data-panel="okr"] .okr-filters')) {
            window.location.assign('/admin/?tab=okr');
            return;
        }
        activate(t.dataset.tab);
        if (toggle.getAttribute('aria-expanded') === 'true') {
            closeMenu();
            toggle.focus();
        }
    }); });
    activate(<?= json_encode($activeTab) ?>);
    var git = document.getElementById('git-actions');
    if (git) git.addEventListener('submit', function (event) {
        if (git.hasAttribute('aria-busy')) { event.preventDefault(); return; }
        git.setAttribute('aria-busy', 'true');
        git.querySelector('[role=status]').textContent = event.submitter.value === 'git_test'
            ? 'Testar anslutningen…' : 'Synkar filer…';
    });
})();
</script>
<?php
$bodyHtml = ob_get_clean();

echo $templates->render('layout', [
    'siteName'    => $siteName,
    'searchEnabled' => $config['search_enabled'] ?? true,
    'lang'        => $lang,
    'menu'        => $menu,
    'strings'     => $strings,
    'assetUrl'    => $assetUrl,
    'currentId'   => '',
    'view'        => 'admin',
    'page'        => ['title' => $isAdmin ? 'Adminpanel' : 'Mitt konto'],
    'pageId'      => new PageId('start'),
    'pageTree'    => Helpers::buildPageTree(new PageLoader($root . '/content')),
    'authEnabled' => $auth->isEnabled(),
    'currentUser' => $currentUser,
    'isAdmin'     => $isAdmin,
    'headerLogo'     => $headerLogoPath,
    'headerLogoDark' => $headerLogoDarkPath,
    'footerLogo'     => $footerLogoPath,
    'favicon'        => $config['favicon'] ?? 'img/favicon.svg',
    'linkSettings'   => $config,
    'bodyHtml'    => '<div class="gbg-admin">' . $bodyHtml . '</div>',
]);
