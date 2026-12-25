<?php
/**
 * Admin: 3-Step All-in-One Study Pack JSON Importer
 * Step 1: 40-60 Bilingual MCQs (EN + MR)
 * Step 2: 50 Flashcards (35% Very Short, 35% Short, 30% Fill in the Blanks)
 * Step 3: 15 Quick Revision + 10-15 Educational Reels (EN + MR)
 */
session_start();
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: index.php');
    exit();
}

if (!isset($_SESSION['admin_selected_board'])) {
    header('Location: select_board.php');
    exit();
}

$selected_board = $_SESSION['admin_selected_board'];
$board_name = $_SESSION['board_name'] ?? $selected_board;

require_once __DIR__ . '/../config/db.php';

function cleanJsonPayload(string $raw): string {
    $text = trim($raw);
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    // Decode HTML entities if pasted from rich-text / escaped copy (e.g. &#x20;, &quot;)
    if (strpos($text, '&#') !== false || strpos($text, '&quot;') !== false || strpos($text, '&nbsp;') !== false) {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);
    }
    // Strip markdown escaping backslashes at end of lines (e.g. ",\ or {\)
    $text = preg_replace('/\\\\(\r?\n)/', '$1', $text);
    // Strip invalid markdown backslash escapes inside strings (e.g. \_ \* \- \')
    $text = preg_replace('/\\\\(?!["\\\\\/bfnrtu])/', '', $text);
    $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
    $text = preg_replace('/\s*```$/', '', $text);
    $text = trim($text);

    $firstBrace = strpos($text, '{');
    $lastBrace = strrpos($text, '}');
    if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
        $text = substr($text, $firstBrace, $lastBrace - $firstBrace + 1);
    }
    // Fix trailing commas before } or ] that AI models occasionally emit
    $text = preg_replace('/,\s*([\]}])/m', '$1', $text);
    return $text;
}

function cleanTextField($val): string {
    return trim((string)($val ?? ''));
}

function normalizeMcqAnswer($val): string {
    $v = strtolower(trim((string)$val));
    $v = str_replace(['option ', 'option_', ')', '.'], '', $v);
    $v = trim($v);
    return in_array($v, ['a', 'b', 'c', 'd'], true) ? $v : 'a';
}

