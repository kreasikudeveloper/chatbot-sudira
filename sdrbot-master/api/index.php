<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-API-KEY, X-Api-Key");
header("Content-Type: application/json; charset=utf-8");

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "OPTIONS") {
    http_response_code(204);
    exit;
}

require_once __DIR__ . "/../inc/db.php";
require_once __DIR__ . "/../inc/funcs.php";

function json_out(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array {
    static $json = null;
    if ($json !== null) {
        return $json;
    }
    $raw = file_get_contents("php://input");
    if (!is_string($raw) || trim($raw) === "") {
        $json = [];
        return $json;
    }
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $json = $decoded;
        return $json;
    }
    // Fallback: body form-encoded (mis. curl -d "input=halo&topics_id=1")
    $parsed = [];
    parse_str($raw, $parsed);
    $json = is_array($parsed) ? $parsed : [];
    return $json;
}

function request_value(string $key) {
    if (array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    $json = read_json_body();
    if (array_key_exists($key, $json)) {
        return $json[$key];
    }
    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }
    return null;
}

function request_string(string $key): string {
    $value = request_value($key);
    if (is_string($value) || is_numeric($value)) {
        return trim((string)$value);
    }
    return "";
}

function request_int_array(string $key): array {
    $value = request_value($key);
    $items = [];

    if (is_array($value)) {
        $items = $value;
    } elseif (is_string($value) || is_numeric($value)) {
        $raw = trim((string)$value);
        if ($raw !== "") {
            // dukung format JSON array string atau comma-separated
            if ($raw[0] === '[') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $items = $decoded;
                } else {
                    $items = [$raw];
                }
            } else {
                $items = explode(",", $raw);
            }
        }
    }

    $ids = [];
    foreach ($items as $item) {
        if (is_string($item) || is_numeric($item)) {
            $id = (int)trim((string)$item);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
    }

    return array_values(array_unique($ids));
}

function get_api_key_header(): string {
    $candidates = [
        "HTTP_X_API_KEY",
        "HTTP_X_APIKEY",
    ];

    foreach ($candidates as $name) {
        if (isset($_SERVER[$name]) && is_string($_SERVER[$name]) && trim($_SERVER[$name]) !== "") {
            return trim($_SERVER[$name]);
        }
    }

    // Fallback untuk beberapa server yang memetakan header berbeda
    if (function_exists("getallheaders")) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strtolower((string)$k) === "x-api-key" && is_string($v)) {
                    return trim($v);
                }
            }
        }
    }

    return "";
}

function authenticate_client(PDO $pdo, string $apiKey): array {
    $stmt = $pdo->prepare("SELECT id, name, email, active, hit FROM clients WHERE api_key = :api_key LIMIT 1");
    $stmt->execute([":api_key" => $apiKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        json_out(401, ["ok" => false, "error" => "API key tidak valid."]);
    }

    if ((int)$row["active"] !== 1) {
        json_out(403, ["ok" => false, "error" => "API key tidak aktif."]);
    }

    $update = $pdo->prepare("UPDATE clients SET hit = hit + 1 WHERE id = :id");
    $update->execute([":id" => $row["id"]]);

    $hitStmt = $pdo->prepare("SELECT hit FROM clients WHERE id = :id LIMIT 1");
    $hitStmt->execute([":id" => $row["id"]]);
    $newHit = $hitStmt->fetchColumn();

    return [
        "id" => (int)$row["id"],
        "name" => (string)$row["name"],
        "email" => (string)$row["email"],
        "active" => (int)$row["active"],
        "hit" => (int)$newHit,
    ];
}

function request_path(): string {
    $path = $_SERVER["PATH_INFO"] ?? "";
    if (!is_string($path)) {
        $path = "";
    }

    if ($path === "") {
        $uri = parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH);
        $uri = is_string($uri) ? $uri : "/";
        $scriptName = str_replace("\\", "/", (string)($_SERVER["SCRIPT_NAME"] ?? ""));
        $scriptDir = rtrim(str_replace("\\", "/", dirname($scriptName)), "/");

        if ($scriptName !== "" && strpos($uri, $scriptName) === 0) {
            $path = substr($uri, strlen($scriptName));
        } elseif ($scriptDir !== "" && $scriptDir !== "." && strpos($uri, $scriptDir) === 0) {
            $path = substr($uri, strlen($scriptDir));
        } else {
            $path = $uri;
        }
    }

    $path = "/" . trim($path, "/");
    if ($path === "//") {
        $path = "/";
    }
    // Normalisasi: /api/chat -> /chat saat dipanggil dari root context tertentu
    if ($path === "/api") {
        $path = "/";
    }
    if (strpos($path, "/api/") === 0) {
        $path = substr($path, 4);
        $path = "/" . trim($path, "/");
    }
    return $path;
}

function db_health_check(PDO $pdo): array {
    $pdo->query("SELECT 1");
    $topics = (int)$pdo->query("SELECT COUNT(*) FROM topics")->fetchColumn();
    $inputs = (int)$pdo->query("SELECT COUNT(*) FROM chat_inputs")->fetchColumn();
    $responses = (int)$pdo->query("SELECT COUNT(*) FROM chat_responses")->fetchColumn();
    $clients = (int)$pdo->query("SELECT COUNT(*) FROM clients")->fetchColumn();
    return [
        "topics" => $topics,
        "chat_inputs" => $inputs,
        "chat_responses" => $responses,
        "clients" => $clients,
    ];
}

$method = strtoupper((string)($_SERVER["REQUEST_METHOD"] ?? "GET"));
$path = request_path();

