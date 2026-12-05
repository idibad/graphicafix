<?php
include 'dashboard_header.php';

if (!in_array($role, ['teacher', 'super_admin', 'admin'], true)) {
    header("Location: index.php?error=unauthorized");
    exit;
}

$user_id = intval($_SESSION['user_id'] ?? 0);

// Fetch assigned courses
$t_courses = $conn->query("SELECT id, title FROM courses WHERE teacher_id = $user_id");

// Handle upload (CSRF + strict media whitelist)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_lecture'])) {
    gfx_require_csrf(false, 'teacher_lectures.php');
    $course_id = intval($_POST['course_id'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    
    if (!$title || !$course_id || empty($_FILES['lecture_file']['name'])) {
        $error = 'Course, Title and Video File are required.';
    } else {
        $upload_rel = 'uploads/lectures/' . date('Y_m');
        $up = gfx_handle_safe_upload(
            $_FILES['lecture_file'],
            ['mp4', 'webm', 'mov', 'mkv', 'm4v', 'mp3', 'pdf'],
            250 * 1024 * 1024,
            __DIR__ . '/' . $upload_rel,
            'lec_' . $user_id
        );
        if (!$up['ok']) {
            $error = $up['error'];
        } else {
            $file_path = $upload_rel . '/' . $up['filename'];
            $stmt = $conn->prepare("INSERT INTO recorded_lectures (course_id, teacher_id, title, description, file_path) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("iisss", $course_id, $user_id, $title, $desc, $file_path);
            $stmt->execute();
            $stmt->close();
            header("Location: teacher_lectures.php?uploaded=1"); exit;
        }
    }
}

// Stats
$total_lectures = $conn->query("SELECT COUNT(*) as c FROM recorded_lectures WHERE teacher_id = $user_id")->fetch_assoc()['c'] ?? 0;
$pending_lectures = $conn->query("SELECT COUNT(*) as c FROM recorded_lectures WHERE teacher_id = $user_id AND status = 'pending'")->fetch_assoc()['c'] ?? 0;
$approved_lectures = $conn->query("SELECT COUNT(*) as c FROM recorded_lectures WHERE teacher_id = $user_id AND status = 'approved'")->fetch_assoc()['c'] ?? 0;
$rejected_lectures = $conn->query("SELECT COUNT(*) as c FROM recorded_lectures WHERE teacher_id = $user_id AND status = 'rejected'")->fetch_assoc()['c'] ?? 0;

// Lectures
$lectures = $conn->query("SELECT l.*, c.title as course_title FROM recorded_lectures l JOIN courses c ON l.course_id = c.id WHERE l.teacher_id = $user_id ORDER BY l.created_at DESC");
?>
<div class="height-100">
    <div class="main-header" style="margin-bottom:20px;">
        <h3><i class="fas fa-video"></i> Recorded Lectures</h3>
        <p style="color:#666; font-size:14px;">Upload lecture videos for admin review and student access.</p>
    </div>

    <?php if(isset($_GET['uploaded'])): ?>
        <div style="background:#10b981; color:#fff; padding:12px 20px; border-radius:8px; margin-bottom:20px; font-weight:600;"><i class="fas fa-check-circle"></i> Lecture video uploaded successfully!</div>
    <?php endif; ?>
    <?php if(isset($error)): ?>
        <div style="background:#fee2e2; color:#ef4444; padding:12px 20px; border-radius:8px; margin-bottom:20px; font-weight:600;"><i class="fas fa-exclamation-circle"></i> <?= $error ?></div>
    <?php endif; ?>

    <div class="stats-row" style="margin-bottom:24px;">
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-video"></i></div>
            <div class="stat-number"><?= $total_lectures ?></div>
            <div class="stat-label">Total Uploaded</div>
        </div>
        <div class="stat-card orange">
            <div class="stat-icon"><i class="fas fa-clock"></i></div>
            <div class="stat-number"><?= $pending_lectures ?></div>
            <div class="stat-label">Pending Review</div>
        </div>
        <div class="stat-card green">
            <div class="stat-icon"><i class="fas fa-check-circle"></i></div>
            <div class="stat-number"><?= $approved_lectures ?></div>
            <div class="stat-label">Approved</div>
        </div>
        <div class="stat-card red">
            <div class="stat-icon"><i class="fas fa-times-circle"></i></div>
            <div class="stat-number"><?= $rejected_lectures ?></div>
            <div class="stat-label">Rejected</div>
        </div>
    </div>

    <div class="grid-2-col">
        <!-- Upload Form -->
        <div class="d-card">
            <h3 class="d-card-title"><i class="fas fa-cloud-upload-alt" style="color:var(--primary);"></i> Upload New Lecture</h3>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="upload_lecture" value="1">
                
                <div class="form-group" style="margin-bottom:15px;">
                    <label>Select Course <span class="required">*</span></label>
                    <select name="course_id" required>
                        <option value="">-- Choose Course --</option>
                        <?php if($t_courses): $t_courses->data_seek(0); while($c = $t_courses->fetch_assoc()): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['title']) ?></option>
                        <?php endwhile; endif; ?>
                    </select>
                </div>
                
                <div class="form-group" style="margin-bottom:15px;">
                    <label>Lecture Title <span class="required">*</span></label>
                    <input type="text" name="title" required placeholder="e.g. Graphic Design Intro - Part 1">
                </div>
                
                <div class="form-group" style="margin-bottom:15px;">
                    <label>Description (Optional)</label>
                    <textarea name="description" rows="3" placeholder="Brief details about what is covered..."></textarea>
                </div>
                
                <div class="form-group" style="margin-bottom:20px;">
                    <label>Select Video File (MP4, WebM, etc) <span class="required">*</span></label>
                    <input type="file" name="lecture_file" accept="video/*" required>
                    <small style="color:#888; margin-top:5px; display:block;">Note: Ensure your server allows large file uploads.</small>
                </div>
                
                <button type="submit" class="btn btn-primary-custom" style="width:100%;"><i class="fas fa-upload"></i> Upload to Admin</button>
            </form>
        </div>

        <!-- Lecture List -->
        <div class="d-card" style="height:fit-content;">
            <h3 class="d-card-title"><i class="fas fa-history" style="color:#f59e0b;"></i> Upload History</h3>
            
            <?php if($lectures && $lectures->num_rows > 0): ?>
                <div style="display:flex; flex-direction:column; gap:12px;">
                <?php while($d = $lectures->fetch_assoc()): 
                    $badge_class = $d['status'] === 'approved' ? 'bg-[#d1fae5] text-[#059669]' : ($d['status'] === 'rejected' ? 'bg-[#fee2e2] text-[#dc2626]' : 'bg-[#fef3c7] text-[#d97706]');
                    $badge_color = $d['status'] === 'approved' ? '#059669' : ($d['status'] === 'rejected' ? '#dc2626' : '#d97706');
                    $badge_bg = $d['status'] === 'approved' ? '#d1fae5' : ($d['status'] === 'rejected' ? '#fee2e2' : '#fef3c7');
                ?>
                    <div style="border:1px solid #eaeaea; border-radius:10px; padding:15px; position:relative;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:8px;">
                            <div>
                                <h4 style="margin:0 0 4px; font-size:14px; font-weight:700; color:#333;"><?= htmlspecialchars($d['title']) ?></h4>
                                <div style="font-size:11px; color:#888;"><i class="fas fa-book"></i> <?= htmlspecialchars($d['course_title']) ?> &nbsp;&bull;&nbsp; <i class="fas fa-calendar"></i> <?= date('M d, Y', strtotime($d['created_at'])) ?></div>
                            </div>
                            <span style="background:<?= $badge_bg ?>; color:<?= $badge_color ?>; padding:4px 10px; border-radius:20px; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:0.5px;">
                                <?= $d['status'] ?>
                            </span>
                        </div>
                        
                        <?php if($d['status'] === 'pending'): ?>
                            <button onclick="deleteLecture(<?= $d['id'] ?>)" class="btn btn-secondary-custom" style="padding:4px 10px; font-size:11px; color:#dc2626; border-color:#fee2e2; margin-top:5px;"><i class="fas fa-trash"></i> Delete</button>
                        <?php endif; ?>

                        <?php if(!empty($d['admin_notes'])): ?>
                            <div style="margin-top:12px; padding:10px; background:#f9fafb; border-radius:6px; border-left:3px solid <?= $badge_color ?>; font-size:13px;">
                                <strong style="display:block; margin-bottom:4px; font-size:11px; color:#666; text-transform:uppercase;">Admin Notes:</strong>
                                <?= htmlspecialchars($d['admin_notes']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div style="text-align:center; padding:40px 20px; color:#888;">
                    <i class="fas fa-video" style="font-size:40px; margin-bottom:15px; color:#ddd;"></i>
                    <p>No lecture videos uploaded yet.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function deleteLecture(id) {
    if(confirm('Are you sure you want to delete this pending lecture?')) {
        let fd = new FormData();
        fd.append('action', 'delete');
        fd.append('id', id);
        
        fetch('lecture_action.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if(data.success) location.reload();
            else alert(data.message || 'Error deleting lecture');
        })
        .catch(err => alert('Network error'));
    }
}
</script>

<?php include('dashboard_footer.php'); ?>
