<?php
/**
 * Admin Veeru AI Tutor: Upload Chapter PDF -> Extract Content -> Generate All 3 Languages (MR, HI, EN) + Voices
 * POST multipart/form-data: chapter_id, pdf_file, pdf_language (auto|en|mr|hi), generate_audio (1|0)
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

$chapterId = intval($_POST['chapter_id'] ?? 0);
$pdfLangHint = trim($_POST['pdf_language'] ?? 'auto');
$generateAudio = ($_POST['generate_audio'] ?? '1') === '1';

if ($chapterId <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Please select a valid chapter.']);
    exit();
}

if (empty($_FILES['pdf_file']['tmp_name']) || !is_uploaded_file($_FILES['pdf_file']['tmp_name'])) {
    echo json_encode(['status' => 'error', 'message' => 'Please upload a Chapter PDF file.']);
    exit();
}

$ext = strtolower(pathinfo($_FILES['pdf_file']['name'] ?? '', PATHINFO_EXTENSION));
if ($ext !== 'pdf') {
    echo json_encode(['status' => 'error', 'message' => 'Only PDF files are allowed.']);
    exit();
}

try {
    ensureTutorTables($pdo);

    $syllabus = getChapterSyllabusContext($pdo, $chapterId);
    if (!$syllabus['found']) {
        echo json_encode(['status' => 'error', 'message' => 'Chapter not found in database.']);
        exit();
    }

    $pdfBytes = file_get_contents($_FILES['pdf_file']['tmp_name']);
    if ($pdfBytes === false || strlen($pdfBytes) < 100) {
        throw new Exception('Uploaded PDF appears empty or unreadable.');
    }

    $apiKey = GEMINI_API_KEY;
    if (empty($apiKey)) {
        throw new Exception('GEMINI_API_KEY is not configured.');
    }

    $languages = [
        'mr' => 'Marathi',
        'hi' => 'Hindi',
        'en' => 'English'
    ];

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
    $pdfBase64 = base64_encode($pdfBytes);
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);

    foreach ($languages as $langCode => $langName) {
        $prompt = <<<PROMPT
You are 'Veeru', a warm, empathetic, expert AI Tutor for Indian school students (Grades 1 to 10).
Read the attached Chapter PDF (Source PDF language hint: {$pdfLangHint}; Chapter: {$syllabus['chapter_name']}; Subject: {$syllabus['subject_name']}).

YOUR TASK:
Create an interactive voice lesson in **{$langName}** covering the entire chapter from the PDF.

CRITICAL RULES (DO NOT VIOLATE):
1. **Bilingual Technical Terms Rule:** Write the conversational explanation in **{$langName}**, BUT **ALWAYS retain ALL technical, scientific, mathematical, and important textbook/exam terms in English** (for example: Photosynthesis, Gravity, Denominator, Friction, Mitochondria, Equation, Velocity) regardless of whether the PDF is in English, Marathi, or Hindi.
2. **Pure Spoken Audio Style:** ZERO formatting symbols! NO bullet points, NO asterisks (*), NO hashtags (#), NO markdown bolding, NO emojis. Use commas and ellipses (...) for natural human breathing pauses and conversational fillers matching {$langName}.
3. **FULL Mode Topics (`full_topics`):**
   - `topic_index: 0`: Warm Big-Picture Introduction (3-4 sentences on why this chapter matters in real life, asking if ready for Topic 1).
   - `topic_index: 1..N` (3 to 5 micro-topics covering the whole PDF): Each explains ONE concept in 80-110 words with 1 relatable Indian daily-life example (cricket, kitchen, monsoon, local transport) and ends with 1 simple Active Recall question.
   - `topic_index: 99`: End-of-Chapter Big & Short Recall (140-180 words connecting all major concepts + rapid must-remember exam points).
4. **SHORT_RECALL Mode (`short_recall`):**
   - 1 crisp 150-220 word high-energy summary of all core formulas, definitions, and key exam points from the PDF, ending with 2 rapid-fire revision questions.

Return ONLY valid JSON with this exact schema:
{
  "full_topics": [
    {
      "topic_index": 0,
      "title": "Topic Title",
      "key_terms": ["English Term 1", "English Term 2"],
      "script_text": "Spoken script in {$langName} with English technical terms...",
      "recall_question": "Question text or empty string"
    }
  ],
  "short_recall": {
    "title": "Quick Revision: {$syllabus['chapter_name']}",
    "key_terms": ["Formula 1", "Key Term 2"],
    "script_text": "150-220 word crisp spoken summary + 2 rapid-fire questions...",
    "recall_question": "The 2 rapid-fire questions"
  }
}
PROMPT;

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        [
                            'inlineData' => [
                                'mimeType' => 'application/pdf',
                                'data' => $pdfBase64
                            ]
                        ],
                        ['text' => $prompt]
                    ]
                ]
            ],
            'generationConfig' => [
                'temperature' => 0.5,
                'maxOutputTokens' => 8192,
                'responseMimeType' => 'application/json'
            ]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_TIMEOUT, 90);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            throw new Exception("Gemini cURL error ($langCode): $err");
        }
        $data = json_decode($resp, true);
        if ($code !== 200 || empty($data['candidates'][0]['content']['parts'][0]['text'])) {
            $msg = $data['error']['message'] ?? substr($resp, 0, 300);
            throw new Exception("Gemini PDF extraction failed for {$langName} ($code): $msg");
        }

        $parsed = json_decode($data['candidates'][0]['content']['parts'][0]['text'], true);
        if (!is_array($parsed)) {
            throw new Exception("Invalid JSON returned by Gemini for {$langName}.");
        }

        $topicsSaved = 0;
        $audioGenerated = 0;

        // Save FULL topics
        foreach (($parsed['full_topics'] ?? []) as $t) {
            $idx = intval($t['topic_index'] ?? 0);
            $title = trim($t['title'] ?? 'Topic');
            $terms = json_encode($t['key_terms'] ?? [], JSON_UNESCAPED_UNICODE);
            $script = trim($t['script_text'] ?? '');
            $rq = trim($t['recall_question'] ?? '');
            if ($script === '') continue;

            $ins->execute([$chapterId, $langCode, 'FULL', $idx, $title, $terms, $script, $rq]);
            $topicsSaved++;

            if ($generateAudio) {
                $fname = "ch_{$chapterId}_{$langCode}_FULL_t{$idx}.wav";
                $audioRes = generateGeminiTTSWav($script, $langCode, $fname);
                if ($audioRes) {
                    $upd = $pdo->prepare("UPDATE chapter_tutor_topics SET audio_path = ?, duration_sec = ? WHERE chapter_id = ? AND language = ? AND mode = 'FULL' AND topic_index = ?");
                    $upd->execute([$audioRes['rel_path'], $audioRes['duration_sec'], $chapterId, $langCode, $idx]);
                    $audioGenerated++;
                }
            }
        }

        // Save SHORT_RECALL
        if (!empty($parsed['short_recall']['script_text'])) {
            $sr = $parsed['short_recall'];
            $title = trim($sr['title'] ?? 'Quick Revision');
            $terms = json_encode($sr['key_terms'] ?? [], JSON_UNESCAPED_UNICODE);
            $script = trim($sr['script_text']);
            $rq = trim($sr['recall_question'] ?? '');

            $ins->execute([$chapterId, $langCode, 'SHORT_RECALL', 0, $title, $terms, $script, $rq]);
            $topicsSaved++;

            if ($generateAudio) {
                $fname = "ch_{$chapterId}_{$langCode}_SHORT_RECALL_t0.wav";
                $audioRes = generateGeminiTTSWav($script, $langCode, $fname);
                if ($audioRes) {
                    $upd = $pdo->prepare("UPDATE chapter_tutor_topics SET audio_path = ?, duration_sec = ? WHERE chapter_id = ? AND language = ? AND mode = 'SHORT_RECALL' AND topic_index = 0");
                    $upd->execute([$audioRes['rel_path'], $audioRes['duration_sec'], $chapterId, $langCode]);
                    $audioGenerated++;
                }
            }
        }

        ensurePraiseAudio($langCode);

        $summary[$langCode] = [
            'language' => $langName,
            'topics_saved' => $topicsSaved,
            'audio_generated' => $audioGenerated
        ];
    }

    echo json_encode([
        'status' => 'success',
        'message' => 'Chapter PDF extracted and all 3 languages (Marathi, Hindi, English) generated!',
        'chapter_id' => $chapterId,
        'chapter_name' => $syllabus['chapter_name'],
        'summary' => $summary
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
