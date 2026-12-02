# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Lectura is a multi-tenant SaaS platform built with Laravel for managing the full teaching cycle: courses, active learning plans (with AI generation), assignments with AI marking, live quizzes, QR attendance, course materials, random student wheel, and course file management. Supports per-user Pro subscription — Pro enables AI-assisted features. Lecturers can connect personal Google Drive for file storage. See `docs/SRS-Lectura.md`, `docs/Architecture-Lectura.md`, `docs/Workflow-Lectura.md` for full specs.

## Commands

```bash
# Development (runs server, queue, logs, vite concurrently)
composer dev

# Run all tests (clears config cache first)
composer test

# Run a single test file
php artisan test --filter=CourseControllerTest

# Run a single test method
php artisan test --filter=CourseControllerTest::test_store_creates_course

# Code formatting
./vendor/bin/pint

# First-time setup
composer setup

# Production frontend build
npm run build
```

## Architecture

### Multi-Tenancy (Single DB, tenant_id column)

- `BelongsToTenant` trait (`app/Traits/`) adds a global scope filtering by `tenant_id` and auto-sets it on `creating`
- Tenant resolved in middleware from URL: path prefix (`/{tenant:slug}/...`) or subdomain, configured via `TENANT_RESOLVER` env
- `ResolveTenant` middleware binds tenant to container as `current_tenant`; `EnsureTenantAccess` checks user membership (super_admin bypasses)
- Users are global; roles assigned per-tenant via `tenant_users` pivot. Check role with `$user->roleInTenant($tenantId)`
- All tenant-scoped tables have `tenant_id` as first FK after `id`

### Authentication & Onboarding

- Laravel Breeze scaffolding with email/password login and registration
- **Google OAuth** via Laravel Socialite (`laravel/socialite`): `GoogleController` handles redirect + callback
  - Routes: `GET /auth/google` → Google consent, `GET /auth/google/callback` → create/link/login user
  - New users created with `google_id` + `avatar_url`; existing email users auto-linked to Google account
  - Requires `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` in `.env`
  - Config in `config/services.php` under `google` key
- **Sign in with Apple** is mobile-only (no web button): the iOS app posts the identity token from
  the native sheet to `POST /api/v1/auth/apple`, which `App\Services\Auth\AppleIdentityToken`
  verifies against `https://appleid.apple.com/auth/keys` (cached a day). No Socialite driver, client
  secret or redirect URI — only `APPLE_CLIENT_IDS` (the bundle id) as the accepted audience.
  - Deleting an account must revoke the Apple token (App Store requirement), and that *does* need a
    signing key: `AppleTokenService` trades the sheet's authorization code for a refresh token at
    sign-in (it expires in minutes, so it cannot wait) and posts it to Apple's revoke endpoint from
    both `Api\V1\AuthController::destroy` and the web `ProfileController::destroy`, which then call
    `User::closeAccount()`: tokens, Google/Apple ids, email and personal details are stripped before
    the soft delete, so the row keeps the institution's records but the address can register again
    (a plain soft delete left the unique email taken and the next OAuth sign-in crashed). Needs
    `APPLE_TEAM_ID`, `APPLE_KEY_ID` and `APPLE_PRIVATE_KEY_PATH` (the .p8); without them nothing is
    exchanged or revoked and sign-in is unaffected. Neither call may block the deletion — a failure
    is reported, never thrown.
  - `users.apple_refresh_token` is an `encrypted` text column and `$hidden`.
- Users table has `google_id` and `apple_id` (both nullable, unique) and `avatar_url` for OAuth
- Password field is nullable to support passwordless Google-only accounts
- **Onboarding** (`/onboarding`): new users with no tenant see role selection page
  - Choose existing institution from dropdown OR create a new one by typing name
  - Select role: Lecturer or Student (visual card selection)
  - Students can enter section invite code for auto-enrollment
  - First lecturer to create an institution gets admin role
  - `OnboardingController` handles both flows
- After login, users redirect to their first active tenant dashboard; if none, to onboarding

### Routing

