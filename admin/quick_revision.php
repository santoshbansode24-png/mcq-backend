<?php
/**
 * Quick Revision Management
 * Veeru
 */
session_start();
if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: index.php');
    exit();
}

// Check for Board Selection
if (!isset($_SESSION['admin_selected_board'])) {
    header('Location: select_board.php');
    exit();
}
$selected_board = $_SESSION['admin_selected_board'];
$board_name = $_SESSION['board_name'];

require_once '../config/db.php';

// Handle Sample CSV Downloads (UTF-8 BOM for Marathi Excel compatibility)
if (isset($_GET['action']) && in_array($_GET['action'], ['download_reel_sample', 'download_qa_sample'])) {
    $isReelSample = ($_GET['action'] === 'download_reel_sample');
    $filename = $isReelSample ? 'reel_bilingual_sample.csv' : 'quick_revision_bilingual_sample.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF");
    if ($isReelSample) {
        fputcsv($out, ['Question', 'Option_A', 'Option_B', 'Correct', 'Explanation', 'Question_MR', 'Option_A_MR', 'Option_B_MR', 'Correct_MR', 'Explanation_MR']);
        fputcsv($out, [
            'Have you ever wondered why an astronaut floats in space? Many students think there is zero gravity there... So tell me, why does an astronaut actually feel weightless?',
            'State of orbital free fall',
            'Absence of all gravity',
            'A',
            'Step 1: First, remember that gravity is still strong in orbit... about 90 percent of Earths gravity.|Step 2: Both the astronaut and the spacecraft are falling freely toward Earth together, so there is no floor pushing back.|Step 3: Exam Tip: Weightlessness happens due to orbital free fall, not zero gravity.',
            'अंतराळवीर अवकाशात का तरंगतात, असा प्रश्न तुम्हाला पडला असेल... चला तर सांगा, अंतराळवीराला अवकाशात वजनहीन का वाटते?',
            'कक्षीय मुक्त पतन (Orbital Free Fall)',
            'गुरुत्वाकर्षणाचा पूर्ण अभाव',
            'A',
            'Step 1: लक्षात ठेवा, अवकाशातही पृथ्वीचे गुरुत्वाकर्षण असते... सुमारे 90 टक्के.|Step 2: अंतराळवीर आणि यान हे दोघेही एकत्र पृथ्वीकडे मुक्त पतन करत असतात, त्यामुळे पायाखाली कोणताही दाब जाणवत नाही.|Step 3: परीक्षेसाठी टीप: वजनहीनता ही मुक्त पतनामुळे जाणवते, शून्य गुरुत्वाकर्षणामुळे नाही.'
        ]);
    } else {
        fputcsv($out, ['Question', 'Answer', 'Explanation', 'Question_MR', 'Answer_MR', 'Explanation_MR']);
        fputcsv($out, [
            'What is the SI unit of Universal Gravitational Constant (G)?',
            'Nm²/kg²',
            'Determined experimentally by Henry Cavendish... its value is 6.673 × 10⁻¹¹ Nm²/kg² everywhere in the universe.',
            'वैश्विक गुरुत्वाकर्षण स्थिरांक (G) चे SI एकक काय आहे?',
            'Nm²/kg²',
            'हेन्री कॅव्हेंडिश यांनी याचे मूल्य शोधले... विश्वात सर्वत्र G चे मूल्य 6.673 × 10⁻¹¹ Nm²/kg² स्थिर राहते.'
        ]);
    }
    fclose($out);
    exit();
}

// Handle Delete
if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    // Verify revision belongs to current board
    $check = $pdo->prepare("
        SELECT qr.revision_id FROM quick_revision qr
        JOIN chapters ch ON qr.chapter_id = ch.chapter_id
        JOIN subjects s ON ch.subject_id = s.subject_id
        JOIN classes c ON s.class_id = c.class_id
        WHERE qr.revision_id = ? AND c.board_type = ?
    ");
    $check->execute([$id, $selected_board]);
    
    if ($check->fetch()) {
        $stmt = $pdo->prepare("DELETE FROM quick_revision WHERE revision_id = ?");
        $stmt->execute([$id]);
    }
    header('Location: quick_revision.php');
    exit();
}

