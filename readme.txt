=== DadsFam Backups ===
Contributors: dadsfam
Tags: backup, restore, database backup, migration, scheduled backup
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 2.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reliable, resumable WordPress backups — full database and files, scheduled or on-demand, with one-click restore. Honest freemium.

== Description ==

**DadsFam Backups** keeps a safety net under your WordPress site. Back up your database and files whenever you like, or set a schedule and forget about it. When something goes wrong, restore in a few clicks.

It's built for real-world hosting. Big sites usually choke other backup plugins because PHP runs out of time or memory halfway through. DadsFam Backups works in small, resumable steps instead — so a backup that's too big to finish in one go simply picks up where it left off until it's done.

= What you get (free) =

* **Full backups** — database + plugins, themes, uploads, and the rest of `wp-content`. Pick exactly what to include.
* **Resumable engine** — large sites back up in bounded chunks and never time out.
* **One-click restore** — restore the database, files, or both, right from the dashboard.
* **"What will I lose?" before every restore** — before you press the button, see in plain English what the restore removes: the orders, posts, pages, comments and customer accounts added since the backup was made, and any plugin, theme or WordPress versions it would change.
* **Safety copy and one-click undo** — just before a restore, the parts about to be replaced are backed up automatically. If the restore was not what you wanted, one click puts everything back as it was a moment before.
* **Move or clone a site by link** — create a transfer link on the old site and paste it on the new one: the backup is copied straight across, server to server, with no downloading, uploading or size limits. Click "Clone here" and the web address throughout your content and the database table prefix are adjusted for you.
* **Look inside any backup** — browse a backup folder by folder, download a single file, or put back just one file or folder instead of restoring everything. Only missing files are put back unless you choose to replace, and it can be undone for 24 hours.
* **Switching from UpdraftPlus?** — UpdraftPlus backups already on your site can be turned into DadsFam backups in one click, so your history comes with you. The UpdraftPlus files are not changed.
* **Autopilot** — the plugin looks after itself. It learns what a normal backup of your site looks like and tells you when one is not; it re-books a lost schedule, makes up a missed backup and tries a failed one again in smaller steps; and it answers questions about your backups in plain English. All of it runs on your own server — no outside service, no account, nothing sent anywhere.
* **Scheduled backups** — daily, weekly or monthly at a time you choose. No server cron setup needed; it runs through WordPress and heals its own schedule.
* **Smart retention** — automatically keep only the most recent N backups. Pin the ones you want to keep for good, and give any backup a short note such as "Before the redesign".
* **Extra database backups** — back up just the database daily in between weekly full backups, ideal for shops whose orders change all day.
* **Exclusions** — skip caches, `node_modules`, logs and anything else with simple patterns. Backups left behind by other backup plugins are spotted for you, so your archives do not fill up with old copies of other archives.
* **Faster with photos and video** — media that is already compressed is stored as it is instead of being squeezed again, which saves time on every backup.
* **Email notifications** — get told when a backup finishes or fails.
* **Activity log** — a clear history of every backup, restore and scheduled run.
* **Secure storage** — backups live in a protected folder (no public web access) and downloads are nonce + capability protected. A built-in test checks the folder really is private on your server, and tells you exactly what to send your host if it is not.
* **Status where you already look** — WordPress Site Health warns when a backup is overdue, an optional dot in the admin bar shows green, amber or red, and an optional weekly email says "All good" or exactly what needs attention.
* **Off-site copies to Google Drive or OneDrive** — connect an account in one click and every backup gets a second home. Uploads are resumable and continue in the background, so a big archive finishes even on a slow shared host.
* **Restore from the cloud** — lost the server, or deleted the local copy? Pick an off-site backup and it is pulled back onto your site, resuming by itself if the connection drops. Then restore it normally.

= Built honestly =

No nag screens, no crippled free version, no surprise server configuration. The free plugin really backs up and really restores your whole site.

= Going further with Pro =

