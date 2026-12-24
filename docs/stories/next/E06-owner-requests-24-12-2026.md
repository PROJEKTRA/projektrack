# E06: Requests of the owner, 24.12.2026

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`.

## S-1747 A release may be skipped for the live server

Status 24.12.2026: built.

Persona: the owner, who decides which version goes live and wants to save the time of deploying every one.

User story: As the owner, I want to skip one or more finished releases for the live server, so that the next one I deploy carries their changes too, and I can rely on all of it having been tested.

Rules of the owner: a finished release stays in Git as finished, whether it goes live or not. The next release that goes live contains the changes of the skipped ones. The tests then cover the functions of the release itself and of every skipped one, and the update starts from the version that is really live.

What exists: every release branches from the one before, so the code and the migrations of a skipped release are always contained. The page About shows the notes of every release, so also those of a skipped one. What was missing: nothing noticed when the functions of a skipped release were not tested again, or when the update test started from another version than the live one.

```gherkin
Scenario: The next release names what it carries
  Given 0.16.0 is live and 0.17 is finished but was skipped
  When 0.18.0 is built for release
  Then its QA report must name 0.16.0 as the live version and 0.17 as skipped
  And must say that the functions of 0.17 passed
  Else the release is not built

Scenario: Several releases are skipped
  Given 0.17 and 0.18 were skipped
  When 0.19.0 is built for release
  Then both must be named, each with its functions passed

Scenario: Nothing was skipped
  Given 0.17.0 is live
  When 0.18.0 is built for release
  Then the report says "Skipped releases: none"

Scenario: The update starts from the live version
  Given the report names 0.16.0 as live
  When the update test of the CI starts from another version
  Then the release is not built
```

Assumption: the owner's word decides what is live; the check compares the documents with each other and does not ask a server. Estimate 3 h. Reviewers: `devops-engineer`, `qa-engineer`.
