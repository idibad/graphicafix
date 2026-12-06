# Graphicafix — Digital Agency Platform, CRM & LMS

A unified full-stack web platform combining a **digital agency public portal**, an internal **CRM & operations suite**, and a role-based **Learning Management System (LMS)** for teachers and students.

> For a deep dive into modules, tables, and internal workflows, see [`DOCUMENTATION.md`](./DOCUMENTATION.md).

---

## Key Capabilities

### Agency Operations & CRM (`/admin/`)
- **Client & Lead Pipeline** — Track leads, clients, projects, services, blogs, notices, newsletters, and reviews from a centralized dashboard.
- **Financial & Document Workflows** — Generate branded PDF quotations (`/quotations/`), invoices, official correspondence letters (`/letters/`), and student certificates using **mPDF**.
- **Team Operations** — Daily Progress Reports (DPR), internal task tracking, employee verification (`verify-employee.php`), and role-based access control (Super Admin / Admin Officer).

### Learning Management System (`/portal/` & `/courses/`)
- **Teacher Workspace** — Publish courses, upload lectures and study materials, create MCQ quizzes and assignments, post announcements, and respond to student queries.
- **Student Portal** — Interactive course player with asynchronous progress tracking, quiz and assignment submissions, live class access, attendance tracking, and downloadable certificates.

### Payments & Security
- **Payment Webhooks** — Built-in SafePay and JazzCash callback handlers (`/core/safepay_callback.php`, `/core/jazzcash_callback.php`).
- **Application Security** — Session management with 15-minute inactivity timeout (`core/config.php`), CSRF token verification (`/api/get_csrf_token.php`), password hashing, and role-based authorization.

---

## Tech Stack

| Layer | Technology |
| :--- | :--- |
| **Backend** | PHP (Procedural & OOP MySQLi), Composer |
| **Database** | MySQL / MariaDB (`database/graficafix.sql`) |
| **Frontend** | HTML5, CSS3, JavaScript, Bootstrap 5, FontAwesome |
| **Libraries** | `mpdf/mpdf` (PDF generation), `vlucas/phpdotenv` (env config) |
| **Web Server** | Apache with `.htaccess` routing |

---

## Project Structure

```text
graphicafix/
├── admin/          # Agency CRM, billing, HR & LMS administration
├── api/            # Internal JSON endpoints (CSRF, auth, utilities)
├── assets/         # Stylesheets, scripts, Bootstrap & static media
├── blogs/          # Public blog & articles
├── core/           # Configuration, session handling & payment callbacks
├── courses/        # Public course catalog & enrollment pages
├── database/       # MySQL schema (graficafix.sql)
├── letters/        # Printable official letter templates
├── portal/         # Student & Teacher LMS portals
├── projects/       # Agency portfolio showcase
├── quotations/     # Dynamic PDF quotation builder
├── templates/      # Shared UI partials & layouts
└── composer.json   # PHP dependencies & PSR-4 autoloading
```

---

## Local Setup

1. **Install PHP dependencies**
   ```bash
   composer install
   ```

2. **Configure environment variables**
   Copy `.env.example` to `.env` and fill in your database and gateway credentials (`DB_SERVER`, `DB_USERNAME`, `DB_PASSWORD`, `DB_DATABASE`, `SESSION_TIMEOUT`, `SAFEPAY_*`, `JAZZCASH_*`).

3. **Import the database schema**
   Create a MySQL/MariaDB database and import `database/graficafix.sql`.

4. **Serve via Apache / PHP**
   Point your local Apache document root (e.g., XAMPP `htdocs/graphicafix`) to the repository directory with `mod_rewrite` enabled for `.htaccess`.
