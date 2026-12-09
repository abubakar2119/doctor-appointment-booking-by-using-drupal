# Doctor appointment booking (Drupal 11)

Patients browse doctors, pick a free time slot and book. Doctors confirm and
manage their own appointments, reception staff manage everything. Built on
Drupal 11 with one custom module, `doctor_booking`, plus a content model that
ships as configuration.

## Quick start

DDEV needs to add `doctor-booking.ddev.site` to `/etc/hosts` once (this machine's
DNS does not resolve `*.ddev.site`), so the first command needs your sudo password:

```bash
sudo ddev-hostname doctor-booking.ddev.site 127.0.0.1   # once, needs sudo

ddev start
ddev composer install
ddev drush site:install standard --account-name=admin --account-pass='CHOOSE_A_PASSWORD' \
  --site-name="Doctor Booking" -y
# settings.php is not in git (it holds the site's secret salt). After the install add this line to
# web/sites/default/settings.php so config exports go to the committed folder:
#   $settings['config_sync_directory'] = '../config/sync';
ddev drush en doctor_booking -y          # content model, roles, views, settings
ddev drush php:script scripts/seed_demo.php   # optional demo doctors, users and appointments
ddev drush cex -y                        # write config to config/sync (commit it)
ddev launch
```

Demo logins (from the seed script, password `demo-password` unless you set
`DEMO_PASSWORD`): `dr_ayesha`, `dr_bilal` (doctors), `reception`,
`patient_sara`, `patient_omar`. **Local development only.**

Outgoing mail in DDEV is caught by Mailpit: `ddev mailpit`.

## What a user sees

| Who | Page | What |
|---|---|---|
| Anyone | `/doctors` | Doctor list, filter by name and specialty, "Book appointment" |
| Anyone | `/node/ID` (a doctor) | Profile with weekly availability and a Book button |
| Patient | `/doctor/ID/book` | Pick a date, free slots load via AJAX, confirm |
| Patient | `/my-appointments` | Own appointments, Cancel link |
| Doctor | `/doctor-dashboard` | **List** tab: today's and upcoming appointments, filter by status, confirm/update |
| Doctor | `/doctor-calendar` | **Calendar** tab: week grid (working hours, time off, appointments) and month overview; `?mode=week\|month&date=YYYY-MM-DD` |
| Doctor | `/my-doctor-profile` | Edit own profile, weekly availability and time off (redirects to the edit form) |
| Reception | `/node/add/doctor`, `/node/add/appointment`, `/admin/content` | Manage doctors and any appointment |
| Admin | `/admin/config/services/doctor-booking` | Booking window, notice, cancel cut-off, reminders, auto-confirm |

Visitors who register themselves automatically get the **Patient** role.
Anonymous visitors who click Book are sent to the login page first.

## How it works

```
web/modules/custom/doctor_booking/
  config/install/        content model: Doctor + Appointment node types, Specialty
                         vocabulary, availability/time-off paragraphs, fields, form and
                         view displays, 3 roles, 3 views, default settings
  src/SlotGenerator.php  weekly schedule -> slots, minus past/too soon/too far/booked/time off
  src/BookingManager.php the ONLY writer of bookings; re-checks the slot under a per-doctor
                         lock so two patients cannot take the same slot
  src/Notifier.php       emails (no medical detail is ever put in a mail)
  src/CalendarBuilder.php  week/month data for the doctor calendar (no markup)
  src/Hook/              node grants (privacy), appointment lifecycle, mail texts
  src/Form/              booking form (AJAX slots), cancel confirmation, settings
  src/Plugin/QueueWorker reminder sender (filled by cron)
  css/, templates/       calendar look (plain CSS, no CDN or JavaScript library)
  tests/                 62 kernel tests
scripts/seed_demo.php    demo data (doctors, users, ~25 appointments around today; safe to re-run)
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

**Doctor calendar.** The *Calendar* tab next to the dashboard list shows the
logged-in doctor's own appointments. *Week* is a time grid: white = working
hours, grey = closed, hatched = time off, one coloured block per appointment
(pending / confirmed / completed / no-show; cancelled ones are hidden).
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

## Tests and code style

```bash
ddev exec "SIMPLETEST_DB=mysql://db:db@db/db vendor/bin/phpunit -c web/core web/modules/custom/doctor_booking/tests"
ddev exec vendor/bin/phpcs --standard=Drupal,DrupalPractice --extensions=php,module,install,yml web/modules/custom/doctor_booking
```

(No DDEV? `SIMPLETEST_DB=sqlite://localhost//tmp/booking.sqlite vendor/bin/phpunit -c web/core ...` works too.)

## Before going to production

- HTTPS only, real SMTP (the `symfony_mailer` module is installed but not enabled), daily backups, system cron.
- Add CAPTCHA/honeypot on registration and booking (bots).
- Health-data rules (GDPR/HIPAA-style): consent checkbox, retention policy, encryption for sensitive fields.
- Do not run `scripts/seed_demo.php`.

## Not built yet (natural next steps)

- Reschedule (today: cancel and book again), recurring appointments, waiting list.
- Drag-and-drop rescheduling in the calendar, SMS/WhatsApp reminders, online payment.
- Pretty URLs (`pathauto` is installed but not configured), a themed doctor card layout.
- `eca` and `admin_toolbar` are installed via Composer but not enabled; the module does not need them.
