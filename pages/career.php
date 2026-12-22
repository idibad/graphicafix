<?php
require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/hiring_helper.php';

$page_title = "Careers at Graphicafix | Join Our Team";
$meta_description = "Explore career opportunities at Graphicafix. Join our creative and technology team and contribute to branding, software, web development, and digital projects.";
$meta_keywords = "Digital agency careers, tech jobs, software developer jobs, UI UX designer jobs, graphic design vacancies, join Graphicafix";
$canonical_url = "https://graphicafix.com/career";

include __DIR__ . '/../templates/header.php';

// ── Handle application submission ─────────────────────────────────────────────
$career_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_application'])) {
    $name       = trim(htmlspecialchars($_POST['name']       ?? ''));
    $email      = trim(htmlspecialchars($_POST['email']      ?? ''));
    $phone      = trim(htmlspecialchars($_POST['phone']      ?? ''));
    $position   = trim(htmlspecialchars($_POST['position']   ?? ''));
    $skills     = trim(htmlspecialchars($_POST['skills']     ?? ''));
    $portfolio  = trim(htmlspecialchars($_POST['portfolio']  ?? ''));
    $experience = trim(htmlspecialchars($_POST['experience'] ?? ''));
    $bio        = trim(htmlspecialchars($_POST['bio']        ?? ''));

    // Anti-Spam Security Shield Verification
    $spam_check = gfx_verify_form_submission($conn, 'career', [
        'name'      => $name,
        'email'     => $email,
        'phone'     => $phone,
        'position'  => $position,
        'skills'    => $skills,
        'portfolio' => $portfolio,
        'bio'       => $bio
    ], [
        'require_csrf'   => true,
        'require_time'   => true,
        'max_attempts'   => 5,
        'window_seconds' => 600
    ]);

    if (!$spam_check['success']) {
        if ($spam_check['is_bot']) {
            $submitted = true; // Fake success for bots
        } else {
            $submitted = false;
            $career_error = $spam_check['error'];
        }
    } else {
        // CV upload (store consistently in root /uploads/cvs/)
        $cvPath = null;
        if (!empty($_FILES['cv']['name']) && $_FILES['cv']['error'] === UPLOAD_ERR_OK) {
            $relDir = 'uploads/cvs/';
            $absDir = __DIR__ . '/../uploads/cvs/';
            if (!is_dir($absDir)) @mkdir($absDir, 0755, true);
            $ext     = strtolower(pathinfo($_FILES['cv']['name'], PATHINFO_EXTENSION));
            $allowed = ['pdf','doc','docx'];
            if (in_array($ext, $allowed, true) && $_FILES['cv']['size'] <= 5 * 1024 * 1024) {
                $newName = uniqid('cv_', true) . '.' . $ext;
                if (move_uploaded_file($_FILES['cv']['tmp_name'], $absDir . $newName)) {
                    $cvPath = $relDir . $newName;
                }
            }
        }

        ensure_hiring_schema($conn);
        $stmt = $conn->prepare("INSERT INTO career_applications (name, email, phone, position, skills, portfolio, experience, cv, bio, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'new')");
        $stmt->bind_param("sssssssss", $name, $email, $phone, $position, $skills, $portfolio, $experience, $cvPath, $bio);
        $submitted = $stmt->execute();
        $newAppId  = $submitted ? (int)$stmt->insert_id : 0;
        $stmt->close();

        if ($submitted && $newAppId > 0) {
            try {
                gfx_hiring_log_activity(
                    $conn,
                    $newAppId,
                    'application_submitted',
                    "Application submitted for {$position}",
                    $cvPath ? 'CV attached' : 'No CV attached'
                );
                // Strictly notify ONLY users with HR roles (hrm / hr) via email, in-app & push
                notifyHrNewApplication($conn, $newAppId);
                // Send polite receipt confirmation to the applicant
                notifyApplicantReceived($conn, $newAppId);
            } catch (Throwable $e) {
                // Never break public submission if SMTP is temporarily unavailable
            }
        }
    }
}

