/*
 * Sphinx relevance enforcer for the search page (theme-aware).
 * Works with: .catalog__list > .catalog_product_item (your theme),
 * and with common Prestashop product selectors as fallback.
 */
(function () {
  var DEBUG = false; // включить из консоли: window.SPHINX_DEBUG = true
  var DEBOUNCE_MS = 120;

  // --- utils
  function log(){ if (DEBUG || window.SPHINX_DEBUG) try { console.log.apply(console, arguments); } catch(e){} }
  function ready(fn){ document.readyState !== 'loading' ? fn() : document.addEventListener('DOMContentLoaded', fn); }
  function $(s, r){ return (r||document).querySelector(s); }
  function $all(s, r){ return Array.prototype.slice.call((r||document).querySelectorAll(s)); }
  function normRef(s){ return (s||'').toLowerCase().replace(/\s+/g,' ').trim(); }
  function pageQuery(){ try{ return (new URLSearchParams(location.search).get('s')||'').trim(); }catch(e){ return ''; } }

  // --- where to look
  var CONTAINER_HINTS = [
    '.catalog__list',                       // ваш список
    '#js-product-list .products',
    '#js-product-list',
    'section#products .products',
    'section#products',
    '.products.row',
    '.product_list',
    '.products',
    '.listing, .listing__rows',
    'table.product-list tbody',
    'table.table tbody',
    'table.product-list',
    'table.table'
  ];

  var ITEM_HINTS = [
    '.catalog_product_item',                // ваша карточка
    '.js-product-miniature',
    'article.product-miniature',
    '.product-miniature',
    '.product-item',
    '.card-product',
    'li.ajax_block_product',
    '.product-row',
    '.product-line',
    'tr'
  ];

  function looksLikeProduct(el){
    if (!el || el.nodeType !== 1) return false;
    if (el.matches && el.matches(ITEM_HINTS.join(','))) return true;
    // эвристика
    var txt = (el.textContent || '').toLowerCase();
    if (txt.indexOf('купить') !== -1 || txt.indexOf('в корзину') !== -1) return true;
    if (el.querySelector('.price,[itemprop="price"],.product-title,.product-name,.btn,button,[name="id_product"]')) return true;
    return false;
  }

  function findContainer(){
    for (var i=0;i<CONTAINER_HINTS.length;i++){
      var n = $(CONTAINER_HINTS[i]);
      if (n) return n;
    }
    // эвристика: узел с максимумом деток похожих на товар
    var best=null, bestScore=0;
    $all('main,#content,.page-content,.container,.container-fluid,body').forEach(function(root){
      $all('*', root).forEach(function(node){
        if (!node.children || node.children.length < 3) return;
        var score=0, kids=Array.prototype.slice.call(node.children);
        for (var i=0;i<kids.length;i++) if (looksLikeProduct(kids[i])) score++;
        if (score>bestScore){ best=node; bestScore=score; }
      });
    });
    return best;
  }

  // --- extractors
  function pidFrom(el){
    if (!el) return null;

    // явные data-*
    var v = el.getAttribute('data-id-product') || (el.dataset && el.dataset.idProduct);
    if (v && /^\d+$/.test(v)) return parseInt(v,10);

    // вложенный носитель
    var carrier = el.querySelector('[data-id-product]');
    if (carrier){
      v = carrier.getAttribute('data-id-product') || (carrier.dataset && carrier.dataset.idProduct);
      if (v && /^\d+$/.test(v)) return parseInt(v,10);
    }

    // другие варианты data-*
    var hints = ['data-product-id','data-id','data-id_product'];
    for (var i=0;i<hints.length;i++){
      v = el.getAttribute(hints[i]) || (el.dataset && el.dataset[hints[i].replace(/-([a-z])/g,(m,g)=>g.toUpperCase())]);
      if (v && /^\d+$/.test(v)) return parseInt(v,10);
    }

    // скрытый input — ваш случай
    var hid = el.querySelector('input[name="id_product"][type="hidden"], input[name="id_product"]');
    if (hid && /^\d+$/.test(hid.value)) return parseInt(hid.value,10);

    // по ссылке
    var a = el.querySelector('a[href*=".html"], a[href*="id_product="], a.product-title, a.product-name') || el.querySelector('a[href]');
    if (a && a.href){
      var m = a.href.match(/[?&]id_product=(\d+)/i)
           || a.href.match(/-(\d+)\.html?$/i)
           || a.href.match(/\/(\d{2,10})(?:-[^\/]*\.html?|\/?$)/i);
      if (m) return parseInt(m[1],10);
    }
    return null;
  }

  function refFrom(el){
    if (!el) return '';
    // явный атрибут
    var direct = el.getAttribute('data-reference') || (el.dataset && el.dataset.reference) || '';
    if (direct) return direct.trim();

    // ваш блок «Код производителя»
    var dtext = el.querySelector('.d_col_1 .d_text');
    if (dtext){
      var t = (dtext.textContent || '').trim();
      if (t) return t;
    }

    // частые классы
    var sku = el.querySelector('[itemprop="sku"], .product-reference, .product-sku, [class*="sku"], [class*="articul"], [class*="article"], [class*="code"]');
    if (sku){ var t2=(sku.textContent||'').trim(); if (t2) return t2; }

    // таблицы
    var td = el.tagName && el.tagName.toLowerCase()==='tr' ? el.querySelector('td') : null;
    if (td){ var t3=(td.textContent||'').trim(); if (t3) return t3; }

    // из заголовка (часто «… | 91920 | …»)
    var a = el.querySelector('.product-title, .product-name, a[href]');
    if (a){
      var txt = (a.textContent||'').trim();
      var m = txt.match(/\b[0-9A-Za-z\-_.]{3,}\b/g);
      if (m && m.length) return m[0];
    }

    return '';
  }

  // --- collect
  function collect(container){
    if (!container) return [];
    var items = [];

    // прямой набор для вашей темы
    items = $all('.catalog__list > .catalog_product_item', container);
    if (!items.length){
      // универсальные селекторы
      items = [];
      for (var i=0;i<ITEM_HINTS.length;i++){
        var found = $all(ITEM_HINTS[i], container);
        if (found && found.length){ items = found; break; }
      }
    }
    // фильтруем от заголовков/thead
    items = items.filter(function(el){
      var tag = (el.tagName||'').toLowerCase();
      if (tag==='tr' && el.querySelector('th')) return false;
      if (el.closest && el.closest('thead')) return false;
      return looksLikeProduct(el);
    });

    // оборачиваем метаданными
    var wrapped = items.map(function(el){
      var pid = pidFrom(el);
      var ref = refFrom(el);
      var title = (el.querySelector('.product-title, .product-name, a[href]') || el).textContent.trim();
      return { el: el, pid: pid, ref: ref, refKey: normRef(ref), title: title };
    });

    log('[Sphinx] collected', wrapped.length, 'items');
    return wrapped;
  }

  function buildMaps(items){
    var byId={}, byRef={};
    items.forEach(function(it){
      if (it.pid) byId[it.pid] = it.el;
      if (it.refKey) byRef[it.refKey] = it.el;
    });
    return { byId: byId, byRef: byRef };
  }

  function findByText(items, needle){
    if (!needle) return null;
    var n1 = String(needle).toLowerCase();
    var exact=null, prefix=null;
    for (var i=0;i<items.length;i++){
      var txt = (items[i].el.textContent||'').toLowerCase();
      if (!exact && txt.indexOf(n1)!==-1) exact = items[i].el;
      if (!prefix && (new RegExp('\\b'+n1)).test(txt)) prefix = items[i].el;
      if (exact && prefix) break;
    }
    return exact || prefix || null;
  }

  // --- main
  function reorderOnce(){
    var order = (window.SPHINX_ORDER || []).map(function(x){return parseInt(x,10);}).filter(Boolean);
    if (!order.length){ log('[Sphinx] no SPHINX_ORDER'); return; }

    var meta = window.SPHINX_META || {}; // {pid:{reference:'...', name:'...'}}
    var container = findContainer();
    if (!container){ log('[Sphinx] container not found'); return; }

    var items = collect(container);
    if (!items.length){ log('[Sphinx] no items'); return; }

    var maps = buildMaps(items);
    var seq = [];
    var used = new Set();

    // сопоставление по порядку
    order.forEach(function(pid){
      var el = maps.byId[pid];
      if (el && !used.has(el)){ seq.push(el); used.add(el); return; }

      var m = meta[pid] || {};
      var refKey = normRef(m.reference||'');
      if (refKey && maps.byRef[refKey] && !used.has(maps.byRef[refKey])){
        seq.push(maps.byRef[refKey]); used.add(maps.byRef[refKey]); return;
      }

      // фолбэк: по тексту карточки (точное вхождение артикула)
      if (m.reference){
        var el2 = findByText(items, m.reference);
        if (el2 && !used.has(el2)){ seq.push(el2); used.add(el2); return; }
      }
    });

    // последний шанс: точный запрос s= (например «91920»)
    if (!seq.length){
      var q = pageQuery();
      if (q){
        var el3 = findByText(items, q);
        if (el3){ seq.push(el3); used.add(el3); }
      }
    }

    if (!seq.length){ log('[Sphinx] sequence is empty'); return; }

    // куда вставлять: именно .catalog__list, если есть
    var target = container.matches('.catalog__list') ? container
               : (container.querySelector('.catalog__list') || container);

    // если таблица — работаем в tbody
    if (/^table$/i.test(target.tagName||'')) target = target.querySelector('tbody') || target;
    if (/^tbody$/i.test(target.tagName||'')) target = target;

    // если первая карточка обёрнута — используем её реального родителя
    if (seq[0] && seq[0].parentNode && seq[0].parentNode !== target) target = seq[0].parentNode;

    var frag = document.createDocumentFragment();
    seq.forEach(function(el){ if (el && el.parentNode) frag.appendChild(el); });
    target.insertBefore(frag, target.firstChild);

    log('[Sphinx] reordered', seq.length, 'nodes');
  }

  function observeAndReorder(){
    var once = function(){ try{ reorderOnce(); }catch(e){ log(e); } };
    once();
    setTimeout(once, 300);
    setTimeout(once, 900);

    var container = findContainer();
    if (!container) return;

    var t=null, deb=function(){ clearTimeout(t); t=setTimeout(once, DEBOUNCE_MS); };
    var mo = new MutationObserver(function(muts){
      for (var i=0;i<muts.length;i++){
        if (muts[i].type==='childList'){ deb(); break; }
      }
    });
    mo.observe(container, {childList:true, subtree:true});
  }

  // экспорт в окно
  window.__sphinxApplyOrder = reorderOnce;
  window.__sphinxReorderDebug = function(){ window.SPHINX_DEBUG=true; reorderOnce(); };

  ready(observeAndReorder);
})();
