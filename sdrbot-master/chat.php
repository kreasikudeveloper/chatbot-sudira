<?php
session_start();

header("Content-Type: application/json; charset=utf-8");

require_once __DIR__ . "/inc/db.php";
require_once __DIR__ . "/inc/funcs.php";

function json_out(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    json_out(405, ["ok" => false, "error" => "Method tidak diizinkan."]);
}

$pdo = get_db();
$action = $_POST["action"] ?? "";

// Pastikan session chat ada.
if (empty($_SESSION["chat_session_id"])) {
    $_SESSION["chat_session_id"] = bin2hex(random_bytes(16));
}
$sessionId = $_SESSION["chat_session_id"];

// Siapkan topik valid.
$topics = get_topics($pdo);
$validTopicIds = array_map(fn($t) => (int)$t["id"], $topics);
$topicsById = [];
foreach ($topics as $t) {
    $topicsById[(int)$t["id"]] = $t;
}

$defaultTopic = get_topic_by_name($pdo, "umum");
$defaultTopicId = $defaultTopic ? (int)$defaultTopic["id"] : (count($topics) ? (int)$topics[0]["id"] : 0);

if (!isset($_SESSION["active_topic_ids"]) || !is_array($_SESSION["active_topic_ids"]) || empty($_SESSION["active_topic_ids"])) {
    $_SESSION["active_topic_ids"] = $defaultTopicId ? [$defaultTopicId] : [];
}

// Normalisasi topik aktif sesi saat ini.
$activeTopicIds = array_values(array_unique(array_map("intval", $_SESSION["active_topic_ids"])));
$activeTopicIds = array_values(array_intersect($activeTopicIds, $validTopicIds));
if (empty($activeTopicIds) && $defaultTopicId) {
    $activeTopicIds = [$defaultTopicId];
}
$_SESSION["active_topic_ids"] = $activeTopicIds;

if ($action === "set_topics") {
    $posted = $_POST["topic_ids"] ?? [];
    if (!is_array($posted)) {
        $posted = [$posted];
    }
    $selected = array_values(array_unique(array_map("intval", $posted)));
    $selected = array_values(array_intersect($selected, $validTopicIds));

    if (empty($selected)) {
        json_out(400, ["ok" => false, "error" => "Pilih minimal satu topik."]);
    }

    $_SESSION["active_topic_ids"] = $selected;
    $names = [];
    foreach ($selected as $tid) {
        if (isset($topicsById[$tid])) {
            $names[] = $topicsById[$tid]["topic"];
        }
    }

    json_out(200, [
        "ok" => true,
        "active_topic_ids" => $selected,
        "active_topics" => $names,
    ]);
}

if ($action === "send") {
    $message = trim((string)($_POST["message"] ?? ""));
    if ($message === "") {
        json_out(400, ["ok" => false, "error" => "Pesan tidak boleh kosong."]);
    }
    if (mb_strlen($message) > 2000) {
        json_out(400, ["ok" => false, "error" => "Pesan terlalu panjang (maks. 2000 karakter)."]);
    }

    $activeTopicIds = $_SESSION["active_topic_ids"];
    if (empty($activeTopicIds)) {
        json_out(400, ["ok" => false, "error" => "Belum ada topik aktif."]);
    }

    $result = get_response_for_topics($pdo, $message, $activeTopicIds);
    $responseText = (string)$result["response"];
    $topicName = (string)$result["topic"];
    if ($topicName === "") {
        // fallback aman
        $topicName = isset($topicsById[(int)$activeTopicIds[0]]) ? $topicsById[(int)$activeTopicIds[0]]["topic"] : "umum";
    }

    // Simpan ke log untuk setiap percakapan.
    log_chat($pdo, $sessionId, $topicName, $message, $responseText);

    json_out(200, [
        "ok" => true,
        "response" => $responseText,
        "topic" => $topicName,
        "topic_id" => (int)$result["topic_id"],
        "input_id" => (int)$result["input_id"],
        "score" => round((float)$result["score"], 2),
        "session_id" => $sessionId,
        "active_topic_ids" => array_values($activeTopicIds),
    ]);
}

if ($action === "reset") {
    $newSessionId = bin2hex(random_bytes(16));
    $_SESSION["chat_session_id"] = $newSessionId;
    $_SESSION["active_topic_ids"] = $defaultTopicId ? [$defaultTopicId] : [];

    $names = [];
    foreach ($_SESSION["active_topic_ids"] as $tid) {
        if (isset($topicsById[$tid])) {
            $names[] = $topicsById[$tid]["topic"];
        }
    }

    json_out(200, [
        "ok" => true,
        "session_id" => $newSessionId,
        "active_topic_ids" => array_values($_SESSION["active_topic_ids"]),
        "active_topics" => $names,
    ]);
}

json_out(400, ["ok" => false, "error" => "Aksi tidak dikenal."]);
