
(function(){
  'use strict';
  var d=document, root=d.documentElement;
  root.classList.add('v48-js');

  function currentLanguage(){
    var b=d.querySelector('.lang button[aria-pressed="true"]');
    return b && b.getAttribute('data-lang')==='en' ? 'en' : 'de';
  }
  function visibleText(el, lang){
    if(!el) return '';
    var clone=el.cloneNode(true);
    clone.querySelectorAll(lang==='en'?'.de':'.en').forEach(function(n){n.remove();});
    return (clone.textContent||'').replace(/\s+/g,' ').trim();
  }
  function esc(s){return String(s).replace(/[&<>'"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c];});}

  function addSearchTrigger(){
    var actions=d.querySelector('.actions');
    if(!actions || actions.querySelector('.search-launch')) return;
    var btn=d.createElement('button');
    btn.type='button'; btn.className='search-launch'; btn.setAttribute('aria-label','Suche öffnen / Open search');
    btn.innerHTML='<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m16.5 16.5 4.5 4.5"></path></svg>';
    actions.insertBefore(btn,actions.firstChild);
  }
  addSearchTrigger();

  var header=d.querySelector('.hd');
  var progressTrack=d.querySelector('.site-progress');
  var progress=progressTrack?progressTrack.querySelector('span'):null;
  var progressRaf=0;

  /* Die Leiste ist genau so breit wie der Viewport. Der Farbverlauf wird auf
     exakt diese Breite dimensioniert (--sp-track), damit Blau, Gold und Rot
     immer Drittel der vollen Breite bleiben und nicht in den aktuellen
     Fortschritt gestaucht werden. Gemessen wird die reale Breite der Leiste,
     nicht 100vw: eine sichtbare Scrollbar wuerde sonst einen Rest am rechten
     Rand hinterlassen. */
  function measureProgress(){
    if(!progressTrack) return;
    var w=progressTrack.clientWidth||root.clientWidth||0;
    if(w>0) progressTrack.style.setProperty('--sp-track',w+'px');
  }
  function updateProgress(){
    if(!progress) return;
    var max=root.scrollHeight-window.innerHeight;
    var y=window.scrollY||window.pageYOffset||0;
    var pct=(max>0)?(y/max)*100:0;
    if(!isFinite(pct)) pct=0;
    if(pct<0) pct=0; if(pct>100) pct=100;
    progress.style.width=pct+'%';
  }
  function refreshProgress(){
    if(progressRaf) return;
    progressRaf=window.requestAnimationFrame(function(){
      progressRaf=0; measureProgress(); updateProgress();
    });
  }
  /* Hash-Navigation, Sprachwechsel und Filter aendern die Dokumenthoehe erst
     nach dem Klick, deshalb zusaetzlich einmal verzoegert nachrechnen. */
  function refreshProgressSoon(){ refreshProgress(); window.setTimeout(refreshProgress,180); }

  var back=d.getElementById('back-to-top');
  function onScroll(){
    var y=window.scrollY||0;
    if(header) header.classList.toggle('is-scrolled',y>18);
    if(back) back.classList.toggle('on',y>520);
    updateProgress();
  }
  window.addEventListener('scroll',onScroll,{passive:true});
  window.addEventListener('resize',refreshProgress,{passive:true});
  window.addEventListener('orientationchange',refreshProgressSoon);
  window.addEventListener('hashchange',refreshProgressSoon);
  window.addEventListener('load',refreshProgressSoon);
  d.addEventListener('click',function(e){
    var t=(e.target&&e.target.closest)?e.target.closest('a[href^="#"], .lang button'):null;
    if(t) refreshProgressSoon();
  },true);
  measureProgress(); onScroll();
  if(back) back.addEventListener('click',function(){window.scrollTo({top:0,behavior:'smooth'});});

  function routeGroup(hash){
    if(!hash||hash==='#p-home') return '#p-home';
    if(/^#p-(mission|vorstand|person-|partner|news)/.test(hash)) return '#p-mission';
    if(/^#p-(themen|topic-|kultur|laender)/.test(hash)) return '#p-themen';
    if(/^#p-(analysen|members-positionen|members-dossiers|members-studien)/.test(hash)) return '#p-analysen';
    if(hash.indexOf('#p-regionen')===0) return '#p-regionen';
    if(hash.indexOf('#p-veranstaltungen')===0) return '#p-veranstaltungen';
    if(hash.indexOf('#p-mediathek')===0) return '#p-mediathek';
    if(/^#p-(mitgliedschaft|login)/.test(hash)) return '#p-mitgliedschaft';
    return hash;
  }
  function syncCurrent(){
    var hash=location.hash||'#p-home', group=routeGroup(hash);
    d.querySelectorAll('.nav-link,.mobile-dock a').forEach(function(a){
      var active=a.getAttribute('href')===group;
      a.classList.toggle('is-current',active);
      if(active) a.setAttribute('aria-current','page'); else a.removeAttribute('aria-current');
    });
  }
  window.addEventListener('hashchange',syncCurrent); syncCurrent();

  /* Lightweight reveal animation. */
  var revealEls=[].slice.call(d.querySelectorAll('.sec .card,.sec .topic,.sec .person,.sec .mcard,.sec .ev,.sec .plan,.sec .pillar,.sec .subcat'));
  revealEls.forEach(function(el,i){el.classList.add('reveal-ready'); el.style.transitionDelay=((i%4)*45)+'ms';});
  if('IntersectionObserver' in window){
    var io=new IntersectionObserver(function(entries){entries.forEach(function(e){if(e.isIntersecting){e.target.classList.add('revealed');io.unobserve(e.target);}});},{rootMargin:'0px 0px -8% 0px',threshold:.07});
    revealEls.forEach(function(el){io.observe(el);});
  } else {revealEls.forEach(function(el){el.classList.add('revealed');});}

  /* Accessible site-wide page search. */
  var dialog=d.getElementById('site-search-dialog');
  var input=d.getElementById('site-search-input');
  var results=d.getElementById('site-search-results');
  var lastFocus=null;
  /* The index covers the whole website: fixed pages and everything maintained in WordPress
     (analyses, full-text articles, events, people, videos). Built on the server: /search-index.json */
  var index=null, loading=null, failed=false;
  var KIND={page:['Seite','Page'],analysis:['Analyse','Analysis'],event:['Veranstaltung','Event'],person:['Person','Person'],video:['Video','Video']};
  var MONTHS={de:['Jan.','Feb.','März','Apr.','Mai','Juni','Juli','Aug.','Sep.','Okt.','Nov.','Dez.'],en:['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']};
  function norm(s){
    s=String(s||'').toLowerCase();
    try{ s=s.normalize('NFD').replace(/[̀-ͯ]/g,''); }catch(e){}
    return s.replace(/ß/g,'ss');
  }
  function loadIndex(){
    if(index) return Promise.resolve(index);
    if(loading) return loading;
    loading=fetch('/search-index.json',{credentials:'same-origin'}).then(function(r){ if(!r.ok) throw new Error(r.status); return r.json(); }).then(function(j){
      index=(j.items||[]).map(function(it){
        it._t=norm((it.t||'')+' '+(it.te||''));
        it._a=it._t+' '+norm([it.d,it.de,it.x].join(' '));
        return it;
      });
      return index;
    }).catch(function(){ failed=true; loading=null; return []; });
    return loading;
  }
  function pick(it,lang,a,b){ return lang==='en' && it[b] ? it[b] : (it[a]||it[b]||''); }
  function fmtDate(y,lang){
    var m=/^(\d{4})-(\d{2})-(\d{2})/.exec(y||''); if(!m) return '';
    var mo=MONTHS[lang][parseInt(m[2],10)-1], day=parseInt(m[3],10);
    return lang==='en' ? day+' '+mo+' '+m[1] : day+'. '+mo+' '+m[1];
  }
  function renderSearch(q){
    if(!results) return;
    var lang=currentLanguage();
    if(input) input.placeholder = lang==='en' ? 'Topic, region, event or person …' : 'Thema, Region, Veranstaltung oder Person …';
    if(!index){
      results.innerHTML='<div class="search-empty">'+(failed ? (lang==='en'?'The search is not available right now. Please try again later.':'Die Suche ist gerade nicht verfügbar. Bitte später erneut versuchen.') : (lang==='en'?'Loading …':'Wird geladen …'))+'</div>';
      if(!failed) loadIndex().then(function(){ renderSearch(input ? input.value : q); });
      return;
    }
    var words=norm(q).split(/\s+/).filter(Boolean), found;
    if(!words.length){
      found=index.filter(function(it){ return it.q; }).sort(function(a,b){ return a.q-b.q; });
    } else {
      found=index.map(function(it){
        var s=0;
        for(var i=0;i<words.length;i++){
          if(it._a.indexOf(words[i])===-1) return null;
          if(it._t.indexOf(words[i])!==-1) s+=10;
        }
        if(it.k==='page') s+=2;
        return {it:it,s:s};
      }).filter(Boolean).sort(function(a,b){ return (b.s-a.s) || String(b.it.y||'').localeCompare(String(a.it.y||'')); }).slice(0,12).map(function(x){ return x.it; });
    }
    if(!found.length){
      results.innerHTML='<div class="search-empty">'+(lang==='en'?'Nothing found. Please try another word.':'Nichts gefunden. Bitte ein anderes Wort versuchen.')+'</div>';
      return;
    }
    results.innerHTML=found.map(function(it,i){
      var k=KIND[it.k]||KIND.page, label=lang==='en'?k[1]:k[0];
      var date=(it.y && it.k!=='page') ? ' · '+fmtDate(it.y,lang) : '';
      var desc=pick(it,lang,'d','de');
      if(desc.length>130) desc=desc.slice(0,130).replace(/\s+\S*$/,'')+' …';
      return '<a class="search-result" href="'+esc(it.u||'/')+'"><span class="search-result__icon">'+String(i+1).padStart(2,'0')+'</span>'
        +'<span><b>'+esc(pick(it,lang,'t','te'))+'</b><small><strong>'+esc(label+date)+'</strong>'+(desc?' · '+esc(desc):'')+'</small></span><i aria-hidden="true">→</i></a>';
    }).join('');
    results.querySelectorAll('a').forEach(function(a){a.addEventListener('click',closeSearch);});
  }
  function openSearch(){
    if(!dialog) return; lastFocus=d.activeElement; dialog.hidden=false; d.body.style.overflow='hidden'; renderSearch(input?input.value:''); setTimeout(function(){if(input) input.focus();},30);
  }
  function closeSearch(){
    if(!dialog) return; dialog.hidden=true; d.body.style.overflow=''; if(lastFocus&&lastFocus.focus) lastFocus.focus();
  }
  d.addEventListener('click',function(e){
    if(e.target.closest('.search-launch')) openSearch();
    if(e.target.closest('[data-search-close]')) closeSearch();
  });
  if(input) input.addEventListener('input',function(){renderSearch(input.value);});
  d.addEventListener('keydown',function(e){
    if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();openSearch();}
    if(e.key==='Escape'&&dialog&&!dialog.hidden) closeSearch();
  });

  /* Make the original desktop search field open the richer search dialog if it is restored. */
  d.querySelectorAll('.search input').forEach(function(old){old.addEventListener('focus',openSearch);});

  /* Re-render search labels after language changes. */
  d.querySelectorAll('.lang button[data-lang]').forEach(function(btn){btn.addEventListener('click',function(){setTimeout(function(){if(dialog&&!dialog.hidden) renderSearch(input?input.value:'');},0);});});
})();
