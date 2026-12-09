<?php
session_start();

require_once __DIR__ . "/inc/db.php";
require_once __DIR__ . "/inc/funcs.php";

$pdo = get_db();
$topics = get_topics($pdo);

// Pastikan session_id ada untuk satu sesi chat browser.
if (empty($_SESSION["chat_session_id"])) {
    $_SESSION["chat_session_id"] = bin2hex(random_bytes(16));
}
$sessionId = $_SESSION["chat_session_id"];

// Default topik aktif: 'umum'.
$defaultTopic = get_topic_by_name($pdo, "umum");
$defaultTopicId = $defaultTopic ? (int)$defaultTopic["id"] : (count($topics) ? (int)$topics[0]["id"] : 0);

if (!isset($_SESSION["active_topic_ids"]) || !is_array($_SESSION["active_topic_ids"]) || empty($_SESSION["active_topic_ids"])) {
    $_SESSION["active_topic_ids"] = $defaultTopicId ? [$defaultTopicId] : [];
}
$activeTopicIds = array_values(array_unique(array_map("intval", $_SESSION["active_topic_ids"])));

// Validasi terhadap topik yang ada di DB.
$validTopicIds = array_map(fn($t) => (int)$t["id"], $topics);
$activeTopicIds = array_values(array_intersect($activeTopicIds, $validTopicIds));
if (empty($activeTopicIds) && $defaultTopicId) {
    $activeTopicIds = [$defaultTopicId];
}
$_SESSION["active_topic_ids"] = $activeTopicIds;

$activeTopicNames = [];
foreach ($topics as $t) {
    if (in_array((int)$t["id"], $activeTopicIds, true)) {
        $activeTopicNames[] = $t["topic"];
    }
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, "UTF-8");
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SDRBot Chat</title>
    <link rel="stylesheet" href="ast/style.css">
