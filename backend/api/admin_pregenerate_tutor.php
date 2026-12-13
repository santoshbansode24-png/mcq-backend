<?php
/**
 * Admin Bulk Pre-Generator for Veeru AI Voice Tutor
 * Pre-generates scripts and Gemini 2.5 Flash TTS audio for chapters in a subject.
 * GET/POST ?subject_id=1&language=mr&mode=FULL&limit=3
 */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/tutor_helpers.php';

$subjectId = isset($_REQUEST['subject_id']) ? intval($_REQUEST['subject_id']) : 0;
$language = strtolower(trim($_REQUEST['language'] ?? 'mr'));
if (!in_array($language, ['mr', 'hi', 'en'], true)) {
    $language = 'mr';
}
$mode = strtoupper(trim($_REQUEST['mode'] ?? 'FULL'));
if (!in_array($mode, ['FULL', 'SHORT_RECALL'], true)) {
    $mode = 'FULL';
}
$limit = max(1, min(10, intval($_REQUEST['limit'] ?? 3)));

if ($subjectId <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Please provide subject_id']);
    exit();
}

try {
    ensureTutorTables($pdo);

    $stmt = $pdo->prepare("
        SELECT c.chapter_id, c.chapter_name
        FROM chapters c
        WHERE c.subject_id = ?
        ORDER BY c.chapter_id ASC
    ");
    $stmt->execute([$subjectId]);
    $chapters = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $processed = [];
    $count = 0;

    foreach ($chapters as $ch) {
        if ($count >= $limit) break;
        $cid = intval($ch['chapter_id']);

        // Check if all topics for this chapter/lang/mode already have audio
        $tStmt = $pdo->prepare("
            SELECT id, topic_index, script_text, audio_path
            FROM chapter_tutor_topics
            WHERE chapter_id = ? AND language = ? AND mode = ?
            ORDER BY topic_index ASC
        ");
        $tStmt->execute([$cid, $language, $mode]);
        $topics = $tStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($topics)) {
            // Trigger get_tutor_session internally via HTTP or skip if not yet scripted
            $processed[] = [
                'chapter_id' => $cid,
                'chapter_name' => $ch['chapter_name'],
                'status' => 'needs_session_init'
            ];
            continue;
        }

        $generatedForChapter = 0;
        foreach ($topics as $t) {
            if (!empty($t['audio_path']) && file_exists(__DIR__ . '/../' . $t['audio_path'])) {
                continue;
            }
            $fname = "ch_{$cid}_{$language}_{$mode}_t{$t['topic_index']}.wav";
            $res = generateGeminiTTSWav($t['script_text'], $language, $fname);
            if ($res) {
                $upd = $pdo->prepare("UPDATE chapter_tutor_topics SET audio_path = ?, duration_sec = ? WHERE id = ?");
                $upd->execute([$res['rel_path'], $res['duration_sec'], $t['id']]);
                $generatedForChapter++;
            }
        }

        if ($generatedForChapter > 0) {
            $count++;
        }
        $processed[] = [
            'chapter_id' => $cid,
            'chapter_name' => $ch['chapter_name'],
            'audio_clips_generated' => $generatedForChapter,
            'total_topics' => count($topics)
        ];
    }

    echo json_encode([
        'status' => 'success',
        'subject_id' => $subjectId,
        'language' => $language,
        'mode' => $mode,
        'processed' => $processed
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
