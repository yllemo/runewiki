<?php
if (empty($isAdmin) || !isset($currentUser,$root,$namespaces)) { http_response_code(404); exit; }
$rules = Helpers::loadConfig($root.'/config/acl.php')['groups'] ?? [];
$skillAcl = new Acl($rules);
$groups = $auth->groupsFor($currentUser);
$reader = new McpContent($root.'/content',$auth,$namespaces,$skillAcl);
$skills = [];
foreach ((new PageLoader($root.'/content'))->listAll() as $key) {
    $article = $reader->read($key,['user'=>$currentUser,'ifAuth'=>true]);
    if (!$article) continue;
    [$meta,$body] = FrontMatter::parse($article['markdown']);
    $settings = WikiSkill::config($meta);
    if ($settings === null) continue;
    $id = new PageId($key);
    $heading = PageLoader::headingTitle($body);
    $skills[] = ['name'=>$heading ?? $article['title'], 'key'=>$key, 'source'=>'Wiki',
        'enabled'=>($settings['enabled'] ?? true) === true, 'heading'=>$heading,
        'description'=>is_string($settings['description'] ?? null) ? $settings['description'] : '',
        'id'=>$id, 'editable'=>!$auth->isEnabled() || !$rules || $skillAcl->can($groups,$id->namespace(),'edit'),
        'revision'=>hash_file('sha256',$id->toFilePath($root.'/content'))];
}
foreach (glob($root.'/skills/*',GLOB_ONLYDIR) ?: [] as $dir) {
    $installed = ServerSkill::read($root,basename($dir));
    if (!$installed) continue;
    $skills[] = ['name'=>(string)($installed['meta']['name'] ?? basename($dir)), 'key'=>basename($dir),
        'description'=>(string)($installed['meta']['description'] ?? ''),'source'=>'Server',
        'editable'=>in_array('admin',$groups,true)] + $installed;
}
usort($skills,fn($a,$b)=>strcasecmp($a['name'],$b['name']));
$activeCount = count(array_filter($skills,fn($item)=>$item['enabled']));
$csrfSkill = Helpers::e(Helpers::csrfToken());
?>
<section id="skillAdmin">
    <h2>Skills</h2>
    <p><?= count($skills) ?> totalt · <?= $activeCount ?> aktiva · <?= count($skills)-$activeCount ?> inaktiva</p>
    <?php require $root.'/templates/default/skill-create.php'; ?>
    <div class="skill-tools">
        <input type="search" aria-label="Sök skills" placeholder="Sök namn, beskrivning eller ID">
        <select aria-label="Filtrera status"><option value="">Alla statusar</option><option value="on">Aktiva</option><option value="off">Inaktiva</option></select>
    </div>
    <?php foreach ($skills as $item):
        $wiki = isset($item['id']);
        $active = $item['enabled'];
        $key = Helpers::e($item['key']);
    ?>
    <article data-state="<?= $active?'on':'off' ?>">
        <div class="skill-info">
            <strong><?= Helpers::e($item['name']) ?></strong>
            <span class="skill-status"><?= $active?'Aktiv':'Inaktiv' ?></span>
            <small><?= $item['source'] ?> · <?= $key ?></small>
            <?= Helpers::e($item['description']) ?>
            <?php if ($wiki && !$item['heading']): ?><p>Lägg till en H1-rubrik för att visa skillen i chatten.</p><?php endif; ?>
        </div>
        <?php if ($wiki): ?>
            <a href="<?= Helpers::e($item['id']->url()) ?>">Visa artikel</a>
            <?php if ($item['editable']): ?><a href="<?= Helpers::e($item['id']->editUrl()) ?>">Redigera</a><?php endif; ?>
        <?php elseif ($item['editable']): ?>
            <a href="/admin/?tab=skills&amp;edit_skill=<?= $key ?>#server-editor">Redigera</a>
        <?php endif; ?>
        <?php if ($item['editable']): ?>
        <form method="post" <?= $wiki?'data-wiki-skill action="/?do=skill-save"':'action="/admin/?tab=skills"' ?>>
            <input type="hidden" name="csrf_token" value="<?= $csrfSkill ?>">
            <input type="hidden" name="revision" value="<?= Helpers::e($item['revision']) ?>">
            <?php if ($wiki): ?>
            <input type="hidden" name="id" value="<?= $key ?>">
            <input type="hidden" name="operation" value="<?= $active?'disable':'enable' ?>">
            <?php else: ?>
            <input type="hidden" name="action" value="server_skill">
            <input type="hidden" name="slug" value="<?= $key ?>">
            <?php endif; ?>
            <button class="gbg-btn gbg-btn-outline"><?= $active?'Inaktivera':'Aktivera' ?></button>
            <div role="status"></div>
        </form>
        <?php endif; ?>
        <?php if (!$wiki && $item['editable'] && ($_GET['edit_skill'] ?? '') === $item['key']): ?>
        <form id="server-editor" method="post">
            <input type="hidden" name="csrf_token" value="<?= $csrfSkill ?>">
            <input type="hidden" name="revision" value="<?= Helpers::e($item['revision']) ?>">
            <input type="hidden" name="action" value="server_skill">
            <input type="hidden" name="slug" value="<?= $key ?>">
            <label>SKILL.md · Ändringar sparas lokalt och lämnar originalfilen intakt.
                <textarea name="raw" rows="18" required><?= Helpers::e($item['raw']) ?></textarea>
            </label>
            <button class="gbg-btn gbg-btn-primary">Spara ändringar</button>
        </form>
        <?php endif; ?>
    </article>
    <?php endforeach; ?>
    <p id="noSkills" <?= $skills?'hidden':'' ?>>Inga matchande skills.</p>
</section>
<script>
(() => {
    const panel = document.getElementById('skillAdmin');
    const query = panel.querySelector('input[type=search]');
    const state = panel.querySelector('select');
    function filter() {
        let count = 0;
        panel.querySelectorAll('article').forEach(row => {
            row.hidden = (state.value && row.dataset.state !== state.value)
                || !row.querySelector('.skill-info').textContent.toLowerCase().includes(query.value.toLowerCase().trim());
            if (!row.hidden) count++;
        });
        document.getElementById('noSkills').hidden = count > 0;
    }
    query.oninput = state.onchange = filter;
})();
</script>
