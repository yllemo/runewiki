/**
 * templates/default/assets/js/theme.js
 * Ljust/mörkt läge (localStorage) + dropdown-menyer i huvudmenyn,
 * i stil med goteborg-dw-template.
 */

var gbgLinkSettings = document.currentScript ? document.currentScript.dataset : {};

function gbgApplyThemeIcon(theme) {
  var moon = document.querySelector('.gbg-icon-moon');
  var sun  = document.querySelector('.gbg-icon-sun');
  if (moon && sun) {
    moon.hidden = theme === 'dark';
    sun.hidden  = theme !== 'dark';
  }

  // Header-logotypen byter bakgrund med ljust/mörkt läge (vit / nästan
  // svart) — visa den logga (ljust/mörkt-variant) som faktiskt syns mot
  // den bakgrunden. Sidfoten är alltid mörk och har bara en egen logga,
  // ingen växling där. Se config.php:s 'header_logo'/'header_logo_dark'.
  var logoLight = document.querySelector('.gbg-logo-light');
  var logoDark  = document.querySelector('.gbg-logo-dark');
  if (logoLight && logoDark) {
    logoLight.hidden = theme === 'dark';
    logoDark.hidden  = theme !== 'dark';
  }
}

function gbgSetTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  try { localStorage.setItem('theme', theme); } catch (e) {}
  gbgApplyThemeIcon(theme);
  // Låter andra skript (t.ex. assets/js/mermaid.js på wikisidor, eller
  // chat/index.php:s egen mermaid-rendering) rita om redan renderade
  // Mermaid-diagram i det nya läget utan att sidan behöver laddas om.
  window.dispatchEvent(new CustomEvent('gbg-theme-change', { detail: { theme: theme } }));
}

function gbgToggleTheme() {
  var current = document.documentElement.getAttribute('data-theme');
  gbgSetTheme(current === 'dark' ? 'light' : 'dark');
}

