<?php
/**
 * Veeru AI Voice Tutor - Shared Helpers
 * Handles table auto-creation, chapter context extraction, Gemini Flash script segmentation,
 * and Gemini 2.5 Flash TTS audio generation & caching.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ai_config.php';

define('VEERU_TUTOR_AUDIO_DIR', __DIR__ . '/../uploads/tutor_audio');
define('VEERU_TUTOR_DAILY_LIMIT', 20);

/**
 * Ensure tutor tables exist (safe idempotent migration).
 */
function ensureTutorTables(PDO $pdo) {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS chapter_tutor_topics (
            id INT AUTO_INCREMENT PRIMARY KEY,
            chapter_id INT NOT NULL,
            language VARCHAR(10) NOT NULL DEFAULT 'mr',
            mode VARCHAR(20) NOT NULL DEFAULT 'FULL',
            topic_index INT NOT NULL DEFAULT 0,
            title VARCHAR(255) NOT NULL,
            key_terms TEXT NULL,
            script_text TEXT NOT NULL,
            recall_question TEXT NULL,
            audio_path VARCHAR(500) NULL,
            duration_sec INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_chapter_lang_mode_topic (chapter_id, language, mode, topic_index),
            INDEX idx_chapter_lang_mode (chapter_id, language, mode)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS student_tutor_progress (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            chapter_id INT NOT NULL,
            language VARCHAR(10) NOT NULL DEFAULT 'mr',
            last_topic_index INT NOT NULL DEFAULT 0,
            total_topics INT NOT NULL DEFAULT 0,
            completed TINYINT(1) NOT NULL DEFAULT 0,
            daily_live_turns INT NOT NULL DEFAULT 0,
            last_live_date DATE NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_user_chapter_lang (user_id, chapter_id, language)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

/**
 * Fetch chapter title, subject name, and available syllabus text (quick_revision / mcqs).
 */
function getChapterSyllabusContext(PDO $pdo, int $chapterId): array {
    $stmt = $pdo->prepare("
        SELECT c.chapter_id, c.chapter_name, c.description, s.subject_name
        FROM chapters c
        LEFT JOIN subjects s ON c.subject_id = s.subject_id
        WHERE c.chapter_id = ?
        LIMIT 1
    ");
    $stmt->execute([$chapterId]);
    $chapter = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$chapter) {
        return ['found' => false];
    }

    $contextParts = [];
    $contextParts[] = "Subject: " . ($chapter['subject_name'] ?? 'General');
    $contextParts[] = "Chapter: " . ($chapter['chapter_name'] ?? '');
    if (!empty($chapter['description'])) {
        $contextParts[] = "Description: " . $chapter['description'];
    }

    // Pull existing Quick Revision summary & key points if available
    try {
        $qrStmt = $pdo->prepare("SELECT title, summary, key_points FROM quick_revision WHERE chapter_id = ? ORDER BY created_at DESC LIMIT 1");
        $qrStmt->execute([$chapterId]);
        $qr = $qrStmt->fetch(PDO::FETCH_ASSOC);
        if ($qr) {
            if (!empty($qr['summary'])) {
                $contextParts[] = "Summary: " . strip_tags($qr['summary']);
            }
            if (!empty($qr['key_points'])) {
                $kps = json_decode($qr['key_points'], true);
                if (is_array($kps) && count($kps) > 0) {
                    $contextParts[] = "Key Points:\n- " . implode("\n- ", array_slice($kps, 0, 20));
                }
            }
        }
    } catch (Throwable $e) {
        // Non-fatal if quick_revision table differs
    }

    // Pull sample MCQs to ground key exam concepts if quick_revision was sparse
    try {
        $mcqStmt = $pdo->prepare("SELECT question, explanation FROM mcqs WHERE chapter_id = ? LIMIT 12");
        $mcqStmt->execute([$chapterId]);
        $mcqs = $mcqStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($mcqs) {
            $lines = [];
            foreach ($mcqs as $m) {
                $q = trim(strip_tags($m['question'] ?? ''));
                $exp = trim(strip_tags($m['explanation'] ?? ''));
                if ($q) {
                    $lines[] = $q . ($exp ? " (" . $exp . ")" : "");
                }
            }
            if ($lines) {
                $contextParts[] = "Core Concepts & Questions:\n- " . implode("\n- ", $lines);
            }
        }
    } catch (Throwable $e) {
        // Non-fatal
    }

    return [
        'found' => true,
        'chapter_name' => $chapter['chapter_name'] ?? 'Chapter',
        'subject_name' => $chapter['subject_name'] ?? 'Subject',
        'context_text' => implode("\n\n", $contextParts)
    ];
}

/**
 * Call Gemini 2.5 Flash to generate structured JSON response.
 */
function callGeminiFlashJSON(string $prompt, int $maxTokens = 4096): array {
    $apiKey = GEMINI_API_KEY;
    if (empty($apiKey)) {
        throw new Exception("GEMINI_API_KEY is not configured.");
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);
    $payload = [
        'contents' => [
            ['parts' => [['text' => $prompt]]]
        ],
        'generationConfig' => [
            'temperature' => 0.6,
            'maxOutputTokens' => $maxTokens,
            'responseMimeType' => 'application/json'
        ]
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        throw new Exception("Gemini cURL error: $err");
    }
    $data = json_decode($resp, true);
    if ($code !== 200 || empty($data['candidates'][0]['content']['parts'][0]['text'])) {
        $msg = $data['error']['message'] ?? substr($resp, 0, 300);
        throw new Exception("Gemini API error ($code): $msg");
    }

    $rawText = $data['candidates'][0]['content']['parts'][0]['text'];
    $decoded = json_decode($rawText, true);
    if (!is_array($decoded)) {
        throw new Exception("Failed to parse Gemini JSON output.");
    }
    return $decoded;
}

/**
 * Generate WAV audio using Gemini 2.5 Flash Preview TTS and save to disk.
 * Returns ['rel_path' => string, 'duration_sec' => int] or null on failure.
 */
function generateGeminiTTSWav(string $spokenText, string $language, string $filename): ?array {
    $apiKey = GEMINI_API_KEY;
    if (empty($apiKey) || trim($spokenText) === '') {
        return null;
    }

    if (!is_dir(VEERU_TUTOR_AUDIO_DIR)) {
        mkdir(VEERU_TUTOR_AUDIO_DIR, 0775, true);
    }

    $langLabel = $language === 'mr' ? 'Marathi' : ($language === 'hi' ? 'Hindi' : 'Indian English');
    $prompt = "Speak in a warm, friendly, empathetic Indian school teacher tone in {$langLabel} with natural breathing pauses and clear English scientific/math terms: " . $spokenText;

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-preview-tts:generateContent?key=' . urlencode($apiKey);
    $payload = [
        'contents' => [
            ['parts' => [['text' => $prompt]]]
        ],
        'generationConfig' => [
            'responseModalities' => ['AUDIO'],
            'speechConfig' => [
                'voiceConfig' => [
                    'prebuiltVoiceConfig' => [
                        'voiceName' => 'Puck'
                    ]
                ]
            ]
        ]
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200) {
        return null;
    }

    $data = json_decode($resp, true);
    $inline = $data['candidates'][0]['content']['parts'][0]['inlineData'] ?? null;
    if (!$inline || empty($inline['data'])) {
        return null;
    }

    $pcm = base64_decode($inline['data']);
    $sampleRate = 24000;
    if (!empty($inline['mimeType']) && preg_match('/rate=(\d+)/', $inline['mimeType'], $m)) {
        $sampleRate = (int)$m[1];
    }

    $wav = wrapPcmAsWav($pcm, $sampleRate);
    $fullPath = VEERU_TUTOR_AUDIO_DIR . '/' . $filename;
    file_put_contents($fullPath, $wav);

    $durationSec = max(1, (int)round(strlen($pcm) / ($sampleRate * 2)));
    return [
        'rel_path' => 'uploads/tutor_audio/' . $filename,
        'duration_sec' => $durationSec
    ];
}

/**
 * Generate raw base64 WAV audio (for short live doubt replies without storing permanently).
 */
function generateGeminiTTSBase64(string $spokenText, string $language): ?string {
    $apiKey = GEMINI_API_KEY;
    if (empty($apiKey) || trim($spokenText) === '') {
        return null;
    }

    $langLabel = $language === 'mr' ? 'Marathi' : ($language === 'hi' ? 'Hindi' : 'Indian English');
    $prompt = "Speak warmly and encouragingly like an Indian teacher in {$langLabel} with natural pauses: " . $spokenText;

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-preview-tts:generateContent?key=' . urlencode($apiKey);
    $payload = [
        'contents' => [
            ['parts' => [['text' => $prompt]]]
        ],
        'generationConfig' => [
            'responseModalities' => ['AUDIO'],
            'speechConfig' => [
                'voiceConfig' => [
                    'prebuiltVoiceConfig' => [
                        'voiceName' => 'Puck'
                    ]
                ]
            ]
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

    if ($code !== 200) {
        return null;
    }

    $data = json_decode($resp, true);
    $inline = $data['candidates'][0]['content']['parts'][0]['inlineData'] ?? null;
    if (!$inline || empty($inline['data'])) {
        return null;
    }

    $pcm = base64_decode($inline['data']);
    $sampleRate = 24000;
    if (!empty($inline['mimeType']) && preg_match('/rate=(\d+)/', $inline['mimeType'], $m)) {
        $sampleRate = (int)$m[1];
    }

    return base64_encode(wrapPcmAsWav($pcm, $sampleRate));
}

function wrapPcmAsWav(string $pcmData, int $sampleRate = 24000): string {
    $numChannels = 1;
    $bitsPerSample = 16;
    $byteRate = $sampleRate * $numChannels * ($bitsPerSample / 8);
    $blockAlign = $numChannels * ($bitsPerSample / 8);
    $dataSize = strlen($pcmData);
    $chunkSize = 36 + $dataSize;

    $header = pack(
        'a4Va4a4VvvVVvva4V',
        'RIFF',
        $chunkSize,
        'WAVE',
        'fmt ',
        16,
        1,
        $numChannels,
        $sampleRate,
        $byteRate,
        $blockAlign,
        $bitsPerSample,
        'data',
        $dataSize
    );

    return $header . $pcmData;
}

/**
 * Ensure pre-cached praise audio exists for ₹0 correct-answer feedback.
 */
function ensurePraiseAudio(string $language): ?string {
    $filename = "praise_{$language}.wav";
    $fullPath = VEERU_TUTOR_AUDIO_DIR . '/' . $filename;
    if (file_exists($fullPath) && filesize($fullPath) > 1000) {
        return 'uploads/tutor_audio/' . $filename;
    }

    $praiseText = match ($language) {
        'mr' => 'शाब्बास! अगदी बरोबर उत्तर दिलंस! तुला हा कन्सेप्ट छान समजला आहे. चला आता आपण पुढचा भाग बघूया.',
        'hi' => 'शाबाश! बिल्कुल सही जवाब दिया! तुम्हें यह कॉन्सेप्ट अच्छे से समझ आ गया है। चलो अब अगला टॉपिक देखते हैं।',
        default => 'Well done! That is completely correct! You understood this concept really well. Let us move to the next topic.'
    };

    $res = generateGeminiTTSWav($praiseText, $language, $filename);
    return $res ? $res['rel_path'] : null;
}
