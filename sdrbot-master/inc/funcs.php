<?php

if (basename(__FILE__) === basename($_SERVER["SCRIPT_FILENAME"] ?? "")) {
    http_response_code(403);
    exit("Forbidden");
}

require_once __DIR__ . "/bibm25_funcs.php";

// normalize
// membuang spasi ekstra dan tanda baca
function normalize(string $input): string {
	$clean = trim(strtolower($input));
	$clean = preg_replace("/\s+/", "", $clean);
	$clean = str_replace(['.', ',', '?', '!'], '', $clean);
	return $clean;
}

// view_all_inputs
// menampilkan semua input berdasar topics_id
function view_all_inputs(PDO $pdo, int $topics_id) {
    $stmt = $pdo->prepare("SELECT * FROM chat_inputs WHERE topics_id = :tid");
    $stmt->execute([
        ":tid" => $topics_id
    ]);

    while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        echo $row["id"]."\t".$row["input"]."\n";
    }
}

// score_dump
// menampilkan semua skor kemiripan dari input user terhadap chat_inputs.input
// berdasar topics_id
function score_dump(PDO $pdo, string $input, int $topics_id) {
    $stmt = $pdo->prepare("SELECT * FROM chat_inputs WHERE topics_id = :tid");
    $stmt->execute([
        ":tid" => $topics_id
    ]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $candidates = array_map(static fn(array $row): string => (string)$row["input"], $rows);
    $corpus = bibm25_build_corpus($candidates);

    foreach ($rows as $row) {
        $score = bibm25_score($input, (string)$row["input"], $corpus);
        echo $input . "\t<>\t" . $row["input"] . "\t" . round($score, 6) . "\n";
    }
}

// get_max_id
// mendapatkan chat_inputs.id yang paling mirip dengan input dari user
function get_max_id(PDO $pdo, string $input, int $topics_id): int {
    $stmt = $pdo->prepare("SELECT id, input FROM chat_inputs WHERE topics_id = :tid");
    $stmt->execute([
        ":tid" => $topics_id
    ]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $candidates = array_map(static fn(array $row): string => (string)$row["input"], $rows);
    $corpus = bibm25_build_corpus($candidates);

    $id_max = 1;
    $best_score = 0.0;

    foreach ($rows as $row) {
        $score = bibm25_score($input, (string)$row["input"], $corpus);
        if ($score > $best_score) {
            $best_score = $score;
            $id_max = (int)$row["id"];
        }
    }

    return $best_score < 0.35 ? 1 : $id_max;
}

// function get_all_responses
// mengambil semua response berdasar input yang sesuai
function get_all_responses(PDO $pdo, string $inputs_id): array {
    $rows = array();
    $stmt = $pdo->prepare("SELECT response FROM chat_responses WHERE chat_inputs_id = :input_id");
    $stmt->execute([
        ":input_id" => $inputs_id
    ]);

    while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        array_push($rows, $row["response"]);
    }

    return $rows;
}

// get_response
// mendapat respon dari input user.
// respon dipilih secara acak dari kumpulan respon yang ada
function get_response(PDO $pdo, string $input, int $topics_id): string {
    $max_id = get_max_id($pdo, $input, $topics_id);
    $responses = get_all_responses($pdo, $max_id);
    $response = ":none:";

    $responses_count = count($responses);
    if($responses_count > 0) {
        $response = $responses[random_int(0, $responses_count - 1)];
    }

	return $response;
}

// get_best_match
// mencari input paling mirip dari daftar topik yang aktif.
// mengembalikan id input, id/nama topik, dan skor kemiripan.
function get_best_match(PDO $pdo, string $input, array $topicIds): array {
    $topicIds = array_values(array_filter(array_map('intval', $topicIds), fn($id) => $id > 0));
    if (empty($topicIds)) {
        return [
            "input_id" => 1,
            "topic_id" => 0,
            "topic" => "",
            "score" => 0.0,
        ];
    }

    $placeholders = implode(",", array_fill(0, count($topicIds), "?"));
    $sql = "SELECT ci.id, ci.input, ci.topics_id, t.topic
            FROM chat_inputs ci
            JOIN topics t ON t.id = ci.topics_id
            WHERE ci.topics_id IN ($placeholders)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($topicIds);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $candidates = array_map(static fn(array $row): string => (string)$row["input"], $rows);
    $corpus = bibm25_build_corpus($candidates);

    $best = [
        "input_id" => 1,
        "topic_id" => (int)$topicIds[0],
        "topic" => "",
        "score" => 0.0,
    ];

    foreach ($rows as $row) {
        $score = bibm25_score($input, (string)$row["input"], $corpus);
        if ($score > $best["score"]) {
            $best = [
                "input_id" => (int)$row["id"],
                "topic_id" => (int)$row["topics_id"],
                "topic" => (string)$row["topic"],
                "score" => (float)$score,
            ];
        }
    }

    // fallback ke wildcard (*) bila skor rendah, prioritaskan wildcard dari topik aktif
    if ($best["score"] < 0.35) {
        $wild = null;
        $stmtWild = $pdo->prepare(
            "SELECT ci.id, ci.topics_id, t.topic
             FROM chat_inputs ci
             JOIN topics t ON t.id = ci.topics_id
             WHERE ci.input = '*' AND ci.topics_id IN ($placeholders)
             ORDER BY ci.topics_id ASC
             LIMIT 1"
        );
        $stmtWild->execute($topicIds);
        $wild = $stmtWild->fetch(PDO::FETCH_ASSOC);

        if ($wild) {
            $best["input_id"] = (int)$wild["id"];
            $best["topic_id"] = (int)$wild["topics_id"];
            $best["topic"] = $wild["topic"];
        } else {
            $best["input_id"] = 1;
        }
    }

    // pastikan nama topik terisi (untuk logging)
    if ($best["topic"] === "") {
        $stmt2 = $pdo->prepare("SELECT t.topic, t.id FROM chat_inputs ci JOIN topics t ON t.id = ci.topics_id WHERE ci.id = :id LIMIT 1");
        $stmt2->execute([":id" => $best["input_id"]]);
        $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
        if ($row2) {
            $best["topic"] = $row2["topic"];
            $best["topic_id"] = (int)$row2["id"];
        } else {
            $stmt3 = $pdo->prepare("SELECT topic FROM topics WHERE id = :id LIMIT 1");
            $stmt3->execute([":id" => $best["topic_id"]]);
            $row3 = $stmt3->fetch(PDO::FETCH_ASSOC);
            $best["topic"] = $row3 ? $row3["topic"] : "umum";
        }
    }

    return $best;
}

// get_response_for_topics
// memilih respons acak berdasarkan kecocokan terbaik dari topik-topik aktif.
function get_response_for_topics(PDO $pdo, string $input, array $topicIds): array {
    $match = get_best_match($pdo, $input, $topicIds);
    $responses = get_all_responses($pdo, $match["input_id"]);
    $response = ":none:";

    $count = count($responses);
    if ($count > 0) {
        $response = $responses[random_int(0, $count - 1)];
    }

    return [
        "response" => $response,
        "topic" => $match["topic"],
        "topic_id" => $match["topic_id"],
        "input_id" => $match["input_id"],
        "score" => $match["score"],
    ];
}

function get_topics(PDO $pdo): array {
    $stmt = $pdo->query("SELECT id, topic, description FROM topics ORDER BY id ASC");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function get_topic_by_name(PDO $pdo, string $name): ?array {
    $stmt = $pdo->prepare("SELECT id, topic, description FROM topics WHERE topic = :name LIMIT 1");
    $stmt->execute([":name" => $name]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function log_chat(PDO $pdo, string $sessionId, string $topic, string $input, string $response): void {
    $stmt = $pdo->prepare("INSERT INTO chat_log (sess_id, topic, input, response) VALUES (:sess_id, :topic, :input, :response)");
    $stmt->execute([
        ":sess_id" => $sessionId,
        ":topic" => $topic,
        ":input" => $input,
        ":response" => $response,
    ]);
}

