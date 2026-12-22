<?php
/**
 * Get Veeru AI Tutor Session for a Chapter
 * GET ?chapter_id=1&user_id=1&language=mr&mode=FULL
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

$chapterId = isset($_REQUEST['chapter_id']) ? intval($_REQUEST['chapter_id']) : 0;
$userId = isset($_REQUEST['user_id']) ? intval($_REQUEST['user_id']) : 0;
$language = strtolower(trim($_REQUEST['language'] ?? 'mr'));
if (!in_array($language, ['mr', 'hi', 'en'], true)) {
    $language = 'mr';
}
$mode = strtoupper(trim($_REQUEST['mode'] ?? 'FULL'));
if (!in_array($mode, ['FULL', 'SHORT_RECALL'], true)) {
    $mode = 'FULL';
}

if ($chapterId <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid chapter_id']);
    exit();
}

try {
    ensureTutorTables($pdo);

    // 1. Check if topics already exist in DB
    $stmt = $pdo->prepare("
        SELECT id, topic_index, title, key_terms, script_text, recall_question, audio_path, duration_sec
        FROM chapter_tutor_topics
        WHERE chapter_id = ? AND language = ? AND mode = ?
        ORDER BY topic_index ASC
    ");
    $stmt->execute([$chapterId, $language, $mode]);
    $topics = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 2. If not generated yet, generate structured script via Gemini Flash
    $syllabus = getChapterSyllabusContext($pdo, $chapterId);
    if (!$syllabus['found']) {
        echo json_encode(['status' => 'error', 'message' => 'Chapter not found']);
        exit();
    }

    if (empty($topics)) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Voice lesson not uploaded for this chapter yet.'
        ]);
        exit();
    }

    // 3. Load or initialize student progress
    $lastTopicIndex = 0;
    $completed = false;
    $dailyLiveTurns = 0;
    $today = date('Y-m-d');

    if ($userId > 0 && $mode === 'FULL') {
        $pStmt = $pdo->prepare("SELECT * FROM student_tutor_progress WHERE user_id = ? AND chapter_id = ? AND language = ? LIMIT 1");
        $pStmt->execute([$userId, $chapterId, $language]);
        $prog = $pStmt->fetch(PDO::FETCH_ASSOC);
        if ($prog) {
            $lastTopicIndex = intval($prog['last_topic_index']);
            $completed = (bool)$prog['completed'];
            $dailyLiveTurns = ($prog['last_live_date'] === $today) ? intval($prog['daily_live_turns']) : 0;
        }
    }

    // 4. Generate audio immediately ONLY for the starting topic (for fast load) if missing
    $startPos = 0;
    foreach ($topics as $i => $t) {
        if (intval($t['topic_index']) === $lastTopicIndex) {
            $startPos = $i;
            break;
        }
    }

    if (isset($topics[$startPos]) && empty($topics[$startPos]['audio_path'])) {
        $t = $topics[$startPos];
        $fname = "ch_{$chapterId}_{$language}_{$mode}_t{$t['topic_index']}.wav";
        $audioRes = generateGeminiTTSWav($t['script_text'], $language, $fname);
        if ($audioRes) {
            $upd = $pdo->prepare("UPDATE chapter_tutor_topics SET audio_path = ?, duration_sec = ? WHERE id = ?");
            $upd->execute([$audioRes['rel_path'], $audioRes['duration_sec'], $t['id']]);
            $topics[$startPos]['audio_path'] = $audioRes['rel_path'];
            $topics[$startPos]['duration_sec'] = $audioRes['duration_sec'];
        }
    }

    // 5. Ensure pre-cached praise audio exists (₹0 correct-answer feedback)
    $praiseRelPath = ensurePraiseAudio($language);

    // Format key_terms JSON
    foreach ($topics as &$t) {
        $t['id'] = intval($t['id']);
        $t['topic_index'] = intval($t['topic_index']);
        $t['duration_sec'] = intval($t['duration_sec']);
        $decodedTerms = json_decode($t['key_terms'] ?? '[]', true);
        $t['key_terms'] = is_array($decodedTerms) ? $decodedTerms : [];
    }

    echo json_encode([
        'status' => 'success',
        'data' => [
            'chapter_id' => $chapterId,
            'chapter_name' => $syllabus['chapter_name'],
            'subject_name' => $syllabus['subject_name'],
            'language' => $language,
            'mode' => $mode,
            'topics' => $topics,
            'praise_audio_path' => $praiseRelPath,
            'progress' => [
                'last_topic_index' => $lastTopicIndex,
                'completed' => $completed,
                'daily_live_turns' => $dailyLiveTurns,
                'daily_limit' => VEERU_TUTOR_DAILY_LIMIT,
                'remaining_turns' => max(0, VEERU_TUTOR_DAILY_LIMIT - $dailyLiveTurns)
            ]
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
