<?php
/**
 * On-Demand MCQ Marathi Translation API
 * Translates MCQs (question, options A-D, explanation) to Marathi using Gemini AI
 * and persists the translations into the `mcqs` table so future fetches are instant.
 */
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/cors_middleware.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ai_config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse('error', 'Only POST requests are allowed', null, 405);
}

$input = json_decode(file_get_contents('php://input'), true);
$mcqs = $input['mcqs'] ?? [];

if (!is_array($mcqs) || empty($mcqs)) {
    sendResponse('error', 'mcqs array is required', null, 400);
}

// Cap batch size to 15 MCQs per request to keep latency fast
$mcqs = array_slice($mcqs, 0, 15);

try {
    $mcqIds = array_values(array_filter(array_map(function ($m) {
        return intval($m['mcq_id'] ?? 0);
    }, $mcqs)));

    // 1. Check DB first for any existing Marathi translations
    $existingMr = [];
    if (!empty($mcqIds)) {
        $placeholders = implode(',', array_fill(0, count($mcqIds), '?'));
        $stmt = $pdo->prepare("
            SELECT mcq_id, question_mr, option_a_mr, option_b_mr, option_c_mr, option_d_mr, explanation_mr
            FROM mcqs
            WHERE mcq_id IN ($placeholders)
        ");
        $stmt->execute($mcqIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['question_mr'])) {
                $existingMr[intval($row['mcq_id'])] = $row;
            }
        }
    }

    $toTranslate = [];
    $resultMap = [];

    foreach ($mcqs as $m) {
        $id = intval($m['mcq_id'] ?? 0);
        if ($id > 0 && isset($existingMr[$id])) {
            $mr = $existingMr[$id];
            $resultMap[$id] = [
                'mcq_id' => $id,
                'question' => $mr['question_mr'],
                'option_a' => !empty($mr['option_a_mr']) ? $mr['option_a_mr'] : ($m['option_a'] ?? ''),
                'option_b' => !empty($mr['option_b_mr']) ? $mr['option_b_mr'] : ($m['option_b'] ?? ''),
                'option_c' => !empty($mr['option_c_mr']) ? $mr['option_c_mr'] : ($m['option_c'] ?? ''),
                'option_d' => !empty($mr['option_d_mr']) ? $mr['option_d_mr'] : ($m['option_d'] ?? ''),
                'explanation' => !empty($mr['explanation_mr']) ? $mr['explanation_mr'] : ($m['explanation'] ?? ''),
                'has_mr' => true
            ];
        } else {
            $toTranslate[] = [
                'mcq_id' => $id,
                'question' => $m['question'] ?? '',
                'option_a' => $m['option_a'] ?? '',
                'option_b' => $m['option_b'] ?? '',
                'option_c' => $m['option_c'] ?? '',
                'option_d' => $m['option_d'] ?? '',
                'explanation' => $m['explanation'] ?? ''
            ];
        }
    }

    // 2. Translate missing MCQs via Gemini API
    if (!empty($toTranslate)) {
        $payloadJson = json_encode($toTranslate, JSON_UNESCAPED_UNICODE);
        $prompt = <<<PROMPT
You are an expert educational translator for Maharashtra State Board / school & computer-course students.
Translate the following array of MCQs from English into natural, clear, accurate Marathi (मराठी).

Rules:
1. Translate "question", "option_a", "option_b", "option_c", "option_d", and "explanation" into Marathi.
2. Keep standard technical terms, software names, keyboard shortcuts, formulas, or proper nouns clear (you may keep terms like "MS Word", "Ctrl+C", "CPU", "RAM" in English or Devanagari+English if helpful for students).
3. Keep the exact same "mcq_id" for each item.
4. Return ONLY a valid JSON array of objects with keys: "mcq_id", "question", "option_a", "option_b", "option_c", "option_d", "explanation".

Input MCQs:
$payloadJson
PROMPT;

        $aiRaw = callGeminiAPI($prompt, [
            'temperature' => 0.2,
            'maxOutputTokens' => 4096,
            'responseMimeType' => 'application/json'
        ]);

        // Strip markdown fences if any
        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($aiRaw));
        $translatedList = json_decode($cleaned, true);

        if (!is_array($translatedList)) {
            throw new Exception('Invalid JSON returned from translation AI');
        }

        $updateStmt = $pdo->prepare("
            UPDATE mcqs
            SET question_mr = ?,
                option_a_mr = ?,
                option_b_mr = ?,
                option_c_mr = ?,
                option_d_mr = ?,
                explanation_mr = ?
            WHERE mcq_id = ?
        ");

        foreach ($translatedList as $item) {
            $id = intval($item['mcq_id'] ?? 0);
            if ($id <= 0) continue;

            $qMr = trim($item['question'] ?? '');
            $aMr = trim($item['option_a'] ?? '');
            $bMr = trim($item['option_b'] ?? '');
            $cMr = trim($item['option_c'] ?? '');
            $dMr = trim($item['option_d'] ?? '');
            $eMr = trim($item['explanation'] ?? '');

            if (!empty($qMr)) {
                try {
                    $updateStmt->execute([$qMr, $aMr, $bMr, $cMr, $dMr, $eMr, $id]);
                } catch (PDOException $dbErr) {
                    error_log("MCQ MR DB save failed for {$id}: " . $dbErr->getMessage());
                }
            }

            $resultMap[$id] = [
                'mcq_id' => $id,
                'question' => $qMr,
                'option_a' => $aMr,
                'option_b' => $bMr,
                'option_c' => $cMr,
                'option_d' => $dMr,
                'explanation' => $eMr,
                'has_mr' => !empty($qMr)
            ];
        }
    }

    // Preserve original input order
    $final = [];
    foreach ($mcqs as $m) {
        $id = intval($m['mcq_id'] ?? 0);
        if ($id > 0 && isset($resultMap[$id])) {
            $final[] = array_merge($m, $resultMap[$id]);
        } else {
            $final[] = $m;
        }
    }

    sendResponse('success', 'MCQs translated to Marathi', $final, 200);

} catch (Exception $e) {
    error_log('Translate MCQs Error: ' . $e->getMessage());
    sendResponse('error', 'Translation failed: ' . $e->getMessage(), null, 500);
}
?>
