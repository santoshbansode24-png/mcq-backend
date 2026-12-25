<?php
/**
 * Admin: Veeru AI Voice Tutor (Marathi & English Only - ₹0 JSON Paste + PDF Upload)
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
        SUM(CASE WHEN tt.language = 'mr' THEN 1 ELSE 0 END) AS mr_topics,
        SUM(CASE WHEN tt.language = 'mr' AND tt.audio_path IS NOT NULL THEN 1 ELSE 0 END) AS mr_audio,
        SUM(CASE WHEN tt.language = 'en' THEN 1 ELSE 0 END) AS en_topics,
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
    <title>Veeru AI Voice Tutor (MR + EN) - Admin</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f3f4f6; color: #1f2937; }
        .topbar { background: linear-gradient(135deg, #4f46e5, #7c3aed); color: #fff; padding: 16px 28px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .topbar h1 { font-size: 20px; font-weight: 700; }
        .topbar-links { display: flex; gap: 12px; align-items: center; }
        .topbar a { color: #e0e7ff; text-decoration: none; font-weight: 600; font-size: 13.5px; padding: 6px 12px; border-radius: 8px; background: rgba(255,255,255,0.12); }
        .topbar a:hover { background: rgba(255,255,255,0.22); }
        .wrap { max-width: 1180px; margin: 28px auto; padding: 0 20px 60px; display: grid; grid-template-columns: 1.25fr 0.9fr; gap: 24px; }
        @media (max-width: 900px) { .wrap { grid-template-columns: 1fr; } }
        .card { background: #fff; border-radius: 14px; padding: 24px; box-shadow: 0 4px 16px rgba(0,0,0,0.06); }
        .card h2 { font-size: 18px; margin-bottom: 6px; color: #111827; }
        .sub { font-size: 13px; color: #6b7280; margin-bottom: 16px; line-height: 1.5; }
        .info-pill { display: inline-block; background: #eef2ff; color: #4338ca; padding: 4px 12px; border-radius: 999px; font-size: 12px; font-weight: 700; margin-bottom: 10px; }

        label { display: block; font-size: 13px; font-weight: 600; margin-top: 14px; margin-bottom: 6px; color: #374151; }
        select, input[type="file"] { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 14px; background: #fff; }
        select:disabled { background: #f9fafb; color: #9ca3af; }

        .mode-tabs { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; background: #f3f4f6; padding: 5px; border-radius: 10px; margin-top: 18px; }
        .mode-btn { padding: 10px 12px; border: none; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; background: transparent; color: #4b5563; transition: all 0.15s; }
        .mode-btn.active { background: #fff; color: #4f46e5; box-shadow: 0 2px 6px rgba(0,0,0,0.08); }

        .prompt-row { display: flex; gap: 8px; margin-top: 12px; }
        .btn-copy-prompt { flex: 1; padding: 11px 14px; border: 1px dashed #6366f1; border-radius: 9px; background: #eef2ff; color: #4338ca; font-size: 13.5px; font-weight: 700; cursor: pointer; }
        .btn-copy-prompt:hover { background: #e0e7ff; }
        .btn-small { padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 9px; background: #f9fafb; color: #374151; font-size: 13px; font-weight: 600; cursor: pointer; }

        .prompt-preview { display: none; margin-top: 10px; background: #1e293b; color: #e2e8f0; padding: 12px; border-radius: 8px; font-size: 11.5px; max-height: 210px; overflow-y: auto; white-space: pre-wrap; font-family: ui-monospace, monospace; }

        textarea { width: 100%; min-height: 180px; padding: 12px; border: 1px solid #d1d5db; border-radius: 10px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12.5px; line-height: 1.5; resize: vertical; background: #fcfcfd; }
        textarea:focus { outline: none; border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99,102,241,0.15); }

        .val-box { margin-top: 8px; padding: 9px 12px; border-radius: 8px; font-size: 12.5px; font-weight: 600; display: none; }
        .val-ok { display: block; background: #ecfdf5; border: 1px solid #6ee7b7; color: #065f46; }
        .val-err { display: block; background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }

        .check-row { display: flex; align-items: center; gap: 8px; margin-top: 14px; font-size: 13px; font-weight: 600; color: #374151; }
        .btn-submit { margin-top: 16px; width: 100%; padding: 13px; border: none; border-radius: 10px; background: linear-gradient(135deg, #4f46e5, #6366f1); color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; }
        .btn-submit:disabled { opacity: 0.55; cursor: not-allowed; }

        .status-box { margin-top: 14px; padding: 14px; border-radius: 10px; font-size: 13px; display: none; line-height: 1.5; }
        .status-ok { background: #ecfdf5; border: 1px solid #6ee7b7; color: #065f46; display: block; }
        .status-err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; display: block; }
        .status-load { background: #eff6ff; border: 1px solid #93c5fd; color: #1e40af; display: block; }

        table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 10px; }
        th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e5e7eb; }
        th { font-size: 12px; color: #6b7280; text-transform: uppercase; }
        .badge { display: inline-block; padding: 2px 10px; border-radius: 10px; font-size: 11px; font-weight: 700; }
        .badge-yes { background: #dcfce7; color: #166534; }
        .badge-warn { background: #fef3c7; color: #92400e; }
        .badge-no { background: #f3f4f6; color: #6b7280; }
    </style>
</head>
<body>
    <div class="topbar">
        <h1>🎙️ Veeru AI Voice Tutor — Marathi &amp; English (<?php echo htmlspecialchars($board_name); ?>)</h1>
        <div class="topbar-links">
            <a href="study_pack_importer.php">📦 3-Step Study Pack (JSON)</a>
            <a href="dashboard.php">← Dashboard</a>
        </div>
    </div>

    <div class="wrap">
        <div class="card">
            <span class="info-pill">Sarvam AI Voices: Marathi (Default) • English</span>
            <h2>Add Chapter Voice Lesson</h2>
            <p class="sub">
                Select Class, Subject &amp; Chapter below, then either <strong>Paste JSON Script</strong> (generated for ₹0 via ChatGPT / Gemini Web) or upload a PDF directly.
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

            <div class="mode-tabs">
                <button type="button" id="tabJsonBtn" class="mode-btn active" onclick="switchMode('json')">📋 Paste JSON Script (Free ₹0)</button>
                <button type="button" id="tabPdfBtn" class="mode-btn" onclick="switchMode('pdf')">📄 Upload PDF (Gemini API)</button>
            </div>

            <!-- MODE 1: PASTE JSON SCRIPT (FREE) -->
            <div id="jsonModePanel">
                <label for="jsonLang">4. JSON Language</label>
                <select id="jsonLang">
                    <option value="all">Both Languages (MR + EN JSON)</option>
                    <option value="mr">Marathi Only (MR JSON)</option>
                    <option value="en">English Only (EN JSON)</option>
                </select>

                <div class="prompt-row">
                    <button type="button" class="btn-copy-prompt" onclick="copyTutorPrompt(this)">📋 Copy Prompt for ChatGPT / Gemini Web (₹0)</button>
                    <button type="button" class="btn-small" onclick="togglePromptPreview()">👁️ View</button>
                    <input type="file" id="jsonFileInput" accept=".json,application/json,text/plain" style="display:none;">
                    <button type="button" class="btn-small" onclick="document.getElementById('jsonFileInput').click()">📁 .json</button>
                </div>
                <pre id="tutorPromptPreview" class="prompt-preview"></pre>

                <label for="jsonPayload">5. Paste JSON Script Here</label>
                <textarea id="jsonPayload" placeholder="Paste JSON output from ChatGPT or Gemini Web here..."></textarea>
                <div id="jsonValBox" class="val-box"></div>

                <div class="check-row">
                    <input type="checkbox" id="genAudioJson" checked>
                    <label for="genAudioJson" style="margin:0;">Generate Sarvam AI Voice Audio (Marathi &amp; English)</label>
                </div>

                <button type="button" id="submitJsonBtn" class="btn-submit" onclick="submitJsonTutor()" disabled>🚀 Save Voice Script &amp; Generate Audio</button>
            </div>

            <!-- MODE 2: UPLOAD PDF -->
            <form id="tutorPdfForm" style="display:none;">
                <label for="pdfLang">4. Source PDF Language</label>
                <select id="pdfLang" name="pdf_language">
                    <option value="auto">Auto-Detect (English / Marathi)</option>
                    <option value="en">English PDF</option>
                    <option value="mr">Marathi PDF</option>
                </select>

                <label for="pdfFile">5. Upload Chapter PDF</label>
                <input type="file" id="pdfFile" name="pdf_file" accept="application/pdf,.pdf" required>

                <div class="check-row">
                    <input type="checkbox" id="genAudioPdf" name="generate_audio" value="1" checked>
                    <label for="genAudioPdf" style="margin:0;">Generate Sarvam AI Voice Audio for Marathi &amp; English</label>
                </div>

                <button type="submit" id="submitPdfBtn" class="btn-submit">🚀 Extract PDF &amp; Generate MR + EN Voices</button>
            </form>

            <div id="statusBox" class="status-box"></div>
        </div>

        <div class="card">
            <h2>Chapter Voice Status</h2>
            <p class="sub">Chapters in the selected subject and how many cached voice clips exist for <strong>Marathi (MR)</strong> and <strong>English (EN)</strong>.</p>
            <table>
                <thead>
                    <tr>
                        <th>Chapter</th>
                        <th>MR</th>
                        <th>EN</th>
                    </tr>
                </thead>
                <tbody id="chapterStatusBody">
                    <tr><td colspan="3" style="color:#6b7280;">Select a Class and Subject to view chapters.</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <script>
        const boardName = <?php echo json_encode($board_name); ?>;
        const subjects = <?php echo json_encode($subjects, JSON_UNESCAPED_UNICODE); ?>;
        const chapters = <?php echo json_encode($chapters, JSON_UNESCAPED_UNICODE); ?>;

        const classSel = document.getElementById('classSelect');
        const subjSel = document.getElementById('subjectSelect');
        const chapSel = document.getElementById('chapterSelect');
        const statusBody = document.getElementById('chapterStatusBody');
        const jsonPayload = document.getElementById('jsonPayload');
        const jsonValBox = document.getElementById('jsonValBox');
        const submitJsonBtn = document.getElementById('submitJsonBtn');
        const statusBox = document.getElementById('statusBox');

        let jsonValid = false;

        function switchMode(mode) {
            const isJson = mode === 'json';
            document.getElementById('jsonModePanel').style.display = isJson ? 'block' : 'none';
            document.getElementById('tutorPdfForm').style.display = isJson ? 'none' : 'block';
            document.getElementById('tabJsonBtn').classList.toggle('active', isJson);
            document.getElementById('tabPdfBtn').classList.toggle('active', !isJson);
            statusBox.className = 'status-box';
        }

        classSel.addEventListener('change', () => {
            const cid = classSel.value;
            subjSel.innerHTML = '<option value="">-- Select Subject --</option>';
            chapSel.innerHTML = '<option value="">-- Select Chapter --</option>';
            chapSel.disabled = true;
            statusBody.innerHTML = '<tr><td colspan="3" style="color:#6b7280;">Select a Subject to view chapters.</td></tr>';

            if (!cid) { subjSel.disabled = true; refreshJsonBtn(); return; }
            const filtered = subjects.filter(s => String(s.class_id) === String(cid));
            filtered.forEach(s => {
                const opt = document.createElement('option');
                opt.value = s.subject_id;
                opt.textContent = s.subject_name;
                subjSel.appendChild(opt);
            });
            subjSel.disabled = false;
            refreshJsonBtn();
        });

        subjSel.addEventListener('change', () => {
            const sid = subjSel.value;
            chapSel.innerHTML = '<option value="">-- Select Chapter --</option>';
            if (!sid) { chapSel.disabled = true; refreshJsonBtn(); return; }

            const filtered = chapters.filter(c => String(c.subject_id) === String(sid));
            statusBody.innerHTML = '';

            filtered.forEach(c => {
                const opt = document.createElement('option');
                opt.value = c.chapter_id;
                opt.textContent = c.chapter_name;
                chapSel.appendChild(opt);

                const tr = document.createElement('tr');
                tr.setAttribute('data-chapter-id', c.chapter_id);
                const tdName = document.createElement('td');
                tdName.textContent = c.chapter_name;
                const tdMr = document.createElement('td');
                const tdEn = document.createElement('td');
                tr.append(tdName, tdMr, tdEn);
                statusBody.appendChild(tr);
                renderChapterBadges(c.chapter_id, Number(c.mr_topics) || 0, Number(c.mr_audio) || 0, Number(c.en_topics) || 0, Number(c.en_audio) || 0);
            });
            chapSel.disabled = false;
            refreshJsonBtn();
        });

        chapSel.addEventListener('change', refreshJsonBtn);

        function buildTutorPrompt() {
            const cls = classSel.options[classSel.selectedIndex]?.text || '[Class]';
            const sub = subjSel.options[subjSel.selectedIndex]?.text || '[Subject]';
            const ch = chapSel.options[chapSel.selectedIndex]?.text || '[Chapter]';
            const langMode = document.getElementById('jsonLang').value;

            const langInstruction = langMode === 'all'
                ? 'Generate BOTH Marathi ("mr") AND English ("en") scripts in one JSON object.'
                : (langMode === 'mr'
                    ? 'Generate ONLY the Marathi ("mr") script.'
                    : 'Generate ONLY the English ("en") script.');

            const schemaBlock = langMode === 'all'
                ? `{
  "mr": {
    "full_topics": [
      {
        "topic_index": 1,
        "title": "Topic title in Marathi",
        "key_terms": ["Term 1", "Term 2"],
        "script_text": "Warm conversational Marathi explanation (keeping scientific/English terms in English) with natural pauses , and ...",
        "recall_question": "Quick interactive check question for the student in Marathi"
      }
    ],
    "short_recall": {
      "title": "Quick Revision: ${ch}",
      "key_terms": ["Key 1", "Key 2"],
      "script_text": "60-second full chapter recap in conversational Marathi",
      "recall_question": "Final summary question in Marathi"
    }
  },
  "en": {
    "full_topics": [ ... ],
    "short_recall": { ... }
  }
}`
                : `{
  "full_topics": [
    {
      "topic_index": 1,
      "title": "Topic title",
      "key_terms": ["Term 1", "Term 2"],
      "script_text": "Warm conversational teacher script with natural pauses , and ...",
      "recall_question": "Quick interactive check question for the student"
    }
  ],
  "short_recall": {
    "title": "Quick Revision: ${ch}",
    "key_terms": ["Key 1", "Key 2"],
    "script_text": "60-second full chapter recap",
    "recall_question": "Final summary question"
  }
}`;

            return `You are Veeru, a warm, friendly Indian AI Voice Tutor teaching ${boardName} students.
Class: ${cls} | Subject: ${sub} | Chapter: ${ch}

I have attached the chapter PDF. Read the ENTIRE PDF page-by-page and break it down into clear, engaging spoken teaching topics (5 to 8 topics covering all main points, subpoints, definitions, and static facts).

TASK: ${langInstruction}
Return STRICTLY VALID UTF-8 JSON wrapped inside a single \`\`\`json ... \`\`\` code block (no extra commentary outside it) so I can use the Copy Code button cleanly.

VOICE & LANGUAGE RULES:
1. For Marathi ("mr"): Write in natural, spoken Marathi that sounds warm and human—NOT robotic textbook translation. Keep all important scientific, technical, and English keywords in English (e.g., "Photosynthesis म्हणजेच प्रकाशसंश्लेषण...").
2. Use natural commas (,) and ellipses (...) for breathing pauses so Text-to-Speech sounds like a real teacher.
3. Keep each topic's "script_text" crisp and spoken-friendly (around 90–140 words per topic) with a real-life example where helpful.
4. Escape any internal double quotes (") properly so JSON is 100% valid.

RETURN ONLY THIS JSON SCHEMA:
${schemaBlock}`;
        }

        function copyTutorPrompt(btn) {
            navigator.clipboard.writeText(buildTutorPrompt()).then(() => {
                const orig = btn.innerHTML;
                btn.innerHTML = '✅ Prompt Copied!';
                setTimeout(() => { btn.innerHTML = orig; }, 2000);
            });
        }

        function togglePromptPreview() {
            const el = document.getElementById('tutorPromptPreview');
            if (el.style.display === 'block') {
                el.style.display = 'none';
            } else {
                el.textContent = buildTutorPrompt();
                el.style.display = 'block';
            }
        }

        function cleanJsJson(raw) {
            let t = raw.trim().replace(/^\uFEFF/, '');
            if (/&#x?[\da-f]+;|&(?:quot|nbsp|amp|lt|gt|#39);/i.test(t)) {
                const dec = document.createElement('textarea');
                dec.innerHTML = t;
                t = dec.value.replace(/\u00A0/g, ' ');
            }
            t = t.replace(/\\(\r?\n)/g, '$1');
            t = t.replace(/\\(?!["\\/bfnrtu])/g, '');
            t = t.replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/, '').trim();
            const first = t.indexOf('{');
            const last = t.lastIndexOf('}');
            if (first !== -1 && last !== -1 && last > first) {
                t = t.slice(first, last + 1);
            }
            return t.replace(/,\s*([\]}])/g, '$1');
        }

        function validateTutorJson() {
            const raw = jsonPayload.value.trim();
            if (!raw) {
                jsonValBox.className = 'val-box';
                jsonValid = false;
                refreshJsonBtn();
                return;
            }
            try {
                const parsed = JSON.parse(cleanJsJson(raw));
                const parts = [];
                if (parsed.mr && Array.isArray(parsed.mr.full_topics)) {
                    parts.push(`Marathi: ${parsed.mr.full_topics.length} topics`);
                }
                if (parsed.en && Array.isArray(parsed.en.full_topics)) {
                    parts.push(`English: ${parsed.en.full_topics.length} topics`);
                }
                if (parts.length === 0 && (Array.isArray(parsed.full_topics) || Array.isArray(parsed.topics))) {
                    const cnt = (parsed.full_topics || parsed.topics).length;
                    parts.push(`Single Language: ${cnt} topics`);
                }
                if (parts.length === 0) {
                    throw new Error('Missing "mr"/"en" or "full_topics" in JSON.');
                }
                jsonValBox.className = 'val-box val-ok';
                jsonValBox.textContent = '✅ Valid JSON: ' + parts.join(' | ');
                jsonValid = true;
            } catch (err) {
                jsonValBox.className = 'val-box val-err';
                jsonValBox.textContent = '❌ JSON Error: ' + err.message;
                jsonValid = false;
            }
            refreshJsonBtn();
        }

        jsonPayload.addEventListener('input', validateTutorJson);

        document.getElementById('jsonFileInput').addEventListener('change', (e) => {
            const file = e.target.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = (ev) => { jsonPayload.value = ev.target.result; validateTutorJson(); };
            reader.readAsText(file, 'UTF-8');
        });

        function formatLangBadge(topics, audio) {
            if (audio > 0) {
                return `<span class="badge badge-yes">${audio} audio (${topics} txt)</span>`;
            }
            if (topics > 0) {
                return `<span class="badge badge-warn">${topics} txt (0 audio)</span>`;
            }
            return `<span class="badge badge-no">0</span>`;
        }

        function renderChapterBadges(chapterId, mrTopics, mrAudio, enTopics, enAudio) {
            const row = statusBody.querySelector(`tr[data-chapter-id="${chapterId}"]`);
            if (!row) return;
            const cells = row.querySelectorAll('td');
            if (cells.length >= 3) {
                cells[1].innerHTML = formatLangBadge(mrTopics, mrAudio);
                cells[2].innerHTML = formatLangBadge(enTopics, enAudio);
            }
            const chObj = chapters.find(ch => String(ch.chapter_id) === String(chapterId));
            if (chObj) {
                chObj.mr_topics = mrTopics;
                chObj.mr_audio = mrAudio;
                chObj.en_topics = enTopics;
                chObj.en_audio = enAudio;
            }
        }

        function refreshJsonBtn() {
            submitJsonBtn.disabled = !(chapSel.value && jsonValid);
        }

        async function submitJsonTutor() {
            if (!chapSel.value || !jsonValid) return;
            submitJsonBtn.disabled = true;
            statusBox.className = 'status-box status-load';
            statusBox.innerHTML = '⏳ Saving Marathi &amp; English scripts and generating Sarvam AI voices... Please wait.';

            const fd = new FormData();
            fd.append('chapter_id', chapSel.value);
            fd.append('language', document.getElementById('jsonLang').value);
            fd.append('json_payload', jsonPayload.value);
            fd.append('generate_audio', document.getElementById('genAudioJson').checked ? '1' : '0');

            try {
                const res = await fetch('../api/admin_import_tutor_json.php', {
                    method: 'POST',
                    body: fd
                });
                const data = await res.json();
                if (data.status === 'success') {
                    const s = data.summary || {};
                    const mrT = s.mr?.topics_saved || 0, mrA = s.mr?.audio_generated || 0;
                    const enT = s.en?.topics_saved || 0, enA = s.en?.audio_generated || 0;
                    const chObj = chapters.find(ch => String(ch.chapter_id) === String(chapSel.value)) || {};
                    renderChapterBadges(
                        chapSel.value,
                        s.mr ? mrT : (Number(chObj.mr_topics) || 0),
                        s.mr ? mrA : (Number(chObj.mr_audio) || 0),
                        s.en ? enT : (Number(chObj.en_topics) || 0),
                        s.en ? enA : (Number(chObj.en_audio) || 0)
                    );
                    const audioMissingWarn = (document.getElementById('genAudioJson').checked && (mrT + enT > 0) && (mrA + enA === 0))
                        ? `<br><span style="color:#b45309; font-weight:700;">⚠️ Scripts saved, but 0 audio files were generated. Please check SARVAM_API_KEY / GEMINI_API_KEY on the server.</span>`
                        : '';
                    statusBox.className = 'status-box status-ok';
                    statusBox.innerHTML = `
                        <strong>✅ ${data.message}</strong><br><br>
                        ${s.mr ? `• <strong>Marathi (MR):</strong> ${mrT} topics, ${mrA} audio files<br>` : ''}
                        ${s.en ? `• <strong>English (EN):</strong> ${enT} topics, ${enA} audio files<br>` : ''}
                        ${audioMissingWarn}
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
        }

        // PDF Upload handler
        const pdfForm = document.getElementById('tutorPdfForm');
        const submitPdfBtn = document.getElementById('submitPdfBtn');

        pdfForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!chapSel.value) {
                statusBox.className = 'status-box status-err';
                statusBox.textContent = '❌ Please select Class, Subject, and Chapter first.';
                return;
            }
            submitPdfBtn.disabled = true;
            statusBox.className = 'status-box status-load';
            statusBox.innerHTML = '⏳ Reading PDF and generating Marathi &amp; English scripts + voices... This may take 30–90 seconds.';

            const fd = new FormData(pdfForm);
            fd.set('chapter_id', chapSel.value);
            if (!document.getElementById('genAudioPdf').checked) {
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
                    const mrT = s.mr?.topics_saved || 0, mrA = s.mr?.audio_generated || 0;
                    const enT = s.en?.topics_saved || 0, enA = s.en?.audio_generated || 0;
                    renderChapterBadges(chapSel.value, mrT, mrA, enT, enA);
                    statusBox.className = 'status-box status-ok';
                    statusBox.innerHTML = `
                        <strong>✅ ${data.message}</strong><br><br>
                        • <strong>Marathi (MR):</strong> ${mrT} topics, ${mrA} audio files<br>
                        • <strong>English (EN):</strong> ${enT} topics, ${enA} audio files
                    `;
                } else {
                    throw new Error(data.message || 'Unknown error');
                }
            } catch (err) {
                statusBox.className = 'status-box status-err';
                statusBox.textContent = '❌ Error: ' + err.message;
            } finally {
                submitPdfBtn.disabled = false;
            }
        });
    </script>
</body>
</html>
