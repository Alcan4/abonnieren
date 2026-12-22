# Changelog

## 0.1.0 - unreleased

First version of Filebell, a rewrite of Abonnieren 1.1.12 as an app of its own.

### Fixed compared to Abonnieren 1.1.12

- Saving on the overview page no longer resets all other settings of a subscription.
- A new file causes one event. It used to count as uploaded and as changed.
- Repeated events are held back on servers without a shared memory cache, too.
- Downloads through direct links and the old `/remote.php/files/` address are noticed.
- Seeking in a video or resuming a download is not a new download.
- Deleting many files sends one email.
- The deletion of a file that was shared by itself is reported.
- Summary emails are in the language of the reader, and times are in the reader's time zone.
- Notifications name the file and the person.
- Switching an event off on a subfolder works when the parent folder has it switched on.
- A file restored from the trash bin still has its subscription.
- Subscriptions to files that are gone can be seen and removed.
- Deleting an account removes its subscriptions and queued emails.

### Added

- `occ filebell:import-abonnieren`
