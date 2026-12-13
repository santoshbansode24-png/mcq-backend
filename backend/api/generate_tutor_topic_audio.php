<?php
/**
 * Background Prefetch: Generate & cache Gemini 2.5 Flash TTS audio for a single topic_id.
 * POST / GET ?topic_id=123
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

$topicId = isset($_REQUEST['topic_id']) ? intval($_REQUEST['topic_id']) : 0;
if ($topicId <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid topic_id']);
    exit();
}

try {
    ensureTutorTables($pdo);

    $stmt = $pdo->prepare("SELECT * FROM chapter_tutor_topics WHERE id = ? LIMIT 1");
    $stmt->execute([$topicId]);
    $topic = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$topic) {
        echo json_encode(['status' => 'error', 'message' => 'Topic not found']);
        exit();
    }

    if (!empty($topic['audio_path']) && file_exists(__DIR__ . '/../' . $topic['audio_path'])) {
        echo json_encode([
            'status' => 'success',
            'data' => [
                'topic_id' => $topicId,
                'audio_path' => $topic['audio_path'],
                'duration_sec' => intval($topic['duration_sec']),
                'cached' => true
            ]
        ]);
        exit();
    }

    $fname = "ch_{$topic['chapter_id']}_{$topic['language']}_{$topic['mode']}_t{$topic['topic_index']}.wav";
    $audioRes = generateGeminiTTSWav($topic['script_text'], $topic['language'], $fname);
    if (!$audioRes) {
        throw new Exception("Failed to generate TTS audio.");
    }

    $upd = $pdo->prepare("UPDATE chapter_tutor_topics SET audio_path = ?, duration_sec = ? WHERE id = ?");
    $upd->execute([$audioRes['rel_path'], $audioRes['duration_sec'], $topicId]);

    echo json_encode([
        'status' => 'success',
        'data' => [
            'topic_id' => $topicId,
            'audio_path' => $audioRes['rel_path'],
            'duration_sec' => $audioRes['duration_sec'],
            'cached' => false
        ]
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