document.addEventListener('DOMContentLoaded', function () {
  function configureLink(link) {
    if (!(link instanceof HTMLAnchorElement) || link.closest('.wiki-export-tools')) return;
    var url;
    try { url = new URL(link.getAttribute('href'), location.href); } catch (_) { return; }
    if (url.protocol !== 'http:' && url.protocol !== 'https:') return;
    var external = url.origin !== location.origin;
    if (link.dataset.newTab === 'true') {
      link.target = '_blank';
      link.relList.add('noopener', 'noreferrer');
      return;
    }
    link.classList.toggle('gbg-link-external', external);
    link.classList.toggle('gbg-link-internal', !external);
    if (external) {
      if (gbgLinkSettings.externalNewTab !== 'false') {
        link.target = '_blank';
        link.relList.add('noopener', 'noreferrer');
      } else {
        link.removeAttribute('target');
      }
    } else if (!link.hasAttribute('download')) {
      link.removeAttribute('target');
    }
  }
  function configureLinks(root) {
    if (root.nodeType !== 1) return;
    if (root.matches('a[href]')) configureLink(root);
    root.querySelectorAll('a[href]').forEach(configureLink);
  }
  ['internal', 'external'].forEach(function (kind) {
    var color = gbgLinkSettings[kind + 'Color'];
    if (/^#[0-9a-f]{6}$/i.test(color || '')) {
      document.documentElement.style.setProperty('--configured-' + kind + '-link', color);
    }
  });
  configureLinks(document.body);
  new MutationObserver(function (records) {
    records.forEach(function (record) {
      if (record.type === 'attributes') configureLink(record.target);
      else record.addedNodes.forEach(configureLinks);
    });
  }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['href'] });

  var saved = 'light';
  try { saved = localStorage.getItem('theme') || 'light'; } catch (e) {}
  gbgSetTheme(saved);

  var toggleBtn = document.getElementById('gbg-theme-toggle');
  if (toggleBtn) {
    toggleBtn.addEventListener('click', gbgToggleTheme);
  }

  // ── Dropdown-menyer (sök / meny i huvudmenyn, "..."-menyn på sidan) ──
  // Triggerknappen kan vara .gbg-tool-btn (header) eller en vanlig
  // .gbg-btn (t.ex. sidverktygsraden) — [aria-haspopup] täcker båda.
  var dropdowns = Array.prototype.slice.call(document.querySelectorAll('.gbg-dropdown'));

  var searchMenu = document.querySelector('.gbg-dropdown-menu--search');
  if (searchMenu) {
    var searchInput = searchMenu.querySelector('input[type="search"]');
    var suggestions = document.getElementById('gbg-search-suggestions');
    var searchStatus = document.getElementById('gbg-search-status');
    var searchTimer, searchController;
    var searchVersion = 0, selectedSuggestion = -1;
    function clearSuggestions() {
      suggestions.replaceChildren();
      suggestions.hidden = true;
      selectedSuggestion = -1;
      searchInput.setAttribute('aria-expanded', 'false');
      searchInput.removeAttribute('aria-activedescendant');
    }
    function cancelSuggestions() {
      clearTimeout(searchTimer);
      if (searchController) searchController.abort();
      searchVersion++;
      clearSuggestions();
    }
    function requestSuggestions() {
      cancelSuggestions();
      var query = searchInput.value.trim();
      var version = searchVersion;
      if (!query) {
        searchStatus.textContent = 'Skriv för att hitta sidor. Välj med ↓ ↑ och Enter.';
        return;
      }
      searchStatus.textContent = 'Söker…';
      searchTimer = setTimeout(async function () {
        searchController = new AbortController();
        try {
          var response = await fetch('/?do=search&format=suggest&q=' + encodeURIComponent(query), {
            signal: searchController.signal, headers: { Accept: 'application/json' }
          });
          if (!response.ok) throw new Error('search');
          var data = await response.json();
          if (version !== searchVersion) return;
          data.results.forEach(function (result, index) {
            var option = document.createElement('a');
            option.className = 'gbg-search-option';
            option.id = 'gbg-search-option-' + index;
            option.href = result.url;
            option.role = 'option';
            option.tabIndex = -1;
            option.setAttribute('aria-selected', 'false');
            var title = document.createElement('strong');
            title.textContent = result.title;
            var path = document.createElement('small');
            path.textContent = result.id;
            option.append(title, path);
            suggestions.appendChild(option);
          });
          suggestions.hidden = !data.results.length;
          searchInput.setAttribute('aria-expanded', String(!!data.results.length));
          searchStatus.textContent = data.total
            ? 'Visar ' + data.results.length + ' av ' + data.total + ' träffar. ↓ ↑ och Enter öppnar sidan. Sök visar alla.'
            : 'Inga sidor hittades. Tryck Enter för vanlig sökning.';
        } catch (error) {
          if (version === searchVersion && error.name !== 'AbortError') {
            searchStatus.textContent = 'Förslagen kunde inte hämtas. Tryck Enter för vanlig sökning.';
          }
        }
      }, 180);
    }
    searchMenu.addEventListener('click', function (event) { event.stopPropagation(); });
    searchInput.addEventListener('input', function (event) {
      if (!event.isComposing) requestSuggestions();
    });
    searchInput.addEventListener('compositionend', requestSuggestions);
    searchInput.addEventListener('focus', requestSuggestions);
    searchInput.addEventListener('keydown', function (event) {
      if (event.isComposing) return;
      var options = suggestions.children;
      if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && options.length) {
        event.preventDefault();
        selectedSuggestion = event.key === 'ArrowDown'
          ? (selectedSuggestion + 1) % options.length
          : (selectedSuggestion < 0 ? options.length - 1 : (selectedSuggestion + options.length - 1) % options.length);
        Array.from(options).forEach(function (option, index) {
          option.setAttribute('aria-selected', String(index === selectedSuggestion));
        });
        searchInput.setAttribute('aria-activedescendant', options[selectedSuggestion].id);
        options[selectedSuggestion].scrollIntoView({ block: 'nearest' });
      } else if (event.key === 'Enter' && selectedSuggestion >= 0) {
        event.preventDefault();
        options[selectedSuggestion].click();
      } else if (event.key === 'Escape') {
        event.preventDefault();
        cancelSuggestions();
        searchMenu.parentElement.querySelector('button[aria-haspopup]').focus();
      }
    });
    searchMenu.addEventListener('focusout', function (event) {
      if (!searchMenu.contains(event.relatedTarget)) cancelSuggestions();
    });
  }

  function closeAll(except) {
    dropdowns.forEach(function (dd) {
      if (dd === except) return;
      if (dd.dataset.dropdown === 'search' && searchMenu) cancelSuggestions();
      dd.classList.remove('is-open');
      var btn = dd.querySelector('[aria-haspopup]');
      if (btn) btn.setAttribute('aria-expanded', 'false');
    });
  }

  dropdowns.forEach(function (dd) {
    var btn = dd.querySelector('[aria-haspopup]');
    var menu = dd.querySelector('.gbg-dropdown-menu');
    if (!btn || !menu) return;

    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      var willOpen = !dd.classList.contains('is-open');
      closeAll(dd);
      closeNav();
      dd.classList.toggle('is-open', willOpen);
      btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (willOpen) {
        var input = menu.querySelector('input[type="search"]');
        if (input) input.focus();
      } else if (dd.dataset.dropdown === 'search' && searchMenu) {
        cancelSuggestions();
      }
    });
  });

  document.addEventListener('click', function () { closeAll(null); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeAll(null); closeNav(); }
  });

  // ── Hamburgermeny för huvudnavigeringen (_topbar.md/config/menu.php) —
  // bara synlig under mobilbrytpunkten (se style.css). ──────────────────
  var navToggle = document.getElementById('gbg-nav-toggle');
  var navLinks  = document.getElementById('gbg-nav-links');

  function closeNav() {
    if (!navToggle || !navLinks) return;
    navLinks.classList.remove('is-open');
    navToggle.setAttribute('aria-expanded', 'false');
  }

  if (navToggle && navLinks) {
    navToggle.addEventListener('click', function (e) {
      e.stopPropagation();
      var willOpen = !navLinks.classList.contains('is-open');
      closeAll(null);
      navLinks.classList.toggle('is-open', willOpen);
      navToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    });
    document.addEventListener('click', function (e) {
      if (!navLinks.contains(e.target) && e.target !== navToggle && !navToggle.contains(e.target)) {
        closeNav();
      }
    });
  }

  // ── Lightbox för bilder — sidinnehållets media-embeds ({{ns:bild.png}},
  // se core/Parser.php) och /images-galleriets miniatyrer (se media.php),
  // båda taggade med .gbg-lightbox-img. Klick öppnar bilden i fullskärm
  // istället för att navigera bort (media-galleriets <a target="_blank">
  // avbryts med preventDefault när målet faktiskt är en sådan bild).
  var lightbox = document.createElement('div');
  lightbox.className = 'gbg-lightbox';
  lightbox.setAttribute('role', 'dialog');
  lightbox.setAttribute('aria-modal', 'true');
  lightbox.hidden = true;
  lightbox.innerHTML =
    '<button type="button" class="gbg-lightbox-close" aria-label="Stäng">' +
    '<svg viewBox="0 0 24 24" aria-hidden="true"><line x1="5" y1="5" x2="19" y2="19"/><line x1="19" y1="5" x2="5" y2="19"/></svg>' +
    '</button>' +
    '<img class="gbg-lightbox-full" alt="">';
  document.body.appendChild(lightbox);
  var lightboxImg = lightbox.querySelector('.gbg-lightbox-full');

  function openLightbox(src, alt) {
    lightboxImg.src = src;
    lightboxImg.alt = alt || '';
    lightbox.hidden = false;
  }
  function closeLightbox() {
    lightbox.hidden = true;
    lightboxImg.src = ''; // sluta ladda/hålla kvar bilden i minnet när den är stängd
  }

  document.addEventListener('click', function (e) {
    var img = e.target.closest && e.target.closest('.gbg-lightbox-img');
    if (img) {
      e.preventDefault(); // avbryter ev. omslutande länk (t.ex. /images-galleriets "öppna i ny flik")
      openLightbox(img.currentSrc || img.src, img.alt);
      return;
    }
    if (e.target === lightbox || e.target.closest('.gbg-lightbox-close')) {
      closeLightbox();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !lightbox.hidden) closeLightbox();
  });
});

