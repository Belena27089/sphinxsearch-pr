{*
  modules/sphinxsearch/views/templates/hook/searchbar.tpl
  Совместимость:
  - сохраняем id/классы, которые использует твой ajax-search.js
  - добавляем классы ThemeVolty, чтобы выглядело как старый поиск
  - НЕ вставляем больших SVG, которые могут раздуваться на весь экран
*}

<div
  id="search_widget"
  class="search-widget tvcmsheader-search"
  data-search-controller-url="{$ajax_url|escape:'html':'UTF-8'}"
>
  <div class="tvsearch-top-wrapper">
    <div class="tvsearch-header-display-wrappper tvsearch-header-display-full">

      <form
        method="get"
        action="{$search_link|escape:'html':'UTF-8'}"
        class="search_story"
      >
        <input type="hidden" name="controller" value="search" />

        <div class="tvheader-top-search">
          <div class="tvheader-top-search-wrapper-info-box">

            {* ВАЖНО: id и name те же, + классы темы, + старый class field *}
            <input
              id="search_query_top"
              type="text"
              name="s"
              value="{$search_string|default:''|escape:'html':'UTF-8'}"
              placeholder="Введите поисковый запрос..."
              aria-label="{l s='Search' d='Shop.Theme.Catalog'}"
              class="tvcmssearch-words field"
              autocomplete="off"
            />
			{* Крестик очистки (появляется когда есть текст) *}
<button
  type="button"
  class="tvsearch-clear-btn"
  aria-label="Очистить поиск"
  title="Очистить"
  style="display:none;"
>
  &times;
</button>

            {* ВАЖНО: контейнер выдачи рядом с input (как ожидает JS) *}
            <div id="ajax-search-results" class="ajax-search-dropdown" style="display:none;"></div>

          </div>
        </div>

        <div class="tvheader-top-search-wrapper">
          <button
            id="search_submit_btn"
            type="submit"
            class="tvheader-search-btn btn-gray"
            aria-label="{l s='Search' d='Shop.Theme.Catalog'}"
          >
            {*
              Маленькая иконка (фиксированные размеры), чтобы НИЧЕГО не растягивалось
            *}
            <svg width="20" height="20" viewBox="0 0 20 20" fill="none"
                 xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
              <path d="M19.7266 17.293L15.832 13.3984C15.6563 13.2227 15.418 13.125 15.168 13.125H14.5313C15.6094 11.7461 16.25 10.0117 16.25 8.125C16.25 3.63672 12.6133 0 8.125 0C3.63672 0 0 3.63672 0 8.125C0 12.6133 3.63672 16.25 8.125 16.25C10.0117 16.25 11.7461 15.6094 13.125 14.5312V15.168C13.125 15.418 13.2227 15.6562 13.3984 15.832L17.293 19.7266C17.6602 20.0938 18.2539 20.0938 18.6172 19.7266L19.7227 18.6211C20.0898 18.2539 20.0898 17.6602 19.7266 17.293ZM8.125 13.125C5.36328 13.125 3.125 10.8906 3.125 8.125C3.125 5.36328 5.35938 3.125 8.125 3.125C10.8867 3.125 13.125 5.35938 13.125 8.125C13.125 10.8867 10.8906 13.125 8.125 13.125Z"
                    fill="white"/>
            </svg>
          </button>
        </div>

      </form>

    </div>
  </div>
</div>
