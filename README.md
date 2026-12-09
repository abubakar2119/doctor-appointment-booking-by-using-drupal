# Doctor appointment booking (Drupal 11)

Patients browse doctors, pick a free time slot and book. Doctors confirm and
manage their own appointments (list and calendar), reception staff manage
everything. Built on Drupal 11 with one custom module, `doctor_booking`, plus a
content model that ships as configuration.

**Features**

- Doctor profiles with specialty, fee, clinic, weekly availability and time off.
- Free time slots generated from the doctor's schedule (minus past, too-soon,
  too-far-ahead, already-booked and time-off slots). Two patients can never take
  the same slot.
- Patients pick a free slot from a week list (a **Book** button per slot), and
  see and cancel their own appointments.
- Doctors see a **list**, and a **calendar** (slot list per day, week grid or
  month) of their appointments, confirm them, and edit their own profile and
  schedule.
- Appointments are private: patients see only their own, doctors only their own
  patients, reception sees all.
- Email notifications and reminders (no medical detail in any email).
- Demo data and 104 automated tests included.

**Contents**

0. [Screenshots](#screenshots)
1. [What you need](#1-what-you-need)
2. [Set up with DDEV (recommended)](#2-set-up-with-ddev-recommended)
3. [Set up without DDEV](#3-set-up-without-ddev)
4. [Log in and try it](#4-log-in-and-try-it)
5. [Everyday commands](#5-everyday-commands)
6. [Troubleshooting](#6-troubleshooting)
7. [What each user sees](#7-what-each-user-sees)
8. [How it works](#8-how-it-works)
9. [Tests and code style](#9-tests-and-code-style)
10. [Before going to production](#10-before-going-to-production)
11. [Not built yet](#11-not-built-yet)

---

## Screenshots

Taken from a local install with the demo data (your dates will differ).

**Patient: find a doctor** (`/doctors`)

![Doctor list with name and specialty filters and a Book appointment button](docs/screenshots/doctors.png)

**Patient: pick a free time slot** (`/doctor/1/book`). Every upcoming slot of the
week is listed day by day: free ones have a **Book** button, taken ones say
*No Slots Available* (who took them is never shown). *Previous* / *Next* move
between weeks, within the booking window.

![Booking page: a heading per day, a Time and Slots Available table, Book buttons on free slots and No Slots Available on taken ones](docs/screenshots/book.png)

**Patient: confirm** (`/doctor/1/book?date=2026-12-14&time=10:00`). Clicking
*Book* opens a short confirmation with the chosen time and an optional reason.
Nothing is booked until the patient confirms.

![Confirmation step showing the doctor, the chosen time, clinic and fee, a reason field and the Book appointment button](docs/screenshots/book-confirm.png)

**Patient: my appointments** (`/my-appointments`)

![List of the patient's own appointments with status and a Details link; upcoming ones also have Cancel, completed ones do not](docs/screenshots/my-appointments.png)

**Doctor: dashboard list** (`/doctor-dashboard`)

![Doctor dashboard list of upcoming appointments with a status filter and Confirm/update links](docs/screenshots/dashboard-list.png)

**Doctor: calendar, slot list** (`/doctor-calendar`, the default view). One
table per day with every slot: free ones are blue, booked ones show the patient
and open the appointment.

![Calendar slot list: a heading per day, a Time and Slots Available table, blue Free buttons and coloured Open buttons for booked slots](docs/screenshots/calendar-list.png)

**Doctor: week calendar** (`/doctor-calendar?mode=week`). White is working hours,
grey is closed, each coloured block is an appointment (pending, confirmed,
completed, no-show).

![Week calendar with working hours, closed hours and coloured appointment blocks](docs/screenshots/calendar-week.png)

**Doctor: month calendar** (`/doctor-calendar?mode=month`)

![Month calendar with appointment chips per day and a "+3 more" link on a busy day](docs/screenshots/calendar-month.png)

---

## 1. What you need

**Option A: DDEV (recommended, works the same on Linux, macOS and Windows/WSL2)**

- [Git](https://git-scm.com/downloads)
- A Docker provider: Docker Desktop, Docker Engine, OrbStack, Colima or Rancher Desktop
- [DDEV](https://ddev.readthedocs.io/en/stable/users/install/) (tested with v1.25)
- A few GB of free disk space and a working internet connection for the first install

DDEV brings its own PHP 8.3, MariaDB, web server and mail catcher, so you do not
install any of those yourself.

**Option B: your own PHP**

- Git and [Composer 2](https://getcomposer.org/download/)
- PHP 8.3 or newer with these extensions: `gd`, `dom`, `xml`, `mbstring`, `curl`,
  `zip`, and `pdo_sqlite` (or `pdo_mysql` if you prefer MySQL/MariaDB)

---

## 2. Set up with DDEV (recommended)

Run these commands in a terminal, one block at a time.

**Step 1. Get the code**

```bash
git clone https://github.com/abubakar2119/doctor-appointment-booking-by-using-drupal.git
cd doctor-appointment-booking-by-using-drupal
```

(The same code is on GitLab: `https://gitlab.com/abubakar2119/doctor-appointment-booking-by-using-drupal`.)

**Step 2. Start DDEV**

```bash
ddev start
```

The first start downloads Docker images and takes a few minutes. DDEV may ask for
your computer password once: it adds `doctor-booking.ddev.site` to your hosts
file. If it cannot, see [Troubleshooting](#6-troubleshooting).

**Step 3. Install the PHP packages (Drupal, Drush, Paragraphs, ...)**

```bash
ddev composer install
```

**Step 4. Install Drupal.** Choose your own admin password (replace
`choose-a-password`):

```bash
ddev drush site:install standard \
  --account-name=admin --account-pass='choose-a-password' \
  --site-name="Doctor Booking" -y
```

**Step 5. Tell Drupal where to export configuration.** `settings.php` is not in
git because it contains your site's secret salt, so this one line is added by
hand (it makes `drush cex` write into the folder that is in git):

```bash
chmod u+w web/sites/default/settings.php
cat >> web/sites/default/settings.php <<'EOF'

$settings['config_sync_directory'] = '../config/sync';
EOF
```

**Step 6. Turn on the booking module.** This creates the content types, fields,
roles, views and default settings:

```bash
ddev drush en doctor_booking -y
```

**Step 7. Add demo data (optional but recommended).** Creates 2 doctors, 2
patients, 1 receptionist and about 25 appointments around today:

```bash
ddev drush php:script scripts/seed_demo.php
```

To choose the demo password instead of the default `demo-password` (it only
applies to accounts the script creates, so use it on the first run):

```bash
ddev exec "DEMO_PASSWORD='my-demo-password' drush php:script scripts/seed_demo.php"
```

**Step 8. Rebuild caches and open the site**

```bash
ddev drush cr
ddev launch
```

The site is at **https://doctor-booking.ddev.site** (use `http://` if your
browser complains about the certificate). Emails the site sends are caught by
Mailpit, never really delivered: open it with `ddev mailpit`
(https://doctor-booking.ddev.site:8026).

Now go to [Log in and try it](#4-log-in-and-try-it).

---

## 3. Set up without DDEV

Use this if you have PHP 8.3+ and Composer on your own machine. It uses a
single-file SQLite database (`booking.sqlite`, created in the project folder,
outside the web folder and ignored by git), so you need no database server.
Run the commands from the project folder (only the last two lines happen in `web`).

```bash
git clone https://github.com/abubakar2119/doctor-appointment-booking-by-using-drupal.git
cd doctor-appointment-booking-by-using-drupal

composer install

vendor/bin/drush site:install standard \
  --db-url="sqlite://localhost/$PWD/booking.sqlite" \
  --account-name=admin --account-pass='choose-a-password' \
  --site-name="Doctor Booking" -y

chmod u+w web/sites/default/settings.php
cat >> web/sites/default/settings.php <<'EOF'

$settings['config_sync_directory'] = '../config/sync';

// Local only: keep outgoing email in memory instead of trying to send it
// (a plain PHP setup has no mail server, so every booking would log an error).
$config['system.mail']['interface']['default'] = 'test_mail_collector';
EOF

vendor/bin/drush en doctor_booking -y
vendor/bin/drush php:script scripts/seed_demo.php
vendor/bin/drush cr

cd web
php -S 127.0.0.1:8080 .ht.router.php
```

The server must be started from inside the `web` folder (Drupal finds its
modules relative to it). Leave it running and open **http://127.0.0.1:8080**.
Stop it with `Ctrl+C`; start it again later with the same two lines.

In this setup use `vendor/bin/drush ...` wherever the rest of this README says
`ddev drush ...`.

To use MySQL/MariaDB instead of SQLite, replace the `--db-url` value with
`mysql://USER:PASSWORD@127.0.0.1/DATABASE` and create that empty database first.

---

## 4. Log in and try it

Log in at `/user/login`.

| User | Password | Role |
|---|---|---|
| `admin` | the password you chose in step 4 | Administrator |
| `dr_ayesha` | `demo-password` | Doctor (Cardiology, 30-minute slots) |
| `dr_bilal` | `demo-password` | Doctor (Dentistry, 20-minute slots) |
| `reception` | `demo-password` | Receptionist |
| `patient_sara` | `demo-password` | Patient |
| `patient_omar` | `demo-password` | Patient |

(The demo password is `demo-password` unless you set `DEMO_PASSWORD`. These
accounts are for local testing only.)

A good 5-minute tour:

1. **As a patient** (`patient_sara`): open `/doctors`, click *Book appointment* on
   Dr. Ayesha Khan, click *Book* on a free slot, add an optional reason and
   confirm. See it under `/my-appointments`, where you can also cancel it.
2. **As the doctor** (`dr_ayesha`): open `/doctor-dashboard` and confirm the new
   request. Open the **Calendar** tab (`/doctor-calendar`): it lists every slot of
   the week day by day (free slots in blue, booked ones with the patient). The
   *Week* and *Month* buttons switch to the time grid and the month overview.
   Click *Open* (or an appointment block) to edit an appointment.
   Open `/my-doctor-profile` to change your availability or add time off.
3. **Check privacy**: as `patient_omar` you cannot see Sara's appointments; as
   `dr_bilal` you cannot see Dr. Ayesha's patients; a patient opening
   `/doctor-calendar` gets "Access denied".
4. **As reception** (`reception`): manage any doctor or appointment at
   `/admin/content`.
5. **As admin**: change booking rules at `/admin/config/services/doctor-booking`
   (booking window, minimum notice, cancel cut-off, reminders, auto-confirm).
6. **Emails**: open Mailpit (`ddev mailpit`) to see the notifications.

---

## 5. Everyday commands

With DDEV (without DDEV, replace `ddev drush` with `vendor/bin/drush`):

| What | Command |
|---|---|
| Start / stop the site | `ddev start` / `ddev stop` |
| Open the site / mail catcher | `ddev launch` / `ddev mailpit` |
| Clear caches | `ddev drush cr` |
| Log in as someone without a password (one-time link) | `ddev drush uli --name=dr_ayesha` |
| Reset a user's password | `ddev drush user:password admin 'new-password'` |
| Run cron (sends reminders) | `ddev drush cron` |
| Export configuration to `config/sync` | `ddev drush cex -y` |
| Get new code and update the site | `git pull && ddev composer install && ddev drush updb -y && ddev drush cr` |
| Run the tests | see [Tests and code style](#9-tests-and-code-style) |

**Start over with an empty site:** run the step 4 install command again (`-y`
wipes the database), then `ddev drush en doctor_booking -y` and the seed command.
`settings.php` stays as it is, so step 5 does not need repeating.

**About `config/sync`:** it holds the author's configuration export. Do not run
`drush config:import` on a freshly installed site (the site IDs differ and
Drupal refuses). The module's own configuration is installed by step 6.

---

## 6. Troubleshooting

**`ddev start` asks for a password, or the browser says the site cannot be found.**
DDEV needs to map `doctor-booking.ddev.site` to your computer. Run the command
DDEV prints, normally:
`sudo ddev hostname doctor-booking.ddev.site 127.0.0.1`
(on Windows, run it in an administrator terminal).

**Browser warns about the certificate.** Run `mkcert -install` once (DDEV
installs mkcert) and restart the browser, or just use `http://doctor-booking.ddev.site`.

**Port already in use.** Stop other local web servers or other DDEV projects
(`ddev poweroff`), then `ddev start` again.

**`ddev drush en doctor_booking` says the module does not exist.** `ddev composer
install` (step 3) did not finish. Run it again and watch for errors.

**The seed script says a role or content type is missing.** Run step 6
(`drush en doctor_booking`) before step 7.

**A patient sees no Book buttons.** Slots are free only when the doctor has
weekly availability for that weekday, the date is inside the booking window
(default 60 days ahead), at least the minimum notice has passed (default 2
hours), and the slot is not booked or inside a time-off period. Try another day,
or check the doctor's profile and `/admin/config/services/doctor-booking`.

**A change from `git pull` does not show up.** Run `ddev drush updb -y` and
`ddev drush cr`.

**No emails arrive.** With DDEV they never leave your computer: open
`ddev mailpit`. Without DDEV they are discarded on purpose (step 3 setting).

**Windows.** Use WSL2: install DDEV and clone the project inside the Linux
(WSL2) file system, not under `C:\`.

---

## 7. What each user sees

| Who | Page | What |
|---|---|---|
| Anyone | `/doctors` | Doctor list, filter by name and specialty, "Book appointment" |
| Anyone | `/node/ID` (a doctor) | Profile with weekly availability and a Book button |
| Patient | `/doctor/ID/book` | Week list of slots with Book buttons; `?date=YYYY-MM-DD` picks the week, `&time=HH:MM` opens the confirmation |
| Patient | `/my-appointments` | Own appointments; a Cancel link while the appointment can still be cancelled |
| Doctor | `/doctor-dashboard` | **List** tab: today's and upcoming appointments, filter by status, confirm/update |
| Doctor | `/doctor-calendar` | **Calendar** tab: slot list per day (default), week grid (working hours, time off, appointments) and month overview; `?mode=list\|week\|month&date=YYYY-MM-DD` |
| Doctor | `/my-doctor-profile` | Edit own profile, weekly availability and time off (redirects to the edit form) |
| Reception | `/node/add/doctor`, `/node/add/appointment`, `/admin/content` | Manage doctors and any appointment |
| Admin | `/admin/config/services/doctor-booking` | Booking window, notice, cancel cut-off, reminders, auto-confirm |

Visitors who register themselves automatically get the **Patient** role.
Anonymous visitors who click Book are sent to the login page first.

---

## 8. How it works

```
web/modules/custom/doctor_booking/
  config/install/        content model: Doctor + Appointment node types, Specialty
                         vocabulary, availability/time-off paragraphs, fields, form and
                         view displays, 3 roles, 3 views, default settings
  src/SlotGenerator.php  weekly schedule -> slots, minus past/too soon/too far/booked/time off
  src/BookingManager.php the ONLY writer of bookings; re-checks the slot under a per-doctor
                         lock so two patients cannot take the same slot
  src/Notifier.php       emails (no medical detail is ever put in a mail)
  src/CalendarBuilder.php  slot list, week and month data for the doctor calendar (no markup)
  src/Hook/              node grants (privacy), appointment lifecycle, mail texts
  src/Form/              booking confirmation, cancel confirmation, settings
  src/Plugin/QueueWorker reminder sender (filled by cron)
  css/, templates/       calendar look (plain CSS, no CDN or JavaScript library)
  tests/                 104 kernel tests
scripts/seed_demo.php    demo data (doctors, users, ~25 appointments around today; safe to re-run)
config/sync/             exported site configuration (see the note in section 5)
```

**Data model.** A `Doctor` node has a specialty, fee, clinic, slot length
(minutes), a login account, repeatable *Weekly availability* rows (weekday +
from/until) and *Time off* periods. An `Appointment` node links doctor and
patient with start/end, a status (`pending`, `confirmed`, `cancelled`,
`completed`, `no_show`), a short reason and doctor-only internal notes.

**Doctors editing their own profile.** The *Doctor* role has the permission
*Edit own doctor profile*. It lets a doctor update only the profile whose
"login account" field points at them, including the schedule and time-off
rows. They cannot delete it, unpublish it, or change the login account (staff
only). If a change leaves already-booked appointments outside the doctor's
availability, the save shows a warning; those appointments are never removed
automatically. Link a doctor's login to a profile on the profile's edit form
(reception/admin).

**Booking.** `/doctor/ID/book` lists the doctor's slots for one week (Monday
to Sunday) in the style of a booking calendar: a table of *Time* and *Slots
Available* per day, a **Book** button on every free slot and a grey *No Slots
Available* on taken ones. Slots that already started or lie beyond the booking
window are not listed. A Book button links to `?date=...&time=...`, the
confirmation form. The server checks the slot again when that page opens and
once more, under a per-doctor lock, when the patient confirms, so a slot that
was taken or has passed meanwhile is refused and the patient goes back to the
list. Visitors who are not logged in are sent to log in and then return to the
same slot.

**Cancelling.** A patient can cancel their own pending or confirmed appointment
until the cancel cut-off before it starts (default 2 hours); the doctor and
reception can cancel any upcoming active appointment. The *Cancel* link in
*My appointments* is a small Views field (`CancelLink`) that asks the same rule
as the cancel page (`BookingManager::canCancel()`), so completed, no-show,
past and too-late appointments have no link instead of one that is refused.

**Doctor calendar.** The *Calendar* tab next to the dashboard list shows the
logged-in doctor's own appointments. *List* (the default) is a table of time
slots per day, in the style of a booking calendar: *Slots available* is 1/1 for
a free slot and 0/1 for a booked one or one on time off. Slots that passed
without a booking are not listed, and days without slots are skipped. *Week* is
a time grid: white = working hours, grey = closed, hatched = time off, one
coloured block per appointment (pending / confirmed / completed / no-show;
cancelled ones are hidden).
*Month* lists the appointments per day and links each day to its week. Clicking
an appointment opens its edit form and returns to the same calendar view
afterwards. The calendar loads appointments with an access check, so node
grants apply to it too. Hours shown are clinic time (the site time zone).

**Privacy.** Appointments use Drupal *node grants*, so they are hidden in Views
and entity queries as well as on the node page: a patient sees only their own,
a doctor only those booked with them, staff (permission *Manage all
appointments*) all. Internal notes are visible only to the doctor and staff.
Installing the module rebuilds node access (required once, see
`doctor_booking.install`).

**Time zones.** Times are stored in UTC and shown in the site's default time
zone. Set it under *Configuration > Regional settings* before going live. The
install hook turns off per-user time zones so booked times and displayed times
always agree.

**Reminders.** `hook_cron` queues reminders for *confirmed* appointments inside
the reminder window; a queue worker sends them once. Run cron regularly
(`ddev drush cron` locally; every 5-15 minutes from the system crontab in
production).

---

## 9. Tests and code style

```bash
# All 104 tests (with DDEV)
ddev exec "SIMPLETEST_DB=mysql://db:db@db/db BROWSERTEST_OUTPUT_DIRECTORY=/tmp vendor/bin/phpunit -c web/core web/modules/custom/doctor_booking/tests"

# Coding standards (must print nothing)
ddev exec vendor/bin/phpcs --standard=Drupal,DrupalPractice --extensions=php,module,install,inc,yml web/modules/custom/doctor_booking scripts
```

Without DDEV, use a SQLite test database:

```bash
SIMPLETEST_DB=sqlite://localhost//tmp/booking-test.sqlite BROWSERTEST_OUTPUT_DIRECTORY=/tmp vendor/bin/phpunit -c web/core web/modules/custom/doctor_booking/tests
vendor/bin/phpcs --standard=Drupal,DrupalPractice --extensions=php,module,install,inc,yml web/modules/custom/doctor_booking scripts
```

The tests report two deprecation notices that come from the contributed
Paragraphs modules, not from this module. They are harmless.

---

## 10. Before going to production

- HTTPS only, real SMTP (the `symfony_mailer` module is installed but not enabled), daily backups, system cron.
- Set the correct site time zone (*Configuration > Regional settings*).
- Add CAPTCHA/honeypot on registration and booking (bots).
- Health-data rules (GDPR/HIPAA-style): consent checkbox, retention policy, encryption for sensitive fields.
- Do not run `scripts/seed_demo.php` and delete the demo accounts.
- Use strong passwords and keep `settings.php` and database dumps out of git.

---

## 11. Not built yet

- Reschedule (today: cancel and book again), recurring appointments, waiting list.
- Drag-and-drop rescheduling in the calendar, SMS/WhatsApp reminders, online payment.
- Pretty URLs (`pathauto` is installed but not configured), a themed doctor card layout.
- `eca` and `admin_toolbar` are installed via Composer but not enabled; the module does not need them.

## Licence

GPL-2.0-or-later, like Drupal itself. See `LICENSE.txt`.