// Handle Add Revision
$message = '';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $chapter_id = intval($_POST['chapter_id']);
    $lang = strtolower(trim($_POST['language'] ?? 'en'));
    $title = sanitizeInput($_POST['title'] ?? '');
    if (empty($title)) {
        $stmtCh = $pdo->prepare("SELECT chapter_name FROM chapters WHERE chapter_id = ?");
        $stmtCh->execute([$chapter_id]);
        $ch_name = $stmtCh->fetchColumn() ?: 'Chapter';
        $title = $ch_name . " - Revision";
    }
    $summary = sanitizeInput($_POST['summary'] ?? '');
    if (empty($summary)) {
        $summary = "Quick revision notes for " . $title;
    }
    $key_points = [];

    // 1. Handle CSV Upload if present
    if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] == 0) {
        $file = $_FILES['csv_file']['tmp_name'];
        
        // Read file content
        $content = file_get_contents($file);
        
        // Strip UTF-8 BOM if present (common when saving from Excel)
        $bom = pack('H*','EFBBBF');
        $content = preg_replace("/^$bom/", '', $content);

        // Detect and Convert to UTF-8 (Vital for Marathi/Hindi text)
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'auto');
        }

        // Parse with memory stream for RFC 4180 CSV compliance (handles quotes, commas, multiline)
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $rowNum = 0;
        $isReelCsv = false;
        $hasMarathiCols = false;
        $key_points_mr = [];

        while (($data = fgetcsv($stream)) !== false) {
            $rowNum++;
            if (empty($data) || count($data) < 2) continue;

            $col0 = trim($data[0] ?? '');
            $col1 = trim($data[1] ?? '');
            $col2 = trim($data[2] ?? '');
            $col3 = trim($data[3] ?? '');
            $col4 = trim($data[4] ?? '');

            // Detect header row & format (3-col Q&A, 5-col Reel, 6-col Bilingual Q&A, or 10-col Bilingual Reel)
            if ($rowNum === 1 && (stripos($col0, 'question') !== false || stripos($col1, 'answer') !== false || stripos($col1, 'option') !== false)) {
                if (stripos($col1, 'option') !== false || stripos($col3, 'correct') !== false) {
                    $isReelCsv = true;
                }
                if (count($data) >= 10 || ($isReelCsv === false && count($data) >= 6 && stripos($data[3] ?? '', 'question') !== false)) {
                    $hasMarathiCols = true;
                }
                continue;
            }

            // Auto-detect Reel format even without header if col3 is A/B
            if (!$isReelCsv && count($data) >= 5 && in_array(strtoupper($col3), ['A', 'B'])) {
                $isReelCsv = true;
            }
            if (!$hasMarathiCols && (($isReelCsv && count($data) >= 10) || (!$isReelCsv && count($data) >= 6))) {
                $hasMarathiCols = true;
            }

            if ($isReelCsv) {
                $q = $col0;
                $optA = $col1;
                $optB = $col2;
                $correct = strtoupper($col3) === 'B' ? 'B' : 'A';
                $e = $col4;
                $a = ($correct === 'B') ? $optB : $optA;

                if (!empty($q) && !empty($optA) && !empty($optB)) {
                    $key_points[] = [
                        'q' => sanitizeInput($q),
                        'opt_a' => sanitizeInput($optA),
                        'opt_b' => sanitizeInput($optB),
                        'correct' => $correct,
                        'a' => sanitizeInput($a),
                        'e' => sanitizeInput($e)
                    ];
                }

                if ($hasMarathiCols && !empty(trim($data[5] ?? ''))) {
                    $qMr = trim($data[5] ?? '');
                    $optAMr = trim($data[6] ?? '');
                    $optBMr = trim($data[7] ?? '');
                    $correctMr = strtoupper(trim($data[8] ?? $correct)) === 'B' ? 'B' : 'A';
                    $eMr = trim($data[9] ?? '');
                    $aMr = ($correctMr === 'B') ? $optBMr : $optAMr;

                    if (!empty($qMr) && !empty($optAMr) && !empty($optBMr)) {
                        $key_points_mr[] = [
                            'q' => sanitizeInput($qMr),
                            'opt_a' => sanitizeInput($optAMr),
                            'opt_b' => sanitizeInput($optBMr),
                            'correct' => $correctMr,
                            'a' => sanitizeInput($aMr),
                            'e' => sanitizeInput($eMr)
                        ];
                    }
                }
            } else {
                if (!empty($col0) && !empty($col1)) {
                    $key_points[] = [
                        'q' => sanitizeInput($col0),
                        'a' => sanitizeInput($col1),
                        'e' => sanitizeInput($col2)
                    ];
                }
                if ($hasMarathiCols && !empty(trim($data[3] ?? '')) && !empty(trim($data[4] ?? ''))) {
                    $key_points_mr[] = [
                        'q' => sanitizeInput(trim($data[3] ?? '')),
                        'a' => sanitizeInput(trim($data[4] ?? '')),
                        'e' => sanitizeInput(trim($data[5] ?? ''))
                    ];
                }
            }
        }
        fclose($stream);
    }

    // 2. Handle Manual Inputs (Quick Revision Q&A + Reel 2-Option Builder)
    $upload_mode = $_POST['upload_mode'] ?? 'qa';
    if ($upload_mode === 'reel') {
        $rQuestions = $_POST['reel_questions'] ?? [];
        $rOptA = $_POST['reel_opt_a'] ?? [];
        $rOptB = $_POST['reel_opt_b'] ?? [];
        $rCorrect = $_POST['reel_correct'] ?? [];
        $rExp = $_POST['reel_explanations'] ?? [];
        $rQuestionsMr = $_POST['reel_questions_mr'] ?? [];
        $rOptAMr = $_POST['reel_opt_a_mr'] ?? [];
        $rOptBMr = $_POST['reel_opt_b_mr'] ?? [];
        $rExpMr = $_POST['reel_explanations_mr'] ?? [];

        for ($i = 0; $i < count($rQuestions); $i++) {
            $qVal = trim($rQuestions[$i] ?? '');
            $aVal = trim($rOptA[$i] ?? '');
            $bVal = trim($rOptB[$i] ?? '');
            $cVal = strtoupper(trim($rCorrect[$i] ?? 'A')) === 'B' ? 'B' : 'A';
            if (!empty($qVal) && !empty($aVal) && !empty($bVal)) {
                $key_points[] = [
                    'q' => sanitizeInput($qVal),
                    'opt_a' => sanitizeInput($aVal),
                    'opt_b' => sanitizeInput($bVal),
                    'correct' => $cVal,
                    'a' => sanitizeInput($cVal === 'B' ? $bVal : $aVal),
                    'e' => sanitizeInput($rExp[$i] ?? '')
                ];
            }
            $qMrVal = trim($rQuestionsMr[$i] ?? '');
            $aMrVal = trim($rOptAMr[$i] ?? '');
            $bMrVal = trim($rOptBMr[$i] ?? '');
            if (!empty($qMrVal) && !empty($aMrVal) && !empty($bMrVal)) {
                $key_points_mr[] = [
                    'q' => sanitizeInput($qMrVal),
                    'opt_a' => sanitizeInput($aMrVal),
                    'opt_b' => sanitizeInput($bMrVal),
                    'correct' => $cVal,
                    'a' => sanitizeInput($cVal === 'B' ? $bMrVal : $aMrVal),
                    'e' => sanitizeInput($rExpMr[$i] ?? '')
                ];
            }
        }
    } else {
        $questions = $_POST['questions'] ?? [];
        $answers = $_POST['answers'] ?? [];
        $explanations = $_POST['explanations'] ?? [];
        $questions_mr = $_POST['questions_mr'] ?? [];
        $answers_mr = $_POST['answers_mr'] ?? [];
        $explanations_mr = $_POST['explanations_mr'] ?? [];
        
        for ($i = 0; $i < count($questions); $i++) {
            if (!empty(trim($questions[$i] ?? '')) && !empty(trim($answers[$i] ?? ''))) {
                $key_points[] = [
                    'q' => sanitizeInput($questions[$i]),
                    'a' => sanitizeInput($answers[$i]),
                    'e' => isset($explanations[$i]) ? sanitizeInput($explanations[$i]) : ''
                ];
            }
            if (!empty(trim($questions_mr[$i] ?? '')) && !empty(trim($answers_mr[$i] ?? ''))) {
                $key_points_mr[] = [
                    'q' => sanitizeInput($questions_mr[$i]),
                    'a' => sanitizeInput($answers_mr[$i]),
                    'e' => isset($explanations_mr[$i]) ? sanitizeInput($explanations_mr[$i]) : ''
                ];
            }
        }
    }
    
    if (empty($key_points)) {
        $message = "Error: Please add at least one Q&A pair via form or CSV.";
    } else {
        $json_points = json_encode($key_points, JSON_UNESCAPED_UNICODE);
        $json_points_mr = !empty($key_points_mr) ? json_encode($key_points_mr, JSON_UNESCAPED_UNICODE) : null;
        
        try {
            // Check if revision already exists for this chapter (Upsert)
            $checkExisting = $pdo->prepare("SELECT revision_id FROM quick_revision WHERE chapter_id = ?");
            $checkExisting->execute([$chapter_id]);
            $existingId = $checkExisting->fetchColumn();

            if ($existingId) {
                if ($lang === 'mr') {
                    $stmt = $pdo->prepare("UPDATE quick_revision SET title_mr = ?, summary_mr = ?, key_points_mr = ?, title = CASE WHEN title IS NULL OR title = '' OR title = 'Revision' THEN ? ELSE title END, summary = CASE WHEN summary IS NULL OR summary = '' THEN ? ELSE summary END, key_points = CASE WHEN key_points IS NULL OR key_points = '' OR key_points = '[]' THEN ? ELSE key_points END, created_at = NOW() WHERE revision_id = ?");
                    $stmt->execute([$title, $summary, $json_points, $title, $summary, $json_points, $existingId]);
                } elseif ($lang === 'hi') {
                    $stmt = $pdo->prepare("UPDATE quick_revision SET title_hi = ?, summary_hi = ?, key_points_hi = ?, created_at = NOW() WHERE revision_id = ?");
                    $stmt->execute([$title, $summary, $json_points, $existingId]);
                } else {
                    if ($json_points_mr !== null) {
                        $stmt = $pdo->prepare("UPDATE quick_revision SET title = ?, summary = ?, key_points = ?, key_points_mr = ?, created_at = NOW() WHERE revision_id = ?");
                        $stmt->execute([$title, $summary, $json_points, $json_points_mr, $existingId]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE quick_revision SET title = ?, summary = ?, key_points = ?, created_at = NOW() WHERE revision_id = ?");
                        $stmt->execute([$title, $summary, $json_points, $existingId]);
                    }
                }
                $mrNote = ($json_points_mr !== null) ? " + Marathi (" . count($key_points_mr) . " points)" : "";
                $message = "Quick Revision updated successfully (" . strtoupper($lang) . ")! (" . count($key_points) . " points{$mrNote})";
            } else {
                if ($lang === 'mr') {
                    $stmt = $pdo->prepare("INSERT INTO quick_revision (chapter_id, title, summary, key_points, title_mr, summary_mr, key_points_mr) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$chapter_id, $title, $summary, $json_points, $title, $summary, $json_points]);
                } elseif ($lang === 'hi') {
                    $stmt = $pdo->prepare("INSERT INTO quick_revision (chapter_id, title, summary, key_points, title_hi, summary_hi, key_points_hi) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$chapter_id, $title, $summary, $json_points, $title, $summary, $json_points]);
                } else {
                    if ($json_points_mr !== null) {
                        $stmt = $pdo->prepare("INSERT INTO quick_revision (chapter_id, title, summary, key_points, key_points_mr) VALUES (?, ?, ?, ?, ?)");
                        $stmt->execute([$chapter_id, $title, $summary, $json_points, $json_points_mr]);
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO quick_revision (chapter_id, title, summary, key_points) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$chapter_id, $title, $summary, $json_points]);
                    }
                }
                $mrNote = ($json_points_mr !== null) ? " + Marathi (" . count($key_points_mr) . " points)" : "";
                $message = "Quick Revision added successfully (" . strtoupper($lang) . ")! (" . count($key_points) . " points{$mrNote})";
            }
        } catch (PDOException $e) {
            $message = "Error: Database error - " . $e->getMessage();
        }
    }
}

