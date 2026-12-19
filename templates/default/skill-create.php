<details class="skill-create">
  <summary>+ Ny skill</summary>
  <form id="createSkill" data-wiki-skill method="post" action="/?do=skill-save">
    <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
    <input type="hidden" name="operation" value="create">
    <label>Namn<input required name="name" maxlength="120" placeholder="Min veckorapport"></label>
    <label>Beskrivning (valfri)<input name="description" maxlength="240" placeholder="När ska skillen användas?"></label>
    <label>Instruktioner<textarea name="instructions" rows="4">Sammanfatta underlaget och ange källor.</textarea></label>
    <label>Sid-ID (valfritt)<input name="id" maxlength="240" placeholder="ai:min_veckorapport"></label>
    <small>Utan sid-ID skapas artikeln under ai. Skillen blir direkt aktiv för alla som kan läsa artikeln.</small>
    <button class="gbg-btn gbg-btn-primary">Skapa skill</button>
    <div role="status"></div>
  </form>
</details>
<script defer src="<?= Helpers::e($assetUrl('js/skill-forms.js')) ?>"></script>
