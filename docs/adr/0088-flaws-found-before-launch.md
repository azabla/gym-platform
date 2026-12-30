# ADR 0088: Flaws found before launch

- **Status:** Accepted
- **Date:** 2026-12-30

## Context

Before the first real gym, the whole project was checked for flaws. Money and the separation of gyms held up. These didn't, and are fixed here.

## Decision

- **One gym's error no longer stops the others.** Scheduled commands work gym by gym through `RunsForEachGym`: an error is reported, the next gym goes on, and the command ends as a failure, which Health shows. Before, one gym's error kept every gym after it from its reminders, invoices and bills. Erasing members goes on past one who can't be erased in the same way.
- **A new password signs phones out of the staff app.** The panel already ended its other sessions; the app's sign-ins stayed, a thief's included. The members app has no password, so its sign-ins stay.
- **A members app sign-in doesn't open the staff API.** It is made with an SMS code and lasts 90 days unused, where the staff app asks for a password and lasts 30. It gets `401`, as if not signed in. Sign-ins from before each knew its app count as the staff app's.
- **The money log points at members and never names them.** ADR 0049 counted on that, but entries about invoices, parts agreed, shop sales and fees held names. The name is now looked up when a line is read, so an erased member reads "Erased member". A migration did the same to the entries already written, the one time the log was changed, and locked it again.
- **Uploads wait on the server's private disk.** A photo, receipt or member import waits somewhere until its form is saved. That was the default disk, on staging the bucket with a public URL, where nothing deleted those left behind. Now they are deleted after a day.
- **A scheduled command's lock lasts 10 or 50 minutes,** not a day, so one cut off by a crash runs again soon.
- **Check-ins to review have an index of their own.** Counting them read every visit the gym ever had.
- **Every page sends security headers:** no framing by other sites, no guessing of file types, no page addresses passed to other sites, and https only once seen over it.
- **CI checks the packages for known security problems,** on every push and every morning.

## Consequences

- **A failing command keeps showing in Health** until the gym's problem is fixed, even though the other gyms are served.
- **A new security problem in a package fails CI** on work that didn't cause it. Update the package first, in a pull request of its own.
- **A member who changes their name** reads under the new one in old lines of the money log too.
- **Reasons and notes staff type** can still name someone, and stay in the money log when a member is erased.
- **With more than one web server,** waiting uploads would need a private disk they share.
- **Files left in staging's public bucket** under `livewire-tmp/` from before have to be deleted by hand.
- **Left for the server:** the queue's retry time, installing locked JavaScript versions in the image, headers on static files, and backups of photos.