// Get Classes for Initial Dropdown
$classes_query = $pdo->prepare("SELECT * FROM classes WHERE board_type = ? ORDER BY class_id");
$classes_query->execute([$selected_board]);
$classes = $classes_query->fetchAll();

$all_subjects_query = $pdo->prepare("
    SELECT s.* FROM subjects s 
    JOIN classes c ON s.class_id = c.class_id 
    WHERE c.board_type = ? 
    ORDER BY s.subject_name
");
$all_subjects_query->execute([$selected_board]);
$all_subjects = $all_subjects_query->fetchAll();

$all_chapters_query = $pdo->prepare("
    SELECT ch.* FROM chapters ch 
    JOIN subjects s ON ch.subject_id = s.subject_id 
    JOIN classes c ON s.class_id = c.class_id 
    WHERE c.board_type = ? 
    ORDER BY ch.chapter_order
");
$all_chapters_query->execute([$selected_board]);
$all_chapters = $all_chapters_query->fetchAll();

// Get Revisions List
$revisions_query = $pdo->prepare("
    SELECT qr.*, ch.chapter_name, s.subject_name
    FROM quick_revision qr
    JOIN chapters ch ON qr.chapter_id = ch.chapter_id
    JOIN subjects s ON ch.subject_id = s.subject_id
    JOIN classes c ON s.class_id = c.class_id
    WHERE c.board_type = ?
    ORDER BY qr.created_at DESC
");
$revisions_query->execute([$selected_board]);
$revisions = $revisions_query->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Quick Revision - MCQ Admin</title>
    <style>
        /* Reusing Dashboard Styles */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f5f7fa; }
        .header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px 40px; display: flex; justify-content: space-between; align-items: center; }
        .nav { background: white; padding: 0 40px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }
        .nav ul { list-style: none; display: flex; gap: 5px; flex-wrap: wrap; }
        .nav li a { display: block; padding: 18px 25px; color: #666; text-decoration: none; font-weight: 500; border-bottom: 3px solid transparent; }
        .nav li a:hover, .nav li a.active { color: #667eea; border-bottom-color: #667eea; }
        .container { max-width: 1200px; margin: 30px auto; padding: 0 40px; }
        
        .card { background: white; border-radius: 15px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); margin-bottom: 30px; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { padding: 15px; text-align: left; border-bottom: 1px solid #eee; }
        th { color: #666; font-weight: 600; background: #f9f9f9; }
        .btn-delete { color: #ff4444; text-decoration: none; font-weight: 500; }
        
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
        input, select, textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 8px; }
        .btn-add { background: #667eea; color: white; border: none; padding: 10px 20px; border-radius: 8px; cursor: pointer; }
        .alert { background: #d4edda; color: #155724; padding: 10px; border-radius: 8px; margin-bottom: 15px; }

        /* Q&A Styles */
        .qa-container { margin-top: 15px; border: 1px solid #eee; padding: 15px; border-radius: 8px; }
        .qa-row { display: flex; gap: 10px; margin-bottom: 10px; align-items: start; flex-wrap: wrap; }
        .qa-row input, .qa-row textarea { flex: 1; min-width: 200px; }
        .qa-row textarea { height: 38px; padding: 8px; resize: vertical; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; }
        .btn-small { padding: 5px 10px; font-size: 12px; border-radius: 4px; border: none; cursor: pointer; height: 38px; }
        .btn-remove { background: #ff4444; color: white; }
        .btn-plus { background: #28a745; color: white; margin-top: 10px; }
        
        .csv-section { background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px dashed #ccc; }
        .mode-tabs { display: flex; gap: 10px; margin-bottom: 20px; border-bottom: 2px solid #e2e8f0; padding-bottom: 12px; }
        .mode-tab-btn { padding: 10px 20px; border-radius: 10px; border: 2px solid #e2e8f0; background: #f8fafc; color: #475569; font-weight: 700; cursor: pointer; font-size: 14px; transition: all 0.2s; }
        .mode-tab-btn.active { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; border-color: #667eea; box-shadow: 0 4px 12px rgba(102,126,234,0.3); }
        .prompt-box { background: #f5f3ff; border: 1px solid #ddd6fe; border-radius: 10px; padding: 15px; margin-bottom: 20px; }
        .prompt-box-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
        .prompt-pre { background: #1e293b; color: #e2e8f0; padding: 12px; border-radius: 8px; font-size: 12px; line-height: 1.5; white-space: pre-wrap; max-height: 180px; overflow-y: auto; font-family: Consolas, monospace; }
        .btn-copy { background: #7c3aed; color: white; border: none; padding: 6px 14px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; }
        .reel-row { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px; margin-bottom: 12px; }
        
        /* Centered Switch Board Button */
        .header { position: relative; }
        .center-actions {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
        }
        .btn-switch-board {
            background: #ff9f43; /* Bright Orange */
            color: white;
            padding: 10px 25px;
            border-radius: 50px;
            text-decoration: none;
            font-weight: 700;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
            border: 2px solid white;
            font-size: 14px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .btn-switch-board:hover {
            transform: translateY(-2px) scale(1.05);
            box-shadow: 0 6px 20px rgba(0,0,0,0.3);
            background: #ffcd19; /* Lighter Orange */
            color: #333;
        }
    </style>
    <script>
        // Pass PHP data to JS
        const subjects = <?php echo json_encode($all_subjects); ?>;
        const chapters = <?php echo json_encode($all_chapters); ?>;

        function filterSubjects() {
            const classId = document.getElementById('class_select').value;
            const subjectSelect = document.getElementById('subject_select');
            const chapterSelect = document.getElementById('chapter_select');
            
            subjectSelect.innerHTML = '<option value="">Select Subject</option>';
            chapterSelect.innerHTML = '<option value="">Select Chapter (Choose Subject First)</option>';
            
            subjects.forEach(subject => {
                if (subject.class_id == classId) {
                    const option = document.createElement('option');
                    option.value = subject.subject_id;
                    option.textContent = subject.subject_name;
                    subjectSelect.appendChild(option);
                }
            });
        }

        function filterChapters() {
            const subjectId = document.getElementById('subject_select').value;
            const chapterSelect = document.getElementById('chapter_select');
            
            chapterSelect.innerHTML = '<option value="">Select Chapter</option>';
            
            chapters.forEach(chapter => {
                if (chapter.subject_id == subjectId) {
                    const option = document.createElement('option');
                    option.value = chapter.chapter_id;
                    option.textContent = chapter.chapter_name;
                    chapterSelect.appendChild(option);
                }
            });
        }

        function switchUploadMode(mode) {
            document.getElementById('upload_mode_input').value = mode;
            document.getElementById('tab_btn_reel').classList.toggle('active', mode === 'reel');
            document.getElementById('tab_btn_qa').classList.toggle('active', mode === 'qa');

            document.getElementById('prompt_reel_box').style.display = mode === 'reel' ? 'block' : 'none';
            document.getElementById('prompt_qa_box').style.display = mode === 'qa' ? 'block' : 'none';

            document.getElementById('csv_hint_reel').style.display = mode === 'reel' ? 'block' : 'none';
            document.getElementById('csv_hint_qa').style.display = mode === 'qa' ? 'block' : 'none';

            document.getElementById('manual_reel_section').style.display = mode === 'reel' ? 'block' : 'none';
            document.getElementById('manual_qa_section').style.display = mode === 'qa' ? 'block' : 'none';
        }

        function copyPromptText(preId, btn) {
            const text = document.getElementById(preId).textContent;
            navigator.clipboard.writeText(text).then(() => {
                const orig = btn.textContent;
                btn.textContent = '✅ Copied!';
                setTimeout(() => { btn.textContent = orig; }, 2000);
            });
        }

        function addReelRow() {
            const container = document.getElementById('reel_list');
            const div = document.createElement('div');
            div.className = 'reel-row';
            div.innerHTML = `
                <div class="form-grid" style="margin-bottom:8px;">
                    <textarea name="reel_questions[]" placeholder="English Question (First explain what the question asks, then ask with natural pauses ...)" style="grid-column: span 2; height: 60px;"></textarea>
                    <input type="text" name="reel_opt_a[]" placeholder="Option A">
                    <input type="text" name="reel_opt_b[]" placeholder="Option B">
                    <select name="reel_correct[]"><option value="A">Correct: Option A</option><option value="B">Correct: Option B</option></select>
                    <textarea name="reel_explanations[]" placeholder="Step 1: ...|Step 2: ...|Step 3: ..." style="grid-column: span 2; height: 60px;"></textarea>
                </div>
                <div class="form-grid" style="margin-bottom:8px; background:#f5f3ff; padding:8px; border-radius:6px;">
                    <textarea name="reel_questions_mr[]" placeholder="Marathi Question (Optional - मराठी प्रश्न)" style="grid-column: span 2; height: 50px;"></textarea>
                    <input type="text" name="reel_opt_a_mr[]" placeholder="Option A (Marathi)">
                    <input type="text" name="reel_opt_b_mr[]" placeholder="Option B (Marathi)">
                    <textarea name="reel_explanations_mr[]" placeholder="Marathi Steps: Step 1: ...|Step 2: ...|Step 3: ..." style="grid-column: span 2; height: 50px;"></textarea>
                </div>
                <button type="button" class="btn-small btn-remove" onclick="this.parentElement.remove()">Remove Reel Card</button>
            `;
            container.appendChild(div);
        }

        function addQuaRow() {
            const container = document.getElementById('qa_list');
            const div = document.createElement('div');
            div.className = 'qa-row';
            div.innerHTML = `
                <input type="text" name="questions[]" placeholder="Question (EN)">
                <input type="text" name="answers[]" placeholder="Answer (EN)">
                <textarea name="explanations[]" placeholder="Explanation (EN - Optional)"></textarea>
                <input type="text" name="questions_mr[]" placeholder="Question (MR - Optional)">
                <input type="text" name="answers_mr[]" placeholder="Answer (MR - Optional)">
                <textarea name="explanations_mr[]" placeholder="Explanation (MR - Optional)"></textarea>
                <button type="button" class="btn-small btn-remove" onclick="this.parentElement.remove()">X</button>
            `;
            container.appendChild(div);
        }
    </script>
</head>
<body>
    <div class="header">
        <h1>🎓 MCQ Admin Panel</h1>
        
        <!-- Centered Switch Button -->
        <div class="center-actions">
            <a href="select_board.php" class="btn-switch-board">
                🔁 Switch Board
            </a>
        </div>

        <div class="header-right">
            <div class="admin-info">
                <div class="name" style="margin-bottom: 3px;">
                    <span style="background: rgba(255,255,255,0.2); padding: 2px 8px; border-radius: 4px; font-size: 13px;">
                        <?php echo htmlspecialchars($board_name); ?>
                    </span>
                    &nbsp; <?php echo htmlspecialchars($_SESSION['admin_name']); ?>
                </div>
                <div class="email"><?php echo htmlspecialchars($_SESSION['admin_email']); ?></div>
            </div>
            <a href="logout.php" class="btn-logout">Logout</a>
        </div>
    </div>
    
    <nav class="nav">
        <ul>
            <li><a href="dashboard.php">Dashboard</a></li>
            <li><a href="users.php">Users</a></li>
            <li><a href="classes.php">Classes</a></li>
            <li><a href="subjects.php">Subjects</a></li>
            <li><a href="chapters.php">Chapters</a></li>
            <li><a href="mcqs.php">MCQs</a></li>
            <li><a href="videos.php">Videos</a></li>
            <li><a href="notes.php">Notes</a></li>
            <li><a href="flashcards.php">Flashcards</a></li>
            <li><a href="quick_revision.php" class="active">Quick Revision</a></li>
            <li><a href="data_verification.php">Verify Data</a></li>
            <li><a href="content_manager.php">Content Manager</a></li>
            <li><a href="audit_center.php">Audit Center</a></li>
        </ul>
    </nav>
    
    <div class="container">
        <div class="card">
            <h2>Add Reel / Quick Revision Content</h2>
            <?php if($message): ?><div class="alert"><?php echo $message; ?></div><?php endif; ?>

            <div class="mode-tabs">
                <button type="button" id="tab_btn_reel" class="mode-tab-btn active" onclick="switchUploadMode('reel')">🎬 Reel Feature (2 Options + Step Voice)</button>
                <button type="button" id="tab_btn_qa" class="mode-tab-btn" onclick="switchUploadMode('qa')">⚡ Quick Revision (Q&A)</button>
            </div>

            <!-- AI Prompt Boxes -->
            <div id="prompt_reel_box" class="prompt-box">
                <div class="prompt-box-header">
                    <strong style="color:#5b21b6;">🤖 Reel AI Prompt (Human-Voice Pauses + 2 Options + Bilingual EN/MR)</strong>
                    <button type="button" class="btn-copy" onclick="copyPromptText('prompt_reel_text', this)">📋 Copy Reel Prompt</button>
                </div>
                <pre id="prompt_reel_text" class="prompt-pre">You are an expert, friendly Indian teacher creating short interactive Revision Reels for students.
Generate 10 high-impact Revision Reel cards for the topic: "[INSERT CHAPTER / TOPIC NAME]".

STRICT RULES FOR VOICE & TEACHING STYLE:
1. Question (Question / Question_MR):
   - Do NOT just write a dry one-line question. First briefly explain what the question is actually asking in simple, relatable words, then ask the question clearly.
   - Write it so an AI voice reads it like a warm human teacher: use natural commas , and ... for breathing pauses.
2. Two Options (Option_A, Option_B and Option_A_MR, Option_B_MR):
   - Give exactly 2 crisp, meaningful options. Correct must be A or B.
3. Step-by-Step Explanation (Explanation / Explanation_MR):
   - Format strictly as 3 steps separated by | (pipe): Step 1: ...|Step 2: ...|Step 3: ...
   - Step 1: Explain the core concept behind the question in simple human language (with natural pauses using , and ...).
   - Step 2: Walk through step-by-step why the correct option is right and why the other option is wrong.
   - Step 3: Give a quick exam memory tip or formula.
4. Bilingual Translation System (for the app's EN | मराठी button):
   - Provide BOTH English AND natural, fluent Marathi in the same CSV so English shows by default and Marathi shows when the user taps the translation button.

OUTPUT FORMAT (UTF-8 CSV, wrap every field in double quotes):
"Question","Option_A","Option_B","Correct","Explanation","Question_MR","Option_A_MR","Option_B_MR","Correct_MR","Explanation_MR"</pre>
            </div>

            <div id="prompt_qa_box" class="prompt-box" style="display:none;">
                <div class="prompt-box-header">
                    <strong style="color:#5b21b6;">🤖 Quick Revision AI Prompt (Q&A + Bilingual EN/MR)</strong>
                    <button type="button" class="btn-copy" onclick="copyPromptText('prompt_qa_text', this)">📋 Copy Quick Revision Prompt</button>
                </div>
                <pre id="prompt_qa_text" class="prompt-pre">You are an expert teacher creating Quick Revision notes for students.
Generate 15 crisp Question-Answer-Explanation revision points for the topic: "[INSERT CHAPTER / TOPIC NAME]".

RULES:
1. Keep the classic Quick Revision Q&A style: clear exam-focused Question, concise Answer, and helpful Explanation.
2. Write in a clear, human-readable tone with natural punctuation (, and ...) so Text-to-Speech reads it smoothly with proper pauses.
3. Bilingual Translation System (for the app's EN | मराठी button):
   - Provide BOTH English AND natural, accurate Marathi in the same CSV so English shows by default and Marathi shows when the user taps the translation button.

OUTPUT FORMAT (UTF-8 CSV, wrap every field in double quotes):
"Question","Answer","Explanation","Question_MR","Answer_MR","Explanation_MR"</pre>
            </div>

            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="upload_mode" id="upload_mode_input" value="reel">
                <div class="form-grid">
                    <!-- Dropdowns -->
                    <select id="class_select" onchange="filterSubjects()" required>
                        <option value="">Select Class</option>
                        <?php foreach($classes as $class): ?>
                            <option value="<?php echo $class['class_id']; ?>">
                                <?php echo htmlspecialchars($class['class_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select id="subject_select" onchange="filterChapters()" required>
                        <option value="">Select Subject (Choose Class First)</option>
                    </select>

                    <select name="chapter_id" id="chapter_select" required>
                        <option value="">Select Chapter (Choose Subject First)</option>
                    </select>

                    <select name="language" id="language_select" style="border: 2px solid #6366f1; font-weight: 600; color: #4338ca;">
                        <option value="en">🌐 English (default)</option>
                        <option value="mr">🚩 मराठी (Marathi)</option>
                        <option value="hi">🇮🇳 हिंदी (Hindi)</option>
                    </select>

                    <input type="text" name="title" placeholder="Revision Title (Optional - auto defaults to Chapter Name)" style="grid-column: span 2;">
                    
                    <textarea name="summary" placeholder="Chapter Summary (Optional)..." style="grid-column: span 3; height: 60px; padding: 10px; border: 1px solid #ddd; border-radius: 8px;"></textarea>
                </div>

                <div class="csv-section">
                    <h3>📂 Option 1: Upload CSV (Bulk Import)</h3>
                    <div id="csv_hint_reel" style="font-size: 13px; color: #555; margin-bottom: 10px;">
                        <strong>🎬 Reel CSV Format (5-col or 10-col Bilingual EN+MR):</strong><br>
                        <code>Question, Option_A, Option_B, Correct (A/B), Explanation (Step 1: ...|Step 2: ...|Step 3: ...), Question_MR, Option_A_MR, Option_B_MR, Correct_MR, Explanation_MR</code>
                        <br><br>
                        <a href="?action=download_reel_sample" style="font-size: 13px; color: #667eea; font-weight: 700;">⬇️ Download Bilingual Reel Sample CSV</a>
                    </div>
                    <div id="csv_hint_qa" style="display:none; font-size: 13px; color: #555; margin-bottom: 10px;">
                        <strong>⚡ Quick Revision CSV Format (3-col or 6-col Bilingual EN+MR):</strong><br>
                        <code>Question, Answer, Explanation, Question_MR, Answer_MR, Explanation_MR</code>
                        <br><br>
                        <a href="?action=download_qa_sample" style="font-size: 13px; color: #667eea; font-weight: 700;">⬇️ Download Bilingual Quick Revision Sample CSV</a>
                    </div>
                    <input type="file" name="csv_file" accept=".csv" style="background: white;">
                </div>

                <div id="manual_reel_section" class="qa-container">
                    <h3>🎬 Option 2: Manual Reel Cards (2 Options + Step-by-Step)</h3>
                    <div id="reel_list">
                        <div class="reel-row">
                            <div class="form-grid" style="margin-bottom:8px;">
                                <textarea name="reel_questions[]" placeholder="English Question (First explain what the question asks, then ask with natural pauses ...)" style="grid-column: span 2; height: 60px;"></textarea>
                                <input type="text" name="reel_opt_a[]" placeholder="Option A">
                                <input type="text" name="reel_opt_b[]" placeholder="Option B">
                                <select name="reel_correct[]"><option value="A">Correct: Option A</option><option value="B">Correct: Option B</option></select>
                                <textarea name="reel_explanations[]" placeholder="Step 1: ...|Step 2: ...|Step 3: ..." style="grid-column: span 2; height: 60px;"></textarea>
                            </div>
                            <div class="form-grid" style="margin-bottom:8px; background:#f5f3ff; padding:8px; border-radius:6px;">
                                <textarea name="reel_questions_mr[]" placeholder="Marathi Question (Optional - मराठी प्रश्न)" style="grid-column: span 2; height: 50px;"></textarea>
                                <input type="text" name="reel_opt_a_mr[]" placeholder="Option A (Marathi)">
                                <input type="text" name="reel_opt_b_mr[]" placeholder="Option B (Marathi)">
                                <textarea name="reel_explanations_mr[]" placeholder="Marathi Steps: Step 1: ...|Step 2: ...|Step 3: ..." style="grid-column: span 2; height: 50px;"></textarea>
                            </div>
                            <button type="button" class="btn-small btn-remove" onclick="this.parentElement.remove()">Remove Reel Card</button>
                        </div>
                    </div>
                    <button type="button" class="btn-small btn-plus" onclick="addReelRow()">+ Add Reel Card</button>
                </div>

                <div id="manual_qa_section" class="qa-container" style="display:none;">
                    <h3>⚡ Option 2: Manual Key Points (Q&A + Optional Marathi)</h3>
                    <div id="qa_list">
                        <div class="qa-row">
                            <input type="text" name="questions[]" placeholder="Question (EN)">
                            <input type="text" name="answers[]" placeholder="Answer (EN)">
                            <textarea name="explanations[]" placeholder="Explanation (EN - Optional)"></textarea>
                            <input type="text" name="questions_mr[]" placeholder="Question (MR - Optional)">
                            <input type="text" name="answers_mr[]" placeholder="Answer (MR - Optional)">
                            <textarea name="explanations_mr[]" placeholder="Explanation (MR - Optional)"></textarea>
                            <button type="button" class="btn-small btn-remove" onclick="this.parentElement.remove()">X</button>
                        </div>
                    </div>
                    <button type="button" class="btn-small btn-plus" onclick="addQuaRow()">+ Add Point</button>
                </div>

                <button type="submit" class="btn-add" style="margin-top: 20px; width: 100%;">Save Revision Content</button>
            </form>
        </div>

        <div class="card">
            <h2>Existing Revisions</h2>
            <table>
                <thead>
                    <tr>
                        <th>Title</th>
                        <th>Chapter</th>
                        <th>Languages</th>
                        <th>Points</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($revisions as $rev): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($rev['title']); ?></strong></td>
                        <td>
                            <small style="color:#667eea;font-weight:600;"><?php echo htmlspecialchars($rev['subject_name']); ?></small><br>
                            <?php echo htmlspecialchars($rev['chapter_name']); ?>
                        </td>
                        <td>
                            <span style="display:inline-block;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:700;margin-right:3px;background:<?php echo !empty($rev['key_points']) ? '#dcfce7;color:#166534' : '#f1f5f9;color:#94a3b8'; ?>;">EN</span>
                            <span style="display:inline-block;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:700;margin-right:3px;background:<?php echo !empty($rev['key_points_mr']) ? '#ede9fe;color:#5b21b6' : '#f1f5f9;color:#94a3b8'; ?>;">MR</span>
                            <span style="display:inline-block;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:700;background:<?php echo !empty($rev['key_points_hi']) ? '#ffedd5;color:#9a3412' : '#f1f5f9;color:#94a3b8'; ?>;">HI</span>
                        </td>
                        <td>
                            <?php 
                                $points = json_decode($rev['key_points'], true);
                                echo is_array($points) ? count($points) : 0; 
                            ?> points
                        </td>
                        <td>
                            <button type="button" onclick='showPointsPreview(<?php echo htmlspecialchars(json_encode($points ?: []), ENT_QUOTES, "UTF-8"); ?>, <?php echo htmlspecialchars(json_encode($rev["title"]), ENT_QUOTES, "UTF-8"); ?>)' class="btn-small" style="background:#4f46e5;color:#fff;margin-right:8px;padding:6px 12px;border-radius:6px;cursor:pointer;">👁️ View</button>
                            <a href="?delete=<?php echo $rev['revision_id']; ?>" class="btn-delete" onclick="return confirm('Delete this revision?')">Delete</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Preview Modal -->
    <div id="previewModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.6);z-index:9999;justify-content:center;align-items:center;">
        <div style="background:#fff;width:90%;max-width:700px;max-height:85vh;border-radius:16px;padding:25px;display:flex;flex-direction:column;box-shadow:0 10px 30px rgba(0,0,0,0.3);">
            <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #eee;padding-bottom:12px;margin-bottom:15px;">
                <h3 id="modalTitle" style="color:#1e293b;font-size:18px;">Revision Points</h3>
                <button type="button" onclick="closeModal()" style="background:#f1f5f9;border:none;border-radius:50%;width:32px;height:32px;cursor:pointer;font-weight:bold;font-size:16px;">✕</button>
            </div>
            <div id="modalBody" style="overflow-y:auto;flex:1;padding-right:10px;"></div>
        </div>
    </div>

    <script>
        function showPointsPreview(points, title) {
            document.getElementById('modalTitle').textContent = title || 'Revision Points';
            const body = document.getElementById('modalBody');
            body.innerHTML = '';
            if (!points || points.length === 0) {
                body.innerHTML = '<p style="color:#64748b;">No points found.</p>';
            } else {
                points.forEach((p, idx) => {
                    const q = p.q || p.Question || '';
                    const a = p.a || p.Answer || '';
                    const e = p.e || p.Explanation || '';
                    const optA = p.opt_a || '';
                    const optB = p.opt_b || '';
                    const corr = p.correct || '';
                    const itemDiv = document.createElement('div');
                    itemDiv.style.cssText = 'background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-bottom:12px;';
                    itemDiv.innerHTML = `
                        <div style="font-size:11px;font-weight:bold;color:#6366f1;margin-bottom:4px;">${optA ? '🎬 REEL CARD' : '⚡ POINT'} ${idx + 1}</div>
                        <div style="font-weight:700;color:#0f172a;margin-bottom:6px;">❓ ${escapeHtml(q)}</div>
                        ${optA ? `<div style="font-size:13px;margin-bottom:6px;"><strong>A:</strong> ${escapeHtml(optA)} &nbsp;|&nbsp; <strong>B:</strong> ${escapeHtml(optB)} <span style="color:#16a34a;font-weight:700;">(Correct: ${escapeHtml(corr || 'A')})</span></div>` : `<div style="color:#16a34a;font-weight:600;margin-bottom:6px;">✅ ${escapeHtml(a)}</div>`}
                        ${e ? `<div style="font-size:13px;color:#475569;background:#eef2ff;padding:8px 12px;border-radius:8px;margin-top:6px;">💡 <em>${escapeHtml(e)}</em></div>` : ''}
                    `;
                    body.appendChild(itemDiv);
                });
            }
            document.getElementById('previewModal').style.display = 'flex';
        }

        function closeModal() {
            document.getElementById('previewModal').style.display = 'none';
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
    </script>
</body>
</html>
