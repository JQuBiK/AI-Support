<?php
defined('B_PROLOG_INCLUDED') or die();
?>
<div class="docs-wrap">

    <div class="docs-filters">
        <div class="docs-filters-row">
            <div class="docs-filter-group">
                <label class="docs-label">Тип</label>
                <select id="docs-type" class="docs-select">
                    <option value="deal">Сделка</option>
                    <option value="lead">Лид</option>
                    <option value="contact">Контакт</option>
                    <option value="company">Компания</option>
                </select>
            </div>
            <div class="docs-filter-group docs-filter-group--search">
                <label class="docs-label">Поиск по названию или ID</label>
                <div class="autocomplete-wrap">
                    <input type="text" id="docs-search-input" class="autocomplete-input filter-input"
                           placeholder="Введите название или ID..." autocomplete="off">
                    <input type="hidden" id="docs-entity-id">
                    <input type="hidden" id="docs-entity-type">
                    <div class="autocomplete-list" id="docs-search-list"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="docs-body">
        <div id="docs-placeholder" class="docs-placeholder">
            Выберите сущность для анализа документов
        </div>

        <div id="docs-content" style="display:none;">

            <div class="docs-entity-header" id="docs-entity-header"></div>

            <div id="docs-files-block">
                <div class="docs-section-title">ФАЙЛЫ</div>
                <div id="docs-files-list" class="docs-files-list"></div>
            </div>

            <div class="docs-analyze-box">
                <label class="docs-label">Запрос к GPT</label>
                <textarea id="docs-user-request" class="docs-textarea"
                          placeholder="Например: проверь что это паспорт и укажи ФИО и номер документа. Или: соответствует ли это коммерческое предложение стандартам компании?"></textarea>
                <button id="docs-analyze-btn" class="docs-btn docs-btn--primary">
                    Анализировать документы
                </button>
            </div>

            <div id="docs-result" style="display:none;">
                <div class="docs-section-title">РЕЗУЛЬТАТ АНАЛИЗА</div>
                <div id="docs-result-content"></div>
            </div>

        </div>
    </div>

</div>

