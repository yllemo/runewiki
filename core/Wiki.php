<?php
/**
 * core/Wiki.php
 *
 * Motorns kärna. Bygger upp alla komponenter (PageLoader, Parser,
 * TemplateEngine, PluginManager, Cache, Search, Auth, History, Media),
 * låter Router tolka requesten och dispatchar till rätt handler.
 *
 * Anropas enbart från index.php i projektroten.
 */

class Wiki
{
    private array $config;
    private string $root;
    private PageLoader $pages;
    private Media $media;
    private References $references;
    private Parser $parser;
    private TemplateEngine $templates;
    private PluginManager $plugins;
    private Cache $cache;
    private Search $search;
    private Auth $auth;
    private Acl $acl;
    /** True om config/acl.php faktiskt definierar minst en grupp — se canEditNamespace(). */
    private bool $aclConfigured;
    private History $history;
    private NamespaceResolver $namespaces;
    private ?array $topbarMenu;
    private array $defaultMenu;
    private array $strings;

    public function __construct(array $config, string $rootDir)
    {
        $this->root   = rtrim($rootDir, '/');
        $this->config = $config;
        if (isset($config['timezone'])) date_default_timezone_set($config['timezone']);

        $contentDir   = $this->root . '/content';
        $mediaDir     = $this->root . '/' . ($config['media_dir'] ?? 'images');
        $templatesDir = $this->root . '/templates';
        $pluginsDir   = $this->root . '/plugins';
        $dataDir      = $this->root . '/data';

        $mediaConfig     = Helpers::loadConfig($this->root . '/config/media.php');
        $namespaceConfig = Helpers::loadConfig($this->root . '/config/namespaces.php');
        $interwikiConfig = Helpers::loadConfig($this->root . '/config/interwiki.php');
        $pluginConfig    = Helpers::loadConfig($this->root . '/config/plugins.php');
        $aclConfig       = Helpers::loadConfig($this->root . '/config/acl.php');

        // Menyprioritet (se menuFor()):
        //   1. content/_topbar.md — om den finns styr den ALLTID toppmenyn,
        //      site-wide, oavsett vad config/namespaces.php säger.
        //   2. config/namespaces.php — ett namespace kan ha en egen 'menu'-
        //      nyckel (se settingsFor()) som används när _topbar.md saknas.
        //   3. config/menu.php — global fallback-meny.
        $this->defaultMenu = Helpers::loadConfig($this->root . '/config/menu.php');

        // Alla texter i temats header/footer (tagline, sidfotstexter, knapp-
        // etiketter m.m.) kan skrivas över i config/strings.php — se
        // Helpers::resolveStrings() / Helpers::defaultStrings().
        $this->strings = Helpers::resolveStrings($this->root, $config['site_name'] ?? 'RuneWiki');

        $this->plugins = new PluginManager();
        $this->plugins->loadEnabled($pluginConfig, $pluginsDir);

        $this->pages      = new PageLoader($contentDir, fn (PageId $id, ?string $raw = null) => $this->canReadPage($id, $raw));
        $this->references = new References($this->pages, $interwikiConfig);
        $this->media      = new Media($mediaDir, $mediaConfig);
        $this->parser     = new Parser($interwikiConfig, $this->pages, $this->plugins,
            fn (PageId $id) => $this->canReadPage($id),
            fn () => $this->auth->currentUser() !== null);
        $this->templates  = new TemplateEngine($templatesDir, $config['theme'] ?? 'default');
        $this->cache      = new Cache($dataDir . '/cache', (bool) ($config['cache_enabled'] ?? true));
        $this->search     = new Search($contentDir, $this->pages);
        $this->auth       = new Auth($dataDir . '/users/users.php', (bool) ($config['auth_enabled'] ?? false), (int) ($config['session_lifetime_days'] ?? 30));
        $this->acl        = new Acl($aclConfig['groups'] ?? []);
        $this->aclConfigured = !empty($aclConfig['groups']);
        $this->history    = new History($dataDir . '/history', (bool) ($config['history_enabled'] ?? true), (int) ($config['history_max_versions'] ?? 10));
        $this->namespaces = new NamespaceResolver($namespaceConfig);
        $this->topbarMenu = Helpers::loadTopbarMenu($contentDir, $this->pages);
    }

