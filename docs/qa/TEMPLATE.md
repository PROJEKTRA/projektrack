# QA report X.Y

Copy to `docs/qa/X.Y.md` for every major release. The release workflow refuses version X.Y.0 until the line below reads `Decision: approved`. Pre-releases (X.Y.0-rc.1) are built without it.

Decision: open

Decided by, on:

Commit tested:

Live version: X.Y.Z

Skipped releases: none

(The live version is the one the production server runs now. Skipped are the releases finished since then that never went live, for example `0.17, 0.18`: this release carries them. The release workflow compares both lines with the reports in this folder and with the start of the update test in the CI.)

## 1. Cycle

1. Test: all five kinds on one commit, plus independent QA, security and, for money, tax or time, finance review.
2. Record every finding in section 3.
3. Repair each finding with a test that fails before and passes after.
4. Retest the whole on the new commit. Repeat until section 4 holds.

## 2. Results

| Kind | What ran | Result | Evidence |
|---|---|---|---|
| Unit | | | |
| Integration | | | |
| End to end | | | |
| Performance | | | |
| Security | | | |
| Independent reviews | | | |
| Manual (usability, devices, documents) | | | |
| Functions of X.Y (one row for each skipped release: its release notes gone through point by point) | | passed or failed | |

## 3. Findings

| Id | Severity | Finding | Found by | State | Repair and test |
|---|---|---|---|---|---|

State: open, repaired, retested, accepted (with reason and backlog entry).

## 4. Exit criteria

- All five kinds green on the commit to be released.
- No open critical, high or medium finding; a medium may be accepted only by the product owner, in writing here.
- Every Must story has an automated or recorded manual test.
- Update from the live version, rollback, backup and restore tested.
- The functions of every skipped release passed on this commit.

## 5. Not tested

