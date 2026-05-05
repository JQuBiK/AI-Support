<?php
defined('B_PROLOG_INCLUDED') or die();
?>
<div class="conv-wrap">

    <div class="conv-filters">
        <div class="conv-filters-row">
            <div class="conv-filter-group">
                <label class="conv-label">Менеджер</label>
                <div class="autocomplete-wrap">
                    <input type="text" id="conv-manager-input" class="autocomplete-input filter-input" placeholder="Выберите менеджера" autocomplete="off">
                    <input type="hidden" id="conv-manager-id">
                    <div class="autocomplete-list" id="conv-manager-list"></div>
                </div>
            </div>
            <div class="conv-filter-group">
                <label class="conv-label">Период</label>
                <div class="conv-date-row">
                    <input type="date" id="conv-date-from" class="conv-input"
                           value="<?= date('Y-m-d', strtotime('-30 days')) ?>">
                    <span class="conv-date-sep">—</span>
                    <input type="date" id="conv-date-to" class="conv-input"
                           value="<?= date('Y-m-d') ?>">
                </div>
            </div>
            <div class="conv-filter-group">
                <label class="conv-label">Язык перевода</label>
                <select id="conv-lang" class="conv-select">
                    <option value="english">Английский</option>
                    <option value="russian">Русский</option>
                    <option value="arabic">Арабский</option>
                </select>
            </div>
            <div class="conv-filter-group conv-filter-group--btn">
                <button id="conv-load-btn" class="conv-btn conv-btn--primary">Загрузить</button>
            </div>
        </div>
    </div>

    <div class="conv-body">
        <div class="conv-list-panel">
            <div id="conv-list-placeholder" class="conv-placeholder">
                Выберите менеджера и нажмите «Загрузить»
            </div>
            <div id="conv-list" class="conv-list" style="display:none;"></div>
        </div>

        <div class="conv-detail-panel">
            <div id="conv-detail-placeholder" class="conv-placeholder">
                Выберите переписку из списка слева
            </div>
            <div id="conv-detail" style="display:none;">

                <div class="conv-dialog" id="conv-dialog"></div>

                <div id="conv-attachments-block" style="display:none;">
                    <div class="conv-attachments-header">ВЛОЖЕНИЯ</div>
                    <div id="conv-attachments-list" class="conv-attachments-list"></div>
                    <button id="conv-analyze-attach-btn" class="conv-btn conv-btn--secondary">
                        Анализировать вложения
                    </button>
                    <div id="conv-attach-result"></div>
                </div>

                <div class="conv-analyze-box">
                    <textarea id="conv-context" class="conv-textarea"
                              placeholder="Дополнительный контекст для GPT (необязательно)..."></textarea>
                    <button id="conv-analyze-btn" class="conv-btn conv-btn--primary">
                        Анализировать и получить совет
                    </button>
                </div>

                <div id="conv-gpt-result" style="display:none;">
                    <div class="conv-gpt-label">АНАЛИЗ И РЕКОМЕНДАЦИИ</div>
                    <div id="conv-gpt-summary" class="conv-gpt-text"></div>
                    <div id="conv-gpt-answer-block" style="display:none;">
                        <div class="conv-gpt-answer-label">РЕКОМЕНДУЕМЫЙ ОТВЕТ</div>
                        <div id="conv-gpt-answer" class="conv-gpt-answer"></div>
                        <button id="conv-use-answer-btn" class="conv-btn conv-btn--use">
                            Использовать как основу ↓
                        </button>
                    </div>
                </div>

                <div class="conv-compose-box">
                    <div class="conv-compose-label">СОСТАВИТЬ ОТВЕТ</div>
                    <textarea id="conv-compose-text" class="conv-textarea"
                              placeholder="Напишите текст для перевода..."></textarea>
                    <div class="conv-compose-actions">
                        <select id="conv-compose-lang" class="conv-select conv-select--sm">
                            <option value="english">Английский</option>
                            <option value="russian">Русский</option>
                            <option value="arabic">Арабский</option>
                        </select>
                        <button id="conv-translate-compose-btn" class="conv-btn conv-btn--secondary">
                            Перевести
                        </button>
                    </div>
                    <div id="conv-compose-result" style="display:none;">
                        <div class="conv-compose-translated" id="conv-compose-translated"></div>
                        <button id="conv-copy-btn" class="conv-btn conv-btn--copy">
                            Скопировать
                        </button>
                    </div>
                </div>

            </div>
        </div>
    </div>