</head>
<body>
    <div class="wrap">
        <div class="header">
            <div class="brand">
                <img src="ast/logo-sudira.png" alt="Logo Sudira" class="brand-logo" width="56" height="56" decoding="async">
                <div class="title">
                    <h1>SDRBot</h1>
                    <p>Chatbot Sumbawa Digital Ranch</p>
                </div>
            </div>
            <div class="meta">
                <div><strong>Session ID</strong></div>
                <code id="sessionIdText"><?php echo h($sessionId); ?></code>
            </div>
        </div>

        <div class="layout">
            <aside class="panel">
                <div class="panel-head">
                    <h2>Topik Aktif</h2>
                    <p>Default: <strong>umum</strong>. Perubahan berlaku untuk sesi ini.</p>
                </div>
                <div class="panel-body">
                    <form id="topicsForm" class="topics-form">
                        <?php foreach ($topics as $topic): ?>
                            <?php $tid = (int)$topic["id"]; $checked = in_array($tid, $activeTopicIds, true); ?>
                            <label class="topic-item">
                                <input type="checkbox" name="topic_ids[]" value="<?php echo $tid; ?>" <?php echo $checked ? "checked" : ""; ?>>
                                <span>
                                    <span class="topic-name"><?php echo h($topic["topic"]); ?></span>
                                    <span class="topic-desc"><?php echo h((string)$topic["description"]); ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                        <div class="actions">
                            <button type="submit" class="secondary">Simpan Topik</button>
                            <span class="hint" id="activeTopicsLabel">
                                Aktif: <?php echo h(implode(", ", $activeTopicNames) ?: "-"); ?>
                            </span>
                        </div>
                        <div id="topicStatus" class="status"></div>
                    </form>
                </div>
            </aside>

            <main class="panel chat-panel">
                <div class="panel-head">
                    <div class="panel-head-row">
                        <h2>Percakapan</h2>
                        <button type="button" id="resetBtn" class="secondary btn-small danger">Reset Sesi</button>
                    </div>
                </div>
                <div id="chatLog" class="chat-log" aria-live="polite">
                    <div class="empty-state" id="emptyState">Mulai percakapan dengan mengetik pesan di bawah.</div>
                </div>
                <form id="chatForm" class="composer">
                    <textarea id="messageInput" name="message" placeholder="Tulis pesan..." rows="2" required></textarea>
                    <button type="submit" class="send-btn" id="sendBtn">Kirim</button>
                </form>
            </main>
        </div>

        <p class="footnote">Tip: pilih lebih dari satu topik jika ingin bot mencari jawaban dari beberapa topik sekaligus.</p>
    </div>

    <script>
        const chatLog = document.getElementById('chatLog');
        const chatForm = document.getElementById('chatForm');
        const topicsForm = document.getElementById('topicsForm');
        const messageInput = document.getElementById('messageInput');
        const sendBtn = document.getElementById('sendBtn');
        const resetBtn = document.getElementById('resetBtn');
        const topicStatus = document.getElementById('topicStatus');
        const activeTopicsLabel = document.getElementById('activeTopicsLabel');
        const sessionIdText = document.getElementById('sessionIdText');
        let emptyState = document.getElementById('emptyState');

        function showStatus(type, text) {
            topicStatus.className = 'status show ' + (type === 'ok' ? 'ok' : 'err');
            topicStatus.textContent = text;
        }

        function clearStatus() {
            topicStatus.className = 'status';
            topicStatus.textContent = '';
        }

        function removeEmptyState() {
            if (emptyState && emptyState.parentNode) {
                emptyState.parentNode.removeChild(emptyState);
            }
        }

        function showEmptyState() {
            chatLog.innerHTML = '';
            const div = document.createElement('div');
            div.className = 'empty-state';
            div.id = 'emptyState';
            div.textContent = 'Mulai percakapan dengan mengetik pesan di bawah.';
            chatLog.appendChild(div);
            emptyState = div;
        }

        function setTopicCheckboxes(activeIds) {
            const set = new Set((activeIds || []).map((n) => String(n)));
            topicsForm.querySelectorAll('input[name="topic_ids[]"]').forEach((cb) => {
                cb.checked = set.has(cb.value);
            });
        }

        function appendMessage(role, text, meta) {
            removeEmptyState();
            const wrap = document.createElement('div');
            wrap.className = 'msg ' + (role === 'user' ? 'user' : 'bot');

            const bubble = document.createElement('div');
            bubble.className = 'bubble';
            bubble.textContent = text;

            if (meta) {
                const metaLine = document.createElement('span');
                metaLine.className = 'meta-line';
                metaLine.textContent = meta;
                bubble.appendChild(metaLine);
            }

            wrap.appendChild(bubble);
            chatLog.appendChild(wrap);
            chatLog.scrollTop = chatLog.scrollHeight;
        }

        function setBusy(busy) {
            sendBtn.disabled = busy;
            sendBtn.textContent = busy ? 'Mengirim...' : 'Kirim';
            messageInput.disabled = busy;
            resetBtn.disabled = busy;
        }

        topicsForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            clearStatus();
            const formData = new FormData(topicsForm);
            formData.append('action', 'set_topics');

            try {
                const res = await fetch('chat.php', { method: 'POST', body: formData });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    showStatus('err', data.error || 'Gagal menyimpan topik.');
                    return;
                }
                activeTopicsLabel.textContent = 'Aktif: ' + (data.active_topics && data.active_topics.length ? data.active_topics.join(', ') : '-');
                showStatus('ok', 'Topik aktif diperbarui.');
            } catch (err) {
                showStatus('err', 'Gagal menghubungi server.');
            }
        });

        chatForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            clearStatus();
            const message = messageInput.value.trim();
            if (!message) return;

            appendMessage('user', message);
            messageInput.value = '';
            setBusy(true);

            const formData = new FormData();
            formData.append('action', 'send');
            formData.append('message', message);

            try {
                const res = await fetch('chat.php', { method: 'POST', body: formData });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    appendMessage('bot', data.error || 'Terjadi kesalahan pada server.', 'error');
                    return;
                }
                const meta = data.topic ? ('topik: ' + data.topic) : '';
                appendMessage('bot', data.response || '(respons kosong)', meta);
            } catch (err) {
                appendMessage('bot', 'Gagal menghubungi server.', 'error');
            } finally {
                setBusy(false);
                messageInput.focus();
            }
        });

        resetBtn.addEventListener('click', async () => {
            if (!confirm('Mulai sesi baru dan bersihkan tampilan chat?')) return;
            clearStatus();
            setBusy(true);

            const formData = new FormData();
            formData.append('action', 'reset');

            try {
                const res = await fetch('chat.php', { method: 'POST', body: formData });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    showStatus('err', data.error || 'Gagal mereset sesi.');
                    return;
                }

                sessionIdText.textContent = data.session_id || '';
                setTopicCheckboxes(data.active_topic_ids || []);
                activeTopicsLabel.textContent = 'Aktif: ' + ((data.active_topics && data.active_topics.length) ? data.active_topics.join(', ') : '-');
                showEmptyState();
                messageInput.value = '';
                showStatus('ok', 'Sesi baru dimulai. Riwayat tampilan dibersihkan.');
            } catch (err) {
                showStatus('err', 'Gagal menghubungi server.');
            } finally {
                setBusy(false);
                messageInput.focus();
            }
        });

        messageInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                chatForm.requestSubmit();
            }
        });
    </script>
</body>
</html>
