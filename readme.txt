=== SiteFerry – Backup, Restore & Migration ===
Contributors: xsofty, hamzarizvi
Tags: backup, migration, restore, google drive, cloud backup
Requires at least: 5.8
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 0.52.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and migrate WordPress sites. Scheduled backups to Google Drive, Dropbox, Amazon S3 or FTP, staging and one-click site moves.

== Description ==

**SiteFerry is a free WordPress backup, restore and migration plugin.** Back up your whole site in one click or on a schedule, keep copies in the cloud, and restore it, or move it to a new host or domain, in a few steps. No paid add-ons and no size limits.

= Back up =

* **One click:** "Back up now" saves the database, plugins, themes and media as one file.
* **On a schedule:** every few hours, daily, weekly or monthly, at the time you choose, with old backups cleaned up for you.
* **Told when it matters:** by email, or in a Slack or Discord channel, when a backup fails. The dashboard shows how your backups stand.
* **Before updates:** a quick backup before WordPress, a plugin or a theme updates.
* **Smaller backups:** leave out media, plugins, caches, spam or revisions, or back up only what changed since the last full backup.
* **Password protection:** AES-256 encryption for backups that leave your server.

= Store anywhere =

* **Google Drive** and **Dropbox**, connected with one click.
* **OneDrive**, personal or for work, with a Microsoft app of your own.
* **Amazon S3** and S3-compatible storage: Backblaze B2, Wasabi, Cloudflare R2, DigitalOcean Spaces, MinIO.
* **WebDAV:** Nextcloud, ownCloud, a Synology or other NAS.
* **FTP and FTPS** servers.
* Send each scheduled backup to several places, and see at a glance how safe your copies are.

= Restore with confidence =

* **Preview first:** SiteFerry checks the backup and shows what will change before anything is touched.
* **Undo:** what a restore replaces is kept on your server for 7 days, so **Undo this restore** puts your site back in seconds.
* **Restore from a link:** paste a Google Drive or Dropbox share link, or a direct link to a backup file.
* **Import from Google Drive:** sign in, pick the backup, and it comes straight to your server.
* **Partial restore:** bring back only the database, one table, one plugin, one theme or single files.
* **Automatic rollback:** if a restore fails halfway, the site is put back as it was.

= Migrate and copy =

* **Move a site** straight from one server to another with a one-time key, encrypted end to end.
* **Change domain:** addresses are replaced everywhere, serialized data included.
* **Staging:** a private copy of the site in a subfolder, to test changes safely, and bring them to the live site.
* **Languages:** English, Spanish, German and French.
* **Health check:** after a move or restore, finds old addresses, http links on https sites, permalink, email and cache problems, with one-click fixes.
* **Multisite:** back up whole networks, take one site out, or add a site to a network.
* **.wpress files:** imports and makes backups in the All-in-One WP Migration format.

= Built for developers too =

