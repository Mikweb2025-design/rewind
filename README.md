# Rewind

**A time machine for your Nextcloud files, with a ransomware shield.**

Pick a folder and a moment in the past, see exactly what will change, and bring the folder back. If ransomware starts encrypting
your files, Rewind notices within seconds, freezes the attacking device and lets you go back to the moment before the attack with one click.

<p align="center"><img src="docs/screenshots/2-attack.png" alt="Rewind after a ransomware attack: frozen device, incident, preview of what will be restored" width="760"></p>

| | |
| --- | --- |
| **Rewind** | A timeline with an animated dial. Drag to a moment, preview (files coming back, older versions, newer files to the trash, renames undone), press *Rewind*. Every rewind can be undone. |
| **Ransomware shield** | Watches every change: unusual volume, ransom file names (`.locked`, `.[id].lockbit`, …), ransom notes, and **encrypted content** (entropy and wrong magic bytes). On an attack it freezes the device or the account (read only), notifies the user and the admins and can send an email. |
| **Activity** | What changed, when and from which device. An attack shows up as a red spike. |
| **Decoy files** | Tripwires in every account (`!Rewind-canary (do not edit).pdf/.docx`). Ransomware encrypts everything it finds, so a single changed, renamed, deleted or encrypted decoy freezes the device at once, without waiting for volume. A decoy deleted in the web interface by the owner is only a warning and comes back immediately. Switch in the admin settings (on by default). |
| **Rewind to… in the Files app** | Right-click any file or folder, pick a moment (1 hour, 1 day, 1 week, custom date), see the preview and rewind, without leaving Files. |
| **Coverage check** | For admins: how far back a rewind can reach (version and trash retention, active apps, cron vs ajax, share of files with versions), with the recommended settings, and a weekly notification when it is not enough. |
| **occ and Dashboard widget** | `occ rewind:status`, `occ rewind:restore <user> <path> <datetime> [--dry-run]`, `occ rewind:incidents [--unfreeze <user>]`, `occ rewind:verify`, `occ rewind:lockdown <user> [--lift]`, `occ rewind:drill-attack <user>`; a Dashboard widget with shield state, last incident and last rewind. |
| **Security Center** | A 0 to 100 **security score** of the server (or of your own account) with a fix for every weak spot, a **live attack radar**, a harmless **attack drill** that tests your shield end to end, and a **lockdown** panic button. |
| **Data theft guard** | Mass downloads, bulk public links, mass sharing and wiping of trash and versions are detected too, and can freeze the device or revoke the new links. |
| **Tamper-evident journal** | Hash-chained records and sealed journal blocks (`occ rewind:verify`), a signed forensic export of every incident report, signed webhook and ntfy alerts. |
| **Admin** | Switch on/off, mode (warn only / freeze device / freeze account), thresholds, retention, alert email, accounts not watched, decoys, list of frozen accounts and incidents. |

Everything runs inside your Nextcloud: no external service, no telemetry. English, German, Italian.

### Security Center (0.4.0)

| Score and advice | Live radar during an attack | Attack drill | Lockdown | Report with integrity proof |
| --- | --- | --- | --- | --- |
| <img src="docs/screenshots/security-score.png" width="150"> | <img src="docs/screenshots/security-radar.png" width="150"> | <img src="docs/screenshots/security-drill.png" width="150"> | <img src="docs/screenshots/security-lockdown.png" width="150"> | <img src="docs/screenshots/security-report.png" width="150"> |

* **Score.** The checks and weights are in `lib/Domain/Posture.php`; a failing critical check (shield off, journal broken, lockdown) caps the score at 74.
* **Attack drill.** Only the folder `Rewind-Drill` of the account that starts it is touched, through the normal file API with its own device label, and it is deleted afterwards. In *warn only* mode the drill shows that the attack was detected but not stopped. It refuses to run while the account is frozen or has an open incident.
* **Data theft guard.** Thresholds are floors, the normal of each account is learned on top; sync clients, ranged reads, previews and the retention job are ignored. A device frozen by this guard cannot read or download either.
* **Lockdown.** Writes frozen, all other sessions and app passwords revoked, public links removed and recorded (the owner can re-create those without a password), administrators notified. Only an administrator (or `occ rewind:lockdown <user> --lift`) lifts it.
* **Integrity.** The chain secret lives in the app config; put `'rewind_chain_secret' => '...'` into `config.php` to keep it outside the database. Keep a copy of a recent anchor (`occ rewind:verify --anchor`) somewhere else: an attacker with full database access could rewrite the chain, but not the copy you hold. Journal rows older than the update are *legacy* and not covered.
* **Alerts.** Webhook receivers verify `X-Rewind-Signature` with the shared secret (HMAC-SHA256 over `timestamp + "." + body`) and reject timestamps older than 5 minutes. Private network targets need `allow_local_remote_servers` in `config.php`.