// Topbar disclosures: dismiss outside, restore keyboard focus on Escape.
document.addEventListener('click', function (event) {
  document.querySelectorAll('.gbg-nav-group[open]').forEach(function (group) {
    if (!group.contains(event.target)) group.open = false;
  });
});
document.addEventListener('keydown', function (event) {
  if (event.key !== 'Escape') return;
  var group = document.activeElement.closest('.gbg-nav-group[open]');
  if (group) { group.open = false; group.querySelector('summary').focus(); }
  else document.querySelectorAll('.gbg-nav-group[open]').forEach(function (item) { item.open = false; });
});

// Article-only exports: reader/presentation and chat do not carry data-export-page.
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-export-page]').forEach(function (article) {
    article.querySelectorAll('[data-export-table], [data-export-taxonomy]').forEach(function (block) {
      var taxonomy = block.hasAttribute('data-export-taxonomy');
      var url = new URL(article.dataset.exportPage, location.origin);
      url.searchParams.set('do', taxonomy ? 'taxonomy' : 'table');
      url.searchParams.set(taxonomy ? 'block' : 'table', taxonomy ? block.dataset.exportTaxonomy : block.dataset.exportTable);
      var toolbar = document.createElement('div'); toolbar.className = 'wiki-export-tools';
      toolbar.setAttribute('role', 'group'); toolbar.setAttribute('aria-label', taxonomy ? 'Exportera taxonomi' : 'Exportera tabell');
      ['csv', 'json'].forEach(function (format) {
        var link = document.createElement('a'); var target = new URL(url);
        target.searchParams.set('format', taxonomy && format === 'json' ? 'tree' : format);
        link.href = target.href; link.textContent = format.toUpperCase();
        link.download = (taxonomy ? 'taxonomi' : 'tabell') + '.' + format;
        link.title = 'Ladda ner ' + format.toUpperCase(); toolbar.append(link);
      });
      var copy = document.createElement('button'); copy.type = 'button';
      copy.title = 'Kopiera exportlänk (CSV)'; copy.setAttribute('aria-label', copy.title);
      copy.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V4H4v12h4"/></svg>';
      var status = document.createElement('span'); status.setAttribute('role', 'status');
      copy.addEventListener('click', async function () {
        var target = new URL(url); target.searchParams.set('format', 'csv');
        try {
          if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(target.href);
          else {
            var field = document.createElement('textarea'); field.value = target.href;
            field.style.position = 'fixed'; field.style.opacity = '0'; document.body.append(field); field.select();
            try { if (!document.execCommand('copy')) throw Error('Copy unavailable'); }
            finally { field.remove(); copy.focus(); }
          }
          status.textContent = 'Länk kopierad';
        } catch (_) { status.textContent = 'Kunde inte kopiera. Högerklicka på CSV och kopiera länken.'; }
      });
      toolbar.append(copy, status); block.after(toolbar);
    });
  });
});