* Standard TAR backup files with SHA-256 checksums, which any TAR tool can open.
* Full WP-CLI support (`wp siteferry`) with JSON output for scripts.
* Actions and filters to extend backups. See the [developer documentation](https://github.com/ihamzarizvi/siteferry).
* Role settings to let editors or shop managers use parts of SiteFerry.

== Installation ==

1. In your dashboard, go to **Plugins → Add Plugin**, search for **SiteFerry** and click **Install Now**, then **Activate**.
2. Open **SiteFerry** in the admin menu and click **Back up now**.
3. To keep copies off your server, open the **Storage** tab and connect Google Drive, Dropbox, S3, WebDAV or FTP.
4. Open the **Automatic** tab to back up on a schedule.

== Frequently Asked Questions ==

= Is SiteFerry free? =

Yes. Every feature is included, with no paid add-ons, upsells or limits on site size.

= Is there a file size or upload limit? =

No. SiteFerry has no limit of its own on site or backup size. Uploading a backup sends it in small pieces that fit your server's upload limit, so even a backup of several gigabytes uploads without changing any server settings. Backups and transfers also run in short steps that fit within normal PHP time limits. The only real limit is free disk space: a restore needs room for the backup and its unpacked files.

= How do I restore a backup? =

On the Backups tab, click **Restore** next to the backup. SiteFerry checks it, shows what will change and asks you to confirm. What the restore replaces is kept on the server for 7 days, so the Backups tab can offer **Undo this restore** afterwards. If you also want the old site as a backup file, tick **Also save this site as a backup file first**.

= How do I move my site to a new host or domain? =

Install SiteFerry on the new site, open **Restore or move**, choose **Receive a site here** and click **Make a key**. Paste that key under **Restore or move** on the old site. The site is backed up, encrypted and sent straight to the new server. On the new site, click **Move it here**. Addresses are replaced for you.

You can also download a backup from the old site and use **Restore from a file** on the new one.

= Can I move a site from localhost to a live server? =

Yes. Make the key on the live site and paste it into SiteFerry on your local site: your computer sends the site to the live server. The other way round, from a live server to your computer, the live server cannot reach your local site, so download a backup on the live site and use **Restore from a file** locally.

= How do I schedule automatic backups? =

Open the **Automatic** tab, turn on **Back up automatically** and choose every few hours, daily, weekly or monthly, the time, and where the backups go (this server, Google Drive, Dropbox, S3, WebDAV or FTP). Set how many to keep, and SiteFerry deletes older scheduled backups for you. Nobody needs to be logged in for it to run.

= How do I back up to Google Drive or Dropbox? =

Open the **Storage** tab, open Google Drive or Dropbox and click **Sign in**. SiteFerry can only see the files and folder it makes itself, nothing else in your account. Then choose that storage under **Options**, next to **Back up now**, or on the **Automatic** tab.

= Can I restore a backup that is in Google Drive or Dropbox? =

Yes. Backups SiteFerry sent there are in the list on the Backups tab: click **Restore**. For any other backup file, open **Restore or move** and click **Import from Google Drive**: sign in with Google, pick the file, and SiteFerry downloads and checks it. Or paste its share link (shared with "Anyone with the link") under **Import from a link**.

= What happens if a backup or restore stops halfway? =

Nothing breaks. A backup, a copy to a storage or a download goes on when you close the page; open SiteFerry again to see how it is doing, or to cancel it. An interrupted upload continues where it stopped when you choose the same file again. If a restore fails after it has started changing the site, SiteFerry puts the previous database and files back automatically.

= Will a backup slow down my site? =

Visitors keep using the site normally while a backup runs: SiteFerry works in short steps, one job at a time. During a restore, the site stays live until the final switch, when visitors see WordPress's short "briefly unavailable for maintenance" message for a moment.

= Where are backups stored on my server? =

In a protected folder with a random name inside the uploads folder (`wp-content/uploads/siteferry-<random>/`). Downloads always go through a signed-in request. On nginx servers, which ignore `.htaccess`, you can add `location ~ /uploads/siteferry-[a-f0-9]+/ { deny all; }` for extra protection.

= Are my passwords and storage keys safe? =

Storage keys, passwords and tokens are encrypted before they are saved, never shown again and never included in a backup. Backups can be protected with a password (AES-256-GCM). The password of a backup you make by hand is not stored anywhere.

= What is not included in a backup? =

Caches, WordPress's update folders, other backup plugins' folders, `.git`, `node_modules`, SiteFerry itself and its own settings.

= Does it work on multisite networks? =

Yes. On a network, super admins back up the whole network. You can also take one site out of a network backup as a single site, or add a single-site backup to a network as a new site.

= Can I restore All-in-One WP Migration (.wpress) backups? =

Yes. Choose the .wpress file under **Restore from a file** and restore it like any other backup, or make a .wpress file under **Options**, next to **Back up now**. Password-protected .wpress files are not supported yet. SiteFerry is not affiliated with or endorsed by ServMask or All-in-One WP Migration, and contains none of its code; the name is used only to say which files SiteFerry can read and write.

= How do I make a staging site? =

Open **Staging (test copy)** on the **Tools** tab, choose a subfolder name and click **Create the staging copy**. The copy has its own database tables, a STAGING badge, is hidden from search engines and holds back email. Click **See what changed** to bring your changes to the live site: SiteFerry shows them first, keeps the live site's orders, comments and form entries, and makes a backup. Delete the copy from the same place when you are done.

= Can I use WP-CLI? =

Yes: `wp siteferry export`, `wp siteferry import`, `wp siteferry backups list`, `wp siteferry storage send`, `wp siteferry schedule run` and more. Run `wp help siteferry` for every command and option.

= Where can I get help or read more? =

Ask in the [support forum](https://wordpress.org/support/plugin/siteferry/). The full documentation, including the backup format, every WP-CLI option and the developer hooks, is on [GitHub](https://github.com/ihamzarizvi/siteferry).

== External services ==

SiteFerry runs on your server. It contacts another service only when you set that service up or ask for it. Nothing is sent in the background, there is no telemetry, and on a site with no storage set up SiteFerry contacts nothing.

= Amazon S3 and S3-compatible storage =

* **What and why:** cloud storage for backup copies, used only if you add an S3-compatible storage on the Storage tab: Amazon S3, or another provider such as Backblaze B2, Wasabi, Cloudflare R2 or DigitalOcean Spaces, at the endpoint you enter.
* **What is sent, and when:** when you save or test the settings, and when you (or a schedule you set) send, list, download, check or delete backups, SiteFerry sends requests signed with your access keys to that endpoint, and the backup files themselves when sending.
* **Terms and privacy:** for Amazon S3, the [AWS service terms](https://aws.amazon.com/service-terms/) and [AWS privacy notice](https://aws.amazon.com/privacy/). For another provider, its own terms and privacy policy apply.

= WebDAV servers =

* **What and why:** a server of your choice that holds backup copies, such as Nextcloud, ownCloud or a NAS, used only if you add a WebDAV storage on the Storage tab.
* **What is sent, and when:** when you save or test the settings, and when you (or a schedule you set) send, list, download, check or delete backups, SiteFerry signs in with the user name and password you entered and transfers the backup files.
* **Terms and privacy:** the server is yours or your provider's; its owner's terms and privacy policy apply.

= FTP and FTPS servers =

* **What and why:** a file server of your choice that holds backup copies, used only if you add an FTP or FTPS storage on the Storage tab.
* **What is sent, and when:** when you save or test the settings, and when you (or a schedule you set) send, list, download or delete backups, SiteFerry logs in with the user name and password you entered and transfers the backup files.
* **Terms and privacy:** the server is yours or your host's; its owner's terms and privacy policy apply.

= Google Drive =

* **What and why:** Google's cloud storage for backup copies, used only if you connect Google Drive on the Storage tab.
* **What is sent, and when:** when you connect, your browser signs in at Google (accounts.google.com) and this site exchanges the sign-in code for access tokens (oauth2.googleapis.com). When you (or a schedule you set) send, list, download or delete backups, SiteFerry uses the Drive API (www.googleapis.com) with the drive.file scope, so it only sees files it made and the folder you picked. When you click "Choose a folder in Drive" on the Storage tab, or "Choose from Google Drive" under Restore from a file, SiteFerry loads Google's picker from apis.google.com; a file you choose there is then downloaded with the Drive API. When you disconnect, the token is revoked at oauth2.googleapis.com.
* **Terms and privacy:** Google's [terms of service](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy).

= Dropbox =

* **What and why:** Dropbox's cloud storage for backup copies, used only if you connect Dropbox on the Storage tab.
* **What is sent, and when:** when you connect, your browser signs in at Dropbox (www.dropbox.com) and this site exchanges the sign-in code for access tokens (api.dropboxapi.com). When you (or a schedule you set) send, list, download or delete backups, SiteFerry uses the Dropbox API (api.dropboxapi.com, content.dropboxapi.com) with access to its own app folder only.
* **Terms and privacy:** Dropbox's [terms of service](https://www.dropbox.com/terms) and [privacy policy](https://www.dropbox.com/privacy).

= Microsoft OneDrive =

* **What and why:** Microsoft's cloud storage for backup copies, used only if you connect OneDrive on the Storage tab.
* **What is sent, and when:** when you connect, your browser signs in at Microsoft and this site exchanges the sign-in code for access tokens (login.microsoftonline.com). When you (or a schedule you set) send, list, download, check or delete backups, SiteFerry uses Microsoft Graph (graph.microsoft.com), and the upload and download addresses it gives, with access to the app's own folder only.
* **Terms and privacy:** the [Microsoft services agreement](https://www.microsoft.com/servicesagreement) and [privacy statement](https://privacy.microsoft.com/privacystatement).

= Slack and Discord =

* **What and why:** to tell you in a channel when a scheduled backup fails (or after every one, if you choose that) or a stored copy is damaged. Used only if you paste that channel's webhook address on the Automatic tab.
* **What is sent, and when:** at those times, and when you save the address (a test message), this site sends the site's name and address and one or two sentences about the backup to hooks.slack.com or discord.com.
* **Terms and privacy:** Slack's [terms](https://slack.com/terms-of-service/user) and [privacy policy](https://slack.com/trust/privacy/privacy-policy); Discord's [terms](https://discord.com/terms) and [privacy policy](https://discord.com/privacy).

= Links you paste under "Import from a link" =

* **What and why:** to download a backup you shared from somewhere else, used only when you paste a link and click "Download and check".
* **What is sent, and when:** this site requests the file at that link, nothing else and nothing about the site. A Google Drive share link is read from drive.usercontent.google.com (see Google's terms and privacy policy above); a Dropbox share link from www.dropbox.com and dl.dropboxusercontent.com (see Dropbox's above); any other link from the address you pasted, under that site's own terms. The link is not stored after the download.

= SiteFerry sign-in service (auth.xsofty.com) =

* **What and why:** a small service run by the publisher of SiteFerry at `https://auth.xsofty.com/siteferry`. It lets you connect Google Drive or Dropbox with one click, without making your own Google OAuth client or Dropbox app. It is used only if you choose "Sign in with Google" or "Sign in with Dropbox"; with your own client or app it is never contacted.
* **What is sent, and when:** while you sign in, your browser passes through it with this site's SiteFerry page address, a random state value and a PKCE challenge. For Google Drive, this site then sends it the one-time sign-in code with the PKCE verifier, and later the refresh token whenever access needs renewing; the service adds SiteFerry's app credentials and passes the request on to Google. For Dropbox, this site only asks it for the public app key. The service stores nothing, and backups never go through it.
* **Terms and privacy:** xsofty's [privacy policy](https://xsofty.com/products/siteferry/privacy-policy) and [terms and conditions](https://xsofty.com/products/siteferry/terms-and-conditions).

= Another WordPress site (moving a site) =

* Only when you paste a move key made on another site that runs SiteFerry and start the move, SiteFerry sends this site's backup, encrypted, to the address in that key. That site is chosen by you and run by you or its owner.

== Screenshots ==

1. Back up the whole site in one click and see every backup, with where each copy is stored.
2. Before a restore, SiteFerry checks the backup and shows what will change. Undo this restore puts the site back in seconds.
3. Choose what goes into a backup, and see its size and how long it takes before you start.
4. Storage: Amazon S3 and S3-compatible services, FTP/FTPS servers, Google Drive and Dropbox.
5. Automatic backups: daily, weekly or monthly, to one or more storages, with how safe the copies are.
6. Move a site straight to another server with a one-time key.
7. Staging: a private copy of the site in a subfolder, to try changes safely.
8. After a move or restore, check the site for common problems, with fixes you run with one click.

== Changelog ==

= 0.52.0 =
* **Bring a staging copy live:** see what changed in the copy first, then bring it to the live site. Orders, comments and form entries made on the live site meanwhile stay, a backup is made first, and one click undoes it. For copies made with this version or later.
* **Close the page any time:** backups, copies to a storage and moves to another server go on without it.
* **New storages:** WebDAV (Nextcloud, ownCloud, a NAS) and Microsoft OneDrive (with a Microsoft app of your own).
* **Change address** on the Tools tab: another domain, or http to https, without moving the site, with undo.
* **Automatic backups every few hours**, and messages in Slack or Discord when one fails.
* **Backup status** on the dashboard and in Site Health.
* **Reset site:** "Full wipe" also takes away plugins, themes and uploads. Backups stay, and undo brings everything back.
* **Spanish, German and French** are included (translated by machine; corrections are welcome in the support forum).
* Faster backups on slow disks.

= 0.51.0 =
* A new design, easier to find your way in: Backups, Automatic, Restore or move, Storage, Tools and History. The top of the page says in one sentence how your site stands, with a light for each place your backups are kept.
* **Import from Google Drive** in one click: sign in, pick the backup, and it comes straight to your server. Backups SiteFerry can already see in your Drive, also from your other sites, are listed ready to import.
* Much faster: the page arrives with everything on it, instead of asking the server for each part first. Backups on your storages show at once and are checked again in the background.
* Browsing a backup, comparing and restoring open on their own, with a way back; you can use the rest of the page while a restore runs.
* **Reset site** on the Tools tab: start fresh, or clean up only some parts, with a full backup first and undo for 7 days.
* Backups and downloads can be cancelled, and show their speed and the time left.

= 0.50.0 =
* Restore from a link: under **Restore from a file**, paste a Google Drive or Dropbox share link (shared with "Anyone with the link") or a direct link to a backup file. SiteFerry downloads it in resumable pieces, then shows the restore check as for an upload.
* **Choose from Google Drive**: once Google Drive is connected, pick any backup file in your Drive, also one SiteFerry did not put there.
* WP-CLI: `wp siteferry storage fetch-link <url>`.

= 0.49.0 =
* Faster restores: no full backup of the site is made first anymore. What the restore replaces (files and tables) is kept on the server for 7 days instead, and **Undo this restore** puts it back in seconds. A backup file of the site first is still one tick away.
* The clean-up after a restore runs in the background, so the restore reports done sooner.
* WP-CLI: `wp siteferry undo` (and `--discard`); `wp siteferry import --safety-backup` for a backup file first.

= 0.48.2 =
* Restores on Windows work while an editor such as VS Code has a file of the theme or a plugin open: a folder that cannot be moved as a whole (because a program is watching a folder in it) stays, and what is in it is replaced item by item.
* Only a file another program keeps open still makes a restore wait, and it now names that file.

= 0.48.1 =
* Restores on Windows: a restore no longer stops with "a file inside may be in use" because its own progress display had the active theme or a plugin open while folders were being swapped. Each folder move is also tried again for a few seconds.
* Everything the restore replaces is moved aside first, before the database or any file changes. If a program keeps a folder open (an editor, File Explorer, a terminal or a virus scan), everything goes straight back, the site stays as it was, and the restore says which folder it is waiting for and goes on by itself once it is closed (for up to 3 minutes).
* If a restore could not put everything back, it now says which folders are not back and where this site's own copy is, with a "Try again" button (also on the History tab).

= 0.48.0 =
* Clearer names: "Restore from a file", "Automatic backups", "Backup options", "Health check", "User access" and "History"; in a backup's menu "Browse files", "Copy to ..." and "Verify backup".
* Restore from a file: once the file is uploaded, SiteFerry goes straight on to check it and show what would change. Nothing changes until you confirm.
* An unfinished upload can be discarded.
* The Backups tab says in plain words how safe your automatic backups are, such as "Only on this server", with the one step that would help, instead of "3-2-1: 1 of 3".
* The SiteFerry menu has items for Backups, Automatic backups, Move a site, Storage and History, and links to a part of the page work without reloading it.
* Storage lists Google Drive and Dropbox first.
* Fixed: closing a restore check added "Cancelled" to History; History showed a temporary .tar name for .wpress backups; the keep preview said "today" for a run tomorrow; "0 plugins" and "1 copies" in some texts; "Move a site" opened on the sending side although its steps start on the new site.

= 0.47.3 =
* Uploading a backup works on hosts whose firewall (ModSecurity, Imunify360, Cloudflare and others) refused part of the file with "HTTP 403": each piece is now scrambled with a random key on the way and checked on arrival. An upload that stopped can continue where it stopped.
* A clearer message when a firewall in front of the site refuses an upload.

= 0.47.2 =
* A "Rate SiteFerry" link on the Plugins screen and in SiteFerry's footer.
* After a few backups or a first restore, SiteFerry's page asks once for a review. "Maybe later" asks again in 30 days; "Don't ask again" ends it.

= 0.47.1 =
* New plugin name on WordPress.org and a clearer description.

= 0.47.0 =
* Backups are now kept in the uploads folder. Existing backups are moved there automatically after the update.
* The emergency kit was removed. Kits made with earlier versions stop working.
* Database work during restores now goes through WordPress's database layer.

= 0.46.0 =
* New "Check the site" after a move or restore: finds old addresses, mixed content, permalink, email and cache problems, with one-click fixes.
* New WP-CLI command: `wp siteferry checklist`.

= 0.45.0 =
* Multisite: take one site out of a network backup, or add a single-site backup to a network as a new site.

[Full changelog](https://github.com/ihamzarizvi/siteferry/blob/main/changelog.txt)
