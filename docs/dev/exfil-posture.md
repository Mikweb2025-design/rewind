# Exfil and Posture (lib/Domain, pure PHP)

Both classes have no Nextcloud dependency, no clock and no I/O. Same input, same output. Tests: `php tests/run.php Exfil`, `php tests/run.php Posture`.

## Exfil: data theft and recovery destruction

`OCA\Rewind\Domain\Exfil` works on the event stream of ONE account (group by device before calling if you want per-device signals).

```php
Exfil::baseline(array $history, array $options = []): array
Exfil::analyze(array $events, array $baseline = [], array $options = []): array   // list of signals, highest score first
Exfil::escalate(int $ransomScore, array $signals, array $options = []): array
```

### Event

```json
{"ts": 1800000000, "type": "download", "path": "/Docs/a.pdf", "bytes": 2097152,
 "count": 1, "isSync": false, "ranged": false}
```

| field | types | meaning |
|---|---|---|
| `ts` | all | unix seconds |
| `type` | all | `download`, `share_create`, `share_public_create`, `trash_empty`, `version_delete`, `file_delete` (others are ignored) |
| `path` | all | path or share target |
| `bytes` | download | bytes sent |
| `count` | all | items covered by ONE event. `download` with `count > 1` = archive (folder zip). `trash_empty`/`version_delete`/`file_delete`: how many items |
| `isSync` | download | desktop/mobile sync client (set by the caller, e.g. from the user agent): ignored |
| `ranged` | download | HTTP range read. Ranged reads up to `ranged_max_bytes` are ignored (client chunk reads) |
| `external` | share_create | recipient is outside the instance |
| `hasPassword`, `hasExpiry` | share_public_create | link protection |

Event order does not matter (sorted by `ts`, then input order).

### Baseline

`typicalDownloadsPerHour` and `typicalBytesPerHour` are the 75th percentile over the busy hours of the history (distinct files; archive files weigh `archive_weight`; sync/ranged ignored). `typicalSharesPerDay` is the 75th percentile of busy days (`share_create` + `share_public_create`). All integers, 0 when unknown. Re-learn e.g. weekly over the last 30 days, per account.

### Signal

```json
{"kind": "mass_download", "score": 76,
 "window": {"from": 1800000000, "to": 1800000799},
 "evidence": [
   {"distinctFiles": 800, "archiveFiles": 0, "bytes": 1677721600, "fileThreshold": 100, "byteThreshold": 524288000, "ratio": 8.0},
   {"samplePaths": ["/Docs/f0.pdf", "/Docs/f1.pdf"]}],
 "suggestedAction": "freeze"}
```

`kind`: `mass_download`, `bulk_public_links`, `mass_external_share`, `trash_purge`, `version_purge`, `recovery_destruction`. `suggestedAction`: `warn`, `freeze`, `revoke_links`. Only the heaviest window per kind is reported.

Score = `base + per_doubling * log2(value / threshold)`, capped at 100. So exactly at the threshold the score is the base, and every doubling adds 15. `warn` below `freeze_score` (70), `freeze` at or above. `bulk_public_links` always suggests `revoke_links`; `recovery_destruction` always `freeze`.

### Thresholds (option `key`, default)

