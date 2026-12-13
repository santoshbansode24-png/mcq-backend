<?php
/**
 * Save Student Tutor Progress (Zero-Repeat Resume)
 * POST { user_id, chapter_id, language, last_topic_index, total_topics, completed }
 */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/tutor_helpers.php';

$input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$userId = intval($input['user_id'] ?? 0);
$chapterId = intval($input['chapter_id'] ?? 0);
$language = strtolower(trim($input['language'] ?? 'mr'));
if (!in_array($language, ['mr', 'hi', 'en'], true)) {
    $language = 'mr';
}
$lastTopicIndex = intval($input['last_topic_index'] ?? 0);
$totalTopics = intval($input['total_topics'] ?? 0);
$completed = !empty($input['completed']) ? 1 : 0;

if ($userId <= 0 || $chapterId <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid user_id or chapter_id']);
    exit();
}

try {
    ensureTutorTables($pdo);

    $stmt = $pdo->prepare("
        INSERT INTO student_tutor_progress (user_id, chapter_id, language, last_topic_index, total_topics, completed)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            last_topic_index = VALUES(last_topic_index),
            total_topics = GREATEST(total_topics, VALUES(total_topics)),
            completed = GREATEST(completed, VALUES(completed))
    ");
    $stmt->execute([$userId, $chapterId, $language, $lastTopicIndex, $totalTopics, $completed]);

    echo json_encode(['status' => 'success']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
