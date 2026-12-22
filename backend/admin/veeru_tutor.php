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
require_once __DIR__ . '/../api/tutor_helpers.php';

ensureTutorTables($pdo);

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
    <title>Veeru AI Voice Tutor - Admin</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="admin_theme.css?v=<?php echo time(); ?>">
    <style>
        .wrap { max-width: 1180px; margin: 28px auto; padding: 0 24px; display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
        @media (max-width: 860px) { .wrap { grid-template-columns: 1fr; } }
        .card { background: #fff; border-radius: 14px; padding: 24px; box-shadow: 0 4px 16px rgba(0,0,0,0.06); }
        .card h2 { font-size: 18px; margin-bottom: 6px; color: #111827; }
        .sub { font-size: 13px; color: #6b7280; margin-bottom: 18px; line-height: 1.5; }
        label { display: block; font-size: 13px; font-weight: 600; margin-top: 14px; margin-bottom: 6px; color: #374151; }
        select, input[type="file"], textarea { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 14px; background: #fff; box-sizing: border-box; }
        textarea { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; min-height: 170px; resize: vertical; }
        .tab-bar { display: flex; gap: 8px; margin: 16px 0 4px; background: #f3f4f6; padding: 4px; border-radius: 10px; }
        .tab-btn { flex: 1; padding: 9px 10px; border: none; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; background: transparent; color: #4b5563; }
        .tab-btn.active { background: #fff; color: #4f46e5; box-shadow: 0 1px 4px rgba(0,0,0,0.08); }
        .btn-outline { margin-top: 10px; width: 100%; padding: 10px; border: 1px dashed #4f46e5; border-radius: 10px; background: #eef2ff; color: #4338ca; font-size: 13px; font-weight: 700; cursor: pointer; }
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
    <div class="header glass">
        <h1>🎙️ Veeru AI Voice Tutor</h1>
        <div class="center-actions">
            <a href="select_board.php" class="btn-switch-board">🔁 Switch Board</a>
            <span>Running: <?php echo htmlspecialchars($board_name); ?></span>
        </div>
        <div class="header-right">
            <div class="admin-info">
                <div class="name"><span><?php echo htmlspecialchars($board_name); ?></span> &nbsp; <?php echo htmlspecialchars($_SESSION['admin_name'] ?? 'Admin'); ?></div>
                <div class="email"><?php echo htmlspecialchars($_SESSION['admin_email'] ?? ''); ?></div>
            </div>
            <a href="logout.php" class="btn-logout">Logout</a>
        </div>
    </div>
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <div class="wrap">
        <div class="card">
            <span class="info-pill">Sarvam AI Voices: Marathi (Default) • Hindi • English</span>
            <h2>Add Chapter Voice Lesson</h2>
            <p class="sub">
                Select Class, Subject &amp; Chapter below, then either <strong>Paste JSON Script</strong> (generated for free via ChatGPT / Gemini Web) or upload a PDF directly.
            </p>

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
            <select id="chapterSelect" required disabled>
                <option value="">-- Select Chapter --</option>
            </select>

            <div class="tab-bar">
                <button type="button" class="tab-btn active" id="tabJsonBtn">📋 Paste JSON Script (Free)</button>
                <button type="button" class="tab-btn" id="tabPdfBtn">📄 Upload PDF (Gemini API)</button>
            </div>

            <!-- TAB 1: Paste JSON Script (Free via ChatGPT / Gemini Web) -->
            <form id="tutorJsonForm">
                <label for="jsonLang">4. JSON Language</label>
                <select id="jsonLang" name="language">
                    <option value="all">All 3 Languages (MR + HI + EN JSON)</option>
                    <option value="mr">Marathi Only (mr)</option>
                    <option value="hi">Hindi Only (hi)</option>
                    <option value="en">English Only (en)</option>
                </select>

                <button type="button" id="copyPromptBtn" class="btn-outline">📋 Copy Prompt for ChatGPT / Gemini Web (₹0)</button>

                <label for="jsonPayload">5. Paste JSON Script Here</label>
                <textarea id="jsonPayload" name="json_payload" placeholder='Paste JSON output from ChatGPT or Gemini Web here...' required></textarea>

                <div class="check-row">
                    <input type="checkbox" id="genAudioJson" name="generate_audio" value="1" checked>
                    <label for="genAudioJson" style="margin:0;">Generate Sarvam AI Voice Audio (.mp3)</label>
                </div>

                <button type="submit" id="submitJsonBtn" class="btn">💾 Save Script &amp; Generate Voice</button>
            </form>

            <!-- TAB 2: Upload Chapter PDF -->
            <form id="tutorPdfForm" style="display:none;">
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
                    <label for="genAudio" style="margin:0;">Generate Voice Audio for Marathi, Hindi &amp; English</label>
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
        const jsonForm = document.getElementById('tutorJsonForm');
        const submitBtn = document.getElementById('submitBtn');
        const submitJsonBtn = document.getElementById('submitJsonBtn');
        const statusBox = document.getElementById('statusBox');
        const tabJsonBtn = document.getElementById('tabJsonBtn');
        const tabPdfBtn = document.getElementById('tabPdfBtn');
        const copyPromptBtn = document.getElementById('copyPromptBtn');

        tabJsonBtn.addEventListener('click', () => {
            tabJsonBtn.classList.add('active');
            tabPdfBtn.classList.remove('active');
            jsonForm.style.display = 'block';
            form.style.display = 'none';
            statusBox.className = 'status-box';
        });

        tabPdfBtn.addEventListener('click', () => {
            tabPdfBtn.classList.add('active');
            tabJsonBtn.classList.remove('active');
            form.style.display = 'block';
            jsonForm.style.display = 'none';
            statusBox.className = 'status-box';
        });

        copyPromptBtn.addEventListener('click', async () => {
            const chapName = chapSel.options[chapSel.selectedIndex]?.text || 'this chapter';
            const langChoice = document.getElementById('jsonLang').value;
            const singleLangName = langChoice === 'hi' ? 'Hindi' : (langChoice === 'en' ? 'English' : 'Marathi');

            const promptText = langChoice === 'all'
                ? `You are 'Veeru', a warm Indian school AI Tutor (Grades 1-10). Read the attached Chapter PDF ("${chapName}") and generate spoken voice scripts in ALL 3 languages: Marathi ("mr"), Hindi ("hi"), and English ("en").\n\nRULES:\n- Keep ALL scientific, mathematical, and textbook technical terms in English.\n- Pure spoken style: ZERO markdown, NO bullets, NO asterisks (*), NO hashtags (#), NO emojis. Use commas and ellipses (...) for natural breathing pauses.\n- full_topics: topic_index 0 (Intro, 3-4 sentences), topic_index 1..N (3-5 micro-topics of 80-110 words each with 1 Indian daily-life example + 1 recall_question), topic_index 99 (Final Summary, 140-180 words).\n- short_recall: 1 crisp 150-220 word summary + 2 rapid-fire recall questions.\n\nReturn ONLY valid JSON matching:\n{\n  "mr": { "full_topics": [{"topic_index":0,"title":"...","key_terms":["..."],"script_text":"...","recall_question":""}], "short_recall": {"title":"Quick Revision","key_terms":["..."],"script_text":"...","recall_question":"..."} },\n  "hi": { "full_topics": [...], "short_recall": {...} },\n  "en": { "full_topics": [...], "short_recall": {...} }\n}`
                : `You are 'Veeru', a warm Indian school AI Tutor (Grades 1-10). Read the attached Chapter PDF ("${chapName}") and generate spoken voice scripts in ${singleLangName}.\n\nRULES:\n- Keep ALL scientific, mathematical, and textbook technical terms in English.\n- Pure spoken style: ZERO markdown, NO bullets, NO asterisks (*), NO hashtags (#), NO emojis. Use commas and ellipses (...) for natural breathing pauses.\n- full_topics: topic_index 0 (Intro, 3-4 sentences), topic_index 1..N (3-5 micro-topics of 80-110 words each with 1 Indian daily-life example + 1 recall_question), topic_index 99 (Final Summary, 140-180 words).\n- short_recall: 1 crisp 150-220 word summary + 2 rapid-fire recall questions.\n\nReturn ONLY valid JSON matching:\n{\n  "full_topics": [{"topic_index":0,"title":"...","key_terms":["..."],"script_text":"...","recall_question":""}],\n  "short_recall": {"title":"Quick Revision","key_terms":["..."],"script_text":"...","recall_question":"..."}\n}`;

            try {
                await navigator.clipboard.writeText(promptText);
                copyPromptBtn.textContent = '✅ Prompt Copied! Paste in ChatGPT / Gemini + Upload PDF';
                setTimeout(() => {
                    copyPromptBtn.textContent = '📋 Copy Prompt for ChatGPT / Gemini Web (₹0)';
                }, 3000);
            } catch (err) {
                alert(promptText);
            }
        });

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

        jsonForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!chapSel.value) {
                alert('Please select Class, Subject, and Chapter first.');
                return;
            }
            submitJsonBtn.disabled = true;
            statusBox.className = 'status-box status-load';
            statusBox.innerHTML = '⏳ Saving script &amp; generating Sarvam AI voices... Please wait.';

            const fd = new FormData(jsonForm);
            fd.set('chapter_id', chapSel.value);
            if (!document.getElementById('genAudioJson').checked) {
                fd.set('generate_audio', '0');
            }

            try {
                const res = await fetch('../api/admin_import_tutor_json.php', {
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
                submitJsonBtn.disabled = false;
            }
        });

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!chapSel.value) {
                alert('Please select Class, Subject, and Chapter first.');
                return;
            }
            submitBtn.disabled = true;
            statusBox.className = 'status-box status-load';
            statusBox.innerHTML = '⏳ Reading PDF and generating Marathi, Hindi &amp; English scripts + voices... This may take 30–90 seconds. Please wait.';

            const fd = new FormData(form);
            fd.set('chapter_id', chapSel.value);
            if (!document.getElementById('genAudio').checked) {
                fd.set('generate_audio', '0');
            }

            try {
                const res = await fetch('../api/admin_upload_tutor_pdf.php', {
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
