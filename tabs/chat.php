<div class="chat-container">

    <div id="chat_messages" class="chat-messages">
        <div class="chat-message assistant">
            Привет! Я AI-ассистент для работы с вашим Bitrix24. Задайте вопрос по лидам, сделкам, менеджерам или активностям.
        </div>
    </div>

    <div class="chat-input-wrap">
        <textarea
            id="chat_input"
            class="chat-input"
            placeholder="Например: сколько лидов за последние 30 дней?"
            rows="2"
        ></textarea>
        <button id="chat_send_btn" class="btn-primary">Отправить</button>
    </div>

    <div id="chat_loader" style="display:none;" class="loader-wrap">
        <div class="loader"></div>
        <span>Думаю...</span>
    </div>

</div>

<script>
(function($){

    let chatHistory = [];

    function sendMessage() {
        const message = $('#chat_input').val().trim();
        if (!message) return;

        appendMessage('user', message);
        $('#chat_input').val('');
        $('#chat_loader').show();
        $('#chat_send_btn').prop('disabled', true);

        chatHistory.push({ role: 'user', content: message });

        $.post(APP_URL + '/ajax.php', {
            action:  'chat',
            message: message,
            history: JSON.stringify(chatHistory.slice(-10)),
        }, function(res) {
            $('#chat_loader').hide();
            $('#chat_send_btn').prop('disabled', false);

            if (res.error) {
                appendMessage('assistant', 'Ошибка: ' + res.error);
                return;
            }

            appendMessage('assistant', res.reply);
            chatHistory.push({ role: 'assistant', content: res.reply });

        }).fail(function() {
            $('#chat_loader').hide();
            $('#chat_send_btn').prop('disabled', false);
            appendMessage('assistant', 'Ошибка соединения. Попробуйте ещё раз.');
        });
    }

    function appendMessage(role, text) {
        const cls  = role === 'user' ? 'user' : 'assistant';
        const wrap = $('<div>').addClass('chat-message ' + cls).text(text);
        $('#chat_messages').append(wrap);
        $('#chat_messages').scrollTop($('#chat_messages')[0].scrollHeight);
    }

    $('#chat_send_btn').on('click', function() {
        sendMessage();
    });

    $('#chat_input').on('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            sendMessage();
        }
    });

})(jQuery);
</script>