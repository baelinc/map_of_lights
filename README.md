# 🎄 Map of Lights

An interactive, mobile-friendly map of local Christmas light displays, with a secure admin panel,
public "Add your lights" form (admin approval required), strong bot protection, and a sponsor footer.

Built with plain PHP + SQLite (no database server to set up), so it runs on standard IONOS web hosting.
Map: Leaflet + OpenStreetMap data (no API keys, no fees).

---------------------------------------------------------------------
## Install on IONOS (mapoflights.onthehill.us)

1. **Create the subdomain.** IONOS > Domains & SSL > onthehill.us > Add subdomain `mapoflights`,
   and point it at a folder on your webspace (e.g. `/mapoflights`). Make sure an SSL certificate is
   assigned to the subdomain (IONOS includes a free one). If onthehill.us DNS is NOT at IONOS, add an
   A record for `mapoflights` pointing at your IONOS hosting IP.
2. **PHP version.** Hosting > PHP settings: choose PHP 8.1 or newer (7.4 is the minimum).
3. **Upload everything** in this folder (including the hidden `.htaccess` files) to that webspace folder,
   using the IONOS Webspace Explorer or SFTP.
4. **Folder permissions.** `data/` and `uploads/` must be writable by PHP (755, or 775 if needed).
5. **Run the installer.** Visit `https://mapoflights.onthehill.us/setup.php`.
   - It asks for a *setup key*. Open `data/setup_key.txt` in Webspace Explorer, copy the code, paste it.
     (This stops a stranger from claiming your site if they find the page first.)
   - Choose your admin username and a password of 10+ characters.
6. **Delete `setup.php`** from the server when it says you are done.
7. **Log in** at `https://mapoflights.onthehill.us/admin/login.php`.
8. **Optional but best: move `data/` out of the website folder.** Create a folder named `mol_data` NEXT TO your
   site folder (one level up, outside what the web can reach), move the contents of `data/` into it (before running
   setup), and the site will use it automatically. Then even a broken `.htaccess` cannot expose anything.
9. **Check the lock on the vault:** open `https://mapoflights.onthehill.us/data/` and
   `https://mapoflights.onthehill.us/includes/` in a browser. Both MUST show "403 Forbidden".
   If you can see anything, stop and contact IONOS support to enable `.htaccess` overrides.

### First things to do in Admin > Settings
- Set your **map center** (latitude/longitude of your town) and zoom.
- Set **"Email me when someone submits"** and **"Send emails from"** (use a real mailbox on your domain,
  e.g. lights@onthehill.us. IONOS may block mail from addresses that are not real mailboxes). Press
  "Send a test email".
- Add **Cloudflare Turnstile** keys (free, see below).
- Admin > **Sponsors**: edit "Christmas on the Hill": add the logo, text and website link.
- Admin > **Display types**: rename, recolor or add types (e.g. "Light Tunnel").

---------------------------------------------------------------------
## How it works

**Public page**: map with glowing category-colored pins and clustering, search, type filters,
"Also does Halloween", "Lights on now", "Free" filters, sort by nearest, detail panel with logo,
photo, hours, music radio station, parking tips, accessibility, social icons (Facebook, Instagram,
TikTok, YouTube, X, website), Google/Apple directions, share link, and a "My Tour" planner that
orders your favorite stops and opens the whole route in Google Maps. Day/night map, falling snow,
Christmas countdown, twinkling lights.

**Display types** (all editable): Static, Animated & Synced to Music, Inflatables, Projections & Lasers,
Walk-Through, Nativity & Religious, Yard Art, Mega Display, Vintage, Something Unique. Each display
can have several. A separate Halloween flag (plus notes) says whether it is Christmas-only or also does
Halloween, and there is a free-text "other holidays" field.

**Submissions**: anyone can use "Add your lights". The entry is saved as *Pending* and is invisible
until you approve it in the admin (Approve / Reject / edit first). You get an email, and submitters get
an email when approved (optional).

**Owner edit links**: when you approve a display, the owner is emailed a private link (edit.php?t=...). They can update
details, hours, logo, photo and links; their changes wait under Admin > Change requests until you approve them, and you see
a side-by-side of what changed. On any display's admin page, "Email edit link" / "Re-send edit link" creates a NEW link and
emails it to the contact address on file (old links stop working); "Turn off link" disables it. Links are stored only as hashes.

**Pop-up notices** (Admin > Pop-up notices): a message that pops up when people visit, with an emoji, title, text,
optional button link, a look (holiday/info/important/good news), a start and end date/time so it turns on and off by
itself, and a frequency (once per visit, once per day, once ever, or every load). Use Preview to see it before it goes live.

**Sponsor footer**: logo, text, link for one or more sponsors, plus the heading text
("Proudly sponsored by"). Edit any time under Admin > Sponsors.

---------------------------------------------------------------------
## Bot protection (all layers are always on)