| signal | rule | options |
|---|---|---|
| mass_download | in a sliding window of 900 s: distinct files `>= max(100, 5 x typicalDownloadsPerHour x window/3600)` AND bytes `>= 10%` of the byte threshold, OR bytes `>= max(500 MiB, 5 x typicalBytesPerHour x window/3600)` with at least 10 files. Archive files count 0.25, repeated downloads of one path count once, sync and small ranged reads are skipped | `download_window` 900, `download_min_files` 100, `download_min_bytes` 524288000, `download_multiplier` 5, `download_files_bytes_floor` 0.1, `archive_weight` 0.25, `ranged_max_bytes` 1048576, `download_base` 40 |
| bulk_public_links | weighted links in 600 s `>= max(10, 2 x typicalSharesPerDay)`. Weight 1 with password and expiry, 1.5 with one missing, 2 with neither | `links_window` 600, `links_min` 10, `links_multiplier` 2, `link_unprotected_weight` 2, `link_half_weight` 1.5, `links_base` 45 |
| mass_external_share | external `share_create` in 600 s `>= 10` | `external_window`, `external_min`, `external_base` 40 |
| trash_purge | items emptied from trash in 3600 s `>= 200` | `purge_window` 3600, `trash_min` 200, `purge_base` 55 |
| version_purge | versions deleted in 3600 s `>= 500` | `versions_min` 500, `purge_base` 55 |
| recovery_destruction | trash_purge and version_purge within one window of each other, OR one purge at `>= 3x` its threshold together with `>= 100` `file_delete` items nearby. Score = max(85, best purge score + 10) (+5 with mass delete) | `delete_min` 100, `destruction_min_score` 85 |

A user who deletes 300 files and empties the trash gets a `trash_purge` warning at most, not `recovery_destruction`.

### Escalation helper

`Exfil::escalate($ransomScore, $signals)` returns `{score, escalated, reasons}`:

- ransomware score `>= escalate_min` (20) and a `recovery_destruction` signal: score += 40% of the destruction score, at least 90 when the ransomware score already is `>= 40` (observe), at least 70 (freeze) otherwise. Reason `recovery_destruction`.
- same ransomware score and only a single purge signal: +10, reason `recovery_purge`.
- ransomware score below `escalate_min`: unchanged (destruction alone does not invent a ransomware attack, it is reported as its own signal).

### Wiring suggestions (Nextcloud events to Exfil events)

| Exfil type | Nextcloud source |
|---|---|
| `download` | `OCP\Files\Events\Node\BeforeNodeReadEvent` / `NodeReadEvent`... listener on read of a file in a user's home; for the HTTP layer take `bytes` from the response size and `ranged` from the `Range` request header, `isSync` from the user agent (`mirall`, `Nextcloud-iOS`, `Nextcloud-android`, `DAV`). A folder download (`files/ajax/download`, zip) is one event with `count` = number of files |
| `share_create` | `OCP\Share\Events\ShareCreatedEvent` (shareType user/group/email/federated; `external` = email, federated or remote) |
| `share_public_create` | same event with `IShare::TYPE_LINK`; `hasPassword` from `getPassword() !== null`, `hasExpiry` from `getExpirationDate() !== null` |
| `trash_empty` | `OCA\Files_Trashbin\Events\...` / trash `delete` and `deleteAll` hooks; `count` = items purged |
| `version_delete` | `OCA\Files_Versions\Events\VersionRestoredEvent` does not cover it: use the `Files_Versions` expire/delete hooks or the version expiry job log; `count` = versions removed |
| `file_delete` | `OCP\Files\Events\Node\NodeDeletedEvent` / `BeforeNodeDeletedEvent` |

Keep a rolling buffer (e.g. 2 hours) per account in the app's own table, call `analyze` from the same background job that runs the ransomware detector, and pass the result of `Detector::score` through `escalate`.

### Limitations

- Event quality decides everything: if the caller cannot tell sync clients from other downloads, set `isSync` false and rely on the baseline (learnt busy hours), which makes the first heavy day look suspicious.
- An attacker using a real sync client (or spoofing its user agent) or reading very slowly (below the window threshold) is not caught.
- The baseline is a percentile of history that may already contain theft; new accounts have baseline 0 and use the absolute floors only.
- Counting is per account: several accounts stealing in parallel each stay below the thresholds. Aggregate across accounts separately if needed.
- Bytes and distinct files are summed inside one window only; no cross-window memory.
- `recovery_destruction` proximity uses the windows' time span, not the actual causal link between events.
- Device grouping is the caller's job (pass one device's events at a time).

## Posture: security score

`OCA\Rewind\Domain\Posture`.

```php
Posture::assess(array $facts, string $scope = 'instance'): array   // scope: instance | user
Posture::trend(array $snapshots): array
Posture::grade(int $score): string
Posture::translationKeys(): array
```