try {
    $pdo = get_db();
} catch (Throwable $e) {
    json_out(500, [
        "ok" => false,
        "status" => "error",
        "message" => "Database tidak sehat.",
        "error" => "Koneksi database gagal.",
    ]);
}

// GET / : health check
if ($path === "/" || $path === "/index.php") {
    if ($method !== "GET") {
        json_out(405, ["ok" => false, "error" => "Method tidak diizinkan. Gunakan GET."]);
    }

    try {
        $stats = db_health_check($pdo);
        json_out(200, [
            "ok" => true,
            "status" => "healthy",
            "message" => "Database chat sehat.",
            "timestamp" => date("Y-m-d H:i:s"),
            "database" => [
                "connected" => true,
                "stats" => $stats,
            ],
        ]);
    } catch (Throwable $e) {
        json_out(500, [
            "ok" => false,
            "status" => "unhealthy",
            "message" => "Database chat tidak sehat.",
            "timestamp" => date("Y-m-d H:i:s"),
        ]);
    }
}

// POST /chat
if ($path === "/chat") {
    if ($method !== "POST") {
        json_out(405, ["ok" => false, "error" => "Method tidak diizinkan. Gunakan POST."]);
    }

    $apiKey = get_api_key_header();
    if ($apiKey === "") {
        json_out(401, [
            "ok" => false,
            "error" => "API key wajib diisi pada header X-API-KEY.",
        ]);
    }

    $client = authenticate_client($pdo, $apiKey);

    $input = request_string("input");
    if ($input === "") {
        json_out(400, ["ok" => false, "error" => "Parameter 'input' wajib diisi."]);
    }
    if (mb_strlen($input) > 2000) {
        json_out(400, ["ok" => false, "error" => "Input terlalu panjang (maks. 2000 karakter)."]);
    }

    $topicIds = request_int_array("topics_id");
    if (empty($topicIds)) {
        // default ke topik 'umum' bila tidak dipilih
        $default = get_topic_by_name($pdo, "umum");
        if ($default) {
            $topicIds = [(int)$default["id"]];
        }
    }
    if (empty($topicIds)) {
        json_out(400, ["ok" => false, "error" => "Parameter 'topics_id' wajib berisi minimal satu topik yang valid."]);
    }

    // Validasi topics_id terhadap DB
    $allTopics = get_topics($pdo);
    $validIds = [];
    $topicsById = [];
    foreach ($allTopics as $t) {
        $tid = (int)$t["id"];
        $validIds[] = $tid;
        $topicsById[$tid] = $t["topic"];
    }
    $validSelected = array_values(array_intersect($topicIds, $validIds));
    $invalid = array_values(array_diff($topicIds, $validSelected));
    if (!empty($invalid)) {
        json_out(400, [
            "ok" => false,
            "error" => "topics_id tidak valid: " . implode(", ", $invalid),
            "available_topics" => $allTopics,
        ]);
    }

    $sessionId = request_string("session_id");
    if ($sessionId === "") {
        $sessionId = bin2hex(random_bytes(16));
    }
    if (strlen($sessionId) > 128) {
        json_out(400, ["ok" => false, "error" => "session_id terlalu panjang (maks. 128 karakter)."]);
    }

    $result = get_response_for_topics($pdo, $input, $validSelected);
    $responseText = (string)$result["response"];
    $topicName = (string)$result["topic"];
    if ($topicName === "") {
        $topicName = $topicsById[(int)$validSelected[0]] ?? "umum";
    }

    log_chat($pdo, $sessionId, $topicName, $input, $responseText);

    $activeTopics = [];
    foreach ($validSelected as $tid) {
        if (isset($topicsById[$tid])) {
            $activeTopics[] = ["id" => $tid, "topic" => $topicsById[$tid]];
        }
    }

    json_out(200, [
        "ok" => true,
        "timestamp" => date("Y-m-d H:i:s"),
        "client" => [
            "id" => (int)$client["id"],
            "name" => $client["name"],
            "hit" => (int)$client["hit"],
        ],
        "input" => $input,
        "response" => $responseText,
        "topic" => $topicName,
        "topics" => $activeTopics,
        "meta" => [
            "session_id" => $sessionId,
            "topic_id" => (int)$result["topic_id"],
            "input_id" => (int)$result["input_id"],
            "score" => round((float)$result["score"], 2),
        ],
    ]);
}

// POST /topics
if ($path === "/topics") {
    if ($method !== "POST") {
        json_out(405, ["ok" => false, "error" => "Method tidak diizinkan. Gunakan POST."]);
    }

    $apiKey = get_api_key_header();
    if ($apiKey === "") {
        json_out(401, [
            "ok" => false,
            "error" => "API key wajib diisi pada header X-API-KEY.",
        ]);
    }

    $client = authenticate_client($pdo, $apiKey);

    $stmt = $pdo->query("SELECT id, topic FROM topics ORDER BY id ASC");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $topics = [];
    foreach ($rows as $row) {
        $topics[] = [
            "id" => (int)$row["id"],
            "topic" => (string)$row["topic"],
        ];
    }

    json_out(200, [
        "ok" => true,
        "timestamp" => date("Y-m-d H:i:s"),
        "client" => [
            "id" => (int)$client["id"],
            "name" => $client["name"],
            "hit" => (int)$client["hit"],
        ],
        "topics" => $topics,
    ]);
}

json_out(404, [
    "ok" => false,
    "error" => "Endpoint tidak ditemukan.",
    "available_endpoints" => [
        "GET /" => "Health check database",
        "POST /chat" => "Chat endpoint (header X-API-KEY, body: input, topics_id[])",
        "POST /topics" => "Daftar topik (header X-API-KEY)",
    ],
]);