// ── Fetch open positions ──────────────────────────────────────────────────────
$keyword = trim($_GET['keyword'] ?? '');
$positions = false;
$total_open = 0;
if (isset($conn) && $conn instanceof mysqli) {
    if ($keyword) {
        $like = "%$keyword%";
        $stmt = @$conn->prepare("SELECT * FROM career_positions WHERE status='open' AND (position LIKE ? OR department LIKE ? OR location LIKE ?) ORDER BY created_at DESC");
        if ($stmt) {
            $stmt->bind_param("sss", $like, $like, $like);
            $stmt->execute();
            $positions = $stmt->get_result();
        }
    } else {
        $positions = @$conn->query("SELECT * FROM career_positions WHERE status='open' ORDER BY created_at DESC");
    }

    $total_open_query = @$conn->query("SELECT COUNT(*) AS c FROM career_positions WHERE status='open'");
    $total_open = $total_open_query ? ($total_open_query->fetch_assoc()['c'] ?? 0) : 0;
}
?>

<style>
    /* ── Career Page Extensions (Universal Design System) ── */
    .search-wrapper {
        background: var(--gfx-surface); padding: 6px 6px 6px 14px; border-radius: 999px;
        box-shadow: var(--gfx-shadow-xs); display: flex; gap: 8px;
        max-width: 460px; width: 100%; border: 1.5px solid var(--gfx-border-subtle);
    }
    .search-wrapper input {
        border: none; background: transparent; padding: 8px 12px;
        width: 100%; outline: none; font-family: inherit; font-size: 0.92rem; color: var(--gfx-ink);
    }
    .search-wrapper button {
        background: var(--gfx-primary); color: #fff; border: none; padding: 10px 24px;
        border-radius: 999px; font-weight: 600; font-size: 0.86rem; cursor: pointer; transition: all 0.2s;
    }
    .search-wrapper button:hover { background: var(--gfx-primary-hover); }

    .job-card {
        background: var(--gfx-surface); border: 1px solid var(--gfx-border-subtle); border-radius: var(--gfx-radius-lg);
        padding: 24px 28px; margin-bottom: 16px; display: flex;
        justify-content: space-between; align-items: center; gap: 18px;
        transition: transform 0.25s var(--gfx-ease), border-color 0.25s ease, box-shadow 0.25s ease;
        box-shadow: var(--gfx-shadow-xs);
    }
    .job-card:hover { border-color: var(--gfx-primary); transform: translateY(-3px); box-shadow: var(--gfx-shadow-md); }
    .job-title-group h3 { font-size: 1.2rem; font-weight: 700; color: var(--gfx-primary); margin: 0 0 8px 0; }
    .job-meta { display: flex; gap: 14px; flex-wrap: wrap; align-items: center; }
    .job-meta span { font-size: 0.84rem; color: var(--gfx-muted); display: inline-flex; align-items: center; gap: 6px; }
    
    .job-badge { padding: 4px 12px; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
    .badge-full-time { background: #dcfce7; color: #16a34a; }
    .badge-part-time { background: #fef9c3; color: #a16207; }
    .badge-internship { background: #f3e8ff; color: #7e22ce; }
    .badge-remote { background: #e0f2fe; color: #0284c7; }
    .badge-freelance { background: #ffedd5; color: #c2410c; }
    .badge-default { background: #f3f4f6; color: #4b5563; }

    .job-actions { display: flex; gap: 10px; align-items: center; flex-shrink: 0; }

    .wcu-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 24px; margin-top: 40px; }
    .wcu-card-career { text-align: center; }
    .wcu-card-career h3 { font-size: 1.15rem; font-weight: 700; color: var(--gfx-primary); margin: 16px 0 10px; }
    .wcu-card-career p { font-size: 0.88rem; color: var(--gfx-muted); line-height: 1.65; margin: 0; }

    /* Modal Styling (Optimized Translucent Backdrop) */
    .job-modal-overlay {
        display: none; position: fixed !important; inset: 0 !important;
        background: var(--gfx-glass-backdrop, rgba(2, 34, 33, 0.52)) !important;
        backdrop-filter: var(--gfx-blur-sm, blur(6px)); -webkit-backdrop-filter: var(--gfx-blur-sm, blur(6px));
        z-index: 10500 !important; align-items: stretch !important; justify-content: flex-end !important; padding: 0 !important;
        overflow: hidden !important;
    }
    .job-modal-content {
        background: #fff !important; border-radius: 0 !important; width: 100% !important; max-width: 650px !important;
        height: 100vh !important; min-height: 100vh !important; max-height: 100vh !important; margin: 0 0 0 auto !important;
        overflow: hidden !important; display: flex !important; flex-direction: column !important;
        box-shadow: -12px 0 45px rgba(2, 46, 44, 0.25) !important; animation: slideInRightJob 0.35s var(--gfx-ease) forwards !important;
    }
    @keyframes slideInRightJob { from { transform: translateX(100%); } to { transform: translateX(0); } }
    .job-modal-header {
        background: linear-gradient(135deg, var(--gfx-primary), var(--gfx-primary-dark));
        padding: 24px 28px !important; position: relative; color: #fff; flex-shrink: 0 !important;
    }
    .job-modal-close {
        position: absolute; top: 20px; right: 20px; background: rgba(255,255,255,0.12);
        border: 1px solid rgba(255,255,255,0.2); width: 36px; height: 36px; border-radius: 50%; color: #fff;
        font-size: 1.2rem; cursor: pointer; transition: background-color 0.2s;
    }
    .job-modal-close:hover { background: rgba(255,255,255,0.24); }
    .job-modal-body { padding: 28px !important; overflow-y: auto !important; flex: 1 1 auto !important; min-height: 0 !important; font-size: 0.94rem; color: var(--gfx-ink-secondary); line-height: 1.72; }
    .job-modal-footer {
        padding: 18px 28px !important; border-top: 1px solid var(--gfx-border-subtle); background: var(--gfx-surface-alt);
        display: flex; gap: 12px; justify-content: flex-end; flex-shrink: 0 !important;
    }

    @media (max-width: 768px) {
        .job-modal-content { width: 100vw !important; max-width: 100vw !important; }
        .job-card { flex-direction: column; align-items: flex-start; padding: 20px; }
        .job-actions { width: 100%; }
        .job-actions .gfx-btn { flex: 1; }
    }
</style>

<section class="gfx-page-hero gfx-page-hero--centered">
    <div class="container gfx-page-hero__inner">
        <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Careers at Graphicafix</div>
        <h1 class="gfx-page-hero__title">Join Our <span>Creative &amp; Tech Team</span></h1>
        <p class="gfx-page-hero__sub">We're looking for passionate designers, engineers, and strategists to grow with us. Explore our open positions and find where you belong.</p>
    </div>
</section>

<section class="gfx-section" data-aos="fade-up">
    <div class="container">
        
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-5">
            <div>
                <h2 class="gfx-section-title mb-1" style="font-size: 1.9rem;">Open <span class="gfx-highlight">Positions</span></h2>
                <span style="font-size:.9rem;color:var(--gfx-muted);"><?php echo $total_open; ?> position<?php echo $total_open != 1 ? 's' : ''; ?> available</span>
            </div>
            <form method="GET" action="" class="search-wrapper">
                <input type="text" name="keyword" placeholder="Search roles, departments..." value="<?php echo htmlspecialchars($keyword); ?>">
                <button type="submit">Search</button>
            </form>
        </div>

        <?php if ($positions && $positions->num_rows > 0): ?>
            <div class="job-list-container">
                <?php while ($row = $positions->fetch_assoc()): 
                    $typeClass = 'badge-default';
                    $jobTypeRaw = strtolower($row['job_type'] ?? '');
                    if (str_contains($jobTypeRaw, 'full')) $typeClass = 'badge-full-time';
                    elseif (str_contains($jobTypeRaw, 'part')) $typeClass = 'badge-part-time';
                    elseif (str_contains($jobTypeRaw, 'intern')) $typeClass = 'badge-internship';
                    elseif (str_contains($jobTypeRaw, 'remote')) $typeClass = 'badge-remote';
                    elseif (str_contains($jobTypeRaw, 'freelance')) $typeClass = 'badge-freelance';
                ?>
                <div class="job-card">
                    <div class="job-info">
                        <div class="job-title-group">
                            <h3><?php echo htmlspecialchars($row['position']); ?></h3>
                        </div>
                        <div class="job-meta">
                            <?php if (!empty($row['department'])): ?>
                                <span><i class="fas fa-briefcase"></i> <?php echo htmlspecialchars($row['department']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($row['location'])): ?>
                                <span><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($row['location']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($row['salary_range'])): ?>
                                <span style="color: #16a34a; font-weight: 600;"><i class="fas fa-money-bill-wave"></i> <?php echo htmlspecialchars($row['salary_range']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($row['job_type'])): ?>
                                <span class="job-badge <?php echo $typeClass; ?>"><?php echo htmlspecialchars($row['job_type']); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="job-actions">
                        <button type="button" class="gfx-btn gfx-btn--outline gfx-btn--sm" onclick="openPositionModal(<?php echo $row['id']; ?>)">View Details</button>
                        <a href="#apply-form" class="gfx-btn gfx-btn--primary gfx-btn--sm" onclick="document.querySelector('[name=position]').value='<?php echo addslashes($row['position']); ?>'">Apply Now</a>
                    </div>
                </div>
                <?php endwhile; ?>
            </div>
        <?php else: ?>
            <div class="gfx-card text-center py-5" style="border-style: dashed;">
                <div class="gfx-icon-box gfx-icon-box--lg mb-3"><i class="fas fa-inbox"></i></div>
                <div style="font-size:1.2rem;font-weight:700;color:var(--gfx-primary);margin-bottom:8px;">
                    <?php echo $keyword ? "No positions matching \"".htmlspecialchars($keyword)."\"" : "No open positions right now"; ?>
                </div>
                <p class="gfx-section-sub mb-3">Check back soon or submit a general application below.</p>
                <a class="gfx-btn gfx-btn--primary" href="#apply-form"><span>Submit General Application</span> <i class="fas fa-arrow-right"></i></a>
            </div>
        <?php endif; ?>

    </div>
</section>

<section class="gfx-section gfx-section--alt">
    <div class="container">
        <div class="gfx-section-head gfx-section-head--center">
            <div class="gfx-eyebrow"><span class="gfx-eyebrow__dot"></span> Benefits</div>
            <h2 class="gfx-section-title">Why Work <span class="gfx-highlight">With Us</span></h2>
        </div>
        <div class="wcu-grid">
            <div class="gfx-card gfx-card--interactive wcu-card-career" data-aos="fade-up">
                <div class="gfx-icon-box gfx-icon-box--lg"><i class="fas fa-lightbulb"></i></div>
                <h3>Creative Freedom</h3>
                <p>We encourage ideas, experimentation, and original thinking. Your creativity is valued and trusted.</p>
            </div>
            <div class="gfx-card gfx-card--interactive wcu-card-career" data-aos="fade-up" data-aos-delay="100">
                <div class="gfx-icon-box gfx-icon-box--lg"><i class="fas fa-rocket"></i></div>
                <h3>Growth Opportunities</h3>
                <p>Learn, evolve, and build your career with real projects that push your skills forward.</p>
            </div>
            <div class="gfx-card gfx-card--interactive wcu-card-career" data-aos="fade-up" data-aos-delay="200">
                <div class="gfx-icon-box gfx-icon-box--lg"><i class="fas fa-users"></i></div>
                <h3>Supportive Team</h3>
                <p>Work alongside designers, developers, and strategists who respect collaboration and teamwork.</p>
            </div>
            <div class="gfx-card gfx-card--interactive wcu-card-career" data-aos="fade-up" data-aos-delay="300">
                <div class="gfx-icon-box gfx-icon-box--lg"><i class="fas fa-briefcase"></i></div>
                <h3>Meaningful Work</h3>
                <p>Contribute to real brands and businesses, and see the impact of your work in the real world.</p>
            </div>
        </div>
    </div>
</section>

<section class="gfx-section" id="apply-form">
    <div class="container">
        <div class="gfx-form-card mx-auto" style="max-width: 900px;" data-aos="zoom-in">

            <?php if (!empty($submitted)): ?>
            <div style="text-align:center;padding:40px 0;">
                <div style="font-size:3rem;margin-bottom:16px;">🎉</div>
                <h3 style="color:var(--primary);font-weight:800;font-size:1.8rem;margin-bottom:12px;">Application Submitted!</h3>
                <p style="color:var(--text-gray);font-size:1rem;">Thank you for applying. We have received your details and our team will review your application shortly.</p>
                <a href="/career" class="gfx-btn gfx-btn--primary mt-3">Back to Careers</a>
            </div>
            <?php else: ?>

            <div class="text-center mb-5">
                <h2 style="font-size:2rem;font-weight:800;color:var(--primary);">Submit Your Application</h2>
                <p style="color:var(--text-gray);">Fill in your details below and attach your CV to apply.</p>
            </div>

            <?php if (!empty($career_error)): ?>
            <div style="background:#fee2e2;border:1px solid #f87171;color:#b91c1c;padding:14px 20px;border-radius:12px;margin-bottom:24px;display:flex;align-items:center;gap:10px;">
                <i class="fas fa-exclamation-circle"></i>
                <span><?= htmlspecialchars($career_error) ?></span>
            </div>
            <?php endif; ?>

            <form method="POST" action="" enctype="multipart/form-data">
                <input type="hidden" name="submit_application" value="1">
                <?= gfx_render_anti_spam_fields('career'); ?>
                <div class="row g-4">

                    <div class="col-md-6">
                        <label class="form-label">Full Name <span style="color:#ef4444;">*</span></label>
                        <input type="text" name="name" class="form-control" required placeholder="Name">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Email Address <span style="color:#ef4444;">*</span></label>
                        <input type="email" name="email" class="form-control" required placeholder="mail@example.com">
                    </div>
                    
                    <div class="col-md-6">
                        <label class="form-label">Phone Number <span style="color:#ef4444;">*</span></label>
                        <input type="text" name="phone" class="form-control" required placeholder="+92 234 567 890">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Position Applying For <span style="color:#ef4444;">*</span></label>
                        <select name="position" class="form-select" required>
                            <option value="" disabled selected>Select Position</option>
                            <?php
                            $pos_opts = (isset($conn) && $conn instanceof mysqli) ? @$conn->query("SELECT position FROM career_positions WHERE status='open' ORDER BY position") : false;
                            if ($pos_opts && $pos_opts->num_rows > 0):
                                while ($p = $pos_opts->fetch_assoc()):
                            ?>
                            <option><?php echo htmlspecialchars($p['position']); ?></option>
                            <?php endwhile; else: ?>
                            <option>Graphic Designer</option>
                            <option>Video Editor</option>
                            <option>Web Developer</option>
                            <option>Content Writer</option>
                            <option>Social Media Manager</option>
                            <option>Internship</option>
                            <option>General Application</option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="col-md-12">
                        <label class="form-label">Key Skills</label>
                        <input type="text" name="skills" class="form-control" placeholder="e.g. Photoshop, Illustrator, Figma, React">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Portfolio Link</label>
                        <input type="url" name="portfolio" class="form-control" placeholder="https://yourportfolio.com">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Experience Level</label>
                        <select name="experience" class="form-select">
                            <option value="" disabled selected>Select</option>
                            <option>Beginner (0-1 Years)</option>
                            <option>Intermediate (1-3 Years)</option>
                            <option>Expert (3+ Years)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Upload CV <span style="color:#ef4444;">*</span></label>
                        <input type="file" name="cv" class="form-control" accept=".pdf,.doc,.docx" required style="background:#fff;">
                        <div style="font-size:0.75rem;color:#888;margin-top:6px;">PDF, DOC or DOCX — max 5MB</div>
                    </div>

                    <div class="col-12">
                        <label class="form-label">Short Bio / Cover Letter</label>
                        <textarea name="bio" class="form-control" rows="5" placeholder="Tell us about yourself, your passion, and why you'd be a great fit for the team."></textarea>
                    </div>

                    <div class="col-12 text-center mt-4">
                        <button class="gfx-btn gfx-btn--primary gfx-btn--lg" type="submit">
                            <span>Submit Application</span> <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<div id="positionModal" class="job-modal-overlay" onclick="if(event.target===this)closePosModal()">
    <div class="job-modal-content">
        <div class="job-modal-header">
            <button onclick="closePosModal()" class="job-modal-close">×</button>
            <div style="font-size:0.75rem;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--accent);margin-bottom:8px;" id="pmDept"></div>
            <div style="font-size:1.8rem;font-weight:800;margin-bottom:12px;" id="pmTitle"></div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;" id="pmMeta"></div>
        </div>
        <div class="job-modal-body">
            <div id="pmDescription"></div>
            <div id="pmRequirements" style="margin-top: 24px;"></div>
        </div>
        <div class="job-modal-footer">
            <button type="button" onclick="closePosModal()" class="gfx-btn gfx-btn--outline gfx-btn--sm">Close</button>
            <a id="pmApplyBtn" href="#apply-form" onclick="closePosModal()" class="gfx-btn gfx-btn--primary gfx-btn--sm">Apply for this Role <i class="fas fa-arrow-right"></i></a>
        </div>
    </div>
</div>

<?php
// Encode position data for JS safely
$pos_data = [];
$all_pos = (isset($conn) && $conn instanceof mysqli) ? @$conn->query("SELECT * FROM career_positions WHERE status='open'") : false;
if ($all_pos) {
    while ($p = $all_pos->fetch_assoc()) {
        $pos_data[$p['id']] = $p;
    }
}
?>
<script>
const posData = <?php echo json_encode($pos_data); ?>;

function openPositionModal(id) {
    const p = posData[id]; 
    if (!p) return;
    
    document.getElementById('pmDept').textContent  = p.department || 'General';
    document.getElementById('pmTitle').textContent = p.position;

    // Meta chips
    const chips = [];
    if (p.location) chips.push(`<span style="background:rgba(255,255,255,0.15);padding:4px 12px;border-radius:20px;font-size:0.75rem;font-weight:600;"><i class="fas fa-map-marker-alt"></i> ${p.location}</span>`);
    if (p.job_type) chips.push(`<span style="background:var(--accent);color:var(--primary);padding:4px 12px;border-radius:20px;font-size:0.75rem;font-weight:700;">${p.job_type}</span>`);
    if (p.salary_range) chips.push(`<span style="background:rgba(255,255,255,0.15);padding:4px 12px;border-radius:20px;font-size:0.75rem;font-weight:600;"><i class="fas fa-money-bill-wave"></i> ${p.salary_range}</span>`);
    document.getElementById('pmMeta').innerHTML = chips.join('');

    // Description
    document.getElementById('pmDescription').innerHTML = p.description
        ? p.description.replace(/\n/g, '<br>')
        : '<em style="color:#aaa;">No description provided.</em>';

    // Requirements
    const req = document.getElementById('pmRequirements');
    if (p.requirements && p.requirements.trim() !== '') {
        req.innerHTML = `
            <div style="font-size:1rem;font-weight:700;color:var(--primary);margin-bottom:12px;">Requirements</div>
            <div style="color:var(--text-gray);">${p.requirements.replace(/\n/g,'<br>')}</div>
        `;
    } else {
        req.innerHTML = '';
    }

    // Wire apply button
    document.getElementById('pmApplyBtn').onclick = function() {
        closePosModal();
        const sel = document.querySelector('[name="position"]');
        if (sel) sel.value = p.position;
        const formEl = document.getElementById('apply-form');
        if (formEl) formEl.scrollIntoView({behavior:'smooth'});
    };

    const modal = document.getElementById('positionModal');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

function closePosModal() {
    document.getElementById('positionModal').style.display = 'none';
    document.body.style.overflow = '';
}

document.addEventListener('keydown', e => { 
    if (e.key === 'Escape') closePosModal(); 
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>