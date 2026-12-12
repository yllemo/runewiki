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

// Table presentation settings retain all original article data.
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-export-page] .md-table-scroll[data-table-source]').forEach(function (tableBlock) {
    var original=tableBlock.querySelector('table').cloneNode(true);
    original.querySelectorAll('[id]').forEach(function(el){el.removeAttribute('id');});
    var cellData=JSON.parse(tableBlock.dataset.tableCells||'null');
    var dirtyData=false, undo=[];
    var columns=Array.from(original.querySelectorAll('thead th'));
    var rows=Array.from(original.querySelectorAll('tbody tr'));
    var defaults={order:columns.map(function(_,i){return i;}),hidden:[],sort:null,direction:'asc',group:null};
    var state=Object.assign({},defaults,JSON.parse(tableBlock.dataset.tableView||'{}'));
    state.filters=Object.assign({},state.filters||{});
    if(!cellData)cellData={columns:columns.map(function(c){return c.textContent;}),rows:rows.map(function(r){return Array.from(r.cells).map(function(c){return c.textContent;});})};
    function snapshot(){undo.push({data:JSON.parse(JSON.stringify(cellData)),html:original.outerHTML,state:JSON.parse(JSON.stringify(state)),dirty:dirtyData});if(undo.length>30)undo.shift();}
    function rebuild(){original=document.createElement('table');var h=original.createTHead().insertRow();cellData.columns.forEach(function(value){var c=document.createElement('th');c.scope='col';c.textContent=value;h.append(c);});var b=original.createTBody();cellData.rows.forEach(function(values){var r=b.insertRow();values.forEach(function(value){r.insertCell().textContent=value;});});columns=Array.from(original.querySelectorAll('thead th'));rows=Array.from(original.querySelectorAll('tbody tr'));}
    var collator=new Intl.Collator('sv',{numeric:true,sensitivity:'base'});
    function text(row,i){return row.cells[i]?row.cells[i].textContent.trim():'';}
    function visible(){return state.order.filter(function(i){return !state.hidden.includes(i);});}
    function sorted(){return rows.filter(function(row){return Object.keys(state.filters).every(function(i){return text(row,Number(i)).toLocaleLowerCase('sv').includes(String(state.filters[i]).toLocaleLowerCase('sv'));});}).map(function(row,i){return {row:row,index:i};}).sort(function(a,b){
      if(state.group!==null){var g=collator.compare(text(a.row,state.group),text(b.row,state.group));if(g)return g;}
      if(state.sort!==null){var c=collator.compare(text(a.row,state.sort),text(b.row,state.sort));if(c)return state.direction==='desc'?-c:c;}
      return a.index-b.index;
    }).map(function(entry){return entry.row;});}
    function render(target){
      var table=document.createElement('table'),head=table.createTHead().insertRow(),body=table.createTBody(),indices=visible(),group;
      indices.forEach(function(i){var cell=columns[i].cloneNode(true);cell.dataset.column=i;head.append(cell);});
      sorted().forEach(function(row){
        if(state.group!==null&&group!==text(row,state.group)){group=text(row,state.group);var title=body.insertRow(),cell=document.createElement('th');cell.colSpan=indices.length;cell.scope='rowgroup';cell.className='table-group-label';cell.textContent=columns[state.group].textContent+': '+(group||'(tomt)');title.append(cell);}
        var tr=body.insertRow();indices.forEach(function(i){var cell=row.cells[i]?row.cells[i].cloneNode(true):document.createElement('td');cell.dataset.column=i;cell.dataset.row=rows.indexOf(row);tr.append(cell);});
      });
      target.replaceChildren(table);
    }
    render(tableBlock);
    var toolbar=tableBlock.nextElementSibling;
    if(!toolbar || !toolbar.classList.contains('wiki-export-tools')) {toolbar=document.createElement('div');toolbar.className='wiki-export-tools';tableBlock.after(toolbar);}
    var open=document.createElement('button');open.type='button';open.textContent='⛶ Förstora';open.title='Visa och formatera tabell';toolbar.prepend(open);
    open.addEventListener('click',function(){
      var dialog=document.createElement('dialog');dialog.className='table-dialog';dialog.setAttribute('aria-label','Tabell och Markdown-kod');
      function button(label,fn){var b=document.createElement('button');b.type='button';b.textContent=label;b.addEventListener('click',fn);return b;}
      var header=document.createElement('div');header.className='table-dialog-toolbar';
      var heading=document.createElement('h2'),named=tableBlock.closest('.wiki-named-table');heading.textContent=named?named.getAttribute('aria-label'):'Tabell';
      var status=document.createElement('span');status.setAttribute('role','status');
      var body=document.createElement('div');body.className='table-dialog-body code-hidden';
      var preview=document.createElement('div');preview.className='table-dialog-preview wiki-body';preview.tabIndex=0;preview.setAttribute('role','region');preview.setAttribute('aria-label','Formaterad tabell');
      var panel=document.createElement('label');panel.className='table-dialog-code';panel.hidden=true;panel.append('Markdown med vyinställningar (skrivskyddad)');
      var code=document.createElement('textarea');code.readOnly=true;code.spellcheck=false;code.wrap='off';panel.append(code);
      var toggle=button('Visa kod',function(){panel.hidden=!panel.hidden;body.classList.toggle('code-hidden',panel.hidden);toggle.textContent=panel.hidden?'Visa kod':'Dölj kod';toggle.setAttribute('aria-expanded',String(!panel.hidden));});toggle.setAttribute('aria-expanded','false');
      var copy=button('Kopiera kod',async function(){try{if(navigator.clipboard&&window.isSecureContext)await navigator.clipboard.writeText(code.value);else{if(panel.hidden)toggle.click();code.select();if(!document.execCommand('copy'))throw Error('copy');copy.focus();}status.textContent='Kod kopierad';}catch(_){status.textContent='Visa koden och kopiera med Ctrl+C.';}});
      var csv=button('Exportera vy (CSV)',function(){
        var indices=visible();var data=[indices.map(function(i){return columns[i].textContent.trim();})].concat(sorted().map(function(row){return indices.map(function(i){return text(row,i);});}));
        var csvText='\ufeff'+data.map(function(row){return row.map(function(value){if(/^[\s]*[=+@-]|^[\t\r\n]/u.test(value))value="'"+value;return '"'+value.replace(/"/g,'""')+'"';}).join(';');}).join('\r\n')+'\r\n';
        var url=URL.createObjectURL(new Blob([csvText],{type:'text/csv;charset=utf-8'})),a=document.createElement('a');a.href=url;a.download='tabell-vy.csv';document.body.append(a);a.click();a.remove();setTimeout(function(){URL.revokeObjectURL(url);},1000);
      });
      var configEl=document.getElementById('wiki-mermaid-editor');
      var selectedRow=null;
      preview.addEventListener('click',function(event){
        var cell=event.target.closest('td[data-column],th[data-column]');
        if(!cell||event.target.closest('input')||!configEl)return;
        var col=Number(cell.dataset.column),row=cell.hasAttribute('data-row')?Number(cell.dataset.row):null;
        if(row!==null)selectedRow=row;
        var input=document.createElement('input');input.className='table-cell-editor';input.setAttribute('aria-label','Redigera cell');input.value=row===null?cellData.columns[col]:cellData.rows[row][col];
        var before=input.value,done=false;cell.replaceChildren(input);input.focus();input.select();
        function commit(cancel){if(done)return;done=true;if(!cancel&&input.value!==before){snapshot();if(row===null){cellData.columns[col]=input.value;columns[col].textContent=input.value;}else{cellData.rows[row][col]=input.value;rows[row].cells[col].textContent=input.value;}dirtyData=true;}update();}
        input.addEventListener('blur',function(){commit(false);});
        input.addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();commit(false);}if(e.key==='Escape'){e.preventDefault();e.stopPropagation();commit(true);}});
      });

      var save=button('Spara format i artikeln',async function(){
        save.disabled=true;
        try{var config=JSON.parse(configEl.textContent);var url=new URL(tableBlock.closest('[data-export-page]').dataset.exportPage,location.origin);url.searchParams.set('do','table-save');
          var form=new FormData();form.set('csrf_token',config.csrf);form.set('revision',config.revision);form.set('original',tableBlock.dataset.tableSource);form.set('settings',JSON.stringify(state));if(dirtyData)form.set('data',JSON.stringify(cellData));
          var response=await fetch(url,{method:'POST',body:form,credentials:'same-origin'}),result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Kunde inte spara.');
          if(dirtyData){location.reload();return;}config.revision=result.revision;configEl.textContent=JSON.stringify(config);tableBlock.dataset.tableView=JSON.stringify(state);render(tableBlock);status.textContent='Format sparat. Alla ursprungliga data finns kvar.';
        }catch(e){status.textContent=e.message;}finally{save.disabled=false;}
      });save.hidden=!configEl;
      var close=button('Stäng ×',function(){dialog.close();});header.append(heading,status,toggle,copy,csv,save,close);
      var options=document.createElement('div');options.className='table-view-options';
      function columnSelect(label,key){var wrapper=document.createElement('label');wrapper.append(label+' ');var select=document.createElement('select');select.setAttribute('aria-label',label);select.add(new Option('Ingen',''));columns.forEach(function(c,i){select.add(new Option(c.textContent.trim()||'Kolumn '+(i+1),String(i)));});select.value=state[key]===null?'':String(state[key]);select.addEventListener('change',function(){state[key]=select.value===''?null:Number(select.value);update();});wrapper.append(select);options.append(wrapper);return select;}
      var sort=columnSelect('Sortera efter','sort');
      var direction=document.createElement('select');direction.setAttribute('aria-label','Sorteringsriktning');direction.add(new Option('Stigande','asc'));direction.add(new Option('Fallande','desc'));direction.value=state.direction;direction.onchange=function(){state.direction=direction.value;update();};options.append(direction);
      var group=columnSelect('Gruppera efter','group');
      var columnPanel=document.createElement('details'),summary=document.createElement('summary');summary.textContent='Kolumner';columnPanel.append(summary);var columnList=document.createElement('div');columnList.className='table-column-list';columnPanel.append(columnList);options.append(columnPanel);
      function drawColumns(){columnList.replaceChildren();state.order.forEach(function(i,pos){var row=document.createElement('div'),label=document.createElement('label'),check=document.createElement('input');check.type='checkbox';check.checked=!state.hidden.includes(i);check.onchange=function(){if(!check.checked&&visible().length===1){check.checked=true;status.textContent='Minst en kolumn måste visas.';return;}state.hidden=check.checked?state.hidden.filter(function(n){return n!==i;}):state.hidden.concat(i);update();};label.append(check,document.createTextNode(columns[i].textContent));row.append(label);[-1,1].forEach(function(delta){var b=button(delta<0?'←':'→',function(){var next=pos+delta;[state.order[pos],state.order[next]]=[state.order[next],state.order[pos]];drawColumns();update();});b.disabled=pos+delta<0||pos+delta>=state.order.length;b.setAttribute('aria-label',(delta<0?'Flytta vänster: ':'Flytta höger: ')+columns[i].textContent);row.append(b);});columnList.append(row);});}
      options.append(button('Återställ vy',function(){state={filters:{},order:columns.map(function(_,i){return i;}),hidden:[],sort:null,direction:'asc',group:null};sort.value='';group.value='';direction.value='asc';drawColumns();update();}));

      function reopen(){dialog.addEventListener('close',function(){open.click();},{once:true});dialog.close();}
      if(configEl){
        options.prepend(button('Klistra in Excel',function(){pasteDialog('');}));
        options.append(button('+ Rad',function(){snapshot();cellData.rows.push(columns.map(function(){return '';}));dirtyData=true;rebuild();update();}));
        options.append(button('+ Kolumn',function(){if(columns.length>=100){status.textContent='Högst 100 kolumner.';return;}snapshot();cellData.columns.push('Ny kolumn');cellData.rows.forEach(function(r){r.push('');});state.order.push(columns.length);dirtyData=true;rebuild();reopen();}));
        options.append(button('Ta bort vald rad',function(){if(selectedRow===null){status.textContent='Klicka först på en cell i raden.';return;}snapshot();cellData.rows.splice(selectedRow,1);selectedRow=null;dirtyData=true;rebuild();update();}));
        options.append(button('Ångra',function(){var previous=undo.pop();if(!previous){status.textContent='Inget att ångra.';return;}cellData=previous.data;state=previous.state;dirtyData=previous.dirty;var template=document.createElement('template');template.innerHTML=previous.html;original=template.content.firstElementChild;columns=Array.from(original.querySelectorAll('thead th'));rows=Array.from(original.querySelectorAll('tbody tr'));reopen();}));
      }
      function parseExcel(value){
        value=value.replace(/\r\n/g,'\n').replace(/\r/g,'\n');
        var grid=[],row=[],cell='',quoted=false;
        for(var i=0;i<value.length;i++){var c=value[i];if(c==='"'&&(quoted||cell==='')){if(quoted&&value[i+1]==='"'){cell+='"';i++;}else quoted=!quoted;}else if(!quoted&&(c==='\t'||c==='\n')){row.push(cell);cell='';if(c==='\n'){grid.push(row);row=[];}}else cell+=c;}
        if(quoted)throw Error('Ett citerat cellvärde saknar avslutning.');if(cell!==''||row.length) {row.push(cell);grid.push(row);}
        if(!grid.length)throw Error('Klistra in celler från Excel.');
        var width=Math.max.apply(null,grid.map(function(r){return r.length;}));
        if(width>100||grid.length>10001||value.length>500000)throw Error('Högst 100 kolumner, 10000 datarader och 500 KB.');
        return grid.map(function(r){while(r.length<width)r.push('');return r.map(function(v){return v.replace(/[\n\t]/g,' ');});});
      }
      function pasteDialog(initial){
        var paste=document.createElement('dialog');paste.className='table-paste-dialog';paste.setAttribute('aria-label','Ersätt tabellen från Excel');
        var title=document.createElement('h2');title.textContent='Klistra in från Excel';var help=document.createElement('p');help.textContent='Kopiera cellerna i Excel och klistra in här. Hela tabellen ersätts i utkastet. Befintliga data ändras först när du sparar tabellen.';
        var input=document.createElement('textarea');input.setAttribute('aria-label','Celler från Excel');input.value=initial;
        var label=document.createElement('label'),check=document.createElement('input');check.type='checkbox';check.checked=true;label.append(check,' Första raden innehåller kolumnrubriker');
        var message=document.createElement('p');message.setAttribute('role','status');
        var replace=button('Ersätt hela tabellen',function(){try{var grid=parseExcel(input.value);snapshot();cellData={columns:check.checked?grid.shift():grid[0].map(function(_,i){return 'Kolumn '+(i+1);}),rows:grid};dirtyData=true;rebuild();state={filters:{},order:columns.map(function(_,i){return i;}),hidden:[],sort:null,direction:'asc',group:null};paste.close();reopen();}catch(e){message.textContent=e.message;}});
        var cancel=button('Avbryt',function(){paste.close();});paste.append(title,help,input,label,message,replace,cancel);document.body.append(paste);paste.addEventListener('close',function(){paste.remove();},{once:true});paste.showModal();input.focus();
      }
      preview.addEventListener('paste',function(e){if(!configEl||e.target.matches('textarea,.table-filter-row input'))return;var value=e.clipboardData.getData('text/plain');if(e.target.matches('input')&&!/[\t\r\n]/.test(value))return;if(value){e.preventDefault();pasteDialog(value);}});
      var note=document.createElement('p');note.className='gbg-hint';note.textContent=configEl?'Klicka på en cell för att redigera. Enter sparar cellen, Esc avbryter. Spara tabell skriver ändringarna till artikeln.':'Filtrera, sortera och exportera den aktuella vyn.';
      function update(){render(preview);save.textContent=dirtyData?'Spara tabell i artikeln':'Spara format i artikeln';
        var filterRow=preview.querySelector('thead').insertRow();filterRow.className='table-filter-row';
        visible().forEach(function(i){var cell=document.createElement('th'),input=document.createElement('input');input.type='search';input.placeholder='Filtrera…';input.setAttribute('aria-label','Filtrera '+columns[i].textContent);input.value=state.filters[i]||'';input.onchange=function(){state.filters[i]=input.value;update();};cell.append(input);filterRow.append(cell);});
        var visibleCount=sorted().length;status.textContent=visibleCount+' av '+rows.length+' rader'+(dirtyData?' · Osparade celländringar':'');
        var rawTable=tableBlock.dataset.tableSource;if(dirtyData){var encode=function(value){return value.replace(/`+[^`]*`+|\[\[.*?\]\]|\{\{.*?\}\}|\|/g,function(m){return m==='|'?'\\|':m;});};var line=function(r){return '| '+r.map(encode).join(' | ')+' |';};rawTable=[line(cellData.columns),line(columns.map(function(){return '---';}))].concat(cellData.rows.map(line)).join('\n');}code.value=(dirtyData?'':'<!--runewiki-table-view '+JSON.stringify({table:tableBlock.dataset.tableKey,view:state})+'-->\n')+rawTable;if(named)code.value=':::table '+named.getAttribute('aria-label')+'\n'+code.value+'\n:::';}
      drawColumns();update();body.append(preview,panel);dialog.append(header,options,note,body);document.body.append(dialog);
      var overflow=document.body.style.overflow;
      dialog.addEventListener('close',function(){document.body.style.overflow=overflow;dialog.remove();render(tableBlock);open.focus();},{once:true});
      dialog.addEventListener('click',function(e){if(e.target===dialog)dialog.close();});
      dialog.showModal();document.body.style.overflow='hidden';close.focus();
    });
  });
});