An optional commercial add-on, DadsFam Backups Pro, adds more off-site destinations (Amazon S3 and S3-compatible, FTP/FTPS, SFTP), encrypted off-site copies, advanced schedules, a backup before every update with one-click undo, a Rescue Kit for when you cannot log in, and a long-term history of off-site backups. It is a separate plugin and is not required — Google Drive, OneDrive and cloud restore are all part of this plugin. Pro is at [plugins.dadsfam.co.za](https://plugins.dadsfam.co.za/).

= A word about PRO =

Right, let me be straight with you, because I hate being sold to as much as you do.

Everything above is free and it stays free. Backing your site up on a schedule, restoring it, cloning it to a new domain, downloading the archive, verifying every backup is not corrupt — none of those are premium features. Those are things a backup plugin should just do, and if I put them behind a paywall I would be taking the mickey.

There is a PRO add-on. It exists because I am a dad in Cape Town, and this is one of the things that puts food on the table at my house. That is the honest reason. Not "unlock your potential", not "supercharge your workflow". Just: if this plugin saved your site and you can spare it, PRO helps me keep building.

What PRO adds is for when your backups need to go further than Google Drive or OneDrive, which are free here — sending each one off to Amazon S3 or an FTP or SFTP box, encrypting those off-site copies, keeping a history of them out there, and running on a tighter schedule. It also keeps the old version before every update so a bad one can be undone in a click, and gives you a Rescue Kit for the day you cannot even log in. That is convenience and peace of mind. It is not the plugin working properly, because the plugin already works properly.

So if the free one does everything you need, brilliant. Genuinely. Use it, and I hope it saves you the afternoon nobody wants — the one where the site is gone and there is no backup. If you get to the point where off-site copies would let you sleep easier, PRO is at plugins.dadsfam.co.za.

Either way, thanks for using something I built. — Zak, DadsFam

PRO adds:

- Off-site backups to Amazon S3 and S3-compatible storage (Wasabi, Backblaze B2, DigitalOcean Spaces, MinIO)
- FTP, FTPS and SFTP destinations
- Encrypted off-site copies
- Remote retention — keep a set number of backups off-site, or a history: 7 daily, 4 weekly and 12 monthly
- More frequent, advanced backup schedules
- A copy of the old version before every plugin, theme and WordPress update, with "Undo last update"
- A Rescue Kit: a single file you upload when WordPress will not load, to restore a backup without logging in

== External services ==

Connecting Google Drive or OneDrive is optional and nothing is sent anywhere until you connect an account.

When you do, this plugin uses the DadsFam connection service at `https://connect.dadsfam.co.za` to handle the sign-in. You are sent there to approve access, and it returns a one-time code that this site swaps for an access token server-to-server, so the token never travels through your browser. The service receives the provider you chose and the address to send you back to. Terms of use and privacy policy: [dadsfam.co.za/privacy-policy](https://www.dadsfam.co.za/privacy-policy/) and [plugins.dadsfam.co.za/privacy-policy](https://plugins.dadsfam.co.za/privacy-policy/).

Once connected, your site talks directly to Google (`googleapis.com`) or Microsoft (`graph.microsoft.com`) to upload and download your backups. Nothing passes through DadsFam.

When you paste a transfer link under "Copy a backup from another site", this site downloads that backup from the site address in the link — your other site. Nothing is sent anywhere else, and nothing happens until you paste a link.

The "Are my backups private?" test under Settings → Reminders & privacy (also run weekly by Site Health) requests a harmless test file from your own site's address, to see whether the backups folder can be reached from the web. It contacts no other server.

== Installation ==

1. In your WordPress admin, go to **Plugins → Add New → Upload Plugin**.
2. Upload the `dadsfam-backups.zip` file and click **Install Now**.
3. Click **Activate**.
4. Open **DadsFam Backups** from the admin menu and create your first backup.

Your server needs the PHP **zip** extension (ZipArchive). Almost all hosts have this; if not, ask your host to enable it.

== Frequently Asked Questions ==

= Where are my backups stored? =
In `wp-content/uploads/dadsfam-backups/`, inside a folder protected from direct web access. You can also download any backup to your computer.

= Will a backup time out on a big site? =
No. The backup runs as a series of small steps and resumes itself, so size isn't a problem. Very large sites just take a few more steps.

= Is it safe to leave the page while a backup runs? =
Yes. Manual backups continue while the tab is open; scheduled backups run entirely in the background.

= Can I restore to a different domain or different table prefix? =
Yes. The easiest way is a transfer link: on the old site, go to Backups → "Move this site" and create a link; on the new site, paste it under "Copy a backup from another site". You can also upload the .zip under Import, or drop it into the backups folder and click Scan. Then click **Clone here**. The old web address is changed to the new one throughout your content, and a different database table prefix is handled for you. This is part of the free plugin.

= What happens if a restore goes wrong, or is not what I wanted? =
Unless you untick it, a safety copy of everything the restore is about to replace is taken first. Afterwards, a "Put things back" button restores that safety copy, returning the site to how it was just before. The newest two safety copies are kept; they are not uploaded off-site and do not count towards your retention number.

= Can I get back just one file or folder? =
Yes. Click the folder icon next to a backup on the Backups screen to look inside it. Download any single file, or click "Put back" on a file or folder. By default only files that are missing are put back; you can choose to replace the current versions too. Either way there is an Undo button for 24 hours. Server settings files, wp-config.php and this plugin itself are never overwritten this way — download them instead.

= I used UpdraftPlus before. Can I use those backups? =
Yes. If UpdraftPlus backups are in wp-content/updraft, the Backups screen lists them with a Convert button. Each one becomes a normal DadsFam backup you can restore, browse or move to another site. Encrypted UpdraftPlus backups and multisite backups cannot be converted. To bring in UpdraftPlus backups from another server, upload their files into wp-content/updraft first.

= Are my backups private? =
The backups folder is protected on Apache, LiteSpeed and IIS servers. Nginx ignores that protection, so the plugin tests it for real: Settings → "Are my backups private?" places a harmless test file, tries to download it the way a stranger would, and deletes it. If it can be downloaded, you get the exact rule to send your host.

= Is Autopilot "AI"? Does it send my data anywhere? =
Nothing leaves your server, and there is no ChatGPT or other language model in it. Autopilot is arithmetic and a fixed list of repairs: it keeps a few figures about each backup (time taken, size, file and database-row counts), works out what is normal for your site, and compares each new backup with that. Its answers are written from those figures; your question is matched to the subjects it knows by its words, and when it is not sure it says so. The Autopilot screen has a "How it works" section that spells all of this out, a switch for each part, and a button that makes it forget everything it has learned.

= What will Autopilot change by itself? =
Only a short list, and each item is logged: it books a schedule that has lost its booking, starts a scheduled backup that has still not run a few hours after it was due, clears leftover working files from interrupted backups, and tries a failed backup once more (switching to gentle mode first when the server ran out of memory or time). It never deletes a backup and never restores anything. Turn "Put things right by itself" off and it only reports.

= Does restore overwrite my site? =
Yes — that's the point of a restore. Always take a fresh backup first, and ideally test restores on a staging copy before running them on a live site. By default `wp-config.php` is never overwritten.

= Do I need to set up a server cron job? =
No. Scheduling uses WordPress's own cron and self-heals if it ever goes missing.

== Screenshots ==

1. Open it and you know where you stand. One sentence tells you whether your site is covered, when the last backup ran and where it is being kept — no numbers to interpret, no jargon.
2. It walks you through setting up. Three steps to a properly covered site, ticking themselves off as you go, and the panel disappears for good once you are done.
3. Where your backups are, at a glance. This server and every off-site destination: what each one holds, how recent it is and what it is doing right now, updated as it happens.
4. Watch it work, line by line. A live window onto what the server is actually doing: tables dumped, files added, bytes uploaded. Free, not an add-on.
5. When something goes wrong, it tells you what to do. Four things that actually happen — a broken update, a hack, hosting that vanished, something deleted by mistake — each with the exact steps.
6. Google Drive and OneDrive built in and free. One click to connect, every backup gets a second home, and you can pull one straight back down even if the original server is gone.

== Credits ==

* Fonts: Sora and Manrope, both under the SIL Open Font License 1.1. They are bundled in `assets/fonts/` and are never loaded from another website.
* Icons: Lucide, under the ISC License, drawn by the plugin's own style sheet.

== Changelog ==

= 2.1.1 =
* **Fixed: Autopilot quoting an out-of-date backup time.** "Normal" is the middle value of the last 30 backups, which is right for a site that carries on as it was. But when backups change pace for good — an update makes them much quicker, or a site moves to a faster or a slower server — Autopilot went on quoting the old time until half of those 30 were new ones: about a week on a twice-daily schedule. On one site it said "about 7 minutes" for backups that had been taking 45 seconds for four days. Now, once five backups in a row have run at the new pace, the time it quotes comes from the backups since the change, and it says so: "Backups got quicker — since 22 November a backup here takes about 46 seconds. Before that it took about 10 minutes."
* Two things that followed from the stale figure are fixed with it. A slow backup is judged against today's pace, not last month's. And the "fastest time of day" line no longer sets old slow backups beside new quick ones, which could make it name an hour for no good reason.
* A site that is simply getting a little slower each day is not treated as a change of pace, and neither is one freak run.
* Size, file and database-row counts are deliberately left as they were: a backup that comes out smaller than usual is never quietly accepted as the new normal.
* **Fixed: S3-compatible storage was called "Amazon S3".** If your S3 storage is not Amazon's — Wasabi, Backblaze, MinIO, your host's own — Autopilot, the Home screen, the support report and the backup email now call it "S3 storage". Amazon's own is still "Amazon S3".

= 2.1.0 =
* **New: Autopilot — the plugin looking after itself.** It runs on your own server: no outside service, no account, no key, and no language model. It does four things, each with its own switch under Help & tools → Autopilot.
* **It learns your site.** After each backup it keeps a few figures — how long it took, how big it was, how many files and database rows — and works out what is normal here. A site that already has backups is known from the first minute, from the history the plugin has kept all along.
* **It notices.** A backup that comes out a quarter smaller than usual, or with far fewer files or database rows, is flagged on the Home screen — often the first sign that something on the site was deleted or broke. It also says when the server will run out of room at the rate the site is growing, when a destination has stopped taking copies, and when one has become much slower than it used to be.
* **It puts right what it safely can.** Once an hour it looks the plugin over. A schedule that has lost its booking is booked again. A scheduled backup that has still not run a few hours after it was due is made up — the site's own scheduler is always given the first go. Leftovers from interrupted work are cleared. A backup that failed for lack of memory or time is tried once more, in smaller steps. It never deletes a backup and never restores anything. Every repair is written to the activity log, and one that fails twice running is handed to you instead of being tried again.
* **It answers questions.** "When was my last backup?", "Why did it fail?", "How do I restore?" — typed in plain English on the Home screen and answered from this site's own figures. When it is not sure what you mean it says so and offers choices; it does not guess. The thumbs under an answer teach it how you ask, on this site only.
* **Keeping itself up to date** is WordPress's own switch for this plugin, now also on the Autopilot screen. It is off unless you turn it on.
* "How it works — no magic" on the Autopilot screen says exactly what each part does.
* **Lighter, quicker screens.** The Backups screens kept the processor busy even while nothing was happening, which made them feel heavy — worst on older computers and laptops on battery. Same look, a fraction of the work: in our tests an idle Backups screen went from keeping a whole processor core busy to under a tenth of one (about a third on the Home screen while its ring turns), and scrolling no longer drops frames. After a minute and a half with no mouse or keyboard the decoration rests altogether.
* **Screens open sooner.** Resting the mouse on a section starts loading it before the click, in browsers that support it. Opening animations are half as long.
* For developers: new abilities `get-insights`, `run-self-check` and `ask`; new actions `dadsfam_backups_backup_failed` and `dadsfam_backups_offsite_trouble`; new filter `dadsfam_backups_autopilot_checks`.

= 2.0.2 =
* New screenshots on the plugin's WordPress.org page, showing the 2.0 screens. Nothing changes in the plugin itself: 2.0.2 is 2.0.1 with a new version number, so there is nothing to do after updating.

= 2.0.1 =
* **Off-site copies that arrive on a bad day.** When a storage server went quiet for a minute — or the network between your site and it did — a copy could be given up on within minutes. This release goes through that whole path. The backup itself was never at risk; getting it off the server was.
* **A destination that fails is tried again by itself:** after 2 minutes, then 10, then 30 — four tries in all. Before, the tries could be used up half a minute apart. And when one destination failed while another took the backup in the same run, that was called a success and the one that failed was never tried again.
* **What has arrived is never sent twice.** A new try carries on from where the last one stopped, and a destination that already holds the backup is skipped.
* **"Send a backup off-site now" sends only what is missing.** Each destination is asked what it holds first. Before, everything went everywhere again — and because every destination was started from its first byte on each slice of work, a large backup sent by hand could stop with "not making progress" and never arrive at all.
* **One upload at a time, always.** A storage server can sit on a reply for longer than the upload lock used to last; a second upload then started alongside the first, and one failure was counted twice. The lock is now kept alive for as long as the upload is, and a worker that has been replaced records nothing.
* **Google Drive and OneDrive:** an upload interrupted part-way is picked up from what the provider already holds, not sent again from the start. OneDrive: a fragment the service already has is no longer treated as an error.
* **Stop means stop.** Stopping an upload ends it within a few seconds, and no longer leaves "Could not read the backup file" errors in the log afterwards.
* While an upload is waiting for its next try the Off-site screen says when that is, and stops asking the server several times a second for the whole wait. The Home screen says so too.
* When an upload is given up on, its encrypted working copy — as large as the backup — is removed at once instead of the next day.

= 2.0.0 =
* **A complete redesign.** Eleven tabs in two rows are now six sections — Home, Backups, Off-site, Schedule, Settings, Help & tools — each named for what you go there to do. Nothing has been removed and every setting is exactly as you left it. Old links and bookmarks still open the right place.
* **A new look, in dark and in light.** Every screen has been redrawn from the first pixel: deep-navy glass, new type, new icons, lit buttons, progress bars that show their percentage as they move, and a live console that reads like one. The switch at the top of the screen changes to a light version and back; each person's choice is remembered.
* **On a phone it behaves like an app.** The menu sits along the bottom of the screen where your thumb is, and the Back Up Now button is on the first screen without scrolling.
* The words beside a switch now work the switch too, so there is more to aim at.
* The new fonts (Sora, Manrope) and icons (Lucide) are inside the plugin. Nothing is loaded from another website, and the plugin's style sheets load on its own screens only.
* **Home answers one question: is my site safe?** One status panel, one big button, and a new "Where your backups are" panel showing this server and every off-site destination: what each holds, how recent the newest one is, and a live progress bar while a copy is going up. The status, the figures and that panel are all painted from one snapshot and refresh themselves every few seconds, so they can no longer disagree with each other.
* **Every backup on one screen.** The ones on this server and the ones kept off-site are both on the Backups screen, where you restore, download, look inside or bring one back.
* **One Save button.** It appears at the bottom of the screen the moment you change something, and saves everything on the page.
* **Settings in four plain groups:** What to back up, Emails, Speed & server, Reminders & privacy.
* **Questions and results belong to the page.** Confirmations and messages appear in the plugin's own dialogs instead of the browser's grey pop-ups.
* **New: Health check** (Help & tools). Every test the plugin runs on itself, in one list, with what to do about anything that is not right.
* **Much faster backups that ask far less of your server.** The backup file is now written once, start to finish, instead of being rewritten every time a step ended. On our 850 MB test site a full backup went from 70 seconds to 12 and the disk writes behind it from 12.8 GB to 0.8 GB, and a backup no longer needs twice its own size in free space while it is being made. The result is still an ordinary zip, and it is checked before it is filed with the same library a restore reads it with. If that check ever fails on a server, the backup is built again the previous way and that server stays on it.
* **The database is read in key order**, so the last batch of a huge table costs the same as the first — it used to get slower with every batch — and batch sizes tune themselves to the size of the rows.
* **Scheduled backups finish in one go.** Run from a real server cron, a backup now carries on to the end in a single run instead of doing 25 seconds of work and waiting for the next run. Inside a web request it asks the site to call itself straight away for the next step, and still falls back to WordPress's own scheduler where a host blocks that.
* **Nothing added to your visitors' page loads.** With no backup running, every page view on the site used to cost four extra database queries (seven with Pro — over a fifth of a simple page's total), and three of them got past an object cache as well. It now costs none. A backup that is under way is still noticed and moved along by page views exactly as before; a server cron or WP-CLI run always checks for real.
* **New: Speed & server.** Automatic (recommended), Gentle (shorter bursts, a pause when the server is busy, low priority when run from a server cron) or Custom (your own step sizes). A site whose step sizes had been changed by hand keeps them, on Custom.
* Fixed: BIT columns in the database were written in a way that restored as different values. They now restore exactly.
* Fixed: a table of very large rows could produce one database statement bigger than some servers accept on restore. Statements are now capped at about 1 MB.
* Fixed: when two requests picked up the same scheduled backup at the same moment, one could put back a scheduled event the other had just run.
* Fixed: when two requests asked for the same scheduled backup in the very same instant, both could be told it had started. One backup was still made, but the activity log named a second one that never finished. Starting a backup is now claimed under a lock, so only one request starts it and the other helps it along.
* Fixed: after the plugin had been deleted and installed again, the toolbar said "No backup yet" while the Home screen listed the backups that had been kept. The toolbar now goes by the newest of them.
* While a backup runs, the progress bar and the line above it keep moving between steps, in step with the live activity window, instead of waiting for each step to end.
* The off-site list on the Backups screen ("Kept off-site") now goes and looks when nothing is remembered about your destinations, instead of saying "No backups found" for the first minutes after an upload. Its dates are shown on your site's clock, like every other date in the plugin.
* When local copies are removed once they are safely off-site, the empty list on the Backups screen says so, and points to "Kept off-site".
* On LiteSpeed servers a backup that the site carries on by calling itself now lets go of the connection the same way WordPress's own scheduler does.
* The live status stops asking after a few misses when a page is left open by someone who has been signed out.
* "Space on your server" no longer counts or clears the working folder's own guard file, a restore's lock, or the record of a restore that has just finished.
* Messages and emails name the new screens (Help & tools → Activity, Home, Off-site) instead of tabs that no longer exist, and the WP-CLI help shows the real command (`wp dadsfam-backups backup`).
* Deleting the plugin now also removes its off-site settings — including the saved Google Drive and OneDrive connections — and the records of its upload queue. They used to be left in the database. Your backup files are still kept, as before. The same goes for its short-lived records and for each person's choice of the dark or light look.
* Every sentence on screen is now translatable, including the ones the page scripts say.
* Developers: add-ons place their cards in a section with the new `dadsfam_backups_offsite_*`, `dadsfam_backups_schedule_cards`, `dadsfam_backups_settings_views` and `dadsfam_backups_help_views` hooks. New filters: `dadsfam_backups_stream_archiver`, `dadsfam_backups_zip_level`, `dadsfam_backups_drive_budget`, `dadsfam_backups_drive_chain`, `dadsfam_backups_tab_sections`.
* Works with DadsFam Backups Pro 1.9.2 as it is. Pro 2.0 moves its own screens into the new sections.

= 1.15.8 =
* Safety: when you copy a site from another address, the restore no longer offers to overwrite wp-config.php, and leaves it alone even if asked. That file holds the other site's database login, so the copy would quietly start running on the other site's live database. Restoring a site's own backup still offers it.
* Includes everything in 1.15.7. Updating from 1.15.6 or older? Read that entry: it fixes incomplete database backups on bigger sites and restores or clones that stopped halfway.

= 1.15.7 =
* **Important — bigger sites: the database part of a backup could be incomplete.** When a site's database took more than one step to copy, each new step trimmed the database file back to an out-of-date size, so only the last step's share of the database was kept. Small sites, whose database is copied in one step, were not affected. Every backup now checks that its database holds every table and ends properly before it is called finished; one that does not is reported as failed instead of being kept as a good backup. **After updating, let each site make a fresh backup.**
* Fixed: restoring or cloning a site could stop halfway with "Restore stalled", leaving the site half put back. Partway through, a restore replaces the site's users, which signed you out, and it kept its progress in the very database it was replacing. Its progress now lives in its own file, and the browser that pressed Restore carries a one-time key that sees the job through to the end.
* The settings and user tables are now put back in one go and made to work on this site straight away, so the site is never left unusable between two steps, and a setting saved by a visitor at the wrong moment can no longer knock out a batch of restored rows.
* New safety check: before anything is replaced, a restore reads the backup's database from start to end. If it is incomplete, the restore stops with nothing on your site changed and tells you so, instead of replacing your database with part of one.
* When a restore or clone finishes, the page cache (DadsFam Cache and other common caching plugins) is cleared so visitors see the restored site straight away, and the site's scheduled tasks wait until the restore is done. If the restore signed you out, the screen now says so and takes you to the login page.
* Cloning from a site whose table prefix is wp_ no longer renames WordPress settings that merely begin with "wp_" (such as the privacy policy page), and DadsFam Backups stays switched on through a restore even when the backup came from a site that did not use it.
* Nothing to set up. How and when backups run is unchanged.

= 1.15.6 =
* Fixed: a backup that had worked, and had already gone off-site, could be reported as failed a few minutes later — with a "Backup FAILED" email to match. A request that had been running for a while was still holding an out-of-date copy of the backup's progress and tried to finish it a second time; by then the copy on this server had been removed as planned, so the check failed. Every step now reads the backup's progress from the database at the moment it acts, and a backup that has finished can never be finished twice.
* Fixed: the safeguard that lets only one request work on a backup at a time could let a second one in, because the standard WordPress call it was built on does not actually turn a second caller away. The database now decides who goes, so two requests can never work on the same backup at once. The same fix applies to the safeguard that stops two uploads of the same backup running together.
* Fixed: while a finished backup was being sent off-site, the plugin still showed it as "Finalising archive — verifying integrity… 97%", and a problem during the upload could mark the finished backup as failed and send both the "completed" and the "FAILED" email. The backup is now saved as complete before the upload starts. A problem after that is written to the activity log and never changes the backup's result.
* Fixed: the activity log could lose lines, sometimes most of a backup's, when a long request wrote to it at the same time as another. That is why the log could appear to start in the middle of a backup.
* Fixed: a backup that finished while another request was working through the off-site queue could drop out of that queue and never be uploaded.
* Nothing to set up, and nothing changes in how or when backups run.
* For developers: dadsfam_backups_backup_complete and dadsfam_backups_safety_complete now fire after the backup has been saved as complete, and once per backup, however many requests reach the end of it.

= 1.15.5 =
* Fixed: an AI assistant asking for your backup history, the activity log or the list of backups was only ever given one entry, however many it asked for, so it could not tell how often your backups run. It now gets what it asks for (20 at a time unless it asks for more) and is told how many there are in all.
* Fixed: the activity log said "an off-site upload looked stalled, restarting it" a second after a backup was queued to go off-site, when nothing was wrong. A backup that has only just been queued now gets a few minutes to start before anything calls it stalled. An upload that really does stall is still restarted, exactly as before.
* Clearer: when another rule decides what is kept — such as the “Keep a history” option in the add-on — the “How many to keep here” box on Google Drive and OneDrive is greyed out with a note saying what is kept instead. The same goes for “Keep this many recent backups” when that rule covers this server too. Before, the box looked as if it was in charge when it was not. Your number is kept for when the rule is switched off.
* For AI assistants: the destination list says when a destination's number is not being used and what decides instead, changing that number says so, and pruning a destination reports the rule it applied instead of claiming it kept "the newest N".
* Fixed: the health check told AI assistants "there are no backups stored on this server" as if it were a problem, on sites set to delete each backup from the server once it is safely off-site. That empty folder is the plan, so it is no longer reported as a problem, as long as the newest backup did reach off-site storage.

= 1.15.4 =
* Code tidy-up from the WordPress.org Plugin Check, with no change to how the plugin works: notes for translators on every message that has a placeholder, error messages escaped where they are created, table names escaped in the database export and restore queries, and a few standard WordPress names marked as intentional.
* The changelog on WordPress.org now shows the 1.15 releases. The complete history, back to 1.0, is in changelog.txt inside the plugin.

= 1.15.3 =
* Fixed: a backup converted from UpdraftPlus showed "0 DB rows" in the list, which read as an empty database. Its database is there; UpdraftPlus does not record how many rows it holds, so the count is now left out instead, and the row says it was converted from UpdraftPlus.
* Fixed: an UpdraftPlus backup that had already been converted still offered "Convert", and a second click made another full-size copy. It now shows "Converted", and converting the same backup twice is refused. Delete the converted copy if you ever want to convert it again.

= 1.15.2 =
* Fixed: on a laptop-height screen the restore window could run off the top and bottom of the screen, hiding its title and the Restore and Cancel buttons. Windows now scroll when they are taller than the screen, and their buttons stay in view while you scroll. The same applies to the window for looking inside a backup.

= 1.15.1 =
* Fixed: off-site copies now count database-only backups separately from full backups, as this server already does. With a database-only schedule running more often than full backups, the off-site "keep this many" setting could remove the only full backup from Google Drive or OneDrive.
* The readme now lists the outside services this plugin talks to in its own "External services" section.
* For developers: one retention planner now decides what to remove, here and off-site, and exposes the `dadsfam_backups_retention_plan` filter.

= 1.15.0 =
* **New: move a site by link.** On the old site, Backups → "Move this site" creates a transfer link for any backup (it works for 6 hours to 7 days, and can be switched off at any time). On the new site, paste it under "Copy a backup from another site" and the backup is copied straight across, server to server, in pieces that carry on if the page is closed or the connection drops. Then click "Clone here" as usual. No downloading to your computer, no uploading, no upload size limits.
* **New: look inside a backup.** The folder icon next to each backup opens it folder by folder. Download any single file, or put back just one file or folder instead of restoring the whole site. By default only missing files are put back; you can choose to replace the current versions too, and either way it can be undone for 24 hours. The same files a full restore protects (server settings files, wp-config.php and this plugin) are never overwritten this way.
* **New: convert UpdraftPlus backups.** UpdraftPlus backups in wp-content/updraft are listed on the Backups tab with a Convert button that turns each one into a normal DadsFam backup — restore it, browse it, or move it to another site. The UpdraftPlus files are never changed or deleted.
* For AI assistants: a new ability to look inside a backup. Putting files back and restoring stay with the person.

= Earlier versions =
The full history, back to 1.0, is in changelog.txt, which comes with the plugin.

== Upgrade Notice ==

= 2.1.1 =
Autopilot now quotes the right backup time as soon as backups get quicker or slower for good, and calls S3-compatible storage by its right name.

= 2.1.0 =
New: Autopilot learns what a normal backup of your site looks like, flags one that is not, repairs a short list of faults by itself and answers questions — all on your own server. Screens are much lighter and quicker.

= 2.0.2 =
Same plugin as 2.0.1 — this release only brings the screenshots on WordPress.org up to date. Coming from 2.0.0 or older, update: off-site uploads now ride out a slow or unreachable storage server.

= 2.0.1 =
Off-site uploads now ride out a slow or unreachable storage server: tries are spaced, a failed destination is tried again by itself, nothing is sent twice. Recommended for every site that keeps copies off-site.

= 2.0.0 =
A complete redesign — six clear sections instead of eleven tabs — and a backup engine that is several times faster and far lighter on your server. Nothing removed, settings untouched, old links still work.

= 1.15.8 =
Safety: a copy of another site can no longer take over that site's wp-config.php. Also contains the important 1.15.7 fixes — update, then let every site make a fresh backup.

= 1.15.7 =
Important fix: on bigger sites the database part of a backup could be incomplete, and a restore or clone could stop halfway. Update, then let every site make a fresh backup.

= 1.15.6 =
Stops false "Backup FAILED" emails for backups that worked, stops the activity log losing lines, and makes sure only one request ever works on a backup, or on an upload, at a time. Nothing changes in how or when backups run.

= 1.15.5 =
Fixes AI assistants only ever seeing one backup, log line or history entry, and a false "looked stalled" line in the log. Retention boxes that another rule overrides are now greyed out and say why. Nothing changes in how backups run.

= 1.15.4 =
A tidy-up for the WordPress.org Plugin Check. Nothing changes in how the plugin works. Includes all the fixes from 1.15.1 to 1.15.3.

= 1.15.3 =
Converted UpdraftPlus backups no longer show "0 DB rows", and the same UpdraftPlus backup can no longer be converted twice by accident. Includes the fixes from 1.15.1 and 1.15.2.

= 1.15.2 =
Fixes the restore window running off the screen on smaller displays, which could hide its buttons. Includes the off-site retention fix from 1.15.1.

= 1.15.1 =
Off-site copies now keep full backups and database-only backups separately, so frequent database backups can never push the last full backup out of your cloud storage. Recommended.

= 1.15.0 =
Move a site by pasting a link, look inside a backup to download or put back a single file, and convert UpdraftPlus backups. Nothing runs until you use it. Pro 1.8.0 pairs with this.

= 1.14.0 =
See what a restore will remove before running it, a safety copy with one-click undo, pinned and labelled backups, extra database-only backups and a backups-folder privacy test. Existing sites keep their settings. Pro 1.8.0 pairs with this.

= 1.13.2 =
Fixes the storage check that AI assistants use reporting zero off-site backups when the remembered list had lapsed. The Dashboard was always right. Pro 1.8.0 pairs with this.

= 1.13.1 =
Same as 1.13.0 (the clean-up fix, interrupted-backup detection and the Space on your server card) with the Dashboard figures memoised so the card costs nothing to draw. Pro 1.8.0 pairs with either.

= 1.13.0 =
Fixes the clean-up button that kept reporting 0 files / 0 B, finds and clears interrupted backups that were invisible before, and adds a Dashboard card showing exactly what the plugin is using on your server. Update Pro to 1.8.0 alongside this.

= 1.12.1 =
Fixes a bug where a single backup could send the "backup completed" email several times over, and run its retention sweep more than once, on sites where cron runs frequently. Recommended for everyone.

= 1.12.0 =
Assistants can now change off-site settings (retention, folders, which destinations are used), never credentials. Also adds on-demand retention, retrying stalled uploads, and exporting the configuration to set up another site the same way.

= 1.11.0 =
Restoring now lets you choose whether to rewrite the old site's web address in the database. It stays ticked by default, so restores and clones behave exactly as before unless you say otherwise.

= 1.10.8 =
Makes the uploader adapt its piece size to your connection, shows speed and time remaining while it runs, and hardens resumed uploads against a piece landing in the wrong place.

= 1.10.7 =
Important if you use encrypted off-site backups. Uploading a .zip.enc file was refused outright — it now imports and unlocks automatically. Also fixes housekeeping never running on sites with off-site storage switched off.

= 1.10.6 =
The dashboard now catches up on its own when a backup and its off-site upload have finished, instead of waiting for you to reload the page. Recommended for everyone on 1.10.5.

= 1.10.5 =
Important if you send backups off-site. Fixes the dashboard telling you your site was not backed up when in fact everything was safely in your cloud storage, brings back the upload progress bar, and makes Back Up Now visibly do something without a page reload.

= 1.10.4 =
Screenshots on the plugin page. No code changed since 1.10.3 — nothing to do if you are already on it.

= 1.10.3 =
A rebuilt Dashboard with a guided setup and a plain-English recovery plan, the live activity console, and a Support tab. Fixes "0 backups stored" showing when your copies were safely in Google Drive or OneDrive. Pro users should update to 1.6.2 as well.

= 1.10.1 =
Paperwork only — nothing behaves differently. Documents why the off-site code needs direct network and file access, and fixes two dead links in the readme.

= 1.10.0 =
Adds thirteen more AI abilities, so an assistant connected through an MCP plugin can handle almost the whole plugin for you — schedules, storage, off-site destinations, download links and housekeeping. Restoring is still yours alone, and the destructive actions confirm first.

= 1.9.0 =
Off-site backups are now free: connect Google Drive or OneDrive in one click, and pull a backup back down from the cloud when you need it. Pro users — your existing Drive and OneDrive connections carry across untouched; update Pro to 1.6.0 alongside this.

= 1.8.3 =
Please update. An older build (1.7.0) was published by mistake and would roll your site back several releases. 1.8.3 is the current, correct code — updating puts you back on the right version. Your backups and settings are unaffected.

= 1.7.0 =
Adds AI assistant support via the WordPress Abilities API (WP 6.9+): assistants can check status, list and verify backups, start one and manage the schedule. Admin-only, and restoring is never open to assistants. Backups themselves are unchanged.

= 1.2.10 =
CRITICAL: fixes backups duplicating files and growing forever on strict hosts. Update immediately, force-stop any running backup, then back up fresh.

= 1.2.9 =
Final hardening: fingerprinting can no longer stall a backup under any circumstances — worst case it is skipped and the backup completes. Strongly recommended.

= 1.2.8 =
Stops the backup archiving entire nested subdomain/addon-domain WordPress sites inside this site's folder. Backups return to their normal size and speed.

= 1.2.7 =
CRITICAL fix over 1.2.6: stops backups double-archiving and growing forever. Update immediately, force-stop any running backup, then back up fresh.

= 1.2.6 =
Important: backups now keep running even with the dashboard closed or the browser tab in the background — any site traffic advances them automatically.

= 1.2.5 =
Fixes big backups getting stuck forever at the fingerprinting step on hosts with strict request limits — the finalise is now fully resumable with live progress.

= 1.2.4 =
Large backups no longer look frozen at the end — the finalise steps (database fold-in, verify, fingerprint) now report live progress.

= 1.2.3 =
Improves the completion email so Pro can hide a download link that would break when the local copy is auto-deleted after off-site upload. Pairs with Pro 1.3.5.

= 1.2.2 =
Moves the Pro off-site upload panel/progress bar to sit directly under the backup card. Install alongside DadsFam Backups Pro 1.2.2.

= 1.2.1 =
Fixes the file-archiving counter showing more than 100% on active sites. Cosmetic but recommended.

= 1.2.0 =
The dashboard now shows the Pro advanced schedule correctly (no more misleading "Off") and hosts the new Pro Off-site backups panel. Install together with DadsFam Backups Pro 1.1.0 if you run Pro.

= 1.1.0 =
Feature release: backup verification with checksums, WP-CLI commands (wp dfb backup / list / verify), a send-test-email button, and a dashboard health widget. Recommended for all sites.

= 1.0.15 =
New: your activity log now records download activity — who downloaded a backup, whether via the email link or the dashboard, and when links are used or expire.

= 1.0.14 =
Fixes backup-email download links that could show "expired" on the first click. Recommended if you use the email download link.

= 1.0.13 =
New: polished HTML backup emails with an optional secure download link that expires automatically (24 hours by default). Set it up under Settings → Email notifications.

= 1.0.12 =
Important fix for sites that use emoji or non-Latin text: restores now preserve those characters exactly. Also fixes a leftover flag that could block backups after a restore. Recommended for everyone.

= 1.0.0 =
First release of DadsFam Backups.
