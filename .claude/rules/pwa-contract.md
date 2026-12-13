---
paths:
  - "includes/**/*app-screen*.php"
  - "includes/shortcodes/class-ffc-app-home.php"
  - "includes/shortcodes/class-ffc-app-look.php"
  - "includes/core/class-ffc-public-design.php"
  - "includes/frontend/class-ffc-frontend.php"
  - "includes/frontend/class-ffc-device-check.php"
  - "includes/core/class-ffc-app-device.php"
  - "includes/audience/class-ffc-audience-terminal-page.php"
  - "assets/js/ffc-terminal-kiosk.js"
  - "assets/js/ffc-audience-attendance.js"
  - "includes/core/class-ffc-settings-reader.php"
  - "includes/admin/class-ffc-settings-save-handler.php"
  - "assets/js/ffc-dark-mode.js"
  - ".github/scripts/site-pwa-integration-check.php"
  - ".github/workflows/site-pwa-integration.yml"
---

# The Site PWA contract

Site PWA (`rpgmem/site-pwa`, epic #2738) turns the site into an installable app, and this plugin is its first consumer. The two meet in PHP, and both sides are defensive: a hook nobody fires does nothing, and a `class_exists()` / `is_callable()` that answers false makes the app fall back to its own defaults. So **a break on this side is silent**: no error, no failing unit test in either repository, just an app that stopped showing a screen or stopped following the site's look. This file is the contract as this side sees it; Site PWA documents its own half — every hook's arguments, the screen keys, the reserved ids and the look sources — in `docs/screens.md` there (https://github.com/rpgmem/site-pwa/blob/develop/docs/screens.md); that file is the reference for *using* the app, and this one does not copy it, so the two cannot drift. A session without the other repository reads it at that address. `SitePwaContractTest` pins this side, and it cannot see the other repository; the integration check ("Checked with both plugins running", below) runs the two together.

## What this plugin hooks into

| Hook | Kind | Consumer here |
| --- | --- | --- |
| `site_pwa_register_screens` | action, `( $screens, int $api )` | `Shortcodes\DashboardAppScreens`, `Audience\AudienceAppScreens`, `Reregistration\ProfileCompletion` (the `required` screen that asks for missing details, #2962) |
| `site_pwa_profile_line` | filter, `( string $line, WP_User $user )` | `DashboardAppScreens` |
| `site_pwa_details_screen` | filter, `( string $id, WP_User $user )` | `DashboardAppScreens` |
| `site_pwa_preference_sections` | filter, `( array $sections, WP_User $user )` | `DashboardAppScreens` (the e-mail toggles as the `ffc-email` block, `parent` `notifications`, of the app's one Notifications section, site-pwa#131) |
| `site_pwa_home` | filter, `( array $home, WP_User $user, int $api )` | `Shortcodes\AppHome`, `Recruitment\RecruitmentAppHome` (the next recruitment call as a `next` candidate, #3160) |
| `site_pwa_badge` | filter, `( array $counts, WP_User $user, int $api )` | `Shortcodes\AppBadge` (the icon counts what Home lists as something to do, under the key `ffc`, #3154) |
| `site_pwa_lock_required` | filter, `( bool $required, WP_User $user )` | `AudienceAppScreens` |
| `site_pwa_app_url` | filter, `( string $url )` | `Shortcodes\AgendaAppScreen`, `Frontend\VerificationHandler` (for the app's Certificates screen) |
| `site_pwa_post_actions` | filter, `( bool $show, WP_Post $post )` | `Frontend\Frontend` (off under the verification page, #2952) |
| `site_pwa_identity_sources` | filter, `( array $sources )` | `Shortcodes\AppLook` |
| `site_pwa_scheme_sources` | filter, `( array $sources )` | `AppLook` |
| `site_pwa_dark_root_classes` | filter, `( array $classes )` | `AppLook` |
| `site_pwa_contrast_root_classes` | filter, `( array $classes )` | `AppLook` (the app's high contrast, #3106) |
| `site_pwa_login_username_label` | filter, `( string $label )` | `UserDashboard\IdentifierLogin` (the app's sign-in names CPF and RF, #2960) |
| `site_pwa_push_types` | filter, `( array $types )` | `Core\AppPush` (the push kinds a person can switch off, #3093) |
| `site_pwa_notice_segments` | filter, `( array $sources )` | `Audience\AudienceNoticeSegments` (the active audiences as groups on App notice, a parent including its children, #3107; with `details`, each group's name, colour, member count and parent for the picker, #3114) |
| `site_pwa_push` | action this plugin **fires**, `( int[] $user_ids, array $message, string $kind )` | `Core\AppPush::send()`, the one place a push leaves (#3093) |
| `site_pwa_device` | action this plugin **fires**, no arguments | `Core\AppDevice::request()`: the terminal page and the projection load Site PWA's device helpers (#3173) |
| `site_pwa_device_api` / `site_pwa_device_assets` | filters this plugin **reads** | `Core\AppDevice::available()` (the helpers' version, 0 without Site PWA) and `::assets()` (their files, which the terminal's worker keeps offline) |

**A push is sent beside an e-mail, never instead of it, and says only where to look** (#3093): the message shows on a locked screen, so it carries no name, document or detail, and its `url` opens one of the screens this plugin registers (`AppPush::SCREENS`). `AppPush::listening()` skips the lookups a send needs while Site PWA is absent. The appointment reminder reaches the app only while the person's "Appointment reminder" is on, because the scanner sends nothing past that switch; the presence-device notice is not declared, so the app always sends it. The post-event form's closing reminder (`form_closing`, #3160) is a push with no e-mail beside it, on purpose: the invitation e-mail already went out, and the reminder only nudges inside the app.

**The next booking is a candidate, never the only card** (#3102): Site PWA shows the `next` candidate whose `starts_at` is the earliest still ahead (rpgmem/site-pwa#134), so `AppHome` gives its card a `starts_at` (`AppHome::starts_at()`, the booking's wall-clock start read in the site's timezone) and `merge()` appends it with `[]` beside another plugin's card, setting it as the single card only when the place is empty, which an app from before #134 still reads.

**`$api` is the contract's version, and each consumer refuses one it does not know.** `API_VERSION` on each consumer class names the version it was written for; a register call carrying another one registers nothing. Site PWA raises `$api` only for a change that would break a consumer of the previous one, so a bump there is the signal to adapt here, never a value to mirror blindly. A screen's arguments (`label`, `render` / `url`, `icon`, `place`, `slot`, `section`, `badge`, `capability`, `position`) and the reserved ids are Site PWA's to define: read its `docs/screens.md` (address above) before adding or changing one, and give the screen a capability, because the app checks it everywhere the screen appears.

## The look: offered, not read (#2873)

This plugin offers the app its look through the three filters `AppLook` hooks: Public Design's accent and corners as an identity source, Dark Mode as a scheme source, and `ffc-dark-mode` as a class the app adds to `<html>` when it turns dark, so the screens drawn here follow it. Both sources carry the id **`ffc`, which is a stored value** — Site PWA keeps it in its settings as the source an administrator chose (`identity_source`, `color_scheme`, whose default it is) — so it never renames. The readers return Site PWA's shapes: `accent` / `radius` (cards) / `control_radius` (buttons and fields), or null while Public Design is off; `light` / `dark` / `auto`, or null for a Dark Mode value the app does not know.

Inside the app, the theme a person chose on their device (More → Appearance, rpgmem/site-pwa#62) marks `<html>` with `data-site-pwa-scheme` `dark` or `light` before the first paint; `assets/js/ffc-dark-mode.js` treats `dark` as on and `light` as off, whatever this plugin's Dark Mode says (#2883).

Site PWA reads no class of this plugin by name (rpgmem/site-pwa#49, #2877): everything it takes from this side comes through the hooks above. This side reads three names of Site PWA's, each guarded so an older or absent app falls back:
- `DashboardAppScreens::app_has_preference_sections()` asks whether `SitePwa\App\Frame::preferenceSections()` exists, so the app's Messages and Profile screens hand their notification toggles to Preferences only where Preferences can draw them (#2885).
- `CertificateCompletionLink::app_screen_url()` calls `SitePwa\App\Routes::url( 'home' )` and appends `s/certificates/`, the screen address `docs/screens.md` documents, so a certificate waiting on profile data is completed on the app's Certificates screen, whether or not a page carries its form (#2936). Without Site PWA the link is the form's page.
- `AudienceTerminalPage::app_url()` calls `SitePwa\App\Routes::url( 'home' )` too, so `<app>/terminal/` and `<app>/terminal/install/` redirect to the terminal's own addresses and Scheduling → Terminals shows the short one, beside the app's `/app/install/` (#3237). Without Site PWA the terminal keeps only `/terminal/`.
- `DeviceCheck::back_url()` asks `SitePwa\App\Frame::active()` whether the request is an app screen, and drops the device test's "Back to certificate verification" link there, since the frame's own Back returns to Preferences (#2958). Without Site PWA the link stays.

This side also calls two functions of the app's in the browser, each guarded the same way. **`window.SitePwa.busy( name, on )`** (rpgmem/site-pwa#84), which keeps the app from reloading a screen onto a new release while the screen holds it. `assets/js/ffc-presence-app.js` holds `ffc-presence` while the presence code is up, and `FFC.watchUnsentForms()` in `assets/js/ffc-core.js` holds `ffc-form` while a form inside `.ffc-shortcode` has input that was not sent. Each name is released only by its holder, and outside the app `window.SitePwa` is not defined, so nothing happens.

**`window.SitePwa.scan( { hint } )`** (rpgmem/site-pwa#231) reads a QR code through the app's camera dialog for Verify a certificate (`assets/js/ffc-app-verify.js`, #3163). The screen has no camera of its own since #3165: on a Site PWA that predates `scan()` it says the phone cannot read codes and offers Type the code, so a release of this plugin carrying it ships after Site PWA's release with `scan()`.

**The phone helpers are Site PWA's, and this plugin keeps no copy or fallback** (#3173, rpgmem/site-pwa#251). The check-in terminal reads codes through `window.SitePwa.qrReader()` and keeps the screen on through `keepAwake()`, and the projected check-in QR holds `keepAwake()` and offers `kiosk()` for Full screen, each behind `supports()`. Without Site PWA the projection draws neither, and the terminal is paused: `AppDevice::available()` is false, so its manifest and worker are not served and its page answers 503 with a notice that asks again every minute, which a paired tablet's worker never keeps as its shell. A release of this plugin carrying it ships after Site PWA 1.4.0.

**Inside the app, the device test and the copy buttons go through the app too** (#3175). `FFC.appDevice()` in `ffc-core.js` returns `window.SitePwa` where it speaks API 1 or later, null elsewhere; `FFC.copyText()` copies through its `copy()` and falls back to the browser's clipboard outside the app; the device test reads the location through `locate()`, so the app's Location switch applies. Site pages and wp-admin keep the browser's APIs: the forms' geofence and the participant check-in run in a browser tab, outside the app.

The two plugins update apart, and the integration check reports both.

## Checked with both plugins running (#2875)

`SitePwaContractTest` reads this side's source and cannot see the other repository. What crosses the boundary is checked by `.github/scripts/site-pwa-integration-check.php`. It boots a WordPress with both plugins active and asks Site PWA's own classes what this plugin gave them:
- the `$api` each consumer here speaks against the one Site PWA sends;
- the screens registered for an administrator, with none refused, More's "My details" opening the Profile screen, the Certificates screen carrying its badge of new certificates and being the address a certificate to complete opens, Verify a certificate registered under More beside it (#3156), and the Notifications section in Preferences, with the date-message toggles while Date Messages is on;
- both look sources under `ffc`, the dark root class and the high-contrast root class;
- with `--write`, Public Design and Dark Mode read back through `Identity::current()` and `Scheme::current()`, with the options restored afterwards;
- with `--write`, a certificate form open today joining the administrator's Presence list once, with its ticket and consent text, and a reading that waits on profile data reaching Site PWA's Home as a pending item that opens the Certificates screen, with no page carrying the form, the form and the reading removed afterwards.

The one script runs in three places:

| Where | Against | Mode |
| --- | --- | --- |
| `site-pwa-integration.yml` here: pull requests, `develop`, daily | Site PWA's `develop` | `--write` |
| Site PWA's `ffc-integration.yml` | this repository's `develop` | `--write` |
| Both testes deploys, after the smoke | the real site | `--read-only`, skipped where Site PWA is not active |

The workflows are not required checks: a red run can be the other repository's `develop`, which no PR here fixes. A red run is a contract that moved. Fix the side that moved, or keep the old shape working until the other side ships ("Changing any of it", below). When the contract grows, the script grows with it in the same PR.

## Changing any of it

A rename, a removed property, a new `dark_mode` value or a changed hook signature on this side ships **together with** the matching change in Site PWA, or stays backward-compatible until it does: keep the old name working, or keep accepting the old shape. Say so in the PR, link the Site PWA issue, and update `SitePwaContractTest` in the same PR — a red test there means the contract moved, not that the test is stale. The app is installed on people's phones from a release, so the two plugins can run at different versions on the same site; never assume they ship together.