### Facts (every key optional, null/absent = unknown = `na`)

```json
{"shieldMode": "freeze_device", "decoysEnabled": true,
 "coverage": {"versionsEnabled": true, "trashEnabled": true, "retentionDays": 30, "filesWithVersionsPct": 88},
 "lastDrill": {"ageDays": 12, "ok": true},
 "cronMode": "cron", "alertEmailSet": true, "webhookSet": false,
 "twofactorPct": 40,
 "appPasswords": [{"ageDays": 400, "lastUsedDays": null}],
 "adminCount": 2, "publicLinks": {"total": 20, "noPassword": 12, "noExpiry": 15},
 "incidentsOpen": 0, "frozenAccounts": 0, "lockdownActive": false, "journalIntegrity": "ok"}
```

`lastDrill: null` = unknown (na); `lastDrill: {"ageDays": null, "ok": false}` = never run (bad). In `user` scope pass the facts of that account (`twofactorPct` 0 or 100, `publicLinks` of the user, ...).

### Output

```json
{"score": 83, "grade": "B", "scope": "instance", "capped": false, "confidence": 0.94,
 "checks": [
  {"id": "twofactor", "status": "warn", "weight": 10, "points": 4.0,
   "title": "posture.twofactor.title",
   "detail": {"key": "posture.twofactor.detail.warn", "params": {"pct": 40}},
   "fix": {"kind": "link", "key": "twofactor", "textKey": "posture.twofactor.fix"}}]}
```

- `status`: `ok`, `warn`, `bad`, `na`. A check yields a fraction 0..1 of its weight (`points`); fraction `>= 0.9` is ok, `>= 0.4` warn, else bad (some checks set the status directly, see the table). `na` checks have `points` 0 and are left out of the denominator: `score = round(100 x sum(points) / sum(weight of non-na checks))`.
- `confidence` = weight of known checks / total weight of the scope. Show "partial" when it is low.
- `fix` is null when the check is ok. `kind`: `setting` (`key`, `value`, `textKey`: the owner can offer a one-click change), `link` (`key` = a UI target name the owner maps to a route), `manual` (`textKey` only).
- `capped`: a bad result in a critical check (`shield_mode`, `journal_integrity`, `lockdown`) limits the score to 74 (grade C at best).
- Grades: A >= 90, B >= 80, C >= 65, D >= 50, F below.

### Weights (instance total 121, user total 40)

| id | weight | scope | scoring |
|---|---|---|---|
| shield_mode | 15 | instance (critical) | freeze_account 1.0, freeze_device 0.9, warn 0.5 (warn), off 0 (bad) |
| decoys | 8 | instance | on 1, off 0 |
| versions | 10 | both | disabled 0; else `filesWithVersionsPct`/100 |
| trash | 6 | instance | on 1, off 0 |
| retention | 10 | instance | days/30 capped at 1; >=30 ok, 7-29 warn, <7 bad |
| drill | 8 | instance | failed or never 0; <=30 days 1; 31-89 days 0.6 (warn); >=90 days 0.2 (bad) |
| cron | 6 | instance | cron 1, webcron 0.8 (warn), ajax 0 |
| alert_email | 5 | instance | set 1, else 0 |
| webhook | 3 | instance | set 1, else 0.5 (warn) |
| twofactor | 10 | both | pct/100 |
| app_passwords | 6 | both | 1 - stale/total. Stale: age >= 180 d, or not used for 90 d, or never used and older than 30 d |
| admin_count | 4 | instance | <=3 1, 4-6 0.5 (warn), >6 0 |
| public_links | 8 | both | 1 - (noPassword + 0.5 x noExpiry) / (1.5 x total); no links = 1 |
| incidents_open | 6 | both | 0 -> 1, 1-2 -> 0.5 (warn), >=3 -> 0 |
| frozen_accounts | 3 | instance | 0 -> 1, else 0.5 (warn) |
| lockdown | 5 | instance (critical) | active 0, else 1 |
| journal_integrity | 8 | instance (critical when broken) | ok 1, unknown 0.5 (warn), broken 0 |

