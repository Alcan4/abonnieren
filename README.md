# Watchdog

Watchdog tells you when other people download, upload, change or delete files in Nextcloud. It supports Nextcloud 34 and 35.

Open the details of a file or folder in Files and choose the tab **Subscribe**. All your subscriptions are listed on the Watchdog page.

- Download alerts, also for public links
- Single files or whole folders
- Emails, Nextcloud notifications, or both, chosen for each subscription
- Many events at once arrive as one email
- Hourly or daily summaries, and quiet hours in your own time zone
- Leave out subfolders or file types, pause a subscription, or let it end on a date
- English and German

## Good to know

- **The closest subscription decides.** If you subscribe to a folder and also to one of its subfolders, only the second one counts inside that subfolder, including the events that are switched off there.
- **Emails need cron.** Set background jobs to *Cron* in the administration settings. An email leaves with the first cron run that is at least 90 seconds after the last event of a burst.
- **Access is checked twice**, when something happens and again right before the email is sent.
- **Direct links** (used by the mobile apps to play media) count as an action of the account that created them.
- **Deleting a folder** is one event for that folder. Subscriptions to files inside it stay silent.
- **Received shares:** a subscription to your own folder does not cover a share from somebody else that you moved into it. Subscribe to the share itself.
- A subscription to a deleted file is kept for 60 days in case the file is restored.

## Moving from Abonnieren

```sh
occ app:enable watchdog
occ watchdog:import-abonnieren --dry-run
occ watchdog:import-abonnieren
occ app:disable abonnieren
```

This copies all subscriptions of Abonnieren 1.0 to 1.1.12 and leaves its data untouched. Emails that Abonnieren still has in its queue are not copied. Clients that use its share API need the new address, with the same parameters: `POST /ocs/v2.php/apps/watchdog/api/v1/share-notifications`.

## API

All routes are below `/ocs/v2.php/apps/watchdog/api/v1` and act on the subscriptions of the signed-in account.

| Route | Purpose |
| --- | --- |
| `GET /rules` | list all |
| `GET /rules/{fileId}` | show one, or the defaults |
| `PUT /rules/{fileId}` | create or change; settings you leave out keep their value |
| `DELETE /rules/{fileId}` | remove |
| `POST /share-notifications` | subscribe through a share: `shareId`, `eventMask` (upload 1, change 2, delete 4, download 8) |

## Development

```sh
npm ci && npm run build       # writes js/ and l10n/
npm test                      # JavaScript
php tests/Unit/run.php        # PHP without Nextcloud
tests/E2E/setup.sh /path/to/nextcloud 8080 2525
python3 tests/E2E/run.py /path/to/nextcloud 8080 2525
```

The end-to-end test needs a fresh, disposable Nextcloud with this app and the notifications app enabled.

## Origin and license

Watchdog is a rewrite of [Abonnieren](https://github.com/VogelbuschGmbH/abonnieren) by Timm Meisinger, Ronald Mayerhofer and contributors, which it is based on in features and ideas. The Git history of this repository contains both.

Licensed under [AGPL-3.0-or-later](LICENSE). Bundled JavaScript libraries are listed in `js/*.LEGAL.txt`.