document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.wiki-taxonomy[data-taxonomy-view]').forEach(function (taxonomy) {
    var select = taxonomy.querySelector('[data-taxonomy-view-select]');
    var graphic = taxonomy.querySelector('.taxonomy-graphic');
    var nodes = JSON.parse(taxonomy.dataset.taxonomyNodes || '[]');
    var byId = new Map(nodes.map(function (n) { return [n.id, Object.assign({}, n, {children:[]})]; }));
    var roots = [];
    byId.forEach(function (n) { var p = byId.get(n.parentId); if (p) p.children.push(n); else roots.push(n); });
    function weigh(n) { n.weight = n.children.length ? n.children.reduce(function (a,c) { return a+weigh(c); },0) : 1; return n.weight; }
    roots.forEach(weigh);
    var total = roots.reduce(function (a,n) { return a+n.weight; },0) || 1;
    var ns = 'http://www.w3.org/2000/svg';
    function svgEl(tag, attrs, text) { var e=document.createElementNS(ns,tag); Object.keys(attrs||{}).forEach(function(k){e.setAttribute(k,attrs[k]);}); if(text!==undefined)e.textContent=text; return e; }
    function title(n) { return n.path.join(' › ') + (n.synonyms.length ? '\nSynonymer: '+n.synonyms.join(', ') : '') + (n.description ? '\n'+n.description : ''); }
    function renderGraphic() {
      var view=select.value;
      if (!['radial','treemap','icicle'].includes(view)) return;
      var width=Math.max(300,graphic.clientWidth), height=taxonomy.closest('dialog') ? Math.max(400,window.innerHeight-180) : 480;
      graphic.replaceChildren();
      var svg=svgEl('svg',{viewBox:'0 0 '+width+' '+height,role:'img','aria-label':select.selectedOptions[0].textContent+' – '+taxonomy.getAttribute('aria-label')});
      graphic.append(svg);
      if(!nodes.length){svg.append(svgEl('text',{x:20,y:30},'Inga begrepp'));return;}
      var maxDepth=Math.max.apply(null,nodes.map(function(n){return n.depth;}))+1;
      function rect(n,x,y,w,h) {
        var group=svgEl('g',{'class':'taxonomy-graphic-node',tabindex:'0','aria-label':title(n)});
        group.append(svgEl('title',{},title(n)));
        group.append(svgEl('rect',{x:x+2,y:y+2,width:Math.max(0,w-4),height:Math.max(0,h-4),rx:4,fill:'hsl('+((n.depth*37+205)%360)+' 45% 28%)'}));
        if(w>65&&h>26)group.append(svgEl('text',{x:x+10,y:y+20,fill:'#fff','font-size':12},n.label.length>w/7?n.label.slice(0,Math.max(3,Math.floor(w/7)-2))+'…':n.label));
        svg.append(group);
      }
      if(view==='radial') {
        var radius=Math.min(width,height)/2-55, cursor=0;
        function place(n,start,span){var angle=(start+span/2)*Math.PI*2-Math.PI/2,r=(n.depth+1)/maxDepth*radius;n.x=width/2+Math.cos(angle)*r;n.y=height/2+Math.sin(angle)*r;var c=start;n.children.forEach(function(child){var s=span*child.weight/n.weight;place(child,c,s);c+=s;});}
        roots.forEach(function(n){var span=n.weight/total;place(n,cursor,span);cursor+=span;});
        byId.forEach(function(n){var p=byId.get(n.parentId);svg.append(svgEl('line',{x1:p?p.x:width/2,y1:p?p.y:height/2,x2:n.x,y2:n.y,stroke:'var(--text-secondary)','stroke-opacity':'.55'}));});
        var center=svgEl('circle',{cx:width/2,cy:height/2,r:7,fill:'var(--text-secondary)'});center.append(svgEl('title',{},taxonomy.getAttribute('aria-label')));svg.append(center);
        byId.forEach(function(n){var g=svgEl('g',{'class':'taxonomy-graphic-node',tabindex:'0','aria-label':title(n)});g.append(svgEl('title',{},title(n)));g.append(svgEl('circle',{cx:n.x,cy:n.y,r:5,fill:'var(--accent)'}));if(nodes.length<=100)g.append(svgEl('text',{x:n.x+8,y:n.y+4,fill:'var(--text-color)','font-size':13},n.label.length>20?n.label.slice(0,18)+'…':n.label));svg.append(g);});
      } else {
        function partition(list,x,y,w,h,depth) {
          var weight=list.reduce(function(a,n){return a+n.weight;},0)||1, cursor=0;
          list.forEach(function(n){var share=n.weight/weight;
            if(view==='icicle'){var nw=w*share;rect(n,x+cursor,y,nw,height/maxDepth);partition(n.children,x+cursor,y+height/maxDepth,nw,h,depth+1);cursor+=nw;}
            else {var vertical=depth%2===0,nw=vertical?w*share:w,nh=vertical?h:h*share,nx=x+(vertical?cursor:0),ny=y+(vertical?0:cursor);rect(n,nx,ny,nw,nh);if(n.children.length&&nw>25&&nh>45)partition(n.children,nx+5,ny+26,nw-10,nh-31,depth+1);cursor+=vertical?nw:nh;}
          });
        }
        partition(roots,0,0,width,height,0);
      }
      var hint=document.createElement('p');hint.className='gbg-hint';hint.textContent='Storlek visar antal lövbegrepp. Håll över ett begrepp för detaljer; använd Tabell för all metadata.';graphic.append(hint);
    }
    function apply(view, initial) {
      taxonomy.dataset.taxonomyView = view;
      var graphical=['radial','treemap','icicle'].includes(view);
      graphic.hidden=!graphical;
      taxonomy.querySelectorAll('.taxonomy-hierarchy details').forEach(function (node) {
        if (view !== 'collapsible') node.open = true;
        else if (initial) node.open = false;
      });
      if(graphical)renderGraphic();
    }
    apply(select.value, true);
    select.addEventListener('change', function () { apply(select.value, false); });
    taxonomy.addEventListener('click', function (event) {
      if (event.target.closest('summary.taxonomy-term') && taxonomy.dataset.taxonomyView !== 'collapsible') event.preventDefault();
    });
    var full=taxonomy.querySelector('[data-taxonomy-fullscreen]');full.hidden=false;
    full.addEventListener('click',function(){
      if(taxonomy.closest('dialog'))return;
      var placeholder=document.createComment('taxonomy position'), dialog=document.createElement('dialog');
      dialog.className='taxonomy-dialog';dialog.setAttribute('aria-label',taxonomy.getAttribute('aria-label'));
      var close=document.createElement('button');close.type='button';close.className='taxonomy-dialog-close';close.textContent='Stäng ×';
      var previousOverflow=document.body.style.overflow;
      taxonomy.before(placeholder);dialog.append(close,taxonomy);document.body.append(dialog);full.hidden=true;
      function restore(){placeholder.replaceWith(taxonomy);full.hidden=false;document.body.style.overflow=previousOverflow;dialog.remove();full.focus();renderGraphic();}
      dialog.addEventListener('close',restore,{once:true});close.addEventListener('click',function(){dialog.close();});
      dialog.addEventListener('click',function(e){if(e.target===dialog)dialog.close();});
      dialog.showModal();document.body.style.overflow='hidden';close.focus();renderGraphic();
    });
    var frame=0;
    function scheduleRender(){cancelAnimationFrame(frame);frame=requestAnimationFrame(renderGraphic);}
    new ResizeObserver(scheduleRender).observe(taxonomy);
    window.addEventListener('resize',scheduleRender);
  });
});
