# Manual checks before a major release

For every major release, and for a release that changes sign-in, permissions, payments or the data model.
CI has to be green on exactly the commit to be released. Note date and name in the QA report.

## Preparation

- [ ] Staging runs the release candidate with synthetic data
- [ ] Changelog and upgrade notes are there
- [ ] The way back is clear: who decides, which backup, how long it takes

## Use

- [ ] The five most important flows walked through for each role (administrator, project lead, employee)
- [ ] New functions checked against their acceptance criteria, also those of every skipped release
- [ ] 60 minutes of free testing: empty fields, long texts, special characters, double submit, back button, expired session
- [ ] Desktop (Chromium, Firefox, WebKit) and a tablet in portrait and landscape; a phone briefly

## Data and operation

- [ ] Upgrade from the version in production done on staging, without errors, time noted
- [ ] Backup made and restored into an empty installation
- [ ] `php artisan projektrack:doctor` and the logs show nothing new after the upgrade

## Security and data protection

- [ ] Records of others cannot be reached by changing an id in an address or in the API
- [ ] New forms and uploads check type and size; errors give nothing internal away
- [ ] New personal data is in the record of processing and in export and deletion
- [ ] Report of the attack scan read, open points judged

## Accessibility

- [ ] The changed flows work with the keyboard alone, the focus is visible
- [ ] Spot check of the changed pages with a screen reader
- [ ] 200 percent zoom without cut off content

## Release

- [ ] No open critical, high or medium finding, unless the owner accepted it in writing
- [ ] Approval of the owner
