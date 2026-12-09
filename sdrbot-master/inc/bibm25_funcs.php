<?php

if (basename(__FILE__) === basename($_SERVER["SCRIPT_FILENAME"] ?? "")) {
    http_response_code(403);
    exit("Forbidden");
}

/**
 * Hybrid similarity: character bigram (Dice) + BM25.
 *
 * Fungsi utama:
 *   bibm25_score($query, $candidate, $corpus)
 *
 * - $query     : teks pertanyaan/input user
 * - $candidate : satu teks kandidat (mis. chat_inputs.input)
 * - $corpus    : konteks korpus untuk BM25 (hasil bibm25_build_corpus()).
 *                Boleh kosong array [] untuk mode fallback (korpus = kandidat saja),
 *                tapi akurasi BM25 lebih baik bila korpus berisi semua kandidat.
 *
 * Return: float 0..1 (semakin besar semakin mirip).
 *
 * Contoh:
 *   $docs = ["apa kabar", "sapi sakit", "harga pakan sapi"];
 *   $corpus = bibm25_build_corpus($docs);
 *   $score = bibm25_score("sapi lagi sakit", "sapi sakit", $corpus);
 */

function bibm25_normalize_text(string $text): string
{
    $text = mb_strtolower($text, "UTF-8");
    // Ganti tanda baca/simbol jadi spasi, pertahankan huruf/angka (termasuk unicode) dan spasi.
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * Tokenisasi sederhana berbasis spasi.
 * @return string[]
 */
function bibm25_tokens(string $text): array
{
    $normalized = bibm25_normalize_text($text);
    if ($normalized === "") {
        return [];
    }
    $tokens = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($tokens) ? $tokens : [];
}

/**
 * Bangun bigram karakter (multiset) dari teks yang sudah dinormalisasi.
 * Spasi dihapus agar kemiripan fokus ke bentuk kata.
 *
 * @return array<string,int> map bigram => jumlah kemunculan
 */
function bibm25_char_bigrams(string $text): array
{
    $clean = bibm25_normalize_text($text);
    $clean = preg_replace('/\s+/u', '', $clean) ?? $clean;

    $chars = preg_split('//u', $clean, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chars)) {
        return [];
    }

    $count = count($chars);
    if ($count === 0) {
        return [];
    }
    if ($count === 1) {
        // Satu karakter: pakai unigram agar tetap bisa dibandingkan.
        $gram = $chars[0];
        return [$gram => 1];
    }

    $bigrams = [];
    for ($i = 0; $i < $count - 1; $i++) {
        $gram = $chars[$i] . $chars[$i + 1];
        $bigrams[$gram] = ($bigrams[$gram] ?? 0) + 1;
    }
    return $bigrams;
}

/**
 * Dice coefficient untuk multiset bigram karakter.
 * Return 0..1.
 */
function bibm25_dice(string $a, string $b): float
{
    $aGrams = bibm25_char_bigrams($a);
    $bGrams = bibm25_char_bigrams($b);

    if (empty($aGrams) && empty($bGrams)) {
        return $a === $b ? 1.0 : 0.0;
    }
    if (empty($aGrams) || empty($bGrams)) {
        return 0.0;
    }

    $aSize = 0;
    foreach ($aGrams as $n) {
        $aSize += $n;
    }
    $bSize = 0;
    foreach ($bGrams as $n) {
        $bSize += $n;
    }

    $intersection = 0;
    foreach ($aGrams as $gram => $nA) {
        if (isset($bGrams[$gram])) {
            $intersection += min($nA, $bGrams[$gram]);
        }
    }

    $denom = $aSize + $bSize;
    if ($denom === 0) {
        return 0.0;
    }
    return (2.0 * $intersection) / $denom;
}

/**
 * Bangun konteks korpus untuk BM25.
 *
 * @param string[] $documents daftar teks kandidat (mis. semua chat_inputs.input pada topik aktif)
 * @return array{n:int, avgdl:float, df:array<string,int>, doc_count:int}
 */
function bibm25_build_corpus(array $documents): array
{
    $df = [];
    $totalLen = 0;
    $n = 0;

    foreach ($documents as $doc) {
        $tokens = bibm25_tokens((string)$doc);
        $n++;
        $totalLen += count($tokens);

        $seen = [];
        foreach ($tokens as $token) {
            if (isset($seen[$token])) {
                continue;
            }
            $seen[$token] = true;
            $df[$token] = ($df[$token] ?? 0) + 1;
        }
    }

    return [
        "n" => $n,
        "avgdl" => $n > 0 ? ($totalLen / $n) : 0.0,
        "df" => $df,
    ];
}

/**
 * Hitung skor BM25 mentah.
 *
 * @param string[] $queryTokens
 * @param string[] $docTokens
 * @param array{n:int, avgdl:float, df:array<string,int>} $corpus
 */
