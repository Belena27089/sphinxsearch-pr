/* Файл: modules/sphinxsearch/assets/js/ajax-search.js */
document.addEventListener('DOMContentLoaded', () => {
  const widget = document.getElementById('search_widget');
  if (!widget) return;

  const ajaxUrl  = widget.dataset.searchControllerUrl;
  const input    = widget.querySelector('#search_query_top');
  const results  = widget.querySelector('#ajax-search-results');
  const clearBtn = widget.querySelector('.tvsearch-clear-btn'); // крестик из tpl

  if (!ajaxUrl || !results || !input) return;

  // --- Utils ---

  // Разрешаем в HTML только <mark>...</mark>, остальные теги вырезаем.
  const allowOnlyMark = (html) => String(html || '').replace(/<(?!\/?mark\b)[^>]*>/gi, '');

  // Экранируем HTML (для alt, plain текстов и т.п.)
  const escapeHtml = (s) => {
    return String(s ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  };

  // Очень простой sanitizer для href: разрешаем только http/https и относительные URL.
  const safeHref = (href) => {
    const h = String(href || '').trim();
    if (!h) return '#';
    if (h.startsWith('/')) return h;
    if (/^https?:\/\//i.test(h)) return h;
    return '#';
  };

  // Для ссылок на товар делаем pathname, чтобы не таскать домен.
  const toPathname = (fullUrl) => {
    try { return new URL(fullUrl).pathname; }
    catch { return String(fullUrl || '#'); }
  };

  const debounce = (fn, wait = 300) => {
    let t;
    return (...args) => {
      clearTimeout(t);
      t = setTimeout(() => fn(...args), wait);
    };
  };

  const clearResults = () => {
    results.innerHTML = '';
    results.style.display = 'none';
  };

  const toggleClearBtn = () => {
    if (!clearBtn) return;
    clearBtn.style.display = input.value.trim() ? 'flex' : 'none';
  };

  const clearInput = () => {
    input.value = '';
    toggleClearBtn();
    clearResults();
    input.focus();
  };

  // --- Render ---

  const renderProducts = (products) => {
    products.forEach((p) => {
      const namePlain = String(p.name || '');
      const refPlain  = String(p.reference || '');

      // Берём готовую подсветку с бэка
      const nameHL = allowOnlyMark(p.name_hl || namePlain);
      const refHL  = allowOnlyMark(p.reference_hl || refPlain);

      const url     = safeHref(toPathname(p.url));
      const inStock = Number(p.quantity || 0) > 0;
      const statCls = inStock ? 'status-success' : 'status-error';
      const statTxt = inStock ? 'В наличии' : 'Под заказ';

      const imgTag = p.image
        ? `<img src="${escapeHtml(p.image)}" alt="${escapeHtml(namePlain)}">`
        : `<img class="empty-img" src="/img/p/ru-default-small_default.svg" alt="no image">`;

      const priceNum = Number(p.price || 0);
      const currencyCode =
        (window.prestashop && prestashop.currency && prestashop.currency.iso_code)
          ? prestashop.currency.iso_code
          : 'RUB';

      const priceStr = Number.isFinite(priceNum)
        ? priceNum.toLocaleString('ru-RU', { style: 'currency', currency: currencyCode })
        : '';

      const idProduct =
        Number.isFinite(Number(p.id_product)) ? Number(p.id_product) : 0;

      const cartUrl =
        (window.prestashop && prestashop.urls && prestashop.urls.pages && prestashop.urls.pages.cart)
          ? prestashop.urls.pages.cart
          : '/cart';

      const staticToken =
        (window.prestashop && prestashop.static_token) ? prestashop.static_token : '';

      const el = document.createElement('div');
      el.className = 'item';

      // ВАЖНО: priceStr уже готовая строка с символами валюты — НЕ надо escapeHtml(),
      // иначе &nbsp; станет &amp;nbsp; и могут появляться “артефакты”.
      el.innerHTML = `
        <a href="${url}" class="item__picture">${imgTag}</a>

        <a href="${url}" class="item__header">
          <span class="d_title js--search-text">${nameHL} | ${refHL}</span>
          <span class="d_label">
            Код производителя: <span>${escapeHtml(refPlain)}</span>
          </span>
        </a>

        <div class="item__price">
          <div class="price">
            <div class="price__default">${priceStr}<span> </span></div>
          </div>
        </div>

        <div class="item__buy">
          <div class="control_cart">
            <form action="${escapeHtml(cartUrl)}"
                  method="post"
                  class="add-to-cart-form control__bottom">
              <input type="hidden" name="id_product" value="${escapeHtml(idProduct)}">
              <input type="hidden" name="token" value="${escapeHtml(staticToken)}">
              <button type="submit"
                      data-button-action="add-to-cart"
                      data-id-product="${escapeHtml(idProduct)}"
                      class="btn-main add-to-cart">
                Купить
              </button>
            </form>
            <span class="${statCls}">${statTxt}</span>
          </div>
        </div>
      `;

      results.appendChild(el);
    });
  };

  const renderFacets = (products) => {
    const categoryMap = new Map();
    const manufacturerMap = new Map();

    products.forEach((p) => {
      if (p.category && (p.category.name_hl || p.category.name) && p.category.url) {
        const key = allowOnlyMark(p.category.name_hl || p.category.name);
        categoryMap.set(key, safeHref(p.category.url));
      }
      if (p.manufacturer && (p.manufacturer.name_hl || p.manufacturer.name) && p.manufacturer.url) {
        const key = allowOnlyMark(p.manufacturer.name_hl || p.manufacturer.name);
        manufacturerMap.set(key, safeHref(p.manufacturer.url));
      }
    });

    if (!categoryMap.size && !manufacturerMap.size) return;

    const wrapper = document.createElement('div');
    wrapper.className = 'ajax-search-facets';

    if (categoryMap.size) {
      const cats = Array.from(categoryMap.entries())
        .map(([nameHtml, url]) => `<a href="${url}" class="facet-link">${nameHtml}</a>`)
        .join(' / ');

      wrapper.innerHTML += `
        <div class="facet-line">
          <strong>Категория:</strong> ${cats}
        </div>
      `;
    }

    if (manufacturerMap.size) {
      const brands = Array.from(manufacturerMap.entries())
        .map(([nameHtml, url]) => `<a href="${url}" class="facet-link">${nameHtml}</a>`)
        .join(', ');

      wrapper.innerHTML += `
        <div class="facet-line">
          <strong>Бренд:</strong> ${brands}
        </div>
      `;
    }

    results.appendChild(wrapper);
  };

  const renderAll = (data) => {
    const products = (data && Array.isArray(data.products)) ? data.products : [];
    clearResults();
    if (!products.length) return;
    renderProducts(products);
    renderFacets(products);
    results.style.display = 'block';
  };

  // --- AJAX search ---

  const search = (q) => {
    const query = String(q || '').trim();
    if (!query) { clearResults(); return; }

    const sep = ajaxUrl.includes('?') ? '&' : '?';
    fetch(`${ajaxUrl}${sep}q=${encodeURIComponent(query)}`, { credentials: 'same-origin' })
      .then((r) => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`);
        return r.json();
      })
      .then(renderAll)
      .catch((err) => {
        console.error('Sphinx AJAX error:', err);
        clearResults();
      });
  };

  // --- Events ---

  input.addEventListener('input', debounce((e) => {
    toggleClearBtn();
    search(e.target.value);
  }, 300));

  // Esc: очистка + закрыть выдачу
  input.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      e.preventDefault();
      clearInput();
    }
  });

  // Крестик: очистка
  if (clearBtn) {
    clearBtn.addEventListener('click', (e) => {
      e.preventDefault();
      clearInput();
    });
  }

  // Клик вне виджета — закрыть выдачу (но НЕ очищать ввод)
  document.addEventListener('click', (e) => {
    if (!widget.contains(e.target)) clearResults();
  });

  // init
  toggleClearBtn();
});