- **Web** — server-rendered Blade only (`routes/web.php`); no JSON routes for the web UI itself
- **Mobile API** — `routes/api.php` requires one file per area from `routes/api/v1/` (`common`, `student`,
  `lecturer`, `live`, `workspace`); controllers in `App\Http\Controllers\Api\V1\`, Sanctum bearer tokens,
  tenant-scoped under `/api/v1/t/{tenant}` via the `api.tenant` middleware. It serves the Lectura Go
  Flutter app in the parent directory — contracts in `docs/mobile-api/*.md`, conventions in `../CLAUDE.md`
- Auth routes in `routes/auth.php` (Breeze + Google OAuth)
- Tenant routes use `{tenant:slug}` prefix with middleware group: `auth`, `tenant`, `tenant.access`, `locale`
- Route names prefixed with `tenant.` (e.g., `tenant.courses.index`, `tenant.assignments.show`)
- Admin routes under `/admin` prefix with inline super_admin check
- Google Drive callback at `/settings/drive/callback` (outside tenant prefix, Google redirects here directly)

### Course Context (Netflix-style course picker)

- Lecturers pick a course once and the whole lecturer UI follows it. `App\Services\Course\CourseContextService` (singleton) stores the course id per tenant in `session('course_context_{tenantId}')`, with the same access rules as `AuthorizesCourseAccess` (other tenant → 404, not owner/section lecturer/admin → 403)
- `ResolveCourseContext` middleware (alias `course.context`, in the tenant web group after `tenant.access`) binds `current_course`, shares `currentCourse` and `accessibleCoursesForSwitcher` with views, auto-selects a lecturer's only course, and skips students. Any route with a `{course}` parameter the user may open becomes the context, so the sidebar never shows a different course from the page
- `/dashboard` for a lecturer: course selected → redirect to its course overview (`tenant.courses.show`); several courses and none selected → the full-screen picker at `/choose-course` (`CourseContextController@picker`, `tenant/course-context/picker.blade.php`); no courses → the plain dashboard. There is no separate course home page — the course overview is the course landing page
- Select/clear via `POST /course-context` and `/course-context/clear`. The `redirect` field only accepts relative paths (open-redirect guard), so build it with `route(..., false)`; `CourseContextService::switchUrl()` keeps the lecturer on the same tool when switching (same route for the new course when the route's only parameters are tenant + course, else the new course's overview)
- Flat feature indexes (attendance, quizzes, materials, files, portfolio, performance, active learning, assessments, whiteboards) redirect into the context course via the `RedirectsToCourseContext` trait
- UI: course switcher is one command-palette modal (`layouts/partials/course-switcher.blade.php`) opened from the sidebar course card, the topbar pill, or Cmd/Ctrl+K (`open-course-switcher` window event). With a course selected, the sidebar is that course's menu (Teaching / Classroom / Assess / Records); `<x-sidebar-link>` renders its items
- Each course has a stable colour identity from `App\View\CourseAccent` (palette keyed by course id) rendered through `<x-course-avatar :course size="xs|sm|md|lg|xl">`. `tailwind.config.js` scans `app/View/**` so those classes are generated
- Dark mode's Dimmed palette overrides `.bg-white`; on coloured surfaces that must stay white use `bg-[#fff]`

### Subscription Model (Per-User Pro)

- Pro tier is **per-user**, not per-institution. `users.is_pro` boolean column
- `User::isPro()` / `User::isFree()` for checks
- Pro features gated by `TierGateService::assertProFeature(auth()->user(), $featureName)` (throws 402 if free)
- Pro enables: AI plan generation, AI group arrangement, AI-assisted marking, per-tenant API key management
- Admin can toggle any user's Pro status at `/admin/users`
- Per-tenant AI API keys stored encrypted in `tenants.settings->ai->api_keys->{provider}`

### Service Layer

- `App\Services\AI\AiServiceManager` — singleton, resolves provider (Claude/OpenAI/Gemini); checks tenant API key first (Pro), then global env, then MockProvider fallback. Call `resetProvider()` in queue jobs to clear cached provider
- `App\Services\AI\Contracts\AiProviderInterface` — implement this for new AI providers
- `App\Services\AI\Providers\MockProvider` — used for development/testing without API keys
- `App\Services\AI\ActiveLearningGeneratorService` — builds AI prompt from topic/CLOs/lecture notes, parses structured JSON response into activities
- `App\Services\AI\AiGroupingService` — AI-suggested group arrangements from attendance data
- `App\Services\ActiveLearning\ActiveLearningPlanService` — CRUD + publish + activity reorder
- `App\Services\ActiveLearning\ActivityService` — activity CRUD with auto-sequencing
- `App\Services\ActiveLearning\GroupingService` — group creation, member management, auto-arrange from attendance sessions
- `App\Services\ActiveLearning\TierGateService` — Pro/Free feature gating (checks `User::isPro()`)
- `App\Services\Attendance\QrCodeService` — HMAC-based rotating QR tokens
- `App\Services\CourseFile\FolderService` — course folder management with default templates
- `App\Services\Tenant\TenantResolver` — subdomain/path tenant resolution strategy
- `App\Services\GoogleDriveService` — Google Drive API v3 integration (OAuth, folder/file management, quota)

### Controllers

All tenant-scoped controllers live in `App\Http\Controllers\Tenant\`. Controllers return Blade views (not JSON). Sub-feature controllers are namespaced (e.g., `Tenant\ActiveLearning\ActiveLearningPlanController`).

Key controllers:
- `CourseMaterialController` — weekly material management (lecturer upload/link) + student read-only view
- `StudentMarkController` — student marks & feedback dashboard
- `RandomWheelController` — random present student wheel for classroom participation
- `CourseFileController` — folder-based course file management (compliance/archive)
- `SettingsController` — lecturer settings page with Google Drive connection/disconnect
- `AttendanceController` — QR attendance with real-time check-in list (polls every 5s)

### Frontend Stack

- Blade templates in `resources/views/`, organized by domain (`tenant/courses/`, `tenant/assignments/`, etc.)
- Tailwind CSS (with `darkMode: 'class'`) + Alpine.js for interactivity
- Dark mode: toggled via Alpine.js `darkMode()` function, persisted in `localStorage`, respects OS `prefers-color-scheme`. Custom "Dimmed" palette in `resources/css/app.css` using CSS `@layer base` overrides — warm blue-grey tones (#1c2333 canvas, #242d3d surface, #354158 borders), never pure black
- Livewire 4 for reactive components (quizzes, attendance)
- Laravel Echo + Pusher.js for WebSocket (via Laravel Reverb)

### App Configuration

Custom config in `config/lectura.php` covers: tenant resolution, AI providers (Claude/OpenAI/Gemini with model selection), attendance (QR rotation, late threshold), file uploads (size limits, allowed types), quiz settings, and default folder templates.

### Google Drive Storage

- Lecturers can connect their personal Google Drive at `/{tenant}/settings`
- OAuth flow via `google/apiclient` package with `drive.file` scope
- Tokens stored per-user: `drive_access_token`, `drive_refresh_token`, `drive_token_expires_at`, `drive_root_folder_id`
- `User::isDriveConnected()` checks if Drive is linked
- `GoogleDriveService` handles: auth URL generation, callback token exchange, automatic token refresh, folder creation, file upload, storage quota retrieval, disconnect/revoke
- Auto-creates "Lectura" root folder in lecturer's Drive on first connect
- Requires `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_REDIRECT_URI` in `.env`
- Config in `config/services.php` under `google_drive` key
- Google Drive API must be enabled in Google Cloud Console

### Active Learning Plans

- Plans link to a `Course` and optionally to a `CourseTopic` (week)
- Each plan contains ordered `ActiveLearningActivity` records (types: individual, pair, group, discussion, reflection, whole_class)
- Group activities support `ActiveLearningGroup` with members from attendance sessions
- Published plans remain fully editable: lecturers can add, edit, delete activities and manage groups after publishing. Only the publish button and delete-plan action are hidden for published plans
- AI generation (Pro): dispatches `GenerateActiveLearningPlan` job, which calls `ActiveLearningGeneratorService` to produce activities from topic + CLOs + optional lecture notes. Edit view polls `generationStatus` endpoint via Alpine.js
- AI grouping (Pro): dispatches `ArrangeGroupsWithAi` job using `AiGroupingService`
- Admin AI settings (Pro): tenant admins manage their own API keys at `/{tenant}/admin/ai-settings`

- Live sessions end themselves `ACTIVE_LEARNING_AUTO_CLOSE_HOURS` (default 4, 0 = off) after they
  started: `SessionService::closeStaleSessions()` runs from `active-learning:close-stale` (every 10
  min) and from the `CloseStaleActiveLearningSessions` middleware on web + api, throttled to once a
  minute by a cache lock, because production has no scheduler cron. It sweeps every institution, so
  it unbinds `current_tenant` while it runs; auto-closed sessions end at their time limit and carry
  `summary_data.auto_closed`. Only the lecturer who started a session can end it by hand

### Course Materials

- Weekly-organized material system (separate from folder-based Course Files): `CourseMaterialSection` rows (e.g. "Week 1") hold `CourseFile` records via `material_section_id`
- `CourseFile.material_type`: `file` (on the `uploads` disk), `drive` (uploader has Google Drive connected — web uploads go to Drive instead of object storage), or `link`
- Students see a read-only weekly accordion of their enrolled courses
- **View and Download**: `tenant.materials.view` (PDFs/images, `CourseFile::isPreviewable()`, opens inline in a new tab) and `tenant.materials.download` share `CourseMaterialController::serveFile()`. It checks the file belongs to the course and the user teaches or is enrolled, then redirects to a 30-minute signed `temporaryUrl()` with `ResponseContentType`/`ResponseContentDisposition` overrides, so the file comes straight from object storage instead of streaming through PHP. Disks without temporary URLs fall back to `response()`/`download()`
- The mobile API (`Api\V1\Student\MaterialController@download`) still streams through PHP: some HTTP clients forward the bearer token on redirect, which S3 rejects
- Routes: `/materials` (lecturer), `/my-materials` (student)

### File Storage

- User uploads use the `uploads` disk (`config/filesystems.php`): `UPLOADS_DISK=contabo` makes it Contabo S3 object storage (bucket private, `sin1.contabostorage.com`); anything else keeps the private local disk (tests, offline dev). The `media` disk is the public counterpart
- Serve private files with a short-lived `temporaryUrl()` redirect rather than `Storage::download()` where the client is a browser

### Teaching Plan (removed)

- The Teaching Plan page, its routes, controller and AI generator were removed because they duplicated the weekly topics on the course overview and Active Learning activities. The `teaching_plans` / `teaching_plan_weeks` tables, models and existing data are kept but nothing reads them

### Episodes ("Watch" in the app)

- Animated lecture videos shown Netflix-style in Lectura Go. `CourseSeries` (one per course, title,
  tagline, cover) → `Episode` (number, week, optional `CourseTopic`, `draft`/`published`, optional
  `publish_at` for a scheduled release) → `EpisodeProgress` (per student: position, furthest point,
  sticky `completed_at` at 90 % of the duration)
- Source per episode (`episodes.source`): `youtube` (default in the form; `YouTubeLink` parses the
  pasted link into `youtube_video_id`, the poster falls back to YouTube's thumbnail, no stream route,
  `canDownload()` is always false because YouTube's terms forbid saving or extracting the stream; the
  app plays it in YouTube's official IFrame player) or `upload` (the mp4 file flow below). Switching an
  episode to YouTube deletes its uploaded file
- Lecturers manage them at `/materials/course/{course}/episodes` (`Tenant\EpisodeController`, linked
  from the Materials page). The browser reads the video length into `duration_seconds` before upload;
  `publish_at` is entered in the institution's timezone and stored in UTC
- Files go on `config('lectura.episodes.disk')` (`EPISODES_DISK`, default `local`), each row keeps its
  own `video_disk`. `EpisodeMedia` picks the link: a public disk with a `url` (production uses
  `EPISODES_DISK=media`, public Contabo storage) gets plain cacheable URLs; another S3-driver disk a
  bucket `temporaryUrl`; anything else a `signed:relative` route under `/api/v1/watch/…` served as a
  `BinaryFileResponse`, which honours HTTP Range so players can seek. Captions always go through the
  signed route and are served inline, so the web player can fetch() them without bucket CORS. Never stream video through
  `Storage::download()` (no Range). Those media routes skip `throttle:api` on purpose: a class behind
  one campus IP would exhaust the per-IP limit
- Upload ceiling is `EPISODES_MAX_VIDEO_MB` (default 300) but PHP's `upload_max_filesize`/`post_max_size`
  (`public/.user.ini`, 64M/128M) and the web server's body limit cap it first — raise all three together
- Episode page `/materials/course/{course}/episodes/{episode}` (`Tenant\EpisodeContentController`):
  scenes (`EpisodeScene`, chapter marks), Quick Checks (`EpisodeCheck` + options; one
  `EpisodeCheckAnswer` row per student keeps the latest answer, `attempts` and `first_is_correct`) and
  captions (`EpisodeCaption`, WebVTT per language; `.srt` is converted on upload).
  `StoryboardParser` reads the storyboard markdown table (or `S01 0:00 Title` lines) into scenes and
  drafts a Quick Check from every quiz row ("Quick Check", "Final trial", "Quiz", or a visual listing
  `Options:` / `A) … B) …`; the answer from `"X" turns green`, `Answer: B` or a trailing ✓). Drafts sit in
  `session('check_suggestions.{episode}')` until added (a check at that time) or dismissed — never saved unconfirmed
- `required_by` is the "watch before" deadline (drives the app's billboard and overdue flag). The
  "Because you missed" row comes from unexcused `absent` attendance records with a `week_number`
- Release push: `EpisodeAnnouncer` sends `EpisodePublished` (database + FCM) to enrolled students
  once (`announced_at`, claimed atomically) when an episode with `notify_students` becomes available —
  on save, or from `episodes:announce` (scheduled every 5 minutes) for timed releases. The scheduler
  must be running in production (`schedule:run` cron) or timed releases never notify
- Analytics (`EpisodeAnalytics`): lecturer API `lecturer/courses/{course}/watch` and
  `lecturer/watch/episodes/{episode}`, plus the panel on the web episode page. Every figure is limited
  to the lecturer's students (`lecturerSectionIds`); an optional `section_id` (query on the report and
  web page, body on the reminder) narrows it to one of those sections. Scene reach comes from `furthest_seconds`; rewinds
  are `EpisodeRewind` rows the app batches into progress saves (jumps back of 5 s or more). The
  attendance session detail adds `episode_watch` for the session's week
- Reminders (`EpisodeReminderSender` → `EpisodeReminder`, kind `episode_reminder`): to my students
  who haven't started or finished, once an hour per episode **per section**
  (`episode_section_reminders`; `episodes.last_reminded_at` is no longer read). Reminding every section
  skips the ones inside their hour and says so; only sections someone was reminded in are stamped. It throws
  `RuntimeException` with the lecturer-facing message; the API turns it into a 422, the web into a
  form error
- `allow_download` lets the app save the mp4 for offline viewing; progress saves queued offline send
  `watched_at`, and an older save never moves the position back
- Students also watch on the web: `/watch`, `/watch/series/{series}`, `/watch/episodes/{episode}`
  (`Tenant\StudentWatchController`, sidebar "Watch", plus a banner on the student dashboard). Web and
  API both go through `App\Services\Episodes\WatchCatalog`, so rows, progress and Quick Check answers
  match the app. The Watch panels are always dark, and the Dimmed theme remaps `bg-white`,
  `bg-white/95` and `text-slate-300…900` in dark mode — inside those panels use fixed values
  (`bg-[#ffffff]`, `text-[#cbd5e1]`, …) or they turn dark-on-dark
- Clips (`EpisodeClip`, `episode_clips`): short 9:16 clips cut from an episode, listed by
  `student/watch/clips` only while their episode is available to the student, with signed
  `/api/v1/watch/clips/{clip}/stream|poster` media. No web UI: they are imported with
  `php artisan watch:import-clips {course} {dir}` from a `manifest.json` folder (re-runs update the
  text and skip stored media). Students also get them on the web: `/watch/clips` (`tenant.watch.clips`,
  `?course=`, `?clip=`), a scroll-snap feed where only the clip in view plays, plus a Clips row on
  `/watch`, a sidebar item and a bottom-nav item; strings in `lang/*/watch.php`. Like the app it is
  ordered by `WatchCatalog::arrangeClipFeed`: new clips first, watched ones (played to 90%, posted to
  `tenant.watch.clips.watched`, which marks without counting a view) held behind an "all caught up"
  card whose Watch again is `?again=1`; `?episode=` (the top-left picker) shows one episode's clips
- Clip interactions (`Api\V1\Student\ClipController` → `ClipInteractions`): views (once per student per clip
  every 30 min), likes, saves (`?saved=1` on the list) and `ClipComment`s with one level of replies and
  comment likes. Counters live on `episode_clips`/`clip_comments` and move in the same transaction;
  `WatchCatalog::authorizeClip` 404s anyone but an enrolled student (episode available) or a course lecturer
- Contracts: `docs/mobile-api/student.md` → Watch, `docs/mobile-api/lecturer.md` → Watch analytics

### Assignments & Marking

- Assignments support `marking_mode`: `manual` or `ai_assisted`
- Answer scheme: text field + optional PDF upload (`answer_scheme_path`, `answer_scheme_filename`) with 3-mode toggle (Text / Upload PDF / Both)
- AI marking generates `MarkingSuggestion` records with confidence scores
- `StudentMark` stores finalized grades; `Feedback` stores released feedback (strengths, improvements, missing points, misconceptions, revision advice)
- Student marks dashboard at `/{tenant}/marks` with filter tabs (All/Graded/Pending), expandable inline feedback

### Attendance

- QR-based attendance with rotating tokens (configurable interval, default 30s)
- **Real-time check-in list**: lecturer's QR page polls every 5 seconds for new check-ins
- New student flash banner: "[Name] just checked in!" with green highlight, auto-dismisses after 3s
- `refreshToken` API returns full records array (name, status, time) sorted newest first
- Student scan page with camera QR detection via `html5-qrcode`
- QR check-in is for Lectura Go and the installed PWA only. `layouts/partials/pwa-head` adds `is-pwa` to `<html>` in standalone/fullscreen display mode; `.pwa-only` (the Scan links in the student sidebar, bottom nav and dashboard) is hidden without it and `.web-only` with it. In a browser tab `/scan` shows a "Check in from the app" notice with the store badges instead of the camera. This is presentation only: the check-in endpoint itself is unchanged
- Auto-marks absent students when session ends
- Manual status override: present, late, absent, excused

### Live Quiz (Mentimeter style)

- `App\Services\Quiz\LiveQuizService` is the one game engine for the web board, the web player and the mobile API: start / close / advance / finish, speed scoring, nicknames, standings, `boardState()` (lecturer) and `playerState()` (students, same payload on web and API, session part cached 2 s)
- Two scores: **marks** (`quiz_responses.points_earned`, `quiz_participants.total_score`, the question's points for a correct answer — used by results/grading) and **game points** (`game_points`, `game_score`): 1000 for an instant correct answer down to 500 at the time limit, timed from `quiz_session_questions.opened_at_ms`. Live rankings (board, player, app, results page) sort by game points, then marks
- The timer is enforced: answers more than `GRACE_MS` (3 s) past the limit get 422. The board (`resources/js/quiz-board.js`, `tenant/quizzes/control.blade.php`) auto-closes a question at 0 s or when everyone answered; flow is lobby (join code + QR, names pop in) → question → answer bars → animated leaderboard (rank movement via `previous_rank`, `null` before anyone scored) → … → podium → End & save. Space/→/PageDown advance (clickers), F toggles full screen
- Lecturers can also run a quiz from Lectura Go: `Api\V1\Lecturer\QuizHostController` (`lecturer/quizzes`, show = summary + `boardState()`, start / close / next / end / replay, owner-only like the web), contract in `docs/mobile-api/lecturer.md` → Live quizzes (host). Its `close` takes `session_question_id` and ignores a stale one, because the phone and the board may both auto-close. An episode's linked quiz starts from the app through `POST lecturer/watch/episodes/{episode}/quiz/start` (`WatchController::startQuiz`, same copy-and-relink as `EpisodeContentController::startQuiz`)
- Students set a nickname in the lobby (`display_name`, max 30, not for anonymous quizzes): web `POST /quiz/{session}/nickname`, API `POST live/quizzes/{quiz}/nickname`. The web player is `resources/js/quiz-player.js`
- Live quizzes idle for `QUIZ_AUTO_CLOSE_HOURS` (default 3, 0 = off; idle = no session update and no question opened/closed since) are ended by `LiveQuizService::closeStale()`, run from `quizzes:close-stale` (every 10 min) and the `CloseStaleLiveQuizzes` middleware on web + api, throttled to once a minute — production has no scheduler cron
- `sessionQuestions()` is ordered by `sort_order`; call `reorder()` before ordering by `closed_at`
- Leaving forfeits: a student who leaves during an open, unanswered question (app backgrounded or unfocused > 2 s, web tab hidden or window blurred > 1.5 s) is reported to `away` (web `POST /quiz/{session}/away`, API `live/quizzes/{quiz}/away`) and gets a `quiz_departures` row (`LiveQuizService::recordDeparture`, one per student per question). `respond` then refuses that question on both web and API; `me.left`/`left_count` reach the player, `left_count` the board (which counts them as done for its auto-close), and the results page shows "Left the quiz on N questions"
- Music: `resources/js/quiz-sounds.js` (Web Audio, gapless loops) plays the clips in `public/sounds/quiz/` on the board and the web player. The board plays the music: lobby loop, question loop with a tick over the last 5 s, time-up sting, leaderboard hit, podium drum roll and fanfare. Players get effects only (ticks, a pop when the answer is in, their own correct/wrong sound, the fanfare) at 60% volume and load only those clips, so a class of phones never plays the music. Browsers unlock audio on the first click or key, so the board shows "Click anywhere for music" until then; M or the speaker button mutes (kept in `localStorage`). The clips are original, generated by `tool/quiz_sounds.py` in the app repo, which writes both copies

### Random Present Student Wheel

- Lecturer tool for randomly selecting present students during class
- Loads only students with `status='present'` (optionally `'late'`) from `AttendanceRecord`
- Canvas-based wheel with crypto-random selection (`crypto.getRandomValues`) and smooth cubic ease-out animation (4.5-6s)
- Auto-remove winner, spin history with timestamps, session persistence via `sessionStorage`
- Fullscreen mode for projector/classroom use
- Route: `/{tenant}/random-wheel`
- **Live for students**: each spin is posted (`POST /random-wheel/spins`, mobile `lecturer/wheel/spins`) as it starts
  and stored in `random_wheel_spins` (names in segment order, winner index, turns, duration). `WheelSpinService`
  checks every name is checked in to the session, sends `RandomWheelSpinning` (FCM only, kind `random_wheel_spin`,
  no winner) at once so the app opens the wheel over whatever the student is doing, then queues `RandomWheelPicked` to the section's students with a
  delay of the spin's duration, so phones are alerted (FCM, `random_wheel` Android channel) as the wheel stops; only
  the winner gets a database notification. Students watch at `/{tenant}/live-wheel` (polls `/live-wheel/state`
  every 2s) or in Lectura Go's Live tab (`student/wheel`); spins older than 3 hours are not shown

### Piping Design Tender (course game)

- A two-company classroom game from the BTG3333 Student Guide: weekly sessions S1–S6 and a Grand Final,
  each worth 100 marks, scored by one student Judge per company and compiled by a student Leader (or
  deputy) outside both companies. `TenderGame` (tenant-scoped, per course, optional section) →
  `TenderMember` (roster: `role` student/leader/deputy, `company` A/B, `group_no` 1/2, `is_md`, `status`
  active/consultant) and `TenderSession` (created with the game; `status` setup → scoring → compiled ⇄
  reconcile → announced; `review_status` approved/queried beside it) → `TenderJudge` (slot 1 = Company A's
  Judge, slot 2 = B's in both rulesets; Ophir had slots 3 = A and 4 = B until 2 Dec 2026, so read a session's
  slots from `TenderSession::judgeSlots()`, which keeps any slot it already used; a conflict or substitution sets `replaced_at`, so read `activeJudges()`) →
  `TenderScore` (per criterion: both companies' levels, the after-reconcile levels, one evidence line) and
  `TenderPitchScore`; `TenderRosterEvent` (retrench, at_floor, hire, hire_back, pass) and `TenderAppeal`
- Rules live in `App\Services\Tender\TenderFlow`, which throws `TenderRuleException` (renders 422 JSON on
  the API, `back()->with('error')` on the web). The scoring table is `TenderCriteria` (Section 6 of the
  guide); `TenderCompiler` is the Compile Sheet: (J1 + J2) ÷ 8 × max, a flag at 2+ levels apart or judge
  totals more than 10 apart (which opens every row to the one reconcile round), tie-break compliance →
  defence → Change Order. The sheet's winner is only advice: the lecturer decides every session's winner
  on the web session page while it is `compiled` (`TenderFlow::decideWinner` → `decided_winner`, cleared by
  a reconcile round or an unlocked card), and the Leader's announce is refused until then and publishes that
  choice (`tie_break` = `lecturer` when it differs from the marks or they are level; no sudden death). The
  announcement snapshots the sheet into `result`. `TenderPresenter` decides visibility: a Judge never sees the other card, the Leader sees levels
  only once every card is in and never the retrenched name, nobody sees individual rankings
- Students play in Lectura Go (`live/tender/…`, contract in `docs/mobile-api/live.md` → Piping Design
  Tender). Lecturers use the web at `/courses/{course}/tender` (`Tenant\Tender\TenderGameController`,
  sidebar "Tender Game"): roster, Judge assignment for both companies (same rules as the Leader's,
  `assignJudge`), live view of the cards (auto-refreshes every 10 s while the session
  runs), Approve/Query, unlock a card (back to scoring; the Leader announces again), appeals (open until
  noon, institution time, the day after), CSV export of approved levels. The game never writes a mark:
  company criteria are exported for Part 1, group criteria are labelled a first read
- Grand Final: student Judges are refused; the lecturer scores on the web card and an invited staff member
  through a one-time link `/tender-judge/{token}` (`TenderPublicController`, outside auth; only the
  SHA-256 of the token is stored, so the link is shown once). The projector view
  `/{tenant}/tender/sessions/{session}/projector` (Leader, deputy or course lecturer) polls every 3 s and
  shows no Judge names

### Admin Panel

- Super admin dashboard at `/admin` with institution, user, AI usage, and activity management
- **Impersonate ("View As")**: admin can switch to any user's perspective via dropdown in admin topbar. Session stores `impersonator_id`; amber banner shown on tenant pages with "Stop Viewing" button
- **User management**: toggle Pro/Free status, view role (Lecturer/Student/Admin/Coordinator) at `/admin/users`
- **Institution management**: create institutions with name, slug, timezone, locale; view lecturer/student counts at `/admin/tenants`
- **AI Usage monitoring**: real-time dashboard at `/admin/ai-usage` with period filter, breakdowns by module, provider, and institution
- **AI Provider settings**: manage provider configs at `/admin/ai-settings`
- **Activity log**: system-wide audit trail with filters by log name and event at `/admin/activity`

### Assessments & OBE (Outcome-Based Education)

- Separate from Assignments: `Assessment` is the graded-assessment / Course Assessment Plan (CAP) system, controllers in `Tenant\Assessment\`
- **Hierarchy**: assessments are self-referential via `parent_id` — a parent CAP row can hold child components (`children()` ordered by `sort_order`). `isParent()`/`isChild()`, `topLevel()` scope. Parent grading indicators aggregate child grading status
- **CLO/PLO mapping**: `CourseLearningOutcome` (CLO) ↔ `ProgrammeLearningOutcome` (PLO) many-to-many via `clo_plo_mappings`; assessments map to CLOs via `assessment_clos`. Edit CLO→PLO mapping at `/courses/{course}/clo-plo`; manage PLOs, `Programme`, `Faculty`, `AcademicTerm` as institution structure
- **Scoring**: `AssessmentScore` (per-student), `AssessmentItem` (question/rubric line items), `AssessmentCloScore` (per-CLO attainment). `AssessmentScoreService` computes scores; supports manual entry and compute-from-items. Scores are released/unreleased to students (gated visibility)
- **Submissions**: `AssessmentSubmission` + `AssessmentSubmissionFile`; lecturers mark, annotate (image annotations via `SubmissionAnnotationController`), and `SubmissionReportStampingService` stamps report PDFs
- Assessment reports/exports at `/courses/{course}/assessment-reports`; student view at `/my-assessments`
- **This semester only (rule):** last semester's class is closed. A course keeps its past-term sections and
  assessments are reused across terms, so their submissions, scores and records stay in the tables. Every
  lecturer/coordinator roster, count, list, export and notice must use this semester's sections
  (`currentRosterSectionIds($course)` in controllers, `Course::currentSectionsOf()` elsewhere, with
  `SectionStudent::roster()`), and every per-assessment/assignment query (submissions, scores, marks,
  averages, zips) must be filtered to those students' `user_id`s — never `$assessment->submissions()` or
  `$course->sections()` unfiltered. A course with no current section (a past course) keeps all of them.
  `tests/Feature/Tenant/AssessmentCurrentSemesterRosterTest.php` pins it
- Release notice: `Assessment::booted()` calls `AssessmentAnnouncer` on every save, which sends `AssessmentPublished` (database + FCM, kind `assessment_published`) to the course's active students once (`announced_at`, claimed atomically) when an assessment with `requires_submission` and `notify_students` (default on, a checkbox on the create/edit forms) becomes `active`/`completed`. Rows already visible when the column arrived were stamped as announced
- Resubmission: `assessments.allow_resubmission` ("Open for resubmission" on the edit form) lets students replace a graded submission on web and API. Every replace bumps `assessment_submissions.resubmission_count` (shown to students as the notice and to lecturers as "Resubmitted N times"); replacing a graded one archives its files into `previous_files` (storage objects kept), keeps `is_late`, and sets the status back to `submitted`; the released score stays until re-marked
- Student dashboard opens with "Assessments due" (`DashboardController::dueAssessments`, next five by due date): submitted green with a check, otherwise blue → amber within 7 days → red within 48 hours. The app's Home "Coming up" uses the same rule (`deadlineTone`)

### Student Groups & Group Workspace

- `StudentGroupSet` → `StudentGroup` → `StudentGroupMember` — lecturer creates group sets per course, manual or `arrange-random`. Assessments can bind to a `student_group_set_id` for group grading
- **Workspace** (`/workspace`, `Tenant\Workspace\` controllers): student-facing collaborative group space — chat (`StudentGroupPost`), files/folders (`StudentGroupFile`/`StudentGroupFolder`), meeting minutes (`GroupMinute`), tasks (`GroupTask`), peer voting (`GroupVote`/`GroupVoteRound`), member swap requests (`GroupSwapRequest`), and sleeping-partner reports (`GroupSleepingPartnerReport`)

### Live Session Hub & Whiteboards

- **Live Hub** (`/live`, `StudentSessionController`): students join active-learning sessions by code, respond to polls/questions live, and review afterward. Complements the quiz `QuizSession` real-time flow
- **Whiteboards** (`/whiteboards`, `WhiteboardController`): per-course collaborative whiteboard; scene persisted as JSON in `Whiteboard.scene_data`, saved via PUT `.../scene`

### Performance & Portfolio

- **Performance** (`/performance` lecturer, `/my-performance` student): `PerformanceAggregatorService` rolls up marks/attendance/assessment data into dashboards. AI suggestions (Pro) via `GeneratePerformanceSuggestions` job + `PerformanceAiService`, producing `PerformanceAiSuggestion` records (Alpine polls `ai-status`). The old `/analytics` routes now redirect here
- **Portfolio** (`/portfolio`): lecturers store `PortfolioPhoto` evidence per course (compliance/teaching-portfolio documentation). Web and the mobile API (`Api\V1\Lecturer\PortfolioController`, contract in `docs/mobile-api/lecturer.md` → Teaching portfolio) share `App\Services\PortfolioService`: storing (public `media` disk, 600 px EXIF-upright thumbnail), the week derived from the semester start when none is given, filling section/week/category/time from an `attendance_session_id` (photos taken in class), the week-by-week `timeline()` and the dompdf portfolio (`tenant/portfolio/pdf.blade.php`, thumbnails embedded as data URIs, times in the institution's timezone). Each lecturer sees only their own photos

### Role Switching (multi-role users)

- Distinct from admin impersonation: a user holding multiple roles in one tenant (e.g. lecturer + coordinator) switches active view via `RoleSwitchController` (`/switch-role`). Chosen role stored in `session('tenant_{id}_role')`; verified against active `tenant_users` rows. `super_admin` may switch to any role

### MCP Server (Lectura as an MCP endpoint)

- The app **exposes** its own MCP server at `POST /mcp` (`McpController` → `App\Services\Mcp\McpServer`), giving MCP clients file/database/Artisan access to the project. Protocol version `2024-11-05`, Bearer-token auth, no CSRF
- Full OAuth 2.0 flow for MCP clients via `McpOAuthController`: RFC 9728/8414 discovery at `/.well-known/oauth-*`, plus `/authorize`, `/oauth/token`, `/oauth/register` (dynamic client registration)

### Console Commands

- `php artisan quizzes:award-full-marks {course} [--quiz=*] [--dry-run] [--force]` — awards full marks to enrolled students for a course's quizzes. Note: CLI has no bound tenant, so it uses `withoutGlobalScopes()` to bypass `BelongsToTenant` — replicate this pattern in any new command touching tenant-scoped models

### Exports

- Excel exports via `maatwebsite/excel` in `app/Exports/` (e.g. `CourseAttendanceExport` with summary + detail sheets). Notifications in `app/Notifications/` cover assessment/assignment/attendance/feedback events

## Conventions

### Code Style
- PSR-12 with `declare(strict_types=1)` in all PHP files
- Models use `BelongsToTenant` trait for tenant-scoped tables
- Controllers use Form Requests for validation (`{Action}{Model}Request`)
- Policies for authorization on all resource controllers
- Activity logging via `spatie/laravel-activitylog` on key models

### Naming
- Models: singular PascalCase (`Course`, `CourseTopic`, `ActiveLearningPlan`)
- Controllers: `{Model}Controller` (tenant controllers in `Tenant\` namespace, sub-features in `Tenant\{Feature}\`)
- Jobs: verb-based (`GenerateActiveLearningPlan`, `ArrangeGroupsWithAi`, `GeneratePerformanceSuggestions`)
- Events: past-tense (`QuizResponseReceived`)
- Route names: `tenant.{resource}.{action}` (e.g., `tenant.active-learning.index`, `tenant.active-learning.activities.store`)
- Translation files: `snake_case` module name (e.g., `active_learning.php`)

### Database
- `snake_case` for table/column names
- JSON columns for flexible/nested data
- Soft deletes where records may need recovery
- Foreign keys with appropriate ON DELETE actions

### Translations
- All user-facing strings use `__('module.key')` pattern
- Languages: `en` (English), `ms` (Bahasa Melayu)

### Testing
- PHPUnit with SQLite in-memory (`:memory:`)
- Feature tests for controller actions, tenant isolation tests for scoped models
- Mock AI providers in tests — never call real AI APIs
- Queue set to `sync`, cache to `array` in test env

### Environment Variables

Key `.env` variables for external services:
```
# Google OAuth (Login)
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
GOOGLE_REDIRECT_URI=${APP_URL}/auth/google/callback

# Google Drive (Storage)
GOOGLE_DRIVE_CLIENT_ID=
GOOGLE_DRIVE_CLIENT_SECRET=
GOOGLE_DRIVE_REDIRECT_URI=${APP_URL}/settings/drive/callback

# Object storage for uploads (Contabo S3)
UPLOADS_DISK=contabo
CONTABO_SPACES_KEY=
CONTABO_SPACES_SECRET=
CONTABO_SPACES_ENDPOINT=
CONTABO_SPACES_BUCKET=lectura
CONTABO_SPACES_CDN_URL=

# AI Providers
AI_DEFAULT_PROVIDER=claude
ANTHROPIC_API_KEY=
OPENAI_API_KEY=
GEMINI_API_KEY=
```