function normalizeDifficulty($val): string {
    $v = strtolower(trim((string)$val));
    return in_array($v, ['easy', 'medium', 'hard'], true) ? $v : 'medium';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $action = $_POST['ajax_action'];
    $chapter_id = (int)($_POST['chapter_id'] ?? 0);

    if ($chapter_id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Please select a valid Class, Subject, and Chapter first.']);
        exit();
    }

    $metaStmt = $pdo->prepare("
        SELECT ch.chapter_id, ch.chapter_name, s.subject_id, s.subject_name
        FROM chapters ch
        JOIN subjects s ON ch.subject_id = s.subject_id
        JOIN classes c ON s.class_id = c.class_id
        WHERE ch.chapter_id = ? AND c.board_type = ?
    ");
    $metaStmt->execute([$chapter_id, $selected_board]);
    $chapterMeta = $metaStmt->fetch(PDO::FETCH_ASSOC);

    if (!$chapterMeta) {
        echo json_encode(['status' => 'error', 'message' => 'Selected chapter does not belong to the active board.']);
        exit();
    }

    if ($action === 'chapter_stats') {
        $mcqStmt = $pdo->prepare("SELECT COUNT(*) FROM mcqs WHERE chapter_id = ?");
        $mcqStmt->execute([$chapter_id]);
        $mcqCount = (int)$mcqStmt->fetchColumn();

        $fcStmt = $pdo->prepare("SELECT COUNT(*) FROM flashcards WHERE chapter_id = ?");
        $fcStmt->execute([$chapter_id]);
        $fcCount = (int)$fcStmt->fetchColumn();

        $qrStmt = $pdo->prepare("SELECT key_points FROM quick_revision WHERE chapter_id = ?");
        $qrStmt->execute([$chapter_id]);
        $qrRow = $qrStmt->fetch(PDO::FETCH_ASSOC);
        $qrCount = 0;
        $reelCount = 0;
        if ($qrRow && !empty($qrRow['key_points'])) {
            $pts = json_decode($qrRow['key_points'], true);
            if (is_array($pts)) {
                foreach ($pts as $pt) {
                    if (isset($pt['opt_a']) && isset($pt['opt_b'])) {
                        $reelCount++;
                    } else {
                        $qrCount++;
                    }
                }
            }
        }
        echo json_encode([
            'status' => 'ok',
            'mcqs' => $mcqCount,
            'flashcards' => $fcCount,
            'quick_revision' => $qrCount,
            'reels' => $reelCount
        ]);
        exit();
    }

    // STEP 1: Save MCQs
    if ($action === 'save_step1') {
        $rawJson = $_POST['json_payload'] ?? '';
        $medium = in_array($_POST['medium'] ?? 'english', ['english', 'semi', 'marathi'], true) ? $_POST['medium'] : 'english';
        $replaceExisting = !empty($_POST['replace_mcqs']);

        $cleaned = cleanJsonPayload($rawJson);
        $decoded = json_decode($cleaned, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid JSON in Step 1: ' . json_last_error_msg()]);
            exit();
        }

        $mcqs = $decoded['mcqs'] ?? (isset($decoded[0]['question']) ? $decoded : null);
        if (!is_array($mcqs) || count($mcqs) === 0) {
            echo json_encode(['status' => 'error', 'message' => 'No "mcqs" array found in Step 1 JSON.']);
            exit();
        }

        $hasMrCols = false;
        try {
            $colCheck = $pdo->query("SHOW COLUMNS FROM mcqs LIKE 'question_mr'");
            $hasMrCols = ($colCheck && $colCheck->rowCount() > 0);
        } catch (Throwable $e) {
            $hasMrCols = false;
        }

        try {
            $pdo->beginTransaction();

            if ($replaceExisting) {
                $delStmt = $pdo->prepare("DELETE FROM mcqs WHERE chapter_id = ?");
                $delStmt->execute([$chapter_id]);
            }

            if ($hasMrCols) {
                $stmt = $pdo->prepare("
                    INSERT INTO mcqs (
                        chapter_id, question, option_a, option_b, option_c, option_d,
                        correct_answer, explanation, difficulty, medium,
                        question_mr, option_a_mr, option_b_mr, option_c_mr, option_d_mr, explanation_mr
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO mcqs (
                        chapter_id, question, option_a, option_b, option_c, option_d,
                        correct_answer, explanation, difficulty, medium
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
            }

            $inserted = 0;
            foreach ($mcqs as $item) {
                if (!is_array($item)) continue;
                $q = cleanTextField($item['question'] ?? '');
                $a = cleanTextField($item['option_a'] ?? '');
                $b = cleanTextField($item['option_b'] ?? '');
                $c = cleanTextField($item['option_c'] ?? '');
                $d = cleanTextField($item['option_d'] ?? '');
                if ($q === '' || $a === '' || $b === '') continue;

                $ans = normalizeMcqAnswer($item['correct_answer'] ?? 'a');
                $exp = cleanTextField($item['explanation'] ?? '');
                $diff = normalizeDifficulty($item['difficulty'] ?? 'medium');

                if ($hasMrCols) {
                    $qMr = cleanTextField($item['question_mr'] ?? '');
                    $aMr = cleanTextField($item['option_a_mr'] ?? '');
                    $bMr = cleanTextField($item['option_b_mr'] ?? '');
                    $cMr = cleanTextField($item['option_c_mr'] ?? '');
                    $dMr = cleanTextField($item['option_d_mr'] ?? '');
                    $expMr = cleanTextField($item['explanation_mr'] ?? '');

                    $stmt->execute([
                        $chapter_id, $q, $a, $b, $c, $d, $ans, $exp, $diff, $medium,
                        $qMr ?: null, $aMr ?: null, $bMr ?: null, $cMr ?: null, $dMr ?: null, $expMr ?: null
                    ]);
                } else {
                    $stmt->execute([$chapter_id, $q, $a, $b, $c, $d, $ans, $exp, $diff, $medium]);
                }
                $inserted++;
            }

            if ($inserted === 0) {
                $pdo->rollBack();
                echo json_encode(['status' => 'error', 'message' => 'No valid MCQs were found to insert.']);
                exit();
            }

            $pdo->commit();
            echo json_encode([
                'status' => 'ok',
                'inserted' => $inserted,
                'message' => "Saved {$inserted} MCQs successfully" . ($hasMrCols ? " (with Marathi translations)" : "") . "!"
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    // STEP 2: Save Flashcards
    if ($action === 'save_step2') {
        $rawJson = $_POST['json_payload'] ?? '';
        $replaceFlashcards = !empty($_POST['replace_flashcards']);

        $cleaned = cleanJsonPayload($rawJson);
        $decoded = json_decode($cleaned, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid JSON in Step 2: ' . json_last_error_msg()]);
            exit();
        }

        $flashcards = $decoded['flashcards'] ?? (isset($decoded[0]['question_front']) ? $decoded : null);
        if (!is_array($flashcards) || count($flashcards) === 0) {
            echo json_encode(['status' => 'error', 'message' => 'No "flashcards" array found in Step 2 JSON.']);
            exit();
        }

        try {
            $pdo->beginTransaction();

            if ($replaceFlashcards) {
                $delFc = $pdo->prepare("DELETE FROM flashcards WHERE chapter_id = ?");
                $delFc->execute([$chapter_id]);
            }

            $fcStmt = $pdo->prepare("INSERT INTO flashcards (chapter_id, subject, topic, question_front, answer_back) VALUES (?, ?, ?, ?, ?)");
            $fcInserted = 0;
            foreach ($flashcards as $fc) {
                if (!is_array($fc)) continue;
                $front = cleanTextField($fc['question_front'] ?? $fc['front'] ?? '');
                $back = cleanTextField($fc['answer_back'] ?? $fc['back'] ?? '');
                if ($front === '' || $back === '') continue;
                $fcStmt->execute([
                    $chapter_id,
                    $chapterMeta['subject_name'],
                    $chapterMeta['chapter_name'],
                    $front,
                    $back
                ]);
                $fcInserted++;
            }

            if ($fcInserted === 0) {
                $pdo->rollBack();
                echo json_encode(['status' => 'error', 'message' => 'No valid Flashcards found to insert.']);
                exit();
            }

            $pdo->commit();
            echo json_encode([
                'status' => 'ok',
                'flashcards' => $fcInserted,
                'message' => "Saved {$fcInserted} Flashcards successfully!"
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    // STEP 3: Save Quick Revision + Reels
    if ($action === 'save_step3') {
        $rawJson = $_POST['json_payload'] ?? '';
        $replaceRevision = !empty($_POST['replace_revision']);

        $cleaned = cleanJsonPayload($rawJson);
        $decoded = json_decode($cleaned, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid JSON in Step 3: ' . json_last_error_msg()]);
            exit();
        }

        $quickRev = $decoded['quick_revision'] ?? [];
        $reels = $decoded['reels'] ?? [];
        $chapterSummary = cleanTextField($decoded['chapter_summary'] ?? '');

        if (empty($quickRev) && empty($reels)) {
            echo json_encode(['status' => 'error', 'message' => 'Step 3 JSON has no quick_revision or reels items.']);
            exit();
        }

        try {
            $pdo->beginTransaction();

            $enPoints = [];
            $mrPoints = [];
            $qrInserted = 0;
            $reelsInserted = 0;

            if (is_array($quickRev)) {
                foreach ($quickRev as $qr) {
                    if (!is_array($qr)) continue;
                    $q = cleanTextField($qr['question'] ?? $qr['q'] ?? '');
                    $a = cleanTextField($qr['answer'] ?? $qr['a'] ?? '');
                    $e = cleanTextField($qr['explanation'] ?? $qr['e'] ?? '');
                    if ($q !== '' && $a !== '') {
                        $enPoints[] = ['q' => $q, 'a' => $a, 'e' => $e];
                        $qrInserted++;
                    }
                    $qMr = cleanTextField($qr['question_mr'] ?? '');
                    $aMr = cleanTextField($qr['answer_mr'] ?? '');
                    $eMr = cleanTextField($qr['explanation_mr'] ?? '');
                    if ($qMr !== '' && $aMr !== '') {
                        $mrPoints[] = ['q' => $qMr, 'a' => $aMr, 'e' => $eMr];
                    }
                }
            }

            if (is_array($reels)) {
                foreach ($reels as $rl) {
                    if (!is_array($rl)) continue;
                    $q = cleanTextField($rl['question'] ?? $rl['q'] ?? '');
                    $optA = cleanTextField($rl['option_a'] ?? $rl['opt_a'] ?? '');
                    $optB = cleanTextField($rl['option_b'] ?? $rl['opt_b'] ?? '');
                    $cVal = strtoupper(trim((string)($rl['correct'] ?? 'A'))) === 'B' ? 'B' : 'A';
                    $exp = cleanTextField($rl['explanation'] ?? $rl['e'] ?? '');
                    if ($q !== '' && $optA !== '' && $optB !== '') {
                        $enPoints[] = [
                            'q' => $q,
                            'opt_a' => $optA,
                            'opt_b' => $optB,
                            'correct' => $cVal,
                            'a' => $cVal === 'B' ? $optB : $optA,
                            'e' => $exp
                        ];
                        $reelsInserted++;
                    }
                    $qMr = cleanTextField($rl['question_mr'] ?? '');
                    $optAMr = cleanTextField($rl['option_a_mr'] ?? '');
                    $optBMr = cleanTextField($rl['option_b_mr'] ?? '');
                    $cMrVal = strtoupper(trim((string)($rl['correct_mr'] ?? $cVal))) === 'B' ? 'B' : 'A';
                    $expMr = cleanTextField($rl['explanation_mr'] ?? '');
                    if ($qMr !== '' && $optAMr !== '' && $optBMr !== '') {
                        $mrPoints[] = [
                            'q' => $qMr,
                            'opt_a' => $optAMr,
                            'opt_b' => $optBMr,
                            'correct' => $cMrVal,
                            'a' => $cMrVal === 'B' ? $optBMr : $optAMr,
                            'e' => $expMr
                        ];
                    }
                }
            }

            if (empty($enPoints)) {
                $pdo->rollBack();
                echo json_encode(['status' => 'error', 'message' => 'No valid Quick Revision or Reel items found.']);
                exit();
            }

            $checkStmt = $pdo->prepare("SELECT revision_id, title, summary, key_points, key_points_mr FROM quick_revision WHERE chapter_id = ?");
            $checkStmt->execute([$chapter_id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            $finalEn = $enPoints;
            $finalMr = $mrPoints;

            if ($existing && !$replaceRevision) {
                $oldEn = json_decode($existing['key_points'] ?? '[]', true);
                if (is_array($oldEn)) $finalEn = array_merge($oldEn, $enPoints);
                $oldMr = json_decode($existing['key_points_mr'] ?? '[]', true);
                if (is_array($oldMr)) $finalMr = array_merge($oldMr, $mrPoints);
            }

            $jsonEn = json_encode($finalEn, JSON_UNESCAPED_UNICODE);
            $jsonMr = !empty($finalMr) ? json_encode($finalMr, JSON_UNESCAPED_UNICODE) : null;
            $title = $chapterMeta['chapter_name'] . ' - Revision';
            $summary = $chapterSummary !== '' ? $chapterSummary : ($existing['summary'] ?? 'Complete Chapter Quick Revision & Reels');

            if ($existing) {
                $upd = $pdo->prepare("UPDATE quick_revision SET title = ?, summary = ?, key_points = ?, key_points_mr = ?, created_at = NOW() WHERE revision_id = ?");
                $upd->execute([$title, $summary, $jsonEn, $jsonMr, $existing['revision_id']]);
            } else {
                $ins = $pdo->prepare("INSERT INTO quick_revision (chapter_id, title, summary, key_points, key_points_mr) VALUES (?, ?, ?, ?, ?)");
                $ins->execute([$chapter_id, $title, $summary, $jsonEn, $jsonMr]);
            }

            $pdo->commit();
            echo json_encode([
                'status' => 'ok',
                'quick_revision' => $qrInserted,
                'reels' => $reelsInserted,
                'message' => "Saved {$qrInserted} Quick Revision Q&A and {$reelsInserted} Reels!"
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    echo json_encode(['status' => 'error', 'message' => 'Unknown action.']);
    exit();
}

$classesStmt = $pdo->prepare("SELECT class_id, class_name FROM classes WHERE board_type = ? ORDER BY class_id ASC");
$classesStmt->execute([$selected_board]);
$classes = $classesStmt->fetchAll(PDO::FETCH_ASSOC);

$subjectsStmt = $pdo->prepare("
    SELECT s.subject_id, s.subject_name, s.class_id
    FROM subjects s
    JOIN classes c ON s.class_id = c.class_id
    WHERE c.board_type = ?
    ORDER BY s.subject_name ASC
");
$subjectsStmt->execute([$selected_board]);
$subjects = $subjectsStmt->fetchAll(PDO::FETCH_ASSOC);

$chaptersStmt = $pdo->prepare("
    SELECT ch.chapter_id, ch.chapter_name, ch.subject_id
    FROM chapters ch
    JOIN subjects s ON ch.subject_id = s.subject_id
    JOIN classes c ON s.class_id = c.class_id
    WHERE c.board_type = ?
    ORDER BY ch.chapter_id ASC
");
$chaptersStmt->execute([$selected_board]);
$chapters = $chaptersStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>3-Step Study Pack Importer (₹0 JSON) - Admin</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f3f4f6; color: #1f2937; }
        .topbar { background: linear-gradient(135deg, #4f46e5, #7c3aed); color: #fff; padding: 16px 28px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .topbar h1 { font-size: 20px; font-weight: 700; }
        .topbar-links { display: flex; gap: 12px; align-items: center; }
        .topbar a { color: #e0e7ff; text-decoration: none; font-weight: 600; font-size: 13.5px; padding: 6px 12px; border-radius: 8px; background: rgba(255,255,255,0.12); }
        .topbar a:hover { background: rgba(255,255,255,0.22); }
        .container { max-width: 1360px; margin: 24px auto; padding: 0 20px 60px; }

        .card { background: #fff; border-radius: 14px; padding: 20px; box-shadow: 0 4px 16px rgba(0,0,0,0.06); margin-bottom: 20px; display: flex; flex-direction: column; }
        .card h2 { font-size: 17px; color: #111827; margin-bottom: 6px; display: flex; align-items: center; gap: 8px; }
        .sub { font-size: 12.5px; color: #6b7280; margin-bottom: 12px; line-height: 1.5; }

        .selector-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; }
        @media (max-width: 900px) { .selector-grid { grid-template-columns: 1fr 1fr; } }
        @media (max-width: 560px) { .selector-grid { grid-template-columns: 1fr; } }

        label { display: block; font-size: 12px; font-weight: 700; color: #374151; margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.3px; }
        select { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 14px; background: #fff; }
        select:disabled { background: #f9fafb; color: #9ca3af; }

        .stats-bar { margin-top: 14px; padding: 12px 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; }
        .stat-pills { display: flex; flex-wrap: wrap; gap: 8px; }
        .pill { padding: 5px 12px; border-radius: 999px; font-size: 12px; font-weight: 700; background: #eef2ff; color: #4338ca; }
        .pill-green { background: #dcfce7; color: #166534; }
        .pill-amber { background: #fef3c7; color: #92400e; }

        .steps-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; }
        @media (max-width: 1100px) { .steps-grid { grid-template-columns: 1fr; } }

        .step-badge { display: inline-block; background: #4f46e5; color: #fff; font-size: 11px; font-weight: 800; padding: 3px 10px; border-radius: 999px; text-transform: uppercase; }
        .step-badge-2 { background: #0284c7; }
        .step-badge-3 { background: #059669; }

        .prompt-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 10px; }
        .btn { padding: 9px 12px; border: none; border-radius: 8px; font-size: 12.5px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: opacity 0.15s; }
        .btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .btn-copy-1 { background: #eef2ff; color: #4338ca; border: 1px dashed #6366f1; flex: 1; justify-content: center; }
        .btn-copy-1:hover { background: #e0e7ff; }
        .btn-copy-2 { background: #e0f2fe; color: #0369a1; border: 1px dashed #0284c7; flex: 1; justify-content: center; }
        .btn-copy-2:hover { background: #bae6fd; }
        .btn-copy-3 { background: #ecfdf5; color: #065f46; border: 1px dashed #10b981; flex: 1; justify-content: center; }
        .btn-copy-3:hover { background: #d1fae5; }
        .btn-outline { background: #f9fafb; color: #374151; border: 1px solid #d1d5db; }

        .btn-save { width: 100%; padding: 12px; font-size: 14px; justify-content: center; background: linear-gradient(135deg, #4f46e5, #6366f1); color: #fff; margin-top: auto; }
        .btn-save-2 { background: linear-gradient(135deg, #0284c7, #0ea5e9); }
        .btn-save-3 { background: linear-gradient(135deg, #059669, #10b981); }
        .btn-all { width: 100%; padding: 15px; font-size: 15.5px; justify-content: center; background: linear-gradient(135deg, #7c3aed, #ec4899); color: #fff; }

        textarea { width: 100%; min-height: 200px; padding: 11px; border: 1px solid #d1d5db; border-radius: 10px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.5; resize: vertical; background: #fcfcfd; }
        textarea:focus { outline: none; border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99,102,241,0.15); }

        .val-box { margin-top: 8px; padding: 9px 12px; border-radius: 8px; font-size: 12px; font-weight: 600; display: none; }
        .val-ok { display: block; background: #ecfdf5; border: 1px solid #6ee7b7; color: #065f46; }
        .val-err { display: block; background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }

        .options-row { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0 12px; font-size: 12px; color: #4b5563; }
        .options-row label { display: inline-flex; align-items: center; gap: 6px; text-transform: none; font-weight: 600; cursor: pointer; margin: 0; }

        .prompt-preview { display: none; margin-bottom: 10px; background: #1e293b; color: #e2e8f0; padding: 11px; border-radius: 8px; font-size: 11px; max-height: 190px; overflow-y: auto; white-space: pre-wrap; font-family: ui-monospace, monospace; }
        .status-msg { margin-top: 10px; padding: 11px; border-radius: 8px; font-size: 12.5px; font-weight: 600; display: none; }
        .status-ok { display: block; background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .status-err { display: block; background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    </style>
</head>
<body>
    <div class="topbar">
        <h1>📦 3-Step Study Pack Importer (₹0 JSON) — <?php echo htmlspecialchars($board_name); ?></h1>
        <div class="topbar-links">
            <a href="veeru_tutor.php">🎙️ Veeru Voice Tutor (MR+EN)</a>
            <a href="dashboard.php">← Dashboard</a>
        </div>
    </div>

    <div class="container">
        <!-- Chapter Selection -->
        <div class="card">
            <h2>🎯 Select Target Chapter (Once for All 3 Steps)</h2>
            <p class="sub">Upload your chapter PDF once in ChatGPT / Gemini Web, then copy &amp; run <strong>Step 1 → Step 2 → Step 3</strong> in that same chat. Each step fits comfortably without JSON cutoffs!</p>

            <div class="selector-grid">
                <div>
                    <label for="classSelect">1. Class</label>
                    <select id="classSelect">
                        <option value="">-- Select Class --</option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?php echo $c['class_id']; ?>"><?php echo htmlspecialchars($c['class_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="subjectSelect">2. Subject</label>
                    <select id="subjectSelect" disabled>
                        <option value="">-- Select Subject --</option>
                    </select>
                </div>
                <div>
                    <label for="chapterSelect">3. Chapter</label>
                    <select id="chapterSelect" disabled>
                        <option value="">-- Select Chapter --</option>
                    </select>
                </div>
                <div>
                    <label for="mediumSelect">4. MCQ Medium</label>
                    <select id="mediumSelect">
                        <option value="english">English / Semi-English</option>
                        <option value="marathi">Marathi Medium</option>
                        <option value="semi">Semi-English</option>
                    </select>
                </div>
            </div>

            <div class="stats-bar">
                <div style="font-size: 13px; font-weight: 700; color: #334155;">Current Chapter Data in DB:</div>
                <div class="stat-pills" id="dbStats">
                    <span class="pill">Select a chapter to view existing counts</span>
                </div>
            </div>
        </div>

        <!-- 3-Step Grid -->
        <div class="steps-grid">
            <!-- STEP 1: MCQs -->
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <span class="step-badge">Step 1 • MCQs</span>
                    <input type="file" id="fileStep1" accept=".json,application/json,text/plain" style="display:none;">
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('fileStep1').click()">📁 .json</button>
                </div>
                <h2>📝 40–60 Bilingual MCQs</h2>
                <p class="sub">All pages, static data, definitions &amp; PDF exercises (25% Easy, 25% Med, 50% Hard) + Marathi.</p>

                <div class="prompt-actions">
                    <button type="button" class="btn btn-copy-1" onclick="copyPrompt(1, this)">📋 Copy Step 1 Prompt</button>
                    <button type="button" class="btn btn-outline" onclick="togglePromptPreview(1)">👁️ View</button>
                </div>
                <pre id="promptPreview1" class="prompt-preview"></pre>

                <textarea id="jsonStep1" placeholder="Paste Step 1 (MCQs) JSON here..."></textarea>
                <div id="valStep1" class="val-box"></div>

                <div class="options-row">
                    <label><input type="checkbox" id="replaceMcqs"> Replace existing MCQs</label>
                </div>

                <button type="button" id="btnSave1" class="btn btn-save" onclick="saveStep(1)" disabled>💾 Save Step 1 (MCQs)</button>
                <div id="statusStep1" class="status-msg"></div>
            </div>

            <!-- STEP 2: Flashcards -->
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <span class="step-badge step-badge-2">Step 2 • Flashcards</span>
                    <input type="file" id="fileStep2" accept=".json,application/json,text/plain" style="display:none;">
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('fileStep2').click()">📁 .json</button>
                </div>
                <h2>🃏 50 Flashcards</h2>
                <p class="sub">35% Very Short, 35% Short Answer, 30% Fill in the Blanks (clean Front/Back, no labels).</p>

                <div class="prompt-actions">
                    <button type="button" class="btn btn-copy-2" onclick="copyPrompt(2, this)">📋 Copy Step 2 Prompt</button>
                    <button type="button" class="btn btn-outline" onclick="togglePromptPreview(2)">👁️ View</button>
                </div>
                <pre id="promptPreview2" class="prompt-preview"></pre>

                <textarea id="jsonStep2" placeholder="Paste Step 2 (Flashcards) JSON here..."></textarea>
                <div id="valStep2" class="val-box"></div>

                <div class="options-row">
                    <label><input type="checkbox" id="replaceFlashcards"> Replace existing Flashcards</label>
                </div>

                <button type="button" id="btnSave2" class="btn btn-save btn-save-2" onclick="saveStep(2)" disabled>💾 Save Step 2 (Flashcards)</button>
                <div id="statusStep2" class="status-msg"></div>
            </div>

            <!-- STEP 3: Quick Revision + Reels -->
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <span class="step-badge step-badge-3">Step 3 • Revision + Reels</span>
                    <input type="file" id="fileStep3" accept=".json,application/json,text/plain" style="display:none;">
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('fileStep3').click()">📁 .json</button>
                </div>
                <h2>⚡ 15 Quick Rev + 10–15 Reels</h2>
                <p class="sub">Long &amp; Short Q&amp;A + 2-Option Reels with 3-step <code>|</code> explanations (Bilingual EN + MR).</p>

                <div class="prompt-actions">
                    <button type="button" class="btn btn-copy-3" onclick="copyPrompt(3, this)">📋 Copy Step 3 Prompt</button>
                    <button type="button" class="btn btn-outline" onclick="togglePromptPreview(3)">👁️ View</button>
                </div>
                <pre id="promptPreview3" class="prompt-preview"></pre>

                <textarea id="jsonStep3" placeholder="Paste Step 3 (Quick Rev + Reels) JSON here..."></textarea>
                <div id="valStep3" class="val-box"></div>

                <div class="options-row">
                    <label><input type="checkbox" id="replaceRevision"> Replace existing Quick Rev &amp; Reels</label>
                </div>

                <button type="button" id="btnSave3" class="btn btn-save btn-save-3" onclick="saveStep(3)" disabled>💾 Save Step 3 (Rev + Reels)</button>
                <div id="statusStep3" class="status-msg"></div>
            </div>
        </div>

        <!-- Save All 3 Button -->
        <div class="card" style="text-align:center;">
            <button type="button" id="btnSaveAll" class="btn btn-all" onclick="saveAll()" disabled>🚀 Save All 3 Steps Together (MCQs + Flashcards + Quick Revision + Reels)</button>
            <div id="statusAll" class="status-msg"></div>
        </div>
    </div>

    <script>
        const boardName = <?php echo json_encode($board_name); ?>;
        const subjectsData = <?php echo json_encode($subjects); ?>;
        const chaptersData = <?php echo json_encode($chapters); ?>;

        const classSelect = document.getElementById('classSelect');
        const subjectSelect = document.getElementById('subjectSelect');
        const chapterSelect = document.getElementById('chapterSelect');
        const jsonStep1 = document.getElementById('jsonStep1');
        const jsonStep2 = document.getElementById('jsonStep2');
        const jsonStep3 = document.getElementById('jsonStep3');

        let stepValid = { 1: false, 2: false, 3: false };

        classSelect.addEventListener('change', () => {
            const cid = classSelect.value;
            subjectSelect.innerHTML = '<option value="">-- Select Subject --</option>';
            chapterSelect.innerHTML = '<option value="">-- Select Chapter --</option>';
            chapterSelect.disabled = true;

            if (!cid) { subjectSelect.disabled = true; refreshSaveButtons(); return; }
            subjectsData.filter(s => String(s.class_id) === String(cid)).forEach(s => {
                const opt = document.createElement('option');
                opt.value = s.subject_id;
                opt.textContent = s.subject_name;
                subjectSelect.appendChild(opt);
            });
            subjectSelect.disabled = false;
            refreshSaveButtons();
        });

        subjectSelect.addEventListener('change', () => {
            const sid = subjectSelect.value;
            chapterSelect.innerHTML = '<option value="">-- Select Chapter --</option>';
            if (!sid) { chapterSelect.disabled = true; refreshSaveButtons(); return; }
            chaptersData.filter(ch => String(ch.subject_id) === String(sid)).forEach(ch => {
                const opt = document.createElement('option');
                opt.value = ch.chapter_id;
                opt.textContent = ch.chapter_name;
                chapterSelect.appendChild(opt);
            });
            chapterSelect.disabled = false;
            refreshSaveButtons();
        });

        chapterSelect.addEventListener('change', () => {
            loadChapterStats();
            refreshSaveButtons();
        });

        async function loadChapterStats() {
            const cid = chapterSelect.value;
            const box = document.getElementById('dbStats');
            if (!cid) {
                box.innerHTML = '<span class="pill">Select a chapter to view existing counts</span>';
                return;
            }
            const fd = new FormData();
            fd.append('ajax_action', 'chapter_stats');
            fd.append('chapter_id', cid);
            try {
                const res = await fetch('', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.status === 'ok') {
                    box.innerHTML = `
                        <span class="pill ${data.mcqs > 0 ? 'pill-green' : 'pill-amber'}">MCQs: ${data.mcqs}</span>
                        <span class="pill ${data.flashcards > 0 ? 'pill-green' : 'pill-amber'}">Flashcards: ${data.flashcards}</span>
                        <span class="pill ${data.quick_revision > 0 ? 'pill-green' : 'pill-amber'}">Quick Revision: ${data.quick_revision}</span>
                        <span class="pill ${data.reels > 0 ? 'pill-green' : 'pill-amber'}">Reels: ${data.reels}</span>
                    `;
                }
            } catch (e) {}
        }

        function getSelectedMeta() {
            const cls = classSelect.options[classSelect.selectedIndex]?.text || '[Class]';
            const sub = subjectSelect.options[subjectSelect.selectedIndex]?.text || '[Subject]';
            const ch = chapterSelect.options[chapterSelect.selectedIndex]?.text || '[Chapter]';
            return { cls, sub, ch };
        }

        function buildPrompt(step) {
            const { cls, sub, ch } = getSelectedMeta();
            if (step === 1) {
                return `You are an expert Indian School Curriculum Developer, ${boardName} (Balbharati) & CBSE Educator, and Bilingual Translator.
Board: ${boardName} | Class: ${cls} | Subject: ${sub} | Chapter: ${ch}

I have attached the chapter PDF. Read the ENTIRE PDF strictly page-by-page from the first page to the last.
Do NOT skip any topic, sub-topic, definition, static fact/data, table, formula, example, note, "Reflect", "Apply in Real Life", "Summary", or textbook exercise questions (including Synonyms, Antonyms, Grammar, and exam-oriented questions shown in the PDF—you MUST include those exact question types so it matches the student's syllabus 100%).

STEP 1 TASK: Generate 40 to 60 original, high-quality, bilingual (English + Marathi) MCQs in STRICTLY VALID UTF-8 JSON format. Wrap the JSON inside a single \`\`\`json ... \`\`\` code block (no extra commentary outside it) so I can use the Copy Code button cleanly.

STRICT RULES:
1. Difficulty Ratio across the full set: 25% Easy (facts/definitions), 25% Medium (why/how/application), 50% Hard (multi-step reasoning, comparison, inference, tricky distinctions).
2. Zero repetition, no "Set 1 / Set 2", no template cloning. Paraphrase concepts cleanly; keep tested grammar/antonym/synonym words exact.
3. STRICT OPTION BALANCING:
   - All 4 options (A, B, C, D) must have approximately the SAME length and parallel grammatical structure.
   - Never make the correct answer longer or more detailed than distractors.
   - Randomize "correct_answer" ("a", "b", "c", "d") independently for every MCQ.
4. MARATHI TRANSLATION (Balbharati Standard):
   - Translate each MCQ as ONE complete contextual unit so gender, number, and phrasing match naturally.
   - Keep key scientific/English terms in brackets alongside Marathi when helpful (e.g., "प्रकाशसंश्लेषण (Photosynthesis)").
   - If Subject is English Grammar, keep the tested English sentence/word in English and write the Marathi question/explanation around it.
   - Preserve exact numbers, formulas (H₂O, CO₂), SI units (m/s²), and Unicode quotes (‘ ’ “ ”). Escape any internal double quotes properly.

RETURN ONLY THIS EXACT JSON SCHEMA:
{
  "mcqs": [
    {
      "question": "...",
      "option_a": "...",
      "option_b": "...",
      "option_c": "...",
      "option_d": "...",
      "correct_answer": "a",
      "explanation": "...",
      "difficulty": "easy",
      "question_mr": "...",
      "option_a_mr": "...",
      "option_b_mr": "...",
      "option_c_mr": "...",
      "option_d_mr": "...",
      "explanation_mr": "..."
    }
  ]
}`;
            }

            if (step === 2) {
                return `Using the SAME attached PDF (${boardName} | ${cls} | ${sub} | ${ch}), now generate STEP 2: EXACTLY 50 high-quality Flashcards in STRICTLY VALID UTF-8 JSON format. Wrap the JSON inside a single \`\`\`json ... \`\`\` code block (no extra commentary outside it) so I can use the Copy Code button cleanly.

STRICT RULES:
1. Cover all main points, sub-points, definitions, static facts, numbers, formulas, and PDF exercise items (including synonyms, antonyms, grammar, and exam questions).
2. Mix strictly in this ratio:
   - 35% Very Short Answer type (~17-18 cards)
   - 35% Short Answer type (~17-18 cards)
   - 30% Fill in the Blanks (~15 cards, use _____ for blanks)
3. IMPORTANT: Do NOT include labels like "VERY SHORT ANSWER:", "SHORT ANSWER:", or "FILL IN THE BLANK:" inside "question_front".
4. Paraphrase cleanly for understanding (do not blindly copy raw paragraphs), while preserving tested grammar/antonym/synonym words, scientific symbols, units, and Unicode punctuation (‘ ’ “ ”). Escape internal double quotes properly.

RETURN ONLY THIS EXACT JSON SCHEMA:
{
  "flashcards": [
    {
      "question_front": "...",
      "answer_back": "..."
    }
  ]
}`;
            }

            return `Using the SAME attached PDF (${boardName} | ${cls} | ${sub} | ${ch}), now generate STEP 3: 15 Quick Revision Q&A + 10 to 15 Educational Reels in STRICTLY VALID UTF-8 JSON format. Wrap the JSON inside a single \`\`\`json ... \`\`\` code block (no extra commentary outside it) so I can use the Copy Code button cleanly.

Do NOT skip any static data, definitions, formulas, or PDF exercise questions. Preserve all scientific symbols, units, and Unicode punctuation (‘ ’ “ ”). Escape internal double quotes properly.

SECTION A — "quick_revision": EXACTLY 15 items
- Strong mix of Long Answer type and Short Answer type exam questions (NO very short 1-word questions).
- Provide BOTH English and natural Marathi (_mr) for the EN | मराठी toggle.

SECTION B — "reels": 10 to 15 items
- Pick the 10-15 most high-impact, confusing, or exam-critical concepts from the chapter.
- "question": Briefly set relatable context in a warm human-teacher style (using natural commas , and ... for voice pauses), then ask the question clearly.
- Exactly 2 crisp options ("option_a", "option_b"), where the wrong option is a common student misconception. "correct" must be "A" or "B".
- "explanation": Format strictly as 3 steps separated by | (pipe):
  "Step 1: <Simple real-life concept with natural pauses , and ...>|Step 2: <Exact scientific rule/definition/formula & why right option wins>|Step 3: <Quick exam memory tip / formula / guru-mantra>"
- Provide BOTH English and natural Marathi (_mr).

RETURN ONLY THIS EXACT JSON SCHEMA:
{
  "chapter_summary": "2-3 line crisp summary of the chapter",
  "quick_revision": [
    {
      "question": "...",
      "answer": "...",
      "explanation": "...",
      "question_mr": "...",
      "answer_mr": "...",
      "explanation_mr": "..."
    }
  ],
  "reels": [
    {
      "question": "...",
      "option_a": "...",
      "option_b": "...",
      "correct": "A",
      "explanation": "Step 1: ...|Step 2: ...|Step 3: ...",
      "question_mr": "...",
      "option_a_mr": "...",
      "option_b_mr": "...",
      "correct_mr": "A",
      "explanation_mr": "Step 1: ...|Step 2: ...|Step 3: ..."
    }
  ]
}`;
        }

        function copyPrompt(step, btn) {
            navigator.clipboard.writeText(buildPrompt(step)).then(() => {
                const orig = btn.innerHTML;
                btn.innerHTML = '✅ Copied!';
                setTimeout(() => { btn.innerHTML = orig; }, 2000);
            });
        }

        function togglePromptPreview(step) {
            const el = document.getElementById('promptPreview' + step);
            if (el.style.display === 'block') {
                el.style.display = 'none';
            } else {
                el.textContent = buildPrompt(step);
                el.style.display = 'block';
            }
        }

        function cleanJsJson(raw) {
            let t = raw.trim().replace(/^\uFEFF/, '');
            // Decode HTML entities if pasted from rich-text (e.g. &#x20;, &quot;, &nbsp;)
            if (/&#x?[\da-f]+;|&(?:quot|nbsp|amp|lt|gt|#39);/i.test(t)) {
                const dec = document.createElement('textarea');
                dec.innerHTML = t;
                t = dec.value.replace(/\u00A0/g, ' ');
            }
            // Strip markdown line-end backslashes (e.g. ",\ or {\) and invalid markdown escapes (e.g. \_ \*)
            t = t.replace(/\\(\r?\n)/g, '$1');
            t = t.replace(/\\(?!["\\/bfnrtu])/g, '');
            t = t.replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/, '').trim();
            const first = t.indexOf('{');
            const last = t.lastIndexOf('}');
            if (first !== -1 && last !== -1 && last > first) {
                t = t.slice(first, last + 1);
            }
            // Remove trailing commas before } or ]
            t = t.replace(/,\s*([\]}])/g, '$1');
            return t;
        }

        function validateStep(step) {
            const textarea = document.getElementById('jsonStep' + step);
            const valBox = document.getElementById('valStep' + step);
            const raw = textarea.value.trim();
            if (!raw) {
                valBox.className = 'val-box';
                stepValid[step] = false;
                refreshSaveButtons();
                return;
            }
            try {
                const parsed = JSON.parse(cleanJsJson(raw));
                if (step === 1) {
                    const list = Array.isArray(parsed.mcqs) ? parsed.mcqs : (Array.isArray(parsed) ? parsed : null);
                    if (!list || list.length === 0) throw new Error('Missing "mcqs" array.');
                    let easy = 0, med = 0, hard = 0, mr = 0;
                    list.forEach(m => {
                        const d = (m.difficulty || '').toLowerCase();
                        if (d === 'easy') easy++;
                        else if (d === 'hard') hard++;
                        else med++;
                        if (m.question_mr) mr++;
                    });
                    valBox.className = 'val-box val-ok';
                    valBox.textContent = `✅ Valid: ${list.length} MCQs (E:${easy} M:${med} H:${hard} | MR:${mr})`;
                } else if (step === 2) {
                    const list = Array.isArray(parsed.flashcards) ? parsed.flashcards : (Array.isArray(parsed) ? parsed : null);
                    if (!list || list.length === 0) throw new Error('Missing "flashcards" array.');
                    valBox.className = 'val-box val-ok';
                    valBox.textContent = `✅ Valid: ${list.length} Flashcards ready`;
                } else {
                    const qr = Array.isArray(parsed.quick_revision) ? parsed.quick_revision.length : 0;
                    const rl = Array.isArray(parsed.reels) ? parsed.reels.length : 0;
                    if (qr === 0 && rl === 0) throw new Error('Missing "quick_revision" and "reels".');
                    valBox.className = 'val-box val-ok';
                    valBox.textContent = `✅ Valid: ${qr} Quick Rev | ${rl} Reels ready`;
                }
                stepValid[step] = true;
            } catch (err) {
                valBox.className = 'val-box val-err';
                valBox.textContent = `❌ JSON Error: ${err.message} (Check if output was cut off)`;
                stepValid[step] = false;
            }
            refreshSaveButtons();
        }

        [1, 2, 3].forEach(step => {
            const ta = document.getElementById('jsonStep' + step);
            ta.addEventListener('input', () => validateStep(step));
            document.getElementById('fileStep' + step).addEventListener('change', (e) => {
                const file = e.target.files[0];
                if (!file) return;
                const reader = new FileReader();
                reader.onload = (ev) => { ta.value = ev.target.result; validateStep(step); };
                reader.readAsText(file, 'UTF-8');
            });
        });

        function refreshSaveButtons() {
            const hasChapter = Boolean(chapterSelect.value);
            document.getElementById('btnSave1').disabled = !(hasChapter && stepValid[1]);
            document.getElementById('btnSave2').disabled = !(hasChapter && stepValid[2]);
            document.getElementById('btnSave3').disabled = !(hasChapter && stepValid[3]);
            document.getElementById('btnSaveAll').disabled = !(hasChapter && stepValid[1] && stepValid[2] && stepValid[3]);
        }

        async function saveStep(step) {
            const cid = chapterSelect.value;
            if (!cid) return false;
            const btn = document.getElementById('btnSave' + step);
            const statusEl = document.getElementById('statusStep' + step);
            const origText = btn.textContent;
            btn.disabled = true;
            btn.textContent = '⏳ Saving...';
            statusEl.className = 'status-msg';

            const fd = new FormData();
            fd.append('ajax_action', 'save_step' + step);
            fd.append('chapter_id', cid);
            fd.append('json_payload', document.getElementById('jsonStep' + step).value);
            if (step === 1) {
                fd.append('medium', document.getElementById('mediumSelect').value);
                if (document.getElementById('replaceMcqs').checked) fd.append('replace_mcqs', '1');
            } else if (step === 2) {
                if (document.getElementById('replaceFlashcards').checked) fd.append('replace_flashcards', '1');
            } else {
                if (document.getElementById('replaceRevision').checked) fd.append('replace_revision', '1');
            }

            try {
                const res = await fetch('', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.status === 'ok') {
                    statusEl.className = 'status-msg status-ok';
                    statusEl.textContent = '✅ ' + data.message;
                    loadChapterStats();
                    btn.textContent = origText;
                    btn.disabled = false;
                    return true;
                } else {
                    statusEl.className = 'status-msg status-err';
                    statusEl.textContent = '❌ ' + (data.message || 'Save failed.');
                }
            } catch (e) {
                statusEl.className = 'status-msg status-err';
                statusEl.textContent = '❌ Network or server error while saving.';
            }
            btn.textContent = origText;
            btn.disabled = false;
            return false;
        }

        async function saveAll() {
            const btnAll = document.getElementById('btnSaveAll');
            const statusAll = document.getElementById('statusAll');
            btnAll.disabled = true;
            btnAll.textContent = '⏳ Saving All 3 Steps...';
            statusAll.className = 'status-msg';
            const ok1 = await saveStep(1);
            const ok2 = await saveStep(2);
            const ok3 = await saveStep(3);
            if (ok1 && ok2 && ok3) {
                statusAll.className = 'status-msg status-ok';
                statusAll.textContent = '🎉 All 3 Steps (MCQs + Flashcards + Quick Revision + Reels) saved successfully!';
            } else {
                statusAll.className = 'status-msg status-err';
                statusAll.textContent = '⚠️ One or more steps had an error. Check the messages above.';
            }
            btnAll.textContent = '🚀 Save All 3 Steps Together (MCQs + Flashcards + Quick Revision + Reels)';
            refreshSaveButtons();
        }
    </script>
</body>
</html>