Rationale: the two things that decide whether an attack can be stopped and undone (shield, recovery coverage/retention, tested restore) carry about 60% of the weight; account hygiene (2FA, app passwords, links, admins) about 30%; operations (cron, alert channels) the rest. Constants for thresholds are on the class (`RETENTION_GOOD_DAYS`, `CAP`, ...).

### Trend

`Posture::trend($snapshots)`, snapshots `[{ts, score, checks?}]` where `checks` is the `checks` array of `assess()` or a map `id => status`:

```json
{"points": [{"ts": 100, "score": 80}], "latest": 60, "previous": 90, "delta": -30, "direction": "down",
 "min": 60, "max": 90, "avg": 76.7, "regressed": ["drill"], "improved": ["x"]}
```

`direction` is `up`/`down` when |delta| >= 2, else `flat`. `regressed`/`improved` compare the last two snapshots (ok > warn > bad). Store one snapshot per day (score + id => status map).

### Translation keys and suggested English texts

`{n}` style placeholders are the `params` of the detail. All keys also come from `Posture::translationKeys()`.

| key | English |
|---|---|
| posture.na.detail | Not enough data to judge this yet. |
| posture.shield_mode.title | Ransomware shield |
| posture.shield_mode.detail.ok | The shield freezes suspicious devices or accounts automatically (mode: {mode}). |
| posture.shield_mode.detail.warn | The shield only warns (mode: {mode}); attacks are not stopped. |
| posture.shield_mode.detail.bad | The shield is switched off. |
| posture.shield_mode.fix | Set the shield to "freeze device". |
| posture.decoys.title | Decoy files |
| posture.decoys.detail.ok | Decoy files are active and catch ransomware early. |
| posture.decoys.detail.warn | Decoy files are only partly active. |
| posture.decoys.detail.bad | Decoy files are disabled. |
| posture.decoys.fix | Enable decoy files. |
| posture.versions.title | File versions |
| posture.versions.detail.ok | Versions are on and cover {pct}% of files. |
| posture.versions.detail.warn | Versions cover only {pct}% of files. |
| posture.versions.detail.bad | Versions are off or cover almost no files. |
| posture.versions.fix | Enable versions and check coverage. |
| posture.trash.title | Trash bin |
| posture.trash.detail.ok | The trash bin is enabled. |
| posture.trash.detail.warn | The trash bin is only partly enabled. |
| posture.trash.detail.bad | The trash bin is disabled: deleted files cannot be restored. |
| posture.trash.fix | Enable the trash bin. |
| posture.retention.title | How far back you can rewind |
| posture.retention.detail.ok | Versions and trash are kept for {days} days (target {target}). |
| posture.retention.detail.warn | Only {days} days can be rewound (target {target}). |
| posture.retention.detail.bad | Only {days} days can be rewound: a weekend attack may be unrecoverable. |
| posture.retention.fix | Raise the retention to at least 30 days. |
| posture.drill.title | Restore drill |
| posture.drill.detail.ok | The last restore drill succeeded {days} days ago. |
| posture.drill.detail.warn | The last restore drill is {days} days old. |
| posture.drill.detail.bad | The restore drill failed, is very old or was never run. |
| posture.drill.fix | Run a restore drill now. |
| posture.cron.title | Background jobs |
| posture.cron.detail.ok | System cron runs the background jobs. |
| posture.cron.detail.warn | Webcron works but is less reliable than system cron ({mode}). |
| posture.cron.detail.bad | Background jobs run on page loads (AJAX): detection can be late. |
| posture.cron.fix | Switch background jobs to cron. |
| posture.alert_email.title | Alert e-mail |
| posture.alert_email.detail.ok | An alert e-mail address is set. |
| posture.alert_email.detail.warn | The alert e-mail address is incomplete. |
| posture.alert_email.detail.bad | No alert e-mail address: nobody is told about an attack. |
| posture.alert_email.fix | Set an alert e-mail address. |
| posture.webhook.title | Alert webhook |
| posture.webhook.detail.ok | A webhook receives alerts. |
| posture.webhook.detail.warn | No webhook is set. |
| posture.webhook.detail.bad | The webhook is broken. |
| posture.webhook.fix | Add a webhook for chat or monitoring alerts. |
| posture.twofactor.title | Two-factor authentication |
| posture.twofactor.detail.ok | {pct}% of accounts use two-factor authentication. |
| posture.twofactor.detail.warn | Only {pct}% of accounts use two-factor authentication. |
| posture.twofactor.detail.bad | Almost no account uses two-factor authentication ({pct}%). |
| posture.twofactor.fix | Enable two-factor authentication. |
| posture.app_passwords.title | App passwords |
| posture.app_passwords.detail.ok | No stale app passwords ({total} in total). |
| posture.app_passwords.detail.warn | {stale} of {total} app passwords are old or unused. |
| posture.app_passwords.detail.bad | Most app passwords are old or unused ({stale} of {total}). |
| posture.app_passwords.fix | Remove old and unused app passwords. |
| posture.admin_count.title | Administrators |
| posture.admin_count.detail.ok | {count} administrators. |
| posture.admin_count.detail.warn | {count} administrators: more than needed. |
| posture.admin_count.detail.bad | {count} administrators: far too many. |
| posture.admin_count.fix | Reduce the number of administrators. |
| posture.public_links.title | Public links |
| posture.public_links.detail.ok | {total} public links, protected. |
| posture.public_links.detail.warn | {noPassword} of {total} links have no password, {noExpiry} no expiry date. |
| posture.public_links.detail.bad | Most of the {total} public links have no password ({noPassword}) or expiry date ({noExpiry}). |
| posture.public_links.fix | Add passwords and expiry dates, or remove the links. |
| posture.incidents_open.title | Open incidents |
| posture.incidents_open.detail.ok | No open incidents. |
| posture.incidents_open.detail.warn | {count} open incidents need a decision. |
| posture.incidents_open.detail.bad | {count} open incidents need a decision. |
| posture.incidents_open.fix | Review and close the open incidents. |
| posture.frozen_accounts.title | Frozen accounts |
| posture.frozen_accounts.detail.ok | No account is frozen. |
| posture.frozen_accounts.detail.warn | {count} accounts are frozen and wait for review. |
| posture.frozen_accounts.detail.bad | {count} accounts are frozen and wait for review. |
| posture.frozen_accounts.fix | Review frozen accounts and unfreeze or keep them. |
| posture.lockdown.title | Lockdown |
| posture.lockdown.detail.ok | The instance is not in lockdown. |
| posture.lockdown.detail.warn | Lockdown is partly active. |
| posture.lockdown.detail.bad | The instance is in lockdown: an attack is being handled. |
| posture.lockdown.fix | Finish the incident and lift the lockdown. |
| posture.journal_integrity.title | Journal integrity |
| posture.journal_integrity.detail.ok | The event journal is intact. |
| posture.journal_integrity.detail.warn | The journal integrity has not been verified. |
| posture.journal_integrity.detail.bad | The journal was altered or has gaps: evidence cannot be trusted. |
| posture.journal_integrity.fix | Run a journal check and investigate the gap. |

Keys never emitted by the current logic (for example `...detail.warn` of `decoys`) are declared anyway so the owner can fill one uniform table.

### Limitations

- Pure scoring: collecting facts (2FA share, app password ages, link stats) is the caller's job; stale or wrong facts give a wrong score.
- Weights are opinionated defaults, not a standard (not CIS/ISO). Change the `CHECKS` constants to retune.
- `frozen_accounts` and `lockdown` score an attack state, not a configuration: during an incident the score drops by design.
- `na` checks are excluded, so an instance that reports few facts can score 100; look at `confidence`.
- User scope has only 5 checks, so each moves the score a lot.