1. Hidden honeypot fields (bots fill them, people never see them). Bots are told "success", nothing is saved.
2. A signed, time-stamped form token issued only to browsers that run the page's JavaScript.
3. Minimum fill-in time (6 seconds) and an expiry.
4. CSRF token tied to the visitor's session.
5. Captcha: **Cloudflare Turnstile** if you add keys, otherwise a built-in image captcha.
6. Rate limits per visitor (3 submissions/hour, 6/day) and a global daily cap.
7. Spam filters (link stuffing, spam words), duplicate detection, URL and social-link validation.
8. Nothing appears on the map until you approve it.

**Turnstile setup (5 minutes, free):** dash.cloudflare.com > Turnstile > Add widget > hostname
`mapoflights.onthehill.us` > copy the Site Key and Secret Key into Admin > Settings. The built-in image
captcha stops basic bots, but modern AI-driven bots can read simple distorted text, so Turnstile is
recommended.

## Admin security
- Passwords hashed (bcrypt/argon), login throttling (8 tries / 15 minutes), session ID regenerated on login,
  HttpOnly + SameSite + Secure cookies, 2-hour idle timeout, CSRF on every form.
- All database access uses prepared statements; all output is escaped; uploads are re-encoded with GD
  (strips hidden payloads/metadata) with random filenames, and scripts cannot run from `uploads/`.
- The database file has a random name and lives in `data/`, which is blocked from the web.
- Security headers + a Content-Security-Policy are sent on every page.

---------------------------------------------------------------------
## New in this update

- **Nightly backups** – Admin > Backups. A zip of the database, settings and photos is made automatically on a schedule you choose (daily, weekly or monthly, at a set hour; you pick how many to keep). Download from there, and **restore** with one button (or by uploading a backup file, which also lets you move the site to a new server). Restore asks for your password, makes a safety copy of the current site first, and signs you out afterward. Also download one now and then and keep it off the server.
- **Link previews** – sharing the site or a single display (`/?d=ID`) on Facebook/text shows the display's photo and name.
- **Yearly renewal** – Admin > Yearly renewal emails owners ("are you decorating again?"), reminds after 5 days, and can hide displays nobody confirmed. Hidden ones come back when the owner confirms.
- **Better My Tour** – routes are optimised, show total miles, split into Google Maps parts of 10 stops, and can be shared by link.
- **Yard sign** – every display has a printable sign with a QR code (`sign.php?d=ID`, linked from the owner page and admin).
- **People's Choice** – visitors can ❤️ displays (one per display per connection per season). Admin > People's Choice shows the leaderboard; switch voting off in the same page.
- **More photos + video** – up to 3 extra photos and a YouTube/Facebook video link per display; owner changes wait for approval.
- **Remote Falcon & PulseMesh** – animated shows can add their Remote Falcon and/or PulseMesh link (public form, owner page, admin). Visitors get a "Pick the songs" button (Remote Falcon) and a "Listen on your phone" button (PulseMesh) on the display; clicks are counted in Analytics.
- **Two-step login and users** – Admin > Security & users. Turn on authenticator-app login (with recovery codes), change your password, and add **moderators** (approve/reject/hide displays, review changes, read messages only).
- **Maintenance mode** – Admin > Settings (top). Visitors see a "Be right back" page with your message while you work; you stay logged in and can still see the site.
- **Service area** – Admin > Service area. Pick the counties/parishes you accept (any state, several states if you like; the real boundaries are built in), and/or draw a shape on the map; an address is accepted if it is in either. The county is looked up with the free FCC service when someone submits; addresses outside it are not accepted (or are accepted but flagged for you, your choice), and the visitor sees your message. The notice can also sit at the top of the "Add your lights" form, the wording is yours to edit, there is an address tester, and everything can be switched off completely. The address is looked up by the server, so a dragged pin can't sneak a display in.
- **Updates from GitHub** – Admin > Updates. Checks the repository (set under "Update source") for a newer version and installs it with one button. It makes a full backup first, never touches your data, photos, settings, `config.local.php`, `.htaccess` or `setup.php`, checks that every PHP file loads on your server before writing anything, and can be undone. Files you added yourself are left alone, and files deleted from the repo are not deleted from your site. Note: updating runs code from the repository, so only point it at one you trust. GitHub allows a limited number of unauthenticated checks per hour from one server; a private repository needs an access token.
- **Logo & icon** – Admin > Settings (top). Upload a site logo for the top bar (optionally hiding the title text beside it) and an icon. The icon is turned into every size needed for the browser tab, phone home screen and installed app. Remove either to go back to the defaults.
- **Install as an app** – phones show "Install this as an app" in the footer. The map and last-seen displays also open with no signal. You can also add an "Install the app" button to any pop-up notice (Admin > Pop-up notices, tick the box); it only appears on phones that can install it.

