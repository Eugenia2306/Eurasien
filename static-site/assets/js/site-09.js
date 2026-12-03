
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
  var index=null, loading=null, failed=false, vocab=null, timer=null;
  var KIND={page:['Seite','Page'],analysis:['Analyse','Analysis'],event:['Veranstaltung','Event'],person:['Person','Person'],video:['Video','Video']};
  var MONTHS={de:['Jan.','Feb.','März','Apr.','Mai','Juni','Juli','Aug.','Sep.','Okt.','Nov.','Dez.'],en:['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']};
  var POPULAR={de:['Ukraine','Russland','China','Zentralasien','Energie','Sicherheit','Mitgliedschaft'],en:['Ukraine','Russia','China','Central Asia','Energy','Security','Membership']};
  /* German and English words that mean the same: a search in either language finds both */
  var SYN_GROUPS=[['krieg','kriege','war','wars'],['frieden','friedens','peace'],['russland','russia','russische','russian'],['ukraine','ukrainian','ukrainische'],
    ['china','chinesische','chinese'],['europa','europe','europaische','european'],['osteuropa','eastern europe'],['zentralasien','central asia'],['kaukasus','caucasus'],
    ['ostasien','east asia'],['sudasien','south asia'],['nahost','naher osten','middle east'],['sicherheit','security'],['sicherheitsarchitektur','security architecture'],
    ['energie','energy'],['wirtschaft','economy','economic'],['handel','trade'],['sanktionen','sanctions'],['diplomatie','diplomacy'],['verhandlungen','negotiations'],
    ['waffenstillstand','ceasefire'],['rustung','armament','rearmament','aufrustung'],['abrustung','disarmament'],['geschichte','history'],['kultur','culture'],
    ['wissenschaft','science'],['geopolitik','geopolitics'],['mitgliedschaft','membership'],['mitglied','member','mitglieder','members'],['vorstand','board'],
    ['veranstaltung','veranstaltungen','event','events'],['vortrag','lecture','talk'],['ruckblick','review'],['analyse','analysen','analysis'],
    ['stellungnahme','stellungnahmen','statement','statements'],['position','positionen','positions'],['bericht','report'],['aufzeichnung','aufzeichnungen','recording','recordings'],
    ['mediathek','media library'],['spende','spenden','donation','donate'],['unterstutzung','support'],['impressum','imprint','legal notice'],['datenschutz','privacy'],
    ['kontakt','contact'],['buch','book','bucher','books'],['publikation','publikationen','publication','publications'],['deutschland','germany','deutsche','german'],
    ['frankreich','france'],['amerika','america','usa','vereinigte staaten','united states'],['turkei','turkey'],['indien','india'],['armenien','armenia'],
    ['aserbaidschan','azerbaijan'],['georgien','georgia'],['kasachstan','kazakhstan'],['usbekistan','uzbekistan'],['moldau','moldawien','moldova'],
    ['weissrussland','belarus'],['polen','poland'],['ostsee','baltic'],['wahlen','elections'],['termin','termine','dates'],['regionen','regions'],['region','region'],
    ['symposium','symposium'],['konferenz','conference'],['podiumsdiskussion','panel discussion']];
  var SYN={}; SYN_GROUPS.forEach(function(g){ g.forEach(function(w){ SYN[w]=g; }); });
  var STOP={der:1,die:1,das:1,und:1,oder:1,ein:1,eine:1,einer:1,eines:1,dem:1,den:1,des:1,mit:1,von:1,fur:1,auf:1,ist:1,sind:1,wird:1,werden:1,nicht:1,auch:1,sich:1,als:1,bei:1,
    nach:1,uber:1,aus:1,zum:1,zur:1,the:1,and:1,for:1,with:1,from:1,this:1,that:1,are:1,was:1,were:1,has:1,have:1,its:1,their:1,into:1,about:1,dass:1,diese:1,dieser:1,wie:1,wurde:1};
  function norm(s){
    s=String(s||'').toLowerCase();
    try{ s=s.normalize('NFD').replace(/[̀-ͯ]/g,''); }catch(e){}
    return s.replace(/ß/g,'ss');
  }
  var WORD=/[^0-9A-Za-zÀ-ÖØ-öø-ÿĀ-žß]+/;
  function words(s){ return norm(s).split(/[^a-z0-9]+/).filter(Boolean); }
  function buildVocab(items){
    var map={};
    items.forEach(function(it){
      [[it.t,3],[it.te,3],[it.d,1],[it.de,1],[it.x,1]].forEach(function(p){
        if(!p[0]) return;
        String(p[0]).split(WORD).forEach(function(w){
          if(w.length<4) return;
          var n=norm(w); if(STOP[n] || /^\d+$/.test(n)) return;
          var e=map[n]||(map[n]={n:n,w:w,c:0}); e.c+=p[1];
          if(e.w===e.w.toLowerCase() && w!==w.toLowerCase()) e.w=w;
        });
      });
    });
    vocab=Object.keys(map).map(function(k){ return map[k]; }).sort(function(a,b){ return b.c-a.c; });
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
      buildVocab(index);
      return index;
    }).catch(function(){ failed=true; loading=null; return []; });
    return loading;
  }
  /* edit distance (with swapped letters), stops early above max */
  function dist(a,b,max){
    var la=a.length, lb=b.length; if(Math.abs(la-lb)>max) return max+1;
    var pp=null, prev=[], cur, i, j;
    for(j=0;j<=lb;j++) prev[j]=j;
    for(i=1;i<=la;i++){
      cur=[i]; var low=i;
      for(j=1;j<=lb;j++){
        var v=Math.min(prev[j]+1,cur[j-1]+1,prev[j-1]+(a[i-1]===b[j-1]?0:1));
        if(pp && j>1 && a[i-1]===b[j-2] && a[i-2]===b[j-1]) v=Math.min(v,pp[j-2]+1);
        cur[j]=v; if(v<low) low=v;
      }
      if(low>max) return max+1;
      pp=prev; prev=cur;
    }
    return prev[lb];
  }
  function corrections(t){
    var md=t.length>=8?2:(t.length>=4?1:0), out=[];
    if(!md || !vocab) return out;
    for(var i=0;i<vocab.length && out.length<3;i++){
      var v=vocab[i].n;
      if(v===t || (v[0]!==t[0] && v[1]!==t[1])) continue;
      var d=dist(t,v,md);
      if(d>md && v.length>t.length) d=dist(t,v.slice(0,t.length),md);
      if(d<=md) out.push(vocab[i]);
    }
    return out;
  }
  function synonyms(t){
    if(SYN[t]) return SYN[t];
    if(t.length<5) return null;
    for(var k in SYN){ if(k.length>=5 && (t.indexOf(k)===0 || (k.indexOf(t)===0 && t.length>=6))) return SYN[k]; }
    return null;
  }
  function plan(q){
    var toks=words(q).filter(function(w){ return (w.length>1 || /^\d$/.test(w)) && !STOP[w]; });
    if(!toks.length) toks=words(q);
    return toks.map(function(t){
      /* a single digit ("Teil 2") only ranks: it counts as a whole number, and its absence never removes a result */
      if(t.length<2) return {t:t,alts:[],exact:true,corr:[],re:new RegExp('(^|[^0-9])'+t.replace(/[^0-9a-z]/g,'')+'([^0-9]|$)')};
      var alts=[{s:t,w:3}], g=synonyms(t), hits=0;
      if(g) g.forEach(function(s){ if(s!==t) alts.push({s:s,w:2}); });
      index.forEach(function(it){ if(it._a.indexOf(t)!==-1) hits++; });
      var corr=hits<2 ? corrections(t) : [];
      corr.forEach(function(v){ alts.push({s:v.n,w:1}); });
      return {t:t,alts:alts,exact:hits>0,corr:corr};
    });
  }
  function pick(it,lang,a,b){ return lang==='en' && it[b] ? it[b] : (it[a]||it[b]||''); }
  function fmtDate(y,lang){
    var m=/^(\d{4})-(\d{2})-(\d{2})/.exec(y||''); if(!m) return '';
    var mo=MONTHS[lang][parseInt(m[2],10)-1], day=parseInt(m[3],10);
    return lang==='en' ? day+' '+mo+' '+m[1] : day+'. '+mo+' '+m[1];
  }
  /* a hit in the text of a page: link straight to the word on the page (browser text fragment) */
  function textLink(it,ns){
    if(!it.x || it.k!=='page') return it.u;
    var ws=String(it.x).split(/\s+/);
    for(var i=0;i<ws.length;i++){
      var w=ws[i].replace(/^[^0-9A-Za-zÀ-ÖØ-öø-ÿĀ-žß]+|[^0-9A-Za-zÀ-ÖØ-öø-ÿĀ-žß]+$/g,'');
      if(w && norm(w).indexOf(ns)!==-1) return it.u+'#:~:text='+encodeURIComponent(w).replace(/-/g,'%2D');
    }
    return it.u;
  }
  function chips(list,lang,label){
    if(!list.length) return '';
    return '<div class="search-suggest"><small>'+label+'</small>'+list.map(function(w){ return '<button type="button" class="search-chip" data-suggest="'+esc(w)+'">'+esc(w)+'</button>'; }).join('')+'</div>';
  }
  function renderSearch(q){
    if(!results) return;
    var lang=currentLanguage();
    q=q||'';
    if(input) input.placeholder = lang==='en' ? 'Topic, region, event or person …' : 'Thema, Region, Veranstaltung oder Person …';
    if(!index){
      results.innerHTML='<div class="search-empty">'+(failed ? (lang==='en'?'The search is not available right now. Please try again later.':'Die Suche ist gerade nicht verfügbar. Bitte später erneut versuchen.') : (lang==='en'?'Loading …':'Wird geladen …'))+'</div>';
      if(!failed) loadIndex().then(function(){ renderSearch(input ? input.value : q); });
      return;
    }
    var head='', found;
    if(!q.trim()){
      head=chips(POPULAR[lang], lang, lang==='en'?'Popular topics:':'Häufig gesucht:');
      found=index.filter(function(it){ return it.q; }).sort(function(a,b){ return a.q-b.q; }).map(function(it){ return {it:it,href:it.u}; });
    } else {
      var P=plan(q);
      /* suggestions: words on the website that begin with what is being typed */
      var last=P.length ? P[P.length-1].t : '';
      if(last.length>=2 && /\S$/.test(q)){
        var sug=[];
        for(var i=0;i<vocab.length && sug.length<5;i++){ if(vocab[i].n.indexOf(last)===0 && vocab[i].n!==last) sug.push(vocab[i].w); }
        head+=chips(sug, lang, lang==='en'?'Suggestions:':'Vorschläge:');
      }
      found=index.map(function(it){
        var s=0, hit=null;
        for(var i=0;i<P.length;i++){
          if(P[i].re){ s+=P[i].re.test(it._t) ? 12 : (P[i].re.test(it._a) ? 1 : 0); continue; }
          var best=0, bs=null, inTitle=false;
          for(var k=0;k<P[i].alts.length;k++){
            var a=P[i].alts[k];
            if(it._t.indexOf(a.s)!==-1){ if(a.w*4>best){ best=a.w*4; bs=a.s; inTitle=true; } }
            else if(it._a.indexOf(a.s)!==-1){ if(a.w>best){ best=a.w; bs=a.s; inTitle=false; } }
          }
          if(!best) return null;
          s+=best;
          if(!hit) hit={s:bs,inTitle:inTitle};
        }
        if(!s) return null;
        if(it.k==='page') s+=1;
        return {it:it,s:s,href:hit && !hit.inTitle ? textLink(it,hit.s) : it.u};
      }).filter(Boolean).sort(function(a,b){ return (b.s-a.s) || String(b.it.y||'').localeCompare(String(a.it.y||'')); }).slice(0,12);
      /* "did you mean …": a word was not found as typed but something close was */
      var fixed=false, better=P.map(function(p){ if(!p.exact && p.corr.length){ fixed=true; return p.corr[0].w; } return p.t; });
      if(fixed){
        var bq=better.join(' ');
        head='<div class="search-dym">'+(lang==='en'?'Did you mean ':'Meinten Sie ')+'<button type="button" class="search-chip search-chip--dym" data-suggest="'+esc(bq)+'" data-whole="1">'+esc(bq)+'</button>?</div>'+head;
      }
    }
    if(!found.length){
      results.innerHTML=head+'<div class="search-empty">'+(lang==='en'?'Nothing found. Please try another word.':'Nichts gefunden. Bitte ein anderes Wort versuchen.')+'</div>';
      return;
    }
    results.innerHTML=head+found.map(function(f,i){
      var it=f.it, k=KIND[it.k]||KIND.page, label=lang==='en'?k[1]:k[0];
      var date=(it.y && it.k!=='page') ? ' · '+fmtDate(it.y,lang) : '';
      var desc=pick(it,lang,'d','de');
      if(desc.length>130) desc=desc.slice(0,130).replace(/\s+\S*$/,'')+' …';
      return '<a class="search-result" href="'+esc(f.href||'/')+'"><span class="search-result__icon">'+String(i+1).padStart(2,'0')+'</span>'
        +'<span><b>'+esc(pick(it,lang,'t','te'))+'</b><small><strong>'+esc(label+date)+'</strong>'+(desc?' · '+esc(desc):'')+'</small></span><i aria-hidden="true">→</i></a>';
    }).join('');
    results.querySelectorAll('a').forEach(function(a){a.addEventListener('click',closeSearch);});
  }
  if(results) results.addEventListener('click',function(e){
    var c=e.target.closest('[data-suggest]'); if(!c || !input) return;
    e.preventDefault();
    var v=c.getAttribute('data-suggest');
    if(c.getAttribute('data-whole') || !input.value.trim()) input.value=v;
    else input.value=input.value.replace(/\S+$/,'')+v;
    renderSearch(input.value); input.focus();
  });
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
  if(input) input.addEventListener('input',function(){ clearTimeout(timer); timer=setTimeout(function(){ renderSearch(input.value); },90); });
  d.addEventListener('keydown',function(e){
    if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();openSearch();}
    if(e.key==='Escape'&&dialog&&!dialog.hidden) closeSearch();
  });

  /* Make the original desktop search field open the richer search dialog if it is restored. */
  d.querySelectorAll('.search input').forEach(function(old){old.addEventListener('focus',openSearch);});

  /* Re-render search labels after language changes. */
  d.querySelectorAll('.lang button[data-lang]').forEach(function(btn){btn.addEventListener('click',function(){setTimeout(function(){if(dialog&&!dialog.hidden) renderSearch(input?input.value:'');},0);});});
})();