</div>

<script>
(function($) {
    var APP_URL = '/local/tools/ai_support';
    var selectedActivityId = null;
    var allManagers = [];

    //Загрузка списка менеджеров для автокомплита
    function loadManagers() {
        $.get(APP_URL + '/ajax.php', { action: 'getManagers' }, function(res) {
            if (res.users) allManagers = res.users;
        });
    }

    //Фильтрация и отображение выпадающего списка менеджеров
    function renderManagerList(query) {
        var q = query.toLowerCase();
        var filtered = allManagers.filter(function(u) {
            return u.name.toLowerCase().indexOf(q) !== -1;
        });

        $('#conv-manager-list').empty();
        if (!filtered.length) { $('#conv-manager-list').hide(); return; }

        filtered.forEach(function(u) {
            var highlighted = u.name.replace(new RegExp('(' + q + ')', 'gi'), '<mark>$1</mark>');
            var item = $('<div class="autocomplete-item"></div>').html(highlighted);
            item.on('click', function() {
                $('#conv-manager-input').val(u.name);
                $('#conv-manager-id').val(u.id);
                $('#conv-manager-list').hide();
            });
            $('#conv-manager-list').append(item);
        });

        $('#conv-manager-list').show();
    }

    $('#conv-manager-input').on('input', function() {
        $('#conv-manager-id').val('');
        renderManagerList($(this).val());
    }).on('focus', function() {
        if ($(this).val() === '') renderManagerList('');
    });

    $(document).on('click', function(e) {
        if (!$(e.target).closest('.autocomplete-wrap').length) {
            $('#conv-manager-list').hide();
        }
    });

    //Загрузка активностей менеджера
    function loadActivities() {
        var userId   = $('#conv-manager-id').val();
        var dateFrom = $('#conv-date-from').val();
        var dateTo   = $('#conv-date-to').val();

        if (!userId) { alert('Выберите менеджера из списка'); return; }

        $('#conv-list-placeholder').text('Загрузка...').show();
        $('#conv-list').hide();
        $('#conv-detail-placeholder').show();
        $('#conv-detail').hide();

        $.post(APP_URL + '/ajax.php', {
            action:    'getConversationActivities',
            user_id:   userId,
            date_from: dateFrom,
            date_to:   dateTo
        }, function(res) {
            if (res.error) { $('#conv-list-placeholder').text(res.error); return; }
            if (!res.activities || res.activities.length === 0) {
                $('#conv-list-placeholder').text('Нет активностей за выбранный период');
                return;
            }
            renderActivityList(res.activities);
        }).fail(function() {
            $('#conv-list-placeholder').text('Ошибка загрузки');
        });
    }

    //Рендер списка активностей
    function renderActivityList(activities) {
        var $list = $('#conv-list').empty();

        $.each(activities, function(i, act) {
            var typeLabel = act.type === 'chat'
                ? '<span class="conv-badge conv-badge--chat">Chat</span>'
                : '<span class="conv-badge conv-badge--email">Email</span>';

            var attachBadge = act.attach_count > 0
                ? '<span class="conv-badge conv-badge--attach">' + act.attach_count + ' файл(а)</span>'
                : '';

            var $item = $('<div class="conv-item" data-id="' + act.id + '">' +
                '<div class="conv-item-header">' +
                    typeLabel + attachBadge +
                    '<span class="conv-item-date">' + act.date + '</span>' +
                '</div>' +
                '<div class="conv-item-subject">' + act.subject + '</div>' +
                '<div class="conv-item-preview">' + (act.preview || '—') + '</div>' +
                '<div class="conv-item-owner">' + act.owner_type + ' #' + act.owner_id + '</div>' +
            '</div>');

            $item.on('click', function() {
                $('.conv-item').removeClass('conv-item--active');
                $item.addClass('conv-item--active');
                loadConversation(act.id);
            });

            $list.append($item);
        });

        $('#conv-list-placeholder').hide();
        $list.show();
    }

    //Загрузка и отображение переписки
    function loadConversation(activityId) {
        selectedActivityId = activityId;
        $('#conv-detail-placeholder').hide();
        $('#conv-detail').show();
        $('#conv-dialog').html('<div class="conv-loading">Загрузка переписки...</div>');
        $('#conv-gpt-result').hide();
        $('#conv-gpt-answer-block').hide();
        $('#conv-attachments-block').hide();
        $('#conv-attach-result').empty();
        $('#conv-context').val('');
        $('#conv-compose-text').val('');
        $('#conv-compose-result').hide();

        $.post(APP_URL + '/ajax.php', {
            action:      'analyzeConversation',
            activity_id: activityId,
            context:     ''
        }, function(res) {
            if (res.error) {
                $('#conv-dialog').html('<div class="conv-error">' + res.error + '</div>');
                return;
            }
            renderDialog(res.conversation);
            renderAttachments(res.conversation.attachments);
            renderGptResult(res.gpt_summary);
            translateClientMessages();
        }).fail(function() {
            $('#conv-dialog').html('<div class="conv-error">Ошибка загрузки переписки</div>');
        });
    }

    //Перевод всех сообщений клиента автоматически
    function translateClientMessages() {
        var lang = $('#conv-lang').val();

        $('.conv-msg--client, .conv-msg--unknown').each(function() {
            var $msg  = $(this);
            var text  = $msg.find('.conv-msg-text').text();
            var $tran = $msg.find('.conv-msg-translation');

            if (!text.trim()) return;

            if ($tran.length) {
                $tran.html('<span class="conv-translation-loading">Перевод...</span>');
            } else {
                $msg.append('<div class="conv-msg-translation"><span class="conv-translation-loading">Перевод...</span></div>');
                $tran = $msg.find('.conv-msg-translation');
            }

            $.post(APP_URL + '/ajax.php', {
                action:   'translateMessage',
                text:     text,
                language: lang,
            }, function(res) {
                if (res.translation) {
                    $tran.html('<span class="conv-translation-label">Перевод:</span> ' + res.translation);
                } else {
                    $tran.hide();
                }
            });
        });
    }

    //При смене языка перевода — переводим заново
    $('#conv-lang').on('change', function() {
        if (selectedActivityId) translateClientMessages();
    });

    //Рендер диалога
    function renderDialog(conversation) {
        var $dialog = $('#conv-dialog').empty();

        if (!conversation.messages || conversation.messages.length === 0) {
            $dialog.html('<div class="conv-no-messages">Нет сообщений</div>');
            return;
        }

        var roleMap = { manager: 'Менеджер', client: 'Клиент', unknown: 'Участник' };
        var clsMap  = {
            manager: 'conv-msg conv-msg--manager',
            client:  'conv-msg conv-msg--client',
            unknown: 'conv-msg conv-msg--unknown'
        };

        $.each(conversation.messages, function(i, msg) {
            var cls  = clsMap[msg.role]  || 'conv-msg conv-msg--unknown';
            var who  = roleMap[msg.role] || 'Участник';
            var date = msg.date ? '<span class="conv-msg-date">' + msg.date + '</span>' : '';
            var from = msg.from ? '<div class="conv-msg-from-line">От: ' + msg.from + '</div>' : '';
            var text = msg.text.replace(/\n/g, '<br>');

            $dialog.append(
                '<div class="' + cls + '">' +
                    '<div class="conv-msg-meta">' + who + date + '</div>' +
                    from +
                    '<div class="conv-msg-text">' + text + '</div>' +
                '</div>'
            );
        });
    }

    //Рендер блока вложений
    function renderAttachments(attachments) {
        if (!attachments || attachments.length === 0) {
            $('#conv-attachments-block').hide();
            return;
        }

        var $list = $('#conv-attachments-list').empty();

        $.each(attachments, function(i, att) {
            var icon = att.is_image ? '🖼' : (att.is_pdf ? '📄' : '📎');
            var size = Math.round(att.size / 1024) + ' KB';

            $list.append(
                '<div class="conv-attach-item">' +
                    '<span class="conv-attach-icon">' + icon + '</span>' +
                    '<a href="' + att.url + '" target="_blank" class="conv-attach-name">' + att.name + '</a>' +
                    '<span class="conv-attach-size">' + size + '</span>' +
                '</div>'
            );
        });

        $('#conv-attachments-block').show();
    }

    //Анализ вложений
    $('#conv-analyze-attach-btn').on('click', function() {
        if (!selectedActivityId) return;

        var context = $('#conv-context').val();
        $(this).text('Анализирую вложения...').prop('disabled', true);
        $('#conv-attach-result').html('<div class="conv-loading">Анализирую файлы...</div>');

        $.post(APP_URL + '/ajax.php', {
            action:      'analyzeAttachments',
            activity_id: selectedActivityId,
            context:     context
        }, function(res) {
            $('#conv-analyze-attach-btn').text('Анализировать вложения').prop('disabled', false);

            if (res.error) {
                $('#conv-attach-result').html('<div class="conv-error">' + res.error + '</div>');
                return;
            }

            var html = '';
            $.each(res.results, function(i, r) {
                html += '<div class="conv-attach-result-item">';
                html += '<div class="conv-attach-result-name">📎 ' + r.name + '</div>';
                html += '<div class="conv-attach-result-gpt">' + r.gpt.replace(/\n/g, '<br>') + '</div>';
                html += '</div>';
            });

            $('#conv-attach-result').html(html);
        }).fail(function() {
            $('#conv-analyze-attach-btn').text('Анализировать вложения').prop('disabled', false);
            $('#conv-attach-result').html('<div class="conv-error">Ошибка запроса</div>');
        });
    });

    //Рендер GPT результата — разбиваем на резюме и рекомендуемый ответ
    function renderGptResult(text) {
        if (!text) return;

        // Пытаемся выделить рекомендуемый ответ
        var summaryText = text;
        var answerText  = '';

        // Ищем блок с рекомендуемым ответом
        var patterns = [
            /3\)\s*Рекомендуемый ответ[^:]*:\s*([\s\S]+)$/i,
            /Рекомендуемый ответ[^:]*:\s*([\s\S]+)$/i,
            /3\)\s*Recommended[^:]*:\s*([\s\S]+)$/i,
        ];

        for (var i = 0; i < patterns.length; i++) {
            var match = text.match(patterns[i]);
            if (match) {
                summaryText = text.substring(0, text.indexOf(match[0])).trim();
                answerText  = match[1].trim();
                break;
            }
        }

        $('#conv-gpt-summary').html(summaryText.replace(/\n/g, '<br>'));

        if (answerText) {
            $('#conv-gpt-answer').text(answerText);
            $('#conv-gpt-answer-block').show();
        } else {
            $('#conv-gpt-answer-block').hide();
        }

        $('#conv-gpt-result').show();
    }

    //Использовать рекомендуемый ответ как основу
    $('#conv-use-answer-btn').on('click', function() {
        var answer = $('#conv-gpt-answer').text();
        $('#conv-compose-text').val(answer);
        $('#conv-compose-box')[0].scrollIntoView({ behavior: 'smooth' });
        $('#conv-compose-text').focus();
    });

    //Повторный анализ с контекстом
    $('#conv-analyze-btn').on('click', function() {
        if (!selectedActivityId) return;

        var context = $('#conv-context').val();
        $(this).text('Анализирую...').prop('disabled', true);
        $('#conv-gpt-result').hide();

        $.post(APP_URL + '/ajax.php', {
            action:      'analyzeConversation',
            activity_id: selectedActivityId,
            context:     context
        }, function(res) {
            $('#conv-analyze-btn').text('Анализировать и получить совет').prop('disabled', false);
            if (res.error) { alert(res.error); return; }
            renderGptResult(res.gpt_summary);
        }).fail(function() {
            $('#conv-analyze-btn').text('Анализировать и получить совет').prop('disabled', false);
            alert('Ошибка запроса');
        });
    });

    //Перевод исходящего сообщения
    $('#conv-translate-compose-btn').on('click', function() {
        var text = $('#conv-compose-text').val().trim();
        var lang = $('#conv-compose-lang').val();

        if (!text) { alert('Введите текст для перевода'); return; }

        $(this).text('Перевожу...').prop('disabled', true);
        $('#conv-compose-result').hide();

        $.post(APP_URL + '/ajax.php', {
            action:   'translateMessage',
            text:     text,
            language: lang,
        }, function(res) {
            $('#conv-translate-compose-btn').text('Перевести').prop('disabled', false);
            if (res.error || !res.translation) { alert('Ошибка перевода'); return; }
            $('#conv-compose-translated').text(res.translation);
            $('#conv-compose-result').show();
        }).fail(function() {
            $('#conv-translate-compose-btn').text('Перевести').prop('disabled', false);
            alert('Ошибка запроса');
        });
    });

    //Копирование переведённого текста
    $('#conv-copy-btn').on('click', function() {
        var text = $('#conv-compose-translated').text();
        navigator.clipboard.writeText(text).then(function() {
            $('#conv-copy-btn').text('Скопировано!');
            setTimeout(function() { $('#conv-copy-btn').text('Скопировать'); }, 2000);
        });
    });

    $('#conv-load-btn').on('click', loadActivities);
    loadManagers();

})(jQuery);
</script>