# Free Form Certificate

A WordPress plugin for issuing PDF certificates from forms and proving they are genuine. Around that core it covers appointment booking, room and group calendars, event attendance through participants' phones and a check-in terminal, reregistration campaigns, public-tender candidate queues, short URLs, QR codes and date-based e-mails such as birthday greetings. With the [Site PWA](https://github.com/rpgmem/site-pwa) plugin, the user dashboard also becomes an installable phone app.

Every module, certificates included, can be switched on or off. The complete reference (every token, shortcode, capability and setting) ships inside the plugin under **FFC Settings → Documentation**.

**Requires** WordPress 6.8 or later and PHP 8.3 or later · **License** AGPLv3 or later

**Try it in your browser:** [open a demo in WordPress Playground](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/rpgmem/ffcertificate/main/docs/playground/blueprint.json). It installs the latest release, fills every module with fictitious records and signs you in as the administrator. Everything runs in your browser and is gone when you close the tab.

![Certificates dashboard](docs/screenshots/01-certificates-dashboard.png)

## Certificates

Build a form, design the certificate in HTML with placeholders such as `{{name}}`, `{{auth_code}}` and `{{qr_code}}`, and place the form anywhere with a shortcode. The PDF is generated in the participant's browser. Each certificate carries an authentication code and a QR code that open its verification page, and the participant receives a one-click magic link by e-mail.

| Form builder | Certificate preview |
| --- | --- |
| ![Form builder](docs/screenshots/02-form-builder.png) | ![Certificate preview with sample data](docs/screenshots/03-certificate-preview.png) |

| Public form | Verification page |
| --- | --- |
| ![Public certificate form](docs/screenshots/05-public-form.png) | ![Certificate verification](docs/screenshots/06-certificate-verification.png) |

![Submissions](docs/screenshots/04-submissions.png)

Forms can be restricted by allowlist, denylist, single-use tickets, a date and time window or geofencing. They can also run as a scored quiz and limit how many certificates one device may issue. Every public form has a honeypot plus an ALTCHA proof-of-work challenge, which needs the site served over HTTPS.

## Scheduling

**Personal calendars** let people book a time slot with a person or a service: business hours, slot length, capacity, approval, waitlists, reminders and PDF receipts. **Audience calendars** book rooms and other shared spaces for whole groups, with conflict detection, holidays, attendance by a rotating QR self-check-in or at the check-in terminal, and a post-event certificate form each participant is invited to by e-mail.

| Booking calendar | Room calendar |
| --- | --- |
| ![Booking calendar](docs/screenshots/07-booking-calendar.png) | ![Room calendar](docs/screenshots/09-room-calendar.png) |

![Appointments](docs/screenshots/08-appointments.png)

## Event attendance

Participants check in with their phone instead of a sign-in sheet. Each person activates their phone once in the app, which binds it to their account with a key that never leaves the device; on the event day it shows a presence code, a QR code redrawn every 15 seconds and readable offline. A tablet at the entrance, the check-in terminal at `/terminal/`, reads it with its camera or a barcode reader and records the attendance. The terminal keeps working without a connection and sends its readings later, and an operator sets it up on the spot from their own QR code.

- **Certificates at the door:** a one-day form can issue its certificate the moment the participant's code is read, from their profile; anything missing is completed later through a seven-day link.
- **On-site sign-up:** people without the app scan a sign-up code the terminal draws and register on the spot.
- **Check-out:** an event or a form can require a second reading after a minimum stay or at the end of the day.
- **Run from wp-admin:** Scheduling → Terminals and Scheduling → Presence devices, with the paths, limits and camera under Settings → Check-in.
- **Hard to copy:** every terminal request is signed with a key that never leaves the tablet, so a copied token works nowhere else, and a replaced one ends the terminal.

| | |
| --- | --- |
| ![Check-in terminal](docs/screenshots/16-checkin-terminal.png) | ![Event attendance](docs/screenshots/15-event-attendance.png) |
| ![Terminals](docs/screenshots/17-terminals.png) | ![Presence devices](docs/screenshots/18-presence-devices.png) |

## The app