function bibm25_bm25_raw(array $queryTokens, array $docTokens, array $corpus, float $k1 = 1.2, float $b = 0.75): float
{
    $n = max(0, (int)($corpus["n"] ?? 0));
    $avgdl = (float)($corpus["avgdl"] ?? 0.0);
    $dfMap = is_array($corpus["df"] ?? null) ? $corpus["df"] : [];

    if (empty($queryTokens) || empty($docTokens) || $n === 0) {
        return 0.0;
    }

    $docLen = count($docTokens);
    $tfMap = [];
    foreach ($docTokens as $token) {
        $tfMap[$token] = ($tfMap[$token] ?? 0) + 1;
    }

    $score = 0.0;
    $seenQuery = [];
    foreach ($queryTokens as $term) {
        if (isset($seenQuery[$term])) {
            continue; // skor per term unik di query
        }
        $seenQuery[$term] = true;

        $tf = (int)($tfMap[$term] ?? 0);
        if ($tf <= 0) {
            continue;
        }

        $df = (int)($dfMap[$term] ?? 0);
        // IDF BM25 (non-negative, smoothed)
        $idf = log(1.0 + (($n - $df + 0.5) / ($df + 0.5)));

        $denom = $tf + $k1 * (1.0 - $b + $b * ($avgdl > 0 ? ($docLen / $avgdl) : 1.0));
        if ($denom <= 0.0) {
            continue;
        }
        $score += $idf * (($tf * ($k1 + 1.0)) / $denom);
    }

    return $score;
}

/**
 * Normalisasi skor BM25 ke 0..1.
 */
function bibm25_bm25_norm(array $queryTokens, array $docTokens, array $corpus, float $k1 = 1.2, float $b = 0.75, float $kNorm = 1.0): float
{
    $raw = bibm25_bm25_raw($queryTokens, $docTokens, $corpus, $k1, $b);
    if ($raw <= 0.0) {
        return 0.0;
    }
    $kNorm = $kNorm > 0 ? $kNorm : 1.0;
    return $raw / ($raw + $kNorm);
}

/**
 * Skor hybrid utama: bigram Dice + BM25 (normalized).
 *
 * @param string $query     input user
 * @param string $candidate kandidat (mis. chat_inputs.input)
 * @param array  $corpus    hasil bibm25_build_corpus() dari semua kandidat pada scope topik aktif.
 *                          Jika kosong, BM25 dihitung dari kandidat saja (kurang informatif, tapi aman).
 * @param array  $options   opsional:
 *                          - w_keyword (float, default 0.65)
 *                          - w_bigram  (float, default 0.35)
 *                          - k1, b, k_norm (parameter BM25)
 * @return float 0..1
 */
function bibm25_score(string $query, string $candidate, array $corpus = [], array $options = []): float
{
    $wKeyword = array_key_exists("w_keyword", $options) ? (float)$options["w_keyword"] : 0.65;
    $wBigram  = array_key_exists("w_bigram", $options) ? (float)$options["w_bigram"] : 0.35;
    $k1       = array_key_exists("k1", $options) ? (float)$options["k1"] : 1.2;
    $b        = array_key_exists("b", $options) ? (float)$options["b"] : 0.75;
    $kNorm    = array_key_exists("k_norm", $options) ? (float)$options["k_norm"] : 1.0;

    // Normalisasi bobot jika tidak berjumlah 1 (tetap aman).
    $weightSum = $wKeyword + $wBigram;
    if ($weightSum > 0 && abs($weightSum - 1.0) > 0.0001) {
        $wKeyword /= $weightSum;
        $wBigram  /= $weightSum;
    }

    $qTokens = bibm25_tokens($query);
    $cTokens = bibm25_tokens($candidate);

    // Fallback korpus minimal bila tidak diberikan.
    if (empty($corpus) || !isset($corpus["n"])) {
        $corpus = bibm25_build_corpus([$candidate]);
    }

    $keywordScore = bibm25_bm25_norm($qTokens, $cTokens, $corpus, $k1, $b, $kNorm);
    $bigramScore  = bibm25_dice($query, $candidate);

    $final = ($wKeyword * $keywordScore) + ($wBigram * $bigramScore);

    if ($final < 0.0) {
        return 0.0;
    }
    if ($final > 1.0) {
        return 1.0;
    }
    return $final;
}

/**
 * Helper: hitung skor untuk banyak kandidat sekaligus (lebih efisien untuk BM25).
 *
 * @param string   $query      input user
 * @param string[] $candidates daftar kandidat
 * @param array    $options    sama seperti bibm25_score()
 * @return array<int, array{index:int, candidate:string, score:float}> urut skor desc
 */
function bibm25_rank(string $query, array $candidates, array $options = []): array
{
    $corpus = bibm25_build_corpus(array_map(static fn($c) => (string)$c, $candidates));
    $results = [];

    foreach ($candidates as $index => $candidate) {
        $candidate = (string)$candidate;
        $results[] = [
            "index" => (int)$index,
            "candidate" => $candidate,
            "score" => bibm25_score($query, $candidate, $corpus, $options),
        ];
    }

    usort($results, static function (array $a, array $b): int {
        return $b["score"] <=> $a["score"];
    });

    return $results;
}
