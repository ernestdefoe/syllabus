# Threat model: Syllabus (ernestdefoe/syllabus)

## What this project does
Syllabus is a Flarum 2 extension that adds courses to a forum. A course is an ordered outline of sections and lessons: text, video, assignment and, with Brainstorm, quiz. Members enrol, work through lessons, hand in assignments for an instructor to review, and get a certificate with a public verification code when they finish. Courses can be open to everyone who may enrol, limited to chosen groups, or sold through Kiosk ("paid"). Admins design certificates, with uploaded logos, backgrounds, signatures and fonts.

Course descriptions and lesson bodies go through Flarum's own formatter (src/RichText.php). Videos and assignment files live on a private disk under storage/syllabus and are served only by a controller. Covers are re-encoded to WebP on the public assets disk. Certificates are drawn to JPEG (GD) or SVG (src/Certificates).

## Where untrusted input enters
- The JSON API routes in extend.php under /api/syllabus/* (src/Api). The main ones are courses, lessons, outline, enrolment, complete, video, submissions, files/{id}, students, teaching, categories, certificates/{code} (+ /image, /svg), certificate-design, certificate-fonts, fonts/{name}, and users/{id}/courses and achievements.
- **Lesson access.** src/Outline.php `build()` is the one place that decides which lessons a member may read: published state, preview lessons, "unlock in order", enrolment, and the course's access rule from src/Access.php `meetsRule()` (groups, or Kiosk purchase via `bought()`, which fails closed when Kiosk is off). ShowLessonController, CompleteLessonController, FileController and next/previous all use it. Any path to lesson content, a lesson video or a completion that skips Outline is an access-control bypass.
- **Uploads**, handled by src/Uploads.php:
  - Covers (POST /courses/{id}/cover): sniffed, decoded and re-encoded to WebP.
  - Lesson videos (POST /lessons/{id}/video): mp4, webm or ogv by sniffed type.
  - Assignment files (POST /lessons/{id}/submissions): checked against an admin extension list, with a DANGEROUS mime list (html, svg, xml, scripts) always refused.
  - Videos and files are served by FileController as attachments with nosniff and `Content-Security-Policy: default-src 'none'; sandbox`.
- **Certificate images** (logo, background, signature) at /certificate-design/{kind} (admin) and /courses/{id}/certificate/{kind} (course editors). src/Certificates/Images.php checks them by finfo and getimagesize.
- **Certificate fonts.** Admin-only uploads (CreateCertificateFontController, src/Certificates/CustomFonts.php). They are parsed by src/Certificates/Shaper.php and GD, and served back by FontController with nosniff and a sandbox CSP.
- **Text that members and instructors write**: course title, summary, description, lesson bodies, submission text, reviewer feedback, category names, cover URL, video URL. Rich text goes through the formatter. The cover URL must be https (src/CourseSaver.php). Video URLs are reduced to a YouTube or Vimeo id, and the embed URL is rebuilt from that id (src/Video.php).
- **Server-rendered pages**: src/Content/CourseDocument.php and CertificateDocument.php write course titles, summaries, cover URLs and learner names into meta tags with e(). src/Certificates/SvgPainter.php XML-escapes every text it draws.
- **Certificate codes**: 32 hex characters. Anyone with the link can see the learner's name, the course and the date.
- **Range headers** on video downloads (Uploads::response()).

## Trust boundaries
- Guest → member (syllabus.enrol) → instructor (syllabus.create, given to Mods by default) → course manager (syllabus.manage, Mods by default) → administrator. The defaults are set in migrations/2026_10_29_000011_add_syllabus_permissions.php.
- An instructor may edit only courses they own or co-teach (Access::isInstructor()). They may see only their own courses' students and submissions. Only the owner or a manager picks co-instructors.
- A student may see only their own submissions and files. FileController returns the same 404 for "not yours" and "does not exist".
- Paid and group courses: a member who has not bought the course, or is not in a chosen group, must not read lessons past the free preview, download their videos, or complete them.
- Draft courses and draft lessons are visible only to editors (Course::scopeVisibleTo()).
- Administrators are fully trusted. Certificate design and fonts are admin-only.

## Components that matter most / least
- Most: src/Outline.php, src/Access.php, src/Course.php scopeVisibleTo, src/Api/FileController.php and src/Uploads.php, SubmitController and SubmissionsController, StudentsController, src/Api/Concerns.php (editableCourse, lessonOf), src/Kiosk/CourseUnlock.php, src/RichText.php, src/Certificates/SvgPainter.php.
- Less: certificate layout maths (Layout.php, Drawing.php), Achievements, categories ordering, notifications wording, the Astrolabe date integration.
- Out of scope: bugs in Flarum core, Kiosk, Brainstorm, Intervention Image or GD themselves, and attacks that need shell access.

## How to exercise it
- `ext-test` runs the integration suite (tests/integration: AccessTest, AssignmentTest, InstructorTest, ProgressTest, CertificateDesignTest, CertificateFontsTest, BrainstormTest, QueryCountTest and others) offline on SQLite.
- `forum-start` serves a Flarum 2 forum with Syllabus enabled at http://127.0.0.1:8080/. Accounts: admin (administrator), mod (Mods group, so instructor and manager by default), alice and bob (members), password "password", and a discussion by alice. There is no network during the scan and mail goes to the log. A useful setup: mod creates a groups-only course with a video lesson and an assignment, alice is in the group and hands in a file, then bob tries to reach the lesson, the video (/api/syllabus/files/{id}) and alice's file.

## How we rate severity
- Critical: code execution from an upload. A guest or member reading other members' submissions or files at scale. A member taking over an admin through any Syllabus route.
- High: stored XSS by a member or instructor that runs for other users (course or lesson text, submission text, file names, certificate SVG). Reading paid or group-only lessons or videos without access. Reading another student's submission or file. An instructor editing or reviewing a course they do not teach. Path traversal on the syllabus disks.
- Medium: admin-only stored XSS (font names, certificate design text). Completing lessons or earning a certificate without doing the work. Leaking draft course titles or student lists. CSRF on low-impact actions such as enrol or leave.
- Low: denial of service through big uploads within the admin's size limits, or slow certificate rendering. Disclosure of what a public certificate already shows. Hardening with no demonstrated exploit.
- An admin uploading a font or image on purpose is not a vulnerability.

## Anything to leave alone
- Certificates are public to anyone holding the 32-character code. That is the verification feature.
- Members who lose Kiosk access keep their enrolment, progress and certificate. Only new lesson access stops.
- Preview lessons of a paid or group course are open on purpose.