<script>
(function($) {
    //Инициализация вкладки документов
    var APP_URL = '/local/tools/ai_support';
    var searchTimer = null;

    //Поиск сущностей с задержкой
    $('#docs-search-input').on('input', function() {
        $('#docs-entity-id').val('');
        $('#docs-entity-type').val('');

        var query = $(this).val().trim();
        if (query.length < 1) {
            $('#docs-search-list').hide().empty();
            return;
        }

        clearTimeout(searchTimer);
        searchTimer = setTimeout(function() {
            searchEntities(query);
        }, 300);
    }).on('focus', function() {
        var query = $(this).val().trim();
        if (query.length >= 1) searchEntities(query);
    });

    //Закрытие списка при клике вне
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.autocomplete-wrap').length) {
            $('#docs-search-list').hide();
        }
    });

    //При смене типа сбрасываем поиск
    $('#docs-type').on('change', function() {
        $('#docs-search-input').val('');
        $('#docs-entity-id').val('');
        $('#docs-entity-type').val('');
        $('#docs-search-list').hide().empty();
        $('#docs-content').hide();
        $('#docs-placeholder').show();
    });

    //Поиск сущностей через AJAX
    function searchEntities(query) {
        var type = $('#docs-type').val();

        $.post(APP_URL + '/ajax.php', {
            action: 'searchEntities',
            type:   type,
            query:  query,
        }, function(res) {
            renderSearchList(res.items || []);
        });
    }

    //Рендер списка результатов поиска
    function renderSearchList(items) {
        var $list = $('#docs-search-list').empty();

        if (!items.length) {
            $list.hide();
            return;
        }

        var query = $('#docs-search-input').val().toLowerCase();

        $.each(items, function(i, item) {
            var highlighted = item.title.replace(
                new RegExp('(' + query + ')', 'gi'),
                '<mark>$1</mark>'
            );
            var $item = $(
                '<div class="autocomplete-item">' +
                    '<span class="docs-search-label">' + item.label + ' #' + item.id + '</span> ' +
                    highlighted +
                '</div>'
            );
            $item.on('click', function() {
                $('#docs-search-input').val(item.title);
                $('#docs-entity-id').val(item.id);
                $('#docs-entity-type').val(item.type);
                $list.hide();
                loadEntityFiles(item.type, item.id);
            });
            $list.append($item);
        });

        $list.show();
    }

    //Загрузка файлов сущности
    function loadEntityFiles(type, id) {
        $('#docs-placeholder').hide();
        $('#docs-content').show();
        $('#docs-entity-header').html('<div class="docs-loading">Загрузка...</div>');
        $('#docs-files-list').empty();
        $('#docs-result').hide();
        $('#docs-user-request').val('');

        $.post(APP_URL + '/ajax.php', {
            action: 'getEntityFiles',
            type:   type,
            id:     id,
        }, function(res) {
            if (res.error) {
                $('#docs-entity-header').html('<div class="docs-error">' + res.error + '</div>');
                return;
            }
            renderEntityHeader(res.entity);
            renderFilesList(res.files || []);
        }).fail(function() {
            $('#docs-entity-header').html('<div class="docs-error">Ошибка загрузки</div>');
        });
    }

    //Рендер заголовка сущности
    function renderEntityHeader(entity) {
        var html =
            '<div class="docs-entity-info">' +
                '<span class="docs-entity-label">' + entity.label + '</span>' +
                '<a href="' + entity.url + '" target="_blank" class="docs-entity-title">' +
                    entity.title +
                    ' <span class="docs-entity-link-icon">↗</span>' +
                '</a>' +
                '<span class="docs-entity-id">#' + entity.id + '</span>' +
            '</div>';
        $('#docs-entity-header').html(html);
    }

    //Рендер списка файлов
    function renderFilesList(files) {
        var $list = $('#docs-files-list').empty();

        if (!files.length) {
            $list.html('<div class="docs-no-files">Файловые поля не заполнены</div>');
            $('#docs-analyze-btn').prop('disabled', true);
            return;
        }

        $('#docs-analyze-btn').prop('disabled', false);

        $.each(files, function(i, file) {
            var ext  = file.ext || '';
            var icon = '📎';
            if (['jpg','jpeg','png','gif','webp'].indexOf(ext) !== -1) icon = '🖼';
            else if (ext === 'pdf')  icon = '📄';
            else if (ext === 'docx') icon = '📝';
            else if (ext === 'xlsx' || ext === 'xls') icon = '📊';

            var size   = Math.round(file.size / 1024) + ' KB';
            var exists = file.exists
                ? '<span class="docs-file-exists docs-file-exists--yes">✓</span>'
                : '<span class="docs-file-exists docs-file-exists--no">✗ файл удалён</span>';

            $list.append(
                '<div class="docs-file-item">' +
                    '<span class="docs-file-icon">' + icon + '</span>' +
                    '<a href="' + file.url + '" target="_blank" class="docs-file-name">' + file.name + '</a>' +
                    '<span class="docs-file-size">' + size + '</span>' +
                    exists +
                '</div>'
            );
        });
    }

    //Анализ документов
    $('#docs-analyze-btn').on('click', function() {
        var type        = $('#docs-entity-type').val();
        var id          = $('#docs-entity-id').val();
        var userRequest = $('#docs-user-request').val();

        if (!type || !id) {
            alert('Выберите сущность из списка');
            return;
        }

        $(this).text('Анализирую...').prop('disabled', true);
        $('#docs-result').hide();
        $('#docs-result-content').empty();

        $.post(APP_URL + '/ajax.php', {
            action:       'analyzeEntityFiles',
            type:         type,
            id:           id,
            user_request: userRequest,
        }, function(res) {
            $('#docs-analyze-btn').text('Анализировать документы').prop('disabled', false);

            if (res.error) {
                alert(res.error);
                return;
            }

            renderAnalysisResult(res.results);
        }).fail(function() {
            $('#docs-analyze-btn').text('Анализировать документы').prop('disabled', false);
            alert('Ошибка запроса');
        });
    });

    //Рендер результата анализа
    function renderAnalysisResult(results) {
        var $content = $('#docs-result-content').empty();

        $.each(results, function(i, r) {
            var ext  = r.ext || '';
            var icon = '📎';
            if (['jpg','jpeg','png','gif','webp'].indexOf(ext) !== -1) icon = '🖼';
            else if (ext === 'pdf')  icon = '📄';
            else if (ext === 'docx') icon = '📝';
            else if (ext === 'xlsx' || ext === 'xls') icon = '📊';

            var gptText = r.gpt
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/\n/g, '<br>');

            $content.append(
                '<div class="docs-result-item">' +
                    '<div class="docs-result-file">' +
                        icon + ' ' +
                        '<a href="' + r.url + '" target="_blank" class="docs-file-name">' + r.name + '</a>' +
                    '</div>' +
                    '<div class="docs-result-gpt">' + gptText + '</div>' +
                '</div>'
            );
        });

        $('#docs-result').show();
    }

})(jQuery);
</script>