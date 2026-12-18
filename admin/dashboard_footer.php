<?php if (isset($role) && ($role === 'client' || $role === 'client_sub')):
    $cm_cur = basename($_SERVER['PHP_SELF'] ?? '');
    $cm_can_inv = ($role === 'client') || !empty($client_sub_can_view_invoices);
?>
<nav class="cm-bottom-nav" aria-label="Client Mobile Navigation">
    <a href="index.php" class="cm-bottom-nav-item <?= $cm_cur === 'index.php' ? 'active' : '' ?>">
        <i class="fas fa-home"></i>
        <span>Home</span>
    </a>
    <a href="client_projects.php" class="cm-bottom-nav-item <?= in_array($cm_cur, ['client_projects.php', 'client_project_details.php'], true) ? 'active' : '' ?>">
        <i class="fas fa-folder-open"></i>
        <span>Projects</span>
    </a>
    <?php if ($cm_can_inv): ?>
    <a href="client_invoices.php" class="cm-bottom-nav-item <?= $cm_cur === 'client_invoices.php' ? 'active' : '' ?>">
        <i class="fas fa-file-invoice-dollar"></i>
        <span>Invoices</span>
    </a>
    <?php endif; ?>
    <a href="client_progress_reports.php" class="cm-bottom-nav-item <?= $cm_cur === 'client_progress_reports.php' ? 'active' : '' ?>">
        <i class="fas fa-chart-line"></i>
        <span>Reports</span>
    </a>
    <a href="profile.php" class="cm-bottom-nav-item <?= in_array($cm_cur, ['profile.php', 'profile_edit.php', 'client_info.php', 'client_users.php'], true) ? 'active' : '' ?>">
        <i class="fas fa-user-circle"></i>
        <span>Account</span>
    </a>
</nav>
<?php endif; ?>
        <script type='text/javascript' src='https://cdn.jsdelivr.net/npm/bootstrap@5.0.0-beta1/dist/js/bootstrap.bundle.min.js'></script>
                                        <script type='text/javascript'>document.addEventListener("DOMContentLoaded", function(event) {
          
        const showNavbar = (toggleId, navId, bodyId, headerId) =>{
        const toggle = document.getElementById(toggleId),
        nav = document.getElementById(navId),
        bodypd = document.getElementById(bodyId),
        headerpd = document.getElementById(headerId)

        // Validate that all variables exist
        if(toggle && nav && bodypd && headerpd){
        toggle.addEventListener('click', ()=>{
        // show navbar
        nav.classList.toggle('show')
        // change icon
        toggle.classList.toggle('bx-x')
        // add padding to body
        bodypd.classList.toggle('body-pd')
        // add padding to header
        headerpd.classList.toggle('body-pd')
        })
        }
        }

        showNavbar('header-toggle','nav-bar','body-pd','header')

        /*===== LINK ACTIVE =====*/
        const linkColor = document.querySelectorAll('.nav_link')

        function colorLink(){
        if(linkColor){
        linkColor.forEach(l=> l.classList.remove('active'))
        this.classList.add('active')
        }
        }
        linkColor.forEach(l=> l.addEventListener('click', colorLink))

        // Your code to run since DOM is loaded and ready
        });</script>
        <script type='text/javascript'>var myLink = document.querySelector('a[href="#"]');
        if (myLink) { myLink.addEventListener('click', function(e) { e.preventDefault(); }); }</script>
        <script src="../assets/js/form-validator.js"></script>
</body>
</html>