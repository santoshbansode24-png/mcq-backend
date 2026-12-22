<?php
/**
 * Veeru AI Tutor Live Interaction (Interrupt Doubt / Active Recall Answer Check)
 * Accepts multipart/form-data (audio file + metadata) OR JSON (text + metadata).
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

$inputData = $_POST;
if (empty($inputData)) {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (is_array($json)) {
        $inputData = $json;
    }
}

$userId = intval($inputData['user_id'] ?? 0);
$chapterId = intval($inputData['chapter_id'] ?? 0);
$topicIndex = intval($inputData['topic_index'] ?? 0);
$language = strtolower(trim($inputData['language'] ?? 'mr'));
if (!in_array($language, ['mr', 'hi', 'en'], true)) {
    $language = 'mr';
}
$interactionType = trim($inputData['interaction_type'] ?? 'doubt'); // 'doubt' | 'answer_check'
$studentText = trim($inputData['text'] ?? '');
$studentName = trim($inputData['student_name'] ?? 'Student');

if ($chapterId <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid chapter_id']);
    exit();
}

try {
    ensureTutorTables($pdo);

    // 1. Check & enforce daily live turn limit for cost control
    $today = date('Y-m-d');
    $dailyTurns = 0;
    if ($userId > 0) {
        $pStmt = $pdo->prepare("SELECT daily_live_turns, last_live_date FROM student_tutor_progress WHERE user_id = ? AND chapter_id = ? AND language = ? LIMIT 1");
        $pStmt->execute([$userId, $chapterId, $language]);
        $prog = $pStmt->fetch(PDO::FETCH_ASSOC);
        if ($prog && $prog['last_live_date'] === $today) {
            $dailyTurns = intval($prog['daily_live_turns']);
        }
        if ($dailyTurns >= VEERU_TUTOR_DAILY_LIMIT) {
            echo json_encode([
                'status' => 'limit_reached',
                'message' => 'Daily live voice doubt limit reached. You can still continue listening to all chapter topics!',
                'remaining_turns' => 0
            ]);
            exit();
        }
    }

    // 2. Fetch active topic context ONLY (~200 tokens for smart RAG & low cost)
    $tStmt = $pdo->prepare("
        SELECT title, script_text, recall_question
        FROM chapter_tutor_topics
        WHERE chapter_id = ? AND language = ? AND topic_index = ?
        LIMIT 1
    ");
    $tStmt->execute([$chapterId, $language, $topicIndex]);
    $topic = $tStmt->fetch(PDO::FETCH_ASSOC);
    if (!$topic) {
        $syllabus = getChapterSyllabusContext($pdo, $chapterId);
        $topicContext = $syllabus['context_text'] ?? 'General school lesson';
        $recallQ = '';
    } else {
        $topicContext = "Topic Title: {$topic['title']}\nLesson Content: {$topic['script_text']}";
        $recallQ = $topic['recall_question'] ?? '';
    }

    // 3. Prepare multimodal parts (Audio from Mic OR Text)
    $langName = $language === 'mr' ? 'Marathi' : ($language === 'hi' ? 'Hindi' : 'English');
    $systemInstruction = <<<SYS
You are 'Veeru', a warm, empathetic Indian school AI Tutor for Grades 1-10 talking to {$studentName}.
Current Mode: {$interactionType}.
Language: {$langName} (ALWAYS keep core scientific/math technical terms in English).

STRICT RULES:
- Ground your reply ONLY in this active topic context:
{$topicContext}
- Active Question asked to student (if any): {$recallQ}
- If student asks about movies, games, or off-topic things, politely decline in 1 sentence and steer back to this topic.
- If interaction_type is 'answer_check':
  * If correct (or mostly right): set concept_mastered=true, next_action="NEXT_TOPIC", praise warmly in 1-2 short sentences.
  * If incorrect or confused: NEVER say "Wrong". Encourage them, give a simpler Indian daily-life example in 45-65 words, set concept_mastered=false, next_action="RE_EXPLAIN".
- If interaction_type is 'doubt':
  * Answer the student's doubt clearly in 45-70 words using a simple analogy, then ask if they are ready to continue. Set concept_mastered=false, next_action="WAIT_FOR_ANSWER".
- ZERO markdown, NO bullets, NO asterisks (*), NO emojis. Write purely for spoken audio.

Return ONLY valid JSON:
{
  "student_transcript": "Brief summary of what student said",
  "reply_text": "Spoken response in {$langName}",
  "concept_mastered": true or false,
  "next_action": "NEXT_TOPIC" or "RE_EXPLAIN" or "WAIT_FOR_ANSWER"
}
SYS;

    $parts = [['text' => $systemInstruction]];
    $uploadedAudioPath = null;
    $uploadedAudioMime = 'audio/mp4';

    if (!empty($_FILES['audio']['tmp_name']) && is_uploaded_file($_FILES['audio']['tmp_name'])) {
        $uploadedAudioPath = $_FILES['audio']['tmp_name'];
        $audioBytes = file_get_contents($uploadedAudioPath);
        $mimeType = $_FILES['audio']['type'] ?: 'audio/mp4';
        // Normalize common Android/iOS Expo AV extensions
        $ext = strtolower(pathinfo($_FILES['audio']['name'] ?? '', PATHINFO_EXTENSION));
        if ($ext === 'm4a' || $ext === 'mp4') {
            $mimeType = 'audio/mp4';
        } elseif ($ext === 'wav') {
            $mimeType = 'audio/wav';
        } elseif ($ext === '3gp') {
            $mimeType = 'audio/3gpp';
        } elseif ($ext === 'webm') {
            $mimeType = 'audio/webm';
        }
        $uploadedAudioMime = $mimeType;
        $parts[] = [
            'inlineData' => [
                'mimeType' => $mimeType,
                'data' => base64_encode($audioBytes)
            ]
        ];
        $parts[] = ['text' => "Listen to the student's audio above and respond following the JSON schema."];
    } elseif ($studentText !== '') {
        $parts[] = ['text' => "Student says: " . $studentText];
    } else {
        echo json_encode(['status' => 'error', 'message' => 'No audio or text provided']);
        exit();
    }

    // 4. Call Gemini 2.5 Flash, with automatic Sarvam STT + Sarvam Chat fallback
    $aiResult = null;
    $apiKey = GEMINI_API_KEY;
    if (!empty($apiKey)) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);
        $payload = [
            'contents' => [['parts' => $parts]],
            'generationConfig' => [
                'temperature' => 0.5,
                'maxOutputTokens' => 512,
                'responseMimeType' => 'application/json'
            ]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_TIMEOUT, 45);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200) {
            $data = json_decode($resp, true);
            $rawJson = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
            $parsed = json_decode($rawJson, true);
            if (is_array($parsed)) {
                $aiResult = $parsed;
            }
        }
    }

    if (!is_array($aiResult)) {
        $sarvamKey = getSarvamApiKey();
        if ($sarvamKey === '') {
            throw new Exception("AI service unavailable.");
        }

        $transcriptForLLM = $studentText;
        if ($uploadedAudioPath !== null) {
            $sttLang = $language === 'mr' ? 'mr-IN' : ($language === 'hi' ? 'hi-IN' : 'en-IN');
            $cFile = new CURLFile($uploadedAudioPath, $uploadedAudioMime, basename($_FILES['audio']['name'] ?? 'audio.m4a'));
            $chStt = curl_init('https://api.sarvam.ai/speech-to-text');
            curl_setopt_array($chStt, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['api-subscription-key: ' . $sarvamKey],
                CURLOPT_POSTFIELDS => [
                    'file' => $cFile,
                    'model' => 'saarika:v2.5',
                    'language_code' => $sttLang,
                ],
                CURLOPT_TIMEOUT => 35,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $sttResp = curl_exec($chStt);
            $sttCode = curl_getinfo($chStt, CURLINFO_HTTP_CODE);
            curl_close($chStt);
            $sttData = json_decode((string)$sttResp, true);
            if ($sttCode === 200 && !empty($sttData['transcript'])) {
                $transcriptForLLM = trim($sttData['transcript']);
            } else {
                $transcriptForLLM = 'Student spoke a voice message about the topic.';
            }
        }

        $fallbackPrompt = $systemInstruction . "\n\nStudent says: " . $transcriptForLLM;
        $aiResult = callSarvamChatJSON($fallbackPrompt, 512);
        if (empty($aiResult['student_transcript']) && $transcriptForLLM !== '') {
            $aiResult['student_transcript'] = $transcriptForLLM;
        }
    }

    $replyText = trim($aiResult['reply_text'] ?? '');
    $conceptMastered = (bool)($aiResult['concept_mastered'] ?? false);
    $nextAction = $aiResult['next_action'] ?? 'WAIT_FOR_ANSWER';
    $studentTranscript = trim($aiResult['student_transcript'] ?? $studentText);

    // 5. Cost Optimization:
    // If answer_check && concept_mastered === true, frontend can play pre-cached praise audio (₹0)!
    // Otherwise generate custom reply audio (Sarvam MP3 / Gemini WAV).
    $usePraiseAudio = ($interactionType === 'answer_check' && $conceptMastered);
    $replyAudioBase64 = null;
    $audioMime = 'audio/mpeg';
    if (!$usePraiseAudio && $replyText !== '') {
        $audioOut = generateTutorReplyAudio($replyText, $language);
        if ($audioOut) {
            $replyAudioBase64 = $audioOut['base64'];
            $audioMime = $audioOut['mime'];
        }
    }

    // 6. Update student daily live turn count
    $newTurns = $dailyTurns + 1;
    if ($userId > 0) {
        $uStmt = $pdo->prepare("
            INSERT INTO student_tutor_progress (user_id, chapter_id, language, last_topic_index, daily_live_turns, last_live_date)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                daily_live_turns = IF(last_live_date = VALUES(last_live_date), daily_live_turns + 1, 1),
                last_live_date = VALUES(last_live_date)
        ");
        $uStmt->execute([$userId, $chapterId, $language, $topicIndex, 1, $today]);
    }

    echo json_encode([
        'status' => 'success',
        'data' => [
            'student_transcript' => $studentTranscript,
            'reply_text' => $replyText,
            'concept_mastered' => $conceptMastered,
            'next_action' => $nextAction,
            'use_praise_audio' => $usePraiseAudio,
            'reply_audio_base64' => $replyAudioBase64,
            'audio_mime' => $audioMime,
            'remaining_turns' => max(0, VEERU_TUTOR_DAILY_LIMIT - $newTurns)
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