### Screenshots

| Protected, ready to rewind | Rewinding | Back in time | On a phone |
| --- | --- | --- | --- |
| <img src="docs/screenshots/1-protected.png" width="200"> | <img src="docs/screenshots/3-rewinding.png" width="200"> | <img src="docs/screenshots/4-done.png" width="200"> | <img src="docs/screenshots/5-phone.png" width="100"> |

The screenshots are the real interface (this repository's css and js) rendered in headless Chrome with demo data: `bin/make-screenshots.sh`.

## What Rewind can and cannot do

Rewind restores what Nextcloud keeps: **file versions** and the **trash bin** (core apps *Versions* and *Deleted files*, required).
If a file never had a version or was removed from the trash, that file cannot come back; the preview lists such files before you press the button.
**Rewind is not a replacement for backups.** Keep an offline backup as well.

The journal starts when you install the app. Older changes are only covered as far as versions and trash reach.

## Storage and caches

* **Local disk, NFS, SMB:** works.
* **S3 / object storage as primary storage:** works (tested with an S3 service: rewind, undo, attack detection, freeze). Versions and the trash bin live in the bucket like any other file, so a rewind of thousands of files copies objects and can take minutes; the rewind keeps running even if the browser or a proxy gives up.
* **External storage** (Files external: S3, SMB, SFTP, ...) and shared or group folders: the shield freezes writes there too. Rewind restores from versions and trash exactly as for normal files; the preview lists every item that cannot be restored.
* **Redis / APCu / no cache:** Rewind keeps all its counters in the database, so it works the same with and without Redis (tested with Redis as cache and file locking).

## Install

```bash
cd /var/www/html/custom_apps            # or your apps path
tar xzf rewind-<version>.tar.gz
chown -R www-data:www-data rewind
sudo -u www-data php occ app:enable rewind
```

Nextcloud 31 to 35, PHP 8.1+. Background jobs through cron are recommended (a safety net runs every 5 minutes).
After enabling, open **Administration settings → Rewind**. The default mode is **warn only**: use it for the first days, then switch to *freeze the attacking device*.

The app declares the `filesystem` app type, which is what lets it freeze a device before a file operation runs.

## How the shield decides

Per account and device, in a sliding window (default 5 minutes):

* volume of changes compared with what the account normally does (and a minimum, default 50),
* new ransom-style names and ransom notes,
* encrypted content: the first 4 KB of new files are checked (high entropy on plain types, missing magic bytes on jpg/pdf/zip/docx, …),
* delete-and-replace patterns.

Score ≥ 40 raises an incident (warning), score ≥ 70 freezes in *freeze* modes. Big reorganisations, first syncs of a desktop client and backup archives
(compressed but with correct magic bytes) are not treated as attacks; this is covered by the tests and by `bin/simulate-normal.py`.

## Develop and test

```bash
php tests/run.php              # domain tests: detector, signals, entropy, rewind planner
node tests/frontend/run.js     # strings in 3 languages, helpers, syntax
bin/pack.sh                    # runs the tests and builds dist/rewind-<version>.tar.gz
```

End to end on a **test instance** (never on real data):

```bash
bin/deploy-local.sh                       # copy into a local Docker Nextcloud (container nc-rewind)
python3 bin/scenario-rewind.py            # change files, rewind, compare checksums, undo, compare again
python3 bin/simulate-attack.py            # AES-encrypting ransomware over WebDAV: detect, freeze, rewind
python3 bin/simulate-normal.py            # heavy normal use: must not raise an incident
python3 bin/simulate-canary.py            # decoys: encrypted copy, overwrite, owner delete in the web interface
```

See [docs/TESTING.md](docs/TESTING.md) for what was tested, how, and what was not.

## License

AGPL-3.0-or-later.