With [Site PWA](https://github.com/rpgmem/site-pwa) installed, the user dashboard becomes an installable app for the phone: Home with what comes next, Agenda, Presence, Certificates, Messages, Reregistration, Recruitment and Profile. The plugin's screens take the app's accent colour and corners and follow its light or dark theme, and calendars and the verification page open inside it. Operators find their terminal and check-in screens on the phone that holds their presence, once its screen lock guards the app.

<img src="docs/screenshots/19-app-presence.png" alt="The presence code in the app" width="320"> <img src="docs/screenshots/20-app-certificates.png" alt="Certificates in the app" width="320">

## Date Messages

Automatic e-mails built from a date in each person's profile, such as a birthday, sent on the day or a set number of days before. Each rule has its own audiences, subject and body, and the body can take a background image with the text in a column beside it. You can preview who would receive a rule, and the message itself, before anything is sent. An optional digest reports each run to the people you choose.

![Date message preview](docs/screenshots/10-date-message-preview.png)

## Short URLs and QR codes

A built-in short-link domain with click counts, plus a QR code generator for links, text, Wi-Fi, e-mail, phone, SMS, WhatsApp, contact cards, social profiles and calendar events. One QR design (shapes, colours, logo, frame) applies to certificates, magic links and short URLs alike.

| QR code generator | Short URLs |
| --- | --- |
| ![QR code generator](docs/screenshots/11-qr-generator.png) | ![Short URLs](docs/screenshots/12-short-urls.png) |

## More

- **User dashboard:** a front-end page where each person finds their certificates, appointments, group events, reregistrations and profile, drawn in the plugin's palette and following Dark Mode and Public Design.
- **Sign-in with a CPF or an RF:** the login and "Lost your password?", on the site and in the app, accept a CPF or an RF where they ask for a username.
- **Reregistration:** campaigns with per-audience custom fields, approval and PDF records.
- **Recruitment:** public-tender notices, candidate classification lists, convocations and a public queue.
- **Privacy:** e-mail, CPF/RF, IP addresses and other sensitive fields are encrypted at rest and start masked on screen for every viewer, administrators included; each reveal is logged.
- **Administration:** granular capabilities (hidden, view only, view and edit), an activity log, batched CSV exports, data migrations, a scheduled-tasks screen that generates the server cron line, and one e-mail layout shared by every message.
- **Dark mode:** for the plugin's admin screens and public pages, either always on or following the operating system.
- **Public design:** an optional setting that gives every public screen the site's accent and field colours, the corners of fields and cards, form width and font, and warns about hard-to-read colour pairs.

| User dashboard | Dark mode |
| --- | --- |
| ![User dashboard](docs/screenshots/14-user-dashboard.png) | ![Dark mode](docs/screenshots/13-dark-mode.png) |

## Free software, made by public servants

Free Form Certificate is developed and maintained by public servants in Brazil and distributed as [free software](https://en.wikipedia.org/wiki/Free_software) under the [GNU AGPLv3](https://www.gnu.org/licenses/agpl-3.0.html) or later. What is built with public resources should return to the public.

- **Free of charge, always.** There is no paid edition and there never will be: no locked feature, no subscription, no "pro" version.
- **Free to use, study and adapt.** Any public body, school or organisation may install, modify and redistribute it. The AGPL only asks that improvements you distribute, or offer as a network service, stay free as well.
- **Built to be replicated.** Each module can be switched on or off, so another school network or public body can adopt the same solution without depending on a vendor.
- **Accessible, and careful with personal data.** Screens follow the [WCAG](https://en.wikipedia.org/wiki/Web_Content_Accessibility_Guidelines) accessibility guidelines, offer a dark mode and work on a phone. CPF, RF and e-mail are stored encrypted, in line with Brazil's data protection law, the [LGPD](https://en.wikipedia.org/wiki/General_Personal_Data_Protection_Law).
- **Your data stays with you.** The plugin collects no usage data and shows no advertising. It runs on your own server, and its only outbound calls are the update check and the optional services you choose to enable.
- **Transparent by default.** The source code, every change and the list of known problems are public, and each change goes through automated tests before it is released.
- **Open to collaboration.** Suggestions, bug reports and contributions are welcome here.

**Our goal:** to give public institutions a reliable, accessible and secure way to issue documents, run campaigns and serve people online, at no cost and without vendor lock-in, and to show that public servants can build digital public goods of high technical quality.

## Recommended plugins

Both are free software from the same authors. The plugin works without them, and each adds a part of the experience:

- **[Site PWA](https://github.com/rpgmem/site-pwa)** turns the user dashboard into an installable phone app, which is where participants show their presence code to the check-in terminal.
- **[Total Mail Queue](https://github.com/rpgmem/total-mail-queue)** queues every e-mail the plugin sends and labels each with the feature that sent it.

## Installation

1. Download `ffcertificate-X.Y.Z.zip` from the [latest release](https://github.com/rpgmem/ffcertificate/releases/latest).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the zip and activate it.
3. Go to **Certificates → Add New Form**, build the form and copy its shortcode into a page.

Later updates arrive through the normal WordPress update screen, straight from this repository's releases, and each package is checked against its SHA-256 before it is installed.

For reliable timing of scheduled e-mails, install the server cron line shown under **FFC Settings → Scheduled Tasks**. On nginx, also see [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

## Documentation and contributing

- [CHANGELOG.md](CHANGELOG.md): what changed in each release.
- [CONTRIBUTING.md](CONTRIBUTING.md): how to set up the project, run the checks and send a change.
- [SECURITY.md](SECURITY.md): how to report a vulnerability.

Every screenshot above comes from a throwaway WordPress filled with invented people and data. `.github/scripts/screenshots/` holds the two scripts that rebuild them, `seed.php` and `capture.mjs`.

A Portuguese (Brazil) translation is included, and the plugin is ready for others under the `ffcertificate` text domain.