    public function run(): void
    {
        header('Cache-Control: private, no-store');
        $router  = new Router();
        $intent  = $router->resolve($_SERVER['REQUEST_URI'] ?? '/', $_SERVER['REQUEST_METHOD'] ?? 'GET', $this->config['start_page'] ?? 'start');
        if ($intent['action'] === 'search' && !($this->config['search_enabled'] ?? true)) {
            http_response_code(404);
            return;
        }
        if ($intent['id'] !== null && !$this->canReadPage(new PageId($intent['id']))) {
            echo $this->accessDenied((new PageId($intent['id']))->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
            return;
        }

        echo match ($intent['action']) {
            'mermaid-save' => $this->handleMermaidSave($intent['id']),
            'svg'          => $this->handleSvg(),
            'view'         => $this->handleView($intent['id']),
            'table-save'   => $this->handleTableSave($intent['id']),
            'skill-save'   => $this->handleSkillSave(),
            'okr-save'     => $this->handleOkrSave($intent['id']),
            'table'        => $this->handleTable($intent['id']),
            'taxonomy'     => $this->handleTaxonomy($intent['id']),
            'metadata'     => $this->handleMetadata($intent['id']),
            'reader'       => $this->handleReader($intent['id']),
            'focus'        => $this->handleFocus($intent['id']),
            'colab'        => $this->handleColab($intent['id']),
            'edit'         => $this->handleEdit($intent['id']),
            'save'         => $this->handleSave($intent['id']),
            'form'         => $this->handleForm($intent['id']),
            'delete'       => $this->handleDelete($intent['id']),
            'history'      => $this->handleHistory($intent['id']),
            'move'         => $this->handleMove($intent['id']),
            'search'       => $this->handleSearch($intent['query']),
            'media-upload' => $this->handleMediaUpload($intent['namespace']),
            'media-delete' => $this->handleMediaDelete($intent['namespace']),
            'media-list'   => $this->handleMediaList($intent['namespace']),
            'download'     => $this->handleDownload($intent['id']),
            'login'        => $this->handleLogin($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'logout'       => $this->handleLogout(),
            default        => $this->handleView('start'),
        };
    }

    /**
     * Skickar en icke-inloggad besökare till inloggningsformuläret, med
     * $returnTo ihågkommet så de hamnar tillbaka där de försökte redigera
     * efter lyckad inloggning. Anropas i toppen av varje redigerande
     * handler (edit/save/delete/media-upload) — se Auth::canEdit().
     */
    private function requireLogin(string $returnTo): string
    {
        header('Location: /?do=login&redirect_to=' . rawurlencode($returnTo));
        return '';
    }

    /**
     * Namespace-ACL plus page frontmatter. The page login requirement is
     * enforced even when auth_enabled is false. Check the loaded snapshot too.
     */
    private function canReadPage(PageId $id, ?string $raw = null): bool
    {
        return $this->canReadNamespace($id->namespace())
            && ($raw === null
                ? PageAccess::canReadFile($id->toFilePath($this->root . '/content'), $this->auth->currentUser() !== null)
                : PageAccess::canReadRaw($raw, $this->auth->currentUser() !== null));
    }

    /** Explicit namespace login requirements also apply when global auth is disabled. */
    private function canReadNamespace(string $namespace): bool
    {
        if ($this->namespaces->requiresLogin($namespace) && $this->auth->currentUser() === null) return false;
        if (!$this->auth->isEnabled()) {
            return true;
        }
        $mode = $this->namespaces->settingsFor($namespace)['acl'] ?? 'public';
        if ($mode === 'public') {
            return true;
        }
        $user = $this->auth->currentUser();
        if ($user === null) {
            return false;
        }
        if ($mode === 'login') {
            return true;
        }
        // 'private': inloggning räcker inte — kräver en grupp med
        // uttrycklig läs- eller redigeringsrätt till just detta namespace.
        return $this->acl->can($this->auth->groupsFor($user), $namespace, 'read');
    }

    /**
     * Redigeringsrätt för $namespace — kräver inloggning (om auth_enabled)
     * OCH en grupp (config/acl.php) med edit/"*" för namespacet. Ersätter
     * Auth::canEdit() på alla ställen som faktiskt rör EN sidas/ETT
     * namespaces innehåll (Auth::canEdit() själv är kvar som den grova
     * "är man inloggad alls"-kollen, t.ex. för att visa/dölja UI).
     */
    private function canEditNamespace(string $namespace): bool
    {
        if (!$this->auth->isEnabled()) {
            return true;
        }
        $user = $this->auth->currentUser();
        if ($user === null) {
            return false;
        }
        // Skyddsnät: om config/acl.php av någon anledning saknar grupper helt
        // (borttagen fil, misslyckad deploy m.m.) ska det INTE tyst låsa ute
        // alla inloggade från att redigera — degradera till samma öppna
        // "inloggad = kan redigera"-beteende som innan ACL fanns, istället
        // för ett förvirrande "saknar behörighet" utan uppenbar orsak.
        if (!$this->aclConfigured) {
            return true;
        }
        return $this->acl->can($this->auth->groupsFor($user), $namespace, 'edit');
    }

    /**
     * Nekad åtkomst till $namespace: skickar till inloggning om man inte
     * är inloggad alls (samma som requireLogin()), annars en 403-sida —
     * man ÄR inloggad men saknar rätt grupp för just det här namespacet,
     * så att skicka till inloggningsformuläret igen vore meningslöst.
     */
    private function accessDenied(string $namespace, string $returnTo): string
    {
        if ($this->auth->currentUser() === null) {
            return $this->requireLogin($returnTo);
        }
        http_response_code(403);
        $id = new PageId($namespace !== '' ? $namespace : 'start');
        return $this->templates->render('layout', $this->baseData($id, [
            'view'     => 'error',
            'page'     => ['title' => 'Åtkomst nekad'],
            'pageId'   => $id,
            'bodyHtml' => '<p>Du är inloggad, men har inte behörighet till det här namespacet.</p>',
        ]));
    }

    /**
     * Löser vilken toppmeny som gäller för sidans namespace.
     *
     * content/_topbar.md (om den finns) styr ALLTID menyn, site-wide —
     * den ska kunna lita på att synas överallt oavsett per-namespace-
     * inställningar. Saknas den kan config/namespaces.php ge namespacet
     * en egen meny (nyckeln 'menu', samma format som config/menu.php);
     * annars faller den tillbaka på config/menu.php.
     */
    private function menuFor(string $namespace): array
    {
        if ($this->topbarMenu !== null) {
            return $this->topbarMenu;
        }

        $settings = $this->namespaces->settingsFor($namespace);
        return $settings['menu'] ?? $this->defaultMenu;
    }

    private function baseData(PageId $id, array $extra = []): array
    {
        $sidebarRaw = $this->pages->sidebar($id);

        // Sidindexet i sidfoten ska inte avslöja namespaces man saknar
        // läsrätt till (t.ex. acl: private) — filtrera bort dem per grupp.
        $pageTree = Helpers::buildPageTree($this->pages);
        foreach (array_keys($pageTree) as $ns) {
            if (!$this->canReadNamespace($ns === '_root' ? '' : $ns)) {
                unset($pageTree[$ns]);
            }
        }

        return array_merge([
            'siteName'  => $this->config['site_name'] ?? 'RuneWiki',
            'searchEnabled' => $this->config['search_enabled'] ?? true,
            'lang'      => $this->config['language'] ?? 'sv',
            'menu'      => $this->menuFor($id->namespace()),
            'strings'   => $this->strings,
            'headerLogo'     => $this->config['header_logo'] ?? 'img/logo.svg',
            'headerLogoDark' => $this->config['header_logo_dark'] ?? '',
            'footerLogo'     => $this->config['footer_logo'] ?? 'img/logo.svg',
            'favicon'        => $this->config['favicon'] ?? 'img/favicon.svg',
            'linkSettings'   => $this->config,
            'assetUrl'  => fn ($p) => $this->templates->assetUrl($p),
            'sidebarHtml' => $sidebarRaw ? $this->parser->toHtml($sidebarRaw) : '',
            'currentId' => $id->id(),
            'pageTree'  => $pageTree,
            // Styr login/logout-UI:t i header.php — se Auth::canEdit().
            'authEnabled' => $this->auth->isEnabled(),
            'currentUser' => $this->auth->currentUser(),
            'isAdmin' => in_array('admin', $this->auth->currentUserGroups(), true),
        ], $extra);
    }

    /** Plockar ut texten från första # rubrik i Markdown-brödtexten. */
    private function extractTitleFromBody(string $body): ?string
    {
        if (preg_match('/^#\s+(.+?)(?:\s+#+\s*)?$/m', trim($body), $m)) {
            return trim($m[1]);
        }
        return null;
    }

    private function handleView(string $rawId): string
    {
        $id = new PageId($rawId);

        if (!$this->canReadNamespace($id->namespace())) {
            return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? $id->url());
        }

        if (!$this->pages->exists($id)) {
            return $this->templates->render('layout', $this->baseData($id, [
                'view'    => 'missing',
                'page'    => ['title' => $id->title()],
                'pageId'  => $id,
                'bodyHtml' => $this->templates->render('missing', [
                    'pageId' => $id,
                ]),
            ]));
        }

        $filePath = $id->toFilePath($this->root . '/content');
        $page = $this->pages->load($id);
        if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            $redirect = $this->plugins->trigger('page_redirect', ['id' => $id->id(), 'url' => $id->url(), 'page' => $page]);
            if (!empty($redirect['redirect_url'])) {
                header('Cache-Control: private, no-store');
                header('Location: ' . $redirect['redirect_url'], true, 302);
                return '';
            }
        }
        $authenticated = $this->auth->currentUser() !== null;
        $cacheKey = 'page:' . $id->id() . ':' . filemtime($filePath) . '-parser-' . Parser::VERSION
            . '-auth-' . (int) $authenticated;
        // Länktitlar kan bero på besökarens läsrättigheter.
        $cacheTitles = !$this->aclConfigured && empty($this->config['auth_enabled'])
            && !str_contains($page['body'], '[[') && !str_contains($page['body'], '](');
        $controls = [];
        $objective = Okr::objective($page['meta'], ltrim($page['body']), $authenticated, false, $controls);
        $closed = Okr::isClosed($page['meta']);
        $editable = ($objective || $closed) && $this->canEditNamespace($id->namespace());
        $dynamicPage = $controls || $this->plugins->hasHook('page_markdown') || str_contains($page['body'], '{{recent')
            || str_contains($page['body'], '{{tag-[') || str_contains($page['body'], '{{okr');
        $bodyHtml = $cacheTitles && !$dynamicPage ? $this->cache->get($cacheKey) : null;

        if ($bodyHtml === null) {
            $rows = [];
            $source = $controls ? OkrView::markInputs($page['body'], $controls, $rows, $editable) : $page['body'];
            $markdown = $this->plugins->trigger('page_markdown', [
                'id' => $id->id(), 'markdown' => $source, 'authenticated' => $authenticated,
            ])['markdown'] ?? $source;
            $bodyHtml = $this->parser->toHtml($markdown, okrRows: $rows);
            if ($cacheTitles && !$dynamicPage) $this->cache->set($cacheKey, $bodyHtml);
        }

        if ($objective || ($closed && $editable)) {
            $panel = $objective ? OkrView::summary($objective) : '';
            if ($editable) $panel .= OkrView::actions($closed);
            $bodyHtml = OkrView::afterTitle($bodyHtml, $panel);
        }

        // Hooks som alltid körs, även vid cache-träff
        $ctx = $this->plugins->trigger('page_view', [
            'id'        => $id->id(),
            'html'      => $bodyHtml,
            'page_meta' => $page['meta'],
            'file_path' => $filePath,
            'page'      => $page,
        ]);
        $bodyHtml = $ctx['html'] ?? $bodyHtml;
        if ($editable) {
            header('Cache-Control: private, no-store');
            $bodyHtml = '<div data-okr-url="' . Helpers::e($id->url() . '?do=okr-save') . '" data-revision="'
                . hash('sha256', $page['raw']) . '" data-csrf="' . Helpers::e(Helpers::csrfToken()) . '">' . $bodyHtml . '</div>';
        }

        // Bakåtlänkar från namespaces man saknar läsrätt till ska inte
        // avslöja att de källsidorna existerar.
        $backlinks = array_values(array_filter(
            $this->references->backlinks($id),
            fn (array $source) => $this->canReadPage(new PageId($source['id']))
        ));

        $renderedPage = $this->templates->render('page', [
            'searchEnabled' => $this->config['search_enabled'] ?? true,
            'canDelete' => $this->canEditNamespace($id->namespace()),
            'metadata' => $page['meta'],
            'canViewColab' => empty($this->config['colab_require_login']) || $authenticated,
            'metadataSettings' => Metadata::settings($this->root),
            'backlinks' => $backlinks,
            'page'     => array_merge($page['meta'], ['title' => $page['title']]),
            'pageId'   => $id,
            'bodyHtml' => $bodyHtml,
            'strings'  => $this->strings,
        ]);

        return $this->templates->render('layout', $this->baseData($id, [
            'okrEditable' => $editable,
            'mermaidEditor' => $this->canEditNamespace($id->namespace()) ? ['url' => $id->url() . '?do=mermaid-save', 'revision' => hash('sha256', $page['raw']), 'csrf' => Helpers::csrfToken()] : null,
            'view'     => 'page',
            'page'     => array_merge($page['meta'], ['title' => $page['title']]),
            'pageId'   => $id,
            'bodyHtml' => $renderedPage,
        ]));
    }

