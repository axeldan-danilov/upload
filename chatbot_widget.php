<?php
/**
 * Единый виджет: Помощник (бот) + Мессенджер (переписка с админом)
 * Подключается на всех страницах сайта
 * Поддержка новых полей: educational_institution, teacher
 */
$has_auth = (isset($user_id) && $user_id > 0);
?>
<div id="messenger-widget">
    <button id="messenger-toggle" class="messenger-toggle" title="Помощник конкурса">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
        </svg>
        <span id="messenger-badge" class="messenger-badge" style="display:none;">0</span>
    </button>

    <div id="messenger-window" class="messenger-window" style="display: none;">
        <div class="messenger-header">
            <div class="messenger-tabs">
                <button class="tab-btn active" data-tab="bot">🤖 Помощник</button>
                <?php if ($has_auth): ?>
                <button class="tab-btn" data-tab="chat">💬 Сообщения</button>
                <?php endif; ?>
            </div>
            <button id="messenger-close" class="messenger-close">✕</button>
        </div>

        <!-- РЕЖИМ БОТА -->
        <div id="tab-bot" class="tab-content active">
            <div id="bot-messages" class="messenger-messages">
                <div class="messenger-message bot">
                    <div class="message-content">
                        Здравствуйте! 👋 Я помогу вам с вопросами по конкурсу «Планета Web».<br><br>
                        Что вас интересует?
                    </div>
                </div>
                <div class="quick-questions">
                    <button class="quick-btn" data-question="Какие есть номинации?">📋 Номинации</button>
                    <button class="quick-btn" data-question="Как загрузить файлы?">📤 Загрузка файлов</button>
                    <button class="quick-btn" data-question="У меня ошибка при загрузке работы, не получается">🆘 Ошибка загрузки</button>
                    <button class="quick-btn" data-question="Какие требования к сайту?">🌐 Требования к сайту</button>
                    <button class="quick-btn" data-question="Как получить сертификат?">🏆 Сертификат</button>
                    <button class="quick-btn" data-action="switch_to_admin">📩 Написать администратору</button>
                </div>
            </div>
            <div class="messenger-input-area">
                <input type="text" id="bot-input" class="messenger-input" placeholder="Задайте вопрос..." autocomplete="off">
                <button id="bot-send" class="messenger-send">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="22" y1="2" x2="11" y2="13"/>
                        <polygon points="22 2 15 22 11 13 2 9 22 2"/>
                    </svg>
                </button>
            </div>
        </div>

        <!-- РЕЖИМ ПЕРЕПИСКИ С АДМИНОМ -->
        <?php if ($has_auth): ?>
        <div id="tab-chat" class="tab-content">
            <div id="chat-messages" class="messenger-messages">
                <div class="messenger-message bot">
                    <div class="message-content">Загрузка сообщений...</div>
                </div>
            </div>
            <div class="messenger-input-area">
                <input type="text" id="chat-input" class="messenger-input" placeholder="Написать администратору..." autocomplete="off">
                <button id="chat-send" class="messenger-send">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="22" y1="2" x2="11" y2="13"/>
                        <polygon points="22 2 15 22 11 13 2 9 22 2"/>
                    </svg>
                </button>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<style>
