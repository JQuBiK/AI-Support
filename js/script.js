(function($){

    const TABS = {
        dashboard: 'Дашборд',
        analytics: 'Аналитика',
        chat:      'AI Чат',
        conversation: 'Переписка',
        documents: 'Документы',
    };

    function loadTab(tab) {
        if (!TABS[tab]) return;

        $('.ai-menu-btn').removeClass('active');
        $('.ai-menu-btn[data-tab="' + tab + '"]').addClass('active');
        $('#ai-page-title').text(TABS[tab]);

        $('#ai-work-area').empty();

        $.get(APP_URL + '/ajax.php', {
            action: 'loadTab',
            tab:    tab,
        }, function(html) {
            $('#ai-work-area').html(html);
            resizeWindow();
        }).fail(function() {
            $('#ai-work-area').html('<div class="error-text">Ошибка загрузки.</div>');
        });
    }

    function resizeWindow() {
        window.scrollTo(0, 0);
    }

    $(document).ready(function() {
        loadTab('dashboard');

        $('html').on('click', '.ai-menu-btn', function(e) {
            e.preventDefault();
            const tab = $(this).data('tab');
            loadTab(tab);
        });
    });

})(jQuery);