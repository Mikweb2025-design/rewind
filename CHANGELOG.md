# Changelog

## 0.4.2

* App Store listing: security screenshots renamed and fewer image fetches so the store loads them again. No functional changes.

## 0.4.1

* App Store listing: lighter screenshots so the store can fetch and show them. No functional changes.

## 0.4.0 - Security Center

* **Security score and hardening advisor** (new tab "Security"). One animated number from 0 to 100 with a grade, a 60 day history and a card per check that says what is wrong and how to fix it, some with a one-click fix (freeze mode, decoys, alert e-mail, remove stale app passwords, give links an end date, run restore drills). Administrators see the score of the server (shield mode, decoys, versions and trash, retention, restore drill age, cron, alert channels, two-factor share, stale app passwords, admin count, public links without password or expiry, open incidents, lockdowns, journal integrity); everybody else sees the score of their own account (two-factor, app passwords, public links, versions, open incidents). A daily job stores the snapshots.
* **Live attack radar** (new tab "Live radar"). A canvas radar with one ring per device and one dot per change; colour is the risk, ransom-like names and encrypted writes flash red. Updates every few seconds, pause or scrub through the last 60 minutes, click a dot to open the incident or the folder. Keyboard and screen reader friendly, respects reduced motion, works in dark mode and on a phone. Administrators can switch to every account (file names stay hidden).
* **Attack drill ("Test my shield").** A harmless ransomware attack with 12 sample files inside `/Rewind-Drill/` of your own account, written through the normal file API so the real shield reacts. It measures the time to detect and to freeze, checks that the frozen device really cannot write, rewinds, compares every restored file byte for byte, cleans up and shows a result such as "Detected in 1.8 s, frozen in 2.1 s, 12/12 files restored" with advice when something fails, a history and a printable report. Refuses to run while the account is frozen or an incident is open. `occ rewind:drill-attack <user>`.
* **Data theft guard.** Ransomware is not the only threat. Rewind now also watches for mass downloads (many files or a lot of data from one device, compared with what the account normally does; sync clients and previews are ignored), bulk new public links, mass sharing to outside recipients, and people emptying the trash bin or deleting versions to destroy recovery points (which also raises the score of a ransomware burst). Modes: warn, freeze the device (reading and downloading are blocked too) or revoke the new public links. Thresholds and per-account exclusions in the admin settings.
* **Lockdown (panic button).** One confirmed click for your own account (administrators can do it for others): all writes frozen, every app password and login session revoked except the current one, public links disabled and remembered so you can re-create them, administrators notified, an incident with a timeline entry opened. Only an administrator can lift it. `occ rewind:lockdown <user> [--lift]`.
* **Tamper-evident journal.** Every incident, freeze, rewind, lockdown and drill is a link of an HMAC hash chain, and the journal is sealed hourly in blocks. `occ rewind:verify` and the "Verify integrity" button check the chain, the stored anchors and the seals and name the first broken link. Anchors are kept in the app config and written to the Nextcloud log. Older journal rows are marked as legacy (the chain starts at the upgrade). The incident report can be exported as a signed JSON bundle and as a print-optimised page with the chain proof, for insurers and forensics.
* **Alert channels.** Besides e-mail: a signed webhook (`X-Rewind-Signature: sha256=HMAC-SHA256(secret, timestamp.body)`) and an ntfy topic, with retries and growing waits, a test button for each and an outbox view. Messages carry counts, scores and reasons, never file contents.
* Fix: restoring deleted files from `occ` or a background job failed with "not logged in" (the trash bin needs the account in the session).
* Fix: file changes made in the very request that froze a device were not journaled, so a rewind could not undo them.
* New migration (five tables, one column), new strings in English, German and Italian, new screenshots.

## 0.3.0