#messenger-widget { position: fixed; bottom: 20px; right: 20px; z-index: 9999; font-family: 'Segoe UI', Tahoma, sans-serif; }
.messenger-toggle { width: 60px; height: 60px; border-radius: 50%; background: linear-gradient(135deg,#667eea,#764ba2); border: none; color: #fff; cursor: pointer; box-shadow: 0 4px 15px rgba(102,126,234,.4); display: flex; align-items: center; justify-content: center; transition: all .3s; position: relative; }
.messenger-toggle:hover { transform: scale(1.1); }
.messenger-badge { position: absolute; top: -5px; right: -5px; background: #dc3545; color: #fff; min-width: 24px; height: 24px; border-radius: 12px; font-size: 12px; font-weight: bold; display: flex; align-items: center; justify-content: center; border: 2px solid #fff; padding: 0 6px; }
.messenger-window { position: absolute; bottom: 80px; right: 0; width: 380px; height: 520px; background: #fff; border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,.2); display: flex; flex-direction: column; overflow: hidden; animation: slideUp .3s ease; }
@keyframes slideUp { from { opacity: 0; transform: translateY(20px);} to { opacity: 1; transform: translateY(0);} }
.messenger-header { background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; padding: 10px 15px; display: flex; justify-content: space-between; align-items: center; }
.messenger-tabs { display: flex; gap: 5px; flex: 1; }
.tab-btn { background: rgba(255,255,255,.15); border: none; color: #fff; padding: 6px 12px; border-radius: 20px; cursor: pointer; font-size: 13px; font-weight: 500; transition: all .2s; }
.tab-btn:hover { background: rgba(255,255,255,.3); }
.tab-btn.active { background: #fff; color: #667eea; font-weight: 600; }
.messenger-close { background: none; border: none; color: #fff; font-size: 24px; cursor: pointer; width: 30px; height: 30px; display: flex; align-items: center; justify-content: center; border-radius: 50%; }
.messenger-close:hover { background: rgba(255,255,255,.2); }
.tab-content { display: none; flex-direction: column; flex: 1; overflow: hidden; }
.tab-content.active { display: flex; }
.messenger-messages { flex: 1; overflow-y: auto; padding: 15px; display: flex; flex-direction: column; gap: 12px; background: #f8f9fa; }
.messenger-message { display: flex; max-width: 85%; }
.messenger-message.bot { align-self: flex-start; }
.messenger-message.user { align-self: flex-end; flex-direction: row-reverse; }
.messenger-message .message-content { padding: 12px 16px; border-radius: 16px; font-size: 14px; line-height: 1.5; white-space: pre-wrap; word-wrap: break-word; }
.messenger-message.bot .message-content { background: #fff; color: #333; border-bottom-left-radius: 4px; box-shadow: 0 2px 4px rgba(0,0,0,.05); }
.messenger-message.user .message-content { background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border-bottom-right-radius: 4px; }
.messenger-message .msg-time { font-size: 0.75em; opacity: 0.7; margin-top: 4px; display: block; }
.quick-questions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.quick-btn { background: #fff; border: 2px solid #667eea; color: #667eea; padding: 8px 12px; border-radius: 20px; font-size: 13px; cursor: pointer; transition: all .2s; font-weight: 500; }
.quick-btn:hover { background: #667eea; color: #fff; }
.messenger-input-area { display: flex; padding: 15px; border-top: 1px solid #e0e0e0; gap: 10px; background: #fff; }
.messenger-input { flex: 1; padding: 12px; border: 2px solid #e0e0e0; border-radius: 24px; font-size: 14px; outline: none; }
.messenger-input:focus { border-color: #667eea; }
.messenger-send { width: 44px; height: 44px; border-radius: 50%; background: linear-gradient(135deg,#667eea,#764ba2); border: none; color: #fff; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: transform .2s; }
.messenger-send:hover { transform: scale(1.1); }
.link-form-wrap { padding: 15px; background: #f8f9ff; border-radius: 10px; border: 1px solid #e0e7ff; width: 100%; box-sizing: border-box; }
.link-form-wrap label { display: block; margin-bottom: 8px; font-size: 13px; font-weight: 600; color: #4a5568; }
.link-form-wrap input[type="url"] { width: 100%; padding: 10px; border: 1px solid #d0d7e2; border-radius: 6px; font-size: 13px; box-sizing: border-box; }
.link-form-wrap .link-submit-btn { margin-top: 10px; width: 100%; background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border: none; padding: 11px; border-radius: 8px; cursor: pointer; font-size: 14px; font-weight: 600; }
.empty-chat { text-align: center; padding: 40px 20px; color: #666; }
@media (max-width: 768px) { .messenger-window { width: calc(100vw - 40px); height: 60vh; right: -10px; } }
</style>

<script>
(function() {
    const toggle = document.getElementById('messenger-toggle');
    const closeBtn = document.getElementById('messenger-close');
    const window_ = document.getElementById('messenger-window');
    const badge = document.getElementById('messenger-badge');
    const tabBtns = document.querySelectorAll('.tab-btn');
    const tabContents = document.querySelectorAll('.tab-content');

    // ===== Переключение вкладок =====
    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const tab = btn.dataset.tab;
            tabBtns.forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            tabContents.forEach(c => c.classList.remove('active'));
            document.getElementById('tab-' + tab).classList.add('active');
            if (tab === 'chat') loadChatMessages();
        });
    });

    toggle.addEventListener('click', () => {
        window_.style.display = window_.style.display === 'none' ? 'flex' : 'none';
        if (window_.style.display === 'flex') {
            if (badge.textContent !== '0' && badge.style.display !== 'none') {
                const chatTab = document.querySelector('[data-tab="chat"]');
                if (chatTab) chatTab.click();
            }
        }
    });
    closeBtn.addEventListener('click', () => { window_.style.display = 'none'; });

    // ===== БОТ =====
    const botMessages = document.getElementById('bot-messages');
    const botInput = document.getElementById('bot-input');
    const botSend = document.getElementById('bot-send');
    const IMG_EXT = ['jpg','jpeg','png','gif','svg','webp','bmp','ico'];

    function addBotMessage(text, sender) {
        const msgDiv = document.createElement('div');
        msgDiv.className = 'messenger-message ' + sender;
        const content = document.createElement('div');
        content.className = 'message-content';
        content.innerHTML = text;
        msgDiv.appendChild(content);
        botMessages.appendChild(msgDiv);
        botMessages.scrollTop = botMessages.scrollHeight;
        return msgDiv;
    }

    function addChatMessage(text, sender, time) {
        const container = document.getElementById('chat-messages');
        const msgDiv = document.createElement('div');
        msgDiv.className = 'messenger-message ' + sender;
        const content = document.createElement('div');
        content.className = 'message-content';
        content.textContent = text;
        if (time) {
            const t = document.createElement('span');
            t.className = 'msg-time';
            t.textContent = time;
            content.appendChild(t);
        }
        msgDiv.appendChild(content);
        container.appendChild(msgDiv);
        container.scrollTop = container.scrollHeight;
    }

    function readFileText(file) {
        return new Promise(res => {
            const r = new FileReader();
            r.onload = () => res(r.result);
            r.onerror = () => res(null);
            r.readAsText(file);
        });
    }
    function readFileDataURL(file) {
        return new Promise(res => {
            const r = new FileReader();
            r.onload = () => res(r.result);
            r.onerror = () => res(null);
            r.readAsDataURL(file);
        });
    }
    function getExt(name) { return (name.split('.').pop() || '').toLowerCase(); }

    async function collectFormData() {
        const nomination = (document.querySelector('input[name="nomination"]:checked') || {}).value || '';
        const participant_name = (document.getElementById('participant_name') || {}).value || '';
        const educational_institution = (document.getElementById('educational_institution') || {}).value || '';
        const teacher = (document.getElementById('teacher') || {}).value || '';
        const project_name = (document.getElementById('project_name') || {}).value || '';
        const description = (document.getElementById('description') || {}).value || '';
        const user_lvl = (document.getElementById('user_lvl') || {}).value || '';
        const constructor_url = (document.getElementById('constructor_url') || {}).value || '';

        let siteFiles = [], drawFiles = [], consFiles = [];
        try { if (typeof selectedFiles !== 'undefined') siteFiles = selectedFiles || []; } catch(e){}
        try { if (typeof drawingImagesList !== 'undefined') drawFiles = drawingImagesList || []; } catch(e){}
        try { if (typeof constructorImagesList !== 'undefined') consFiles = constructorImagesList || []; } catch(e){}

        let list = siteFiles;
        if (nomination === 'drawing') list = drawFiles;
        if (nomination === 'constructor') list = consFiles;

        const has_files = list.length > 0;
        const has_link = nomination === 'constructor' && constructor_url.trim() !== '';

        let index_html = null;
        if (nomination === 'site') {
            const idx = list.find(f => { const n = (f.name||'').toLowerCase(); return n==='index.html' || n.endsWith('/index.html'); });
            if (idx) index_html = await readFileText(idx);
        }

        let icon_base64 = null, icon_name = null;
        let iconFile = list.find(f => { const n=(f.name||'').toLowerCase(); return n.indexOf('/')===-1 && n.startsWith('ico.') && IMG_EXT.includes(getExt(n)); });
        if (!iconFile) iconFile = list.find(f => IMG_EXT.includes(getExt(f.name||'')));
        if (iconFile && iconFile.size <= 2*1024*1024) {
            icon_base64 = await readFileDataURL(iconFile);
            icon_name = (iconFile.name||'').split('/').pop();
        }

        return { nomination, participant_name, educational_institution, teacher, project_name, description, user_lvl,
                 constructor_url, has_files, has_link, index_html, icon_base64, icon_name };
    }

    function sendBotRequest(text, extra) {
        const typing = addBotMessage('Печатает...', 'bot');
        fetch('chatbot_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({ message: text, mode: 'bot' }, extra || {}))
        })
        .then(r => r.json())
        .then(data => {
            typing.remove();
            if (data.success) {
                addBotMessage(data.answer, 'bot');
                if (data.ask_link) showLinkForm(data.link_prompt || 'Введите ссылку:', data.nomination || '');
                if (data.switch_to_chat) {
                    const chatTab = document.querySelector('[data-tab="chat"]');
                    if (chatTab) chatTab.click();
                }
            } else {
                addBotMessage('Ошибка: ' + (data.error || ''), 'bot');
            }
        })
        .catch(() => { typing.remove(); addBotMessage('Не удалось подключиться к серверу.', 'bot'); });
    }

    function showLinkForm(prompt, nomination) {
        const wrap = document.createElement('div');
        wrap.className = 'messenger-message bot';
        wrap.innerHTML = '<div class="link-form-wrap"><label>'+prompt+'</label><input type="url" id="bot-link-input" placeholder="https://..."><button class="link-submit-btn" id="bot-link-submit">Отправить</button></div>';
        botMessages.appendChild(wrap);
        botMessages.scrollTop = botMessages.scrollHeight;
        document.getElementById('bot-link-submit').addEventListener('click', async () => {
            const link = document.getElementById('bot-link-input').value.trim();
            if (!link) { alert('Введите ссылку'); return; }
            addBotMessage(link, 'user');
            const fd = await collectFormData();
            sendBotRequest(link, { action: 'submit_link', nomination, form_data: fd });
        });
    }

    async function sendBotMessage() {
        const text = botInput.value.trim();
        if (!text) return;
        addBotMessage(text, 'user');
        botInput.value = '';
        const fd = await collectFormData();
        sendBotRequest(text, { form_data: fd });
    }

    document.querySelectorAll('.quick-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            if (btn.dataset.action === 'switch_to_admin') {
                const chatTab = document.querySelector('[data-tab="chat"]');
                if (chatTab) { chatTab.click(); }
                else { alert('Войдите в аккаунт, чтобы написать администратору'); }
                return;
            }
            botInput.value = btn.dataset.question;
            await sendBotMessage();
        });
    });
    botInput.addEventListener('keypress', e => { if (e.key === 'Enter') sendBotMessage(); });
    botSend.addEventListener('click', sendBotMessage);

    // ===== ПЕРЕПИСКА С АДМИНОМ =====
    const chatInput = document.getElementById('chat-input');
    const chatSend = document.getElementById('chat-send');

    function loadChatMessages() {
        const container = document.getElementById('chat-messages');
        container.innerHTML = '<div class="messenger-message bot"><div class="message-content">Загрузка...</div></div>';
        fetch('messenger_api.php?action=load')
        .then(r => r.json())
        .then(data => {
            container.innerHTML = '';
            if (data.success) {
                if (data.messages.length === 0) {
                    container.innerHTML = '<div class="empty-chat">📭 У вас пока нет сообщений.<br>Напишите администратору!</div>';
                } else {
                    data.messages.forEach(m => {
                        addChatMessage(m.message, m.is_admin ? 'bot' : 'user', m.created_at);
                    });
                }
            } else {
                container.innerHTML = '<div class="empty-chat">❌ Не удалось загрузить</div>';
            }
        })
        .catch(() => { container.innerHTML = '<div class="empty-chat">❌ Ошибка сети</div>'; });
    }

    function sendChatMessage() {
        const text = chatInput.value.trim();
        if (!text) return;
        addChatMessage(text, 'user', 'только что');
        chatInput.value = '';
        fetch('messenger_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ message: text, mode: 'chat' })
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) alert('Не удалось отправить');
        })
        .catch(() => alert('Ошибка сети'));
    }

    chatSend.addEventListener('click', sendChatMessage);
    chatInput.addEventListener('keypress', e => { if (e.key === 'Enter') sendChatMessage(); });

    // ===== ПРОВЕРКА НОВЫХ СООБЩЕНИЙ =====
    let lastSeen = parseInt(localStorage.getItem('msg_last_seen') || '0');
    function checkNewMessages() {
        fetch('messenger_api.php?action=check_new&last_seen=' + lastSeen)
        .then(r => r.json())
        .then(data => {
            if (data.success && data.new_count > 0) {
                badge.textContent = data.new_count;
                badge.style.display = 'flex';
            }
        })
        .catch(() => {});
    }
    if (<?php echo $has_auth ? 'true' : 'false'; ?>) {
        setInterval(checkNewMessages, 30000);
        checkNewMessages();
    }
    const origChatTab = document.querySelector('[data-tab="chat"]');
    if (origChatTab) {
        origChatTab.addEventListener('click', () => {
            localStorage.setItem('msg_last_seen', Math.floor(Date.now()/1000));
            badge.textContent = '0';
            badge.style.display = 'none';
        });
    }
})();
</script>