Upgrading: upload over the existing files (leave `data/` and `uploads/` alone). The database upgrades itself on the first visit.

## Updating later
Upload `mapoflights-UPDATE.zip` over the site (choose "overwrite"). It contains no `data/`, `uploads/` or `setup.php`,
so your displays, sponsors, notices and images are never touched. New database tables are added automatically.

## Maintenance
- **Backups:** Admin > Settings > Download database backup (do this weekly during the season). Logos are in `uploads/`.
- **Starting a new season:** edit/hide displays, or update dates. Entries stay until you delete them.
- **Moving hosts:** copy the whole folder (including `data/` and `uploads/`).

## Notes on third-party services
- Map tiles: the standard OpenStreetMap tile server (no key; fine for community-scale traffic; night mode is a CSS
  filter). If traffic ever grows large, switch to a keyed provider by editing `TILES` in `assets/app.js` and `assets/admin.js`.
- Address lookup: OpenStreetMap Nominatim (light use only). Visitors can also drag the pin themselves,
  and admins can always place the pin by hand.
- Icons/fonts: Font Awesome Free and Google Fonts via CDN; Leaflet via unpkg.

## Files
```
index.php        public map page            api.php      public JSON feed (approved only)
submit.php       form endpoint + anti-bot   captcha.php   built-in image captcha
setup.php        one-time installer (delete afterwards)
admin/           login, dashboard, edit, display types, sponsors, settings, CSV export
includes/        core code (blocked from web)    data/   database (blocked from web)
uploads/         logos and photos            assets/     CSS + JavaScript
```


### After an update
Scripts and styles carry a version stamp (their file date), and the service worker always fetches the newest copy of `assets/` when online, so an update shows up on the first page load. If the county list on Admin > Service area ever shows an error instead of loading, reload with Ctrl+F5 and check that the `includes/counties` folder is on the server.

### County check without internet lookups
The county of an address is looked up with the FCC service. If your host cannot reach it, the program now falls back to the county outlines in `includes/counties`, so out-of-area addresses are still caught (outlines are simplified, so a spot within a few hundred metres of a county line can go either way).

### Messaging display owners
On the display list (envelope button) or a display's edit page, **Message owner** emails the contact address on file. It goes out from your normal "Send emails from" address, with Reply-To set to the address chosen under Settings ("Replies to messages you send to owners go to", falling back to the notification email). A greeting and sign-off are added, you can email yourself a copy, and everything sent is logged on that page. Moderators can use it too.

### Floating install tab
On phones a small "Install app" tab always floats on the right edge of the map page: one tap installs when the browser allows it, otherwise it shows the "menu, then Add to Home screen" (Android) or "Share, then Add to Home Screen" (iPhone) steps. Desktop browsers only show it when they offer install. Visitors can hide it with the x (it stays hidden for two weeks). Turn it off under Settings > Branding.

### Sharing
A **Share** button in the header opens a share panel for the whole site: Facebook, X, Threads, Bluesky, WhatsApp, text message, email, copy link, and (on phones) the phone's own share sheet. The same panel is used by each display's Share button and by "Share tour". Shares are counted in Analytics, and shared links show the site or display photo and name as a preview.

### Facebook Page posts
Admin > Facebook connects your Facebook Page. With "Post automatically" on, approving a display publishes a post (your editable text with {name}, {city}, {description}, {categories}, {site}, {url}) plus a link to the display, using the Graph API `POST /{page-id}/feed` with a Page access token. Each display is posted once automatically; a Facebook error never blocks the approval, and any display can be posted or re-posted from its edit page. Recent attempts, with errors and a Retry button, are listed on the Facebook page. Full admins only. The token is stored in your site's database and never shown again.

On Admin > Facebook, **Save and send a test post** publishes a clearly marked test post (using your latest approved display as the example) so you can check it on your Page, and **Delete test post** removes it again. A preview of the post text is shown above the log. Any approved display can also be posted by hand from its own edit page, even if it has been live for a while.

The Facebook page contains a full step-by-step setup guide (creating the app with the "Manage everything on your Page" use case, adding the permissions, getting a non-expiring Page token) and a troubleshooting list for the errors people commonly hit.

In the display list, each approved display has a Facebook button: grey = not posted yet, green with a check = already posted, red with ! = the last attempt failed (click to retry). Clicking asks for confirmation, posts, and returns to the same list. The "write a message to the owner" button uses a speech-bubble icon so it is not confused with the envelope that emails the private edit link.

### Trusted owners
On a display's admin edit page, tick **Trusted owner** and that owner's changes (made through their private edit link) go live immediately instead of waiting in the change-request queue. Trusted displays show a green check in the display list, and you get a short "already live" email. A trusted owner who changes the address to one that cannot be placed on the map still goes to review, and the service-area rules still apply. Untick the box to go back to approving each change.