* **Incident report.** Every attack now has a page of its own: a minute-by-minute timeline of what happened, the affected files with the suspicious ones flagged (encrypted, ransom name, note, decoy), the key moments (first suspicious change, detection, freeze, rewind) and what was undone.
* **"Then vs now".** Pick one file and see what it looked like at the chosen moment next to what it looks like today: text files are compared line by line with a coloured diff, images side by side, everything else by fingerprint (size, entropy, file signature). Read-only, the verdict says intact, changed, gone or damaged.
* **Restore drills.** Rewind proves that a rewind would work, without changing anything: a weekly background job reads a sample of files back from their oldest kept version and a few items from the trash bin, byte by byte, and records how many came back intact. `occ rewind:drill` runs one by hand, the admin page shows the last result and warns when it is stale (older than 9 days) or a file did not match.
* New migration, new screenshots.

## 0.2.1

* **Fix: "Rewind to…" now appears in the Files app of Nextcloud 33, 34 and 35.** Since Nextcloud 33 the Files app reads its actions from a new registry (@nextcloud/files 4); the action is registered there as well as in the old one (Nextcloud 31 and 32). On 33+ it is also in the "Actions" menu of the sidebar.
* **Fix: coverage check, `occ rewind:status` and the admin page failed on Nextcloud 31** (an API that only exists since 32).
* Decoy files are written below the file system layer: placing them no longer shows up in the Activity stream ("You created !Rewind-canary…") or in the versions of the user. Rewind no longer creates the configured decoy folders (Documents, Photos) in accounts that do not have them.
* Rewinding a folder never trashes or renames the folder itself (e.g. "Documents" created at the first login), only what is inside it.
* After an unfreeze (web, admin or `occ rewind:incidents --unfreeze`) the incident stays open for a rewind or dismissal but no longer shows the account as frozen (widget and app page said "frozen").
* Removed leftover debug logging that wrote a warning to nextcloud.log for every file event.

## 0.2.0

* **Decoy files (tripwires):** `!Rewind-canary (do not edit).pdf/.docx` in the account root and the configured top-level folders. A device that changes, renames, deletes or encrypts one is frozen at once, no volume needed. A decoy deleted by the owner in the web interface is only a warning and is recreated immediately. Admin switch (on by default), background job that puts missing decoys back, decoys hidden from previews, journal and Activity.
* **"Rewind to…" in the Files app:** right-click a file or folder, pick 1 hour / 1 day / 1 week / a custom date, see the preview and rewind without leaving Files.
* **Coverage check for admins:** version and trash retention, active apps, cron vs ajax, share of files with versions, how far back a rewind can reach, recommended settings, and a weekly notification when coverage is poor.
* **occ and Dashboard widget:** `rewind:status`, `rewind:restore <user> <path> <datetime> [--dry-run]`, `rewind:incidents [--unfreeze <user>]`; a widget with shield state, last incident and last rewind.
* Decoy files are byte-stable and only written when missing or different (no version churn).

## 0.1.5

* App Store listing: screenshot links now use the `github.com/.../raw/` form so the App Store image proxy can load them.

## 0.1.4

* **Fix:** the admin switch stored its value under `enabled`, the key Nextcloud itself uses for the app state; saving it could make the whole instance answer HTTP 500. It is now stored as `protection`.
* Headings in the dark panels were painted dark by Nextcloud's global `h2/h3` colours (title and "Time machine" unreadable on live instances). Colours are pinned; the page now uses the full content width.

## 0.1.3

* Readability on Nextcloud wallpapers: activity, recent rewinds and footer now sit on solid cards; preview/hint text uses the light ink of the dark panels. Checked on light and dark backgrounds.

## 0.1.2

* Screenshots in the repository and in the App Store listing (`bin/make-screenshots.sh` renders them from the real interface).
* Dial: the time no longer sits under the hands; folder button readable in every theme.

## 0.1.1

* The shield also freezes external storage, shared and group folders (every mount below the account), not only the home storage.
* A rewind keeps running when the browser or a proxy disconnects (large rewinds on S3).
* Tested with S3 primary storage and Redis (cache and locking).

## 0.1.0

First release.

* Time machine: folder picker, timeline with activity histogram, animated dial, preview before running, undo of every rewind.
* Ransomware shield: volume, ransom names and notes, encrypted-content detection; freezes the attacking device or the account (read only).
* Incidents with one-click "go back to before the attack", notifications for user and admins, optional alert email.
* Activity feed, history of rewinds, admin page, journal retention, background safety-net job.
* English, German, Italian.
