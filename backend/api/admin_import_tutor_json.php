<?php
/**
 * Admin Veeru AI Tutor: Import JSON Script (from Free ChatGPT / Gemini Web) -> Save to DB + Generate Sarvam AI Voices
 * POST: chapter_id, language (all|mr|en), json_payload, generate_audio (1|0)
 */
@set_time_limit(300);
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/tutor_helpers.php';

$input = $_POST;
if (empty($input)) {
    $rawBody = file_get_contents('php://input');
    $decodedBody = json_decode($rawBody, true);
    if (is_array($decodedBody)) {
        $input = $decodedBody;
    }
}

$chapterId = intval($input['chapter_id'] ?? 0);
$targetLang = strtolower(trim($input['language'] ?? 'all'));
$generateAudio = ($input['generate_audio'] ?? '1') === '1';
$rawJson = trim((string)($input['json_payload'] ?? ''));

if ($chapterId <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Please select a valid chapter.']);
    exit();
}

if ($rawJson === '') {
    echo json_encode(['status' => 'error', 'message' => 'Please paste the JSON script generated from ChatGPT or Gemini.']);
    exit();
}

try {
    ensureTutorTables($pdo);

    $syllabus = getChapterSyllabusContext($pdo, $chapterId);
    if (!$syllabus['found']) {
        echo json_encode(['status' => 'error', 'message' => 'Chapter not found in database.']);
        exit();
    }

    // Decode HTML entities & strip markdown line-end backslashes / code fences
    $cleanJson = $rawJson;
    if (strpos($cleanJson, '&#') !== false || strpos($cleanJson, '&quot;') !== false || strpos($cleanJson, '&nbsp;') !== false) {
        $cleanJson = html_entity_decode($cleanJson, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cleanJson = str_replace("\xC2\xA0", ' ', $cleanJson);
    }
    $cleanJson = preg_replace('/\\\\(\r?\n)/', '$1', $cleanJson);
    $cleanJson = preg_replace('/\\\\(?!["\\\\\/bfnrtu])/', '', $cleanJson);
    $cleanJson = preg_replace('/^```(?:json)?\s*/i', '', $cleanJson);
    $cleanJson = preg_replace('/\s*```$/', '', $cleanJson);
    $cleanJson = preg_replace('/,\s*([\]}])/m', '$1', $cleanJson);
    $parsed = json_decode($cleanJson, true);
    if (!is_array($parsed) && preg_match('/\{.*\}/s', $cleanJson, $m)) {
        $parsed = json_decode(preg_replace('/,\s*([\]}])/m', '$1', $m[0]), true);
    }

    if (!is_array($parsed)) {
        throw new Exception('Invalid JSON format. Please copy the complete JSON object from ChatGPT / Gemini.');
    }

    // Support both multi-language JSON ({ "mr": {...}, "en": {...} })
    // and single-language JSON ({ "full_topics": [...], "short_recall": {...} })
    $langPayloads = [];
    if (isset($parsed['mr']) || isset($parsed['en'])) {
        foreach (['mr', 'en'] as $lc) {
            if (!empty($parsed[$lc]) && is_array($parsed[$lc])) {
                $langPayloads[$lc] = $parsed[$lc];
            }
        }
    } elseif (isset($parsed['full_topics']) || isset($parsed['short_recall']) || isset($parsed['topics'])) {
        $lc = in_array($targetLang, ['mr', 'en'], true) ? $targetLang : 'mr';
        if (isset($parsed['topics']) && !isset($parsed['full_topics'])) {
            $parsed['full_topics'] = $parsed['topics'];
        }
        $langPayloads[$lc] = $parsed;
    }

    if (empty($langPayloads)) {
        throw new Exception('JSON must contain "full_topics" / "short_recall" or language keys ("mr", "en").');
    }

    $ins = $pdo->prepare("
        INSERT INTO chapter_tutor_topics (chapter_id, language, mode, topic_index, title, key_terms, script_text, recall_question, audio_path, duration_sec)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, 0)
        ON DUPLICATE KEY UPDATE
            title = VALUES(title),
            key_terms = VALUES(key_terms),
            script_text = VALUES(script_text),
            recall_question = VALUES(recall_question),
            audio_path = NULL,
            duration_sec = 0
    ");

    $summary = [];

    foreach ($langPayloads as $langCode => $langData) {
        $savedTopics = 0;
        $audioCount = 0;

        $fullTopics = $langData['full_topics'] ?? [];
        if (is_array($fullTopics)) {
            foreach ($fullTopics as $t) {
                if (!is_array($t)) continue;
                $idx = intval($t['topic_index'] ?? 0);
                $title = trim((string)($t['title'] ?? 'Topic'));
                $terms = json_encode($t['key_terms'] ?? [], JSON_UNESCAPED_UNICODE);
                $script = trim((string)($t['script_text'] ?? ''));
                $rq = trim((string)($t['recall_question'] ?? ''));
                if ($script !== '') {
                    $ins->execute([$chapterId, $langCode, 'FULL', $idx, $title, $terms, $script, $rq]);
                    $savedTopics++;
                }
            }
        }

        $shortRecall = $langData['short_recall'] ?? null;
        if (is_array($shortRecall) && !empty($shortRecall['script_text'])) {
            $title = trim((string)($shortRecall['title'] ?? ('Quick Revision: ' . $syllabus['chapter_name'])));
            $terms = json_encode($shortRecall['key_terms'] ?? [], JSON_UNESCAPED_UNICODE);
            $script = trim((string)$shortRecall['script_text']);
            $rq = trim((string)($shortRecall['recall_question'] ?? ''));
            $ins->execute([$chapterId, $langCode, 'SHORT_RECALL', 0, $title, $terms, $script, $rq]);
            $savedTopics++;
        }

        if ($generateAudio && $savedTopics > 0) {
            $tStmt = $pdo->prepare("SELECT id, topic_index, mode, script_text FROM chapter_tutor_topics WHERE chapter_id = ? AND language = ? ORDER BY mode ASC, topic_index ASC");
            $tStmt->execute([$chapterId, $langCode]);
            $rows = $tStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $fname = "ch_{$chapterId}_{$langCode}_{$row['mode']}_t{$row['topic_index']}.wav";
                $audioRes = generateGeminiTTSWav($row['script_text'], $langCode, $fname);
                if ($audioRes) {
                    $upd = $pdo->prepare("UPDATE chapter_tutor_topics SET audio_path = ?, duration_sec = ? WHERE id = ?");
                    $upd->execute([$audioRes['rel_path'], $audioRes['duration_sec'], $row['id']]);
                    $audioCount++;
                }
            }
            ensurePraiseAudio($langCode);
        }

        $summary[$langCode] = [
            'topics_saved' => $savedTopics,
            'audio_generated' => $audioCount
        ];
    }

    echo json_encode([
        'status' => 'success',
        'message' => 'Script imported and voices generated successfully!',
        'summary' => $summary
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
