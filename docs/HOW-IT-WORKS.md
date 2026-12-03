# How Rewind works

1. **Journal.** Every create, write, rename, copy and delete inside `/<account>/files` is recorded (path, file id, time, device, flags).
2. **Plan.** To go back to the moment T, the entries after T are replayed newest first: renames are reversed, deleted files are restored from the
   trash bin, files created after T go to the trash, modified files get the newest version that is not newer than T.
3. **Run.** Each step is idempotent. Nothing is deleted for good: files removed by a rewind land in the trash and the replaced content stays as a version,
   so *undo* is simply a rewind to the moment just before the operation.
4. **Shield.** The same journal feeds the detector. A frozen device or account is made read only by a storage wrapper on the home storage;
   downloads, the trash bin and versions stay available so the rewind itself keeps working.
5. **Data theft guard.** Downloads (HTTP GET reads), new shares and deletions of trash items or versions are journaled as events too. `Domain\Exfil` turns them into signals against what the account normally does. A device frozen for theft is also blocked from reading.
6. **Chain.** Incidents, freezes, rewinds, lockdowns and drills are appended to `rw_chain`: `hash = HMAC(secret, canonical({prev, record, seq}))`. Every hour the journal rows since the last seal are digested into a `seal` link, and the head is stored as an anchor in the app config and in the Nextcloud log. `occ rewind:verify` recomputes everything.
7. **Drill.** The attack drill is a state machine with one request per phase (setup, attack chunks, restore, verify, cleanup): the freeze row written during a chunk makes the storage wrapper of the next request refuse writes, exactly like a real attack. The drill requests carry a one-time header, so the shield sees a separate device called "Rewind drill".