    /**
     * ?do=download — laddar ner sidans råa .md-fil (frontmatter + brödtext,
     * exakt som den ligger på disk). Samma läsrätt som handleView() —
     * öppet för alla om inte ACL säger annat (config/namespaces.php).
     */
    private function handleMetadata(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canReadNamespace($id->namespace())) return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
        $page = $this->pages->load($id);
        if ($page === null) { http_response_code(404); return 'Sidan hittades inte.'; }
        $html = $this->templates->render('metadata', ['pageId' => $id, 'title' => $page['title'],
            'metadata' => $page['meta'], 'metadataSettings' => Metadata::settings($this->root)]);
        return $this->templates->render('layout', $this->baseData($id, ['view' => 'metadata', 'pageId' => $id,
            'page' => ['title' => 'Metadata – ' . $page['title']], 'bodyHtml' => $html]));
    }

    private function handleColab(string $rawId): string
    {
        header('Cache-Control: private, no-store');
        if (!empty($this->config['colab_require_login']) && $this->auth->currentUser() === null) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($_GET['op'])) {
                return $this->requireLogin($_SERVER['REQUEST_URI'] ?? '/');
            }
            return $this->jsonResponse(['error' => 'Du måste logga in för att öppna Samarbeta och läsa eller skriva kommentarer.'], 401);
        }
        $id = new PageId($rawId);
        if (!$this->canReadNamespace($id->namespace())) return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
        $page = $this->pages->load($id);
        if (!$page) { http_response_code(404); return 'Sidan hittades inte.'; }
        header('Cache-Control: private, no-store');
        $store = new Comments($this->root . '/data/comments');
        $user = $this->auth->currentUser();
        $moderate = $user !== null && $this->canEditNamespace($id->namespace());
        $canComment = $user !== null || empty($this->config['colab_feedback_require_login']);
        $operation = (string) ($_GET['op'] ?? '');
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) return $this->jsonResponse(['error' => 'Sessionen har gått ut. Ladda om sidan.'], 403);
                $action = (string) ($_POST['action'] ?? 'add');
                if ($action !== 'add' && (!$moderate || !in_array($action, ['resolve', 'delete'], true))) return $this->jsonResponse(['error' => 'Du saknar rätt att ändra kommentarer.'], 403);
                if ($action === 'add') {
                    if (!$canComment) return $this->jsonResponse(['error' => 'Du måste logga in för att lämna feedback.'], 401);
                    if (time() - ($_SESSION['comment_last'] ?? 0) < 5) return $this->jsonResponse(['error' => 'Vänta några sekunder mellan kommentarerna.'], 429);
                    $visible = Comments::text($this->parser->toHtml($page['body']));
                    $public = Comments::text($this->parser->toHtml(MarkdownVisibility::filter($page['body'], false)));
                    $items = $store->change($id->id(), fn ($items) => Comments::add($items, $_POST, $user, $visible, $public));
                    $_SESSION['comment_last'] = time();
                } else $items = $store->change($id->id(), fn ($items) => Comments::moderate($items, (string) ($_POST['id'] ?? ''), $action));
                return $this->jsonResponse(['comments' => Comments::visible($items, $user !== null)]);
            }
            $items = Comments::visible($store->read($id->id()), $user !== null);
            if ($operation === 'list') return $this->jsonResponse(['comments' => $items]);
            if (in_array($operation, ['export-json', 'export-text'], true)) {
                $json = $operation === 'export-json';
                header('Content-Type: ' . ($json ? 'application/json' : 'text/plain') . '; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . str_replace(':', '_', $id->id()) . '-kommentarer.' . ($json ? 'json' : 'txt') . '"');
                if ($json) return json_encode(['page' => $id->id(), 'comments' => $items], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $text = 'Kommentarer: ' . $page['title'] . "\n\n";
                foreach ($items as $c) $text .= '[' . ($c['resolved'] ? 'Löst' : 'Öppen') . '] ' . $c['author'] . ($c['authenticated'] ? '' : ' (gäst)') . ' — ' . $c['created'] . "\nID: " . $c['id'] . ($c['parent'] ? ' | Svar på: ' . $c['parent'] : '') . "\n" . ($c['quote'] ? '> ' . $c['quote'] . "\n" : '') . $c['text'] . "\n\n";
                return $text;
            }
            $html = $this->templates->render('colab', ['pageId' => $id, 'page' => $page, 'articleHtml' => $this->parser->toHtml($page['body']), 'comments' => $items, 'canModerate' => $moderate, 'canComment' => $canComment, 'currentUser' => $user, 'assetUrl' => fn ($p) => $this->templates->assetUrl($p)]);
            return $this->templates->render('layout', $this->baseData($id, ['view' => 'colab', 'pageId' => $id, 'page' => ['title' => 'Samarbeta – ' . $page['title']], 'bodyHtml' => $html]));
        } catch (Throwable $e) {
            return $this->jsonResponse(['error' => $e instanceof RuntimeException ? $e->getMessage() : 'Kunde inte läsa eller spara kommentarer.'], 422);
        }
    }

    private function handleFocus(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canReadNamespace($id->namespace())) {
            return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
        }
        $page = $this->pages->load($id);
        if ($page === null) {
            http_response_code(404);
            return 'Sidan hittades inte.';
        }
        header('Cache-Control: private, no-store');
        return $this->templates->render('focus', [
            'articleUrl' => $id->url(),
            'focusData' => ['title' => $page['title'],
                'body' => MarkdownVisibility::filter($page['body'], $this->auth->currentUser() !== null)],
        ]);
    }

    private function handleReader(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canReadNamespace($id->namespace())) {
            return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
        }
        $page = $this->pages->load($id);
        if ($page === null) {
            http_response_code(404);
            return 'Sidan hittades inte.';
        }
        header('Cache-Control: private, no-store');
        $authenticated = $this->auth->currentUser() !== null;
        $controls = $rows = [];
        $objective = Okr::objective($page['meta'], ltrim($page['body']), $authenticated, false, $controls);
        $source = $controls ? OkrView::markInputs($page['body'], $controls, $rows, false) : $page['body'];
        $html = $this->parser->toHtml($source, false, $rows);
        $metadata = Metadata::visible($page['meta'], Metadata::settings($this->root));
        if ($objective) {
            $html = OkrView::afterTitle($html, OkrView::summary($objective));
            unset($metadata['okr']);
        }
        return $this->templates->render('reader', [
            'articleUrl' => $id->url(),
            'readerData' => [
                'metadata' => $metadata,
                'raw' => MarkdownVisibility::filter($page['raw'], $authenticated),
                'html' => $html,
                'title' => $page['title'],
                'filename' => str_replace(':', '_', $id->id()),
            ],
        ]);
    }

    private function handleTable(string $rawId): string
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); return $this->jsonResponse(['error' => 'Use GET'], 405); }
        $format = $_GET['format'] ?? 'json'; $selector = $_GET['table'] ?? '1';
        if (!is_string($format) || !in_array($format, ['json', 'csv'], true) || !is_string($selector) || strlen($selector) > 64)
            return $this->jsonResponse(['error' => 'Invalid table or format'], 400);
        $id = new PageId($rawId);
        if (str_starts_with(implode('.', $id->nameParts()), '_')) return $this->jsonResponse(['error' => 'Table unavailable'], 404);
        $page = $this->pages->load($id);
        if (!$page) return $this->jsonResponse(['error' => 'Table unavailable'], 404);
        $raw = MarkdownVisibility::filter($page['raw'], $this->auth->currentUser() !== null);
        [$meta, $body] = FrontMatter::parse($raw);
        try { $document = MarkdownTable::document(['id' => $id->id(), 'title' => PageLoader::displayTitle($id, $meta, $body), 'markdown' => $raw], $selector); }
        catch (InvalidArgumentException $e) { return $this->jsonResponse(['error' => $e->getMessage()], 400); }
        if (!$document) return $this->jsonResponse(['error' => 'Table unavailable'], 404);
        if ($format === 'json') return $this->jsonResponse($document);
        header('Content-Type: text/csv; charset=utf-8'); header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . str_replace(':', '_', $id->id()) . '-table.csv"');
        return MarkdownTable::csv($document);
    }

    private function handleTaxonomy(string $rawId): string
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET'); return $this->jsonResponse(['error' => 'Use GET'], 405);
        }
        $format = $_GET['format'] ?? 'tree';
        if (!is_string($format) || !in_array($format, ['tree', 'list', 'markdown', 'csv'], true)) return $this->jsonResponse(['error' => 'Invalid format'], 400);
        $id = new PageId($rawId);
        if (str_starts_with(implode('.', $id->nameParts()), '_')) return $this->jsonResponse(['error' => 'Taxonomy unavailable'], 404);
        $page = $this->pages->load($id);
        if (!$page) return $this->jsonResponse(['error' => 'Taxonomy unavailable'], 404);
        $raw = MarkdownVisibility::filter($page['raw'], $this->auth->currentUser() !== null);
        [$meta, $body] = FrontMatter::parse($raw);
        try {
            $document = Taxonomy::document(['id' => $id->id(), 'title' => PageLoader::displayTitle($id, $meta, $body), 'markdown' => $raw], $format === 'csv' ? 'list' : $format);
        } catch (InvalidArgumentException $e) { return $this->jsonResponse(['error' => $e->getMessage()], 400); }
        if (!$document) return $this->jsonResponse(['error' => 'Taxonomy unavailable'], 404);
        if (isset($_GET['block'])) {
            $block = $_GET['block'];
            if (!is_string($block) || !ctype_digit($block) || (int)$block < 1) return $this->jsonResponse(['error' => 'Invalid block'], 400);
            $document['taxonomies'] = array_values(array_filter($document['taxonomies'], fn($entry) => $entry['block'] === (int)$block));
            if (!$document['taxonomies']) return $this->jsonResponse(['error' => 'Taxonomy unavailable'], 404);
        }

        if ($format !== 'csv') return $this->jsonResponse($document);
        header('Content-Type: text/csv; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . str_replace(':', '_', $id->id()) . '.csv"');
        return Taxonomy::csv($document);
    }

    private function handleDownload(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canReadNamespace($id->namespace())) {
            http_response_code(403);
            return 'Åtkomst nekad.';
        }
        $page = $this->pages->load($id);
        if ($page === null) {
            http_response_code(404);
            return 'Sidan hittades inte.';
        }

        $filename = str_replace(':', '_', $id->id()) . '.md';
        // Apply the same login visibility as the article, without control tags.
        $download = MarkdownVisibility::filter($page['raw'], $this->auth->currentUser() !== null);
        header('Cache-Control: private, no-store');
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($download));
        return $download;
    }

    private function handleEdit(string $rawId, ?string $submittedRaw = null, ?string $error = null): string
    {
        $id = new PageId($rawId);
        if (!$this->canEditNamespace($id->namespace())) {
            return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
        }

        $existing = $this->pages->load($id);

        $newBody = str_starts_with(basename($id->toFilePath($this->root . '/content')), '_')
            ? ''
            : FrontMatter::build(['title' => $id->title(), 'tags' => ['example']], '# ' . $id->title() . "\n\n");
        $okrTemplate = $newBody === '' ? null : FrontMatter::build(['okr' => [
            'period' => date('Y') . '-Q' . (int)ceil((int)date('n') / 3),
            'team' => '', 'owner' => $this->auth->currentUser() ?? '', 'status' => 'planerad',
        ]], '# ' . $id->title() . "\n\n- [ ] Första nyckelresultatet\n- [0/20] Antal genomförda intervjuer\n\n## KR: Resultat med delsteg\n- [ ] Första delsteget\n- [ ] Andra delsteget\n");
        if (!$existing && $okrTemplate && ($_GET['template'] ?? '') === 'okr') $newBody = $okrTemplate;
        $skillTemplate = $newBody === '' ? null : FrontMatter::build(['skill' => [
            'enabled' => true, 'description' => 'Beskriv när skillen ska användas',
        ]], '# ' . $id->title() . "\n\n## Uppdrag\nSammanfatta underlaget för teamet.\n\n## Svarsformat\nLista beslut, ansvariga och nästa steg. Ange källor.\n");
        if (!$existing && $skillTemplate && ($_GET['template'] ?? '') === 'skill') $newBody = $skillTemplate;
        $editForm = $this->templates->render('edit', [
            'skillTemplate' => $skillTemplate,
            'okrTemplate' => $okrTemplate,
            'defaultDraft' => !$existing && $submittedRaw === null && $newBody !== $okrTemplate && $newBody !== $skillTemplate,
            'metadataSettings' => Metadata::settings($this->root),
            'error' => $error,
            'pageId'    => $id,
            'body'      => $submittedRaw ?? $existing['raw'] ?? $newBody,
            'assetUrl'  => fn ($p) => $this->templates->assetUrl($p),
            'isNew'     => $existing === null,
            'allPages'  => array_map(function (string $rawId): array {
                $pageId = new PageId($rawId);
                return ['id' => $rawId, 'title' => $this->pages->load($pageId)['title'] ?? $pageId->title()];
            }, array_values(array_filter($this->pages->listAll(),
                fn (string $rawId) => $this->canReadPage(new PageId($rawId))))),
            // Platta ut [namespace => [id, ...]] till en enda lista — matar
            // {{-autokompletteringen och klistra-in-bild-uppladdningen i
            // editorn (se edit.php).
            'allMedia'  => array_merge(...array_values($this->media->listAllNamespaces())),
        ]);

        return $this->templates->render('layout', $this->baseData($id, [
            'view'     => 'edit',
            'page'     => ['title' => ($existing === null ? 'Skapa: ' : 'Redigera: ') . $id->title()],
            'pageId'   => $id,
            'bodyHtml' => $editForm,
        ]));
    }

    private function handleForm(string $rawId): string
    {
        if ($this->auth->currentUser() === null) {
            return $this->requireLogin((new PageId($rawId))->url());
        }
        $source = new PageId($rawId);
        if (!$this->canReadNamespace($source->namespace()) || !$this->pages->exists($source)) {
            http_response_code(404);
            return '';
        }
        if (!Helpers::verifyCsrf(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
            http_response_code(403);
            return 'Ogiltig förfrågan (CSRF-token).';
        }
        $ctx = $this->plugins->trigger('form_submit', [
            'source_id' => $source->id(), 'post' => $_POST,
            'page' => $this->pages->load($source), 'pages' => $this->pages,
            'can_read' => fn (PageId $id) => $this->canReadPage($id),
        ]);
        if (!isset($ctx['form_result'])) {
            http_response_code(400);
            return 'Okänt formulär.';
        }
        $result = $ctx['form_result'];
        try {
            if (isset($result['error'])) throw new RuntimeException($result['error']);
            $target = new PageId($result['target']);
            if (!$this->canEditNamespace($target->namespace())) {
                return $this->accessDenied($target->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
            }
            $result['raw'] = $this->stampRaw($target, $result['raw']);
            if (!empty($result['create'])) {
                $this->pages->createRaw($target, $result['raw']);
            } else {
                $existing = $this->pages->load($target);
                if (!$existing) throw new RuntimeException('Målsidan finns inte.');
                $this->history->snapshot($target, $existing['raw']);
                $this->pages->saveRaw($target, $result['raw']);
            }
            $this->cache->clear();
            $saved = $this->pages->load($target);
            $this->plugins->trigger('after_save', ['id' => $target->id(), 'title' => $saved['title'], 'body' => $saved['body']]);
            header('Location: ' . $target->url(), true, 303);
            return '';
        } catch (Throwable $e) {
            http_response_code(422);
            return $this->templates->render('layout', $this->baseData($source, [
                'view' => 'error', 'page' => ['title' => 'Formulärfel'], 'pageId' => $source,
                'bodyHtml' => '<p>' . Helpers::e($e->getMessage()) . '</p><p><a href="' . Helpers::e($source->url()) . '">Tillbaka</a></p>',
            ]));
        }
    }

    private function stampRaw(PageId $id, string $raw): string
    {
        $filename = basename($id->toFilePath($this->root . '/content'));
        if (str_starts_with($filename, '_') || in_array($filename, ['index.md', 'log.md'], true)
            || !Metadata::settings($this->root)['auto_timestamp']) return $raw;
        [$meta, $body] = FrontMatter::parse($raw, true);
        return FrontMatter::build(Metadata::stamp($meta, $body, $this->pages->load($id), $this->auth->currentUser()), $body);
    }

    private function handleTableSave(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canEditNamespace($id->namespace()) || !$this->canReadPage($id)) return $this->jsonResponse(['error' => 'Du saknar redigeringsbehörighet.'], 403);
        if (!Helpers::verifyCsrf(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) return $this->jsonResponse(['error' => 'Ladda om sidan och försök igen.'], 403);
        $page = $this->pages->load($id);
        if (!$page) return $this->jsonResponse(['error' => 'Sidan finns inte.'], 404);
        if (!is_string($_POST['revision'] ?? null) || !hash_equals(hash('sha256', $page['raw']), $_POST['revision'])) return $this->jsonResponse(['error' => 'Sidan har ändrats. Ladda om den innan du sparar.'], 409);
        try {
            $view = is_string($_POST['settings'] ?? null) ? json_decode($_POST['settings'], true, 16, JSON_THROW_ON_ERROR) : null;
            $raw = isset($_POST['data'])
                ? TableViewDocument::replaceData($page['raw'], $_POST['original'] ?? null, is_string($_POST['data']) ? json_decode($_POST['data'], true, 32, JSON_THROW_ON_ERROR) : null, $view)
                : TableViewDocument::replace($page['raw'], $_POST['original'] ?? null, $view);
        } catch (InvalidArgumentException|JsonException $e) { return $this->jsonResponse(['error' => $e->getMessage()], 422); }
        $_POST['body'] = $raw;
        $result = $this->handleSave($rawId);
        if ($result !== '') return $this->jsonResponse(['error' => 'Kunde inte spara. Använd artikelredigeraren.'], 422);
        header_remove('Location');
        return $this->jsonResponse(['ok' => true, 'revision' => hash('sha256', $this->pages->load($id)['raw'])]);
    }

    private function handleSkillSave(): string
    {
        if (!Helpers::verifyCsrf(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
            return $this->jsonResponse(['error'=>'Sessionen har gått ut. Ladda om sidan.'], 403);
        }
        $field = static fn($key) => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
        $action = $field('operation');
        $create = $action === 'create';
        $name = $field('name');
        if ($create && ($name === '' || mb_strlen($name)>120 || preg_match('/[\r\n<>]/', $name) || !PageLoader::headingTitle('# '.$name))) {
            return $this->jsonResponse(['error'=>'Ange ett namn på en rad, högst 120 tecken.'], 422);
        }
        $target = $field('id');
        if ($create && $target === '') $target = 'ai:' . str_replace([':', '/', '\\'], ' ', $name);
        $id = new PageId($target);
        $path = $id->toFilePath($this->root . '/content');
        if (!in_array($action, ['create','enable','disable'], true) || !$target || (!$create && $id->id() !== $target)
            || strlen($id->id()) > 240 || str_starts_with(basename($path), '_') || is_link($path) || is_link(dirname($path))
            || in_array(explode(':',$id->id())[0], ['admin','api','chat','images','mcp','core','config','bin','content','data','plugins','skills','templates'],true)) {
            return $this->jsonResponse(['error'=>'Ogiltigt eller reserverat sid-ID. Prova ai:veckorapport.'], 422);
        }
        if (!$this->canEditNamespace($id->namespace()) || !$this->canReadPage($id)) {
            return $this->jsonResponse(['error'=>'Du saknar behörighet för den här sidan.'],403);
        }
        $lock = fopen($this->root . '/data/skill-save.lock','c');
        if (!$lock || !flock($lock, LOCK_EX)) return $this->jsonResponse(['error'=>'Kunde inte låsa sidan.'],503);
        try {
            if ($create) {
                if (file_exists($path)) return $this->jsonResponse(['error'=>'Sidan finns redan. Välj ett annat namn eller sid-ID.'],409);
                $meta = ['skill'=>['enabled'=>true,'description'=>$field('description')]];
                $body = '# '.$name."\n\n".($field('instructions') ?: 'Sammanfatta underlaget och ange källor.')."\n";
            } else {
                $page = $this->pages->load($id);
                if (!$page || !hash_equals(hash('sha256',$page['raw']),$field('revision'))) {
                    return $this->jsonResponse(['error'=>'Sidan har ändrats. Ladda om översikten.'],409);
                }
                [$meta,$body] = FrontMatter::parse($page['raw'],true);
                if (($config = WikiSkill::config($meta)) === null) {
                    return $this->jsonResponse(['error'=>'Artikeln är ingen skill.'],422);
                }
                $meta['skill'] = $config;
                $meta['skill']['enabled'] = $action === 'enable';
            }
            $_POST['body'] = FrontMatter::build($meta,$body);
            if ($this->handleSave($id->id()) !== '') return $this->jsonResponse(['error'=>'Kunde inte spara artikeln. Kontrollera innehållet.'],422);
            header_remove('Location');
            return $this->jsonResponse(['id'=>$id->id(),'edit'=>$id->editUrl()]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonResponse(['error'=>$e->getMessage()],422);
        } finally {
            fclose($lock);
        }
    }

    private function handleOkrSave(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canEditNamespace($id->namespace()) || !$this->canReadPage($id)) {
            return $this->jsonResponse(['error' => 'Du saknar redigeringsbehörighet.'], 403);
        }
        if (!Helpers::verifyCsrf(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
            return $this->jsonResponse(['error' => 'Sessionen har gått ut. Ladda om sidan.'], 403);
        }
        $action = $_POST['operation'] ?? 'update';
        if (!in_array($action, ['update', 'close', 'reopen', 'remove'], true)) return $this->jsonResponse(['error' => 'Ogiltig åtgärd.'], 422);
        $number = filter_var($_POST['row'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($action === 'update' && $number === false) return $this->jsonResponse(['error' => 'Ogiltig resultatrad.'], 422);

        // Serialize the revision check and save across simultaneous OKR edits.
        $lock = fopen($this->root . '/data/okr-save.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) return $this->jsonResponse(['error' => 'Kunde inte låsa sidan.'], 503);
        try {
            $page = $this->pages->load($id);
            if (!$page) return $this->jsonResponse(['error' => 'Sidan finns inte.'], 404);
            if (!is_string($_POST['revision'] ?? null) || !hash_equals(hash('sha256', $page['raw']), $_POST['revision'])) {
                return $this->jsonResponse(['error' => 'Sidan har ändrats. Ladda om sidan innan du försöker igen.'], 409);
            }
            $authenticated = $this->auth->currentUser() !== null;
            $_POST['body'] = $action === 'update' ? Okr::update($page, $authenticated, $number, $_POST)
                : Okr::changeState($page, $action);
            if (trim($_POST['body']) === '') return $this->jsonResponse(['error' => 'Artikeln saknar innehåll.'], 422);
            if ($this->handleSave($rawId) !== '') return $this->jsonResponse(['error' => 'Kunde inte spara. Kontrollera sidan i editorn.'], 422);
            header_remove('Location');
            if ($action !== 'update') return $this->jsonResponse(['ok' => true]);
            $saved = $this->pages->load($id);
            $controls = [];
            $objective = Okr::objective($saved['meta'], ltrim($saved['body']), $authenticated, false, $controls);
            return $this->jsonResponse(['ok' => true, 'revision' => hash('sha256', $saved['raw']),
                'meter' => isset($controls[$number]['progress']) ? OkrView::meter($controls[$number]) : null,
                'summary' => OkrView::summary($objective)]);
        } catch (InvalidArgumentException $e) {
            return $this->jsonResponse(['error' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return $this->jsonResponse(['error' => 'Sparningen misslyckades. Kontrollera filrättigheterna.'], 500);
        } finally {
            fclose($lock);
        }
    }

    private function handleMermaidSave(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canEditNamespace($id->namespace()) || !$this->canReadPage($id)) return $this->jsonResponse(['error' => 'Du saknar redigeringsbehörighet.'], 403);
        if (!Helpers::verifyCsrf(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) return $this->jsonResponse(['error' => 'Sessionen har gått ut. Ladda om sidan.'], 403);
        $page = $this->pages->load($id);
        if (!$page) return $this->jsonResponse(['error' => 'Sidan finns inte.'], 404);
        if (!is_string($_POST['revision'] ?? null) || !hash_equals(hash('sha256', $page['raw']), $_POST['revision'])) return $this->jsonResponse(['error' => 'Sidan har ändrats. Kopiera din kod och ladda om sidan innan du försöker igen.'], 409);
        try {
            $raw = MermaidDocument::replace($page['raw'], $_POST['original'] ?? null, $_POST['source'] ?? null);
        } catch (InvalidArgumentException $e) { return $this->jsonResponse(['error' => $e->getMessage()], 422); }
        $_POST['body'] = $raw;
        $result = $this->handleSave($rawId);
        if ($result !== '') return $this->jsonResponse(['error' => 'Sidan kunde inte sparas. Öppna artikelredigeraren och försök där.'], 422);
        header_remove('Location');
        return $this->jsonResponse(['ok' => true, 'revision' => hash('sha256', $this->pages->load($id)['raw'])]);
    }

    private function handleSave(string $rawId): string
    {
        $namespace = (new PageId($rawId))->namespace();
        if (!$this->canEditNamespace($namespace)) {
            return $this->accessDenied($namespace, $_SERVER['REQUEST_URI'] ?? '/');
        }

        if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            $id = new PageId($rawId);
            return $this->templates->render('layout', $this->baseData($id, [
                'view'     => 'error',
                'page'     => ['title' => 'Åtkomst nekad'],
                'pageId'   => $id,
                'bodyHtml' => '<p>Ogiltig förfrågan — CSRF-token saknas eller stämmer inte.</p>',
            ]));
        }

        $id         = new PageId($rawId);
        $rawContent = $_POST['body'] ?? '';

        // Sparar man en helt tom fil (inget innehåll alls kvar, varken
        // frontmatter eller brödtext) tas sidan bort istället för att
        // spara en tom .md-fil — samma resultat som att radera sidan.
        if (trim($rawContent) === '') {
            if ($this->pages->exists($id)) {
                $existing = $this->pages->load($id);
                if ($existing) {
                    $this->history->snapshot($id, $existing['raw'], true);
                }
                $this->pages->delete($id);
                $this->cache->clear();
            }
            header('Location: /');
            return '';
        }

        // Storleksgräns: förhindra extremt stora sparningar
        if (strlen($rawContent) > 524288) { // 512 KB
            return $this->templates->render('layout', $this->baseData($id, [
                'view'     => 'error',
                'page'     => ['title' => 'Fel'],
                'pageId'   => $id,
                'bodyHtml' => '<p>Innehållet är för stort (max 512 KB).</p>',
            ]));
        }

        // Editorn skickar hela råfilen — separera frontmatter från brödtext
        try {
            [$postedMeta, $postedBody] = FrontMatter::parse($rawContent, true);
            $postedMeta = Okr::metadata($postedMeta, $postedBody);
        }
        catch (InvalidArgumentException $e) {
            http_response_code(422);
            return $this->handleEdit($rawId, $rawContent, $e->getMessage());
        }

        // Filer vars filnamn börjar med "_" (_sidebar.md, _topbar.md) är
        // styrfiler, inte vanliga innehållssidor (se PageLoader::listAll()
        // som utesluter dem av samma anledning) — de har ingen egen titel
        // och tolkas dessutom rått (utan FrontMatter::parse) på sina
        // användningsställen (Helpers::loadTopbarMenu(), sidebarHtml i
        // Wiki::baseData()), så en auto-injicerad "title:"-frontmatter
        // skulle bara bli synligt skräp (t.ex. en <hr> + rubrik högst upp
        // i sidopanelen) istället för att faktiskt användas någonstans.
        $isSystemFile = str_starts_with(basename($id->toFilePath($this->root . '/content')), '_');

        // Titel: frontmatter-fält → första #-rubrik → sid-ID
        $title = $postedMeta['title']
            ?? $this->extractTitleFromBody($postedBody)
            ?? $id->title();

        $existing = $this->pages->load($id);
        if ($existing) {
            $this->history->snapshot($id, $existing['raw']);
        }

        $ctx        = $this->plugins->trigger('before_save', [
            'id'    => $id->id(),
            'title' => $title,
            'body'  => $postedBody,
            'meta'  => $postedMeta,
        ]);
        $title      = $ctx['title'] ?? $title;
        $postedBody = $ctx['body']  ?? $postedBody;

        // Styrfiler sparas exakt som skrivet — ingen auto-injicerad titel
        // (se kommentaren vid $isSystemFile ovan). Skrev man ändå en egen
        // "title:"-rad för hand behålls den, den skrivs bara inte över.
        $meta = $isSystemFile ? $postedMeta : array_merge($postedMeta, ['title' => $title]);
        if (!$isSystemFile && !array_key_exists('tags', $meta)) {
            $meta['tags'] = [];
        }
        if (!$isSystemFile && !in_array(basename($id->toFilePath($this->root . '/content')), ['index.md', 'log.md'], true)
            && Metadata::settings($this->root)['auto_timestamp']) {
            $meta = Metadata::stamp($meta, $postedBody, $existing, $this->auth->currentUser());
        }
        $this->pages->save($id, $meta, $postedBody);

        // Rensa hela HTML-cachen: andra sidor kan länka till den här sidan
        // (röd länk → befintlig länk) eller vice versa. Cachen är annars
        // per sida och nyckeln baseras bara på den egna filens mtime, så
        // en sparning här skulle annars inte uppdatera röda länkar på
        // sidor som redan var cachade innan den här sidan skapades.
        $this->cache->clear();

        $this->plugins->trigger('after_save', [
            'id'    => $id->id(),
            'title' => $title,
            'body'  => $postedBody,
        ]);

        header('Location: ' . $id->url());
        return '';
    }

    private function handleMove(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canEditNamespace($id->namespace())) return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
        $targetInput = is_string($_POST['target_id'] ?? null) ? trim($_POST['target_id']) : '';
        $target = null; $plan = null; $error = null; $success = null;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
                http_response_code(403);
                $error = 'Ogiltig förfrågan. Ladda om sidan.';
            } else {
                try {
                    if ($targetInput === '') throw new RuntimeException('Ange ett nytt sid-ID.');
                    $target = new PageId($targetInput);
                    if (!$this->canEditNamespace($target->namespace())) {
                        throw new RuntimeException('Du har inte redigeringsrätt i målets namespace.');
                    }
                    $mover = new PageMover($this->pages, $this->history);
                    if (($_POST['confirm_move'] ?? '') === '1') {
                        $fingerprint = is_string($_POST['fingerprint'] ?? null) ? $_POST['fingerprint'] : '';
                        $count = $mover->execute($id, $target, $fingerprint);
                        $this->cache->clear();
                        $success = 'Sidan har flyttats. Länkar uppdaterades på ' . $count . ' andra sidor.';
                    } else {
                        $plan = $mover->prepare($id, $target);
                    }
                } catch (RuntimeException $e) {
                    $this->cache->clear();
                    $error = $e->getMessage();
                }
            }
        }
        return $this->templates->render('layout', $this->baseData($id, [
            'view' => 'move', 'page' => ['title' => 'Byt namn / flytta sida'], 'pageId' => $id,
            'bodyHtml' => $this->templates->render('move', [
                'pageId' => $id, 'targetInput' => $targetInput, 'target' => $target,
                'plan' => $plan, 'error' => $error, 'success' => $success,
            ]),
        ]));
    }

    private function handleHistory(string $rawId): string
    {
        $id = new PageId($rawId);
        if (!$this->canEditNamespace($id->namespace())) return $this->accessDenied($id->namespace(), $_SERVER['REQUEST_URI'] ?? '/');
        $revision = $_POST['revision'] ?? $_GET['revision'] ?? '';
        $revision = is_string($revision) ? $revision : '';
        $raw = $revision !== '' ? $this->history->read($id, $revision) : null;
        if ($raw !== null && !PageAccess::canReadRaw($raw, $this->auth->currentUser() !== null)) {
            return $this->requireLogin($_SERVER['REQUEST_URI'] ?? '/');
        }
        $revisions = array_values(array_filter($this->history->revisions($id),
            fn ($rev) => PageAccess::canReadRaw($this->history->read($id, $rev) ?? '', $this->auth->currentUser() !== null)));
        $error = null;
        $success = null;
        if ($revision !== '' && $raw === null) {
            http_response_code(404);
            $error = 'Versionen finns inte.';
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
                http_response_code(403);
                $error = 'Ogiltig förfrågan. Ladda om sidan och försök igen.';
            } elseif ($raw !== null) {
                try {
                    $current = $this->pages->load($id);
                    if ($current) $this->history->snapshot($id, $current['raw'], true);
                    $this->pages->saveRaw($id, $this->stampRaw($id, $raw));
                    $this->cache->clear();
                    $success = 'Versionen har återställts. Den tidigare sidan finns kvar i historiken.';
                } catch (RuntimeException|InvalidArgumentException $e) {
                    $error = $e->getMessage();
                }
            }
        }
        return $this->templates->render('layout', $this->baseData($id, [
            'view' => 'history', 'page' => ['title' => 'Versionshistorik: ' . $id->title()], 'pageId' => $id,
            'bodyHtml' => $this->templates->render('history', [
                'pageId' => $id, 'revisions' => array_reverse($revisions),
                'selectedRevision' => $revision, 'revisionRaw' => $raw,
                'currentRaw' => $this->pages->load($id)['raw'] ?? null,
                'historyEnabled' => $this->history->isEnabled(), 'error' => $error, 'success' => $success,
            ]),
        ]));
    }

    private function handleDelete(string $rawId): string
    {
        $namespace = (new PageId($rawId))->namespace();
        if (!$this->canEditNamespace($namespace)) {
            return $this->accessDenied($namespace, $_SERVER['REQUEST_URI'] ?? '/');
        }

        if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            $id = new PageId($rawId);
            return $this->templates->render('layout', $this->baseData($id, [
                'view'     => 'error',
                'page'     => ['title' => 'Åtkomst nekad'],
                'pageId'   => $id,
                'bodyHtml' => '<p>Ogiltig förfrågan — CSRF-token saknas eller stämmer inte.</p>',
            ]));
        }

        $id = new PageId($rawId);
        $existing = $this->pages->load($id);
        if ($existing) $this->history->snapshot($id, $existing['raw'], true);
        $this->pages->delete($id);
        $this->cache->clear(); // samma resonemang som i handleSave()
        header('Location: /');
        return '';
    }

    private function handleSearch(string $term): string
    {
        $suggest = ($_GET['format'] ?? '') === 'suggest';
        if ($suggest) $term = mb_substr(trim($term), 0, 200);
        $id          = new PageId('start');
        $isTagSearch = str_starts_with($term, 'tag:');
        $tagName     = $isTagSearch ? trim(substr($term, 4)) : null;

        $results = $isTagSearch
            ? $this->search->queryByTag($tagName ?? '')
            : $this->search->query($term);

        // Sökträffar i namespaces man saknar läsrätt till ska inte
        // avslöja titel/utdrag i resultatlistan.
        $results = array_values(array_filter(
            $results,
            fn (array $r) => $this->canReadPage(new PageId($r['id']))
        ));

        if ($suggest) {
            $score = static function (array $result) use ($term): int {
                $title = mb_strtolower((string) $result['title']);
                $id = mb_strtolower($result['id']);
                $needle = mb_strtolower($term);
                if ($title === $needle || $id === $needle) return 0;
                if (str_starts_with($title, $needle) || str_starts_with($id, $needle)) return 1;
                if (str_contains($title, $needle) || str_contains($id, $needle)) return 2;
                return 3;
            };
            usort($results, static fn (array $a, array $b) => $score($a) <=> $score($b));
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            return json_encode([
                'results' => array_map(static fn (array $r) => [
                    'title' => (string) $r['title'], 'id' => $r['id'], 'url' => $r['url'],
                ], array_slice($results, 0, 8)),
                'total' => count($results),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        // Erbjud "skapa sida" bara vid vanlig textsökning, inte tagg-sökning
        // — och bara om ingen sida med exakt det ID:t redan finns (annars
        // visas länken felaktigt även när söktermen råkar matcha en
        // befintlig sida, t.ex. sökning på "start").
        $createPageId  = null;
        $createPageUrl = null;
        if (!$isTagSearch) {
            $cleanTerm = trim($term, ': ');
            if ($cleanTerm !== '' && preg_match('/^[\pL\pN_\-.:]+$/u', $cleanTerm)) {
                $candidateId = new PageId($cleanTerm);
                if (!$this->pages->exists($candidateId)) {
                    $createPageId  = $candidateId->id();
                    $createPageUrl = $candidateId->editUrl();
                }
            }
        }

        $resultsHtml = $this->templates->render('search', [
            'term'          => $term,
            'tagName'       => $tagName,
            'results'       => $results,
            'createPageId'  => $createPageId,
            'createPageUrl' => $createPageUrl,
        ]);

        return $this->templates->render('layout', $this->baseData($id, [
            'view'     => 'search',
            'page'     => ['title' => 'Sökresultat: ' . $term],
            'pageId'   => $id,
            'bodyHtml' => $resultsHtml,
        ]));
    }

    /**
     * /?do=login — visar formuläret (GET) eller loggar in (POST). $redirect_to
     * (satt av requireLogin() eller av login-länken i header.php/media.php)
     * styr var man hamnar efter lyckad inloggning; saneras mot open redirect.
     */
    private function handleLogin(string $method): string
    {
        $id = new PageId('start');

        $redirectTo = (string) ($_REQUEST['redirect_to'] ?? '/');
        if (!str_starts_with($redirectTo, '/') || str_starts_with($redirectTo, '//') || preg_match('/[\\\\\x00-\x20]/', $redirectTo)) {
            $redirectTo = '/';
        }

        $error = null;
        $externalAuth = ExternalAuth::settings($this->root);
        $provider = (string) ($_REQUEST['provider'] ?? 'local');
        if ($provider !== 'local' && ($method === 'POST' || isset($_GET['callback']))) {
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
            try {
                if (($_SERVER['HTTPS'] ?? '') !== 'on' && (string) ($_SERVER['SERVER_PORT'] ?? '') !== '443') throw new RuntimeException('Extern inloggning kräver HTTPS till wikin.');
                if (!in_array($provider, ['oidc', 'ad'], true) || empty($externalAuth[$provider]['enabled'])) throw new RuntimeException('Inloggningsmetoden är inte aktiverad.');
                ExternalAuth::validate($externalAuth, $this->auth);
                if ($method === 'POST' && !Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) throw new RuntimeException('Ogiltig förfrågan. Ladda om inloggningssidan.');
                if ($provider === 'oidc') {
                    $oidc = new OidcAuth($externalAuth['oidc']);
                    if ($method === 'POST' && !isset($_GET['callback'])) {
                        header('Location: ' . $oidc->begin($redirectTo));
                        return '';
                    }
                    $identity = $oidc->finish($_GET);
                    $local = ExternalAuth::mappedUser($externalAuth['oidc'], $identity['sub'], $this->auth);
                    $redirectTo = $identity['redirect'];
                } else {
                    if ($method !== 'POST') throw new RuntimeException('AD-inloggning kräver ett formuläranrop.');
                    $local = ExternalAuth::adLogin($externalAuth['ad'], (string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''), $this->auth);
                }
                $this->auth->establishSession($local);
                header('Location: ' . $redirectTo, true, 303);
                return '';
            } catch (Throwable $e) {
                $error = $e instanceof RuntimeException ? $e->getMessage() : 'Extern inloggning kunde inte verifieras. Kontrollera inställningarna.';
            }
        } elseif ($method === 'POST') {
            if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
                $error = $this->strings['login_error_csrf'];
            } elseif ($this->auth->login((string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''))) {
                header('Location: ' . $redirectTo);
                return '';
            } else {
                $error = $this->strings['login_error_credentials'];
            }
        }

        $loginHtml = $this->templates->render('login', [
            'externalAuth' => $externalAuth,
            'redirectTo' => $redirectTo,
            'error'      => $error,
            'strings'    => $this->strings,
        ]);

        return $this->templates->render('layout', $this->baseData($id, [
            'view'     => 'login',
            'page'     => ['title' => $this->strings['login_title']],
            'pageId'   => $id,
            'bodyHtml' => $loginHtml,
        ]));
    }

    /** POST /?do=logout — CSRF-skyddad (skickas via en liten formulärknapp i header.php). */
    private function handleLogout(): string
    {
        if (Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
            $this->auth->logout();
        }
        header('Location: /');
        return '';
    }

    /**
     * $_POST['ajax'] === '1' (satt av editorns klistra-in-bild-funktion,
     * se edit.php) gör att svaret blir JSON istället för en redirect —
     * annars identiskt med det vanliga formuläret på /images.
     */
    private function handleMediaUpload(string $namespace): string
    {
        $isAjax = ($_POST['ajax'] ?? '') === '1'
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

        if (!$this->canManageMedia($namespace)) {
            if ($isAjax) {
                return $this->jsonResponse(['ok' => false, 'error' => 'Inte inloggad eller saknar behörighet till namespacet.'], 401);
            }
            return $this->handleMediaList($namespace, 'Fel: Inte inloggad eller saknar behörighet till namespacet.');
        }

        if ($isAjax && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            return $this->jsonResponse(['ok' => false, 'error' => 'Servern kunde inte ta emot uppladdningen. Kontrollera filstorleken och PHP-gränsen post_max_size.'], 413);
        }

        if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
            if ($isAjax) {
                return $this->jsonResponse(['ok' => false, 'error' => 'Ogiltig förfrågan (CSRF-token).'], 403);
            }
            return $this->handleMediaList($namespace, 'Fel: Ogiltig förfrågan (CSRF-token).');
        }

        try {
            $mediaId = $this->media->upload($_FILES['upload'] ?? [], $namespace);
            $message = 'Uppladdad: ' . $mediaId->id();
        } catch (\Throwable $e) {
            $message = 'Fel: ' . $e->getMessage();
        }

        if ($isAjax) {
            return isset($mediaId)
                ? $this->jsonResponse(['ok' => true, 'id' => $mediaId->id(), 'url' => $mediaId->url()])
                : $this->jsonResponse(['ok' => false, 'error' => $message], 422);
        }

        // Visa resultatet direkt tillsammans med det uppdaterade galleriet.
        return $this->handleMediaList($namespace, $message);
    }

    private function handleSvg(): string
    {
        try {
            $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
            $id = SvgDocument::id((string) (($post ? $_POST['id'] ?? '' : $_GET['id'] ?? '')));
            if (!$this->canReadNamespace($id->namespace()) || !$this->canEditNamespace($id->namespace())) return $this->jsonResponse(['error' => 'Du saknar behörighet att redigera SVG i detta namespace.'], 403);
            $mediaDir = $this->root . '/' . ($this->config['media_dir'] ?? 'images');
            if (!$post) return $this->jsonResponse(SvgDocument::read($mediaDir, $id));
            if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) return $this->jsonResponse(['error' => 'Sessionen har gått ut. Ladda om sidan.'], 403);
            $allowed = Helpers::loadConfig($this->root . '/config/media.php')['allowed_extensions'] ?? [];
            if ($allowed && !in_array('svg', $allowed, true)) return $this->jsonResponse(['error' => 'SVG är inte tillåtet i mediainställningarna.'], 403);
            return $this->jsonResponse(SvgDocument::save($mediaDir, $this->root . '/data/svg-locks', $id,
                (string) ($_POST['source'] ?? ''), (string) ($_POST['revision'] ?? '')));
        } catch (RuntimeException|InvalidArgumentException $e) {
            return $this->jsonResponse(['error' => $e->getMessage()], 422);
        }
    }

    private function canManageMedia(string $namespace): bool
    {
        return (!$this->media->requiresLogin() || $this->auth->currentUser() !== null)
            && $this->canEditNamespace($namespace);
    }

    private function handleMediaDelete(string $namespace): string
    {
        if (!$this->canManageMedia($namespace)) {
            http_response_code(403);
            return $this->handleMediaList($namespace, 'Fel: Du måste vara inloggad, med rätt behörighet, för att ta bort bilder.');
        }
        if (!Helpers::verifyCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            return $this->handleMediaList($namespace, 'Fel: Ogiltig förfrågan. Ladda om sidan och försök igen.');
        }
        try {
            $id = new MediaId(is_string($_POST['media_id'] ?? null) ? $_POST['media_id'] : '');
            if ($namespace !== '' && $id->namespace() !== $namespace) {
                throw new InvalidArgumentException('Bilden tillhör inte detta namespace.');
            }
            $message = $this->media->delete($id)
                ? 'Borttagen: ' . $id->filename()
                : 'Fel: Bilden kunde inte tas bort. Den kanske redan är borttagen eller saknar skrivrättigheter.';
        } catch (InvalidArgumentException $e) {
            $message = 'Fel: ' . $e->getMessage();
        }
        return $this->handleMediaList($namespace, $message);
    }

    /** @param array<string,mixed> $data */
    private function jsonResponse(array $data, int $status = 200): string
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    /**
     * /images (utan namespace i URL:en) visar en global översikt över ALLA
     * namespaces med media man har läsrätt till på en gång; /images/<namespace>
     * visar (och laddar upp till) bara det namespacet. Uppladdning/borttagning
     * kräver redigeringsrätt (canEditNamespace()) när auth_enabled = true;
     * bläddring kräver läsrätt (canReadNamespace()) — se config/namespaces.php:s
     * 'acl'-kommentar. Standard (public) är öppet för alla, som innan ACL fanns.
     */
    private function handleMediaList(string $namespace, ?string $uploadMessage = null): string
    {
        // /images/<namespace>/<fil> (eller /images/<fil> i roten) pekar
        // egentligen på en SPECIFIK, redan uppladdad fil — inte en
        // namespace-listning. Router.php kan inte skilja de två åt (den
        // gör bara om "/" till ":" och skickar hit resten), så det är
        // egentligen webbserverns jobb att fånga riktiga filer under
        // images/ innan de ens når PHP (.htaccess gör det för Apache).
        // Men PHPs inbyggda utvecklingsserver (`php -S ... index.php`,
        // se README) — eller en webbserver där .htaccess/mod_rewrite av
        // någon anledning inte läses — skickar ALLTID hit sådana
        // förfrågningar, och skulle utan detta alltid visa en (troligen
        // tom) namespace-lista istället för att returnera bildens rådata,
        // vilket gör att uppladdade bilder aldrig syns. Skyddsnät: om
        // "namespace" faktiskt matchar en existerande fil, strömma den
        // filen direkt istället för att rendera galleriet.
        try {
            $maybeFile = new MediaId($namespace);
            if ($this->media->exists($maybeFile)) {
                if (!$this->canReadNamespace($maybeFile->namespace())) {
                    http_response_code(403);
                    return '';
                }
                $this->serveMediaFile($maybeFile);
                return '';
            }
        } catch (\Throwable) {
            // Tomt/ogiltigt medie-ID (t.ex. /images-roten) — fortsätt som listning.
        }

        // Ett enskilt namespace man saknar läsrätt till (acl: login/private)
        // ska inte gå att bläddra i — men /images (roten, $namespace === '')
        // ska fortfarande visa översikten, bara utan de otillåtna gruppernas
        // namespaces (filtreras bort nedan).
        if ($namespace !== '' && !$this->canReadNamespace($namespace)) {
            return $this->accessDenied($namespace, $_SERVER['REQUEST_URI'] ?? '/images');
        }

        // Berikar varje ID med MediaId, om det är en bild (miniatyr kontra
        // filikon i /images) och filstorlek — så temat slipper bygga om det.
        $enrich = function (string $fileId): array {
            $mediaId = new MediaId($fileId);
            return [
                'id'      => $fileId,
                'mediaId' => $mediaId,
                'isImage' => $mediaId->isImage(),
                'size'    => $this->media->filesize($mediaId),
                'references' => $this->references->imageReferences($mediaId),
                'siteUses' => array_values(array_filter(array_map(function ($key, $label) use ($mediaId) {
                    $path = parse_url($this->config[$key] ?? '', PHP_URL_PATH);
                    return is_string($path) && rawurldecode($path) === rawurldecode($mediaId->url()) ? $label : null;
                }, ['header_logo', 'header_logo_dark', 'footer_logo', 'favicon'], ['Header (ljust)', 'Header (mörkt)', 'Footer', 'Favicon']))),
            ];
        };

        if ($namespace === '') {
            $allFiles = $this->media->listAllNamespaces();
            // Filtrera bort namespaces man saknar läsrätt till ur den
            // samlade översikten — samma resonemang som pageTree i baseData().
            $readableFiles = array_intersect_key($allFiles, array_flip(array_filter(array_keys($allFiles), fn ($ns) => $this->canReadNamespace($ns))));
            $groupedFiles = array_map(fn (array $ids) => array_map($enrich, $ids), $readableFiles);
            $title = 'Mediahanterare — alla namespaces';
        } else {
            $groupedFiles = [$namespace => array_map($enrich, $this->media->listNamespace($namespace))];
            $title = 'Mediahanterare: ' . $namespace;
        }

        $id = new PageId('start');

        // Redigeringsrätt per NAMESPACE i den listade gruppen — inte bara
        // rotens (kan skilja sig åt i den samlade översikten, där olika
        // namespaces kan höra till olika grupper/acl-lägen). Borttagnings-
        // knappen per rad använder den här kartan; uppladdningsformuläret
        // (alltid till $namespace, roten i den globala vyn) använder $canUpload.
        $canEditByNamespace = array_combine(array_keys($groupedFiles), array_map(fn ($ns) => $this->canManageMedia($ns), array_keys($groupedFiles)));

        $listHtml = $this->templates->render('media', [
            'assetUrl'      => fn ($p) => $this->templates->assetUrl($p),
            'namespace'     => $namespace,
            'groupedFiles'  => $groupedFiles,
            'canUpload'     => $this->canManageMedia($namespace),
            'formats'       => $this->media->allowedExtensions(),
            'canEditByNamespace' => $canEditByNamespace,
            'strings'       => $this->strings,
            'uploadMessage' => $uploadMessage,
        ]);

        return $this->templates->render('layout', $this->baseData($id, [
            'view'     => 'media',
            'page'     => ['title' => $title],
            'pageId'   => $id,
            'bodyHtml' => $listHtml,
        ]));
    }

    /**
     * Strömmar en mediefils rådata direkt (rätt Content-Type, ingen
     * mall/layout runt) — se anropet/kommentaren i handleMediaList().
     */
    private function serveMediaFile(MediaId $id): void
    {
        $path = $this->media->absolutePath($id);
        $mime = (is_file($path) ? @mime_content_type($path) : false) ?: 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=86400');
        readfile($path);
    }
}
