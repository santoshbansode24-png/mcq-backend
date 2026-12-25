<?php
/**
 * Shared Clean Admin Navigation Bar
 * Keeps Scholarship tabs strictly on Scholarship board, and puts Veeru AI Voice Tutor
 * at the front of all content tabs (MCQs, Flashcards, Revision, Videos, Notes).
 */
$current_page = basename($_SERVER['PHP_SELF']);
$nav_board = $_SESSION['admin_selected_board'] ?? 'CBSE';
?>
<nav class="nav">
    <ul>
        <?php if ($nav_board === 'Scholarship'): ?>
            <li><a href="dashboard.php" class="<?php echo $current_page === 'dashboard.php' ? 'active' : ''; ?>"><i class="fa-solid fa-house"></i> Dashboard</a></li>
            <li><a href="scholarship_exams.php" class="<?php echo $current_page === 'scholarship_exams.php' ? 'active' : ''; ?>" style="color:#d63031; font-weight:700;"><i class="fa-solid fa-trophy"></i> Live Exams</a></li>
            <li><a href="scholarship_hub.php" class="<?php echo $current_page === 'scholarship_hub.php' ? 'active' : ''; ?>" style="color:#8E2DE2; font-weight:700;"><i class="fa-solid fa-wand-magic-sparkles"></i> Scholarship AI</a></li>
            <li><a href="subjects.php" class="<?php echo $current_page === 'subjects.php' ? 'active' : ''; ?>"><i class="fa-solid fa-book"></i> Subjects</a></li>
            <li><a href="chapters.php" class="<?php echo $current_page === 'chapters.php' ? 'active' : ''; ?>"><i class="fa-solid fa-file-lines"></i> Chapters</a></li>
            <li><a href="mcqs.php" class="<?php echo $current_page === 'mcqs.php' ? 'active' : ''; ?>"><i class="fa-solid fa-list-check"></i> MCQs</a></li>
            <li><a href="users.php" class="<?php echo $current_page === 'users.php' ? 'active' : ''; ?>"><i class="fa-solid fa-users"></i> Students</a></li>
        <?php else: ?>
            <li><a href="dashboard.php" class="<?php echo $current_page === 'dashboard.php' ? 'active' : ''; ?>"><i class="fa-solid fa-house"></i> Dashboard</a></li>
            <li><a href="veeru_tutor.php" class="<?php echo $current_page === 'veeru_tutor.php' ? 'active' : ''; ?>" style="color:#4f46e5; font-weight:700;"><i class="fa-solid fa-microphone"></i> Veeru AI Voice Tutor</a></li>
            <li><a href="study_pack_importer.php" class="<?php echo $current_page === 'study_pack_importer.php' ? 'active' : ''; ?>" style="color:#059669; font-weight:700;"><i class="fa-solid fa-box-open"></i> 3-Step Study Pack</a></li>
            <li><a href="mcqs.php" class="<?php echo $current_page === 'mcqs.php' ? 'active' : ''; ?>"><i class="fa-solid fa-list-check"></i> MCQs</a></li>
            <li><a href="flashcards.php" class="<?php echo $current_page === 'flashcards.php' ? 'active' : ''; ?>"><i class="fa-solid fa-bolt"></i> Flashcards</a></li>
            <li><a href="quick_revision.php" class="<?php echo $current_page === 'quick_revision.php' ? 'active' : ''; ?>"><i class="fa-solid fa-clock-rotate-left"></i> Revision</a></li>
            <li><a href="videos.php" class="<?php echo $current_page === 'videos.php' ? 'active' : ''; ?>"><i class="fa-solid fa-video"></i> Videos</a></li>
            <li><a href="notes.php" class="<?php echo $current_page === 'notes.php' ? 'active' : ''; ?>"><i class="fa-solid fa-note-sticky"></i> Notes</a></li>

            <li class="nav-dropdown">
                <a href="chapters.php" class="<?php echo in_array($current_page, ['classes.php', 'subjects.php', 'chapters.php']) ? 'active' : ''; ?>">
                    <i class="fa-solid fa-layer-group"></i> Setup <i class="fa-solid fa-chevron-down" style="font-size:10px;"></i>
                </a>
                <div class="nav-dropdown-menu">
                    <a href="classes.php"><i class="fa-solid fa-layer-group"></i> Classes</a>
                    <a href="subjects.php"><i class="fa-solid fa-book"></i> Subjects</a>
                    <a href="chapters.php"><i class="fa-solid fa-file-lines"></i> Chapters</a>
                </div>
            </li>

            <li class="nav-dropdown">
                <a href="users.php" class="<?php echo in_array($current_page, ['users.php', 'teachers.php', 'data_verification.php', 'content_manager.php', 'audit_center.php', 'ai_settings.php']) ? 'active' : ''; ?>">
                    <i class="fa-solid fa-gear"></i> Manage <i class="fa-solid fa-chevron-down" style="font-size:10px;"></i>
                </a>
                <div class="nav-dropdown-menu">
                    <a href="users.php"><i class="fa-solid fa-users"></i> Students / Users</a>
                    <a href="teachers.php"><i class="fa-solid fa-chalkboard-user"></i> Teachers</a>
                    <a href="data_verification.php"><i class="fa-solid fa-shield-halved"></i> Verify Data</a>
                    <a href="content_manager.php"><i class="fa-solid fa-database"></i> Content Manager</a>
                    <a href="audit_center.php"><i class="fa-solid fa-clipboard-check"></i> Audit Center</a>
                    <a href="ai_settings.php"><i class="fa-solid fa-robot"></i> AI Settings</a>
                    <a href="../api/ai_billing_audit.php" target="_blank"><i class="fa-solid fa-receipt"></i> AI Billing</a>
                </div>
            </li>
        <?php endif; ?>
    </ul>
</nav>
