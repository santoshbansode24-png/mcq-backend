<?php
/**
 * Admin: Veeru AI Voice Tutor (PDF Upload -> All 3 Languages MR, HI, EN Voice Generator)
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
require_once __DIR__ . '/../backend/api/tutor_helpers.php';

ensureTutorTables($pdo);

// Load classes, subjects, chapters for this board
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
    SELECT ch.chapter_id, ch.chapter_name, ch.subject_id,
        SUM(CASE WHEN tt.language = 'mr' AND tt.audio_path IS NOT NULL THEN 1 ELSE 0 END) AS mr_audio,
        SUM(CASE WHEN tt.language = 'hi' AND tt.audio_path IS NOT NULL THEN 1 ELSE 0 END) AS hi_audio,
        SUM(CASE WHEN tt.language = 'en' AND tt.audio_path IS NOT NULL THEN 1 ELSE 0 END) AS en_audio
    FROM chapters ch
    JOIN subjects s ON ch.subject_id = s.subject_id
    JOIN classes c ON s.class_id = c.class_id
    LEFT JOIN chapter_tutor_topics tt ON tt.chapter_id = ch.chapter_id
    WHERE c.board_type = ?
    GROUP BY ch.chapter_id, ch.chapter_name, ch.subject_id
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
    <title>Veeru AI Tutor (PDF to 3-Language Voice) - Admin</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f3f4f6; color: #1f2937; }
        .topbar { background: linear-gradient(135deg, #4f46e5, #7c3aed); color: #fff; padding: 16px 28px; display: flex; justify-content: space-between; align-items: center; }
        .topbar h1 { font-size: 20px; font-weight: 700; }
        .topbar a { color: #e0e7ff; text-decoration: none; font-weight: 600; font-size: 14px; }
        .wrap { max-width: 1100px; margin: 28px auto; padding: 0 20px; display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
        @media (max-width: 860px) { .wrap { grid-template-columns: 1fr; } }
        .card { background: #fff; border-radius: 14px; padding: 24px; box-shadow: 0 4px 16px rgba(0,0,0,0.06); }
        .card h2 { font-size: 18px; margin-bottom: 6px; color: #111827; }
        .sub { font-size: 13px; color: #6b7280; margin-bottom: 18px; line-height: 1.5; }
        label { display: block; font-size: 13px; font-weight: 600; margin-top: 14px; margin-bottom: 6px; color: #374151; }
        select, input[type="file"] { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 14px; background: #fff; }
        .check-row { display: flex; align-items: center; gap: 8px; margin-top: 16px; font-size: 13px; font-weight: 600; color: #374151; }
        .btn { margin-top: 20px; width: 100%; padding: 13px; border: none; border-radius: 10px; background: linear-gradient(135deg, #4f46e5, #6366f1); color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .info-pill { display: inline-block; background: #eef2ff; color: #4338ca; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; margin-bottom: 10px; }
        .status-box { margin-top: 16px; padding: 14px; border-radius: 10px; font-size: 13px; display: none; }
        .status-ok { background: #ecfdf5; border: 1px solid #6ee7b7; color: #065f46; display: block; }
        .status-err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; display: block; }
        .status-load { background: #eff6ff; border: 1px solid #93c5fd; color: #1e40af; display: block; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 10px; }
        th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e5e7eb; }
        th { font-size: 12px; color: #6b7280; text-transform: uppercase; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
        .badge-yes { background: #dcfce7; color: #166534; }
        .badge-no { background: #f3f4f6; color: #6b7280; }
    </style>
</head>
<body>
    <div class="topbar">
        <h1>🎙️ Veeru AI Voice Tutor — PDF to 3-Language Voice (<?php echo htmlspecialchars($board_name); ?>)</h1>
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>

    <div class="wrap">
        <div class="card">
            <span class="info-pill">All 3 Voices: Marathi (Default) • Hindi • English</span>
            <h2>Upload Chapter PDF & Generate Voices</h2>
            <p class="sub">
                Upload a chapter PDF in <strong>English, Marathi, or Hindi</strong>. Veeru will extract the full chapter and automatically generate <strong>all 3 voices (Marathi, Hindi, English)</strong> while keeping all technical &amp; scientific terms in English.
            </p>

            <form id="tutorPdfForm">
                <label for="classSelect">1. Select Class</label>
                <select id="classSelect" required>
                    <option value="">-- Select Class --</option>
                    <?php foreach ($classes as $c): ?>
                        <option value="<?php echo $c['class_id']; ?>"><?php echo htmlspecialchars($c['class_name']); ?></option>
                    <?php endforeach; ?>
                </select>

                <label for="subjectSelect">2. Select Subject</label>
                <select id="subjectSelect" required disabled>
                    <option value="">-- Select Subject --</option>
                </select>

                <label for="chapterSelect">3. Select Chapter</label>
                <select id="chapterSelect" name="chapter_id" required disabled>
                    <option value="">-- Select Chapter --</option>
                </select>

                <label for="pdfLang">4. Source PDF Language</label>
                <select id="pdfLang" name="pdf_language">
                    <option value="auto">Auto-Detect (English / Marathi / Hindi)</option>
                    <option value="en">English PDF</option>
                    <option value="mr">Marathi PDF</option>
                    <option value="hi">Hindi PDF</option>
                </select>

                <label for="pdfFile">5. Upload Chapter PDF</label>
                <input type="file" id="pdfFile" name="pdf_file" accept="application/pdf,.pdf" required>

                <div class="check-row">
                    <input type="checkbox" id="genAudio" name="generate_audio" value="1" checked>
                    <label for="genAudio" style="margin:0;">Generate Gemini 2.5 Flash TTS Audio for Marathi, Hindi &amp; English</label>
                </div>

                <button type="submit" id="submitBtn" class="btn">🚀 Extract PDF &amp; Generate All 3 Voices</button>
            </form>

            <div id="statusBox" class="status-box"></div>
        </div>

        <div class="card">
            <h2>Chapter Voice Status</h2>
            <p class="sub">Chapters in the selected subject and how many cached voice clips exist for Marathi (MR), Hindi (HI), and English (EN).</p>
            <table>
                <thead>
                    <tr>
                        <th>Chapter</th>
                        <th>MR</th>
                        <th>HI</th>
                        <th>EN</th>
                    </tr>
                </thead>
                <tbody id="chapterStatusBody">
                    <tr><td colspan="4" style="color:#6b7280;">Select a Class and Subject to view chapters.</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <script>
        const subjects = <?php echo json_encode($subjects, JSON_UNESCAPED_UNICODE); ?>;
        const chapters = <?php echo json_encode($chapters, JSON_UNESCAPED_UNICODE); ?>;

        const classSel = document.getElementById('classSelect');
        const subjSel = document.getElementById('subjectSelect');
        const chapSel = document.getElementById('chapterSelect');
        const statusBody = document.getElementById('chapterStatusBody');
        const form = document.getElementById('tutorPdfForm');
        const submitBtn = document.getElementById('submitBtn');
        const statusBox = document.getElementById('statusBox');

        classSel.addEventListener('change', () => {
            const cid = classSel.value;
            subjSel.innerHTML = '<option value="">-- Select Subject --</option>';
            chapSel.innerHTML = '<option value="">-- Select Chapter --</option>';
            chapSel.disabled = true;
            statusBody.innerHTML = '<tr><td colspan="4" style="color:#6b7280;">Select a Subject to view chapters.</td></tr>';

            if (!cid) { subjSel.disabled = true; return; }
            const filtered = subjects.filter(s => String(s.class_id) === String(cid));
            filtered.forEach(s => {
                const opt = document.createElement('option');
                opt.value = s.subject_id;
                opt.textContent = s.subject_name;
                subjSel.appendChild(opt);
            });
            subjSel.disabled = false;
        });

        subjSel.addEventListener('change', () => {
            const sid = subjSel.value;
            chapSel.innerHTML = '<option value="">-- Select Chapter --</option>';
            if (!sid) { chapSel.disabled = true; return; }

            const filtered = chapters.filter(c => String(c.subject_id) === String(sid));
            statusBody.innerHTML = '';

            filtered.forEach(c => {
                const opt = document.createElement('option');
                opt.value = c.chapter_id;
                opt.textContent = c.chapter_name;
                chapSel.appendChild(opt);

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td>${c.chapter_name}</td>
                    <td><span class="badge ${c.mr_audio > 0 ? 'badge-yes' : 'badge-no'}">${c.mr_audio}</span></td>
                    <td><span class="badge ${c.hi_audio > 0 ? 'badge-yes' : 'badge-no'}">${c.hi_audio}</span></td>
                    <td><span class="badge ${c.en_audio > 0 ? 'badge-yes' : 'badge-no'}">${c.en_audio}</span></td>
                `;
                statusBody.appendChild(tr);
            });
            chapSel.disabled = false;
        });

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            submitBtn.disabled = true;
            statusBox.className = 'status-box status-load';
            statusBox.innerHTML = '⏳ Reading PDF and generating Marathi, Hindi &amp; English scripts + Gemini voices... This may take 30–90 seconds. Please wait.';

            const fd = new FormData(form);
            if (!document.getElementById('genAudio').checked) {
                fd.set('generate_audio', '0');
            }

            try {
                const res = await fetch('../backend/api/admin_upload_tutor_pdf.php', {
                    method: 'POST',
                    body: fd
                });
                const data = await res.json();
                if (data.status === 'success') {
                    const s = data.summary || {};
                    statusBox.className = 'status-box status-ok';
                    statusBox.innerHTML = `
                        <strong>✅ ${data.message}</strong><br><br>
                        • <strong>Marathi (MR):</strong> ${s.mr?.topics_saved || 0} topics, ${s.mr?.audio_generated || 0} audio files<br>
                        • <strong>Hindi (HI):</strong> ${s.hi?.topics_saved || 0} topics, ${s.hi?.audio_generated || 0} audio files<br>
                        • <strong>English (EN):</strong> ${s.en?.topics_saved || 0} topics, ${s.en?.audio_generated || 0} audio files<br><br>
                        Refresh the page to see updated table counts!
                    `;
                } else {
                    throw new Error(data.message || 'Unknown error');
                }
            } catch (err) {
                statusBox.className = 'status-box status-err';
                statusBox.textContent = '❌ Error: ' + err.message;
            } finally {
                submitBtn.disabled = false;
            }
        });
    </script>
</body>
</html>
